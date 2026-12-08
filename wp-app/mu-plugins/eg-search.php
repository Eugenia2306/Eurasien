<?php
/**
 * Plugin Name: EG Search index
 * Description: search-index.json for the site search (dialog on every page): the fixed pages plus everything maintained in WordPress (analyses incl. full-text pages, events, people, videos, pages). Served by eg-render.php (cache, fallback to the last good copy).
 * Author: d4rl1ngt0n
 */

if (!defined('ABSPATH')) {
    exit;
}

/** Plain text, shortened at a word boundary. */
function eg_search_plain($html, $limit = 0)
{
    return function_exists('eg_r_plain') ? eg_r_plain((string) $html, $limit) : trim(wp_strip_all_tags((string) $html));
}

/** German / English text of the first .de / .en span inside a fragment (falls back to the whole fragment). */
function eg_search_pair($fragment)
{
    $de = preg_match('~<span class="de">(.*?)</span>~s', $fragment, $m) ? $m[1] : $fragment;
    $en = preg_match('~<span class="en"[^>]*>(.*?)</span>~s', $fragment, $m) ? $m[1] : '';
    return array(eg_search_plain($de), eg_search_plain($en));
}

/** The fixed pages of the website: heading, description and visible text of the page file. */
function eg_search_static_pages($root)
{
    $quick = array('analysen.html' => 1, 'veranstaltungen.html' => 2, 'regionen.html' => 3, 'mediathek.html' => 4, 'vorstand.html' => 5, 'mitgliedschaft.html' => 6);
    $files = array_merge(glob($root . '/*.html') ?: array(), glob($root . '/themen/*.html') ?: array());
    $out = array();
    foreach ($files as $file) {
        $rel = ltrim(str_replace('\\', '/', substr($file, strlen($root))), '/');
        $base = basename($rel);
        if ($base[0] === '_' || $base === '404.html') {
            continue;
        }
        $html = (string) file_get_contents($file);
        // wording changed in WordPress (Website → Texte, „Seite bearbeiten“) is what visitors read, so search it too
        if (function_exists('eg_pe_apply_live')) {
            $html = eg_pe_apply_live((string) preg_replace('~\.html$~', '', $rel), $html);
        }
        if (function_exists('eg_tx_apply')) {
            $html = eg_tx_apply($html);
        }
        if (preg_match('~<meta name="robots" content="noindex~i', $html)) {
            continue;
        }
        $title = preg_match('~<title>(.*?)</title>~s', $html, $m) ? eg_search_plain(preg_replace('~\s*\|\s*Eurasien Gesellschaft.*$~su', '', $m[1])) : $base;
        $desc = preg_match('~<meta name="description" content="([^"]*)"~', $html, $m) ? html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
        list($h_de, $h_en) = preg_match('~<h1[^>]*>(.*?)</h1>~s', $html, $m) ? eg_search_pair($m[1]) : array('', '');
        list($p_de, $p_en) = preg_match('~<div class="phead">.*?<h1[^>]*>.*?</h1>\s*<p>(.*?)</p>~s', $html, $m) ? eg_search_pair($m[1]) : array('', '');
        $main = preg_match('~<main\b[^>]*>(.*?)</main>~s', $html, $m) ? $m[1] : '';
        // lists filled from WordPress are indexed entry by entry below
        $main = preg_replace('~<script\b.*?</script>|<style\b.*?</style>|<!--(wp:(?:an-list|reg-an:[a-z]+|reg-rec:[a-z]+|media-list|board|people)|ev-prerender|ev-news)-->.*?<!--/\1-->~s', ' ', (string) $main);
        $item = array(
            'k' => 'page', 'u' => $base === 'index.html' && $rel === 'index.html' ? '/' : '/' . $rel,
            't' => $h_de !== '' ? $h_de : $title, 'te' => $h_en,
            'd' => $p_de !== '' ? $p_de : $desc, 'de' => $p_en,
            'x' => eg_search_plain($main, 8000),
        );
        if (isset($quick[$rel])) {
            $item['q'] = $quick[$rel];
        }
        $out[] = $item;
    }
    return $out;
}

