<?php

namespace SayHello\GitInstaller\Package;

use SayHello\GitInstaller\Helpers;
use SayHello\GitInstaller\FsHelpers;
use SayHello\GitInstaller\Package\Helpers\GitPackageManagement;
use SayHello\GitInstaller\Package\Helpers\OptionLease;

require_once __DIR__ . '/Helpers/OptionLease.php';
require_once __DIR__ . '/PackageArchive.php';

class GitPackages
{

    public GitPackageManagement $packages;
    private array $branchListResults = [];

    public function run()
    {
        $this->packages = new GitPackageManagement();
        add_filter('shgi/AdminPage/Menu', [$this, 'menu']);
        add_filter('shgi/Settings/register', [$this, 'settings']);
        add_filter('shgi/Assets/AdminFooterJS', [$this, 'footerJsVars']);

        /**
         * Rest
         */
        add_action('rest_api_init', [$this, 'registerRoute']);
        add_action('shgi_refresh_repository_metadata', [$this, 'refreshRepositoryMetadata']);
    }

    public function menu($menu)
    {
        $menu['git-packages'] = [
            'title' => __('Git Packages', 'shgi'),
        ];

        return $menu;
    }

    public function settings($settings)
    {
        $settings['git-packages-gitlab-token'] = [
            'default' => '',
            'label' => __('Acces Token', 'shgi'),
            'validate' => null,
        ];

        $settings['git-packages-github-token'] = [
            'default' => '',
            'label' => __('Personal Acces Token', 'shgi'),
            'validate' => null,
        ];

        $settings['git-packages-bitbucket-token'] = [
            'default' => '',
            'label' => __('API token', 'shgi'),
            'validate' => null,
        ];

        $settings['git-packages-bitbucket-user'] = [
            'default' => '',
            'label' => __('Atlassian Account Email', 'shgi'),
            'validate' => null,
        ];

        return $settings;
    }

    public function footerJsVars($vars)
    {
        $installerPage = isset($_GET['page']) && $_GET['page'] === sayhelloGitInstaller()->prefix . '-git-packages';
        return $this->adminPackageVars($vars, $installerPage);
    }

    private function adminPackageVars(array $vars, bool $enrich): array
    {
        $packages = $this->packages->getPackagesArray();
        foreach ($packages as &$package) {
            $package['branchListError'] = isset($this->branchListResults[$package['key']]) && is_wp_error($this->branchListResults[$package['key']]);
            $package['branchProfiles'] = $this->getBranchProfiles($package);
            $package['branchVersions'] = [];
            $package['branchStatuses'] = [];
            if ($enrich) {
                $this->scheduleMetadataRefresh($package);
                $metadata = get_site_transient($this->metadataCacheKey($package));
                $package['branchListError'] = !empty($metadata['branchListError']);
                foreach ($package['branchProfiles'] as $branch) {
                    $result = $metadata['profiles'][$branch] ?? [];
                    $package['branchStatuses'][$branch] = $result['status'] ?? null;
                    $package['branchVersions'][$branch] = $result['version'] ?? null;
                }
            }
            $activeVersion = $package['branchVersions'][$package['activeBranch']] ?? null;
            $package['updateAvailable'] = $package['provider'] === 'github'
                && empty($package['theme']) && !empty($package['version'])
                && $activeVersion && version_compare($package['version'], $activeVersion, '<');
        }
        unset($package);
        $vars['gitPackages'] = $packages;
        $vars['mustUsePlugins'] = Helpers::useMustUsePlugins();

        return $vars;
    }

    /**
     * Rest
     */

