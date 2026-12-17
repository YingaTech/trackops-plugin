<?php
/**
 * Events module: plugin pages for a railway's special events.
 *
 *   /{events path}/                     upcoming events as a list or a grid, with search and a date range
 *   /{events path}/{name}-{short id}/   one event: the page written in TrackOps' event page editor
 *
 * The event's page arrives from TrackOps already rendered (HTML plus a stylesheet URL), so new
 * block types reach the site without a plugin release. Everything is fetched server-side, so the
 * content is in the page source for search engines. Only the id at the end of the URL matters: a
 * renamed event keeps working and redirects to its new name. The id is the event's 7-character
 * short id; a link made with its full evt_ id (every link before short ids) still works and
 * redirects to the short one.
 *
 * Events can also go on any page through the "TrackOps events loop" block (blocks.php).
 */

defined('ABSPATH') || exit;

require_once __DIR__ . '/blocks.php';

// Registered on init, not wp_enqueue_scripts: the events loop's preset designs use this stylesheet too, editor included.
add_action('init', function () {
    [$css, $ver] = trackops_asset('modules/events/assets/events.css');
    [$js, $jsVer] = trackops_asset('modules/events/assets/events.js');
    wp_register_style('trackops-events', $css, [], $ver);
    wp_register_script('trackops-events', $js, [], $jsVer, ['in_footer' => true, 'strategy' => 'defer']);
});

trackops_add_route('events', trackops_settings()['events_path'], function (string $rest) {
    if ($rest === '') {
        return trackops_events_index();
    }
    // The id is the last part; the name in front of it is only there to read well. Either the short id
    // (Crockford base32, so no i, l, o or u) or, from a link made before short ids, the full evt_ id.
    if (! preg_match('/(?:^|-)(evt_[a-z0-9]+|[0-9a-hjkmnp-tv-z]{7})$/i', $rest, $m)) {
        return null;
    }

    return trackops_event_page($m[1]);
});

/** An event's page URL. The full id stands in for the short one when TrackOps doesn't send it. */
function trackops_event_url(array $event): string
{
    $slug = sanitize_title($event['name'] ?? '');

    return trackops_route_url('events', ($slug !== '' ? $slug . '-' : '') . ($event['shortId'] ?? $event['id']));
}

/**
 * An event's dates in a few words: "Tue 29 Dec", "Sat 26 Dec – Fri 1 Jan" for a run of days,
 * "8, 15 & 22 Dec" for a handful, "25 Apr – 26 Sep" (plus a count) for many. The year is added
 * when it isn't this year.
 *
 * @param string[] $dates Y-m-d, sorted.
 * @return array{0: string, 1: int} The words, and how many dates they stand for when that isn't obvious from them (else 0).
 */
function trackops_event_dates(array $dates): array
{
    $tz = wp_timezone();
    $days = [];
    foreach ($dates as $d) {
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $d, $tz);
        if ($day) {
            $days[] = $day;
        }
    }
    if (! $days) {
        return ['', 0];
    }

    $n = count($days);
    $first = $days[0];
    $last = $days[$n - 1];
    $thisYear = wp_date('Y');
    $otherYear = $first->format('Y') !== $thisYear || $last->format('Y') !== $thisYear;
    $f = fn (DateTimeImmutable $d, string $fmt) => wp_date($fmt, $d->getTimestamp(), $tz);
    $year = fn (DateTimeImmutable $d) => $otherYear ? ' ' . $d->format('Y') : '';
    // A range across two years needs the year on both ends; otherwise it goes on the end only.
    $startYear = $first->format('Y') !== $last->format('Y') ? ' ' . $first->format('Y') : '';

    if ($n === 1) {
        return [$f($first, 'D j M') . $year($first), 0];
    }

    if ((int) $first->diff($last)->days === $n - 1) {
        return [$f($first, 'D j M') . $startYear . ' – ' . $f($last, 'D j M') . $year($last), 0];
    }

    if ($n <= 4) {
        $parts = [];
        foreach ($days as $i => $d) {
            $next = $days[$i + 1] ?? null;
            $parts[] = $d->format('j') . (! $next || $next->format('Y-m') !== $d->format('Y-m') ? ' ' . $f($d, 'M') : '');
        }
        $tail = array_pop($parts);

        return [implode(', ', $parts) . ' & ' . $tail . $year($last), 0];
    }

    return [$f($first, 'j M') . $startYear . ' – ' . $f($last, 'j M') . $year($last), $n];
}

