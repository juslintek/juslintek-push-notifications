=== Juslintek Push Notifications ===
Contributors: juslintek
Tags: push notifications, notifications, web push, alerts, browser
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Self-hosted browser notifications with Service Worker support, custom subscriber storage, and REST polling.

== Description ==

Juslintek Push Notifications lets visitors opt in to browser notifications for newly published posts or custom admin announcements without relying on a third-party SaaS push platform.

**Features:**

* Configurable browser notification opt-in prompt (delay, prompt text, polling interval)
* Local Service Worker (`assets/sw.js`) registration and Web Push `PushManager` support (with optional VAPID public key)
* Automatic REST polling on `/wp-json/juslintek-notify/v1/latest` with browser notifications and accessible toast fallback
* Dedicated database subscriber table (`{$wpdb->prefix}juslintek_notify_subscribers`)
* Rate-limited `/wp-json/juslintek-notify/v1/subscribe` and `/unsubscribe` endpoints with strict URL validation
* Admin notification composer and subscriber breakdown under **Settings → Push Notifications**

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/`.
2. Activate the plugin through the **Plugins** menu in WordPress.
3. Configure it from **Settings → Push Notifications** in the WordPress admin.

== Frequently Asked Questions ==

= Does this plugin require an external push service? =

No. Browser notification delivery uses the plugin's own Service Worker and WordPress REST polling endpoint. If you configure an optional VAPID public key, compatible browsers also register a `PushManager` subscription.

= Does this plugin make external HTTP requests? =

No. The plugin stores subscriptions locally in your WordPress database and does not contact external analytics or third-party push SaaS servers.

= Where do I get support? =

Open an issue on the plugin's GitHub repository: https://github.com/juslintek/juslintek-push-notifications

== Changelog ==

= 1.0.0 =
* Initial public release.

== Upgrade Notice ==

= 1.0.0 =
Initial public release.
