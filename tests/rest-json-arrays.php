<?php
// Standalone regression test: php tests/rest-json-arrays.php
class WP_Error { public function __construct(...$args) {} }
function __($text, $domain) { return $text; }
function is_wp_error($value) { return $value instanceof WP_Error; }
function wp_remote_get(...$args) { return ['body' => $GLOBALS['body']]; }
function wp_remote_retrieve_response_code($response) { return 200; }
function wp_remote_retrieve_body($response) { return $response['body']; }
require __DIR__ . '/../src/Helpers.php';
foreach (['[]' => false, '[{"name":"main"}]' => false, '{"name":"repo"}' => false, 'null' => true, 'false' => true, 'invalid JSON' => true] as $body => $error) {
    $GLOBALS['body'] = $body;
    $result = \SayHello\GitInstaller\Helpers::getRestJson('https://example.invalid');
    if (is_wp_error($result) !== $error) throw new RuntimeException('Unexpected result for ' . $body);
    if ($body === '[]' && $result !== []) throw new RuntimeException('Empty array not preserved');
}
echo "7 JSON response checks passed\n";
