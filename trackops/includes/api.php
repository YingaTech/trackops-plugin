<?php
/**
 * Server-side reads of the TrackOps public API, for pages the plugin renders itself (event pages,
 * the events listing, the events loop block, and the branding every widget wears).
 *
 * Each answer is kept for a few minutes so a busy page doesn't hit TrackOps on every view, and a
 * longer-lived copy is kept beside it: if TrackOps can't be reached, the last good answer is
 * shown rather than an error. When the short copy lapses the long one is revalidated with its
 * ETag, so an unchanged answer costs TrackOps a 304 rather than the whole payload.
 *
 * TrackOps also tells the site the moment something changes (includes/changes.php), which
 * refreshes these copies and clears the pages built from them straight away.
 */

defined('ABSPATH') || exit;

/**
 * GET {api}/railways/{railway}/{path}. $timeout is in seconds: keep it short for a read that ordinary pages make.
 *
 * @return array{status: int, body: ?array} status 200 with the decoded body, 404 when TrackOps
 *         says the thing doesn't exist, or 0 when it couldn't be reached and there's no stale copy.
 */
function trackops_api_get(string $path, int $ttl = 300, int $timeout = 8): array
{
    $url = trackops_api_url($path);

    if ($url === null) {
        return ['status' => 0, 'body' => null];
    }

    $cached = get_transient(trackops_api_key($url));
    $answer = is_array($cached) ? $cached : trackops_api_fetch($path, $ttl, $timeout)['answer'];

    // Noted whatever the answer: a page built while TrackOps was unreachable still needs clearing
    // once it's back.
    trackops_note_read($path, $ttl, $answer);

    return ['status' => $answer['status'], 'body' => $answer['body']];
}

/** Drop a 404 held for $path, so the next page that needs it asks TrackOps again. */
function trackops_api_forget_missing(string $path): void
{
    $url = trackops_api_url($path);
    if ($url === null) {
        return;
    }

    $key = trackops_api_key($url);
    $held = get_transient($key);
    if (is_array($held) && ($held['status'] ?? null) === 404) {
        delete_transient($key);
    }
}

/**
 * Ask TrackOps for $path now, whatever copy is held, and keep the answer. The copy held is
 * revalidated rather than downloaded again, so asking about something unchanged is cheap.
 *
 * @return array{answer: array{status: int, body: ?array}, previous: ?array{status: int, body: ?array}, reached: bool}
 *         previous is the last good copy before this ask (null if there wasn't one); reached is
 *         false when TrackOps couldn't be asked, in which case answer is that last good copy.
 */
function trackops_api_fetch(string $path, int $ttl = 300, int $timeout = 8): array
{
    $url = trackops_api_url($path);
    $none = ['status' => 0, 'body' => null];

    if ($url === null) {
        return ['answer' => $none, 'previous' => null, 'reached' => false];
    }

    $key = trackops_api_key($url);
    $stale = get_transient($key . '_stale');
    $stale = is_array($stale) ? $stale : null;

    $headers = ['Accept' => 'application/json'];
    if (! empty($stale['etag'])) {
        $headers['If-None-Match'] = $stale['etag'];
    }

    $res = wp_remote_get($url, [
        'timeout' => $timeout,
        'headers' => $headers,
        'user-agent' => 'TrackOps WordPress plugin/' . TRACKOPS_VERSION,
    ]);
    $code = is_wp_error($res) ? 0 : (int) wp_remote_retrieve_response_code($res);

    if ($code === 304 && $stale) {
        set_transient($key, $stale, $ttl);
        set_transient($key . '_stale', $stale, WEEK_IN_SECONDS);

        return ['answer' => $stale, 'previous' => $stale, 'reached' => true];
    }

    $body = $code === 200 ? json_decode(wp_remote_retrieve_body($res), true) : null;

    if ($code === 200 && is_array($body)) {
        $answer = ['status' => 200, 'body' => $body, 'etag' => (string) wp_remote_retrieve_header($res, 'etag')];
        set_transient($key, $answer, $ttl);
        set_transient($key . '_stale', $answer, WEEK_IN_SECONDS);

        return ['answer' => $answer, 'previous' => $stale, 'reached' => true];
    }

    if ($code === 404) {
        // Unpublished and unknown look the same from here, and both are a real 404. The last good
        // copy goes too, or an outage later would bring an unpublished thing back.
        $answer = ['status' => 404, 'body' => null];
        set_transient($key, $answer, $ttl);
        delete_transient($key . '_stale');

        return ['answer' => $answer, 'previous' => $stale, 'reached' => true];
    }

    // Unreachable or erroring: fall back to the last good copy, and don't retry for a minute.
    $answer = $stale ?? $none;
    set_transient($key, $answer, MINUTE_IN_SECONDS);

    return ['answer' => $answer, 'previous' => $stale, 'reached' => false];
}

/** The API URL for a path under the railway, or null until a railway is set. */
function trackops_api_url(string $path): ?string
{
    $s = trackops_settings();
    $railway = preg_replace('/\D/', '', (string) $s['railway']);

    if ($railway === '') {
        return null;
    }

    return untrailingslashit($s['api']) . '/railways/' . $railway . '/' . ltrim($path, '/');
}

function trackops_api_key(string $url): string
{
    return 'trackops_' . md5($url);
}
