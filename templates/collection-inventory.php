<?php
defined('ABSPATH') || exit;

$summary = $overview['summary'];
$value = static function ($key, $fallback = '') use ($input) { return tcs_inventory_text($input[$key] ?? $fallback); };
$requested_view = $value(
    'collection_view',
    'inventory'
);

$view = in_array(
    $requested_view,
    ['inventory', 'shelf', 'series'],
    true
)
    ? $requested_view
    : 'inventory';

$inventory_url = tcs_inventory_url();
$has_premium = tcs_user_has_premium(get_current_user_id()); 

$chart_type = $value('collection_chart_type');
$chart_label = $value('collection_chart_label');

$is_chart = $chart_type !== '' || $chart_label !== '';

$chart_types = [
    'publisher'    => 'Publisher',
    'comic_series' => 'Series',
    'comic_genre'  => 'Genre',
    'creators'     => 'Creator',
    'creator_role' => 'Creator role',
    'era'          => 'Era',
];

$chart_type_name = $chart_types[$chart_type] ?? 'Chart selection';

$chart_caption = $chart_type_name . ': ' . $chart_label;

$search_caption = $is_chart
    ? 'Search comics in this '
        . strtolower($chart_type_name)
        . ' selection'
    : 'Search series';

$search_placeholder = $is_chart
    ? 'Find a title within ' . $chart_label . '…'
    : 'Find a title in your collection…';

