<?php
defined('ABSPATH') || exit;

/** Owns collection inventory view behavior */
class TCS_Collection_Inventory_View {
    private $repository;

    public function __construct(TCS_Collection_Inventory_Repository $repository) {
        $this->repository = $repository;
    }

    public function items_html(array $records): string {
        ob_start();
        if (!$records) {
            echo '<div class="tci-empty"><span aria-hidden="true">✦</span><h3>No issues here yet</h3><p>Try another filter, or add a comic from the catalog.</p><a class="tci-button tci-button-primary" href="' . esc_url(home_url('/comic-database/')) . '">Explore the comic catalog</a></div>';
        } else {
            echo '<ul class="tci-items" aria-label="Collection issues">';         

            foreach ($records as $record) {
                $id = $record['id'];
                $name = $record['title'] . ($record['issue'] !== '' ? ' #' . $record['issue'] : '');
                ?>
            <li class="tci-item" data-record="<?php echo esc_attr(wp_json_encode($record)); ?>">
                <article aria-labelledby="tci-title-<?php echo (int) $id; ?>">
                

                    <label class="tci-select">
                        <input type="checkbox" name="inventory_selected[]" value="<?php echo (int) $id; ?>">
                        <span class="tci-sr-only">Select <?php echo esc_html($name); ?></span>
                    </label>

                    <a class="tci-cover" href="<?php echo esc_url($record['catalog_url']); ?>" aria-label="View <?php echo esc_attr($name); ?> in the catalog">
                        <?php if ($record['cover']) : ?><img src="<?php echo esc_url($record['cover']); ?>" alt="" loading="lazy" decoding="async" width="260" height="400"><?php else : ?><span class="tci-cover-placeholder"><span><?php echo esc_html($record['publisher'] ?: 'COLLECTION'); ?></span><strong><?php echo esc_html($record['title']); ?></strong><b>#<?php echo esc_html($record['issue'] ?: '—'); ?></b></span><?php endif; ?>
                        <?php if ($record['qty'] > 1) : ?><span class="tci-copy-badge"><?php echo (int) $record['qty']; ?> copies</span><?php endif; ?>
                    </a>
                    <div class="tci-item-info">
                        <p class="tci-publisher"><?php echo esc_html($record['publisher'] ?: 'Publisher not set'); ?></p>
                        <h3 id="tci-title-<?php echo (int) $id; ?>"><a href="<?php echo esc_url($record['catalog_url']); ?>"><?php echo esc_html($record['title']); ?> <span>#<?php echo esc_html($record['issue'] ?: '—'); ?></span></a></h3>
                        <p class="tci-volume">
                            <?php
                            if ($record['volume'] !== '') {
                                    echo 'Volume ' .
                                        esc_html(
                                            $record['volume']
                                        );
                                } else {
                                    echo 'Volume —';
                                }
                                if ($record['year'] !== '') {
                                    echo ' · ' .
                                        esc_html(
                                            $record['year']
                                        );
                                }
                                ?>
                        </p>
                    </div>
                    <dl class="tci-item-facts">
                        <div><dt>Quantity</dt><dd><?php echo (int) $record['qty']; ?></dd></div>
                        <div><dt>Condition</dt><dd><?php echo esc_html($record['condition'] ?: 'Not set'); ?></dd></div>
                        <div><dt>Price</dt><dd><?php echo $record['price'] === '' ? 'Not set' : esc_html($record['price']); ?></dd></div>
                        <div><dt>Location</dt><dd><?php echo esc_html($record['storage_location'] ?: 'Not filed'); ?></dd></div>
                    </dl>
                    <button type="button" class="tci-edit tci-button" aria-label="Edit <?php echo esc_attr($name); ?>">Edit inventory <span aria-hidden="true">↗</span></button>
                </article>
            </li>
            <?php
        }
            echo '</ul>';
        }
        return (string) ob_get_clean();
    }

