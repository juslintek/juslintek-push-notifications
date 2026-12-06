<?php declare(strict_types=1);

namespace Juslintek\PushNotifications;

defined('ABSPATH') || exit;

/**
 * Admin settings for Juslintek Push Notifications.
 *
 * Configures the opt-in prompt, polling interval, optional VAPID key,
 * displays subscriber counts from the custom table, and lets admins dispatch
 * a notification to polling clients.
 */
final class Settings {

    private const GROUP = 'juslintek_notify_settings_group';
    private const PAGE  = 'juslintek-push-notifications';

    private const OPT_ENABLED  = 'juslintek_notify_enabled';
    private const OPT_DELAY    = 'juslintek_notify_prompt_delay';
    private const OPT_POLL     = 'juslintek_notify_poll_interval';
    private const OPT_PROMPT   = 'juslintek_notify_prompt_text';
    private const OPT_VAPID    = 'juslintek_notify_vapid_public_key';

    /** Register the settings submenu page. */
    public static function register_menu(): void {
        add_options_page(
            __('Juslintek Push Notifications', 'juslintek-push-notifications'),
            __('Push Notifications', 'juslintek-push-notifications'),
            'manage_options',
            self::PAGE,
            [__CLASS__, 'render_page']
        );
    }

    /** Register options with typed sanitisers. */
    public static function register_settings(): void {
        register_setting(self::GROUP, self::OPT_ENABLED, [
            'type'              => 'boolean',
            'sanitize_callback' => [__CLASS__, 'sanitize_bool'],
            'default'           => true,
        ]);
        register_setting(self::GROUP, self::OPT_DELAY, [
            'type'              => 'integer',
            'sanitize_callback' => [__CLASS__, 'sanitize_delay'],
            'default'           => 5,
        ]);
        register_setting(self::GROUP, self::OPT_POLL, [
            'type'              => 'integer',
            'sanitize_callback' => [__CLASS__, 'sanitize_poll_interval'],
            'default'           => 30,
        ]);
        register_setting(self::GROUP, self::OPT_PROMPT, [
            'type'              => 'string',
            'sanitize_callback' => 'sanitize_text_field',
            'default'           => 'Get notified of new posts?',
        ]);
        register_setting(self::GROUP, self::OPT_VAPID, [
            'type'              => 'string',
            'sanitize_callback' => [__CLASS__, 'sanitize_vapid_key'],
            'default'           => '',
        ]);
    }

    /** Register admin-post handler for sending a custom notification. */
    public static function register_actions(): void {
        add_action('admin_post_juslintek_notify_send', [__CLASS__, 'handle_send']);
    }

    /** Dispatch a custom notification immediately (nonce + capability gated). */
    public static function handle_send(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to send notifications.', 'juslintek-push-notifications'));
        }
        check_admin_referer('juslintek_notify_send');

        $title = isset($_POST['notify_title']) ? sanitize_text_field(wp_unslash($_POST['notify_title'])) : '';
        $body  = isset($_POST['notify_body']) ? sanitize_text_field(wp_unslash($_POST['notify_body'])) : '';
        $url   = isset($_POST['notify_url']) ? esc_url_raw(wp_unslash($_POST['notify_url'])) : home_url('/');

        if ('' === $title) {
            wp_safe_redirect(add_query_arg(['page' => self::PAGE, 'juslintek_notify_sent' => 'empty'], admin_url('options-general.php')));
            exit;
        }
        if ('' === $url) {
            $url = home_url('/');
        }

