<?php
defined('ABSPATH') || exit;

/** Private collection access. The storage limit continues to count every saved issue. */
final class TCS_Collection_Access {
    private static array $snapshots = [];

    public static function reset(): void {
        self::$snapshots = [];
    }

    public static function meta_changed($meta_id, $post_id, $key): void {
        if ($key === 'issue_id') {
            self::reset();
        }
    }

    /** Returns a set of locked post IDs, or an error when access cannot be determined. */
    public static function locked(int $owner): array|WP_Error {
        global $wpdb;
        if ($owner <= 0 || tcs_user_has_premium($owner)) {
            return [];
        }

        $key = get_current_blog_id() . ':' . $owner;
        if (isset(self::$snapshots[$key])) {
            return self::$snapshots[$key];
        }

        $source = tcs_collection_issue_source_sql();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT p.ID, {$source['identity']} AS issue_key {$source['from']}
             ORDER BY p.post_date ASC, p.ID ASC",
            $owner
        ));
        if ($wpdb->last_error !== '' || !is_array($rows)) {
            return new WP_Error('tcs_collection_access', 'Collection access could not be checked.');
        }

        $allowed = [];
        $locked = [];
        foreach ($rows as $row) {
            if (isset($allowed[$row->issue_key])) {
                continue;
            }
            if (count($allowed) < TCS_FREE_COLLECTION_LIMIT) {
                $allowed[$row->issue_key] = true;
            } else {
                $locked[(int) $row->ID] = true;
            }
        }
        return self::$snapshots[$key] = $locked;
    }

    public static function permits(int $owner, int $id): bool {
        $locked = self::locked($owner);
        return is_array($locked) && !isset($locked[$id]);
    }

    /** For owner-scoped raw SQL. Column names are supplied only by plugin code. */
    public static function sql(int $owner, string $column): string {
        $locked = self::locked($owner);
        if (is_wp_error($locked)) {
            return ' AND 1 = 0';
        }
        return $locked ? " AND {$column} NOT IN (" . implode(',', array_keys($locked)) . ')' : '';
    }

    public static function scope_query(WP_Query $query): void {
        $owner = get_current_user_id();
        if (!$owner || $query->get('post_type') !== 'collection'
            || (int) $query->get('author') !== $owner) {
            return;
        }
        // Internal backup/import queries may intentionally span statuses. The member
        // backup handler checks access independently before creating a complete backup.
        if ($query->get('post_status') !== 'publish' && !$query->is_main_query()) {
            return;
        }
        $locked = self::locked($owner);
        if (is_wp_error($locked)) {
            $query->set('post__in', [0]);
            return;
        }
        if (!$locked) {
            return;
        }
        $exclude = array_merge((array) $query->get('post__not_in'), array_keys($locked));
        $include = $query->get('post__in');
        if ($include) {
            $query->set('post__in', array_values(array_diff($include, $exclude)) ?: [0]);
        } else {
            $query->set('post__not_in', $exclude);
        }
    }

    public static function post_caps(array $caps, string $cap, int $user, array $args): array {
        if (!in_array($cap, ['edit_post', 'read_post', 'delete_post'], true) || empty($args[0])) {
            return $caps;
        }
        $post = get_post($args[0]);
        if ($post && $post->post_type === 'collection' && $post->post_status === 'publish'
            && (int) $post->post_author === $user && !self::permits($user, $post->ID)) {
            $caps[] = 'do_not_allow';
        }
        return $caps;
    }
}

add_action('pre_get_posts', [TCS_Collection_Access::class, 'scope_query'], 99);
add_filter('map_meta_cap', [TCS_Collection_Access::class, 'post_caps'], 10, 4);
add_action('clean_post_cache', [TCS_Collection_Access::class, 'reset']);
foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $hook) {
    add_action($hook, [TCS_Collection_Access::class, 'meta_changed'], 10, 3);
}
