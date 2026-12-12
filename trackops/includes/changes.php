<?php
/**
 * Keeping the site's pages in step with TrackOps.
 *
 * Pages built from TrackOps (event pages, the events listing, the events loop block, anything
 * wearing the railway's branding) are often held whole by a page cache - Super Page Cache can keep
 * them at Cloudflare for months. So the plugin notes which TrackOps answers each page was built
 * from, and with what content, and when those answers change it clears just the pages affected.
 *
 * TrackOps posts a signed notice to /wp-json/trackops/v1/changed a few seconds after an edit
 * (set up with the connection key under Settings > TrackOps). The plugin answers straight away and
 * does the work once the answer has gone, so TrackOps is never kept waiting: it asks TrackOps
 * again for every answer it holds (an unchanged one costs a 304), compares each page's answers
 * with what that page was built from, and clears the pages that differ - through Super Page Cache
 * if it's installed, and the trackops_purge_urls action for any other cache. A notice the site
 * misses while it's down is retried by TrackOps for hours.
 *
 * Events also change with no edit at all: at midnight a day's departures pass and the next dates
 * come up. So just after midnight the plugin clears the events pages and every page showing the
 * events loop, whether or not the site has a key. That rides on WP-Cron, which only runs when a
 * request reaches WordPress - on a site whose pages nearly all come from the page cache, give it a
 * real cron job calling wp-cron.php.
 */

defined('ABSPATH') || exit;

/** Where the pages and the answers they were built from are kept. Not autoloaded: only read when needed. */
const TRACKOPS_PAGES_OPTION = 'trackops_pages';

/** Most pages remembered; the least recently built go first. */
const TRACKOPS_PAGES_MAX = 1000;

/** How far apart TrackOps' clock and the site's may be before a notice is turned away as a replay. */
const TRACKOPS_NOTICE_TOLERANCE = 300;

const TRACKOPS_MIDNIGHT_HOOK = 'trackops_midnight';

const TRACKOPS_REFRESH_HOOK = 'trackops_refresh';

/* -------------------------------------------------------------------------------------------------
 * Noting what each page is built from
 * ---------------------------------------------------------------------------------------------- */

/** Called for each successful read while a page is built. */
function trackops_note_read(string $path, int $ttl, array $answer): void
{
    $GLOBALS['trackops_reads'][$path] = [$ttl, trackops_fingerprint($path, $answer)];
}

/**
 * Enough of an answer to tell whether a page built from it is out of date. The config read is
 * only used for its branding, so the rest of it (widget settings and so on) is left out.
 */
function trackops_fingerprint(string $path, array $answer): string
{
    $body = $answer['body'] ?? null;
    if ($path === 'ticketing/config') {
        $body = $body['branding'] ?? null;
    }

    return substr(md5(($answer['status'] ?? 0) . '|' . wp_json_encode($body)), 0, 16);
}

/**
 * The URL a page cache would hold this request under, or null if it's not a page one would hold:
 * admin, REST, cron and AJAX requests, anything but a successful GET, and anything with a query
 * string (searches, filtered listings), which caches pass by and a purge couldn't name anyway.
 */
function trackops_cacheable_url(): ?string
{
    if (is_admin() || wp_doing_ajax() || wp_doing_cron() || (defined('REST_REQUEST') && REST_REQUEST) || (defined('WP_CLI') && WP_CLI)) {
        return null;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || http_response_code() !== 200 || is_preview()) {
        return null;
    }

    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
    if ($uri === '' || str_contains($uri, '?')) {
        return null;
    }

    // The site's own origin rather than the Host header, which the visitor chooses.
    $home = wp_parse_url(home_url());
    $origin = $home['scheme'] . '://' . $home['host'] . (isset($home['port']) ? ':' . $home['port'] : '');

    return $origin . wp_parse_url($uri, PHP_URL_PATH);
}

// Once the page is built, remember what it was built from. Written only when that changed or the
// entry is a day old, and only on a page-cache miss in the first place, so it's rare.
add_action('shutdown', function () {
    $reads = $GLOBALS['trackops_reads'] ?? [];
    if (! $reads || ! ($url = trackops_cacheable_url())) {
        return;
    }

    $known = trackops_pages()[$url] ?? null;
    if ($known && $known['reads'] === $reads && $known['seen'] > time() - DAY_IN_SECONDS) {
        return;
    }

    trackops_update_pages(function (array $pages) use ($url, $reads) {
        $pages[$url] = ['reads' => $reads, 'seen' => time()];

        return $pages;
    });
}, 20);

/** @return array<string, array{reads: array<string, array{0: int, 1: string}>, seen: int}> */
function trackops_pages(): array
{
    $pages = get_option(TRACKOPS_PAGES_OPTION, []);

    return is_array($pages) ? $pages : [];
}

