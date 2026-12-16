<?php
/**
 * Settings → TrackOps: the shared connection every module uses, plus how the widgets look.
 */

defined('ABSPATH') || exit;

const TRACKOPS_OPTION = 'trackops_settings';

/** Saved settings merged over defaults. Keys from older versions may still be saved; nothing reads them. */
function trackops_settings(): array
{
    $saved = get_option(TRACKOPS_OPTION, []);

    return array_merge([
        'railway' => '',
        'api' => TRACKOPS_DEFAULT_API,
        'site_key' => '',
        'book_url' => '',
        'events_path' => 'events',
        'events_title' => 'Events',
        'events_intro' => '',
        'events_view' => 'list',
        'radius' => '',
        'btn_radius' => '',
        'heading_upper' => false,
        'event_days' => 'ring',
        'tt_fares' => true,
        'tt_good_to_know' => true,
        'tt_loco_roster' => true,
        'tt_train_locos' => true,
        'tt_arrive_depart' => true,
        'tt_notes_title' => 'Good to know',
        'tt_notes' => '',
    ], is_array($saved) ? $saved : []);
}

/**
 * The parts of the timetable that can be switched off: setting key => [shortcode attribute, label, help].
 * Each reaches the script as data-{attribute with hyphens}, "1" or "0".
 */
const TRACKOPS_TIMETABLE_PARTS = [
    'tt_fares' => ['fares', 'Fares', 'The fares card beside the calendar.'],
    'tt_good_to_know' => ['good_to_know', 'Good to know', 'Notes for the day, written on its timetables and events in TrackOps.'],
    'tt_loco_roster' => ['loco_roster', 'Loco roster', 'The locos running that day and the trains each one hauls.'],
    'tt_train_locos' => ['train_locos', 'Locos in train headings', 'Each train’s loco, small under the train at the top of the timetable.'],
    'tt_arrive_depart' => ['arrive_depart', 'Arrival and departure times', 'Where a train waits at a station, a row for when it arrives and one for when it leaves. Off, those stations show only the departure.'],
];

/** A site path like "plan/events": lowercase slug segments, no leading or trailing slash. */
function trackops_clean_path(string $value): string
{
    return implode('/', array_filter(array_map('sanitize_title', explode('/', $value))));
}

add_action('admin_menu', function () {
    add_options_page('TrackOps', 'TrackOps', 'manage_options', 'trackops', 'trackops_settings_page');
});

add_action('admin_init', function () {
    register_setting('trackops', TRACKOPS_OPTION, [
        'type' => 'array',
        'sanitize_callback' => function ($input) {
            $input = is_array($input) ? $input : [];
            $api = esc_url_raw(trim($input['api'] ?? ''));
            $px = fn ($v) => is_numeric(trim((string) $v)) ? (string) max(0, min(999, (int) $v)) : '';
            $parts = [];
            foreach (array_keys(TRACKOPS_TIMETABLE_PARTS) as $key) {
                $parts[$key] = ! empty($input[$key]);
            }

            return [
                'railway' => preg_replace('/\D/', '', (string) ($input['railway'] ?? '')),
                'api' => $api !== '' ? untrailingslashit($api) : TRACKOPS_DEFAULT_API,
                'site_key' => preg_replace('/[^A-Za-z0-9_]/', '', (string) ($input['site_key'] ?? '')),
                'book_url' => esc_url_raw(trim($input['book_url'] ?? '')),
                'events_path' => trackops_clean_path((string) ($input['events_path'] ?? '')) ?: 'events',
                'events_title' => sanitize_text_field($input['events_title'] ?? '') ?: 'Events',
                'events_intro' => wp_kses_post(trim($input['events_intro'] ?? '')),
                'events_view' => ($input['events_view'] ?? '') === 'grid' ? 'grid' : 'list',
                'radius' => $px($input['radius'] ?? ''),
                'btn_radius' => $px($input['btn_radius'] ?? ''),
                'heading_upper' => ! empty($input['heading_upper']),
                'event_days' => ($input['event_days'] ?? '') === 'fill' ? 'fill' : 'ring',
                'tt_notes_title' => sanitize_text_field($input['tt_notes_title'] ?? '') ?: 'Good to know',
                'tt_notes' => wp_kses_post(trim($input['tt_notes'] ?? '')),
            ] + $parts;
        },
    ]);
});

// A new connection key means TrackOps is about to start telling the site about changes. Pages
// cached before then were never noted (includes/changes.php), so clear them all once and let each
// be noted as it's rebuilt. New Good to know notes are printed into every timetable page, so those
// clear the cache too.
add_action('update_option_' . TRACKOPS_OPTION, function ($old, $new) {
    $old = is_array($old) ? $old : [];
    $new = is_array($new) ? $new : [];
    $key = (string) ($new['site_key'] ?? '');
    $keyChanged = $key !== '' && $key !== (string) ($old['site_key'] ?? '');
    $notesChanged = array_intersect_key($old, ['tt_notes' => 1, 'tt_notes_title' => 1]) != array_intersect_key($new, ['tt_notes' => 1, 'tt_notes_title' => 1]);
    if ($keyChanged || $notesChanged) {
        trackops_purge_all();
    }
}, 10, 2);

