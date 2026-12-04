<?php
/**
 * Plugin Name: EG Bilingual UI
 * Description: Dual DE/EN markup for WordPress/PMPro/Woo pages so the brochure language switcher can toggle body copy, not only chrome.
 * Author: d4rl1ngt0n
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bilingual span pair (same contract as theme eg_bi).
 *
 * @param string $de German text.
 * @param string $en English text.
 * @return string
 */
function eg_ui_bi( $de, $en ) {
	$de = (string) $de;
	$en = (string) $en;
	return '<span class="de">' . esc_html( $de ) . '</span><span class="en" hidden>' . esc_html( $en ) . '</span>';
}

/**
 * Replace a string only in text nodes, never inside HTML tags/attributes.
 * WooCommerce add-to-cart links put "Add to cart" in aria-label; injecting
 * <span> there splits the attribute and dumps the rest of the tag as text.
 *
 * @param string $html        Markup.
 * @param string $needle      Plain text to replace.
 * @param string $replacement Replacement (may contain HTML).
 * @return string
 */
function eg_ui_replace_outside_tags( $html, $needle, $replacement ) {
	if ( $needle === '' || ! is_string( $html ) || strpos( $html, $needle ) === false ) {
		return $html;
	}
	return preg_replace_callback(
		'/(<script\b[^>]*>.*?<\/script>)|(<style\b[^>]*>.*?<\/style>)|(<[^>]*>)|([^<]+)/is',
		static function ( $m ) use ( $needle, $replacement ) {
			if ( empty( $m[4] ) ) {
				return $m[0];
			}
			return str_replace( $needle, $replacement, $m[4] );
		},
		$html
	);
}

/**
 * Replace whole text nodes (trimmed text equal to a key) with bilingual spans.
 * Exact match, so "New Password" never touches "Confirm New Password", and text that is
 * already inside a de/en span is left alone (no double wrapping).
 *
 * @param string                                  $html Markup.
 * @param array<string, array{0:string,1:string}> $map  English text => [German, English].
 * @return string
 */
function eg_ui_replace_exact_text_nodes( $html, array $map ) {
	if ( ! is_string( $html ) || $html === '' ) {
		return $html;
	}
	$prev_tag = '';
	return preg_replace_callback(
		'/(<script\b[^>]*>.*?<\/script>)|(<style\b[^>]*>.*?<\/style>)|(<[^>]*>)|([^<]+)/is',
		static function ( $m ) use ( $map, &$prev_tag ) {
			if ( empty( $m[4] ) ) {
				$prev_tag = $m[0];
				return $m[0];
			}
			$text = trim( $m[4] );
			if ( $text === '' || ! isset( $map[ $text ] ) || preg_match( '/class="(de|en)"/', $prev_tag ) ) {
				return $m[0];
			}
			$lead = substr( $m[4], 0, strpos( $m[4], $text ) );
			$tail = substr( $m[4], strlen( $lead ) + strlen( $text ) );
			return $lead . eg_ui_bi( $map[ $text ][0], $map[ $text ][1] ) . $tail;
		},
		$html
	);
}

/**
 * Texts of the members plugin's "Passwort vergessen?" / new-password screens (PMPro 3.8, not translated).
 *
 * @return array<string, array{0:string,1:string}>
 */
function eg_ui_password_reset_pairs() {
	$pairs = array(
		'Please enter your username or email address. You will receive a link to create a new password via email.' => 'Bitte geben Sie Ihren Benutzernamen oder Ihre E-Mail-Adresse ein. Sie erhalten eine E-Mail mit einem Link, über den Sie ein neues Passwort festlegen.',
		'Check your email for a link to reset your password.' => 'Bitte sehen Sie in Ihr E-Mail-Postfach: Wir haben Ihnen einen Link zum Festlegen eines neuen Passworts geschickt.',
		'Check your email for the confirmation link.'          => 'Bitte sehen Sie in Ihr E-Mail-Postfach: Wir haben Ihnen einen Bestätigungslink geschickt.',
		'Your password reset link appears to be invalid. Please request a new link below.' => 'Dieser Link ist ungültig. Bitte fordern Sie unten einen neuen Link an.',
		'Your password reset link has expired. Please request a new link below.' => 'Dieser Link ist abgelaufen. Bitte fordern Sie unten einen neuen Link an.',
		'Your reset password key is invalid.'                  => 'Dieser Link ist ungültig.',
		'Your reset password key is expired, please request a new key from the password reset page.' => 'Dieser Link ist abgelaufen. Bitte fordern Sie über „Passwort vergessen?“ einen neuen an.',
		'Your password has successfully been updated.'         => 'Ihr neues Passwort ist gespeichert. Sie können sich jetzt anmelden.',
		'There was a problem updating your password'           => 'Das Passwort konnte nicht gespeichert werden',
		'There is no account with that username or email address.' => 'Zu diesem Benutzernamen oder dieser E-Mail-Adresse gibt es kein Konto.',
		'Please enter a valid username.'                       => 'Bitte geben Sie einen gültigen Benutzernamen ein.',
		'New passwords do not match.'                          => 'Die beiden Passwörter stimmen nicht überein.',
		'Please complete all fields.'                          => 'Bitte füllen Sie alle Felder aus.',
		'The email could not be sent. This site may not be correctly configured to send emails.' => 'Die E-Mail konnte nicht gesendet werden.',
		'There was an unexpected error regarding your email. Please try again' => 'Beim Senden der E-Mail ist ein Fehler aufgetreten. Bitte versuchen Sie es noch einmal',
		'Password Reset'                                       => 'Passwort zurücksetzen',
		'New Password'                                         => 'Neues Passwort',
		'Confirm New Password'                                 => 'Neues Passwort wiederholen',
		'Strength Indicator'                                   => 'Passwortstärke',
	);
	$out = array();
	foreach ( $pairs as $en => $de ) {
		$out[ $en ] = array( $de, $en );
	}
	return $out;
}

