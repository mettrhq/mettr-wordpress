<?php
/**
 * What every mettr SDK shares: the app's resources/sdk-contract.json, copied
 * to this repository's sdk-contract.json (tests/ContractTest.php holds the
 * two together).
 *
 * @package Mettr
 */

namespace Mettr\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * The shared contract's values.
 */
final class Contract {

	const DEFAULT_ENDPOINT = 'https://mettr.app';

	const PATHS = array(
		'events'        => '/api/v1/events',
		'import'        => '/api/v1/import',
		'subscriptions' => '/api/v1/subscriptions',
		'annotations'   => '/api/v1/annotations',
		'script'        => '/script.js',
	);

	const BATCH               = 100;
	const IMPORT_BATCH        = 1000;
	const SUBSCRIPTIONS_BATCH = 100;
	const MAX_PROPS           = 30;
	const MAX_PROP_LENGTH     = 500;

	const SUBSCRIPTION_STATUSES  = array( 'active', 'trialing', 'past_due', 'paused', 'canceled' );
	const SUBSCRIPTION_INTERVALS = array( 'day', 'week', 'month', 'year' );

	const PROXY_PATH           = '_live';
	const PROXY_MAX_BYTES      = 65536;
	const PROXY_MAX_EVENTS     = 20;
	const PROXY_TYPES          = array( 'pageview', 'event', 'engagement', 'vital', 'presence' );
	const PROXY_FIELDS         = array( 'type', 'name', 'url', 'referrer', 'props', 'automated' );
	const SCRIPT_CACHE_SECONDS = 3600;
	const SCRIPT_RETRY_SECONDS = 60;

	/** Calls to the site's own MCP server (Mcp), each as its event. */
	const MCP_METHODS        = array(
		'initialize'      => 'mcp.connect',
		'server/discover' => 'mcp.connect',
		'tools/call'      => 'mcp.tool',
		'resources/read'  => 'mcp.resource',
		'prompts/get'     => 'mcp.prompt',
	);
	const MCP_PROPS          = array( 'tool', 'resource', 'prompt', 'client', 'client_version', 'protocol', 'outcome', 'status', 'duration_ms', 'error_code', 'error', 'session' );
	const MCP_OUTCOMES       = array( 'ok', 'tool_error', 'error', 'sign_in', 'forbidden', 'throttled', 'failed' );
	const MCP_ERROR_LENGTH   = 200;
	const MCP_META           = array(
		'client_info'      => 'io.modelcontextprotocol/clientInfo',
		'protocol_version' => 'io.modelcontextprotocol/protocolVersion',
	);
	const MCP_SESSION_HEADER = 'Mcp-Session-Id';

	const TIMEOUT_SECONDS      = 3;
	const RESPONSE_TIME_SAMPLE = 0.05;

	const CRAWLER_PATTERN = 'bot|crawl|spider|slurp|facebookexternalhit|facebookcatalog|embedly|iframely|whatsapp|perplexity|chatgpt|claude|anthropic|cohere|diffbot|bytespider|meta-external|uptime|pingdom|statuscake|site24x7|checkly|screaming frog';

	/** Cloudflare's addresses, from cloudflare.com/ips (October 2026). */
	const CLOUDFLARE = array(
		'173.245.48.0/20',
		'103.21.244.0/22',
		'103.22.200.0/22',
		'103.31.4.0/22',
		'141.101.64.0/18',
		'108.162.192.0/18',
		'190.93.240.0/20',
		'188.114.96.0/20',
		'197.234.240.0/22',
		'198.41.128.0/17',
		'162.158.0.0/15',
		'104.16.0.0/13',
		'104.24.0.0/14',
		'172.64.0.0/13',
		'131.0.72.0/22',
		'2400:cb00::/32',
		'2606:4700::/32',
		'2803:f800::/32',
		'2405:b500::/32',
		'2405:8100::/32',
		'2a06:98c0::/29',
		'2c0f:f248::/32',
	);
}
