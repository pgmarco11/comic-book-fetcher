<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

function tci_with_inventory_lock( $id, callable $callback ) {
    global $wpdb;

    $id = absint( $id );

    if ( ! $id ) {
        return new WP_Error(
            'invalid_inventory_id',
            'Invalid inventory item.'
        );
    }

    $lock_name = 'tci_' . md5(
        DB_NAME . ':' . $wpdb->prefix . ':' . $id
    );

    $acquired = $wpdb->get_var(
        $wpdb->prepare(
            'SELECT GET_LOCK(%s, %d)',
            $lock_name,
            3
        )
    );

    if ( (string) $acquired !== '1' ) {
        return new WP_Error(
            'inventory_locked',
            'This inventory item is currently being updated. Please try again.'
        );
    }

    try {
        wp_cache_delete( $id, 'post_meta' );

        return $callback();
    } finally {
        $wpdb->get_var(
            $wpdb->prepare(
                'SELECT RELEASE_LOCK(%s)',
                $lock_name
            )
        );
    }
}