function trackops_events_unavailable(string $title): array
{
    return [
        'title' => $title,
        'html' => '<div class="trackops-events"><p class="trackops-ev-notice">This can’t be shown right now. Please try again in a few minutes.</p></div>',
        'styles' => ['trackops-events'],
        'status' => 503,
    ];
}

/** The listing's search, date range and layout, from the query string. */
function trackops_events_query(): array
{
    $date = function (string $key): string {
        $v = isset($_GET[$key]) ? sanitize_text_field(wp_unslash($_GET[$key])) : '';

        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $v : '';
    };
    $from = $date('from');
    $to = $date('to');
    if ($from !== '' && $to !== '' && $from > $to) {
        [$from, $to] = [$to, $from];
    }
    $view = isset($_GET['view']) ? sanitize_key(wp_unslash($_GET['view'])) : '';
    $default = trackops_settings()['events_view'];

    return [
        'q' => isset($_GET['q']) ? trim(mb_substr(sanitize_text_field(wp_unslash($_GET['q'])), 0, 100)) : '',
        'from' => $from,
        'to' => $to,
        'view' => in_array($view, ['list', 'grid'], true) ? $view : $default,
        'default' => $default,
    ];
}

/** The listing's URL for these query values. Empty ones, and the default layout, are left out. */
function trackops_events_list_url(array $query): string
{
    $args = array_filter([
        'q' => $query['q'] ?? '',
        'from' => $query['from'] ?? '',
        'to' => $query['to'] ?? '',
        'view' => ($query['view'] ?? '') !== ($query['default'] ?? '') ? $query['view'] : '',
    ], fn ($v) => $v !== '');

    return add_query_arg(array_map('rawurlencode', $args), trackops_route_url('events'));
}

/**
 * Upcoming events that match the search and have a date in the range, soonest first. Each keeps
 * only its dates in the range, so "December" shows a summer-and-Christmas event only on its December dates.
 */
function trackops_events_matching(array $events, array $query): array
{
    $from = max(wp_date('Y-m-d'), $query['from']);
    $words = preg_split('/\s+/', mb_strtolower($query['q']), -1, PREG_SPLIT_NO_EMPTY);
    $out = [];

    foreach ($events as $e) {
        if (empty($e['id']) || empty($e['name'])) {
            continue;
        }
        $dates = array_filter((array) ($e['dates'] ?? []), fn ($d) => is_string($d) && $d >= $from && ($query['to'] === '' || $d <= $query['to']));
        if (! $dates) {
            continue;
        }
        $text = mb_strtolower(implode(' ', [$e['name'], $e['summary'] ?? '', $e['tag'] ?? '']));
        foreach ($words as $w) {
            if (! str_contains($text, $w)) {
                continue 2;
            }
        }
        sort($dates);
        $e['dates'] = array_values($dates);
        $out[] = $e;
    }

    usort($out, fn ($a, $b) => [$a['dates'][0], $a['name']] <=> [$b['dates'][0], $b['name']]);

    return $out;
}

/**
 * An event's dates as runs of consecutive days: a two-day gala is one run, Santa trains on
 * 19, 20, 23 and 24 Dec are two. Each run is an entry in the listing.
 *
 * @param string[] $dates Y-m-d, sorted.
 * @return string[][]
 */
function trackops_event_runs(array $dates): array
{
    $runs = [];
    $prev = null;
    foreach ($dates as $d) {
        if ($prev !== null && gmdate('Y-m-d', strtotime($prev . ' +1 day')) === $d) {
            $runs[count($runs) - 1][] = $d;
        } else {
            $runs[] = [$d];
        }
        $prev = $d;
    }

    return $runs;
}