    public function registerRoute()
    {
        register_rest_route(sayhelloGitInstaller()->api_namespace, 'git-packages-refresh/(?P<slug>[^/]+)/', [
            'methods' => 'POST',
            'callback' => [$this, 'refreshRepoForAdmin'],
            'permission_callback' => function () {
                return current_user_can(Helpers::$authAdmin);
            },
        ]);

        register_rest_route(sayhelloGitInstaller()->api_namespace, 'git-packages', [
            'methods' => 'GET',
            'callback' => [$this, 'getRepos'],
            'permission_callback' => function () {
                return current_user_can(Helpers::$authAdmin);
            }
        ]);

        register_rest_route(sayhelloGitInstaller()->api_namespace, 'git-packages', [
            'methods' => 'PUT',
            'callback' => [$this, 'addRepo'],
            'permission_callback' => function () {
                return current_user_can(Helpers::$authAdmin);
            }
        ]);

        register_rest_route(sayhelloGitInstaller()->api_namespace, 'git-packages/(?P<slug>\S+)/', [
            'methods' => 'DELETE',
            'callback' => [$this, 'deleteRepo'],
            'args' => [
                'slug' => [
                    'required' => true,
                    'validate_callback' => function ($param) {
                        return is_string($param);
                    },
                ],
            ],
            'permission_callback' => function () {
                return current_user_can(Helpers::$authAdmin);
            }
        ]);

        register_rest_route(sayhelloGitInstaller()->api_namespace, 'git-packages-profiles/(?P<slug>[^/]+)/', [
            'methods' => 'POST',
            'callback' => [$this, 'updateBranchProfiles'],
            'permission_callback' => function () {
                return current_user_can(Helpers::$authAdmin);
            }
        ]);

        register_rest_route(sayhelloGitInstaller()->api_namespace, 'git-packages-update/(?P<slug>\S+)/', [
            'methods' => ['GET', 'POST'],
            'callback' => [$this, 'updateRepo'],
            'args' => [
                'slug' => [
                    'required' => true,
                    'validate_callback' => function ($param) {
                        return is_string($param);
                    },
                ],
            ],
            'permission_callback' => '__return_true'
        ]);

        register_rest_route(sayhelloGitInstaller()->api_namespace, 'git-packages-check/(?P<url>\S+)/', [
            'methods' => 'GET',
            'callback' => [$this, 'checkGitUrl'],
            'args' => [
                'url' => [
                    'required' => true,
                    'validate_callback' => function ($param) {
                        return is_string($param);
                    },
                ],
            ],
            'permission_callback' => function () {
                return current_user_can(Helpers::$authAdmin);
            }
        ]);

        register_rest_route(sayhelloGitInstaller()->api_namespace, 'git-packages-dir/', [
            'methods' => 'POST',
            'callback' => [$this, 'checkGitDir'],
            'args' => [
                'url' => [
                    'required' => true,
                    'validate_callback' => function ($param) {
                        return is_string($param);
                    },
                ],
                'branch' => [
                    'required' => true,
                    'validate_callback' => function ($param) {
                        return is_string($param);
                    },
                ],
                'dir' => [
                    'required' => true,
                    'validate_callback' => function ($param) {
                        return is_string($param);
                    },
                ],
            ],
            'permission_callback' => function () {
                return current_user_can(Helpers::$authAdmin);
            }
        ]);
    }

    public function getRepos(): array
    {
        return $this->getPackagesForAdmin();
    }

    /** Refresh remote branches, preserving saved profiles and deployment settings. */
    private function refreshBranchLists(?string $onlyKey = null, bool $background = false)
    {
        if (!$background && !current_user_can(Helpers::$authAdmin)) return;
        foreach ($this->packages->getPackages(true, false) as $key => $package) {
            if ($package['provider'] !== 'github' || ($onlyKey !== null && $key !== $onlyKey)) continue;
            if (array_key_exists($key, $this->branchListResults)) continue;
            $provider = self::getProvider($package['provider']);
            $info = $provider->getInfos($package['baseUrl'], $package['dir'] ?? '');
            if (is_wp_error($info) || !isset($info['branches']) || !is_array($info['branches'])) {
                $this->branchListResults[$key] = new \WP_Error(
                    'github_branch_list_unavailable',
                    __('Could not refresh branches. The previous list is retained. Check repository access and try again.', 'shgi'),
                    ['status' => 503]
                );
                continue;
            }
            // An empty list is valid for an empty repository. Never delete profiles.
            if ($info['branches'] !== $package['branches']) {
                $this->packages->updatePackage($key, ['branches' => $info['branches']]);
            }
            $this->branchListResults[$key] = true;
        }
    }