/** Everything: fixed pages + WordPress content. Missing parts are skipped (the fixed pages always remain). */
function eg_search_items()
{
    $root = function_exists('eg_render_site_root') ? eg_render_site_root() : (defined('EG_RENDER_ROOT') ? EG_RENDER_ROOT : dirname(ABSPATH));
    $items = eg_search_static_pages($root);
    if (function_exists('eg_an_items')) {
        foreach (eg_an_items() as $it) {
            $url = $it['article'] !== '' ? '/analysen/' . $it['article'] . '.html' : '/analysen.html' . ($it['id'] !== '' ? '#' . $it['id'] : '');
            $items[] = array(
                'k' => 'analysis', 'u' => $url, 't' => $it['title'], 'te' => $it['title_en'],
                'd' => eg_search_plain($it['summary'], 300), 'de' => eg_search_plain($it['summary_en'], 300),
                'x' => trim($it['badge'] . ' ' . $it['byline'] . ' ' . $it['byline_en']),
                'y' => $it['undated'] ? '' : (string) get_post_time('Y-m-d', false, (int) $it['post_id']),
            );
        }
    }
    if (function_exists('eg_render_events')) {
        foreach (eg_render_events() as $ev) {
            if (empty($ev['id']) || empty($ev['title'])) {
                continue;
            }
            $items[] = array(
                'k' => 'event', 'u' => '/veranstaltungen.html#' . $ev['id'], 't' => (string) $ev['title'], 'te' => (string) ($ev['title_en'] ?? ''),
                'd' => eg_search_plain($ev['body_html'] ?? '', 300), 'de' => eg_search_plain($ev['body_html_en'] ?? '', 300),
                'x' => trim(($ev['speaker'] ?? '') . ' ' . ($ev['location'] ?? '') . ' ' . ($ev['badge'] ?? '')),
                'y' => (string) ($ev['date'] ?? ''),
            );
        }
    }
    if (function_exists('eg_ps_people')) {
        foreach (eg_ps_people() as $ps) {
            $items[] = array(
                'k' => 'person', 'u' => '/personen/' . $ps['slug'] . '.html', 't' => $ps['name'], 'te' => '',
                'd' => trim($ps['role'] . ($ps['short'] !== '' ? ' · ' . $ps['short'] : '')),
                'de' => trim($ps['role_en'] . ($ps['short_en'] !== '' ? ' · ' . $ps['short_en'] : '')),
                'x' => eg_search_plain(implode(' ', (array) $ps['bio']), 1200),
            );
        }
    }
    if (function_exists('eg_rec_items')) {
        foreach (eg_rec_items() as $rec) {
            if (empty($rec['in_mediathek'])) {
                continue;
            }
            $items[] = array(
                'k' => 'video', 'u' => '/mediathek.html' . (preg_match('/^[a-z0-9-]+$/', $rec['slug'] ?? '') ? '#rec-' . $rec['slug'] : ''), 't' => $rec['title'], 'te' => $rec['title_en'],
                'd' => eg_search_plain($rec['teaser'] !== '' ? $rec['teaser'] : $rec['by'], 300), 'de' => eg_search_plain($rec['teaser_en'], 300),
                'x' => trim($rec['by'] . ' ' . implode(' ', array_map(static function ($t) {
                    return is_array($t) ? implode(' ', $t) : (string) $t;
                }, (array) $rec['tags']))),
            );
        }
    }
    if (function_exists('eg_sb_pages')) {
        foreach (eg_sb_pages() as $pg) {
            $items[] = array('k' => 'page', 'u' => '/' . $pg['slug'] . '.html', 't' => $pg['title'], 'te' => '', 'd' => eg_search_plain(get_post_field('post_content', $pg['id']), 300), 'de' => '');
        }
    }
    return $items;
}

/** The JSON served as /search-index.json. */
function eg_search_json()
{
    $items = eg_search_items();
    foreach ($items as &$it) {
        $it = array_filter($it, static function ($v) {
            return $v !== '' && $v !== null;
        });
    }
    unset($it);
    $json = wp_json_encode(array('v' => 1, 'items' => array_values($items)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json) || count($items) < 5) {
        throw new RuntimeException('search index incomplete');
    }
    return $json;
}