/**
 * Change the list as it stands in the database now, not as this request first read it: pages are
 * rebuilt side by side after a purge, and a refresh spends seconds asking TrackOps, so saving an
 * earlier copy would drop pages noted in between - and a page dropped while it sits in the page
 * cache is never cleared.
 *
 * @param callable(array): array $change
 */
function trackops_update_pages(callable $change): void
{
    wp_cache_delete(TRACKOPS_PAGES_OPTION, 'options');
    $missing = wp_cache_get('notoptions', 'options');
    if (is_array($missing) && isset($missing[TRACKOPS_PAGES_OPTION])) {
        unset($missing[TRACKOPS_PAGES_OPTION]);
        wp_cache_set('notoptions', $missing, 'options');
    }

    $pages = $change(trackops_pages());

    if (count($pages) > TRACKOPS_PAGES_MAX) {
        uasort($pages, fn ($a, $b) => $b['seen'] <=> $a['seen']);
        $pages = array_slice($pages, 0, TRACKOPS_PAGES_MAX, true);
    }

    update_option(TRACKOPS_PAGES_OPTION, $pages, false);
}

/* -------------------------------------------------------------------------------------------------
 * Notices from TrackOps
 * ---------------------------------------------------------------------------------------------- */

add_action('rest_api_init', function () {
    register_rest_route('trackops/v1', '/changed', [
        'methods' => 'POST',
        'callback' => 'trackops_receive_notice',
        'permission_callback' => 'trackops_verify_notice',
    ]);
});

/**
 * Only TrackOps can send a notice: it signs "{timestamp}.{body}" with the connection key, and a
 * notice more than a few minutes old is refused so a captured one can't be replayed.
 */
function trackops_verify_notice(WP_REST_Request $request)
{
    $key = trackops_settings()['site_key'];
    if ($key === '') {
        return new WP_Error('trackops_not_connected', 'This site has no TrackOps connection key yet.', ['status' => 401]);
    }

    if (! preg_match('/^t=(\d+),v1=([a-f0-9]{64})$/', (string) $request->get_header('TrackOps-Signature'), $m)) {
        return new WP_Error('trackops_unsigned', 'The notice isn\'t signed.', ['status' => 401]);
    }
    if (abs(time() - (int) $m[1]) > TRACKOPS_NOTICE_TOLERANCE) {
        return new WP_Error('trackops_expired', 'The notice is too old, or this site\'s clock is wrong.', ['status' => 401]);
    }
    if (! hash_equals(hash_hmac('sha256', $m[1] . '.' . $request->get_body(), $key), $m[2])) {
        return new WP_Error('trackops_bad_signature', 'The notice wasn\'t signed with this site\'s connection key.', ['status' => 401]);
    }

    return true;
}

function trackops_receive_notice(WP_REST_Request $request)
{
    $notice = json_decode($request->get_body(), true);
    $type = is_array($notice) ? (string) ($notice['type'] ?? '') : '';

    if ($type === 'ping') {
        trackops_log('test', 'Test received - the connection key matches.');

        return new WP_REST_Response(['ok' => true], 200);
    }

    if ($type !== 'content.changed') {
        return new WP_REST_Response(['ok' => true, 'ignored' => $type], 200);
    }

    if ((string) ($notice['data']['railway'] ?? '') !== trackops_settings()['railway']) {
        return new WP_Error('trackops_wrong_railway', 'This site shows a different railway.', ['status' => 409]);
    }

    trackops_refresh_after_response();

    return new WP_REST_Response(['ok' => true], 202);
}

/**
 * Refresh once the answer has reached TrackOps, so it's never kept waiting - a slow answer would
 * count as a failed delivery and be sent again. PHP-FPM and LiteSpeed can end the response early;
 * anywhere else the refresh goes to WP-Cron instead.
 */
function trackops_refresh_after_response(): void
{
    if (! function_exists('fastcgi_finish_request') && ! function_exists('litespeed_finish_request')) {
        trackops_refresh_soon();

        return;
    }

    add_action('shutdown', function () {
        function_exists('fastcgi_finish_request') ? fastcgi_finish_request() : litespeed_finish_request();

        ignore_user_abort(true);
        if (function_exists('set_time_limit')) {
            @set_time_limit(120);
        }

        trackops_refresh('change');
    }, PHP_INT_MAX);
}

/** Refresh in a request of its own, through WP-Cron. */
function trackops_refresh_soon(): void
{
    // Unique arguments, or WordPress drops it as a repeat of one scheduled in the last ten minutes.
    wp_schedule_single_event(time(), TRACKOPS_REFRESH_HOOK, [uniqid('', true)]);
    spawn_cron();
}

