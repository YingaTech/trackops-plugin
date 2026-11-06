<?php
/**
 * Settings → TrackOps: the shared connection every module uses, plus how the widgets look.
 */

defined('ABSPATH') || exit;

const TRACKOPS_OPTION = 'trackops_settings';

/**
 * Appearance fields: key => [label, CSS variable, help]. Blank means "use the plugin's default".
 * Colours are hex; the rest are typed below.
 */
const TRACKOPS_COLOURS = [
    'primary' => ['Main colour', '--trackops-primary', 'Buttons, today and links.'],
    'on_primary' => ['Text on main colour', '--trackops-on-primary', 'Usually white.'],
    'header' => ['Header colour', '--trackops-header', 'The band across the top of a day’s timetable when the day has no timetable colour. Blank uses the main colour.'],
    'secondary' => ['Highlight colour', '--trackops-secondary', 'Special event markers and tags.'],
    'text' => ['Text', '--trackops-text', ''],
    'heading' => ['Headings', '--trackops-heading-color', 'Blank uses the text colour.'],
    'muted' => ['Faint text', '--trackops-muted', 'Labels and secondary details.'],
    'line' => ['Lines', '--trackops-line', 'Borders and dividers. Table stripes and soft fills are a lighter shade of it.'],
    'surface' => ['Card background', '--trackops-surface', 'Usually white.'],
];

/** Saved settings merged over defaults. */
function trackops_settings(): array
{
    $saved = get_option(TRACKOPS_OPTION, []);

    return array_merge([
        'railway' => '',
        'api' => TRACKOPS_DEFAULT_API,
        'book_url' => '',
        'colours' => [],
        'radius' => '',
        'btn_radius' => '',
        'font_heading' => '',
        'font_body' => '',
        'heading_upper' => false,
        'use_branding' => false,
    ], is_array($saved) ? $saved : []);
}

/** A CSS font-family list, or a var(--…) reference to a theme preset. Nothing that could close the rule. */
function trackops_clean_font(string $value): string
{
    return trim(preg_replace('/[^A-Za-z0-9 ,\'"()\-_]/', '', $value));
}

/** The Appearance settings as CSS variables, in the layer above TrackOps branding (see timetable.css). */
function trackops_appearance_css(): string
{
    $s = trackops_settings();
    $vars = [];

    foreach (TRACKOPS_COLOURS as $key => [, $var]) {
        if (! empty($s['colours'][$key])) {
            $vars[$var] = $s['colours'][$key];
        }
    }
    if ($s['radius'] !== '') {
        $vars['--trackops-radius'] = (int) $s['radius'] . 'px';
    }
    if ($s['btn_radius'] !== '') {
        $vars['--trackops-btn-radius'] = (int) $s['btn_radius'] . 'px';
    }
    if ($s['font_heading'] !== '') {
        $vars['--trackops-heading'] = $s['font_heading'];
    }
    if ($s['font_body'] !== '') {
        $vars['--trackops-body'] = $s['font_body'];
    }
    if ($s['heading_upper']) {
        $vars['--trackops-heading-case'] = 'uppercase';
    }

    if (! $vars) {
        return '';
    }

    $decl = implode(' ', array_map(fn ($k, $v) => "{$k}: {$v};", array_keys($vars), $vars));

    return "@layer trackops-defaults, trackops-brand, trackops-settings;\n@layer trackops-settings { .trackops-timetable { {$decl} } }";
}

add_action('admin_menu', function () {
    add_options_page('TrackOps', 'TrackOps', 'manage_options', 'trackops', 'trackops_settings_page');
});

add_action('admin_enqueue_scripts', function ($hook) {
    if ($hook !== 'settings_page_trackops') {
        return;
    }
    wp_enqueue_style('wp-color-picker');
    wp_enqueue_script('wp-color-picker');
    wp_add_inline_script('wp-color-picker', 'jQuery(function ($) { $(".trackops-colour").wpColorPicker(); });');
});

