<?php
/**
 * Events loop: upcoming TrackOps events on any page, laid out with the site's own blocks.
 *
 * Works like core's Query Loop. The "TrackOps events loop" block repeats the blocks inside it once
 * per event, and those blocks show the event through block bindings: a Paragraph, Heading, Image
 * or Button connected to the "TrackOps event" source (Attributes panel in the editor) takes its
 * text or URL from the current event. So an event card uses the theme's own blocks and block
 * styles (an Eyebrow paragraph, an Event card group) rather than a fixed design.
 *
 *   <!-- wp:paragraph {"metadata":{"bindings":{"content":{"source":"trackops/event","args":{"key":"when"}}}}} -->
 *
 * Keys: see TRACKOPS_EVENT_FIELDS. A bound block with nothing to show (no tag, no image) is left out.
 *
 * With "search" on (for a theme's search results template) the loop shows only events matching the
 * site search (?s=), once each, with a "See all" link to the events listing searched for the same
 * words when there are more. With no search or no match it renders nothing, and so does a Group
 * with the class "trackops-hide-if-no-events" around it (a heading above the loop goes too).
 *
 * "Show only" and "Leave out" pick events by their TrackOps categories (keys such as "dining"), so a
 * page can list just one kind of event. "Search box" puts a search above the loop that narrows it,
 * through ?q= on the same page.
 */

defined('ABSPATH') || exit;

/** Event fields a block can be bound to: key => label. Values come from trackops_event_fields(). */
const TRACKOPS_EVENT_FIELDS = [
    'title' => 'Name, linked to its page',
    'name' => 'Name',
    'when' => 'Dates',
    'also' => 'Other dates',
    'summary' => 'Summary',
    'tag' => 'Tag',
    'soon' => 'Ticket status',
    'image' => 'Image (16:9 crop)',
    'banner' => 'Banner (3:1 crop)',
    'url' => 'Event page address',
];

add_action('init', function () {
    [$js, $ver] = trackops_asset('modules/events/assets/blocks.js');
    wp_register_script('trackops-event-blocks', $js, ['wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element', 'wp-data', 'wp-api-fetch', 'wp-server-side-render'], $ver, true);
    wp_add_inline_script('trackops-event-blocks', 'window.trackopsEventFields = ' . wp_json_encode(TRACKOPS_EVENT_FIELDS) . ';', 'before');
    [$css, $cssVer] = trackops_asset('modules/events/assets/loop.css');
    wp_register_style('trackops-events-loop', $css, [], $cssVer);

    register_block_bindings_source('trackops/event', [
        'label' => 'TrackOps event',
        'uses_context' => ['trackops/event'],
        'get_value_callback' => function (array $args, WP_Block $block) {
            $event = $block->context['trackops/event'] ?? null;

            return is_array($event) ? ($event[$args['key'] ?? ''] ?? null) : null;
        },
    ]);

    register_block_type(__DIR__ . '/blocks/events-loop', ['render_callback' => 'trackops_render_events_loop']);
});

/**
 * The loop's entries: upcoming events, soonest first, as the fields bindings read.
 *
 * @param int $count How many to show, up to 24; 0 shows them all.
 * @param array{q?: string, only?: string[], exclude?: string[]} $filter
 */
function trackops_events_loop_entries(int $count, bool $each, array $filter = [], ?int &$total = null): array
{
    return array_map(fn ($entry) => trackops_event_fields(...$entry), trackops_events_loop_runs($count, $each, $filter, $total));
}

/** The same entries as [event, run of days], as the listing's own markup (and the preset designs) take them. */
function trackops_events_loop_runs(int $count, bool $each, array $filter = [], ?int &$total = null): array
{
    $total = 0;
    $r = trackops_api_get('ticketing/events');
    if ($r['status'] !== 200) {
        return [];
    }
    $events = trackops_events_in_categories($r['body']['events'] ?? [], $filter['only'] ?? [], $filter['exclude'] ?? []);
    $events = trackops_events_matching($events, ['q' => $filter['q'] ?? '', 'from' => '', 'to' => '']);
    $all = trackops_event_entries($events, $each);
    $total = count($all);
    return $count === 0 ? $all : array_slice($all, 0, max(1, min(24, $count)));
}