    private function getBranchProfiles(array $package): array
    {
        $profiles = isset($package['branchProfiles']) && is_array($package['branchProfiles'])
            ? array_values(array_filter($package['branchProfiles'], 'is_string'))
            : [];
        $activeBranch = $package['activeBranch'] ?? '';
        if ($activeBranch !== '' && !in_array($activeBranch, $profiles, true)) {
            $profiles[] = $activeBranch;
        }
        return array_values(array_unique($profiles));
    }

    public function getBranchVersion(array $package, string $branch): ?string
    {
        $this->scheduleMetadataRefresh($package);
        $metadata = get_site_transient($this->metadataCacheKey($package));
        return $metadata['profiles'][$branch]['version'] ?? null;
    }

    public function getBranchHeaders(array $package, string $branch): array
    {
        $this->scheduleMetadataRefresh($package);
        $metadata = get_site_transient($this->metadataCacheKey($package));
        return $metadata['profiles'][$branch]['headers'] ?? [];
    }

    private function metadataCacheKey(array $package): string
    {
        return 'shgi_metadata_v2_' . md5($package['baseUrl'] . '|' . ($package['dir'] ?? '') . '|' . implode('|', $this->getBranchProfiles($package)));
    }

    private function scheduleMetadataRefresh(array $package)
    {
        if (!current_user_can(Helpers::$authAdmin)) return;
        $metadata = get_site_transient($this->metadataCacheKey($package));
        if (is_array($metadata) && ($metadata['checkedAt'] ?? 0) > time() - MINUTE_IN_SECONDS) return;
        $args = [$package['key']];
        if (!wp_next_scheduled('shgi_refresh_repository_metadata', $args)) {
            wp_schedule_single_event(time(), 'shgi_refresh_repository_metadata', $args);
        }
    }

    /** Explicit page-entry request; independent of WP-Cron and page rendering. */
    public function refreshRepoForAdmin($request)
    {
        if (!current_user_can(Helpers::$authAdmin)) {
            return new \WP_Error('rest_forbidden', __('Access denied.', 'shgi'), ['status' => 403]);
        }
        $key = sanitize_text_field($request['slug']);
        $package = $this->packages->getPackage($key, true, false);
        if (!$package || $package['provider'] !== 'github') {
            return new \WP_Error('repository_not_found', __('Repository not found.', 'shgi'), ['status' => 404]);
        }
        $this->refreshRepositoryMetadata($key);
        return $this->getRepos();
    }

    /** Network access belongs in a background job or explicit REST operation. */
    public function refreshRepositoryMetadata(string $key)
    {
        $package = $this->packages->getPackage($key, true, false);
        if (!$package) return;
        $cacheKey = $this->metadataCacheKey($package);
        $attemptKey = $cacheKey . '_attempt';
        // Shared backoff prevents overlapping page-entry and cron attempts.
        if (get_site_transient($attemptKey)) return;
        $lockKey = 'shgi_metadata_lock_' . md5($package['baseUrl'] . '|' . ($package['dir'] ?? ''));
        $lease = OptionLease::acquire($lockKey, 10 * MINUTE_IN_SECONDS);
        if (!$lease) return;
        try {
            // Recheck after acquiring: a competing worker may have just finished.
            if (get_site_transient($attemptKey)) return;
            set_site_transient($attemptKey, true, 15);
            $this->refreshBranchLists($key, true);
            $package = $this->packages->getPackage($key, true, false);
            $metadata = ['checkedAt' => time(), 'branchListError' => is_wp_error($this->branchListResults[$key] ?? null), 'profiles' => []];
            foreach ($this->getBranchProfiles($package) as $branch) {
                $headers = $this->getPackageHeaders($package['baseUrl'], $branch, $package['dir'] ?? '');
                $metadata['profiles'][$branch] = [
                    'status' => is_wp_error($headers)
                        ? ($headers->get_error_code() === 'shgi_branch_missing' ? 'missing' : 'error')
                        : ($headers ? 'ready' : 'invalid'),
                    'version' => is_array($headers) ? ($headers['headers']['version'] ?? null) : null,
                    'headers' => is_array($headers) ? ($headers['headers'] ?? []) : [],
                ];
            }
            // A temporary API failure must not erase the last known versions.
            $previous = get_site_transient($cacheKey);
            foreach ($metadata['profiles'] as $branch => &$profile) {
                if ($profile['status'] === 'error') {
                    $profile['version'] = $previous['profiles'][$branch]['version'] ?? null;
                    $profile['headers'] = $previous['profiles'][$branch]['headers'] ?? [];
                }
            }
            unset($profile);
            set_site_transient($cacheKey, $metadata, DAY_IN_SECONDS);
        } finally {
            OptionLease::release($lockKey, $lease);
        }
    }

