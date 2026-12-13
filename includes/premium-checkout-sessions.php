<?php
defined('ABSPATH') || exit;

final class TCS_Premium_Checkout_Sessions {
    private const META = '_tcs_stripe_test_checkout';
    private const STATE_PREPARED = 'prepared';
    private const STATE_SUBMITTED = 'submitted';
    private const STATE_CREATED = 'created';

    public static function start(
        int $user_id,
        string $interval,
        string $price_id
    ): array {
        $lock = new TCS_Collection_Import_Lock(
            'stripe-membership:' . $user_id
        );

        return $lock->run(
            static function (
                TCS_Collection_Import_Lock $lock
            ) use ($user_id, $interval, $price_id): array {

                tcs_assert_checkout_account_exists($user_id);
                TCS_PayPal_Sandbox_Checkout::assert_card_checkout_allowed($user_id);
                $stripe = TCS_Subscription_Management::client();

                for ($pass = 0; $pass < 3; $pass++) {
                    wp_cache_delete($user_id, 'user_meta');

                    $saved = get_user_meta(
                        $user_id,
                        self::META,
                        true
                    );

                    if ($saved === '') {
                        self::assert_no_subscription($user_id);

                        self::validate_price($stripe, $price_id, $interval);

                        $attempt = wp_generate_uuid4();

                        $owner = [
                            'wp_user_id'           => (string) $user_id,
                            'tcs_site_id'          => TCS_Stripe_Membership::site_id(),
                            'tcs_checkout_attempt' => $attempt,
                        ];

                        $saved = [
                            'attempt' => $attempt,
                            'created' => time(),
                            'state' => self::STATE_PREPARED,
                            'evidence_version' => 1,
                            'submission_history' => [],
                            'interval' => $interval,
                            'price_id' => $price_id,
                            'session_id' => '',
                            'params' => [
                                'mode' => 'subscription',
                                'ui_mode' => 'elements',
                                'line_items' => [
                                    [
                                        'price' => $price_id,
                                        'quantity' => 1,
                                    ],
                                ],
                                'client_reference_id' =>
                                    (string) $user_id,
                                'customer_email' =>
                                    wp_get_current_user()->user_email,
                                'metadata' => $owner,
                                'subscription_data' => [
                                    'metadata' => $owner,
                                ],
                                'return_url' => add_query_arg(
                                    'checkout_return',
                                    '1',
                                    home_url('/premium-checkout/')
                                ),
                            ],
                        ];

                        // Persist the prepared checkout attempt.
                        self::save($user_id, $saved, $lock);
                    }

                    if (
                        !is_array($saved)
                        || !isset(
                            $saved['attempt'],
                            $saved['created'],
                            $saved['params'],
                            $saved['session_id']
                        )
                    ) {
                        throw new RuntimeException(
                            'The saved checkout needs administrator review.',
                            503
                        );
                    }

                    $state = $saved['state'] ?? self::STATE_SUBMITTED;

                    if (
                        !in_array(
                            $state,
                            [
                                self::STATE_PREPARED,
                                self::STATE_SUBMITTED,
                                self::STATE_CREATED,
                            ],
                            true
                        )
                    ) {
                        throw new RuntimeException(
                            'The saved checkout state needs administrator review.',
                            503
                        );
                    }

                    if (
                        !is_string($saved['session_id'])
                        || (
                            $state === self::STATE_CREATED
                            && $saved['session_id'] === ''
                        )
                        || (
                            $state === self::STATE_PREPARED
                            && $saved['session_id'] !== ''
                        )
                    ) {
                        throw new RuntimeException(
                            'The saved checkout state is inconsistent and needs administrator review.',
                            503
                        );
                    }

                    $lock->assert_owned();

                    if ($saved['session_id'] !== '') {
                        $session = $stripe->checkout->sessions->retrieve(
                            $saved['session_id'],
                            []
                        );
                    } else {
                        // Prepared attempts have never been submitted.
                        // An old prepared attempt can safely be rebuilt.
                        if (
                            $state === self::STATE_PREPARED
                            && time() - $saved['created']
                                >= 23 * HOUR_IN_SECONDS
                        ) {
                            self::clear($user_id, $lock);
                            continue;
                        }

                        // Submitted attempts may have reached Stripe.
                        // Preserve these outside the retry window.
                        if (
                            $state !== self::STATE_PREPARED
                            && time() - $saved['created']
                                >= 23 * HOUR_IN_SECONDS
                        ) {
                            throw new RuntimeException(
                                'Your earlier checkout needs administrator review. Please contact support before paying again.',
                                409
                            );
                        }

                        if ($state === self::STATE_PREPARED) {
                            self::assert_no_subscription($user_id);
                        
                            if (
                                ($saved['interval'] ?? '') !== $interval
                                || ($saved['price_id'] ?? '') !== $price_id
                                || ($saved['params']['line_items'][0]['price'] ?? '') !== $price_id
                            ) {
                                self::clear($user_id, $lock);
                                continue;
                            }
                        
                            self::validate_price($stripe, $price_id, $interval);
                        
                            $saved['state'] = self::STATE_SUBMITTED;
                        
                            self::save($user_id, $saved, $lock);
                        }
                        
                        $saved['submission_revision'] = wp_generate_uuid4();
                        $saved['last_submitted_at'] = time();
                        
                        $revision = $saved['submission_revision'];
                        
                        if (!isset($saved['submission_history'])) {
                            $saved['submission_history'] = [];
                        }
                        
                        $saved['submission_history'][$revision] = [
                            'attempt' => $saved['attempt'],
                            'idempotency_key' => 'tcs-checkout-' . $saved['attempt'],
                            'submission_revision' => $revision,
                            'submitted_at' => time(),
                            'outcome' => 'unconfirmed',
                        ];
                        
                        self::save($user_id, $saved, $lock);

                        $lock->assert_owned();

                        try {
                            $session = $stripe->checkout->sessions->create(
                                $saved['params'],
                                [
                                    'idempotency_key' =>
                                        'tcs-checkout-' . $saved['attempt'],
                                ]
                            );
                        } catch (\Stripe\Exception\InvalidRequestException $error) {
                            $saved['submission_history'][$revision] = array_merge(
                                $saved['submission_history'][$revision],
                                [
                                    'outcome' => 'invalid_request_response',
                                    'request_id' => $error->getRequestId(),
                                    'stripe_code' => $error->getStripeCode(),
                                    'http_status' => $error->getHttpStatus(),
                                    'recorded_at' => time(),
                                ]
                            );
                            
                            self::save($user_id, $saved, $lock);

                            error_log(sprintf(
                                'TCS Stripe checkout rejected. User: %d; Attempt: %s; Stripe code: %s',
                                $user_id,
                                $saved['attempt'],
                                $error->getStripeCode() ?? 'unknown'
                            ));
                        
                            throw new RuntimeException(
                                'Checkout is temporarily unavailable. Please contact support if the problem continues.',
                                503
                            );
                        } catch (\Stripe\Exception\ApiErrorException $error) {
                            $saved['submission_history'][$revision] = array_merge(
                                $saved['submission_history'][$revision],
                                [
                                    'outcome' => 'uncertain_response',
                                    'request_id' => $error->getRequestId(),
                                    'stripe_code' => $error->getStripeCode(),
                                    'http_status' => $error->getHttpStatus(),
                                    'recorded_at' => time(),
                                ]
                            );
                            
                            self::save($user_id, $saved, $lock);

                            error_log(
                                'TCS Stripe checkout API error. '
                                . 'Attempt: ' . $saved['attempt']
                                . '; Stripe code: ' . $error->getStripeCode()
                            );
                        
                            throw new RuntimeException(
                                'Checkout could not be confirmed. Please try again.',
                                503
                            );
                        }
                    }

                    self::validate($session, $user_id);

                    if ($saved['session_id'] === '') {
                        $saved['session_id'] = $session->id;
                        $saved['state'] = self::STATE_CREATED;

                        $revision = $saved['submission_revision'] ?? '';

                        if (
                            $revision !== ''
                            && isset($saved['submission_history'][$revision])
                        ) {
                            $saved['submission_history'][$revision]['outcome'] =
                                'session_created';

                            $saved['submission_history'][$revision]['session_id'] =
                                $session->id;

                            $saved['submission_history'][$revision]['recorded_at'] =
                                time();
                        }
                    
                        self::save($user_id, $saved, $lock);
                    }

                    if ($session->status === 'complete') {
                        // Payment may have completed before the webhook.
                        $subscription = $stripe->subscriptions->retrieve(
                            (string) $session->subscription,
                            []
                        );

                        self::validate_owner(
                            $subscription,
                            $user_id
                        );

                        if (
                            in_array(
                                $subscription->status,
                                ['canceled', 'incomplete_expired'],
                                true
                            )
                        ) {
                            self::clear($user_id, $lock);
                            continue;
                        }

                        return ['activating' => true];
                    }

                    if ($session->status === 'expired') {
                        self::clear($user_id, $lock);
                        continue;
                    }

                    if ($session->status !== 'open') {
                        throw new RuntimeException(
                            'Checkout status could not be confirmed. Please try again.',
                            503
                        );
                    }

                    self::assert_no_subscription($user_id);

                    if (
                        $saved['interval'] === $interval
                        && $saved['price_id'] === $price_id
                    ) {
                        if (
                            !is_string($session->client_secret)
                            || $session->client_secret === ''
                        ) {
                            throw new RuntimeException(
                                'Checkout could not be loaded. Please try again.',
                                503
                            );
                        }

                        return [
                            'clientSecret' => $session->client_secret,
                        ];
                    }

                    // A different billing period requires closing
                    // the old payable session first.
                    $lock->assert_owned();

                    try {
                        $expired = $stripe->checkout->sessions->expire(
                            $session->id,
                            []
                        );
                    } catch (\Stripe\Exception\ApiErrorException $error) {
                        // Payment or expiration may have succeeded
                        // while the response was being returned.
                        $expired = $stripe->checkout->sessions->retrieve(
                            $session->id,
                            []
                        );
                    }

                    self::validate($expired, $user_id);

                    if ($expired->status === 'expired') {
                        self::clear($user_id, $lock);
                        continue;
                    }

                    if ($expired->status === 'complete') {
                        continue;
                    }

                    throw new RuntimeException(
                        'Your previous checkout could not be closed. Please try again before changing plans.',
                        503
                    );
                }

                throw new RuntimeException(
                    'Checkout changed. Refresh the page and try again.',
                    409
                );
            }
        );
    }

