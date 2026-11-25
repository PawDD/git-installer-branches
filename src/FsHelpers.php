<?php

namespace SayHello\GitInstaller;

class FsHelpers
{
    public static function moveDir($from, $to): bool
    {
        return @rename(
            $from,
            $to
        );
    }

    public static function copyDir($from, $to): bool
    {
        if (!is_dir($from)) {
            return false;
        }
        if (!is_dir($to) && !@mkdir($to, 0755, true)) {
            return false;
        }
        $items = @scandir($from);
        if ($items === false) return false;
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $source = trailingslashit($from) . $item;
            $target = trailingslashit($to) . $item;
            if (is_link($source)) return false;
            if (is_dir($source)) {
                if (!self::copyDir($source, $target)) {
                    return false;
                }
            } elseif (!@copy($source, $target)) {
                return false;
            }
        }
        return true;
    }

    public static function removeDir($dir)
    {
        if (is_dir($dir)) {
            $objects = scandir($dir);
            foreach ($objects as $object) {
                if ($object != "." && $object != "..") {
                    if (filetype($dir . "/" . $object) == "dir") {
                        self::removeDir($dir . "/" . $object);
                    } else {
                        unlink($dir . "/" . $object);
                    }
                }
            }
            reset($objects);
            rmdir($dir);
        }
    }

    public static function unzip($zipFile, $dest)
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipFile) !== true) {
            return new \WP_Error('shgi_repo_unzip_failed', __('The archive could not be opened.', 'shgi'));
        }
        try {
            $bytes = 0;
            if ($zip->numFiles > 10000) return new \WP_Error('shgi_archive_size', __('The archive contains too many entries.', 'shgi'));
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->statIndex($i);
                $name = $entry['name'];
                $bytes += $entry['size'];
                $opsys = $attributes = 0;
                $zip->getExternalAttributesIndex($i, $opsys, $attributes);
                if ($name === '' || $name[0] === '/' || strpos($name, '\\') !== false || strpos($name, "\0") !== false
                    || preg_match('~(^|/)\.\.?(/|$)|:~', $name) || (($attributes >> 16) & 0170000) === 0120000) {
                    return new \WP_Error('shgi_archive_path', __('The archive contains an unsafe path or symbolic link.', 'shgi'));
                }
                if ($bytes > 536870912) return new \WP_Error('shgi_archive_size', __('The unpacked archive exceeds the size limit.', 'shgi'));
            }
            if (!@$zip->extractTo($dest)) {
                return new \WP_Error('shgi_repo_unzip_failed', __('The archive could not be fully unpacked.', 'shgi'));
            }
            return true;
        } finally {
            $zip->close();
        }
    }

    public static function isInMaintenanceMode()
    {
        $file = ABSPATH . '.maintenance';
        return file_exists($file);
    }

    public static function maintenanceMode($enable = false)
    {
        $file = ABSPATH . '.maintenance';
        if ($enable) {
            $maintenance_string = '<?php $upgrading = ' . time() . '; ?>';
            if (file_exists($file)) {
                unlink($file);
            }
            file_put_contents($file, $maintenance_string);
        } elseif (!$enable && file_exists($file)) {
            unlink($file);
        }
    }
}