    public function taxonomy_html(
        array $publishers,
        array $input = []
    ): string {
        $inventory_url = tcs_inventory_url();

        ob_start();
        ?>

    <section
        class="tci-series-index"
        aria-labelledby="tci-series-index-title"
    >
        <h3 id="tci-series-index-title">Organized by series</h3>
        <?php if (!$publishers) : ?>

            <div class="tci-empty">
                <h3>No organized series yet</h3>
                <p>
                    Add or refresh collection issues to organize
                    them by publisher and series.
                </p>
            </div>

        <?php else : ?>

            <div class="tci-publisher-groups">

                <?php foreach ($publishers as $publisher) : ?>

                    <details class="tci-publisher-group">

                        <summary>
                            <span class="tci-publisher-name">
                                <?php echo esc_html(
                                        $publisher['name']
                                    ); ?>
                            </span>

                            <span class="tci-count">
                                <?php
                                printf(
                                        esc_html(
                                            _n(
                                                '%s issue',
                                                '%s issues',
                                                $publisher['issue_count'],
                                                'comic-book-fetcher'
                                            )
                                        ),
                                        number_format_i18n(
                                            $publisher['issue_count']
                                        )
                                    );
                                    ?>
                            </span>
                        </summary>

                        <ul class="tci-series-list">

                            <?php
                            foreach (
                                    $publisher['series']
                                    as $series
                                ) :
                                    $series_url = add_query_arg(
                                        [
                                            'collection_publisher' =>
                                                $publisher['id'],
                                            'collection_series' =>
                                                $series['id'],
                                            'collection_view' =>
                                                'inventory',
                                            'collection_page' => 1,
                                            'collection_chart_type' => rawurlencode(
                                                tcs_inventory_text(
                                                    $input['collection_chart_type'] ?? ''
                                                )
                                            ),
                                            'collection_chart_label' => rawurlencode(
                                                tcs_inventory_text(
                                                    $input['collection_chart_label'] ?? ''
                                                )
                                            ),
                                            'collection_search' => rawurlencode(
                                                tcs_inventory_text(
                                                    $input['collection_search'] ?? ''
                                                )
                                            ),
                                        ],
                                        $inventory_url
                                    );
                                    ?>

                                <li>
                                    <a href="<?php
                                        echo esc_url($series_url);
                                                                                ?>">
                                        <span>
                                            <?php
                                            echo esc_html(
                                                    $series['name']
                                                );

                                                if (
                                                    !empty(
                                                        $series['volume']
                                                    )
                                                ) {
                                                    echo ' — Vol. ' .
                                                        esc_html(
                                                            $series['volume']
                                                        );
                                                }
                                                ?>
                                        </span>

                                        <span class="tci-count">
                                            <?php
                                            printf(
                                                    esc_html(
                                                        _n(
                                                            '%s issue',
                                                            '%s issues',
                                                            $series[
                                                                'issue_count'
                                                            ],
                                                            'comic-book-fetcher'
                                                        )
                                                    ),
                                                    number_format_i18n(
                                                        $series[
                                                            'issue_count'
                                                        ]
                                                    )
                                                );
                                                ?>
                                        </span>
                                    </a>
                                </li>

                            <?php endforeach; ?>

                        </ul>
                    </details>

                <?php endforeach; ?>

            </div>

        <?php endif; ?>
    </section>

    <?php
    return (string) ob_get_clean();
    }

    public function era_breakdown_html(int $user_id): string {
            
        $colors = [
            'Platinum'     => '#56B4E9',
            'Golden'       => '#E69F00',
            'Silver'       => '#009E73',
            'Bronze'       => '#D55E00',
            'Modern'       => '#0072B2',
            'Post-Modern'  => '#CC79A7',
            'Unknown year' => '#8A8A8A',
        ];

        $era_ranges = [
            'Platinum'    => 'Before 1938',
            'Golden'      => '1938–1956',
            'Silver'      => '1957–1970',
            'Bronze'      => '1971–1985',
            'Modern'      => '1986–2011',
            'Post-Modern' => '2012 onward',
        ];

        $counts = $this->repository->era_counts($user_id);

        return $this->pie_breakdown_html(
            $counts,
            $colors,
            $era_ranges,
            TCS_Collection_Chart_Links::urls($counts, 'era')
        );

    }

