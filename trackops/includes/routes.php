<?php
/**
 * Plugin pages: URLs the plugin serves itself, with no WordPress page behind them.
 *
 * A module registers a route under a base path (e.g. "plan/events"). The plugin answers the base
 * path and anything below it, and renders the module's HTML as a virtual page in the theme's own
 * page template, so it gets the site's header, footer and page title like any other page.
 *
 * Rewrite rules are flushed automatically whenever the registered paths change (a setting edit, a
 * deploy that adds a route), so nothing needs re-saving under Settings → Permalinks.
 */

defined('ABSPATH') || exit;

/**
 * An ID no real post will reach, so the virtual page can sit in the object cache under it and
 * get_post($id) finds it (core refuses IDs below 1). Themes look the page up by ID outside the
 * loop for their title and header, so it has to be findable that way.
 */
const TRACKOPS_VIRTUAL_ID = 2147480000;

/** The virtual page's featured image: a remote image dressed as an attachment, so themes show it like any other. */
const TRACKOPS_VIRTUAL_IMAGE_ID = TRACKOPS_VIRTUAL_ID + 1;

/**
 * Register a plugin page.
 *
 * @param string   $name    Route key.
 * @param string   $path    Base path, no leading or trailing slash.
 * @param callable $resolve fn(string $rest): ?array. $rest is '' for the base path, or what came after it.
 *                          Return null for a 404, or ['title' => string, 'html' => string] with optional
 *                          'canonical' (redirects there if the request isn't already on it), 'styles'
 *                          (style handles or URLs to enqueue), 'scripts' (script handles to enqueue),
 *                          'description' (meta description),
 *                          'image' (featured image URL) and 'status' (e.g. 503).
 */
function trackops_add_route(string $name, string $path, callable $resolve): void
{
    $GLOBALS['trackops_routes'][$name] = ['path' => trim($path, '/'), 'resolve' => $resolve];
}

/** The URL of a plugin page: the base path plus an optional rest. */
function trackops_route_url(string $name, string $rest = ''): string
{
    $path = $GLOBALS['trackops_routes'][$name]['path'] ?? '';

    return user_trailingslashit(home_url('/' . $path . ($rest !== '' ? '/' . $rest : '')));
}

add_action('init', function () {
    $routes = $GLOBALS['trackops_routes'] ?? [];

    foreach ($routes as $name => $route) {
        $base = preg_quote($route['path'], '#');
        add_rewrite_rule("^{$base}/?$", 'index.php?trackops_route=' . $name, 'top');
        add_rewrite_rule("^{$base}/(.+?)/?$", 'index.php?trackops_route=' . $name . '&trackops_rest=$matches[1]', 'top');
    }

    $hash = md5(wp_json_encode(array_map(fn ($r) => $r['path'], $routes)));
    if (get_option('trackops_routes_hash') !== $hash) {
        flush_rewrite_rules(false);
        update_option('trackops_routes_hash', $hash);
    }
}, 20);

add_filter('query_vars', function ($vars) {
    $vars[] = 'trackops_route';
    $vars[] = 'trackops_rest';

    return $vars;
});

/** The resolved plugin page for this request: false when it isn't one, null for a 404. */
function trackops_current_page()
{
    return array_key_exists('trackops_page', $GLOBALS) ? $GLOBALS['trackops_page'] : false;
}

// Answer the main query ourselves: no SQL, one virtual page.
add_filter('posts_pre_query', function ($posts, WP_Query $q) {
    if (! $q->is_main_query() || ! ($name = $q->get('trackops_route'))) {
        return $posts;
    }

    $route = $GLOBALS['trackops_routes'][$name] ?? null;
    $page = $route ? call_user_func($route['resolve'], (string) $q->get('trackops_rest')) : null;
    $GLOBALS['trackops_page'] = $page;

    if (! $page) {
        $q->set_404();

        return [];
    }

    $rest = (string) $q->get('trackops_rest');
    $post = new WP_Post((object) [
        'ID' => TRACKOPS_VIRTUAL_ID,
        'post_type' => 'page',
        'post_status' => 'publish',
        'post_title' => $page['title'],
        'post_name' => $route['path'] . ($rest !== '' ? '/' . $rest : ''),
        'post_content' => '',
        'post_excerpt' => '',
        'post_parent' => 0,
        'post_author' => 0,
        'post_date' => current_time('mysql'),
        'post_date_gmt' => current_time('mysql', true),
        'post_modified' => current_time('mysql'),
        'post_modified_gmt' => current_time('mysql', true),
        'comment_status' => 'closed',
        'ping_status' => 'closed',
        'comment_count' => 0,
        'filter' => 'raw',
    ]);
    wp_cache_set(TRACKOPS_VIRTUAL_ID, $post, 'posts');

    if (! empty($page['image'])) {
        $type = wp_check_filetype(strtok($page['image'], '?'));
        wp_cache_set(TRACKOPS_VIRTUAL_IMAGE_ID, new WP_Post((object) [
            'ID' => TRACKOPS_VIRTUAL_IMAGE_ID,
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'post_mime_type' => $type['type'] ?: 'image/jpeg',
            'post_parent' => TRACKOPS_VIRTUAL_ID,
            'post_title' => $page['title'],
            'guid' => $page['image'],
            'filter' => 'raw',
        ]), 'posts');
    }

    $q->is_page = true;
    $q->is_singular = true;
    $q->is_home = false;
    $q->is_archive = false;
    $q->is_404 = false;
    $q->queried_object = $post;
    $q->queried_object_id = TRACKOPS_VIRTUAL_ID;
    $q->found_posts = 1;
    $q->max_num_pages = 1;

    return [$post];
}, 10, 2);