/**
 * A chip's dates, shorter than trackops_event_dates(): "Wed 23 – Thu 24 Dec" for a run of days, with the year only
 * when none of the run is in this year ("Sat 26 Dec – Fri 1 Jan" over New Year). Dates that aren't one run read as
 * they do everywhere else.
 */
function trackops_events_chip_when(array $run): string
{
    $tz = wp_timezone();
    $first = DateTimeImmutable::createFromFormat('!Y-m-d', (string) reset($run), $tz);
    $last = DateTimeImmutable::createFromFormat('!Y-m-d', (string) end($run), $tz);
    if (! $first || ! $last || (int) $first->diff($last)->days !== count($run) - 1) {
        return trackops_event_dates($run)[0];
    }

    $years = [$first->format('Y'), $last->format('Y')];
    $showYear = ! in_array(wp_date('Y'), $years, true);
    $f = fn (DateTimeImmutable $d, string $fmt) => wp_date($fmt, $d->getTimestamp(), $tz);
    $end = $f($last, $showYear ? 'D j M Y' : 'D j M');
    if (count($run) === 1) {
        return $end;
    }
    $start = match (true) {
        $first->format('Y-m') === $last->format('Y-m') => 'D j',
        $showYear && $years[0] !== $years[1] => 'D j M Y',
        default => 'D j M',
    };

    return $f($first, $start) . ' – ' . $end;
}

/**
 * One event in the "Strip" design: a small chip lightly tinted with the event's colour, which also runs down its left
 * as a solid stripe. The name comes first, then the dates in plain words, with the picture filling the right-hand end.
 * data-dates carries its days (Y-m-d), for a site's own script to mark an event that's on today: the page may be cached.
 */
function trackops_events_chip(array $e, array $run): string
{
    $f = trackops_event_fields($e, $run);

    return sprintf(
        '<li class="trackops-ev-chip" data-dates="%s" style="--trackops-c:%s">'
        . '<div class="trackops-ev-chip-body"><h3><a href="%s">%s</a></h3><p class="trackops-ev-chip-when">%s</p>%s</div>%s</li>',
        esc_attr(implode(' ', $run)),
        esc_attr($f['color'] ?: 'var(--trackops-secondary)'),
        esc_url($f['url']),
        $f['name'],
        esc_html(trackops_events_chip_when($run)),
        $f['also'] !== '' ? '<p class="trackops-ev-also">' . $f['also'] . '</p>' : '',
        $f['image'] !== '' ? '<div class="trackops-ev-chip-media"><img src="' . esc_url($f['image']) . '" alt="" loading="lazy" decoding="async"></div>' : ''
    );
}

/**
 * The loop in one of its preset designs: "strip" (trackops_events_chip) or "grid" (the events listing's own cards).
 * Wrapped as the listing is, so the branding profile and Settings → TrackOps → Layout dress it too. The blocks
 * inside the loop aren't used.
 */
function trackops_events_loop_preset(string $design, array $runs): string
{
    $items = implode('', array_map(fn ($entry) => $design === 'grid' ? trackops_events_item(...$entry) : trackops_events_chip(...$entry), $runs));

    return sprintf(
        '<div %s data-view="%s"><div class="trackops-ev-items"><ul>%s</ul></div></div>',
        get_block_wrapper_attributes(['class' => 'trackops-events trackops-events-list trackops-events-preset trackops-events-' . $design]),
        esc_attr($design),
        $items
    );
}

