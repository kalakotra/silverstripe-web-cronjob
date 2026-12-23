<?php

namespace Kalakotra\WebCronjob\Service;

use Kalakotra\WebCronjob\Model\CronRun;
use RuntimeException;
use SilverStripe\Control\Director;
use SilverStripe\Core\Environment;
use SilverStripe\Core\Injector\Injectable;

/** Starts a run in the background, so that the web request can answer at once. */
class Launcher
{
    use Injectable;

    /** @throws RuntimeException */
    public function launch(CronRun $run): void
    {
        $binary = PhpBinary::singleton();
        $php = $binary->find();
        if ($php === null) {
            throw new RuntimeException($binary->getProblem());
        }
        $this->removeOldWorkerLogs();
        exec($this->buildCommand($php, $run->ID));
    }

    /** @param array|null $environment For tests, defaults to the real environment */
    public function buildCommand(string $php, int $runID, ?array $environment = null): string
    {
        // Without a request, SilverStripe takes the domain for absolute links from SS_BASE_URL.
        // The time zone may differ between the web and the command line php.ini.
        $baseURL = Environment::getEnv('SS_BASE_URL') ?: Director::absoluteBaseURL();
        return implode(' ', [
            'cd ' . escapeshellarg(BASE_PATH) . ' &&',
            PhpBinary::cleanEnvironmentPrefix($environment),
            escapeshellarg('SS_BASE_URL=' . $baseURL),
            'nohup',
            escapeshellarg($php),
            '-d ' . escapeshellarg('date.timezone=' . date_default_timezone_get()),
            escapeshellarg(static::sakePath()),
            'webcron-work',
            escapeshellarg('--run=' . $runID),
            '>' . escapeshellarg($this->workerLogPath($runID)) . ' 2>&1 </dev/null &',
        ]);
    }

    public static function sakePath(): string
    {
        // vendor/bin can be missing when a site is uploaded by FTP
        $path = BASE_PATH . '/vendor/bin/sake';
        return is_file($path) ? $path : BASE_PATH . '/vendor/silverstripe/framework/bin/sake';
    }

    /** What the background process itself printed, e.g. a fatal error during start */
    public function readWorkerLog(CronRun $run): string
    {
        $path = $this->workerLogPath($run->ID);
        return is_file($path) ? mb_scrub((string) file_get_contents($path, false, null, 0, 10000)) : '';
    }

    private function workerLogPath(int $runID): string
    {
        return TEMP_PATH . DIRECTORY_SEPARATOR . "webcron-worker-$runID.log";
    }

    private function removeOldWorkerLogs(): void
    {
        foreach (glob(TEMP_PATH . DIRECTORY_SEPARATOR . 'webcron-worker-*.log') ?: [] as $file) {
            if (@filemtime($file) < time() - 86400) {
                @unlink($file);
            }
        }
    }
}
