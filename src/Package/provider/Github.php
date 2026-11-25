<?php

namespace SayHello\GitInstaller\Package\Provider;

use SayHello\GitInstaller\Helpers;

class Github extends Provider
{
    public static string $provider = 'github';

    public static function validateUrl($url): bool
    {
        if (!$url) return false;
        $parsed = self::parseGithubUrl($url);
        return $parsed['host'] === 'github.com' && isset($parsed['owner']) && isset($parsed['repo']);
    }

    private static function parseGithubUrl($url)
    {
        $regex = '/^(?:https?:\/\/)?(?:ssh:\/\/)?(?:git@)?github.com(?::|\/)([^\/]+)\/([^\/\s]+)/';
        $match = preg_match($regex, $url, $matches);

        if ($match) {
            return [
                'host' => 'github.com',
                'owner' => $matches[1],
                'repo' => $matches[2]
            ];
        }

        return [
            'host' => 'invalid',
            'owner' => '',
            'repo' => ''
        ];
    }

    public static function getInfos($url, $dir)
    {
        if (!self::validateUrl($url)) {
            return new \WP_Error(
                'invalid_url',
                sprintf(__('"%s" is not a valid GitHub repository', 'shgi'), $url)
            );
        }

        $parsedUrl = self::parseGithubUrl($url);
        $apiUrl = "https://api.github.com/repos/{$parsedUrl['owner']}/{$parsedUrl['repo']}";
        $auth = self::authenticateRequest($apiUrl);

        $response = Helpers::getRestJson($auth[0], $auth[1]);
        if (is_wp_error($response)) return $response;

        $branches = self::getBranches($parsedUrl['owner'], $parsedUrl['repo'], $response['default_branch']);

        if (is_wp_error($branches)) return $branches;

        $key = $dir ? basename($dir) : $parsedUrl['repo'];

        return [
            'key' => Helpers::sanitizeRepositoryDir($key),
            'name' => $response['name'],
            'private' => $response['private'],
            'provider' => self::$provider,
            'branches' => $branches,
            'baseUrl' => "https://github.com/{$parsedUrl['owner']}/{$parsedUrl['repo']}",
            'apiUrl' => $apiUrl,
        ];
    }

    private static function getBranches($owner, $repo, $defaultBranch)
    {
        $apiUrl = "https://api.github.com/repos/{$owner}/{$repo}";
        $response = [];
        $page = 1;
        do {
            $apiBranchesUrl = "{$apiUrl}/branches?per_page=100&page={$page}";
            $auth = self::authenticateRequest($apiBranchesUrl);
            $batch = Helpers::getRestJson($auth[0], $auth[1]);
            if (is_wp_error($batch)) return $batch;
            if (!is_array($batch) || array_values($batch) !== $batch) {
                return new \WP_Error('shgi_branch_list_invalid', __('The branch list could not be read completely.', 'shgi'));
            }
            foreach ($batch as $branch) {
                if (!is_array($branch) || !isset($branch['name']) || !is_string($branch['name']) || $branch['name'] === '') {
                    return new \WP_Error('shgi_branch_list_invalid', __('The branch list could not be read completely.', 'shgi'));
                }
            }
            $response = array_merge($response, $batch);
            $page++;
        } while (count($batch) === 100);

        $branches = [];
        foreach ($response as $branch) {
            $branches[$branch['name']] = [
                'name' => $branch['name'],
                'url' => "https://github.com/{$owner}/{$repo}/tree/{$branch['name']}",
                'zip' => "{$apiUrl}/zipball/{$branch['name']}",
                'default' => $branch['name'] === $defaultBranch,
                'db' => $defaultBranch
            ];
        }
        return $branches;
    }

