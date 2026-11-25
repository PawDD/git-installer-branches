<?php
require '/tmp/wordpress/wp-load.php';
require __DIR__ . '/transport.php';
use SayHello\GitInstaller\Package\Helpers\OptionLease;
$mode = $argv[1]; $barrier = $argv[2];
file_put_contents($barrier . '.ready', "ready\n", FILE_APPEND | LOCK_EX);
while (!file_exists($barrier)) usleep(1000);
if ($mode === 'lease') {
    $lease = OptionLease::acquire('shgi_integration_lease', 60);
    file_put_contents($barrier . '.attempted', "attempted\n", FILE_APPEND | LOCK_EX);
    if ($lease) {
        file_put_contents($barrier . '.winners', "winner\n", FILE_APPEND | LOCK_EX);
        while (count(file($barrier . '.attempted')) < 8) usleep(1000);
        OptionLease::release('shgi_integration_lease', $lease);
    }
} else {
    add_filter('pre_http_request', function ($reply, $args, $url) use ($barrier) {
        file_put_contents($barrier . '.http', $url . "\n", FILE_APPEND | LOCK_EX);
        usleep(100000);
        return $reply;
    }, 20, 3);
    sayhelloGitInstaller()->GitPackages->refreshRepositoryMetadata('fixture-package');
}