    public function updateBranchProfiles($request)
    {
        $key = sanitize_text_field($request['slug']);
        $package = $this->packages->getPackage($key);
        if (!$package || $package['provider'] !== 'github') {
            return new \WP_Error('github_package_not_found', __('GitHub package not found.', 'shgi'), ['status' => 404]);
        }
        $branch = sanitize_text_field($request->get_param('branch'));
        $action = sanitize_key($request->get_param('action'));
        if ($action !== 'remove') {
            $this->refreshBranchLists($key);
            if (isset($this->branchListResults[$key]) && is_wp_error($this->branchListResults[$key])) {
                return $this->branchListResults[$key];
            }
            $package = $this->packages->getPackage($key);
        }
        if ($action !== 'remove' && !isset($package['branches'][$branch])) {
            return new \WP_Error('github_branch_not_found', __('The selected GitHub branch does not exist.', 'shgi'), ['status' => 400]);
        }
        $profiles = $this->getBranchProfiles($package);
        if ($action === 'remove') {
            if ($branch === $package['activeBranch']) {
                return new \WP_Error('active_profile_required', __('The currently selected branch profile cannot be removed.', 'shgi'), ['status' => 409]);
            }
            $profiles = array_values(array_diff($profiles, [$branch]));
        } else {
            $profiles[] = $branch;
            $profiles = array_values(array_unique($profiles));
        }
        // Profile membership is part of the cache key. Carry retained profiles
        // into the new key so changing the list never blanks their versions.
        $previousCacheKey = $this->metadataCacheKey($package);
        $metadata = get_site_transient($previousCacheKey);
        $updatedPackage = $this->packages->updatePackage($key, ['branchProfiles' => $profiles]);
        $cacheKey = $this->metadataCacheKey($updatedPackage);
        if ($cacheKey !== $previousCacheKey && is_array($metadata)) {
            $metadata['profiles'] = array_intersect_key($metadata['profiles'] ?? [], array_flip($profiles));
            if ($action !== 'remove') {
                // Newly added profiles still need background validation.
                unset($metadata['checkedAt']);
            }
            set_site_transient($cacheKey, $metadata, DAY_IN_SECONDS);
        }
        return $this->getPackagesForAdmin();
    }

    private function getPackagesForAdmin(): array
    {
        $vars = $this->adminPackageVars([], true);
        return $vars['gitPackages'];
    }

    public function addRepo($data)
    {
        $params = $data->get_params();
        $repo_url = $params['url'];
        $theme = $params['theme'];
        $activeBranch = $params['activeBranch'];
        $headersFile = $params['headersFile'];
        $saveAsMustUsePlugin = $params['saveAsMustUsePlugin'];
        $postupdateHooks = $params['postupdateHooks'];
        $dir = Helpers::sanitizeDir($params['dir']);

        $repoData = $this->updateInfos($repo_url, $activeBranch, $theme, $saveAsMustUsePlugin, $dir, $headersFile, true, $postupdateHooks);
        if (is_wp_error($repoData)) return $repoData;

        $update = $this->updatePackage($repoData['key'], 'install');
        if (is_wp_error($update)) return $update;

        return [
            'message' => sprintf(
                __('"%s" was installed successfully', 'shgi'),
                $repoData['key']
            ),
            'packages' => $this->getPackagesForAdmin(),
            'dir' => $dir,
        ];
    }

