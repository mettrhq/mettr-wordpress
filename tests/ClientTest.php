<?php

declare(strict_types=1);

namespace Mettr\WordPress\Tests;

use Mettr\WordPress\Client;
use Mettr\WordPress\Proxy;
use Mettr\WordPress\Settings;
use Mettr\WordPress\Visitor;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

final class ClientTest extends TestCase
{
    private function visitor(): Visitor
    {
        return new Visitor('https://example.com/pricing', '203.0.113.7', 'Mozilla/5.0', '42');
    }

    public function test_events_carry_the_visitor(): void
    {
        $client = $this->client();
        $client->event('signup', ['plan' => 'pro'], $this->visitor());
        $client->error('PaymentFailed');
        $client->revenue('order', 49.499, 'eur', ['items' => 2]);
        $client->record(['type' => 'presence', 'url' => null], $this->visitor());
        $client->record(['type' => 'event', 'name' => 'b', 'user_id' => '7', 'ip' => '198.51.100.1', 'user_agent' => 'X'], $this->visitor());
        $client->record(['type' => 'crawl', 'props' => ['status' => 200]], $this->visitor());
        self::assertTrue($client->pending());
        self::assertTrue($client->flush());
        self::assertFalse($client->pending());

        $seen = ['url' => 'https://example.com/pricing', 'ip' => '203.0.113.7', 'user_agent' => 'Mozilla/5.0', 'user_id' => '42'];
        self::assertSame([
            ['type' => 'event', 'name' => 'signup', 'props' => ['plan' => 'pro']] + $seen,
            ['type' => 'error', 'name' => 'PaymentFailed'],
            ['type' => 'revenue', 'name' => 'order', 'revenue' => ['amount' => 49.5, 'currency' => 'EUR'], 'props' => ['items' => 2]],
            ['type' => 'presence', 'ip' => '203.0.113.7', 'user_agent' => 'Mozilla/5.0', 'user_id' => '42'],
            ['type' => 'event', 'name' => 'b', 'user_id' => '7', 'ip' => '198.51.100.1', 'user_agent' => 'X', 'url' => 'https://example.com/pricing'],
            ['type' => 'crawl', 'props' => ['status' => 200], 'url' => 'https://example.com/pricing', 'ip' => '203.0.113.7', 'user_agent' => 'Mozilla/5.0'],
        ], $this->events());

        $args = $this->sent[0]['args'];
        self::assertSame(['Bearer sk_test', 'mettr-wordpress/0.1.0', 0, 3, true], [
            $args['headers']['Authorization'], $args['headers']['User-Agent'], $args['redirection'], $args['timeout'], $args['sslverify'],
        ]);
    }

    public function test_nothing_while_off_for_staff_or_on_an_ignored_path(): void
    {
        $this->environment = 'development';
        $off = $this->client();
        $off->event('a');
        $off->subscription(['id' => 's']);
        self::assertFalse($off->pending());

        $this->environment = 'production';
        $this->options['ignore'] = '/health/*';
        $client = $this->client();
        $client->event('staff', [], new Visitor(null, null, null, null, true));
        $client->event('up', [], new Visitor('https://example.com/up?x=1'));
        $client->event('health', [], new Visitor('https://example.com/health/db/primary'));
        $client->event('kept', [], new Visitor('https://example.com/upgrade'));
        $client->event('root', [], new Visitor('https://example.com'));
        $client->flush();

        self::assertSame(['kept', 'root'], array_column($this->events(), 'name'));
    }

    public function test_batches_of_100_flush_on_their_own_and_every_one_is_sent(): void
    {
        $client = $this->client();

        for ($i = 0; $i < 100; $i++) {
            $client->event('e');
        }

        self::assertCount(1, $this->sent);

        $this->status = 500;
        self::assertFalse($client->post('/api/v1/events', 'events', array_fill(0, 150, ['type' => 'event', 'name' => 'e']), 100));
        self::assertCount(3, $this->sent);
        self::assertFalse($client->post('/api/v1/events', 'events', [], 100));

        $this->options['secret_key'] = '';
        self::assertFalse($this->client()->post('/api/v1/events', 'events', [['type' => 'event']], 100));
    }

    public function test_subscriptions_go_in_their_own_batch(): void
    {
        $client = $this->client();
        $client->subscription(['id' => 'sub_1', 'status' => 'active']);
        $this->status = 422;

        self::assertFalse($client->flush());
        self::assertSame('https://mettr.app/api/v1/subscriptions', $this->sent[0]['url']);
    }

    public function test_a_finished_request(): void
    {
        $client = $this->client(0.0);
        $client->finished(404, 3.4, null, new Visitor('https://example.com/x', null, 'Mozilla/5.0 (compatible; Googlebot/2.1)'));
        $client->finished(404, 12.6, 'single:post', new Visitor('https://example.com/y'));
        $client->flush();

        self::assertSame([
            ['type' => 'crawl', 'props' => ['status' => 404], 'url' => 'https://example.com/x', 'user_agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1)'],
            ['type' => 'event', 'name' => 'response_time', 'props' => ['ms' => 3, 'route' => '(none)', 'status' => 404], 'url' => 'https://example.com/x', 'user_agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1)'],
            ['type' => 'error', 'name' => '404', 'url' => 'https://example.com/y'],
            ['type' => 'event', 'name' => 'response_time', 'props' => ['ms' => 13, 'route' => 'single:post', 'status' => 404], 'url' => 'https://example.com/y'],
        ], $this->events());
    }

