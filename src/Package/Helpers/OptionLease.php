<?php

namespace SayHello\GitInstaller\Package\Helpers;

/** Lease acquired with one INSERT IGNORE against the unique option_name index. */
class OptionLease
{
    public static function acquire(string $key, int $ttl): ?array
    {
        global $wpdb;
        $lease = ['token' => wp_generate_uuid4(), 'expires' => time() + $ttl];
        if (self::insert($key, $lease)) return $lease;
        // Read directly: another process may have replaced a cached option value.
        $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key));
        $old = $raw === null ? null : maybe_unserialize($raw);
        if (!is_array($old) || !isset($old['expires']) || $old['expires'] >= time()) return null;
        if (!self::release($key, $old) || !self::insert($key, $lease)) return null;
        return $lease;
    }

    private static function insert(string $key, array $lease): bool
    {
        global $wpdb;
        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            $key, maybe_serialize($lease)
        ));
        if ($inserted === 1) {
            wp_cache_delete($key, 'options');
            wp_cache_delete('notoptions', 'options');
            return true;
        }
        return false;
    }

    public static function release(string $key, array $lease): bool
    {
        global $wpdb;
        $deleted = $wpdb->delete($wpdb->options, [
            'option_name' => $key,
            'option_value' => maybe_serialize($lease),
        ]);
        wp_cache_delete($key, 'options');
        return (bool) $deleted;
    }
}