    public function updateRepo($data)
    {
        if (!array_key_exists('key', $_GET)) return new \WP_Error('wrong_request', __('Invalid request: no key found', 'shgi'), [
            'status' => 403,
        ]);

        $key = $data['slug'];
        $deployKey = $this->packages->getDeployKey($key);
        if (!$deployKey || $_GET['key'] != $deployKey) return new \WP_Error('wrong_request', __('Invalid request: invalid key', 'shgi'), [
            'status' => 403,
        ]);

        $ref = array_key_exists('ref', $_GET) ? $_GET['ref'] : '';

        $package = $this->packages->getPackage($key);
        $webhookBranch = '';
        $githubEvent = (string) $data->get_header('x-github-event');
        $isGithubWebhook = $package && $package['provider'] === 'github'
            && ($ref === 'webhook-update' || $githubEvent !== '');
        if ($isGithubWebhook) {
            if ($data->get_method() !== 'POST') {
                return new \WP_Error('invalid_webhook_method', __('GitHub webhooks require POST.', 'shgi'), ['status' => 405]);
            }
            // Read the body separately: the URL's ref is only an update-log label.
            $payload = $data->get_json_params();
            if (!is_array($payload)) {
                $body = $data->get_body_params();
                $payload = isset($body['payload']) && is_string($body['payload'])
                    ? json_decode($body['payload'], true) : null;
            }
            if ($githubEvent !== 'push') {
                return ['updated' => false, 'message' => __('Ignored: this is not a push event.', 'shgi')];
            }
            if (!is_array($payload) || !isset($payload['ref']) || !is_string($payload['ref'])) {
                return new \WP_Error('invalid_webhook_payload', __('The push payload must include a branch ref.', 'shgi'), ['status' => 400]);
            }
            $webhookBranch = $package['activeBranch'];
            if (!empty($payload['deleted']) || $payload['ref'] !== 'refs/heads/' . $webhookBranch) {
                return ['updated' => false, 'message' => __('Ignored: this is not a push to the active branch.', 'shgi')];
            }
            $ref = 'webhook-update';
        }

        // A webhook must never switch to a different saved branch profile.
        $profileBranch = !$isGithubWebhook && isset($_GET['profile']) ? sanitize_text_field(wp_unslash($_GET['profile'])) : '';
        if ($profileBranch !== '') {
            $package = $this->packages->getPackage($key);
            if (!$package || $package['provider'] !== 'github' || !in_array($profileBranch, $this->getBranchProfiles($package), true)) {
                return new \WP_Error('invalid_branch_profile', __('The selected GitHub branch profile does not exist.', 'shgi'), ['status' => 400]);
            }
            $headers = $this->getPackageHeaders($package['baseUrl'], $profileBranch, $package['dir'] ?? '');
            if (!$headers || is_wp_error($headers)) {
                return new \WP_Error('branch_headers_unavailable', __('Plugin headers could not be read from the selected branch.', 'shgi'), ['status' => 409]);
            }
            $profileHeadersFile = $headers['headersFile'];
        }

        $update = $this->updatePackage($key, $ref, $isGithubWebhook ? $webhookBranch : $profileBranch);
        if ($profileBranch !== '' && !is_wp_error($update)) {
            $this->packages->updatePackage($key, [
                'activeBranch' => $profileBranch,
                'headersFile' => $profileHeadersFile,
            ]);
            delete_site_transient('shgi-git-packages-headers' . $key);
            // Reuse the validation performed for this operation; preserve every
            // other profile and let stale metadata refresh in the background.
            $switchedPackage = $this->packages->getPackage($key, true, false);
            $cacheKey = $this->metadataCacheKey($switchedPackage);
            $metadata = get_site_transient($cacheKey);
            if (!is_array($metadata)) $metadata = [];
            $metadata['profiles'][$profileBranch] = [
                'status' => 'ready',
                'version' => $headers['headers']['version'] ?? null,
                'headers' => $headers['headers'],
            ];
            set_site_transient($cacheKey, $metadata, DAY_IN_SECONDS);
        }
        if (is_wp_error($update)) return new \WP_Error($update->get_error_code(), $update->get_error_message(), [
            'status' => 409,
        ]);

        $package = $this->packages->getPackage($key, false, false);

        do_action('shgi/GitPackages/DoAfterUpdate', $package);

        // Return the same cached metadata shape as the list, with the installed version.
        foreach ($this->getPackagesForAdmin() as $adminPackage) {
            if ($adminPackage['key'] === $key) return $adminPackage;
        }
        return $package;
    }

