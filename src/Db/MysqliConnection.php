<?php
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are plain text and are escaped where they are displayed (JSON, WP-CLI).
namespace Dosya\Backup\Db;

/** Db over an existing mysqli connection (the plugin passes $wpdb->dbh). Only method calls, no mysqli_* functions. */
class MysqliConnection implements Db
{
    protected \mysqli $m;
    private string $prefix;
    private string $charset;

    /** Whether the session is set up as the dump and the import need it. */
    private bool $ready;

    /** @param bool $setUp false for a connection others use too: then during() sets the session up and puts it back */
    public function __construct(\mysqli $m, string $prefix, string $charset = 'utf8mb4', bool $setUp = true)
    {
        $this->m = $m;
        $this->prefix = $prefix;
        $this->charset = $charset;
        $this->ready = $setUp;
        if ($setUp) {
            $this->exec(Db::SESSION_SQL);
        }
    }

    /**
     * Runs $body with the session it needs and gives the connection back as it was. It is the one of WordPress: other
     * plugins go on with it in the same request, and must not find foreign keys unchecked or the clock on UTC.
     *
     * @return mixed
     */
    public function during(callable $body)
    {
        if ($this->ready) {
            return $body();
        }
        $was = $this->rows('SELECT @@SESSION.sql_mode AS m, @@SESSION.foreign_key_checks AS f, @@SESSION.time_zone AS z')[0];
        $this->exec(Db::SESSION_SQL);
        $this->ready = true;
        try {
            return $body();
        } finally {
            $this->ready = false;
            // the connection may be gone, and with it the session; what $body threw is what matters then
            try {
                $this->m->query('SET SESSION sql_mode = ' . $this->quote((string) $was['m']) . ', SESSION foreign_key_checks = ' . (int) $was['f']
                    . ', SESSION time_zone = ' . $this->quote((string) $was['z']));
            } catch (\Throwable $e) {
                $this->ready = false;
            }
        }
    }

    public function exec(string $sql): int
    {
        if ($this->m->query($sql) === false) {
            throw new DbException($this->m->error . ' [' . substr($sql, 0, 200) . ']');
        }
        return max(0, (int) $this->m->affected_rows);
    }

    public function rows(string $sql): array
    {
        $res = $this->m->query($sql);
        if ($res === false) {
            throw new DbException($this->m->error . ' [' . substr($sql, 0, 200) . ']');
        }
        if ($res === true) {
            return [];
        }
        $rows = $res->fetch_all(MYSQLI_ASSOC);
        $res->free();
        return $rows;
    }

    public function value(string $sql)
    {
        $rows = $this->rows($sql);
        return $rows ? array_values($rows[0])[0] : null;
    }

    public function quote(?string $v): string
    {
        if ($v === null) {
            return 'NULL';
        }
        // the sql_mode of the host may take a backslash for a letter; the client knows
        return "'" . ($this->ready ? Escape::mysql($v) : $this->m->real_escape_string($v)) . "'";
    }

    public function ident(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    public function prefix(): string { return $this->prefix; }
    public function serverVersion(): string { return (string) $this->value('SELECT VERSION()'); }
    public function charset(): string { return $this->charset; }

    public function setCharset(string $charset): void
    {
        if (!$this->m->set_charset($charset)) {
            throw new DbException('Could not set the connection charset to ' . $charset);
        }
        $this->charset = $charset;
    }
}
