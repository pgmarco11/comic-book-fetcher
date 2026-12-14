<?php
defined('ABSPATH') || exit;

final class TCS_PayPal_Sandbox_Checkout {
    private const API = 'https://api-m.sandbox.paypal.com';
    private const ACTION = 'tcs_start_paypal_subscription';
    private const UNTIL = '_tcs_paypal_sandbox_until';

    public static function register(): void {
        add_filter('pre_render_block', [self::class, 'filter_checkout_block'], 10, 2); 
        
        add_shortcode('tcs_checkout_recurring_price', [self::class, 'recurring_price']);
        add_shortcode('tcs_paypal_checkout', [self::class, 'render']);

        if (defined('WP_CLI') && WP_CLI && wp_get_environment_type() !== 'production') {
            WP_CLI::add_command('tcs paypal-pending', [self::class, 'cli_pending_sales']);
            WP_CLI::add_command('tcs paypal-resolve', [self::class, 'cli_resolve_sale']);
        }

        add_action('wp_ajax_tcs_paypal_activation_status', [self::class, 'activation_status']);
        add_action('admin_post_tcs_cancel_paypal', [self::class, 'cancel']);
        add_action(
            'admin_post_tcs_discard_paypal_checkout',
            [self::class, 'discard_checkout']
        );
        add_action('admin_post_' . self::ACTION, [self::class, 'start']);
        add_action(
            'admin_post_tcs_confirm_paypal_subscription',
            [self::class, 'confirm_subscription']
        );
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

    public static function confirm_subscription(): void {
        $uid = get_current_user_id();
        $interval = $_POST['interval'] ?? '';
        $id = $_POST['subscription'] ?? '';
        $operation = $_POST['operation'] ?? '';
        $version = $_POST['activation_version'] ?? '';
    
        if (
            ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
            || !self::eligible($uid)
            || !in_array($interval, ['monthly', 'annual'], true)
            || !is_string($id)
            || $id === ''
            || !in_array($operation, ['activate', 'retry', 'check'], true)
            || !is_string($version)
            || $version === ''
        ) {
            wp_die('Refresh checkout and try again.', '', ['response' => 403]);
        }
    
        $action = 'tcs_confirm_paypal_subscription';
        check_admin_referer(implode(':', [$action, $id, $operation, $version]));
    
        $checkout_url = add_query_arg(
            'billing_interval',
            $interval,
            home_url('/premium-checkout/')
        );
    
        $return_url = add_query_arg([
            'tcs_paypal_return' => '1',
            'subscription_id'   => $id,
        ], $checkout_url);
    
        $redirect = '';
    
    try {
        $stripe_lock = new TCS_Collection_Import_Lock('stripe-membership:' . $uid);
        $paypal_lock = new TCS_Collection_Import_Lock('paypal-checkout:' . $uid);
            
        $stripe_lock->run(static function ($stripe_lock) use (
                $paypal_lock, $uid, $interval, $id, $operation, $version,
                $checkout_url, $return_url, &$redirect
        ) {
            $paypal_lock->run(static function ($lock) use (
                    $stripe_lock, $uid, $interval, $id, $operation, $version,
                    $checkout_url, $return_url, &$redirect
            ) {
                tcs_assert_checkout_account_exists($uid);
                wp_cache_delete($uid, 'user_meta');
    
                $key = '_tcs_paypal_sandbox_' . $interval;
                $record = self::attempt($uid, $interval);
                $state = $record['state'] ?? '';
    
                if (
                    ($record['id'] ?? '') !== $id
                    || ($record['mode'] ?? '') !== 'merchant'
                    || !in_array(
                        $state,
                        ['open', 'activating', 'activation_failed', 'activated'],
                        true
                    )
                ) {
                    $redirect = $checkout_url;
                    return;
                }
    
                $sub = self::owned_subscription($uid, $record);
                $status = $sub['status'] ?? '';
    
                $current_version = $record['activation_version'] ?? 'initial';
                $can_send = $version === $current_version && (
                    ($operation === 'activate' && $state === 'open')
                    || ($operation === 'retry' && $state === 'activation_failed')
                );
    
                if ($can_send && $status === 'APPROVED') {
                    if (tcs_user_has_premium($uid)) {
                        $redirect = home_url('/manage-membership/');
                        return;
                    }
    
                    // This branch is reached only for an explicit activation or retry
                    // after PayPal reports APPROVED.
                    $stripe_lock->assert_owned();
                    $lock->assert_owned();

                    if (!TCS_Premium_Checkout_Sessions::close_card_checkout_for_paypal(
                        $uid,
                        $stripe_lock
                    )) {
                        $redirect = home_url('/manage-membership/');
                        return;
                    }

                    // Both locks must still be ours after the remote Stripe calls.
                    $stripe_lock->assert_owned();
                    $lock->assert_owned();
                    $record['state'] = 'activating';
                    
                    $record['activation_version'] = wp_generate_uuid4();
                    unset($record['activation_error'], $record['activation_rejected']);
                    self::save($uid, $key, $record);
    
                    try {
                        self::api(
                            '/v1/billing/subscriptions/' . rawurlencode($id) . '/activate',
                            ['reason' => 'Member confirmed Premium on The Collectible Spot.']
                        );
                    } catch (RuntimeException $error) {
                        // Timeouts, conflicts, rate limits, and server errors
                        // remain uncertain until PayPal confirms the outcome.
                        $record['activation_rejected'] = in_array(
                            $error->getCode(),
                            [400, 401, 403, 404, 422],
                            true
                        );
                        $record['activation_error'] = $error->getMessage();
    
                        $lock->assert_owned();
                        self::save($uid, $key, $record);
                    }
    
                    // A lost POST response can still mean activation succeeded.
                    $sub = self::owned_subscription($uid, $record);
                    $status = $sub['status'] ?? '';
                }
    
                $lock->assert_owned();
    
                if ($status === 'ACTIVE') {
                    $record['state'] = 'activated';
                    unset($record['activation_error'], $record['activation_rejected']);
                    self::save($uid, $key, $record);
                    $redirect = $return_url;
                    return;
                }
    
                if (in_array($status, ['CANCELLED', 'EXPIRED'], true)) {
                    $record['state'] = 'closed';
                    self::save($uid, $key, $record);
                    $redirect = $checkout_url;
                    return;
                }
    
                if (
                    $record['state'] === 'activating'
                    && $status === 'APPROVED'
                    && !empty($record['activation_rejected'])
                ) {
                    $record['state'] = 'activation_failed';
                    self::save($uid, $key, $record);
                }
    
                if ($status === 'SUSPENDED') {
                    $redirect = home_url('/manage-membership/');
                    return;
                }
    
                if ($status === 'APPROVAL_PENDING' && $record['state'] === 'open') {
                    $redirect = $checkout_url;
                    return;
                }
    
                $redirect = $return_url;
            });
        });
    } catch (Throwable $error) {
            $redirect = '';
    }
    
    if ($redirect === '') {
        $message = 'Could not verify the latest PayPal status. '
            . '<a href="' . esc_url($checkout_url) . '">Return to checkout</a> '
            . 'to check again.';
    
        wp_die($message, 'PayPal checkout', ['response' => 503]);
    }    
        wp_safe_redirect($redirect, 303);
        exit;
    }

    private static function request(string $path, array $args): array {
        $args['timeout'] = 15;
        $args['redirection'] = 0;
        $res = wp_remote_request(self::API . $path, $args);
        if (is_wp_error($res)) {
            $error_code = sanitize_key((string) $res->get_error_code());
            error_log('TCS PayPal transport error: ' . $error_code);
            throw new RuntimeException('PayPal transport error: ' . $error_code);
        }
        
        $code = (int) wp_remote_retrieve_response_code($res);
        
        if ($code < 200 || $code >= 300) {
            $body = json_decode(wp_remote_retrieve_body($res), true);
            $body = is_array($body) ? $body : [];
        
            $name = sanitize_key((string) ($body['name'] ?? $body['error'] ?? 'unknown'));
            $issue = sanitize_key((string) ($body['details'][0]['issue'] ?? ''));
            $debug_id = sanitize_text_field((string) (
                $body['debug_id'] ?? wp_remote_retrieve_header($res, 'paypal-debug-id')
            ));
        
            $diagnostic = sprintf(
                'HTTP %d, name=%s, issue=%s, debug_id=%s',
                $code,
                $name,
                $issue,
                $debug_id
            );
        
            error_log('TCS PayPal request failed: ' . $diagnostic);
            throw new RuntimeException($diagnostic, $code);
        }
        if ((int) $code === 204) {
            return [];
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

    private static function pending_checkout_actions(
        string $from,
        string $id,
        bool $can_switch
    ): string {
        $to = $from === 'monthly' ? 'annual' : 'monthly';
        $from_label = ucfirst($from);
        $to_label = ucfirst($to);
        $switch_action = 'tcs_paypal_switch:' . $id . ':' . $to;
    
        ob_start();
        ?>
        <section class="tcs-checkout-paypal" aria-label="Pending PayPal checkout">
            <h3>PayPal</h3>
            <p>
                You can resume your <?php echo esc_html($from); ?> PayPal checkout.
                <?php if ($can_switch) : ?>
                    You can also switch to the <?php echo esc_html($to); ?> plan.
                <?php endif; ?>
            </p>

            <div class="tcs-paypal-actions">

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
                <input type="hidden" name="billing_interval" value="<?php echo esc_attr($from); ?>">
                <input type="hidden" name="_wpnonce"
                       value="<?php echo esc_attr(wp_create_nonce(self::ACTION)); ?>">
                <button type="submit" class="btn btn-outline-primary">
                    Resume <?php echo esc_html($from_label); ?>
                </button>
            </form>
    
            <?php if ($can_switch) : ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
                    <input type="hidden" name="billing_interval" value="<?php echo esc_attr($to); ?>">
                    <input type="hidden" name="switch_from_id" value="<?php echo esc_attr($id); ?>">
                    <input type="hidden" name="_wpnonce"
                        value="<?php echo esc_attr(wp_create_nonce(self::ACTION)); ?>">
                    <input type="hidden" name="switch_nonce"
                        value="<?php echo esc_attr(wp_create_nonce($switch_action)); ?>">
                    <button type="submit" class="btn btn-primary">
                        Switch to <?php echo esc_html($to_label); ?>
                    </button>
                </form>
            <?php endif; ?>

            </div>

        </section>
        <?php
        return (string) ob_get_clean();
    }

    private static function activation_form(string $interval, array $record): string {
        $state = $record['state'] ?? 'open';
        $version = $record['activation_version'] ?? 'initial';
        $id = $record['id'];
    
        if ($state === 'activating') {
            $operation = 'check';
            $message = 'Your activation request was sent. Check whether PayPal has confirmed it.';
            $button = 'Check activation status';
        } elseif ($state === 'activation_failed') {
            $operation = 'retry';
            $message = 'PayPal declined the activation request. Once the issue is resolved, you can retry this subscription.';
            $button = 'Retry activation';
        } else {
            $operation = 'activate';
            $message = 'Confirm your ' . $interval . ' Premium subscription.';
            $button = 'Activate ' . ucfirst($interval) . ' Premium';
        }
    
        $action = 'tcs_confirm_paypal_subscription';
        $nonce_action = implode(':', [$action, $id, $operation, $version]);
    
        ob_start();
        ?>
        <h3>PayPal</h3>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="<?php echo esc_attr($action); ?>">
            <input type="hidden" name="interval" value="<?php echo esc_attr($interval); ?>">
            <input type="hidden" name="subscription" value="<?php echo esc_attr($id); ?>">
            <input type="hidden" name="operation" value="<?php echo esc_attr($operation); ?>">
            <input type="hidden" name="activation_version" value="<?php echo esc_attr($version); ?>">
            <?php wp_nonce_field($nonce_action, '_wpnonce', false); ?>
    
            <p role="status"><?php echo esc_html($message); ?></p>
            <button type="submit" class="btn btn-primary">
                <?php echo esc_html($button); ?>
            </button>
        </form>
        <?php
        return (string) ob_get_clean();
    }

    public static function render(): string {
        $uid = get_current_user_id();
        if (isset($_GET['checkout_return'])) {
            return '';
        }
        
        if (!self::eligible($uid)) {
            return ($_GET['tcs_paypal_return'] ?? '') === '1'
                ? '<p>Please sign in with the account used for checkout.</p>'
                : '';
        }
        $interval = $_GET['billing_interval'] ?? 'monthly';
        if (!is_string($interval) || !self::plan($interval)
            || !self::setting('CLIENT_ID') || !self::setting('CLIENT_SECRET')) {
            return '<p>PayPal sandbox checkout is unavailable.</p>';
        }

        if (isset($_GET['tcs_paypal_return'])) {
            $attempt = self::attempt($uid, $interval);
            $id = $attempt['id'] ?? '';
            $returned = $_GET['subscription_id'] ?? '';
        
            if (
                !is_string($returned)
                || $returned === ''
                || $returned !== $id
                || ($attempt['state'] ?? '') === 'superseded'
            ) {
                return '<p>This PayPal checkout is no longer current. '
                    . '<a href="' . esc_url(home_url('/premium-checkout/')) . '">'
                    . 'Return to checkout</a>.</p>';
            }
        
            if (
                ($attempt['mode'] ?? '') === 'merchant'
                && in_array(
                    $attempt['state'] ?? '',
                    ['open', 'activating', 'activation_failed'],
                    true
                )
            ) {
                return self::activation_form($interval, $attempt);
            }
        
            return TCS_Premium_Activation::render(false, $interval, $id);
        }
        if (tcs_user_has_premium($uid)) {
            return '';
        }
        // Check the selected plan first, then the other plan.
        $other_interval = $interval === 'monthly' ? 'annual' : 'monthly';

        foreach ([$interval, $other_interval] as $saved_interval) {
            $saved = self::attempt($uid, $saved_interval);

            if (empty($saved['id'])) {
                continue;
            }

            try {
                $subscription = self::owned_subscription($uid, $saved);
            } catch (Throwable $error) {
                return '<p role="status">We could not check your existing PayPal checkout. Please refresh to try again.</p>';
            }

            $status = $subscription['status'] ?? '';
            $is_merchant = ($saved['mode'] ?? '') === 'merchant';
            $state = $saved['state'] ?? '';
            $before_activation = in_array($status, ['APPROVAL_PENDING', 'APPROVED'], true);
            
            if ($is_merchant && $state === 'superseded' && $before_activation) {
                continue;
            }
            
            if (
                $is_merchant
                && in_array($state, ['activating', 'activation_failed'], true)
                && !in_array($status, ['CANCELLED', 'EXPIRED'], true)
            ) {
                return self::activation_form($saved_interval, $saved);
            }
            
            if ($is_merchant && $state === 'open') {
                if ($status === 'APPROVED') {
                    return self::activation_form($saved_interval, $saved);
                }
            
                if ($status === 'APPROVAL_PENDING') {
                    return self::pending_checkout_actions($saved_interval, $saved['id'], true);
                }
            }
            
            if (!$is_merchant && $status === 'APPROVAL_PENDING') {
                return self::pending_checkout_actions($saved_interval, $saved['id'], false);
            }
        }
        return '<form class="tcs-checkout-paypal" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="' . self::ACTION . '">'
            . '<input type="hidden" name="billing_interval" value="' . esc_attr($interval) . '">'
            . wp_nonce_field(self::ACTION, '_wpnonce', false, false)
            . '<button class="btn btn-outline-primary w-100" type="submit">Subscribe with PayPal</button></form>';
    }

    public static function filter_checkout_block($pre_render, array $block) {
        if ($pre_render !== null || !is_page('premium-checkout')) {
            return $pre_render;
        }
    
        $classes = wp_parse_list($block['attrs']['className'] ?? '');
        $paypal_return = ($_GET['tcs_paypal_return'] ?? '') === '1';
        $stripe_return = ($_GET['checkout_return'] ?? '') === '1';
    
        if ($paypal_return && (
            in_array('tcs-checkout-stripe-group', $classes, true)
            || in_array('tcs-checkout-payment-heading', $classes, true)
        )) {
            return '';
        }
    
        if ($stripe_return && in_array('tcs-checkout-paypal-group', $classes, true)) {
            return '';
        }
    
        return $pre_render;
    }

    public static function recurring_price(): string {
        $class = 'm-0 tcs-premium-recurring-price';
    
        if (($_GET['tcs_paypal_return'] ?? '') !== '1') {
            // On ordinary checkout, the existing Stripe JS fills in this element.
            // A full Stripe return shows its activation panel instead.
            if (($_GET['checkout_return'] ?? '') === '1') {
                return '';
            }
    
            return '<p class="' . $class . '">Loading price…</p>';
        }
    
        $uid = get_current_user_id();
        $interval = $_GET['billing_interval'] ?? 'monthly';
        $returned_id = $_GET['subscription_id'] ?? '';
        $unavailable = '<p class="' . $class . '">Price unavailable.</p>';
    
        if (!self::eligible($uid)
            || !in_array($interval, ['monthly', 'annual'], true)
            || !is_string($returned_id)
            || $returned_id === ''
        ) {
            return $unavailable;
        }
    
        $record = self::attempt($uid, $interval);
    
        if (($record['id'] ?? '') !== $returned_id
            || ($record['state'] ?? '') === 'superseded'
        ) {
            return $unavailable;
        }
    
        try {
            $sub = self::owned_subscription($uid, $record, true);
        } catch (Throwable $error) {
            return $unavailable;
        }
    
        $expected_unit = $interval === 'annual' ? 'YEAR' : 'MONTH';
        $period = $interval === 'annual' ? 'year' : 'month';
    
        foreach ($sub['plan']['billing_cycles'] ?? [] as $cycle) {
            if (($cycle['tenure_type'] ?? '') !== 'REGULAR'
                || ($cycle['frequency']['interval_unit'] ?? '') !== $expected_unit
                || (int) ($cycle['frequency']['interval_count'] ?? 1) !== 1
            ) {
                continue;
            }
    
            $price = $cycle['pricing_scheme']['fixed_price'] ?? [];
            $amount = $price['value'] ?? '';
            $currency = $price['currency_code'] ?? '';
    
            if (!is_string($amount) || !is_numeric($amount)
                || !is_string($currency) || $currency === ''
            ) {
                return $unavailable;
            }
    
            $label = sprintf('%s %s / %s', $currency, $amount, $period);
    
            return '<p class="' . $class . '"><strong>'
                . esc_html($label)
                . '</strong></p>';
        }
    
        return $unavailable;
    }

    public static function assert_card_checkout_allowed(int $uid): void {
        wp_cache_delete($uid, 'user_meta');
    
        // Preserve paid PayPal time, including after renewal was canceled.
        if ((int) get_user_meta($uid, self::UNTIL, true) > time()) {
            throw new RuntimeException(
                'You already have paid PayPal Premium access. Open Manage Membership.',
                409
            );
        }
    
        foreach (['monthly', 'annual'] as $interval) {
            $key = '_tcs_paypal_sandbox_' . $interval;
    
            if (!metadata_exists('user', $uid, $key)) {
                continue;
            }
    
            $record = self::attempt($uid, $interval);
    
            if (empty($record['id'])) {
                throw new RuntimeException(
                    'An earlier PayPal checkout must be verified before starting card checkout.',
                    409
                );
            }
    
            try {
                $sub = self::owned_subscription($uid, $record);
            } catch (Throwable $error) {
                throw new RuntimeException(
                    'PayPal billing could not be verified. Please refresh checkout and try again.',
                    503,
                    $error
                );
            }
    
            $status = $sub['status'] ?? '';
    
            if (in_array($status, ['CANCELLED', 'EXPIRED'], true)) {
                continue;
            }
    
            // Merchant-controlled approvals need a separate activation POST.
            // That POST will have to close this card session first.
            if (
                ($record['mode'] ?? '') === 'merchant'
                && in_array($record['state'] ?? '', ['open', 'superseded'], true)
                && in_array($status, ['APPROVAL_PENDING', 'APPROVED'], true)
            ) {
                continue;
            }
    
            throw new RuntimeException(
                'Your PayPal subscription or activation must be resolved before paying by card. Open Manage Membership or return to PayPal checkout.',
                409
            );
        }
    }

    public static function billing_allows_deletion(int $uid): bool {
        foreach (['monthly', 'annual'] as $interval) {
            $key = '_tcs_paypal_sandbox_' . $interval;
    
            if (!metadata_exists('user', $uid, $key)) {
                continue;
            }
    
            $record = self::attempt($uid, $interval);
    
            if (empty($record['id'])) {
                throw new RuntimeException('PayPal checkout is unresolved.');
            }
    
            $subscription = self::owned_subscription($uid, $record);

            if (
                ($record['mode'] ?? '') === 'merchant'
                && ($record['state'] ?? '') === 'superseded'
                && in_array(
                    $subscription['status'] ?? '',
                    ['APPROVAL_PENDING', 'APPROVED'],
                    true
                )
            ) {
                continue;
            }
    
            if (!in_array($subscription['status'] ?? '', ['CANCELLED', 'EXPIRED'], true)) {
                return false;
            }
        }
    
        return true;
    }

    public static function activation_status(): void {
        $uid = get_current_user_id();
        if (!self::eligible($uid) || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
            || !check_ajax_referer('tcs_premium_activation', 'security', false)) {
            wp_send_json_error(['message' => 'Sign in and refresh checkout.'], 403);
        }
        $interval = $_POST['interval'] ?? '';
        $id = $_POST['subscription'] ?? '';
        $record = is_string($interval) ? self::attempt($uid, $interval) : [];
        if (!$id || $id !== ($record['id'] ?? '')) {
            wp_send_json_error(['message' => 'This checkout could not be matched to your account.'], 403);
        }
        try {
            $confirmed = self::sync($id, $uid);
            wp_send_json_success(['premium' => $confirmed && tcs_user_has_premium($uid)]);
        } catch (Throwable $error) {
            wp_send_json_error(['message' => 'PayPal confirmation is temporarily unavailable.'], 503);
        }
    }

    private static function billing_history_key(string $id): string {
        return '_tcs_paypal_sandbox_billed_' . hash('sha256', $id);
    }

    private static function interval_for_sale(
        int $uid,
        string $id,
        string $ref,
        string $plan,
        string $sale_id
    ): string {
        if ($plan === '' || $sale_id === '') {
            return '';
        }
    
        // Discarded checkouts have their own marker in this plugin.
        if (metadata_exists('user', $uid, '_tcs_paypal_retired_' . $id)) {
            return '';
        }
    
        foreach (['monthly', 'annual'] as $interval) {
            $attempt = self::attempt($uid, $interval);
    
            if (($attempt['id'] ?? '') !== $id) {
                continue;
            }
    
            if (($attempt['ref'] ?? '') !== $ref
                || ($attempt['plan'] ?? '') !== $plan
                || ($attempt['state'] ?? '') === 'superseded'
            ) {
                return '';
            }
    
            return $interval;
        }
    
        $history_key = self::billing_history_key($id);
    
        if (metadata_exists('user', $uid, $history_key)) {
            $proof = get_user_meta($uid, $history_key, true);
        } else {
            $row = get_option(self::sale_option($sale_id), null);
    
            if (!is_array($row)
                || !in_array($row['state'] ?? '', ['pending', 'ready', 'applied'], true)
                || ($row['verified']['sale_id'] ?? '') !== $sale_id
            ) {
                return '';
            }
    
            $proof = $row['verified'];
        }
    
        if (!is_array($proof)
            || ($proof['uid'] ?? null) !== $uid
            || ($proof['subscription_id'] ?? '') !== $id
            || ($proof['ref'] ?? '') !== $ref
            || ($proof['plan'] ?? '') !== $plan
            || !in_array($proof['interval'] ?? '', ['monthly', 'annual'], true)
        ) {
            return '';
        }
    
        return $proof['interval'];
    }

    private static function attempt(int $uid, string $interval): array {
        if (!in_array($interval, ['monthly', 'annual'], true)) {
            return [];
        }
        $record = get_user_meta($uid, '_tcs_paypal_sandbox_' . $interval, true);
        return is_array($record) ? $record : [];
    }

    private static function owned_subscription(
        int $uid,
        array $record,
        bool $include_plan = false
    ): array {
        $path = '/v1/billing/subscriptions/' . rawurlencode($record['id']);
    
        if ($include_plan) {
            $path .= '?fields=plan';
        }
    
        $sub = self::api($path);

        if (($sub['id'] ?? '') !== $record['id'] || empty($record['ref']) || empty($record['plan'])
            || ($sub['custom_id'] ?? '') !== $uid . ':' . $record['ref']
            || ($sub['plan_id'] ?? '') !== $record['plan']) {
            throw new RuntimeException('PayPal subscription ownership could not be confirmed.');
        }
        return $sub;
    }

    private static function can_discard_checkout(array $record, string $status): bool {
        if (($record['mode'] ?? '') !== 'merchant') {
            return false;
        }
    
        $state = $record['state'] ?? '';
    
        if ($state === 'open') {
            return in_array($status, ['APPROVAL_PENDING', 'APPROVED'], true);
        }
    
        return $state === 'activation_failed'
            && ($record['activation_rejected'] ?? false) === true
            && $status === 'APPROVED';
    }

    public static function unfinished_checkout_url(): string {
        $uid = get_current_user_id();
    
        if (!self::eligible($uid) || tcs_user_has_premium($uid)) {
            return '';
        }
    
        foreach (['monthly', 'annual'] as $interval) {
            $record = self::attempt($uid, $interval);
            $id = $record['id'] ?? '';
            $state = $record['state'] ?? '';
            $merchant = ($record['mode'] ?? '') === 'merchant';
    
            if (!is_string($id) || $id === '' || $state === 'superseded') {
                continue;
            }
    
            if ($merchant && !in_array($state, ['open', 'activating', 'activation_failed'], true)) {
                continue;
            }
    
            try {
                $subscription = self::owned_subscription($uid, $record);
            } catch (Throwable $error) {
                continue;
            }
    
            $status = $subscription['status'] ?? '';
            $args = ['billing_interval' => $interval];
    
            if ($status === 'APPROVAL_PENDING') {
                // Regular checkout already offers Resume Monthly or Resume Annual.
                return add_query_arg($args, home_url('/premium-checkout/'));
            }
    
            $needs_activation = $merchant && $status === 'APPROVED';
            $needs_status_check = $merchant
                && $state === 'activating'
                && $status === 'ACTIVE';
    
            if ($needs_activation || $needs_status_check) {
                // Open the existing confirmation or status-check form for this attempt.
                $args['tcs_paypal_return'] = '1';
                $args['subscription_id'] = $id;
    
                return add_query_arg($args, home_url('/premium-checkout/'));
            }
        }
    
        return '';
    }

    public static function management(int $uid): array {
        $result = ['html' => '', 'blocks_upgrade' => false];
        if (!self::eligible($uid)) {
            return $result;
        }
        foreach (['monthly', 'annual'] as $interval) {
            $record = self::attempt($uid, $interval);
            if (empty($record['id'])) {
                continue;
            }
            try {
                $sub = self::owned_subscription($uid, $record);
            } catch (Throwable $error) {
                $result['html'] .= '<p role="alert">PayPal billing details are temporarily unavailable. Refresh to try again.</p>';
                $result['blocks_upgrade'] = true;
                continue;
            }

            $status = $sub['status'] ?? '';

            if (
                ($record['mode'] ?? '') === 'merchant'
                && ($record['state'] ?? '') === 'superseded'
                && in_array($status, ['APPROVAL_PENDING', 'APPROVED'], true)
            ) {
                continue;
            }

            if (($record['mode'] ?? '') === 'merchant') {
                $state = $record['state'] ?? '';
                $args = ['billing_interval' => $interval];
                $label = '';
            
                if ($state === 'open' && $status === 'APPROVAL_PENDING') {
                    // Normal checkout shows the existing Resume Monthly/Annual action.
                    $label = 'Resume PayPal approval';
                } elseif ($state === 'open' && $status === 'APPROVED') {
                    $label = 'Continue PayPal activation';
                } elseif ($state === 'activating' && in_array($status, ['APPROVED', 'ACTIVE'], true)) {
                    $label = 'Check PayPal activation';
                } elseif ($state === 'activation_failed' && $status === 'APPROVED') {
                    $label = 'Review PayPal activation';
                }
            
                if ($label !== '') {
                    if ($status !== 'APPROVAL_PENDING') {
                        $args['tcs_paypal_return'] = '1';
                        $args['subscription_id'] = $record['id'];
                    }
            
                    $url = add_query_arg($args, home_url('/premium-checkout/'));
            
                    $result['html'] .= sprintf(
                        '<p><a class="btn btn-primary" href="%s">%s</a></p>',
                        esc_url($url),
                        esc_html($label)
                    );
                }
            }

            if (self::can_discard_checkout($record, $status)) {
                $id = $record['id'];
            
                ob_start();
                ?>
                <section class="tcs-membership-section">
                    <h3>Unfinished PayPal checkout</h3>
                    <p>
                        You started a <?php echo esc_html($interval); ?> Premium checkout.
                        Discard it to choose another plan or continue with account deletion.
                        Your collection stays saved when you discard checkout.
                    </p>
            
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <input type="hidden" name="action" value="tcs_discard_paypal_checkout">
                        <input type="hidden" name="interval" value="<?php echo esc_attr($interval); ?>">
                        <input type="hidden" name="subscription" value="<?php echo esc_attr($id); ?>">
                        <?php wp_nonce_field('tcs_discard_paypal_checkout:' . $id); ?>
            
                        <button type="submit" class="btn tcs-membership-cancel">
                            Discard unfinished checkout
                        </button>
                    </form>
                </section>
                <?php
                $result['html'] .= ob_get_clean();
                continue;
            }

            if ($status === 'APPROVAL_PENDING') {
                continue;
            }
            $recurring = in_array($status, ['ACTIVE', 'SUSPENDED'], true);
            $result['blocks_upgrade'] = $result['blocks_upgrade'] || $recurring;
            $renewal = $status === 'ACTIVE' ? strtotime($sub['billing_info']['next_billing_time'] ?? '') : false;
            $until = (int) ($record['paid_until'] ?? 0);
            ob_start();
            ?>
            <section class="tcs-membership-record">
                <div class="tcs-membership-summary">
                    <h2>Premium — <?php echo $interval === 'annual' ? 'Annual' : 'Monthly'; ?></h2>
                    <p class="tcs-membership-status"><?php echo esc_html(ucfirst(strtolower($status))); ?> · PayPal</p>
                    <?php if ($renewal || $until > time()) : ?>
                        <dl class="tcs-membership-date">
                            <dt><?php echo $renewal ? 'Next renewal' : 'PayPal Premium access through'; ?></dt>
                            <dd><?php echo esc_html(wp_date(get_option('date_format'), $renewal ?: $until)); ?></dd>
                        </dl>
                    <?php endif; ?>
                </div>
                <section class="tcs-membership-section">
                    <h3>Billing</h3>
                    <p>Manage your automatic payment in your PayPal sandbox buyer account.</p>
                    <a class="btn tcs-membership-billing" href="https://www.sandbox.paypal.com/myaccount/autopay/">Manage PayPal billing</a>
                </section>
                <?php if ($recurring) : ?>
                    <section class="tcs-membership-section">
                        <h3>Cancellation</h3>
                        <p>Cancel future PayPal payments. Your paid access continues through the current billing period.</p>
                        <details>
                            <summary class="btn tcs-membership-cancel">Cancel Premium</summary>
                            <p>Are you sure you want to stop renewal? Your account and collection stay saved.
                                <?php if ($until > time()) : ?>
                                    You can use Premium through <?php echo esc_html(wp_date(get_option('date_format'), $until)); ?>.
                                <?php endif; ?>
                            </p>
                            <a href="<?php echo esc_url(home_url('/manage-membership/')); ?>">Keep subscription</a>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                <input type="hidden" name="action" value="tcs_cancel_paypal">
                                <input type="hidden" name="interval" value="<?php echo esc_attr($interval); ?>">
                                <input type="hidden" name="subscription" value="<?php echo esc_attr($record['id']); ?>">
                                <?php wp_nonce_field('tcs_cancel_paypal:' . $record['id']); ?>
                                <button type="submit" class="btn tcs-membership-cancel">Confirm PayPal cancellation</button>
                            </form>
                        </details>
                    </section>
                <?php endif; ?>
            </section>
            <?php
            $result['html'] .= ob_get_clean();
        }
        return $result;
    }

    public static function discard_checkout(): void {
        $uid = get_current_user_id();
        $interval = $_POST['interval'] ?? '';
        $id = $_POST['subscription'] ?? '';
    
        if (
            ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
            || !self::eligible($uid)
            || !in_array($interval, ['monthly', 'annual'], true)
            || !is_string($id)
            || $id === ''
        ) {
            wp_die('Invalid checkout request.', '', ['response' => 403]);
        }
    
        check_admin_referer('tcs_discard_paypal_checkout:' . $id);
    
        $discarded = false;
    
        try {
            $lock = new TCS_Collection_Import_Lock('paypal-checkout:' . $uid);
    
            $lock->run(static function ($lock) use ($uid, $interval, $id, &$discarded) {
                tcs_assert_checkout_account_exists($uid);
                wp_cache_delete($uid, 'user_meta');
    
                $record = self::attempt($uid, $interval);
    
                if (($record['id'] ?? '') !== $id || ($record['mode'] ?? '') !== 'merchant') {
                    return;
                }
                
                $subscription = self::owned_subscription($uid, $record);
                $status = $subscription['status'] ?? '';
                
                // A repeated discard can finish saving an already-retired checkout.
                $already_discarded = ($record['state'] ?? '') === 'superseded'
                    && in_array($status, ['APPROVAL_PENDING', 'APPROVED'], true);
                
                if (!$already_discarded && !self::can_discard_checkout($record, $status)) {
                    return;
                }
    
                $lock->assert_owned();
                $record['state'] = 'superseded';
                self::save($uid, '_tcs_paypal_sandbox_' . $interval, $record);
                self::save($uid, '_tcs_paypal_retired_' . $id, $record);
                $discarded = true;
            });
        } catch (Throwable $error) {
            wp_die(
                'Could not confirm the checkout status. Refresh Manage Membership before retrying.',
                '',
                ['response' => 503, 'back_link' => true]
            );
        }
    
        if (!$discarded) {
            wp_die(
                'This checkout has changed. Refresh Manage Membership to see its current status.',
                '',
                ['response' => 409, 'back_link' => true]
            );
        }
    
        wp_safe_redirect(home_url('/manage-membership/'), 303);
        exit;
    }

    private static function has_verified_unpaid_history(array $sub): bool {
        $created = strtotime($sub['create_time'] ?? '') ?: 0;
        $now = time();
    
        if ($created <= 0 || $created >= $now) {
            return false;
        }
    
        $path = '/v1/billing/subscriptions/' . rawurlencode($sub['id']) . '/transactions';
    
        // Use overlapping boundaries so a transaction at midnight or at a
        // window boundary cannot fall between two queries.
        for ($start = $created; $start < $now; $start = $end) {
            $end = min($start + 30 * DAY_IN_SECONDS, $now);
            $query = http_build_query([
                'start_time' => gmdate('Y-m-d\TH:i:s\Z', $start),
                'end_time'   => gmdate('Y-m-d\TH:i:s\Z', $end),
            ], '', '&', PHP_QUERY_RFC3986);
    
            $page = self::api($path . '?' . $query);
            $rows = $page['transactions'] ?? null;
    
            if (
                !is_array($rows)
                || (isset($page['total_items']) && (int) $page['total_items'] !== count($rows))
                || (isset($page['total_pages']) && (int) $page['total_pages'] > 1)
            ) {
                return false;
            }
    
            foreach ($page['links'] ?? [] as $link) {
                if (strtolower($link['rel'] ?? '') === 'next') {
                    return false;
                }
            }
    
            foreach ($rows as $row) {
                if (!in_array($row['status'] ?? '', ['FAILED', 'DECLINED'], true)) {
                    return false;
                }
            }
        }
    
        return true;
    }

    private static function reconcile_before_cancel(
        int $uid,
        string $interval,
        array $record,
        array $sub
    ): void {
        // cancel() obtained $sub through owned_subscription().
        $id = $record['id'];
        $info = $sub['billing_info'] ?? [];
        $payment = $info['last_payment'] ?? null;
    
        if ($payment === null) {
            if (
                self::has_verified_unpaid_history($sub)
                && self::persist_paypal_period(
                    $uid, $interval, $id, $record['ref'], $record['plan'], 0, 0
                )
            ) {
                return;
            }
    
            throw new UnexpectedValueException('Unpaid subscription history could not be verified.');
        }
    
        $paid = strtotime($payment['time'] ?? '') ?: 0;
    
        if ($paid <= 0 || (float) ($payment['amount']['value'] ?? 0) <= 0) {
            throw new UnexpectedValueException('PayPal returned an incomplete payment record.');
        }
    
        $saved_paid = (int) ($record['last_paid_at'] ?? 0);
        $saved_until = (int) ($record['paid_until'] ?? 0);
    
        if ($saved_paid > $paid) {
            throw new UnexpectedValueException('Local and PayPal payment dates disagree.');
        }
    
        if ($saved_paid === $paid && $saved_until > $paid) {
            // WordPress already verified this exact payment. The shared save
            // also repairs an account-wide entitlement that is behind it.
            $until = $saved_until;
        } else {
            // Recover a missed payment using the same coverage rule as sync().
            $next = strtotime($info['next_billing_time'] ?? '') ?: 0;
    
            if ($next <= $paid) {
                throw new UnexpectedValueException('The paid-through date needs billing review.');
            }
    
            $until = self::paid_period_end($interval, $paid, $next);
        }
    
        if (!self::persist_paypal_period(
            $uid, $interval, $id, $record['ref'], $record['plan'], $paid, $until
        )) {
            throw new UnexpectedValueException('The verified payment could not be matched and saved.');
        }
    }

    public static function cancel(): void {
        $uid = get_current_user_id();
        $interval = $_POST['interval'] ?? '';
        $record = is_string($interval) ? self::attempt($uid, $interval) : [];
        $id = $record['id'] ?? '';
        if (!self::eligible($uid) || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
            || !$id || $id !== ($_POST['subscription'] ?? '')) {
            wp_die('This subscription could not be matched to your account.', '', ['response' => 403]);
        }
        check_admin_referer('tcs_cancel_paypal:' . $id);
        try {
            $sub = self::owned_subscription($uid, $record);
            $status = $sub['status'] ?? '';
        
            if (in_array($status, ['ACTIVE', 'SUSPENDED'], true)) {
                self::reconcile_before_cancel($uid, $interval, $record, $sub);
            } elseif (!in_array($status, ['CANCELLED', 'EXPIRED'], true)) {
                wp_die(
                    'This subscription cannot be canceled from its current state. Refresh Manage Membership.',
                    '',
                    ['response' => 409, 'back_link' => true]
                );
            }
        
            if (in_array($status, ['ACTIVE', 'SUSPENDED'], true)) {
                try {
                    self::api(
                        '/v1/billing/subscriptions/' . rawurlencode($id) . '/cancel',
                        ['reason' => 'Member requested cancellation on The Collectible Spot.']
                    );
                } catch (Throwable $error) {
                    // The POST may have reached PayPal even if its response was lost.
                    // The fresh lookup below determines the result.
                }
        
                $confirmed = self::owned_subscription($uid, $record);
                if (!in_array($confirmed['status'] ?? '', ['CANCELLED', 'EXPIRED'], true)) {
                    throw new RuntimeException('PayPal has not confirmed cancellation.');
                }
            }
        } catch (UnexpectedValueException $error) {
            error_log(sprintf(
                'TCS PayPal cancellation review for subscription %s: %s',
                $id,
                $error->getMessage()
            ));
        
            wp_die(
                'We could not verify the payment history for this subscription. '
                . 'Please contact site support from your registered email and ask for a PayPal billing review. '
                . 'Your cancellation has not been submitted.',
                '',
                ['response' => 409, 'back_link' => true]
            );
        } catch (Throwable $error) {
            wp_die(
                'Cancellation could not be confirmed. Check Manage Membership before retrying.',
                '',
                ['response' => 503, 'back_link' => true]
            );
        }
        wp_safe_redirect(home_url('/manage-membership/'), 303);
        exit;
    }
    

    public static function stop_billing_for_deletion(int $uid): void {
        if (!self::billing_allows_deletion($uid)) {
            throw new RuntimeException(
                'Cancel your PayPal subscription before deleting your account.'
            );
        }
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

        $switch_id = '';

        if (isset($_POST['switch_from_id'])) {
            $raw_id = $_POST['switch_from_id'];

            if (!is_string($raw_id) || $raw_id === '') {
                wp_die('Invalid PayPal switch request.', '', ['response' => 400]);
            }

            $switch_id = wp_unslash($raw_id);
            check_admin_referer(
                'tcs_paypal_switch:' . $switch_id . ':' . $interval,
                'switch_nonce'
            );
        }

        $url = '';
        $checkout_notice = '';

        try {
            $lock = new TCS_Collection_Import_Lock('paypal-checkout:' . $uid);

            $lock->run(static function ($lock) use ($uid, $interval, $switch_id, &$url, &$checkout_notice) {
                tcs_assert_checkout_account_exists($uid);

                // Another request may have saved an attempt while this one waited.
                wp_cache_delete($uid, 'user_meta');

                if ($switch_id !== '') {
                    $from_interval = $interval === 'annual' ? 'monthly' : 'annual';
                    $source = self::attempt($uid, $from_interval);
                
                    if (($source['id'] ?? '') !== $switch_id) {
                        $checkout_notice = 'Your PayPal checkout has changed. Refresh checkout before switching plans.';
                        return;
                    }
                }

                if (tcs_user_has_premium($uid)) {
                    $url = home_url('/manage-membership/');
                    return;
                }

                $key = '_tcs_paypal_sandbox_' . $interval;
                $attempt = [];
                $sub = [];

                foreach (['monthly', 'annual'] as $saved_interval) {
                    $saved_key = '_tcs_paypal_sandbox_' . $saved_interval;

                    if (!metadata_exists('user', $uid, $saved_key)) {
                        continue;
                    }

                    $saved = self::attempt($uid, $saved_interval);

                    if (empty($saved['ref']) || empty($saved['plan'])) {
                        $checkout_notice = 'We could not identify your earlier PayPal checkout. Please contact support before starting another subscription.';
                        return;
                    }
                    
                    if (empty($saved['id'])) {
                        if ($saved_interval !== $interval) {
                            $checkout_notice = sprintf(
                                'Your earlier %s PayPal checkout is unresolved. Please select the %s plan to check it before switching plans.',
                                $saved_interval,
                                $saved_interval
                            );
                            return;
                        }
                    
                        $payload = $saved['create_payload'] ?? [];
                        $started_at = (int) ($saved['create_started_at'] ?? 0);
                        $age = time() - $started_at;
                    
                        $can_retry = ($saved['mode'] ?? '') === 'merchant'
                            && ($saved['state'] ?? '') === 'open'
                            && $started_at > 0
                            && $age >= 0
                            && $age < 71 * HOUR_IN_SECONDS
                            && is_array($payload)
                            && ($payload['plan_id'] ?? '') === $saved['plan']
                            && ($payload['custom_id'] ?? '') === $uid . ':' . $saved['ref']
                            && ($payload['application_context']['user_action'] ?? '') === 'CONTINUE'
                            && !empty($payload['application_context']['return_url'])
                            && !empty($payload['application_context']['cancel_url']);
                    
                        if (!$can_retry) {
                            $checkout_notice = 'We could not safely retry your earlier PayPal checkout. Please contact support before starting another subscription.';
                            return;
                        }
                    
                        $attempt = $saved;
                        continue;
                    }

                    // Also verifies the member, checkout reference, and plan ID.   
                    $subscription = self::owned_subscription($uid, $saved);
                    $status = $subscription['status'] ?? '';

                    $is_merchant = ($saved['mode'] ?? '') === 'merchant';
                    $state = $saved['state'] ?? '';
                    $before_activation = in_array(
                        $status,
                        ['APPROVAL_PENDING', 'APPROVED'],
                        true
                    );

                    if ($is_merchant && $state === 'superseded' && $before_activation) {
                        // This ID can never be activated by our return handler.
                        // If the member switches back to this interval, create a fresh attempt.
                        continue;
                    }

                    if (
                        $is_merchant
                        && $state === 'open'
                        && $before_activation
                        && $saved_interval !== $interval
                        && $switch_id !== ''
                        && $switch_id === $saved['id']
                    ) {
                        $lock->assert_owned();

                        $saved['state'] = 'superseded';
                        self::save($uid, $saved_key, $saved);

                        // Preserve the ID even if a future checkout replaces this interval's record.
                        self::save($uid, '_tcs_paypal_retired_' . $saved['id'], $saved);

                        continue;
                    }

                    if (
                        $is_merchant
                        && in_array($state, ['activating', 'activation_failed'], true)
                        && !in_array($status, ['CANCELLED', 'EXPIRED'], true)
                    ) {
                        if ($status === 'SUSPENDED') {
                            $url = home_url('/manage-membership/');
                            return;
                        }
                    
                        $url = add_query_arg([
                            'billing_interval'  => $saved_interval,
                            'tcs_paypal_return' => '1',
                            'subscription_id'   => $saved['id'],
                        ], home_url('/premium-checkout/'));
                    
                        return;
                    }

                    if (in_array($status, ['CANCELLED', 'EXPIRED'], true)) {
                        if ($saved_interval === $interval && $state !== 'superseded') {
                            $history_key = self::billing_history_key($saved['id']);
                            $identity = [
                                'uid'             => $uid,
                                'interval'        => $saved_interval,
                                'subscription_id' => $saved['id'],
                                'ref'             => $saved['ref'],
                                'plan'            => $saved['plan'],
                            ];
                    
                            $lock->assert_owned();
                    
                            if (metadata_exists('user', $uid, $history_key)) {
                                if (get_user_meta($uid, $history_key, true) !== $identity) {
                                    throw new RuntimeException(
                                        'The saved PayPal subscription history conflicts with this checkout.'
                                    );
                                }
                            } else {
                                self::save($uid, $history_key, $identity);
                            }
                        }
                    
                        continue;
                    }

                    if ($saved_interval !== $interval) {
                        if (in_array($status, ['ACTIVE', 'APPROVED', 'SUSPENDED'], true)) {
                            $url = home_url('/manage-membership/');
                            return;
                        }

                        if ($status !== 'APPROVAL_PENDING') {
                            $checkout_notice = 'PayPal could not confirm that your earlier checkout is closed. Please try again later.';
                            return;
                        }

                        // An ordinary checkout submission never cancels another checkout.
                        // Send the member to the page that displays Resume and Switch.
                        if ($switch_id === '') {
                            $url = add_query_arg(
                                'billing_interval',
                                $interval,
                                home_url('/premium-checkout/')
                            );
                            return;
                        }

                        $checkout_notice = sprintf(
                            'Your earlier %s PayPal checkout is still open. You can resume it from checkout.',
                            $saved_interval
                        );
                        return;
                    }

                    if (!in_array($status, ['APPROVAL_PENDING', 'APPROVED', 'ACTIVE'], true)) {
                        $checkout_notice = 'Your existing PayPal subscription needs attention. Check Manage Membership before continuing.';
                        return;
                    }

                    // Let the existing redirect logic resume this subscription.
                    // Finish checking the other interval before issuing any link.
                    $attempt = $saved;
                    $sub = $subscription;
                }

                $lock->assert_owned();

                if (empty($attempt['ref'])) {
                    $ref = wp_generate_uuid4();
                    $plan = self::plan($interval);
                    $page = add_query_arg(
                        'billing_interval',
                        $interval,
                        home_url('/premium-checkout/')
                    );
                
                    $attempt = [
                        'ref'               => $ref,
                        'plan'              => $plan,
                        'mode'              => 'merchant',
                        'state'             => 'open',
                        'create_started_at' => time(),
                        'create_payload'    => [
                            'plan_id'   => $plan,
                            'custom_id' => $uid . ':' . $ref,
                            'application_context' => [
                                'user_action' => 'CONTINUE',
                                'return_url'  => add_query_arg('tcs_paypal_return', '1', $page),
                                'cancel_url'  => add_query_arg('tcs_paypal_back', '1', $page),
                            ],
                        ],
                    ];
                
                    self::save($uid, $key, $attempt);
                }
                if (empty($attempt['id'])) {
                    $payload = $attempt['create_payload'];
                
                    $lock->assert_owned();
                    $sub = self::api('/v1/billing/subscriptions', $payload, [
                        'PayPal-Request-Id' => $attempt['ref'],
                        'Prefer'            => 'return=representation',
                    ]);
                
                    $id = $sub['id'] ?? '';
                    if (!is_string($id) || $id === '') {
                        throw new RuntimeException('Missing PayPal subscription ID.');
                    }
                
                    // Set the ID in memory so owned_subscription() can look it up if needed.
                    $attempt['id'] = $id;
                
                    if (!isset($sub['custom_id'], $sub['plan_id'])) {
                        $sub = self::owned_subscription($uid, $attempt);
                    }
                
                    if (
                        $sub['custom_id'] !== $payload['custom_id']
                        || $sub['plan_id'] !== $payload['plan_id']
                    ) {
                        throw new RuntimeException('PayPal returned a different checkout or plan.');
                    }
                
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
                $url = add_query_arg([
                    'billing_interval'  => $interval,
                    'tcs_paypal_return' => '1',
                    'subscription_id'   => $attempt['id'],
                ], home_url('/premium-checkout/'));

            });
            if ($checkout_notice !== '') {
                wp_die(
                    esc_html($checkout_notice),
                    'PayPal checkout',
                    ['response' => 409, 'back_link' => true]
                );
            }

            if (!$url) {
                throw new RuntimeException('Checkout busy.');
            }
        } catch (Throwable $error) {
            wp_die('PayPal checkout could not start. Check the sandbox settings and try again.', '', ['response' => 503]);
        }
        wp_redirect($url, 303);
        exit;
    }

    private static function paid_period_end(string $interval, int $paid, int $next): int {
        $date = new DateTimeImmutable('@' . $paid);
        $first = $date->modify('first day of this month')
            ->modify($interval === 'annual' ? '+1 year' : '+1 month');
    
        $end = $first->setDate(
            (int) $first->format('Y'),
            (int) $first->format('n'),
            min((int) $date->format('j'), (int) $first->format('t'))
        );
    
        return min($next, $end->getTimestamp());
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
        $until = self::paid_period_end($interval, $paid, $next);

        if ($until <= time()) {
            return false;
        }
        return self::persist_paypal_period(
            $uid, $interval, $id, $ref, $sub['plan_id'], $paid, $until
        );
    }
    
    private static function persist_paypal_period(
        int $uid,
        string $interval,
        string $id,
        string $ref,
        string $plan_id,
        int $paid,
        int $until,
        string $sale_id = ''
    ): bool {
        $persisted = false;
        $lock = new TCS_Collection_Import_Lock('paypal-checkout:' . $uid);
        
        $lock->run(static function ($lock) use (
            $uid, $interval, $id, $ref, $plan_id, $paid, $until, $sale_id, &$persisted
        ) {
            $lock->assert_owned();
            tcs_assert_checkout_account_exists($uid);
            wp_cache_delete($uid, 'user_meta');
        
            $key = '_tcs_paypal_sandbox_' . $interval;
            $current = self::attempt($uid, $interval);

            if ($sale_id !== '' && ($current['id'] ?? '') !== $id) {
                // Only the verified-sale workflow supplies a sale ID.
                // Recheck ownership after acquiring the member lock because checkout
                // may have replaced the interval since the webhook first looked it up.
                $original_interval = self::interval_for_sale(
                    $uid, $id, $ref, $plan_id, $sale_id
                );
            
                if ($original_interval !== $interval || $paid <= 0 || $until <= $paid) {
                    return;
                }
            
                $account_until = (int) get_user_meta($uid, self::UNTIL, true);
            
                if ($until > $account_until) {
                    $lock->assert_owned();
                    self::save($uid, self::UNTIL, (string) $until);
                }
            
                if ($until > time()) {
                    delete_user_meta($uid, '_tcs_needs_plan_choice');
                }
            
                $persisted = true;
                return;
            }
        
            if (
                ($current['id'] ?? '') !== $id
                || ($current['ref'] ?? '') !== $ref
                || ($current['plan'] ?? '') !== $plan_id
                || ($current['state'] ?? '') === 'superseded'
            ) {
                error_log(sprintf(
                    'TCS PayPal billing review: paid subscription %s no longer matches the current %s attempt for user %d.',
                    $id, $interval, $uid
                ));
                return;
            }

            // A verified unpaid history can authorize cancellation only while
            // the current attempt still has no local payment evidence.
            if ($paid === 0 && $until === 0) {
                $persisted = empty($current['last_paid_at']) && empty($current['paid_until']);
                return;
            }
        
            // Keep the verified period for this particular subscription.
            // A late event for an older payment must not overwrite a newer one.
            if ($paid >= (int) ($current['last_paid_at'] ?? 0)) {
                $current['last_paid_at'] = $paid;
                $current['paid_until'] = max((int) ($current['paid_until'] ?? 0), $until);
                self::save($uid, $key, $current);
            }
        
            // This account-wide value is what membership.php reads for access.
            $verified_until = (int) ($current['paid_until'] ?? 0);
            if ($verified_until > (int) get_user_meta($uid, self::UNTIL, true)) {
                self::save($uid, self::UNTIL, (string) $verified_until);
            }
        
            delete_user_meta($uid, '_tcs_needs_plan_choice');
            $persisted = $verified_until >= $until;
        });
        
        return $persisted;
    }

    private static function sale_option(string $sale_id): string {
        return 'tcs_paypal_sandbox_sale_' . hash('sha256', $sale_id);
    }
    
    private static function save_sale_record(string $key, array $row): void {
        update_option($key, $row, false);
    
        // update_option() can return false for an unchanged value.
        // Verify the stored value before acknowledging the webhook.
        if (get_option($key, null) !== $row) {
            throw new RuntimeException('Could not save the PayPal sale record.');
        }
    }
    
    private static function record_verified_sale(
        array $verified,
        int $provider_until
    ): bool {
        return self::process_sale_record(
            $verified['sale_id'],
            $verified,
            $provider_until
        );
    }
    
    private static function process_sale_record(
        string $sale_id,
        ?array $verified,
        int $until,
        string $review_note = ''
    ): bool {
        $key = self::sale_option($sale_id);
        $lock = new TCS_Collection_Import_Lock('paypal-sale:' . hash('sha256', $sale_id));
        $ok = false;
    
        $lock->run(static function ($lock) use (
            $key, $sale_id, $verified, $until, $review_note, &$ok
        ) {
            $lock->assert_owned();
            $row = get_option($key, null);
    
            if ($row === null) {
                if ($verified === null) {
                    throw new RuntimeException('No verified sale exists for this ID.');
                }
    
                $row = [
                    'verified'   => $verified,
                    'state'      => 'pending',
                    'until'      => 0,
                    'review_note'=> '',
                ];
    
                self::save_sale_record($key, $row);
            }
    
            if (!is_array($row)
                || ($row['verified']['sale_id'] ?? '') !== $sale_id
                || !in_array($row['state'] ?? '', ['pending', 'ready', 'applied'], true)
            ) {
                throw new RuntimeException('The saved PayPal sale record is invalid.');
            }
    
            $sale = $row['verified'];

            // WP-CLI resolves an existing sale by passing null for $verified.
            if ($verified === null && $row['state'] === 'pending') {
                $paid_at = filter_var($sale['paid_at'] ?? null, FILTER_VALIDATE_INT);
            
                if ($paid_at === false || $paid_at <= 0) {
                    throw new RuntimeException(
                        'The saved PayPal sale has no valid payment timestamp. It remains pending.'
                    );
                }
            
                if ($until <= $paid_at) {
                    throw new RuntimeException(sprintf(
                        'Coverage must end after the verified payment time (%s). The sale remains pending.',
                        gmdate('Y-m-d\TH:i:s\Z', $paid_at)
                    ));
                }
            }
    
            if ($verified !== null) {
                foreach (['subscription_id', 'uid', 'ref', 'plan', 'interval',
                          'paid_at', 'currency'] as $field) {
                    if ($sale[$field] !== $verified[$field]) {
                        throw new RuntimeException('PayPal sale details have changed.');
                    }
                }
    
                if ($sale['amount'] !== $verified['amount']) {
                    throw new RuntimeException('PayPal sale amount has changed.');
                }
            }
    
            if ($row['state'] !== 'pending'
                && $review_note !== ''
                && (int) $row['until'] !== $until
            ) {
                throw new RuntimeException('This sale already has a different coverage decision.');
            }
    
            if ($row['state'] === 'applied') {
                $ok = true;
                return;
            }
    
            if ($row['state'] === 'pending') {
                if ($until <= 0) {
                    // The verified sale is durable and visible in the review queue.
                    $ok = true;
                    return;
                }
    
                $row['until'] = $until;
                $row['review_note'] = $review_note;
                $row['state'] = 'ready';
                $lock->assert_owned();
                self::save_sale_record($key, $row);
            }
    
            // A retry uses the exact boundary already saved in "ready".
            // persist_paypal_period() rechecks the current subscription under
            // the per-member lock and preserves later verified access.
            if (!self::persist_paypal_period(
                (int) $sale['uid'],
                $sale['interval'],
                $sale['subscription_id'],
                $sale['ref'],
                $sale['plan'],
                (int) $sale['paid_at'],
                (int) $row['until'],
                $sale_id
            )) {
                return;
            }
    
            $lock->assert_owned();
            $row['state'] = 'applied';
            self::save_sale_record($key, $row);
            $ok = true;
        });
    
        return $ok;
    }

    private static function reconcile_completed_sale(array $sale): bool {
        $id = $sale['billing_agreement_id'] ?? '';
        $sale_id = $sale['id'] ?? '';
        $sale_time = strtotime($sale['create_time'] ?? '') ?: 0;
    
        if (!is_string($id) || $id === ''
            || !is_string($sale_id) || $sale_id === ''
            || $sale_time <= 0
        ) {
            return false;
        }
    
        $path = '/v1/billing/subscriptions/' . rawurlencode($id);
        $sub = self::api($path);
    
        [$owner, $ref] = array_pad(
            explode(':', (string) ($sub['custom_id'] ?? ''), 2),
            2,
            ''
        );
    
        if (!ctype_digit($owner) || (int) $owner < 1
            || !wp_is_uuid($ref, 4)
            || ($sub['id'] ?? '') !== $id
        ) {
            return false;
        }
    
        $uid = (int) $owner;
        $plan = (string) ($sub['plan_id'] ?? '');
        
        wp_cache_delete($uid, 'user_meta');
        
        $interval = self::interval_for_sale($uid, $id, $ref, $plan, $sale_id);
        
        if ($interval === '') {
            return false;
        }
    
        // Search around the sale time, even if the webhook arrived days later.
        $query = http_build_query([
            'start_time' => gmdate('Y-m-d\TH:i:s\Z', $sale_time - DAY_IN_SECONDS),
            'end_time'   => gmdate('Y-m-d\TH:i:s\Z', min(time(), $sale_time + DAY_IN_SECONDS)),
        ], '', '&', PHP_QUERY_RFC3986);
    
        $history = self::api($path . '/transactions?' . $query);
        $paid = 0;
    
        foreach ($history['transactions'] ?? [] as $transaction) {
            if (($transaction['id'] ?? '') !== $sale_id) {
                continue;
            }
    
            $gross = $transaction['amount_with_breakdown']['gross_amount'] ?? [];
    
            if (($transaction['status'] ?? '') !== 'COMPLETED'
                || (float) ($gross['value'] ?? 0) <= 0
                || ($gross['currency_code'] ?? '') !== ($sale['amount']['currency'] ?? '')
            ) {
                return false;
            }
    
            $paid = strtotime($transaction['time'] ?? '') ?: 0;
            break;
        }
    
        if ($paid <= 0) {
            return false;
        }
    
        $info = $sub['billing_info'] ?? [];
        $latest_paid = strtotime($info['last_payment']['time'] ?? '') ?: 0;
        $next = strtotime($info['next_billing_time'] ?? '') ?: 0;
        
        $until = 0;
        
        if ($latest_paid === $paid && $next > $paid) {
            $until = self::paid_period_end($interval, $paid, $next);
        }
        
        return self::record_verified_sale([
            'sale_id'         => $sale_id,
            'subscription_id' => $id,
            'uid'             => $uid,
            'ref'             => $ref,
            'plan'            => $plan,
            'interval'        => $interval,
            'paid_at'         => $paid,
            'amount'          => (string) $gross['value'],
            'currency'        => (string) $gross['currency_code'],
        ], $until);
    }

    public static function cli_pending_sales(array $args, array $assoc_args): void {
        global $wpdb;
    
        $prefix = $wpdb->esc_like('tcs_paypal_sandbox_sale_') . '%';
        $keys = $wpdb->get_col($wpdb->prepare(
            "SELECT option_name FROM {$wpdb->options}
             WHERE option_name LIKE %s ORDER BY option_name",
            $prefix
        ));
    
        if ($wpdb->last_error !== '') {
            WP_CLI::error('Could not read the PayPal sale records.');
        }
    
        $items = [];
    
        foreach ($keys as $key) {
            $row = get_option($key);
    
            if (!is_array($row) || ($row['state'] ?? '') === 'applied') {
                continue;
            }
    
            $sale = $row['verified'];
    
            $items[] = [
                'sale'         => $sale['sale_id'],
                'subscription' => $sale['subscription_id'],
                'user'         => $sale['uid'],
                'plan'         => $sale['interval'],
                'amount'       => $sale['currency'] . ' ' . $sale['amount'],
                'paid_utc'     => gmdate('Y-m-d H:i:s', $sale['paid_at']),
                'state'        => $row['state'],
                'until_utc'    => $row['until'] ? gmdate('Y-m-d\TH:i:s\Z', $row['until']) : '',
            ];
        }
    
        if (!$items) {
            WP_CLI::success('No PayPal sales are waiting for review.');
            return;
        }
    
        \WP_CLI\Utils\format_items('table', $items, array_keys($items[0]));
    }
    
    /**
     * Apply a verified billing-period end to a recorded sandbox sale.
     *
     * ## OPTIONS
     *
     * <sale-id>
     * : PayPal transaction ID from the pending list.
     *
     * <until-utc>
     * : Verified coverage end, in YYYY-MM-DDTHH:MM:SSZ format.
     *
     * <note>
     * : Evidence used to identify the covered period.
     */
    public static function cli_resolve_sale(array $args, array $assoc_args): void {
        [$sale_id, $input, $note] = $args;
        $note = trim($note);
    
        $end = DateTimeImmutable::createFromFormat(
            '!Y-m-d\TH:i:s\Z',
            $input,
            new DateTimeZone('UTC')
        );
    
        if (!$end || $end->format('Y-m-d\TH:i:s\Z') !== $input || $note === '') {
            WP_CLI::error('Supply the exact UTC coverage end and a nonempty review note.');
        }
    
        try {
            $ok = self::process_sale_record($sale_id, null, $end->getTimestamp(), $note);
        } catch (Throwable $error) {
            WP_CLI::error($error->getMessage());
            return;
        }
    
        if (!$ok) {
            WP_CLI::error('Coverage could not be saved. The sale remains available for review.');
        }
    
        WP_CLI::success('The verified coverage decision has been applied.');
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
                $sale = $event['resource'] ?? null;
            
                if (!is_array($sale) || !self::reconcile_completed_sale($sale)) {
                    return new WP_Error(
                        'paypal_pending',
                        'Payment reconciliation pending.',
                        ['status' => 503]
                    );
                }
            }
            return rest_ensure_response(['received' => true]);
        } catch (Throwable $error) {
            return new WP_Error('paypal_retry', 'Retry payment confirmation.', ['status' => 503]);
        }
    }
}
TCS_PayPal_Sandbox_Checkout::register();