/**
 * The events as entries, soonest first: [event, run of days]. With $each, an event on several
 * separate dates has an entry for each run of them; without, one entry at its next run.
 *
 * @param array $events From trackops_events_matching(), so dates are upcoming and sorted.
 */
function trackops_event_entries(array $events, bool $each): array
{
    $entries = [];
    foreach ($events as $e) {
        $runs = trackops_event_runs($e['dates']);
        foreach ($each ? $runs : array_slice($runs, 0, 1) as $run) {
            $entries[] = [$e, $run];
        }
    }
    usort($entries, fn ($a, $b) => [$a[1][0], $a[0]['name']] <=> [$b[1][0], $b[0]['name']]);

    return $entries;
}

/**
 * An entry as the fields a page can show, for the events loop block and its bindings. Text is
 * HTML-escaped, ready to drop into a paragraph or heading; 'title' is the name linked to the event's page.
 */
function trackops_event_fields(array $e, array $run): array
{
    [$when] = trackops_event_dates($run);
    $others = array_values(array_diff($e['dates'], $run));
    [$also, $alsoCount] = trackops_event_dates($others);
    $url = trackops_event_url($e);

    return [
        'key' => $e['id'] . '@' . $run[0],
        'name' => esc_html($e['name']),
        'title' => sprintf('<a class="trackops-ev-link" href="%s">%s</a>', esc_url($url), esc_html($e['name'])),
        'url' => $url,
        'when' => esc_html($when),
        'also' => esc_html(match (true) {
            ! $others => '',
            $alsoCount > 0 => '+ ' . $alsoCount . ' more dates',
            default => 'Also ' . $also,
        }),
        'summary' => esc_html($e['summary'] ?? ''),
        'tag' => esc_html($e['tag'] ?? ''),
        // TrackOps frames two crops: 'thumb' (16:9, for listings and cards) and 'image' (3:1 banner).
        // Each must be drawn at its own ratio, or the framing chosen in TrackOps is lost.
        'image' => esc_url_raw((string) ($e['thumb'] ?? ($e['image'] ?? ''))),
        'banner' => esc_url_raw((string) ($e['image'] ?? '')),
        'soon' => esc_html(match (true) {
            ! empty($e['comingSoon']) => 'Tickets coming soon',
            empty($e['onSale']) && ! empty($e['onSaleAt']) => 'Tickets on sale ' . wp_date('j F', strtotime($e['onSaleAt'])),
            default => '',
        }),
        'color' => sanitize_hex_color($e['color'] ?? '') ?: '',
        'dates' => $run,
    ];
}

/**
 * One entry in the listing: an event on one run of days, with its other dates mentioned.
 * The same markup is a row in the list layout and a card in the grid.
 */
