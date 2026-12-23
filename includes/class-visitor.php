<?php
/**
 * The visitor as the current request shows them.
 *
 * @package Mettr
 */

namespace Mettr\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * What the current request knows of the visitor. mettr uses the address for
 * the place and the visitor hash, and keeps nothing of it.
 */
final class Visitor {

	/**
	 * The page's full URL.
	 *
	 * @var string|null
	 */
	public $url;

	/**
	 * The visitor's address.
	 *
	 * @var string|null
	 */
	public $ip;

	/**
	 * The browser's user agent.
	 *
	 * @var string|null
	 */
	public $user_agent;

	/**
	 * The signed-in user's id.
	 *
	 * @var string|null
	 */
	public $user_id;

	/**
	 * Staff (the site's own people) send nothing.
	 *
	 * @var bool
	 */
	public $staff = false;

	/**
	 * The page they came from (the Referer header): sent with errors alone,
	 * so mettr tells a broken link on the site from a scanner's guess,
	 * which comes with none.
	 *
	 * @var string|null
	 */
	public $referrer;

	/**
	 * Where they are, when known better than by the address (Place).
	 *
	 * @var array<string, string|float>|null
	 */
	public $place;

	/**
	 * A visitor with what is known.
	 *
	 * @param string|null $url        The page's URL.
	 * @param string|null $ip         The visitor's address.
	 * @param string|null $user_agent The browser.
	 * @param string|null $user_id    The signed-in user.
	 * @param bool        $staff      Whether the visitor is staff.
	 * @param string|null $referrer   The page they came from.
	 * @param array|null  $place      Where they are.
	 */
	public function __construct( $url = null, $ip = null, $user_agent = null, $user_id = null, $staff = false, $referrer = null, $place = null ) {
		$this->url        = $url;
		$this->ip         = $ip;
		$this->user_agent = $user_agent;
		$this->user_id    = $user_id;
		$this->staff      = $staff;
		$this->referrer   = $referrer;
		$this->place      = $place;
	}

	/**
	 * The visitor of the request being served.
	 *
	 * @param array<string, mixed> $server         $_SERVER, or a test's.
	 * @param bool                 $trust_forwarded Take X-Forwarded-For's first address (a site behind its own proxy).
	 * @param bool                 $staff          Whether the signed-in user is staff.
	 * @param bool                 $worker         Whether a Cloudflare Worker in front hands the place on.
	 * @return self
	 */
	public static function current( array $server, $trust_forwarded, $staff, $worker = false ) {
		$relay = null;

		if ( $trust_forwarded ) {
			$relay = self::forwarded_for( self::header( $server, 'HTTP_X_FORWARDED_FOR' ) );
		}

		if ( null === $relay ) {
			$relay = self::header( $server, 'REMOTE_ADDR' );
		}

		$https  = 'on' === strtolower( (string) self::header( $server, 'HTTPS' ) ) || '1' === self::header( $server, 'HTTPS' );
		$scheme = $https ? 'https' : 'http';
		$host   = self::header( $server, 'HTTP_HOST' );
		$user   = get_current_user_id();
		$place  = null;

		if ( self::placed_by_cloudflare( $relay, self::header( $server, 'HTTP_CF_CONNECTING_IP' ) ) ) {
			$headers = array();

			foreach ( array_merge( array_values( Place::HEADERS ), array( Place::WORKER ) ) as $name ) {
				$headers[ $name ] = self::header( $server, $name );
			}

			$place = Place::of( $headers, $worker );
		}

		return new self(
			$scheme . '://' . ( null === $host ? 'localhost' : $host ) . (string) self::header( $server, 'REQUEST_URI', '/' ),
			self::ip( $relay, self::header( $server, 'HTTP_CF_CONNECTING_IP' ) ),
			self::header( $server, 'HTTP_USER_AGENT' ),
			$user > 0 ? (string) $user : null,
			$staff,
			self::header( $server, 'HTTP_REFERER' ),
			$place
		);
	}

