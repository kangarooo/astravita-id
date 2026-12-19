<?php
defined( 'ABSPATH' ) || exit;

/**
 * Log of sign-up steps, grouped into "journeys" (one browser = one journey cookie).
 * Lets the report show: temp email tried first → real email second,
 * "said 16+" vs. what Smart-ID returned, and people who gave up at Smart-ID.
 *
 * Personal data: emails are kept for the retention period only (Settings),
 * IP and browser are stored as salted hashes, never in plain text.
 */
final class AVID_Attempt_Log {

	const DB_VERSION = '1';
	const COOKIE     = 'avid_journey';

	public static function table(): string {
		global $wpdb;
		return $wpdb->base_prefix . 'avid_attempts'; // One table for the whole network.
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE $table (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				journey char(32) NOT NULL,
				created_at datetime NOT NULL,
				step varchar(20) NOT NULL,
				email varchar(254) DEFAULT NULL,
				email_domain varchar(190) DEFAULT NULL,
				verdict varchar(20) DEFAULT NULL,
				score tinyint(3) unsigned DEFAULT NULL,
				label varchar(20) DEFAULT NULL,
				reasons text DEFAULT NULL,
				domain_created date DEFAULT NULL,
				claimed_adult tinyint(1) DEFAULT NULL,
				smartid_result varchar(20) DEFAULT NULL,
				user_id bigint(20) unsigned DEFAULT NULL,
				ip_hash char(64) DEFAULT NULL,
				ua_hash char(64) DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY journey (journey),
				KEY created_at (created_at),
				KEY ip_hash (ip_hash)
			) $charset;"
		);
		update_site_option( 'avid_db_version', self::DB_VERSION );
	}

	public static function maybe_upgrade(): void {
		if ( get_site_option( 'avid_db_version' ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	/** Current browser's journey id; creates the cookie on first use. */
	public static function journey(): string {
		static $id = null;
		if ( $id ) {
			return $id;
		}
		$cookie = isset( $_COOKIE[ self::COOKIE ] ) ? sanitize_key( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '';
		if ( preg_match( '/^[a-f0-9]{32}$/', $cookie ) ) {
			return $id = $cookie;
		}
		$id = bin2hex( random_bytes( 16 ) );
		if ( ! headers_sent() ) {
			setcookie(
				self::COOKIE,
				$id,
				array(
					'expires'  => time() + 30 * DAY_IN_SECONDS,
					'path'     => COOKIEPATH ?: '/',
					'domain'   => COOKIE_DOMAIN ?: '',
					'secure'   => is_ssl(),
					'httponly' => true,
					'samesite' => 'Lax',
				)
			);
		}
		$_COOKIE[ self::COOKIE ] = $id;
		return $id;
	}

	/** @param array<string,mixed> $row */
	public static function add( array $row ): void {
		global $wpdb;
		$ua   = isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) : '';
		$data = array(
			'journey'        => self::journey(),
			'created_at'     => current_time( 'mysql', true ),
			'step'           => (string) ( $row['step'] ?? 'email' ),
			'email'          => $row['email'] ?? null,
			'email_domain'   => $row['email_domain'] ?? null,
			'verdict'        => $row['verdict'] ?? null,
			'score'          => isset( $row['score'] ) ? (int) $row['score'] : null,
			'label'          => $row['label'] ?? null,
			'reasons'        => isset( $row['reasons'] ) ? wp_json_encode( array_values( (array) $row['reasons'] ) ) : null,
			'domain_created' => $row['domain_created'] ?? null,
			'claimed_adult'  => isset( $row['claimed_adult'] ) ? (int) (bool) $row['claimed_adult'] : null,
			'smartid_result' => $row['smartid_result'] ?? null,
			'user_id'        => isset( $row['user_id'] ) ? (int) $row['user_id'] : null,
			'ip_hash'        => self::hash( self::ip() ),
			'ua_hash'        => $ua ? self::hash( $ua ) : null,
		);
		$wpdb->insert( self::table(), $data ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/** Log a checked email (from AVID_Email_Check::check()). */
	public static function add_email_check( array $check, ?bool $claimed_adult, string $step = 'email' ): void {
		self::add(
			array(
				'step'           => $step,
				'email'          => $check['email'],
				'email_domain'   => $check['domain'],
				'verdict'        => $check['verdict'],
				'score'          => $check['score'],
				'label'          => $check['label'],
				'reasons'        => $check['reasons'],
				'domain_created' => $check['domain_created'],
				'claimed_adult'  => $claimed_adult,
			)
		);
	}

	/**
	 * One row per journey for the report, newest first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function journeys( int $limit = 200, int $days = 30 ): array {
		global $wpdb;
		$table = self::table();
		$since = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE created_at >= %s ORDER BY journey, id", $since ), ARRAY_A );

		$journeys = array();
		foreach ( (array) $rows as $r ) {
			$journeys[ $r['journey'] ][] = $r;
		}
		$out = array();
		foreach ( $journeys as $id => $steps ) {
			$out[] = self::summarise( $id, $steps );
		}
		usort( $out, static fn( $a, $b ) => strcmp( $b['last_at'], $a['last_at'] ) );
		return array_slice( $out, 0, $limit );
	}

	/**
	 * Turn the steps of one journey into report columns and flags.
	 *
	 * @param array<int,array<string,mixed>> $steps
	 */
	public static function summarise( string $id, array $steps ): array {
		$emails        = array();
		$temp_tries    = 0;
		$blocked_tries = 0;
		$claimed_adult = null;
		$smartid       = null;
		$user_id       = null;
		$first_bad     = null;
		$accepted      = null;

		foreach ( $steps as $s ) {
			if ( null !== $s['claimed_adult'] ) {
				$claimed_adult = (bool) $s['claimed_adult'];
			}
			if ( ! empty( $s['smartid_result'] ) ) {
				$smartid = $s['smartid_result'];
			}
			if ( ! empty( $s['user_id'] ) ) {
				$user_id = (int) $s['user_id'];
			}
			if ( 'email' === $s['step'] && $s['email'] ) {
				$emails[ $s['email'] ] = $s;
				if ( 'disposable' === $s['verdict'] ) {
					++$temp_tries;
				}
				if ( 'ok' !== $s['verdict'] ) {
					++$blocked_tries;
					$first_bad = $first_bad ?? $s;
				} else {
					$accepted = $s;
				}
			}
		}

		$flags = array();
		if ( $temp_tries && $accepted ) {
			$flags[] = 'Temp email first, then another email';
		} elseif ( $temp_tries ) {
			$flags[] = 'Only temp emails, gave up';
		}
		if ( count( $emails ) >= 3 ) {
			$flags[] = count( $emails ) . ' different emails tried';
		}
		if ( true === $claimed_adult && 'under_age' === $smartid ) {
			$flags[] = 'Said 16+, Smart-ID shows under age';
		}
		if ( true === $claimed_adult && $accepted && null === $smartid ) {
			$flags[] = 'Said 16+, never finished Smart-ID';
		}
		if ( 'cancelled' === $smartid ) {
			$flags[] = 'Cancelled Smart-ID';
		}

		return array(
			'journey'        => $id,
			'first_at'       => $steps[0]['created_at'],
			'last_at'        => end( $steps )['created_at'],
			'attempts'       => count( $steps ),
			'emails'         => array_keys( $emails ),
			'temp_tries'     => $temp_tries,
			'blocked_tries'  => $blocked_tries,
			'first_email'    => $first_bad['email'] ?? ( $accepted['email'] ?? null ),
			'accepted_email' => $accepted['email'] ?? null,
			'accepted_label' => $accepted['label'] ?? null,
			'accepted_score' => isset( $accepted['score'] ) ? (int) $accepted['score'] : null,
			'domain_created' => $accepted['domain_created'] ?? null,
			'claimed_adult'  => $claimed_adult,
			'smartid_result' => $smartid,
			'user_id'        => $user_id,
			'flags'          => $flags,
		);
	}

	/** Totals for the report header. */
	public static function totals( int $days = 30 ): array {
		$j = self::journeys( PHP_INT_MAX, $days );
		return array(
			'journeys'       => count( $j ),
			'temp_tries'     => array_sum( array_column( $j, 'temp_tries' ) ),
			'temp_then_real' => count( array_filter( $j, static fn( $r ) => $r['temp_tries'] && $r['accepted_email'] ) ),
			'lied_about_age' => count( array_filter( $j, static fn( $r ) => true === $r['claimed_adult'] && 'under_age' === $r['smartid_result'] ) ),
			'verified'       => count( array_filter( $j, static fn( $r ) => 'adult' === $r['smartid_result'] ) ),
		);
	}

	public static function purge_old(): void {
		global $wpdb;
		$days  = (int) AVID_Settings::get( 'retention_days' );
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM $table WHERE created_at < %s", gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) );
	}

	private static function ip(): string {
		return isset( $_SERVER['REMOTE_ADDR'] ) ? (string) wp_unslash( $_SERVER['REMOTE_ADDR'] ) : '';
	}

	private static function hash( string $value ): ?string {
		return '' === $value ? null : hash_hmac( 'sha256', $value, wp_salt( 'auth' ) );
	}
}
