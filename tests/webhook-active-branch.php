<?php
// Standalone regression test: php tests/webhook-active-branch.php
namespace SayHello\GitInstaller\Package\Helpers {
    class GitPackageManagement
    {
        public array $package = ['provider' => 'github', 'activeBranch' => 'main', 'theme' => false, 'saveAsMustUsePlugin' => false];
        public function getDeployKey($key) { return 'test-key'; }
        public function getPackage($key, ...$args) { return $this->package; }
        public function getPackages(...$args) { return ['repo' => $this->package]; }
    }
}
namespace SayHello\GitInstaller {
    class FsHelpers
    {
        public static function removeDir($dir) {}
        public static function isInMaintenanceMode() { return false; }
        public static function maintenanceMode($enabled) {}
    }
}
namespace {
    require __DIR__ . '/support/options.php';
    class WP_Error
    {
        public $code;
        public function __construct($code, ...$args) { $this->code = $code; }
    }
    function __($text, $domain) { return $text; }
    function trailingslashit($path) { return rtrim($path, '/') . '/'; }
    function wp_generate_password(...$args) { return 'test'; }
    define('MINUTE_IN_SECONDS', 60);
    define('WP_PLUGIN_DIR', '/unused/plugins');
    require __DIR__ . '/../src/Package/GitPackages.php';

    class DownloadReached extends \Exception {}
    class TestGitPackages extends \SayHello\GitInstaller\Package\GitPackages
    {
        public $downloadBranch = null;
        public function loadNewPackageFiles($key, $target, $branchOverride = '')
        {
            $this->downloadBranch = $branchOverride;
            throw new DownloadReached();
        }
    }
    class Request extends \ArrayObject
    {
        public $event = 'push';
        public $method = 'POST';
        public $json = ['ref' => 'refs/heads/main', 'deleted' => false];
        public $body = [];
        public function get_header($name) { return $this->event; }
        public function get_method() { return $this->method; }
        public function get_json_params() { return $this->json; }
        public function get_body_params() { return $this->body; }
    }
    function check($name, $configure, $expected, $query = [])
    {
        $_GET = array_merge(['key' => 'test-key', 'ref' => 'webhook-update'], $query);
        $handler = new TestGitPackages();
        $handler->packages = new \SayHello\GitInstaller\Package\Helpers\GitPackageManagement();
        $request = new Request(['slug' => 'repo']);
        $configure($request, $handler);
        try {
            $result = $handler->updateRepo($request);
            $actual = $result instanceof WP_Error ? $result->code : 'ignored';
        } catch (DownloadReached $e) {
            $actual = 'download:' . $handler->downloadBranch;
        }
        if ($actual !== $expected) {
            throw new \RuntimeException("$name: expected $expected, got $actual");
        }
        echo "PASS $name\n";
    }
    check('active branch JSON', function () {}, 'download:main');
    check('other branch', function ($r) { $r->json['ref'] = 'refs/heads/develop'; }, 'ignored');
    check('tag with same name', function ($r) { $r->json['ref'] = 'refs/tags/main'; }, 'ignored');
    check('branch deleted', function ($r) { $r->json['deleted'] = true; }, 'ignored');
    check('ping', function ($r) { $r->event = 'ping'; $r->json = []; }, 'ignored');
    check('other event', function ($r) { $r->event = 'release'; }, 'ignored');
    check('missing event', function ($r) { $r->event = ''; }, 'ignored');
    check('missing ref', function ($r) { $r->json = []; }, 'invalid_webhook_payload');
    check('invalid ref type', function ($r) { $r->json['ref'] = []; }, 'invalid_webhook_payload');
    check('malformed form payload', function ($r) { $r->json = null; $r->body = ['payload' => '{']; }, 'invalid_webhook_payload');
    check('active branch form', function ($r) { $r->body = ['payload' => json_encode($r->json)]; $r->json = null; }, 'download:main');
    check('branch containing slash', function ($r, $h) { $h->packages->package['activeBranch'] = 'feature/example'; $r->json['ref'] = 'refs/heads/feature/example'; }, 'download:feature/example');
    check('profile cannot override webhook', function () {}, 'download:main', ['profile' => 'develop']);
    check('GET webhook rejected', function ($r) { $r->method = 'GET'; }, 'invalid_webhook_method');
    check('invalid key', function () {}, 'wrong_request', ['key' => 'wrong']);
    check('event header still filters without URL label', function ($r) { $r->json['ref'] = 'refs/heads/develop'; }, 'ignored', ['ref' => '']);
    check('manual update preserved', function ($r) { $r->event = null; $r->method = 'GET'; }, 'download:', ['ref' => 'update-trigger']);
}
