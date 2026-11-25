<?php
require '/tmp/wordpress/wp-load.php';
require __DIR__ . '/transport.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
use SayHello\GitInstaller\Package\Helpers\OptionLease;
function check($condition, $label) { if (!$condition) throw new RuntimeException($label); }
function concurrent($mode) {
    $barrier = '/tmp/shgi-barrier-' . bin2hex(random_bytes(6)); $workers = [];
    for ($i = 0; $i < 8; $i++) {
        $command = [PHP_BINARY, __DIR__ . '/worker.php', $mode, $barrier];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        check(is_resource($process), 'Could not start concurrent worker');
        fclose($pipes[0]); $workers[] = [$process, $pipes];
    }
    $deadline = time() + 30;
    while (!is_file($barrier . '.ready') || count(file($barrier . '.ready')) < 8) {
        if (time() > $deadline) throw new RuntimeException('Workers did not reach barrier');
        usleep(10000);
    }
    touch($barrier);
    foreach ($workers as [$process, $pipes]) {
        $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        check(proc_close($process) === 0, 'Worker failed: ' . $out . $err);
    }
    return $barrier;
}
wp_set_current_user(get_user_by('login', 'fixture-admin')->ID);
$dir = WP_PLUGIN_DIR . '/fixture-package'; mkdir($dir);
file_put_contents($dir . '/plugin.php', "<?php\n/*\nPlugin Name: Fixture\nVersion: 1.0\n*/");
$package = ['key' => 'fixture-package', 'provider' => 'github', 'baseUrl' => 'https://github.com/example/repo',
    'name' => 'Fixture', 'dir' => '', 'theme' => false, 'saveAsMustUsePlugin' => false, 'headersFile' => 'plugin.php',
    'activeBranch' => 'main', 'branchProfiles' => ['main'], 'postupdateHooks' => [],
    'branches' => ['main' => ['name' => 'main', 'default' => true, 'zip' => 'https://api.github.com/repos/example/repo/zipball/main']]];
$manager = sayhelloGitInstaller()->GitPackages->packages;
update_option($manager->repo_option, ['fixture-package' => $package]);
update_option($manager->deploy_option, ['fixture-package' => 'fixture-only-key']);
$barrier = concurrent('lease');
check(count(file($barrier . '.winners')) === 1, 'SQL lease admitted concurrent owners');
echo "PASS: eight SQL contenders, one lease owner\n";
$barrier = concurrent('metadata');
$http = file($barrier . '.http', FILE_IGNORE_NEW_LINES);
check(count($http) === 5, 'Concurrent metadata refresh duplicated external requests: ' . count($http));
echo "PASS: eight metadata workers share one five-request refresh\n";
$manager->getPackages(false);
$httpCalls = 0;
add_filter('pre_http_request', function ($reply) use (&$httpCalls) { $httpCalls++; return $reply; }, 30);
foreach (['warm', 'expired', 'empty'] as $state) {
    $key = 'shgi_metadata_v2_' . md5($package['baseUrl'] . '||main');
    $metadata = get_site_transient($key);
    if ($state === 'expired') { $metadata['checkedAt'] = time() - 3600; set_site_transient($key, $metadata, DAY_IN_SECONDS); }
    if ($state === 'empty') delete_site_transient($key);
    sayhelloGitInstaller()->GitPackages->footerJsVars([]);
    sayhelloGitInstaller()->GitPackages->getRepos();
    sayhelloGitInstaller()->Updater->getAvailableUpdateCount();
    sayhelloGitInstaller()->Updater->updatePlugins((object) ['checked' => ['fixture-package/plugin.php' => '1.0']]);
    check($httpCalls === 0, "$state admin reads performed HTTP");
}
echo "PASS: real WordPress reads perform zero HTTP with warm, expired and empty metadata\n";
$nonceRequest = new WP_REST_Request('POST', '/git-installer/v1/git-packages-refresh/fixture-package');
wp_set_current_user(0);
$response = rest_do_request($nonceRequest); check($response->get_status() >= 400, 'Anonymous REST refresh permitted');
$subscriber = wp_create_user('fixture-subscriber', bin2hex(random_bytes(16)), 'subscriber@example.invalid');
wp_set_current_user($subscriber);
$response = rest_do_request($nonceRequest); check($response->get_status() === 403, 'Subscriber REST refresh permitted');
ob_start(); sayhelloGitInstaller()->Assets->addAdminAssets(); $output = ob_get_clean();
check($output === '' && !wp_script_is('shgi-admin-script', 'enqueued'), 'Subscriber received admin script/settings');
wp_set_current_user(get_user_by('login', 'fixture-admin')->ID);
$zip = new ZipArchive(); $zip->open('/tmp/shgi-fixture.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE);
$zip->addFromString('root/plugin.php', "<?php\n/*\nPlugin Name: Fixture\nVersion: 2.0\n*/"); $zip->close();
$skin = new Automatic_Upgrader_Skin(); $upgrader = new Plugin_Upgrader($skin);
$download = $upgrader->download_package(sayhelloGitInstaller()->Updater->getPackageZipUrl('fixture-package'));
check(is_string($download) && is_file($download), 'WP_Upgrader download hook failed'); unlink($download);
// Exercise WordPress native package installation, not just the hook callback.
set_site_transient($key, ['checkedAt' => time(), 'profiles' => ['main' => ['headers' => [
    'plugin' => 'Fixture', 'version' => '2.0', 'requires-at-least' => '6.1', 'requires-php' => '7.4',
]]]], DAY_IN_SECONDS);
sayhelloGitInstaller()->Updater->packages->getPackages(false);
$updates = sayhelloGitInstaller()->Updater->updatePlugins((object) ['checked' => ['fixture-package/plugin.php' => '1.0'], 'response' => []]);
set_site_transient('update_plugins', $updates);
$result = $upgrader->upgrade('fixture-package/plugin.php', ['clear_update_cache' => false]);
check($result === true, 'Native plugin upgrade failed: ' . print_r($result, true));
wp_clean_plugins_cache(false);
check(get_plugins()['fixture-package/plugin.php']['Version'] === '2.0', 'Native upgrade did not install expected files');
echo "PASS: native WP_Upgrader downloads and installs the saved package\n";
// Retired public endpoint can do no work even with caller-supplied parameters.
$process = proc_open([PHP_BINARY, WP_PLUGIN_DIR . '/git-installer/public/fetchPackageZip.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
check(stream_get_contents($pipes[1]) === '' && stream_get_contents($pipes[2]) === '', 'Retired endpoint produced output/errors');
fclose($pipes[1]); fclose($pipes[2]); check(proc_close($process) === 0, 'Retired endpoint failed');
echo "WordPress integration passed on $wp_version / PHP " . PHP_VERSION . "\n";
