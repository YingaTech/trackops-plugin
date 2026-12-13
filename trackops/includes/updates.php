<?php
/**
 * Updates from the plugin's GitHub releases, so sites update like any other plugin without WordPress.org.
 *
 * Each merge to main is released by .github/workflows/release.yml, carrying trackops.zip and trackops.json.
 * Don't make or promote a release by hand: one without those files as "latest" leaves every site unable to see
 * updates. The plugin's "Update URI" header points at GitHub, so WordPress asks the update_plugins_github.com
 * filter about it and never WordPress.org, where an unrelated plugin could be called "trackops".
 */

defined('ABSPATH') || exit;

const TRACKOPS_MANIFEST_URL = 'https://github.com/YingaTech/trackops-plugin/releases/latest/download/trackops.json';
const TRACKOPS_MANIFEST_CACHE = 'trackops_update_manifest';

/**
 * The latest release's manifest, held for 12 hours (an hour after a failed check), or null if it can't be read.
 * A plain download rather than GitHub's API, so the API's rate limit doesn't apply.
 */
function trackops_update_manifest(bool $fresh = false): ?array
{
    $cached = get_site_transient(TRACKOPS_MANIFEST_CACHE);
    if (! $fresh && is_array($cached)) {
        return $cached['manifest'];
    }
    $r = wp_remote_get(TRACKOPS_MANIFEST_URL, ['timeout' => 10, 'user-agent' => 'TrackOps WordPress plugin/' . TRACKOPS_VERSION]);
    $m = wp_remote_retrieve_response_code($r) === 200 ? json_decode(wp_remote_retrieve_body($r), true) : null;
    $ok = is_array($m) && is_string($m['version'] ?? null) && is_string($m['download_url'] ?? null);
    set_site_transient(TRACKOPS_MANIFEST_CACHE, ['manifest' => $ok ? $m : null], $ok ? 12 * HOUR_IN_SECONDS : HOUR_IN_SECONDS);

    return $ok ? $m : null;
}

function trackops_plugin_file(): string
{
    return plugin_basename(TRACKOPS_DIR . 'trackops.php');
}

// WordPress compares the version itself: newer goes on the updates list, anything else counts as up to date.
// "Check again" on Dashboard > Updates reads the manifest afresh.
add_filter('update_plugins_github.com', function ($update, $data, $file) {
    if ($file !== trackops_plugin_file()) {
        return $update;
    }
    $m = trackops_update_manifest(! empty($_GET['force-check']));
    if (! $m) {
        return $update;
    }

    return [
        'id' => $data['UpdateURI'] ?? '',
        'slug' => 'trackops',
        'version' => $m['version'],
        'url' => $m['url'] ?? 'https://github.com/YingaTech/trackops-plugin',
        'package' => $m['download_url'],
        'requires' => $m['requires'] ?? '',
        'requires_php' => $m['requires_php'] ?? '',
    ];
}, 10, 3);

// The "View details" box on the Plugins and Updates screens.
add_filter('plugins_api', function ($res, $action, $args) {
    if ($action !== 'plugin_information' || ($args->slug ?? '') !== 'trackops' || ! ($m = trackops_update_manifest())) {
        return $res;
    }
    $notes = trim((string) ($m['changelog'] ?? ''));

    return (object) [
        'name' => 'TrackOps',
        'slug' => 'trackops',
        'version' => $m['version'],
        'author' => 'YingaTech',
        'homepage' => $m['url'] ?? 'https://github.com/YingaTech/trackops-plugin',
        'download_link' => $m['download_url'],
        'requires' => $m['requires'] ?? '',
        'requires_php' => $m['requires_php'] ?? '',
        'last_updated' => $m['released'] ?? '',
        'sections' => ['changelog' => $notes !== '' ? wpautop(esc_html($notes)) : '<p>See the release notes on GitHub.</p>'],
    ];
}, 10, 3);

// Automatic updates start switched on, once per site: an admin who turns them off keeps them off.
add_action('admin_init', function () {
    if (get_site_option('trackops_auto_update_seeded')) {
        return;
    }
    $auto = (array) get_site_option('auto_update_plugins', []);
    if (! in_array(trackops_plugin_file(), $auto, true)) {
        $auto[] = trackops_plugin_file();
        update_site_option('auto_update_plugins', $auto);
    }
    update_site_option('trackops_auto_update_seeded', 1);
});

// After an update, forget the manifest so the next check sees the new state.
add_action('upgrader_process_complete', fn () => delete_site_transient(TRACKOPS_MANIFEST_CACHE));