/**
 * Known page titles by slug.
 *
 * @return array<string, array{0:string,1:string}>
 */
function eg_ui_title_map() {
	return array(
		'login'                   => array( 'Anmelden', 'Log In' ),
		'log-in'                  => array( 'Anmelden', 'Log In' ),
		'mitglieder'              => array( 'Mitglieder', 'Members' ),
		'positionen'              => array( 'Positionen', 'Positions' ),
		'dossiers'                => array( 'Dossiers', 'Dossiers' ),
		'studien'                 => array( 'Studien', 'Studies' ),
		'shop'                    => array( 'Shop', 'Shop' ),
		'cart'                    => array( 'Warenkorb', 'Cart' ),
		'checkout'                => array( 'Kasse', 'Checkout' ),
		'my-account'              => array( 'Mein Konto', 'My account' ),
		'membership-account'      => array( 'Mitgliedskonto', 'Membership Account' ),
		'membership-levels'       => array( 'Mitgliedschaft', 'Membership Levels' ),
		'membership-checkout'     => array( 'Mitgliedschaft Checkout', 'Membership Checkout' ),
		'membership-confirmation' => array( 'Bestätigung', 'Membership Confirmation' ),
		'membership-billing'      => array( 'Abrechnung', 'Membership Billing' ),
		'membership-cancel'       => array( 'Kündigen', 'Membership Cancel' ),
		'membership-orders'       => array( 'Bestellungen', 'Membership Orders' ),
		'your-profile'            => array( 'Ihr Profil', 'Your Profile' ),
	);
}

/**
 * Replace main singular page title with bilingual markup.
 */
add_filter(
	'the_title',
	function ( $title, $post_id ) {
		if ( is_admin() || ! did_action( 'wp' ) || ! is_singular() || ! in_the_loop() ) {
			return $title;
		}
		if ( (int) $post_id !== (int) get_queried_object_id() ) {
			return $title;
		}
		$slug = get_post_field( 'post_name', (int) $post_id );
		$map  = eg_ui_title_map();
		if ( isset( $map[ $slug ] ) ) {
			return eg_ui_bi( $map[ $slug ][0], $map[ $slug ][1] );
		}
		return $title;
	},
	20,
	2
);

/**
 * Mitglieder hub body: bilingual + correct /app/ links (no /app/app/).
 */
add_filter(
	'the_content',
	function ( $content ) {
		if ( is_admin() || ! did_action( 'wp' ) || ! is_page() ) {
			return $content;
		}
		$qid = get_queried_object_id();
		if ( ! $qid ) {
			return $content;
		}
		$slug = get_post_field( 'post_name', $qid );
		if ( 'mitglieder' !== $slug ) {
			return $content;
		}
		if ( wp_get_post_parent_id( $qid ) ) {
			return $content;
		}

		$pos = esc_url( home_url( '/mitglieder/positionen/' ) );
		$dos = esc_url( home_url( '/mitglieder/dossiers/' ) );
		$stu = esc_url( home_url( '/mitglieder/studien/' ) );

		return '<p>' . eg_ui_bi(
			'Mitgliederbereich der Eurasien Gesellschaft e. V.',
			'Members area of Eurasien Gesellschaft e. V.'
		) . '</p><p>'
			. '<a href="' . $pos . '">' . eg_ui_bi( 'Positionen', 'Positions' ) . '</a> · '
			. '<a href="' . $dos . '">' . eg_ui_bi( 'Dossiers', 'Dossiers' ) . '</a> · '
			. '<a href="' . $stu . '">' . eg_ui_bi( 'Studien', 'Studies' ) . '</a>'
			. '</p>';
	},
	5
);

/**
 * Rewrite common PMPro gate / login / Woo strings inside content to bilingual spans.
 */
