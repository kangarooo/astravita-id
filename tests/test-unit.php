<?php
/**
 * Unit checks. Run inside WordPress:
 *   wp eval-file wp-content/plugins/astravita-id/tests/test-unit.php
 */

$fails = 0;
$ok    = static function ( $cond, string $name ) use ( &$fails ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $name . "\n";
	if ( ! $cond ) {
		++$fails;
	}
};

// Birth dates.
$ok( '2008-04-30' === AVID_Age::parse_birthdate( '2008-04-30' ), 'birthdate ISO' );
$ok( '2008-04-30' === AVID_Age::parse_birthdate( '30.04.2008' ), 'birthdate d.m.Y' );
$ok( null === AVID_Age::parse_birthdate( '2008-02-30' ), 'invalid birthdate rejected' );

// Personal codes.
$ok( '1999-12-31' === AVID_Age::birthdate_from_personal_code( 'PNOLV-311299-11234' ), 'LV old code with PNO prefix' );
$ok( '2010-05-01' === AVID_Age::birthdate_from_personal_code( '010510-21234' ), 'LV old code, 2000s' );
$ok( null === AVID_Age::birthdate_from_personal_code( 'PNOLV-329999-12345' ), 'LV new 32 code has no date' );
$ok( '1985-03-14' === AVID_Age::birthdate_from_personal_code( 'PNOEE-38503140123' ), 'EE code 1900s' );
$ok( '2009-06-15' === AVID_Age::birthdate_from_personal_code( 'PNOLT-50906150123' ), 'LT code 2000s' );

// Age.
$today = new DateTimeImmutable( '2026-12-19' );
$ok( 16 === AVID_Age::years_between( '2010-12-19', $today ), 'exactly 16 today' );
$ok( 15 === AVID_Age::years_between( '2010-12-20', $today ), '16 tomorrow = 15' );

// Email checks without network.
$c = AVID_Email_Check::check( 'someone@mailinator.com', false );
$ok( 'disposable' === $c['verdict'], 'mailinator is disposable' );
$c = AVID_Email_Check::check( 'x@sub.yopmail.com', false );
$ok( 'disposable' === $c['verdict'], 'subdomain of disposable domain' );
$c = AVID_Email_Check::check( 'janis.berzins@gmail.com', false );
$ok( 'ok' === $c['verdict'] && 'Looks real' === $c['label'], 'normal gmail looks real (' . $c['score'] . ')' );
$c = AVID_Email_Check::check( 'xkqzrtplmw83920@gmail.com', false );
$ok( 'Looks real' !== $c['label'], 'random gmail not "looks real" (' . $c['score'] . ': ' . implode( ', ', $c['reasons'] ) . ')' );
$c = AVID_Email_Check::check( 'test123@my-tempbox.lv', false );
$ok( 'suspicious' === $c['verdict'], 'fake words in name and domain = suspicious (' . $c['score'] . ')' );
$c = AVID_Email_Check::check( 'not-an-email', false );
$ok( 'invalid' === $c['verdict'], 'invalid syntax' );
$ok( 'example.co.uk' === AVID_Email_Check::registrable_domain( 'mail.example.co.uk' ), 'registrable domain co.uk' );
$ok( 'example.lv' === AVID_Email_Check::registrable_domain( 'a.b.example.lv' ), 'registrable domain lv' );

// Journey summary flags.
$row = static fn( array $r ) => $r + array(
	'created_at'     => '2026-12-19 10:00:00',
	'step'           => 'email',
	'email'          => null,
	'verdict'        => null,
	'score'          => null,
	'label'          => null,
	'domain_created' => null,
	'claimed_adult'  => null,
	'smartid_result' => null,
	'user_id'        => null,
);
$s = AVID_Attempt_Log::summarise(
	'j1',
	array(
		$row( array( 'email' => 'a@mailinator.com', 'verdict' => 'disposable', 'claimed_adult' => 1 ) ),
		$row( array( 'email' => 'a@yopmail.com', 'verdict' => 'disposable', 'claimed_adult' => 1 ) ),
		$row( array( 'email' => 'anna@gmail.com', 'verdict' => 'ok', 'score' => 0, 'label' => 'Looks real', 'claimed_adult' => 1 ) ),
		$row( array( 'step' => 'smartid', 'smartid_result' => 'under_age', 'claimed_adult' => 1 ) ),
	)
);
$ok( 2 === $s['temp_tries'], 'two temp tries counted' );
$ok( 'a@mailinator.com' === $s['first_email'] && 'anna@gmail.com' === $s['accepted_email'], 'first and accepted email' );
$ok( in_array( 'Temp email first, then another email', $s['flags'], true ), 'flag temp then real' );
$ok( in_array( 'Said 16+, Smart-ID shows under age', $s['flags'], true ), 'flag lied about age' );
$ok( in_array( '3 different emails tried', $s['flags'], true ), 'flag many emails' );

$s = AVID_Attempt_Log::summarise( 'j2', array( $row( array( 'email' => 'b@gmail.com', 'verdict' => 'ok', 'claimed_adult' => 1 ) ) ) );
$ok( in_array( 'Said 16+, never finished Smart-ID', $s['flags'], true ), 'flag abandoned Smart-ID' );

// JWK → PEM round trip.
$key   = openssl_pkey_new( array( 'private_key_bits' => 2048 ) );
$det   = openssl_pkey_get_details( $key );
$pem   = AVID_OIDC::rsa_pem( $det['rsa']['n'], $det['rsa']['e'] );
openssl_sign( 'hello', $sig, $key, OPENSSL_ALGO_SHA256 );
$ok( 1 === openssl_verify( 'hello', $sig, $pem, OPENSSL_ALGO_SHA256 ), 'JWK to PEM key verifies signatures' );

// Usernames on a network: hyphens allowed, a dot becomes a hyphen.
if ( is_multisite() ) {
	$name_error = static fn( string $n ) => wpmu_validate_user_signup( $n, 'avid-unit@gmail.com' )['errors']->get_error_message( 'user_name' );
	$ok( '' === $name_error( 'unit-ozola' ), 'hyphen in username accepted' );
	foreach ( array( '-unit', 'unit-', 'un--it', 'un_it', '12-34' ) as $n ) {
		$ok( '' !== $name_error( $n ), "username $n refused" );
	}
	$ok( str_contains( $name_error( 'unit.ozola' ), 'unit-ozola.' . AVID_Multisite::sites_domain() ), 'dot refused, message shows the site address with a hyphen' );
	$ok( ! wpmu_validate_blog_signup( 'unit-ozola', 'X' )['errors']->get_error_message( 'blogname' ), 'hyphen in site address accepted' );
	$ok( '' !== wpmu_validate_blog_signup( 'unit--ozola', 'X' )['errors']->get_error_message( 'blogname' ), 'double hyphen in site address refused' );
	$ok( 'janis-berzins' === AVID_BuddyPress::tidy_username( 'Jānis.Bērziņš' ), 'dot becomes hyphen' );
	$ok( 'janisb' === AVID_BuddyPress::tidy_username( 'Jānis B.' ), 'last dot dropped' );
}

echo $fails ? "\n$fails FAILED\n" : "\nALL PASSED\n";