/** Events in any of $only (all of them when it's empty) and in none of $exclude. */
function trackops_events_in_categories(array $events, array $only, array $exclude): array
{
    return array_values(array_filter($events, function ($e) use ($only, $exclude) {
        $categories = array_filter((array) ($e['categories'] ?? []), 'is_string');

        return (! $only || array_intersect($only, $categories)) && ! array_intersect($exclude, $categories);
    }));
}

/** Category keys from a block attribute or a comma list. */
function trackops_category_keys($value): array
{
    $keys = is_array($value) ? $value : explode(',', (string) $value);

    return array_values(array_filter(array_map(fn ($k) => sanitize_key((string) $k), $keys)));
}

/** Every category TrackOps can file an event under, as [key, label] pairs, for the editor. */
function trackops_event_categories(): array
{
    $r = trackops_api_get('ticketing/events');
    $out = [];
    foreach ($r['status'] === 200 ? (array) ($r['body']['categories'] ?? []) : [] as $c) {
        if (is_array($c) && ! empty($c['key']) && ! empty($c['label'])) {
            $out[] = ['key' => (string) $c['key'], 'label' => (string) $c['label']];
        }
    }

    return $out;
}

/**
 * The loop's search box: core's Search block markup, so it takes the theme's search styling. A
 * plain GET form back to the same page; "Clear search" drops the words again. The page's other
 * query args ride along as hidden fields, since a GET form replaces the whole query string (with
 * plain permalinks, ?page_id= is the page itself). Every search-box loop on a page reads the same
 * ?q=, so a page wants only one.
 */
function trackops_events_loop_search(array $attrs, string $q, bool $found): string
{
    wp_enqueue_style('wp-block-search');
    $id = wp_unique_id('trackops-loop-search-');
    $keep = '';
    foreach ($_GET as $name => $value) {
        if ($name !== 'q' && is_string($value)) {
            $keep .= sprintf('<input type="hidden" name="%s" value="%s">', esc_attr($name), esc_attr(sanitize_text_field(wp_unslash($value))));
        }
    }
    $align = in_array($attrs['align'] ?? '', ['wide', 'full'], true) ? ' align' . $attrs['align'] : '';
    $status = $q === '' ? '' : sprintf(
        '<p class="trackops-events-loop-status" role="status">%s <a href="%s">Clear search</a></p>',
        esc_html(sprintf($found ? 'Events matching “%s”.' : 'No events match “%s”.', $q)),
        esc_url(remove_query_arg('q'))
    );

    return sprintf(
        '<div class="trackops-events-loop-search%1$s">'
        . '<form role="search" method="get" class="wp-block-search wp-block-search__button-outside wp-block-search__text-button">'
        . '<label class="wp-block-search__label screen-reader-text" for="%2$s">Search events</label>'
        . '<div class="wp-block-search__inside-wrapper">'
        . '<input class="wp-block-search__input" id="%2$s" type="search" name="q" value="%3$s" placeholder="Search events" autocomplete="off">'
        . '<button class="wp-block-search__button wp-element-button" type="submit">Search</button>'
        . '</div>%5$s</form>%4$s</div>',
        esc_attr($align),
        esc_attr($id),
        esc_attr($q),
        $status,
        $keep
    );
}

