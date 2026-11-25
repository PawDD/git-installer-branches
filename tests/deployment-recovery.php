<?php
namespace SayHello\GitInstaller {
    // Fault injection around real filesystem operations, not a fake deployment.
    function copy($from, $to) {
        $GLOBALS['copies']++;
        if ($GLOBALS['mode'] === 'partial' && $GLOBALS['copies'] === 2) return false;
        return \copy($from, $to);
    }
    function rename($from, $to) {
        $GLOBALS['moves']++;
        if ($GLOBALS['mode'] === 'backup-fail' && $GLOBALS['moves'] === 1) return false;
        if (in_array($GLOBALS['mode'], ['install-fail', 'restore-fail'], true) && $GLOBALS['moves'] === 2) return false;
        if ($GLOBALS['mode'] === 'restore-fail' && $GLOBALS['moves'] === 3) return false;
        return \rename($from, $to);
    }
}
namespace SayHello\GitInstaller\Package\Helpers {
    class GitPackageManagement {
        public function getPackage(...$args) { return ['key' => 'repo', 'theme' => false, 'version' => '1.0']; }
        public function getPackages(...$args) { return ['repo' => ['version' => '2.0']]; }
    }
}
namespace {
    require __DIR__ . '/support/options.php';
    class WP_Error {
        public $code; public $message;
        public function __construct($code, $message = '') { $this->code = $code; $this->message = $message; }
    }
    function __($text, ...$args) { return $text; }
    function is_wp_error($value) { return $value instanceof WP_Error; }
    function trailingslashit($path) { return rtrim($path, '/') . '/'; }
    function wp_generate_password(...$args) { return 'test'; }
    function do_action(...$args) { $GLOBALS['events'][] = $args; }
    function wp_clean_plugins_cache($clear) { if ($clear) throw new RuntimeException('Global invalidation'); }
    define('MINUTE_IN_SECONDS', 60);
    $root = sys_get_temp_dir() . '/shgi-deployment-' . bin2hex(random_bytes(6));
    mkdir($root); define('ABSPATH', $root . '/');
    require __DIR__ . '/../src/FsHelpers.php';
    require __DIR__ . '/../src/Package/GitPackages.php';
    use SayHello\GitInstaller\FsHelpers;
    use SayHello\GitInstaller\Package\Helpers\OptionLease;
    class Installer extends SayHello\GitInstaller\Package\GitPackages {
        public function getPackageDir($key) { return ABSPATH . 'repo'; }
        public function loadNewPackageFiles($key, $target, $branchOverride = '') {
            if ($GLOBALS['mode'] === 'throw') throw new RuntimeException('Interrupted staging');
            if ($GLOBALS['mode'] === 'overlap') {
                $other = new self(); $other->packages = $this->packages;
                $error = $GLOBALS['method']->invoke($other, 'repo');
                if (!is_wp_error($error) || $error->code !== 'shgi_deploy_busy') throw new RuntimeException('Overlapping deployment entered');
            }
            return FsHelpers::copyDir(ABSPATH . 'source', $target);
        }
    }
    function check($condition, $message) { if (!$condition) throw new RuntimeException($message); }
    $method = new ReflectionMethod(Installer::class, 'updatePackage'); if (PHP_VERSION_ID < 80100) $method->setAccessible(true);
    try {
        foreach (['partial', 'backup-fail', 'install-fail', 'restore-fail', 'throw', 'success', 'overlap'] as $mode) {
            FsHelpers::removeDir($root . '/repo'); FsHelpers::removeDir($root . '/source');
            mkdir($root . '/repo'); mkdir($root . '/source');
            file_put_contents($root . '/repo/old.php', 'complete old installation');
            file_put_contents($root . '/source/a.php', 'new a'); file_put_contents($root . '/source/b.php', 'new b');
            $copies = $moves = 0; $events = [];
            $installer = new Installer(); $installer->packages = new SayHello\GitInstaller\Package\Helpers\GitPackageManagement();
            try { $result = $method->invoke($installer, 'repo'); }
            catch (RuntimeException $e) { check($mode === 'throw', 'Unexpected exception'); $result = null; }
            if (in_array($mode, ['partial', 'backup-fail', 'install-fail', 'throw'], true)) {
                check(file_get_contents($root . '/repo/old.php') === 'complete old installation', "$mode lost installed files");
                check(!file_exists($root . '/repo/a.php'), "$mode installed partial files");
            } elseif ($mode === 'restore-fail') {
                check($result->code === 'shgi_restore_failed', 'Recovery failure not distinguished');
                $backups = glob($root . '/.shgi-backup-*');
                check(count($backups) === 1 && file_get_contents($backups[0] . '/old.php') === 'complete old installation', 'Recovery backup lost');
                check(strpos($result->message, $backups[0]) !== false, 'Recovery path not reported');
                FsHelpers::removeDir($backups[0]);
            } else {
                check($result === true && file_get_contents($root . '/repo/b.php') === 'new b' && !file_exists($root . '/repo/old.php'), "$mode did not install cleanly");
            }
            check(!glob($root . '/.shgi-stage-*'), "$mode left staging data");
            check(!file_exists($root . '/.maintenance'), "$mode left maintenance mode enabled");
            check(!isset($options['shgi_deploy_lock_' . md5('repo')]), "$mode left deployment locked");
        }
        $mode = 'success'; file_put_contents($root . '/.maintenance', 'external maintenance');
        $method->invoke($installer, 'repo');
        check(file_get_contents($root . '/.maintenance') === 'external maintenance', 'External maintenance state removed');
        $lease = OptionLease::acquire('lease', 60);
        check($lease !== null && OptionLease::acquire('lease', 60) === null, 'Lease allowed a second owner');
        $options['lease'] = ['token' => 'replacement', 'expires' => time() + 60];
        check(!OptionLease::release('lease', $lease) && isset($options['lease']), 'Late worker released replacement');
        $options['lease']['expires'] = time() - 1;
        check(OptionLease::acquire('lease', 60) !== null, 'Expired lease not recovered');
        echo "Deployment recovery, real partial copy, lease ownership and cleanup checks passed\n";
    } finally { FsHelpers::removeDir($root); }
}
