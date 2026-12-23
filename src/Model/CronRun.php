<?php

namespace Kalakotra\WebCronjob\Model;

use SilverStripe\Core\Convert;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\LiteralField;
use SilverStripe\Forms\ReadonlyField;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDatetime;

/**
 * One start of a job, with its result and output.
 *
 * Status changes are conditional SQL updates, because the web request and the
 * background process work on the same rows at the same time.
 *
 * @property string $Status
 * @property string $TriggeredBy
 * @property int|null $ExitCode
 * @property string $StartedAt
 * @property string $FinishedAt
 * @property int $HeartbeatAt Unix timestamp of the last sign of life
 * @property int $SkippedStarts Scheduled starts that were left out while this run was active
 * @property string $Output
 * @property int $JobID
 * @method CronJob Job()
 */
class CronRun extends DataObject
{
    use ManagesWebCron;

    public const STATUS_QUEUED = 'Queued';
    public const STATUS_RUNNING = 'Running';
    public const STATUS_SUCCESS = 'Success';
    public const STATUS_FAILED = 'Failed';
    public const STATUS_ABORTED = 'Aborted';

    public const ACTIVE = [self::STATUS_QUEUED, self::STATUS_RUNNING];

    public const TRIGGER_SCHEDULE = 'Schedule';
    public const TRIGGER_URL = 'URL';
    public const TRIGGER_MANUAL = 'Manual';

    private static string $table_name = 'WebCron_Run';

    private static array $db = [
        'Status' => 'Enum("Queued,Running,Success,Failed,Aborted","Queued")',
        'TriggeredBy' => 'Enum("Schedule,URL,Manual","Schedule")',
        'ExitCode' => 'Int',
        'StartedAt' => 'Datetime',
        'FinishedAt' => 'Datetime',
        'HeartbeatAt' => 'BigInt',
        'SkippedStarts' => 'Int',
        'Output' => 'Text',
    ];

    private static array $has_one = [
        'Job' => CronJob::class,
    ];

    private static array $indexes = ['Status' => true];

    private static string $default_sort = '"WebCron_Run"."ID" DESC';

    private static array $searchable_fields = ['Status', 'TriggeredBy', 'Job.Title'];

    private static array $summary_fields = [
        'Created',
        'Job.Title',
        'StatusNice',
        'DurationNice',
        'TriggerNice',
        'SkippedStarts',
    ];

    public function i18n_singular_name()
    {
        return _t(__CLASS__ . '.SINGULARNAME', 'Log entry');
    }

    public function i18n_plural_name()
    {
        return _t(__CLASS__ . '.PLURALNAME', 'Log');
    }

    public function fieldLabels($includerelations = true)
    {
        return array_merge(parent::fieldLabels($includerelations), [
            'Created' => _t(__CLASS__ . '.CREATED', 'Started'),
            'Job.Title' => _t(__CLASS__ . '.JOB', 'Job'),
            'Status' => _t(__CLASS__ . '.STATUS', 'Result'),
            'StatusNice' => _t(__CLASS__ . '.STATUS', 'Result'),
            'DurationNice' => _t(__CLASS__ . '.DURATION', 'Duration'),
            'TriggeredBy' => _t(__CLASS__ . '.TRIGGER', 'Started by'),
            'TriggerNice' => _t(__CLASS__ . '.TRIGGER', 'Started by'),
            'SkippedStarts' => _t(__CLASS__ . '.SKIPPED', 'Skipped starts'),
            'ExitCode' => _t(__CLASS__ . '.EXIT_CODE', 'Exit code'),
            'Output' => _t(__CLASS__ . '.OUTPUT', 'Output'),
        ]);
    }

    public function getCMSFields()
    {
        $fields = FieldList::create();
        $values = [
            'Job.Title' => $this->Job()->Title,
            'Created' => $this->Created,
            'StatusNice' => $this->getStatusNice(),
            'DurationNice' => $this->getDurationNice(),
            'TriggerNice' => $this->getTriggerNice(),
        ];
        // Read-only fields show 0 as "(none)", and 0 says nothing new here anyway
        foreach (['SkippedStarts', 'ExitCode'] as $name) {
            if ($this->$name) {
                $values[$name] = $this->$name;
            }
        }
        foreach ($values as $name => $value) {
            $fields->push(ReadonlyField::create('Log_' . str_replace('.', '', $name), $this->fieldLabel($name), $value));
        }
        $fields->push(LiteralField::create('Log_Output', sprintf(
            '<p><strong>%s</strong></p><pre style="white-space:pre-wrap;max-height:40em;overflow:auto">%s</pre>',
            Convert::raw2xml($this->fieldLabel('Output')),
            Convert::raw2xml((string) $this->Output)
        )));
        $this->extend('updateCMSFields', $fields);
        return $fields;
    }

