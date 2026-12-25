<?php
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are plain text and are escaped where they are displayed (JSON, WP-CLI).
namespace Dosya\Backup\Jobs;

use Dosya\Backup\Db\Db;
use Dosya\Backup\Support\Budget;
use Dosya\Backup\Support\Text;

final class StepRunner
{
    public const TERMINAL = ['done', 'failed', 'skipped', 'cancelled'];
    /** Seconds after which no step runs any more. Who still holds its lock then is a connection the server did not see break. */
    private const STEP_ENDS = 900;

    private Db $db;
    private JobStore $jobs;
    /** @var callable */
    private $factory;
    /** @var callable */
    private $around;

    /** @param callable|null $around runs what it is given, with the session of the database set up for it (MysqliConnection::during) */
    public function __construct(Db $db, JobStore $jobs, callable $factory, ?callable $around = null)
    {
        $this->around = $around ?? static function (callable $body) { return $body(); };
        $this->db = $db;
        $this->jobs = $jobs;
        $this->factory = $factory;
    }

    public static function isTerminal(string $state): bool
    {
        return in_array($state, self::TERMINAL, true);
    }

    public function step(string $jobId, Budget $budget): array
    {
        return ($this->around)(function () use ($jobId, $budget) { return $this->doStep($jobId, $budget); });
    }

    private function doStep(string $jobId, Budget $budget): array
    {
        $job = $this->jobs->get($jobId);
        if ($job === null) {
            throw new \InvalidArgumentException('Unknown job');
        }
        $ended = self::isTerminal($job['state']);
        if ($ended && !JobStore::leftBehind($job)) {
            return $this->status($job);
        }
        if (!$this->lock($jobId, 0)) {
            // whoever holds a job that has ended is cleaning up after it
            return $ended ? $this->status($job)
                : ['id' => $jobId, 'state' => 'busy', 'progress' => $job['cursor']['progress'] ?? null, 'error' => null, 'result' => null];
        }
        try {
            $job = $this->jobs->get($jobId);
            if (self::isTerminal($job['state'])) {
                $this->cleanUp($job, $job['cursor']);
                return $this->status($job);
            }
            try {
                $r = ($this->factory)($job)->step($job['state'], $job['cursor'], $budget);
            } catch (\Throwable $e) {
                $r = ['state' => 'failed', 'cursor' => $job['cursor'], 'error' => Text::utf8($e->getMessage())];
            }
            try {
                $this->jobs->save($jobId, $r['state'], $r['cursor'], $r['error'] ?? null, $r['result'] ?? null);
            } catch (\Throwable $e) {
                // an un-encodable cursor (for example invalid UTF-8) must not wedge the job: fail it with what can be stored
                $this->jobs->save($jobId, 'failed', ['progress' => $r['cursor']['progress'] ?? ($job['cursor']['progress'] ?? null)] + $job['cursor'],
                    Text::utf8($e->getMessage()), null);
            }
            $job = $this->jobs->get($jobId);
            // it failed just now, or was cancelled while the step ran: the step's own cursor knows best what there is to remove
            $this->cleanUp($job, $r['cursor']);
            return $this->status($job);
        } finally {
            $this->unlock($jobId);
        }
    }

    /**
     * Cancels a job and cleans up after it. A step that is running right now finds its job cancelled when it saves, and
     * cleans up then.
     *
     * @param bool $force end a job that is stuck while it changes the site too, which leaves the site half changed
     * @param int $wait seconds to wait for a running step
     * @return bool false when the job had ended before
     * @throws \RuntimeException when the job is already changing the site and can only finish
     */
    public function cancel(string $jobId, bool $force = false, int $wait = 5): bool
    {
        return ($this->around)(function () use ($jobId, $force, $wait) { return $this->doCancel($jobId, $force, $wait); });
    }

    private function doCancel(string $jobId, bool $force, int $wait): bool
    {
        $job = $this->jobs->get($jobId);
        if ($job === null) {
            return false;
        }
        $committed = [];
        if (!$force) {
            $steppable = ($this->factory)($job);
            $committed = $steppable instanceof Abortable ? $steppable::committed() : [];
        }
        $cancelled = $this->jobs->cancel($jobId, $committed);
        if (!$cancelled && !self::isTerminal($this->jobs->get($jobId)['state'])) {
            throw new \RuntimeException('This restore is already replacing the files and tables of the site, and stopping now would leave the site half restored.'
                . ' Open the dosya Backup page to let it finish. Only if it is stuck, run: wp dosya cancel ' . $jobId . ' --force');
        }
        if ($this->lock($jobId, $wait)) {
            try {
                $job = $this->jobs->get($jobId);
                $this->cleanUp($job, $job['cursor']);
            } finally {
                $this->unlock($jobId);
            }
        }
        return $cancelled;
    }

    /**
     * Cleans up after ended jobs nobody has cleaned up after: the request that cancelled one died on the way, or an
     * earlier version ended it. Called before a job starts.
     *
     * @return bool false while a step of such a job still runs: a new job would meet it in the same tables
     */
    public function settle(): bool
    {
        return ($this->around)(function () { return $this->doSettle(); });
    }

    private function doSettle(): bool
    {
        foreach ($this->jobs->allLeftBehind(20) as $id => $ended) {
            if (!$this->lock($id, 0)) {
                if ($ended > time() - self::STEP_ENDS) {
                    return false;
                }
                continue;
            }
            try {
                $job = $this->jobs->get($id);
                if ($job !== null) {
                    $this->cleanUp($job, $job['cursor']);
                }
            } catch (\Throwable $ignored) {
                // a row nobody can read must not keep every new job from starting
            } finally {
                $this->unlock($id);
            }
        }
        return true;
    }

    /**
     * Called with the job's lock held. A clean-up that fails is not noted as done, so the next step, cancel or start
     * tries again. The staged tables are named after the live ones, so a restore that runs now may be using them.
     */
    private function cleanUp(array $job, array $cursor): void
    {
        if (!JobStore::leftBehind($job) || $this->jobs->otherRestoreRuns($job['id'])) {
            return;
        }
        try {
            $steppable = ($this->factory)($job);
            if ($steppable instanceof Abortable) {
                $steppable->abort($cursor);
            }
            $this->jobs->markCleaned($job);
        } catch (\Throwable $ignored) {
            // the job's own error is what the user needs to see
        }
    }

    private function lock(string $jobId, int $wait): bool
    {
        return (int) $this->db->value('SELECT GET_LOCK(' . $this->db->quote('dosya_job_' . $jobId) . ', ' . $wait . ')') === 1;
    }

    private function unlock(string $jobId): void
    {
        $this->db->value('SELECT RELEASE_LOCK(' . $this->db->quote('dosya_job_' . $jobId) . ')');
    }

    private function status(array $job): array
    {
        return ['id' => $job['id'], 'state' => $job['state'], 'progress' => $job['cursor']['progress'] ?? null,
            'error' => $job['error'], 'result' => $job['result']];
    }
}
