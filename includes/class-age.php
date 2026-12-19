<?php
defined( 'ABSPATH' ) || exit;

/**
 * Age from a birth date claim or, as a fallback, from a Baltic personal code.
 * Nothing here is stored: callers keep only the yes/no result.
 */
final class AVID_Age {

	/** Birth date (Y-m-d) from a claim value such as "2008-04-30" or "30.04.2008". */
	public static function parse_birthdate( $value ): ?string {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return null;
		}
		$value = trim( $value );
		foreach ( array( 'Y-m-d', 'd.m.Y', 'Y-m-d\TH:i:s\Z', 'Ymd' ) as $format ) {
			$date = DateTimeImmutable::createFromFormat( '!' . $format, $value, new DateTimeZone( 'UTC' ) );
			if ( $date && $date->format( $format ) === $value ) {
				return $date->format( 'Y-m-d' );
			}
		}
		return null;
	}

	/**
	 * Birth date from a personal code.
	 * Accepts "PNOLV-311299-12345", "LV311299-12345", "39912310123" etc.
	 * Returns null when the code carries no date (new Latvian codes starting with 32).
	 */
	public static function birthdate_from_personal_code( string $code ): ?string {
		$code    = strtoupper( trim( $code ) );
		$country = null;
		if ( preg_match( '/^(?:PNO|IDC)?([A-Z]{2})-?(.+)$/', $code, $m ) ) {
			$country = $m[1];
			$code    = $m[2];
		}
		$digits = preg_replace( '/\D/', '', $code );
		if ( null === $country && preg_match( '/^\d{6}-\d{5}$/', $code ) ) {
			$country = 'LV'; // Latvian codes are written with a dash after six digits.
		}

		// Estonia / Lithuania: GYYMMDDSSSC.
		if ( 'LV' !== $country && 11 === strlen( $digits ) && preg_match( '/^[1-8]/', $digits ) ) {
			$g       = (int) $digits[0];
			$century = 1800 + intdiv( $g - 1, 2 ) * 100;
			return self::valid_date( $century + (int) substr( $digits, 1, 2 ), (int) substr( $digits, 3, 2 ), (int) substr( $digits, 5, 2 ) );
		}

		// Latvia: DDMMYY-CNNNN, C = century (0 = 1800s, 1 = 1900s, 2 = 2000s).
		if ( 11 === strlen( $digits ) && 'LV' === $country ) {
			if ( str_starts_with( $digits, '32' ) ) {
				return null; // New-format code without a birth date.
			}
			$c = (int) $digits[6];
			if ( $c > 2 ) {
				return null;
			}
			return self::valid_date( 1800 + $c * 100 + (int) substr( $digits, 4, 2 ), (int) substr( $digits, 2, 2 ), (int) substr( $digits, 0, 2 ) );
		}
		return null;
	}

	public static function years_between( string $birthdate, ?DateTimeImmutable $today = null ): int {
		$today = $today ?? new DateTimeImmutable( 'today', new DateTimeZone( 'Europe/Riga' ) );
		return (int) ( new DateTimeImmutable( $birthdate ) )->diff( $today )->y;
	}

	private static function valid_date( int $y, int $m, int $d ): ?string {
		return checkdate( $m, $d, $y ) ? sprintf( '%04d-%02d-%02d', $y, $m, $d ) : null;
	}
}
