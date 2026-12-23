<?php

namespace Kalakotra\WebCronjob\Service;

use Kalakotra\WebCronjob\Model\CronJob;
use Kalakotra\WebCronjob\Model\CronRun;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDatetime;
use Throwable;

/** Decides what has to start and makes sure that no job runs twice at the same time. */
class Scheduler
{
    use Configurable;
    use Injectable;

    /** Jobs that may run at the same time. Shared hosting usually limits processes. */
    private static int $max_parallel = 3;

    /** Log entries to keep per job */
    private static int $keep_runs = 100;

    /** Seconds without a sign of life after which a running job counts as dead */
    private static int $stale_after = 300;

    /** Seconds a background process may need to start */
    private static int $start_timeout = 120;

    /** Starts everything that is due. Called once per minute. */
    public function tick(): TickResult
    {
        $result = new TickResult();
        $this->releaseDeadRuns();

        $free = static::config()->get('max_parallel')
            - CronRun::get()->filter('Status', CronRun::ACTIVE)->count();

        $due = CronJob::get()->filter([
            'Enabled' => true,
            'NextRunAt:GreaterThan' => 0,
            'NextRunAt:LessThanOrEqual' => DBDatetime::now()->getTimestamp(),
        ])->sort('NextRunAt', 'ASC');

        foreach ($due as $job) {
            if (!$job->ActiveRunID && $free < 1) {
                $result->waiting[] = $job->Title;
                continue;
            }
            if (!$this->claimSlot($job)) {
                // A simultaneous call was faster
                continue;
            }
            try {
                $run = $this->start($job, CronRun::TRIGGER_SCHEDULE);
            } catch (Throwable $e) {
                $result->failed[$job->Title] = $e->getMessage();
                continue;
            }
            if ($run) {
                $result->started[] = $job->Title;
                $free--;
            } else {
                DB::prepared_query(
                    'UPDATE "WebCron_Run" SET "SkippedStarts" = "SkippedStarts" + 1 WHERE "ID" = ?',
                    [$job->ActiveRunID]
                );
                $result->skipped[] = $job->Title;
            }
        }
        return $result;
    }

    /**
     * Starts one job now, whatever its schedule says.
     *
     * @return CronRun|null Null if the job is already running
     * @throws Throwable If the background process cannot be started
     */
    public function trigger(CronJob $job, string $trigger): ?CronRun
    {
        $this->releaseDeadRuns();
        return $this->start(CronJob::get()->setUseCache(false)->byID($job->ID), $trigger);
    }

    private function start(CronJob $job, string $trigger): ?CronRun
    {
        if ($job->ActiveRunID) {
            return null;
        }
        $run = CronRun::create();
        $run->JobID = $job->ID;
        $run->TriggeredBy = $trigger;
        $run->Status = CronRun::STATUS_QUEUED;
        $run->HeartbeatAt = DBDatetime::now()->getTimestamp();
        $run->write();

        DB::prepared_query(
            'UPDATE "WebCron_Job" SET "ActiveRunID" = ? WHERE "ID" = ? AND "ActiveRunID" = 0',
            [$run->ID, $job->ID]
        );
        if (DB::affected_rows() < 1) {
            $run->delete();
            return null;
        }

        $this->prune($job);
        try {
            Launcher::singleton()->launch($run);
        } catch (Throwable $e) {
            $run->markFinished(CronRun::STATUS_FAILED, null, $e->getMessage());
            throw $e;
        }
        return $run;
    }

    /** Moves the job to its next time. Only one of several simultaneous calls succeeds. */
    private function claimSlot(CronJob $job): bool
    {
        DB::prepared_query(
            'UPDATE "WebCron_Job" SET "NextRunAt" = ? WHERE "ID" = ? AND "NextRunAt" = ?',
            [$job->calculateNextRun(), $job->ID, $job->NextRunAt]
        );
        return DB::affected_rows() > 0;
    }

    private function releaseDeadRuns(): void
    {
        $now = DBDatetime::now()->getTimestamp();
        foreach (CronJob::get()->setUseCache(false)->filter('ActiveRunID:GreaterThan', 0) as $job) {
            $run = CronRun::get()->setUseCache(false)->byID($job->ActiveRunID);
            if (!$run || !$run->isActive()) {
                DB::prepared_query(
                    'UPDATE "WebCron_Job" SET "ActiveRunID" = 0 WHERE "ID" = ? AND "ActiveRunID" = ?',
                    [$job->ID, $job->ActiveRunID]
                );
                continue;
            }
            $queued = $run->Status === CronRun::STATUS_QUEUED;
            $limit = static::config()->get($queued ? 'start_timeout' : 'stale_after');
            if ($now - $run->HeartbeatAt <= $limit) {
                continue;
            }
            $message = $queued
                ? 'The background process did not start.'
                : 'The background process stopped without a result. The server may have ended it.';
            $run->markFinished(CronRun::STATUS_ABORTED, null, trim(
                $run->Output . "\n\n" . $message . "\n" . Launcher::singleton()->readWorkerLog($run)
            ));
        }
    }

    private function prune(CronJob $job): void
    {
        $keep = max(1, (int) static::config()->get('keep_runs'));
        $ids = $job->Runs()->sort('ID', 'DESC')->limit(1000, $keep)->column('ID');
        if ($ids) {
            DB::prepared_query(
                'DELETE FROM "WebCron_Run" WHERE "ID" IN (' . DB::placeholders($ids) . ')',
                $ids
            );
        }
    }
}
