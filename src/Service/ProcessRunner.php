<?php

namespace Kalakotra\WebCronjob\Service;

use RuntimeException;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;

/** Runs a command, collects its output and reports regularly that it is still alive. */
class ProcessRunner
{
    use Configurable;
    use Injectable;

    /** Seconds after which a command is stopped, 0 for no limit */
    private static int $max_runtime = 21600;

    /** Bytes of output to keep. The end is kept because errors are usually there. */
    private static int $max_output = 60000;

    /** Seconds between two signs of life */
    private static int $heartbeat_interval = 10;

    private string $buffer = '';

    private bool $truncated = false;

    /**
     * @param string[] $command
     * @param callable(string): bool $heartbeat Receives the output so far. Return false to stop the command.
     */
    public function run(array $command, callable $heartbeat): ProcessResult
    {
        $this->buffer = '';
        $this->truncated = false;
        $process = proc_open(
            $command,
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            BASE_PATH
        );
        if (!is_resource($process)) {
            throw new RuntimeException('The process could not be started.');
        }
        stream_set_blocking($pipes[1], false);

        $started = $lastHeartbeat = microtime(true);
        $maxRuntime = (int) static::config()->get('max_runtime');
        $interval = (int) static::config()->get('heartbeat_interval');
        $stopReason = null;

        while (true) {
            $this->read($pipes[1]);
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            $now = microtime(true);
            if ($maxRuntime > 0 && $now - $started > $maxRuntime) {
                $stopReason = "Stopped after the maximum runtime of $maxRuntime seconds.";
            } elseif ($now - $lastHeartbeat >= $interval) {
                $lastHeartbeat = $now;
                if (!$heartbeat($this->getOutput())) {
                    $stopReason = 'Stopped because the run was cancelled.';
                }
            }
            if ($stopReason !== null) {
                $status = $this->stop($process);
                break;
            }
            $this->wait($pipes[1]);
        }

        $this->read($pipes[1]);
        fclose($pipes[1]);
        proc_close($process);

        $exitCode = $status['signaled'] ? 128 + $status['termsig'] : $status['exitcode'];
        if ($stopReason !== null && $exitCode === 0) {
            $exitCode = 1;
        }
        return new ProcessResult($exitCode, $this->getOutput(), $stopReason);
    }

    private function wait($pipe): void
    {
        $read = [$pipe];
        $write = $except = null;
        // A closed pipe is always "readable", so sleep instead of spinning
        if (feof($pipe) || @stream_select($read, $write, $except, 0, 500000) === false) {
            usleep(200000);
        }
    }

    private function read($pipe): void
    {
        $max = (int) static::config()->get('max_output');
        while (($chunk = fread($pipe, 65536)) !== false && $chunk !== '') {
            $this->buffer .= $chunk;
            if (strlen($this->buffer) > $max) {
                $this->buffer = substr($this->buffer, -$max);
                $this->truncated = true;
            }
        }
    }

    private function stop($process): array
    {
        proc_terminate($process);
        for ($i = 0; $i < 30; $i++) {
            usleep(100000);
            $status = proc_get_status($process);
            if (!$status['running']) {
                return $status;
            }
        }
        proc_terminate($process, 9);
        usleep(200000);
        return proc_get_status($process);
    }

    private function getOutput(): string
    {
        $output = preg_replace('/\e\[[0-9;]*[A-Za-z]|\x00/', '', $this->buffer) ?? $this->buffer;
        return ($this->truncated ? "[...]\n" : '') . trim(mb_scrub($output, 'UTF-8'));
    }
}
