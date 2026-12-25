<?php
namespace Dosya\Backup\Tests\unit\Db;

use Dosya\Backup\Db\ViewReads;
use PHPUnit\Framework\TestCase;

/** The tables and stored functions a dumped view reads. Null is "not sure", and such a view is not restored. */
final class ViewReadsTest extends TestCase
{
    private const HEAD = 'CREATE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `a_v` AS ';

    /** @dataProvider printedByAServer */
    public function testReadsEveryNameInWhatTheServersPrint(string $select, array $tables, array $functions = [], array $with = []): void
    {
        $this->assertSame(['tables' => $tables, 'functions' => $functions, 'with' => $with], ViewReads::of(self::HEAD . $select));
    }

    /** SHOW CREATE VIEW output of MariaDB 10.6 and MySQL 5.7 and 8.4, without the DEFINER the dumper removes. */
    public function printedByAServer(): array
    {
        return [
            'one table' => ['select `a_posts`.`ID` AS `ID`,`a_posts`.`title` AS `title` from `a_posts`', ['a_posts']],
            'no table' => ['select 1 AS `one`', []],
            'dual' => ['select 1 AS `one` from DUAL  where 1 = 1', []],
            'comma join, as printed' => ['select `p`.`ID` AS `ID`,`m`.`v` AS `v` from (`a_posts` `p` join `a_meta` `m`) where (`m`.`post` = `p`.`ID`)', ['a_posts', 'a_meta']],
            'left join and a string that says from' => ["select `p`.`ID` AS `ID`,`m`.`v` AS `v`,`u`.`name` AS `name` from ((`a_posts` `p` left join `a_meta` `m` on(`m`.`post` = `p`.`ID` and `m`.`k` = 'x')) join `a_users` `u` on(`u`.`ID` = `p`.`author`)) where `p`.`title` <> ' from b_posts ' order by `p`.`d` desc limit 5",
                ['a_posts', 'a_meta', 'a_users']],
            'subqueries' => ['select `p`.`ID` AS `ID`,(select count(0) from `a_meta` `m` where `m`.`post` = `p`.`ID`) AS `c` from `a_posts` `p` where `p`.`author` in (select `a_users`.`ID` from `a_users`) and exists(select 1 from `a_meta` `x` where `x`.`post` = `p`.`ID` limit 1)',
                ['a_meta', 'a_posts', 'a_users', 'a_meta']],
            'union' => ['select `a_posts`.`ID` AS `ID` from `a_posts` union all select `a_meta`.`mid` AS `mid` from `a_meta` union select `a_users`.`ID` AS `ID` from `a_users`', ['a_posts', 'a_meta', 'a_users']],
            'except, intersect' => ['select `a_posts`.`ID` AS `ID` from `a_posts` intersect select `a_users`.`ID` AS `ID` from `a_users` except select `a_meta`.`ID` AS `ID` from `a_meta`', ['a_posts', 'a_users', 'a_meta']],
            'union of parenthesised selects' => ['(select `a_posts`.`ID` AS `ID` from `a_posts` order by `a_posts`.`ID` limit 1) union (select `a_users`.`ID` AS `ID` from `a_users` limit 2) order by `ID` limit 3', ['a_posts', 'a_users']],
            'derived table' => ['select `x`.`c` AS `c`,`x`.`author` AS `author` from ((select count(0) AS `c`,`a_posts`.`author` AS `author` from `a_posts` group by `a_posts`.`author` having count(0) > 1) `x` join `a_users` `u` on(`u`.`ID` = `x`.`author`))', ['a_posts', 'a_users']],
            'derived union' => ['select `z`.`ID` AS `ID` from (select `a_posts`.`ID` AS `ID` from `a_posts` union select `a_users`.`ID` AS `ID` from `a_users`) `z`', ['a_posts', 'a_users']],
            'derived union, mysql 5.7' => ['select `x`.`ID` AS `ID` from (((select `a_posts`.`ID` AS `ID` from `a_posts`) union select `a_users`.`ID` AS `ID` from `a_users`) `x` join (select `a_meta`.`post_id` AS `post_id`,count(0) AS `c` from `a_meta` group by `a_meta`.`post_id`) `y` on((`y`.`post_id` = `x`.`ID`)))',
                ['a_posts', 'a_users', 'a_meta']],
            'union of unions, mysql 5.7' => ['select `x`.`ID` AS `ID` from (((select `a_posts`.`ID` AS `ID` from `a_posts`) union all (select `a_users`.`ID` AS `ID` from `a_users` limit 1)) union (select 1 AS `1` from `a_meta`)) `x`', ['a_posts', 'a_users', 'a_meta']],
            'derived table in two pairs of parentheses, mysql 5.7' => ['select `x`.`ID` AS `ID` from (((select `a_posts`.`ID` AS `ID` from `a_posts` limit 1)) `x` join `a_users` `u`)', ['a_posts', 'a_users']],
            'derived table with a limit of its own' => ['select `x`.`ID` AS `ID` from ((select `a_posts`.`ID` AS `ID` from `a_posts`) order by `ID` limit 3) `x`', ['a_posts']],
            'union in an expression, mysql 5.7' => ['select `p`.`ID` AS `ID` from `a_posts` `p` where (exists((select 1 from `a_meta`) union select 1 from `a_users`) and `p`.`ID` in ((select `a_users`.`ID` from `a_users`) union all (select `a_meta`.`post_id` from `a_meta`)))',
                ['a_posts', 'a_meta', 'a_users', 'a_users', 'a_meta']],
            'derived table with column names' => ['select `t`.`a` AS `a`,`t`.`b` AS `b` from (select `a_users`.`ID` AS `ID`,`a_users`.`name` AS `name` from `a_users`) `t` (`a`,`b`)', ['a_users']],
            'from inside functions' => ["select extract(year from `a_posts`.`d`) AS `y`,trim(both 'x' from `a_posts`.`title`) AS `t`,trim(`a_posts`.`title`) AS `t2`,substr(`a_posts`.`title`,2,3) AS `s`,cast(`a_posts`.`author` as char(10) charset utf8mb4) AS `ca`,convert(`a_posts`.`title` using latin1) AS `cv`,left(`a_posts`.`title`,2) AS `l`,if((`a_posts`.`author` > 1),'a','b') AS `i`,interval(`a_posts`.`author`,1,2) AS `iv`,(`a_posts`.`d` + interval 1 day) AS `dd` from `a_posts`", ['a_posts']],
            'group_concat and rollup' => ["select group_concat(distinct `a_posts`.`title` order by `a_posts`.`title` DESC separator ' from ') AS `g`,count(distinct `a_posts`.`author`) AS `COUNT(DISTINCT author)` from `a_posts` group by year(`a_posts`.`d`) with rollup", ['a_posts']],
            'nested join' => ['select `p`.`ID` AS `ID` from (`a_posts` `p` join (`a_meta` `m` join `a_users` `u` on((`u`.`ID` = `m`.`post`))) on((`m`.`post` = `p`.`ID`)))', ['a_posts', 'a_meta', 'a_users']],
            'cte, mariadb' => ['with q as (select `a_posts`.`ID` AS `ID`,`a_posts`.`author` AS `author` from `a_posts`), r(`n`) as (select `a_users`.`name` AS `n` from `a_users`)select `q`.`ID` AS `ID`,`r`.`n` AS `n` from (`q` join `r`)',
                ['a_posts', 'a_users', 'q', 'r'], [], ['q', 'r']],
            'cte, mysql' => ['with `q` as (select `a_posts`.`ID` AS `ID`,`a_posts`.`author` AS `author` from `a_posts`), `r` (`n`) as (select `a_users`.`name` AS `name` from `a_users`) select `q`.`ID` AS `ID`,`r`.`n` AS `n` from (`q` join `r`)',
                ['a_posts', 'a_users', 'q', 'r'], [], ['q', 'r']],
            'recursive cte' => ['with recursive `n` as (select 1 AS `x` union all select (`n`.`x` + 1) AS `x + 1` from `n` where (`n`.`x` < 5)) select `n`.`x` AS `x` from `n`', ['n', 'n'], [], ['n']],
            'windows' => ['select `a_posts`.`ID` AS `ID`,row_number() OVER (PARTITION BY `a_posts`.`author` ORDER BY `a_posts`.`d` )  AS `rn`,sum(`a_posts`.`author`) OVER `w` AS `s` from `a_posts` window `w` AS (ORDER BY `a_posts`.`ID` ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) ', ['a_posts']],
            'percentile, mariadb' => ['select percentile_cont(0.5) within group ( order by `a_posts`.`price` desc) over ( partition by `a_posts`.`author`) AS `md` from `a_posts`', ['a_posts']],
            'full text, expanded' => ["select `a_posts`.`ID` AS `ID` from `a_posts` where match (`a_posts`.`title`,`a_posts`.`body`) against ('hello' with query expansion)", ['a_posts']],
            'full text' => ["select `a_posts`.`ID` AS `ID` from `a_posts` where (match `a_posts`.`body` against ('hello from b' in boolean mode))", ['a_posts']],
            'index hint' => ["select `a_posts`.`ID` AS `ID` from `a_posts` USE INDEX (`kt`) where (`a_posts`.`title` like 'a%')", ['a_posts']],
            'index hint in a join' => ['select `p`.`ID` AS `ID` from (`a_posts` `p` FORCE INDEX (`kt`) join `a_users` `u` IGNORE INDEX (PRIMARY) on((`u`.`ID` = `p`.`author`)))', ['a_posts', 'a_users']],
            'index hint, mysql 8' => ['select /*+ INDEX(`p`@`select#1` `PRIMARY`) */ `p`.`ID` AS `ID` from `a_posts` `p`', ['a_posts']],
            'index hints, mysql 8' => ['select /*+ NO_INDEX(`p`@`select#1` `k1`, `k,``2 (`) GROUP_INDEX(`p`@`select#1` `k1`) */ distinct `p`.`a` AS `a` from `a_posts` `p` group by `p`.`a`', ['a_posts']],
            'index hints of every select, mysql 8' => ['select `d`.`ID` AS `ID` from (select /*+ JOIN_INDEX(`p`@`select#2` `k1`) */ `p`.`ID` AS `ID` from `a_posts` `p`) `d` union select /*+ INDEX(`a_users`@`select#3`) */ `a_users`.`ID` AS `ID` from `a_users`',
                ['a_posts', 'a_users']],
            'check option' => ['select `a_posts`.`ID` AS `ID` from `a_posts` where `a_posts`.`author` = 1 WITH CASCADED CHECK OPTION', ['a_posts']],
            'straight join' => ['select straight_join `p`.`ID` AS `ID` from (`a_posts` `p` straight_join `a_meta` `m`)', ['a_posts', 'a_meta']],
            'distinct' => ['select distinct sql_no_cache `p`.`author` AS `author` from (`a_posts` `p` join `a_users` on(`p`.`ID` = `a_users`.`ID`))', ['a_posts', 'a_users']],
            'operators' => ["select (case when (`a_posts`.`author` > 1) then 'x' else 'y' end) AS `c`,(`a_posts`.`author` between 1 and 2) AS `b`,(`a_posts`.`title` is null) AS `n`,`a_posts`.`x` * 1.5 - -2.5e-3 AS `m`,(`a_posts`.`title` like '%from%' escape '|') AS `lk`,(~(`a_posts`.`x`) & 1 | 2 ^ 3) << 1 AS `bits` from `a_posts`", ['a_posts']],
            'rows' => ['select `a_posts`.`ID` AS `ID` from `a_posts` where (`a_posts`.`author`,`a_posts`.`ID`) in (select `a_meta`.`post`,`a_meta`.`mid` from `a_meta`) and `a_posts`.`author` > all (select `a_users`.`ID` from `a_users`)', ['a_posts', 'a_meta', 'a_users']],
            'strings' => ["select `a_posts`.`ID` AS `ID` from `a_posts` where ((`a_posts`.`title` = 'dq from b_posts') or (`a_posts`.`title` = 'it\\'s') or (`a_posts`.`title` = 'back\\\\slash') or (`a_posts`.`title` = _utf8mb4'x') or (`a_posts`.`body` = 0x41))", ['a_posts']],
            'names that look like sql' => ['select `a_posts`.`ID` AS `from`,`a_posts`.`title` AS `a``b`,`a_posts`.`author` AS `join (` from `a_posts`', ['a_posts']],
            'lateral' => ['select `p`.`ID` AS `ID` from (`a_posts` `p` join lateral (select `u`.`ID` AS `uid` from `a_users` `u` where (`u`.`ID` = `p`.`author`)) `l` on((`l`.`uid` = `p`.`author`)))', ['a_posts', 'a_users']],
            'stored function' => ['select `a_fn`(`a_posts`.`ID`) AS `f` from `a_posts`', ['a_posts'], ['a_fn']],
            'stored function of another database' => ['select `sys`.`version_major`() AS `f`,`a_posts`.`ID` AS `ID` from `a_posts`', ['a_posts'], ['sys.version_major']],
            'information_schema' => ['select `information_schema`.`TABLES`.`TABLE_NAME` AS `TABLE_NAME` from `information_schema`.`TABLES`', ['information_schema.TABLES']],
            'another database' => ['select `p`.`ID` AS `ID` from (`a_posts` `p` join `other`.`t` on((`other`.`t`.`ID` = `p`.`ID`)))', ['a_posts', 'other.t']],
            'member of' => ["select `a_posts`.`ID` AS `ID` from `a_posts` where 3 member of ('[1,2,3]')", ['a_posts']],
            'json_table, mariadb' => ["select `p`.`ID` AS `ID`,`j`.`c` AS `c` from (`a_posts` `p` join JSON_TABLE(`p`.`meta`, '$[*]' COLUMNS (`n` FOR ORDINALITY, `c` varchar(40) CHARSET utf8mb4 PATH '$.sku' NULL ON EMPTY ERROR ON ERROR, `d` int(11) PATH '$.qty' DEFAULT '7' ON EMPTY DEFAULT '8' ON ERROR, `e` int(11) EXISTS PATH '$.qty', NESTED PATH '$.tags[*]' COLUMNS (`tag` int(11) PATH '$'))) `j`)",
                ['a_posts']],
            'json_table, mysql' => ["select `p`.`ID` AS `ID`,`j`.`c` AS `c` from (`a_posts` `p` left join json_table(`p`.`meta`, '$[*]' columns (`n` for ordinality, `c` varchar(40) character set utf8mb4 collate utf8mb4_bin path '$.sku' null on empty error on error, `d` decimal(10,2) path '$.qty' default '7' on empty default '8' on error, `e` int exists path '$.qty', `f` enum('a','b') character set latin1 path '$.sku', nested path '$.tags[*]' columns (`tag` int path '$'))) `j` on((`j`.`c` = `p`.`title`)))",
                ['a_posts']],
            'json_table of a text' => ["select `j`.`a``b` AS `a``b` from JSON_TABLE('[{\"it\\'s\":1}]', '$[*]' COLUMNS (`a``b` int(11) PATH '$.\"it\\'s\"')) `j`", []],
            'json_table of a subquery, mariadb' => ["select `j`.`c` AS `c` from (`a_posts` `p` join JSON_TABLE(concat('[',(select max(`u`.`ID`) from `a_users` `u`),']'), '$[*]' COLUMNS (`c` int(11) PATH '$')) `j`)", ['a_posts', 'a_users']],
            'tables around json_table' => ["select `j`.`c` AS `c` from (json_table('[1,2,3]', '$[*]' columns (`c` int path '$')) `j` join (json_table('[1,2,3]', '$[*]' columns (`c` int path '$')) `k` join `a_users` `u` on((`u`.`ID` = `k`.`c`)))) where `j`.`c` in (select `a_posts`.`ID` from `a_posts`)",
                ['a_users', 'a_posts']],
            'json_table of a stored function' => ["select `j`.`c` AS `c` from JSON_TABLE(`a_fn`(1), '$[*]' COLUMNS (`c` int(11) PATH '$')) `j`", [], ['a_fn']],
            'json_value' => ["select json_value(`a_posts`.`meta`, '$[0].qty' returning decimal(4, 2) null on empty error on error) AS `a`,json_value(`a_posts`.`meta`, '$[0].qty' returning unsigned default 5 on empty default 6 on error) AS `b` from `a_posts`", ['a_posts']],
            'generated numbers, mariadb' => ["select cast('2024-01-01' as date) + interval `seq_0_to_6`.`seq` day AS `d`,count(`p`.`ID`) AS `c` from (`seq_0_to_6` left join `a_posts` `p` on(`p`.`ID` = `seq_0_to_6`.`seq`)) group by `seq_0_to_6`.`seq`", ['seq_0_to_6', 'a_posts']],
            'values, mariadb' => ["select `v`.`1` AS `1`,`v`.`a` AS `a` from (values (1,'a'),(2,'b')) `v`", []],
            'values, mysql' => ["select `v`.`n` AS `n`,`v`.`s` AS `s` from (`a_posts` `p` join (values row(1,'a'),row(2,'b')) `v` (`n`,`s`) on((`v`.`n` = `p`.`ID`)))", ['a_posts']],
            'values and a union' => ['select `v`.`1` AS `1` from (values (1),(2) union select `a_users`.`ID` AS `ID` from `a_users`) `v`', ['a_users']],
            'nothing but values' => ['values (1,2),(3,4) order by 1 desc limit 1', []],
            'values in a union' => ['select `a_users`.`ID` AS `ID` from `a_users` union values row(1),row((select max(`a_posts`.`ID`) from `a_posts`))', ['a_users', 'a_posts']],
            'values in a cte' => ['with q(`n`) as (values (1),(2))select `q`.`n` AS `n` from `q`', ['q'], [], ['q']],
            'values behind a cte, mariadb' => ['with q as (select `ID` AS `ID` from `a_posts`)values (1),(2)', ['a_posts'], [], ['q']],
            'values of each row, mysql' => ['select `p`.`ID` AS `ID`,`v`.`column_0` AS `column_0` from (`a_posts` `p` join lateral (values row(`p`.`ID`)) `v`)', ['a_posts']],
            'values in parentheses, mariadb' => ['select `v`.`1` AS `1` from (((values (1)) union (values (2))) `v` join `a_posts` `p`)', ['a_posts']],
            'values in an expression' => ['select `a_posts`.`ID` AS `ID`,(values row(1)) AS `o` from `a_posts` where `a_posts`.`ID` in (values row(1),row(2))', ['a_posts']],
            'for update, mariadb' => ['select `p`.`ID` AS `ID` from (`a_posts` `p` join `a_users` `u` on(`u`.`ID` = `p`.`ID`)) for update', ['a_posts', 'a_users']],
            'for update after a clause, mariadb' => ['select `a_posts`.`ID` AS `ID` from `a_posts` where `a_posts`.`ID` = 1 order by `a_posts`.`ID` limit 1 for update skip locked', ['a_posts']],
            'for update without a table, mariadb' => ['select 1 AS `a` for update', []],
            'share mode, mariadb' => ['select `a_posts`.`ID` AS `ID` from `a_posts` lock in share mode', ['a_posts']],
            'share mode of free rows, mariadb' => ['select `a_posts`.`ID` AS `ID` from `a_posts` lock in share mode skip locked', ['a_posts']],
            'lock and check option, mariadb' => ['select `a_posts`.`ID` AS `ID` from `a_posts` where `a_posts`.`ID` = 1 for update WITH CASCADED CHECK OPTION', ['a_posts']],
            'share mode and check option, mariadb' => ['select `a_posts`.`ID` AS `ID` from `a_posts` lock in share mode WITH LOCAL CHECK OPTION', ['a_posts']],
            'lock of a whole view, mariadb' => ['(select `a_posts`.`ID` AS `ID` from `a_posts` for update)', ['a_posts']],
            'lock after a union, mariadb' => ['select `a_posts`.`ID` AS `ID` from `a_posts` union values (1) for update', ['a_posts']],
            'lock in a cte, mariadb' => ['with q as (select `a_posts`.`ID` AS `ID` from `a_posts` for update)select `q`.`ID` AS `ID` from `q` for update', ['a_posts', 'q'], [], ['q']],
            'locks inside, mariadb' => ['(select `x`.`ID` AS `ID` from ((select `a_posts`.`ID` AS `ID` from `a_posts` for update) `x` join `a_meta` `m` on(`m`.`post` = `x`.`ID`)) lock in share mode) union (select `a_users`.`ID` AS `ID` from `a_users` where 1 for update)',
                ['a_posts', 'a_meta', 'a_users']],
        ];
    }

