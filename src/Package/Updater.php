<?php

namespace SayHello\GitInstaller\Package;

use SayHello\GitInstaller\Package\Helpers\GitPackageManagement;

require_once __DIR__ . '/PackageArchive.php';

class Updater
{
    public array $pluginFiles = [];
    public GitPackageManagement $packages;
    public static $packageHeadersTransient = 'shgi-git-packages-headers';

    public function __construct()
    {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $this->packages = new GitPackageManagement();
    }

    public function run()
    {
        add_filter('plugins_api', [$this, 'info'], 20, 3);

        if (is_admin()) {
            add_filter('site_transient_update_plugins', [$this, 'updatePlugins']);
            add_filter('site_transient_update_themes', [$this, 'updateThemes']);
            add_filter('plugin_row_meta', [$this, 'rowIcon'], 15, 2);
            add_filter('theme_row_meta', [$this, 'rowIcon'], 15, 2);
        }

        add_action('upgrader_process_complete', [$this, 'purge'], 10, 2);
        add_filter('upgrader_pre_download', [$this, 'preDownload'], 10, 4);
    }

    public function getAvailableUpdateCount(): int
    {
        $count = 0;
        foreach ($this->packages->getPackages(true, false) as $package) {
            if (($package['provider'] ?? '') !== 'github' || !empty($package['theme']) || empty($package['version'])) {
                continue;
            }
            $version = sayhelloGitInstaller()->GitPackages->getBranchVersion($package, $package['activeBranch']);
            if ($version && version_compare($package['version'], $version, '<')) {
                $count++;
            }
        }
        return $count;
    }

    private function getPackagePluginFiles(): array
    {
        if (count($this->pluginFiles) !== 0) {
            return $this->pluginFiles;
        }

        $keys = array_keys($this->packages->getPackages(true, false));
        $plugins = array_keys(get_plugins());

        $return = [];
        foreach ($keys as $key) {
            $file = null;
            foreach ($plugins as $plugin) {
                if (strpos($plugin, $key . '/') === 0) {
                    $file = $plugin;
                }
            }
            if ($file) {
                $return[$key] = $file;
            }
        }
        $this->pluginFiles = $return;
        return $return;
    }

    public function info($res, $action, $args)
    {

        if ('plugin_information' !== $action) {
            return $res;
        }

        if (!in_array($args->slug, array_keys($this->getPackagePluginFiles()))) {
            return $res;
        }

        $headers = $this->getNewPackageHeaders($args->slug);
        $package = $this->packages->getPackage($args->slug, true, false);

        if (!$headers) return $res;

        $res = new \stdClass();

        $res->plugin_name = $headers['plugin'];
        $res->name = $headers['plugin'];
        $res->slug = $args->slug;
        $res->homepage = $package['baseUrl'];
        //$res->donate_link = '';
        $res->version = $headers['version'];
        $res->tested = $headers['tested-up-to'];
        $res->author = $headers['author'];
        $res->author_profile = $headers['author-uri'];
        //$res->trunk = $remote->download_url;
        $res->requires = $headers['requires-at-least'];
        $res->requires_php = $headers['requires-php'];
        $res->short_description = substr(strip_tags(trim($headers['description'])), 0, 175) . '...';
        $res->sections = [
            // todo: could be readme.md
            'description' => $headers['description'],
            //'installation' => '$remote->sections->installation',
            //'changelog' => '$remote->sections->changelog'
        ];
        //$res->downloaded = 0;
        //$res->active_installs = 0;
        //$res->last_updated = null;
        $res->download_link = $this->getPackageZipUrl($args->slug);
        $res->update_supported = true;
        //$res->banners = [];
        //$res->icons = [];
        /*
         * $res->contributors = [
         *   'test' => [
         *     'display_name' => 'display_name',
         *     'profile' => 'profile url',
         *     'avatar' => 'avatar url',
         *   ]
         * ]
         */
        //$res->rating = 0;
        //$res->num_ratings = 0;

        return $res;
    }

    private static function getTransientKey($key): string
    {
        return self::$packageHeadersTransient . $key;
    }

    private function getNewPackageHeaders($key)
    {
        $package = $this->packages->getPackage($key, true, false);
        if (!$package) return [];
        return sayhelloGitInstaller()->GitPackages->getBranchHeaders($package, $package['activeBranch']);
    }

