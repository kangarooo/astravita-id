<?php
defined( 'ABSPATH' ) || exit;

/**
 * BuddyPress keeps its own sign-up page. When it has one (/register), BuddyPress
 * itself sends wp-signup.php and wp-login.php?action=register there; we leave that
 * alone and add our steps to its form:
 * - choice "Smart-ID" or "Email and password" (setting bp_signup_button);
 * - 16+ tick, temp-email check and attempt log for both;
 * - Smart-ID: the account is made only after Smart-ID shows the age, with the
 *   profile fields filled in on the form, and an own site if chosen;
 * - email and password: BuddyPress makes the account as usual, never a site.
 *
 * Without BuddyPress, or when it has no sign-up page, nothing here runs and the
 * normal wp-signup.php / wp-login.php registration is used (class-multisite.php,
 * class-auth-flow.php).
 */
final class AVID_BuddyPress {

	/** The email already has an account: offer the login page. */
	private static bool $offer_login = false;

	public static function init(): void {
		add_action( 'bp_loaded', array( __CLASS__, 'setup' ) );
	}

	public static function setup(): void {
		// Before BuddyPress' own handler (bp_core_screen_signup, priority 10).
		add_action( 'bp_screens', array( __CLASS__, 'prepare_page' ), 2 );
		add_action( 'bp_screens', array( __CLASS__, 'handle_smartid' ), 3 );
		add_action( 'bp_before_account_details_fields', array( __CLASS__, 'way_choice' ) );
		add_action( 'bp_before_registration_submit_buttons', array( __CLASS__, 'extra_fields' ) );
		add_action( 'bp_before_registration_submit_buttons', array( __CLASS__, 'username_help' ), 5 );
		add_action( 'bp_before_registration_submit_buttons', array( __CLASS__, 'own_password' ), 5 );
		add_filter( 'bp_get_signup_username_value', array( __CLASS__, 'tidy_username' ), 1 );
		add_action( 'bp_signup_validate', array( __CLASS__, 'validate' ) );
		add_action( 'avid_user_registered', array( __CLASS__, 'save_profile' ), 5, 2 );
		add_filter( 'bp_rest_signup_create_item_permissions_check', array( __CLASS__, 'close_rest_signup' ) );
		// BuddyPress' own mailer skips wp_mail(), so SMTP plugins never see its emails
		// (activation, messages, invites). Send them through wp_mail(), as plain text.
		add_filter( 'bp_email_use_wp_mail', '__return_true' );
	}

	/** Does BuddyPress have its own sign-up page (so registration happens there)? */
	public static function has_signup_page(): bool {
		return function_exists( 'bp_has_custom_signup_page' ) && bp_has_custom_signup_page();
	}

	private static function is_signup_page(): bool {
		return function_exists( 'bp_is_register_page' ) && bp_is_register_page() && ! is_user_logged_in();
	}

	/**
	 * Ways to register on the BuddyPress page, first one is preselected.
	 *
	 * @return string[] 'smartid' and/or 'email'
	 */
	public static function ways(): array {
		if ( ! bp_get_signup_allowed() ) {
			return array( 'email' ); // Closed, or by invitation / request: BuddyPress decides.
		}
		// Password accounts log in with a password, so password login must be on.
		$email = AVID_Settings::get( 'bp_signup_button' ) && AVID_Method_Guard::password_allowed();
		if ( ! $email ) {
			return array( 'smartid' );
		}
		return AVID_OIDC::is_configured() ? array( 'smartid', 'email' ) : array( 'email' );
	}

