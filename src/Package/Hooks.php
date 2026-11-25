<?php

namespace SayHello\GitInstaller\Package;

use SayHello\GitInstaller\Helpers;
use SayHello\GitInstaller\Package\Helpers\GitPackageManagement;
use SayHello\GitInstaller\Package\Helpers\OptionLease;

require_once __DIR__ . '/Helpers/OptionLease.php';

class Hooks
{
    public GitPackageManagement $packages;
    public const REFRESH_HOOK = 'shgi_refresh_postupdate_tools';
    private const REFRESH_INTERVAL = 3600;
    private const LOCK_OPTION = 'shgi_postupdate_tools_lock';

    public function run()
    {
        $this->packages = new GitPackageManagement();

        add_filter('shgi/Hooks/PostupdateHooks', [$this, 'composerInstallHook']);
        add_filter('shgi/Hooks/PostupdateHooks', [$this, 'npmInstallHook']);
        add_action('shgi/GitPackages/DoAfterUpdate', [$this, 'runPostupdateHooks'], 10, 1);
        add_filter('shgi/Assets/AdminFooterJS', [$this, 'footerJsVars']);
        add_action('rest_api_init', [$this, 'registerRoute']);
        add_action(self::REFRESH_HOOK, [$this, 'refreshToolAvailability']);
    }

    public function composerInstallHook($hooks)
    {
        $hooks['composer'] = [
            'liveCheck' => function ($package) { return self::canRunTool('composer', $package, 'composer.json'); },
            'title' => 'Composer Install',
            'description' => __('This Hook will execute "' . self::getComposerCommand() . ' install" if a composer.json is found after the new files are added.', 'shgi'),
            'function' => function ($package) {
                $dir = sayhelloGitInstaller()->GitPackages->getPackageDir($package['key']);

                if (!file_exists(trailingslashit($dir) . 'composer.json')) {
                    Helpers::addLog($package['key'] . PHP_EOL . 'composer.json does not exist' . PHP_EOL . trailingslashit($dir) . 'composer.json', "postupdateHooks");
                    return;
                }

                $packageDir = str_replace(ABSPATH, '', $dir);
                $command = self::getComposerCommand() . ' install';

                $output = self::executeCommand('(cd ' . escapeshellarg($dir) . ' && ' . $command . ') 2>&1');
                $log = '[client ' . ($_SERVER['REMOTE_ADDR'] ?? 'background') . ']' . PHP_EOL .
                    $package['key'] . PHP_EOL .
                    'Package: ' . $packageDir . PHP_EOL .
                    'Response: ' . ($output ?? 'Command could not be executed.') . PHP_EOL;

                Helpers::addLog($log, "postupdateHooks");
            },
            'check' => function () {
                return self::cachedToolAvailable('composer');
            }
        ];

        return $hooks;
    }

    public function npmInstallHook($hooks)
    {
        $hooks['npm'] = [
            'liveCheck' => function ($package) { return self::canRunTool('npm', $package, 'package.json'); },
            'title' => 'NPM Install',
            'description' => __('This Hook will execute "npm install" and "npm run build" if a package.json is found after the new files are added.', 'shgi'),
            'function' => function ($package) {
                $dir = sayhelloGitInstaller()->GitPackages->getPackageDir($package['key']);

                if (!file_exists(trailingslashit($dir) . 'package.json')) {
                    Helpers::addLog($package['key'] . PHP_EOL . 'package.json does not exist' . PHP_EOL . trailingslashit($dir) . 'package.json', "postupdateHooks");
                    return;
                }

                $packageDir = str_replace(ABSPATH, '', $dir);
                $command = 'npm install && npm run build';

                $output = self::executeCommand('(cd ' . escapeshellarg($dir) . ' && ' . $command . ') 2>&1');
                $log = '[client ' . ($_SERVER['REMOTE_ADDR'] ?? 'background') . ']' . PHP_EOL .
                    $package['key'] . PHP_EOL .
                    'Package: ' . $packageDir . PHP_EOL .
                    'Response: ' . ($output ?? 'Command could not be executed.') . PHP_EOL;

                Helpers::addLog($log, "postupdateHooks");
            },
            'check' => function () {
                return self::cachedToolAvailable('npm');
            }
        ];

        return $hooks;
    }

