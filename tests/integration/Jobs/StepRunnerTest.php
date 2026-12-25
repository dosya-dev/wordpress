<?php
namespace Dosya\Backup\Tests\integration\Jobs;

use Dosya\Backup\Db\MysqliDb;
use Dosya\Backup\Jobs\Abortable;
use Dosya\Backup\Jobs\JobStore;
use Dosya\Backup\Jobs\Steppable;
use Dosya\Backup\Jobs\StepRunner;
use Dosya\Backup\Support\Budget;
use Dosya\Backup\Tests\integration\DbTestCase;

final class StepRunnerTest extends DbTestCase
{
    private function counter(): Steppable
    {
        return new class implements Steppable {
            public function step(string $state, array $c, Budget $b): array
            {
                $c['n'] = ($c['n'] ?? 0) + 1;
                if ($c['n'] === 2 && !empty($c['explode'])) {
                    throw new \RuntimeException('boom');
                }
                return ['state' => $c['n'] >= 3 ? 'done' : 'running', 'cursor' => $c, 'result' => $c['n'] >= 3 ? ['ok' => true] : null];
            }
        };
    }

    public function testRunsStepsUntilDone(): void
    {
        $jobs = new JobStore($this->db);
        $jobs->install();
        $id = $jobs->create('backup', []);
        $runner = new StepRunner($this->db, $jobs, function (): Steppable { return $this->counter(); });
        $this->assertSame('running', $runner->step($id, Budget::unlimited())['state']);
        $this->assertSame('running', $runner->step($id, Budget::unlimited())['state']);
        $last = $runner->step($id, Budget::unlimited());
        $this->assertSame('done', $last['state']);
        $this->assertSame(['ok' => true], $last['result']);
        $this->assertSame('done', $runner->step($id, Budget::unlimited())['state']);
    }

    public function testExceptionsFailTheJobWithTheMessage(): void
    {
        $jobs = new JobStore($this->db);
        $jobs->install();
        $id = $jobs->create('backup', ['explode' => true]);
        $runner = new StepRunner($this->db, $jobs, function (): Steppable { return $this->counter(); });
        $runner->step($id, Budget::unlimited());
        $r = $runner->step($id, Budget::unlimited());
        $this->assertSame('failed', $r['state']);
        $this->assertSame('boom', $r['error']);
    }

    public function testAJobLockedByAnotherConnectionIsBusy(): void
    {
        $jobs = new JobStore($this->db);
        $jobs->install();
        $id = $jobs->create('backup', []);
        $other = $this->otherConnection();
        $other->value("SELECT GET_LOCK('dosya_job_$id', 0)");
        $runner = new StepRunner($this->db, $jobs, function (): Steppable { return $this->counter(); });
        $this->assertSame('busy', $runner->step($id, Budget::unlimited())['state']);
        $other->value("SELECT RELEASE_LOCK('dosya_job_$id')");
        $this->assertSame('running', $runner->step($id, Budget::unlimited())['state']);
    }

    public function testCancelStopsANonTerminalJob(): void
    {
        $jobs = new JobStore($this->db);
        $jobs->install();
        $id = $jobs->create('backup', []);
        $this->assertTrue($jobs->cancel($id));
        $runner = new StepRunner($this->db, $jobs, function (): Steppable { return $this->counter(); });
        $this->assertSame('cancelled', $runner->step($id, Budget::unlimited())['state']);
        $this->assertFalse($jobs->cancel($id));
    }

    public function testACancelDuringAStepIsNotOverwritten(): void
    {
        $jobs = new JobStore($this->db);
        $jobs->install();
        $id = $jobs->create('backup', []);
        $runner = new StepRunner($this->db, $jobs, function () use ($jobs, $id): Steppable {
            return new class($jobs, $id) implements Steppable {
                private JobStore $jobs;
                private string $id;
                public function __construct(JobStore $jobs, string $id)
                {
                    $this->jobs = $jobs;
                    $this->id = $id;
                }
                public function step(string $state, array $c, Budget $b): array
                {
                    $this->jobs->cancel($this->id);
                    return ['state' => 'running', 'cursor' => $c];
                }
            };
        });
        $this->assertSame('cancelled', $runner->step($id, Budget::unlimited())['state']);
        $this->assertSame('cancelled', $jobs->get($id)['state']);
    }

