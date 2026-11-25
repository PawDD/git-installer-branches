<?php
$root = '/tmp/wordpress/';
for ($i = 0; $i < 45; $i++) {
    try {
        $db = @new mysqli('database', 'wordpress', getenv('SHGI_DB_PASSWORD'), 'wordpress');
        if (!$db->connect_errno) break;
    } catch (Throwable $e) {}
    if ($i === 44) throw new RuntimeException('Test database did not start.');
    sleep(1);
}
$db->close();
$config = "<?php\n";
foreach (['DB_NAME' => 'wordpress', 'DB_USER' => 'wordpress', 'DB_PASSWORD' => getenv('SHGI_DB_PASSWORD'), 'DB_HOST' => 'database',
    'DB_CHARSET' => 'utf8mb4', 'DB_COLLATE' => '', 'AUTH_KEY' => bin2hex(random_bytes(32)), 'NONCE_KEY' => bin2hex(random_bytes(32)),
    'DISABLE_WP_CRON' => true, 'WP_HTTP_BLOCK_EXTERNAL' => true, 'WP_DEBUG' => true, 'WP_DEBUG_DISPLAY' => false,
    'FS_METHOD' => 'direct', 'WP_SITEURL' => 'http://wordpress.example.invalid', 'WP_HOME' => 'http://wordpress.example.invalid'] as $key => $value) {
    $config .= 'define(' . var_export($key, true) . ', ' . var_export($value, true) . ");\n";
}
$config .= '$table_prefix = "wp_";' . "\nif (!defined('ABSPATH')) define('ABSPATH', __DIR__ . '/');\nrequire_once ABSPATH . 'wp-settings.php';\n";
file_put_contents($root . 'wp-config.php', $config);
define('WP_INSTALLING', true);
require $root . 'wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
add_filter('pre_wp_mail', function () { return true; });
wp_install('Fixture', 'fixture-admin', 'fixture@example.invalid', false, '', bin2hex(random_bytes(16)));
update_option('active_plugins', ['git-installer/git-installer.php']);
echo "Disposable WordPress installed: $wp_version / PHP " . PHP_VERSION . "\n";
