<?php

namespace Kalakotra\WebCronjob\Service;

use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;

/** Finds a PHP binary for background processes and proves that it works. */
class PhpBinary
{
    use Configurable;
    use Injectable;

    /** Set this in YAML if the binary is not found. Nothing else is tried then. */
    private static ?string $php_binary = null;

    /** {v} becomes 84, {V} becomes 8.4: the version that runs the website comes first. */
    private static array $candidates = [
        '/usr/bin/php{v}',
        '/usr/bin/php{V}',
        '/usr/local/bin/php{v}',
        '/usr/local/bin/php{V}',
        '/opt/plesk/php/{V}/bin/php',
        '/opt/cpanel/ea-php{v}/root/usr/bin/php',
        '/opt/alt/php{v}/usr/bin/php',
        PHP_BINDIR . '/php',
        '/usr/local/bin/php',
        '/usr/bin/php',
        '/usr/bin/php84',
        '/usr/bin/php83',
    ];

    private ?string $problem = null;

    private string|false|null $found = false;

    public function find(): ?string
    {
        if ($this->found !== false) {
            return $this->found;
        }
        if (!function_exists('exec')) {
            $this->problem = 'The PHP function exec() is disabled on this server.'
                . ' Background processes cannot be started without it.';
            return $this->found = null;
        }

        $configured = static::config()->get('php_binary');
        $candidates = $configured ? [$configured] : static::config()->get('candidates');
        $this->problem = 'No usable PHP binary found. Tried: ' . implode(', ', array_unique(array_map(
            $this->expand(...),
            $candidates
        ))) . '. Set ' . static::class . '.php_binary in YAML.';

        foreach (array_unique(array_map($this->expand(...), $candidates)) as $binary) {
            if ($this->works($binary)) {
                $this->problem = null;
                return $this->found = $binary;
            }
        }
        return $this->found = null;
    }

    /** Why find() returned null */
    public function getProblem(): ?string
    {
        $this->find();
        return $this->problem;
    }

    /**
     * Shell prefix that removes the data of the web request from the environment.
     * It contains the cron password, and a CGI binary would treat it as its own request.
     */
    public static function cleanEnvironmentPrefix(?array $environment = null): string
    {
        $prefix = 'env';
        foreach (array_keys($environment ?? getenv()) as $name) {
            if (preg_match(
                '/^(HTTP_|REQUEST_|REDIRECT_|SCRIPT_|SERVER_|REMOTE_|CONTENT_|PHP_AUTH_|PATH_(INFO|TRANSLATED)$'
                . '|QUERY_STRING$|GATEWAY_INTERFACE$|DOCUMENT_|AUTH_TYPE$|ORIG_)[A-Za-z0-9_]*$/',
                (string) $name
            )) {
                $prefix .= ' -u ' . escapeshellarg($name);
            }
        }
        return $prefix;
    }

    private function expand(string $candidate): string
    {
        return strtr($candidate, [
            '{v}' => PHP_MAJOR_VERSION . PHP_MINOR_VERSION,
            '{V}' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
        ]);
    }

    private function works(string $binary): bool
    {
        $token = bin2hex(random_bytes(8));
        $output = [];
        exec(implode(' ', [
            static::cleanEnvironmentPrefix(),
            escapeshellarg($binary),
            escapeshellarg(dirname(__DIR__, 2) . '/bin/probe.php'),
            $token,
            '2>/dev/null </dev/null',
        ]), $output);
        if (!preg_match('/WEBCRON-PROBE\|(\d+)\|(\S+)\|' . $token . '/', implode("\n", $output), $match)) {
            return false;
        }
        if ((int) $match[1] < 80300) {
            return false;
        }
        if ($match[2] !== 'proc_open') {
            $this->problem = "The PHP function proc_open() is disabled for $binary.";
            return false;
        }
        return true;
    }
}
