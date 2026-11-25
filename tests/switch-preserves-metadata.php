<?php
// Run with: php tests/switch-preserves-metadata.php
namespace SayHello\GitInstaller {
    class Helpers {
        public static string $authAdmin = 'manage_options';
        public static function addLog(...$args) {}
        public static function useMustUsePlugins() { return false; }
    }
    class FsHelpers {
        public static function removeDir($dir) {}
        public static function isInMaintenanceMode() { return false; }
        public static function maintenanceMode($value) {}
        public static function moveDir($from, $to) { return true; }
    }
}
namespace SayHello\GitInstaller\Package\Provider {
    class Github {
        public static string $provider = 'github';
        public static function validateUrl($url) { return true; }
        public static function export() { return new self(); }
        public function validateDir($url, $branch, $dir) {
            $GLOBALS['remoteCalls'][] = [$url, $branch];
            return [['file' => 'plugin.php', 'fileUrl' => 'https://example.org/plugin.php',
                'content' => "Plugin Name: Test\nVersion: 2.0"]];
        }
    }
}
namespace {
    require __DIR__ . '/support/options.php';
    $fixture = sys_get_temp_dir() . '/shgi-switch-' . uniqid();
    mkdir($fixture . '/wp-admin/includes', 0777, true);
    file_put_contents($fixture . '/wp-admin/includes/plugin.php', '<?php');
    define('ABSPATH', $fixture . '/');
    define('WP_PLUGIN_DIR', $fixture . '/plugins');
    define('MINUTE_IN_SECONDS', 60);
    define('DAY_IN_SECONDS', 86400);
    function wp_cache_flush() {
        // Model persistent object cache: transients disappear on a global flush.
        $GLOBALS['transients'] = [];
        throw new \RuntimeException('Global cache flush destroyed repository metadata');
    }
    function search_theme_directories(...$args) { throw new \RuntimeException('Unexpected theme cache flush'); }
    function get_option($key, $default = []) { return $GLOBALS['options'][$key] ?? $default; }
    function update_option($key, $value) { $GLOBALS['options'][$key] = $value; return true; }
    function get_plugins() { return ['repo/plugin.php' => ['Version' => $GLOBALS['installedVersion']]]; }
    function wp_get_themes() { return []; }
    function get_site_transient($key) { return $GLOBALS['transients'][$key] ?? false; }
    function set_site_transient($key, $value, $ttl) { $GLOBALS['transients'][$key] = $value; }
    function delete_site_transient($key) { unset($GLOBALS['transients'][$key]); }
    function wp_next_scheduled($hook, $args) { return $GLOBALS['scheduled'][$args[0]] ?? false; }
    function wp_schedule_single_event($time, $hook, $args) { $GLOBALS['scheduled'][$args[0]] = $time; }
    function wp_clean_plugins_cache($clearUpdates) {
        if ($clearUpdates) throw new \RuntimeException('Unrelated update cache invalidated');
        $GLOBALS['installedVersion'] = '2.0';
    }
    function trailingslashit($value) { return rtrim($value, '/') . '/'; }
    function wp_generate_password(...$args) { return 'test'; }
    function do_action(...$args) {}
    function is_wp_error($value) { return false; }
    function sanitize_text_field($value) { return $value; }
    function wp_unslash($value) { return $value; }
    function _cleanup_header_comment($value) { return trim($value); }
    require __DIR__ . '/../src/Package/Helpers/GitPackageManagement.php';
    require __DIR__ . '/../src/Package/GitPackages.php';
    class SwitchPackages extends \SayHello\GitInstaller\Package\GitPackages {
        public function loadNewPackageFiles($key, $target, $branchOverride = '') { return true; }
    }
    function check($condition, $label) {
        if (!$condition) throw new \RuntimeException($label);
    }
    try {
        $manager = new \SayHello\GitInstaller\Package\Helpers\GitPackageManagement();
        $package = ['key' => 'repo', 'provider' => 'github', 'baseUrl' => 'https://github.com/test/repo',
            'dir' => '', 'theme' => false, 'saveAsMustUsePlugin' => false,
            'activeBranch' => 'main', 'branchProfiles' => ['main', 'other']];
        $GLOBALS['options'] = [$manager->repo_option => ['repo' => $package], $manager->deploy_option => ['repo' => 'test']];
        $GLOBALS['installedVersion'] = '1.0';
        $GLOBALS['remoteCalls'] = []; $GLOBALS['scheduled'] = [];
        $cacheKey = 'shgi_metadata_v2_' . md5($package['baseUrl'] . '||main|other');
        $original = ['checkedAt' => time() - 61, 'profiles' => [
            'main' => ['status' => 'ready', 'version' => '1.0', 'headers' => ['version' => '1.0']],
            'other' => ['status' => 'ready', 'version' => '1.5', 'headers' => ['version' => '1.5']],
        ]];
        $GLOBALS['transients'] = [$cacheKey => $original, 'unrelated' => ['version' => '9.0']];
        $handler = new SwitchPackages(); $handler->packages = $manager;
        $_GET = ['key' => 'test', 'ref' => 'update-trigger', 'profile' => 'other'];
        $request = new class(['slug' => 'repo']) extends \ArrayObject {
            public function get_header($name) { return ''; }
        };
        $result = $handler->updateRepo($request);
        check($result['activeBranch'] === 'other' && $result['version'] === '2.0', 'Switch installs and selects target branch');
        check($result['branchVersions'] === ['main' => '1.0', 'other' => '2.0'], 'Switch retains other profiles and refreshes selected version');
        check($GLOBALS['transients'][$cacheKey]['profiles']['main'] === $original['profiles']['main'], 'Inactive profile metadata stays intact');
        check($GLOBALS['transients']['unrelated'] === ['version' => '9.0'], 'Other repositories retain metadata');
        check($GLOBALS['remoteCalls'] === [[$package['baseUrl'], 'other']], 'Only selected repository and branch are validated once');
        check(count($GLOBALS['scheduled']) === 1, 'Stale metadata schedules a background refresh');
        foreach (['full', 'expired', 'empty'] as $state) {
            if ($state === 'full') $GLOBALS['transients'][$cacheKey]['checkedAt'] = time();
            if ($state === 'expired') $GLOBALS['transients'][$cacheKey]['checkedAt'] = time() - 61;
            if ($state === 'empty') unset($GLOBALS['transients'][$cacheKey]);
            $manager->getPackage('repo', false, true);
            $handler->getRepos(); $handler->getRepos();
            check(count($GLOBALS['remoteCalls']) === 1, "$state cache reads perform zero HTTP");
            check(count($GLOBALS['scheduled']) === 1, "$state cache reads deduplicate background jobs");
        }
        echo "PASS switch preserves metadata with real configuration storage, refreshes selected version and avoids global cache flushes\n";
    } finally {
        unlink($fixture . '/wp-admin/includes/plugin.php');
        rmdir($fixture . '/wp-admin/includes'); rmdir($fixture . '/wp-admin'); rmdir($fixture);
    }
}
