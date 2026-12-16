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
    wp_register_script('trackops-timetable', $js, [], $jsVer, ['in_footer' => true, 'strategy' => 'defer']);
});

/** Loading wireframe of the calendar, shown until the script has the data. Keep in step with skeleton() in timetable.js. */
function trackops_timetable_skeleton(bool $fares = true): string
{
    return '<div class="trackops-frame"><div class="trackops-skel' . ($fares ? '' : ' trackops-solo') . '" aria-busy="true" aria-label="Loading timetable">'
        . '<div class="trackops-skel-main trackops-cal-main"><div class="trackops-skel-head"><i></i><b></b><b></b></div>'
        . '<div class="trackops-skel-grid">' . str_repeat('<i></i>', 35) . '</div></div>'
        . ($fares ? '<div class="trackops-skel-side"><i></i>' . str_repeat('<b></b>', 7) . '</div>' : '')
        . '</div></div>';
}

add_shortcode('trackops_timetable', function ($atts) {
    $s = trackops_settings();
    $defaults = [
        'railway' => $s['railway'],
        'book_url' => $s['book_url'],
        // "full" breaks out of the theme's content column to the page edges; "content" stays inside it.
        'width' => 'full',
    ];
    // Each switchable part: the setting, unless the shortcode says yes or no.
    foreach (TRACKOPS_TIMETABLE_PARTS as $key => [$attr]) {
        $defaults[$attr] = $s[$key] ? 'yes' : 'no';
    }
    $atts = shortcode_atts($defaults, $atts, 'trackops_timetable');
    $parts = '';
    $on = [];
    foreach (TRACKOPS_TIMETABLE_PARTS as $key => [$attr]) {
        // filter_var() reads "" as no, but an empty attribute means nothing was chosen.
        $value = trim((string) $atts[$attr]);
        $on[$attr] = ($value === '' ? null : filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)) ?? (bool) $s[$key];
        $parts .= sprintf(' data-%s="%s"', str_replace('_', '-', $attr), $on[$attr] ? '1' : '0');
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
        '<div class="trackops-timetable%s" data-trackops-timetable data-api="%s" data-railway="%s" data-book="%s" data-events="%s" data-event-days="%s" data-tz="%s"%s%s>'
            . trackops_timetable_skeleton($on['fares']) . '</div>',
        $atts['width'] === 'content' ? '' : ' trackops-bleed',
        esc_attr($s['api']),
        esc_attr($railway),
        esc_attr(esc_url($atts['book_url'])),
        esc_attr(esc_url(trackops_route_url('events'))),
        $s['event_days'] === 'fill' ? 'fill' : 'ring',
        // So an on-sale date reads as the same day the events page gives it.
        esc_attr(wp_timezone()->getName()),
        $parts,
        // The site's own Good to know, under the fares.
        $s['tt_notes'] !== '' ? sprintf(' data-notes-title="%s" data-notes="%s"', esc_attr($s['tt_notes_title']), esc_attr(wpautop(wp_kses_post($s['tt_notes'])))) : '',
    );
});
