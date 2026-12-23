<?php

namespace Kalakotra\WebCronjob\Service;

use Kalakotra\WebCronjob\Model\CronJob;
use Kalakotra\WebCronjob\Model\CronLogin;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Core\Cache\RateLimiter;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\ORM\FieldType\DBDatetime;

/** Checks HTTP Basic Auth against the cron logins. */
class LoginCheck
{
    use Configurable;
    use Injectable;

    /** Wrong passwords per username and IP address before the login is blocked */
    private static int $max_failures = 10;

    /** Minutes until failures are forgotten */
    private static int $block_minutes = 5;

    /** Compared when the username is unknown, so that the answer takes equally long */
    private const DUMMY_HASH = '$2y$10$usesomesillystringforsalt.O6ZLSHDHfJWnvKq8/rjvQp8E7rm2W2';

    /**
     * @param CronJob|null $job Null for the shared URL
     * @return int HTTP status: 200, 401 or 429
     */
    public function check(HTTPRequest $request, ?CronJob $job = null): int
    {
        $username = (string) $request->getHeader('PHP_AUTH_USER');
        $password = (string) $request->getHeader('PHP_AUTH_PW');
        if ($username === '') {
            return 401;
        }

        $limiter = RateLimiter::create(
            'webcron-' . md5($request->getIP() . '|' . mb_strtolower($username)),
            static::config()->get('max_failures'),
            static::config()->get('block_minutes')
        );
        if (!$limiter->canAccess()) {
            return 429;
        }

        $logins = CronLogin::get()->filter('Username', $username);
        // A job with its own login accepts only that one
        $logins = $job && $job->LoginID
            ? $logins->filter('ID', $job->LoginID)
            : $logins->filter('IsShared', true);
        $login = $logins->first();

        if (!password_verify($password, $login ? $login->PasswordHash : self::DUMMY_HASH) || !$login) {
            $limiter->hit();
            return 401;
        }
        $login->LastUsedAt = DBDatetime::now()->getValue();
        $login->write();
        return 200;
    }
}