    public function updatePlugins($transient)
    {
        if (empty($transient->checked)) {
            return $transient;
        }

        $plugins = get_plugins();

        foreach ($this->getPackagePluginFiles() as $key => $file) {

            // Scrub legacy credential-bearing URLs even while metadata is cold.
            if (isset($transient->response[$file])) $transient->response[$file]->package = $this->getPackageZipUrl($key);
            $newHeaders = $this->getNewPackageHeaders($key);
            $oldHeaders = $plugins[$file];

            if ($newHeaders
                && version_compare($oldHeaders['Version'], $newHeaders['version'], '<')
                && version_compare($newHeaders['requires-at-least'], get_bloginfo('version'), '<=')
                && (!$newHeaders['requires-php'] || version_compare($newHeaders['requires-php'], PHP_VERSION, '<='))
            ) {
                $res = new \stdClass();
                $res->slug = $key;
                $res->plugin = $file;
                $res->requires = $newHeaders['requires-at-least'];
                $res->requires_php = $newHeaders['requires-php'];
                $res->new_version = $newHeaders['version'];
                $res->package = $this->getPackageZipUrl($key);

                $transient->response[$file] = $res;

            } elseif ($newHeaders) {
                unset($transient->response[$file]);
            }
        }

        return $transient;
    }

    public function updateThemes($transient)
    {
        if (empty($transient->checked)) {
            return $transient;
        }

        foreach (
            array_keys(
                array_filter(
                    $this->packages->getPackages(true, false),
                    function ($p) {
                        return $p['theme'];
                    }
                )
            ) as $key
        ) {
            if (isset($transient->response[$key])) $transient->response[$key]['package'] = $this->getPackageZipUrl($key);
            $newHeaders = $this->getNewPackageHeaders($key);
            $theme = wp_get_theme($key);
            if ($newHeaders
                && version_compare($theme->Version, $newHeaders['version'], '<')
                && version_compare($newHeaders['requires-at-least'], get_bloginfo('version'), '<=')
                && (!$newHeaders['requires-php'] || version_compare($newHeaders['requires-php'], PHP_VERSION, '<='))
            ) {
                $res = [
                    'slug' => $key,
                    'requires' => $newHeaders['requires-at-least'],
                    'requires_php' => $newHeaders['requires-php'],
                    'new_version' => $newHeaders['version'],
                    'package' => $this->getPackageZipUrl($key),
                ];

                $transient->response[$key] = $res;
            } elseif ($newHeaders) {
                unset($transient->response[$key]);
            }
        }

        return $transient;
    }

    public function rowIcon($links, $file)
    {
        if (in_array($file, array_values($this->getPackagePluginFiles()))) {
            $plugin = get_plugins()[$file];
            $menuKey = sayhelloGitInstaller()->AdminPage->settings_parent;
            $links[] = '<a href="' . admin_url("admin.php?page={$menuKey}") . '" title="' . htmlspecialchars(sprintf(__('"%s" is managed via %s'), $plugin['Name'], sayhelloGitInstaller()->name)) . '" class="shgi-git-icon">' . sayhelloGitInstaller()->iconSvg . '</a>';
        }

        return $links;
    }

    public function getPackageZipUrl($key)
    {
        $package = $this->packages->getPackage($key, true, false);
        if (!$package) return '';
        // An internal identifier, never a URL containing provider credentials.
        return 'shgi-package://' . rawurlencode($key) . '/' . rawurlencode($package['activeBranch']);
    }

    public function preDownload($reply, $uri, $upgrader, $hookExtra = [])
    {
        if ($reply !== false || strpos($uri, 'shgi-package://') !== 0) return $reply;
        $parts = explode('/', substr($uri, strlen('shgi-package://')));
        if (count($parts) !== 2) return new \WP_Error('shgi_package_invalid', 'Invalid package identifier.');
        $package = $this->packages->getPackage(rawurldecode($parts[0]), true, false);
        if (!$package || $uri !== $this->getPackageZipUrl($package['key'])) {
            return new \WP_Error('shgi_package_stale', 'The saved package or active branch has changed. Refresh updates and try again.');
        }
        $cap = !empty($package['theme']) ? 'update_themes' : 'update_plugins';
        if (!current_user_can($cap) && !wp_doing_cron() && !(defined('WP_CLI') && WP_CLI)) {
            return new \WP_Error('shgi_package_forbidden', 'You may not update this package.');
        }
        $provider = GitPackages::getProvider($package['provider']);
        if (!$provider) return new \WP_Error('shgi_provider_missing', 'The repository provider is unavailable.');
        return PackageArchive::forUpgrader($package, $provider);
    }

    public function purge($upgrader, $options)
    {
        if (
            'update' === $options['action']
            && ('plugin' === $options['type'] || 'theme' === $options['type'])
        ) {
            $this->deleteCache();
        }
    }

    public function deleteCache()
    {
        foreach (
            array_keys(
                $this->packages->getPackages(false)
            ) as $key
        ) {
            delete_site_transient(self::getTransientKey($key));
        }
    }
}
