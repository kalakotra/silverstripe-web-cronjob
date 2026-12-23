<?php

namespace Kalakotra\WebCronjob\Tests;

use Kalakotra\WebCronjob\Service\Launcher;
use Kalakotra\WebCronjob\Service\PhpBinary;
use Kalakotra\WebCronjob\Service\ProcessRunner;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;

class ProcessTest extends SapphireTest
{
    protected $usesDatabase = false;

    public function testExitCodeAndBothOutputStreamsAreCaptured(): void
    {
        $result = (new ProcessRunner())->run(
            [PHP_BINARY, '-r', 'echo "out"; fwrite(STDERR, "err"); exit(3);'],
            fn() => true
        );
        $this->assertSame(3, $result->exitCode);
        $this->assertStringContainsString('out', $result->output);
        $this->assertStringContainsString('err', $result->output);
        $this->assertNull($result->stopReason);
    }

    public function testLongOutputKeepsTheEnd(): void
    {
        Config::modify()->set(ProcessRunner::class, 'max_output', 1000);
        $result = (new ProcessRunner())->run(
            [PHP_BINARY, '-r', 'echo str_repeat("a", 500000), "THE END";'],
            fn() => true
        );
        $this->assertStringEndsWith('THE END', $result->output);
        $this->assertLessThan(1200, strlen($result->output));
    }

    public function testProcessIsStoppedAfterMaxRuntime(): void
    {
        Config::modify()->set(ProcessRunner::class, 'max_runtime', 1);
        $start = microtime(true);
        $result = (new ProcessRunner())->run([PHP_BINARY, '-r', 'echo "x"; sleep(20);'], fn() => true);
        $this->assertLessThan(8, microtime(true) - $start);
        $this->assertNotNull($result->stopReason);
        $this->assertNotSame(0, $result->exitCode);
    }

    public function testProcessIsStoppedWhenHeartbeatIsRefused(): void
    {
        Config::modify()->set(ProcessRunner::class, 'heartbeat_interval', 0);
        $result = (new ProcessRunner())->run([PHP_BINARY, '-r', 'sleep(20);'], fn() => false);
        $this->assertNotNull($result->stopReason);
    }

    public function testBrokenPhpCandidatesAreSkipped(): void
    {
        Config::modify()->set(PhpBinary::class, 'candidates', ['/does/not/exist', '/bin/echo', PHP_BINARY]);
        $this->assertSame(PHP_BINARY, (new PhpBinary())->find());
    }

    public function testNoUsablePhpGivesNull(): void
    {
        Config::modify()->set(PhpBinary::class, 'candidates', ['/bin/echo']);
        $this->assertNull((new PhpBinary())->find());
    }

    public function testLauncherRemovesRequestDataFromTheEnvironment(): void
    {
        $command = (new Launcher())->buildCommand('/usr/bin/php84', 12, [
            'HTTP_AUTHORIZATION' => 'x',
            'REQUEST_METHOD' => 'GET',
            'PHP_AUTH_PW' => 'x',
            'SS_DATABASE_NAME' => 'keep',
            'bad name;rm' => 'x',
        ]);
        foreach (['HTTP_AUTHORIZATION', 'REQUEST_METHOD', 'PHP_AUTH_PW'] as $name) {
            $this->assertStringContainsString('-u ' . escapeshellarg($name), $command);
        }
        $this->assertStringNotContainsString('SS_DATABASE_NAME', $command);
        $this->assertStringNotContainsString('rm', $command);
        $this->assertStringContainsString("'--run=12'", $command);
        $this->assertStringEndsWith('&', $command);
    }
}
