<?php

namespace Kalakotra\WebCronjob\Model;

use Cron\CronExpression;
use DateTimeImmutable;
use DateTimeZone;
use Kalakotra\WebCronjob\Control\WebCronController;
use Kalakotra\WebCronjob\Service\TaskRegistry;
use SilverStripe\Control\Director;
use SilverStripe\Core\Validation\ValidationResult;
use SilverStripe\Forms\CheckboxField;
use SilverStripe\Forms\DropdownField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridFieldConfig_RecordViewer;
use SilverStripe\Forms\ReadonlyField;
use SilverStripe\Forms\Tab;
use SilverStripe\Forms\TabSet;
use SilverStripe\Forms\TextField;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\FieldType\DBDatetime;
use Throwable;

/**
 * A task or route that is started on a schedule.
 *
 * It is a task when TaskName is set and a route otherwise.
 *
 * @property string $Title
 * @property string $TaskName
 * @property string $Route
 * @property string $Schedule
 * @property bool $Enabled
 * @property int $NextRunAt Unix timestamp, 0 when nothing is planned
 * @property int $ActiveRunID Run that currently blocks another start, 0 when idle
 * @property int $LoginID
 */
class CronJob extends DataObject
{
    use ManagesWebCron;

    private static string $table_name = 'WebCron_Job';

    /** Gives every job its own URL and optional login. */
    private static bool $enable_job_urls = false;

    /** Time zone for the schedules, e.g. Europe/Berlin. Defaults to PHP's time zone. */
    private static ?string $schedule_timezone = null;

    private static array $db = [
        'Title' => 'Varchar(255)',
        'TaskName' => 'Varchar(255)',
        'Route' => 'Varchar(1024)',
        'Schedule' => 'Varchar(100)',
        'Enabled' => 'Boolean',
        'NextRunAt' => 'BigInt',
        'ActiveRunID' => 'Int',
    ];

    private static array $defaults = ['Enabled' => true];

    private static array $has_one = [
        'Login' => CronLogin::class,
    ];

    private static array $has_many = [
        'Runs' => CronRun::class . '.Job',
    ];

    private static array $cascade_deletes = ['Runs'];

    private static array $indexes = ['NextRunAt' => true];

    private static string $default_sort = '"Title" ASC';

    private static array $searchable_fields = ['Title', 'Route', 'TaskName'];

    private static array $summary_fields = [
        'Title',
        'Command',
        'Schedule',
        'Enabled.Nice',
        'NextRunNice',
        'LastRunNice',
    ];

    public function i18n_singular_name()
    {
        return _t(__CLASS__ . '.SINGULARNAME', 'Cron job');
    }

    public function i18n_plural_name()
    {
        return _t(__CLASS__ . '.PLURALNAME', 'Cron jobs');
    }

    public function fieldLabels($includerelations = true)
    {
        return array_merge(parent::fieldLabels($includerelations), [
            'Title' => _t(__CLASS__ . '.TITLE', 'Title'),
            'Command' => _t(__CLASS__ . '.COMMAND', 'Task or route'),
            'TaskName' => _t(__CLASS__ . '.TASK', 'Task'),
            'Route' => _t(__CLASS__ . '.ROUTE', 'Route'),
            'Schedule' => _t(__CLASS__ . '.SCHEDULE', 'Schedule'),
            'Enabled' => _t(__CLASS__ . '.ENABLED', 'Enabled'),
            'Enabled.Nice' => _t(__CLASS__ . '.ENABLED', 'Enabled'),
            'NextRunNice' => _t(__CLASS__ . '.NEXT_RUN', 'Next run'),
            'LastRunNice' => _t(__CLASS__ . '.LAST_RUN', 'Last run'),
            'Runs' => _t(__CLASS__ . '.RUNS', 'Log'),
        ]);
    }

    public function getCMSFields()
    {
        $tasks = TaskRegistry::singleton()->getTasks();
        if ($this->TaskName && !isset($tasks[$this->TaskName])) {
            $tasks[$this->TaskName] = _t(
                __CLASS__ . '.TASK_MISSING',
                '{name} (no longer available)',
                ['name' => $this->TaskName]
            );
        }

        $fields = FieldList::create(TabSet::create('Root', Tab::create(
            'Main',
            _t(__CLASS__ . '.TAB_MAIN', 'Job'),
            TextField::create('Title', $this->fieldLabel('Title'))
                ->setDescription(_t(__CLASS__ . '.TITLE_HELP', 'Leave empty to use the name of the task or route.')),
            DropdownField::create('TaskName', $this->fieldLabel('TaskName'), $tasks)
                ->setEmptyString(_t(__CLASS__ . '.TASK_EMPTY', '(none, use the route below)')),
            TextField::create('Route', $this->fieldLabel('Route'))
                ->setDescription(_t(
                    __CLASS__ . '.ROUTE_HELP',
                    'Only without a task. Path on this website, for example dssearch/crawl'
                )),
            TextField::create('Schedule', $this->fieldLabel('Schedule'))
                ->setDescription(_t(
                    __CLASS__ . '.SCHEDULE_HELP',
                    'Minute, hour, day, month, weekday. Examples: */15 * * * * = every 15 minutes,'
                    . ' 0 3 * * * = daily at 3:00, 30 4 * * 1 = Mondays at 4:30. Time zone: {zone}',
                    ['zone' => static::getScheduleTimezone()->getName()]
                )),
            CheckboxField::create('Enabled', $this->fieldLabel('Enabled'))
        )));

        if ($this->isInDB()) {
            $fields->addFieldsToTab('Root.Main', [
                ReadonlyField::create('NextRunNice', $this->fieldLabel('NextRunNice'), $this->getNextRunNice()),
                ReadonlyField::create('LastRunNice', $this->fieldLabel('LastRunNice'), $this->getLastRunNice()),
            ]);
        }

        if (static::config()->get('enable_job_urls')) {
            $fields->addFieldToTab(
                'Root.Main',
                DropdownField::create(
                    'LoginID',
                    _t(__CLASS__ . '.LOGIN', 'Login for the job URL'),
                    CronLogin::get()->map('ID', 'Username')->toArray()
                )->setEmptyString(_t(__CLASS__ . '.LOGIN_EMPTY', '(shared logins)'))
            );
            if ($this->isInDB()) {
                $fields->addFieldToTab(
                    'Root.Main',
                    ReadonlyField::create('JobURL', _t(__CLASS__ . '.JOB_URL', 'Job URL'), $this->getJobURL())
                );
            }
        }

        if ($this->isInDB()) {
            $fields->addFieldToTab('Root.Runs', GridField::create(
                'Runs',
                $this->fieldLabel('Runs'),
                $this->Runs(),
                GridFieldConfig_RecordViewer::create()
            ));
            $fields->fieldByName('Root.Runs')->setTitle($this->fieldLabel('Runs'));
        }

        $this->extend('updateCMSFields', $fields);
        return $fields;
    }

