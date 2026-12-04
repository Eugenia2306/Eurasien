<?php
/**
 * Plugin Name: EG Handover
 * Description: Tidy WordPress for the website team: old WordPress pages of analyses, people, videos, regions and topics forward (301) to the real website pages; menus that lead nowhere are hidden for Redakteure; a start box on the dashboard with the most important links.
 * Author: d4rl1ngt0n
 */

if (!defined('ABSPATH')) {
    exit;
}

function eg_ho_public($path = '')
{
    return 'https://eurasiengesellschaft.de/' . ltrim((string) $path, '/');
}

/* ---------- forward old WordPress pages to the website (runs before eg-brochure-bridge) ---------- */

add_action('template_redirect', static function () {
    if (is_admin() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST)) {
        return;
    }
    $target = '';
    if (is_singular('eg_analyse')) {
        $id = get_queried_object_id();
        $fmts = taxonomy_exists('eg_format') ? wp_get_object_terms($id, 'eg_format', array('fields' => 'slugs')) : array();
        if (!is_wp_error($fmts) && array_intersect(array('positionen', 'dossiers', 'studien'), (array) $fmts)) {
            return; // members-only analyses keep their WordPress page (members area)
        }
        $anchor = (string) get_post_meta($id, 'eg_feed_id', true);
        $target = eg_ho_public('analysen.html') . ($anchor !== '' ? '#' . rawurlencode($anchor) : '');
    } elseif (is_singular('eg_person')) {
        $slug = (string) get_post_field('post_name', get_queried_object_id());
        $target = eg_ho_public($slug !== '' ? 'personen/' . $slug . '.html' : 'vorstand.html');
    } elseif (is_post_type_archive('eg_person')) {
        $target = eg_ho_public('vorstand.html');
    } elseif (is_singular('eg_recording') || is_post_type_archive('eg_recording')) {
        $target = eg_ho_public('mediathek.html');
    } elseif (is_tax('eg_region')) {
        $term = get_queried_object();
        $key = $term ? (string) get_term_meta($term->parent ? $term->parent : $term->term_id, 'eg_key', true) : '';
        $target = eg_ho_public('regionen.html') . ($key !== '' ? '#' . $key : '');
    } elseif (is_tax('eg_topic')) {
        $term = get_queried_object();
        $map = array(
            'geopolitik' => 'themen/geopolitik.html', 'energie' => 'themen/energie.html', 'wirtschaft' => 'themen/wirtschaft.html',
            'wissenschaft' => 'themen/wissenschaft.html', 'kultur' => 'kultur.html', 'lander-gesellschaften' => 'laender-gesellschaften.html',
        );
        $target = eg_ho_public($term && isset($map[$term->slug]) ? $map[$term->slug] : 'themen.html');
    } elseif (is_category() || is_tag() || is_author() || is_date() || is_singular('post')) { // author pages would also show login names
        $target = eg_ho_public('analysen.html');
    }
    if ($target !== '') {
        wp_redirect($target, 301, 'Eurasien Gesellschaft');
        exit;
    }
}, 5);

/* ---------- admin: hide what leads nowhere (Redakteure; administrators keep everything) ---------- */

add_action('admin_menu', static function () {
    if (current_user_can('manage_options')) {
        return;
    }
    $hide = array(
        'edit.php',                               // Beiträge: not shown on the website
        'edit.php?post_type=eg_material',         // Materialien: unused LinkedIn import
        'edit.php?post_type=elementor_library',   // Elementor templates
        'elementor',
        'elementor-home',                         // Elementor menu as Redakteure see it
        'edit.php?post_type=product',             // WooCommerce products: members area, administrator only (chapter 11)
        'edit.php?post_type=e-floating-buttons',
        'edit.php?post_type=tribe_events',        // second calendar; the website uses "Veranstaltungen" (eg_event)
        'edit-comments.php',
        'tools.php',
        'edit.php?post_type=page',                // WordPress pages: login/account pages, not the website texts
    );
    foreach ($hide as $slug) {
        remove_menu_page($slug);
    }
}, 999);

/* Update notices only for administrators: updates are their job (tutorial chapter 11). */
add_action('admin_init', static function () {
    if (current_user_can('manage_options')) {
        return;
    }
    remove_action('admin_notices', 'update_nag', 3);
    remove_action('network_admin_notices', 'update_nag', 3);
    remove_action('admin_notices', 'maintenance_nag', 10);
    remove_action('network_admin_notices', 'maintenance_nag', 10);
});

