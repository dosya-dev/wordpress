<?php
namespace Dosya\Backup\Tests\integration\Jobs;

use Dosya\Backup\Db\DbException;
use Dosya\Backup\Jobs\JobStore;
use Dosya\Backup\Tests\integration\DbTestCase;
use Dosya\Backup\Tests\integration\Support\WatchedDb;

final class JobStoreTest extends DbTestCase
{
    public function testMarkNotifiedIsOnceOnly(): void
    {
        $jobs = new JobStore($this->db);
        $jobs->install();
        $id = $jobs->create('backup', []);
        $this->assertNull($jobs->get($id)['notified_at']);
        $this->assertTrue($jobs->markNotified($id, 1760000000));
        $this->assertFalse($jobs->markNotified($id, 1760000001));
        $this->assertSame(1760000000, $jobs->get($id)['notified_at']);
    }

    private function rowCount(): int
    {
        return (int) $this->db->value('SELECT COUNT(*) FROM ' . $this->db->ident($this->prefix . 'dosya_jobs'));
    }

    public function testStartsNothingWhileAJobRuns(): void
    {
        $jobs = new JobStore($this->db);
        $jobs->install();
        $id = $jobs->createIfIdle('backup', ['n' => 1]);
        $this->assertNotNull($id);
        $this->assertSame(['backup', 'queued', ['n' => 1]], [$jobs->get($id)['kind'], $jobs->get($id)['state'], $jobs->get($id)['cursor']]);
        $this->assertNull($jobs->createIfIdle('restore', []));
        $jobs->save($id, 'done', [], null, null);
        $this->assertNotNull($jobs->createIfIdle('restore', []));
        $this->assertSame(2, $this->rowCount());
    }

    public function testOfTwoStartsAtTheSameMomentOnlyOneMakesAJob(): void
    {
        $jobs = new JobStore($this->db);
        $jobs->install();
        $other = null;
        // the second request arrives after the first one has looked for a running job and before it has made its own
        $first = new WatchedDb($this->connect($this->prefix), function (string $sql) use ($jobs, &$other): ?array {
            if (strncmp($sql, 'INSERT INTO', 11) === 0) {
                $other = [$jobs->createIfIdle('restore', [], 0)];
            }
            return null;
        });
        $this->assertNotNull((new JobStore($first))->createIfIdle('restore', []));
        $this->assertSame([null], $other);
        $this->assertSame(1, $this->rowCount());
        $this->assertNull($jobs->createIfIdle('restore', [], 0), 'the lock is free again: now the running job is the reason');
        $jobs->cancel($jobs->active()['id']);
        $this->assertNotNull($jobs->createIfIdle('restore', [], 0));
    }

    /** @dataProvider hostsWithoutLocks */
    public function testAHostWithoutNamedLocksStillMakesBackups(callable $answer): void
    {
        $db = new WatchedDb($this->db, function (string $sql) use ($answer): ?array { return strpos($sql, '_LOCK(') === false ? null : [$answer()]; });
        $jobs = new JobStore($db);
        $jobs->install();
        $this->assertNotNull($jobs->createIfIdle('backup', []));
        $this->assertNull($jobs->createIfIdle('backup', []));
    }

    public static function hostsWithoutLocks(): array
    {
        return [
            'refused' => [function (): void { throw new DbException('execute command denied to user for routine GET_LOCK'); }],
            'no answer' => [function () { return null; }],
        ];
    }

    public function testCancelLeavesAJobAloneInTheStatesItIsToldTo(): void
    {
        $jobs = new JobStore($this->db);
        $jobs->install();
        $id = $jobs->create('restore', []);
        $jobs->save($id, 'files_move', ['n' => 1], null, null);
        $this->assertFalse($jobs->cancel($id, ['db_swap', 'files_move']));
        $this->assertSame('files_move', $jobs->get($id)['state']);
        $this->assertTrue($jobs->cancel($id, ['db_swap']));
        $this->assertSame('cancelled', $jobs->get($id)['state']);
        $this->assertFalse($jobs->cancel($id));
    }

