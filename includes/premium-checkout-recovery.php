<?php

defined('ABSPATH') || exit;

final class TCS_Premium_Checkout_Recovery {

    private const META = '_tcs_stripe_test_checkout';

    public static function register(): void {
        add_action(
            'admin_menu',
            [self::class, 'register_menu']
        );

        add_action(
            'admin_post_tcs_recover_checkout',
            [self::class, 'recover']
        );
    }

    private static function authorize(): void {
        if (
            !current_user_can('manage_options')
            || wp_get_environment_type() !== 'local'
        ) {
            wp_die(
                'Administrator access required.',
                '',
                ['response' => 403]
            );
        }
    }

    public static function register_menu(): void {
        if (wp_get_environment_type() !== 'local') {
            return;
        }

        add_management_page(
            'Checkout Recovery',
            'Checkout Recovery',
            'manage_options',
            'tcs-checkout-recovery',
            [self::class, 'render']
        );
    }

    private static function get_checkout(
        int $user_id
    ): array {
        wp_cache_delete($user_id, 'user_meta');

        $saved = get_user_meta(
            $user_id,
            self::META,
            true
        );

        return is_array($saved) ? $saved : [];
    }

    private static function fingerprint(
        array $saved
    ): string {
        return hash_hmac(
            'sha256',
            serialize($saved),
            wp_salt('nonce')
        );
    }

    private static function eligible(
        array $saved
    ): bool {
        return (
            ($saved['state'] ?? 'submitted') === 'submitted'
            && ($saved['session_id'] ?? null) === ''
            && is_string($saved['attempt'] ?? null)
            && wp_is_uuid($saved['attempt'], 4)
            && is_int($saved['created'] ?? null)
            && $saved['created'] > 0
            && $saved['created'] <= time()
        );
    }

    public static function render(): void {
        self::authorize();

        $user_id = isset($_GET['user_id'])
            && is_string($_GET['user_id'])
            ? absint($_GET['user_id'])
            : 0;

        $user = $user_id
            ? get_userdata($user_id)
            : false;

        $saved = $user
            ? self::get_checkout($user_id)
            : [];

        ?>
        <div class="wrap">

            <h1>Checkout Recovery</h1>

            <p>
                Review unresolved Stripe sandbox checkout
                attempts before authorizing recovery.
            </p>

            <?php if (
                isset($_GET['recovered'])
                && $_GET['recovered'] === '1'
            ) : ?>

                <div class="notice notice-success">
                    <p>
                        The rejected checkout was retired successfully.
                        The member can now start a new checkout.
                    </p>
                </div>

            <?php endif; ?>

            <form method="get">

                <input
                    type="hidden"
                    name="page"
                    value="tcs-checkout-recovery"
                >

                <label for="tcs-checkout-user">
                    WordPress User ID
                </label>

                <input
                    type="number"
                    name="user_id"
                    id="tcs-checkout-user"
                    min="1"
                    value="<?php echo esc_attr($user_id ?: ''); ?>"
                    required
                >

                <?php submit_button(
                    'Find Checkout',
                    'secondary',
                    'submit',
                    false
                ); ?>

            </form>

            <?php if ($user_id && !$user) : ?>

                <p>User not found.</p>

            <?php elseif ($user_id && !$saved) : ?>

                <p>No saved checkout was found.</p>

            <?php elseif ($saved) : ?>

                <?php
                $details = [
                    'User' => $user->user_login,
                    'User ID' => $user_id,
                    'Attempt ID' => $saved['attempt'] ?? '',
                    'State' => $saved['state'] ?? 'Legacy / unresolved',
                    'Billing interval' => $saved['interval'] ?? '',
                    'Price ID' => $saved['price_id'] ?? '',
                    'Session ID' => $saved['session_id'] ?? '',
                    'Created' => !empty($saved['created'])
                        ? wp_date(
                            'F j, Y g:i a',
                            (int) $saved['created']
                        )
                        : 'Unknown',
                    'Last submitted' => !empty($saved['last_submitted_at'])
                        ? wp_date(
                            'F j, Y g:i a',
                            (int) $saved['last_submitted_at']
                        )
                        : 'Unknown',
                ];
                ?>

                <h2>Saved Checkout</h2>

                <table class="widefat striped">
                    <tbody>

                        <?php foreach (
                            $details as $label => $value
                        ) : ?>

                            <tr>
                                <th scope="row">
                                    <?php echo esc_html($label); ?>
                                </th>

                                <td>
                                    <?php echo esc_html(
                                        is_scalar($value)
                                            ? (string) $value
                                            : 'Invalid'
                                    ); ?>
                                </td>
                            </tr>

                        <?php endforeach; ?>

                    </tbody>
                </table>

                <p>
                    <a
                        class="button button-secondary"
                        href="https://dashboard.stripe.com/test/logs"
                        target="_blank"
                        rel="noopener noreferrer"
                    >
                        Review Stripe Request Logs
                    </a>
                </p>

                <?php if (self::eligible($saved)) : ?>

                    <h2>Confirmed Rejection Review</h2>

                    <p>
                        Review the complete Stripe request history
                        for this attempt. Do not proceed if any
                        request outcome remains uncertain.
                    </p>

                    <p>
                        Idempotency key:
                        <code><?php echo esc_html(
                            'tcs-checkout-' . $saved['attempt']
                        ); ?></code>
                    </p>

                    <form
                        method="post"
                        action="<?php echo esc_url(
                            admin_url('admin-post.php')
                        ); ?>"
                    >

