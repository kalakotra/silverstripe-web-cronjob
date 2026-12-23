<?php

namespace Kalakotra\WebCronjob\Service;

/** What one call of the shared URL did, as job titles. */
class TickResult
{
    /** @var string[] */
    public array $started = [];

    /** @var string[] Still running from an earlier start */
    public array $skipped = [];

    /** @var string[] Due, but over the parallel limit. They are tried again with the next call. */
    public array $waiting = [];

    /** @var array<string, string> Title => reason */
    public array $failed = [];
}
