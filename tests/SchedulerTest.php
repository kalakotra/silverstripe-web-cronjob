<?php

namespace Kalakotra\WebCronjob\Tests;

use Kalakotra\WebCronjob\Model\CronJob;
use Kalakotra\WebCronjob\Model\CronRun;
use Kalakotra\WebCronjob\Service\Launcher;
use Kalakotra\WebCronjob\Service\Scheduler;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\FieldType\DBDatetime;

class SchedulerTest extends SapphireTest
{
    protected $usesDatabase = true;

    private FakeLauncher $launcher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->launcher = new FakeLauncher();
        Injector::inst()->registerService($this->launcher, Launcher::class);
        DBDatetime::set_mock_now('2026-01-10 10:00:30');
    }

    private function job(string $schedule = '*/5 * * * *', array $data = []): CronJob
    {
        $job = CronJob::create();
        $job->update($data + [
            'Title' => 'Crawl',
            'Route' => 'dssearch/crawl',
            'Schedule' => $schedule,
            'Enabled' => true,
        ]);
        $job->write();
        return $job;
    }

    private function reload(CronJob $job): CronJob
    {
        return CronJob::get()->setUseCache(false)->byID($job->ID);
    }

    public function testJobIsNotStartedBeforeItsTime(): void
    {
        $this->job();
        DBDatetime::set_mock_now('2026-01-10 10:04:59');
        $this->assertCount(0, Scheduler::singleton()->tick()->started);
    }

    public function testDueJobIsStartedOnceAndRescheduled(): void
    {
        $job = $this->job();
        DBDatetime::set_mock_now('2026-01-10 10:05:02');
        $this->assertCount(1, Scheduler::singleton()->tick()->started);
        $this->assertCount(0, Scheduler::singleton()->tick()->started);
        $this->assertCount(1, $this->launcher->launched);
        $this->assertSame(strtotime('2026-01-10 10:10:00'), (int) $this->reload($job)->NextRunAt);
        $run = $job->Runs()->first();
        $this->assertSame(CronRun::STATUS_QUEUED, $run->Status);
        $this->assertSame(CronRun::TRIGGER_SCHEDULE, $run->TriggeredBy);
    }

    public function testMissedTicksCauseOnlyOneRun(): void
    {
        $this->job();
        DBDatetime::set_mock_now('2026-01-10 14:01:00');
        $this->assertCount(1, Scheduler::singleton()->tick()->started);
        DBDatetime::set_mock_now('2026-01-10 14:02:00');
        $this->assertCount(0, Scheduler::singleton()->tick()->started);
    }

    public function testDisabledJobIsNotStarted(): void
    {
        $this->job('* * * * *', ['Enabled' => false]);
        DBDatetime::set_mock_now('2026-01-10 11:00:00');
        $this->assertCount(0, Scheduler::singleton()->tick()->started);
    }

    public function testRunningJobIsNotStartedTwice(): void
    {
        $job = $this->job('* * * * *');
        DBDatetime::set_mock_now('2026-01-10 10:01:00');
        Scheduler::singleton()->tick();
        DBDatetime::set_mock_now('2026-01-10 10:02:00');
        $result = Scheduler::singleton()->tick();
        $this->assertCount(0, $result->started);
        $this->assertCount(1, $result->skipped);
        $this->assertSame(1, $job->Runs()->count());
        $this->assertSame(1, (int) $job->Runs()->first()->SkippedStarts);
    }

    public function testFinishedJobCanStartAgain(): void
    {
        $job = $this->job('* * * * *');
        DBDatetime::set_mock_now('2026-01-10 10:01:00');
        Scheduler::singleton()->tick();
        $run = $job->Runs()->first();
        $this->assertTrue($run->markStarted());
        $run->markFinished(CronRun::STATUS_SUCCESS, 0, 'ok');
        DBDatetime::set_mock_now('2026-01-10 10:02:00');
        $this->assertCount(1, Scheduler::singleton()->tick()->started);
    }

    public function testRunWithoutHeartbeatIsAbortedAndJobReleased(): void
    {
        $job = $this->job('* * * * *');
        DBDatetime::set_mock_now('2026-01-10 10:01:00');
        Scheduler::singleton()->tick();
        $dead = $job->Runs()->first();
        $dead->markStarted();
        DBDatetime::set_mock_now('2026-01-10 10:07:00');
        $this->assertCount(1, Scheduler::singleton()->tick()->started);
        $dead = CronRun::get()->setUseCache(false)->byID($dead->ID);
        $this->assertSame(CronRun::STATUS_ABORTED, $dead->Status);
    }

    public function testHeartbeatKeepsLongRunAlive(): void
    {
        $job = $this->job('* * * * *');
        DBDatetime::set_mock_now('2026-01-10 10:01:00');
        Scheduler::singleton()->tick();
        $run = $job->Runs()->first();
        $run->markStarted();
        DBDatetime::set_mock_now('2026-01-10 10:05:50');
        $this->assertTrue($run->heartbeat('still going'));
        DBDatetime::set_mock_now('2026-01-10 10:07:00');
        $this->assertCount(0, Scheduler::singleton()->tick()->started);
    }

    public function testLaunchFailureIsLoggedAndReleasesTheJob(): void
    {
        $job = $this->job('* * * * *');
        $this->launcher->failWith = 'no PHP';
        DBDatetime::set_mock_now('2026-01-10 10:01:00');
        $result = Scheduler::singleton()->tick();
        $this->assertCount(1, $result->failed);
        $run = $job->Runs()->first();
        $this->assertSame(CronRun::STATUS_FAILED, $run->Status);
        $this->assertStringContainsString('no PHP', $run->Output);
        $this->assertSame(0, (int) $this->reload($job)->ActiveRunID);
    }

    public function testParallelLimitLeavesRemainingJobsDue(): void
    {
        Config::modify()->set(Scheduler::class, 'max_parallel', 2);
        $this->job('0 11 * * *', ['Title' => 'a']);
        $this->job('0 11 * * *', ['Title' => 'b']);
        $this->job('0 11 * * *', ['Title' => 'c']);
        DBDatetime::set_mock_now('2026-01-10 11:00:01');
        $this->assertCount(2, Scheduler::singleton()->tick()->started);
        CronRun::get()->first()->markFinished(CronRun::STATUS_SUCCESS, 0, '');
        DBDatetime::set_mock_now('2026-01-10 11:01:01');
        $this->assertCount(1, Scheduler::singleton()->tick()->started);
    }

    public function testOldRunsArePruned(): void
    {
        Config::modify()->set(Scheduler::class, 'keep_runs', 3);
        $job = $this->job('* * * * *');
        for ($i = 1; $i <= 6; $i++) {
            DBDatetime::set_mock_now(sprintf('2026-01-10 10:%02d:01', $i));
            Scheduler::singleton()->tick();
            $job->Runs()->sort('ID', 'DESC')->first()->markFinished(CronRun::STATUS_SUCCESS, 0, "run $i");
        }
        $this->assertSame(['run 6', 'run 5', 'run 4'], $job->Runs()->sort('ID', 'DESC')->column('Output'));
    }

    public function testManualTriggerIgnoresScheduleButNotRunningRun(): void
    {
        $job = $this->job('0 3 * * *');
        $run = Scheduler::singleton()->trigger($job, CronRun::TRIGGER_MANUAL);
        $this->assertSame(CronRun::TRIGGER_MANUAL, $run->TriggeredBy);
        $this->assertNull(Scheduler::singleton()->trigger($this->reload($job), CronRun::TRIGGER_MANUAL));
        $this->assertSame(strtotime('2026-01-11 03:00:00'), (int) $this->reload($job)->NextRunAt);
    }

    public function testScheduleTimezoneIsConfigurable(): void
    {
        Config::modify()->set(CronJob::class, 'schedule_timezone', 'Europe/Berlin');
        // Tests run in UTC, 3:00 in Berlin is 2:00 UTC in January
        $this->assertSame(strtotime('2026-01-11 02:00:00'), (int) $this->job('0 3 * * *')->NextRunAt);
    }

    public function testChangingTheScheduleRecalculatesNextRun(): void
    {
        $job = $this->job('0 3 * * *');
        $job->Schedule = '0 12 * * *';
        $job->write();
        $this->assertSame(strtotime('2026-01-10 12:00:00'), (int) $job->NextRunAt);
        $job->Enabled = false;
        $job->write();
        $this->assertSame(0, (int) $job->NextRunAt);
    }
}
