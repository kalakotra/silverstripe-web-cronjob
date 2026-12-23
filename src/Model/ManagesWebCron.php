<?php

namespace Kalakotra\WebCronjob\Model;

use Kalakotra\WebCronjob\Admin\WebCronAdmin;
use SilverStripe\Security\Permission;

/** Everybody who may open the web cron section may manage its records. */
trait ManagesWebCron
{
    private function canManage($member): bool
    {
        return (bool) Permission::check('CMS_ACCESS_' . WebCronAdmin::class, 'any', $member);
    }

    public function canView($member = null)
    {
        return $this->canManage($member);
    }

    public function canEdit($member = null)
    {
        return $this->canManage($member);
    }

    public function canDelete($member = null)
    {
        return $this->canManage($member);
    }

    public function canCreate($member = null, $context = [])
    {
        return $this->canManage($member);
    }
}
