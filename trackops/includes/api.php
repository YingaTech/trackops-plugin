<?php
/**
 * Server-side reads of the TrackOps public API, for pages the plugin renders itself (event pages).
 *
 * Each answer is kept for a few minutes so a busy page doesn't hit TrackOps on every view, and a
 * longer-lived copy is kept beside it: if TrackOps can't be reached, the last good answer is
 * shown rather than an error.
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
    $s = trackops_settings();
    $railway = preg_replace('/\D/', '', (string) $s['railway']);

    if ($railway === '') {
        return ['status' => 0, 'body' => null];
    }

    $url = untrailingslashit($s['api']) . '/railways/' . $railway . '/' . ltrim($path, '/');
    $key = 'trackops_' . md5($url);

    $cached = get_transient($key);
    if (is_array($cached)) {
        return $cached;
    }

    $res = wp_remote_get($url, [
        'timeout' => $timeout,
        'headers' => ['Accept' => 'application/json'],
        'user-agent' => 'TrackOps WordPress plugin/' . TRACKOPS_VERSION,
    ]);
    $code = is_wp_error($res) ? 0 : (int) wp_remote_retrieve_response_code($res);
    $body = $code === 200 ? json_decode(wp_remote_retrieve_body($res), true) : null;

    if ($code === 200 && is_array($body)) {
        $answer = ['status' => 200, 'body' => $body];
        set_transient($key, $answer, $ttl);
        set_transient($key . '_stale', $answer, WEEK_IN_SECONDS);

        return $answer;
    }

    if ($code === 404) {
        // Unpublished and unknown look the same from here, and both are a real 404.
        $answer = ['status' => 404, 'body' => null];
        set_transient($key, $answer, $ttl);

        return $answer;
    }

    // Unreachable or erroring: fall back to the last good copy, and don't retry for a minute.
    $stale = get_transient($key . '_stale');
    $answer = is_array($stale) ? $stale : ['status' => 0, 'body' => null];
    set_transient($key, $answer, MINUTE_IN_SECONDS);

    return $answer;
}
