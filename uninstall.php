<?php
/**
 * Uninstall Juslintek Push Notifications.
 *
 * Removes the custom subscribers table, plugin options, and transients,
 * including legacy `gratis_notify_*` entries.
 */

defined('WP_UNINSTALL_PLUGIN') || exit;
defined('ABSPATH') || exit;

global $wpdb;

$juslintek_notify_table = $wpdb->prefix . 'juslintek_notify_subscribers';
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
$wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $juslintek_notify_table));

$juslintek_notify_patterns = [
    'juslintek!_notify!_%',
    '!_transient!_juslintek!_notify!_%',
    '!_transient!_timeout!_juslintek!_notify!_%',
    'gratis!_notify!_%',
    '!_transient!_gratis!_notify!_%',
    '!_transient!_timeout!_gratis!_notify!_%',
];

foreach ($juslintek_notify_patterns as $juslintek_notify_pattern) {
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s ESCAPE '!'", $juslintek_notify_pattern));
}
