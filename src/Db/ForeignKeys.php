<?php
namespace Dosya\Backup\Db;

/**
 * The foreign keys of a restore, made after the swap. They cannot be made with the staged table: a key's name is
 * unique in the whole database, so the live table still holds it, and RENAME TABLE takes every reference to a renamed
 * table along, so they would end up on the replaced table that is about to be dropped.
 *
 * This runs past the point of no return, so a key that cannot be made is a warning and never an error, and it may run
 * twice, when the step that swapped the tables died before its cursor was saved.
 */
final class ForeignKeys
{
    /** Tables the plugin itself stages, of this site or of another one in the same database. */
    private const STAGED = '/^dosya_[to]_[0-9a-f]{16}$/D';

    private Db $db;
    private string $prefix;
    /** @var callable */
    private $warn;
    /** @var array<string,array<string,bool>> the keys the restored tables have, by table and lower case name */
    private array $have = [];

    public function __construct(Db $db, string $prefix, callable $warn)
    {
        $this->db = $db;
        $this->prefix = $prefix;
        $this->warn = $warn;
    }

    /**
     * Undoes what the rename did to the keys that were there: the replaced tables let go of their names, and a table
     * of this site that points at a replaced one is pointed at the restored one.
     *
     * @param array<string,string> $replaced the name a replaced table has now => the name it had
     * @param string[] $restored
     */
    public function afterRename(array $replaced, array $restored): void
    {
        $restored = array_flip($restored);
        $told = [];
        foreach ($this->db->rows('SELECT TABLE_NAME AS t, CONSTRAINT_NAME AS n, REFERENCED_TABLE_NAME AS p, UNIQUE_CONSTRAINT_SCHEMA = DATABASE() AS here'
            . ' FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()') as $row) {
            $table = (string) $row['t'];
            $name = (string) $row['n'];
            $parent = $row['here'] ? (string) $row['p'] : '';
            if (isset($replaced[$table])) {
                // a name it does not let go of is no harm, add() has a spare one
                $this->drop($table, $name);
            } elseif (isset($replaced[$parent])) {
                if (TableNames::isOwn($table, $this->prefix)) {
                    $this->repoint($table, $name, $replaced[$parent]);
                    $this->have[$table][strtolower($name)] = true;
                } elseif (preg_match(self::STAGED, $table) !== 1 && !isset($told[$table . ' ' . $parent])) {
                    $told[$table . ' ' . $parent] = true;
                    ($this->warn)(sprintf(
                        'A foreign key of %s, a table that does not belong to this site, points at %s. The restore replaced that table, so %s can refuse new rows until the key is dropped and added again.',
                        TableNames::show($table),
                        TableNames::show($replaced[$parent]),
                        TableNames::show($table)
                    ));
                }
            } elseif (isset($restored[$table]) && !TableNames::isOwn($parent, $this->prefix)) {
                // only an import begun by an earlier version staged a table with its keys; add() judges the backup's own list
                $this->drop($table, $name);
            } else {
                $this->have[$table][strtolower($name)] = true;
            }
        }
    }

    /**
     * Up to version 0.3.2 a restore left keys on the table it had replaced and then dropped, and such a key refuses every
     * new row. The dropped table's name was made from the name of the live one, so which table is meant is certain. A key
     * whose table cannot be told that way stays as it is.
     *
     * @return string[] the tables that were put right
     */
    public function repairLost(): array
    {
        $live = [];
        $was = [];
        foreach ($this->db->rows('SHOW FULL TABLES') as $r) {
            [$name, $type] = array_values($r);
            $live[$name] = true;
            if ($type !== 'VIEW' && TableNames::isOwn((string) $name, $this->prefix)) {
                $was[DbImporter::oldName((string) $name)] = (string) $name;
            }
        }
        $fixed = [];
        foreach ($this->db->rows('SELECT TABLE_NAME AS t, CONSTRAINT_NAME AS n, REFERENCED_TABLE_NAME AS p FROM information_schema.REFERENTIAL_CONSTRAINTS'
            . ' WHERE CONSTRAINT_SCHEMA = DATABASE() AND UNIQUE_CONSTRAINT_SCHEMA = DATABASE()') as $row) {
            $table = (string) $row['t'];
            $gone = (string) $row['p'];
            if (isset($was[$gone]) && !isset($live[$gone]) && TableNames::isOwn($table, $this->prefix) && $this->repoint($table, (string) $row['n'], $was[$gone], false)) {
                $fixed[$table] = $table;
            }
        }
        return array_values($fixed);
    }

