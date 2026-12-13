<?php
defined('ABSPATH') || exit;

function tcs_billing_allows_account_deletion(int $uid): bool {
    foreach (TCS_Subscription_Management::subscriptions($uid) as $subscription) {
        if (!TCS_Subscription_Management::deletion_allowed_for_subscription($subscription)) {
            return false;
        }
    }

    return TCS_PayPal_Sandbox_Checkout::billing_allows_deletion($uid);
}

function tcs_assert_checkout_account_exists(int $uid): void {
    global $wpdb;
    // A request waiting for the checkout lock may still have a cached WP_User.
    $id = $wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->users} WHERE ID = %d", $uid));
    if ($uid <= 0 || (int) $id !== $uid) {
        throw new RuntimeException('Could not verify membership account.');
    }
}

function tcs_can_self_delete(): bool {
    $user = wp_get_current_user();
    return wp_get_environment_type() === 'local' && !is_multisite()
        && $user->exists() && array_values($user->roles) === ['subscriber'];
}

add_shortcode('tcs_delete_account', static function (): string {
    if (!tcs_can_self_delete()) {
        return '';
    }
    $uid = get_current_user_id();
    try {
        if (!tcs_billing_allows_account_deletion($uid)) {
            return '<section class="tcs-membership-section tcs-account-deletion text-white">
                <h2>Delete account</h2>
                <p>Resolve your billing before deleting your account. If you see an
                unfinished PayPal checkout above, select <strong>Discard unfinished
                checkout</strong>. If you have a renewing Premium subscription, select
                <strong>Cancel Premium</strong>. Then return here to delete your account.</p>
            </section>';
        }

        $until = TCS_Subscription_Management::deletion_access_end($uid);
    } catch (Throwable $error) {
        error_log(sprintf(
            'TCS delete-account billing check failed for user %d: %s',
            $uid,
            $error->getMessage()
        ));
    
        return '<section class="tcs-membership-section tcs-account-deletion">
            <h2>Delete account</h2>
            <p role="status">We could not verify your billing status.
            Refresh this page to try again. Your account and collection are saved.</p>
        </section>';
    }
    ob_start();
    ?>
    <section class="tcs-membership-section tcs-account-deletion">
        <h2>Account</h2>
        <details class="tcs-membership-confirm">
            <summary class="btn tcs-membership-cancel">Delete account</summary>
            <h3>Are you sure you want to delete your account now?</h3>
            <?php if ($until > time()) : ?>
                <p>Your Premium access runs through <strong><?php echo esc_html(wp_date(get_option('date_format'), $until)); ?></strong>.</p>
            <?php endif; ?>
            <p>Deleting now ends any remaining Premium access immediately, stops future renewals, and permanently deletes your collection.</p>
            <p>To keep your collection and remaining paid time, keep your account. If renewal is still on, choose Cancel Premium under Cancellation.</p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="tcs_delete_own_account">
                <?php wp_nonce_field('tcs_delete_own_account_' . $uid); ?>
                <label>Current password <input type="password" name="current_password" autocomplete="current-password" required></label>
                <p><a class="btn" href="<?php echo esc_url(home_url('/manage-membership/')); ?>">Keep my account</a>
                <button type="submit" name="confirm_delete" value="yes">Delete my account now</button></p>
            </form>
        </details>
    </section>
    <?php
    return (string) ob_get_clean();
});

add_action('admin_post_tcs_delete_own_account', static function (): void {
    if (!tcs_can_self_delete() || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
        || ($_POST['confirm_delete'] ?? '') !== 'yes') {
        wp_die('Account deletion was not confirmed.', '', ['response' => 403]);
    }
    $user = wp_get_current_user();
    $uid = $user->ID;
    check_admin_referer('tcs_delete_own_account_' . $uid);
    $password = $_POST['current_password'] ?? '';
    if (!is_string($password) || !wp_check_password(wp_unslash($password), $user->user_pass, $uid)) {
        wp_die('Your password did not match.', '', ['response' => 403, 'back_link' => true]);
    }
    try {
        $stripe = new TCS_Collection_Import_Lock('stripe-membership:' . $uid);
        $paypal = new TCS_Collection_Import_Lock('paypal-checkout:' . $uid);
        $stripe->run(static function ($stripe) use ($uid, $paypal) {
            $paypal->run(static function ($paypal) use ($uid, $stripe) {
                tcs_assert_checkout_account_exists($uid);
                wp_cache_delete($uid, 'user_meta');

                if (!tcs_billing_allows_account_deletion($uid)) {
                    throw new RuntimeException('Premium renewal must be canceled before account deletion.');
                }

                TCS_Premium_Checkout_Sessions::stop_billing_for_deletion($uid, $stripe);
                TCS_PayPal_Sandbox_Checkout::stop_billing_for_deletion($uid);
                $stripe->assert_owned();
                $paypal->assert_owned();
                require_once ABSPATH . 'wp-admin/includes/user.php';
                $include_collection = static function ($types) {
                    $types[] = 'collection';
                    return array_unique($types);
                };
                add_filter('post_types_to_delete_with_user', $include_collection);
                try {
                    if (!wp_delete_user($uid)) {
                        throw new RuntimeException('WordPress could not delete the account.');
                    }
                } finally {
                    remove_filter('post_types_to_delete_with_user', $include_collection);
                }
            });
        });
    } catch (Throwable $error) {
        error_log('TCS account deletion for user ' . $uid . ': ' . $error->getMessage());
        wp_die('Account deletion could not be confirmed. Check Manage Membership before retrying. A subscription may already have been canceled.', '', ['response' => 503, 'back_link' => true]);
    }
    wp_clear_auth_cookie();
    wp_safe_redirect(home_url('/'), 303);
    exit;
});