    private function pie_breakdown_html(
                array $counts,
                array $colors,
                array $era_ranges = [],
                array $links = []
        ): string {

        $total = array_sum($counts);
    
        if ($total === 0) {
            return '<p>Add comics to see your collection by era.</p>';
        }
        
        $stops = [];
        $legend = '';
        $running = 0;
    
        foreach ($colors as $era => $color) {
            $count = $counts[$era] ?? 0;
    
            if ($count === 0) {
                continue;
            }
    
            $start = 100 * $running / $total;
            $running += $count;
            $end = 100 * $running / $total;
            $stops[] = sprintf('%s %.6F%% %.6F%%', $color, $start, $end);
    
            $percentage = number_format_i18n(100 * $count / $total, 1);
            $name = esc_html($era);

            if (isset($links[$era])) {
                $name = '<a class="tci-chart-link" href="'
                    . esc_url($links[$era])
                    . '">'
                    . $name
                    . '</a>';
            }

            $range = $era_ranges[$era] ?? '';

            $legend .= '<li><span class="tci-era-swatch" aria-hidden="true" style="background-color: '
                . esc_attr($color) . '"></span> ' . $name
                . ' <strong>' . esc_html(number_format_i18n($count)) . '</strong>'
                . ' <span>(' . esc_html($percentage) . '%)</span>';
            
            if ($range !== '') {
                $legend .= '<small class="tci-era-range">' . esc_html($range) . '</small>';
            }
            
            $legend .= '</li>';
        }
    
        return '<div class="tci-era-layout"><div class="tci-era-pie" aria-hidden="true" style="--tci-era-fill: '
            . esc_attr(implode(', ', $stops)) . '"></div><ul class="tci-era-legend">'
            . $legend . '</ul></div>';
    }

    private function creator_role_breakdown_html(string $role, array $counts): string {
        $visible = array_slice($counts, 0, 10, true);
        $links = [];
        $role_label = ucwords($role);
    
        foreach ($visible as $name => $count) {
            $label = $role_label . ': ' . $name;
            $urls = TCS_Collection_Chart_Links::urls([$label => $count], 'creator_role');
            $links[$name] = $urls[$label];
        }
    
        $remaining = array_sum($counts) - array_sum($visible);
    
        if ($remaining > 0) {
            $other_label = 'Other creators';
            while (array_key_exists($other_label, $counts)) {
                $other_label .= ' (combined)';
            }
    
            $visible[$other_label] = $remaining;
        }
    
        $palette = [
            '#0072B2', '#E69F00', '#009E73', '#D55E00',
            '#CC79A7', '#56B4E9', '#8A8A8A',
        ];
    
        $colors = [];
    
        foreach (array_keys($visible) as $index => $name) {
            $colors[$name] = $palette[$index % count($palette)];
        }
    
        return $this->pie_breakdown_html($visible, $colors, [], $links);
    }

    private function taxonomy_breakdown_html(int $user_id, string $taxonomy): string {
        if ($taxonomy === 'creators') {
            $counts = $this->repository->creator_credit_counts($user_id);
        
            if (!$counts) {
                return '<p>No creator credits have been saved for your collection entries yet.</p>';
            }
        } else {
            $counts = $taxonomy === 'comic_genre'
                ? $this->repository->genre_assignment_counts($user_id)
                : $this->repository->taxonomy_entry_counts($user_id, $taxonomy);
        }

        if ($taxonomy === 'comic_genre' && !$counts) {
            return '<p>No genres have been assigned to your collection entries yet.</p>';
        }
        $total = array_sum($counts);
        $minimum_share = $taxonomy === 'creators' ? 0.006 : 0.017;
        
        $visible = in_array($taxonomy, ['comic_series', 'comic_genre', 'creators'], true)
            ? array_filter(
                $counts,
                static fn ($count) => $total > 0 && $count / $total >= $minimum_share
            )
            : array_slice($counts, 0, 6, true);
        
        if ($taxonomy === 'creators') {
                $visible = array_slice($counts, 0, 10, true) + $visible;
        }


        $links = TCS_Collection_Chart_Links::urls(
            $visible,
            $taxonomy
        );
        
        $remaining = $total - array_sum($visible);
        
        if ($remaining > 0) {
            $other_labels = [
                'comic_genre' => 'Other genre assignments',
                'creators'   => 'Other creator credits',
            ];
            
            $other_label = $other_labels[$taxonomy] ?? 'Other entries';
        
            $visible[$other_label] = ($visible[$other_label] ?? 0) + $remaining;
        }
    
        $palette = [
            '#0072B2', '#E69F00', '#009E73', '#D55E00',
            '#CC79A7', '#56B4E9', '#8A8A8A',
        ];
    
        $colors = [];
    
        foreach (array_keys($visible) as $index => $label) {
            $colors[$label] = $palette[$index % count($palette)];
        }
    
        return $this->pie_breakdown_html(
            $visible,
            $colors,
            [],
            $links
        );
    }