add_action(TRACKOPS_REFRESH_HOOK, fn () => trackops_refresh('change'));

/* -------------------------------------------------------------------------------------------------
 * Refreshing
 * ---------------------------------------------------------------------------------------------- */

// One run at a time, each booked for a minute past the site's next midnight - WordPress's 'daily'
// is a fixed 24 hours, which would slip an hour off midnight when the clocks change.
add_action('init', function () {
    if (! wp_next_scheduled(TRACKOPS_MIDNIGHT_HOOK)) {
        $next = (new DateTimeImmutable('tomorrow', wp_timezone()))->getTimestamp() + MINUTE_IN_SECONDS;
        wp_schedule_single_event($next, TRACKOPS_MIDNIGHT_HOOK);
    }
});

add_action(TRACKOPS_MIDNIGHT_HOOK, 'trackops_clear_events_pages');

/**
 * A new day: clear the events listing, every event page and every page showing the events loop -
 * what they show moves on with the date. Only the pages noted as built from events, plus the
 * listing itself in case nobody has opened it yet.
 */
function trackops_clear_events_pages(): void
{
    if (trackops_settings()['railway'] === '') {
        return;
    }

    $urls = [trackops_route_url('events')];
    foreach (trackops_pages() as $url => $page) {
        foreach (array_keys($page['reads']) as $path) {
            if ($path === 'ticketing/events' || str_starts_with($path, 'events/')) {
                $urls[] = $url;
                break;
            }
        }
    }

    trackops_purge($urls);

    $count = count(array_unique($urls));
    trackops_log('midnight', sprintf(_n('%d events page cleared for the new day.', '%d events pages cleared for the new day.', $count, 'trackops'), $count));
}

/**
 * Ask TrackOps again for every answer the site holds and clear the pages built from ones that
 * changed. One at a time: a notice arriving mid-refresh asks for another pass when this one ends,
 * rather than running alongside it.
 *
 * @param string $why What asked for it, for the settings page's log: 'change' (a notice).
 */
function trackops_refresh(string $why): void
{
    if (trackops_settings()['railway'] === '') {
        return;
    }

    if (! trackops_take_refresh_lock()) {
        trackops_flag_refresh();

        return;
    }

    $started = time();
    try {
        do {
            trackops_log($why, trackops_refresh_pass()['summary']);
            $again = trackops_take_refresh_flag();
        } while ($again && time() - $started < 90);
    } finally {
        trackops_release_refresh_lock();
    }

    // Out of time with a pass still owed, or a notice that landed between the last check and the
    // lock coming off: hand it to a fresh request.
    if ($again || trackops_take_refresh_flag()) {
        trackops_refresh_soon();
    }
}

/*
 * The lock and the "go again" flag are rows written with plain SQL rather than options: add_option
 * checks and then upserts, so two requests can both think they took it, and the options cache would
 * hide a flag another request set. An insert that ignores duplicates, and a delete whose row count
 * says whether there was a flag, are each atomic.
 */

function trackops_take_refresh_lock(): bool
{
    global $wpdb;
    $take = fn () => (bool) $wpdb->query($wpdb->prepare(
        "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
        'trackops_refresh_lock',
        (string) time()
    ));

    if ($take()) {
        return true;
    }

    // One left by a request that died is cleared after a few minutes, then raced for like any other.
    $since = (int) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'trackops_refresh_lock'));
    if ($since > time() - 5 * MINUTE_IN_SECONDS) {
        return false;
    }
    $wpdb->delete($wpdb->options, ['option_name' => 'trackops_refresh_lock', 'option_value' => (string) $since]);

    return $take();
}

function trackops_release_refresh_lock(): void
{
    global $wpdb;
    $wpdb->delete($wpdb->options, ['option_name' => 'trackops_refresh_lock']);
}

function trackops_flag_refresh(): void
{
    global $wpdb;
    $wpdb->query($wpdb->prepare(
        "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'no')",
        'trackops_refresh_again'
    ));
}

/** Whether another pass was asked for, clearing the ask. */
function trackops_take_refresh_flag(): bool
{
    global $wpdb;

    return (bool) $wpdb->delete($wpdb->options, ['option_name' => 'trackops_refresh_again']);
}