    public function runPostupdateHooks($package)
    {
        if (empty($package['postupdateHooks']) || !is_array($package['postupdateHooks'])) {
            return;
        }
        $hooks = apply_filters('shgi/Hooks/PostupdateHooks', []);
        foreach (array_unique(array_filter($package['postupdateHooks'], 'is_string')) as $key) {
            if (!is_string($key) || !isset($hooks[$key])) { continue; }
            $hook = $hooks[$key];
            // Selected built-ins validate just their own manifest and tool, regardless of stale UI cache.
            if (isset($hook['liveCheck'])) {
                if (!$hook['liveCheck']($package)) { continue; }
            } elseif (isset($hook['check']) && !$hook['check']()) {
                continue;
            }
            if (isset($hook['function']) && is_callable($hook['function'])) {
                $hook['function']($package);
            }
        }
    }

    public function footerJsVars($vars)
    {
        $vars['postupdateHooks'] = [];
        foreach (self::getPostupdateHooks() as $key => $hook) {
            $vars['postupdateHooks'][$key] = [
                'title' => $hook['title'],
                'description' => $hook['description'],
            ];
        }

        return $vars;
    }

    public function registerRoute()
    {
        register_rest_route(sayhelloGitInstaller()->api_namespace, 'hooks/post-update-hook/(?P<slug>\S+)/', [
            'methods' => ['POST'],
            'callback' => [$this, 'updatePostupdateHook'],
            'args' => [
                'slug' => [
                    'required' => true,
                    'validate_callback' => function ($param) {
                        return is_string($param);
                    },
                ],
            ],
            'permission_callback' => function () { return current_user_can(Helpers::$authAdmin); }
        ]);
    }

    public function updatePostupdateHook($data)
    {
        if (!current_user_can(Helpers::$authAdmin)) {
            return new \WP_Error('forbidden', __('Insufficient permissions.', 'shgi'), ['status' => 403]);
        }
        $slug = $data['slug'];
        $package = $this->packages->getPackage($slug);
        if (!is_array($package)) {
            return new \WP_Error('package_not_found', __('Package not found.', 'shgi'), ['status' => 404]);
        }
        $changed = $data['changedHooks'];
        if (!is_array($changed)) {
            return new \WP_Error('invalid_hooks', __('Invalid post-update hooks.', 'shgi'), ['status' => 400]);
        }
        $hooks = apply_filters('shgi/Hooks/PostupdateHooks', []);
        foreach ($changed as $key => $checked) {
            if (!isset($hooks[$key]) || !is_bool($checked)) {
                return new \WP_Error('invalid_hooks', __('Invalid post-update hooks.', 'shgi'), ['status' => 400]);
            }
        }
        foreach ($changed as $key => $checked) {
            if ($checked && in_array($key, ['composer', 'npm'], true) && !self::probeTool($key)) {
                return new \WP_Error('tool_unavailable', __('The selected build tool is unavailable.', 'shgi'), ['status' => 409]);
            }
        }
        $currentHooks = isset($package['postupdateHooks']) && is_array($package['postupdateHooks']) ? $package['postupdateHooks'] : [];
        foreach ($changed as $key => $checked) {
            if ($checked && !in_array($key, $currentHooks, true)) {
                $currentHooks[] = $key;
            } elseif (!$checked) {
                $currentHooks = array_values(array_diff($currentHooks, [$key]));
            }
        }
        return $this->packages->updatePackage($slug, ['postupdateHooks' => $currentHooks]);
    }

    /**
     * Helpers
     */

    public static function getPostupdateHooks()
    {
        $hooks = apply_filters('shgi/Hooks/PostupdateHooks', []);

        $formatted = [];

        foreach ($hooks as $key => $hook) {
            $check = array_key_exists('check', $hook) ? $hook['check']() : true;

            if ($check) {
                $formatted[$key] = [
                    'title' => array_key_exists('title', $hook)
                        ? $hook['title']
                        : 'Unnamed Hook',
                    'description' => array_key_exists('description', $hook)
                        ? $hook['description']
                        : '',
                    'function' => array_key_exists('function', $hook)
                        ? $hook['function']
                        : function ($package) {
                        },
                ];
            }
        }

        return $formatted;
    }