    public function testAnUnencodableCursorFailsTheJobInsteadOfWedgingIt(): void
    {
        $jobs = new JobStore($this->db);
        $jobs->install();
        $id = $jobs->create('backup', []);
        $bad = new class implements Steppable {
            public function step(string $state, array $c, Budget $b): array
            {
                return ['state' => 'running', 'cursor' => ['w' => "caf\xE9", 'progress' => ['phase' => 'archive']]];
            }
        };
        $runner = new StepRunner($this->db, $jobs, function () use ($bad): Steppable { return $bad; });
        $r = $runner->step($id, Budget::unlimited());
        $this->assertSame('failed', $r['state']);
        $this->assertSame(['phase' => 'archive'], $r['progress']);
        $this->assertNotSame('', (string) $r['error']);
    }

    /**
     * A job that notes what it is asked to remove. $step does the step; abort() fails as often as $failures says.
     *
     * @param \ArrayObject<int,array> $aborted
     */
    private function abortable(callable $step, \ArrayObject $aborted, int $failures = 0): Abortable
    {
        return new class($step, $aborted, $failures) implements Abortable {
            /** @var callable */
            private $step;
            private \ArrayObject $aborted;
            private int $failures;
            public function __construct(callable $step, \ArrayObject $aborted, int $failures)
            {
                $this->step = $step;
                $this->aborted = $aborted;
                $this->failures = $failures;
            }
            public function step(string $state, array $c, Budget $b): array { return ($this->step)($state, $c); }
            public function abort(array $cursor): void
            {
                $this->aborted->append($cursor);
                if (count($this->aborted) <= $this->failures) {
                    throw new \RuntimeException('Cannot remove it');
                }
            }
            public static function committed(): array { return ['replacing']; }
        };
    }

    /** @return array{0:JobStore,1:StepRunner,2:string} */
    private function start(Steppable $job, array $cursor = []): array
    {
        $jobs = new JobStore($this->db);
        $jobs->install();
        return [$jobs, new StepRunner($this->db, $jobs, function () use ($job): Steppable { return $job; }), $jobs->create('backup', $cursor)];
    }

    private function otherConnection(): MysqliDb
    {
        return $this->connect($this->prefix);
    }

    public function testAFailedJobIsCleanedUpOnceWithTheCursorItEndedWith(): void
    {
        $aborted = new \ArrayObject();
        [$jobs, $runner, $id] = $this->start($this->abortable(function (string $s, array $c): array {
            return ['state' => 'failed', 'cursor' => $c + ['made' => 'x'], 'error' => 'no space'];
        }, $aborted), ['n' => 1]);
        $r = $runner->step($id, Budget::unlimited());
        $this->assertSame(['failed', 'no space'], [$r['state'], $r['error']]);
        $this->assertSame([['n' => 1, 'made' => 'x']], $aborted->getArrayCopy());
        $this->assertSame('failed', $runner->step($id, Budget::unlimited())['state']);
        $this->assertFalse($runner->cancel($id));
        $this->assertTrue($runner->settle());
        $this->assertCount(1, $aborted);
        $this->assertSame(['cleaned' => true, 'n' => 1, 'made' => 'x'], $jobs->get($id)['cursor']);
    }

    public function testAJobThatEndsWellIsNeverCleanedUp(): void
    {
        $aborted = new \ArrayObject();
        foreach (['done', 'skipped'] as $end) {
            [, $runner, $id] = $this->start($this->abortable(function (string $s, array $c) use ($end): array { return ['state' => $end, 'cursor' => $c]; }, $aborted));
            $this->assertSame($end, $runner->step($id, Budget::unlimited())['state']);
            $this->assertSame($end, $runner->step($id, Budget::unlimited())['state']);
            $this->assertFalse($runner->cancel($id));
            $this->assertTrue($runner->settle());
        }
        $this->assertCount(0, $aborted);
    }

