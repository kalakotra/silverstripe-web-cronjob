<?php

/**
 * Started by PhpBinary with a candidate binary to prove that it can really run
 * scripts with arguments. Prints nothing useful when opened in a browser.
 */

if (isset($argv[1])) {
    echo implode('|', [
        'WEBCRON-PROBE',
        PHP_VERSION_ID,
        function_exists('proc_open') ? 'proc_open' : 'no-proc_open',
        $argv[1],
    ]) . "\n";
}