?>
<div class="tci-shell" data-view="<?php echo esc_attr($view); ?>">
    <header class="tci-heading">
        <div>
            <p class="tci-intro">Enjoy the covers. Keep the details in order.</p>
        <h2
            id="tci-chart-subtitle"
            <?php if (!$is_chart) echo 'hidden'; ?>
        >
            <?php echo esc_html($chart_caption); ?>
        </h2>
        </div>
        <a class="tci-button tci-button-primary" href="<?php echo esc_url(home_url('/comic-database/')); ?>"><span
                aria-hidden="true">＋</span> Add comics</a>
    </header>
    <?php if ($has_premium): ?>
        <div class="tci-export-tools">
            <?php echo TCS_Collection_CSV_Export::render_action(); ?>
        </div>
    <?php endif; ?>
    <div id="tci-collection-usage">
        <?php echo $this->collection_usage_html(get_current_user_id()); ?>
    </div>
    <dl
        id="tci-collection-stats"
        class="tci-stats"
        aria-label="Your entire collection"
        <?php if ($is_chart) echo 'hidden'; ?>
    >
        <div>
            <dt>Collection entries</dt>
            <dd data-stat="entries">
                <?php echo (int) $summary['entries']; ?>
            </dd>
        </div>
        <div>
            <dt>Total copies</dt>
            <dd data-stat="copies">
                <?php echo (int) $summary['copies']; ?>
            </dd>
        </div>
        <div>
            <dt>Series collected</dt>
            <dd data-stat="series">
                <?php echo (int) $summary['series']; ?>
            </dd>
        </div>
        <div class="tci-stats-note"><span aria-hidden="true">✦</span>
            <p>A place for every issue.<br><strong>Make it your own.</strong></p>
        </div>
    </dl>
    <dl
        id="tci-chart-stats"
        class="tci-stats"
        <?php if (!$is_chart) echo 'hidden'; ?>
    >
        <div>
            <dt>
                Matching collection entries
                <span id="tci-chart-count-label">
                    — <?php echo esc_html($chart_caption); ?>
                </span>
            </dt>

            <dd id="tci-chart-count">
                <?php
                echo esc_html(
                    number_format_i18n($results['total'])
                );
                ?>
            </dd>
        </div>
    </dl>

    <form id="tci-filters" class="tci-filters" method="get" action="<?php echo esc_url($inventory_url); ?>" role="search"
        aria-label="Search and filter your collection">
        <div class="tci-search">
            <label id="tci-search-label" for="tci-search">
                <?php echo esc_html($search_caption); ?>
            </label>
            <input
                id="tci-search"
                type="search"
                name="collection_search"
                placeholder="<?php echo esc_attr($search_placeholder); ?>"
                value="<?php echo esc_attr($value('collection_search')); ?>"
            >
        </div>
        <div
            data-regular-filter
            <?php if ($is_chart) echo 'hidden'; ?>
        >
            <label for="tci-publisher">Publisher</label>
            <select id="tci-publisher" name="collection_publisher">
                <option value="">All publishers</option>
                <?php foreach ($overview['publishers'] as $publisher) : ?>
                    <option value="<?php echo (int) $publisher['id']; ?>" <?php selected($value('collection_publisher'),
                        (string) $publisher['id']); ?>>
                        <?php echo esc_html($publisher['name']); ?>
                    </option>
                    <?php endforeach; ?>
            </select>
        </div>
        <div
            data-regular-filter
            <?php if ($is_chart) echo 'hidden'; ?>
        >
            <label for="tci-series">Series</label>
            <select id="tci-series" name="collection_series">
                <option value="">All series</option>
                <?php foreach ($overview['series'] as $series) : ?>
                <option value="<?php echo (int) $series['id']; ?>" <?php selected($value('collection_series'), (string)
                    $series['id']); ?>>
                    <?php echo esc_html($series['name']); ?>
                </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
        <label for="tci-sort">Sort by</label>
        <select id="tci-sort" name="collection_sort">
                <?php foreach ([    
                    'collection' =>
                        'Publisher + series + volume',
                    'title' =>
                        'Series A–Z',
                    'issue' =>
                        'Series + issue number',
                    'qty_desc' => 'Quantity: Most copies first',
                    'recent' =>
                        'Recently added',
                    'oldest' =>
                        'Oldest added',                    
                    'year_asc' => 'Publication date: Oldest first',
                    'year_desc' => 'Publication date: Newest first',
                    'price_asc' =>
                        'Price: Low to High',
                    'price_desc' =>
                        'Price: High to Low',
                ] as $key => $label) : ?>
                    <option value="<?php  echo esc_attr($key); ?>" 
                                    <?php selected($value(
                                                'collection_sort',
                                                'collection'
                                            ),
                                    $key); ?>>
                        <?php echo esc_html($label); ?>
                    </option>
                <?php endforeach; ?>
            </select></div>
            <input
                type="hidden"
                name="collection_chart_type"
                value="<?php echo esc_attr($value('collection_chart_type')); ?>"
            >

            <input
                type="hidden"
                name="collection_chart_label"
                value="<?php echo esc_attr($value('collection_chart_label')); ?>"
            >

            <input type="hidden" name="collection_page" value="<?php echo (int) $results['page']; ?>">
            <input type="hidden" name="collection_view" value="<?php echo esc_attr($view); ?>">

            <button class="tci-button tci-filter-submit" type="submit">Apply filters</button>
            <div class="tci-filter-extras">
            <label
                class="tci-check"
                data-regular-filter
                <?php if ($is_chart) echo 'hidden'; ?>
            >
                <input
                    type="checkbox"
                    name="collection_duplicates"
                    value="1"
                    <?php checked($value('collection_duplicates'), '1'); ?>
                >
                Multiple copies only
            </label>

            <a
                href="<?php echo esc_url($inventory_url); ?>"
                id="tci-reset"
            >
                <?php echo $is_chart ? 'Reset search' : 'Clear filters'; ?>
            </a>

            <a
                id="tci-full-collection"
                href="<?php echo esc_url($inventory_url); ?>"
                <?php if (!$is_chart) echo 'hidden'; ?>
            >
                Show full collection
            </a>
        </div>
    </form>
    <noscript>
        <p class="tci-feedback">Enable JavaScript to edit inventory, switch views, or use bulk actions. Search and
            filters still work with Apply filters.</p>
    </noscript>
    <section
        class="tci-library"
        aria-labelledby="tci-results-heading"
    >
    <header class="tci-results-header">
        <div>
                <p class="tci-kicker">
                    THE GOOD STUFF
                </p>

                <h2 id="tci-results-heading">
                    <span id="tci-view-title">
                        <?php
                        echo esc_html(
                            $view === 'series'
                                ? 'Browse by publisher'
                                : (
                                    $view === 'inventory'
                                        ? 'Your inventory'
                                        : 'Your comic shelf'
                                )
                        );
                        ?>
                    </span>

                    <span id="tci-total">
                        <?php echo (int) $results['total']; ?>
                        entries
                    </span>
                </h2>
            </div>

            <div
                class="tci-view-switch"
                role="group"
                aria-label="Collection view"
            >

                <button
                    type="button"
                    data-view="inventory"
                    aria-pressed="<?php
                        echo $view === 'inventory'
                            ? 'true'
                            : 'false';
                    ?>"
                >
                    <span aria-hidden="true">☷</span>
                    Inventory
                </button>
                <button
                    type="button"
                    data-view="series"
                    aria-pressed="<?php
                        echo $view === 'series'
                            ? 'true'
                            : 'false';
                    ?>"
                >
                    <span aria-hidden="true">▤</span>
                    Series index
                </button>

                <button
                    type="button"
                    data-view="shelf"
                    aria-pressed="<?php
                        echo $view === 'shelf'
                            ? 'true'
                            : 'false';
                    ?>"
                >
                    <span aria-hidden="true">▦</span>
                    Cover shelf
                </button>
        </div>
    </header>

        <p
            class="tci-feedback"
            id="tci-feedback"
            role="status"
            aria-live="polite"
            aria-atomic="true"
        ></p>

        <div
            id="tci-issue-view"
            <?php if ($view === 'series') echo 'hidden'; ?>
        >
            <div class="tci-selection-toolbar<?php echo $has_premium ? '' : ' d-none'; ?>">
                <label class="tci-check">
                    <input
                        id="tci-select-all"
                        type="checkbox"
                    >
                    Select this page
                </label>

                <p id="tci-selection-count">
                    0 selected
                </p>

                <button
                    type="button"
                    class="tci-button"
                    id="tci-bulk-location"
                    disabled
                >
                    Set location
                </button>

                <button
                    type="button"
                    class="tci-text-button tci-danger"
                    id="tci-bulk-trash"
                    disabled
                >
                    Remove from collection
                </button>
            </div>

            <div
                id="tci-results"
                aria-busy="false"
            >
                <?php
                echo $results['html'];
                ?>
            </div>

            <nav
                id="tci-pagination"
                class="tci-pagination"
                aria-label="Collection pages"
            >
                <?php
                $page_links = [];

                if ($results['page'] > 1) {
                    $page_links[] = [1, 'First'];
                    $page_links[] = [
                        $results['page'] - 1,
                        'Previous',
                    ];
                }

                for (
                    $n = max(1, $results['page'] - 2);
                    $n <= min(
                        $results['pages'],
                        $results['page'] + 2
                    );
                    $n++
                ) {
                    $page_links[] = [$n, (string) $n];
                }

                if ($results['page'] < $results['pages']) {
                    $page_links[] = [
                        $results['page'] + 1,
                        'Next',
                    ];

                    $page_links[] = [
                        $results['pages'],
                        'Last',
                    ];
                }

                foreach ($page_links as [$page_no, $page_label]) :
                    $page_url = add_query_arg(
                        array_map(
                            static function ($value): string {
                                return rawurlencode(
                                    tcs_inventory_text($value)
                                );
                            },
                            array_merge(
                                $input,
                                [
                                    'collection_page' => $page_no,
                                ]
                            )
                        ),
                        $inventory_url
                    );
                    ?>
                    <a
                        href="<?php echo esc_url($page_url); ?>"
                        data-page="<?php echo (int) $page_no; ?>"
                        <?php
                        if ($page_no === $results['page']) {
                            echo 'aria-current="page"';
                        }
                        ?>
                    ><?php echo esc_html($page_label); ?></a>
                <?php endforeach; ?>
            </nav>
        </div>

        <div
            id="tci-series-view"
            aria-busy="false"
            <?php if ($view !== 'series') echo 'hidden'; ?>
        >
            <?php echo $taxonomy_html; ?>
        </div>
    </section>
    <footer class="tci-footnote">Your saved collection only. Quantities describe copies; each entry shares one
        condition, price, and location.</footer>

    <dialog id="tci-editor" class="tci-dialog" aria-labelledby="tci-editor-title">
        <form id="tci-editor-form">
            <header>
                <div>
                    <p class="tci-kicker">INVENTORY DETAILS</p>
                    <h2 id="tci-editor-title">Edit comic</h2>
                </div><button type="button" class="tci-close" data-close aria-label="Close editor">×</button>
            </header>
            <input type="hidden" name="post_id"><input type="hidden" name="version">
            <div class="tci-editor-grid">
                <div><label for="tci-qty">Quantity</label><input id="tci-qty" name="qty" type="number" min="1"
                        max="9999" step="1" required></div>
                <div><label for="tci-price">Price</label><input id="tci-price" name="price" type="text"
                        inputmode="decimal" pattern="[0-9]{1,7}(\.[0-9]{1,2})?" aria-describedby="tci-price-help"><small
                        id="tci-price-help">Your recorded price; no market estimate.</small></div>
                        <div class="tci-wide">
                            <label for="tci-condition">Condition / grade</label>

                            <select id="tci-condition" name="condition">
                                <?php foreach (
                                    tcs_inventory_condition_options() as $value => $label
                                ) : ?>
                                    <option value="<?php echo esc_attr($value); ?>">
                                        <?php echo esc_html($label); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                <div class="tci-wide"><label for="tci-location">Storage location</label><input id="tci-location"
                        name="storage_location" maxlength="120" placeholder="e.g. Short box 02 · DC"></div>
                <div class="tci-wide"><label for="tci-notes">Notes</label><textarea id="tci-notes" name="notes"
                        maxlength="10000" rows="4"
                        placeholder="Variant cover, signature, provenance, or a reminder…"></textarea></div>
            </div>
            <p id="tci-editor-error" class="tci-form-error" role="alert"></p>
            <footer>
                <button
                    type="button"
                    class="tci-text-button tci-danger"
                    id="tci-trash-one"
                >
                    Remove from collection
                </button>
                <div>
                    <button type="button" class="tci-button" data-close>Cancel</button>
                    <button type="submit" class="tci-button tci-button-primary">Save changes</button>
                </div>
            </footer>
        </form>
    </dialog>
    <dialog id="tci-action-dialog" class="tci-dialog tci-small-dialog" aria-labelledby="tci-action-title">
        <form id="tci-action-form">
            <header>
                <h2 id="tci-action-title">Update selected comics</h2><button type="button" class="tci-close" data-close
                    aria-label="Close action">×</button>
            </header>
            <p id="tci-action-description"></p>
            <div id="tci-action-location-wrap"><label for="tci-action-location">Storage location</label><input
                    id="tci-action-location" maxlength="120" placeholder="e.g. Short box 02 · DC"></div>
            <p id="tci-action-error" class="tci-form-error" role="alert"></p>
            <footer><button type="button" class="tci-button" data-close>Cancel</button><button type="submit"
                    class="tci-button tci-button-primary" id="tci-action-submit">Confirm</button></footer>
        </form>
    </dialog>
</div>