/* Events: topics and regions are not used by the website, so their boxes and submenus are hidden. */
add_action('add_meta_boxes_eg_event', static function () {
    foreach (array('eg_topicdiv', 'tagsdiv-eg_topic', 'eg_regiondiv', 'tagsdiv-eg_region') as $box) {
        remove_meta_box($box, 'eg_event', 'side');
    }
}, 99);
add_action('admin_menu', static function () {
    remove_submenu_page('edit.php?post_type=eg_event', 'edit-tags.php?taxonomy=eg_topic&amp;post_type=eg_event');
    remove_submenu_page('edit.php?post_type=eg_event', 'edit-tags.php?taxonomy=eg_topic&post_type=eg_event');
    remove_submenu_page('edit.php?post_type=eg_event', 'edit-tags.php?taxonomy=eg_region&amp;post_type=eg_event');
    remove_submenu_page('edit.php?post_type=eg_event', 'edit-tags.php?taxonomy=eg_region&post_type=eg_event');
}, 999);

/* Opening a hidden screen directly shows a short note instead of a dead end. */
add_action('current_screen', static function ($screen) {
    if (current_user_can('manage_options') || !$screen) {
        return;
    }
    $dead = array('post' => 'Beiträge', 'eg_material' => 'Materialien', 'elementor_library' => 'Elementor-Vorlagen', 'tribe_events' => 'diesen Kalender');
    if ($screen->base === 'edit' || $screen->base === 'post') {
        $type = (string) $screen->post_type;
        if (isset($dead[$type])) {
            wp_die('<h1>Hier bitte nichts anlegen</h1><p>' . esc_html($dead[$type]) . ' erscheinen nicht auf der Website. Veranstaltungen, Analysen, Aufzeichnungen (Videos), Personen und die Texte der Website haben eigene Menüpunkte links.</p><p><a class="button button-primary" href="' . esc_url(admin_url()) . '">Zum Dashboard</a></p>', 'Nicht verwendet', array('response' => 200));
        }
    }
});

/* ---------- dashboard: start box ---------- */

add_action('wp_dashboard_setup', static function () {
    wp_add_dashboard_widget('eg_ho_start', 'Website der Eurasien Gesellschaft', static function () {
        $links = array(
            array('edit.php?post_type=eg_event', 'Veranstaltungen', 'Termine und Rückblicke: erscheinen im Kalender, auf der Startseite und der Veranstaltungsseite.'),
            array('edit.php?post_type=eg_analyse', 'Analysen', 'Stellungnahmen, LinkedIn-Beiträge, Mitteilungen; mit Regionen für die Regionen-Seite.'),
            array('edit.php?post_type=eg_recording', 'Aufzeichnungen', 'Videos für die Mediathek und die Regionen-Seite.'),
            array('edit.php?post_type=eg_person', 'Personen', 'Vorstand, Profilseiten und Publikationen.'),
            array('admin.php?page=eg-texte', 'Website → Texte', 'Feste Texte: Startseite, Über uns, Vorstand, Mitgliedschaft, Impressum, Datenschutz.'),
            array('admin.php?page=eg-website', 'Website → Logo', 'Logo der Website.'),
        );
        echo '<p>Alles, was hier gespeichert wird, ist nach wenigen Sekunden auf <a href="' . esc_url(eg_ho_public()) . '" target="_blank" rel="noopener">eurasiengesellschaft.de</a> sichtbar.</p><ul style="margin:0">';
        foreach ($links as $l) {
            echo '<li style="margin:0 0 10px"><a href="' . esc_url(admin_url($l[0])) . '"><strong>' . esc_html($l[1]) . '</strong></a><br><span style="color:#646970">' . esc_html($l[2]) . '</span></li>';
        }
        echo '</ul><p style="color:#646970">Englische Felder sind freiwillig: Bleiben sie leer, zeigt die englische Seite den deutschen Text.</p>';
    });
});

/* ---------- one way to make a website page: Website → Seiten ----------
 * WordPress's own "Seiten" are system pages (members area, shop, login) and never appear on the website.
 * "Neue Seite" there and "+ Neu → Seite" in the top bar lead to the website's page builder instead.
 * Developers can still create a system page with post-new.php?post_type=page&eg_core=1. */

add_action('load-post-new.php', static function () {
    $type = isset($_GET['post_type']) ? sanitize_key(wp_unslash($_GET['post_type'])) : '';
    if ($type === 'page' && !isset($_GET['eg_core']) && post_type_exists('eg_sitepage')) {
        wp_safe_redirect(admin_url('post-new.php?post_type=eg_sitepage'));
        exit;
    }
});

add_action('admin_bar_menu', static function ($bar) {
    $node = $bar->get_node('new-page');
    if ($node && post_type_exists('eg_sitepage')) {
        $node->href = admin_url('post-new.php?post_type=eg_sitepage');
        $node->title = 'Seite (Website)';
        $bar->add_node((array) $node);
    }
}, 999);

