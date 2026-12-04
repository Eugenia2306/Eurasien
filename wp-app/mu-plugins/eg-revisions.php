<?php
/**
 * Plugin Name: EG Revisionen
 * Description: Revisionen speichern auch die englischen und weiteren Textfelder (Analysen, Veranstaltungen, Videos, Personen). „Diese Revision wiederherstellen“ holt damit alle Sprachen zurück, und der Vergleich zeigt diese Felder an. Datum, Preis und Einstellungen sind bewusst nicht Teil der Revisionen.
 */

defined('ABSPATH') || exit;

/**
 * Text fields kept in revisions, per post type: meta key => label in the compare screen.
 * Only typed text and links; dates, prices, choices and photos stay as they are on restore.
 */
function eg_rev_fields($type)
{
    static $map = array(
        'eg_analyse' => array(
            'eg_title_en'      => 'Titel Englisch',
            'eg_badge_de'      => 'Etikett',
            'eg_badge_en'      => 'Etikett Englisch',
            'eg_excerpt_en'    => 'Zusammenfassung Englisch',
            'eg_body_en'       => 'Volltext Englisch',
            'eg_byline'        => 'Autorenzeile',
            'eg_byline_en'     => 'Autorenzeile Englisch',
            'eg_author'        => 'Autor/in (Name)',
            'eg_note_de'       => 'Hinweis',
            'eg_note_en'       => 'Hinweis Englisch',
            'eg_source_url'    => 'Quelle (Link)',
            'eg_source_url_en' => 'Quelle Englisch (Link)',
        ),
        'eg_event' => array(
            'eg_event_title_en'      => 'Title (English)',
            'eg_event_body_en'       => 'Description (English)',
            'eg_event_location'      => 'Location (German)',
            'eg_event_location_en'   => 'Location (English)',
            'eg_event_badge_de'      => 'Badge (German)',
            'eg_event_badge_en'      => 'Badge (English)',
            'eg_event_speaker'       => 'Speaker / line (German)',
            'eg_event_speaker_en'    => 'Speaker / line (English)',
            'eg_event_report_url'    => 'Link zum Bericht',
            'eg_event_recording_url' => 'Link zur Aufzeichnung',
        ),
        'eg_recording' => array(
            'eg_title_en'      => 'Titel Englisch',
            'eg_youtube_url'   => 'YouTube-Link',
            'eg_rec_by'        => 'Mitwirkende (kurz)',
            'eg_rec_by_en'     => 'Mitwirkende Englisch',
            'eg_rec_tags'      => 'Schlagworte',
            'eg_rec_tags_en'   => 'Schlagworte Englisch',
            'eg_card_title'    => 'Titel auf der Karte',
            'eg_card_title_en' => 'Titel auf der Karte Englisch',
            'eg_excerpt_en'    => 'Anriss Englisch',
            'eg_more_de'       => '„Weiterlesen“-Text',
            'eg_more_en'       => '„Weiterlesen“-Text Englisch',
            'eg_byline'        => 'Zeile unter der Karte',
            'eg_byline_en'     => 'Zeile unter der Karte Englisch',
        ),
        'eg_person' => array(
            'eg_role_de'          => 'Funktion',
            'eg_role_en'          => 'Funktion Englisch',
            'eg_short_de'         => 'Kurztext',
            'eg_short_en'         => 'Kurztext Englisch',
            'eg_bio_de'           => 'Lebenslauf',
            'eg_bio_en'           => 'Lebenslauf Englisch',
            'eg_desc'             => 'Beschreibung für Suchmaschinen',
            'eg_pubs_eyebrow_de'  => 'Publikationen: Etikett',
            'eg_pubs_eyebrow_en'  => 'Publikationen: Etikett Englisch',
            'eg_pubs_title_de'    => 'Publikationen: Überschrift',
            'eg_pubs_title_en'    => 'Publikationen: Überschrift Englisch',
            'eg_pubs_note_de'     => 'Publikationen: Hinweis',
            'eg_pubs_note_en'     => 'Publikationen: Hinweis Englisch',
            'eg_further_label_de' => 'Weitere Links: Überschrift',
            'eg_further_label_en' => 'Weitere Links: Überschrift Englisch',
            'eg_further_links'    => 'Weitere Links',
            'eg_same_as'          => 'Profile im Netz',
        ),
    );
    return isset($map[$type]) ? $map[$type] : array();
}

