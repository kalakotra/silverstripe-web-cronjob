<?php

namespace Kalakotra\WebCronjob\Tests;

use Kalakotra\WebCronjob\Model\CronJob;
use Kalakotra\WebCronjob\Model\CronLogin;
use Kalakotra\WebCronjob\Model\CronRun;
use Kalakotra\WebCronjob\Service\Launcher;
use Psr\SimpleCache\CacheInterface;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\ORM\FieldType\DBDatetime;

class WebCronControllerTest extends FunctionalTest
{
    protected $usesDatabase = true;

    private FakeLauncher $launcher;

    private CronJob $job;

    protected function setUp(): void
    {
        parent::setUp();
        $this->launcher = new FakeLauncher();
        Injector::inst()->registerService($this->launcher, Launcher::class);
        Injector::inst()->get(CacheInterface::class . '.RateLimiter')->clear();
        DBDatetime::set_mock_now('2026-01-10 10:00:30');
        $this->login('shared', 'shared-secret');
        $this->job = CronJob::create()->update([
            'Title' => 'Crawl',
            'Route' => 'dssearch/crawl',
            'Schedule' => '* * * * *',
            'Enabled' => true,
        ]);
        $this->job->write();
        DBDatetime::set_mock_now('2026-01-10 10:01:01');
    }

    private function login(string $user, string $password, bool $shared = true): CronLogin
    {
        $login = CronLogin::create();
        $login->Username = $user;
        $login->IsShared = $shared;
        $login->saveNewPassword($password);
        $login->write();
        return $login;
    }

    private function call(string $url, ?string $user = null, string $password = ''): HTTPResponse
    {
        $headers = $user === null ? [] : ['PHP_AUTH_USER' => $user, 'PHP_AUTH_PW' => $password];
        return $this->get($url, null, $headers);
    }

    public function testPasswordIsStoredOnlyAsHash(): void
    {
        $login = CronLogin::get()->find('Username', 'shared');
        $this->assertStringNotContainsString('shared-secret', json_encode($login->toMap()));
        $this->assertTrue(password_verify('shared-secret', $login->PasswordHash));
    }

    public function testMissingAndWrongLoginAreRejected(): void
    {
        $response = $this->call('webcron');
        $this->assertSame(401, $response->getStatusCode());
        $this->assertStringContainsString('Basic', $response->getHeader('WWW-Authenticate'));
        $this->assertSame(401, $this->call('webcron', 'shared', 'wrong')->getStatusCode());
        $this->assertSame(401, $this->call('webcron', 'nobody', 'shared-secret')->getStatusCode());
        $this->assertSame([], $this->launcher->launched);
    }

    public function testSharedUrlStartsDueJobs(): void
    {
        $response = $this->call('webcron', 'shared', 'shared-secret');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Crawl', $response->getBody());
        $this->assertStringContainsString('no-store', $response->getHeader('Cache-Control'));
        $this->assertCount(1, $this->launcher->launched);
    }

    public function testLaunchProblemIsReportedAsServerError(): void
    {
        $this->launcher->failWith = 'no PHP';
        $response = $this->call('webcron', 'shared', 'shared-secret');
        $this->assertSame(500, $response->getStatusCode());
        $this->assertStringContainsString('no PHP', $response->getBody());
    }

    public function testRepeatedFailuresAreRateLimitedButGoodLoginsAreNot(): void
    {
        for ($i = 0; $i < 15; $i++) {
            $this->assertSame(200, $this->call('webcron', 'shared', 'shared-secret')->getStatusCode());
        }
        for ($i = 0; $i < 10; $i++) {
            $this->assertSame(401, $this->call('webcron', 'shared', 'wrong')->getStatusCode());
        }
        $this->assertSame(429, $this->call('webcron', 'shared', 'wrong')->getStatusCode());
    }

    public function testJobUrlDoesNotExistByDefault(): void
    {
        $this->assertSame(
            404,
            $this->call('webcron/job/' . $this->job->ID, 'shared', 'shared-secret')->getStatusCode()
        );
        $this->assertSame([], $this->launcher->launched);
    }

    public function testJobUrlWithSharedLogin(): void
    {
        Config::modify()->set(CronJob::class, 'enable_job_urls', true);
        $url = 'webcron/job/' . $this->job->ID;
        $this->assertSame(401, $this->call($url)->getStatusCode());
        $this->assertSame(200, $this->call($url, 'shared', 'shared-secret')->getStatusCode());
        $this->assertSame(CronRun::TRIGGER_URL, $this->job->Runs()->first()->TriggeredBy);
        // Already running is not an error for the caller
        $this->assertSame(200, $this->call($url, 'shared', 'shared-secret')->getStatusCode());
        $this->assertCount(1, $this->launcher->launched);
        $this->assertSame(404, $this->call('webcron/job/99999', 'shared', 'shared-secret')->getStatusCode());
    }

    public function testJobWithOwnLoginAcceptsOnlyThatLogin(): void
    {
        Config::modify()->set(CronJob::class, 'enable_job_urls', true);
        $this->job->LoginID = $this->login('own', 'own-secret-1234', false)->ID;
        $this->job->write();
        $url = 'webcron/job/' . $this->job->ID;
        $this->assertSame(401, $this->call($url, 'shared', 'shared-secret')->getStatusCode());
        $this->assertSame(200, $this->call($url, 'own', 'own-secret-1234')->getStatusCode());
        // A login that is not shared cannot use the shared URL
        $this->assertSame(401, $this->call('webcron', 'own', 'own-secret-1234')->getStatusCode());
    }

    public function testDisabledJobCannotBeStartedByUrl(): void
    {
        Config::modify()->set(CronJob::class, 'enable_job_urls', true);
        $this->job->Enabled = false;
        $this->job->write();
        $this->assertSame(
            404,
            $this->call('webcron/job/' . $this->job->ID, 'shared', 'shared-secret')->getStatusCode()
        );
    }
}
