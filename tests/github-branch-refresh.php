<?php
// Standalone regression test: php tests/github-branch-refresh.php
namespace SayHello\GitInstaller\Package\Helpers {
    class GitPackageManagement {
        public array $data = [];
        public array $writes = [];
        public function getPackages(...$args) { return $this->data; }
        public function getPackagesArray(...$args) { return array_values($this->data); }
        public function getPackage($key, ...$args) { return $this->data[$key] ?? null; }
        public function updatePackage($key, $data) {
            $this->writes[] = $data;
            return $this->data[$key] = array_merge($this->data[$key], $data);
        }
    }
}
namespace SayHello\GitInstaller {
    class Helpers {
        public static string $authAdmin = 'manage_options';
        public static array $requests = [];
        public static array $pages = [];
        public static function getRestJson($url, ...$args) {
            $GLOBALS['httpCalls']++;
            if (strpos($url, '/branches?') !== false) {
                self::$requests[] = $url;
                parse_str(parse_url($url, PHP_URL_QUERY), $query);
                return self::$pages[$query['page']] ?? [];
            }
            if (strpos($url, '/git/trees/') !== false) return ['tree' => [['type' => 'blob', 'path' => 'plugin.php']]];
            return ['default_branch' => 'main', 'name' => 'repo', 'private' => false];
        }
        public static function fetchPlainText($url, ...$args) {
            $GLOBALS['httpCalls']++;
            // Model a stale CDN response at a mutable branch URL.
            $version = strpos($url, '/' . str_repeat('a', 40) . '/') !== false ? '1.0.0' : '0.9.0';
            return "Plugin Name: Test\nVersion: " . $version;
        }
        public static function sanitizeRepositoryDir($key) { return $key; }
        public static function useMustUsePlugins() { return false; }
    }
}
namespace {
    require __DIR__ . '/support/options.php';
    class WP_Error {
        private $code;
        public function __construct($code, ...$args) { $this->code = $code; }
        public function get_error_code() { return $this->code; }
    }
    define('MINUTE_IN_SECONDS', 60);
    define('DAY_IN_SECONDS', 86400);
    function get_site_transient($key) { return $GLOBALS['transients'][$key] ?? false; }
    function set_site_transient($key, $value, $ttl) { $GLOBALS['transients'][$key] = $value; }
    function delete_site_transient($key) { unset($GLOBALS['transients'][$key]); }
    function wp_next_scheduled($hook, $args) { return $GLOBALS['scheduled'][$args[0]] ?? false; }
    function wp_schedule_single_event($time, $hook, $args) { $GLOBALS['scheduled'][$args[0]] = $time; }
    function _cleanup_header_comment($text) { return trim($text); }
    function __($text, $domain) { return $text; }
    function is_wp_error($value) { return $value instanceof WP_Error; }
    function current_user_can($cap) { return $GLOBALS['authorized']; }
    function sanitize_text_field($value) { return $value; }
    function sanitize_key($value) { return $value; }
    function wp_remote_get($url, $args) {
        $GLOBALS['httpCalls']++;
        if (!empty($GLOBALS['apiFailure'])) return new WP_Error('network');
        if (strpos($url, '/branches/') !== false) {
            $branch = rawurldecode(substr($url, strrpos($url, '/') + 1));
            return in_array($branch, $GLOBALS['existingBranches'], true) ? 200 : 404;
        }
        return 200;
    }
    function wp_remote_retrieve_response_code($response) { return $response; }
    function wp_remote_retrieve_body($response) { return json_encode(['commit' => ['sha' => str_repeat('a', 40)]]); }
    function get_plugins() { return ['repo/plugin.php' => ['Version' => '0.9.0']]; }
    function wp_get_theme($key) { return (object) ['Version' => '0.9.0']; }
    function get_bloginfo($key) { return '6.8'; }
    function trailingslashit($value) { return rtrim($value, '/') . '/'; }
    function sayhelloGitInstaller() {
        return (object) ['prefix' => 'shgi', 'url' => 'https://example.org/git-installer/', 'GitPackages' => $GLOBALS['gitPackages'] ?? null, 'Settings' => new class {
            public function getSingleSettingValue($key) { return ''; }
        }];
    }
    require __DIR__ . '/../src/Package/provider/Provider.php';
    require __DIR__ . '/../src/Package/provider/Github.php';
    require __DIR__ . '/../src/Package/GitPackages.php';
    require __DIR__ . '/../src/Package/Updater.php';
    use SayHello\GitInstaller\Helpers;
    use SayHello\GitInstaller\Package\GitPackages;
    use SayHello\GitInstaller\Package\Helpers\GitPackageManagement;
    $checks = 0;
    function check($condition, $label) {
        global $checks;
        if (!$condition) throw new \RuntimeException($label);
        $checks++;
    }
    function fixture($pages, $authorized = true) {
        $GLOBALS['transients'] = [];
        $GLOBALS['options'] = [];
        $GLOBALS['scheduled'] = [];
        $GLOBALS['httpCalls'] = 0;
        $_GET = ['page' => 'shgi-git-packages'];
        $GLOBALS['authorized'] = $authorized;
        $GLOBALS['existingBranches'] = ['main', 'feature-example'];
        Helpers::$pages = array_combine(range(1, count($pages)), $pages);
        Helpers::$requests = [];
        $g = new GitPackages();
        $g->packages = new GitPackageManagement();
        $g->packages->data['repo'] = [
            'key' => 'repo', 'provider' => 'github', 'baseUrl' => 'https://github.com/example/repo',
            'dir' => '', 'activeBranch' => 'main', 'branchProfiles' => ['main', 'deleted'],
            'branches' => ['main' => ['name' => 'main'], 'deleted' => ['name' => 'deleted']],
            'deployKey' => 'test-key', 'headersFile' => 'existing', 'postupdateHooks' => ['composer'],
        ];
        return $g;
    }
    function request($branch, $action) {
        return new class(['slug' => 'repo', 'branch' => $branch, 'action' => $action]) extends \ArrayObject {
            public function get_param($key) { return $this[$key]; }
        };
    }
    $fresh = [[['name' => 'main'], ['name' => 'feature-example']]];
    $g = fixture($fresh);
    $before = $g->packages->data['repo'];
    $g->footerJsVars([]);
    $g->getRepos();
    $g->getBranchVersion($before, 'main');
    check($GLOBALS['httpCalls'] === 0, 'Cold cache page, REST and menu perform zero HTTP requests');
    check(count($GLOBALS['scheduled']) === 1, 'Cold reads schedule only one background job');
    $GLOBALS['authorized'] = false;
    $g->refreshRepositoryMetadata('repo');
    $GLOBALS['authorized'] = true;
    $calls = $GLOBALS['httpCalls'];
    $result = $g->footerJsVars([])['gitPackages'][0];
    check(array_keys($result['branches']) === ['main', 'feature-example'], 'Added and deleted branches reflected on page entry');
    check($result['branchProfiles'] === ['main', 'deleted'], 'Saved profiles preserved');
    check($result['branchStatuses']['deleted'] === 'missing', 'Deleted profile keeps missing status');
    check($result['branchStatuses']['main'] === 'ready', 'Valid profile remains ready');
    check($result['branchVersions']['main'] === '1.0.0', 'Profile versions preserved');
    $after = $g->packages->data['repo']; unset($before['branches'], $after['branches']);
    check($before === $after, 'Active branch and deployment settings unchanged');
    check(array_keys($g->packages->writes[0]) === ['branches'], 'Only branch metadata written');
    $g->getRepos();
    check($GLOBALS['httpCalls'] === $calls, 'Warm reads perform zero HTTP requests');
    check(count(Helpers::$requests) === 1, 'Refresh once in background');
    $g = fixture($fresh); $_GET = [];
    $g->footerJsVars([]); check(count(Helpers::$requests) === 0, 'No refresh on unrelated admin pages');
    check($GLOBALS['httpCalls'] === 0, 'Unrelated admin footer performs zero HTTP requests');
    $g->refreshRepositoryMetadata('repo');
    $result = $g->getRepos()[0];
    check(isset($result['branches']['feature-example'], $result['branchStatuses']['main']), 'REST returns fresh enriched packages');
    $g = fixture($fresh, false); $g->footerJsVars([]);
    check(!Helpers::$requests && !$g->packages->writes, 'No refresh without admin permission');
    foreach ([new WP_Error('network'), new WP_Error('access'), ['message' => 'invalid'], [['bad' => 'entry']]] as $failure) {
        $g = fixture([$failure]); $before = $g->packages->data;
        $g->refreshRepositoryMetadata('repo');
        $result = $g->getRepos()[0];
        check($before === $g->packages->data && $result['branchListError'], 'API/access/malformed response preserves old list with error');
    }
    $g = fixture([[]]); $g->refreshRepositoryMetadata('repo'); $result = $g->getRepos()[0];
    check($result['branches'] === [] && !$result['branchListError'], 'Empty remote list clears selector');
    check($result['branchProfiles'] === ['main', 'deleted'], 'Empty remote list retains profiles');
    $g = fixture($fresh); $_GET = [];
    $result = $g->updateBranchProfiles(request('feature-example', 'add'));
    check(!is_wp_error($result) && in_array('feature-example', $result[0]['branchProfiles'], true), 'New branch can be added before page reload');
    $g = fixture($fresh);
    check(is_wp_error($g->updateBranchProfiles(request('deleted', 'add'))), 'Deleted branch cannot be added from stale list');
    $g = fixture([new WP_Error('rate_limit')]);
    check(is_wp_error($g->updateBranchProfiles(request('feature-example', 'add'))) && !$g->packages->writes, 'Failed refresh blocks stale profile addition');
    $g = fixture([new WP_Error('network')]);
    $result = $g->updateBranchProfiles(request('deleted', 'remove'));
    check(!is_wp_error($result) && $result[0]['branchProfiles'] === ['main'], 'Inactive missing profile removable during API failure');
    foreach (['full', 'stale', 'empty'] as $cacheState) {
        $g = fixture([new WP_Error('network')]);
        $oldKey = 'shgi_metadata_v2_' . md5('https://github.com/example/repo||main|deleted');
        $newKey = 'shgi_metadata_v2_' . md5('https://github.com/example/repo||main');
        $profile = ['status' => 'ready', 'version' => '1.2.3', 'headers' => ['version' => '1.2.3']];
        if ($cacheState !== 'empty') {
            $GLOBALS['transients'][$oldKey] = ['checkedAt' => time() - ($cacheState === 'stale' ? 61 : 0),
                'profiles' => ['main' => $profile, 'deleted' => ['status' => 'missing', 'version' => null]]];
            // An older profile combination must not restore outdated versions.
            $GLOBALS['transients'][$newKey] = ['profiles' => ['main' => ['version' => '0.1']]];
        }
        $GLOBALS['transients']['unrelated'] = ['version' => '9.0'];
        $result = $g->updateBranchProfiles(request('deleted', 'remove'))[0];
        check($GLOBALS['httpCalls'] === 0, "$cacheState removal performs zero HTTP despite API failure");
        check($result['branchProfiles'] === ['main'] && !array_key_exists('deleted', $result['branchVersions']), "$cacheState removal drops only selected profile");
        if ($cacheState !== 'empty') {
            check($result['branchVersions']['main'] === '1.2.3' && $result['branchStatuses']['main'] === 'ready', "$cacheState removal retains latest remaining version and status");
            check($GLOBALS['transients'][$newKey]['profiles']['main'] === $profile, "$cacheState removal preserves full headers");
        }
        $g->getRepos(); $g->footerJsVars([]);
        check($GLOBALS['httpCalls'] === 0 && count($GLOBALS['scheduled']) === ($cacheState === 'full' ? 0 : 1), "$cacheState removal and reads deduplicate background refresh");
        check($GLOBALS['transients']['unrelated'] === ['version' => '9.0'], "$cacheState removal preserves unrelated metadata");
    }
    $g = fixture($fresh);
    $oldKey = 'shgi_metadata_v2_' . md5('https://github.com/example/repo||main|deleted');
    $GLOBALS['transients'][$oldKey] = ['checkedAt' => time(), 'profiles' => ['main' => $profile]];
    $result = $g->updateBranchProfiles(request('feature-example', 'add'))[0];
    check($result['branchVersions']['main'] === '1.2.3', 'Adding a profile retains existing versions');
    check(count($GLOBALS['scheduled']) === 1, 'Adding a profile schedules validation even with fresh previous cache');
    $g = fixture($fresh);
    check(is_wp_error($g->updateBranchProfiles(request('main', 'remove'))), 'Active profile cannot be removed');
    $hundred = array_map(fn($n) => ['name' => 'branch-' . $n], range(1, 100));
    $g = fixture([$hundred, [['name' => 'feature-example']]]); $g->refreshRepositoryMetadata('repo'); $result = $g->getRepos()[0];
    check(count($result['branches']) === 101 && isset($result['branches']['feature-example']), 'GitHub pagination includes branch 101');
    check(count(Helpers::$requests) === 2 && strpos(Helpers::$requests[1], 'page=2') !== false, 'Second page requested');
    $g = fixture([$hundred, []]); $g->refreshRepositoryMetadata('repo'); $result = $g->getRepos()[0];
    check(count($result['branches']) === 100 && !$result['branchListError'], 'Empty final pagination page accepted');
    $g = fixture([$hundred, new WP_Error('rate_limit')]); $before = $g->packages->data;
    $g->refreshRepositoryMetadata('repo');
    $result = $g->getRepos()[0];
    check($before === $g->packages->data && $result['branchListError'], 'Partial pagination never replaces complete previous list');
    $g = fixture($fresh);
    $result = $g->refreshRepoForAdmin(['slug' => 'repo']);
    check($GLOBALS['httpCalls'] > 0 && isset($result[0]['branches']['feature-example']), 'Page-entry POST refreshes without cron');
    $calls = $GLOBALS['httpCalls'];
    $g->refreshRepoForAdmin(['slug' => 'repo']);
    check($GLOBALS['httpCalls'] === $calls, 'Repeated page entry is rate limited');
    $g->footerJsVars([]); $g->getRepos();
    check($GLOBALS['httpCalls'] === $calls, 'Rendering remains cache-only after direct refresh');
    $GLOBALS['transients'] = [];
    $g->footerJsVars([]); $g->getRepos(); $g->getBranchVersion($g->packages->data['repo'], 'main');
    check($GLOBALS['httpCalls'] === $calls, 'Expired metadata reads perform zero HTTP');
    $g = fixture($fresh, false);
    check(is_wp_error($g->refreshRepoForAdmin(['slug' => 'repo'])) && $GLOBALS['httpCalls'] === 0, 'Direct refresh denies unauthorized users without HTTP');
    $g = fixture([new WP_Error('network')]);
    $before = $g->packages->data;
    $g->refreshRepoForAdmin(['slug' => 'repo']); $calls = $GLOBALS['httpCalls'];
    $g->refreshRepoForAdmin(['slug' => 'repo']);
    check($GLOBALS['httpCalls'] === $calls && $before === $g->packages->data, 'Failure backoff preserves configuration');
    $g = fixture($fresh);
    $cacheKey = 'shgi_metadata_v2_' . md5('https://github.com/example/repo||main|deleted');
    $GLOBALS['options']['shgi_metadata_lock_' . md5('https://github.com/example/repo|')] = ['token' => 'other', 'expires' => time() + 600];
    $g->refreshRepoForAdmin(['slug' => 'repo']);
    check($GLOBALS['httpCalls'] === 0, 'Page-entry refresh respects running cron lock');
    $g = fixture($fresh);
    $g->packages->data['other'] = array_merge($g->packages->data['repo'], ['key' => 'other', 'baseUrl' => 'https://github.com/example/other']);
    $g->refreshRepoForAdmin(['slug' => 'repo']);
    check(count(Helpers::$requests) === 1 && strpos(Helpers::$requests[0], '/example/repo/') !== false, 'Direct operation queries only selected repository');
    $g = fixture($fresh);
    $cacheKey = 'shgi_metadata_v2_' . md5('https://github.com/example/repo||main|deleted');
    $GLOBALS['transients'][$cacheKey] = ['checkedAt' => time(), 'profiles' => ['main' => ['status' => 'ready', 'version' => '0.9.0']]];
    check($g->getBranchVersion($g->packages->data['repo'], 'main') === '0.9.0' && $GLOBALS['httpCalls'] === 0, 'Rendering can read cached version without HTTP');
    $result = $g->refreshRepoForAdmin(['slug' => 'repo']);
    check($result[0]['branchVersions']['main'] === '1.0.0' && $GLOBALS['httpCalls'] > 0, 'Automatic page entry discovers a push despite fresh five-minute metadata');
    unset($GLOBALS['transients'][$cacheKey . '_attempt']);
    $GLOBALS['transients'][$cacheKey]['checkedAt'] = time() - 301;
    $result = $g->refreshRepoForAdmin(['slug' => 'repo']);
    check($result[0]['branchVersions']['main'] === '1.0.0' && $GLOBALS['httpCalls'] > 0, 'Expired page-entry refresh reads commit content despite stale branch CDN response');