    private function collection_value_html(int $user_id): string {
        $value = $this->repository->collection_value($user_id);

        if (is_wp_error($value)) {
            return '<p class="tci-value-empty" role="status">Collection value is temporarily unavailable.</p>';
        }

        $snapshots = $this->repository->collection_value_history($user_id);
        $history = [];
        $previous = null;

        foreach ($snapshots as $date => $snapshot) {
            // Preserve stored history while hiding repeated legacy values.
            if ($snapshot['source'] === 'legacy' && $previous === $snapshot['cents']) {
                continue;
            }

            $history[$date] = (int) $snapshot['cents'];
            $previous = $snapshot['cents'];
        }

        $money = static fn (int $cents): string => '$' . number_format_i18n($cents / 100, 2);
        $change_text = static fn (int $cents): string => ($cents > 0 ? '+' : ($cents < 0 ? '−' : ''))
            . $money(abs($cents));
        $change_class = static fn (int $cents): string => $cents > 0
            ? 'tci-value-positive'
            : ($cents < 0 ? 'tci-value-negative' : '');
        $dates = array_keys($history);
        $first_date = $dates[0] ?? '';
        $last_date = $dates ? end($dates) : '';
        $has_history = count($history) >= 2;
        $period_change = $has_history ? $history[$last_date] - $history[$first_date] : 0;
        $coverage = $value['entries'] > 0
            ? min(100, max(0, (int) round(100 * $value['priced'] / $value['entries'])))
            : 0;
        $current_value = !$value['priced'] && $value['entries'] > 0
            ? 'Not priced'
            : $money((int) $value['cents']);

        $html = '<dl class="tci-value-summary">'
            . '<div class="tci-value-stat tci-value-stat-primary">'
            . '<dt>Estimated collection value</dt>'
            . '<dd class="tci-value-amount">' . esc_html($current_value) . '</dd>'
            . '<dd class="tci-value-hint">Based on saved prices</dd></div>'
            . '<div class="tci-value-stat"><dt>Pricing coverage</dt>'
            . '<dd class="tci-value-stat-number">' . esc_html(number_format_i18n($value['priced']))
            . ' <span>of ' . esc_html(number_format_i18n($value['entries'])) . '</span></dd>'
            . '<dd class="tci-value-hint">' . esc_html($coverage . '% of entries priced') . '</dd></div>'
            . '<div class="tci-value-stat"><dt>Change over recorded history</dt>'
            . '<dd class="tci-value-stat-number ' . esc_attr($change_class($period_change)) . '">'
            . esc_html($has_history ? $change_text($period_change) : '—') . '</dd>'
            . '<dd class="tci-value-hint">'
            . esc_html($has_history ? $first_date . ' – ' . $last_date : 'Awaiting more snapshots')
            . '</dd></div></dl>';

        if (!$history) {
            return $html . '<p class="tci-value-empty">Valuation history will appear after qualifying collection or price updates.</p>';
        }

        $source_labels = [
            'legacy'              => 'Historical snapshot',
            'collection_import'   => 'Collection import',
            'pricecharting_update' => 'Market price update',
            'item_added'          => 'Comic added',
            'item_removed'        => 'Comic removed',
            'inventory_update'    => 'Inventory update',
            'initial_valuation'   => 'Initial valuation',
        ];
        $rows = [];
        $previous_cents = null;

        foreach ($history as $date => $cents) {
            $change = $previous_cents === null ? null : $cents - $previous_cents;

            $rows[] = '<tr><th scope="row"><time datetime="' . esc_attr($date) . '">'
                . esc_html($date) . '</time></th>'
                . '<td class="tci-value-numeric">' . esc_html($money($cents)) . '</td>'
                . '<td class="tci-value-numeric ' . esc_attr($change === null ? '' : $change_class($change)) . '">'
                . esc_html($change === null ? '—' : $change_text($change)) . '</td>'
                . '<td>' . esc_html($source_labels[$snapshots[$date]['source']] ?? 'Update') . '</td></tr>';

            $previous_cents = $cents;
        }

        if ($has_history) {
            $first = strtotime($first_date . ' UTC');
            $last = strtotime($last_date . ' UTC');

            // Use a padded, rounded axis so modest price changes remain visible.
            // Keep the range non-negative and avoid a zero-height plot for flat history.
            $minimum = min($history);
            $maximum = max($history);
            $padding = max(100, ($maximum - $minimum) * .12, $maximum * .005);
            $low = max(0, $minimum - $padding);
            $high = $maximum + $padding;
            $raw_step = max(1, ($high - $low) / 4);
            $magnitude = pow(10, floor(log10($raw_step)));
            $step = $magnitude * 10;

            foreach ([1, 2, 2.5, 5, 10] as $multiple) {
                if ($raw_step <= $multiple * $magnitude) {
                    $step = $multiple * $magnitude;
                    break;
                }
            }

            $axis_min = max(0, floor($low / $step) * $step);
            $axis_max = ceil($high / $step) * $step;
            $axis_range = max(1, $axis_max - $axis_min);
            $left = 115;
            $right = 936;
            $top = 20;
            $bottom = 238;
            $points = [];
            $markers = [];
            $grid = '';

            for ($tick = $axis_min; $tick <= $axis_max + $step / 100; $tick += $step) {
                $y = $bottom - ($bottom - $top) * ($tick - $axis_min) / $axis_range;
                $grid .= sprintf('<line x1="%d" y1="%.2F" x2="%d" y2="%.2F" class="tci-value-gridline"/>',
                    $left, $y, $right, $y);
                $grid .= sprintf('<text x="%d" y="%.2F" text-anchor="end" dominant-baseline="middle">%s</text>',
                    $left - 12, $y, esc_html($money((int) round($tick))));
            }

            foreach ($history as $date => $cents) {
                $x = $left + ($right - $left) * (strtotime($date . ' UTC') - $first) / max(1, $last - $first);
                $y = $bottom - ($bottom - $top) * ($cents - $axis_min) / $axis_range;
                $points[] = sprintf('%.2F,%.2F', $x, $y);

                if (count($history) <= 60 || $date === $first_date || $date === $last_date) {
                    $markers[] = sprintf('<circle cx="%.2F" cy="%.2F" r="3.5" class="tci-value-point"/>', $x, $y);
                }
            }

            $area = $left . ',' . $bottom . ' ' . implode(' ', $points) . ' ' . $right . ',' . $bottom;
            $html .= '<div class="tci-value-trend">'
                . '<div class="tci-value-trend-heading"><h3>Value over time</h3>'
                . '<p>Recorded valuations · USD</p></div>'
                . '<div class="tci-value-plot-scroll" role="region" aria-label="Collection value chart" tabindex="0">'
                . '<svg class="tci-value-plot" viewBox="0 0 960 280" aria-hidden="true" focusable="false">'
                . '<g class="tci-value-axis">' . $grid
                . '<text x="' . $left . '" y="267">' . esc_html($first_date) . '</text>'
                . '<text x="' . $right . '" y="267" text-anchor="end">' . esc_html($last_date) . '</text></g>'
                . '<polygon class="tci-value-area" points="' . esc_attr($area) . '"/>'
                . '<polyline class="tci-value-line" points="' . esc_attr(implode(' ', $points)) . '"/>'
                . implode('', $markers) . '</svg></div>'
                . '<p class="tci-value-hint">Vertical scale follows the recorded range, rather than always starting at zero.</p></div>';
        } else {
            $html .= '<p class="tci-value-empty">Additional valuation history will appear after qualifying collection or price updates.</p>';
        }

        return $html
            . '<details class="tci-value-history"><summary><span>Valuation history</span>'
            . '<span class="tci-value-history-count">'
            . esc_html(sprintf(_n('%s snapshot', '%s snapshots', count($history), 'comic-books-fetcher'), number_format_i18n(count($history))))
            . '</span></summary>'
            . '<div class="tci-value-table-scroll" role="region" aria-label="Recorded valuations" tabindex="0">'
            . '<table class="tci-value-table"><caption class="screen-reader-text">Recorded collection valuations, newest first, with change from the preceding snapshot.</caption>'
            . '<thead><tr><th scope="col">Date</th><th scope="col" class="tci-value-numeric">Saved value</th>'
            . '<th scope="col" class="tci-value-numeric">Change</th><th scope="col">Event</th></tr></thead>'
            . '<tbody>' . implode('', array_reverse($rows)) . '</tbody></table></div></details>';
    }

