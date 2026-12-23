<?php

namespace Kalakotra\WebCronjob\Tests;

use Kalakotra\WebCronjob\Model\CronRun;
use Kalakotra\WebCronjob\Service\Launcher;
use RuntimeException;
use SilverStripe\Dev\TestOnly;

/** Records launches instead of starting a background process. */
class FakeLauncher extends Launcher implements TestOnly
{
    public array $launched = [];

    public ?string $failWith = null;

    public function launch(CronRun $run): void
    {
        if ($this->failWith !== null) {
            throw new RuntimeException($this->failWith);
        }
        $this->launched[] = $run->ID;
    }
}
