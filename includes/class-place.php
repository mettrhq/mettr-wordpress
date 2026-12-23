<?php
/**
 * Where Cloudflare says the visitor is.
 *
 * @package Mettr
 */

namespace Mettr\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * The visitor's place on a request Cloudflare relayed, in the shape mettr
 * takes. It refuses a batch with a field it cannot read, so anything odd is
 * left out.
 */
final class Place {

	/**
	 * The place's fields and Cloudflare's header for each, as $_SERVER names it.
	 */
	const HEADERS = array(
		'country'     => 'HTTP_CF_IPCOUNTRY',
		'region'      => 'HTTP_CF_REGION',
		'region_code' => 'HTTP_CF_REGION_CODE',
		'city'        => 'HTTP_CF_IPCITY',
		'lat'         => 'HTTP_CF_IPLATITUDE',
		'lon'         => 'HTTP_CF_IPLONGITUDE',
		'timezone'    => 'HTTP_CF_TIMEZONE',
	);

	/**
	 * Contract::PLACE_HEADER, as $_SERVER names it.
	 */
	const WORKER = 'HTTP_METTR_PLACE';

	/**
	 * The place, or null when Cloudflare says nothing and mettr goes by the
	 * address. With a Cloudflare Worker in front of the site (METTR_WORKER)
	 * that hands it on, the Worker's; otherwise Cloudflare's own headers:
	 * the country, and the rest when the zone adds visitor location headers.
	 *
	 * @param array<string, string|null> $headers The headers above, by their $_SERVER name.
	 * @param bool                       $worker  Whether a Worker hands the place on.
	 * @return array<string, string|float>|null
	 */
	public static function of( array $headers, $worker ) {
		if ( $worker ) {
			$said  = json_decode( rawurldecode( (string) $headers[ self::WORKER ] ), true );
			$place = is_array( $said ) ? self::known( $said ) : null;

			if ( null !== $place ) {
				return $place;
			}
		}

		$said = array();

		foreach ( self::HEADERS as $field => $name ) {
			$said[ $field ] = $headers[ $name ];
		}

		return self::known( $said );
	}

	/**
	 * What is known of the place. "XX" is a country Cloudflare does not
	 * know, "T1" is Tor.
	 *
	 * @param array<array-key, mixed> $said What was said.
	 * @return array<string, string|float>|null
	 */
	private static function known( array $said ) {
		$said    = array_merge( array_fill_keys( array_keys( self::HEADERS ), null ), $said );
		$country = $said['country'];

		if ( ! is_string( $country ) || 1 !== preg_match( '/^[A-Z]{2}$/D', $country ) || 'XX' === $country ) {
			return null;
		}

		$timezone = self::text( $said['timezone'], 64 );

		return array_filter(
			array(
				'country'     => $country,
				'region'      => self::text( $said['region'], 100 ),
				'region_code' => self::text( $said['region_code'], 10 ),
				'city'        => self::text( $said['city'], 100 ),
				'lat'         => self::degrees( $said['lat'], 90 ),
				'lon'         => self::degrees( $said['lon'], 180 ),
				'timezone'    => 1 === preg_match( '#^[A-Za-z0-9_+\-/]+$#D', (string) $timezone ) ? $timezone : null,
			),
			static function ( $value ) {
				return null !== $value;
			}
		);
	}

	/**
	 * A text of at most so many characters, or null for none or for bytes
	 * that are not UTF-8.
	 *
	 * @param mixed $value  What was said.
	 * @param int   $length The most characters.
	 * @return string|null
	 */
	private static function text( $value, $length ) {
		return is_string( $value ) && 1 === preg_match( '/^.{1,' . $length . '}/us', $value, $start ) ? $start[0] : null;
	}

	/**
	 * A latitude or longitude, or null.
	 *
	 * @param mixed $value What was said.
	 * @param int   $most  The most degrees.
	 * @return float|null
	 */
	private static function degrees( $value, $most ) {
		return is_numeric( $value ) && abs( (float) $value ) <= $most ? (float) $value : null;
	}
}
