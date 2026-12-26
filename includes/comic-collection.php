<?php
require_once __DIR__ . '/collection-catalog-data.php';
require_once __DIR__ . '/classes/class-tcs-collection-import-lock.php';

/**
 * Compute comic era from year
 */
function get_comic_era(int $year): string {
    if ($year < 1938) return 'Platinum';
    if ($year <= 1956) return 'Golden';
    if ($year <= 1970) return 'Silver';
    if ($year <= 1985) return 'Bronze';
    if ($year <= 2011) return 'Modern';
    return 'Post-Modern';
}

/**
 * Register the collection data post type.
 *
 * Collection posts are managed in wp-admin but use the existing
 * comic issue page for frontend viewing.
 */
function register_collection_post_type() {

    $labels = [
        'name'                  => 'Collections',
        'singular_name'         => 'Collection',
        'menu_name'             => 'Collections',
        'name_admin_bar'        => 'Collection',
        'add_new'               => 'Add New Comic',
        'add_new_item'          => 'Add New Comic to Collection',
        'all_items'             => 'My Collection',
        'search_items'          => 'Search My Collection',
        'not_found'             => 'No comics found in your collection.',
        'not_found_in_trash'    => 'No comics found in Trash.'
    ];

    $args = [
        'labels'              => $labels,
        
        'public'              => false,
        'publicly_queryable'  => false,
        'exclude_from_search' => true,
        'has_archive'         => false,
        'rewrite'             => false,
        'query_var'           => false,
    
        'show_ui'           => true,
        'show_in_menu'      => 'comicbooks-settings',
        'show_in_admin_bar' => true,
        'show_in_rest'      => false,
    
        'capability_type' => 'post',
        'map_meta_cap'    => true,
        'hierarchical'    => false,
    
        'supports' => [
            'title',
            'author',
            'custom-fields',
        ],
    ];

    register_post_type('collection', $args);
}
add_action('init', 'register_collection_post_type', 0);


/**
* Register Custom Taxonomies
*/
function register_comic_taxonomies() {

        // ======================
        // Publisher Taxonomy
        // ======================
        $publisher_labels = [
            'name'          => 'Publishers',
            'singular_name' => 'Publisher',
            'menu_name'     => 'Publishers',
            'search_items'  => 'Search Publishers',
            'popular_items' => 'Popular Publishers',
            'all_items'     => 'All Publishers',
            'edit_item'     => 'Edit Publisher',
            'update_item'   => 'Update Publisher',
            'add_new_item'  => 'Add New Publisher',
            'new_item_name' => 'New Publisher Name',
            'not_found'     => 'No publishers found.',
            'no_terms'      => 'No publishers',
        ];

        if (!taxonomy_exists('publisher')) {

            register_taxonomy('publisher', 'collection', [
                'labels'            => $publisher_labels,
                'hierarchical'      => false,
                'public'            => false,
                'show_ui'           => true,
                'show_admin_column' => true,
                'show_in_nav_menus' => false,
                'show_tagcloud'     => false,
                'show_in_rest'      => false,
                'query_var'         => true,
                'rewrite'           => ['slug' => 'publisher'],
            ]);            
        }

        register_taxonomy_for_object_type('publisher', 'collection');

        // ======================
        // Genre Taxonomy
        // ======================
        $genre_labels = [
            'name'              => 'Genres',
            'singular_name'     => 'Genre',
            'menu_name'         => 'Genres',
            'search_items'      => 'Search Genres',
            'popular_items'     => 'Popular Genres',
            'all_items'         => 'All Genres',
            'edit_item'         => 'Edit Genre',
            'update_item'       => 'Update Genre',
            'add_new_item'      => 'Add New Genre',
            'new_item_name'     => 'New Genre Name',
            'parent_item'       => 'Parent Genre',
            'parent_item_colon' => 'Parent Genre:',
            'not_found'         => 'No genres found.',
        ];

        if (!taxonomy_exists('comic_genre')) {

            register_taxonomy('comic_genre', 'collection', [
                'labels'            => $genre_labels,
                'hierarchical'      => true,
                'public'            => false,
                'show_ui'           => true,
                'show_admin_column' => true,
                'show_in_nav_menus' => false,
                'show_tagcloud'     => false,
                'show_in_rest'      => false,
                'query_var'         => true,
                'rewrite'           => ['slug' => 'genre'],
            ]);
            
        }

        register_taxonomy_for_object_type('comic_genre', 'collection');


        // ======================
        // Comic Series Taxonomy
        // ======================
        $series_labels = [
            'name'          => 'Comic Series',
            'singular_name' => 'Comic Series',
            'menu_name'     => 'Comic Series',
            'search_items'  => 'Search Comic Series',
            'all_items'     => 'All Comic Series',
            'edit_item'     => 'Edit Comic Series',
            'update_item'   => 'Update Comic Series',
            'add_new_item'  => 'Add New Comic Series',
            'new_item_name' => 'New Comic Series Name',
            'not_found'     => 'No comic series found.',
        ];

        if (!taxonomy_exists('comic_series')) {
            register_taxonomy('comic_series', ['collection'], [
                'labels'            => $series_labels,
                'hierarchical'      => false,
                'public'            => false,
                'show_ui'           => true,
                'show_admin_column' => true,
                'show_in_nav_menus' => false,
                'show_tagcloud'     => false,
                'show_in_rest'      => false,
                'query_var'         => true,
                'rewrite'           => [
                    'slug'       => 'comic-series',
                    'with_front' => false,
                ],
            ]);
        }
        register_taxonomy_for_object_type(
            'comic_series',
            'collection'
        );
}
add_action('init', 'register_comic_taxonomies');

