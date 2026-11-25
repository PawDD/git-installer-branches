<?php
// Run with: php tests/update-installed-version.php
namespace SayHello\GitInstaller\Package\Helpers {
    class GitPackageManagement {
        private ?array $cache = null;
        public function getDeployKey($key) { return 'test'; }
        public function getPackages($cache = true, $flush = false) {
            if ($flush) throw new \RuntimeException('Global cache flush requested');
            if (!$cache || !$this->cache) $this->cache = ['repo' => [
                'key' => 'repo', 'provider' => 'github', 'baseUrl' => 'https://github.com/test/repo',
                'dir' => '', 'theme' => false, 'saveAsMustUsePlugin' => false,
                'activeBranch' => 'main', 'branchProfiles' => ['main', 'other'],
                'version' => $GLOBALS['installedVersion'],
            ]];
            return $this->cache;
        }
        public function getPackage($key, $cache = true, $flush = false) { return $this->getPackages($cache, $flush)[$key]; }
        public function getPackagesArray() { return array_values($this->getPackages()); }
    }
}
namespace SayHello\GitInstaller {
    class FsHelpers {
        public static function removeDir($dir) {}
        public static function isInMaintenanceMode() { return false; }
        public static function maintenanceMode($value) {}
        public static function moveDir($from, $to) { return true; }
    }
    class Helpers {
        public static string $authAdmin = 'manage_options'; public static function useMustUsePlugins() { return false; } }
}
namespace {
    require __DIR__ . '/support/options.php';
    define('WP_PLUGIN_DIR', '/unused/plugins');
    define('MINUTE_IN_SECONDS', 60);
    function trailingslashit($value) { return rtrim($value, '/') . '/'; }
    function wp_generate_password(...$args) { return 'test'; }
    function do_action(...$args) {}
    function is_wp_error($value) { return false; }
    function wp_clean_plugins_cache($clearUpdates) {
        if ($clearUpdates) throw new \RuntimeException('Unrelated update cache invalidated');
        $GLOBALS['installedVersion'] = '2.0';
        $GLOBALS['invalidations']++;
    }
    function get_site_transient($key) { return ['checkedAt' => time(), 'profiles' => [
        'main' => ['status' => 'ready', 'version' => '2.0'],
        'other' => ['status' => 'ready', 'version' => '9.0'],
    ]]; }
    require __DIR__ . '/../src/Package/GitPackages.php';
    class TestPackages extends \SayHello\GitInstaller\Package\GitPackages {
        public function loadNewPackageFiles($key, $target, $branchOverride = '') { return true; }
    }
    $GLOBALS['installedVersion'] = '1.0'; $GLOBALS['invalidations'] = 0;
    $handler = new TestPackages();
    $handler->packages = new \SayHello\GitInstaller\Package\Helpers\GitPackageManagement();
    $_GET = ['key' => 'test', 'ref' => 'update-trigger'];
    $request = new class(['slug' => 'repo']) extends \ArrayObject {
        public function get_header($name) { return ''; }
    };
    $result = $handler->updateRepo($request);
    if ($result['version'] !== '2.0' || $result['updateAvailable'] !== false
        || $result['branchVersions']['other'] !== '9.0' || $GLOBALS['invalidations'] !== 1) {
        throw new \RuntimeException('Update response did not reflect installed headers and cached profile versions');
    }
    echo "PASS successful update invalidates installed headers and returns current enriched state\n";
}