function trackops_events_item(array $e, array $run): string
{
    $tz = wp_timezone();
    $first = DateTimeImmutable::createFromFormat('!Y-m-d', $run[0], $tz);
    $last = DateTimeImmutable::createFromFormat('!Y-m-d', end($run), $tz);
    $f = fn (DateTimeImmutable $d, string $fmt) => wp_date($fmt, $d->getTimestamp(), $tz);
    // "Sat 2", or "Sat–Sun 2–3" for a run; the month (grid only: the list sits under month headings) likewise.
    $span = fn (string $fmt) => $f($first, $fmt) . ($f($last, $fmt) !== $f($first, $fmt) ? '–' . $f($last, $fmt) : '');
    $isRun = count($run) > 1;

    [$when] = trackops_event_dates($run);
    $others = array_values(array_diff($e['dates'], $run));
    [$also, $alsoCount] = trackops_event_dates($others);
    $also = match (true) {
        ! $others => '',
        $alsoCount > 0 => '+ ' . $alsoCount . ' more dates',
        default => 'Also ' . $also,
    };

    // The 16:9 listing crop TrackOps frames for exactly this, not the 3:1 banner.
    $img = $e['thumb'] ?? ($e['image'] ?? '');
    $soon = match (true) {
        ! empty($e['comingSoon']) => 'Tickets coming soon',
        empty($e['onSale']) && ! empty($e['onSaleAt']) => 'Tickets on sale ' . wp_date('j F', strtotime($e['onSaleAt'])),
        default => '',
    };

    return sprintf(
        '<li class="trackops-ev-item" style="--trackops-c:%s">'
        . '<div class="trackops-ev-date%s" aria-hidden="true"><span class="trackops-ev-wd">%s</span><b>%s</b><span class="trackops-ev-mo">%s</span></div>'
        . '<div class="trackops-ev-media">%s</div>'
        . '<div class="trackops-ev-body"><p class="trackops-ev-meta">%s<span class="trackops-ev-when"><i></i>%s</span>%s</p>'
        . '<h3><a href="%s">%s</a></h3>%s%s</div></li>',
        esc_attr(sanitize_hex_color($e['color'] ?? '') ?: 'var(--trackops-secondary)'),
        $isRun ? ' is-run' : '',
        esc_html($span('D')),
        esc_html($span('j')),
        esc_html($span('M')),
        $img ? '<img src="' . esc_url($img) . '" alt="" loading="lazy" decoding="async">' : '<span class="trackops-ev-noimg"></span>',
        ! empty($e['tag']) ? '<span class="trackops-tag">' . esc_html($e['tag']) . '</span>' : '',
        esc_html($when),
        $also !== '' ? '<span class="trackops-ev-also">' . esc_html($also) . '</span>' : '',
        esc_url(trackops_event_url($e)),
        esc_html($e['name']),
        ! empty($e['summary']) ? '<p class="trackops-ev-summary">' . esc_html($e['summary']) . '</p>' : '',
        $soon ? '<p class="trackops-ev-soon">' . esc_html($soon) . '</p>' : ''
    );
}

/** The search, date range and layout switch above the listing: a plain GET form; events.js makes the switch instant. */
function trackops_events_toolbar(array $query): string
{
    $today = wp_date('Y-m-d');
    $icons = [
        'list' => '<rect x="2" y="3" width="16" height="3" rx="1"/><rect x="2" y="8.5" width="16" height="3" rx="1"/><rect x="2" y="14" width="16" height="3" rx="1"/>',
        'grid' => '<rect x="2" y="2" width="7" height="7" rx="1.5"/><rect x="11" y="2" width="7" height="7" rx="1.5"/><rect x="2" y="11" width="7" height="7" rx="1.5"/><rect x="11" y="11" width="7" height="7" rx="1.5"/>',
    ];
    $views = '';
    foreach (['list' => 'List', 'grid' => 'Grid'] as $v => $label) {
        $views .= sprintf(
            '<a href="%s" data-view-link="%s"%s><svg viewBox="0 0 20 20" aria-hidden="true">%s</svg>%s</a>',
            esc_url(trackops_events_list_url(['view' => $v] + $query)),
            $v,
            $query['view'] === $v ? ' aria-current="true"' : '',
            $icons[$v],
            $label
        );
    }

    return sprintf(
        '<form class="trackops-ev-filter" method="get" action="%1$s" role="search" aria-label="Find events">'
        . '<label class="trackops-ev-search"><span class="trackops-sr">Search events</span>'
        . '<svg viewBox="0 0 20 20" aria-hidden="true"><circle cx="8.5" cy="8.5" r="5.75" fill="none" stroke="currentColor" stroke-width="2"/><path d="m13 13 4.5 4.5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>'
        . '<input type="search" name="q" value="%2$s" placeholder="Search for events" autocomplete="off"></label>'
        . '<label class="trackops-ev-day"><span>From</span><input type="date" name="from" value="%3$s" min="%5$s"></label>'
        . '<label class="trackops-ev-day"><span>To</span><input type="date" name="to" value="%4$s" min="%6$s"></label>'
        . '<button type="submit">Find events</button>'
        . '<input type="hidden" name="view" value="%7$s"%8$s>'
        . '<nav class="trackops-ev-views" aria-label="Layout">%9$s</nav>'
        . '</form>',
        esc_url(trackops_route_url('events')),
        esc_attr($query['q']),
        esc_attr($query['from']),
        esc_attr($query['to']),
        esc_attr($today),
        esc_attr($query['from'] ?: $today),
        esc_attr($query['view']),
        $query['view'] === $query['default'] ? ' disabled' : '',
        $views
    );
}