function trackops_render_events_loop(array $attrs, string $content, WP_Block $block): string
{
    $search = ! empty($attrs['search']);
    $searchBox = ! $search && ! empty($attrs['searchBox']);
    if ($search) {
        $q = trim(mb_substr((string) get_query_var('s'), 0, 100));
        if ($q === '') {
            return '';
        }
    } else {
        $q = $searchBox && isset($_GET['q']) ? trim(mb_substr(sanitize_text_field(wp_unslash($_GET['q'])), 0, 100)) : '';
    }
    // A site search lists each matching event once (at its next date), as the events listing's count does,
    // and ignores categories: its "See all" link opens the listing, which doesn't filter by them.
    // A search-box search shows every match, as nothing else links to the rest.
    $count = $searchBox && $q !== '' ? 0 : max(1, (int) ($attrs['count'] ?? 3));
    $runs = trackops_events_loop_runs($count, ! $search && ($attrs['repeat'] ?? 'once') === 'each', [
        'q' => $q,
        'only' => $search ? [] : trackops_category_keys($attrs['categories'] ?? []),
        'exclude' => $search ? [] : trackops_category_keys($attrs['excludeCategories'] ?? []),
    ], $total);
    $design = in_array($attrs['design'] ?? '', ['strip', 'grid'], true) ? $attrs['design'] : 'blocks';
    $entries = $design === 'blocks' ? array_map(fn ($entry) => trackops_event_fields(...$entry), $runs) : $runs;

    if (! $entries && $search) {
        return '';
    }
    // The box shows whenever there are events to search, and stays after a search that found none.
    $box = $searchBox && ($entries || $q !== '') ? trackops_events_loop_search($attrs, $q, (bool) $entries) : '';
    if (! $entries && $q !== '') {
        return $box;
    }
    if (! $entries) {
        $empty = trim((string) ($attrs['emptyText'] ?? ''));

        return $empty === '' ? '' : '<p ' . get_block_wrapper_attributes(['class' => 'is-empty']) . '>' . esc_html($empty) . '</p>';
    }

    if ($design !== 'blocks') {
        $html = $box . trackops_events_loop_preset($design, $entries);
    } else {
        $html = $box . trackops_events_loop_blocks($entries, $block);
    }
    if ($search && $total > count($entries)) {
        $html .= sprintf(
            '<p class="trackops-events-loop-more"><a href="%s">%s</a></p>',
            esc_url(trackops_events_list_url(['q' => $q])),
            esc_html(sprintf('See all %d events matching “%s”', $total, $q))
        );
    }

    return $html;
}

/** The loop in its own design: the blocks inside it, once per event. */
function trackops_events_loop_blocks(array $entries, WP_Block $block): string
{
    // As core's Post Template does: render the inner blocks through a null wrapper, so each one goes
    // through the full block pipeline (render_block_data and friends). Rendering them one by one
    // skips that, and theme.json block style variations (an "Event card" group) lose their styles.
    $template = $block->parsed_block;
    $template['blockName'] = 'core/null';
    $context = ['postId' => get_the_ID(), 'postType' => get_post_type()];
    $items = '';
    foreach ($entries as $fields) {
        $inner = (new WP_Block($template, $context + ['trackops/event' => $fields]))->render(['dynamic' => false]);
        // The event's Name link stretches over the whole event (loop.css). With no Name link, its Button does.
        if (! str_contains($inner, 'trackops-ev-link')) {
            $tags = new WP_HTML_Tag_Processor($inner);
            if ($tags->next_tag(['tag_name' => 'a', 'class_name' => 'trackops-ev-button'])) {
                $tags->add_class('trackops-ev-link');
                $inner = $tags->get_updated_html();
            }
        }
        $items .= sprintf('<li class="wp-block-trackops-event"%s>%s</li>', $fields['color'] ? ' style="--trackops-event-color:' . esc_attr($fields['color']) . '"' : '', $inner);
    }

    return '<ul ' . get_block_wrapper_attributes() . '>' . $items . '</ul>';
}

// A Group with the class "trackops-hide-if-no-events" is left out when no event loop inside it shows events.
// A search box that found nothing keeps it, so the visitor can search again.
add_filter('render_block_core/group', function ($html, $parsed) {
    if (! str_contains($parsed['attrs']['className'] ?? '', 'trackops-hide-if-no-events')) {
        return $html;
    }

    $shown = ['<li class="wp-block-trackops-event"', '<li class="trackops-ev-item"', '<li class="trackops-ev-chip"', 'trackops-events-loop-search'];

    return array_filter($shown, fn ($marker) => str_contains($html, $marker)) ? $html : '';
}, 10, 2);