    public function deleteRepo($data)
    {
        $fullDelete = array_key_exists('fullDelete', $_GET) && $_GET['fullDelete'] === '1';
        $key = $data['slug'];

        if ($fullDelete) {
            Helpers::addLog($key . ' -- ' . $this->getPackageDir($key), 'delete');
            FsHelpers::removeDir($this->getPackageDir($key));
        }

        $deleted = $this->packages->deletePackage($key);
        if (!$deleted) {
            return new \WP_Error(
                'shgi_repo_not_found',
                sprintf(
                    __('Package %s could not be updated: The package does not exist', 'shgi'),
                    '<code>' . $key . '</code>'
                ),
            );
        }

        return [
            'message' => sprintf(__('"%s" was deleted successfully', 'shgi'), $key),
            'packages' => $this->getPackagesForAdmin(),
        ];
    }

    public function checkGitUrl($data)
    {
        $url = base64_decode($data['url']);
        $provider = self::getProvider('', $url);
        if (!$provider) return new \WP_Error(
            'repository_not_found',
            sprintf(
                __("Package %s could not be found. Please make sure it's a valid URL to a GitHub, Gitlab or Bitbucket repository", 'shgi'),
                '<code>' . $url . '</code>'
            ), [
            'status' => 404,
        ]);

        $infos = $provider->getInfos($url, null);
        if (is_wp_error($infos)) return new \WP_Error(
            'repo_validation_failed',
            sprintf(
                $provider->hasToken() ?
                    __('Either it is not a valid %s repository URL, or it is private and the deposited token does not have the required permissions.', 'shgi') :
                    __('Either it is not a valid %s repository URL, or it is Private. In this case, you would have to add a corresponding token under "Access control".', 'shgi'),
                $provider->name()
            ),
            [
                'status' => 404,
                'error' => $infos->get_error_message()
            ]
        );

        return $infos;
    }

    private function getPackageHeaders($url, $branch, $dir)
    {
        $provider = self::getProvider('', $url);
        if (!$provider) {
            return null;
        }

        $contents = $provider->validateDir($url, $branch, $dir);
        if (is_wp_error($contents)) return $contents;
        if (!is_array($contents)) {
            return null;
        }

        $files = array_map(
            function ($element) {
                $element['parsed'] = self::parseHeader($element['content']);
                return $element;
            },
            $contents
        );

        $theme = array_values(array_filter($files, function ($file) {
            return $file['file'] === 'style.css' && boolval($file['parsed']['theme']);
        }));

        $plugin = array_values(array_filter($files, function ($file) {
            return boolval($file['parsed']['plugin']);
        }));

        if (count($theme) !== 0) {
            return [
                'type' => 'theme',
                'name' => $theme[0]['parsed']['theme'],
                'theme' => $theme,
                'headers' => $theme[0]['parsed'],
                'headersFile' => $theme[0]['fileUrl'],
            ];
        }

        if (count($plugin) !== 0) {
            return [
                'type' => 'plugin',
                'name' => $plugin[0]['parsed']['plugin'],
                'headers' => $plugin[0]['parsed'],
                'headersFile' => $plugin[0]['fileUrl'],
            ];
        }

        return null;
    }

    public function getPackageHeadersFile($packageKey): ?string
    {
        $package = $this->packages->getPackage($packageKey);
        if (array_key_exists('headersFile', $package) && boolval($package['headersFile'])) {
            return $package['headersFile'];
        }

        $headers = $this->getPackageHeaders($package['baseUrl'], $package['activeBranch'], array_key_exists('dir', $package) ? $package['dir'] : '');
        if (!$headers || is_wp_error($headers)) {
            return null;
        }

        if ($headers['headersFile']) $this->packages->updatePackage(
            $packageKey,
            [
                'headersFile' => $headers['headersFile']
            ]
        );

        return $headers['headersFile'];
    }

    public function loadNewPackageHeaders($key): array
    {
        $headersFile = $this->getPackageHeadersFile($key);
        if (!$headersFile) return [];

        $package = $this->packages->getPackage($key);
        $provider = self::getProvider($package['provider']);
        $file = $provider->fetchFileContent($headersFile);
        if ($file === null) return [];

        return self::parseHeader($file);
    }