/**
 * Return the issue-details URL for a collection post.
 */
function collectiblespot_get_collection_item_url( $post_id ) {
    $post_id = absint( $post_id );

    if ( ! $post_id || get_post_type( $post_id ) !== 'collection' ) {
        return '';
    }

    $issue_id = absint(
        get_post_meta( $post_id, 'issue_id', true )
    );

    $title_id = absint(
        get_post_meta( $post_id, 'title_id', true )
    );

    if ( ! $issue_id || ! $title_id ) {
        return '';
    }

    return add_query_arg(
        [
            'issue_id' => $issue_id,
            'title_id' => $title_id,
            'view'     => 'collection',
        ],
        home_url( '/comic-database/issue/' )
    );
}

/**
 * Return the My Collection dashboard URL.
 */
function tcs_inventory_url(): string {
    $page = get_page_by_path(
        'my-collection',
        OBJECT,
        'page'
    );

    if (
        $page instanceof WP_Post &&
        $page->post_status === 'publish'
    ) {
        return get_permalink( $page );
    }

    return home_url( '/my-collection/' );
}

/**
 * Replace the collection post's generated permalink.
 *
 * This does not redirect anything. It causes WordPress to generate
 * the comic issue URL as the collection item's View link.
 */
function collectiblespot_collection_post_link(
    $permalink,
    $post,
    $leavename,
    $sample
) {
    if (
        ! $post instanceof WP_Post ||
        $post->post_type !== 'collection'
    ) {
        return $permalink;
    }

    $collection_url = collectiblespot_get_collection_item_url(
        $post->ID
    );

    return $collection_url ?: $permalink;
}
add_filter(
    'post_type_link',
    'collectiblespot_collection_post_link',
    10,
    4
);

/**
 * Add a View action to collection items in wp-admin.
 */
function collectiblespot_collection_row_actions(
    $actions,
    $post
) {
    if (
        ! $post instanceof WP_Post ||
        $post->post_type !== 'collection'
    ) {
        return $actions;
    }

    unset( $actions['view'] );

    $collection_url =
        collectiblespot_get_collection_item_url( $post->ID );

    if ( $collection_url ) {
        $actions['view'] = sprintf(
            '<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
            esc_url( $collection_url ),
            esc_html__( 'View', 'collectiblespot' )
        );
    }

    return $actions;
}
add_filter(
    'post_row_actions',
    'collectiblespot_collection_row_actions',
    10,
    2
);

add_action('admin_bar_menu', function (WP_Admin_Bar $admin_bar): void {
    if (!is_admin() || !current_user_can('manage_options')) {
        return;
    }

    $screen = get_current_screen();

    if (!$screen || $screen->base !== 'post' || $screen->post_type !== 'collection') {
        return;
    }

    $post = get_post();

    if (!$post || !current_user_can('edit_post', $post->ID)) {
        return;
    }

    $url = collectiblespot_get_collection_item_url($post->ID);

    if ($url === '') {
        return;
    }

    $admin_bar->add_node([
        'id'    => 'tcs-view-collection-comic',
        'title' => esc_html__('View Comic', 'collectiblespot'),
        'href'  => $url,
    ]);
}, 90);

