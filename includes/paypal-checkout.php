<?php
defined('ABSPATH') || exit;

final class TCS_PayPal_Sandbox_Checkout {
    private const API = 'https://api-m.sandbox.paypal.com';
    private const ACTION = 'tcs_start_paypal_subscription';
    private const UNTIL = '_tcs_paypal_sandbox_until';

    public static function register(): void {
        add_shortcode('tcs_paypal_checkout', [self::class, 'render']);
        add_action('admin_post_' . self::ACTION, [self::class, 'start']);
        add_action('rest_api_init', static function () {
            register_rest_route('tcs/v1', '/paypal-webhook', [
                'methods' => 'POST',
                'permission_callback' => '__return_true',
                'callback' => [self::class, 'webhook'],
            ]);
        });
    }

    private static function setting(string $key): string {
        $name = 'TCS_PAYPAL_SANDBOX_' . $key;
        return trim((string) (defined($name) ? constant($name) : getenv($name)));
    }

    private static function eligible(int $uid): bool {
        return wp_get_environment_type() !== 'production' && $uid > 0
            && !get_user_meta($uid, '_tcs_email_pending', true);
    }

    private static function plan(string $interval): string {
        return in_array($interval, ['monthly', 'annual'], true)
            ? self::setting(strtoupper($interval) . '_PLAN_ID') : '';
    }

    private static function request(string $path, array $args): array {
        $args['timeout'] = 15;
        $args['redirection'] = 0;
        $res = wp_remote_request(self::API . $path, $args);
        $code = wp_remote_retrieve_response_code($res);
        if (is_wp_error($res) || $code < 200 || $code >= 300) {
            throw new RuntimeException('PayPal request failed.');
        }
        $json = json_decode(wp_remote_retrieve_body($res), true);
        if (!is_array($json)) {
            throw new RuntimeException('Invalid PayPal response.');
        }
        return $json;
    }

    private static function api(string $path, ?array $payload = null, array $headers = []): array {
        static $token;
        if (!$token) {
            $basic = self::setting('CLIENT_ID') . ':' . self::setting('CLIENT_SECRET');
            $auth = self::request('/v1/oauth2/token', [
                'method' => 'POST',
                'headers' => ['Authorization' => 'Basic ' . base64_encode($basic)],
                'body' => ['grant_type' => 'client_credentials'],
            ]);
            $token = $auth['access_token'] ?? '';
            if (!$token) {
                throw new RuntimeException('Missing PayPal token.');
            }
        }
        $headers['Authorization'] = 'Bearer ' . $token;
        $args = ['method' => 'GET', 'headers' => $headers];
        if ($payload !== null) {
            $args['method'] = 'POST';
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = wp_json_encode($payload);
        }
        return self::request($path, $args);
    }

    private static function save(int $uid, string $key, $value): void {
        update_user_meta($uid, $key, $value);
        if (get_user_meta($uid, $key, true) !== $value) {
            throw new RuntimeException('Membership data could not be saved.');
        }
    }

    public static function render(): string {
        $uid = get_current_user_id();
        if (!self::eligible($uid) || isset($_GET['checkout_return'])) {
            return '';
        }
        $interval = $_GET['billing_interval'] ?? 'monthly';
        if (!is_string($interval) || !self::plan($interval)
            || !self::setting('CLIENT_ID') || !self::setting('CLIENT_SECRET')) {
            return '<p>PayPal sandbox checkout is unavailable.</p>';
        }

        if (isset($_GET['tcs_paypal_return'])) {
            $id = get_user_meta($uid, '_tcs_paypal_sandbox_' . $interval, true)['id'] ?? '';
            try {
                if ($id) {
                    self::sync($id, $uid);
                }
            } catch (Throwable $error) {
                return '<p>PayPal confirmation is pending. Refresh this page to check again.</p>';
            }
            return (int) get_user_meta($uid, self::UNTIL, true) > time()
                ? '<p>Your PayPal payment is confirmed. <a href="' . esc_url(home_url('/my-collection/')) . '">Open My Collection</a></p>'
                : '<p>Waiting for your first PayPal payment. Refresh this page to check again.</p>';
        }
        if (tcs_user_has_premium($uid)) {
            return '';
        }
        return '<form class="tcs-checkout-paypal" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="' . self::ACTION . '">'
            . '<input type="hidden" name="billing_interval" value="' . esc_attr($interval) . '">'
            . wp_nonce_field(self::ACTION, '_wpnonce', false, false)
            . '<button class="btn btn-outline-primary w-100" type="submit">Subscribe with PayPal</button></form>';
    }

