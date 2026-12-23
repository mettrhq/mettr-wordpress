<?php
/**
 * The client that sends to mettr from WordPress.
 *
 * @package Mettr
 */

namespace Mettr\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * Collects a request's events and sends them in one batch at its end,
 * through WordPress's HTTP API. Sending never breaks the site: a failed
 * batch answers false.
 */
final class Client {

	/**
	 * The longest referrer mettr takes: a longer one is left out.
	 */
	const MAX_REFERRER = 8000;

	/**
	 * The site's settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Events waiting to go.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private $events = array();

	/**
	 * Subscriptions waiting to go.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private $subscriptions = array();

	/**
	 * Where the response time sample comes from (tests).
	 *
	 * @var callable(): float
	 */
	private $random;

	/**
	 * A client on the site's settings.
	 *
	 * @param Settings      $settings The settings.
	 * @param callable|null $random   The sample's source.
	 */
	public function __construct( Settings $settings, $random = null ) {
		$this->settings = $settings;
		$this->random   = null === $random ? static function () {
			return wp_rand() / mt_getrandmax();
		} : $random;
	}

	/**
	 * The settings it sends with.
	 *
	 * @return Settings
	 */
	public function settings() {
		return $this->settings;
	}

	/**
	 * A custom event.
	 *
	 * @param string               $name    The event's name.
	 * @param array<string, mixed> $props   Flat props: up to 30, each a string, number, boolean or null.
	 * @param Visitor|null         $visitor Who it is about.
	 * @return void
	 */
	public function event( $name, array $props = array(), $visitor = null ) {
		$this->record(
			array(
				'type'  => 'event',
				'name'  => $name,
				'props' => $props,
			),
			$visitor
		);
	}

	/**
	 * An error: a 404, a fatal error.
	 *
	 * @param string               $name    The error's name.
	 * @param array<string, mixed> $props   Its props.
	 * @param Visitor|null         $visitor Who met it.
	 * @return void
	 */
	public function error( $name, array $props = array(), $visitor = null ) {
		$this->record(
			array(
				'type'  => 'error',
				'name'  => $name,
				'props' => $props,
			),
			$visitor
		);
	}

	/**
	 * A payment, in the currency's main unit, negative for a refund.
	 *
	 * @param string               $name     The payment's name (order, refund).
	 * @param float                $amount   The amount.
	 * @param string               $currency The currency, ISO 4217.
	 * @param array<string, mixed> $props    Its props.
	 * @param Visitor|null         $visitor  Who paid.
	 * @return void
	 */
	public function revenue( $name, $amount, $currency, array $props = array(), $visitor = null ) {
		$this->record(
			array(
				'type'    => 'revenue',
				'name'    => $name,
				'revenue' => array(
					'amount'   => round( (float) $amount, 2 ),
					'currency' => strtoupper( $currency ),
				),
				'props'   => $props,
			),
			$visitor
		);
	}

	/**
	 * Adds an event with what is known of the visitor. Nothing is added
	 * while mettr is off, for staff, or on an ignored path.
	 *
	 * @param array<string, mixed> $event   The event.
	 * @param Visitor|null         $visitor Who it is about.
	 * @return void
	 */
	public function record( array $event, $visitor = null ) {
		$visitor = null === $visitor ? new Visitor() : $visitor;

		if ( ! $this->settings->enabled() || $visitor->staff || $this->ignores( $visitor->url ) ) {
			return;
		}

		$kept = array_merge(
			$event,
			array(
				// An event that says its own address keeps it, even none.
				'url'        => array_key_exists( 'url', $event ) ? $event['url'] : $visitor->url,
				'ip'         => isset( $event['ip'] ) ? $event['ip'] : $visitor->ip,
				// The visitor's, so never beside an address the event names itself.
				'place'      => isset( $event['ip'] ) ? null : $visitor->place,
				'user_agent' => isset( $event['user_agent'] ) ? $event['user_agent'] : $visitor->user_agent,
				'referrer'   => self::error_referrer( $event, $visitor ),
				// A crawl is nobody's (mettr refuses one with a user).
				'user_id'    => 'crawl' === $event['type'] ? null : ( isset( $event['user_id'] ) ? $event['user_id'] : $visitor->user_id ),
				'props'      => empty( $event['props'] ) ? null : $event['props'],
			)
		);

		$this->events[] = array_filter(
			$kept,
			static function ( $value ) {
				return null !== $value;
			}
		);

		if ( count( $this->events ) >= Contract::BATCH ) {
			$this->flush();
		}
	}

	/**
	 * An error's referrer as mettr takes it: the visitor's, unless the event
	 * names its own; none for an empty one or one too long. mettr strips its
	 * secrets before it keeps it.
	 *
	 * @param array<string, mixed> $event   The event.
	 * @param Visitor              $visitor Who it is about.
	 * @return string|null
	 */
	private static function error_referrer( array $event, Visitor $visitor ) {
		$referrer = isset( $event['referrer'] ) ? $event['referrer'] : ( 'error' === $event['type'] ? $visitor->referrer : null );

		return null === $referrer || '' === $referrer || strlen( $referrer ) > self::MAX_REFERRER ? null : $referrer;
	}