	/**
	 * The visitor's address, not the edge node relaying the request.
	 *
	 * Behind Cloudflare, the address the request came from (the relay) is a
	 * Cloudflare node: every visitor would be placed where the node is, and
	 * would become a new visitor whenever Cloudflare routed them through
	 * another. CF-Connecting-IP names the address Cloudflare took the
	 * request from, and counts only when the request came from Cloudflare:
	 * one sent to the server directly could name any address.
	 *
	 * @param string|null $relay      The address the request came from.
	 * @param string|null $connecting CF-Connecting-IP.
	 * @return string|null
	 */
	public static function ip( $relay, $connecting ) {
		$source = self::unmapped( $relay );

		if ( null === $source ) {
			return null === $relay || '' === $relay ? null : $relay;
		}

		$visitor = self::unmapped( $connecting );

		return null !== $visitor && self::via_cloudflare( $relay ) ? $visitor : $source;
	}

	/**
	 * Whether Cloudflare relayed the request, so its headers can be believed.
	 *
	 * @param string|null $relay The address the request came from.
	 * @return bool
	 */
	private static function via_cloudflare( $relay ) {
		$source = self::unmapped( $relay );

		if ( null !== $source ) {
			foreach ( Contract::CLOUDFLARE as $range ) {
				if ( self::in_range( $source, $range ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Whether Cloudflare's word on the visitor's place counts: it relayed the
	 * request, or the relay is the visitor's address already (Cloudflare's
	 * own plugin, X-Forwarded-For), so that the two agree. Sent past
	 * Cloudflare, such a request could misplace only its own sender.
	 *
	 * @param string|null $relay      The address the request came from.
	 * @param string|null $connecting CF-Connecting-IP.
	 * @return bool
	 */
	private static function placed_by_cloudflare( $relay, $connecting ) {
		$source = self::unmapped( $relay );

		return null !== $source && ( self::via_cloudflare( $relay ) || self::unmapped( $connecting ) === $source );
	}

	/**
	 * The first address of X-Forwarded-For.
	 *
	 * @param string|null $header The header.
	 * @return string|null
	 */
	public static function forwarded_for( $header ) {
		$parts = explode( ',', (string) $header );

		return self::unmapped( trim( $parts[0] ) );
	}

	/**
	 * An address as text, an IPv4 address of a dual-stack socket
	 * (::ffff:203.0.113.7) read as IPv4; null when it is not one.
	 *
	 * @param string|null $address The address.
	 * @return string|null
	 */
	private static function unmapped( $address ) {
		$address = trim( (string) $address );

		if ( 1 === preg_match( '/^::ffff:(\d{1,3}(?:\.\d{1,3}){3})$/i', $address, $mapped ) ) {
			$address = $mapped[1];
		}

		$packed = '' === $address ? false : @inet_pton( $address ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- an invalid address is an answer, not a warning.

		return false === $packed ? null : (string) inet_ntop( $packed );
	}

	/**
	 * Whether an address is in a CIDR range of its family.
	 *
	 * @param string $address A valid address.
	 * @param string $range   A CIDR range.
	 * @return bool
	 */
	private static function in_range( $address, $range ) {
		list( $network, $bits ) = explode( '/', $range );
		$address                = (string) inet_pton( $address );
		$network                = (string) inet_pton( $network );

		if ( strlen( $address ) !== strlen( $network ) ) {
			return false;
		}

		$bits  = (int) $bits;
		$bytes = intdiv( $bits, 8 );

		if ( substr( $address, 0, $bytes ) !== substr( $network, 0, $bytes ) ) {
			return false;
		}

		$rest = $bits % 8;

		if ( 0 === $rest ) {
			return true;
		}

		$mask = ( 0xff << ( 8 - $rest ) ) & 0xff;

		return ( ord( $address[ $bytes ] ) & $mask ) === ( ord( $network[ $bytes ] ) & $mask );
	}

	/**
	 * A $_SERVER value as text, unslashed.
	 *
	 * @param array<string, mixed> $server  The server array.
	 * @param string               $name    The key.
	 * @param string|null          $fallback What a missing key gives.
	 * @return string|null
	 */
	private static function header( array $server, $name, $fallback = null ) {
		if ( ! isset( $server[ $name ] ) || ! is_scalar( $server[ $name ] ) ) {
			return $fallback;
		}

		return wp_unslash( (string) $server[ $name ] );
	}
}
