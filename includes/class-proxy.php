<?php
/**
 * The first-party path for the browser script and its events.
 *
 * @package Mettr
 */

namespace Mettr\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * GET /_live/script.js and POST /_live/events, from the site's own domain:
 * ad blockers mostly leave first-party requests alone, and the events carry
 * the visitor's address and signed-in user as the site saw them. Answered
 * early, before WordPress looks for a page, so no permalink setting is
 * needed.
 */
final class Proxy {

	const SCRIPT_CACHE = 'mettr_script';

	/**
	 * The client the events go through.
	 *
	 * @var Client
	 */
	private $client;

	/**
	 * A proxy on a client.
	 *
	 * @param Client $client The client.
	 */
	public function __construct( Client $client ) {
		$this->client = $client;
	}

	/**
	 * The answer for a request under the proxy path, or null for any other.
	 *
	 * @param string  $method  The request's method.
	 * @param string  $path    The request's path.
	 * @param string  $raw     The request's body.
	 * @param Visitor $visitor Who asked.
	 * @return array{0: int, 1: array<string, string>, 2: string}|null Status, headers, body.
	 */
	public function answer( $method, $path, $raw, Visitor $visitor ) {
		$proxy = $this->client->settings()->proxy_path();

		if ( null === $proxy ) {
			return null;
		}

		if ( 'GET' === $method && '/' . $proxy . '/script.js' === $path ) {
			return $this->script();
		}

		if ( 'POST' === $method && '/' . $proxy . '/events' === $path ) {
			list( $status, $body ) = $this->events( $raw, $visitor );

			return array( $status, array( 'Content-Type' => 'application/json' ), (string) wp_json_encode( $body ) );
		}

		return null;
	}

	/**
	 * The browser script of mettr, fetched once an hour and kept in a transient.
	 * While mettr cannot be reached the page gets an empty script, tried
	 * again in a minute.
	 *
	 * @return array{0: int, 1: array<string, string>, 2: string}
	 */
	public function script() {
		$script = get_transient( self::SCRIPT_CACHE );

		if ( ! is_string( $script ) ) {
			$response = wp_remote_get(
				$this->client->settings()->endpoint() . Contract::PATHS['script'],
				array(
					'timeout'     => Contract::TIMEOUT_SECONDS,
					'redirection' => 0,
				)
			);
			$status   = (int) wp_remote_retrieve_response_code( $response );

			if ( $status < 200 || $status > 299 ) {
				return self::javascript( '/* mettr is unavailable */', Contract::SCRIPT_RETRY_SECONDS );
			}

			$script = (string) wp_remote_retrieve_body( $response );
			set_transient( self::SCRIPT_CACHE, $script, Contract::SCRIPT_CACHE_SECONDS );
		}

		return self::javascript( $script, Contract::SCRIPT_CACHE_SECONDS );
	}

	/**
	 * The browser script's events, passed on with the secret key. Only what
	 * a browser may say passes: the types and fields of the public key,
	 * never a time, a user, an address or revenue.
	 *
	 * @param string  $raw     The body.
	 * @param Visitor $visitor Who sent it.
	 * @return array{0: int, 1: array<string, mixed>}
	 */
	public function events( $raw, Visitor $visitor ) {
		if ( strlen( $raw ) > Contract::PROXY_MAX_BYTES ) {
			return array( 413, array( 'message' => 'The body is too large.' ) );
		}

		$body = json_decode( $raw, true );
		$key  = $this->client->settings()->public_key();

		if ( '' === $key || ! is_array( $body ) || ! isset( $body['key'] ) || $body['key'] !== $key ) {
			return array( 403, array( 'message' => "Not this site's key." ) );
		}

		$items    = isset( $body['events'] ) && is_array( $body['events'] ) ? $body['events'] : array( $body );
		$accepted = 0;

		foreach ( array_slice( array_values( $items ), 0, Contract::PROXY_MAX_EVENTS ) as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['type'] ) || ! in_array( $item['type'], Contract::PROXY_TYPES, true ) ) {
				continue;
			}

			$event        = array_intersect_key( $item, array_flip( Contract::PROXY_FIELDS ) );
			$event['url'] = isset( $item['url'] ) && is_string( $item['url'] ) ? $item['url'] : null;
			$this->client->record( $event, $visitor );
			++$accepted;
		}

		return array( 202, array( 'accepted' => $accepted ) );
	}

	/**
	 * A script response.
	 *
	 * @param string $body    The script.
	 * @param int    $max_age Seconds browsers keep it.
	 * @return array{0: int, 1: array<string, string>, 2: string}
	 */
	private static function javascript( $body, $max_age ) {
		return array(
			200,
			array(
				'Content-Type'  => 'application/javascript; charset=utf-8',
				'Cache-Control' => 'public, max-age=' . $max_age,
			),
			$body,
		);
	}
}