function normalize_comic_title(string $title): string {

    // Remove issue numbers like #1, #001, etc.
    $title = preg_replace('/^\s*#?\d+\s*[-–—]\s*/u', '', $title);  

    // Remove volume indicators (Vol. 1, Volume 2, v3)
    $title = preg_replace('/\b(vol(ume)?|v)\.?\s*\d+\b/i', '', $title);

    // Remove years in parentheses (1999), (2021-)
    $title = preg_replace('/\(\s*\d{4}.*?\)/', '', $title);

    // Remove extra separators
    $title = preg_replace('/[-–:]\s*$/', '', $title);

    // Normalize whitespace
    $title = trim(preg_replace('/\s+/', ' ', $title));     

    return $title;
}

function tcs_ensure_collection_term(
    string $term_name,
    string $taxonomy
): int {
    $term_name = trim(sanitize_text_field($term_name));

    if (
        $term_name === '' ||
        !taxonomy_exists($taxonomy)
    ) {
        return 0;
    }

    $existing = term_exists($term_name, $taxonomy);

    if ($existing) {
        return (int) (
            is_array($existing)
                ? $existing['term_id']
                : $existing
        );
    }

    $created = wp_insert_term(
        $term_name,
        $taxonomy
    );

    if (is_wp_error($created)) {
        return 0;
    }

    return (int) $created['term_id'];
}

/**
 * Fetch basic Comic Vine issue data directly, without calling Metron /issue/?cv_id.
 * This avoids extra Metron API calls when adding one issue to collection.
 */
function tcs_cv_issue_complete($record): bool {
    return is_array($record)
        && is_scalar($record['id'] ?? null)
        && ctype_digit((string) $record['id'])
        && (int) $record['id'] > 0
        && is_scalar($record['issue_number'] ?? null)
        && trim((string) $record['issue_number']) !== ''
        && array_key_exists('volume', $record)
        && (
            $record['volume'] === null
            || is_array($record['volume'])
        )
        && array_key_exists('concept_credits', $record)
        && (
            $record['concept_credits'] === null
            || is_array($record['concept_credits'])
        );
}

function tcs_get_comicvine_issue_basic(int $cv_id) {
    if ($cv_id <= 0) {
        return [];
    }

    $cache_key = "tcs:cv_issue_basic:v2:{$cv_id}";
    $cached = get_transient($cache_key);

    if (
        tcs_cv_issue_complete($cached)
        && (int) $cached['id'] === $cv_id
    ) {
        return $cached;
    }

    if ($cached !== false) {
        delete_transient($cache_key);
    }

    $cv_key = get_option('comic_vine_api_key', '');

    if ($cv_key === '') {
        return new WP_Error(
            'tcs_cv_credentials',
            'The Comic Vine API key is missing.',
            ['retryable' => false]
        );
    }

    $fields = [
        'id',
        'name',
        'issue_number',
        'volume',
        'cover_date',
        'description',
        'deck',
        'image',
        'person_credits',
        'concept_credits',
        'character_credits',
    ];

    sort($fields, SORT_STRING);

    $query = [
        'api_key' => $cv_key,
        'format' => 'json',
        'field_list' => implode(',', $fields),
    ];

    ksort($query);

    $path = "/api/issue/4000-{$cv_id}/";

    $query_string = http_build_query(
        $query,
        '',
        '&',
        PHP_QUERY_RFC3986
    );

    $url = 'https://comicvine.gamespot.com'
        . $path . '?' . $query_string;

    $client = new MetronClient();

    $response = $client->http_get(
        $url,
        [
            'timeout' => 8,
            'headers' => [
                'User-Agent' => 'ComicBookFetcher/1.1 (+'
                    . get_site_url() . ')',
            ],
        ],
        false
    );

    if (is_wp_error($response)) {
        $data = $response->get_error_data();

        $retry_after = is_array($data)
            ? max(1, (int) ($data['retry_after'] ?? 3))
            : 3;

        return MetronClient::retryable_error(
            'Comic Vine issue details are temporarily unavailable. Please retry.',
            $retry_after
        );
    }

    $body = json_decode(
        wp_remote_retrieve_body($response),
        true
    );

    $result = is_array($body)
        ? ($body['results'] ?? null)
        : null;

    if (
        (int) wp_remote_retrieve_response_code($response) !== 200
        || (string) ($body['status_code'] ?? '') !== '1'
        || !tcs_cv_issue_complete($result)
    ) {
        // Remove only this unusable shared HTTP response.
        $http_cache_key = 'tcs_cv_http_v1_' . hash(
            'sha256',
            $path . '?' . $query_string
        );

        delete_transient($http_cache_key);

        return MetronClient::retryable_error(
            'Comic Vine returned incomplete issue details. Please retry.',
            3
        );
    }

    $result['concept_credits'] =
        $result['concept_credits'] ?? [];

    $result['cv_id'] = $cv_id;

    // Let the existing mapping validator handle a complete wrong issue.
    if ((int) $result['id'] === $cv_id) {
        set_transient(
            $cache_key,
            $result,
            30 * DAY_IN_SECONDS
        );
    }

    return $result;
}

