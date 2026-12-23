<?php

namespace Kalakotra\WebCronjob\Control;

use Kalakotra\WebCronjob\Model\CronJob;
use Kalakotra\WebCronjob\Model\CronRun;
use Kalakotra\WebCronjob\Service\LoginCheck;
use Kalakotra\WebCronjob\Service\Scheduler;
use Kalakotra\WebCronjob\Service\TickResult;
use SilverStripe\Control\Controller;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Control\Middleware\HTTPCacheControlMiddleware;
use Throwable;

/**
 * webcron           starts everything that is due, called every minute
 * webcron/job/<ID>  starts one job now, only if CronJob.enable_job_urls is on
 *
 * If the whole website is behind SilverStripe's own Basic Auth, _config/config.yml exempts
 * these URLs, because they have their own logins.
 */
class WebCronController extends Controller
{
    private static string $url_segment = 'webcron';

    private static array $url_handlers = [
        'job/$JobID!' => 'job',
        '' => 'index',
    ];

    private static array $allowed_actions = ['index', 'job'];

    public function index(HTTPRequest $request): HTTPResponse
    {
        $denied = $this->authenticate($request);
        if ($denied) {
            return $denied;
        }
        $result = Scheduler::singleton()->tick();
        return $this->text($this->describe($result), $result->failed ? 500 : 200);
    }

    public function job(HTTPRequest $request): HTTPResponse
    {
        if (!CronJob::config()->get('enable_job_urls')) {
            return $this->text('Not found', 404);
        }
        $job = CronJob::get()->byID((int) $request->param('JobID'));
        $denied = $this->authenticate($request, $job);
        if ($denied) {
            return $denied;
        }
        if (!$job || !$job->Enabled) {
            return $this->text('Not found', 404);
        }
        try {
            $run = Scheduler::singleton()->trigger($job, CronRun::TRIGGER_URL);
        } catch (Throwable $e) {
            return $this->text('Failed: ' . $e->getMessage(), 500);
        }
        return $this->text(($run ? 'Started: ' : 'Already running: ') . $job->Title);
    }

    private function authenticate(HTTPRequest $request, ?CronJob $job = null): ?HTTPResponse
    {
        if (!$request->isGET() && !$request->isPOST()) {
            return $this->text('Method not allowed', 405);
        }
        $status = LoginCheck::singleton()->check($request, $job);
        return match ($status) {
            200 => null,
            429 => $this->text('Too many failed logins, try again later', 429),
            default => $this->text('Login required', 401)
                ->addHeader('WWW-Authenticate', 'Basic realm="Web cron", charset="UTF-8"'),
        };
    }

    private function describe(TickResult $result): string
    {
        $lines = [];
        foreach ($result->started as $title) {
            $lines[] = "Started: $title";
        }
        foreach ($result->skipped as $title) {
            $lines[] = "Still running: $title";
        }
        foreach ($result->waiting as $title) {
            $lines[] = "Waiting for a free slot: $title";
        }
        foreach ($result->failed as $title => $reason) {
            $lines[] = "Failed: $title: $reason";
        }
        return implode("\n", $lines ?: ['Nothing to do']);
    }

    private function text(string $body, int $status = 200): HTTPResponse
    {
        HTTPCacheControlMiddleware::singleton()->disableCache(true);
        return HTTPResponse::create($body . "\n", $status)
            ->addHeader('Content-Type', 'text/plain; charset=utf-8');
    }
}
