<?php

namespace Kalakotra\WebCronjob\Tests;

use Kalakotra\WebCronjob\Model\CronJob;
use Kalakotra\WebCronjob\Model\CronLogin;
use Kalakotra\WebCronjob\Service\TaskRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;

class CronJobTest extends SapphireTest
{
    protected $usesDatabase = true;

    private function make(array $data): CronJob
    {
        return CronJob::create()->update($data + [
            'Title' => 'x',
            'Route' => 'a/b',
            'Schedule' => '@daily',
        ]);
    }

    public static function provideValidation(): array
    {
        return [
            'route' => [['Route' => 'dssearch/crawl'], true],
            'leading slash' => [['Route' => '/dssearch/crawl'], true],
            'query' => [['Route' => 'dssearch/crawl?full=1&x[]=2'], true],
            'full URL' => [['Route' => 'https://example.com/a'], false],
            'option' => [['Route' => '--flush'], false],
            'spaces' => [['Route' => 'a b'], false],
            'empty route' => [['Route' => ''], false],
            'bad schedule' => [['Schedule' => 'every day'], false],
            'schedule never matches' => [['Schedule' => '0 0 31 2 *'], false],
            'empty schedule' => [['Schedule' => ''], false],
            'unknown task' => [['Route' => '', 'TaskName' => 'tasks:nope'], false],
            'task and route' => [['TaskName' => 'tasks:webcron-sample'], false],
            'known task' => [['Route' => '', 'TaskName' => 'tasks:webcron-sample'], true],
        ];
    }

    #[DataProvider('provideValidation')]
    public function testValidation(array $data, bool $valid): void
    {
        $this->assertSame($valid, $this->make($data)->validate()->isValid());
    }

    public function testScheduleIsOptionalOnlyWhenJobUrlsAreEnabled(): void
    {
        Config::modify()->set(CronJob::class, 'enable_job_urls', true);
        $this->assertTrue($this->make(['Schedule' => ''])->validate()->isValid());
    }

    public function testNewRecordsStartEnabledAndShared(): void
    {
        $this->assertTrue((bool) CronJob::create()->Enabled);
        $this->assertTrue((bool) CronLogin::create()->IsShared);
    }

    public function testEmptyTitleIsFilledFromTheTask(): void
    {
        $job = $this->make(['Title' => '', 'Route' => '', 'TaskName' => 'tasks:webcron-sample']);
        $job->write();
        $this->assertSame('Web cron sample', $job->Title);
    }

    public function testSakeArguments(): void
    {
        $this->assertSame(
            ['navigate', '--', 'dssearch/crawl', 'full=1&x=2'],
            $this->make(['Route' => '/dssearch/crawl?full=1&x=2'])->getSakeArguments()
        );
        $this->assertSame(
            ['tasks:webcron-sample'],
            $this->make(['Route' => '', 'TaskName' => 'tasks:webcron-sample'])->getSakeArguments()
        );
    }

    public function testRegistryListsEnabledTasksWithoutAnAdminLogin(): void
    {
        $this->logOut();
        $tasks = TaskRegistry::singleton()->getTasks();
        $this->assertArrayHasKey('tasks:webcron-sample', $tasks);
        $this->assertStringContainsString('Web cron sample', $tasks['tasks:webcron-sample']);
        Config::modify()->set(SampleTask::class, 'is_enabled', false);
        $this->assertArrayNotHasKey('tasks:webcron-sample', TaskRegistry::singleton()->getTasks());
    }

    public function testJobUrlFieldsAreOnlyShownWhenEnabled(): void
    {
        $job = $this->make([]);
        $job->write();
        $this->assertNull($job->getCMSFields()->dataFieldByName('LoginID'));
        $this->assertNull($job->getCMSFields()->dataFieldByName('JobURL'));
        Config::modify()->set(CronJob::class, 'enable_job_urls', true);
        $this->assertNotNull($job->getCMSFields()->dataFieldByName('LoginID'));
        $this->assertNotNull($job->getCMSFields()->dataFieldByName('JobURL'));
    }
}