    public static function toolCacheKey(): string
    {
        return 'shgi_postupdate_tools_v1_' . md5(self::getComposerCommand());
    }

    private static function cachedToolAvailable(string $tool): bool
    {
        $cache = get_site_transient(self::toolCacheKey());
        $fresh = is_array($cache) && isset($cache['checkedAt']) && $cache['checkedAt'] > time() - self::REFRESH_INTERVAL;
        if (!$fresh && current_user_can(Helpers::$authAdmin) && !wp_next_scheduled(self::REFRESH_HOOK)) {
            wp_schedule_single_event(time() + 10, self::REFRESH_HOOK);
        }
        return is_array($cache) && !empty($cache['available'][$tool]);
    }

    public function refreshToolAvailability()
    {
        $cache = get_site_transient(self::toolCacheKey());
        if (is_array($cache) && isset($cache['checkedAt']) && $cache['checkedAt'] > time() - self::REFRESH_INTERVAL) { return; }
        $lease = OptionLease::acquire(self::LOCK_OPTION, 600);
        if (!$lease) return;
        try {
            // Recheck after the atomic lease: another worker may just have finished.
            $cache = get_site_transient(self::toolCacheKey());
            if (is_array($cache) && isset($cache['checkedAt']) && $cache['checkedAt'] > time() - self::REFRESH_INTERVAL) { return; }
            $cache = is_array($cache) ? $cache : [];
            $cache['checkedAt'] = time();
            // Persist the attempt before processes start, so interruption still gets a cooldown.
            set_site_transient(self::toolCacheKey(), $cache, 86400);
            $cache['available'] = ['composer' => self::probeTool('composer'), 'npm' => self::probeTool('npm')];
            set_site_transient(self::toolCacheKey(), $cache, 86400);
        } finally {
            self::releaseToolLock($lease);
        }
    }

    private static function releaseToolLock(array $lease): bool
    {
        return OptionLease::release(self::LOCK_OPTION, $lease);
    }

    private static function probeTool(string $tool): bool
    {
        $command = $tool === 'composer' ? self::getComposerCommand() . ' --version' : 'npm --version';
        $output = self::executeCommand($command . ' 2>&1');
        return is_string($output) && ($tool === 'composer'
            ? strpos($output, 'Composer version') !== false
            : (bool) preg_match('/^\\d+\\.\\d+\\.\\d+(?:[-+][0-9A-Za-z.-]+)?$/', trim($output)));
    }

    private static function canRunTool(string $tool, array $package, string $manifest): bool
    {
        $dir = sayhelloGitInstaller()->GitPackages->getPackageDir($package['key']);
        if (!is_string($dir) || !is_dir($dir) || !is_file(trailingslashit($dir) . $manifest)) {
            Helpers::addLog($package['key'] . ': ' . $manifest . ' does not exist; build hook skipped.', 'postupdateHooks');
            return false;
        }
        if (!self::probeTool($tool)) {
            Helpers::addLog($package['key'] . ': ' . $tool . ' unavailable; build hook skipped.', 'postupdateHooks');
            return false;
        }
        return true;
    }

    private static function executeCommand(string $command): ?string
    {
        if (!Helpers::checkForFunction('shell_exec', false)) { return null; }
        $failed = false;
        set_error_handler(function () use (&$failed) { $failed = true; return true; }, E_WARNING);
        try {
            $output = shell_exec($command);
            return !$failed && is_string($output) ? $output : null;
        } catch (\Throwable $error) {
            return null;
        } finally {
            restore_error_handler();
        }
    }

    public static function getComposerCommand()
    {
        return defined('SHGI_COMPOSER_COMMAND') ? (string) SHGI_COMPOSER_COMMAND : 'composer';
    }
}
