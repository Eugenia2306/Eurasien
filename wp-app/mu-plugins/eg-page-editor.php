<?php
/**
 * Plugin Name: EG Seiten direkt bearbeiten
 * Description: Administratoren bearbeiten Texte, Links und Bilder direkt auf der Website („✎ Seite bearbeiten“, Adresse mit ?bearbeiten). Änderungen landen zuerst im Entwurf; „Veröffentlichen“ stellt sie online, jede Veröffentlichung bleibt als Fassung erhalten („Verlauf“).
 *
 * How it works:
 * - The page files stay untouched. Every change is stored against the ORIGINAL piece of the file (a key made from its
 *   wording, link or image and its position among identical pieces), so a later change elsewhere in the file keeps it.
 *   If the original piece itself changes, its stored change simply no longer applies.
 * - Pieces inside <main> belong to that page; pieces outside it (footer) are shared by all pages.
 * - Sections of Website → Texte (<!--wp:text:KEY-->) are edited on the page too, but saved into Website → Texte,
 *   so there is only one place for that wording. Lists filled from WordPress (events, analyses, people, videos),
 *   the menu and the logo are not edited here; edit mode labels them with a link to their screen.
 * - Pages are served by eg-render.php: eg_pe_begin / eg_pe_before / eg_pe_after are called around the render.
 */

defined('ABSPATH') || exit;

function eg_pe_cap()
{
    return 'manage_options';
}

/* =====================================================================
 * Login on the website itself
 * WordPress' own login cookie only covers /app/. Administrators get a copy for the whole site (HttpOnly) plus a
 * visible hint cookie that shows the „Seite bearbeiten“ button. The copy is checked like WordPress' own cookie.
 * ===================================================================== */

function eg_pe_cookie()
{
    return 'eg_pe_' . (defined('COOKIEHASH') ? COOKIEHASH : 'site');
}

function eg_pe_cookie_opts($expires, $httponly)
{
    return array(
        'expires'  => (int) $expires,
        'path'     => '/',
        'domain'   => defined('COOKIE_DOMAIN') && COOKIE_DOMAIN ? (string) COOKIE_DOMAIN : '',
        'secure'   => is_ssl(),
        'httponly' => (bool) $httponly,
        'samesite' => 'Lax',
    );
}

function eg_pe_set_cookies($value, $expires)
{
    if (headers_sent()) {
        return;
    }
    setcookie(eg_pe_cookie(), (string) $value, eg_pe_cookie_opts($expires, true));
    setcookie('eg_pe_hint', '1', eg_pe_cookie_opts($expires, false));
}

function eg_pe_clear_cookies()
{
    if (headers_sent()) {
        return;
    }
    setcookie(eg_pe_cookie(), ' ', eg_pe_cookie_opts(time() - YEAR_IN_SECONDS, true));
    setcookie('eg_pe_hint', ' ', eg_pe_cookie_opts(time() - YEAR_IN_SECONDS, false));
}

add_action('set_logged_in_cookie', static function ($cookie, $expire, $expiration, $user_id) {
    unset($expiration);
    if (user_can((int) $user_id, eg_pe_cap())) {
        eg_pe_set_cookies($cookie, $expire);
    } else {
        eg_pe_clear_cookies();
    }
}, 10, 4);

add_action('clear_auth_cookie', 'eg_pe_clear_cookies');

// Administrators who were already logged in get the copy on their next admin screen.
add_action('admin_init', static function () {
    if (wp_doing_ajax() || !defined('LOGGED_IN_COOKIE') || !current_user_can(eg_pe_cap())) {
        return;
    }
    $own = isset($_COOKIE[LOGGED_IN_COOKIE]) ? (string) $_COOKIE[LOGGED_IN_COOKIE] : '';
    $copy = isset($_COOKIE[eg_pe_cookie()]) ? (string) $_COOKIE[eg_pe_cookie()] : '';
    if ($own === '' || $copy === $own) {
        return;
    }
    // WordPress' own cookie may be a session cookie, so the copy is one too (ends when the browser closes).
    eg_pe_set_cookies($own, 0);
});

/**
 * Administrator from the site-wide cookie, for a page outside /app/. Returns the user id, 0 = not logged in,
 * -1 = logged in but not an administrator.
 */
function eg_pe_auth_user()
{
    $c = isset($_COOKIE[eg_pe_cookie()]) ? (string) $_COOKIE[eg_pe_cookie()] : '';
    if ($c === '') {
        return 0;
    }
    $uid = (int) wp_validate_auth_cookie($c, 'logged_in');
    if ($uid < 1) {
        return 0;
    }
    if (!user_can($uid, eg_pe_cap())) {
        return -1;
    }
    // Same session as the REST requests under /app/, so the nonce made here is accepted there.
    $_COOKIE[LOGGED_IN_COOKIE] = $c;
    wp_set_current_user($uid);
    return $uid;
}

/* =====================================================================
 * Pages and storage
 * ===================================================================== */

function eg_pe_root()
{
    if (function_exists('eg_render_site_root')) {
        return eg_render_site_root();
    }
    return defined('EG_RENDER_ROOT') ? EG_RENDER_ROOT : dirname(ABSPATH);
}

/** Page key from a request path: 'index', 'kultur', 'themen/energie', 'personen/uwe-schraps'; '' if not a page address. */
function eg_pe_key_from_path($path)
{
    $p = trim((string) $path, '/');
    $p = (string) preg_replace('~\.html$~', '', $p);
    if ($p === '' || $p === 'index') {
        return 'index';
    }
    return preg_match('#^[a-z0-9][a-z0-9-]{0,80}(/[a-z0-9][a-z0-9-]{0,80})?$#', $p) ? $p : '';
}

/** Folder of a page, for its relative links ('' or 'themen/'). */
function eg_pe_dir($key)
{
    $i = strrpos((string) $key, '/');
    return $i === false ? '' : substr((string) $key, 0, $i + 1);
}

/** The page's own file (its own changes are possible), or ''. Pages made from a shared template have none. */
function eg_pe_page_file($key)
{
    if ($key === '' || strpos(basename($key), '_') === 0) {
        return '';
    }
    $file = eg_pe_root() . '/' . $key . '.html';
    return is_readable($file) ? $file : '';
}

/** Storage of one area: '' = shared parts (footer) of every page, otherwise a page key. */
function eg_pe_opt($scope)
{
    return 'eg_pe_' . ($scope === '' ? '_shared' : str_replace('/', '--', $scope));
}

/** @return array{live:array,draft:array,hist:array} */
function eg_pe_store($scope)
{
    $v = get_option(eg_pe_opt($scope), array());
    $v = is_array($v) ? $v : array();
    return array(
        'live'  => isset($v['live']) && is_array($v['live']) ? $v['live'] : array(),
        'draft' => isset($v['draft']) && is_array($v['draft']) ? $v['draft'] : array(),
        'hist'  => isset($v['hist']) && is_array($v['hist']) ? $v['hist'] : array(),
    );
}

function eg_pe_store_put($scope, array $st)
{
    update_option(eg_pe_opt($scope), $st, false);
}