/** @return array{reached: bool, cleared: int, summary: string} */
function trackops_refresh_pass(): array
{
    $pages = trackops_pages();

    // Every answer a page was built from, plus the two most pages lean on even before any is noted.
    $reads = ['ticketing/config' => 10 * MINUTE_IN_SECONDS, 'ticketing/events' => 300];
    foreach ($pages as $page) {
        foreach ($page['reads'] as $path => [$ttl]) {
            $reads[$path] = $ttl;
        }
    }

    // Upcoming events' pages are remembered however long they go unvisited; other events' pages
    // are let go after a month, so the list doesn't grow for ever.
    $upcoming = [];
    $list = trackops_api_fetch('ticketing/events', $reads['ticketing/events']);
    if (! $list['reached']) {
        return ['reached' => false, 'cleared' => 0, 'summary' => 'Couldn\'t reach TrackOps - nothing cleared.'];
    }
    foreach ((array) ($list['answer']['body']['events'] ?? []) as $event) {
        $path = 'events/' . rawurlencode((string) ($event['id'] ?? ''));
        $upcoming[$path] = true;
        // A listed event is published, so a 404 still held for its page is out of date - asked
        // for while it was unpublished, or before it was first published.
        trackops_api_forget_missing($path);
    }

    $current = ['ticketing/events' => trackops_fingerprint('ticketing/events', $list['answer'])];
    unset($reads['ticketing/events']);

    foreach ($reads as $path => $ttl) {
        $answer = trackops_api_fetch($path, $ttl);
        if (! $answer['reached']) {
            return ['reached' => false, 'cleared' => 0, 'summary' => 'Couldn\'t reach TrackOps - nothing cleared.'];
        }
        $current[$path] = trackops_fingerprint($path, $answer['answer']);
    }

    $stale = [];
    $forget = [];
    foreach ($pages as $url => $page) {
        foreach ($page['reads'] as $path => [, $fingerprint]) {
            if (($current[$path] ?? $fingerprint) !== $fingerprint) {
                $stale[$url] = true;
            }
        }

        // Let go of a page for an event that's past, unpublished or deleted once nobody has needed
        // it for a month. Kept until then, so an event put back clears the 404 its page became.
        $pastEvent = trackops_only_event_pages($page['reads']) && ! array_intersect_key($page['reads'], $upcoming);
        if ($pastEvent && $page['seen'] < time() - MONTH_IN_SECONDS) {
            $forget[$url] = $page['seen'];
        }
    }

    trackops_update_pages(function (array $pages) use ($stale, $forget, $current) {
        foreach ($pages as $url => $page) {
            // Rebuilt since this pass read the list: what it noted then is newer than this pass.
            if (isset($forget[$url]) && $page['seen'] === $forget[$url]) {
                unset($pages[$url]);
                continue;
            }
            // About to be rebuilt from what's current, so note that now rather than clearing it
            // again on every pass until someone visits.
            if (isset($stale[$url])) {
                foreach ($page['reads'] as $path => $read) {
                    $pages[$url]['reads'][$path][1] = $current[$path] ?? $read[1];
                }
            }
        }

        return $pages;
    });
    $stale = array_keys($stale);
    trackops_purge($stale);

    $checked = count($current);

    return [
        'reached' => true,
        'cleared' => count($stale),
        'summary' => $stale
            ? sprintf(_n('%1$d page cleared (%2$d answers checked).', '%1$d pages cleared (%2$d answers checked).', count($stale), 'trackops'), count($stale), $checked)
            : sprintf('Nothing had changed (%d answers checked).', $checked),
    ];
}

/** Whether a page was built only from event-page reads (and the branding every page wears). */
function trackops_only_event_pages(array $reads): bool
{
    foreach (array_keys($reads) as $path) {
        if ($path !== 'ticketing/config' && ! str_starts_with($path, 'events/')) {
            return false;
        }
    }

    return true;
}

/* -------------------------------------------------------------------------------------------------
 * Clearing pages
 * ---------------------------------------------------------------------------------------------- */

/** Clear these pages from whatever page cache the site runs. */
function trackops_purge(array $urls): void
{
    $urls = array_values(array_unique($urls));
    if (! $urls) {
        return;
    }

    // Super Page Cache: an array of URLs clears those pages, at Cloudflare and on disk.
    do_action('swcfpc_purge_cache', $urls);

    /**
     * For any other page cache: clear these URLs.
     *
     * @param string[] $urls Absolute URLs.
     */
    do_action('trackops_purge_urls', $urls);
}

/** Clear the whole page cache - only when the site is first connected, so every page is rebuilt and noted. */
function trackops_purge_all(): void
{
    // Super Page Cache: no URLs clears everything.
    do_action('swcfpc_purge_cache');

    /** For any other page cache: clear everything. */
    do_action('trackops_purge_all');
}

/** The last notice or refresh, for the settings page. */
function trackops_log(string $what, string $summary): void
{
    update_option('trackops_last_notice', ['what' => $what, 'summary' => $summary, 'at' => time()], false);
}
