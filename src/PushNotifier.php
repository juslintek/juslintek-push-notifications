<?php declare(strict_types=1);

namespace Juslintek\PushNotifications;

defined('ABSPATH') || exit;

/**
 * Self-hosted browser notifications with Service Worker support and REST polling.
 *
 * Stores subscribers in a dedicated database table with URL validation and
 * per-IP/per-endpoint rate limiting, enqueues front-end JS/CSS cleanly, and
 * records published posts / admin notifications for the `/latest` feed.
 */
final class PushNotifier {

    private const LATEST     = 'juslintek_notify_latest';
    private const DB_VERSION = 'juslintek_notify_db_version';
    private const SCHEMA_VER = '1.0.0';

    /** Return the custom subscribers table name. */
    public static function tableName(): string {
        global $wpdb;
        return $wpdb->prefix . 'juslintek_notify_subscribers';
    }

    /** Create the custom subscribers table on activation. */
    public static function activate(): void {
        self::createTable();
    }

    /** Ensure the custom table exists if the plugin was updated without re-activation. */
    public static function maybeCreateTable(): void {
        if (get_option(self::DB_VERSION) === self::SCHEMA_VER) {
            return;
        }
        self::createTable();
    }

    /** Create or upgrade the subscribers table using WordPress dbDelta. */
    public static function createTable(): void {
        global $wpdb;

        $table   = self::tableName();
        $charset = $wpdb->get_charset_collate();
        $sql     = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            endpoint_hash char(64) NOT NULL,
            endpoint text NOT NULL,
            sub_type varchar(20) NOT NULL DEFAULT 'poll',
            p256dh text NULL,
            auth text NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY endpoint_hash (endpoint_hash)
        ) {$charset};";