/**
 * Get Comic Vine concepts for a volume.
 *
 * Used only as a fallback when:
 * 1. Metron has no series genres, and
 * 2. the Comic Vine issue has no concept_credits.
 */
function tcs_get_comicvine_volume_concepts( int $cv_volume_id ): array {

    if ( $cv_volume_id <= 0 ) {
        return [];
    }

    $cache_key = "tcs:cv_volume_concepts:v1:{$cv_volume_id}";
    $cached    = get_transient( $cache_key );

    if ( $cached !== false && is_array( $cached ) ) {
        return $cached;
    }

    $cv_key = get_option( 'comic_vine_api_key', '' );

    if ( empty( $cv_key ) ) {
        return [];
    }

    $url = add_query_arg(
        [
            'api_key'    => $cv_key,
            'format'     => 'json',
            'field_list' => 'id,name,concepts',
        ],
        "https://comicvine.gamespot.com/api/volume/4050-{$cv_volume_id}/"
    );

    $response = wp_remote_get(
        $url,
        [
            'timeout' => 30,
            'headers' => [
                'User-Agent' =>
                    'ComicBookFetcher/1.1 (+' . get_site_url() . ')',
            ],
        ]
    );

    if ( is_wp_error( $response ) ) {
        return [];
    }

    $body = json_decode(
        wp_remote_retrieve_body( $response ),
        true
    );

    if (
        ! is_array( $body ) ||
        ! isset( $body['results'] ) ||
        ! is_array( $body['results'] )
    ) {
        return [];
    }

    $concepts = tcs_catalog_names(
        $body['results']['concepts'] ?? []
    );

    /*
     * Cache successful results for 30 days.
     * Cache a confirmed empty result only for one day.
     */
    set_transient(
        $cache_key,
        $concepts,
        ! empty( $concepts )
            ? 30 * DAY_IN_SECONDS
            : DAY_IN_SECONDS
    );

    return $concepts;
}

/**
 * Format creator/person credits into the text string your collection meta expects.
 */
function tcs_format_creator_credits( array $creators ): string {

    if ( empty( $creators ) ) {
        return '';
    }

    $creator_infos = [];

    foreach ( $creators as $person ) {
        if ( ! is_array( $person ) ) {
            continue;
        }

        $name = $person['name'] ?? $person['creator'] ?? '';

        if ( empty( $name ) ) {
            continue;
        }

        $role = $person['role'] ?? $person['roles'] ?? '';

        if ( is_array( $role ) ) {
            if ( isset( $role[0] ) && is_array( $role[0] ) ) {
                $role = implode( ', ', array_filter( array_column( $role, 'name' ) ) );
            } else {
                $role = implode( ', ', array_filter( $role ) );
            }
        }

        $role = $role ?: 'N/A';

        $creator_infos[] = "{$name} – {$role}";
    }

    return implode( "\n", $creator_infos );
}


/**
 * Pull a usable image URL from Comic Vine image array.
 */
function tcs_get_cv_image_url( array $cv_issue ): string {

    if ( empty( $cv_issue['image'] ) || ! is_array( $cv_issue['image'] ) ) {
        return '';
    }

    return $cv_issue['image']['small_url']
        ?? $cv_issue['image']['medium_url']
        ?? $cv_issue['image']['super_url']
        ?? $cv_issue['image']['original_url']
        ?? '';
}

/**
 * AJAX: Add Comic to Collection
 */
add_action( 'wp_ajax_add_comic_to_collection', 'handle_add_comic_to_collection' );