// WordPress would otherwise decide the status itself; ours is already known.
add_filter('pre_handle_404', function ($handled, WP_Query $q) {
    $page = trackops_current_page();
    if ($page === false) {
        return $handled;
    }
    if ($page === null) {
        $q->set_404();
        status_header(404);
        nocache_headers();
    } else {
        status_header($page['status'] ?? 200);
    }

    return true;
}, 10, 2);

// Our canonical, not WordPress's guess at one.
add_filter('redirect_canonical', fn ($url) => trackops_current_page() === false ? $url : false);

add_action('template_redirect', function () {
    $page = trackops_current_page();
    if (empty($page['canonical'])) {
        return;
    }
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
    $here = rawurldecode((string) wp_parse_url($uri, PHP_URL_PATH));
    $there = (string) wp_parse_url($page['canonical'], PHP_URL_PATH);
    if (untrailingslashit($here) !== untrailingslashit($there)) {
        $query = wp_parse_url($uri, PHP_URL_QUERY);
        // The address follows the event's name, so where it points can change - and back again.
        // A kept 301 would then send browsers (and Cloudflare, which caches a 301 sent without
        // headers) round in a loop between an old address and a new one.
        nocache_headers();
        wp_safe_redirect($page['canonical'] . ($query ? '?' . $query : ''), 301);
        exit;
    }
});

add_action('wp_enqueue_scripts', function () {
    $page = trackops_current_page();
    foreach ($page['styles'] ?? [] as $i => $style) {
        if (str_contains($style, '://')) {
            wp_enqueue_style('trackops-route-' . $i, $style, [], null);
        } else {
            wp_enqueue_style($style);
        }
    }
    foreach ($page['scripts'] ?? [] as $script) {
        wp_enqueue_script($script);
    }
}, 20);

add_action('wp', function () {
    $page = trackops_current_page();
    if (! $page) {
        return;
    }
    // Core's canonical and shortlink look the post up by ID and would print nothing useful.
    remove_action('wp_head', 'rel_canonical');
    remove_action('wp_head', 'wp_shortlink_wp_head');
    add_action('wp_head', function () use ($page) {
        if (! empty($page['canonical'])) {
            printf('<link rel="canonical" href="%s">' . "\n", esc_url($page['canonical']));
        }
        if (! empty($page['description'])) {
            printf('<meta name="description" content="%s">' . "\n", esc_attr($page['description']));
        }
    });
});

// The page's HTML goes in last, after wpautop and friends, which would otherwise rewrite it.
add_filter('the_content', function ($content) {
    $page = trackops_current_page();

    return $page && get_the_ID() === TRACKOPS_VIRTUAL_ID ? $page['html'] : $content;
}, PHP_INT_MAX);

/*
 * Featured image: a page's 'image' becomes the virtual page's post thumbnail, so the theme puts it
 * wherever it puts featured images (SVR: the header banner) and SEO plugins pick it up for og:image.
 * Core is told the attachment's file and URL are the remote image, and to serve it at its own size.
 */
function trackops_virtual_image(int $id): string
{
    $page = trackops_current_page();

    return $id === TRACKOPS_VIRTUAL_IMAGE_ID && ! empty($page['image']) ? $page['image'] : '';
}

add_filter('post_thumbnail_id', function ($thumb, $post) {
    $page = trackops_current_page();
    $id = $post instanceof WP_Post ? $post->ID : (int) $post;

    return $id === TRACKOPS_VIRTUAL_ID && ! empty($page['image']) ? TRACKOPS_VIRTUAL_IMAGE_ID : $thumb;
}, 10, 2);
add_filter('get_attached_file', fn ($file, $id) => trackops_virtual_image((int) $id) ?: $file, 10, 2);
add_filter('wp_get_attachment_url', fn ($url, $id) => trackops_virtual_image((int) $id) ?: $url, 10, 2);
add_filter('image_downsize', function ($out, $id) {
    $url = trackops_virtual_image((int) $id);

    return $url ? [$url, 0, 0, false] : $out;
}, 10, 2);

// No "Edit page" link to a post that doesn't exist.
add_filter('get_edit_post_link', fn ($link, $id) => (int) $id === TRACKOPS_VIRTUAL_ID ? '' : $link, 10, 2);

/**
 * Other plugins write post meta for whatever page is being viewed (Spectra caches its CSS per post,
 * for one). The virtual posts have no row, so stop those writes before they reach the database or
 * anyone else's meta filters. The Events Calendar Pro takes every ID above 10,000,000 for one of its
 * provisional occurrence IDs, and its update filter fails to unhook itself and recurses until PHP
 * runs out of memory: without this, the plugin pages fatal on any site running it.
 */
$trackops_no_virtual_meta = fn ($check, $id) => in_array((int) $id, [TRACKOPS_VIRTUAL_ID, TRACKOPS_VIRTUAL_IMAGE_ID], true) ? false : $check;
foreach (['add', 'update', 'delete'] as $trackops_meta_op) {
    add_filter("{$trackops_meta_op}_post_metadata", $trackops_no_virtual_meta, -100, 2);
}

/**
 * Themify themes can hide page titles site-wide and let each page turn its own back on (its "Hide page title"
 * page option, kept in post meta). A plugin page has no options, so it would lose its only heading: say no.
 */
add_filter('get_post_metadata', fn ($value, $id, $key) => (int) $id === TRACKOPS_VIRTUAL_ID && $key === 'hide_page_title' ? ['no'] : $value, 10, 3);