        $upgradeFile = ABSPATH . 'wp-admin/includes/upgrade.php';
        if (!function_exists('dbDelta') && file_exists($upgradeFile)) {
            require_once $upgradeFile;
        }
        if (function_exists('dbDelta')) {
            dbDelta($sql);
        }
        update_option(self::DB_VERSION, self::SCHEMA_VER, false);
    }

    /** Register the subscribe, unsubscribe, and latest REST routes. */
    public static function registerAPI(): void {
        register_rest_route('juslintek-notify/v1', '/subscribe', [
            'methods'             => 'POST',
            'permission_callback' => '__return_true',
            'callback'            => [__CLASS__, 'handleSubscribe'],
            'args'                => [
                'endpoint'  => [
                    'type'              => 'string',
                    'required'          => false,
                    'sanitize_callback' => 'esc_url_raw',
                ],
                'client_id' => [
                    'type'              => 'string',
                    'required'          => false,
                    'sanitize_callback' => 'sanitize_text_field',
                ],
                'type'      => [
                    'type'              => 'string',
                    'required'          => false,
                    'default'           => 'poll',
                    'enum'              => ['poll', 'push'],
                    'sanitize_callback' => 'sanitize_key',
                ],
            ],
        ]);

        register_rest_route('juslintek-notify/v1', '/unsubscribe', [
            'methods'             => 'POST',
            'permission_callback' => '__return_true',
            'callback'            => [__CLASS__, 'handleUnsubscribe'],
            'args'                => [
                'endpoint'  => [
                    'type'              => 'string',
                    'required'          => false,
                    'sanitize_callback' => 'esc_url_raw',
                ],
                'client_id' => [
                    'type'              => 'string',
                    'required'          => false,
                    'sanitize_callback' => 'sanitize_text_field',
                ],
            ],
        ]);

        register_rest_route('juslintek-notify/v1', '/latest', [
            'methods'             => 'GET',
            'permission_callback' => '__return_true',
            'callback'            => [__CLASS__, 'handleLatest'],
        ]);
    }

    /** Validate and persist a browser notification subscription. */
    public static function handleSubscribe(\WP_REST_Request $req): \WP_REST_Response {
        global $wpdb;

        if (!self::checkRateLimit('ip', self::visitorIpHash(), (int) apply_filters('juslintek_notify_rate_limit_ip', 10), MINUTE_IN_SECONDS)) {
            return new \WP_REST_Response(
                ['error' => __('Too many subscription requests. Please try again later.', 'juslintek-push-notifications')],
                429
            );
        }

        $params = self::extractParams($req);
        $type   = isset($params['type']) ? sanitize_key((string) $params['type']) : 'poll';
        if (!in_array($type, ['poll', 'push'], true)) {
            $type = 'poll';
        }

        $resolved = self::resolveSubscriberIdentifier($params, $type);
        if (isset($resolved['error'])) {
            return new \WP_REST_Response(['error' => $resolved['error']], 400);
        }

        $endpoint     = $resolved['endpoint'];
        $endpointHash = hash('sha256', $endpoint);

        if (!self::checkRateLimit('ep', substr($endpointHash, 0, 24), (int) apply_filters('juslintek_notify_rate_limit_endpoint', 10), HOUR_IN_SECONDS)) {
            return new \WP_REST_Response(
                ['error' => __('Endpoint subscription rate limit exceeded. Please try again later.', 'juslintek-push-notifications')],
                429
            );
        }

        self::maybeCreateTable();
        $table = self::tableName();

        $p256dh = '';
        $auth   = '';
        if (isset($params['keys']) && is_array($params['keys'])) {
            $p256dh = isset($params['keys']['p256dh']) ? substr(sanitize_text_field((string) $params['keys']['p256dh']), 0, 512) : '';
            $auth   = isset($params['keys']['auth']) ? substr(sanitize_text_field((string) $params['keys']['auth']), 0, 512) : '';
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $existingId = $wpdb->get_var(
            $wpdb->prepare('SELECT id FROM %i WHERE endpoint_hash = %s LIMIT 1', $table, $endpointHash)
        );

        if (null !== $existingId) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->update(
                $table,
                [
                    'endpoint'   => $endpoint,
                    'sub_type'   => $type,
                    'p256dh'     => $p256dh,
                    'auth'       => $auth,
                    'created_at' => gmdate('Y-m-d H:i:s'),
                ],
                ['id' => (int) $existingId],
                ['%s', '%s', '%s', '%s', '%s'],
                ['%d']
            );
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $total = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $table));
            $max   = (int) apply_filters('juslintek_notify_max_subscribers', 10000);
            if ($max > 0 && $total >= $max) {
                return new \WP_REST_Response(
                    ['error' => __('Subscriber capacity reached.', 'juslintek-push-notifications')],
                    429
                );
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->insert(
                $table,
                [
                    'endpoint_hash' => $endpointHash,
                    'endpoint'      => $endpoint,
                    'sub_type'      => $type,
                    'p256dh'        => $p256dh,
                    'auth'          => $auth,
                    'created_at'    => gmdate('Y-m-d H:i:s'),
                ],
                ['%s', '%s', '%s', '%s', '%s', '%s']
            );
        }

        return new \WP_REST_Response(['subscribed' => true, 'type' => $type], 200);
    }

    /** Remove an existing subscriber by endpoint URL or polling client ID. */
    public static function handleUnsubscribe(\WP_REST_Request $req): \WP_REST_Response {
        global $wpdb;

        if (!self::checkRateLimit('ip', self::visitorIpHash(), (int) apply_filters('juslintek_notify_rate_limit_ip', 10), MINUTE_IN_SECONDS)) {
            return new \WP_REST_Response(
                ['error' => __('Too many requests. Please try again later.', 'juslintek-push-notifications')],
                429
            );
        }

        $params   = self::extractParams($req);
        $resolved = self::resolveSubscriberIdentifier($params, 'poll');
        if (isset($resolved['error'])) {
            return new \WP_REST_Response(['error' => $resolved['error']], 400);
        }

        $table        = self::tableName();
        $endpointHash = hash('sha256', $resolved['endpoint']);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->delete($table, ['endpoint_hash' => $endpointHash], ['%s']);

        return new \WP_REST_Response(['unsubscribed' => true], 200);
    }

    /** Return the latest notification payload for polling clients. */
    public static function handleLatest(): \WP_REST_Response {
        return new \WP_REST_Response(self::latest(), 200);
    }

    /**
     * Latest stored notification, or an empty array.
     *
     * @return array<string, int|string>
     */
    public static function latest(): array {
        $latest = get_option(self::LATEST, []);
        return is_array($latest) ? $latest : [];
    }

    /**
     * Return subscriber counts broken down by type from the custom table.
     *
     * @return array{total: int, push: int, poll: int}
     */
    public static function subscriberStats(): array {
        global $wpdb;

        self::maybeCreateTable();
        $table = self::tableName();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results(
            $wpdb->prepare('SELECT sub_type, COUNT(*) AS cnt FROM %i GROUP BY sub_type', $table),
            ARRAY_A
        );

        $stats = ['total' => 0, 'push' => 0, 'poll' => 0];
        if (!is_array($rows)) {
            return $stats;
        }
        foreach ($rows as $row) {
            $subType = (string) ($row['sub_type'] ?? '');
            $count   = (int) ($row['cnt'] ?? 0);
            $stats['total'] += $count;
            if ('push' === $subType) {
                $stats['push'] += $count;
            } elseif ('poll' === $subType) {
                $stats['poll'] += $count;
            }
        }
        return $stats;
    }

    /** Record the latest published post as a notification payload. */
    public static function onPublish(mixed $postId): void {
        if (!Settings::enabled()) {
            return;
        }

        $postId = absint($postId);
        if ($postId <= 0 || wp_is_post_revision($postId) || wp_is_post_autosave($postId)) {
            return;
        }

        $post = get_post($postId);
        if (!$post || 'post' !== $post->post_type || 'publish' !== $post->post_status) {
            return;
        }

        self::publishNotification(
            wp_strip_all_tags((string) $post->post_title),
            wp_trim_words(wp_strip_all_tags((string) $post->post_content), 20),
            (string) get_permalink($postId),
            $postId
        );
    }

    /**
     * Persist a notification payload to be delivered on the next poll.
     *
     * @return array{id: int, title: string, body: string, url: string, time: int}
     */
    public static function publishNotification(string $title, string $body, string $url, int $id = 0): array {
        $payload = [
            'id'    => absint($id),
            'title' => sanitize_text_field($title),
            'body'  => sanitize_text_field($body),
            'url'   => esc_url_raw($url),
            'time'  => time(),
        ];
        update_option(self::LATEST, $payload, false);
        return $payload;
    }

    /** Enqueue front-end script, stylesheet, and inline configuration cleanly. */
    public static function enqueueAssets(): void {
        if (is_admin() || !Settings::enabled()) {
            return;
        }

        wp_enqueue_style(
            'juslintek-notify',
            JUSLINTEK_NOTIFY_URL . 'assets/notify.css',
            [],
            JUSLINTEK_NOTIFY_VERSION
        );

        wp_enqueue_script(
            'juslintek-notify',
            JUSLINTEK_NOTIFY_URL . 'assets/notify.js',
            [],
            JUSLINTEK_NOTIFY_VERSION,
            true
        );

        $config = [
            'subscribeUrl'   => esc_url_raw(rest_url('juslintek-notify/v1/subscribe')),
            'unsubscribeUrl' => esc_url_raw(rest_url('juslintek-notify/v1/unsubscribe')),
            'latestUrl'      => esc_url_raw(rest_url('juslintek-notify/v1/latest')),
            'swUrl'          => esc_url_raw(JUSLINTEK_NOTIFY_URL . 'assets/sw.js'),
            'promptDelayMs'  => Settings::promptDelay() * 1000,
            'pollIntervalMs' => Settings::pollInterval() * 1000,
            'promptText'     => Settings::promptText(),
            'vapidPublicKey' => Settings::vapidPublicKey(),
            'i18n'           => [
                'allow'     => __('Allow', 'juslintek-push-notifications'),
                'dismiss'   => __('No thanks', 'juslintek-push-notifications'),
                'close'     => __('Dismiss notification', 'juslintek-push-notifications'),
                'view'      => __('View', 'juslintek-push-notifications'),
                'dialog'    => __('Notification opt-in prompt', 'juslintek-push-notifications'),
            ],
        ];

        $json = wp_json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP);
        wp_add_inline_script(
            'juslintek-notify',
            'window.juslintekNotifyConfig = ' . (false !== $json ? $json : '{}') . ';',
            'before'
        );
    }

    /** Extract request parameters from JSON body with fallback to REST params. */
    private static function extractParams(\WP_REST_Request $req): array {
        $json = $req->get_json_params();
        if (is_array($json) && !empty($json)) {
            return $json;
        }
        $params = $req->get_params();
        return is_array($params) ? $params : [];
    }

    /**
     * Validate and normalize subscriber endpoint URL or polling client ID.
     *
     * Whenever `endpoint` is supplied, it must pass wp_http_validate_url().
     * Polling subscribers without an external push URL may supply a valid `client_id`.
     *
     * @return array{endpoint?: string, error?: string}
     */
    private static function resolveSubscriberIdentifier(array $params, string $type): array {
        $rawEndpoint = isset($params['endpoint']) && is_string($params['endpoint']) ? trim($params['endpoint']) : '';
        if ('' !== $rawEndpoint) {
            $validated = wp_http_validate_url($rawEndpoint);
            if (false === $validated) {
                return ['error' => __('Invalid endpoint URL.', 'juslintek-push-notifications')];
            }
            $scheme = wp_parse_url($validated, PHP_URL_SCHEME);
            if (!in_array($scheme, ['http', 'https'], true)) {
                return ['error' => __('Endpoint URL must use HTTP or HTTPS.', 'juslintek-push-notifications')];
            }
            return ['endpoint' => esc_url_raw($validated, ['http', 'https'])];
        }

        if ('push' === $type) {
            return ['error' => __('Push subscriptions require a valid endpoint URL.', 'juslintek-push-notifications')];
        }

        $clientId = isset($params['client_id']) && is_string($params['client_id']) ? trim($params['client_id']) : '';
        if (1 !== preg_match('/^[A-Za-z0-9_-]{8,64}$/', $clientId)) {
            return ['error' => __('Provide a valid endpoint URL or client identifier.', 'juslintek-push-notifications')];
        }

        return ['endpoint' => 'poll:' . $clientId];
    }

    /** Hash REMOTE_ADDR for transient rate-limit keys without trusting spoofable headers. */
    private static function visitorIpHash(): string {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : 'unknown';
        return substr(hash('sha256', wp_salt('auth') . '|' . $ip), 0, 24);
    }

    /** Enforce a transient-backed sliding window counter. */
    private static function checkRateLimit(string $scope, string $keyHash, int $limit, int $windowSeconds): bool {
        if ($limit <= 0) {
            return true;
        }
        $transientKey = 'juslintek_notify_rl_' . $scope . '_' . $keyHash;
        $count        = (int) get_transient($transientKey);
        if ($count >= $limit) {
            return false;
        }
        set_transient($transientKey, $count + 1, $windowSeconds);
        return true;
    }
}