    private static function is_unsubmitted_checkout(array $saved): bool {
        return ($saved['session_id'] ?? null) === ''
            && ($saved['state'] ?? '') === self::STATE_PREPARED
            && ($saved['submission_history'] ?? null) === [];
    }

    /**
     * Called during PayPal activation while stripe-membership:$uid is held.
     * Returns false if Stripe already has a subscription that can still bill.
    */
    public static function close_card_checkout_for_paypal(
        int $uid,
        TCS_Collection_Import_Lock $stripe_lock
    ): bool {
        $stripe_lock->assert_owned();
        wp_cache_delete($uid, 'user_meta');

        if (TCS_Subscription_Management::has_subscription($uid)) {
            return false;
        }

        if (!metadata_exists('user', $uid, self::META)) {
            return true;
        }

        $saved = get_user_meta($uid, self::META, true);

        if (!is_array($saved)) {
            throw new RuntimeException('Could not verify the saved card checkout.');
        }

        $id = $saved['session_id'] ?? null;

        if (self::is_unsubmitted_checkout($saved)) {
            self::clear($uid, $stripe_lock);
            return true;
        }

        if (!is_string($id) || $id === '') {
            throw new RuntimeException(
                'An earlier card checkout is unresolved. Reopen card checkout to recover it before activating PayPal.'
            );
        }

        $stripe = TCS_Subscription_Management::client();
        $session = $stripe->checkout->sessions->retrieve($id, []);
        self::validate($session, $uid);

        if ($session->status === 'open') {
            $stripe_lock->assert_owned();

            try {
                $stripe->checkout->sessions->expire($id, []);
            } catch (\Stripe\Exception\ApiErrorException $error) {
                // The card payment or expiration may have won the race.
                // Retrieve the session again to find out.
            }

            $session = $stripe->checkout->sessions->retrieve($id, []);
            self::validate($session, $uid);
        }

        if ($session->status === 'expired') {
            self::clear($uid, $stripe_lock);
            return true;
        }

        if ($session->status === 'complete') {
            if (!is_string($session->subscription) || $session->subscription === '') {
                throw new RuntimeException(
                    'Card checkout completed, but its subscription could not be verified.'
                );
            }

            $subscription = $stripe->subscriptions->retrieve($session->subscription, []);
            self::validate_owner($subscription, $uid);

            if (in_array($subscription->status, ['canceled', 'incomplete_expired'], true)) {
                self::clear($uid, $stripe_lock);
                return true;
            }

            // Record the Stripe result even if its webhook has not arrived yet.
            $stripe_lock->assert_owned();
            TCS_Stripe_Membership::sync_subscription(
                $uid,
                $subscription->id,
                $stripe,
                $stripe_lock
            );

            return false;
        }

        throw new RuntimeException(
            'Could not confirm that card checkout is closed. PayPal activation was not submitted.'
        );
    }