/** The listing: upcoming published events, searchable and filtered by date, as a list (by month) or a grid. */
function trackops_events_index(): array
{
    $s = trackops_settings();
    $title = $s['events_title'];
    $intro = $s['events_intro'] !== '' ? '<div class="trackops-ev-intro">' . wpautop($s['events_intro']) . '</div>' : '';
    $r = trackops_api_get('ticketing/events');

    if ($r['status'] !== 200) {
        return trackops_events_unavailable($title);
    }

    $query = trackops_events_query();
    $events = trackops_events_matching($r['body']['events'] ?? [], $query);
    $filtered = $query['q'] !== '' || $query['from'] !== '' || $query['to'] !== '';

    $entries = trackops_event_entries($events, true);

    $html = '';
    if ($filtered) {
        $html .= sprintf(
            '<p class="trackops-ev-count" role="status">%s · <a href="%s">Clear search</a></p>',
            esc_html(sprintf(_n('%d event found', '%d events found', count($entries)), count($entries))),
            esc_url(trackops_events_list_url(['view' => $query['view'], 'default' => $query['default']]))
        );
    }

    if ($entries) {
        $months = [];
        foreach ($entries as [$e, $run]) {
            $months[substr($run[0], 0, 7)][] = trackops_events_item($e, $run);
        }
        $html .= '<div class="trackops-ev-items">';
        foreach ($months as $ym => $items) {
            $html .= sprintf(
                '<section class="trackops-ev-month"><h2><span>%s</span></h2><ul>%s</ul></section>',
                esc_html(wp_date('F Y', strtotime($ym . '-01 12:00'), wp_timezone())),
                implode('', $items)
            );
        }
        $html .= '</div>';
    } else {
        $html .= '<p class="trackops-ev-notice">' . ($filtered ? 'No events match. Try other words or dates.' : 'No events are coming up at the moment. Check back soon.') . '</p>';
    }

    return [
        'title' => $title,
        'html' => sprintf(
            '<div class="trackops-events trackops-events-list" data-view="%s" data-default-view="%s">%s%s%s</div>',
            esc_attr($query['view']),
            esc_attr($query['default']),
            $intro,
            trackops_events_toolbar($query),
            $html
        ),
        'canonical' => trackops_route_url('events'),
        'styles' => ['trackops-events'],
        'scripts' => ['trackops-events'],
    ];
}

/** One event's page. */
function trackops_event_page(string $id): ?array
{
    $r = trackops_api_get('events/' . rawurlencode($id));

    if ($r['status'] === 404) {
        return null;
    }
    if ($r['status'] !== 200 || empty($r['body']['event']['name'])) {
        return trackops_events_unavailable(trackops_settings()['events_title']);
    }

    $event = $r['body']['event'];
    $html = (string) ($r['body']['page']['html'] ?? '');
    $styles = esc_url_raw((string) ($r['body']['page']['styles'] ?? ''));

    // Not every event has a page written yet. Rather than a bare price card, show its summary.
    $intro = ($event['summary'] ?? '') !== '' ? '<p class="trackops-ev-lede">' . esc_html($event['summary']) . '</p>' : '';
    if ($html === '') {
        $html = $intro;
    } elseif (str_contains($html, '<div class="to-main"></div>')) {
        $html = str_replace('<div class="to-main"></div>', '<div class="to-main">' . $intro . '</div>', $html);
    }

    $head = sprintf('<a class="trackops-ev-back" href="%s">← All events</a>', esc_url(trackops_route_url('events')));
    if (! empty($event['tag'])) {
        $head .= '<span class="trackops-tag">' . esc_html($event['tag']) . '</span>';
    }

    return [
        'title' => $event['name'],
        'html' => '<div class="trackops-events trackops-event"><div class="trackops-ev-head">' . $head . '</div>' . $html . '</div>',
        'canonical' => trackops_event_url($event),
        'description' => $event['summary'] ?? '',
        'image' => esc_url_raw((string) ($event['image'] ?? '')),
        'styles' => array_values(array_filter(['trackops-events', $styles])),
    ];
}
