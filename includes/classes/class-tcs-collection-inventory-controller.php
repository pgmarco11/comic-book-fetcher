<?php
defined('ABSPATH') || exit;

/** Owns collection inventory controller behavior */
class TCS_Collection_Inventory_Controller {
    private $repository;

    public function __construct(TCS_Collection_Inventory_Repository $repository) {
        $this->repository = $repository;
    }

    public function asset_setup(): void
    {
        $is_collection_page =
            is_page('my-collection') ||
            is_page_template('templates/page-my-collection.php');

        $is_issue_details = is_page('issue');

        if (!$is_collection_page && !$is_issue_details) {
            return;
        }

        $script_handle = '';

        /*
         * Full collection dashboard.
         */
        if ($is_collection_page) {
            $script_handle = 'tcs-inventory';

            wp_enqueue_style(
                'tcs-inventory',
                COMICBOOKS_PLUGIN_URL . 'css/collection-inventory.css',
                [],
                filemtime(
                    COMICBOOKS_PLUGIN_DIR . 'css/collection-inventory.css'
                )
            );

            wp_enqueue_script(
                $script_handle,
                COMICBOOKS_PLUGIN_URL . 'js/collection-inventory.js',
                [],
                filemtime(
                    COMICBOOKS_PLUGIN_DIR . 'js/collection-inventory.js'
                ),
                true
            );
        }

        /*
         * Collection editor on the issue-details page.
         */
        if ($is_issue_details) {
            $script_handle = 'tcs-issue-collection';

            wp_enqueue_style(
                'tcs-issue-collection',
                COMICBOOKS_PLUGIN_URL . 'css/issue-collection.css',
                ['comicbook-style'],
                filemtime(
                    COMICBOOKS_PLUGIN_DIR . 'css/issue-collection.css'
                )
            );

            wp_enqueue_script(
                $script_handle,
                COMICBOOKS_PLUGIN_URL . 'js/issue-collection.js',
                [],
                filemtime(
                    COMICBOOKS_PLUGIN_DIR . 'js/issue-collection.js'
                ),
                true
            );
        }

        wp_localize_script(
            $script_handle,
            'tcsInventory',
            [
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'nonce'   => wp_create_nonce('tcs_inventory'),
            ]
        );
    }

    public function authorize(): void {
        if (!is_user_logged_in()) wp_send_json_error('Please sign in again.', 401);
        if (!check_ajax_referer('tcs_inventory', 'nonce', false)) wp_send_json_error('Your session expired. Refresh the page.', 403);
    }

    public function owned_post(int $id, array $statuses = ['publish']): WP_Post {
        $post = get_post($id);
        if (!$post || $post->post_type !== 'collection' || (int) $post->post_author !== get_current_user_id() || !TCS_Collection_Access::permits(get_current_user_id(), $id) || !in_array($post->post_status, $statuses, true)) {
            wp_send_json_error('This collection entry is unavailable.', 403);
        }
        return $post;
    }


    public function list_items() {
        $this->authorize();

        $input = wp_unslash($_POST);
        $user_id = get_current_user_id();
        
        if (
            TCS_Collection_Chart_Links::requires_premium($input)
            && !tcs_user_has_premium($user_id)
        ) {
            wp_send_json_error([
                'message' => __('This chart requires Premium.', 'comic-books-fetcher'),
            ], 403);
        }

        $results = $this->repository->results($input);
        unset($results['records']);

        $publisher_id = absint(
            tcs_inventory_text(
                $input['collection_publisher'] ?? 0
            )
        );

        $overview = $this->repository->overview(
            $user_id,
            $publisher_id
        );

        $series_term_id = absint(
            tcs_inventory_text(
                $input['collection_series'] ?? 0
            )
        );

        $taxonomy_tree = $this->repository->taxonomy_tree(
            $user_id,
            $publisher_id,
            $series_term_id,
            TCS_Collection_Chart_Links::index_ids($input)
        );

        $taxonomy_html = tcs_inventory_view()->taxonomy_html(
            $taxonomy_tree,
            $input
        );

        wp_send_json_success(
            array_merge(
                $results,
                $overview,
                [
                    'taxonomy_html' => $taxonomy_html,
                    'taxonomy_html' => $taxonomy_html,
                    'collection_usage_html' => tcs_inventory_view()->collection_usage_html($user_id),
                ]
            )
        );
    }