    public function checkGitDir($data)
    {
        $params = $data->get_params();
        $url = $params['url'];
        $dir = Helpers::sanitizeDir($params['dir']);
        $branch = $params['branch'];

        $headers = $this->getPackageHeaders($url, $branch, $dir);
        if (is_wp_error($headers)) return $headers;

        if (!$headers) {
            return new \WP_Error(
                'package_not_found',
                sprintf(__('No valid WordPress Theme (style.css with "Theme Name" header) or WordPress Plugin (Plugin PHP file with "Plugin Name" header) was found in the %s folder of the repository.', 'shgi'), ($dir) ? $dir : 'root'),
                [
                    'status' => 400,
                ]
            );
        }

        return $headers;
    }

    /**
     * Helpers
     */

    public function updateInfos($url, $activeBranch, $theme = false, $saveAsMustUsePlugin = false, $dir = '', $headersFile = '', $new = false, $postupdateHooks = [])
    {
        $provider = self::getProvider('', $url);
        if (!$provider) {
            return new \WP_Error(
                'invalid_git_host',
                sprintf(__('"%s" is not a supported Git hoster', 'shgi'), $url)
            );
        }

        $repoData = $provider->getInfos($url, $dir);
        if (is_wp_error($repoData)) return $repoData;

        if (!array_key_exists($activeBranch, $repoData['branches'])) {
            $activeBranch = array_values(
                array_filter(
                    $repoData['branches'],
                    function ($branch) {
                        return $branch['default'];
                    }
                )
            )[0]['name'];
        }

        $this->packages->getDeployKey($repoData['key'], true);

        $repoData['theme'] = $theme;
        $repoData['saveAsMustUsePlugin'] = $saveAsMustUsePlugin;
        $repoData['activeBranch'] = $activeBranch;
        $repoData['dir'] = $dir;
        $repoData['headersFile'] = $headersFile;
        $repoData['postupdateHooks'] = $postupdateHooks;
        if ($new && $repoData['provider'] === 'github') {
            $repoData['branchProfiles'] = [$activeBranch];
        }

        return $this->packages->updatePackage($repoData['key'], $repoData, $new);
    }

    public function loadNewPackageFiles($key, $target, $branchOverride = '')
    {
        $package = $this->packages->getPackage($key);
        if (!$package) return new \WP_Error(
            'shgi_repo_not_found',
            sprintf(
                __('Package %s could not be updated: The package does not exist', 'shgi'),
                '"' . $key . '"'
            ),
        );

        $branch = $branchOverride !== '' ? $branchOverride : $package['activeBranch'];
        $provider = self::getProvider($package['provider']);
        if (!$provider) return new \WP_Error('shgi_provider_missing', __('The repository provider is unavailable.', 'shgi'));
        return PackageArchive::stage($package, $provider, $target, $branch);
    }