        PushNotifier::publishNotification($title, $body, $url, 0);
        wp_safe_redirect(add_query_arg(['page' => self::PAGE, 'juslintek_notify_sent' => 'ok'], admin_url('options-general.php')));
        exit;
    }

    /** Coerce a checkbox to a boolean. */
    public static function sanitize_bool($value): bool {
        return (bool) $value;
    }

    /** Clamp the prompt delay to a sensible range (seconds). */
    public static function sanitize_delay($value): int {
        $value = absint($value);
        if ($value < 1) {
            $value = 1;
        }
        if ($value > 120) {
            $value = 120;
        }
        return $value;
    }

    /** Clamp the poll interval to a sensible range (seconds). */
    public static function sanitize_poll_interval($value): int {
        $value = absint($value);
        if ($value < 10) {
            $value = 10;
        }
        if ($value > 300) {
            $value = 300;
        }
        return $value;
    }

    /** Sanitize an optional base64url VAPID public key. */
    public static function sanitize_vapid_key($value): string {
        $clean = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $value);
        return is_string($clean) ? substr($clean, 0, 256) : '';
    }

    /** Whether notifications + opt-in prompt are active. */
    public static function enabled(): bool {
        return (bool) get_option(self::OPT_ENABLED, true);
    }

    /** Opt-in prompt delay in seconds. */
    public static function promptDelay(): int {
        return self::sanitize_delay(get_option(self::OPT_DELAY, 5));
    }

    /** Polling interval in seconds. */
    public static function pollInterval(): int {
        return self::sanitize_poll_interval(get_option(self::OPT_POLL, 30));
    }

    /** Opt-in prompt copy. */
    public static function promptText(): string {
        return (string) get_option(self::OPT_PROMPT, 'Get notified of new posts?');
    }

    /** Optional VAPID public key for PushManager subscriptions. */
    public static function vapidPublicKey(): string {
        return self::sanitize_vapid_key(get_option(self::OPT_VAPID, ''));
    }

    /** Render the admin screen. */
    public static function render_page(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to access this page.', 'juslintek-push-notifications'));
        }

        $stats  = PushNotifier::subscriberStats();
        $latest = PushNotifier::latest();

        echo '<div class="wrap">';
        echo '<h1>' . esc_html__('Juslintek Push Notifications', 'juslintek-push-notifications') . '</h1>';

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display flag.
        if (isset($_GET['juslintek_notify_sent'])) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display flag.
            $sent = sanitize_key(wp_unslash($_GET['juslintek_notify_sent']));
            if ('ok' === $sent) {
                echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Notification queued for connected polling subscribers.', 'juslintek-push-notifications') . '</p></div>';
            } elseif ('empty' === $sent) {
                echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__('Notification title is required.', 'juslintek-push-notifications') . '</p></div>';
            }
        }

        echo '<form method="post" action="options.php">';
        settings_fields(self::GROUP);
        echo '<table class="form-table" role="presentation"><tbody>';

        echo '<tr><th scope="row">' . esc_html__('Enable notifications', 'juslintek-push-notifications') . '</th><td>';
        echo '<label><input type="checkbox" name="' . esc_attr(self::OPT_ENABLED) . '" value="1"' . checked(self::enabled(), true, false) . '> ' . esc_html__('Show the opt-in prompt and notify on new posts', 'juslintek-push-notifications') . '</label>';
        echo '</td></tr>';

        echo '<tr><th scope="row"><label for="juslintek_notify_delay">' . esc_html__('Prompt delay (seconds)', 'juslintek-push-notifications') . '</label></th><td>';
        echo '<input type="number" min="1" max="120" id="juslintek_notify_delay" class="small-text" name="' . esc_attr(self::OPT_DELAY) . '" value="' . esc_attr((string) self::promptDelay()) . '">';
        echo '</td></tr>';

        echo '<tr><th scope="row"><label for="juslintek_notify_poll">' . esc_html__('Poll interval (seconds)', 'juslintek-push-notifications') . '</label></th><td>';
        echo '<input type="number" min="10" max="300" id="juslintek_notify_poll" class="small-text" name="' . esc_attr(self::OPT_POLL) . '" value="' . esc_attr((string) self::pollInterval()) . '">';
        echo '</td></tr>';

        echo '<tr><th scope="row"><label for="juslintek_notify_prompt">' . esc_html__('Prompt text', 'juslintek-push-notifications') . '</label></th><td>';
        echo '<input type="text" id="juslintek_notify_prompt" class="large-text" name="' . esc_attr(self::OPT_PROMPT) . '" value="' . esc_attr(self::promptText()) . '">';
        echo '</td></tr>';

        echo '<tr><th scope="row"><label for="juslintek_notify_vapid">' . esc_html__('VAPID public key (optional)', 'juslintek-push-notifications') . '</label></th><td>';
        echo '<input type="text" id="juslintek_notify_vapid" class="large-text code" name="' . esc_attr(self::OPT_VAPID) . '" value="' . esc_attr(self::vapidPublicKey()) . '">';
        echo '<p class="description">' . esc_html__('Optional base64url VAPID application server public key for PushManager subscriptions; polling works without any external key.', 'juslintek-push-notifications') . '</p>';
        echo '</td></tr>';

        echo '</tbody></table>';
        submit_button(__('Save settings', 'juslintek-push-notifications'));
        echo '</form>';

        echo '<h2>' . esc_html__('Send custom notification', 'juslintek-push-notifications') . '</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('juslintek_notify_send');
        echo '<input type="hidden" name="action" value="juslintek_notify_send">';
        echo '<table class="form-table" role="presentation"><tbody>';
        echo '<tr><th scope="row"><label for="juslintek_notify_send_title">' . esc_html__('Title', 'juslintek-push-notifications') . '</label></th><td><input type="text" id="juslintek_notify_send_title" name="notify_title" class="regular-text" required></td></tr>';
        echo '<tr><th scope="row"><label for="juslintek_notify_send_body">' . esc_html__('Message', 'juslintek-push-notifications') . '</label></th><td><input type="text" id="juslintek_notify_send_body" name="notify_body" class="large-text"></td></tr>';
        echo '<tr><th scope="row"><label for="juslintek_notify_send_url">' . esc_html__('Target URL', 'juslintek-push-notifications') . '</label></th><td><input type="url" id="juslintek_notify_send_url" name="notify_url" class="regular-text" value="' . esc_attr(home_url('/')) . '"></td></tr>';
        echo '</tbody></table>';
        submit_button(__('Send notification', 'juslintek-push-notifications'), 'secondary', 'submit', false);
        echo '</form>';

        echo '<h2>' . esc_html__('Status', 'juslintek-push-notifications') . '</h2>';
        echo '<table class="form-table" role="presentation"><tbody>';
        echo '<tr><th scope="row">' . esc_html__('Subscribers', 'juslintek-push-notifications') . '</th><td>';
        echo esc_html(
            sprintf(
                /* translators: 1: total subscribers, 2: push count, 3: polling count. */
                __('%1$d total (%2$d push, %3$d polling)', 'juslintek-push-notifications'),
                $stats['total'],
                $stats['push'],
                $stats['poll']
            )
        );
        echo '</td></tr>';
        if (!empty($latest['title'])) {
            echo '<tr><th scope="row">' . esc_html__('Latest notification', 'juslintek-push-notifications') . '</th><td>' . esc_html((string) $latest['title']) . '</td></tr>';
        }
        echo '</tbody></table>';

        echo '</div>';
    }
}