    public function save_item() {

        $this->authorize();
    
        $input = wp_unslash($_POST);
        $id = absint(tcs_inventory_text($input['post_id'] ?? 0));
    
        $this->owned_post($id);
    
        $qty = tcs_inventory_text($input['qty'] ?? '');
        $price = tcs_inventory_text($input['price'] ?? '');
        $condition = tcs_inventory_text($input['condition'] ?? '');
        $location = tcs_inventory_text($input['storage_location'] ?? '');
    
        $notes = isset($input['notes']) && is_scalar($input['notes'])
            ? sanitize_textarea_field((string) $input['notes'])
            : '';
    
        if (!ctype_digit($qty) || (int) $qty < 1 || (int) $qty > 9999) {
            wp_send_json_error(
                'Quantity must be a whole number from 1 to 9,999.',
                422
            );
        }
    
        if (
            $price !== ''
            && !preg_match('/^\d{1,7}(\.\d{1,2})?$/D', $price)
        ) {
            wp_send_json_error(
                'Price must be a non-negative amount with up to two decimal places, or blank.',
                422
            );
        }
    
        if (
            strlen($condition) > 120
            || strlen($location) > 120
            || strlen($notes) > 10000
        ) {
            wp_send_json_error('One of the fields is too long.', 422);
        }
    
        $result = tci_with_inventory_lock(
            $id,
            function () use (
                $id,
                $input,
                $qty,
                $price,
                $condition,
                $location,
                $notes
            ) {
    
                clean_post_cache($id);
    
                $post = get_post($id);
                $owner = get_current_user_id();
    
                if (
                    !$post
                    || $post->post_type !== 'collection'
                    || $post->post_status !== 'publish'
                    || (int) $post->post_author !== $owner
                    || !TCS_Collection_Access::permits($owner, $id)
                ) {
                    return new WP_Error(
                        'inventory_unavailable',
                        'This collection entry is unavailable.',
                        403
                    );
                }
    
                $current = $this->repository->record($id);
    
                if (!hash_equals(
                    $current['version'],
                    tcs_inventory_text($input['version'] ?? '')
                )) {
                    return new WP_Error(
                        'stale_inventory',
                        'This entry changed elsewhere. Close the editor, refresh the collection, and try again.',
                        409
                    );
                }
    
                $condition_options = tcs_inventory_condition_options();
    
                if (
                    !array_key_exists($condition, $condition_options)
                    && $condition !== (string) ($current['condition'] ?? '')
                ) {
                    return new WP_Error(
                        'invalid_condition',
                        'Choose a condition or grade from the dropdown.',
                        422
                    );
                }
    
                $fields = [
                    'qty'              => (string) (int) $qty,
                    'price'            => $price,
                    'condition'        => $condition,
                    'notes'            => $notes,
                    'storage_location' => $location,
                ];
    
                foreach ($fields as $key => $value) {
                    update_post_meta($id, $key, wp_slash($value));
                }
    
                foreach ($fields as $key => $value) {
                    if ((string) get_post_meta($id, $key, true) !== $value) {
                        return new WP_Error(
                            'inventory_save_failed',
                            'Some changes could not be saved. Refresh before retrying.',
                            500
                        );
                    }
                }
    
                clean_post_cache($id);
    
                return [
                    'record' => $this->repository->record($id),
                    'value_changed' =>
                        (int) $current['qty'] !== (int) $qty
                        || (string) $current['price'] !== $price,
                ];
            }
        );
    
        if (is_wp_error($result)) {
    
            $status = $result->get_error_code() === 'inventory_locked'
                ? 409
                : (int) ($result->get_error_data() ?: 500);
    
            wp_send_json_error(
                $result->get_error_message(),
                $status
            );
        }
    
        if ($result['value_changed']) {
            do_action(
                'tcs_collection_value_changed',
                get_current_user_id(),
                'inventory_update'
            );
        }
    
        wp_send_json_success([
            'record' => $result['record'],
        ]);
    }