                        <input
                            type="hidden"
                            name="action"
                            value="tcs_recover_checkout"
                        >

                        <input
                            type="hidden"
                            name="user_id"
                            value="<?php echo esc_attr($user_id); ?>"
                        >

                        <input
                            type="hidden"
                            name="fingerprint"
                            value="<?php echo esc_attr(
                                self::fingerprint($saved)
                            ); ?>"
                        >

                        <?php wp_nonce_field(
                            'tcs_recover_checkout_' . $user_id
                        ); ?>

                        <p>
                            <label for="tcs-recovery-evidence">
                                Stripe request reference and
                                reconciliation notes
                            </label>
                        </p>

                        <p class="description">
                            Review the original Checkout Session creation request
                            in the correct Stripe sandbox.

                            Confirm that all submissions associated with the
                            displayed idempotency key were definitively rejected.

                            If any submission remains uncertain, contact Stripe
                            Support before authorizing recovery.

                            Include the relevant Stripe request references and
                            reconciliation findings below.
                        </p>

                        <textarea
                            id="tcs-recovery-evidence"
                            name="evidence"
                            rows="5"
                            class="large-text"
                            maxlength="2000"
                            required
                        ></textarea>

                        <p>
                            <label>
                                <input
                                    type="checkbox"
                                    name="confirmed"
                                    value="1"
                                    required
                                >

                                I reviewed the complete request history in the
                                correct Stripe sandbox, verified the idempotency
                                key, and confirmed that every submission of this
                                attempt was definitively rejected without creating
                                a Checkout Session or subscription. No unresolved
                                requests remain.
                            </label>
                        </p>

                        <?php submit_button(
                            'Recover Confirmed Rejected Checkout',
                            'secondary'
                        ); ?>

                    </form>

                <?php else : ?>

                    <div class="notice notice-warning inline">
                        <p>
                            This checkout is not eligible for
                            rejected-attempt recovery.
                        </p>
                    </div>

                <?php endif; ?>

            <?php endif; ?>

        </div>
        <?php
    }

    private static function is_other_expired_session(array $saved, $session): bool {
        $attempt = $saved['attempt'];
        $sent = $saved['params']['metadata']['tcs_checkout_attempt'] ?? '';
        $found = $session->metadata->tcs_checkout_attempt ?? '';
    
        return $sent === $attempt
            && is_string($found)
            && wp_is_uuid($found, 4)
            && strcasecmp($found, $attempt) !== 0
            && $session->status === 'expired'
            && $session->payment_status === 'unpaid'
            && $session->subscription === null;
    }

    private static function reconcile(
        int $user_id,
        array $saved,
        TCS_Collection_Import_Lock $lock
    ): void {
        $stripe = TCS_Subscription_Management::client();
    
        $site_id = TCS_Stripe_Membership::site_id();
    
        $lock->assert_owned();
    
        // Check subscriptions already recorded in WordPress.
        if (
            TCS_Subscription_Management::has_subscription(
                $user_id
            )
        ) {
            throw new RuntimeException(
                'An existing subscription was found. Recovery is blocked.'
            );
        }
    
        /*
         * Check Stripe directly for Checkout Sessions.
         *
         * Include a small allowance for differences
         * between the WordPress and Stripe clocks.
         */
        $sessions = $stripe->checkout->sessions->all([
            'created' => [
                'gte' => max(
                    0,
                    $saved['created'] - 300
                ),
            ],
            'limit' => 100,
        ]);
    
        foreach (
            $sessions->autoPagingIterator()
            as $session
        ) {
            $lock->assert_owned();
    
            if ($session->livemode !== false) {
                throw new RuntimeException(
                    'Unexpected Stripe environment.'
                );
            }
    
            $owner_matches = (
                (string) (
                    $session->metadata->wp_user_id ?? ''
                ) === (string) $user_id
            );
    
            $reference_matches = (
                (string) (
                    $session->client_reference_id ?? ''
                ) === (string) $user_id
            );
    
            $site_matches = (
                (string) (
                    $session->metadata->tcs_site_id ?? ''
                ) === $site_id
            );
    
            if ($site_matches && ($owner_matches || $reference_matches)) {
                if (
                    $owner_matches
                    && $reference_matches
                    && self::is_other_expired_session($saved, $session)
                ) {
                    continue;
                }
            
                throw new RuntimeException(
                    'A corresponding Stripe Checkout Session was found. Recovery requires further review.'
                );
            }
        }
    
        // Check subscription records directly in Stripe.
        $subscriptions = $stripe->subscriptions->all([
            'status' => 'all',
            'limit' => 100,
        ]);
    
        foreach (
            $subscriptions->autoPagingIterator()
            as $subscription
        ) {
            $lock->assert_owned();
    
            if ($subscription->livemode !== false) {
                throw new RuntimeException(
                    'Unexpected Stripe environment.'
                );
            }
    
            $owner_matches = (
                (string) (
                    $subscription->metadata->wp_user_id ?? ''
                ) === (string) $user_id
            );
    
            if (!$owner_matches) {
                continue;
            }
    
            if (
                (string) (
                    $subscription->metadata->tcs_site_id ?? ''
                ) !== $site_id
            ) {
                continue;
            }
    
            if (
                !in_array(
                    $subscription->status,
                    ['canceled', 'incomplete_expired'],
                    true
                )
                || (int) $subscription->created
                    >= $saved['created'] - 300
            ) {
                throw new RuntimeException(
                    'A corresponding Stripe subscription was found. Recovery is blocked.'
                );
            }
        }
    
        $lock->assert_owned();
    }

    private static function finalize_retirement(
        int $user_id,
        int $audit_id,
        array $audit,
        TCS_Collection_Import_Lock $lock
    ): void {
        $lock->assert_owned();
    
        wp_cache_delete($user_id, 'user_meta');
    
        if (
            metadata_exists(
                'user',
                $user_id,
                self::META
            )
        ) {
            throw new RuntimeException(
                'Checkout retirement has not been verified.'
            );
        }
    
        $audit['result'] = 'retired';
        $audit['retired_at'] = time();
    
        if (
            !update_metadata_by_mid(
                'user',
                $audit_id,
                $audit
            )
        ) {
            throw new RuntimeException(
                'The retirement audit could not be finalized.'
            );
        }
    

    }

    private static function retire_reviewed_checkout(
        int $user_id,
        array $saved,
        int $audit_id,
        array $audit,
        TCS_Collection_Import_Lock $lock
    ): void {
        global $wpdb;

        // Both the checkout and the audit are rows in the same usermeta table.
        $engine = $wpdb->get_var($wpdb->prepare(
            'SELECT ENGINE FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
            $wpdb->usermeta
        ));
        if ($engine !== 'InnoDB') {
            throw new RuntimeException('Transactional user metadata is required for retirement.');
        }

        $lock->assert_owned();
        if ($wpdb->query('START TRANSACTION') === false) {
            throw new RuntimeException('Could not start checkout retirement.');
        }

        try {
            $deleted = $wpdb->query($wpdb->prepare(
                "DELETE FROM {$wpdb->usermeta}
                 WHERE user_id = %d AND meta_key = %s AND BINARY meta_value = BINARY %s",
                $user_id,
                self::META,
                maybe_serialize($saved)
            ));
            if ($deleted !== 1) {
                throw new RuntimeException('The exact reviewed checkout could not be retired.');
            }

            self::finalize_retirement($user_id, $audit_id, $audit, $lock);
            if ($wpdb->query('COMMIT') === false) {
                throw new RuntimeException('Could not commit checkout retirement.');
            }
        } catch (\Throwable $error) {
            $wpdb->query('ROLLBACK');
            throw $error;
        } finally {
            wp_cache_delete($user_id, 'user_meta');
        }

        error_log(sprintf(
            'TCS checkout retired. Administrator: %d; User: %d; Attempt: %s; Audit ID: %d',
            get_current_user_id(),
            $user_id,
            $audit['attempt'],
            $audit_id
        ));
    }

    private static function validate_reviewed_requests(
        array $saved,
        string $evidence
    ): void {
        preg_match_all(
            '/\breq_[A-Za-z0-9]+\b/',
            $evidence,
            $matches
        );
    
        $reviewed_requests = array_unique($matches[0]);
    
        foreach ($saved['submission_history'] as $submission) {
            $request_id = $submission['request_id'] ?? '';
    
            if (
                !is_string($request_id)
                || $request_id === ''
                || !in_array(
                    $request_id,
                    $reviewed_requests,
                    true
                )
            ) {
                throw new RuntimeException(
                    'Every recorded Stripe request must be included in the reconciliation evidence.'
                );
            }
        }
    }

    private static function validate_submission_history(
        array $saved
    ): void {
        $history = $saved['submission_history'] ?? [];
    
        if (
            ($saved['evidence_version'] ?? 0) !== 1
            || !is_array($history)
            || empty($history)
        ) {
            throw new RuntimeException(
                'Complete checkout submission evidence is unavailable.'
            );
        }
    
        $latest_revision = $saved['submission_revision'] ?? '';
    
        if (
            !is_string($latest_revision)
            || !wp_is_uuid($latest_revision, 4)
            || !isset($history[$latest_revision])
        ) {
            throw new RuntimeException(
                'The latest checkout submission could not be verified.'
            );
        }
    
        $expected_key = 'tcs-checkout-' . $saved['attempt'];
    
        foreach ($history as $revision => $submission) {
    
            if (
                !is_string($revision)
                || !wp_is_uuid($revision, 4)
                || !is_array($submission)
                || ($submission['attempt'] ?? null)
                    !== $saved['attempt']
                || ($submission['submission_revision'] ?? null)
                    !== $revision
                || ($submission['idempotency_key'] ?? null)
                    !== $expected_key
            ) {
                throw new RuntimeException(
                    'Checkout submission evidence is inconsistent.'
                );
            }
    
            $request_id = $submission['request_id'] ?? '';
    
            if (
                ($submission['outcome'] ?? '')
                    !== 'invalid_request_response'
                || !is_string($request_id)
                || !preg_match('/^req_[A-Za-z0-9]+$/D', $request_id)
                || ($submission['http_status'] ?? null) !== 400
                || !empty($submission['session_id'])
            ) {
                throw new RuntimeException(
                    'An earlier Stripe submission requires further reconciliation.'
                );
            }
    
            $submitted_at = $submission['submitted_at'] ?? 0;
            $recorded_at = $submission['recorded_at'] ?? 0;
    
            if (
                !is_int($submitted_at)
                || !is_int($recorded_at)
                || $submitted_at < $saved['created']
                || $recorded_at < $submitted_at
                || $recorded_at > time()
            ) {
                throw new RuntimeException(
                    'Checkout submission timestamps could not be verified.'
                );
            }
        }
    
        if (
            ($history[$latest_revision]['submitted_at'] ?? 0)
                < ($saved['last_submitted_at'] ?? 0)
        ) {
            throw new RuntimeException(
                'The latest submission history is incomplete.'
            );
        }
    }

    public static function recover(): void {
        self::authorize();
    
        if (
            ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
        ) {
            wp_die(
                'Use the checkout recovery form.',
                '',
                ['response' => 405]
            );
        }
    
        $user_id = isset($_POST['user_id'])
            && is_string($_POST['user_id'])
            ? absint($_POST['user_id'])
            : 0;
    
        if (!$user_id || !get_userdata($user_id)) {
            wp_die(
                'The selected user is invalid.',
                '',
                ['response' => 400]
            );
        }
    
        check_admin_referer(
            'tcs_recover_checkout_' . $user_id
        );
    
        $fingerprint = isset($_POST['fingerprint'])
            && is_string($_POST['fingerprint'])
            ? sanitize_text_field(
                wp_unslash($_POST['fingerprint'])
            )
            : '';
    
        $evidence = isset($_POST['evidence'])
            && is_string($_POST['evidence'])
            ? sanitize_textarea_field(
                wp_unslash($_POST['evidence'])
            )
            : '';
    
        if (
            $fingerprint === ''
            || $evidence === ''
            || strlen($evidence) > 2000
            || !preg_match('/\breq_[A-Za-z0-9]+\b/', $evidence)
            || ($_POST['confirmed'] ?? '') !== '1'
        ) {
            wp_die(
                'Complete the Stripe reconciliation review and include the Stripe request ID before proceeding.',
                '',
                ['response' => 400]
            );
        }
    
        /*
         * Reconciliation and retirement must occur within
         * the same lock used by the checkout workflow.
         */
        $lock = new TCS_Collection_Import_Lock(
            'stripe-membership:' . $user_id
        );
    
        try {
            $lock->run(
                static function (
                    TCS_Collection_Import_Lock $lock
                ) use (
                    $user_id,
                    $fingerprint,
                    $evidence
                ): void {
                    $saved = self::get_checkout($user_id);
    
                    if (
                        !$saved
                        || !self::eligible($saved)
                    ) {
                        throw new RuntimeException(
                            'This checkout is not eligible for recovery.'
                        );
                    }
    
                    if (
                        !hash_equals(
                            self::fingerprint($saved),
                            $fingerprint
                        )
                    ) {
                        throw new RuntimeException(
                            'The checkout changed after your review. Review it again.'
                        );
                    }

                    $params = $saved['params'] ?? [];
                    $owner = $params['metadata'] ?? [];
                    if (($params['mode'] ?? '') !== 'subscription'
                        || ($params['client_reference_id'] ?? '') !== (string) $user_id
                        || ($owner['wp_user_id'] ?? '') !== (string) $user_id
                        || ($owner['tcs_site_id'] ?? '') !== TCS_Stripe_Membership::site_id()
                    ) {
                        throw new RuntimeException('Original checkout ownership could not be verified.');
                    }

                    self::validate_submission_history($saved);

                    self::validate_reviewed_requests(
                        $saved,
                        $evidence
                    );
                    
                    $lock->assert_owned();
    
                    self::reconcile(
                        $user_id,
                        $saved,
                        $lock
                    );
    
                    /*
                     * Record the administrator's review
                     * before any metadata change.
                     */
                    $audit = [
                        'administrator_id' => get_current_user_id(),
                        'user_id' => $user_id,
                        'attempt' => $saved['attempt'],
                        'reviewed_at' => time(),
                        'evidence' => $evidence,
                        'evidence_version' => $saved['evidence_version'] ?? 0,
                        'submission_history' => $saved['submission_history'] ?? [],
                        'idempotency_key' => 'tcs-checkout-' . $saved['attempt'],
                        'checkout_fingerprint' => self::fingerprint($saved),
                        'result' => 'reconciliation_reviewed',
                    ];
    
                    $audit_id = add_user_meta(
                        $user_id,
                        '_tcs_checkout_recovery_audit',
                        $audit,
                        false
                    );
    
                    if (!$audit_id) {
                        throw new RuntimeException(
                            'The recovery audit could not be saved.'
                        );
                    }
    
                    /*
                     * Retire only this exact reviewed record.
                     * Do not modify membership entitlement data.
                     */
                    $lock->assert_owned();
    
                    $current = self::get_checkout($user_id);

                    if (
                        $current !== $saved
                        || !self::eligible($current)
                        || !hash_equals(
                            self::fingerprint($current),
                            $fingerprint
                        )
                    ) {
                        throw new RuntimeException(
                            'The checkout changed after reconciliation.'
                        );
                    }

                    $audit['reconciled_at'] = time();
                    $audit['determination'] = 'all_original_submissions_confirmed_rejected';
                    self::retire_reviewed_checkout(
                        $user_id, $saved, $audit_id, $audit, $lock
                    );
                }
            );
    
        } catch (\Throwable $error) {
            error_log(
                'TCS checkout recovery review failed. Type: '
                . get_class($error)
            );
    
            wp_die(
                'Checkout recovery could not be completed. Review the saved attempt and Stripe records.',
                'Checkout Recovery',
                [
                    'response' => 409,
                    'back_link' => true,
                ]
            );
        }
    
        wp_safe_redirect(
            add_query_arg(
                [
                    'page' => 'tcs-checkout-recovery',
                    'user_id' => $user_id,
                    'recovered' => '1',
                ],
                admin_url('tools.php')
            )
        );
        
        exit;
    }
}

TCS_Premium_Checkout_Recovery::register();