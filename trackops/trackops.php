<?php
/**
 * Plugin Name:       TrackOps
 * Description:       Embeds TrackOps features on a railway's own WordPress site.
 * Version:           0.1.0
 * Requires at least: 6.0
 * Requires PHP:      8.0
 * Author:            YingaTech
 * Text Domain:       trackops
 */

defined('ABSPATH') || exit;

define('TRACKOPS_VERSION', '0.1.0');
define('TRACKOPS_DIR', plugin_dir_path(__FILE__));
define('TRACKOPS_URL', plugin_dir_url(__FILE__));
define('TRACKOPS_DEFAULT_API', 'https://api.trackops.uk/v1');

require_once TRACKOPS_DIR . 'includes/settings.php';
require_once TRACKOPS_DIR . 'includes/api.php';
require_once TRACKOPS_DIR . 'includes/branding.php';
require_once TRACKOPS_DIR . 'includes/routes.php';

/**
 * Modules live in modules/<slug>/module.php and stand alone. Each one registers its own shortcode
 * or plugin page (includes/routes.php) and assets; the core only holds the shared settings (API URL,
 * railway ID), the server-side API reader and the routing.
 */
const TRACKOPS_MODULES = ['timetable', 'events'];

foreach (TRACKOPS_MODULES as $trackops_module) {
    require_once TRACKOPS_DIR . "modules/{$trackops_module}/module.php";
}

/** Asset URL with its file's mtime as the version, so edits bust caches without a version bump. */
function trackops_asset(string $path): array
{
    $file = TRACKOPS_DIR . $path;

    return [TRACKOPS_URL . $path, file_exists($file) ? (string) filemtime($file) : TRACKOPS_VERSION];
}