    public function bulk_action() {

            $this->authorize();

            $input = wp_unslash($_POST);

            $ids = array_values(
                array_unique(
                    array_filter(
                        array_map(
                            'absint',
                            (array) (
                                $input['post_ids']
                                ?? []
                            )
                        )
                    )
                )
            );

            $operation = tcs_inventory_text(
                $input['operation'] ?? ''
            );

            $is_bulk_change = $operation === 'location' || count($ids) > 1;

            if ($is_bulk_change && !tcs_user_has_premium(get_current_user_id())) {
                wp_send_json_error([
                    'message' => __('Bulk collection editing requires Premium.', 'comic-books-fetcher'),
                ], 403);
            }

            if (
                !$ids ||
                count($ids) > 24 ||
                !in_array(
                    $operation,
                    [
                        'location',
                        'delete',
                    ],
                    true
                )
            ) {
                wp_send_json_error(
                    'Select up to 24 entries and a valid action.',
                    422
                );
            }

            /*
             * Everything manipulated by this screen must be
             * a published collection item owned by the user.
             */
            foreach ($ids as $id) {
                $this->owned_post(
                    $id,
                    ['publish']
                );
            }

            $location = tcs_inventory_text(
                $input['storage_location'] ?? ''
            );

            if (
                $operation === 'location' &&
                (
                    $location === '' ||
                    strlen($location) > 120
                )
            ) {
                wp_send_json_error(
                    'Enter a storage location of up to 120 characters.',
                    422
                );
            }

            $completed = [];

            $failure = null;
            $user_id = get_current_user_id();
            
            foreach ($ids as $id) {
            
                $result = tci_with_inventory_lock(
                    $id,
                    function () use ($id, $operation, $location, $user_id) {
            
                        clean_post_cache($id);
                        TCS_Collection_Access::reset();
            
                        $post = get_post($id);
            
                        if (
                            !$post ||
                            $post->post_type !== 'collection' ||
                            $post->post_status !== 'publish' ||
                            (int) $post->post_author !== $user_id ||
                            !TCS_Collection_Access::permits($user_id, $id)
                        ) {
                            return new WP_Error(
                                'inventory_unavailable',
                                'This collection entry is unavailable.'
                            );
                        }
            
                        if ($operation === 'location') {
            
                            update_post_meta(
                                $id,
                                'storage_location',
                                wp_slash($location)
                            );
            
                            $ok = get_post_meta(
                                $id,
                                'storage_location',
                                true
                            ) === $location;
            
                            if ($ok) {
                                clean_post_cache($id);
                            }
            
                            return $ok;
                        }
            
                        $terms_to_check = [
                            'publisher'   => [],
                            'comic_genre' => [],
                        ];
            
                        foreach (array_keys($terms_to_check) as $taxonomy) {
            
                            $term_ids = wp_get_object_terms(
                                $id,
                                $taxonomy,
                                ['fields' => 'ids']
                            );
            
                            if (is_wp_error($term_ids)) {
                                return $term_ids;
                            }
            
                            $terms_to_check[$taxonomy] = array_map(
                                'absint',
                                $term_ids
                            );
                        }
            
                        $deleted = wp_delete_post($id, true);
            
                        if (!$deleted instanceof WP_Post) {
                            return false;
                        }
            
                        $this->repository->cleanup_orphaned_terms(
                            $terms_to_check
                        );
            
                        return true;
                    }
                );
            
                if (is_wp_error($result)) {
                    $failure = $result;
                    break;
                }
            
                if ($result !== true) {
                    break;
                }
            
                $completed[] = $id;
            }

            if ($operation === 'delete' && $completed) {
                do_action(
                    'tcs_collection_value_changed',
                    get_current_user_id(),
                    'item_removed'
                );
            }

            if (count($completed) !== count($ids)) {

                wp_send_json_error(
                    [
                        'message' => $failure
                            ? $failure->get_error_message()
                            : 'The operation stopped before all entries were updated. Refresh to see the result.',

                        'completed' => $completed,
                        'operation' => $operation,
                    ],
                    $failure && $failure->get_error_code() === 'inventory_locked'
                        ? 409
                        : 500
                );
            }

            wp_send_json_success(
                [
                    'completed' => $completed,
                    'operation' => $operation,
                ]
            );
        }
}