    public function validate(): ValidationResult
    {
        $result = parent::validate();
        $task = (string) $this->TaskName;
        $route = trim((string) $this->Route);

        if ($task !== '' && $route !== '') {
            $result->addFieldError('Route', _t(
                __CLASS__ . '.ERROR_BOTH',
                'Choose either a task or a route, not both.'
            ));
        } elseif ($task !== '') {
            // A task may disappear with a module. That must not block switching the job off.
            $known = isset(TaskRegistry::singleton()->getTasks()[$task]);
            if (!$known && ($this->Enabled || $this->isChanged('TaskName', DataObject::CHANGE_VALUE))) {
                $result->addFieldError('TaskName', _t(__CLASS__ . '.ERROR_TASK', 'This task does not exist.'));
            }
        } elseif (!preg_match('~^/?[\w.\~%][\w.\~%/-]*(\?[^\s#]*)?$~', $route)) {
            $result->addFieldError('Route', _t(
                __CLASS__ . '.ERROR_ROUTE',
                'Choose a task or enter a path on this website, without domain and spaces.'
            ));
        }

        $schedule = trim((string) $this->Schedule);
        if ($schedule === '') {
            if (!static::config()->get('enable_job_urls')) {
                $result->addFieldError('Schedule', _t(__CLASS__ . '.ERROR_NO_SCHEDULE', 'Enter a schedule.'));
            }
        } elseif ($this->calculateNextRun() === 0) {
            $result->addFieldError('Schedule', _t(
                __CLASS__ . '.ERROR_SCHEDULE',
                'This is not a valid schedule. Example: 0 3 * * *'
            ));
        }
        return $result;
    }

    protected function onBeforeWrite()
    {
        parent::onBeforeWrite();
        foreach (['Title', 'Route', 'Schedule'] as $field) {
            $this->$field = trim((string) $this->$field);
        }
        if ($this->Title === '') {
            $this->Title = $this->TaskName
                ? TaskRegistry::singleton()->getTitle($this->TaskName)
                : $this->Route;
        }
        if (
            !$this->isInDB()
            || !$this->NextRunAt
            || $this->isChanged('Schedule', DataObject::CHANGE_VALUE)
            || $this->isChanged('Enabled', DataObject::CHANGE_VALUE)
        ) {
            $this->NextRunAt = $this->Enabled ? $this->calculateNextRun() : 0;
        }
    }

    /** Next start after now as Unix timestamp, 0 if there is none. */
    public function calculateNextRun(): int
    {
        $schedule = trim((string) $this->Schedule);
        if ($schedule === '') {
            return 0;
        }
        try {
            $zone = static::getScheduleTimezone();
            $now = (new DateTimeImmutable('@' . DBDatetime::now()->getTimestamp()))->setTimezone($zone);
            return (new CronExpression($schedule))
                ->getNextRunDate($now, 0, false, $zone->getName())
                ->getTimestamp();
        } catch (Throwable) {
            // Invalid expression, or a date that never comes such as February 31
            return 0;
        }
    }

    public static function getScheduleTimezone(): DateTimeZone
    {
        return new DateTimeZone(static::config()->get('schedule_timezone') ?: date_default_timezone_get());
    }

    /** @return string[] Arguments for vendor/bin/sake */
    public function getSakeArguments(): array
    {
        if ($this->TaskName) {
            return [$this->TaskName];
        }
        $parts = explode('?', ltrim((string) $this->Route, '/'), 2);
        // "--" makes sure that a route can never be read as an option
        return array_merge(['navigate', '--'], array_filter($parts, 'strlen'));
    }

    public function getCommand(): string
    {
        return (string) ($this->TaskName ?: $this->Route);
    }

    public function getNextRunNice(): string
    {
        if (!$this->NextRunAt) {
            return '-';
        }
        return (new DateTimeImmutable('@' . $this->NextRunAt))
            ->setTimezone(static::getScheduleTimezone())
            ->format('Y-m-d H:i');
    }

    public function getLastRunNice(): string
    {
        $run = $this->Runs()->sort('ID', 'DESC')->first();
        return $run ? $run->Created . ' - ' . $run->getStatusNice() : '-';
    }

    public function getJobURL(): string
    {
        return Director::absoluteURL(WebCronController::singleton()->Link('job/' . $this->ID));
    }
}