    public static function stop_billing_for_deletion(
        int $uid,
        TCS_Collection_Import_Lock $stripe_lock
    ): void {
        $stripe_lock->assert_owned();
        $saved = get_user_meta($uid, self::META, true);
        $key = '_tcs_stripe_test_subscriptions';
        if (metadata_exists('user', $uid, $key) && !is_array(get_user_meta($uid, $key, true))) {
            throw new RuntimeException('Invalid Stripe subscription record.');
        }
        $subscriptions = TCS_Subscription_Management::subscriptions($uid);
        $has_checkout = metadata_exists('user', $uid, self::META);
        
        if ($has_checkout && is_array($saved) && self::is_unsubmitted_checkout($saved)) {
            self::clear($uid, $stripe_lock);
            $has_checkout = false;
        }
        
        if (!$has_checkout && !$subscriptions) {
            return;
        }
        $stripe = TCS_Subscription_Management::client();
        if ($has_checkout) {
            if (!is_array($saved) || empty($saved['session_id'])) {
                throw new RuntimeException('Resolve the pending Stripe checkout first.');
            }
            $session = $stripe->checkout->sessions->retrieve($saved['session_id'], []);
            self::validate($session, $uid);
            if ($session->status === 'open') {
                $stripe->checkout->sessions->expire($session->id, []);
                $session = $stripe->checkout->sessions->retrieve($session->id, []);
                self::validate($session, $uid);
            }
            if ($session->status === 'complete' && is_string($session->subscription)) {
                $sub = $stripe->subscriptions->retrieve($session->subscription, []);
                self::validate_owner($sub, $uid);
                $subscriptions[$sub->id] = $sub;
            } elseif ($session->status !== 'expired') {
                throw new RuntimeException('Stripe checkout is unresolved.');
            }
        }

        foreach ($subscriptions as $subscription) {
            if (!TCS_Subscription_Management::deletion_allowed_for_subscription($subscription)) {
                throw new RuntimeException('Cancel Premium before deleting your account.');
            }
        }
        
        foreach ($subscriptions as $sub) {
            if (in_array($sub->status, ['canceled', 'incomplete_expired'], true)) {
                continue;
            }
            $stripe->subscriptions->cancel($sub->id, ['prorate' => false, 'invoice_now' => false]);
            $confirmed = $stripe->subscriptions->retrieve($sub->id, []);
            if ($confirmed->status !== 'canceled') {
                throw new RuntimeException('Stripe cancellation is unconfirmed.');
            }
        }
    }