    public function testACancelDuringAStepRemovesWhatThatStepMade(): void
    {
        $aborted = new \ArrayObject();
        $cancel = null;
        [$jobs, $runner, $id] = $this->start($this->abortable(function (string $s, array $c) use (&$cancel): array {
            $cancel();
            return ['state' => 'running', 'cursor' => ['made' => 'just now']];
        }, $aborted));
        $cancel = function () use ($jobs, $id): void { $jobs->cancel($id); };
        $this->assertSame('cancelled', $runner->step($id, Budget::unlimited())['state']);
        $this->assertSame([['made' => 'just now']], $aborted->getArrayCopy());
    }

    public function testACleanUpThatFailsIsTriedAgainAndTheJobKeepsItsOwnError(): void
    {
        $aborted = new \ArrayObject();
        [$jobs, $runner, $id] = $this->start($this->abortable(function (): array { throw new \RuntimeException('boom'); }, $aborted, 2), ['made' => 'x']);
        $r = $runner->step($id, Budget::unlimited());
        $this->assertSame(['failed', 'boom'], [$r['state'], $r['error']]);
        $this->assertArrayNotHasKey('cleaned', $jobs->get($id)['cursor']);
        $this->assertSame('boom', $runner->step($id, Budget::unlimited())['error']);
        $this->assertArrayNotHasKey('cleaned', $jobs->get($id)['cursor']);
        $this->assertTrue($runner->settle());
        $this->assertTrue($jobs->get($id)['cursor']['cleaned']);
        $this->assertSame('boom', $jobs->get($id)['error']);
        $runner->step($id, Budget::unlimited());
        $this->assertSame([['made' => 'x'], ['made' => 'x'], ['made' => 'x']], $aborted->getArrayCopy());
    }

    /** What the job knew before the step that broke its cursor is what a later clean-up goes by. */
    public function testAnUnencodableCursorKeepsWhatWasKnownBefore(): void
    {
        $aborted = new \ArrayObject();
        [$jobs, $runner, $id] = $this->start($this->abortable(function (): array {
            return ['state' => 'running', 'cursor' => ['w' => "caf\xE9", 'progress' => ['phase' => 'archive']]];
        }, $aborted, 1), ['id' => 'folder', 'progress' => ['phase' => 'queued']]);
        $this->assertSame('failed', $runner->step($id, Budget::unlimited())['state']);
        $this->assertSame(['progress' => ['phase' => 'archive'], 'id' => 'folder'], $jobs->get($id)['cursor']);
        $runner->step($id, Budget::unlimited());
        $this->assertSame('folder', $aborted[1]['id']);
    }

    public function testAJobWithNothingToRemoveCanBeCancelled(): void
    {
        [$jobs, $runner, $id] = $this->start($this->counter());
        $runner->step($id, Budget::unlimited());
        $this->assertTrue($runner->cancel($id));
        $this->assertSame('cancelled', $runner->step($id, Budget::unlimited())['state']);
        $this->assertSame(['cleaned' => true, 'n' => 1], $jobs->get($id)['cursor']);
        $this->assertFalse($runner->cancel($id));
    }

    public function testAJobThatIsReplacingTheSiteIsOnlyEndedByForce(): void
    {
        $aborted = new \ArrayObject();
        [$jobs, $runner, $id] = $this->start($this->abortable(function (string $s, array $c): array { return ['state' => 'replacing', 'cursor' => $c]; }, $aborted));
        $runner->step($id, Budget::unlimited());
        try {
            $runner->cancel($id);
            $this->fail('cancelled');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('wp dosya cancel ' . $id . ' --force', $e->getMessage());
        }
        $this->assertSame('replacing', $jobs->get($id)['state']);
        $this->assertCount(0, $aborted);
        $this->assertTrue($runner->cancel($id, true));
        $this->assertSame('cancelled', $jobs->get($id)['state']);
        $this->assertCount(1, $aborted);
    }

