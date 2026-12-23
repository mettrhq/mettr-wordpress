<?php
/**
 * The plugin's hooks.
 *
 * @package Mettr
 */

namespace Mettr\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * Wires mettr into WordPress: the script tag in <head>, the first-party
 * proxy, and at the end of each request what only the server sees (a
 * crawler's visit with its status, a 404, a fatal error, a sample of
 * response times), sign-ins and sign-ups.
 */
final class Plugin {

	/**
	 * The client.
	 *
	 * @var Client
	 */
	private $client;

	/**
	 * The proxy.
	 *
	 * @var Proxy
	 */
	private $proxy;

	/**
	 * Calls to the site's own MCP server.
	 *
	 * @var Mcp
	 */
	private $mcp;

	/**
	 * $_SERVER, or a test's.
	 *
	 * @var array<string, mixed>
	 */
	private $server;

	/**
	 * What the plugin asks of PHP itself, each a callable a test can replace:
	 * terminate (ends the request once the proxy has answered), input (the
	 * request's body), status (the response's status), last_error (the
	 * request's last error), finish (sends the response before the batch).
	 *
	 * @var array<string, callable>
	 */
	private $runtime;

	/**
	 * The plugin on a client.
	 *
	 * @param Client                  $client  The client.
	 * @param array<string, mixed>    $server  The request's $_SERVER.
	 * @param array<string, callable> $runtime PHP's side, replaced (tests).
	 */
	public function __construct( Client $client, array $server, array $runtime = array() ) {
		$this->client  = $client;
		$this->proxy   = new Proxy( $client );
		$this->mcp     = new Mcp( $client, $server );
		$this->server  = $server;
		$this->runtime = array_merge(
			array(
				// @codeCoverageIgnoreStart
				'terminate'  => static function () {
					exit;
				},
				// @codeCoverageIgnoreEnd
				'input'      => static function () {
					// No further than one byte past the cap.
					return (string) file_get_contents( 'php://input', false, null, 0, Contract::PROXY_MAX_BYTES + 1 );
				},
				'status'     => 'http_response_code',
				'last_error' => 'error_get_last',
				'finish'     => static function () {
					// Neither exists on the command line the tests run on.
					// @codeCoverageIgnoreStart.
					if ( function_exists( 'fastcgi_finish_request' ) ) {
						fastcgi_finish_request();
					} elseif ( function_exists( 'litespeed_finish_request' ) ) {
						litespeed_finish_request();
					}
					// @codeCoverageIgnoreEnd
				},
			),
			$runtime
		);
	}

	/**
	 * Hooks it in.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'init', array( $this, 'serve_proxy' ), 0 );
		add_action( 'wp_head', array( $this, 'script_tag' ), 1 );
		add_action( 'wp_login', array( $this, 'logged_in' ), 10, 2 );
		add_action( 'user_register', array( $this, 'registered' ) );
		add_action( 'shutdown', array( $this, 'shutdown' ), 0 );
		$this->mcp->register();
	}

	/**
	 * The client it sends with.
	 *
	 * @return Client
	 */
	public function client() {
		return $this->client;
	}

	/**
	 * Calls to the site's own MCP server.
	 *
	 * @return Mcp
	 */
	public function mcp() {
		return $this->mcp;
	}

	/**
	 * The visitor of the request being served.
	 *
	 * @return Visitor
	 */
	public function visitor() {
		$settings = $this->client->settings();
		$staff    = $settings->track( 'exclude_staff' ) && current_user_can( 'manage_options' );

		return Visitor::current( $this->server, $settings->track( 'trust_forwarded' ), $staff, $settings->worker() );
	}

	/**
	 * The request's path under the site's home (a site in /blog sees /blog/_live/... as /_live/...).
	 *
	 * @return string
	 */
	private function path() {
		$uri  = isset( $this->server['REQUEST_URI'] ) ? (string) $this->server['REQUEST_URI'] : '/';
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$home = rtrim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );

