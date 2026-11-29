<?php

defined('ABSPATH') || exit;

final class TCS_Premium_Checkout_Recovery {

    public static function register(): void {
        add_action(
            'admin_menu',
            [self::class, 'register_menu']
        );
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

    public static function render(): void {
        if (
            !current_user_can('manage_options')
            || wp_get_environment_type() !== 'local'
        ) {
            wp_die('Administrator access required.');
        }

        ?>
        <div class="wrap">
            <h1>Checkout Recovery</h1>

            <p>
                Review unresolved Stripe sandbox checkout
                attempts before authorizing recovery.
            </p>
        </div>
        <?php
    }
}

TCS_Premium_Checkout_Recovery::register();