function handle_add_comic_to_collection() {
    if (
        !check_ajax_referer(
            'comicbooks_fetchers_data',
            'security',
            false
        )
    ) {
        wp_send_json_error('Invalid nonce.', 403);
    }

    $user_id = get_current_user_id();

    if (!$user_id) {
        wp_send_json_error('Not logged in.', 401);
    }

    $data = wp_unslash($_POST['data'] ?? []);

    if (!is_array($data)) {
        wp_send_json_error('Invalid request data.', 400);
    }

    $issue_id = absint($data['issueId'] ?? 0);
    $title_id = absint($data['titleId'] ?? 0);

    if (!$issue_id || !$title_id) {
        wp_send_json_error(
            'Missing required issue_id or title_id.',
            400
        );
    }

    /*
     * Load canonical server-side metadata. Do not depend on
     * incomplete data-* attributes from the listing button.
     */
    $catalog = tcs_collection_catalog_data(
        $title_id,
        $issue_id
    );

    if (is_wp_error($catalog)) {
        wp_send_json_error([
            'code'    => $catalog->get_error_code(),
            'message' => $catalog->get_error_message(),
        ], 503);
    }

    $series_name = trim(
        (string) ($catalog['title'] ?? '')
    );
    
    $issue_number = trim(
        (string) ($catalog['meta']['issue_number'] ?? '')
    );
    
    $issue_post_title = $series_name;
    
    if ($issue_number !== '') {
        $issue_post_title .= ' #' . $issue_number;
    }
    
    $issue_post_slug = sanitize_title($issue_post_title);

    $lock = new TCS_Collection_Import_Lock();

    try {
        $result = $lock->run(
            static function (TCS_Collection_Import_Lock $lock) use (
                $user_id,
                $issue_id,
                $issue_post_title,
                $issue_post_slug,
                $catalog
            ) {
                global $wpdb;

                $lock->assert_owned();

                // Read fresh data after acquiring the lock.
                $existing_id = $wpdb->get_var($wpdb->prepare(
                    "SELECT p.ID
                     FROM {$wpdb->posts} p
                     INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
                     WHERE p.post_type = 'collection'
                       AND p.post_status IN ('publish', 'draft')
                       AND p.post_author = %d
                       AND pm.meta_key = 'issue_id'
                       AND CAST(pm.meta_value AS SIGNED) = %d
                     ORDER BY (p.post_status = 'publish') DESC, p.post_date DESC, p.ID DESC
                     LIMIT 1",
                    $user_id,
                    $issue_id
                ));

                if ($wpdb->last_error !== '') {
                    return new WP_Error(
                        'tcs_collection_lookup',
                        'The collection could not be checked. Please retry.'
                    );
                }

                $created = empty($existing_id);
                $post_id = (int) $existing_id;

                TCS_Collection_Access::reset();
                if (!$created && !TCS_Collection_Access::permits($user_id, $post_id)) {
                    return new WP_Error('tcs_issue_locked', 'Upgrade to Premium to change this saved issue.');
                }
                $needs_publish = $created;

                if (!$created) {
                    $post = get_post($post_id);

                    if (
                        !$post
                        || $post->post_type !== 'collection'
                        || (int) $post->post_author !== $user_id
                        || !in_array($post->post_status, ['publish', 'draft'], true)
                    ) {
                        return new WP_Error(
                            'tcs_collection_changed',
                            'This collection entry changed. Refresh and try again.'
                        );
                    }

                    if ($post->post_status === 'draft') {
                        foreach (array_keys(get_post_meta($post_id)) as $key) {
                            if (
                                strpos($key, '_tcs_collection_transfer_') === 0
                                || strpos($key, '_tcs_pc_') === 0
                            ) {
                                return new WP_Error(
                                    'tcs_collection_import_draft',
                                    'This comic belongs to an import. Continue or resolve that import before adding it here.'
                                );
                            }
                        }

                        $needs_publish = true;
                    }
                }

                if ($needs_publish && !tcs_user_has_premium($user_id)) {
                    $issue_count = tcs_count_collection_issues($user_id);
                
                    if (is_wp_error($issue_count)) {
                        return $issue_count;
                    }
                
                    if ($issue_count >= TCS_FREE_COLLECTION_LIMIT) {
                        return new WP_Error(
                            'tcs_collection_limit_reached',
                            sprintf(
                                __('Your Free plan allows up to %s issues. Remove an issue or upgrade to Premium to add more.', 'comic-books-fetcher'),
                                number_format_i18n(TCS_FREE_COLLECTION_LIMIT)
                            )
                        );
                    }
                }

                if ($created) {
                    $lock->assert_owned();

                    $post_id = wp_insert_post([
                        'post_type'   => 'collection',
                        'post_title'  => $issue_post_title,
                        'post_name'   => $issue_post_slug,
                        'post_status' => 'draft',
                        'post_author' => $user_id,
                    ], true);

                    if (is_wp_error($post_id) || !$post_id) {
                        return new WP_Error(
                            'tcs_collection_create',
                            'Post creation failed.'
                        );
                    }
                }

                $lock->assert_owned();

                $stored = tcs_store_collection_catalog(
                    $post_id,
                    $catalog
                );

                if (is_wp_error($stored)) {
                    if ($created) {
                        wp_delete_post($post_id, true);
                    }

                    return $stored;
                }

                if ($created) {
                    $defaults = [
                        'qty'       => 1,
                        'price'     => '',
                        'condition' => '9.4 (NEAR MINT)',
                    ];
                
                    foreach ($defaults as $field => $value) {
                        $saved = tcs_update_collection_value(
                            $post_id,
                            $field,
                            $value
                        );
                
                        if (!$saved) {
                            wp_delete_post($post_id, true);
                
                            return new WP_Error(
                                'tcs_collection_fields',
                                'The collection fields could not be saved. Please retry.'
                            );
                        }
                    }
                }
                
                if ($needs_publish) {
                    $lock->assert_owned();
                
                    $published = wp_update_post([
                        'ID'          => $post_id,
                        'post_status' => 'publish',
                    ], true);
                
                    if (
                        is_wp_error($published)
                        || !$published
                        || get_post_status($post_id) !== 'publish'
                    ) {
                        if ($created) {
                            wp_delete_post($post_id, true);
                        }
                
                        return new WP_Error(
                            'tcs_collection_publish',
                            'The collection entry could not be published.'
                        );
                    }
                }

                return [
                    'post_id' => (int) $post_id,
                    'newly_published' => $needs_publish,
                    'message' => $needs_publish
                        ? 'Comic added to your collection.'
                        : 'Collection metadata refreshed.',
                    'warnings' => $catalog['warnings'] ?? [],
                ];
            }
        );
    } catch (Throwable $error) {
        $busy = $error->getCode() === 409;

        if (!$busy) {
            error_log(
                'TCS collection add failed: '
                . $error->getMessage()
            );
        }

        wp_send_json_error(
            $busy
                ? 'A collection update is already running. Please try again shortly.'
                : 'The collection could not be updated. Please retry.',
            $busy ? 409 : 503
        );
        return;
    }

    if (is_wp_error($result)) {
        $status = in_array(
            $result->get_error_code(),
            ['tcs_collection_changed', 'tcs_collection_import_draft', 'tcs_collection_limit_reached'],
            true
        ) ? 409 : 500;
    
        wp_send_json_error([
            'code'    => $result->get_error_code(),
            'message' => $result->get_error_message(),
        ], $status);
        return;
    }

    if (!empty($result['newly_published'])) {
        do_action(
            'tcs_collection_value_changed',
            $user_id,
            'item_added'
        );
    }

    wp_send_json_success($result);
}