    private function updatePackage($key, $ref = '', $branchOverride = '')
    {
        $leaseKey = 'shgi_deploy_lock_' . md5($key);
        $lease = OptionLease::acquire($leaseKey, 15 * MINUTE_IN_SECONDS);
        if (!$lease) {
            return new \WP_Error('shgi_deploy_busy', __('An update for this package is already running.', 'shgi'));
        }
        $alreadyInMaintMode = FsHelpers::isInMaintenanceMode();
        $staging = '';
        $fail = function ($error) use ($key, $ref) {
            do_action('shgi/GitPackages/updatePackage/error', $key, $ref, $error);
            return $error;
        };
        try {
            !$alreadyInMaintMode && FsHelpers::maintenanceMode(true);
            $target = $this->getPackageDir($key);
            if (!$target) {
                return $fail(new \WP_Error('shgi_target_missing', __('The package target directory could not be resolved.', 'shgi')));
            }
            $suffix = wp_generate_password(8, false, false);
            $staging = trailingslashit(dirname($target)) . '.shgi-stage-' . basename($target) . '-' . $suffix;
            $backup = trailingslashit(dirname($target)) . '.shgi-backup-' . basename($target) . '-' . $suffix;
            $package = $this->packages->getPackage($key, false, false);
            $copied = $this->loadNewPackageFiles($key, $staging, $branchOverride);
            // A failed or partial copy must never replace the installed package.
            if ($copied !== true) {
                $error = is_wp_error($copied) ? $copied : new \WP_Error(
                    'shgi_stage_failed', __('The new package could not be staged. Installed files were left unchanged.', 'shgi')
                );
                return $fail($error);
            }
            $hadTarget = is_dir($target);
            if ($hadTarget && !FsHelpers::moveDir($target, $backup)) {
                return $fail(new \WP_Error('shgi_backup_failed', __('The existing package could not be moved to a temporary backup.', 'shgi')));
            }
            if (!FsHelpers::moveDir($staging, $target)) {
                if ($hadTarget && !FsHelpers::moveDir($backup, $target)) {
                    // Keep the only complete copy and report its exact recovery location.
                    return $fail(new \WP_Error('shgi_restore_failed', sprintf(
                        __('Installation and automatic recovery failed. Previous files remain at %s.', 'shgi'), $backup
                    )));
                }
                return $fail(new \WP_Error('shgi_install_failed', __('The new package could not be installed. Previous files were preserved.', 'shgi')));
            }
            if ($hadTarget) FsHelpers::removeDir($backup);
            if (!empty($package['theme'])) {
                wp_clean_themes_cache(false);
            } else {
                wp_clean_plugins_cache(false);
            }
            $newPackages = $this->packages->getPackages(false, false);
            do_action('shgi/GitPackages/updatePackage/success', $key, $ref, $package['version'], $newPackages[$key]['version']);
            return true;
        } finally {
            if ($staging !== '') FsHelpers::removeDir($staging);
            !$alreadyInMaintMode && FsHelpers::maintenanceMode(false);
            OptionLease::release($leaseKey, $lease);
        }
    }

    public function getPackageDir($key)
    {
        $packages = $this->packages->getPackages();
        if (!array_key_exists($key, $packages)) {
            return false;
        }
        $package = $packages[$key];

        if ($package['theme']) {
            return trailingslashit(get_theme_root()) . $key;
        }

        if ($package['saveAsMustUsePlugin']) {
            if (!is_dir(trailingslashit(WPMU_PLUGIN_DIR))) mkdir(trailingslashit(WPMU_PLUGIN_DIR));
            return trailingslashit(WPMU_PLUGIN_DIR) . $key;
        }

        return trailingslashit(WP_PLUGIN_DIR) . $key;
    }

    public static function getProvider($provider = '', $url = '')
    {
        if ($provider === Provider\Github::$provider || Provider\Github::validateUrl($url)) {
            return Provider\Github::export();
        } elseif ($provider === Provider\Gitlab::$provider || Provider\Gitlab::validateUrl($url)) {
            return Provider\Gitlab::export();
        } elseif ($provider === Provider\Bitbucket::$provider || Provider\Bitbucket::validateUrl($url)) {
            return Provider\Bitbucket::export();
        }
        return null;
    }

    private static function parseHeader($fileData)
    {
        $fileData = str_replace("\r", "\n", $fileData);
        $allHeaders = [];

        foreach (
            [
                'theme' => 'Theme Name',
                'theme-uri' => 'Theme URI',
                'plugin' => 'Plugin Name',
                'plugin-uri' => 'Plugin URI',
                'description' => 'Description',
                'tags' => 'Tags',
                'version' => 'Version',
                'requires-at-least' => 'Requires at least',
                'tested-up-to' => 'Tested up to',
                'requires-php' => 'Requires PHP',
                'author' => 'Author',
                'author-uri' => 'Author URI',
                'license' => 'License',
                'license-uri' => 'License URI',
                'text-domain' => 'Text Domain',
                'domain-path' => 'Domain Path',
                'network' => 'Network',
                'update-uri' => 'Update URI',
            ] as $field => $regex
        ) {
            if (preg_match('/^(?:[ \t]*<\?php)?[ \t\/*#@]*' . preg_quote($regex, '/') . ':(.*)$/mi', $fileData, $match) && $match[1]) {
                $allHeaders[$field] = _cleanup_header_comment($match[1]);
            } else {
                $allHeaders[$field] = '';
            }
        }

        return $allHeaders;
    }
}
