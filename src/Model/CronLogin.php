<?php

namespace Kalakotra\WebCronjob\Model;

use SilverStripe\Core\Validation\ValidationResult;
use SilverStripe\Forms\CheckboxField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\PasswordField;
use SilverStripe\Forms\ReadonlyField;
use SilverStripe\Forms\TextField;
use SilverStripe\ORM\DataObject;

/**
 * Username and password for the cron URLs. Not related to CMS members.
 *
 * @property string $Username
 * @property string $PasswordHash One-way hash, the password itself is never stored
 * @property bool $IsShared May call the shared URL
 * @property string $LastUsedAt
 */
class CronLogin extends DataObject
{
    use ManagesWebCron;

    /** bcrypt ignores everything after this length */
    private const MAX_PASSWORD_BYTES = 72;

    private const MIN_PASSWORD_LENGTH = 12;

    private static string $table_name = 'WebCron_Login';

    private static array $db = [
        'Username' => 'Varchar(100)',
        'PasswordHash' => 'Varchar(255)',
        'IsShared' => 'Boolean',
        'LastUsedAt' => 'Datetime',
    ];

    private static array $defaults = ['IsShared' => true];

    private static array $indexes = [
        'Username' => ['type' => 'unique', 'columns' => ['Username']],
    ];

    private static string $default_sort = '"Username" ASC';

    private static array $searchable_fields = ['Username'];

    private static array $summary_fields = ['Username', 'LastUsedAt'];

    private ?string $passwordError = null;

    public function i18n_singular_name()
    {
        return _t(__CLASS__ . '.SINGULARNAME', 'Login');
    }

    public function i18n_plural_name()
    {
        return _t(__CLASS__ . '.PLURALNAME', 'Logins');
    }

    public function fieldLabels($includerelations = true)
    {
        return array_merge(parent::fieldLabels($includerelations), [
            'Username' => _t(__CLASS__ . '.USERNAME', 'Username'),
            'IsShared' => _t(__CLASS__ . '.SHARED', 'May call the shared URL'),
            'LastUsedAt' => _t(__CLASS__ . '.LAST_USED', 'Last call'),
        ]);
    }

    public function getTitle()
    {
        return $this->Username;
    }

    public function getCMSFields()
    {
        $fields = FieldList::create(
            TextField::create('Username', $this->fieldLabel('Username')),
            PasswordField::create('NewPassword', $this->PasswordHash
                ? _t(__CLASS__ . '.NEW_PASSWORD', 'New password')
                : _t(__CLASS__ . '.PASSWORD', 'Password'))
                ->setAttribute('autocomplete', 'new-password')
                ->setDescription(_t(
                    __CLASS__ . '.PASSWORD_HELP',
                    'At least {min} characters. Only a hash is stored, so it cannot be shown again.'
                    . ' Leave empty to keep the current password.',
                    ['min' => self::MIN_PASSWORD_LENGTH]
                ))
        );
        if (CronJob::config()->get('enable_job_urls')) {
            $fields->push(CheckboxField::create('IsShared', $this->fieldLabel('IsShared')));
        }
        if ($this->isInDB()) {
            $fields->push(ReadonlyField::create('LastUsedAt', $this->fieldLabel('LastUsedAt')));
        }
        $this->extend('updateCMSFields', $fields);
        return $fields;
    }

    /** Called by the CMS form for the NewPassword field. */
    public function saveNewPassword($password): void
    {
        $password = is_array($password) ? (string) ($password['_Password'] ?? '') : (string) $password;
        $this->passwordError = null;
        if ($password === '') {
            return;
        }
        if (mb_strlen($password) < self::MIN_PASSWORD_LENGTH || strlen($password) > self::MAX_PASSWORD_BYTES) {
            $this->passwordError = _t(
                __CLASS__ . '.ERROR_LENGTH',
                'The password must have between {min} and {max} characters.',
                ['min' => self::MIN_PASSWORD_LENGTH, 'max' => self::MAX_PASSWORD_BYTES]
            );
            return;
        }
        $this->PasswordHash = password_hash($password, PASSWORD_BCRYPT);
    }

    public function validate(): ValidationResult
    {
        $result = parent::validate();
        $username = (string) $this->Username;
        if ($username === '' || str_contains($username, ':') || $username !== trim($username)) {
            $result->addFieldError('Username', _t(
                __CLASS__ . '.ERROR_USERNAME',
                'Enter a username without colon and without spaces at the beginning or end.'
            ));
        } elseif (CronLogin::get()->filter('Username', $username)->exclude('ID', (int) $this->ID)->exists()) {
            $result->addFieldError('Username', _t(__CLASS__ . '.ERROR_EXISTS', 'This username already exists.'));
        }
        if ($this->passwordError) {
            $result->addFieldError('NewPassword', $this->passwordError);
        } elseif (!$this->PasswordHash) {
            $result->addFieldError('NewPassword', _t(__CLASS__ . '.ERROR_PASSWORD', 'Enter a password.'));
        }
        return $result;
    }
}