/** Changes that apply: published ones, plus the draft in edit mode ('reset' = back to the original). */
function eg_pe_effective($scope, $with_draft)
{
    $st = eg_pe_store($scope);
    $map = $st['live'];
    if ($with_draft) {
        foreach ($st['draft'] as $k => $e) {
            if (strpos((string) $k, 'tx') === 0) {
                continue;
            }
            if (is_array($e) && ($e['t'] ?? '') === 'reset') {
                unset($map[$k]);
            } elseif (is_array($e)) {
                $map[$k] = $e;
            }
        }
    }
    return $map;
}

/* =====================================================================
 * Reading a page file: elements, areas and the pieces that can be edited
 * ===================================================================== */

function eg_pe_void($tag)
{
    static $v = array('area' => 1, 'base' => 1, 'br' => 1, 'col' => 1, 'embed' => 1, 'hr' => 1, 'img' => 1, 'input' => 1, 'link' => 1,
        'meta' => 1, 'source' => 1, 'track' => 1, 'wbr' => 1, 'path' => 1, 'circle' => 1, 'rect' => 1, 'line' => 1, 'polyline' => 1,
        'polygon' => 1, 'ellipse' => 1, 'stop' => 1, 'use' => 1);
    return isset($v[$tag]);
}

/** Inline elements a text piece may contain. */
function eg_pe_inline($tag)
{
    static $v = array('a' => 1, 'abbr' => 1, 'b' => 1, 'br' => 1, 'cite' => 1, 'code' => 1, 'em' => 1, 'i' => 1, 'mark' => 1, 'q' => 1,
        's' => 1, 'small' => 1, 'span' => 1, 'strong' => 1, 'sub' => 1, 'sup' => 1, 'time' => 1, 'u' => 1, 'wbr' => 1);
    return isset($v[$tag]);
}

/** Elements whose text can be a piece of its own (when they hold only text and inline elements). */
function eg_pe_texttag($tag)
{
    static $v = array('a' => 1, 'address' => 1, 'b' => 1, 'blockquote' => 1, 'caption' => 1, 'cite' => 1, 'dd' => 1, 'div' => 1, 'dt' => 1,
        'em' => 1, 'figcaption' => 1, 'h1' => 1, 'h2' => 1, 'h3' => 1, 'h4' => 1, 'h5' => 1, 'h6' => 1, 'label' => 1, 'legend' => 1,
        'li' => 1, 'p' => 1, 'small' => 1, 'span' => 1, 'strong' => 1, 'summary' => 1, 'td' => 1, 'th' => 1, 'time' => 1);
    return isset($v[$tag]);
}

/** Never edited here (and nothing inside them). */
function eg_pe_skiptag($tag)
{
    static $v = array('button' => 1, 'canvas' => 1, 'dialog' => 1, 'iframe' => 1, 'input' => 1, 'noscript' => 1, 'object' => 1,
        'option' => 1, 'script' => 1, 'select' => 1, 'style' => 1, 'svg' => 1, 'template' => 1, 'textarea' => 1, 'video' => 1, 'audio' => 1);
    return isset($v[$tag]);
}

/** Value of an attribute in an opening tag's attribute text (raw, entities kept), or null. */
function eg_pe_attr($attrs, $name)
{
    if (!preg_match('~(?:^|\s)' . preg_quote($name, '~') . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))~i', (string) $attrs, $m)) {
        return null;
    }
    if (isset($m[3]) && $m[3] !== '') {
        return $m[3];
    }
    return isset($m[2]) && $m[2] !== '' ? $m[2] : (string) $m[1];
}

function eg_pe_has_class($attrs, $cls)
{
    $c = eg_pe_attr($attrs, 'class');
    return $c !== null && in_array($cls, preg_split('~\s+~', trim($c)), true);
}

/**
 * Element tree of an HTML document (flat list, tolerant of missing end tags).
 * Each node: tag, attrs, start (<), oend (after the opening tag), close (start of the end tag), end, parent, kids.
 * Also returns the comments as [start, end, text].
 */
function eg_pe_parse($html)
{
    $html = (string) $html;
    $len = strlen($html);
    $nodes = array();
    $stack = array();
    $comments = array();
    $re = '~<!--.*?-->|<(/?)([a-zA-Z][a-zA-Z0-9-]*)((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>~s';
    $pos = 0;
    $closes_p = array('address' => 1, 'article' => 1, 'aside' => 1, 'blockquote' => 1, 'details' => 1, 'div' => 1, 'dl' => 1, 'fieldset' => 1,
        'figcaption' => 1, 'figure' => 1, 'footer' => 1, 'form' => 1, 'h1' => 1, 'h2' => 1, 'h3' => 1, 'h4' => 1, 'h5' => 1, 'h6' => 1,
        'header' => 1, 'hr' => 1, 'main' => 1, 'nav' => 1, 'ol' => 1, 'p' => 1, 'pre' => 1, 'section' => 1, 'table' => 1, 'ul' => 1);
    while ($pos < $len && preg_match($re, $html, $m, PREG_OFFSET_CAPTURE, $pos)) {
        $start = $m[0][1];
        $end = $start + strlen($m[0][0]);
        $pos = $end;
        if ($m[0][0][1] === '!') {
            $comments[] = array($start, $end, $m[0][0]);
            continue;
        }
        $tag = strtolower($m[2][0]);
        if ($m[1][0] === '/') {
            for ($i = count($stack) - 1; $i >= 0; $i--) {
                if ($nodes[$stack[$i]]['tag'] !== $tag) {
                    continue;
                }
                for ($j = count($stack) - 1; $j >= $i; $j--) {
                    $n = $stack[$j];
                    $nodes[$n]['close'] = $start;
                    $nodes[$n]['end'] = $j === $i ? $end : $start;
                }
                array_splice($stack, $i);
                break;
            }
            continue;
        }
        $attrs = $m[3][0];
        // implicit end tags of the HTML parser (only the common cases)
        if ($stack) {
            $top = $nodes[$stack[count($stack) - 1]]['tag'];
            if (($top === 'p' && isset($closes_p[$tag])) || ($top === $tag && in_array($tag, array('li', 'dt', 'dd', 'option', 'tr', 'td', 'th'), true))
                || ($top === 'dt' && $tag === 'dd') || ($top === 'dd' && $tag === 'dt')) {
                $n = array_pop($stack);
                $nodes[$n]['close'] = $start;
                $nodes[$n]['end'] = $start;
            }
        }
        $id = count($nodes);
        $parent = $stack ? $stack[count($stack) - 1] : -1;
        $nodes[] = array('tag' => $tag, 'attrs' => $attrs, 'start' => $start, 'oend' => $end, 'close' => -1, 'end' => -1, 'parent' => $parent, 'kids' => array());
        if ($parent >= 0) {
            $nodes[$parent]['kids'][] = $id;
        }
        if (eg_pe_void($tag) || substr(rtrim($attrs), -1) === '/') {
            $nodes[$id]['close'] = $end;
            $nodes[$id]['end'] = $end;
            continue;
        }
        if (in_array($tag, array('script', 'style', 'textarea', 'title'), true)) {
            $c = stripos($html, '</' . $tag, $end);
            $c = $c === false ? $len : $c;
            $ce = strpos($html, '>', $c);
            $ce = $ce === false ? $len : $ce + 1;
            $nodes[$id]['close'] = $c;
            $nodes[$id]['end'] = $ce;
            $pos = $ce;
            continue;
        }
        $stack[] = $id;
    }
    foreach ($stack as $n) {
        $nodes[$n]['close'] = $len;
        $nodes[$n]['end'] = $len;
    }
    return array($nodes, $comments);
}

