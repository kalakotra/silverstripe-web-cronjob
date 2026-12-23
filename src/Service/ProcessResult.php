<?php

namespace Kalakotra\WebCronjob\Service;

class ProcessResult
{
    public function __construct(
        public readonly int $exitCode,
        public readonly string $output,
        /** Set when the process was stopped from outside */
        public readonly ?string $stopReason = null
    ) {
    }
}