    public function canEdit($member = null)
    {
        return false;
    }

    public function canCreate($member = null, $context = [])
    {
        return false;
    }

    public function getTitle()
    {
        return trim($this->Job()->Title . ' ' . $this->Created);
    }

    public function getStatusNice(): string
    {
        return match ($this->Status) {
            self::STATUS_RUNNING => _t(__CLASS__ . '.STATUS_RUNNING', 'running'),
            self::STATUS_SUCCESS => _t(__CLASS__ . '.STATUS_SUCCESS', 'successful'),
            self::STATUS_FAILED => _t(__CLASS__ . '.STATUS_FAILED', 'failed'),
            self::STATUS_ABORTED => _t(__CLASS__ . '.STATUS_ABORTED', 'aborted'),
            default => _t(__CLASS__ . '.STATUS_QUEUED', 'starting'),
        };
    }

    public function getTriggerNice(): string
    {
        return match ($this->TriggeredBy) {
            self::TRIGGER_URL => _t(__CLASS__ . '.TRIGGER_URL', 'job URL'),
            self::TRIGGER_MANUAL => _t(__CLASS__ . '.TRIGGER_MANUAL', 'CMS'),
            default => _t(__CLASS__ . '.TRIGGER_SCHEDULE', 'schedule'),
        };
    }

    public function getDurationNice(): string
    {
        if (!$this->StartedAt || !$this->FinishedAt) {
            return '-';
        }
        return max(0, strtotime($this->FinishedAt) - strtotime($this->StartedAt)) . ' s';
    }

    public function isActive(): bool
    {
        return in_array($this->Status, self::ACTIVE, true);
    }

    /** Takes over a queued run. False if another process already did. */
    public function markStarted(): bool
    {
        return $this->change([self::STATUS_QUEUED], [
            'Status' => self::STATUS_RUNNING,
            'StartedAt' => DBDatetime::now()->getValue(),
            'HeartbeatAt' => DBDatetime::now()->getTimestamp(),
        ]);
    }

    /** Saves the output so far. False if the run is no longer meant to be running. */
    public function heartbeat(string $output): bool
    {
        return $this->change([self::STATUS_RUNNING], [
            'HeartbeatAt' => DBDatetime::now()->getTimestamp(),
            'Output' => $output,
        ]);
    }

    /** Saves the result and lets the job start again. */
    public function markFinished(string $status, ?int $exitCode, string $output): bool
    {
        $changed = $this->change(self::ACTIVE, [
            'Status' => $status,
            'ExitCode' => (int) $exitCode,
            'FinishedAt' => DBDatetime::now()->getValue(),
            'Output' => $output,
        ]);
        DB::prepared_query(
            'UPDATE "WebCron_Job" SET "ActiveRunID" = 0 WHERE "ID" = ? AND "ActiveRunID" = ?',
            [$this->JobID, $this->ID]
        );
        return $changed;
    }

    private function change(array $fromStatus, array $values): bool
    {
        $set = implode(', ', array_map(fn($column) => "\"$column\" = ?", array_keys($values)));
        DB::prepared_query(
            "UPDATE \"WebCron_Run\" SET $set WHERE \"ID\" = ? AND \"Status\" IN ("
            . DB::placeholders($fromStatus) . ')',
            [...array_values($values), $this->ID, ...$fromStatus]
        );
        if (DB::affected_rows() < 1) {
            // MySQL reports 0 rows when nothing changed, e.g. two heartbeats in one second
            return in_array(
                DB::prepared_query('SELECT "Status" FROM "WebCron_Run" WHERE "ID" = ?', [$this->ID])->value(),
                isset($values['Status']) ? [] : $fromStatus,
                true
            );
        }
        foreach ($values as $column => $value) {
            $this->$column = $value;
        }
        return true;
    }
}
