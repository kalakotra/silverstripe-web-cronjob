# SilverStripe Web Cronjob

Runs SilverStripe tasks and routes on a schedule on hosting without SSH or cron settings.
An external service such as [cron-job.org](https://cron-job.org) calls one password protected
URL every minute. The module decides what is due, starts it in the background and logs the result.

- Jobs, logins and the log are managed in the CMS under **Web Cron**
- Tasks are chosen from a list, custom routes such as `dssearch/crawl` are typed in
- The URL answers at once, so long jobs do not run into the time limit of the cron service
- A job never runs twice at the same time
- Interface in English, German and Bosnian

## Requirements

- SilverStripe 6, PHP 8.3 or newer
- The PHP functions `exec()` (website) and `proc_open()` (command line), and a PHP command line
  binary on the server. The CMS shows a message if `exec()` or a usable binary is missing.

## Installation

Until the package is on Packagist, add the repository to the `composer.json` of the project:

```json
"repositories": [
    { "type": "vcs", "url": "https://github.com/kalakotra/silverstripe-web-cronjob" }
]
```

```sh
composer require kalakotra/silverstripe-web-cronjob:dev-main
```

Then build the database: `vendor/bin/sake db:build --flush`, or `/dev/build?flush=1` in the browser.

## Setup

1. **Web Cron > Logins**: create a username and password. Only a hash of the password is stored.
2. **Web Cron > Cron jobs**: add a job. Choose a task or enter a route, and enter a schedule.
   **Run now** starts it immediately, which is a good first test.
3. At cron-job.org, create one cron job:
   - URL: the address shown at the top of **Cron jobs**, `https://example.com/webcron`
   - Schedule: every minute
   - Advanced: enable HTTP authentication and enter the username and password

Use HTTPS. Basic Auth sends the password practically unprotected otherwise.

### Schedule

Five fields: minute, hour, day of month, month, weekday. `@hourly`, `@daily`, `@weekly` and
`@monthly` work too.

| Schedule | Meaning |
| --- | --- |
| `*/15 * * * *` | every 15 minutes |
| `0 3 * * *` | daily at 3:00 |
| `30 4 * * 1` | Mondays at 4:30 |

If calls were missed, a job runs once when the calls resume. If a job is still running at its next
time, that start is skipped and counted in the log entry of the running job.

### Responses

| Status | Meaning |
| --- | --- |
| 200 | Lists what was started, or `Nothing to do` |
| 401 | Wrong or missing login |
| 429 | More than 10 wrong passwords for this username from this address, blocked for up to 5 minutes |
| 500 | A job could not be started, the response says why |

A job that starts but fails later is **not** visible to the cron service. Its result is in the CMS log.

## Configuration

All settings are optional.

```yaml
Kalakotra\WebCronjob\Model\CronJob:
  # Time zone for the schedules. Default: time zone of PHP
  schedule_timezone: 'Europe/Berlin'
  # Give every job its own URL, see below. Default: false
  enable_job_urls: true

Kalakotra\WebCronjob\Service\PhpBinary:
  # Only needed if the CMS reports that no PHP binary was found
  php_binary: '/usr/bin/php84'

Kalakotra\WebCronjob\Service\Scheduler:
  max_parallel: 3   # jobs running at the same time, others wait for the next minute
  keep_runs: 100    # log entries per job

Kalakotra\WebCronjob\Service\ProcessRunner:
  max_runtime: 21600   # seconds until a job is stopped, 0 for no limit
  max_output: 60000    # bytes of output kept in the log, the end is kept
```

### Separate URL per job

With `enable_job_urls: true`, each job also has the URL `/webcron/job/<ID>`, which starts it at once
regardless of its schedule. The schedule may then stay empty.

- Without a login of its own, the job accepts the shared logins.
- With a login of its own, it accepts only that one.
- Switch off **May call the shared URL** for a login that should only start its own job.

### Permissions

Users need access to the **Web Cron** section. It allows starting any task or route
with command line rights, so give it only to people you trust like an administrator.

## How it works

`/webcron` starts one background process per due job (`sake webcron-work`). It runs
`sake tasks:<name>` or `sake navigate <route>`, the same as calling them over SSH, and saves output
and exit code. While a job runs, its log entry is updated every 10 seconds. If there is no update for
5 minutes, the next call marks the run as aborted and the job can start again.

## Tests

In a SilverStripe project that has the module installed:

```sh
vendor/bin/phpunit vendor/kalakotra/silverstripe-web-cronjob/tests
```