    public function test_an_error_goes_with_the_page_the_visitor_came_from(): void
    {
        $client = $this->client(1.0);
        $came = new Visitor('https://example.com/old', null, null, null, false, 'https://example.com/docs');

        $client->finished(404, 3, null, $came);
        $client->error('PaymentFailed', [], $came);
        // One the event names wins, even on another kind of event.
        $client->record(['type' => 'pageview', 'referrer' => 'https://www.google.com/'], $came);
        $client->event('signup', [], $came);
        // Empty, or longer than mettr takes: left out.
        $client->error('404', [], new Visitor(null, null, null, null, false, ''));
        $client->error('404', [], new Visitor(null, null, null, null, false, 'https://example.com/' . str_repeat('a', Client::MAX_REFERRER)));
        $client->flush();

        self::assertSame(
            ['https://example.com/docs', 'https://example.com/docs', 'https://www.google.com/', null, null, null],
            array_map(static fn (array $event): ?string => $event['referrer'] ?? null, $this->events()),
        );
    }

    public function test_neither_404s_nor_crawls_when_told_not_to(): void
    {
        $this->options += ['not_found' => false, 'crawlers' => false];
        $client = $this->client();
        $client->finished(404, 1, null, new Visitor());
        $client->finished(200, 1, null, new Visitor(null, null, 'GPTBot'));

        self::assertFalse($client->pending());
        self::assertFalse($client->is_crawler(null));
    }

    public function test_the_default_sample_is_wordpress_random(): void
    {
        $client = new Client(new Settings());
        $client->finished(200, 1, null, new Visitor());

        self::assertInstanceOf(Settings::class, $client->settings());
    }

    public function test_the_proxy_serves_the_script_kept_for_an_hour(): void
    {
        $proxy = new Proxy($this->client());

        self::assertSame([200, ['Content-Type' => 'application/javascript; charset=utf-8', 'Cache-Control' => 'public, max-age=3600'], '/* s */'], $proxy->answer('GET', '/_live/script.js', '', new Visitor()));
        $this->script = [200, '/* changed */'];
        self::assertSame('/* s */', $proxy->script()[2]);

        $this->transients = [];
        $this->script = [503, ''];
        self::assertSame([200, ['Content-Type' => 'application/javascript; charset=utf-8', 'Cache-Control' => 'public, max-age=60'], '/* mettr is unavailable */'], $proxy->script());
    }

    public function test_the_proxy_passes_on_only_what_a_browser_may_send(): void
    {
        $client = $this->client();
        $proxy = new Proxy($client);
        $body = json_encode(['key' => 'pk_test', 'events' => [
            ['type' => 'pageview', 'url' => 'https://example.com/a', 'referrer' => 'https://google.com/', 'user_id' => 'forged', 'ts' => '2020-01-01'],
            ['type' => 'revenue', 'name' => 'fake', 'revenue' => ['amount' => 1000, 'currency' => 'USD']],
            ['type' => 'error', 'name' => 'js_error', 'url' => 'https://example.com/a', 'props' => ['message' => 'x is not defined', 'class' => 'ReferenceError', 'line' => 3]],
            ['type' => 'vital', 'url' => 'https://example.com/a', 'props' => ['lcp' => 1200]],
            ['type' => 'presence', 'url' => 42],
            'nonsense',
        ]]);

        self::assertSame([202, ['Content-Type' => 'application/json'], '{"accepted":4}'], $proxy->answer('POST', '/_live/events', (string) $body, $this->visitor()));
        $client->flush();

        $seen = ['ip' => '203.0.113.7', 'user_agent' => 'Mozilla/5.0', 'user_id' => '42'];
        self::assertSame([
            ['type' => 'pageview', 'url' => 'https://example.com/a', 'referrer' => 'https://google.com/'] + $seen,
            ['type' => 'error', 'name' => 'js_error', 'url' => 'https://example.com/a', 'props' => ['message' => 'x is not defined', 'class' => 'ReferenceError', 'line' => 3]] + $seen,
            ['type' => 'vital', 'url' => 'https://example.com/a', 'props' => ['lcp' => 1200]] + $seen,
            ['type' => 'presence'] + $seen,
        ], $this->events());
    }

    public function test_the_proxy_takes_one_event_at_most_20_and_refuses_the_rest(): void
    {
        $proxy = new Proxy($this->client());

        self::assertSame([202, ['accepted' => 1]], $proxy->events('{"key":"pk_test","type":"event","name":"x"}', new Visitor()));
        self::assertSame([202, ['accepted' => 20]], $proxy->events((string) json_encode(['key' => 'pk_test', 'events' => array_fill(0, 30, ['type' => 'event', 'name' => 'x'])]), new Visitor()));
        self::assertSame(403, $proxy->events('{"key":"pk_other"}', new Visitor())[0]);
        self::assertSame(403, $proxy->events('{nope', new Visitor())[0]);
        self::assertSame([413, ['message' => 'The body is too large.']], $proxy->events(str_repeat('a', 70000), new Visitor()));
        self::assertNull($proxy->answer('GET', '/pricing', '', new Visitor()));

        $this->options['public_key'] = '';
        self::assertSame(403, (new Proxy($this->client()))->events('{"key":""}', new Visitor())[0]);

        $this->options['secret_key'] = '';
        self::assertNull((new Proxy($this->client()))->answer('GET', '/_live/script.js', '', new Visitor()));
    }

    #[RunInSeparateProcess]
    public function test_wp_config_wins_over_the_settings(): void
    {
        define('METTR_SECRET_KEY', 'sk_config');
        define('METTR_PUBLIC_KEY', 'pk_config');
        define('METTR_ENDPOINT', 'https://mettr.example/');
        define('METTR_ENABLED', false);
        $settings = new Settings();

        self::assertSame(['sk_config', 'pk_config', 'https://mettr.example', false, true], [
            $settings->secret_key(), $settings->public_key(), $settings->endpoint(), $settings->enabled(), $settings->from_config('secret_key'),
        ]);
    }
}