    public static function start(): void {
        $uid = get_current_user_id();
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !self::eligible($uid)) {
            wp_die('Sign in with a verified account.', '', ['response' => 403]);
        }
        check_admin_referer(self::ACTION);
        $interval = $_POST['billing_interval'] ?? '';
        if (!is_string($interval) || !self::plan($interval)) {
            wp_die('Choose Monthly or Annually.', '', ['response' => 400]);
        }
        $url = '';
        try {
            $lock = new TCS_Collection_Import_Lock('paypal-checkout:' . $uid);
            $lock->run(static function ($lock) use ($uid, $interval, &$url) {
                if (tcs_user_has_premium($uid)) {
                    throw new RuntimeException('Already Premium.');
                }
                $key = '_tcs_paypal_sandbox_' . $interval;
                $attempt = get_user_meta($uid, $key, true);
                if (!empty($attempt['id'])) {
                    $sub = self::api('/v1/billing/subscriptions/' . rawurlencode($attempt['id']));
                    if (in_array($sub['status'] ?? '', ['CANCELLED', 'EXPIRED'], true)) {
                        $attempt = [];
                    }
                }
                if (empty($attempt['ref'])) {
                    $attempt = ['ref' => wp_generate_uuid4(), 'plan' => self::plan($interval)];
                    self::save($uid, $key, $attempt);
                }
                if (empty($attempt['id'])) {
                    $page = add_query_arg('billing_interval', $interval, home_url('/premium-checkout/'));
                    $sub = self::api('/v1/billing/subscriptions', [
                        'plan_id' => $attempt['plan'],
                        'custom_id' => $uid . ':' . $attempt['ref'],
                        'application_context' => [
                            'user_action' => 'SUBSCRIBE_NOW',
                            'return_url' => add_query_arg('tcs_paypal_return', '1', $page),
                            'cancel_url' => $page,
                        ],
                    ], ['PayPal-Request-Id' => $attempt['ref'], 'Prefer' => 'return=representation']);
                    if (empty($sub['id'])) {
                        throw new RuntimeException('Missing subscription ID.');
                    }
                    $attempt['id'] = $sub['id'];
                    $lock->assert_owned();
                    self::save($uid, $key, $attempt);
                }
                foreach ($sub['links'] ?? [] as $link) {
                    if (($link['rel'] ?? '') === 'approve'
                        && wp_parse_url($link['href'], PHP_URL_SCHEME) === 'https'
                        && wp_parse_url($link['href'], PHP_URL_HOST) === 'www.sandbox.paypal.com') {
                        $url = $link['href'];
                        return;
                    }
                }
                $url = add_query_arg(['billing_interval' => $interval, 'tcs_paypal_return' => 1], home_url('/premium-checkout/'));
            });
            if (!$url) {
                throw new RuntimeException('Checkout busy.');
            }
        } catch (Throwable $error) {
            wp_die('PayPal checkout could not start. Check the sandbox settings and try again.', '', ['response' => 503]);
        }
        wp_redirect($url, 303);
        exit;
    }

    private static function sync(string $id, int $expected_uid = 0): bool {
        $sub = self::api('/v1/billing/subscriptions/' . rawurlencode($id));
        [$owner, $ref] = array_pad(explode(':', (string) ($sub['custom_id'] ?? ''), 2), 2, '');
        $uid = absint($owner);
        if (!$uid || ($expected_uid && $expected_uid !== $uid) || !wp_is_uuid($ref, 4)) {
            return false;
        }
        foreach (['monthly', 'annual'] as $interval) {
            $attempt = get_user_meta($uid, '_tcs_paypal_sandbox_' . $interval, true);
            if (($attempt['id'] ?? '') === $id && ($attempt['ref'] ?? '') === $ref
                && ($attempt['plan'] ?? '') === ($sub['plan_id'] ?? null)) {
                $matched = true;
                break;
            }
        }
        if (empty($matched)) {
            return false;
        }
        $info = $sub['billing_info'] ?? [];
        $payment = $info['last_payment'] ?? [];
        $paid = strtotime($payment['time'] ?? '') ?: 0;
        $next = strtotime($info['next_billing_time'] ?? '') ?: 0;
        if (!$paid || (float) ($payment['amount']['value'] ?? 0) <= 0 || $next <= $paid
            || ($sub['status'] ?? '') !== 'ACTIVE') {
            return false;
        }
        // Cap coverage at one paid period even if PayPal advances its retry schedule.
        $date = (new DateTimeImmutable('@' . $paid));
        $first = $date->modify('first day of this month')->modify($interval === 'annual' ? '+1 year' : '+1 month');
        $end = $first->setDate((int) $first->format('Y'), (int) $first->format('n'),
            min((int) $date->format('j'), (int) $first->format('t')));
        $until = min($next, $end->getTimestamp());
        if ($until <= time()) {
            return false;
        }
        $lock = new TCS_Collection_Import_Lock('paypal-checkout:' . $uid);
        $lock->run(static function ($lock) use ($uid, $until) {
            $lock->assert_owned();
            if ($until > (int) get_user_meta($uid, self::UNTIL, true)) {
                self::save($uid, self::UNTIL, (string) $until);
            }
            delete_user_meta($uid, '_tcs_needs_plan_choice');
        });
        return true;
    }

    public static function webhook(WP_REST_Request $request) {
        if (wp_get_environment_type() === 'production' || !self::setting('WEBHOOK_ID')) {
            return new WP_Error('paypal_disabled', 'Sandbox webhook unavailable.', ['status' => 503]);
        }
        $event = $request->get_json_params();
        if (!is_array($event)) {
            return new WP_Error('paypal_body', 'Invalid event.', ['status' => 400]);
        }
        try {
            $verify = ['webhook_event' => $event, 'webhook_id' => self::setting('WEBHOOK_ID')];
            foreach (['auth_algo', 'cert_url', 'transmission_id', 'transmission_sig', 'transmission_time'] as $key) {
                $value = $request->get_header('paypal-' . str_replace('_', '-', $key));
                if (!$value) {
                    return new WP_Error('paypal_headers', 'Missing signature.', ['status' => 400]);
                }
                $verify[$key] = $value;
            }
            $result = self::api('/v1/notifications/verify-webhook-signature', $verify);
            if (($result['verification_status'] ?? '') !== 'SUCCESS') {
                return new WP_Error('paypal_signature', 'Invalid signature.', ['status' => 403]);
            }
            if (($event['event_type'] ?? '') === 'PAYMENT.SALE.COMPLETED') {
                $id = $event['resource']['billing_agreement_id'] ?? '';
                if ($id && !self::sync($id)) {
                    return new WP_Error('paypal_pending', 'Payment confirmation pending.', ['status' => 503]);
                }
            }
            return rest_ensure_response(['received' => true]);
        } catch (Throwable $error) {
            return new WP_Error('paypal_retry', 'Retry payment confirmation.', ['status' => 503]);
        }
    }
}
TCS_PayPal_Sandbox_Checkout::register();
