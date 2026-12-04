<?php
/**
 * Timetable module: [trackops_timetable] — month calendar with fares, each day's full timetable in a modal.
 *
 * WordPress only prints an empty mount; the browser reads the TrackOps public API directly (it allows
 * any origin and caches its own reads), the same way the ticketing widget does.
 */

defined('ABSPATH') || exit;

add_action('wp_enqueue_scripts', function () {
    [$css, $cssVer] = trackops_asset('modules/timetable/assets/timetable.css');
    [$js, $jsVer] = trackops_asset('modules/timetable/assets/timetable.js');
    wp_register_style('trackops-timetable', $css, [], $cssVer);
    $appearance = trackops_appearance_css();
    if ($appearance !== '') {
        wp_add_inline_style('trackops-timetable', $appearance);
    }
    wp_register_script('trackops-timetable', $js, [], $jsVer, ['in_footer' => true, 'strategy' => 'defer']);
});

/** Loading wireframe of the calendar, shown until the script has the data. Keep in step with SKELETON in timetable.js. */
function trackops_timetable_skeleton(): string
{
    return '<div class="trackops-frame"><div class="trackops-skel" aria-busy="true" aria-label="Loading timetable">'
        . '<div class="trackops-skel-main trackops-cal-main"><div class="trackops-skel-head"><i></i><b></b><b></b></div>'
        . '<div class="trackops-skel-grid">' . str_repeat('<i></i>', 35) . '</div></div>'
        . '<div class="trackops-skel-side"><i></i>' . str_repeat('<b></b>', 7) . '</div></div></div>';
}

add_shortcode('trackops_timetable', function ($atts) {
    $s = trackops_settings();
    $defaults = [
        'railway' => $s['railway'],
        'book_url' => $s['book_url'],
        // "full" breaks out of the theme's content column to the page edges; "content" stays inside it.
        'width' => 'full',
    ];
    // Each part of a day's timetable: the setting, unless the shortcode says yes or no.
    foreach (TRACKOPS_TIMETABLE_PARTS as $key => [$attr]) {
        $defaults[$attr] = $s[$key] ? 'yes' : 'no';
    }
    $atts = shortcode_atts($defaults, $atts, 'trackops_timetable');
    $show = [];
    foreach (TRACKOPS_TIMETABLE_PARTS as $key => [$attr]) {
        $show[$attr] = filter_var($atts[$attr], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool) $s[$key];
    }

    $railway = preg_replace('/\D/', '', (string) $atts['railway']);

    if ($railway === '') {
        return current_user_can('manage_options')
            ? '<p><strong>TrackOps timetable:</strong> set your Railway ID under Settings → TrackOps.</p>'
            : '';
    }

    wp_enqueue_style('trackops-timetable');
    wp_enqueue_script('trackops-timetable');

    return sprintf(
        '<div class="trackops-timetable%s" data-trackops-timetable data-api="%s" data-railway="%s" data-book="%s" data-events="%s" data-branding="%s"'
            . ' data-opening-times="%s" data-good-to-know="%s" data-loco-roster="%s" data-train-locos="%s">' . trackops_timetable_skeleton() . '</div>',
        $atts['width'] === 'content' ? '' : ' trackops-bleed',
        esc_attr($s['api']),
        esc_attr($railway),
        esc_attr(esc_url($atts['book_url'])),
        esc_attr(esc_url(trackops_route_url('events'))),
        $s['use_branding'] ? '1' : '0',
        $show['opening_times'] ? '1' : '0',
        $show['good_to_know'] ? '1' : '0',
        $show['loco_roster'] ? '1' : '0',
        $show['train_locos'] ? '1' : '0',
    );
});
