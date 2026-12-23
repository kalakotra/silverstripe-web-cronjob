<?php

namespace Kalakotra\WebCronjob\Admin;

use Kalakotra\WebCronjob\Control\WebCronController;
use Kalakotra\WebCronjob\Model\CronJob;
use Kalakotra\WebCronjob\Model\CronLogin;
use Kalakotra\WebCronjob\Model\CronRun;
use Kalakotra\WebCronjob\Service\PhpBinary;
use SilverStripe\Admin\ModelAdmin;
use SilverStripe\Control\Director;
use SilverStripe\Core\Convert;
use SilverStripe\Forms\GridField\GridFieldConfig;
use SilverStripe\Forms\GridField\GridFieldExportButton;
use SilverStripe\Forms\GridField\GridFieldPrintButton;
use SilverStripe\Forms\LiteralField;
use SilverStripe\ORM\FieldType\DBDatetime;

class WebCronAdmin extends ModelAdmin
{
    private static string $url_segment = 'webcron';

    private static string $menu_title = 'Web Cron';

    private static string $menu_icon_class = 'font-icon-clock';

    private static array $managed_models = [
        CronJob::class,
        CronRun::class,
        CronLogin::class,
    ];

    /** No CSV import */
    private static array $model_importers = [];

    public $showImportForm = false;

    public function getEditForm($id = null, $fields = null)
    {
        $form = parent::getEditForm($id, $fields);
        if ($this->modelClass === CronJob::class) {
            $form->Fields()->unshift(LiteralField::create('WebCronStatus', $this->renderStatus()));
        }
        return $form;
    }

    protected function getGridFieldConfig(): GridFieldConfig
    {
        $config = parent::getGridFieldConfig();
        $config->removeComponentsByType([GridFieldExportButton::class, GridFieldPrintButton::class]);
        if ($this->modelClass === CronJob::class) {
            $config->addComponent(new RunNowAction());
        }
        return $config;
    }

    /** The URL for cron-job.org and everything that would keep jobs from running. */
    private function renderStatus(): string
    {
        $url = Director::absoluteURL(WebCronController::singleton()->Link());
        $html = $this->alert('info', _t(
            __CLASS__ . '.URL_HELP',
            'Call this address every minute, with a username and password from the "Logins" tab:'
        ) . ' ' . $url);

        $problem = PhpBinary::singleton()->getProblem();
        if ($problem) {
            $html .= $this->alert('danger', $problem);
        }
        if (!str_starts_with($url, 'https://')) {
            $html .= $this->alert('warning', _t(
                __CLASS__ . '.NO_HTTPS',
                'This address does not use HTTPS. The password would be sent unprotected.'
            ));
        }
        $logins = CronLogin::get()->filter('IsShared', true);
        $lastCall = $logins->max('LastUsedAt');
        if (!$logins->exists()) {
            $html .= $this->alert('warning', _t(
                __CLASS__ . '.NO_LOGIN',
                'There is no login yet. Create one in the "Logins" tab.'
            ));
        } elseif (!$lastCall) {
            $html .= $this->alert('warning', _t(__CLASS__ . '.NO_CALL', 'The address has not been called yet.'));
        } elseif (DBDatetime::now()->getTimestamp() - strtotime($lastCall) > 600) {
            $html .= $this->alert('warning', _t(
                __CLASS__ . '.OLD_CALL',
                'The last call was at {time}. Check whether the cron service is still active.',
                ['time' => $lastCall]
            ));
        }
        return $html;
    }

    private function alert(string $type, string $message): string
    {
        return sprintf('<p class="alert alert-%s">%s</p>', $type, Convert::raw2xml($message));
    }
}