    public static function reconcile_activation(int $user_id): void {
        $lock = new TCS_Collection_Import_Lock('stripe-membership:' . $user_id);
        $lock->run(static function (TCS_Collection_Import_Lock $lock) use ($user_id): void {
            wp_cache_delete($user_id, 'user_meta');
            $saved = get_user_meta($user_id, self::META, true);

            if (tcs_user_has_premium($user_id)
                || !is_array($saved)
                || !is_string($saved['session_id'] ?? null)
                || $saved['session_id'] === ''
            ) {
                return;
            }

            // The return page polls frequently. Bound remote reads per session.
            $key = 'tcs_activation_' . md5($user_id . ':' . $saved['session_id']);
            if (get_transient($key)) {
                return;
            }
            set_transient($key, 1, 10);

            $stripe = TCS_Subscription_Management::client();
            $session = $stripe->checkout->sessions->retrieve($saved['session_id'], []);
            self::validate($session, $user_id);

            if ($session->status !== 'complete'
                || $session->payment_status !== 'paid'
                || !is_string($session->subscription)
                || $session->subscription === ''
            ) {
                return;
            }

            TCS_Stripe_Membership::sync_subscription(
                $user_id, $session->subscription, $stripe, $lock
            );
        });
    }

    private static function validate_price(
        \Stripe\StripeClient $stripe,
        string $price_id,
        string $interval
    ): void {
        try {
            $price = $stripe->prices->retrieve(
                $price_id,
                []
            );
        } catch (\Stripe\Exception\InvalidRequestException $error) {
            error_log(
                'TCS Stripe price validation failed: '
                . $error->getMessage()
            );
    
            throw new RuntimeException(
                'The selected membership plan is temporarily unavailable. Please try again later.',
                503
            );
        }

        $expected_interval = match ($interval) {
            'monthly' => 'month',
            'annual'  => 'year',
            default   => null,
        };
    
        if (
            $expected_interval === null
            || $price->active !== true
            || $price->livemode !== false
            || $price->type !== 'recurring'
            || !isset($price->recurring->interval)
            || $price->recurring->interval !== $expected_interval
            || (int) $price->recurring->interval_count !== 1
        ) {
            error_log(
                'TCS Stripe membership price configuration is invalid.'
            );
    
            throw new RuntimeException(
                'The selected membership plan is temporarily unavailable. Please try again later.',
                503
            );
        }
    }


