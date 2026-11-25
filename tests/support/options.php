<?php
if (!function_exists('current_user_can')) {
    function current_user_can($cap) { return true; }
}
// Minimal option store for standalone tests; integration tests use WordPress SQL.
if (!function_exists('add_option')) {
    function add_option($key, $value, ...$args) {
        if (isset($GLOBALS['options'][$key])) return false;
        $GLOBALS['options'][$key] = $value;
        return true;
    }
}
if (!function_exists('get_option')) {
    function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
}
if (!function_exists('maybe_unserialize')) {
    function maybe_unserialize($value) { return unserialize($value); }
}
if (!function_exists('maybe_serialize')) {
    function maybe_serialize($value) { return serialize($value); }
}
if (!function_exists('wp_cache_delete')) {
    function wp_cache_delete(...$args) {}
}
if (!function_exists('wp_generate_uuid4')) {
    function wp_generate_uuid4() { return bin2hex(random_bytes(16)); }
}
class ShgiTestOptionDatabase {
    public $options = 'options';
    public function prepare($sql, ...$args) { return [$sql, $args]; }
    public function query($query) {
        [$sql, $args] = $query;
        if (isset($GLOBALS['options'][$args[0]])) return 0;
        $GLOBALS['options'][$args[0]] = unserialize($args[1]); return 1;
    }
    public function get_var($query) { return isset($GLOBALS['options'][$query[1][0]]) ? serialize($GLOBALS['options'][$query[1][0]]) : null; }

    public function delete($table, $where) {
        $key = $where['option_name'];
        if (isset($GLOBALS['options'][$key]) && serialize($GLOBALS['options'][$key]) === $where['option_value']) {
            unset($GLOBALS['options'][$key]); return 1;
        }
        return 0;
    }
}
$GLOBALS['wpdb'] = new ShgiTestOptionDatabase();
