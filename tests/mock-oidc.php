<?php
/**
 * Fake Smart-ID broker for end-to-end tests (never use in production).
 *   MOCK_DIR=/tmp/x php -S 127.0.0.1:8898 tests/mock-oidc.php
 * Write the next identity to $MOCK_DIR/next.json, e.g.
 *   {"sub":"PNOLV-010190-12345","birthdate":"1990-01-01","given_name":"Anna"}
 * or {"error":"access_denied"} to simulate a cancelled Smart-ID.
 */

$dir    = getenv( 'MOCK_DIR' ) ?: sys_get_temp_dir();
$issuer = 'http://' . $_SERVER['HTTP_HOST'];
$path   = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
$b64    = static fn( string $s ) => rtrim( strtr( base64_encode( $s ), '+/', '-_' ), '=' );

$key_file = "$dir/mock-key.pem";
if ( ! is_file( $key_file ) ) {
	openssl_pkey_export( openssl_pkey_new( array( 'private_key_bits' => 2048 ) ), $pem );
	file_put_contents( $key_file, $pem );
}
$key = openssl_pkey_get_private( file_get_contents( $key_file ) );
$det = openssl_pkey_get_details( $key );

header( 'Content-Type: application/json' );
switch ( $path ) {
	case '/.well-known/openid-configuration':
		echo json_encode(
			array(
				'issuer'                 => $issuer,
				'authorization_endpoint' => "$issuer/authorize",
				'token_endpoint'         => "$issuer/token",
				'userinfo_endpoint'      => "$issuer/userinfo",
				'jwks_uri'               => "$issuer/jwks",
			)
		);
		break;

	case '/jwks':
		echo json_encode( array( 'keys' => array( array( 'kty' => 'RSA', 'kid' => 'k1', 'alg' => 'RS256', 'use' => 'sig', 'n' => $b64( $det['rsa']['n'] ), 'e' => $b64( $det['rsa']['e'] ) ) ) ) );
		break;

	case '/authorize':
		$next = json_decode( (string) @file_get_contents( "$dir/next.json" ), true ) ?: array();
		$back = $_GET['redirect_uri'] . ( str_contains( $_GET['redirect_uri'], '?' ) ? '&' : '?' );
		if ( ! empty( $next['error'] ) ) {
			header( 'Location: ' . $back . http_build_query( array( 'error' => $next['error'], 'state' => $_GET['state'] ) ) );
			break;
		}
		$code = bin2hex( random_bytes( 8 ) );
		file_put_contents( "$dir/code-$code.json", json_encode( array( 'identity' => $next, 'nonce' => $_GET['nonce'], 'client_id' => $_GET['client_id'], 'challenge' => $_GET['code_challenge'] ) ) );
		header( 'Location: ' . $back . http_build_query( array( 'code' => $code, 'state' => $_GET['state'] ) ) );
		break;

	case '/token':
		$saved = json_decode( (string) @file_get_contents( "$dir/code-" . basename( $_POST['code'] ?? '' ) . '.json' ), true );
		$pkce  = $b64( hash( 'sha256', $_POST['code_verifier'] ?? '', true ) );
		if ( ! $saved || $pkce !== $saved['challenge'] ) {
			http_response_code( 400 );
			echo json_encode( array( 'error' => 'invalid_grant' ) );
			break;
		}
		$id     = $saved['identity'];
		$header = $b64( json_encode( array( 'alg' => 'RS256', 'kid' => 'k1', 'typ' => 'JWT' ) ) );
		$claims = $b64( json_encode( array( 'iss' => $issuer, 'aud' => $saved['client_id'], 'sub' => $id['sub'], 'exp' => time() + 300, 'iat' => time(), 'nonce' => $saved['nonce'] ) ) );
		openssl_sign( "$header.$claims", $sig, $key, OPENSSL_ALGO_SHA256 );
		$token = bin2hex( random_bytes( 8 ) );
		file_put_contents( "$dir/token-$token.json", json_encode( $id ) );
		echo json_encode( array( 'access_token' => $token, 'token_type' => 'Bearer', 'id_token' => "$header.$claims." . $b64( $sig ) ) );
		break;

	case '/userinfo':
		$token = basename( substr( $_SERVER['HTTP_AUTHORIZATION'] ?? '', 7 ) );
		echo (string) @file_get_contents( "$dir/token-$token.json" );
		break;

	default:
		http_response_code( 404 );
}