/**
 * Delete collection taxonomy terms that are no longer used.
 *
 * Term IDs must be captured before the collection post is deleted,
 * because deleting the post removes its taxonomy relationships.
 */
function tcs_cleanup_orphaned_collection_terms(
    array $terms_by_taxonomy
): void {

    foreach ($terms_by_taxonomy as $taxonomy => $term_ids) {

        if (!taxonomy_exists($taxonomy)) {
            continue;
        }

        foreach ((array) $term_ids as $term_id) {

            $term_id = absint($term_id);

            if (!$term_id) {
                continue;
            }

            /*
             * Refresh the term after the collection post was deleted.
             * wp_delete_post() updates taxonomy relationships/counts.
             */
            clean_term_cache($term_id, $taxonomy);

            $term = get_term($term_id, $taxonomy);

            if (
                !$term ||
                is_wp_error($term)
            ) {
                continue;
            }

            /*
             * If WordPress still reports usage, keep the term.
             */
            if ((int) $term->count > 0) {
                continue;
            }

            /*
             * Extra safety:
             * term->count for post taxonomies can be influenced by
             * post status. Confirm there are truly no object
             * relationships left before deleting the term itself.
             */
            $remaining_objects = get_objects_in_term(
                $term_id,
                $taxonomy
            );

            if (
                is_wp_error($remaining_objects) ||
                !empty($remaining_objects)
            ) {
                continue;
            }

            $deleted = wp_delete_term(
                $term_id,
                $taxonomy
            );

            if (is_wp_error($deleted)) {
                error_log(
                    sprintf(
                        'TCS taxonomy cleanup failed: %s term %d: %s',
                        $taxonomy,
                        $term_id,
                        $deleted->get_error_message()
                    )
                );
            }
        }
    }
}


