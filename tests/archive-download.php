<?php
namespace SayHello\GitInstaller\Package\Helpers {
    class GitPackageManagement {
        public function getPackage($key, ...$args) { return $key === 'repo' ? $GLOBALS['package'] : null; }
    }
}
namespace SayHello\GitInstaller\Package {
    class GitPackages {
        public static function getProvider($provider) { return $provider === 'github' ? $GLOBALS['provider'] : null; }
    }
}
namespace {
    class WP_Error {
        public $code;
        public function __construct($code, ...$args) { $this->code = $code; }
    }
    class WP_Http {
        public static function make_absolute_url($url, $base) { return $url; }
    }
    function __($text, ...$args) { return $text; }
    function is_wp_error($value) { return $value instanceof WP_Error; }
    function trailingslashit($value) { return rtrim($value, '/') . '/'; }
    function wp_tempnam($name) { $path = tempnam($GLOBALS['root'], 'archive-'); $GLOBALS['temps'][] = $path; return $path; }
    function current_user_can($cap) { return $GLOBALS['allowed']; }
    function wp_doing_cron() { return false; }
    function wp_remote_retrieve_response_code($response) { return $response['code']; }
    function wp_remote_retrieve_header($response, $header) { return $response[$header] ?? ''; }
    function wp_safe_remote_get($url, $args) {
        $GLOBALS['requests'][] = [$url, $args];
        $reply = array_shift($GLOBALS['responses']);
        if ($reply instanceof WP_Error) return $reply;
        if ($reply['code'] === 200) copy($GLOBALS['fixtureZip'], $args['filename']);
        return $reply;
    }
    require __DIR__ . '/../src/FsHelpers.php';
    require __DIR__ . '/../src/Package/Updater.php';
    use SayHello\GitInstaller\FsHelpers;
    use SayHello\GitInstaller\Package\PackageArchive;
    function check($condition, $label) { if (!$condition) throw new RuntimeException($label); }
    function fixtureZip(array $entries, $symlink = false) {
        $zip = new ZipArchive(); $zip->open($GLOBALS['fixtureZip'], ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($entries as $name => $body) $zip->addFromString($name, $body);
        if ($symlink) $zip->setExternalAttributesName('root/link', ZipArchive::OPSYS_UNIX, 0120777 << 16);
        $zip->close();
    }
    function resetRequests($responses = [['code' => 200]]) { $GLOBALS['responses'] = $responses; $GLOBALS['requests'] = []; }
    $root = sys_get_temp_dir() . '/shgi-archive-test-' . bin2hex(random_bytes(6)); mkdir($root);
    $fixtureZip = $root . '/fixture.zip'; $temps = []; $allowed = true;
    $package = ['key' => 'repo', 'provider' => 'github', 'activeBranch' => 'main', 'dir' => 'packages/demo/', 'theme' => false,
        'branches' => ['main' => ['zip' => 'https://api.github.com/repos/example/repo/zipball/main']]];
    $provider = new class {
        public function authenticateRequest($url) { return [$url, ['headers' => ['Authorization' => 'Bearer fixture-token']]]; }
    };
    try {
        fixtureZip(['root/packages/demo/plugin.php' => "<?php\n/* Plugin Name: Test */", 'root/ignored.txt' => 'outside subdirectory']);
        resetRequests();
        $path = PackageArchive::forUpgrader($package, $provider);
        check(is_string($path) && is_file($path), 'No package ZIP produced');
        $zip = new ZipArchive(); check($zip->open($path) === true, 'Invalid output ZIP');
        check($zip->numFiles === 1 && $zip->locateName('repo/plugin.php') !== false, 'Subdirectory package not rooted at configured key'); $zip->close(); unlink($path);
        check($requests[0][1]['stream'] === true && $requests[0][1]['redirection'] === 0, 'Archive not safely streamed');
        resetRequests([['code' => 302, 'location' => 'https://codeload.github.com/example/repo/zip/main'], ['code' => 200]]);
        check(PackageArchive::stage($package, $provider, $root . '/redirected', 'main') === true, 'Provider redirect failed');
        check(empty($requests[1][1]['headers']), 'Credentials forwarded to another host');
        resetRequests([['code' => 302, 'location' => 'http://example.org/archive.zip']]);
        check(is_wp_error(PackageArchive::stage($package, $provider, $root . '/downgrade', 'main')) && count($requests) === 1, 'HTTPS downgrade accepted');
        resetRequests(); $invalid = $package; $invalid['branches']['main']['zip'] = 'https://example.org/arbitrary.zip';
        check(is_wp_error(PackageArchive::stage($invalid, $provider, $root . '/invalid', 'main')) && !$requests, 'Arbitrary archive host accepted');
        resetRequests(); $invalid = $package; $invalid['dir'] = '../private';
        check(is_wp_error(PackageArchive::stage($invalid, $provider, $root . '/invalid', 'main')) && !$requests, 'Subdirectory traversal accepted');
        foreach ([['code' => 403], new WP_Error('network')] as $failure) {
            resetRequests([$failure]); check(is_wp_error(PackageArchive::forUpgrader($package, $provider)), 'Download failure ignored');
        }
        foreach ([['../escaped.php' => 'x'], ['root/../../escaped.php' => 'x'], ['/absolute.php' => 'x'], ['root\\escape.php' => 'x']] as $entries) {
            fixtureZip($entries); resetRequests(); check(is_wp_error(PackageArchive::forUpgrader($package, $provider)), 'Unsafe ZIP path accepted');
        }
        fixtureZip(['root/link' => '/etc/passwd'], true); resetRequests();
        check(is_wp_error(PackageArchive::forUpgrader($package, $provider)), 'ZIP symlink accepted');
        file_put_contents($fixtureZip, 'not a zip'); resetRequests();
        check(is_wp_error(PackageArchive::forUpgrader($package, $provider)), 'Corrupt ZIP accepted');
        fixtureZip(['root/other/plugin.php' => 'x']); resetRequests();
        check(is_wp_error(PackageArchive::forUpgrader($package, $provider)), 'Missing subdirectory accepted');
        fixtureZip(['root/plugin.php' => 'no plugin header']); $invalid = $package; $invalid['dir'] = ''; resetRequests();
        check(is_wp_error(PackageArchive::forUpgrader($invalid, $provider)), 'Missing plugin header accepted');
        fixtureZip(['root/style.css' => "/* Theme Name: Fixture */"]); $theme = $package; $theme['dir'] = ''; $theme['theme'] = true; resetRequests();
        $path = PackageArchive::forUpgrader($theme, $provider); check(is_string($path), 'Theme archive failed'); unlink($path);
        fixtureZip(['root/plugin.php' => "<?php\n/* Plugin Name: Fixture */"]);
        foreach (['gitlab' => 'https://gitlab.com/api/v4/projects/123/repository/archive.zip?sha=main',
            'bitbucket' => 'https://bitbucket.org/example/repo/get/main.zip'] as $name => $url) {
            $other = $package; $other['dir'] = ''; $other['provider'] = $name; $other['branches']['main']['zip'] = $url; resetRequests();
            $path = PackageArchive::forUpgrader($other, $provider); check(is_string($path), "$name archive failed"); unlink($path);
        }
        $updater = (new ReflectionClass(SayHello\GitInstaller\Package\Updater::class))->newInstanceWithoutConstructor();
        $updater->packages = new SayHello\GitInstaller\Package\Helpers\GitPackageManagement();
        resetRequests(); $uri = $updater->getPackageZipUrl('repo');
        check($uri === 'shgi-package://repo/main' && !$requests && strpos($uri, 'fixture-token') === false, 'Read performed HTTP or leaked credentials');
        check($updater->preDownload(false, 'https://example.org/package.zip', null) === false, 'Unrelated download intercepted');
        $allowed = false; check(is_wp_error($updater->preDownload(false, $uri, null)) && !$requests, 'Unauthorized upgrade downloaded files');
        $allowed = true; check(is_wp_error($updater->preDownload(false, 'shgi-package://repo/stale', null)) && !$requests, 'Stale branch downloaded');
        $existing = new WP_Error('other-filter'); check($updater->preDownload($existing, $uri, null) === $existing, 'Existing upgrader response overwritten');
        fixtureZip(['root/packages/demo/plugin.php' => "<?php\n/* Plugin Name: Test */"]); resetRequests();
        $path = $updater->preDownload(false, $uri, null); check(is_string($path), 'Authorized upgrade failed'); unlink($path);
        foreach ($temps as $temp) check(!file_exists($temp) && !is_dir($temp . '-files') && !is_dir($temp . '-package'), 'Temporary artifact leaked');
        echo "Archive transport, traversal, credentials, upgrader permissions and cleanup checks passed\n";
    } finally { FsHelpers::removeDir($root); }
}
