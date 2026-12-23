<?php

namespace Kalakotra\WebCronjob\Command;

use Kalakotra\WebCronjob\Model\CronRun;
use Kalakotra\WebCronjob\Service\Launcher;
use Kalakotra\WebCronjob\Service\ProcessRunner;
use SilverStripe\ORM\DB;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * The background process. It runs the job as a separate process, so that a fatal
 * error or exit() in the job still ends up in the log.
 */
#[AsCommand(name: 'webcron-work', description: 'Internal: executes a queued web cron run', hidden: true)]
class WorkCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('run', null, InputOption::VALUE_REQUIRED, 'ID of the queued run');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        @set_time_limit(0);
        $run = CronRun::get()->byID((int) $input->getOption('run'));
        if (!$run || !$run->markStarted()) {
            $output->writeln('This run does not exist or was already started.');
            return Command::FAILURE;
        }

        try {
            $result = ProcessRunner::singleton()->run(
                [
                    PHP_BINARY,
                    '-d',
                    'date.timezone=' . date_default_timezone_get(),
                    Launcher::sakePath(),
                    ...$run->Job()->getSakeArguments(),
                ],
                fn(string $soFar): bool => $this->withReconnect(fn() => $run->heartbeat($soFar))
            );
            $status = $result->exitCode === 0 ? CronRun::STATUS_SUCCESS : CronRun::STATUS_FAILED;
            $exitCode = $result->exitCode;
            $text = trim($result->output . "\n\n" . $result->stopReason);
        } catch (Throwable $e) {
            $status = CronRun::STATUS_FAILED;
            $exitCode = 1;
            $text = $e->getMessage();
        }
        $this->withReconnect(fn() => $run->markFinished($status, $exitCode, $text));
        return $exitCode === 0 ? Command::SUCCESS : Command::FAILURE;
    }

    /** The database may close the connection or restart while a long job is running. */
    private function withReconnect(callable $query): bool
    {
        try {
            return $query();
        } catch (Throwable) {
            DB::connect(DB::getConfig());
            return $query();
        }
    }
}
