<?php
/**
 * Test only: points the Google and X social logins at the fake provider in
 * tests/mock-oidc.php (http://127.0.0.1:8898). Copy into wp-content/mu-plugins.
 */
add_filter(
	'avid_social_providers',
	static function ( array $p ): array {
		$m = 'http://127.0.0.1:8898/social';
		$p['google'] = array_merge( $p['google'], array( 'authorize' => "$m/authorize", 'token' => "$m/token", 'userinfo' => "$m/userinfo" ) );
		$p['x']      = array_merge( $p['x'], array( 'authorize' => "$m/authorize", 'token' => "$m/token", 'userinfo' => "$m/userinfo?nested=1" ) );
		return $p;
	}
);
// The fake provider runs on 127.0.0.1.
add_filter( 'http_request_host_is_external', '__return_true' );
// Emails are written to wp-content/avid-mail.txt instead of being sent.
add_filter(
	'pre_wp_mail',
	static function ( $r, array $atts ) {
		file_put_contents( WP_CONTENT_DIR . '/avid-mail.txt', $atts['to'] . "\n" . $atts['message'] );
		return true;
	},
	10,
	2
);