    private static function getRepoFolderFiles($owner, $repo, $branch, $folder = '')
    {
        $encodedBranch = rawurlencode($branch);
        $apiUrl = "https://api.github.com/repos/{$owner}/{$repo}";
        $auth = self::authenticateRequest("{$apiUrl}/branches/{$encodedBranch}");
        $auth[1]['headers']['Cache-Control'] = 'no-cache';
        $branchResponse = wp_remote_get($auth[0], $auth[1]);
        if (is_wp_error($branchResponse)) return $branchResponse;
        $code = wp_remote_retrieve_response_code($branchResponse);
        if ($code === 404) {
            // GitHub also returns 404 for inaccessible private repositories.
            $repoAuth = self::authenticateRequest($apiUrl);
            $repoResponse = wp_remote_get($repoAuth[0], $repoAuth[1]);
            if (!is_wp_error($repoResponse) && wp_remote_retrieve_response_code($repoResponse) === 200) {
                return new \WP_Error('shgi_branch_missing', __('This branch no longer exists.', 'shgi'));
            }
        }
        if ($code !== 200) {
            return new \WP_Error('shgi_branch_check_failed', __('Could not check the branch. Check repository access and try again.', 'shgi'));
        }
        $branchData = json_decode(wp_remote_retrieve_body($branchResponse), true);
        $commit = $branchData['commit']['sha'] ?? null;
        if (!is_string($commit) || !preg_match('/^[a-f0-9]{40}$/i', $commit)) {
            return new \WP_Error('shgi_branch_check_failed', __('Could not check the branch. Check repository access and try again.', 'shgi'));
        }
        // Pin the tree and file contents to one revision; branch URLs can be CDN-cached.
        $auth = self::authenticateRequest("{$apiUrl}/git/trees/{$commit}?recursive=1");
        $response = Helpers::getRestJson($auth[0], $auth[1]);
        if (is_wp_error($response)) return $response;
        if (!isset($response['tree']) || !is_array($response['tree']) || !empty($response['truncated'])) {
            return new \WP_Error('shgi_tree_unavailable', __('Repository files could not be checked completely.', 'shgi'));
        }

        $files = array_values(
            array_filter(
                $response['tree'],
                function ($element) use ($folder) {
                    if ($element['type'] !== 'blob') return false;
                    if ($folder !== '' && strpos($element['path'], $folder) !== 0) return false;
                    $relativePath = substr($element['path'], strlen($folder));
                    if (strpos($relativePath, '/') !== false) return false;
                    return substr($relativePath, -4) === '.php' || substr($relativePath, -9) === 'style.css';
                }
            )
        );

        $result = array_map(function ($element) use ($folder, $owner, $repo, $branch, $commit) {
            $url = "https://raw.githubusercontent.com/{$owner}/{$repo}/{$branch}/{$element['path']}";
            $contentUrl = "https://raw.githubusercontent.com/{$owner}/{$repo}/{$commit}/{$element['path']}";
            $content = self::fetchFileContent($contentUrl);
            return [
                'file' => substr($element['path'], strlen($folder)),
                'fileUrl' => $url,
                'content' => $content,
            ];
        }, $files);
        foreach ($result as $file) {
            if ($file['content'] === null) {
                return new \WP_Error('shgi_file_unavailable', __('Repository files could not be read. Check access and try again.', 'shgi'));
            }
        }
        return $result;
    }

    public static function fetchFileContent($url): ?string
    {
        $auth = self::authenticateRequest($url);
        $response = Helpers::fetchPlainText($auth[0], $auth[1]);

        return is_wp_error($response) ? null : $response;
    }

    public static function validateDir($url, $branch, $dir)
    {
        $parsed = self::parseGithubUrl($url);
        return self::getRepoFolderFiles($parsed['owner'], $parsed['repo'], $branch, $dir);
    }

    public static function authenticateRequest($url, $args = [])
    {
        $authHeader = self::authHeader();
        if ($authHeader) {
            $args = [
                'headers' => [
                    'Authorization' => $authHeader,
                ]
            ];
        }

        return [$url, $args];
    }

    public static function authHeader()
    {
        $githubAuthHeader = sayhelloGitInstaller()->Settings->getSingleSettingValue('git-packages-github-token');
        if (!$githubAuthHeader) return false;
        return 'Bearer ' . Provider::trimString($githubAuthHeader);
    }

    public static function export()
    {
        return new class {
            public function name()
            {
                return 'GitHub';
            }

            public function hasToken()
            {
                return boolval(sayhelloGitInstaller()->Settings->getSingleSettingValue('git-packages-github-token'));
            }

            public function validateUrl($url)
            {
                return Github::validateUrl($url);
            }

            public function getInfos($url, $dir)
            {
                return Github::getInfos($url, $dir);
            }

            public function authenticateRequest($url, $args = [])
            {
                return Github::authenticateRequest($url, $args);
            }

            public function validateDir($url, $branch, $dir = '')
            {
                return Github::validateDir($url, $branch, $dir);
            }

            public function fetchFileContent($url)
            {
                return Github::fetchFileContent($url);
            }

            public function getAuthHeader()
            {
                return Github::authHeader();
            }
        };
    }
}