// A block bound to an event field that the event doesn't have (no tag, no image) is left out, not shown empty.
// A Button linking to the event's page is marked, so the loop can make it the event's link when it has no Name link.
add_filter('render_block', function ($html, $parsed, $instance) {
    $bindings = $parsed['attrs']['metadata']['bindings'] ?? null;
    if (! is_array($bindings) || ! $instance instanceof WP_Block) {
        return $html;
    }
    foreach ($bindings as $attr => $binding) {
        if (($binding['source'] ?? '') !== 'trackops/event' || ! in_array($attr, ['content', 'url', 'text'], true)) {
            continue;
        }
        $event = $instance->context['trackops/event'] ?? null;
        if (! is_array($event) || (string) ($event[$binding['args']['key'] ?? ''] ?? '') === '') {
            return '';
        }
    }

    $url = $bindings['url'] ?? [];
    if (($parsed['blockName'] ?? '') === 'core/button' && ($url['source'] ?? '') === 'trackops/event' && ($url['args']['key'] ?? '') === 'url') {
        $tags = new WP_HTML_Tag_Processor($html);
        if ($tags->next_tag('a')) {
            $tags->add_class('trackops-ev-button');
            $html = $tags->get_updated_html();
        }
    }

    return $html;
}, 10, 3);

// The editor's preview of the loop: the same entries, read through the plugin's cached API copy, and the
// categories its "Show only" and "Leave out" settings offer.
add_action('rest_api_init', function () {
    register_rest_route('trackops/v1', '/events-loop', [
        'methods' => 'GET',
        'permission_callback' => fn () => current_user_can('edit_posts'),
        'args' => [
            'count' => ['type' => 'integer', 'default' => 3],
            'repeat' => ['type' => 'string', 'enum' => ['once', 'each'], 'default' => 'once'],
            'only' => ['type' => 'string', 'default' => ''],
            'exclude' => ['type' => 'string', 'default' => ''],
        ],
        'callback' => fn (WP_REST_Request $req) => rest_ensure_response([
            'entries' => trackops_events_loop_entries(max(1, (int) $req['count']), $req['repeat'] === 'each', [
                'only' => trackops_category_keys($req['only']),
                'exclude' => trackops_category_keys($req['exclude']),
            ]),
            'categories' => trackops_event_categories(),
        ]),
    ]);
});

/**
 * [trackops_events]: the events loop in one of its ready-made designs, for places that take shortcodes but not
 * blocks (a classic theme's page builder, a text widget). It renders the loop block itself, so it shows, caches
 * and clears exactly as the block does.
 *
 *   [trackops_events design="grid" count="6" categories="dining" exclude="" repeat="once" empty="…"]
 *
 * design: "grid" (the events listing's cards, the default) or "strip" (compact cards in a row). count: 1 to 24.
 * categories / exclude: TrackOps category keys, comma separated. repeat="each" lists an event once per run of
 * dates rather than once. empty: the line shown when nothing is coming up; empty="" shows nothing.
 */
add_shortcode('trackops_events', function ($atts) {
    $type = WP_Block_Type_Registry::get_instance()->get_registered('trackops/events-loop');
    $a = shortcode_atts([
        'design' => 'grid',
        'count' => 3,
        'categories' => '',
        'exclude' => '',
        'repeat' => 'once',
        'empty' => $type->attributes['emptyText']['default'] ?? '',
    ], is_array($atts) ? $atts : [], 'trackops_events');

    return render_block([
        'blockName' => 'trackops/events-loop',
        'attrs' => [
            'design' => $a['design'] === 'strip' ? 'strip' : 'grid',
            'count' => max(1, min(24, (int) $a['count'])),
            'repeat' => $a['repeat'] === 'each' ? 'each' : 'once',
            'emptyText' => (string) $a['empty'],
            'categories' => trackops_category_keys($a['categories']),
            'excludeCategories' => trackops_category_keys($a['exclude']),
        ],
        'innerBlocks' => [],
        'innerHTML' => '',
        'innerContent' => [],
    ]);
});