    /**
     * Makes one key of a restored table as the backup has it, unless it is there already.
     *
     * @param array{name:string,columns:list<string>,schema:?string,table:string,parents:list<string>,rules:string} $key
     * @param array<string,string> $live the tables and views of the database => their type
     */
    public function add(string $table, string $oldTable, array $key, string $parent, array $live): void
    {
        $what = 'the foreign key ' . TableNames::show($key['name']) . ' of ' . $table;
        if ($key['schema'] !== null || !TableNames::isOwn($parent, $this->prefix)) {
            ($this->warn)(sprintf('Left out %s: it points at %s, which does not belong to this site (table prefix %s).', $what,
                TableNames::show(($key['schema'] === null ? '' : $key['schema'] . '.') . $parent), TableNames::show($this->prefix)));
            return;
        }
        if (($live[$parent] ?? 'VIEW') === 'VIEW') {
            ($this->warn)(sprintf('Left out %s: it points at %s, a table this site does not have.', $what, TableNames::show($parent)));
            return;
        }
        // plugins look for their key by its name, and a name often holds the name of the table with its prefix
        $name = strtr($key['name'], [$oldTable => $table, $key['table'] => $parent]);
        $spare = self::spareName($table, $key['name']);
        if (isset($this->have[$table][strtolower($name)]) || isset($this->have[$table][$spare])) {
            return;
        }
        $error = $this->make($table, $name, $key, $parent);
        // the name can be taken by a table that is not part of this restore
        if ($error !== null && $this->make($table, $spare, $key, $parent) !== null) {
            ($this->warn)(sprintf('Could not restore %s: %s', $what, $error));
        }
    }

    /**
     * For a live table that is not in the backup. The key is made under a spare name first, so the table always has one of
     * the two. With $must off the old key stays when no new one can be made.
     */
    private function repoint(string $table, string $name, string $parent, bool $must = true): bool
    {
        $key = null;
        try {
            foreach (DumpGrammar::splitForeignKeys(DbDumper::tableDefinition($this->db, $table))[1] ?? [] as $k) {
                $key = strcasecmp($k['name'], $name) === 0 ? $k : $key;
            }
        } catch (DbException $e) {
            $key = null;
        }
        $make = function (string $as) use ($table, $key, $parent): ?string {
            return $key === null ? 'its definition could not be read' : $this->make($table, $as, $key, $parent);
        };
        $spare = self::spareName($table, $name);
        $spareError = $make($spare);
        $error = $must || $spareError === null ? $this->drop($table, $name) : $spareError;
        if ($error === null) {
            $error = $make($name);
            if ($error === null) {
                $this->drop($table, $spare);
                return true;
            }
            if ($spareError === null) {
                return true;
            }
        }
        ($this->warn)(sprintf('Could not point the foreign key %s of %s at the restored table %s: %s', TableNames::show($name), $table, $parent, $error));
        return false;
    }

    private static function spareName(string $table, string $name): string
    {
        return 'dosya_f_' . substr(md5($table . "\0" . $name), 0, 16);
    }

    /** Null when the key was made, otherwise what the server said. */
    private function make(string $table, string $name, array $key, string $parent): ?string
    {
        $list = function (array $columns): string { return implode(', ', array_map([$this->db, 'ident'], $columns)); };
        return $this->alter($table, 'ADD CONSTRAINT ' . $this->db->ident($name) . ' FOREIGN KEY (' . $list($key['columns'])
            . ') REFERENCES ' . $this->db->ident($parent) . ' (' . $list($key['parents']) . ')' . $key['rules']);
    }

    private function drop(string $table, string $name): ?string
    {
        return $this->alter($table, 'DROP FOREIGN KEY ' . $this->db->ident($name));
    }

    private function alter(string $table, string $change): ?string
    {
        try {
            $this->db->exec('ALTER TABLE ' . $this->db->ident($table) . ' ' . $change);
            return null;
        } catch (DbException $e) {
            return $e->getMessage();
        }
    }
}