    public function testTheColumnListMySqlPrintsIsNotPartOfTheSelect(): void
    {
        $this->assertSame(['a_posts'], ViewReads::of('CREATE VIEW `a_v` (`x`,`y)`) AS select `a_posts`.`ID` AS `ID`,`a_posts`.`t` AS `t` from `a_posts`')['tables']);
        // a column whose name looks like the rest of a view does not hide where the select begins
        $this->assertSame(['b_posts'], ViewReads::of('CREATE VIEW `a_v` (`a) AS select 1 from `,`b`) AS select 1 from `b_posts`')['tables']);
    }

    /** MariaDB prints the name of a CTE without quotes, so any word can stand there. */
    public function testACteMayBeNamedLikeAWordOfTheLanguage(): void
    {
        foreach (['next', 'window'] as $w) {
            $reads = ViewReads::of(self::HEAD . "with $w as (select `a_posts`.`ID` AS `ID` from `a_posts`)select `$w`.`ID` AS `ID` from `$w`");
            $this->assertSame(['tables' => ['a_posts', $w], 'functions' => [], 'with' => [$w]], $reads);
        }
    }

    /** MySQL takes any name for a CTE. One with the name of its database in front is always a table, whatever the CTEs are called. */
    public function testACteMayBeNamedLikeATableOfAnotherDatabase(): void
    {
        $cte = 'with `Other.t` as (select 1 AS `a`) select `other.t`.`a` AS `a` from `other.t`';
        $this->assertSame(['tables' => ['other.t'], 'functions' => [], 'with' => ['other.t']], ViewReads::of(self::HEAD . $cte));
        $this->assertSame(['tables' => ['other.t', 'other.t'], 'functions' => [], 'with' => []], ViewReads::of(self::HEAD . $cte . ' join `other`.`t` `x`'));
        $inside = str_replace('select 1 AS `a`', 'select `x`.`a` AS `a` from `OTHER`.`T` `x`', $cte);
        $this->assertSame(['tables' => ['OTHER.T', 'other.t'], 'functions' => [], 'with' => []], ViewReads::of(self::HEAD . $inside));
    }

