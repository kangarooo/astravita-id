<?php
defined( 'ABSPATH' ) || exit;

/**
 * Settings page: Settings → AstraVita ID.
 *
 * Secrets can also come from wp-config.php so they never sit in the database:
 *   define( 'AVID_OIDC_CLIENT_SECRET', '...' );
 * Emergency admin password login while "Smart-ID only" is on:
 *   define( 'AVID_ADMIN_BYPASS', true );
 */
final class AVID_Settings {

	const OPTION = 'avid_settings';

	public static function defaults(): array {
		return array(
			'method_password'      => 1,
			'method_social'        => 1,
			'smartid_only'         => 0,
			'require_verified'     => 0,
			'verified_only_content' => 1,
			'bp_use_avid_signup'   => 1,
			'bp_signup_button'     => 1,
			'min_age'              => 16,
			'oidc_issuer'          => '',
			'oidc_client_id'       => '',
			'oidc_client_secret'   => '',
			'oidc_scopes'          => 'openid profile',
			'birthdate_claim'      => 'birthdate',
			'personal_code_claim'  => '',
			'button_label'         => 'Log in with Smart-ID',
			'block_disposable'     => 1,
			'check_mx'             => 1,
			'check_domain_age'     => 1,
			'new_domain_days'      => 60,
			'suspicious_threshold' => 50,
			'retention_days'       => 30,
			// Under 16.
			'kids_mode'               => 'theatre',
			'kids_theatre_path'       => '/theatre/',
			'kids_allowed_paths'      => '',
			// Multisite network.
			'ms_allow_sites'          => 1,
			'ms_site_equals_username' => 1,
			'ms_free_themes'          => '',
			'bp_share_to_site'        => 1,
			'magic_link'              => 0,
		) + self::provider_defaults();
	}

	/** sp_google_on / sp_google_id / sp_google_secret … for every built-in social login. */
	public static function provider_defaults(): array {
		$out = array();
		foreach ( array_keys( AVID_Social::providers() ) as $k ) {
			$out[ 'sp_' . $k . '_on' ]     = 0;
			$out[ 'sp_' . $k . '_id' ]     = '';
			$out[ 'sp_' . $k . '_secret' ] = '';
		}
		return $out;
	}

	/** Saved values: one network-wide option on Multisite, a normal option otherwise. */
	public static function stored(): array {
		return (array) ( is_multisite() ? get_site_option( self::OPTION, array() ) : get_option( self::OPTION, array() ) );
	}

	public static function get( string $key ) {
		$all = wp_parse_args( self::stored(), self::defaults() );
		if ( 'oidc_client_secret' === $key && defined( 'AVID_OIDC_CLIENT_SECRET' ) ) {
			return (string) AVID_OIDC_CLIENT_SECRET;
		}
		return $all[ $key ] ?? null;
	}

	public static function init(): void {
		add_filter( 'network_admin_plugin_action_links_' . plugin_basename( AVID_FILE ), array( __CLASS__, 'action_link' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( AVID_FILE ), array( __CLASS__, 'action_link' ) );
		if ( is_multisite() ) {
			add_action( 'network_admin_menu', array( __CLASS__, 'network_menu' ) );
			add_action( 'network_admin_edit_avid_settings', array( __CLASS__, 'network_save' ) );
			// Also under each site's Settings menu (super admins), pointing to the network page.
			add_action( 'admin_menu', array( __CLASS__, 'site_pointer_menu' ) );
			return;
		}
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
	}

	public static function menu(): void {
		add_options_page( 'AstraVita ID', 'AstraVita ID', 'manage_options', 'avid-settings', array( __CLASS__, 'render' ) );
	}

	public static function page_url(): string {
		return is_multisite() ? network_admin_url( 'settings.php?page=avid-settings' ) : admin_url( 'options-general.php?page=avid-settings' );
	}

	/** "Settings" link next to the plugin on the Plugins page. */
	public static function action_link( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( self::page_url() ) . '">Settings</a>' );
		return $links;
	}

