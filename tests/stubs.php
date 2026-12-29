<?php
// Just enough WordPress for the plugin files to load outside WordPress.
define('ABSPATH', __DIR__ . '/');
$GLOBALS['wp_stub_hooks'] = [];
foreach (['add_action', 'add_filter', 'add_shortcode'] as $fn) {
    eval("function $fn(\$hook, ...\$args) { \$GLOBALS['wp_stub_hooks'][] = \$hook; return true; }");
}
foreach (['register_activation_hook', 'register_deactivation_hook'] as $fn) {
    eval("function $fn(...\$args) { return true; }");
}
