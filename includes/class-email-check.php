<?php
defined( 'ABSPATH' ) || exit;

/**
 * Checks an email address at sign-up:
 * - temporary / disposable domain (bundled CC0 list from
 *   github.com/disposable-email-domains/disposable-email-domains, refreshed weekly),
 * - domain can receive mail (MX / A record),
 * - domain registered very recently (RDAP lookup, cached),
 * - local part looks random or fake.
 *
 * Returns a score 0–100 (higher = more likely fake) and readable reasons.
 */
final class AVID_Email_Check {

	const REMOTE_LIST = 'https://raw.githubusercontent.com/disposable-email-domains/disposable-email-domains/main/disposable_email_blocklist.conf';

	/** Well-known real mailbox providers: lower the score a little. */
	const KNOWN_PROVIDERS = array(
		'gmail.com', 'googlemail.com', 'outlook.com', 'hotmail.com', 'live.com', 'msn.com', 'yahoo.com', 'icloud.com',
		'me.com', 'proton.me', 'protonmail.com', 'gmx.com', 'gmx.net', 'inbox.lv', 'mail.ru', 'yandex.ru', 'tvnet.lv',
		'apollo.lv', 'one.lv', 'zoho.com', 'aol.com', 'web.de', 'post.lt', 'gmail.lv',
	);

	const FAKE_WORDS_LOCAL  = array( 'test', 'fake', 'temp', 'spam', 'asdf', 'qwerty', 'noreply', 'no-reply', 'trash', 'example', 'abc123', 'xxx' );
	const FAKE_WORDS_DOMAIN = array( 'temp', 'trash', 'throwaway', 'fake', 'burner', 'spam', 'minute', 'disposable', 'guerrilla', 'dropmail', 'tempmail', 'yopmail' );

	private static ?array $list = null;

	/**
	 * @param bool $network Allow DNS / RDAP lookups (off in unit tests).
	 * @return array{email:string,domain:string,verdict:string,score:int,label:string,reasons:string[],domain_created:?string}
	 */
	public static function check( string $email, bool $network = true ): array {
		$email  = strtolower( trim( $email ) );
		$result = array(
			'email'          => $email,
			'domain'         => '',
			'verdict'        => 'ok',
			'score'          => 0,
			'label'          => '',
			'reasons'        => array(),
			'domain_created' => null,
		);

		if ( ! is_email( $email ) ) {
			$result['verdict'] = 'invalid';
			$result['score']   = 100;
			$result['reasons'] = array( 'Not a valid email address' );
			$result['label']   = self::label( 100 );
			return $result;
		}

		[ $local, $domain ]  = explode( '@', $email, 2 );
		$result['domain']    = $domain;
		$score               = 0;
		$reasons             = array();
		$opt                 = static fn( string $k ) => class_exists( 'AVID_Settings' ) ? AVID_Settings::get( $k ) : null;

		if ( self::is_disposable( $domain ) ) {
			$result['verdict'] = 'disposable';
			$score             = 100;
			$reasons[]         = 'Temporary / disposable email provider';
		}

		foreach ( self::FAKE_WORDS_DOMAIN as $word ) {
			if ( str_contains( $domain, $word ) ) {
				$score    += 40;
				$reasons[] = "Domain contains \"$word\"";
				break;
			}
		}

		if ( $network && $opt( 'check_mx' ) && 'disposable' !== $result['verdict'] ) {
			if ( ! checkdnsrr( $domain, 'MX' ) && ! checkdnsrr( $domain, 'A' ) ) {
				$result['verdict'] = 'invalid';
				$score             = 100;
				$reasons[]         = 'Domain cannot receive email (no MX / A record)';
			}
		}

		if ( $network && $opt( 'check_domain_age' ) && ! in_array( $domain, self::KNOWN_PROVIDERS, true ) ) {
			$created = self::domain_created( self::registrable_domain( $domain ) );
			if ( $created ) {
				$result['domain_created'] = $created;
				$days                     = (int) floor( ( time() - strtotime( $created ) ) / DAY_IN_SECONDS );
				$limit                    = (int) ( $opt( 'new_domain_days' ) ?: 60 );
				if ( $days < $limit ) {
					$score    += 40;
					$reasons[] = "Domain registered only $days days ago";
				}
			}
		}

		[ $local_score, $local_reasons ] = self::score_local_part( $local );
		$score                          += $local_score;
		$reasons                         = array_merge( $reasons, $local_reasons );

		if ( in_array( $domain, self::KNOWN_PROVIDERS, true ) ) {
			$score -= 10;
		}

		$score             = max( 0, min( 100, $score ) );
		$threshold         = (int) ( $opt( 'suspicious_threshold' ) ?: 50 );
		if ( 'ok' === $result['verdict'] && $score >= $threshold ) {
			$result['verdict'] = 'suspicious';
		}
		$result['score']   = $score;
		$result['label']   = self::label( $score );
		$result['reasons'] = $reasons;
		return $result;
	}

	/** "Looks real" / "Unsure" / "Looks fake" for the admin report. */
	public static function label( int $score ): string {
		if ( $score >= 50 ) {
			return 'Looks fake';
		}
		return $score >= 25 ? 'Unsure' : 'Looks real';
	}