    /** Every place a table name can stand, written by hand: the name must be reported or the answer must be "not sure". @dataProvider hidingPlaces */
    public function testATableIsNeverOverlooked(string $select): void
    {
        $reads = ViewReads::of(self::HEAD . $select);
        $this->assertTrue($reads === null || in_array('b_posts', $reads['tables'], true) || in_array('x.b_posts', $reads['tables'], true), (string) json_encode($reads));
    }

    public function hidingPlaces(): array
    {
        $out = [];
        foreach ([
            'select 1 from `a_posts`,`b_posts`',
            'select 1 from `a_posts` `x`,`b_posts` `y`',
            'select 1 from (`a_posts`,`b_posts`)',
            'select 1 from (`a_posts` `x`,`b_posts` `y`)',
            'select 1 from ((`a_posts`),(`b_posts`))',
            'select 1 from `a_posts` join `a_meta` on 1 = 1,`b_posts`',
            'select 1 from `a_posts` join `a_meta` on (1 = 1) join `b_posts`',
            'select 1 from `a_posts` natural join `b_posts`',
            'select 1 from `a_posts` cross join `b_posts`',
            'select 1 from `a_posts` left outer join `b_posts` using (`ID`)',
            'select 1 from `a_posts` join `a_meta` using (`ID`) join `b_posts`',
            'select 1 from `a_posts` join `a_meta` using (`ID`),`b_posts`',
            'select 1 from `a_posts` use index (`k`),`b_posts`',
            'select 1 from `a_posts` use index for join (`k`) join `b_posts`',
            'select 1 from `a_posts` partition (`p0`) join `b_posts`',
            'select 1 from (((`b_posts`)))',
            'select 1 from ((select 1 from `b_posts`)) `d`',
            'select 1 from (select 1 from (select 1 from `b_posts`) `x`) `y`',
            'select 1 from ((select 1 from `a_posts`) union (select 1 from `b_posts`)) `x`',
            'select 1 from (table `b_posts`) `x`',
            'table `b_posts`',
            '(table `b_posts`)',
            'select 1 from `a_posts` union table `b_posts`',
            'select 1 from (values row(1)) `x` join `b_posts`',
            'select 1 union select 1 from `b_posts`',
            'select 1 from `a_posts` where 1 union select 1 from `b_posts`',
            'select 1 from `a_posts` group by 1 having 1 order by 1 limit 1 union select 1 from `b_posts`',
            'select (select 1 from `b_posts`)',
            'select ((select 1 from `b_posts`))',
            'select ((select 1) union select 1 from `b_posts`)',
            'select f((select 1 from `b_posts`)) from `a_posts`',
            'select 1 from `a_posts` where exists (select 1 from `b_posts`)',
            'select 1 from `a_posts` where 1 in (select 1 from `b_posts`)',
            'select 1 from `a_posts` where 1 = any (select 1 from `b_posts`)',
            'select 1 from `a_posts` where 1 = (select 1 from `b_posts`)',
            'select 1 from `a_posts` order by (select 1 from `b_posts`)',
            'select 1 from `a_posts` group by (select 1 from `b_posts`)',
            'select 1 from `a_posts` limit 1 offset 1 union (select 1 from `b_posts`)',
            'select 1 from `a_posts` join `a_meta` on (select 1 from `b_posts`)',
            'select extract(year from (select 1 from `b_posts`)) from `a_posts`',
            "select trim((select 1 from `b_posts`) from 'x') from `a_posts`",
            "select trim(leading 'x' from 'y') from `b_posts`",
            'select extract(year from `d`),1 from `b_posts`',
            'select group_concat(1 order by (select 1 from `b_posts`)) from `a_posts`',
            'select sum(1) over (partition by (select 1 from `b_posts`)) from `a_posts`',
            'with `q` as (select 1 from `b_posts`) select 1 from `q`',
            'with `q` as (select 1),`r` as (select 1 from `b_posts`) select 1 from `q`',
            'with `q` as (select 1) select 1 from `b_posts`',
            'with `q` (`a`) as (select 1) select 1 from `q` join `b_posts`',
            'with `q` as (with `r` as (select 1 from `b_posts`) select 1 from `r`) select 1 from `q`',
            'select 1 from (with `q` as (select 1 from `b_posts`) select 1 from `q`) `x`',
            'select 1 from lateral (select 1 from `b_posts`) `x`',
            'select 1 from `x`.`b_posts`',
            'select 1 from `x` . `b_posts`',
            'select 1 from `x`.b_posts',
            'select 1 from x.`b_posts`',
            'select 1 from b_posts',
            'select 1 from `a_posts` join b_posts',
            'select 1 from .`b_posts`',
            // a number ends where a name begins, unless the two together can be a name
            'select 1e5from `b_posts`',
            'select 1E5FROM `b_posts`',
            'select 1e+5from `b_posts`',
            'select 1e-5from `b_posts`',
            'select 1.5from `b_posts`',
            'select 1.from `b_posts`',
            'select .5from `b_posts`',
            'select 1.5e3from `b_posts`',
            'select 1.e3from `b_posts`',
            'select .5e-3from `b_posts`',
            'select 1 from `a_posts` where 1e0union select 1 from `b_posts`',
            'select 1 from `a_posts` join `a_meta` on 1.0join `b_posts`',
            'select 1 from `a_posts` where 1 in (1.0,(1.0union select 1 from `b_posts`))',
            'select \\Nfrom `b_posts`',
            "select 1 --\x7f'\n from `b_posts` -- '",
            'select `a_posts`.from from `b_posts`',
            'select `a`.from,`c`.`d` from `b_posts`',
            'select 1 from { oj `a_posts` left outer join `b_posts` on 1 = 1 }',
            'select 1 from `a_posts` full outer join `b_posts`',
            'select 1 from/**/`b_posts`',
            'select 1 /* from `a_posts` */ from `b_posts`',
            'select 1 /*!50000 from `b_posts` */',
            // a server that knows no hints ends the comment inside the name
            'select /*+ INDEX(`p`@`x*/ 1 from b_posts -- `) */ 1',
            'select /*+ INDEX(`p`@`x` `k`, `x*/ 1 from b_posts -- `) */ 1',
            "select /*+ INDEX(`p`@`q` `k`) */ 1 from `b_posts`",
            "select 1 from `a_posts` -- x\n join `b_posts`",
            "select 1 from `a_posts` #\n join `b_posts`",
            'select "`" from `b_posts`',
            "select 'x\\' from `a_posts` ' from `b_posts`",
            "select 'x'' from `a_posts` ' from `b_posts`",
            'select `x`` from ``a_posts` from `b_posts`',
            'select 1 from `a_posts` for system_time as of 1 join `b_posts`',
            'select 1 into @x from `b_posts`',
            'select @x from `b_posts`',
            'select 1 from `a_posts` where 1;select 1 from `b_posts`',
            'select 1 from `a_posts` procedure analyse((select 1 from `b_posts`))',
            'select percentile_cont(1) within group by (select 1 from `b_posts`)',
            'select 1 from `a_posts` within group join `b_posts`',
            "select 1 from `a_posts` where match (`t`) against ((select 1 from `b_posts`) with query expansion)",
            'select 1 from json_table((select 1 from `b_posts`), 1 columns (`x` int path 1)) `j`',
            "select 1 from json_table(concat('[',(select 1 from `b_posts`),']'), '$' columns (`x` int path '$')) `j`",
            "select 1 from json_table('[]', '$' columns (`x` int path '$' default (select 1 from `b_posts`) on empty)) `j`",
            "select 1 from json_table('[]', '$' columns (`x` for ordinality)) `j`,`b_posts`",
            "select 1 from json_table('[]', '$' columns (`x` for ordinality)) `j` join `b_posts`",
            "select 1 from json_table('[]', '$' columns (`x` for ordinality)) as `j` left join `b_posts` on 1 = 1",
            "select 1 from json_table('[]', '$' columns (`x` for ordinality)) `j` where 1 in (select 1 from `b_posts`)",
            "select 1 from json_table('[]', '$' columns (`x` for ordinality)) `j` union select 1 from `b_posts`",
            "select 1 from (json_table('[]', '$' columns (`x` for ordinality)) `j` join (`a_posts`,`b_posts`))",
            "select 1 from json_table('[]', '$' columns (`x` int path '$' null on empty from `b_posts`)) `j`",
            "select 1 from json_table('[]', '$' columns (`x` for ordinality join `b_posts`)) `j`",
            "select 1 from json_table('[]' from `b_posts`) `j`",
            "select json_value('{}', '$' returning char null on empty) from `b_posts`",
            "select json_value('{}', '$' returning char default (select 1 from `b_posts`) on error)",
            'select (1 on empty join `b_posts`)',
            'select 1 from `a_posts` join `a_meta` on (1 on empty) join `b_posts`',
            'select 1 from (values (1)) `x`,`b_posts`',
            'select 1 from (values (1),((select 1 from `b_posts`))) `x`',
            'select 1 from (values row((select 1 from `b_posts`))) `x`',
            'select 1 from (values (1) union select 1 from `b_posts`) `x`',
            'select 1 from ((values (1)) union (select 1 from `b_posts`)) `x`',
            'select 1 from (values (1) from `b_posts`) `x`',
            'select 1 from (values (1) order by (select 1 from `b_posts`)) `x`',
            'select 1 from lateral (values row((select 1 from `b_posts`))) `x`',
            'values ((select 1 from `b_posts`))',
            'values (1) union select 1 from `b_posts`',
            'values row(1) union all (values row((select 1 from `b_posts`)))',
            'with `q` as (values ((select 1 from `b_posts`))) select 1 from `q`',
            'with `q` as (values (1)) select 1 from `b_posts`',
            'with `q` as (select 1) values ((select 1 from `b_posts`))',
            'select (values row((select 1 from `b_posts`)))',
            'select 1 from `a_posts` where 1 in (values row(1) union select 1 from `b_posts`)',
            'select 1 from (select 1 from `b_posts` for update) `x`',
            'select 1 from (select 1 from `a_posts` for update) `x`,`b_posts`',
            '(select 1 from `a_posts` for update) union select 1 from `b_posts`',
            'select 1 from `a_posts` for update union select 1 from `b_posts`',
            'select 1 from `a_posts` for update,`b_posts`',
            'select 1 from `a_posts` for update join `b_posts`',
            'select 1 from `a_posts` for update skip locked join `b_posts`',
            'select 1 from `a_posts` for update of `a_posts` join `b_posts`',
            'select 1 from `a_posts` for join `b_posts`',
            'select 1 from `a_posts` lock in share mode,`b_posts`',
            'select 1 from `a_posts` lock in share mode where 1 in (select 1 from `b_posts`)',
            'select 1 from (`a_posts` for update,`b_posts`)',
            'select 1 from (values (1)) `x` (`a` join `b_posts`)',
            'select 1 from (values (1)) `x` (select 1 from `b_posts`)',
            'select 1 from `a_posts` join `a_meta` using (select 1 from `b_posts`)',
            'with `q` (select 1 from `b_posts`) as (values (1)) select 1 from `q`',
            // a server without window functions takes the word for a name
            'select 1 from `a_posts` window,`b_posts`',
            'select 1 from `a_posts` join `a_meta` on window,`b_posts`',
            'select 1 from ((select 1) window,`b_posts`) `x`',
        ] as $s) {
            $out[$s] = [$s];
            $out[strtoupper($s) . ' (upper)'] = [preg_replace_callback('/\b[a-z]+\b(?![`_])/', function (array $m): string { return strtoupper($m[0]); }, $s) ?? $s];
            $out[$s . ' (spread out)'] = [str_replace(' ', "\n\t ", $s)];
        }
        return $out;
    }