    public function collection_usage_html(int $user_id): string {
        if ($user_id <= 0 || tcs_user_has_premium($user_id)) {
            return '';
        }
    
        $issue_count = tcs_count_collection_issues($user_id);
    
        if (is_wp_error($issue_count)) {
            return '<p class="tci-usage-panel" role="status">'
                . esc_html__('Collection usage is temporarily unavailable.', 'comic-books-fetcher')
                . '</p>';
        }
    
        $limit = TCS_FREE_COLLECTION_LIMIT;
        $at_limit = $issue_count >= $limit;
        $count_label = sprintf(
            _n('%s issue saved', '%s issues saved', $issue_count, 'comic-books-fetcher'),
            number_format_i18n($issue_count)
        );
        if ($issue_count > $limit) {
            $detail = sprintf(
                __('Your first %1$s issues are accessible. The other %2$s are saved and unlock with Premium.', 'comic-books-fetcher'),
                number_format_i18n($limit),
                number_format_i18n($issue_count - $limit)
            );
        } elseif ($at_limit) {
            $detail = __('Your collection is full. Remove an issue or upgrade to add more.', 'comic-books-fetcher');
        } else {
            $detail = sprintf(__('Your Free plan includes up to %s distinct issues.', 'comic-books-fetcher'), number_format_i18n($limit));
        }
        ob_start();
        ?>
        <section class="tci-usage-panel" aria-label="<?php esc_attr_e('Collection plan', 'comic-books-fetcher'); ?>">
            <div class="tci-usage-copy">
                <p class="tci-usage-plan"><?php esc_html_e('Free plan', 'comic-books-fetcher'); ?></p>
                <h2 class="tci-usage-count"><?php echo esc_html($count_label); ?></h2>
                <p><?php echo esc_html($detail); ?></p>
            </div>
            <div class="tci-usage-actions">
                <a class="tci-button tci-button-primary"
                    href="<?php echo esc_url(home_url('/comic-database/')); ?>">
                    <span aria-hidden="true">＋</span>
                    <?php esc_html_e('Add comics', 'comic-books-fetcher'); ?>
                </a>
                <a class="tci-button<?php if ($at_limit) echo ' tci-button-primary'; ?>"
                   href="<?php echo esc_url(home_url('/membership/')); ?>"><?php esc_html_e('View Premium plans', 'comic-books-fetcher'); ?></a>
            </div>
        </section>
        <?php

        return (string) ob_get_clean();
    }