	/** @return array{0:int,1:string[]} */
	public static function score_local_part( string $local ): array {
		$score   = 0;
		$reasons = array();
		$base    = strtolower( explode( '+', $local, 2 )[0] );
		$letters = preg_replace( '/[^a-z]/', '', $base );
		$len     = strlen( $base );

		if ( str_contains( $local, '+' ) ) {
			$score    += 5;
			$reasons[] = 'Uses a +tag alias';
		}
		foreach ( self::FAKE_WORDS_LOCAL as $word ) {
			if ( str_contains( $base, $word ) ) {
				$score    += 30;
				$reasons[] = "Name part contains \"$word\"";
				break;
			}
		}
		if ( $len >= 8 ) {
			$digits = strlen( preg_replace( '/\D/', '', $base ) );
			if ( $digits / $len > 0.4 ) {
				$score    += 15;
				$reasons[] = 'Mostly numbers';
			}
		}
		if ( preg_match( '/[bcdfghjklmnpqrstvwxz]{5,}/', $letters ) ) {
			$score    += 20;
			$reasons[] = 'Random-looking letters (no vowels)';
		}
		if ( $len >= 10 && self::entropy( $base ) > 3.3 && ! preg_match( '/[._-]/', $base ) ) {
			$score    += 15;
			$reasons[] = 'Looks randomly generated';
		}
		if ( preg_match( '/\d{4,}$/', $base ) ) {
			$score    += 10;
			$reasons[] = 'Ends in a long number';
		}
		if ( $len <= 2 ) {
			$score    += 10;
			$reasons[] = 'Very short name part';
		}
		return array( $score, $reasons );
	}

	public static function is_disposable( string $domain ): bool {
		$list  = self::list();
		$parts = explode( '.', strtolower( $domain ) );
		// Match the domain and every parent domain (sub.tempmail.com → tempmail.com).
		while ( count( $parts ) >= 2 ) {
			if ( isset( $list[ implode( '.', $parts ) ] ) ) {
				return true;
			}
			array_shift( $parts );
		}
		return false;
	}

	/** "mail.example.co.uk" → "example.co.uk"; "a.b.example.lv" → "example.lv". */
	public static function registrable_domain( string $domain ): string {
		$parts = explode( '.', $domain );
		$n     = count( $parts );
		if ( $n <= 2 ) {
			return $domain;
		}
		$second = $parts[ $n - 2 ];
		$take   = ( 2 === strlen( $parts[ $n - 1 ] ) && in_array( $second, array( 'co', 'com', 'org', 'net', 'ac', 'gov', 'edu' ), true ) ) ? 3 : 2;
		return implode( '.', array_slice( $parts, -$take ) );
	}

	/** Domain registration date (Y-m-d) via RDAP, cached for 30 days. */
	public static function domain_created( string $domain ): ?string {
		$key    = 'avid_rdap_' . md5( $domain );
		$cached = get_transient( $key );
		if ( false !== $cached ) {
			return $cached ?: null;
		}
		$created  = '';
		$response = wp_remote_get( 'https://rdap.org/domain/' . rawurlencode( $domain ), array( 'timeout' => 4, 'redirection' => 3 ) );
		if ( ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) ) {
			$data = json_decode( wp_remote_retrieve_body( $response ), true );
			foreach ( (array) ( $data['events'] ?? array() ) as $event ) {
				if ( 'registration' === ( $event['eventAction'] ?? '' ) && ! empty( $event['eventDate'] ) ) {
					$created = gmdate( 'Y-m-d', strtotime( $event['eventDate'] ) );
					break;
				}
			}
		}
		set_transient( $key, $created, $created ? 30 * DAY_IN_SECONDS : DAY_IN_SECONDS );
		return $created ?: null;
	}

	private static function entropy( string $s ): float {
		$len = strlen( $s );
		if ( 0 === $len ) {
			return 0.0;
		}
		$h = 0.0;
		foreach ( count_chars( $s, 1 ) as $count ) {
			$p  = $count / $len;
			$h -= $p * log( $p, 2 );
		}
		return $h;
	}

	private static function list(): array {
		if ( null !== self::$list ) {
			return self::$list;
		}
		$file   = self::local_list_path();
		$source = ( $file && is_readable( $file ) ) ? $file : AVID_DIR . 'data/disposable-domains.txt';
		$lines  = is_readable( $source ) ? file( $source, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) : array();
		$lines  = array_map( 'strtolower', array_map( 'trim', (array) $lines ) );
		$lines  = function_exists( 'apply_filters' ) ? (array) apply_filters( 'avid_disposable_domains', $lines ) : $lines;
		return self::$list = array_flip( array_filter( $lines, static fn( $l ) => '' !== $l && '#' !== $l[0] ) );
	}

	private static function local_list_path(): ?string {
		if ( ! function_exists( 'wp_upload_dir' ) ) {
			return null;
		}
		$dir = wp_upload_dir( null, false );
		return empty( $dir['basedir'] ) ? null : trailingslashit( $dir['basedir'] ) . 'avid/disposable-domains.txt';
	}

	/** Weekly cron: download the newest list into uploads/avid/. */
	public static function refresh_blocklist(): void {
		$response = wp_remote_get( self::REMOTE_LIST, array( 'timeout' => 15 ) );
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return;
		}
		$body = wp_remote_retrieve_body( $response );
		if ( substr_count( $body, "\n" ) < 5000 ) {
			return; // Looks broken; keep the old list.
		}
		$path = self::local_list_path();
		if ( $path && wp_mkdir_p( dirname( $path ) ) ) {
			file_put_contents( $path, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			self::$list = null;
		}
	}
}