    private static function assert_no_subscription(
        int $user_id
    ): void {
        if (
            TCS_Subscription_Management::has_subscription($user_id)
        ) {
            throw new RuntimeException(
                'You already have a subscription. Open Manage Membership to manage billing or cancellation.',
                409
            );
        }
    }

    private static function validate_owner(
        $object,
        int $user_id
    ): void {
        if (
            $object->livemode !== false
            || (string) (
                $object->metadata->wp_user_id ?? ''
            ) !== (string) $user_id
            || (string) (
                $object->metadata->tcs_site_id ?? ''
            ) !== TCS_Stripe_Membership::site_id()
        ) {
            throw new RuntimeException(
                'Checkout ownership could not be verified.',
                503
            );
        }
    }

    private static function validate(
        \Stripe\Checkout\Session $session,
        int $user_id
    ): void {
        self::validate_owner($session, $user_id);

        if (
            $session->mode !== 'subscription'
            || $session->ui_mode !== 'elements'
            || (string) $session->client_reference_id
                !== (string) $user_id
        ) {
            throw new RuntimeException(
                'Checkout details could not be verified.',
                503
            );
        }
    }

    private static function save(
        int $user_id,
        array $saved,
        TCS_Collection_Import_Lock $lock
    ): void {
        $lock->assert_owned();

        update_user_meta($user_id, self::META, $saved);
        wp_cache_delete($user_id, 'user_meta');

        if (
            get_user_meta($user_id, self::META, true)
            !== $saved
        ) {
            throw new RuntimeException(
                'Checkout could not be saved. Please try again.',
                503
            );
        }
    }

    private static function clear(
        int $user_id,
        TCS_Collection_Import_Lock $lock
    ): void {
        $lock->assert_owned();

        delete_user_meta($user_id, self::META);
        wp_cache_delete($user_id, 'user_meta');

        if (
            get_user_meta($user_id, self::META, true) !== ''
        ) {
            throw new RuntimeException(
                'The previous checkout could not be cleared.',
                503
            );
        }
    }
}