add_filter(
	'the_content',
	function ( $content ) {
		if ( is_admin() || ! did_action( 'wp' ) || ! is_string( $content ) || $content === '' ) {
			return $content;
		}

		$pairs = array(
			'Membership Required'       => array( 'Mitgliedschaft erforderlich', 'Membership Required' ),
			'You must be a member to access this content.' => array( 'Sie müssen Mitglied sein, um diesen Inhalt zu sehen.', 'You must be a member to access this content.' ),
			'View Membership Levels'    => array( 'Mitgliedschaft ansehen', 'View Membership Levels' ),
			'Already a member?'         => array( 'Bereits Mitglied?', 'Already a member?' ),
			'Log in here'               => array( 'Hier anmelden', 'Log in here' ),
			'Username or Email Address' => array( 'Benutzername oder E-Mail-Adresse', 'Username or Email Address' ),
			'Remember Me'               => array( 'Angemeldet bleiben', 'Remember Me' ),
			'Lost Password?'            => array( 'Passwort vergessen?', 'Lost Password?' ),
			'Add to cart'               => array( 'In den Warenkorb', 'Add to cart' ),
			'View cart'                 => array( 'Warenkorb ansehen', 'View cart' ),
		);

		foreach ( $pairs as $needle => $bi ) {
			if ( strpos( $content, $needle ) === false ) {
				continue;
			}
			// Avoid double-wrapping.
			if ( strpos( $content, 'class="de">' . $bi[0] ) !== false ) {
				continue;
			}
			$content = eg_ui_replace_outside_tags( $content, $needle, eg_ui_bi( $bi[0], $bi[1] ) );
		}

		$content = eg_ui_replace_exact_text_nodes( $content, eg_ui_password_reset_pairs() );

		// Standalone "Log In" as visible text (not input values): replace label-like occurrences.
		$content = preg_replace(
			'/(<(?:label|a|h1|h2|button)[^>]*>\\s*)Log In(\\s*<\\/)/i',
			'$1' . eg_ui_bi( 'Anmelden', 'Log In' ) . '$2',
			$content
		);

		// Password label text nodes (not attributes).
		$content = preg_replace(
			'/(<label[^>]*for=["\']user_pass["\'][^>]*>\\s*)Password(\\s*<\\/label>)/i',
			'$1' . eg_ui_bi( 'Passwort', 'Password' ) . '$2',
			$content
		);

		return $content;
	},
	99
);

/**
 * Client-side: bilingual values for inputs/buttons that cannot contain HTML.
 */
add_action(
	'wp_footer',
	function () {
		if ( is_admin() ) {
			return;
		}
		?>
<script id="eg-bilingual-ui">
(function () {
  var pairs = [
    { sel: '#wp-submit, input[name="wp-submit"]', de: 'Anmelden', en: 'Log In' },
    { sel: '#lostpasswordform input[type="submit"]', de: 'Neues Passwort anfordern', en: 'Get New Password' },
    { sel: '#resetpass-button', de: 'Passwort speichern', en: 'Reset Password' },
    { sel: 'button[name="add-to-cart"], .single_add_to_cart_button, a.add_to_cart_button, .ajax_add_to_cart', de: 'In den Warenkorb', en: 'Add to cart' },
    { sel: 'a.added_to_cart', de: 'Warenkorb ansehen', en: 'View cart' },
    { sel: '.checkout-button, a.checkout-button', de: 'Zur Kasse', en: 'Checkout' }
  ];
  function lang() {
    return document.documentElement.getAttribute('data-eg-lang') === 'en' ? 'en' : 'de';
  }
  function passwordLabels() {
    var L = lang();
    return L === 'en'
      ? { show: 'Show Password', hide: 'Hide Password' }
      : { show: 'Passwort anzeigen', hide: 'Passwort verbergen' };
  }
  function applyPasswordToggle() {
    var labels = passwordLabels();
    document.querySelectorAll('.pmpro_form_field-password-toggle button, [id^="pmpro_btn-password-toggle"]').forEach(function (btn) {
      var showing = btn.getAttribute('data-toggle') === '1';
      var t = showing ? labels.hide : labels.show;
      var state = btn.querySelector('.pmpro_form_field-password-toggle-state');
      if (state) state.textContent = t;
      btn.setAttribute('aria-label', t);
    });
  }
  function apply() {
    var L = lang();
    pairs.forEach(function (p) {
      document.querySelectorAll(p.sel).forEach(function (el) {
        if (el.querySelector && el.querySelector('span.de')) return;
        var t = L === 'en' ? p.en : p.de;
        if (el.tagName === 'INPUT') el.value = t;
        else el.textContent = t;
      });
    });
    applyPasswordToggle();
  }
  document.addEventListener('click', function (e) {
    var btn = e.target.closest('.pmpro_form_field-password-toggle button, [id^="pmpro_btn-password-toggle"]');
    if (!btn) return;
    setTimeout(applyPasswordToggle, 0);
  });
  document.addEventListener('eg:lang', apply);
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', apply);
  else apply();
})();
</script>
		<?php
	},
	40
);