    public function testKnowsWhichEndedJobsNobodyCleanedUpAfter(): void
    {
        $jobs = new JobStore($this->db);
        $jobs->install();
        $ids = [];
        foreach (['running', 'done', 'skipped', 'failed', 'cancelled'] as $i => $state) {
            // the note is the user's own text, quotes and all
            $ids[$state] = $jobs->create('backup', ['note' => '"cleaned":true', 'progress' => ['phase' => 'archive']]);
            $jobs->save($ids[$state], $state, $jobs->get($ids[$state])['cursor'], $state === 'failed' ? 'boom' : null, $state === 'done' ? ['size' => 1] : null);
            $this->db->exec('UPDATE ' . $this->db->ident($this->prefix . 'dosya_jobs') . ' SET created_at = ' . (100 + $i) . ', updated_at = 200 WHERE id = ' . $this->db->quote($ids[$state]));
        }
        $this->assertSame([$ids['cancelled'] => 200, $ids['failed'] => 200], $jobs->allLeftBehind(20));
        $this->assertSame([$ids['cancelled'] => 200], $jobs->allLeftBehind(1));
        foreach ($ids as $state => $id) {
            $this->assertSame(in_array($state, ['failed', 'cancelled'], true), JobStore::leftBehind($jobs->get($id)), $state);
        }

        foreach ($ids as $id) {
            $jobs->markCleaned($jobs->get($id));
        }
        $this->assertSame([], $jobs->allLeftBehind(20));
        $failed = $jobs->get($ids['failed']);
        $this->assertFalse(JobStore::leftBehind($failed));
        $this->assertSame(['cleaned' => true, 'note' => '"cleaned":true', 'progress' => ['phase' => 'archive']], $failed['cursor']);
        $this->assertSame(['failed', 'boom', 200], [$failed['state'], $failed['error'], $failed['updated_at']]);
        foreach (['running', 'done', 'skipped'] as $state) {
            $this->assertArrayNotHasKey('cleaned', $jobs->get($ids[$state])['cursor'], $state);
        }
    }

    public function testKnowsWhetherAnotherRestoreRuns(): void
    {
        $jobs = new JobStore($this->db);
        $jobs->install();
        $mine = $jobs->create('restore', []);
        $jobs->create('backup', []);
        $this->assertFalse($jobs->otherRestoreRuns($mine));
        $other = $jobs->create('restore', []);
        $this->assertTrue($jobs->otherRestoreRuns($mine));
        $jobs->cancel($other);
        $this->assertFalse($jobs->otherRestoreRuns($mine));
        $this->assertTrue($jobs->otherRestoreRuns($other));
    }

    public function testInstallAddsColumnToExistingTableAndBackfillsEndedJobs(): void
    {
        $table = $this->db->ident($this->prefix . 'dosya_jobs');
        $this->db->exec('CREATE TABLE ' . $table . ' (
            id CHAR(32) NOT NULL PRIMARY KEY, kind VARCHAR(16) NOT NULL, state VARCHAR(24) NOT NULL,
            cursor_json LONGTEXT NOT NULL, error TEXT NULL, result_json LONGTEXT NULL,
            created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL, KEY kind_created (kind, created_at)
        ) DEFAULT CHARSET=utf8mb4');
        $this->db->exec('INSERT INTO ' . $table . " (id, kind, state, cursor_json, created_at, updated_at) VALUES ('" . str_repeat('a', 32) . "', 'backup', 'failed', '{}', 100, 200)");
        $this->assertSame([], $this->db->rows('SHOW COLUMNS FROM ' . $table . " LIKE 'notified_at'"));
        $jobs = new JobStore($this->db);
        $jobs->install();
        $this->assertCount(1, $this->db->rows('SHOW COLUMNS FROM ' . $table . " LIKE 'notified_at'"));
        $jobs->install();
        $this->assertSame(200, $jobs->get(str_repeat('a', 32))['notified_at']);
        $this->assertFalse($jobs->markNotified(str_repeat('a', 32), 300));
    }
}