/**
 * Areas marked with comments: lists filled from WordPress (<!--wp:NAME--> … <!--/wp:NAME-->, <!--ev-NAME-->) and
 * sections of Website → Texte (<!--wp:text:KEY-->). @return array{gen:array<int,array{0:int,1:int,2:string}>,text:array}
 */
function eg_pe_zones(array $comments)
{
    $open = array();
    $out = array('gen' => array(), 'text' => array());
    foreach ($comments as $c) {
        if (!preg_match('~^<!--(/?)((?:wp:[a-z0-9:-]+)|(?:ev-[a-z0-9-]+))-->$~', $c[2], $m)) {
            continue;
        }
        if ($m[1] === '') {
            $open[$m[2]] = $c[1];
            continue;
        }
        if (!isset($open[$m[2]])) {
            continue;
        }
        $kind = strpos($m[2], 'wp:text:') === 0 ? 'text' : 'gen';
        $out[$kind][] = array($open[$m[2]], $c[0], $m[2]);
        unset($open[$m[2]]);
    }
    return $out;
}

/** Root-relative form of a link in a page of folder $dir ('themen/'): 'kultur.html' → '/themen/kultur.html'. */
function eg_pe_abs($u, $dir)
{
    $u = trim((string) $u);
    if ($u === '' || preg_match('~^(?:[a-z][a-z0-9+.-]*:|//|/|#|\?)~i', $u)) {
        return $u;
    }
    $out = array();
    foreach (explode('/', $dir . $u) as $p) {
        if ($p === '..') {
            array_pop($out);
        } elseif ($p !== '.') {
            $out[] = $p;
        }
    }
    return '/' . implode('/', $out);
}

/** Links and image sources inside a piece made root-relative (so a piece reads the same on every page). */
function eg_pe_abs_html($html, $dir)
{
    $out = preg_replace_callback('~(\s(?:href|src)\s*=\s*")([^"]*)"~i', static function ($m) use ($dir) {
        return $m[1] . eg_pe_abs($m[2], $dir) . '"';
    }, (string) $html);
    return is_string($out) ? $out : (string) $html;
}

function eg_pe_norm($html, $dir)
{
    return trim((string) preg_replace('~\s+~u', ' ', eg_pe_abs_html($html, $dir)));
}

function eg_pe_hash($s)
{
    return substr(sha1((string) $s), 0, 12);
}

/**
 * The editable pieces of a page, in document order.
 * Kinds: x = German/English pair (two elements), n = text without language pair, a = link target, i = image.
 * Each: key, t, s (p = this page, g = shared footer area), m (inline|block), n (node ids), and the original values.
 */