    public function render_app(): void {
        $inventory_url = tcs_inventory_url();

        if (!is_user_logged_in()) {
            echo '<div class="tci-empty"><h1>My collection</h1><p>Sign in to view and manage your comics.</p><a class="tci-button tci-button-primary" href="' . esc_url(wp_login_url($inventory_url)) . '">Sign in</a></div>';
            return;
        }
        $user_id = get_current_user_id();
        $has_premium = tcs_user_has_premium($user_id);
        $input = wp_unslash($_GET);
        $show_charts = ($input['collection_view'] ?? '') === 'charts';
        $charts_url = add_query_arg('collection_view', 'charts', $inventory_url);
        $plans_url = home_url('/membership/');
        ?>

        <nav class="tci-section-nav" aria-label="My Collection sections">
            <a href="<?php echo esc_url($inventory_url); ?>"<?php if (!$show_charts) echo ' aria-current="page"'; ?>>Collection</a>
            <a href="<?php echo esc_url($charts_url); ?>"<?php if ($show_charts) echo ' aria-current="page"'; ?>>Charts</a>
            <a href="<?php echo esc_url(home_url('/manage-membership/')); ?>">
                Manage Membership
            </a>
        </nav>  

        <?php $locked = TCS_Collection_Access::locked($user_id); ?>
        <?php if (is_wp_error($locked)) : ?>
            <p role="alert">Your collection could not be loaded. Please refresh and try again.</p>
            <?php return; ?>
        <?php elseif ($locked && $show_charts) : ?>
            <p>Your Free plan shows the first <?php echo (int) TCS_FREE_COLLECTION_LIMIT; ?> distinct issues you added.
                Your remaining issues are saved and will be available again with Premium.</p>
        <?php endif; ?>

        <?php if ($show_charts) : ?>
            <div class="tci-charts">
                <?php if ($has_premium) : ?>
                    <?php $value_html = $this->collection_value_html($user_id); ?>
                    <?php if ($value_html !== '') : ?>
                        <section class="tci-era-breakdown tci-chart-wide tci-chart-value" aria-labelledby="tci-value-heading">
                            <h2 id="tci-value-heading">Collection value</h2>
                            <?php echo $value_html; ?>
                        </section>
                    <?php endif; ?>
                <?php endif; ?>

                <section class="tci-era-breakdown" aria-labelledby="tci-era-heading">
                    <h2 id="tci-era-heading">Collection by era</h2>
                    <p>Based on publication years in your accessible collection. Each entry counts once.</p>
                    <?php echo $this->era_breakdown_html($user_id); ?>
                </section>

                <?php if ($has_premium) : ?>
                    <?php foreach ([
                        'publisher'    => 'Collection by publisher',
                        'comic_series' => 'Most collected series',
                        'comic_genre'  => 'Most collected genres',
                    ] as $taxonomy => $heading) : ?>
                        <section class="tci-era-breakdown" aria-labelledby="tci-chart-<?php echo esc_attr($taxonomy); ?>">
                            <h2 id="tci-chart-<?php echo esc_attr($taxonomy); ?>">
                                <?php echo esc_html($heading); ?>
                            </h2>

                            <?php if ($taxonomy === 'comic_genre') : ?>
                                <p>Percentages show the share of all genre assignments. A comic can contribute to more than one genre.</p>
                            <?php else : ?>
                                <p>Each collection entry counts once.</p>
                            <?php endif; ?>

                            <?php echo $this->taxonomy_breakdown_html($user_id, $taxonomy); ?>
                        </section>
                    <?php endforeach; ?>

                    <?php
                    $creator_roles = $this->repository->creator_role_counts($user_id);
                    $role_headings = [
                        'writer'   => 'Most collected writers',
                        'penciler' => 'Most collected pencilers',
                        'inker'    => 'Most collected inkers',
                        'colorist' => 'Most collected colorists',
                        'letterer' => 'Most collected letterers',
                        'editor'   => 'Most collected editors',
                    ];
                    $chart_index = 0;

                    foreach ($creator_roles as $role => $counts) :
                        $heading_id = 'tci-creator-role-' . ++$chart_index;
                        $heading = $role_headings[$role] ?? 'Creator credits: ' . ucwords($role);
                        ?>
                        <section class="tci-era-breakdown" aria-labelledby="<?php echo esc_attr($heading_id); ?>">
                            <h2 id="<?php echo esc_attr($heading_id); ?>"><?php echo esc_html($heading); ?></h2>
                            <p>Each creator counts once per comic for this role.</p>
                            <?php echo $this->creator_role_breakdown_html($role, $counts); ?>
                        </section>
                    <?php endforeach; ?>
                <?php else : ?>
                    <section class="tci-era-breakdown" aria-labelledby="tci-premium-charts-heading">
                        <h2 id="tci-premium-charts-heading">Advanced charts</h2>
                        <p>Premium includes charts for collection value, publishers, series, genres, and creators.</p>
                        <a class="tci-button tci-button-primary" href="<?php echo esc_url($plans_url); ?>">View plans</a>
                    </section>
                <?php endif; ?>
            </div>
            <?php
            return;
        endif;

        if (!$has_premium && TCS_Collection_Chart_Links::requires_premium($input)) {
            ?>
            <div class="tci-empty">
                <h2>This chart requires Premium</h2>
                <a class="tci-button" href="<?php echo esc_url($charts_url); ?>">Back to Charts</a>
            </div>
            <?php
            return;
        }

        $results = $this->repository->results($input);
        $publisher_id = absint(
            tcs_inventory_text(
                $input['collection_publisher'] ?? 0
            )
        );

        $overview = $this->repository->overview(
            get_current_user_id(),
            $publisher_id
        );

        $series_term_id = absint(
            tcs_inventory_text(
                $input['collection_series'] ?? 0
            )
        );

        $taxonomy_tree = $this->repository->taxonomy_tree(
            get_current_user_id(),
            $publisher_id,
            $series_term_id,
            TCS_Collection_Chart_Links::index_ids($input)
        );

        $taxonomy_html = $this->taxonomy_html(
            $taxonomy_tree,
            $input
        );
        include COMICBOOKS_PLUGIN_DIR . 'templates/collection-inventory.php';
    }

}
