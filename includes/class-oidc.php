<?php
defined( 'ABSPATH' ) || exit;

/**
 * Minimal OpenID Connect client (authorization code flow + PKCE) for a
 * Smart-ID broker: eID Easy, Dokobit, Signicat, Authentigate…
 * The ID token is verified with the broker's JWKS (RS256); userinfo is merged in.
 */
final class AVID_OIDC {

	public static function is_configured(): bool {
		return AVID_Settings::get( 'oidc_issuer' ) && AVID_Settings::get( 'oidc_client_id' );
	}

	/** @return array<string,mixed>|WP_Error */
	public static function discovery() {
		$cached = get_site_transient( 'avid_oidc_discovery' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$issuer   = AVID_Settings::get( 'oidc_issuer' );
		$response = wp_remote_get( $issuer . '/.well-known/openid-configuration', array( 'timeout' => 10 ) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( empty( $data['authorization_endpoint'] ) || empty( $data['token_endpoint'] ) ) {
			return new WP_Error( 'avid_discovery', 'The Smart-ID broker settings could not be loaded.' );
		}
		set_site_transient( 'avid_oidc_discovery', $data, 12 * HOUR_IN_SECONDS );
		return $data;
	}

	/**
	 * Build the broker login URL and remember the flow state server-side.
	 *
	 * @param array<string,mixed> $context Kept until the callback (mode, claimed_adult, email, redirect_to…).
	 * @return string|WP_Error
	 */
	public static function authorize_url( array $context ) {
		$d = self::discovery();
		if ( is_wp_error( $d ) ) {
			return $d;
		}
		$state    = bin2hex( random_bytes( 16 ) );
		$nonce    = bin2hex( random_bytes( 16 ) );
		$verifier = rtrim( strtr( base64_encode( random_bytes( 48 ) ), '+/', '-_' ), '=' );
		set_site_transient( 'avid_state_' . $state, array_merge( $context, compact( 'nonce', 'verifier' ) ), 15 * MINUTE_IN_SECONDS );

		return add_query_arg(
			array_map(
				'rawurlencode',
				array(
					'response_type'         => 'code',
					'client_id'             => AVID_Settings::get( 'oidc_client_id' ),
					'redirect_uri'          => AVID_Auth_Flow::callback_url(),
					'scope'                 => AVID_Settings::get( 'oidc_scopes' ) ?: 'openid',
					'state'                 => $state,
					'nonce'                 => $nonce,
					'code_challenge'        => rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ),
					'code_challenge_method' => 'S256',
				)
			),
			$d['authorization_endpoint']
		);
	}

	/** Look up and consume the saved flow state. */
	public static function take_state( string $state ): ?array {
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $state ) ) {
			return null;
		}
		$ctx = get_site_transient( 'avid_state_' . $state );
		delete_site_transient( 'avid_state_' . $state );
		return is_array( $ctx ) ? $ctx : null;
	}

	/**
	 * Exchange the code and return the verified claims.
	 *
	 * @return array<string,mixed>|WP_Error
	 */
	public static function claims( string $code, array $ctx ) {
		$d = self::discovery();
		if ( is_wp_error( $d ) ) {
			return $d;
		}
		$response = wp_remote_post(
			$d['token_endpoint'],
			array(
				'timeout' => 15,
				'headers' => array( 'Accept' => 'application/json' ),
				'body'    => array(
					'grant_type'    => 'authorization_code',
					'code'          => $code,
					'redirect_uri'  => AVID_Auth_Flow::callback_url(),
					'client_id'     => AVID_Settings::get( 'oidc_client_id' ),
					'client_secret' => AVID_Settings::get( 'oidc_client_secret' ),
					'code_verifier' => $ctx['verifier'],
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$tokens = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( empty( $tokens['id_token'] ) ) {
			return new WP_Error( 'avid_token', 'Smart-ID login failed: no ID token returned.' );
		}

		$claims = self::verify_id_token( $tokens['id_token'], $d, $ctx['nonce'] );
		if ( is_wp_error( $claims ) ) {
			return $claims;
		}

		// Many brokers return the birth date only from userinfo.
		if ( ! empty( $d['userinfo_endpoint'] ) && ! empty( $tokens['access_token'] ) ) {
			$info = wp_remote_get(
				$d['userinfo_endpoint'],
				array(
					'timeout' => 10,
					'headers' => array( 'Authorization' => 'Bearer ' . $tokens['access_token'] ),
				)
			);
			if ( ! is_wp_error( $info ) && 200 === wp_remote_retrieve_response_code( $info ) ) {
				$extra = json_decode( wp_remote_retrieve_body( $info ), true );
				if ( is_array( $extra ) && ( $extra['sub'] ?? null ) === $claims['sub'] ) {
					$claims = array_merge( $extra, $claims );
				}
			}
		}
		return $claims;
	}

	/** @return array<string,mixed>|WP_Error */
	private static function verify_id_token( string $jwt, array $d, string $nonce ) {
		$parts = explode( '.', $jwt );
		if ( 3 !== count( $parts ) ) {
			return new WP_Error( 'avid_jwt', 'Invalid ID token.' );
		}
		$header  = json_decode( self::b64( $parts[0] ), true );
		$payload = json_decode( self::b64( $parts[1] ), true );
		if ( ! is_array( $header ) || ! is_array( $payload ) || 'RS256' !== ( $header['alg'] ?? '' ) ) {
			return new WP_Error( 'avid_jwt', 'Unsupported ID token.' );
		}

		$pem = self::public_key( $d, $header['kid'] ?? null );
		if ( ! $pem || 1 !== openssl_verify( $parts[0] . '.' . $parts[1], self::b64( $parts[2] ), $pem, OPENSSL_ALGO_SHA256 ) ) {
			return new WP_Error( 'avid_jwt', 'ID token signature is not valid.' );
		}

		$aud = (array) ( $payload['aud'] ?? array() );
		$now = time();
		if ( ( $payload['iss'] ?? '' ) !== ( $d['issuer'] ?? AVID_Settings::get( 'oidc_issuer' ) )
			|| ! in_array( AVID_Settings::get( 'oidc_client_id' ), $aud, true )
			|| ( (int) ( $payload['exp'] ?? 0 ) ) < $now - 60
			|| ( $payload['nonce'] ?? '' ) !== $nonce
			|| empty( $payload['sub'] ) ) {
			return new WP_Error( 'avid_jwt', 'ID token checks failed.' );
		}
		return $payload;
	}

	private static function public_key( array $d, ?string $kid ): ?string {
		if ( empty( $d['jwks_uri'] ) ) {
			return null;
		}
		$keys = get_site_transient( 'avid_oidc_jwks' );
		if ( ! is_array( $keys ) || ( $kid && ! in_array( $kid, array_column( $keys, 'kid' ), true ) ) ) {
			$response = wp_remote_get( $d['jwks_uri'], array( 'timeout' => 10 ) );
			$keys     = is_wp_error( $response ) ? array() : (array) ( json_decode( wp_remote_retrieve_body( $response ), true )['keys'] ?? array() );
			set_site_transient( 'avid_oidc_jwks', $keys, 12 * HOUR_IN_SECONDS );
		}
		foreach ( $keys as $key ) {
			if ( 'RSA' === ( $key['kty'] ?? '' ) && ( ! $kid || ( $key['kid'] ?? null ) === $kid ) && ! empty( $key['n'] ) && ! empty( $key['e'] ) ) {
				return self::rsa_pem( self::b64( $key['n'] ), self::b64( $key['e'] ) );
			}
		}
		return null;
	}

	/** RSA modulus + exponent → PEM public key. */
	public static function rsa_pem( string $n, string $e ): string {
		$int = static function ( string $x ): string {
			if ( ord( $x[0] ) > 0x7f ) {
				$x = "\0" . $x;
			}
			return "\x02" . self::der_len( strlen( $x ) ) . $x;
		};
		$rsa  = $int( $n ) . $int( $e );
		$rsa  = "\x30" . self::der_len( strlen( $rsa ) ) . $rsa;
		$bits = "\x03" . self::der_len( strlen( $rsa ) + 1 ) . "\0" . $rsa;
		$alg  = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
		$spki = "\x30" . self::der_len( strlen( $alg . $bits ) ) . $alg . $bits;
		return "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( $spki ), 64, "\n" ) . "-----END PUBLIC KEY-----\n";
	}

	private static function der_len( int $len ): string {
		if ( $len < 0x80 ) {
			return chr( $len );
		}
		$bytes = ltrim( pack( 'N', $len ), "\0" );
		return chr( 0x80 | strlen( $bytes ) ) . $bytes;
	}

	private static function b64( string $s ): string {
		return (string) base64_decode( strtr( $s, '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( $s ) % 4 ) % 4 ) );
	}
}