	/** Multisite: Settings → AstraVita ID on a site just opens the network page. */
	public static function site_pointer_menu(): void {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			return;
		}
		$hook = add_options_page( 'AstraVita ID', 'AstraVita ID', 'manage_network_options', 'avid-settings', '__return_null' );
		add_action(
			'load-' . $hook,
			static function () {
				wp_safe_redirect( self::page_url() );
				exit;
			}
		);
	}

	/** Multisite: Network Admin → Settings → AstraVita ID. */
	public static function network_menu(): void {
		add_submenu_page( 'settings.php', 'AstraVita ID', 'AstraVita ID', 'manage_network_options', 'avid-settings', array( __CLASS__, 'render' ) );
	}

	public static function network_save(): void {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( 'Not allowed.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'avid_settings' );
		update_site_option( self::OPTION, self::sanitize( $_POST[ self::OPTION ] ?? array() ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- sanitize() below.
		wp_safe_redirect( add_query_arg( array( 'page' => 'avid-settings', 'updated' => 'true' ), network_admin_url( 'settings.php' ) ) );
		exit;
	}

	public static function register(): void {
		register_setting(
			'avid',
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => self::defaults(),
			)
		);
	}

	public static function sanitize( $input ): array {
		$input = (array) $input;
		$d     = self::defaults();
		$out   = array();
		foreach ( $d as $key => $default ) {
			if ( is_int( $default ) ) {
				$out[ $key ] = isset( $input[ $key ] ) ? max( 0, (int) $input[ $key ] ) : ( in_array( $key, array( 'min_age', 'new_domain_days', 'suspicious_threshold', 'retention_days' ), true ) ? $default : 0 );
			} else {
				$out[ $key ] = isset( $input[ $key ] ) ? sanitize_text_field( wp_unslash( $input[ $key ] ) ) : $default;
			}
		}
		$out['kids_mode']   = in_array( $out['kids_mode'], array( 'theatre', 'block' ), true ) ? $out['kids_mode'] : 'theatre';
		$out['oidc_issuer'] = esc_url_raw( untrailingslashit( $out['oidc_issuer'] ) );
		// Keep a stored secret when its field is left empty.
		$saved = self::stored();
		foreach ( array_keys( $out ) as $key ) {
			if ( str_ends_with( $key, '_secret' ) && '' === $out[ $key ] ) {
				$out[ $key ] = (string) ( $saved[ $key ] ?? '' );
			}
		}
		$out['min_age']        = max( 13, min( 21, $out['min_age'] ) );
		$out['retention_days'] = max( 1, min( 365, $out['retention_days'] ) );
		delete_site_transient( 'avid_oidc_discovery' );
		return $out;
	}

	public static function render(): void {
		$network = is_multisite();
		if ( ! current_user_can( $network ? 'manage_network_options' : 'manage_options' ) ) {
			return;
		}
		$o        = wp_parse_args( self::stored(), self::defaults() );
		$name     = self::OPTION;
		$callback = AVID_Auth_Flow::callback_url();
		$checkbox = static function ( string $key, string $label, string $help = '' ) use ( $o, $name ) {
			printf(
				'<label><input type="checkbox" name="%1$s[%2$s]" value="1" %3$s> %4$s</label>%5$s<br>',
				esc_attr( $name ),
				esc_attr( $key ),
				checked( 1, (int) $o[ $key ], false ),
				esc_html( $label ),
				$help ? ' <span class="description">' . esc_html( $help ) . '</span>' : ''
			);
		};
		$text = static function ( string $key, string $label, string $type = 'text', string $help = '' ) use ( $o, $name ) {
			$value = str_ends_with( $key, '_secret' ) ? '' : $o[ $key ];
			printf(
				'<tr><th scope="row"><label for="avid-%2$s">%4$s</label></th><td><input class="regular-text" type="%5$s" id="avid-%2$s" name="%1$s[%2$s]" value="%3$s">%6$s</td></tr>',
				esc_attr( $name ),
				esc_attr( $key ),
				esc_attr( (string) $value ),
				esc_html( $label ),
				esc_attr( $type ),
				$help ? '<p class="description">' . esc_html( $help ) . '</p>' : ''
			);
		};
		?>
		<div class="wrap">
			<h1>AstraVita ID</h1>
			<?php if ( $network && isset( $_GET['updated'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
				<div class="notice notice-success"><p>Settings saved.</p></div>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( $network ? network_admin_url( 'edit.php?action=avid_settings' ) : admin_url( 'options.php' ) ); ?>">
				<?php $network ? wp_nonce_field( 'avid_settings' ) : settings_fields( 'avid' ); ?>

				<h2>Login methods</h2>
				<p><strong>Smart-ID</strong> (and other eIDs your broker offers) is always on.</p>
				<?php
				$checkbox( 'method_password', 'Username / email + password' );
				$checkbox( 'magic_link', 'Email login link (no password)', 'Only for Smart-ID verified accounts. The link works once, for 15 minutes.' );
				$checkbox( 'method_social', 'Social logins from other plugins (Nextend etc.)', 'The built-in social logins below have their own switches.' );
				$checkbox( 'smartid_only', 'Smart-ID only', 'Turns off every other method, registration and password reset.' );
				$checkbox( 'require_verified', 'Other methods only for Smart-ID verified accounts', 'Prove age once with Smart-ID, then log in any enabled way.' );
				?>
				<h2>Social logins (built in)</h2>
				<p>Members link these in their profile after Smart-ID, then log in with one click. They never create new accounts. Return URL to register with every provider: <code><?php echo esc_html( AVID_Social::callback_url() ); ?></code></p>
				<table class="form-table" role="presentation">
					<?php foreach ( AVID_Social::providers() as $k => $p ) : ?>
						<tr>
							<th scope="row"><?php echo esc_html( $p['label'] ); ?></th>
							<td>
								<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[sp_<?php echo esc_attr( $k ); ?>_on]" value="1" <?php checked( 1, (int) $o[ 'sp_' . $k . '_on' ] ); ?>> On</label>
								<input class="regular-text" type="text" placeholder="Client ID" name="<?php echo esc_attr( $name ); ?>[sp_<?php echo esc_attr( $k ); ?>_id]" value="<?php echo esc_attr( $o[ 'sp_' . $k . '_id' ] ); ?>">
								<input class="regular-text" type="password" placeholder="<?php echo esc_attr( '' !== AVID_Social::secret( $k ) ? 'Secret saved (leave empty to keep)' : 'Client secret' ); ?>" name="<?php echo esc_attr( $name ); ?>[sp_<?php echo esc_attr( $k ); ?>_secret]" value="" autocomplete="new-password">
								<p class="description"><?php echo esc_html( 'Get keys: ' . $p['docs'] . '. Or set AVID_' . strtoupper( $k ) . '_SECRET in wp-config.php.' ); ?></p>
							</td>
						</tr>
					<?php endforeach; ?>
				</table>
				<p class="description">Planned later: Apple, Bluesky, Telegram, passkeys.</p>

				<h2>Content</h2>
				<?php
				$checkbox( 'verified_only_content', 'Only Smart-ID verified members can post, comment and upload', 'Everyone else can read. Includes BuddyPress activity, comments and new groups. Admins are never limited.' );
				$checkbox( 'bp_use_avid_signup', 'BuddyPress: use this registration instead of the BuddyPress sign-up page', 'Recommended, so every new member goes through the email check and Smart-ID.' );
				$checkbox( 'bp_signup_button', 'BuddyPress: also show a "Register with email and password" button there', 'Opens the BuddyPress sign-up page. Those members can read; posting and an own site need Smart-ID. Needs password login on.' );
				?>
				<p class="description">Emergency admin login while "Smart-ID only" is on: add <code>define( 'AVID_ADMIN_BYPASS', true );</code> to wp-config.php.</p>

				<table class="form-table" role="presentation">
					<?php $text( 'min_age', 'Minimum age', 'number' ); ?>
				</table>

				<h2>Smart-ID broker (OpenID Connect)</h2>
				<p>Works with eID Easy, Dokobit, Signicat, Authentigate or any OpenID Connect provider. Redirect URI to register with the broker: <code><?php echo esc_html( $callback ); ?></code></p>
				<table class="form-table" role="presentation">
					<?php
					$text( 'oidc_issuer', 'Issuer URL', 'url', 'The broker reads /.well-known/openid-configuration from here.' );
					$text( 'oidc_client_id', 'Client ID' );
					$text( 'oidc_client_secret', 'Client secret', 'password', defined( 'AVID_OIDC_CLIENT_SECRET' ) ? 'Set in wp-config.php.' : 'Leave empty to keep the saved secret.' );
					$text( 'oidc_scopes', 'Scopes', 'text', 'Must include the scope that returns the birth date, often "profile".' );
					$text( 'birthdate_claim', 'Birth date claim', 'text', 'Claim name with the birth date (YYYY-MM-DD).' );
					$text( 'personal_code_claim', 'Personal code claim (optional)', 'text', 'Fallback when no birth date is returned. Used only to calculate age; never stored.' );
					$text( 'button_label', 'Button text' );
					?>
				</table>

				<h2>Under 16</h2>
				<p>
					<label><input type="radio" name="<?php echo esc_attr( $name ); ?>[kids_mode]" value="theatre" <?php checked( 'theatre', $o['kids_mode'] ); ?>> Kids account that can only open the theatre (premade content, post by post). They can read, not post.</label><br>
					<label><input type="radio" name="<?php echo esc_attr( $name ); ?>[kids_mode]" value="block" <?php checked( 'block', $o['kids_mode'] ); ?>> No account under 16</label>
				</p>
				<table class="form-table" role="presentation">
					<?php
					$text( 'kids_theatre_path', 'Theatre page (path on the main site)', 'text', 'e.g. /theatre/' );
					$text( 'kids_allowed_paths', 'Other paths kids may open', 'text', 'Comma-separated, e.g. /learn/kids/' );
					?>
				</table>

				<?php if ( $network ) : ?>
					<h2>Member sites (Multisite)</h2>
					<?php
					$checkbox( 'ms_allow_sites', 'Verified 16+ members can create their own site with the "Create my site" button', 'Not made automatically. One site per member.' );
					$checkbox( 'ms_site_equals_username', 'The site address must be the member\'s username', 'e.g. anna.astravita.pro' );
					$checkbox( 'bp_share_to_site', 'BuddyPress: members can also publish their activity posts on their own site (each member turns it on in their profile)' );
					?>
					<table class="form-table" role="presentation">
						<?php $text( 'ms_free_themes', 'Main themes for free sites', 'text', 'Theme folder names, comma-separated, e.g. astravita,twentytwentyfive. Paid sites (Sites → Edit → AstraVita plan) can also use their own theme. Empty = every network-enabled theme.' ); ?>
					</table>
				<?php endif; ?>

				<h2>Registration protection</h2>
				<?php
				$checkbox( 'block_disposable', 'Block temporary / disposable email addresses' );
				$checkbox( 'check_mx', 'Check that the email domain can receive mail' );
				$checkbox( 'check_domain_age', 'Look up when the email domain was registered (RDAP)' );
				?>
				<table class="form-table" role="presentation">
					<?php
					$text( 'new_domain_days', 'Domain counts as "new" if younger than (days)', 'number' );
					$text( 'suspicious_threshold', 'Suspicion score that blocks sign-up (0–100)', 'number' );
					$text( 'retention_days', 'Keep sign-up attempt log for (days)', 'number', 'Personal data: keep it short (GDPR).' );
					?>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
