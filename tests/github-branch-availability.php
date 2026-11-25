<?php
// Standalone regression test: php tests/github-branch-availability.php
namespace SayHello\GitInstaller {
    class Helpers
    {
        public static $tree;
        public static $content = 'Plugin Name: Test';
        public static function getRestJson($url, ...$args) { $GLOBALS['treeUrl'] = $url; return self::$tree; }
        public static function fetchPlainText($url, ...$args) { $GLOBALS['contentUrl'] = $url; return self::$content; }
    }
}
namespace {
    class WP_Error
    {
        private $code;
        public function __construct($code, ...$args) { $this->code = $code; }
        public function get_error_code() { return $this->code; }
    }
    function __($text, $domain) { return $text; }
    function is_wp_error($value) { return $value instanceof WP_Error; }
    function wp_remote_get($url, $args) {
        $GLOBALS['requested'][] = $url;
        $GLOBALS['requestArgs'][] = $args;
        return array_shift($GLOBALS['responses']);
    }
    function wp_remote_retrieve_response_code($response) { return $response; }
    function wp_remote_retrieve_body($response) { return json_encode($GLOBALS['branchData'] ?? ['commit' => ['sha' => str_repeat('a', 40)]]); }
    function sayhelloGitInstaller() {
        return (object) ['Settings' => new class {
            public function getSingleSettingValue($key) { return ''; }
        }];
    }
    require __DIR__ . '/../src/Package/provider/Provider.php';
    require __DIR__ . '/../src/Package/provider/Github.php';
    function check($name, $responses, $tree, $content, $expected) {
        $GLOBALS['responses'] = $responses;
        $GLOBALS['requested'] = [];
        $GLOBALS['requestArgs'] = [];
        \SayHello\GitInstaller\Helpers::$tree = $tree;
        \SayHello\GitInstaller\Helpers::$content = $content;
        $result = \SayHello\GitInstaller\Package\Provider\Github::validateDir('https://github.com/example/repo', 'feature/test', '');
        $actual = is_wp_error($result) ? $result->get_error_code() : count($result);
        if ($actual !== $expected) {
            throw new \RuntimeException($name . ': unexpected result ' . var_export($actual, true));
        }
        if (strpos($GLOBALS['requested'][0], 'feature%2Ftest') === false) {
            throw new \RuntimeException('Branch name was not URL encoded');
        }
        echo "PASS: {$name}\n";
    }
    $GLOBALS['branchData'] = ['commit' => ['sha' => 'invalid']];
    check('Malformed branch head is rejected without mutable URL fallback', [200], ['tree' => []], '', 'shgi_branch_check_failed');
    unset($GLOBALS['branchData']);
    $empty = ['tree' => []];
    $files = ['tree' => [['type' => 'blob', 'path' => 'plugin.php']]];
    check('Deleted branch in accessible repository', [404, 200], $empty, '', 'shgi_branch_missing');
    check('Inaccessible private repository', [404, 404], $empty, '', 'shgi_branch_check_failed');
    check('Repository check network error', [404, new WP_Error('network')], $empty, '', 'shgi_branch_check_failed');
    check('Authentication failure', [401], $empty, '', 'shgi_branch_check_failed');
    check('Rate limit', [403], $empty, '', 'shgi_branch_check_failed');
    check('Server error', [503], $empty, '', 'shgi_branch_check_failed');
    check('Network error', [new WP_Error('network')], $empty, '', 'network');
    check('Tree request failure', [200], new WP_Error('tree_error'), '', 'tree_error');
    check('Truncated tree', [200], ['tree' => [], 'truncated' => true], '', 'shgi_tree_unavailable');
    check('No package files', [200], $empty, '', 0);
    check('File download failure', [200], $files, new WP_Error('download'), 'shgi_file_unavailable');
    check('Package without version still readable', [200], $files, 'Plugin Name: Test', 1);
    if (strpos($GLOBALS['treeUrl'], '/git/trees/' . str_repeat('a', 40)) === false
        || strpos($GLOBALS['contentUrl'], '/' . str_repeat('a', 40) . '/plugin.php') === false
        || ($GLOBALS['requestArgs'][0]['headers']['Cache-Control'] ?? '') !== 'no-cache') {
        throw new \RuntimeException('Refresh must resolve current commit and pin tree and content');
    }
    echo "PASS: Branch refresh revalidates head and pins tree and content to its SHA\n";
}
