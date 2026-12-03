<?php

declare(strict_types=1);

namespace Mettr\WordPress\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mettr\WordPress\Mcp;
use Mettr\WordPress\Plugin;

/**
 * The MCP Adapter's calls, as the REST API hands them to rest_post_dispatch.
 */
final class McpTest extends TestCase
{
    private const UA = 'Claude-User (claude-code/2.1; +https://support.anthropic.com/)';

    private const META = ['_meta' => [
        'io.modelcontextprotocol/clientInfo' => ['name' => 'claude-ai', 'version' => '1.0.0'],
        'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
    ]];

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private static function rpc(string $method, array $params = [], int|string $id = 1): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params];
    }

    /**
     * @param array<string, string> $headers WordPress's names: lower case, underscores.
     */
    private static function request(mixed $body, array $headers = []): object
    {
        $headers += ['user_agent' => self::UA];

        return new class(is_string($body) ? $body : (string) json_encode($body), $headers) {
            /**
             * @param array<string, string> $headers
             */
            public function __construct(private string $body, private array $headers) {}

            public function get_body(): string
            {
                return $this->body;
            }

            public function get_header(string $name): ?string
            {
                return $this->headers[$name] ?? null;
            }
        };
    }

    /**
     * @param array<string, string> $headers
     */
    private static function response(mixed $data = ['jsonrpc' => '2.0', 'id' => 1, 'result' => ['content' => []]], int $status = 200, array $headers = []): object
    {
        return new class($data, $status, $headers) {
            /**
             * @param array<string, string> $headers
             */
            public function __construct(private mixed $data, private int $status, private array $headers) {}

            public function get_data(): mixed
            {
                return $this->data;
            }

            public function get_status(): int
            {
                return $this->status;
            }

            /**
             * @return array<string, string>
             */
            public function get_headers(): array
            {
                return $this->headers;
            }
        };
    }

    private function mcp(): Mcp
    {
        return new Mcp($this->client(), ['REQUEST_TIME_FLOAT' => microtime(true)]);
    }

    /**
     * The events one answer sends.
     *
     * @return list<array<string, mixed>>
     */
    private function calls(object $request, ?object $response = null, ?Mcp $mcp = null): array
    {
        $mcp ??= $this->mcp();
        $client = (new \ReflectionProperty($mcp, 'client'))->getValue($mcp);
        $before = count($this->events());
        $response ??= self::response();

        self::assertSame($response, $mcp->dispatched($response, null, $request));
        $client->flush();

        return array_map(static function (array $event): array {
            $event['props']['duration_ms'] = 0;

            return $event;
        }, array_slice($this->events(), $before));
    }

    public function test_it_hooks_into_the_rest_api(): void
    {
        Filters\expectAdded('rest_post_dispatch')->once();

        $this->mcp()->register();
    }

    public function test_a_tool_call_goes_with_its_client_outcome_and_time_never_what_it_carried(): void
    {
        $this->user = 7;

        $events = $this->calls(self::request(self::rpc('tools/call', ['name' => 'validate_xml', 'arguments' => ['xml' => '<secret/>'], ...self::META])));

        self::assertSame([[
            'type' => 'event',
            'name' => 'mcp.tool',
            'props' => [
                'tool' => 'validate_xml', 'client' => 'claude-ai', 'client_version' => '1.0.0',
                'protocol' => '2026-07-28', 'outcome' => 'ok', 'duration_ms' => 0,
            ],
            'user_id' => '7',
        ]], $events);
        self::assertStringNotContainsString('secret', (string) json_encode($events));
    }

    public function test_each_kind_of_call_is_named_and_lists_pings_and_notifications_are_left_out(): void
    {
        $events = $this->calls(self::request([
            self::rpc('server/discover', self::META, 1),
            self::rpc('resources/read', ['uri' => 'docs://schemas/ubl?token=abc#part', ...self::META], 2),
            self::rpc('prompts/get', ['name' => 'review', ...self::META], '3'),
            self::rpc('tools/list', self::META, 4),
            self::rpc('ping', [], 5),
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            'not a message',
            self::rpc('tools/call', ['name' => ''], 6),
        ]));

        self::assertSame(['mcp.connect', 'mcp.resource', 'mcp.prompt', 'mcp.tool'], array_column($events, 'name'));
        self::assertSame('docs://schemas/ubl', $events[1]['props']['resource']);
        self::assertSame('review', $events[2]['props']['prompt']);
        self::assertArrayNotHasKey('tool', $events[3]['props']);
    }

    public function test_a_tools_own_error_and_a_json_rpc_error_go_by_their_kind_never_their_message(): void
    {
        $tool = self::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['isError' => true, 'content' => [['type' => 'text', 'text' => 'secret']]]]);
        $error = self::response(['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32602, 'message' => 'secret']], 400);
        $odd = self::response([['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => 'odd']]]);

        [$first] = $this->calls(self::request(self::rpc('tools/call', ['name' => 'a'])), $tool);
        [$second] = $this->calls(self::request(self::rpc('tools/call', ['name' => 'a'])), $error);
        [$third] = $this->calls(self::request(self::rpc('tools/call', ['name' => 'a'])), $odd);

        self::assertSame('tool_error', $first['props']['outcome']);
        self::assertSame(['outcome' => 'error', 'status' => 400, 'error_code' => -32602], array_intersect_key($second['props'], array_flip(['outcome', 'status', 'error_code'])));
        self::assertSame('error', $third['props']['outcome']);
        self::assertArrayNotHasKey('error_code', $third['props']);
        self::assertStringNotContainsString('secret', (string) json_encode([$first, $second]));
    }

    public function test_a_call_refused_at_the_door_goes_by_its_status(): void
    {
        foreach ([401 => 'sign_in', 403 => 'forbidden', 429 => 'throttled', 500 => 'failed'] as $status => $outcome) {
            $refusal = self::response(['code' => 'rest_forbidden', 'message' => 'Sorry', 'data' => ['status' => $status]], $status);

            [$event] = $this->calls(self::request(self::rpc('initialize', ['clientInfo' => ['name' => 'claude-ai', 'version' => '0.1'], 'protocolVersion' => '2025-06-18'])), $refusal);

            self::assertSame('mcp.connect', $event['name']);
            self::assertSame(
                ['client' => 'claude-ai', 'client_version' => '0.1', 'protocol' => '2025-06-18', 'outcome' => $outcome, 'status' => $status],
                array_intersect_key($event['props'], array_flip(['client', 'client_version', 'protocol', 'outcome', 'status'])),
            );
        }
    }

    public function test_an_answer_it_cannot_read_goes_without_an_outcome(): void
    {
        [$other] = $this->calls(self::request(self::rpc('tools/call', ['name' => 'a'])), self::response([['id' => 9, 'result' => []]]));
        [$empty] = $this->calls(self::request(self::rpc('tools/call', ['name' => 'a'])), self::response([]));
        [$bare] = $this->calls(self::request(self::rpc('tools/call', ['name' => 'a'])), new \stdClass());

        self::assertArrayNotHasKey('outcome', $other['props']);
        self::assertArrayNotHasKey('outcome', $empty['props']);
        self::assertArrayNotHasKey('outcome', $bare['props']);
    }

    public function test_an_older_client_is_remembered_a_day_by_its_session_sent_as_a_hash_only(): void
    {
        [$connect] = $this->calls(
            self::request(self::rpc('initialize', ['clientInfo' => ['name' => 'Cursor', 'version' => '1.7'], 'protocolVersion' => '2025-06-18'])),
            self::response(headers: ['Mcp-Session-Id' => 'session-1']),
        );
        [$call] = $this->calls(self::request(self::rpc('tools/call', ['name' => 'a']), ['mcp_session_id' => 'session-1', 'mcp_protocol_version' => '2025-06-18']));
        [$other] = $this->calls(self::request(self::rpc('tools/call', ['name' => 'a']), ['mcp_session_id' => 'session-2', 'user_agent' => '']));

        foreach ([$connect, $call] as $event) {
            self::assertSame(
                ['client' => 'Cursor', 'client_version' => '1.7', 'protocol' => '2025-06-18', 'session' => hash('sha256', 'session-1')],
                array_intersect_key($event['props'], array_flip(['client', 'client_version', 'protocol', 'session'])),
            );
        }

        self::assertArrayNotHasKey('client', $other['props']);
        self::assertStringNotContainsString('session-1', (string) json_encode([$connect, $call]));
    }

    public function test_staff_and_other_rest_requests_send_nothing(): void
    {
        $mcp = $this->mcp();
        $this->calls(self::request(['title' => 'A post']), null, $mcp);

        self::assertFalse($mcp->seen());

        $this->calls(self::request('', ['accept' => 'application/json, text/event-stream']), null, $mcp);
        $this->calls(self::request(self::rpc('tools/list')), null, $mcp);
        $this->calls(self::request('', ['mcp_protocol_version' => '2025-06-18']), null, $mcp);
        $this->calls(new \stdClass(), null, $mcp);

        $this->options = ['secret_key' => 'sk_test', 'track' => ['exclude_staff' => true]];
        $this->admin = true;
        $this->calls(self::request(self::rpc('tools/call', ['name' => 'a'])), null, $mcp);

        self::assertTrue($mcp->seen());
        self::assertSame([], $this->events());
    }

    public function test_the_plugin_sends_no_crawl_or_timing_for_an_mcp_request(): void
    {
        Functions\stubs(['is_admin' => false, 'wp_doing_cron' => false]);
        $plugin = new Plugin(
            $this->client(0.0),
            ['REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'example.com', 'REQUEST_URI' => '/wp-json/mcp/mcp-adapter-default-server', 'HTTP_USER_AGENT' => self::UA],
            ['status' => static fn (): int => 401, 'last_error' => static fn (): ?array => null, 'finish' => static function (): void {}],
        );

        $plugin->mcp()->dispatched(self::response(null, 401), null, self::request(self::rpc('tools/call', ['name' => 'a'])));
        $plugin->shutdown();

        self::assertSame([['mcp.tool', 'sign_in']], array_map(static fn (array $event): array => [$event['name'], $event['props']['outcome']], $this->events()));
    }
}