	private static function chosen_way(): string {
		$ways = self::ways();
		$way  = sanitize_key( $_POST['avid_way'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
		return in_array( $way, $ways, true ) ? $way : $ways[0];
	}

	private static function sites_offered(): bool {
		return is_multisite() && AVID_Settings::get( 'ms_allow_sites' ) && 'all' === get_site_option( 'registration' );
	}

	/* ----------------------------------------------------------------- form */

	/**
	 * BuddyPress would also create a site for the new, unverified member when the
	 * network allows sites. Sites are only for Smart-ID verified members, so its
	 * "Site Details" are replaced by our own tick in extra_fields().
	 */
	public static function prepare_page(): void {
		if ( ! self::is_signup_page() ) {
			return;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // A cached form has an expired security code.
		}
		// "Anna" is accepted as "anna". When letters would have to be removed, the error
		// is shown with the corrected name in the field, so nobody gets a name by surprise.
		if ( isset( $_POST['signup_username'] ) && is_string( $_POST['signup_username'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$typed = strtolower( trim( $_POST['signup_username'] ) ); // phpcs:ignore WordPress.Security -- only compared, checked by BuddyPress.
			if ( self::tidy_username( $typed ) === $typed ) {
				$_POST['signup_username'] = $typed;
			}
		}
		unset( $_POST['signup_with_blog'] ); // phpcs:ignore WordPress.Security.NonceVerification -- only removes a value.
		if ( is_multisite() && 'all' === bp_core_get_root_option( 'registration' ) ) {
			// This request only. Set as a whole: BuddyPress hands out a copy.
			buddypress()->site_options = array_merge( (array) buddypress()->site_options, array( 'registration' => 'user' ) );
		}
	}

	/** The name as a network allows it: "Jānis B." → "janisb", "Jānis.Bērziņš" → "janis-berzins". A single site allows more, so nothing changes there. */
	public static function tidy_username( $name ) {
		if ( ! is_multisite() || ! is_string( $name ) ) {
			return $name;
		}
		$name = str_replace( '.', '-', strtolower( remove_accents( wp_unslash( $name ) ) ) );
		$name = (string) preg_replace( '/[^a-z0-9-]/', '', $name );
		return trim( (string) preg_replace( '/-{2,}/', '-', $name ), '-' );
	}

	/**
	 * Puts the Name field first and suggests a username from it ("Jānis Bērziņš" →
	 * "janis-berzins") until the person types their own. Corrects the username while
	 * it is typed and says why, instead of an error after submitting.
	 */
	public static function username_help(): void {
		if ( ! is_multisite() ) {
			return;
		}
		$name_field = bp_is_active( 'xprofile' ) ? 'field_' . (int) bp_xprofile_fullname_field_id() : '';
		?>
		<p id="avid-name-help" role="status" hidden><?php echo esc_html( AVID_Multisite::name_rule() ); ?></p>
		<?php if ( AVID_Settings::get( 'ms_allow_sites' ) ) : ?>
		<div id="avid-site-note">
			<p><?php echo esc_html( 'With your username you can also get your own website:' ); ?> <strong><span id="avid-site-name">username</span><?php echo esc_html( '.' . AVID_Multisite::sites_domain() ); ?></strong></p>
			<p><?php echo esc_html( 'For your profile, group or page, choose:' ); ?></p>
			<ul>
				<li><?php echo esc_html( 'a WordPress site' ); ?></li>
				<li><?php echo esc_html( 'your own design from GitHub' ); ?></li>
				<li><?php echo esc_html( 'a design you order at' ); ?> <a href="<?php echo esc_url( 'https://dev.' . AVID_Multisite::sites_domain() . '/' ); ?>" target="_blank" rel="noopener"><?php echo esc_html( 'dev.' . AVID_Multisite::sites_domain() ); ?></a></li>
			</ul>
			<p><?php echo esc_html( 'A dot does not work in that address, so dots in the username are changed to a hyphen (-).' ); ?></p>
		</div>
		<?php endif; ?>
		<style>#avid-site-note{margin:10px 0 16px;padding:14px 16px;border:1px solid color-mix(in srgb,currentColor 25%,transparent);border-radius:10px;font-size:14px;line-height:1.5}#avid-site-note p{margin:0 0 6px;font-size:inherit}#avid-site-note p:last-child{margin:0}#avid-site-note ul{margin:0 0 8px;padding-left:20px;list-style:disc}#avid-site-note li{margin:0}#avid-site-note strong{overflow-wrap:anywhere}#avid-site-note a{color:inherit;text-decoration:underline!important;font-weight:600}#avid-name-help{margin:6px 0 12px;font-size:.9em;font-weight:600;color:inherit}#avid-name-help[hidden],#profile-details-section[hidden]{display:none}#register-page #basic-details-section>.editfield{margin:16px 0}</style>
		<script>
		(function () {
			var field = document.querySelector('#register-page [name="signup_username"], form [name="signup_username"]');
			var help = document.getElementById('avid-name-help');
			var note = document.getElementById('avid-site-note'), site = document.getElementById('avid-site-name'), hadDot = false;
			var dotText = <?php echo wp_json_encode( 'The dot was changed to a hyphen (-).', JSON_HEX_TAG ); ?>;
			if (!field || !help) { return; }
			var rule = help.textContent;
			field.after(help);
			if (note) { help.after(note); }
			function address() { // The address in the note follows the username.
				if (site) { site.textContent = tidy(field.value).replace(/-$/, '') || 'username'; }
			}
			field.setAttribute('autocapitalize', 'none');
			field.setAttribute('spellcheck', 'false');
			field.setAttribute('aria-describedby', ((field.getAttribute('aria-describedby') || '') + ' avid-name-help').trim());
			function tidy(text) {
				return text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/\./g, '-').replace(/[^a-z0-9-]/g, '').replace(/-{2,}/g, '-').replace(/^-/, '');
			}
			function correct(event) {
				if (event.isComposing) { return; } // A letter such as ā may still be on its way.
				var was = field.value, now = tidy(was);
				if (event.type === 'change') { now = now.replace(/-$/, ''); } // While typing, more may follow the hyphen.
				hadDot = (hadDot || was.indexOf('.') > 0) && now.indexOf('-') > 0;
				if (hadDot) { help.textContent = dotText; help.hidden = false; }
				if (was === now) { address(); return; }
				var at = field.selectionStart === null ? now.length : tidy(was.slice(0, field.selectionStart)).length;
				field.value = now;
				address();
				if (document.activeElement === field) { field.setSelectionRange(at, at); }
				if (!hadDot) { help.textContent = rule; help.hidden = false; }
			}
			var name = document.querySelector('form [name="' + <?php echo wp_json_encode( $name_field, JSON_HEX_TAG ); ?> + '"]');
			var suggestText = <?php echo wp_json_encode( 'Suggested from your name, you can change it.', JSON_HEX_TAG ); ?>;
			function suggestion() {
				var text = tidy(name.value.trim().replace(/[\s_]+/g, '-')).slice(0, 60).replace(/-$/, '');
				return text.length >= 4 && /[a-z]/.test(text) ? text : ''; // WordPress needs 4 characters and a letter.
			}
			if (name) {
				var row = name.closest('.editfield'), label = document.querySelector('label[for="' + field.id + '"]');
				var section = row && row.closest('#profile-details-section');
				if (row && label) {
					label.before(row);
					if (section && !section.querySelector('.editfield')) { section.hidden = true; } // Only the name was there.
				}
				var own = field.value !== '' && field.value !== suggestion(); // The person's own choice is never overwritten.
				name.addEventListener('input', function () {
					if (own) { return; }
					field.value = suggestion();
					address();
					hadDot = false;
					var foreign = !field.value && /[^\u0000-\u024f\u0300-\u036f\u1e00-\u1eff\u2000-\u206f]/.test(name.value); // E.g. Cyrillic: say what to type.
					help.textContent = foreign ? rule : suggestText;
					help.hidden = !field.value && !foreign;
				});
				field.addEventListener('input', function () {
					own = field.value !== ''; // Emptied: suggest again.
					if (!hadDot && (!own || help.textContent !== rule)) { help.hidden = true; } // Drop an outdated suggestion, keep the rule.
				});
			}
			address();
			field.addEventListener('input', correct);
			field.addEventListener('compositionend', function () { setTimeout(function () { correct({}); }); });
			field.addEventListener('change', correct); // Filled in by the browser.
		})();
		</script>
		<?php
	}

	/**
	 * WordPress fills in a random password and shows it openly. Here people choose
	 * their own: the field starts empty and hidden, and the eye button shows it.
	 * Runs before WordPress' own password script starts.
	 */
	public static function own_password(): void {
		?>
		<script>
		(function () {
			var pass = document.getElementById('pass1'), eye = document.querySelector('#register-page .wp-hide-pw');
			if (!pass) { return; }
			pass.removeAttribute('data-reveal');
			pass.removeAttribute('data-pw');
			pass.type = 'password';
			pass.required = true;
			pass.autocomplete = 'new-password';
			if (eye) {
				eye.setAttribute('data-toggle', '0');
				eye.setAttribute('aria-label', <?php echo wp_json_encode( __( 'Show password' ), JSON_HEX_TAG ); // phpcs:ignore WordPress.WP.I18n -- WordPress' own text. ?>);
				var icon = eye.querySelector('.dashicons');
				if (icon) { icon.className = 'dashicons dashicons-visibility'; }
			}
		})();
		</script>
		<?php
	}

	/** Top of the form: messages after Smart-ID, and the choice of way. */
	public static function way_choice(): void {
		$code = isset( $_GET['avid_msg'] ) ? sanitize_key( $_GET['avid_msg'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$msgs = AVID_Auth_Flow::messages();
		if ( isset( $msgs[ $code ] ) && empty( $_POST ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			printf( '<div class="avid-message" role="alert"><p>%s</p></div>', esc_html( $msgs[ $code ] ) );
		}
		if ( self::$offer_login ) {
			printf( '<div class="avid-message" role="alert"><p>You already have an account with this email address. <a href="%s">Log in</a></p></div>', esc_url( wp_login_url() ) );
		}
		do_action( 'bp_avid_smartid_errors' );

		$ways = self::ways();
		self::style( $ways );
		if ( 1 === count( $ways ) ) {
			printf( '<input type="hidden" name="avid_way" value="%s">', esc_attr( $ways[0] ) );
			return;
		}
		$way   = self::chosen_way();
		$later = AVID_Settings::get( 'verified_only_content' ) ? 'You can read everything. To post, confirm your age with Smart-ID later.' : 'You get an email to confirm your address.';
		$texts = array(
			'smartid' => array( 'Smart-ID', 'No password needed. You can post right away.' ),
			'email'   => array( 'Email and password', $later ),
		);
		echo '<fieldset class="avid-ways"><legend>How do you want to register?</legend>';
		foreach ( $ways as $w ) {
			printf(
				'<label class="avid-way"><input type="radio" name="avid_way" id="avid-way-%1$s" value="%1$s" %2$s><span><strong>%3$s</strong><small>%4$s</small></span></label>',
				esc_attr( $w ),
				checked( $way, $w, false ),
				esc_html( $texts[ $w ][0] ),
				esc_html( $texts[ $w ][1] )
			);
		}
		echo '</fieldset>';
	}

	/** Above the submit button: 16+ tick, own site, "Continue with Smart-ID". */
	public static function extra_fields(): void {
		$min = (int) AVID_Settings::get( 'min_age' );
		// phpcs:disable WordPress.Security.NonceVerification -- only refills the form.
		echo '<div class="avid-extra">';
		do_action( 'bp_avid_adult_errors' ); // The error for this tick is printed here.
		printf(
			'<p><label><input type="checkbox" name="avid_adult" value="1" %s> %s</label></p>',
			checked( ! empty( $_POST['avid_adult'] ), true, false ),
			esc_html( sprintf( 'I am %d or older', $min ) )
		);
		if ( in_array( 'smartid', self::ways(), true ) ) {
			echo '<div class="avid-smartid-only">';
			if ( self::sites_offered() ) {
				printf(
					'<p><label><input type="checkbox" name="avid_site" value="1" %s> %s</label></p>',
					checked( ! empty( $_POST['avid_site'] ), true, false ),
					esc_html( sprintf( 'Also create my own site (username.%s)', preg_replace( '/^www\./', '', get_network()->domain ) ) )
				);
			}
			printf(
				'<p class="description avid-note">%s</p>',
				esc_html(
					AVID_Kids::theatre_mode()
						? sprintf( 'Next: confirm with Smart-ID. Under %d? Leave the age box empty for a kids theatre account. We never store your personal code or birth date.', $min )
						: sprintf( 'Next: confirm with Smart-ID (%d+ only). We never store your personal code or birth date.', $min )
				)
			);
			// formnovalidate: the hidden password fields are "required" in the BuddyPress form.
			echo '<div class="submit"><input type="submit" name="avid_smartid" value="Continue with Smart-ID" formnovalidate></div></div>';
		}
		echo '</div>';
		// phpcs:enable
	}

	/** Works without JavaScript: the chosen way hides what it does not need. */
	private static function style( array $ways ): void {
		$form = '#register-page form';
		// Names from both BuddyPress template packs (Nouveau and Legacy).
		$pass = array( 'label[for="signup_password"]', 'label[for="signup_password_confirm"]', 'label[for="pass1"]', '#signup_password', '#signup_password_confirm', '.user-pass1-wrap', '.user-pass2-wrap', '.pw-weak', '#pass-strength-result', '.password-entry', '.password-entry-confirm', '.indicator-hint', '[name="signup_submit"]' );
		$hide = static fn( string $scope, array $what ) => implode( ',', array_map( static fn( $s ) => "$scope $s", $what ) ) . '{display:none!important}';
		$css  = in_array( 'email', $ways, true )
			? $hide( "$form:has(#avid-way-smartid:checked)", $pass ) . $hide( "$form:has(#avid-way-email:checked)", array( '.avid-smartid-only' ) )
			: $hide( $form, $pass );
		$css .= '
			#register-page .avid-ways{border:0;margin:0 0 24px;padding:0;display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,220px),1fr));gap:12px}
			.avid-ways legend{font-weight:600;margin:0 0 8px;padding:0}
			#register-page .avid-way{display:flex;align-items:flex-start;gap:10px;margin:0;padding:14px;border:1px solid color-mix(in srgb,currentColor 30%,transparent);border-radius:10px;cursor:pointer}
			#register-page .avid-way:has(:checked){border-color:currentColor;box-shadow:inset 0 0 0 1px currentColor}
			#register-page .avid-way:has(#avid-way-smartid){padding-right:62px;background:url(' . esc_url( AVID_URL . 'assets/smart-id-icon.png' ) . ') no-repeat right 14px top 14px/40px 40px}
			#register-page .avid-way:has(#avid-way-smartid:checked){border-color:#05b7ae;box-shadow:inset 0 0 0 2px #05b7ae;background-color:color-mix(in srgb,#05b7ae 10%,transparent)}
			#avid-way-smartid{accent-color:#05b7ae}
			#register-page .avid-way:focus-within{outline:2px solid currentColor;outline-offset:2px}
			#register-page .avid-way input{margin:4px 0 0;flex:none}
			.avid-way strong,.avid-way small{display:block}
			.avid-way small{font-weight:400;margin-top:2px}
			.avid-message{margin:0 0 20px;padding:12px 16px;border:1px solid currentColor;border-radius:10px}
			.avid-message p{margin:0}
			.avid-extra{clear:both}
			#register-page#register-page{max-width:560px;margin-inline:auto;font-size:16px;line-height:1.5}
			#register-page#register-page .layout-wrap{display:block}
			#register-page#register-page .register-section{float:none;width:auto;max-width:none;margin:0 0 8px;padding:0}
			#register-page#register-page h2{margin:28px 0 12px;font-size:20px;line-height:1.3;font-weight:700}
			#register-page#register-page :is(label,legend){font-size:15px;font-weight:600;line-height:1.4}
			#register-page#register-page .register-section>label{display:block;margin:16px 0 6px}
			#register-page#register-page fieldset:not(.avid-ways){margin:0;padding:0;border:0;background:none}
			#register-page#register-page legend{margin:0 0 6px;padding:0}
			#register-page#register-page input:is([type=text],[type=email],[type=password]){display:block;box-sizing:border-box;width:100%;max-width:none;height:50px;margin:0;padding:0 14px;border:1px solid color-mix(in srgb,currentColor 35%,transparent);border-radius:10px;box-shadow:none;font-size:16px}
			#register-page#register-page input:is([type=text],[type=email],[type=password]):focus{border-color:currentColor;outline:2px solid currentColor;outline-offset:1px}
			#register-page#register-page input:is([type=text],[type=email]):user-invalid{border:2px solid #d63638}
			#register-page#register-page .user-pass1-wrap{width:auto;max-width:none}
			#register-page#register-page .wp-pwd{margin:0}
			#register-page#register-page .password-input-wrapper{position:relative;display:block;width:auto}
			#register-page#register-page #pass1{padding-right:56px}
			#register-page#register-page .wp-hide-pw{position:absolute;right:4px;top:4px;display:flex;align-items:center;justify-content:center;width:42px;height:42px;min-height:0;margin:0;padding:0;border:0;border-radius:8px;background:none;box-shadow:none;color:inherit}
			#register-page#register-page #pass-strength-result{width:auto;margin:8px 0 0;padding:6px 12px;border-radius:8px;font-size:14px;line-height:1.4;text-align:left}
			#register-page#register-page #pass-strength-result:not(.short,.bad,.good,.strong),#register-page#register-page .user-pass1-wrap:not(:has(#pass-strength-result:is(.short,.bad))) .pw-weak{display:none!important}
			#register-page#register-page #pass-strength-result{border:0;background:#f7c5c0;color:#1d2327;opacity:1}
			#register-page#register-page #pass-strength-result.bad{background:#fbd7a5}
			#register-page#register-page #pass-strength-result.good{background:#ffec8b}
			#register-page#register-page #pass-strength-result.strong{background:#9be7a4}
			#register-page#register-page .pw-weak label{display:flex;align-items:center;gap:8px;margin:10px 0 0}
			#register-page#register-page .indicator-hint{max-width:none;margin:8px 0 0;background:none;font-size:14px;line-height:1.45;color:inherit;opacity:.75}
			#register-page#register-page .field-visibility-settings-header{margin:6px 0 0;font-size:13px;opacity:.75}
			#register-page#register-page .avid-extra{margin-top:24px}
			#register-page#register-page .submit{float:none;margin:0;padding:0}
			#register-page#register-page input[name="signup_submit"]{width:100%;min-height:52px;margin:8px 0 0;padding:0 24px;border:0;border-radius:12px;background:#f0c06a;color:#060915;font-size:17px;font-weight:700;cursor:pointer}
			#register-page#register-page input[name="signup_submit"]:hover{background:#f7d08a}
			#register-page#register-page .bp-feedback{margin:0 0 8px;border-radius:10px;box-shadow:none;overflow:hidden;font-size:15px}
			#register-page#register-page .bp-feedback p{font-size:15px;line-height:1.5}
			.avid-extra p{margin:0 0 12px}
			#register-page .caps-warning{display:none}
			#register-page .caps-icon svg{width:20px;height:20px}
		';
		$css .= AVID_Auth_Flow::smartid_button_css( '#register-page input[name="avid_smartid"]' );
		echo '<style>' . $css . '</style>'; // phpcs:ignore WordPress.Security.EscapeOutput -- fixed text above.
	}

	/* ------------------------------------------------------------- Smart-ID */

	/**
	 * Smart-ID chosen → check the form, then go to Smart-ID. The account is made in
	 * AVID_Auth_Flow::callback() after the age check. With errors BuddyPress shows
	 * its form again. The chosen way counts, not the button: Enter presses the first one.
	 */
	public static function handle_smartid(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- checked below, or by BuddyPress for its own way.
		if ( ! self::is_signup_page() || ! isset( $_POST['signup_username'] ) || ( ! isset( $_POST['avid_smartid'] ) && ! isset( $_POST['signup_submit'] ) ) ) {
			return;
		}
		if ( 'smartid' !== self::chosen_way() ) {
			$_POST['signup_submit'] = '1'; // BuddyPress takes it from here.
			return;
		}
		unset( $_POST['signup_submit'] ); // Never let BuddyPress make this account itself.

		$signup = buddypress()->signup;
		if ( ! bp_verify_nonce_request( 'bp_new_signup' ) ) {
			$signup->errors = array( 'avid_smartid' => AVID_Auth_Flow::messages()['expired_form'] );
			self::show_errors();
			return;
		}
		$login   = sanitize_text_field( wp_unslash( $_POST['signup_username'] ) );
		$email   = sanitize_email( wp_unslash( $_POST['signup_email'] ?? '' ) );
		$account = bp_core_validate_user_signup( $login, $email );
		foreach ( array( 'user_name' => 'signup_username', 'user_email' => 'signup_email' ) as $code => $field ) {
			if ( $account['errors']->get_error_message( $code ) ) {
				$signup->errors[ $field ] = $account['errors']->get_error_message( $code );
			}
		}
		if ( ! empty( $_POST['signup-privacy-policy-check'] ) && bp_signup_requires_privacy_policy_acceptance() && empty( $_POST['signup-privacy-policy-accept'] ) ) {
			$signup->errors['signup_privacy_policy'] = __( 'You must indicate that you have read and agreed to the Privacy Policy.', 'buddypress' );
		}
		$signup->username = $login;
		$signup->email    = $email;
		$profile          = self::posted_profile();
		self::check_person( ! AVID_Kids::theatre_mode() );

		if ( empty( $signup->errors ) ) {
			$url = AVID_OIDC::is_configured()
				? AVID_OIDC::authorize_url(
					array(
						'mode'          => 'register',
						'user_login'    => $account['user_name'],
						'user_email'    => $account['user_email'],
						'claimed_adult' => ! empty( $_POST['avid_adult'] ),
						'wants_site'    => self::sites_offered() && ! empty( $_POST['avid_site'] ),
						'bp_profile'    => $profile,
						'journey'       => AVID_Attempt_Log::journey(),
					)
				)
				: new WP_Error( 'avid_config', 'Registration is not open yet: Smart-ID is not set up.' );
			if ( ! is_wp_error( $url ) ) {
				wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect -- broker URL from settings.
				exit;
			}
			$signup->errors['avid_smartid'] = $url->get_error_message();
		}
		self::show_errors();
		// phpcs:enable
	}

	/** Profile fields of the sign-up form; missing required ones become form errors. */
	private static function posted_profile(): array {
		$out = array();
		if ( ! bp_is_active( 'xprofile' ) ) {
			return $out;
		}
		// phpcs:disable WordPress.Security.NonceVerification -- caller checked it.
		foreach ( bp_xprofile_get_signup_field_ids() as $id ) {
			bp_xprofile_maybe_format_datebox_post_data( $id );
			$value = map_deep( wp_unslash( $_POST[ 'field_' . $id ] ?? '' ), static fn( $v ) => trim( (string) $v ) );
			if ( empty( $value ) ) {
				if ( xprofile_check_is_required_field( $id ) ) {
					buddypress()->signup->errors[ 'field_' . $id ] = __( 'This is a required field', 'buddypress' );
				}
				continue;
			}
			$out[ (int) $id ] = array( $value, sanitize_key( $_POST[ 'field_' . $id . '_visibility' ] ?? '' ) );
		}
		// phpcs:enable
		return $out;
	}

	/**
	 * WordPress writes some messages with HTML ("<strong>Error:</strong> … <a>Log in</a>"),
	 * but BuddyPress shows field errors as plain text, tags included. Make them plain;
	 * the login link is shown above the form instead.
	 */
	private static function plain_errors(): void {
		$signup = buddypress()->signup;
		if ( empty( $signup->errors ) ) {
			return;
		}
		foreach ( $signup->errors as $field => $message ) {
			if ( 'signup_email' === $field && str_contains( (string) $message, '<a ' ) && email_exists( (string) ( $signup->email ?? '' ) ) ) {
				self::$offer_login = true;
			}
			$message                  = preg_replace( '#^\s*<strong>[^<]*</strong>\s*:?\s*#', '', (string) $message ); // "Error:"
			$signup->errors[ $field ] = trim( wp_strip_all_tags( $message ) );
		}
	}

	/** Same as BuddyPress does for its own errors. */
	private static function show_errors(): void {
		self::plain_errors();
		foreach ( (array) buddypress()->signup->errors as $field => $message ) {
			add_action(
				'bp_' . $field . '_errors',
				static function () use ( $field, $message ) {
					echo wp_kses( apply_filters( 'bp_members_signup_error_message', '<div class="error">' . $message . '</div>', $field ), array( 'div' => array( 'class' => true ) ) );
				}
			);
		}
	}

	/** After Smart-ID made the account: fill the BuddyPress profile from the form. */
	public static function save_profile( int $user_id, array $ctx ): void {
		if ( ! isset( $ctx['bp_profile'] ) ) {
			return;
		}
		if ( bp_is_active( 'xprofile' ) ) {
			$real = array( 'first_name' => get_user_meta( $user_id, 'first_name', true ), 'last_name' => get_user_meta( $user_id, 'last_name', true ) );
			foreach ( $ctx['bp_profile'] as $id => list( $value, $visibility ) ) {
				xprofile_set_field_data( $id, $user_id, $value );
				if ( $visibility && 'disabled' !== xprofile_get_field( $id )->allow_custom_visibility ) {
					xprofile_set_field_visibility_level( $id, $user_id, $visibility );
				}
			}
			// Show the name they chose; first and last name stay as Smart-ID gave them.
			$name = xprofile_get_field_data( bp_xprofile_fullname_field_id(), $user_id );
			if ( $name ) {
				wp_update_user( array( 'ID' => $user_id, 'display_name' => wp_slash( wp_strip_all_tags( $name ) ) ) );
				foreach ( $real as $key => $v ) { // BuddyPress copied the chosen name over them.
					update_user_meta( $user_id, $key, wp_slash( $v ) );
				}
			}
		}
		bp_update_user_last_activity( $user_id ); // Lists them under Members.
	}

	/* ---------------------------------------------------------- both ways */

	/** 16+ tick and email check. Adds BuddyPress form errors and logs the attempt. */
	private static function check_person( bool $tick_required ): void {
		$signup  = buddypress()->signup;
		$claimed = ! empty( $_POST['avid_adult'] ); // phpcs:ignore WordPress.Security.NonceVerification -- callers run after the nonce check.
		if ( ! $claimed && $tick_required ) {
			$signup->errors['avid_adult'] = sprintf( 'You must be %d or older to register here.', (int) AVID_Settings::get( 'min_age' ) );
		}
		$email = isset( $signup->email ) ? (string) $signup->email : '';
		if ( '' === $email ) {
			return;
		}
		$check = AVID_Email_Check::check( $email );
		AVID_Attempt_Log::add_email_check( $check, $claimed );
		if ( in_array( $check['verdict'], array( 'disposable', 'invalid', 'suspicious' ), true ) && AVID_Settings::get( 'block_disposable' ) ) {
			$signup->errors['signup_email'] = 'disposable' === $check['verdict']
				? 'Temporary email addresses cannot be used. Please use your real email.'
				: 'This email address cannot be used. Please use your main personal email.';
		}
	}

	/** Email and password way: BuddyPress validates, we add ours. */
	public static function validate(): void {
		self::check_person( true );
		self::plain_errors(); // BuddyPress shows them right after this.
	}

	/** The BuddyPress REST API could make accounts without the tick and the email check. */
	public static function close_rest_signup( $allowed ) {
		if ( true !== $allowed || bp_current_user_can( 'bp_moderate' ) ) {
			return $allowed;
		}
		return new WP_Error( 'avid_use_form', 'Please register on the website.', array( 'status' => rest_authorization_required_code() ) );
	}
}