    /** Without a way to end it no other job could ever start. */
    public function testAJobThatCannotEvenBeMadeIsEndedByForce(): void
    {
        $jobs = new JobStore($this->db);
        $jobs->install();
        $id = $jobs->create('backup', []);
        $runner = new StepRunner($this->db, $jobs, function (): Steppable { throw new \RuntimeException('Unknown job kind'); });
        $this->assertTrue($runner->cancel($id, true));
        $this->assertSame('cancelled', $jobs->get($id)['state']);
        $this->assertTrue($runner->settle());
        $this->assertNull($jobs->active());
    }

    /** The page and the scheduler would otherwise wait for a job that has ended. */
    public function testAnEndedJobIsNotBusyWhileItIsCleanedUp(): void
    {
        [$jobs, $runner, $id] = $this->start($this->counter());
        $jobs->cancel($id);
        $other = $this->otherConnection();
        $other->value("SELECT GET_LOCK('dosya_job_$id', 0)");
        $this->assertSame('cancelled', $runner->step($id, Budget::unlimited())['state']);
        $this->assertFalse($runner->settle());
        $other->value("SELECT RELEASE_LOCK('dosya_job_$id')");
        $this->assertTrue($runner->settle());
        $this->assertTrue($jobs->get($id)['cursor']['cleaned']);
    }

    /** A host that went down without closing its connection: the server can hold on to the lock for hours. */
    public function testALockNobodyGivesBackDoesNotBlockTheNextJobForLong(): void
    {
        $aborted = new \ArrayObject();
        [$jobs, $runner, $id] = $this->start($this->abortable(function (): array { return []; }, $aborted));
        $jobs->cancel($id);
        $other = $this->otherConnection();
        $other->value("SELECT GET_LOCK('dosya_job_$id', 0)");
        $this->assertFalse($runner->settle(), 'a step may still run');
        $this->db->exec('UPDATE ' . $this->db->ident($this->prefix . 'dosya_jobs') . ' SET updated_at = ' . (time() - 901) . " WHERE id = '$id'");
        $this->assertTrue($runner->settle());
        $this->assertCount(0, $aborted);
        $other->value("SELECT RELEASE_LOCK('dosya_job_$id')");
        $this->assertTrue($runner->settle());
        $this->assertCount(1, $aborted, 'and it is still seen to once the lock is free');
    }

    /** One damaged row must not keep the site from ever being backed up again, nor the other rows from being seen to. */
    public function testARowNobodyCanReadDoesNotBlockTheNextJob(): void
    {
        $aborted = new \ArrayObject();
        [$jobs, $runner, $id] = $this->start($this->abortable(function (): array { return []; }, $aborted), ['made' => 'x']);
        $jobs->cancel($id);
        $damaged = $jobs->create('backup', []);
        $jobs->cancel($damaged);
        $this->db->exec('UPDATE ' . $this->db->ident($this->prefix . 'dosya_jobs') . " SET cursor_json = '{\"made\":' WHERE id = '$damaged'");
        $this->assertTrue($runner->settle());
        $this->assertSame([['made' => 'x']], $aborted->getArrayCopy());
        $this->assertSame('1', (string) $this->db->value("SELECT IS_FREE_LOCK('dosya_job_$damaged')"));
    }

    public function testNonUtf8ExceptionTextIsStored(): void
    {
        $jobs = new JobStore($this->db);
        $jobs->install();
        $id = $jobs->create('backup', []);
        $bad = new class implements Steppable {
            public function step(string $state, array $c, Budget $b): array
            {
                throw new \RuntimeException("Cannot write caf\xE9.txt");
            }
        };
        $runner = new StepRunner($this->db, $jobs, function () use ($bad): Steppable { return $bad; });
        $r = $runner->step($id, Budget::unlimited());
        $this->assertSame('failed', $r['state']);
        $this->assertSame('Cannot write caf?.txt', $r['error']);
    }
}
