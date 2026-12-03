<?php
/**
 * Calls to the site's own MCP server.
 *
 * @package Mettr
 */

namespace Mettr\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * Calls an AI assistant makes to the site's MCP server (the MCP Adapter, or
 * any MCP server on the REST API), for mettr's MCP panels: each handshake,
 * tool call, resource read and prompt as an mcp.* event with the client, how
 * it ended (a refusal at the door included) and how long it took. What a call
 * was about is sent (the tool's, resource's or prompt's name), never what it
 * carried or what came back, nor its message. Nothing of the assistant's
 * address or user agent is sent: they are its servers', not the person's.
 * Lists and pings are not sent. An MCP request is no page visit: the plugin
 * sends no crawl or timing for it.
 */
final class Mcp {

	const TARGETS = array(
		'mcp.tool'     => 'tool',
		'mcp.resource' => 'resource',
		'mcp.prompt'   => 'prompt',
	);

	/** How long an older client's name is remembered for its session, in seconds (a day). */
	const SESSION_SECONDS = 86400;

	/**
	 * The client.
	 *
	 * @var Client
	 */
	private $client;

	/**
	 * $_SERVER, or a test's.
	 *
	 * @var array<string, mixed>
	 */
	private $server;

	/**
	 * Whether the request was an MCP client's.
	 *
	 * @var bool
	 */
	private $seen = false;

	/**
	 * Calls of the site's MCP server, sent with a client.
	 *
	 * @param Client               $client The client.
	 * @param array<string, mixed> $server The request's $_SERVER.
	 */
	public function __construct( Client $client, array $server ) {
		$this->client = $client;
		$this->server = $server;
	}

	/**
	 * Hooks it in: once the REST API has answered, its auth's refusals included.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'rest_post_dispatch', array( $this, 'dispatched' ), 999, 3 );
	}

	/**
	 * Whether the request was an MCP client's (no page visit).
	 *
	 * @return bool
	 */
	public function seen() {
		return $this->seen;
	}

	/**
	 * The REST API's answer: its calls counted, the answer left as it is.
	 *
	 * @param mixed $result  The answer (a WP_HTTP_Response).
	 * @param mixed $server  The REST server.
	 * @param mixed $request The request (a WP_REST_Request).
	 * @return mixed
	 */
	public function dispatched( $result, $server, $request ) {
		$messages = $this->messages( is_object( $request ) && method_exists( $request, 'get_body' ) ? (string) $request->get_body() : '' );
		$header   = static function ( $name ) use ( $request ) {
			return is_object( $request ) && method_exists( $request, 'get_header' ) ? (string) $request->get_header( $name ) : '';
		};

		$json_rpc = isset( $messages[0] ) && is_array( $messages[0] ) && isset( $messages[0]['jsonrpc'] );

		if ( ! $json_rpc && '' === $header( 'mcp_protocol_version' ) && '' === $header( 'mcp_session_id' ) && false === strpos( $header( 'accept' ), 'text/event-stream' ) ) {
			return $result;
		}

		$this->seen = true;

		$calls = array_values(
			array_filter(
				$messages,
				static function ( $message ) {
					return is_array( $message ) && isset( $message['id'], $message['method'] ) && is_string( $message['method'] ) && isset( Contract::MCP_METHODS[ $message['method'] ] );
				}
			)
		);

		if ( array() === $calls ) {
			return $result;
		}

		$status  = is_object( $result ) && method_exists( $result, 'get_status' ) ? (int) $result->get_status() : 200;
		$data    = is_object( $result ) && method_exists( $result, 'get_data' ) ? $result->get_data() : null;
		$headers = is_object( $result ) && method_exists( $result, 'get_headers' ) ? array_change_key_case( (array) $result->get_headers() ) : array();
		$session = '' !== $header( 'mcp_session_id' ) ? $header( 'mcp_session_id' ) : ( isset( $headers['mcp-session-id'] ) ? (string) $headers['mcp-session-id'] : '' );
		$hashed  = '' === $session ? null : hash( 'sha256', $session );
		$answers = $this->answers( $data );
		$started = isset( $this->server['REQUEST_TIME_FLOAT'] ) ? (float) $this->server['REQUEST_TIME_FLOAT'] : microtime( true );
		$user_id = get_current_user_id();
		$visitor = new Visitor( null, null, null, $user_id > 0 ? (string) $user_id : null, $this->client->settings()->track( 'exclude_staff' ) && current_user_can( 'manage_options' ) );

		foreach ( $calls as $call ) {
			$name   = Contract::MCP_METHODS[ $call['method'] ];
			$params = isset( $call['params'] ) && is_array( $call['params'] ) ? $call['params'] : array();
			$meta   = isset( $params['_meta'] ) && is_array( $params['_meta'] ) ? $params['_meta'] : array();
			$said   = $this->client_of( $call['method'], $params, $meta, $hashed, $header( 'user_agent' ) );
			$what   = $this->text( 'resources/read' === $call['method'] ? ( isset( $params['uri'] ) ? $params['uri'] : null ) : ( isset( $params['name'] ) ? $params['name'] : null ), 200 );

			if ( null !== $what && 'resources/read' === $call['method'] ) {
				$what = (string) preg_replace( '/[?#].*$/s', '', $what );
			}

			$protocol = isset( $meta[ Contract::MCP_META['protocol_version'] ] ) ? $meta[ Contract::MCP_META['protocol_version'] ] : null;

			if ( null === $protocol && 'initialize' === $call['method'] && isset( $params['protocolVersion'] ) ) {
				$protocol = $params['protocolVersion'];
			}

			$props = array();

			if ( isset( self::TARGETS[ $name ] ) && null !== $what && '' !== $what ) {
				$props[ self::TARGETS[ $name ] ] = $what;
			}

			$props = array_merge(
				$props,
				array(
					'client'         => $said[0],
					'client_version' => $said[1],
					'protocol'       => $this->text( null === $protocol ? $header( 'mcp_protocol_version' ) : $protocol, 20 ),
				),
				$this->outcome( $status, isset( $answers[ $this->key( $call['id'] ) ] ) ? $answers[ $this->key( $call['id'] ) ] : null ),
				array(
					'duration_ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
					// Names the visitor when no user is signed in; never the session itself.
					'session'     => $hashed,
				)
			);

			$this->client->record(
				array(
					'type'  => 'event',
					'name'  => $name,
					// Never the assistant's page, address or user agent.
					'url'   => null,
					'props' => array_filter(
						$props,
						static function ( $value ) {
							return null !== $value;
						}
					),
				),
				$visitor
			);
		}

		return $result;
	}

	/**
	 * The JSON-RPC messages of a body.
	 *
	 * @param string $raw The body.
	 * @return array<int, mixed>
	 */
	private function messages( $raw ) {
		$body = json_decode( $raw, true );

		if ( ! is_array( $body ) ) {
			return array();
		}

		return array_keys( $body ) === range( 0, count( $body ) - 1 ) ? $body : array( $body );
	}

	/**
	 * The JSON-RPC answers by the id they answer.
	 *
	 * @param mixed $data The answer's data.
	 * @return array<string, array<string, mixed>>
	 */
	private function answers( $data ) {
		$answers = array();
		$found   = is_array( $data ) && array() !== $data && array_keys( $data ) === range( 0, count( $data ) - 1 ) ? $data : array( $data );

		foreach ( $found as $answer ) {
			if ( is_array( $answer ) && array_key_exists( 'id', $answer ) ) {
				$answers[ $this->key( $answer['id'] ) ] = $answer;
			}
		}

		return $answers;
	}

	/**
	 * How the call ended: refused at the door (sign_in, forbidden, throttled,
	 * failed, with the status), a JSON-RPC error, the tool's own error, or ok.
	 *
	 * @param int                       $status The answer's status.
	 * @param array<string, mixed>|null $answer The call's answer.
	 * @return array<string, mixed>
	 */
	private function outcome( $status, $answer ) {
		$failed = $status >= 400 ? array( 'status' => $status ) : array();

		if ( null !== $answer && isset( $answer['error'] ) && is_array( $answer['error'] ) ) {
			$code = isset( $answer['error']['code'] ) ? $answer['error']['code'] : null;

			return array_merge( array( 'outcome' => 'error' ), $failed, array( 'error_code' => is_int( $code ) ? $code : null ) );
		}

		if ( $status >= 400 ) {
			$named = array(
				401 => 'sign_in',
				403 => 'forbidden',
				429 => 'throttled',
			);

			return array_merge( array( 'outcome' => isset( $named[ $status ] ) ? $named[ $status ] : 'failed' ), $failed );
		}

		if ( null === $answer ) {
			return array();
		}

		$error = isset( $answer['result'] ) && is_array( $answer['result'] ) && isset( $answer['result']['isError'] ) && true === $answer['result']['isError'];

		return array( 'outcome' => $error ? 'tool_error' : 'ok' );
	}

	/**
	 * The client by what it said of itself: in each request since MCP
	 * 2026-07-28, in its initialize before (remembered a day for its
	 * session), else the first word of its user agent ("Claude-User").
	 *
	 * @param string               $method     The call's method.
	 * @param array<string, mixed> $params     The call's params.
	 * @param array<string, mixed> $meta       The call's _meta.
	 * @param string|null          $session    The session's hash.
	 * @param string               $user_agent The user agent.
	 * @return array{0: string|null, 1: string|null}
	 */
	private function client_of( $method, array $params, array $meta, $session, $user_agent ) {
		$info = isset( $meta[ Contract::MCP_META['client_info'] ] ) ? $meta[ Contract::MCP_META['client_info'] ] : null;

		if ( null === $info && 'initialize' === $method && isset( $params['clientInfo'] ) ) {
			$info = $params['clientInfo'];
		}

		$name = is_array( $info ) ? $this->text( isset( $info['name'] ) ? $info['name'] : null, 100 ) : null;

		if ( null !== $name ) {
			$said = array( $name, $this->text( isset( $info['version'] ) ? $info['version'] : null, 50 ) );

			if ( null !== $session ) {
				set_transient( 'mettr_mcp_' . $session, $said, self::SESSION_SECONDS );
			}

			return $said;
		}

		$known = null === $session ? false : get_transient( 'mettr_mcp_' . $session );

		if ( is_array( $known ) ) {
			return $known;
		}

		return array( 1 === preg_match( '/^[^\s\/;(]+/', $user_agent, $word ) ? substr( $word[0], 0, 100 ) : null, null );
	}

	/**
	 * A string kept to a length, or null.
	 *
	 * @param mixed $value  The value.
	 * @param int   $length The most characters kept.
	 * @return string|null
	 */
	private function text( $value, $length ) {
		return is_string( $value ) && '' !== $value ? mb_substr( $value, 0, $length ) : null;
	}

	/**
	 * An id as a key: 1 and "1" apart.
	 *
	 * @param mixed $id The id.
	 * @return string
	 */
	private function key( $id ) {
		return (string) wp_json_encode( $id );
	}
}
