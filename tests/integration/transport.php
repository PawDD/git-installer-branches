<?php
// All repository responses are synthetic. No credentials or remote fixtures.
add_filter('pre_http_request', function ($reply, $args, $url) {
    if (strpos($url, 'https://api.github.com/repos/example/repo') === 0) {
        if (strpos($url, '/zipball/') !== false) {
            if (!empty($args['filename'])) copy('/tmp/shgi-fixture.zip', $args['filename']);
            $body = '';
        } elseif (strpos($url, '/branches?') !== false) {
            $body = [['name' => 'main']];
        } elseif (strpos($url, '/branches/main') !== false) {
            $body = ['commit' => ['sha' => str_repeat('a', 40)]];
        } elseif (strpos($url, '/git/trees/') !== false) {
            $body = ['tree' => [['type' => 'blob', 'path' => 'plugin.php']]];
        } else {
            $body = ['name' => 'repo', 'default_branch' => 'main', 'private' => false];
        }
        return ['headers' => [], 'body' => is_string($body) ? $body : json_encode($body), 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => []];
    }
    if (strpos($url, 'https://raw.githubusercontent.com/example/repo/') === 0) {
        return ['headers' => [], 'body' => "<?php\n/*\nPlugin Name: Fixture\nVersion: 2.0\n*/", 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => []];
    }
    return new WP_Error('unexpected_http', 'External HTTP is disabled in integration tests.');
}, 10, 3);
