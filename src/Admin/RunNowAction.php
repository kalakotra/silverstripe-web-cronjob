<?php

namespace Kalakotra\WebCronjob\Admin;

use Kalakotra\WebCronjob\Model\CronRun;
use Kalakotra\WebCronjob\Service\Scheduler;
use SilverStripe\Control\Controller;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Forms\GridField\AbstractGridFieldComponent;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridField_ActionProvider;
use SilverStripe\Forms\GridField\GridField_ColumnProvider;
use SilverStripe\Forms\GridField\GridField_FormAction;
use Throwable;

/** "Run now" button for each job in the list. */
class RunNowAction extends AbstractGridFieldComponent implements GridField_ColumnProvider, GridField_ActionProvider
{
    public function augmentColumns($gridField, &$columns)
    {
        array_splice($columns, -1, 0, ['RunNow']);
    }

    public function getColumnsHandled($gridField)
    {
        return ['RunNow'];
    }

    public function getColumnMetadata($gridField, $columnName)
    {
        return ['title' => ''];
    }

    public function getColumnAttributes($gridField, $record, $columnName)
    {
        return ['class' => 'grid-field__col-compact'];
    }

    public function getColumnContent($gridField, $record, $columnName)
    {
        if (!$record->canEdit()) {
            return '';
        }
        return GridField_FormAction::create(
            $gridField,
            'RunNow' . $record->ID,
            _t(__CLASS__ . '.RUN', 'Run now'),
            'webcronrun',
            ['RecordID' => $record->ID]
        )->addExtraClass('btn btn-outline-primary btn-sm')->Field();
    }

    public function getActions($gridField)
    {
        return ['webcronrun'];
    }

    public function handleAction(GridField $gridField, $actionName, $arguments, $data)
    {
        $job = $gridField->getList()->byID((int) $arguments['RecordID']);
        if (!$job || !$job->canEdit()) {
            return;
        }
        try {
            $run = Scheduler::singleton()->trigger($job, CronRun::TRIGGER_MANUAL);
        } catch (Throwable $e) {
            throw new ValidationException($e->getMessage());
        }
        Controller::curr()->getResponse()->setStatusCode(200, $run
            ? _t(__CLASS__ . '.STARTED', 'Started. The result will appear in the log.')
            : _t(__CLASS__ . '.RUNNING', 'This job is already running.'));
    }
}
