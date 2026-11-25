<?php
// php tests/postupdate-tools.php — real Hooks class with counted process/cache boundaries.
namespace SayHello\GitInstaller\Package\Helpers {
    class GitPackageManagement {
        public array $packages = ['repo' => ['key' => 'repo', 'postupdateHooks' => []]];
        public array $writes = [];
        public function getPackage($key) { return $this->packages[$key] ?? null; }
        public function updatePackage($key, $data) { $this->writes[] = $data; return $this->packages[$key] = array_merge($this->packages[$key], $data); }
    }
}
namespace SayHello\GitInstaller {
    class Helpers {
        public static $authAdmin = 'manage_options';
        public static $shellEnabled = true;
        public static $logs = [];
        public static function checkForFunction($name, $notify) { return self::$shellEnabled; }
        public static function addLog($message, $category) { self::$logs[] = $message; }
    }
}
namespace SayHello\GitInstaller\Package {
    function shell_exec($command) {
        $GLOBALS['commands'][] = $command;
        if ($GLOBALS['probeMode'] === 'takeover') { $GLOBALS['options']['shgi_postupdate_tools_lock'] = ['token' => 'new-owner', 'expires' => time() + 600]; }
        if ($GLOBALS['probeMode'] === 'warning') { fopen('/nonexistent/git-installer-probe', 'r'); return null; }
        if ($GLOBALS['probeMode'] === 'throw') { throw new \Error('Process disabled'); }
        if ($GLOBALS['probeMode'] === 'null') { return null; }
        if ($GLOBALS['probeMode'] === 'missing') { return 'sh: tool: command not found'; }
        if (strpos($command, '--version') !== false) {
            return strpos($command, 'npm') !== false ? "10.8.2\n" : "Composer version 2.8.0\n";
        }
        return 'build finished';
    }
}
namespace {
    require __DIR__ . '/support/options.php';
    class WP_Error {
        public $code;
        public function __construct($code, ...$args) { $this->code = $code; }
    }
    class LeaseDatabase extends ShgiTestOptionDatabase {
        public $options = 'options';
        public function delete($table, $where) {
            $key = $where['option_name'];
            if (isset($GLOBALS['options'][$key]) && serialize($GLOBALS['options'][$key]) === $where['option_value']) {
                unset($GLOBALS['options'][$key]); return 1;
            }
            return 0;
        }
    }
    function wp_remote_get(...$args) { $GLOBALS['httpCalls']++; return []; }
    function wp_remote_post(...$args) { $GLOBALS['httpCalls']++; return []; }
    function __($text, $domain) { return $text; }
    function trailingslashit($path) { return rtrim($path, '/') . '/'; }
    function current_user_can($cap) { return $GLOBALS['allowed']; }
    function get_site_transient($key) { return $GLOBALS['transients'][$key] ?? false; }
    function set_site_transient($key, $value, $ttl) { $GLOBALS['cacheWrites']++; $GLOBALS['transients'][$key] = $value; }
    function wp_next_scheduled($hook) { return $GLOBALS['scheduled'][$hook] ?? false; }
    function wp_schedule_single_event($time, $hook) { $GLOBALS['schedules']++; $GLOBALS['scheduled'][$hook] = $time; }
    function add_filter($hook, $cb) { $GLOBALS['filters'][$hook][] = $cb; }
    function add_action($hook, $cb, ...$args) { add_filter($hook, $cb); }
    function apply_filters($hook, $value) { foreach ($GLOBALS['filters'][$hook] ?? [] as $cb) { $value = $cb($value); } return $value; }
    function add_option($key, $value, ...$args) { if (isset($GLOBALS['options'][$key])) { return false; } $GLOBALS['options'][$key] = $value; return true; }
    function get_option($key) { return $GLOBALS['options'][$key] ?? false; }
    function maybe_serialize($value) { return serialize($value); }
    function wp_cache_delete($key, $group) { $GLOBALS['invalidations'][] = [$key, $group]; }
    function wp_generate_uuid4() { return 'test-' . ++$GLOBALS['uuid']; }
    function register_rest_route($ns, $route, $args) { $GLOBALS['routes'][$route] = $args; }
    function sayhelloGitInstaller() {
        return (object) ['api_namespace' => 'git-installer/v1', 'GitPackages' => new class {
            public function getPackageDir($key) { return $GLOBALS['fixture']; }
        }];
    }
    require __DIR__ . '/../src/Package/Hooks.php';
    use SayHello\GitInstaller\Package\Hooks;
    use SayHello\GitInstaller\Helpers;
    $wpdb = new LeaseDatabase(); $checks = 0;
    function check($condition, $message) { global $checks; if (!$condition) { throw new RuntimeException($message); } $checks++; }
    function resetFixture() {
        foreach (['commands', 'transients', 'scheduled', 'filters', 'options', 'invalidations', 'routes'] as $key) { $GLOBALS[$key] = []; }
        $GLOBALS['allowed'] = true; $GLOBALS['probeMode'] = 'ok'; $GLOBALS['schedules'] = $GLOBALS['cacheWrites'] = $GLOBALS['uuid'] = $GLOBALS['httpCalls'] = 0;
        Helpers::$logs = []; Helpers::$shellEnabled = true;
        $hooks = new Hooks(); $hooks->run(); return $hooks;
    }
    set_error_handler(function ($severity, $message) { throw new ErrorException($message, 0, $severity); });
    $fixture = sys_get_temp_dir() . "/git installer ' " . bin2hex(random_bytes(5));
    mkdir($fixture); define('ABSPATH', dirname($fixture) . '/');
    try {
        foreach (['cold', 'warm', 'expired', 'negative'] as $state) {
            $hooks = resetFixture();
            if ($state !== 'cold') { $transients[Hooks::toolCacheKey()] = ['checkedAt' => time() - ($state === 'expired' ? 3601 : 1), 'available' => ['composer' => $state !== 'negative', 'npm' => $state !== 'negative']]; }
            for ($i = 0; $i < 20; $i++) { $vars = $hooks->footerJsVars([]); }
            check($commands === [] && $httpCalls === 0, "$state footer spawned processes/HTTP");
            check($schedules === (in_array($state, ['cold', 'expired'], true) ? 1 : 0), "$state jobs not deduplicated");
            check($cacheWrites === 0 && $invalidations === [] && $hooks->packages->writes === [], "$state rendering mutated data/cache");
            check(count($vars['postupdateHooks']) === (in_array($state, ['warm', 'expired'], true) ? 2 : 0), "$state cached availability mismatch");
        }
        $hooks = resetFixture(); $allowed = false; $hooks->footerJsVars([]);
        check(!$commands && !$scheduled, 'Unauthorized rendering did work');
        $hooks->registerRoute(); $route = reset($routes);
        check(!$route['permission_callback'](), 'Unauthenticated hook settings allowed');
        $result = $hooks->updatePostupdateHook(['slug' => 'repo', 'changedHooks' => ['composer' => true]]);
        check($result instanceof WP_Error && !$commands && !$hooks->packages->writes, 'Unauthorized settings executed/saved');
        $hooks = resetFixture(); $hooks->refreshToolAvailability();
        check(count($commands) === 2, 'Background scan did not check exactly two tools');
        check($transients[Hooks::toolCacheKey()]['available'] === ['composer' => true, 'npm' => true], 'Tool output parsing failed');
        $hooks->refreshToolAvailability(); check(count($commands) === 2, 'Fresh background scan repeated');
        check(!isset($options['shgi_postupdate_tools_lock']), 'Lease not released');
        $hooks = resetFixture(); $options['shgi_postupdate_tools_lock'] = ['token' => 'other', 'expires' => time() + 600];
        $hooks->refreshToolAvailability(); check(!$commands && !$cacheWrites, 'Overlapping scan started');
        $options['shgi_postupdate_tools_lock']['expires'] = time() - 1;
        $hooks->refreshToolAvailability(); check(count($commands) === 2, 'Expired lease not recovered');
        foreach (['warning', 'throw', 'null', 'missing'] as $mode) {
            $hooks = resetFixture(); $probeMode = $mode; $hooks->refreshToolAvailability();
            check($transients[Hooks::toolCacheKey()]['available'] === ['composer' => false, 'npm' => false], "$mode falsely available");
            $hooks->footerJsVars([]); $hooks->refreshToolAvailability();
            check(count($commands) === 2 && !$scheduled, "$mode failed scan lacks cooldown");
        }
        $hooks = resetFixture(); Helpers::$shellEnabled = false; $hooks->refreshToolAvailability();
        check(!$commands && $transients[Hooks::toolCacheKey()]['available'] === ['composer' => false, 'npm' => false], 'Disabled shell spawned process');
        $hooks = resetFixture(); $hooks->runPostupdateHooks(['key' => 'repo', 'postupdateHooks' => []]);
        check(!$commands && !$scheduled && !$cacheWrites, 'Empty selection performed work');
        $hooks->runPostupdateHooks(['key' => 'repo', 'postupdateHooks' => ['composer']]);
        check(!$commands, 'Missing manifest still probed tool');
        file_put_contents($fixture . '/composer.json', '{}'); file_put_contents($fixture . '/package.json', '{}');
        foreach (['composer', 'npm'] as $tool) {
            $hooks = resetFixture();
            // Stale negative UI cache must not block a deliberately configured step.
            $transients[Hooks::toolCacheKey()] = ['checkedAt' => time(), 'available' => ['composer' => false, 'npm' => false]];
            $hooks->runPostupdateHooks(['key' => 'repo', 'postupdateHooks' => [$tool, $tool]]);
            check(count($commands) === 2, "$tool was duplicated or other tools probed");
            check(strpos($commands[0], $tool) !== false && strpos($commands[0], '--version') !== false, "$tool probe mismatch");
            check(strpos($commands[1], escapeshellarg($fixture)) !== false, "$tool directory not shell-escaped");
            check(!$schedules, 'Execution scheduled unrelated probes');
            $hooks = resetFixture(); $probeMode = 'warning';
            $hooks->runPostupdateHooks(['key' => 'repo', 'postupdateHooks' => [$tool]]);
            check(count($commands) === 1 && strpos(implode('', Helpers::$logs), 'unavailable') !== false, "$tool continued after failed probe");
        }
        $hooks = resetFixture(); $probeMode = 'missing';
        $result = $hooks->updatePostupdateHook(['slug' => 'repo', 'changedHooks' => ['composer' => true]]);
        check($result instanceof WP_Error && !$hooks->packages->writes && count($commands) === 1, 'Failed explicit enable saved config');
        $hooks = resetFixture(); $result = $hooks->updatePostupdateHook(['slug' => 'repo', 'changedHooks' => ['npm' => true]]);
        check($result['postupdateHooks'] === ['npm'] && count($commands) === 1, 'Enable probed unrelated tools');
        $commands = []; $hooks->updatePostupdateHook(['slug' => 'repo', 'changedHooks' => ['npm' => false]]);
        check(!$commands, 'Disable spawned process');
        $commands = []; $result = $hooks->updatePostupdateHook(['slug' => 'repo', 'changedHooks' => ['unknown' => true]]);
        check($result instanceof WP_Error && !$commands, 'Unknown hook was accepted');
        $result = $hooks->updatePostupdateHook(['slug' => 'missing', 'changedHooks' => []]);
        check($result instanceof WP_Error && $result->code === 'package_not_found', 'Missing repository not handled');
        $hooks = resetFixture(); $probeMode = 'takeover'; $hooks->refreshToolAvailability();
        check(($options['shgi_postupdate_tools_lock']['token'] ?? '') === 'new-owner', 'Late worker released another lease');
        $hooks = resetFixture(); $probeMode = 'missing';
        $hooks->packages->packages['repo']['postupdateHooks'] = ['composer'];
        $hooks->refreshToolAvailability();
        check($hooks->packages->packages['repo']['postupdateHooks'] === ['composer'] && !$hooks->packages->writes, 'Failed background scan changed selection');
        $hooks = resetFixture();
        $hooks->runPostupdateHooks(['key' => 'repo', 'postupdateHooks' => ['composer', [], false, 'unknown']]);
        check(count($commands) === 2, 'Malformed stored selection warned or executed extra hooks');
        $hooks = resetFixture(); $probeMode = 'warning';
        $previous = set_error_handler(function () { throw new RuntimeException('outer-handler'); });
        $hooks->refreshToolAvailability();
        $installed = set_error_handler(function () {}); restore_error_handler();
        try { $installed(); throw new RuntimeException('Handler was not restored'); }
        catch (RuntimeException $e) { check($e->getMessage() === 'outer-handler', 'Probe replaced outer error handler'); }
        restore_error_handler();
        $hooks = resetFixture();
        $oldKey = Hooks::toolCacheKey();
        define('SHGI_COMPOSER_COMMAND', 'php ~/bin/composer.phar');
        check(Hooks::toolCacheKey() !== $oldKey, 'Composer command change reused old cache');
        $hooks->footerJsVars([]);
        check(!$commands && $schedules === 1 && $httpCalls === 0, 'New command cache rendered by executing probes');
        echo "$checks post-update tool checks passed\n";
    } finally {
        foreach (glob($fixture . '/*') as $file) { unlink($file); } rmdir($fixture);
    }
}