add_action('admin_init', function () {
    register_setting('trackops', TRACKOPS_OPTION, [
        'type' => 'array',
        'sanitize_callback' => function ($input) {
            $input = is_array($input) ? $input : [];
            $api = esc_url_raw(trim($input['api'] ?? ''));
            $colours = [];
            foreach (array_keys(TRACKOPS_COLOURS) as $key) {
                $hex = sanitize_hex_color(trim($input['colours'][$key] ?? ''));
                if ($hex) {
                    $colours[$key] = $hex;
                }
            }
            $px = fn ($v) => is_numeric(trim((string) $v)) ? (string) max(0, min(999, (int) $v)) : '';

            return [
                'railway' => preg_replace('/\D/', '', (string) ($input['railway'] ?? '')),
                'api' => $api !== '' ? untrailingslashit($api) : TRACKOPS_DEFAULT_API,
                'book_url' => esc_url_raw(trim($input['book_url'] ?? '')),
                'colours' => $colours,
                'radius' => $px($input['radius'] ?? ''),
                'btn_radius' => $px($input['btn_radius'] ?? ''),
                'font_heading' => trackops_clean_font((string) ($input['font_heading'] ?? '')),
                'font_body' => trackops_clean_font((string) ($input['font_body'] ?? '')),
                'heading_upper' => ! empty($input['heading_upper']),
                'use_branding' => ! empty($input['use_branding']),
            ];
        },
    ]);
});

function trackops_settings_page(): void
{
    $s = trackops_settings();
    $name = TRACKOPS_OPTION;
    $field = fn ($key) => esc_attr("{$name}[{$key}]");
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
                    <th scope="row"><label for="trackops-api">API URL</label></th>
                    <td>
                        <input id="trackops-api" name="<?php echo $field('api'); ?>" type="url" class="regular-text" value="<?php echo esc_attr($s['api']); ?>">
                        <p class="description">Only change this for testing. Default: <code><?php echo esc_html(TRACKOPS_DEFAULT_API); ?></code></p>
                    </td>
                </tr>
            </table>

            <h2>Appearance</h2>
            <p>Match these to your site. Leave any blank to use the default. Timetable and event colours from TrackOps only appear as small dots and icons.</p>
            <table class="form-table" role="presentation">
                <?php foreach (TRACKOPS_COLOURS as $key => [$label, , $help]) : ?>
                    <tr>
                        <th scope="row"><?php echo esc_html($label); ?></th>
                        <td>
                            <input name="<?php echo $field("colours][{$key}"); ?>" type="text" class="trackops-colour" value="<?php echo esc_attr($s['colours'][$key] ?? ''); ?>">
                            <?php if ($help) : ?><p class="description"><?php echo esc_html($help); ?></p><?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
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
                    <th scope="row"><label for="trackops-font-heading">Heading font</label></th>
                    <td><input id="trackops-font-heading" name="<?php echo $field('font_heading'); ?>" type="text" class="regular-text" value="<?php echo esc_attr($s['font_heading']); ?>" placeholder="Lato, sans-serif">
                        <p class="description">A CSS font list, or a theme preset like <code>var(--wp--preset--font-family--lato)</code>. Blank uses the page's font.</p></td>
                </tr>
                <tr>
                    <th scope="row"><label for="trackops-font-body">Body font</label></th>
                    <td><input id="trackops-font-body" name="<?php echo $field('font_body'); ?>" type="text" class="regular-text" value="<?php echo esc_attr($s['font_body']); ?>">
                        <p class="description">Blank uses the page's font.</p></td>
                </tr>
                <tr>
                    <th scope="row">Headings</th>
                    <td><label><input name="<?php echo $field('heading_upper'); ?>" type="checkbox" value="1" <?php checked($s['heading_upper']); ?>> Capitals</label></td>
                </tr>
                <tr>
                    <th scope="row">TrackOps branding</th>
                    <td><label><input name="<?php echo $field('use_branding'); ?>" type="checkbox" value="1" <?php checked($s['use_branding']); ?>> Use the railway's colours from TrackOps</label>
                        <p class="description">Applied underneath the colours above, so any colour set here still wins.</p></td>
                </tr>
            </table>

            <?php submit_button(); ?>
        </form>
        <h2>Usage</h2>
        <p>Add <code>[trackops_timetable]</code> to any page. It spans the full page width; use <code>[trackops_timetable width="content"]</code> to keep it inside the page's column.</p>
    </div>
    <?php
}