		return '' !== $home && 0 === strpos( $path, $home . '/' ) ? substr( $path, strlen( $home ) ) : $path;
	}

	/**
	 * Answers the proxy's two paths, before WordPress looks for a page.
	 *
	 * @return void
	 */
	public function serve_proxy() {
		$method = isset( $this->server['REQUEST_METHOD'] ) ? (string) $this->server['REQUEST_METHOD'] : 'GET';
		$raw    = 'POST' === $method ? call_user_func( $this->runtime['input'] ) : '';
		$answer = $this->proxy->answer( $method, $this->path(), $raw, $this->visitor() );

		if ( null === $answer ) {
			return;
		}

		list( $status, $headers, $body ) = $answer;

		status_header( $status );

		foreach ( $headers as $name => $value ) {
			header( $name . ': ' . $value );
		}

		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a script or JSON, not HTML.
		call_user_func( $this->runtime['terminate'] );
	}

	/**
	 * The script tag in <head>: through the proxy path when there is one.
	 *
	 * @return void
	 */
	public function script_tag() {
		$settings = $this->client->settings();
		$key      = $settings->public_key();

		if ( ! $settings->enabled() || ! $settings->track( 'inject' ) || '' === $key ) {
			return;
		}

		$proxy      = $settings->proxy_path();
		$attributes = null === $proxy
			? array( 'src' => $settings->endpoint() . Contract::PATHS['script'] )
			: array(
				'src'      => home_url( '/' . $proxy . '/script.js' ),
				'data-api' => home_url( '/' . $proxy . '/events' ),
			);

		wp_print_script_tag( array_merge( array( 'defer' => true ), $attributes, array( 'data-key' => $key ) ) );
	}

	/**
	 * A sign-in, as the user's login event.
	 *
	 * @param string   $login The user's login name.
	 * @param \WP_User $user  The user.
	 * @return void
	 */
	public function logged_in( $login, $user ) {
		if ( $this->client->settings()->track( 'logins' ) ) {
			$this->client->record(
				array(
					'type'    => 'event',
					'name'    => 'login',
					'user_id' => (string) $user->ID,
				),
				$this->visitor()
			);
		}
	}

	/**
	 * A new user, as their signup event.
	 *
	 * @param int $user_id The new user's id.
	 * @return void
	 */
	public function registered( $user_id ) {
		if ( $this->client->settings()->track( 'signups' ) ) {
			$this->client->record(
				array(
					'type'    => 'event',
					'name'    => 'signup',
					'user_id' => (string) $user_id,
				),
				$this->visitor()
			);
		}
	}

	/**
	 * The end of the request: what it showed, then the batch, after the
	 * response has gone where PHP can say so.
	 *
	 * @return void
	 */
	public function shutdown() {
		if ( $this->served() ) {
			$started = isset( $this->server['REQUEST_TIME_FLOAT'] ) ? (float) $this->server['REQUEST_TIME_FLOAT'] : microtime( true );
			$visitor = $this->visitor();
			$status  = call_user_func( $this->runtime['status'] );

			$this->fatal( $visitor );

			// An MCP client's request is no page visit: its calls went as mcp.* events.
			if ( ! $this->mcp->seen() ) {
				$this->client->finished( false === $status ? 200 : (int) $status, ( microtime( true ) - $started ) * 1000, $this->route(), $visitor );
			}
		}

		if ( ! $this->client->pending() ) {
			return;
		}

		call_user_func( $this->runtime['finish'] );
		$this->client->flush();
	}

	/**
	 * Whether the request is one a visitor made: not the admin, cron, the
	 * command line or an admin's AJAX.
	 *
	 * @return bool
	 */
	private function served() {
		$proxy = $this->client->settings()->proxy_path();

		return ! ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) )
			&& ( null === $proxy || 0 !== strpos( $this->path(), '/' . $proxy . '/' ) );
	}

	/**
	 * A fatal error, by its class only: "Uncaught PaymentFailed: ..." is a
	 * PaymentFailed, anything else a FatalError; never the message.
	 *
	 * @param Visitor $visitor Who met it.
	 * @return void
	 */
	private function fatal( Visitor $visitor ) {
		$error = call_user_func( $this->runtime['last_error'] );

		if ( ! $this->client->settings()->track( 'errors' ) || null === $error || 0 === ( $error['type'] & ( E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR ) ) ) {
			return;
		}

		$class = 1 === preg_match( '/^Uncaught ([\w\\\\]+)/', $error['message'], $match ) ? $match[1] : 'FatalError';
		$this->client->error( 'exception', array( 'class' => $class ), $visitor );
	}

	/**
	 * What WordPress served, for the response time sample: its query's kind.
	 *
	 * @return string|null
	 */
	public function route() {
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return 'rest';
		}

		$kinds = array(
			'front-page' => 'is_front_page',
			'home'       => 'is_home',
			'search'     => 'is_search',
			'404'        => 'is_404',
			'feed'       => 'is_feed',
			'category'   => 'is_category',
			'tag'        => 'is_tag',
			'taxonomy'   => 'is_tax',
			'author'     => 'is_author',
			'date'       => 'is_date',
		);

		foreach ( $kinds as $kind => $test ) {
			if ( call_user_func( $test ) ) {
				// PHP keeps the key '404' as a number.
				return (string) $kind;
			}
		}

		if ( is_singular() ) {
			return 'single:' . get_post_type();
		}

		return is_post_type_archive() ? 'archive:' . get_query_var( 'post_type' ) : null;
	}
}