/* administrators: the WordPress page list is renamed so it is not mistaken for the website pages */
add_action('admin_menu', static function () {
    global $menu, $submenu;
    foreach ((array) $menu as $i => $item) {
        if (isset($item[2]) && $item[2] === 'edit.php?post_type=page') {
            $menu[$i][0] = 'Systemseiten'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
        }
    }
    if (isset($submenu['edit.php?post_type=page'])) {
        foreach ($submenu['edit.php?post_type=page'] as $i => $item) {
            if (isset($item[2]) && $item[2] === 'post-new.php?post_type=page') {
                unset($submenu['edit.php?post_type=page'][$i]); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
            }
        }
    }
}, 999);

add_action('admin_notices', static function () {
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    if (!$screen || $screen->post_type !== 'page' || !in_array($screen->base, array('edit', 'post'), true)) {
        return;
    }
    echo '<div class="notice notice-warning"><p><strong>Systemseiten</strong> (Mitgliederbereich, Shop, Anmeldung) erscheinen nicht als eigene Seiten auf der Website. Bitte hier nichts anlegen oder ändern. '
        . 'Neue Seiten für die Website: <a href="' . esc_url(admin_url('edit.php?post_type=eg_sitepage')) . '">Website → Seiten</a>.</p></div>';
});

/* Editorial sandbox (agent workflow test area): no link in the top bar or under Materialien for anyone.
   The page itself still works by its address for the developers (login required). */
add_action('admin_bar_menu', static function ($bar) {
    $bar->remove_node('eg-editorial-sandbox');
}, 999);
add_action('admin_menu', static function () {
    remove_submenu_page('edit.php?post_type=eg_material', 'eg-editorial-sandbox');
}, 999);

/* "Eurasien Gesellschaft" top left in the admin opens the real website (eurasiengesellschaft.de), not the old
   WordPress start page under /app/, so a change can be checked where visitors see it. */
add_action('admin_bar_menu', static function ($bar) {
    if (!is_admin()) {
        return;
    }
    foreach (array('site-name', 'view-site') as $id) {
        $node = $bar->get_node($id);
        if ($node) {
            $node->href = eg_ho_public();
            $node->meta = array_merge((array) $node->meta, array('target' => '_blank', 'rel' => 'noopener'));
            $bar->add_node((array) $node);
        }
    }
    // the old calendar (The Events Calendar) is not used by the website: no second "Veranstaltung(en)" in the top bar
    $bar->remove_node('tribe-events');
    $bar->remove_node('new-tribe_events');
    $bar->remove_node('new-eg_sitepage'); // duplicate of "Seite (Website)"
}, 999);

/* Old calendar: its menu was a second "Veranstaltungen" above the website's own one. */
add_action('admin_menu', static function () {
    global $menu;
    foreach ((array) $menu as $i => $item) {
        if (isset($item[2]) && $item[2] === 'edit.php?post_type=tribe_events') {
            $menu[$i][0] = 'Kalender (alt)'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
        }
    }
}, 999);

/* Dashboard: the start box first, the boxes of shop, page builder and news plugins removed. */
add_action('wp_dashboard_setup', static function () {
    global $wp_meta_boxes;
    foreach (array('woocommerce_dashboard_status', 'woocommerce_dashboard_recent_reviews', 'e-dashboard-overview',
        'tribe_dashboard_widget', 'dashboard_quick_press', 'dashboard_primary') as $id) {
        foreach (array('normal', 'side', 'column3', 'column4') as $ctx) {
            remove_meta_box($id, 'dashboard', $ctx);
        }
    }
    if (!isset($wp_meta_boxes['dashboard']['normal']) || !is_array($wp_meta_boxes['dashboard']['normal'])) {
        return;
    }
    $normal = &$wp_meta_boxes['dashboard']['normal'];
    foreach ($normal as $prio => $boxes) {
        if (is_array($boxes) && isset($boxes['eg_ho_start'])) {
            $box = $boxes['eg_ho_start'];
            unset($normal[$prio]['eg_ho_start']);
            // WordPress draws the "high" boxes before all others
            $normal['high'] = array('eg_ho_start' => $box) + (isset($normal['high']) && is_array($normal['high']) ? $normal['high'] : array());
            break;
        }
    }
}, 999);

/* The old calendar adds its top-bar link after admin_bar_menu has run; remove it just before the bar is drawn. */
add_action('wp_before_admin_bar_render', static function () {
    global $wp_admin_bar;
    if (is_object($wp_admin_bar)) {
        $wp_admin_bar->remove_node('tribe-events');
    }
}, 999);

/*
 * Restoring a draft that never had a web address leaves WordPress's "__trashed" placeholder as its slug,
 * which would end up in the URL once the draft is published. Clear it; WordPress builds a fresh one from the title on publish.
 */
add_action('untrashed_post', static function ($post_id) {
    $post = get_post($post_id);
    if ($post && strpos($post->post_name, '__trashed') === 0 && in_array($post->post_status, array('draft', 'pending'), true)) {
        global $wpdb;
        $wpdb->update($wpdb->posts, array('post_name' => ''), array('ID' => $post->ID));
        clean_post_cache($post->ID);
    }
}, 20);
