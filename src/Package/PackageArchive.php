<?php

namespace SayHello\GitInstaller\Package;

use SayHello\GitInstaller\FsHelpers;

/** Server-side archive transport shared by manual deployments and WP_Upgrader. */
class PackageArchive
{
    private const MAX_BYTES = 104857600;

    public static function stage(array $package, $provider, string $target, string $branch)
    {
        if (!class_exists('ZipArchive')) return new \WP_Error('shgi_zip_unavailable', __('The PHP ZIP extension is required to install packages.', 'shgi'));
        $url = $package['branches'][$branch]['zip'] ?? '';
        $hosts = ['github' => ['api.github.com'], 'gitlab' => ['gitlab.com'], 'bitbucket' => ['bitbucket.org', 'api.bitbucket.org']];
        $parts = parse_url($url);
        if (!$parts || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['port']) || !in_array(strtolower($parts['host'] ?? ''), $hosts[$package['provider']] ?? [], true)) {
            return new \WP_Error('shgi_archive_url', __('The saved archive URL is not a supported provider URL.', 'shgi'));
        }
        $dir = $package['dir'] ?? '';
        if (!self::validRelativePath($dir)) {
            return new \WP_Error('shgi_archive_path', __('The package subdirectory is invalid.', 'shgi'));
        }
        $archive = self::tempFile('shgi-archive.zip');
        if (!$archive) return new \WP_Error('shgi_temp_failed', __('A temporary archive could not be created.', 'shgi'));
        $working = $archive . '-files';
        try {
            if (!mkdir($working, 0700)) return new \WP_Error('shgi_temp_failed', __('A temporary directory could not be created.', 'shgi'));
            $auth = $provider->authenticateRequest($url);
            if ($auth[0] !== $url) return new \WP_Error('shgi_archive_url', __('The archive URL could not be authenticated.', 'shgi'));
            $args = $auth[1];
            $origin = strtolower($parts['host']);
            // Follow only safe HTTPS URLs; credentials never cross to another host.
            $deadline = time() + 200;
            for ($redirect = 0; $redirect <= 5; $redirect++) {
                if (time() >= $deadline) return new \WP_Error('shgi_archive_timeout', __('The repository download timed out.', 'shgi'));
                $args['timeout'] = max(1, $deadline - time());
                $args['stream'] = true;
                $args['filename'] = $archive;
                $args['redirection'] = 0;
                $args['limit_response_size'] = self::MAX_BYTES + 1;
                $response = wp_safe_remote_get($url, $args);
                if (is_wp_error($response)) return new \WP_Error('shgi_archive_download', __('The repository archive could not be downloaded.', 'shgi'));
                $status = wp_remote_retrieve_response_code($response);
                if (in_array($status, [301, 302, 303, 307, 308], true)) {
                    $location = wp_remote_retrieve_header($response, 'location');
                    $next = is_string($location) ? \WP_Http::make_absolute_url($location, $url) : '';
                    $nextParts = parse_url($next);
                    if (!$nextParts || ($nextParts['scheme'] ?? '') !== 'https' || isset($nextParts['user'])
                        || isset($nextParts['pass']) || isset($nextParts['port'])) {
                        return new \WP_Error('shgi_archive_redirect', __('The archive redirect is invalid.', 'shgi'));
                    }
                    if (strtolower($nextParts['host'] ?? '') !== $origin) {
                        // Do not restore credentials even if a later redirect returns.
                        $args['headers'] = [];
                        unset($args['cookies']);
                    }
                    $url = $next;
                    continue;
                }
                if ($status !== 200) return new \WP_Error('shgi_archive_download', __('The repository archive could not be downloaded.', 'shgi'));
                clearstatcache(true, $archive);
                if (filesize($archive) > self::MAX_BYTES) return new \WP_Error('shgi_archive_size', __('The repository archive exceeds the size limit.', 'shgi'));
                $unpacked = FsHelpers::unzip($archive, $working);
                if (is_wp_error($unpacked)) return $unpacked;
                $roots = array_values(array_filter(scandir($working), function ($name) { return $name !== '.' && $name !== '..'; }));
                if (count($roots) !== 1 || !is_dir($working . '/' . $roots[0])) {
                    return new \WP_Error('shgi_archive_layout', __('The archive must contain a single repository directory.', 'shgi'));
                }
                $source = $working . '/' . $roots[0] . ($dir !== '' ? '/' . trim($dir, '/') : '');
                if (!is_dir($source)) return new \WP_Error('shgi_repo_directory_missing', __('The selected package directory is missing from the archive.', 'shgi'));
                $candidates = !empty($package['theme']) ? [$source . '/style.css'] : glob($source . '/*.php');
                $header = !empty($package['theme']) ? 'Theme Name' : 'Plugin Name';
                $valid = false;
                foreach ($candidates as $candidate) {
                    $content = is_file($candidate) ? file_get_contents($candidate, false, null, 0, 8192) : false;
                    if (is_string($content) && preg_match('/^[ \t\/*#@]*' . $header . '\s*:\s*\S/im', $content)) {
                        $valid = true;
                        break;
                    }
                }
                if (!$valid) return new \WP_Error('shgi_package_headers', __('The archive does not contain a valid plugin or theme header.', 'shgi'));
                return FsHelpers::copyDir($source, $target);
            }
            return new \WP_Error('shgi_archive_redirect', __('The archive redirected too many times.', 'shgi'));
        } finally {
            if (is_file($archive)) unlink($archive);
            FsHelpers::removeDir($working);
        }
    }

    private static function tempFile(string $name)
    {
        if (!function_exists('wp_tempnam')) require_once ABSPATH . 'wp-admin/includes/file.php';
        return wp_tempnam($name);
    }

    public static function validRelativePath(string $path): bool
    {
        if ($path === '') return true;
        return $path[0] !== '/' && strpos($path, '\\') === false && strpos($path, "\0") === false
            && !preg_match('~(^|/)(\.\.?)(/|$)|:~', $path);
    }

    public static function forUpgrader(array $package, $provider)
    {
        $zipPath = self::tempFile('shgi-package.zip');
        if (!$zipPath) return new \WP_Error('shgi_temp_failed', __('A temporary archive could not be created.', 'shgi'));
        $working = $zipPath . '-package';
        $ok = false;
        try {
            if (!mkdir($working, 0700)) return new \WP_Error('shgi_temp_failed', __('A temporary directory could not be created.', 'shgi'));
            $key = $package['key'];
            if (!preg_match('/^[a-zA-Z0-9_-]+$/D', $key)) return new \WP_Error('shgi_package_key', __('The package key is invalid.', 'shgi'));
            $result = self::stage($package, $provider, $working . '/' . $key, $package['activeBranch']);
            if ($result !== true) return is_wp_error($result) ? $result : new \WP_Error('shgi_stage_failed', __('The package could not be staged.', 'shgi'));
            $zip = new \ZipArchive();
            if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) return new \WP_Error('shgi_zip_failed', __('The package archive could not be created.', 'shgi'));
            try {
                $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($working, \FilesystemIterator::SKIP_DOTS));
                foreach ($files as $file) {
                    if (!$file->isFile() || !$zip->addFile($file->getPathname(), str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($working) + 1)))) {
                        return new \WP_Error('shgi_zip_failed', __('The package archive could not be created.', 'shgi'));
                    }
                }
            } finally {
                $closed = $zip->close();
            }
            if (!$closed) return new \WP_Error('shgi_zip_failed', __('The package archive could not be created.', 'shgi'));
            $ok = true;
            return $zipPath;
        } finally {
            FsHelpers::removeDir($working);
            if (!$ok && is_file($zipPath)) unlink($zipPath);
        }
    }
}