/**
 * AJAX: Remove Comic
 */
add_action(
    'wp_ajax_remove_comic_from_collection',
    function () {

        check_ajax_referer(
            'comicbooks_fetchers_data',
            'security'
        );

        $user_id = get_current_user_id();

        if (!$user_id) {
            wp_send_json_error('Not logged in.', 401);
        }

        $post_id = isset($_POST['post_id'])
            ? absint($_POST['post_id'])
            : 0;

        if (!$post_id) {
            wp_send_json_error(
                'Invalid collection entry.',
                400
            );
        }

        $result = tci_with_inventory_lock(
            $post_id,
            static function () use ($post_id, $user_id) {

                clean_post_cache($post_id);
                TCS_Collection_Access::reset();

                $post = get_post($post_id);

                if (
                    !$post ||
                    $post->post_type !== 'collection' ||
                    (int) $post->post_author !== $user_id ||
                    !TCS_Collection_Access::permits($user_id, $post_id)
                ) {
                    return new WP_Error(
                        'inventory_unavailable',
                        'Unauthorized.'
                    );
                }

                // Capture taxonomy relationships before deletion.
                $terms_to_check = [];

                foreach (['publisher', 'comic_genre'] as $taxonomy) {

                    $term_ids = wp_get_object_terms(
                        $post_id,
                        $taxonomy,
                        ['fields' => 'ids']
                    );

                    if (is_wp_error($term_ids)) {
                        return new WP_Error(
                            'inventory_taxonomy_failed',
                            'Could not read collection taxonomy data.'
                        );
                    }

                    $terms_to_check[$taxonomy] = array_map(
                        'absint',
                        $term_ids
                    );
                }

                if (!wp_delete_post($post_id, true)) {
                    return new WP_Error(
                        'inventory_delete_failed',
                        'Could not remove the comic from your collection.'
                    );
                }

                tcs_cleanup_orphaned_collection_terms(
                    $terms_to_check
                );

                return true;
            }
        );

        if (is_wp_error($result)) {

            $status = 500;

            switch ($result->get_error_code()) {
                case 'inventory_locked':
                    $status = 409;
                    break;

                case 'inventory_unavailable':
                    $status = 403;
                    break;
            }

            wp_send_json_error(
                $result->get_error_message(),
                $status
            );
        }

        do_action(
            'tcs_collection_value_changed',
            $user_id,
            'item_removed'
        );

        wp_send_json_success();
    }
);

/**
 * Prevent caching and indexing of the private collection dashboard.
 */
function tcs_inventory_protect_collection_page(): void {
    $is_collection_page =
        is_page( 'my-collection' ) ||
        is_page_template(
            'templates/page-my-collection.php'
        );

    if ( ! $is_collection_page ) {
        return;
    }

    if ( ! defined( 'DONOTCACHEPAGE' ) ) {
        define( 'DONOTCACHEPAGE', true );
    }

    nocache_headers();

    header(
        'X-Robots-Tag: noindex, nofollow, noarchive',
        true
    );
}
add_action(
    'template_redirect',
    'tcs_inventory_protect_collection_page',
    0
);

/**
 * Restrict admin query to current user's collection
 */
add_action('pre_get_posts', 'restrict_collections_to_owner');

/**
 * Restrict the collection admin list to the current user.
 */
function restrict_collections_to_owner( $query ): void {
    if (
        ! is_admin() ||
        ! $query->is_main_query() ||
        $query->get( 'post_type' ) !== 'collection'
    ) {
        return;
    }

    $query->set(
        'author',
        get_current_user_id()
    );
}

/**
 * Count only the current user's records on the collection admin screen.
 *
 * Applies to every user, including administrators.
 */
