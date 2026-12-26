<?php

defined('ABSPATH') || exit;

final class TCS_Admin_Price_Manager {

    private const PAGE = 'tcs-collection-price-manager';
    private const MAX_ROWS = 5000;
    private const MAX_CHANGES = 500;
    private const MAX_FILE_SIZE = 2097152;

    private static function authorize(): int {

        if (
            !is_user_logged_in()
            || !current_user_can('manage_options')
        ) {
            wp_die(
                'Administrator access required.',
                '',
                ['response' => 403]
            );
        }

        return get_current_user_id();
    }

    private static function page_url(): string {

        return admin_url(
            'admin.php?page=' . self::PAGE
        );
    }

    private static function preview_key(int $owner): string {

        return 'tcs_pc_preview_' . $owner;
    }

    /**
     * Validate and normalize a price in USD.
     */
    private static function normalize_price(
        string $value
    ): ?string {

        $value = trim($value);

        if (!preg_match(
            '/^\d{1,7}(\.\d{1,2})?$/D',
            $value
        )) {
            return null;
        }

        [$whole, $fraction] = array_pad(
            explode('.', $value, 2),
            2,
            ''
        );

        return (string) (int) $whole . '.'
            . str_pad($fraction, 2, '0');
    }

    /**
     * Retrieve an eligible collection entry.
     */
    private static function record(
        int $id,
        int $owner
    ): ?array {

        if (
            $owner !== get_current_user_id()
            || !current_user_can('manage_options')
        ) {
            return null;
        }

        $post = get_post($id);

        if (
            !$post
            || $post->post_type !== 'collection'
            || $post->post_status !== 'publish'
            || (int) $post->post_author !== $owner
            || !current_user_can('edit_post', $id)
            || !TCS_Collection_Access::permits($owner, $id)
        ) {
            return null;
        }

        $product_id = (string) get_post_meta(
            $id,
            'pricecharting_product_id',
            true
        );

        $condition = (string) get_post_meta(
            $id,
            'condition',
            true
        );

        if (
            !preg_match('/^[1-9]\d*$/D', $product_id)
            || trim($condition) === ''
        ) {
            return null;
        }

        return [
            'id'         => $id,
            'product_id' => $product_id,
            'title'      => get_the_title($id),
            'condition'  => $condition,
            'price'      => (string) get_post_meta(
                $id,
                'price',
                true
            ),
            'qty'        => max(
                1,
                (int) get_post_meta($id, 'qty', true)
            ),
        ];
    }

    private static function records(int $owner): array {

        $ids = get_posts([
            'post_type'      => 'collection',
            'post_status'    => 'publish',
            'author'         => $owner,
            'posts_per_page' => self::MAX_ROWS + 1,
            'fields'         => 'ids',
            'meta_key'       => 'pricecharting_product_id',
            'orderby'        => 'ID',
            'order'          => 'ASC',
        ]);

        if (count($ids) > self::MAX_ROWS) {
            throw new RuntimeException(
                'Collection exceeds the current price manager limit.'
            );
        }

        update_meta_cache('post', $ids);

        $records = [];

        foreach ($ids as $id) {

            $record = self::record((int) $id, $owner);

            if ($record !== null) {
                $records[] = $record;
            }
        }

        return $records;
    }

    /**
     * Match the exact product and condition.
     */
    private static function match_key(
        string $product_id,
        string $condition
    ): string {

        return $product_id . '|' . trim($condition);
    }

    /**
     * Download a private price update template.
     */
    public static function download(): void {

        $owner = self::authorize();

        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die('Invalid request.', '', ['response' => 405]);
        }

        check_admin_referer('tcs_pc_download');

        try {
            $records = self::records($owner);
        } catch (RuntimeException $error) {
            wp_die(esc_html($error->getMessage()));
        }

        nocache_headers();

        header('Content-Type: text/csv; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        header(
            'Content-Disposition: attachment; '
            . 'filename="collection-price-update.csv"'
        );

        $stream = fopen('php://output', 'w');

        fputcsv($stream, [
            'pricecharting_product_id',
            'condition',
            'price',
            'title',
        ], ',', '"', '');

        $seen = [];

        foreach ($records as $record) {

            $key = self::match_key(
                $record['product_id'],
                $record['condition']
            );

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;

            // Prevent spreadsheet formula execution.
            $title = $record['title'];
            $condition = $record['condition'];

            foreach (['title', 'condition'] as $field) {
                if (
                    preg_match(
                        '/\A(?:[\x00-\x20]*[=+\-@]|[\t\r\n])/',
                        $$field
                    )
                ) {
                    $$field = "'" . $$field;
                }
            }

            fputcsv($stream, [
                $record['product_id'],
                $condition,
                '',
                $title,
            ], ',', '"', '');
        }