function eg_pe_units($html, $dir)
{
    list($nodes, $comments) = eg_pe_parse($html);
    $zones = eg_pe_zones($comments);
    $skip_ranges = array_merge($zones['gen'], $zones['text']);
    $body = -1;
    $main = -1;
    foreach ($nodes as $i => $n) {
        if ($body < 0 && $n['tag'] === 'body') {
            $body = $i;
        }
        if ($main < 0 && $n['tag'] === 'main') {
            $main = $i;
        }
    }
    if ($body < 0) {
        return array();
    }
    $count = count($nodes);
    // bottom-up flags: contains a language element / contains anything but text and inline elements / has letters
    $lang = array_fill(0, $count, false);
    $blocky = array_fill(0, $count, false);
    for ($i = $count - 1; $i >= 0; $i--) {
        $n = $nodes[$i];
        foreach ($n['kids'] as $k) {
            if ($lang[$k] || eg_pe_has_class($nodes[$k]['attrs'], 'de') || eg_pe_has_class($nodes[$k]['attrs'], 'en')) {
                $lang[$i] = true;
            }
            if ($blocky[$k] || !eg_pe_inline($nodes[$k]['tag'])) {
                $blocky[$i] = true;
            }
        }
    }
    $in_zone = static function ($n) use ($skip_ranges) {
        foreach ($skip_ranges as $z) {
            if ($n['start'] >= $z[0] && $n['start'] < $z[1]) {
                return true;
            }
        }
        return false;
    };
    $inner = static function ($n) use ($html) {
        return substr($html, $n['oend'], max(0, $n['close'] - $n['oend']));
    };
    $letters = static function ($s) {
        $t = html_entity_decode(strip_tags((string) $s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return (bool) preg_match('~\p{L}\p{L}~u', $t);
    };
    $scope = static function ($n) use ($nodes, $main) {
        if ($main < 0) {
            return 'p';
        }
        return ($n['start'] >= $nodes[$main]['start'] && $n['start'] < $nodes[$main]['end']) ? 'p' : 'g';
    };
    $units = array();
    $seen = array();
    $add = static function ($base, $u) use (&$units, &$seen) {
        $sk = $u['s'] . $base;
        $seen[$sk] = isset($seen[$sk]) ? $seen[$sk] + 1 : 0;
        $u['key'] = $base . '-' . $seen[$sk];
        $units[] = $u;
    };
    $consumed = array();
    $walk = array_reverse($nodes[$body]['kids']);
    while ($walk) {
        $i = array_pop($walk);
        $n = $nodes[$i];
        if (isset($consumed[$i]) || eg_pe_skiptag($n['tag']) || $in_zone($n)) {
            continue;
        }
        // the site header (menu, logo, language switch) has its own screens
        if ($n['tag'] === 'header' && eg_pe_has_class($n['attrs'], 'hd')) {
            continue;
        }
        if (eg_pe_has_class($n['attrs'], 'ft__logo') || eg_pe_has_class($n['attrs'], 'brand')) {
            continue;
        }
        $is_de = eg_pe_has_class($n['attrs'], 'de');
        $is_en = eg_pe_has_class($n['attrs'], 'en');
        if ($is_de && !$is_en && !$lang[$i]) {
            // German element followed by its English twin (only white space between)
            $sib = $n['parent'] >= 0 ? $nodes[$n['parent']]['kids'] : $nodes[$body]['kids'];
            $pos = array_search($i, $sib, true);
            $j = ($pos !== false && isset($sib[$pos + 1])) ? $sib[$pos + 1] : -1;
            if ($j >= 0) {
                $m = $nodes[$j];
                $gap = substr($html, $n['end'], max(0, $m['start'] - $n['end']));
                if ($m['tag'] === $n['tag'] && eg_pe_has_class($m['attrs'], 'en') && !$lang[$j] && trim($gap) === ''
                    && ($letters($inner($n)) || $letters($inner($m)))) {
                    $consumed[$j] = true;
                    $de = $inner($n);
                    $en = $inner($m);
                    $add('x' . eg_pe_hash(eg_pe_norm($de, $dir) . "\x1f" . eg_pe_norm($en, $dir)), array(
                        't' => 'x', 's' => $scope($n), 'm' => ($blocky[$i] || $blocky[$j]) ? 'block' : 'inline', 'n' => array($i, $j),
                        'o' => array('de' => $de, 'en' => $en),
                    ));
                    continue;
                }
            }
        }
        if ($is_de || $is_en) {
            // a language element without its twin, or one holding more pairs: look inside only
            if (!$lang[$i]) {
                continue;
            }
        }
        if ($n['tag'] === 'a' && eg_pe_attr($n['attrs'], 'href') !== null) {
            $href = (string) eg_pe_attr($n['attrs'], 'href');
            if (!preg_match('~^\s*(javascript:|#$)~i', $href)) {
                $text = trim((string) preg_replace('~\s+~u', ' ', html_entity_decode(strip_tags($inner($n)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
                $add('a' . eg_pe_hash(eg_pe_abs($href, $dir) . "\x1f" . $text), array(
                    't' => 'a', 's' => $scope($n), 'm' => 'inline', 'n' => array($i), 'o' => array('href' => $href),
                ));
            }
        }
        if ($n['tag'] === 'img') {
            $src = (string) eg_pe_attr($n['attrs'], 'src');
            if ($src !== '' && strpos($src, 'data:') !== 0) {
                $add('i' . eg_pe_hash(eg_pe_abs($src, $dir)), array(
                    't' => 'i', 's' => $scope($n), 'm' => 'inline', 'n' => array($i),
                    'o' => array('src' => $src, 'alt' => (string) eg_pe_attr($n['attrs'], 'alt')),
                ));
            }
            continue;
        }
        if (!$is_de && !$is_en && !$lang[$i] && !$blocky[$i] && eg_pe_texttag($n['tag']) && $letters($inner($n))) {
            $v = $inner($n);
            $add('n' . eg_pe_hash(eg_pe_norm($v, $dir)), array('t' => 'n', 's' => $scope($n), 'm' => 'inline', 'n' => array($i), 'o' => array('v' => $v)));
            continue;
        }
        foreach (array_reverse($n['kids']) as $k) {
            $walk[] = $k;
        }
    }
    foreach ($units as &$u) {
        $u['nodes'] = array();
        foreach ($u['n'] as $id) {
            $u['nodes'][] = $nodes[$id];
        }
    }
    unset($u);
    return $units;
}

/* =====================================================================
 * Applying changes (and marking the pieces in edit mode)
 * ===================================================================== */

/** Add attributes to an opening tag. */
function eg_pe_tag_add($open, $attrs)
{
    if (substr($open, -2) === '/>') {
        return rtrim(substr($open, 0, -2)) . $attrs . ' />';
    }
    return substr($open, 0, -1) . $attrs . '>';
}

/** Replace (or add) one attribute in an opening tag. */
function eg_pe_tag_set($open, $name, $value)
{
    $val = $name . '="' . htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8', false) . '"';
    $n = 0;
    $out = preg_replace_callback('~(\s)' . preg_quote($name, '~') . '\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'>]+)~i', static function ($m) use ($val) {
        return $m[1] . $val;
    }, $open, 1, $n);
    if (!is_string($out)) {
        return $open;
    }
    return $n > 0 ? $out : eg_pe_tag_add($open, ' ' . $val);
}

function eg_pe_tag_drop($open, $name)
{
    $out = preg_replace('~\s' . preg_quote($name, '~') . '\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'>]+)~i', '', $open);
    return is_string($out) ? $out : $open;
}

/**
 * Apply changes to a page file and, in edit mode, mark every piece (data-pe attributes).
 * $maps: ['p' => changes of this page, 'g' => shared changes]; $allow_p: false = this page's own pieces are off limits.
 * @return array{html:string,units:array}
 */
function eg_pe_process($html, $dir, array $maps, $mark, $allow_p = true)
{
    $units = eg_pe_units($html, $dir);
    $open = array();   // node start => [start, oend, new opening tag]
    $inner = array();  // node start => [oend, close, new inner html]
    $info = array();
    foreach ($units as $u) {
        if ($u['s'] === 'p' && !$allow_p) {
            continue;
        }
        $map = $maps[$u['s']] ?? array();
        $e = isset($map[$u['key']]) && is_array($map[$u['key']]) && ($map[$u['key']]['t'] ?? '') === $u['t'] ? $map[$u['key']] : null;
        $first = $u['nodes'][0];
        $tagof = static function ($node) use (&$open, $html) {
            return isset($open[$node['start']]) ? $open[$node['start']][2] : substr($html, $node['start'], $node['oend'] - $node['start']);
        };
        if ($u['t'] === 'x') {
            foreach (array('de', 'en') as $li => $l) {
                $node = $u['nodes'][$li];
                if ($e !== null) {
                    $inner[$node['start']] = array($node['oend'], $node['close'], (string) ($e[$l] ?? ''));
                }
                if ($mark) {
                    $open[$node['start']] = array($node['start'], $node['oend'], eg_pe_tag_add($tagof($node),
                        ' data-pe="' . $u['key'] . '@' . $u['s'] . '" data-pe-l="' . $l . '"' . ($u['m'] === 'block' ? ' data-pe-m="block"' : '')));
                }
            }
        } elseif ($u['t'] === 'n') {
            if ($e !== null) {
                $inner[$first['start']] = array($first['oend'], $first['close'], (string) ($e['v'] ?? ''));
            }
            if ($mark) {
                $open[$first['start']] = array($first['start'], $first['oend'], eg_pe_tag_add($tagof($first), ' data-pe="' . $u['key'] . '@' . $u['s'] . '" data-pe-l="*"'));
            }
        } elseif ($u['t'] === 'a') {
            $t = $tagof($first);
            if ($e !== null && (string) ($e['href'] ?? '') !== '') {
                $t = eg_pe_tag_set($t, 'href', (string) $e['href']);
            }
            if ($mark) {
                $t = eg_pe_tag_add($t, ' data-pe-a="' . $u['key'] . '@' . $u['s'] . '"');
            }
            if ($e !== null || $mark) {
                $open[$first['start']] = array($first['start'], $first['oend'], $t);
            }
        } elseif ($u['t'] === 'i') {
            $t = $tagof($first);
            if ($e !== null && (string) ($e['src'] ?? '') !== '') {
                foreach (array('srcset', 'sizes') as $drop) {
                    $t = eg_pe_tag_drop($t, $drop);
                }
                $t = eg_pe_tag_set($t, 'src', (string) $e['src']);
                $t = eg_pe_tag_set($t, 'alt', (string) ($e['alt'] ?? ''));
                if (!empty($e['w']) && !empty($e['h'])) {
                    $t = eg_pe_tag_set($t, 'width', (string) (int) $e['w']);
                    $t = eg_pe_tag_set($t, 'height', (string) (int) $e['h']);
                }
            }
            if ($mark) {
                $t = eg_pe_tag_add($t, ' data-pe-i="' . $u['key'] . '@' . $u['s'] . '"');
            }
            if ($e !== null || $mark) {
                $open[$first['start']] = array($first['start'], $first['oend'], $t);
            }
        }
        if ($mark) {
            $row = array('t' => $u['t'], 's' => $u['s'], 'm' => $u['m']);
            if ($e !== null) {
                $row['o'] = $u['o'];
            }
            $info[$u['key'] . '@' . $u['s']] = $row;
        }
    }
    $edits = array_merge(array_values($open), array_values($inner));
    usort($edits, static function ($a, $b) {
        return $b[0] <=> $a[0];
    });
    $limit = PHP_INT_MAX;
    foreach ($edits as $ed) {
        if ($ed[1] > $limit) {
            continue; // overlapping change (should not happen): keep the file as it is there
        }
        $html = substr_replace($html, $ed[2], $ed[0], $ed[1] - $ed[0]);
        $limit = $ed[0];
    }
    return array('html' => $html, 'units' => $info);
}

/** Published changes for a page file (used by the site search and anywhere else that reads page files). */
function eg_pe_apply_live($key, $html)
{
    try {
        $maps = array('g' => eg_pe_effective('', false), 'p' => eg_pe_page_file($key) !== '' ? eg_pe_effective($key, false) : array());
        if (!$maps['g'] && !$maps['p']) {
            return $html;
        }
        $r = eg_pe_process($html, eg_pe_dir($key), $maps, false);
        return $r['html'];
    } catch (Throwable $e) {
        unset($e);
        return $html;
    }
}

/* =====================================================================
 * Rendering hooks (called by eg-render.php)
 * ===================================================================== */

/** Edit-mode details collected while rendering (units, page). */
function eg_pe_state($set = null)
{
    static $st = array();
    if (is_array($set)) {
        $st = $set;
    }
    return $st;
}

/** Start of a render: which page, edit mode allowed? Returns ['redirect' => url] when edit mode needs a login. */
function eg_pe_begin(array $render)
{
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
    $path = (string) parse_url($uri, PHP_URL_PATH);
    $key = eg_pe_key_from_path($path);
    $file = eg_pe_page_file($key);
    $own = $file !== '' && realpath($file) === realpath((string) $render['template']);
    $ctx = array('key' => $key, 'own' => $own, 'dir' => eg_pe_dir($key), 'edit' => !empty($render['edit']),
        'page' => (string) $render['page'], 'slug' => (string) $render['slug'], 'path' => $path);
    if ($ctx['edit']) {
        $uid = eg_pe_auth_user();
        $here = set_url_scheme('https://' . (string) parse_url(home_url('/'), PHP_URL_HOST) . $path);
        if ($uid === 0) {
            return array('redirect' => wp_login_url($here . '?bearbeiten'));
        }
        if ($uid < 0) {
            return array('redirect' => $here);
        }
    }
    eg_pe_state($ctx);
    return $ctx;
}

/** Before the WordPress lists are filled in: apply the changes (edit mode: with the draft, and mark the pieces). */
function eg_pe_before(array $ctx, $html)
{
    $maps = array(
        'g' => eg_pe_effective('', $ctx['edit']),
        'p' => $ctx['own'] ? eg_pe_effective($ctx['key'], $ctx['edit']) : array(),
    );
    if (!$ctx['edit'] && !$maps['g'] && !$maps['p']) {
        return $html;
    }
    try {
        $r = eg_pe_process($html, $ctx['dir'], $maps, $ctx['edit'], $ctx['own']);
    } catch (Throwable $e) {
        if ($ctx['edit']) {
            throw $e;
        }
        return $html;
    }
    if ($ctx['edit']) {
        $ctx['units'] = $r['units'];
        eg_pe_state($ctx);
    }
    return $r['html'];
}

/** Website → Texte sections on a page: key => [kind, label]. */
function eg_pe_tx_blocks($key)
{
    $out = array();
    if (!function_exists('eg_tx_blocks')) {
        return $out;
    }
    foreach (eg_tx_blocks() as $k => $b) {
        if ($b[0] === $key . '.html') {
            $out[$k] = array($b[3], $b[2]);
        }
    }
    return $out;
}

/** A Website → Texte piece holding paragraphs or lists is edited with the full toolbar. */
function eg_pe_tx_mode(array $slot)
{
    return preg_match('~<(?:p|ul|ol|li|div|h[1-6]|table|blockquote|details)\b~i', (string) ($slot[0] ?? '') . (string) ($slot[1] ?? '')) ? 'block' : 'inline';
}

/** Edit mode: mark the Website → Texte pieces (already filled in by eg_tx_apply) and show their draft. */
function eg_pe_mark_texts(array $ctx, $html, array &$units)
{
    if (!$ctx['own'] || !function_exists('eg_tx_slot_regex')) {
        return $html;
    }
    $blocks = eg_pe_tx_blocks($ctx['key']);
    if (!$blocks) {
        return $html;
    }
    $draft = eg_pe_store($ctx['key'])['draft'];
    $out = preg_replace_callback('~<!--wp:text:([a-z0-9-]+)-->(.*?)<!--/wp:text:\1-->~s', static function ($m) use ($blocks, $draft, &$units) {
        $k = $m[1];
        if (!isset($blocks[$k])) {
            return $m[0];
        }
        if ($blocks[$k][0] === 'rich') {
            $uk = 'txr:' . $k;
            $cur = eg_tx_current($k);
            $d = isset($draft[$uk]) && is_array($draft[$uk]) ? $draft[$uk] : null;
            $orig = (string) eg_tx_original($k);
            $o = array('de' => eg_tx_split($orig, 'de'), 'en' => eg_tx_split($orig, 'en'));
            if ($d !== null && ($d['t'] ?? '') === 'reset') {
                $de = $o['de'];
                $en = $o['en'];
            } elseif ($d !== null) {
                $de = (string) $d['de'];
                $en = (string) $d['en'];
            } else {
                $de = (string) $cur['de'];
                $en = (string) $cur['en'];
            }
            $units[$uk . '@p'] = array('t' => 'x', 's' => 'p', 'm' => 'block', 'o' => $o, 'tx' => $blocks[$k][1]);
            $a = ' data-pe="' . $uk . '@p" data-pe-m="block"';
            return '<!--wp:text:' . $k . '--><div class="de"' . $a . ' data-pe-l="de">' . $de . '</div><div class="en" hidden' . $a . ' data-pe-l="en">'
                . ($en !== '' ? $en : $de) . '</div><!--/wp:text:' . $k . '-->';
        }
        $orig_slots = eg_tx_slots((string) eg_tx_original($k));
        $i = 0;
        $inner = preg_replace_callback(eg_tx_slot_regex(), static function ($s) use ($k, $draft, $orig_slots, &$i, &$units, $blocks) {
            $uk = 'tx:' . $k . ':' . $i;
            $o = $orig_slots[$i] ?? array('', '');
            $i++;
            $d = isset($draft[$uk]) && is_array($draft[$uk]) ? $draft[$uk] : null;
            $mode = eg_pe_tx_mode($o);
            $units[$uk . '@p'] = array('t' => 'x', 's' => 'p', 'm' => $mode, 'o' => array('de' => $o[0], 'en' => $o[1]), 'tx' => $blocks[$k][1]);
            $a = ' data-pe="' . $uk . '@p"' . ($mode === 'block' ? ' data-pe-m="block"' : '');
            $vals = null;
            if ($d !== null) {
                $vals = ($d['t'] ?? '') === 'reset' ? array($o[0], $o[1]) : array((string) $d['de'], (string) $d['en']);
            }
            if (isset($s[3]) && $s[3] !== '') {
                $tag = $s[3];
                preg_match('~^<' . $tag . '[^>]*>~', $s[0], $o1);
                $close = '</' . $tag . '>';
                $second = substr($s[0], strpos($s[0], $close) + strlen($close));
                preg_match('~^(\s*)(<' . $tag . '[^>]*>)~', $second, $o2);
                $de = $vals ? $vals[0] : $s[4];
                $en = $vals ? $vals[1] : $s[5];
                return eg_pe_tag_add($o1[0], $a . ' data-pe-l="de"') . $de . $close . $o2[1] . eg_pe_tag_add($o2[2], $a . ' data-pe-l="en"') . $en . $close;
            }
            $de = $vals ? $vals[0] : $s[1];
            $en = $vals ? $vals[1] : $s[2];
            return '<span class="de"' . $a . ' data-pe-l="de">' . $de . '</span><span class="en" hidden' . $a . ' data-pe-l="en">' . $en . '</span>';
        }, $m[2]);
        return '<!--wp:text:' . $k . '-->' . (is_string($inner) ? $inner : $m[2]) . '<!--/wp:text:' . $k . '-->';
    }, (string) $html);
    return is_string($out) ? $out : $html;
}

/** Where the WordPress-filled lists of a page are edited. */
function eg_pe_sources()
{
    $a = static function ($type) {
        return admin_url('edit.php?post_type=' . $type);
    };
    return array(
        'board' => array('Personen', $a('eg_person')), 'people' => array('Personen', $a('eg_person')),
        'person-page' => array('Personen', $a('eg_person')), 'an-list' => array('Analysen', $a('eg_analyse')),
        'reg-an' => array('Analysen', $a('eg_analyse')), 'media-list' => array('Videos', $a('eg_recording')),
        'reg-rec' => array('Videos', $a('eg_recording')), 'page-content' => array('WordPress', admin_url()),
        'ev-prerender' => array('Veranstaltungen', $a('eg_event')), 'ev-news' => array('Veranstaltungen', $a('eg_event')),
        'header' => array('Website → Menü / Logo', admin_url('admin.php?page=eg-website')),
    );
}

/** Pages made in WordPress (profile, analysis, own page): its editor. */
function eg_pe_entry(array $ctx)
{
    $types = array('person' => array('eg_person', 'Diese Person'), 'article' => array('eg_analyse', 'Diese Analyse'), 'sitepage' => array('eg_sitepage', 'Diese Seite'));
    if (!isset($types[$ctx['page']]) || $ctx['slug'] === '') {
        return null;
    }
    $post = get_page_by_path($ctx['slug'], OBJECT, $types[$ctx['page']][0]);
    if (!$post) {
        return null;
    }
    return array('label' => $types[$ctx['page']][1] . ' in WordPress bearbeiten', 'url' => (string) get_edit_post_link($post->ID, 'raw'));
}

/** Link targets offered in the link field: the website's pages. */
function eg_pe_link_choices()
{
    $out = array();
    if (function_exists('eg_sb_link_choices')) {
        foreach ((array) eg_sb_link_choices() as $c) {
            if (is_array($c) && isset($c['url'], $c['label'])) {
                $out[] = array('url' => eg_pe_abs((string) $c['url'], ''), 'label' => (string) $c['label']);
            } elseif (is_array($c) && isset($c[0], $c[1])) {
                $out[] = array('url' => eg_pe_abs((string) $c[0], ''), 'label' => (string) $c[1]);
            }
        }
    }
    return $out;
}

/** After rendering: the button for administrators (normal view) or the editor itself (edit mode). */
function eg_pe_after(array $ctx, $html)
{
    $html = (string) $html;
    if (!$ctx['edit']) {
        // Button for administrators (hint cookie). It stacks above whatever the site pins to the bottom left
        // (contact button, phone dock) and stays below the open contact panel.
        $btn = <<<'JS'
<script>(function(d){if(!/(^|; )eg_pe_hint=1/.test(d.cookie))return;function go(){var a=d.createElement('a');a.href=location.pathname+'?bearbeiten';a.className='eg-pe-fab';a.textContent='✎ Seite bearbeiten';a.setAttribute('style','position:fixed;left:24px;bottom:24px;z-index:118;background:#0b2338;color:#fff;font:600 14px/1 system-ui,-apple-system,Segoe UI,sans-serif;padding:13px 18px;border-radius:999px;box-shadow:0 8px 24px rgba(11,35,56,.28);text-decoration:none');d.body.appendChild(a);function place(){a.style.visibility='hidden';var h=innerHeight,b=24,i,f;for(i=0;i<6;i++){f=null;[36,110,180].forEach(function(x){for(var n=d.elementFromPoint(x,h-b-8);n&&n!==d.body&&n!==d.documentElement;n=n.parentElement){if(getComputedStyle(n).position==='fixed'){var t=n.getBoundingClientRect().top;if(f===null||t<f)f=t;break;}}});if(f===null)break;b=Math.round(h-f+12);}a.style.bottom=b+'px';a.style.visibility='';}place();var t;addEventListener('resize',function(){clearTimeout(t);t=setTimeout(place,150);});addEventListener('load',place);setTimeout(place,1500);}if(d.readyState==='loading')d.addEventListener('DOMContentLoaded',go);else go();})(document);</script>
JS;
        $pos = strripos($html, '</body>');
        return $pos === false ? $html : substr_replace($html, $btn, $pos, 0);
    }
    $state = eg_pe_state();
    $units = isset($state['units']) && is_array($state['units']) ? $state['units'] : array();
    $html = eg_pe_mark_texts($ctx, $html, $units);
    $draft_n = 0;
    $draft_keys = array();
    foreach ($ctx['own'] ? array('g' => '', 'p' => $ctx['key']) : array('g' => '') as $s => $scope) {
        foreach (eg_pe_store($scope)['draft'] as $k => $e) {
            $draft_n++;
            if (is_array($e) && ($e['t'] ?? '') !== 'reset') {
                $draft_keys[$k . '@' . $s] = 1;
            }
        }
    }
    $cfg = array(
        'rest' => esc_url_raw(rest_url('eg/v1/pe/')), 'media' => esc_url_raw(rest_url('wp/v2/media')), 'nonce' => wp_create_nonce('wp_rest'),
        'page' => $ctx['key'], 'own' => $ctx['own'], 'dir' => $ctx['dir'], 'units' => (object) $units, 'drafts' => $draft_n,
        'draftKeys' => (object) $draft_keys,
        'sources' => eg_pe_sources(), 'entry' => eg_pe_entry($ctx), 'links' => eg_pe_link_choices(), 'admin' => admin_url(),
        'user' => wp_get_current_user()->display_name,
    );
    $dir = __DIR__ . '/eg-page-editor/';
    $css = is_readable($dir . 'editor.css') ? (string) file_get_contents($dir . 'editor.css') : '';
    $js = is_readable($dir . 'editor.js') ? (string) file_get_contents($dir . 'editor.js') : '';
    $head = '<meta name="robots" content="noindex,nofollow"><style id="eg-pe-css">' . $css . '</style>';
    $pos = stripos($html, '</head>');
    if ($pos !== false) {
        $html = substr_replace($html, $head, $pos, 0);
    }
    $tail = '<script>window.EG_PE=' . wp_json_encode($cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ';</script><script>' . $js . '</script>';
    $pos = strripos($html, '</body>');
    return $pos === false ? $html . $tail : substr_replace($html, $tail, $pos, 0);
}

/* =====================================================================
 * Saving: draft, publish, discard, history (REST, administrators only)
 * ===================================================================== */

/** The pieces of a page that may be changed: key@scope => [t, m, file]. Texte sections included. */
function eg_pe_allowed($key)
{
    $file = eg_pe_page_file($key);
    $own = $file !== '';
    if (!$own) {
        $file = eg_pe_page_file('index'); // pages from a shared template: only the shared footer area
    }
    $out = array();
    if ($file === '') {
        return $out;
    }
    foreach (eg_pe_units((string) file_get_contents($file), eg_pe_dir($own ? $key : 'index')) as $u) {
        if ($u['s'] === 'p' && !$own) {
            continue;
        }
        $out[$u['key'] . '@' . $u['s']] = array('t' => $u['t'], 'm' => $u['m']);
    }
    if ($own && function_exists('eg_tx_slots')) {
        foreach (eg_pe_tx_blocks($key) as $k => $b) {
            if ($b[0] === 'rich') {
                $out['txr:' . $k . '@p'] = array('t' => 'x', 'm' => 'block');
                continue;
            }
            foreach (eg_tx_slots((string) eg_tx_original($k)) as $i => $slot) {
                $out['tx:' . $k . ':' . $i . '@p'] = array('t' => 'x', 'm' => eg_pe_tx_mode($slot));
            }
        }
    }
    return $out;
}

/** Allowed markup inside a one-line piece (heading, sentence, button). */
function eg_pe_kses_inline($html)
{
    return wp_kses((string) $html, array(
        'a' => array('href' => true, 'target' => true, 'rel' => true, 'title' => true), 'abbr' => array('title' => true), 'b' => array(),
        'br' => array(), 'cite' => array(), 'code' => array(), 'em' => array(), 'i' => array(), 'mark' => array(), 'q' => array(), 's' => array(),
        'small' => array(), 'span' => array(), 'strong' => array(), 'sub' => array(), 'sup' => array(), 'u' => array(),
    ));
}

function eg_pe_clean_html($html, $mode, $dir)
{
    $html = str_replace(array("\r", "\u{200B}"), '', (string) $html);
    $html = (string) preg_replace('~(<br\s*/?>\s*)+$~i', '', trim($html));
    $html = $mode === 'block' ? (function_exists('eg_tx_kses') ? eg_tx_kses($html) : wp_kses_post($html)) : eg_pe_kses_inline($html);
    return eg_pe_abs_html($html, $dir);
}

/** A link target as typed: web, e-mail, phone, or an address on this site (made root-relative). '' = refused. */
function eg_pe_clean_url($u, $dir)
{
    $u = trim(wp_strip_all_tags((string) $u));
    if ($u === '') {
        return '';
    }
    if (preg_match('~^(https?:|mailto:|tel:)~i', $u)) {
        return esc_url_raw($u, array('http', 'https', 'mailto', 'tel'));
    }
    if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $u) || strpos($u, '//') === 0) {
        return '';
    }
    $u = (string) preg_replace('~[^A-Za-z0-9\-._\~/%#?=&+]~', '', $u);
    return $u === '' ? '' : eg_pe_abs($u, $dir);
}

/** One change from the editor, checked. null = refused. */
function eg_pe_clean_entry(array $e, array $allowed_unit, $dir)
{
    $t = (string) ($e['t'] ?? '');
    if ($t === 'reset') {
        return array('t' => 'reset');
    }
    if ($t !== $allowed_unit['t']) {
        return null;
    }
    if ($t === 'x') {
        return array('t' => 'x', 'de' => eg_pe_clean_html($e['de'] ?? '', $allowed_unit['m'], $dir), 'en' => eg_pe_clean_html($e['en'] ?? '', $allowed_unit['m'], $dir));
    }
    if ($t === 'n') {
        return array('t' => 'n', 'v' => eg_pe_clean_html($e['v'] ?? '', 'inline', $dir));
    }
    if ($t === 'a') {
        $href = eg_pe_clean_url($e['href'] ?? '', $dir);
        return $href === '' ? null : array('t' => 'a', 'href' => $href);
    }
    if ($t === 'i') {
        $id = (int) ($e['id'] ?? 0);
        if ($id < 1 || get_post_type($id) !== 'attachment' || !wp_attachment_is_image($id)) {
            return null;
        }
        $img = wp_get_attachment_image_src($id, 'large');
        if (!$img) {
            return null;
        }
        $src = (string) $img[0];
        $host = (string) parse_url(home_url('/'), PHP_URL_HOST);
        if ((string) parse_url($src, PHP_URL_HOST) === $host) {
            $src = (string) parse_url($src, PHP_URL_PATH);
        }
        return array('t' => 'i', 'id' => $id, 'src' => $src, 'w' => (int) $img[1], 'h' => (int) $img[2], 'alt' => sanitize_text_field((string) ($e['alt'] ?? '')));
    }
    return null;
}

/** Texte sections of a page as stored now (for the history). */
function eg_pe_tx_snapshot($key)
{
    $out = array();
    foreach (array_keys(eg_pe_tx_blocks($key)) as $k) {
        $v = get_option('eg_text_' . $k, null);
        $out[$k] = is_array($v) ? $v : null;
    }
    return $out;
}

function eg_pe_hist_push(array &$st, $note, $tx = null)
{
    $row = array('at' => time(), 'by' => get_current_user_id(), 'note' => (string) $note, 'live' => $st['live']);
    if ($tx !== null) {
        $row['tx'] = $tx;
    }
    array_unshift($st['hist'], $row);
    $st['hist'] = array_slice($st['hist'], 0, 30);
}

/** Draft changes of Website → Texte pieces written into Website → Texte. */
function eg_pe_publish_texts($key, array $draft)
{
    $by_block = array();
    foreach ($draft as $k => $e) {
        if (preg_match('~^txr:([a-z0-9-]+)$~', (string) $k, $m)) {
            $by_block[$m[1]]['rich'] = $e;
        } elseif (preg_match('~^tx:([a-z0-9-]+):(\d+)$~', (string) $k, $m)) {
            $by_block[$m[1]]['slots'][(int) $m[2]] = $e;
        }
    }
    $blocks = eg_pe_tx_blocks($key);
    foreach ($by_block as $k => $chg) {
        if (!isset($blocks[$k])) {
            continue;
        }
        if (isset($chg['rich'])) {
            if (($chg['rich']['t'] ?? '') === 'reset') {
                eg_tx_reset($k);
            } else {
                eg_tx_save($k, array('de' => (string) $chg['rich']['de'], 'en' => (string) $chg['rich']['en']));
            }
            continue;
        }
        $orig = eg_tx_slots((string) eg_tx_original($k));
        $cur = eg_tx_current($k)['slots'];
        foreach ((array) ($chg['slots'] ?? array()) as $i => $e) {
            if (!isset($orig[$i])) {
                continue;
            }
            $cur[$i] = ($e['t'] ?? '') === 'reset' ? $orig[$i] : array((string) $e['de'], (string) $e['en']);
        }
        if ($cur === $orig) {
            eg_tx_reset($k);
        } else {
            eg_tx_save($k, array('slots' => $cur));
        }
    }
}

function eg_pe_publish($key)
{
    $own = eg_pe_page_file($key) !== '';
    $n = 0;
    foreach ($own ? array('', $key) : array('') as $scope) {
        $st = eg_pe_store($scope);
        if (!$st['draft']) {
            continue;
        }
        $tx = array();
        foreach ($st['draft'] as $k => $e) {
            $n++;
            if (strpos((string) $k, 'tx') === 0) {
                $tx[$k] = $e;
                continue;
            }
            if (($e['t'] ?? '') === 'reset') {
                unset($st['live'][$k]);
            } else {
                $st['live'][$k] = $e;
            }
        }
        if ($tx) {
            eg_pe_publish_texts($key, $tx);
        }
        $st['draft'] = array();
        eg_pe_hist_push($st, $scope === '' ? 'Veröffentlicht (von Seite ' . $key . ')' : 'Veröffentlicht', $scope === '' ? null : eg_pe_tx_snapshot($key));
        eg_pe_store_put($scope, $st);
    }
    if ($n > 0 && function_exists('eg_ws_changed')) {
        eg_ws_changed();
    }
    return $n;
}

add_action('rest_api_init', static function () {
    $can = static function () {
        return current_user_can(eg_pe_cap());
    };
    $page_of = static function (WP_REST_Request $r) {
        $key = eg_pe_key_from_path((string) $r->get_param('page'));
        return $key;
    };
    $count = static function ($key) {
        return count(eg_pe_store('')['draft']) + (eg_pe_page_file($key) !== '' ? count(eg_pe_store($key)['draft']) : 0);
    };

    register_rest_route('eg/v1', '/pe/draft', array('methods' => 'POST', 'permission_callback' => $can,
        'callback' => static function (WP_REST_Request $r) use ($page_of, $count) {
            $key = $page_of($r);
            $allowed = $key !== '' ? eg_pe_allowed($key) : array();
            if (!$allowed) {
                return new WP_Error('eg_pe_page', 'Unbekannte Seite', array('status' => 404));
            }
            $dir = eg_pe_dir($key);
            $changes = (array) $r->get_param('changes');
            $refused = array();
            $stores = array();
            foreach ($changes as $uk => $e) {
                $uk = (string) $uk;
                if (!isset($allowed[$uk]) || !is_array($e)) {
                    $refused[] = $uk;
                    continue;
                }
                $clean = eg_pe_clean_entry($e, $allowed[$uk], $dir);
                if ($clean === null) {
                    $refused[] = $uk;
                    continue;
                }
                list($k, $s) = explode('@', $uk, 2);
                $scope = $s === 'g' ? '' : $key;
                if (!isset($stores[$scope])) {
                    $stores[$scope] = eg_pe_store($scope);
                }
                $stores[$scope]['draft'][$k] = $clean;
            }
            foreach ($stores as $scope => $st) {
                eg_pe_store_put((string) $scope, $st);
            }
            return array('saved' => count($changes) - count($refused), 'refused' => $refused, 'drafts' => $count($key));
        }));

    register_rest_route('eg/v1', '/pe/publish', array('methods' => 'POST', 'permission_callback' => $can,
        'callback' => static function (WP_REST_Request $r) use ($page_of) {
            $key = $page_of($r);
            if ($key === '') {
                return new WP_Error('eg_pe_page', 'Unbekannte Seite', array('status' => 404));
            }
            return array('published' => eg_pe_publish($key), 'drafts' => 0);
        }));

    register_rest_route('eg/v1', '/pe/discard', array('methods' => 'POST', 'permission_callback' => $can,
        'callback' => static function (WP_REST_Request $r) use ($page_of) {
            $key = $page_of($r);
            foreach (eg_pe_page_file($key) !== '' ? array('', $key) : array('') as $scope) {
                $st = eg_pe_store($scope);
                $st['draft'] = array();
                eg_pe_store_put($scope, $st);
            }
            return array('drafts' => 0);
        }));

    register_rest_route('eg/v1', '/pe/history', array('methods' => 'GET', 'permission_callback' => $can,
        'callback' => static function (WP_REST_Request $r) use ($page_of) {
            $key = $page_of($r);
            $out = array();
            foreach (array('p' => $key, 'g' => '') as $s => $scope) {
                if ($s === 'p' && eg_pe_page_file($key) === '') {
                    continue;
                }
                $st = eg_pe_store($scope);
                $rows = array();
                foreach ($st['hist'] as $i => $h) {
                    $u = get_userdata((int) ($h['by'] ?? 0));
                    $rows[] = array('i' => $i, 'at' => wp_date('j.n.Y, H:i', (int) $h['at']), 'by' => $u ? $u->display_name : '',
                        'note' => (string) ($h['note'] ?? ''), 'n' => count((array) ($h['live'] ?? array())), 'current' => $i === 0);
                }
                $out[$s] = array('rows' => $rows, 'changed' => count($st['live']) > 0 || ($s === 'p' && array_filter(eg_pe_tx_snapshot($key))));
            }
            return $out;
        }));

    register_rest_route('eg/v1', '/pe/restore', array('methods' => 'POST', 'permission_callback' => $can,
        'callback' => static function (WP_REST_Request $r) use ($page_of) {
            $key = $page_of($r);
            $s = (string) $r->get_param('scope') === 'g' ? 'g' : 'p';
            if ($s === 'p' && eg_pe_page_file($key) === '') {
                return new WP_Error('eg_pe_page', 'Unbekannte Seite', array('status' => 404));
            }
            $scope = $s === 'g' ? '' : $key;
            $st = eg_pe_store($scope);
            $i = $r->get_param('i');
            if ($i === 'original') {
                $st['live'] = array();
                $tx = array();
                if ($s === 'p') {
                    foreach (array_keys(eg_pe_tx_blocks($key)) as $k) {
                        eg_tx_reset($k);
                        $tx[$k] = null;
                    }
                }
                $note = 'Originalzustand wiederhergestellt';
            } else {
                $i = (int) $i;
                if (!isset($st['hist'][$i])) {
                    return new WP_Error('eg_pe_hist', 'Fassung nicht gefunden', array('status' => 404));
                }
                $h = $st['hist'][$i];
                $st['live'] = (array) $h['live'];
                $tx = isset($h['tx']) && is_array($h['tx']) ? $h['tx'] : array();
                foreach ($tx as $k => $v) {
                    if ($v === null) {
                        delete_option('eg_text_' . $k);
                    } else {
                        update_option('eg_text_' . $k, $v, false);
                    }
                }
                $note = 'Fassung vom ' . wp_date('j.n.Y, H:i', (int) $h['at']) . ' wiederhergestellt';
            }
            $st['draft'] = array();
            eg_pe_hist_push($st, $note, $s === 'p' ? eg_pe_tx_snapshot($key) : null);
            eg_pe_store_put($scope, $st);
            if (function_exists('eg_ws_changed')) {
                eg_ws_changed();
            }
            return array('restored' => true);
        }));
});