    // Exercise the actual menu count as well as the REST list representation.
    $GLOBALS['gitPackages'] = $g;
    $updater = (new \ReflectionClass(\SayHello\GitInstaller\Package\Updater::class))->newInstanceWithoutConstructor();
    $updater->packages = $g->packages;
    $g->packages->data['repo']['version'] = '1.0.0';
    $GLOBALS['transients'][$cacheKey] = ['checkedAt' => time(), 'profiles' => [
        'main' => ['status' => 'ready', 'version' => '1.0.0'],
        'deleted' => ['status' => 'ready', 'version' => '9.0.0'],
    ]];
    $GLOBALS['httpCalls'] = 0;
    check($updater->getAvailableUpdateCount() === 0, 'Newer inactive profile never increments menu count');
    $result = $g->getRepos()[0];
    check(!$result['updateAvailable'] && $result['branchVersions']['deleted'] === '9.0.0', 'Inactive versions remain visible without an update badge');
    $g->packages->data['repo']['version'] = '0.9.0';
    check($updater->getAvailableUpdateCount() === 1 && $g->getRepos()[0]['updateAvailable'], 'Newer active profile increments both menu and REST state');
    $g->packages->data['repo']['version'] = '1.0.0';
    check($updater->getAvailableUpdateCount() === 0 && !$g->getRepos()[0]['updateAvailable'], 'Installed active version clears both menu and REST state');
    $g->packages->data['repo']['activeBranch'] = 'deleted';
    $g->packages->data['repo']['version'] = '9.0.0';
    check($updater->getAvailableUpdateCount() === 0 && !$g->getRepos()[0]['updateAvailable'], 'Switching to latest profile clears update state');
    check($GLOBALS['httpCalls'] === 0, 'Warm menu counts and REST reads perform zero HTTP');
    $GLOBALS['transients'][$cacheKey]['checkedAt'] = time() - 61;
    $GLOBALS['scheduled'] = [];
    $updater->getAvailableUpdateCount(); $g->getRepos(); $updater->getAvailableUpdateCount();
    check($GLOBALS['httpCalls'] === 0 && count($GLOBALS['scheduled']) === 1, 'Expired menu reads perform zero HTTP and deduplicate refresh');
    $GLOBALS['transients'] = []; $GLOBALS['scheduled'] = [];
    check($updater->getAvailableUpdateCount() === 0 && !$g->getRepos()[0]['updateAvailable'] && $GLOBALS['httpCalls'] === 0 && count($GLOBALS['scheduled']) === 1, 'Cold menu and REST reads perform zero HTTP and schedule one refresh');
    $g = fixture($fresh);
    $GLOBALS['transients'][$cacheKey] = ['checkedAt' => time() - 301, 'profiles' => [
        'main' => ['status' => 'ready', 'version' => '1.0.0'],
    ]];
    $GLOBALS['apiFailure'] = true;
    $result = $g->refreshRepoForAdmin(['slug' => 'repo'])[0];
    check($result['branchVersions']['main'] === '1.0.0' && $result['branchStatuses']['main'] === 'error', 'Network failure retains last known version with error status');
    $calls = $GLOBALS['httpCalls'];
    $g->refreshRepoForAdmin(['slug' => 'repo']);
    check($GLOBALS['httpCalls'] === $calls, 'Failed refresh is not repeated by the next page entry');
    $GLOBALS['apiFailure'] = false;
    $g = fixture($fresh);
    $GLOBALS['transients'][$cacheKey] = ['checkedAt' => time(), 'profiles' => [
        'main' => ['status' => 'ready', 'version' => '0.9.0'],
    ]];
    $result = $g->refreshRepoForAdmin(['slug' => 'repo']);
    check($result[0]['branchVersions']['main'] === '1.0.0', 'Automatic page entry bypasses five-minute version cache');
    $calls = $GLOBALS['httpCalls'];
    $g->refreshRepoForAdmin(['slug' => 'repo']);
    check($GLOBALS['httpCalls'] === $calls, 'Automatic page entry respects shared short backoff');
    check($g->getBranchHeaders($g->packages->data['repo'], 'main')['version'] === '1.0.0', 'Full headers share commit-based metadata');
    $GLOBALS['gitPackages'] = $g;
    $updater->packages = $g->packages;
    $GLOBALS['transients'][$cacheKey]['profiles']['main']['headers']['requires-php'] = PHP_VERSION;
    $GLOBALS['transients']['shgi-git-packages-headersrepo'] = ['version' => '0.8.0'];
    $input = (object) ['checked' => ['repo/plugin.php' => '0.9.0'], 'response' => []];
    $result = $updater->updatePlugins(clone $input);
    check(($result->response['repo/plugin.php']->new_version ?? null) === '1.0.0', 'WordPress uses current commit metadata instead of stale six-hour header cache');
    check($GLOBALS['httpCalls'] === $calls, 'Warm WordPress update filter performs zero HTTP');
    $g->packages->data['repo']['theme'] = true;
    $themeResult = $updater->updateThemes(clone $input);
    check(($themeResult->response['repo']['new_version'] ?? null) === '1.0.0' && $GLOBALS['httpCalls'] === $calls, 'Theme update filter shares commit metadata without HTTP');
    $g->packages->data['repo']['theme'] = false;
    $GLOBALS['transients'][$cacheKey]['profiles']['main']['headers']['version'] = '0.9.0';
    $inputWithOldUpdate = clone $input;
    $inputWithOldUpdate->response['repo/plugin.php'] = (object) ['new_version' => '9.0.0'];
    check(empty($updater->updatePlugins($inputWithOldUpdate)->response), 'Current active metadata removes obsolete WordPress update entries');
    $GLOBALS['transients'][$cacheKey]['profiles']['main']['headers']['version'] = '1.0.0';
    $GLOBALS['transients'][$cacheKey]['checkedAt'] = time() - 61;
    $GLOBALS['scheduled'] = [];
    $result = $updater->updatePlugins(clone $input);
    check(($result->response['repo/plugin.php']->new_version ?? null) === '1.0.0' && $GLOBALS['httpCalls'] === $calls && count($GLOBALS['scheduled']) === 1, 'Expired WordPress update filter keeps cached result and schedules refresh without HTTP');
    unset($GLOBALS['transients'][$cacheKey]);
    $GLOBALS['scheduled'] = [];
    $result = $updater->updatePlugins(clone $input);
    $updater->updatePlugins(clone $input);
    check(empty($result->response) && $GLOBALS['httpCalls'] === $calls && count($GLOBALS['scheduled']) === 1, 'Cold WordPress update filter performs zero HTTP and deduplicates jobs');
    foreach (['github', 'gitlab', 'bitbucket'] as $providerName) {
        foreach (['warm', 'expired', 'empty'] as $cacheState) {
            $g = fixture($fresh); $g->packages->data['repo']['provider'] = $providerName;
            $GLOBALS['gitPackages'] = $g; $updater->packages = $g->packages;
            $updater->pluginFiles = [];
            if ($cacheState !== 'empty') {
                $GLOBALS['transients'][$cacheKey] = ['checkedAt' => time() - ($cacheState === 'expired' ? 3600 : 0),
                    'profiles' => ['main' => ['headers' => ['version' => '1.0.0', 'requires-at-least' => '', 'requires-php' => '']]]];
            }
            $g->footerJsVars([]); $g->getRepos(); $updater->getAvailableUpdateCount();
            $legacy = (object) ['checked' => ['repo/plugin.php' => '0.9.0'], 'response' => [
                'repo/plugin.php' => (object) ['package' => 'https://example.invalid/retired?data=fixture'],
            ]];
            $result = $updater->updatePlugins($legacy);
            check($GLOBALS['httpCalls'] === 0, "$providerName $cacheState render/filter/count performs zero HTTP");
            if (isset($result->response['repo/plugin.php'])) {
                check($result->response['repo/plugin.php']->package === 'shgi-package://repo/main', 'Legacy package URL scrubbed');
            }
            $g->getRepos();
            check(count($GLOBALS['scheduled']) === ($cacheState === 'warm' ? 0 : 1), "$providerName $cacheState job deduplicated");
        }
    }
    echo "$checks branch refresh checks passed\n";
}
