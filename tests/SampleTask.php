<?php

namespace Kalakotra\WebCronjob\Tests;

use SilverStripe\Dev\BuildTask;
use SilverStripe\Dev\TestOnly;
use SilverStripe\PolyExecution\PolyOutput;
use Symfony\Component\Console\Input\InputInterface;

class SampleTask extends BuildTask implements TestOnly
{
    protected static string $commandName = 'webcron-sample';

    protected string $title = 'Web cron sample';

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        return 0;
    }
}
