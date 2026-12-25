<?php
namespace Dosya\Backup\Jobs;

/** A job that cleans up after itself when it is cancelled or fails. */
interface Abortable extends Steppable
{
    /**
     * Removes what the job made on the way to its result. Only for a job that is saved as cancelled or failed: one that
     * can still go on needs all of it. Called again after a try that did not get to its end, so finding nothing left to
     * remove is fine.
     */
    public function abort(array $cursor): void;

    /**
     * The states in which the job is already changing the live site. It can only go on from there: ended half way, it
     * would leave the site half changed.
     *
     * @return string[]
     */
    public static function committed(): array;
}