        fclose($stream);
        exit;
    }

    /**
     * Validate the uploaded CSV.
     */
    private static function read_csv(): array {

        $file = $_FILES['price_csv'] ?? [];

        if (
            ($file['error'] ?? UPLOAD_ERR_NO_FILE)
                !== UPLOAD_ERR_OK
            || !is_string($file['tmp_name'] ?? null)
            || !is_uploaded_file($file['tmp_name'])
            || ($file['size'] ?? 0) > self::MAX_FILE_SIZE
        ) {
            throw new RuntimeException(
                'Upload a valid CSV file smaller than 2 MB.'
            );
        }

        $stream = fopen($file['tmp_name'], 'r');

        if (!$stream) {
            throw new RuntimeException(
                'The CSV could not be opened.'
            );
        }

        $prices = [];

        try {

            $header = fgetcsv($stream, 0, ',', '"', '');

            if (!is_array($header)) {
                throw new RuntimeException('Empty CSV file.');
            }

            $header = array_map(
                static fn($value): string =>
                    trim((string) $value),
                $header
            );

            $header[0] = preg_replace(
                '/^\xEF\xBB\xBF/',
                '',
                $header[0]
            );

            if ($header !== [
                'pricecharting_product_id',
                'condition',
                'price',
                'title',
            ]) {
                throw new RuntimeException(
                    'Invalid CSV format. Download a fresh template.'
                );
            }

            $line = 1;

            while (
                ($row = fgetcsv(
                    $stream,
                    0,
                    ',',
                    '"',
                    ''
                )) !== false
            ) {
                $line++;

                if ($line > self::MAX_ROWS + 1) {
                    throw new RuntimeException(
                        'The CSV exceeds the maximum row limit.'
                    );
                }

                if ($row === [null]) {
                    continue;
                }

                if (count($row) !== 4) {
                    throw new RuntimeException(
                        'Invalid columns on CSV row ' . $line
                    );
                }

                [$product_id, $condition, $price] = array_map(
                    static fn($value): string =>
                        trim((string) $value),
                    $row
                );

                // Blank prices mean no update.
                if ($price === '') {
                    continue;
                }

                $price = self::normalize_price($price);

                if (
                    !preg_match('/^[1-9]\d*$/D', $product_id)
                    || $condition === ''
                    || strlen($condition) > 120
                    || $price === null
                ) {
                    throw new RuntimeException(
                        'Invalid product, condition or price on row '
                        . $line
                    );
                }

                $key = self::match_key(
                    $product_id,
                    $condition
                );

                if (
                    isset($prices[$key])
                    && $prices[$key] !== $price
                ) {
                    throw new RuntimeException(
                        'Conflicting prices on CSV row ' . $line
                    );
                }

                $prices[$key] = $price;
            }

        } finally {
            fclose($stream);
        }

        return $prices;
    }

    /**
     * Prepare changes without writing collection data.
     */
    private static function preview(int $owner): array {

        $prices = self::read_csv();
        $changes = [];
        $matched = [];

        foreach (self::records($owner) as $record) {

            $key = self::match_key(
                $record['product_id'],
                $record['condition']
            );

            if (!isset($prices[$key])) {
                continue;
            }

            $matched[$key] = true;
            $new_price = $prices[$key];

            if (
                self::normalize_price($record['price'])
                    === $new_price
            ) {
                continue;
            }

            $changes[] = [
                'record'    => $record,
                'new_price' => $new_price,
            ];
        }

        if (count($changes) > self::MAX_CHANGES) {
            throw new RuntimeException(
                'Limit each update to 500 changed collection entries.'
            );
        }

        $preview = [
            'token'     => wp_generate_password(32, false),
            'owner'     => $owner,
            'changes'   => $changes,
            'unmatched' => count(
                array_diff_key($prices, $matched)
            ),
        ];

        if (!set_transient(
            self::preview_key($owner),
            $preview,
            30 * MINUTE_IN_SECONDS
        )) {
            throw new RuntimeException(
                'Could not prepare the price update preview.'
            );
        }

        return $preview;
    }

    /**
     * Apply only the reviewed, owner-scoped changes.
     */
    private static function apply(
        int $owner,
        string $token
    ): array {

        $updated = 0;
        $skipped = 0;
        $failed  = 0;

        $lock = new TCS_Collection_Import_Lock();

        try {

            $lock->run(
                static function ($lock) use (
                    $owner,
                    $token,
                    &$updated,
                    &$skipped,
                    &$failed
                ) {

                    $preview = get_transient(
                        self::preview_key($owner)
                    );

                    if (
                        !is_array($preview)
                        || ($preview['owner'] ?? 0) !== $owner
                        || !hash_equals(
                            (string) ($preview['token'] ?? ''),
                            $token
                        )
                    ) {
                        throw new RuntimeException(
                            'Preview expired or invalid. Upload the CSV again.'
                        );
                    }

                    // A preview is usable only once.
                    if (!delete_transient(
                        self::preview_key($owner)
                    )) {
                        throw new RuntimeException(
                            'The preview could not be consumed.'
                        );
                    }

                    foreach ($preview['changes'] as $change) {

                        $lock->assert_owned();

                        $original = $change['record'];
                        $id = (int) $original['id'];

                        clean_post_cache($id);

                        $current = self::record($id, $owner);

                        // Reject records modified after the preview.
                        if (
                            $current === null
                            || $current['product_id']
                                !== $original['product_id']
                            || $current['condition']
                                !== $original['condition']
                            || $current['price']
                                !== $original['price']
                            || $current['qty']
                                !== $original['qty']
                        ) {
                            $skipped++;
                            continue;
                        }

                        $new_price = self::normalize_price(
                            $change['new_price']
                        );

                        if ($new_price === null) {
                            $failed++;
                            continue;
                        }

                        $result = tci_with_inventory_lock(
                            $id,
                            function () use ( $id, $new_price, $original ) {

                                clean_post_cache($id);
                        
                                $current_price = get_post_meta(
                                    $id,
                                    'price',
                                    true
                                );
                        
                                if ( (string) $current_price !== (string) $original['price'] ) {
                                    return new WP_Error(
                                        'stale_inventory_price',
                                        'The price has changed since it was retrieved.'
                                    );
                                }
                        
                                if ( (string) $current_price === (string) $new_price ) {
                                    return true;
                                }
                        
                                return update_post_meta(
                                    $id,
                                    'price',
                                    $new_price,
                                    $original['price']
                                );
                            }
                        );

                        if (is_wp_error($result)) {

                            if ($result->get_error_code() === 'stale_inventory_price') {
                                $skipped++;
                            } else {
                                $failed++;
                            }
                        
                            continue;
                        }
                        
                        if ($result === false) {
                            $failed++;
                            continue;
                        }

                        clean_post_cache($id);

                        $updated++;
                    }
                }
            );

        } finally {

            // Record the result once, even if a batch
            // partially succeeds before encountering an error.
            if ($updated > 0) {

                do_action(
                    'tcs_collection_value_changed',
                    $owner,
                    'pricecharting_update'
                );
            }
        }

        return [
            'updated' => $updated,
            'skipped' => $skipped,
            'failed'  => $failed,
        ];
    }

    /**
     * Display the collection and manage preview requests.
     */
    public static function render(): void {

        $owner = self::authorize();

        $preview = null;
        $result = null;
        $error = '';

        try {

            if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {

                $task = $_POST['tcs_pc_task'] ?? '';

                if ($task === 'preview') {

                    check_admin_referer('tcs_pc_preview');

                    $preview = self::preview($owner);

                } elseif ($task === 'apply') {

                    check_admin_referer('tcs_pc_apply');

                    $raw_token = $_POST['preview_token'] ?? '';

                    $token = is_string($raw_token)
                        ? sanitize_text_field(wp_unslash($raw_token))
                        : '';

                    $result = self::apply($owner, $token);
                }
            }

            $records = self::records($owner);

        } catch (RuntimeException $exception) {

            $error = $exception->getMessage();
            $records = [];
        }

        $value = tcs_inventory_repository()
            ->collection_value($owner);

        $page = max(1, absint($_GET['pc_page'] ?? 1));

        $total_pages = max(
            1,
            (int) ceil(count($records) / 50)
        );

        $page = min($page, $total_pages);

        $visible_records = array_slice(
            $records,
            ($page - 1) * 50,
            50
        );

        ?>
        <div class="wrap">

            <h1>Collection Price Manager</h1>

            <p>
                Manage prices for your personal collection.
                Other members' collections are not affected.
            </p>

            <?php if (!is_wp_error($value)) : ?>

                <p>
                    <strong>Current collection value:</strong>
                    $<?php echo esc_html(
                        number_format($value['cents'] / 100, 2)
                    ); ?>
                </p>

            <?php endif; ?>

            <?php if ($error !== '') : ?>

                <div class="notice notice-error">
                    <p><?php echo esc_html($error); ?></p>
                </div>

            <?php endif; ?>

            <?php if ($result !== null) : ?>

                <div class="notice notice-info">
                    <p>
                        <?php echo esc_html(sprintf(
                            '%d updated, %d skipped, %d failed.',
                            $result['updated'],
                            $result['skipped'],
                            $result['failed']
                        )); ?>
                    </p>
                </div>

            <?php endif; ?>

            <h2>Update Collection Prices</h2>

            <form method="post"
                  action="<?php echo esc_url(
                      admin_url('admin-post.php')
                  ); ?>">

                <input type="hidden"
                       name="action"
                       value="tcs_pc_download">

                <?php wp_nonce_field('tcs_pc_download'); ?>

                <button class="button button-secondary">
                    Download CSV Template
                </button>

            </form>

            <p>
                Enter your updated USD values in the price column.
                Leave unchanged items blank.
            </p>

            <form method="post"
                  enctype="multipart/form-data"
                  action="<?php echo esc_url(self::page_url()); ?>">

                <?php wp_nonce_field('tcs_pc_preview'); ?>

                <input type="hidden"
                       name="tcs_pc_task"
                       value="preview">

                <input type="file"
                       name="price_csv"
                       accept=".csv,text/csv"
                       required>

                <button class="button button-primary">
                    Preview Price Changes
                </button>

            </form>

            <?php if ($preview !== null) : ?>

                <hr>

                <h2>Price Update Preview</h2>

                <p>
                    <?php echo esc_html(sprintf(
                        '%d proposed changes. %d unmatched CSV rows.',
                        count($preview['changes']),
                        $preview['unmatched']
                    )); ?>
                </p>

                <?php if ($preview['changes']) : ?>

                    <table class="widefat striped">

                        <thead>
                            <tr>
                                <th>Comic</th>
                                <th>Condition</th>
                                <th>Current price</th>
                                <th>New price</th>
                            </tr>
                        </thead>

                        <tbody>

                        <?php foreach (
                            $preview['changes'] as $change
                        ) : ?>

                            <tr>
                                <td><?php echo esc_html(
                                    $change['record']['title']
                                ); ?></td>

                                <td><?php echo esc_html(
                                    $change['record']['condition']
                                ); ?></td>

                                <td><?php echo esc_html(
                                    $change['record']['price']
                                ); ?></td>

                                <td><?php echo esc_html(
                                    $change['new_price']
                                ); ?></td>
                            </tr>

                        <?php endforeach; ?>

                        </tbody>

                    </table>

                    <form method="post"
                          action="<?php echo esc_url(
                              self::page_url()
                          ); ?>">

                        <?php wp_nonce_field('tcs_pc_apply'); ?>

                        <input type="hidden"
                               name="tcs_pc_task"
                               value="apply">

                        <input type="hidden"
                               name="preview_token"
                               value="<?php echo esc_attr(
                                   $preview['token']
                               ); ?>">

                        <p>
                            <button class="button button-primary">
                                Confirm Price Updates
                            </button>
                        </p>

                    </form>

                <?php endif; ?>

            <?php endif; ?>

            <hr>

            <h2>My Collection</h2>

            <p>
                <?php echo esc_html(
                    count($records) . ' eligible collection entries.'
                ); ?>
            </p>

            <table class="widefat striped">

                <thead>
                    <tr>
                        <th>Comic</th>
                        <th>PriceCharting ID</th>
                        <th>Condition</th>
                        <th>Quantity</th>
                        <th>Unit price</th>
                        <th>Reference</th>
                    </tr>
                </thead>

                <tbody>

                <?php foreach (
                    $visible_records as $record
                ) : ?>

                    <tr>

                        <td><?php echo esc_html(
                            $record['title']
                        ); ?></td>

                        <td><?php echo esc_html(
                            $record['product_id']
                        ); ?></td>

                        <td><?php echo esc_html(
                            $record['condition']
                        ); ?></td>

                        <td><?php echo esc_html(
                            (string) $record['qty']
                        ); ?></td>

                        <td><?php echo esc_html(
                            $record['price']
                        ); ?></td>

                        <td>
                            <a class="button button-small"
                               href="<?php echo esc_url(
                                   'https://www.pricecharting.com/game/'
                                   . $record['product_id']
                               ); ?>"
                               target="_blank"
                               rel="noopener noreferrer">
                                Check Price
                            </a>
                        </td>

                    </tr>

                <?php endforeach; ?>

                </tbody>

            </table>

            <?php if ($total_pages > 1) : ?>

                <div class="tablenav">
                    <div class="tablenav-pages">

                        <?php echo wp_kses_post(paginate_links([
                            'base'    => self::page_url()
                                . '&pc_page=%#%',
                            'format'  => '',
                            'current' => $page,
                            'total'   => $total_pages,
                        ])); ?>

                    </div>
                </div>

            <?php endif; ?>

        </div>
        <?php
    }
}

add_action(
    'admin_post_tcs_pc_download',
    [TCS_Admin_Price_Manager::class, 'download']
);