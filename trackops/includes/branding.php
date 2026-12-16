<?php
/**
 * The widgets' look: colours and fonts from the railway's ticketing branding profile in TrackOps, plus the
 * Layout settings, as CSS variables on .trackops-timetable and .trackops-events.
 *
 * Read server-side so the page arrives in the railway's colours (no flash of the defaults), and only on a page that
 * prints one of the widgets' stylesheets. The branding is kept for ten minutes; if TrackOps can't be reached the
 * last good copy is used, and with none the widgets keep their default look.
 */

defined('ABSPATH') || exit;

/** Stylesheets that draw with the --trackops-* variables. */
const TRACKOPS_THEMED_STYLES = ['trackops-timetable', 'trackops-events'];

/** Font names that need no download: CSS generic families and fonts every system has. Lowercase. */
const TRACKOPS_LOCAL_FONTS = [
    'serif', 'sans-serif', 'monospace', 'cursive', 'fantasy', 'system-ui', 'ui-serif', 'ui-sans-serif',
    'ui-monospace', 'ui-rounded', 'math', 'emoji', 'fangsong', '-apple-system', 'blinkmacsystemfont',
    'arial', 'helvetica', 'helvetica neue', 'georgia', 'times', 'times new roman', 'verdana', 'tahoma',
    'trebuchet ms', 'courier', 'courier new', 'segoe ui', 'garamond', 'palatino', 'palatino linotype',
    'book antiqua', 'lucida grande', 'lucida sans unicode', 'impact', 'gill sans',
];

/** CSS keywords that must stay unquoted in a font stack. */
const TRACKOPS_FONT_KEYWORDS = [
    'serif', 'sans-serif', 'monospace', 'cursive', 'fantasy', 'system-ui', 'ui-serif', 'ui-sans-serif',
    'ui-monospace', 'ui-rounded', 'math', 'emoji', 'fangsong', '-apple-system',
];

/** "#abc" or "#aabbcc" as "#aabbcc", anything else as ''. */
function trackops_hex($value): string
{
    if (! is_string($value) || ! preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', trim($value), $m)) {
        return '';
    }
    $h = strtolower($m[1]);

    return '#' . (strlen($h) === 3 ? $h[0] . $h[0] . $h[1] . $h[1] . $h[2] . $h[2] : $h);
}

/** WCAG relative luminance of a "#aabbcc" colour. */
function trackops_luminance(string $hex): float
{
    $c = array_map(function ($n) use ($hex) {
        $v = hexdec(substr($hex, $n, 2)) / 255;

        return $v <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
    }, [1, 3, 5]);

    return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
}

/** White text on the primary colour, as the booking widget uses, unless the colour is too pale to read it on. */
function trackops_on_primary(string $hex): string
{
    return 1.05 / (trackops_luminance($hex) + 0.05) >= 3 ? '#fff' : '#1f1f1f';
}

/** Weight and style words a font name can end in ("Lato Bold"), which are faces of a family, not families. */
const TRACKOPS_FONT_FACE_WORDS = '(?:hairline|thin|extra ?light|ultra ?light|light|regular|normal|book|medium|semi ?bold|demi ?bold|bold|extra ?bold|ultra ?bold|black|heavy|italic|oblique)';

/** "Lato Bold" as "Lato": the family a face name belongs to, or '' if the name isn't a face name. */
function trackops_font_family_of(string $name): string
{
    $family = trim(preg_replace('/(?:\s+' . TRACKOPS_FONT_FACE_WORDS . ')+$/i', '', $name));

    return $family !== '' && $family !== $name ? $family : '';
}

/**
 * A font stack from TrackOps, rebuilt from its family names with only safe characters, each name quoted.
 * A face name ("Lato Bold") is followed by its family ("Lato"), which is what a page or Google Fonts knows it by.
 *
 * @return array{0: string, 1: string} the CSS stack ('' if nothing usable) and its first family name, as given
 */
function trackops_font_stack($value): array
{
    $names = [];
    foreach (explode(',', is_string($value) ? $value : '') as $part) {
        $name = trim(preg_replace('/\s+/', ' ', preg_replace('/[^A-Za-z0-9 _-]/', '', $part)));
        if ($name !== '') {
            $names[] = $name;
            if ($family = trackops_font_family_of($name)) {
                $names[] = $family;
            }
        }
    }
    $names = array_values(array_unique($names));
    $css = array_map(fn ($n) => in_array(strtolower($n), TRACKOPS_FONT_KEYWORDS, true) ? strtolower($n) : '"' . $n . '"', $names);

    return [implode(', ', $css), $names[0] ?? ''];
}

/**
 * The Google Fonts stylesheet for a font name from TrackOps, or '' if Google has no such family.
 *
 * Google refuses a request for a family it doesn't have, so the name as given is tried first, then the family of a
 * face name: "Shadows Into Light" is a family, "Lato Bold" is a face of Lato. Regular, medium and bold are asked for
 * (Google sends the nearest it has). The answer is kept for a week, or a day if Google couldn't be reached, in which
 * case the stylesheet for the name as given is printed anyway.
 */