function tcs_collection_admin_owner_counts(
    $counts,
    $post_type,
    $permission
) {
    if (
        ! is_admin() ||
        $post_type !== 'collection'
    ) {
        return $counts;
    }

    $screen = get_current_screen();

    if (
        ! $screen ||
        $screen->id !== 'edit-collection'
    ) {
        return $counts;
    }

    global $wpdb;

    $scope = TCS_Collection_Access::sql(get_current_user_id(), 'ID');
    $rows = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT post_status, COUNT(*) AS total
             FROM {$wpdb->posts}
             WHERE post_type = %s
               AND post_author = %d
               {$scope}
             GROUP BY post_status",
            'collection',
            get_current_user_id()
        )
    );

    // Preserve the expected status properties without changing shared counts.
    $owner_counts = clone $counts;

    foreach ( $owner_counts as $status => $total ) {
        $owner_counts->{$status} = 0;
    }

    foreach ( $rows as $row ) {
        $owner_counts->{$row->post_status} = (int) $row->total;
    }

    return $owner_counts;
}

add_filter(
    'wp_count_posts',
    'tcs_collection_admin_owner_counts',
    10,
    3
);

add_action('wp_ajax_check_collection_status_batch', function () {
    check_ajax_referer('comicbooks_fetchers_data', 'security');

    if (!is_user_logged_in()) {
        wp_send_json_error('Not logged in.');
    }

    $request = wp_unslash($_POST);
    $issue_ids = array_values(array_unique(array_filter(
        array_map('absint', (array) ($request['issue_ids'] ?? []))
    )));

    if (!$issue_ids) {
        wp_send_json_success([]);
    }

    // Includes membership and the WordPress collection post ID.
    wp_send_json_success(
        ComicRenderer::get_collection_status($issue_ids)
    );
});

add_action('wp_ajax_tcs_collection_button_data', function () {
    if (
        !is_user_logged_in() ||
        !check_ajax_referer(
            'comicbooks_fetchers_data',
            'security',
            false
        )
    ) {
        wp_send_json_error(
            ['message' => 'Please reload the page and sign in.'],
            403
        );
    }

    $issue_id = isset($_POST['issue_id'])
        && is_scalar($_POST['issue_id'])
        ? absint(wp_unslash($_POST['issue_id']))
        : 0;

    $title_id = isset($_POST['title_id'])
        && is_scalar($_POST['title_id'])
        ? absint(wp_unslash($_POST['title_id']))
        : 0;

    if (!$issue_id || !$title_id) {
        wp_send_json_error(
            ['message' => 'Missing issue or series ID.'],
            400
        );
    }

    if (!function_exists('tcs_collection_catalog_data')) {
        wp_send_json_error(
            [
                'message' =>
                    'The collection catalog helper must be installed first.',
            ],
            500
        );
    }

    $catalog = tcs_collection_catalog_data($title_id, $issue_id);

    if (is_wp_error($catalog)) {
        $error_data = $catalog->get_error_data();
    
        $error_data = is_array($error_data)
            ? $error_data
            : [];
    
        $retryable = !empty($error_data['retryable'])
            || in_array(
                $catalog->get_error_code(),
                [
                    'collection_issue_unavailable',
                    'collection_mapping_unavailable',
                    'collection_series_unavailable',
                ],
                true
            );
    
        wp_send_json_error([
            'code' => $catalog->get_error_code(),
            'message' => $catalog->get_error_message(),
            'issue_id' => $issue_id,
            'title_id' => $title_id,
            'retryable' => $retryable,
            'retry_after' => max(
                1,
                (int) ($error_data['retry_after'] ?? 3)
            ),
        ], 503);
    }

    $meta = $catalog['meta'];

    $attributes = [
        'issue-id'     => (string) $meta['issue_id'],
        'title-id'     => (string) $meta['title_id'],
        'cv-issue-id'  => $meta['cv_issue_id']
            ? (string) $meta['cv_issue_id']
            : '',
        'title'        => $catalog['title'],
        'description'  => wp_strip_all_tags($catalog['description']),
        'creators'     => $meta['creators'],
        'date'         => $meta['date_published'],
        'genres'       => $meta['genres'],
        'concepts'     => $meta['concepts'],
        'characters'   => $meta['characters'],
        'publisher'    => $catalog['publisher'],
        'volume'       => $meta['volume'],
        'issue-number' => $meta['issue_number'],
        'image-url'    => $meta['cover_image_url'],
    ];

    $warnings = $catalog['warnings'] ?? [];

    $attributes['catalog-state'] = $warnings ? 'partial' : 'ready';
    $attributes['catalog-warning'] = implode(' ', $warnings);

    wp_send_json_success([
        'attributes' => array_map('strval', $attributes),
    ]);
});