/** Marks revisions that carry these fields; older revisions do not, and restoring them leaves the fields untouched. */
const EG_REV_MARK = '_eg_rev_fields';

/** True while a revision without stored fields is being restored. */
function eg_rev_skip($set = null)
{
    static $skip = false;
    if ($set !== null) {
        $skip = (bool) $set;
    }
    return $skip;
}

/** Revisions created during this request. */
function eg_rev_created($add = 0)
{
    static $ids = array();
    if ($add > 0) {
        $ids[] = (int) $add;
    }
    return $ids;
}

add_filter('wp_post_revision_meta_keys', static function ($keys, $type) {
    if (eg_rev_skip()) {
        return array_values(array_diff((array) $keys, array_keys(eg_rev_fields($type))));
    }
    return array_values(array_unique(array_merge((array) $keys, array_keys(eg_rev_fields($type)))));
}, 10, 2);

// Core copies the fields at priority 10; mark the revision afterwards (autosaves stay unmarked).
add_action('_wp_put_post_revision', static function ($revision_id, $post_id) {
    if (!eg_rev_fields((string) get_post_type($post_id)) || wp_is_post_autosave($revision_id)) {
        return;
    }
    add_metadata('post', (int) $revision_id, EG_REV_MARK, '1', true);
    eg_rev_created((int) $revision_id);
}, 20, 2);

// Before core restores the fields (priority 10): skip them for revisions saved before this plugin existed.
add_action('wp_restore_post_revision', static function ($post_id, $revision_id) {
    $type = (string) get_post_type($post_id);
    eg_rev_skip(eg_rev_fields($type) && get_metadata('post', (int) $revision_id, EG_REV_MARK, true) !== '1');
}, 5, 2);

// After core restored the fields: make the newest revision match the restored state, re-sync the calendar.
add_action('wp_restore_post_revision', static function ($post_id, $revision_id) {
    $skipped = eg_rev_skip();
    eg_rev_skip(false);
    $type = (string) get_post_type($post_id);
    $fields = array_keys(eg_rev_fields($type));
    if (!$fields || $skipped) {
        return;
    }
    $latest = 0;
    foreach (wp_get_post_revisions($post_id, array('posts_per_page' => 5)) as $rev) {
        if (!wp_is_post_autosave($rev)) {
            $latest = (int) $rev->ID;
            break;
        }
    }
    if ($latest > 0 && in_array($latest, eg_rev_created(), true)) {
        foreach ($fields as $key) {
            delete_metadata('post', $latest, $key);
            if (metadata_exists('post', $post_id, $key)) {
                _wp_copy_post_meta($post_id, $latest, $key);
            }
        }
    } else {
        wp_save_post_revision($post_id);
    }
    if ($type === 'eg_event' && function_exists('eg_tec_sync_tribe_from_brochure')) {
        eg_tec_sync_tribe_from_brochure($post_id);
    }
}, 20, 2);

// Compare screen: add a row for every changed field (only between revisions that carry the fields).
add_filter('wp_get_revision_ui_diff', static function ($rows, $from, $to) {
    if (!$to instanceof WP_Post) {
        return $rows;
    }
    $parent = get_post($to->post_parent);
    $fields = $parent ? eg_rev_fields($parent->post_type) : array();
    $marked = static function ($rev) {
        return $rev instanceof WP_Post && get_metadata('post', $rev->ID, EG_REV_MARK, true) === '1';
    };
    if (!$fields || !$marked($to) || ($from && !$marked($from))) {
        return $rows;
    }
    foreach ($fields as $key => $label) {
        $old = $from ? (string) get_metadata('post', $from->ID, $key, true) : '';
        $new = (string) get_metadata('post', $to->ID, $key, true);
        $diff = wp_text_diff($old, $new, array('show_split_view' => true, 'title_left' => __('Removed'), 'title_right' => __('Added')));
        if ($diff) {
            $rows[] = array('id' => $key, 'name' => $label, 'diff' => $diff);
        }
    }
    return $rows;
}, 10, 3);
