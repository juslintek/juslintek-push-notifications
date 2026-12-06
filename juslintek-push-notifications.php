<?php
/**
 * Plugin Name: Juslintek Push Notifications
 * Plugin URI: https://github.com/juslintek/juslintek-push-notifications
 * Description: Self-hosted browser notifications with Service Worker registration, custom subscriber storage, and REST polling.
 * Version: 1.0.0
 * Requires at least: 6.2
 * Requires PHP: 8.1
 * Author: Linas Jusys
 * Author URI: https://github.com/juslintek
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: juslintek-push-notifications
 */

defined('ABSPATH') || exit;

define('JUSLINTEK_NOTIFY_VERSION', '1.0.0');
define('JUSLINTEK_NOTIFY_FILE', __FILE__);
define('JUSLINTEK_NOTIFY_DIR', plugin_dir_path(__FILE__));
define('JUSLINTEK_NOTIFY_URL', plugin_dir_url(__FILE__));

require_once __DIR__ . '/autoload.php';

register_activation_hook(__FILE__, [\Juslintek\PushNotifications\PushNotifier::class, 'activate']);

add_action('plugins_loaded', [\Juslintek\PushNotifications\PushNotifier::class, 'maybeCreateTable']);
add_action('publish_post', [\Juslintek\PushNotifications\PushNotifier::class, 'onPublish']);
add_action('wp_enqueue_scripts', [\Juslintek\PushNotifications\PushNotifier::class, 'enqueueAssets']);
add_action('rest_api_init', [\Juslintek\PushNotifications\PushNotifier::class, 'registerAPI']);

// Admin settings page + custom notification dispatch.
add_action('admin_menu', [\Juslintek\PushNotifications\Settings::class, 'register_menu']);
add_action('admin_init', [\Juslintek\PushNotifications\Settings::class, 'register_settings']);
\Juslintek\PushNotifications\Settings::register_actions();