/**
 * How long Super Page Cache lets browsers keep a page, or null without it. It builds the header
 * itself - partly in a drop-in that runs before any plugin - so it can only be pointed out here.
 */
function trackops_browser_cache_seconds(): ?int
{
    $store = 'SPC\\Services\\Settings_Store';
    if (! class_exists($store) || ! method_exists($store, 'get_instance')) {
        return null;
    }

    try {
        return (int) $store::get_instance()->get('cf_browser_maxage', 60);
    } catch (\Throwable $e) {
        return null;
    }
}

function trackops_settings_page(): void
{
    $s = trackops_settings();
    $name = TRACKOPS_OPTION;
    $field = fn ($key) => esc_attr("{$name}[{$key}]");
    $last = get_option('trackops_last_notice');
    $browserCache = trackops_browser_cache_seconds();
    $heard = [
        'test' => 'Test',
        'change' => 'Change notice',
        'midnight' => 'Midnight clear',
    ];
    ?>
    <div class="wrap">
        <h1>TrackOps</h1>
        <form method="post" action="options.php">
            <?php settings_fields('trackops'); ?>

            <h2>Connection</h2>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="trackops-railway">Railway ID</label></th>
                    <td>
                        <input id="trackops-railway" name="<?php echo $field('railway'); ?>" type="text" inputmode="numeric" class="small-text" value="<?php echo esc_attr($s['railway']); ?>">
                        <p class="description">Your railway's ID in TrackOps.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="trackops-book">Booking page</label></th>
                    <td>
                        <input id="trackops-book" name="<?php echo $field('book_url'); ?>" type="url" class="regular-text" value="<?php echo esc_attr($s['book_url']); ?>" placeholder="https://example.org/book/">
                        <p class="description">The page with the TrackOps booking widget. Book buttons link here, straight to the chosen day or event. Leave blank to hide them.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="trackops-events-path">Events page</label></th>
                    <td>
                        <code><?php echo esc_html(home_url('/')); ?></code><input id="trackops-events-path" name="<?php echo $field('events_path'); ?>" type="text" class="regular-text" value="<?php echo esc_attr($s['events_path']); ?>" placeholder="events">
                        <p class="description">Where the plugin shows your upcoming events. Each event's page sits below it. No WordPress page is needed; don't use the address of one you already have.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="trackops-events-title">Events page title</label></th>
                    <td><input id="trackops-events-title" name="<?php echo $field('events_title'); ?>" type="text" class="regular-text" value="<?php echo esc_attr($s['events_title']); ?>" placeholder="Events"></td>
                </tr>
                <tr>
                    <th scope="row"><label for="trackops-events-intro">Events page intro</label></th>
                    <td><textarea id="trackops-events-intro" name="<?php echo $field('events_intro'); ?>" rows="4" class="large-text"><?php echo esc_textarea($s['events_intro']); ?></textarea>
                        <p class="description">Shown above the events. Optional; blank lines start a new paragraph.</p></td>
                </tr>
                <tr>
                    <th scope="row">Events page layout</th>
                    <td>
                        <fieldset><legend class="screen-reader-text">Events page layout</legend>
                            <label><input type="radio" name="<?php echo $field('events_view'); ?>" value="list" <?php checked($s['events_view'], 'list'); ?>> List</label><br>
                            <label><input type="radio" name="<?php echo $field('events_view'); ?>" value="grid" <?php checked($s['events_view'], 'grid'); ?>> Grid</label>
                        </fieldset>
                        <p class="description">How the events page first appears. Visitors can switch between the two.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="trackops-site-key">Connection key</label></th>
                    <td>
                        <input id="trackops-site-key" name="<?php echo $field('site_key'); ?>" type="password" class="regular-text code" value="<?php echo esc_attr($s['site_key']); ?>" autocomplete="off" spellcheck="false" placeholder="whsec_...">
                        <p class="description">From Manage Railway - Websites in TrackOps. With it, TrackOps tells this site the moment something it shows changes, and the pages affected are cleared from the page cache. Saving a new key clears the whole page cache once.</p>
                        <p class="description">TrackOps sends to <code><?php echo esc_html(rest_url('trackops/v1/changed')); ?></code></p>
                        <?php if (is_array($last)) : ?>
                            <p class="description">
                                Last: <?php echo esc_html(($heard[$last['what']] ?? 'Refresh') . ', ' . sprintf('%s ago', human_time_diff((int) $last['at']))); ?>
                                - <?php echo esc_html((string) $last['summary']); ?>
                            </p>
                        <?php elseif ($s['site_key'] !== '') : ?>
                            <p class="description">Nothing heard from TrackOps yet - send a test from TrackOps to check.</p>
                        <?php endif; ?>
                        <?php if ($browserCache !== null && $browserCache > 1) : ?>
                            <div class="notice notice-warning inline"><p>
                                Super Page Cache lets visitors' browsers keep a page for <?php echo esc_html(human_time_diff(0, $browserCache)); ?>, so a change made in TrackOps can take that long to show for someone who has just looked.
                                Set its <strong>Browser cache max-age</strong> to 0, then purge the whole cache so pages already cached pick it up.
                            </p></div>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="trackops-api">API URL</label></th>
                    <td>
                        <input id="trackops-api" name="<?php echo $field('api'); ?>" type="url" class="regular-text" value="<?php echo esc_attr($s['api']); ?>">
                        <p class="description">Only change this for testing. Default: <code><?php echo esc_html(TRACKOPS_DEFAULT_API); ?></code></p>
                    </td>
                </tr>
            </table>

            <h2>Timetable</h2>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row">Show</th>
                    <td>
                        <fieldset><legend class="screen-reader-text">Show</legend>
                            <?php foreach (TRACKOPS_TIMETABLE_PARTS as $key => [, $label, $help]) : ?>
                                <p><label><input name="<?php echo $field($key); ?>" type="checkbox" value="1" <?php checked($s[$key]); ?>> <?php echo esc_html($label); ?></label></p>
                                <p class="description" style="margin: 0 0 10px 24px"><?php echo esc_html($help); ?></p>
                            <?php endforeach; ?>
                        </fieldset>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="trackops-tt-notes-title">Good to know</label></th>
                    <td>
                        <input id="trackops-tt-notes-title" name="<?php echo $field('tt_notes_title'); ?>" type="text" class="regular-text" value="<?php echo esc_attr($s['tt_notes_title']); ?>" placeholder="Good to know" aria-label="Heading">
                        <p class="description">Heading.</p>
                        <textarea id="trackops-tt-notes" name="<?php echo $field('tt_notes'); ?>" rows="6" class="large-text" aria-label="Good to know text"><?php echo esc_textarea($s['tt_notes']); ?></textarea>
                        <p class="description">Shown under the fares beside the calendar, for every day: parking, dogs, accessibility and the like. Blank lines start a new paragraph; links and bold can be written in HTML, e.g. <code>&lt;a href="/visit/"&gt;Plan your visit&lt;/a&gt;</code>. Leave blank to show nothing.</p>
                    </td>
                </tr>
            </table>

            <h2>Layout</h2>
            <p>Colours and fonts come from your railway's branding profile in TrackOps.</p>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="trackops-radius">Card corners</label></th>
                    <td><input id="trackops-radius" name="<?php echo $field('radius'); ?>" type="number" min="0" max="40" class="small-text" value="<?php echo esc_attr($s['radius']); ?>" placeholder="12"> px</td>
                </tr>
                <tr>
                    <th scope="row"><label for="trackops-btn-radius">Button corners</label></th>
                    <td><input id="trackops-btn-radius" name="<?php echo $field('btn_radius'); ?>" type="number" min="0" max="999" class="small-text" value="<?php echo esc_attr($s['btn_radius']); ?>" placeholder="999"> px
                        <p class="description">999 makes round-ended pills.</p></td>
                </tr>
                <tr>
                    <th scope="row">Headings</th>
                    <td><label><input name="<?php echo $field('heading_upper'); ?>" type="checkbox" value="1" <?php checked($s['heading_upper']); ?>> Capitals</label></td>
                </tr>
                <tr>
                    <th scope="row">Event-only days</th>
                    <td>
                        <fieldset><legend class="screen-reader-text">Event-only days</legend>
                            <label><input type="radio" name="<?php echo $field('event_days'); ?>" value="ring" <?php checked($s['event_days'], 'ring'); ?>> Circle outline</label><br>
                            <label><input type="radio" name="<?php echo $field('event_days'); ?>" value="fill" <?php checked($s['event_days'], 'fill'); ?>> Full circle</label>
                        </fieldset>
                        <p class="description">How a day with special events but no regular timetable shows in the phone calendar and list, in the event's colour. An outline keeps it apart from the timetables in the key.</p>
                    </td>
                </tr>
            </table>

            <?php submit_button(); ?>
        </form>
        <h2>Usage</h2>
        <p>Add <code>[trackops_timetable]</code> to any page. It spans the full page width; use <code>[trackops_timetable width="content"]</code> to keep it inside the page's column.</p>
        <p>Each part under Timetable can be switched on or off for one timetable, whatever the setting above: <code>fares</code>, <code>good_to_know</code>, <code>loco_roster</code>, <code>train_locos</code> and <code>arrive_depart</code>, each <code>yes</code> or <code>no</code>. For example <code>[trackops_timetable loco_roster="no"]</code>.</p>
        <p>Events are listed at <a href="<?php echo esc_url(home_url('/' . $s['events_path'] . '/')); ?>"><?php echo esc_html(home_url('/' . $s['events_path'] . '/')); ?></a>.</p>
    </div>
    <?php
}
