<?php

declare(strict_types=1);

namespace Mettr\WordPress\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mettr\WordPress\Client;
use Mettr\WordPress\Settings;
use PHPUnit\Framework\TestCase as Base;

/**
 * WordPress as far as the plugin reads it: options, the current user, the
 * environment and the HTTP API, each a property a test sets.
 */
abstract class TestCase extends Base
{
    /** @var array<string, mixed>|string the option as stored, or junk in its place */
    protected array|string $options = ['secret_key' => 'sk_test', 'public_key' => 'pk_test'];

    protected int $user = 0;

    protected bool $admin = false;

    protected string $environment = 'production';

    protected int $status = 202;

    /** @var array{0: int, 1: string} */
    protected array $script = [200, '/* s */'];

    /** @var array<string, string> */
    protected array $transients = [];

    /** @var list<array{url: string, args: array<string, mixed>, body: array<string, mixed>}> */
    protected array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();

        Functions\stubs([
            'wp_unslash' => static fn ($value) => $value,
            'wp_parse_url' => static fn ($url, $component = -1) => parse_url($url, $component),
            'wp_json_encode' => static fn ($value) => json_encode($value),
            'get_option' => fn () => $this->options,
            'wp_get_environment_type' => fn () => $this->environment,
            'get_current_user_id' => fn () => $this->user,
            'current_user_can' => fn () => $this->admin,
            'wp_rand' => static fn () => mt_rand(),
            'home_url' => static fn ($path = '') => 'https://example.com' . $path,
            'sanitize_text_field' => static fn ($value) => trim(strip_tags((string) $value)),
            'sanitize_textarea_field' => static fn ($value) => trim(strip_tags((string) $value)),
            'wp_remote_retrieve_response_code' => static fn ($response) => $response['response']['code'],
            'wp_remote_retrieve_body' => static fn ($response) => $response['body'],
            'get_transient' => fn ($key) => $this->transients[$key] ?? false,
            'set_transient' => function ($key, $value) {
                $this->transients[$key] = $value;

                return true;
            },
        ]);

        Functions\when('wp_remote_post')->alias(function ($url, $args) {
            $this->sent[] = ['url' => $url, 'args' => $args, 'body' => json_decode($args['body'], true)];

            return ['response' => ['code' => $this->status], 'body' => ''];
        });

        Functions\when('wp_remote_get')->alias(fn () => ['response' => ['code' => $this->script[0]], 'body' => $this->script[1]]);
    }

    protected function tearDown(): void
    {
        $this->addToAssertionCount(\Mockery::getContainer()->mockery_getExpectationCount());
        Monkey\tearDown();
        parent::tearDown();
    }

    /**
     * A client whose response time sample never or always fires.
     */
    protected function client(float $random = 1.0): Client
    {
        return new Client(new Settings(), static fn () => $random);
    }

    /**
     * Everything sent to the events endpoint.
     *
     * @return list<array<string, mixed>>
     */
    protected function events(): array
    {
        $events = [];

        foreach ($this->sent as $sent) {
            if (str_ends_with($sent['url'], '/api/v1/events')) {
                array_push($events, ...$sent['body']['events']);
            }
        }

        return $events;
    }

    /**
     * Events with a response time's milliseconds as 0: the clock is the machine's.
     *
     * @return list<array<string, mixed>>
     */
    protected function untimed(): array
    {
        return array_map(static function (array $event): array {
            if (isset($event['props']['ms'])) {
                $event['props']['ms'] = 0;
            }

            return $event;
        }, $this->events());
    }
}