	/**
	 * A subscription, as mettr's API takes it (POST /api/v1/subscriptions).
	 *
	 * @param array<string, mixed> $subscription The subscription.
	 * @return void
	 */
	public function subscription( array $subscription ) {
		if ( $this->settings->enabled() ) {
			$this->subscriptions[] = $subscription;
		}
	}

	/**
	 * Whether anything waits to go.
	 *
	 * @return bool
	 */
	public function pending() {
		return array() !== $this->events || array() !== $this->subscriptions;
	}

	/**
	 * Sends what has been collected.
	 *
	 * @return bool
	 */
	public function flush() {
		$events              = $this->events;
		$subscriptions       = $this->subscriptions;
		$this->events        = array();
		$this->subscriptions = array();

		$sent = array() === $events || $this->post( Contract::PATHS['events'], 'events', $events, Contract::BATCH );

		if ( array() !== $subscriptions && ! $this->post( Contract::PATHS['subscriptions'], 'subscriptions', $subscriptions, Contract::SUBSCRIPTIONS_BATCH ) ) {
			$sent = false;
		}

		return $sent;
	}

	/**
	 * Whether a user agent is a crawler's.
	 *
	 * @param string|null $user_agent The user agent.
	 * @return bool
	 */
	public function is_crawler( $user_agent ) {
		return $this->settings->track( 'crawlers' )
			&& null !== $user_agent
			&& 1 === preg_match( '/' . Contract::CRAWLER_PATTERN . '/i', $user_agent );
	}

	/**
	 * Whether a URL is one mettr sends nothing for (a * matches anything).
	 *
	 * @param string|null $url The URL.
	 * @return bool
	 */
	public function ignores( $url ) {
		if ( null === $url ) {
			return false;
		}

		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$path = '' === $path ? '/' : $path;

		foreach ( $this->settings->ignore() as $pattern ) {
			$glob = '/' . ltrim( $pattern, '/' );

			if ( 1 === preg_match( '#^' . str_replace( '\*', '.*', preg_quote( $glob, '#' ) ) . '$#', $path ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * What the end of a request sends: a crawler's visit as a crawl, a 404
	 * as an error, and a sample of response times.
	 *
	 * @param int         $status  The response's status.
	 * @param float       $ms      How long it took, in milliseconds.
	 * @param string|null $route   What was served (WordPress's query: single, page, archive...).
	 * @param Visitor     $visitor Who asked.
	 * @return void
	 */
	public function finished( $status, $ms, $route, Visitor $visitor ) {
		if ( $this->is_crawler( $visitor->user_agent ) ) {
			// Its status says a 404 too: no error beside it.
			$this->record(
				array(
					'type'  => 'crawl',
					'props' => array( 'status' => $status ),
				),
				$visitor
			);
		} elseif ( 404 === $status && $this->settings->track( 'not_found' ) ) {
			$this->error( '404', array(), $visitor );
		}

		$sample = Contract::RESPONSE_TIME_SAMPLE;

		if ( call_user_func( $this->random ) < $sample ) {
			$this->event(
				'response_time',
				array(
					'ms'     => (int) round( $ms ),
					'route'  => null === $route ? '(none)' : $route,
					'status' => $status,
				),
				$visitor
			);
		}
	}

	/**
	 * POSTs items to mettr in batches, with the secret key.
	 *
	 * @param string                           $path  The API path.
	 * @param string                           $key   The batch's key.
	 * @param array<int, array<string, mixed>> $items The items.
	 * @param int                              $size  The batch size.
	 * @return bool
	 */
	public function post( $path, $key, array $items, $size ) {
		$secret = $this->settings->secret_key();

		if ( '' === $secret || array() === $items ) {
			return false;
		}

		$sent = true;

		// Every batch is sent, even after one fails.
		foreach ( array_chunk( $items, $size ) as $batch ) {
			$response = wp_remote_post(
				$this->settings->endpoint() . $path,
				array(
					'headers'     => array(
						'Authorization' => 'Bearer ' . $secret,
						'Content-Type'  => 'application/json',
						'Accept'        => 'application/json',
						'User-Agent'    => 'mettr-wordpress/' . METTR_VERSION,
					),
					'body'        => (string) wp_json_encode( array( $key => $batch ) ),
					'timeout'     => Contract::TIMEOUT_SECONDS,
					// The key stays with mettr: a redirect is a failure.
					'redirection' => 0,
					'sslverify'   => true,
				)
			);

			$status = (int) wp_remote_retrieve_response_code( $response );

			if ( $status < 200 || $status > 299 ) {
				$sent = false;
			}
		}

		return $sent;
	}
}