    /** @dataProvider notSure */
    public function testAnythingElseIsNotSure(string $sql): void
    {
        $this->assertNull(ViewReads::of($sql));
    }

    public function notSure(): array
    {
        $h = self::HEAD;
        $bad = [
            'definer' => 'CREATE ALGORITHM=UNDEFINED DEFINER=`root`@`localhost` SQL SECURITY DEFINER VIEW `a_v` AS select 1 AS `a`',
            'not a view' => 'CREATE TABLE `a_v` (`id` int)',
            'empty select' => $h,
        ];
        foreach ([
            "select load_file('/etc/passwd') AS `x`",
            'select sleep(100) AS `x` from `a_posts`',
            "select benchmark(100000000,md5('x')) AS `x`",
            "select get_lock('dosya_job_x',10) AS `x`",
            'select nextval(`x`.`b_seq`) AS `n`',
            'select lastval(`x`.`b_seq`) AS `n`',
            'select setval(`x`.`b_seq`,100) AS `n`',
            'select next value for b_seq AS `n`',
            'select previous value for b_seq AS `n`',
            "select 1 into outfile '/tmp/x' from `a_posts`",
            'select 1 from `a_posts`)',
            'select (1 from `a_posts`',
            'select 1 from',
            'select 1 from `a_posts` join',
            'select 1 from `a_posts` `x` `y`',
            'select 1 from (select 1)',
            'select 1 from `a_posts` with something',
            'select 1 from `a_posts` with check option from `a_meta`',
            'select 1 select 2',
            'select 1 on empty from `a_posts`',
            'select (1 on 1) from `a_posts`',
            'select (1 for 1) from `a_posts`',
            'select 1 from `a_posts` for',
            'select 1 from `a_posts` for share',
            'select 1 from `a_posts` for update of `a_posts`',
            'select 1 from `a_posts` for update nowait',
            'select 1 from `a_posts` for update wait 5',
            'select 1 from `a_posts` for update skip',
            'select 1 from `a_posts` for update for update',
            'select 1 from `a_posts` for update with rollup',
            'select 1 from `a_posts` lock in',
            'select 1 from `a_posts` lock in share mode where 1',
            'select 1 from (`a_posts` for update)',
            'select 1 from `a_posts` for system_time all',
            'values',
            'select 1 from (values (1))',
            'select 1 from (values',
            'select 1 from (',
            'select 1 from json_table',
            'select 1 from json_table(',
            "select 1 from json_table('[]', '$' columns (`x` for ordinality))",
            "select 1 from json_table('[]', '$' columns (`x` for ordinality)) j",
            // only the index hints MySQL prints, and only where it prints them
            "select /*+ SET_VAR(sql_mode='ANSI_QUOTES') */ 1 from `a_posts`",
            'select /*+ MAX_EXECUTION_TIME(1000) */ 1 from `a_posts`',
            'select /*+ INDEX(p PRIMARY) */ 1 from `a_posts` `p`',
            'select /*+ INDEX(`p`@`q` `k`) x */ 1 from `a_posts` `p`',
            'select /*+ INDEX(`p`@`q` `k`)*/ 1 from `a_posts` `p`',
            'select /*+ */ 1 from `a_posts` `p`',
            'select /* INDEX(`p`@`q` `k`) */ 1 from `a_posts` `p`',
            'select 1 /*+ INDEX(`p`@`q` `k`) */ from `a_posts` `p`',
            'select 1 from /*+ INDEX(`p`@`q` `k`) */ `a_posts` `p`',
            'select `select` /*+ INDEX(`p`@`q` `k`) */ from `a_posts` `p`',
            'select ?',
            'select `x',
            "select 'x",
        ] as $s) {
            $bad[$s] = $h . $s;
        }
        return array_map(function (string $s): array { return [$s]; }, $bad);
    }

    public function testALongViewIsReadInOnePass(): void
    {
        $sql = self::HEAD . 'select ' . implode(',', array_map(function (int $i): string { return "ifnull(`a_posts`.`c$i`,concat('x',`a_posts`.`d$i`)) AS `c$i`"; }, range(1, 5000))) . ' from `a_posts`';
        $t = microtime(true);
        $this->assertSame(['a_posts'], ViewReads::of($sql)['tables']);
        $this->assertLessThan(2.0, microtime(true) - $t);
    }
}