function trackops_google_font_url(string $name): string
{
    $key = 'trackops_gfont_' . md5(strtolower($name));
    $cached = get_transient($key);
    if (is_array($cached)) {
        return $cached['url'];
    }
    $url = fn ($family) => 'https://fonts.googleapis.com/css2?family=' . str_replace(' ', '+', $family) . ':wght@400;500;700&display=swap';
    $found = '';
    $life = WEEK_IN_SECONDS;
    foreach (array_filter([$name, trackops_font_family_of($name)]) as $family) {
        $code = wp_remote_retrieve_response_code(wp_remote_head($url($family), ['timeout' => 3]));
        if ($code === 200) {
            $found = $url($family);
            break;
        }
        if ($code === '') {
            // Couldn't reach Google: carry on as before rather than wait on it again, and ask again tomorrow.
            [$found, $life] = [$url($name), DAY_IN_SECONDS];
            break;
        }
    }
    set_transient($key, ['url' => $found], $life);

    return $found;
}

/**
 * The branding profile's colours and fonts as CSS variables, and the Google Fonts stylesheets its fonts need.
 *
 * @return array{0: array<string, string>, 1: string[]}
 */
function trackops_brand(): array
{
    $r = trackops_api_get('ticketing/config', 10 * MINUTE_IN_SECONDS, 3);
    $b = $r['status'] === 200 && is_array($r['body']['branding'] ?? null) ? $r['body']['branding'] : [];
    $vars = [];

    foreach (['primary', 'secondary', 'accent', 'text', 'surface'] as $key) {
        if ($hex = trackops_hex($b[$key] ?? null)) {
            $vars["--trackops-{$key}"] = $hex;
        }
    }
    // The header band and headings already follow primary and text (see the defaults in timetable.css).
    if (isset($vars['--trackops-primary'])) {
        $vars['--trackops-on-primary'] = trackops_on_primary($vars['--trackops-primary']);
    }
    // Faint text and lines are shades between the text and card colours, as the defaults are.
    if (isset($vars['--trackops-text']) || isset($vars['--trackops-surface'])) {
        $vars['--trackops-muted'] = 'color-mix(in srgb, var(--trackops-text) 65%, var(--trackops-surface))';
        $vars['--trackops-line'] = 'color-mix(in srgb, var(--trackops-text) 12%, var(--trackops-surface))';
    }

    $fonts = [];
    foreach (['fontHeading' => '--trackops-heading', 'fontBody' => '--trackops-body'] as $key => $var) {
        [$stack, $first] = trackops_font_stack($b[$key] ?? null);
        if ($stack === '') {
            continue;
        }
        $vars[$var] = $stack;
        // Only the first family is the railway's choice; the rest are fallbacks.
        $local = in_array(strtolower(trackops_font_family_of($first) ?: $first), TRACKOPS_LOCAL_FONTS, true);
        if (! $local && ($url = trackops_google_font_url($first))) {
            $fonts[$url] = $url;
        }
    }

    return [$vars, array_values($fonts)];
}

/** The Layout settings as CSS variables. */
function trackops_layout_vars(): array
{
    $s = trackops_settings();
    $vars = [];
    if ($s['radius'] !== '') {
        $vars['--trackops-radius'] = (int) $s['radius'] . 'px';
    }
    if ($s['btn_radius'] !== '') {
        $vars['--trackops-btn-radius'] = (int) $s['btn_radius'] . 'px';
    }
    if ($s['heading_upper']) {
        $vars['--trackops-heading-case'] = 'uppercase';
    }

    return $vars;
}

/** Branding in the trackops-brand layer, Layout settings above it in trackops-settings (see timetable.css). */
function trackops_appearance_css(array $brand): string
{
    $rule = function (string $layer, array $vars) {
        $decl = implode(' ', array_map(fn ($k, $v) => "{$k}: {$v};", array_keys($vars), $vars));

        return $vars ? "\n@layer {$layer} { .trackops-timetable, .trackops-events { {$decl} } }" : '';
    };
    $css = $rule('trackops-brand', $brand) . $rule('trackops-settings', trackops_layout_vars());

    return $css === '' ? '' : '@layer trackops-defaults, trackops-brand, trackops-settings;' . $css;
}

// Just before the first widget stylesheet prints, attach the variables to it and print the fonts ahead of it. Done
// here rather than when the stylesheets register, so only a page with a widget on it reads the branding.
add_filter('print_styles_array', function ($todo) {
    static $done = false;
    $todo = array_values((array) $todo);
    $handle = current(array_intersect($todo, TRACKOPS_THEMED_STYLES));
    if ($done || $handle === false) {
        return $todo;
    }
    $done = true;

    [$brand, $fonts] = trackops_brand();
    $css = trackops_appearance_css($brand);
    if ($css !== '') {
        wp_add_inline_style($handle, $css);
    }
    $fontHandles = [];
    foreach ($fonts as $i => $url) {
        wp_register_style("trackops-font-{$i}", $url, [], null);
        $fontHandles[] = "trackops-font-{$i}";
    }
    array_splice($todo, array_search($handle, $todo, true), 0, $fontHandles);

    return $todo;
});
