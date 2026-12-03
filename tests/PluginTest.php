<?php

declare(strict_types=1);

namespace Mettr\WordPress\Tests;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Mettr\WordPress\Plugin;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

final class PluginTest extends TestCase
{
    /** @var array<string, bool> */
    private array $query = [];

    private bool $terminated = false;

    private int|false $code = false;

    /** @var array{type: int, message: string}|null */
    private ?array $lastError = null;

    private int $finished = 0;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['is_front_page', 'is_home', 'is_search', 'is_404', 'is_feed', 'is_category', 'is_tag', 'is_tax', 'is_author', 'is_date', 'is_singular', 'is_post_type_archive'] as $test) {
            Functions\when($test)->alias(fn () => $this->query[$test] ?? false);
        }

        Functions\stubs([
            'is_admin' => false,
            'wp_doing_cron' => false,
            'get_post_type' => 'post',
            'get_query_var' => 'product',
            'status_header' => null,
        ]);
    }

    /**
     * @param array<string, mixed> $server
     */
    private function plugin(array $server = [], string $body = '', float $random = 1.0): Plugin
    {
        return new Plugin(
            $this->client($random),
            $server + ['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'example.com', 'REQUEST_URI' => '/', 'REMOTE_ADDR' => '203.0.113.7'],
            [
                'terminate' => function (): void {
                    $this->terminated = true;
                },
                'input' => static fn (): string => $body,
                'status' => fn (): int|false => $this->code,
                'last_error' => fn (): ?array => $this->lastError,
                'finish' => function (): void {
                    $this->finished++;
                },
            ],
        );
    }

    public function test_it_hooks_into_wordpress(): void
    {
        Actions\expectAdded('init')->once();
        Actions\expectAdded('wp_head')->once();
        Actions\expectAdded('wp_login')->once();
        Actions\expectAdded('user_register')->once();
        Actions\expectAdded('shutdown')->once();

        $this->plugin()->register();
    }

    public function test_the_script_tag_goes_through_the_proxy(): void
    {
        $printed = [];
        Functions\when('wp_print_script_tag')->alias(static function (array $attributes) use (&$printed): void {
            $printed[] = $attributes;
        });

        $this->plugin()->script_tag();
        $this->options['proxy'] = false;
        $this->plugin()->script_tag();
        $this->options['inject'] = false;
        $this->plugin()->script_tag();

        self::assertSame([
            ['defer' => true, 'src' => 'https://example.com/_live/script.js', 'data-api' => 'https://example.com/_live/events', 'data-key' => 'pk_test'],
            ['defer' => true, 'src' => 'https://mettr.app/script.js', 'data-key' => 'pk_test'],
        ], $printed);
    }

    public function test_the_proxy_answers_before_wordpress_looks_for_a_page(): void
    {
        $this->expectOutputString('{"accepted":1}');

        $this->plugin(['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/_live/events'], '{"key":"pk_test","type":"pageview","url":"https://example.com/"}')->serve_proxy();

        self::assertTrue($this->terminated);
    }

    public function test_the_proxy_works_under_a_site_in_a_folder(): void
    {
        Functions\when('home_url')->alias(static fn ($path = '') => 'https://example.com/blog' . $path);
        $this->expectOutputString('/* s */');

        $this->plugin(['REQUEST_URI' => '/blog/_live/script.js?v=1'])->serve_proxy();
        self::assertTrue($this->terminated);
    }

    public function test_other_requests_go_on(): void
    {
        $this->plugin(['REQUEST_URI' => '/pricing'])->serve_proxy();
        $this->plugin([])->serve_proxy();

        self::assertFalse($this->terminated);
    }

    public function test_the_end_of_a_request_sends_what_it_showed(): void
    {
        $this->code = 404;
        $this->query['is_404'] = true;
        $plugin = $this->plugin(['REQUEST_URI' => '/nope', 'REQUEST_TIME_FLOAT' => microtime(true)], '', 0.0);

        $plugin->shutdown();

        self::assertSame([
            ['type' => 'error', 'name' => '404', 'url' => 'http://example.com/nope', 'ip' => '203.0.113.7'],
            ['type' => 'event', 'name' => 'response_time', 'props' => ['ms' => 0, 'route' => '404', 'status' => 404], 'url' => 'http://example.com/nope', 'ip' => '203.0.113.7'],
        ], $this->untimed());
        self::assertSame(1, $this->finished);
    }

    public function test_with_no_status_known_the_page_was_a_200_and_nothing_pending_finishes_nothing(): void
    {
        $this->plugin()->shutdown();

        self::assertSame([], $this->sent);
        self::assertSame(0, $this->finished);
    }

    public function test_a_fatal_error_goes_by_its_class_never_its_message(): void
    {
        $this->code = 500;
        $this->lastError = ['type' => E_ERROR, 'message' => "Uncaught App\\PaymentFailed: card 4242 in /x.php:3"];
        $this->plugin()->shutdown();

        $this->lastError = ['type' => E_PARSE, 'message' => 'syntax error, unexpected token'];
        $this->plugin()->shutdown();

        $this->lastError = ['type' => E_WARNING, 'message' => 'Undefined variable $x'];
        $this->plugin()->shutdown();

        $this->options['errors'] = false;
        $this->lastError = ['type' => E_ERROR, 'message' => 'Uncaught Kept\\Out: x'];
        $this->plugin()->shutdown();

        self::assertSame(
            [['App\\PaymentFailed'], ['FatalError']],
            array_map(static fn ($event) => [$event['props']['class']], array_values(array_filter($this->events(), static fn ($event) => 'exception' === $event['name']))),
        );
    }

    public function test_php_itself_by_default(): void
    {
        (new Plugin($this->client(), ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/_live/nothing']))->serve_proxy();
        (new Plugin($this->client(), ['REQUEST_URI' => '/pricing']))->shutdown();

        self::assertSame([], $this->sent);
    }

    public function test_nothing_for_the_admin_cron_or_the_proxys_own_path(): void
    {
        Functions\when('is_admin')->justReturn(true);
        $this->plugin()->shutdown();

        Functions\when('is_admin')->justReturn(false);
        $this->plugin(['REQUEST_URI' => '/_live/events'], '', 0.0)->shutdown();

        self::assertSame([], $this->sent);
    }

    public function test_administrators_are_staff(): void
    {
        $this->admin = true;
        $this->code = 404;
        $this->plugin()->shutdown();

        self::assertSame([], $this->sent);
    }

    public function test_sign_ins_and_sign_ups_are_the_users(): void
    {
        $plugin = $this->plugin();
        $plugin->logged_in('ada', (object) ['ID' => 7]);
        $plugin->registered(8);
        $this->options += ['logins' => false, 'signups' => false];
        $quiet = $this->plugin();
        $quiet->logged_in('ada', (object) ['ID' => 7]);
        $quiet->registered(8);
        $plugin->client()->flush();

        self::assertSame([['7', 'login'], ['8', 'signup']], array_map(static fn ($event) => [$event['user_id'], $event['name']], $this->events()));
    }

    /**
     * @return list<array{0: string, 1: string|null}>
     */
    public static function routes(): array
    {
        return [
            ['is_front_page', 'front-page'], ['is_home', 'home'], ['is_search', 'search'], ['is_feed', 'feed'],
            ['is_category', 'category'], ['is_tag', 'tag'], ['is_tax', 'taxonomy'], ['is_author', 'author'], ['is_date', 'date'],
            ['is_singular', 'single:post'], ['is_post_type_archive', 'archive:product'], ['none', null],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('routes')]
    public function test_the_route_is_what_wordpress_served(string $test, ?string $route): void
    {
        $this->query[$test] = true;

        self::assertSame($route, $this->plugin()->route());
    }

    #[RunInSeparateProcess]
    public function test_the_rest_api_is_its_own_route_and_the_command_line_sends_nothing(): void
    {
        define('REST_REQUEST', true);
        define('WP_CLI', true);

        self::assertSame('rest', $this->plugin()->route());
        $this->plugin()->shutdown();
        self::assertSame([], $this->sent);
    }
}
