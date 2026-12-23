<?php

declare(strict_types=1);

namespace Mettr\WordPress\Tests;

use Mettr\WordPress\Contract;
use Mettr\WordPress\Place;
use Mettr\WordPress\Settings;
use Mettr\WordPress\Visitor;
use PHPUnit\Framework\Attributes\DataProvider;

final class CoreTest extends TestCase
{
    public function test_the_plugin_sends_by_the_shared_contract(): void
    {
        $shared = json_decode((string) file_get_contents(dirname(__DIR__) . '/sdk-contract.json'), true);

        self::assertSame($shared['endpoint'], Contract::DEFAULT_ENDPOINT);
        self::assertSame($shared['paths'], Contract::PATHS);
        self::assertSame($shared['limits'], [
            'batch' => Contract::BATCH, 'import_batch' => Contract::IMPORT_BATCH, 'subscriptions_batch' => Contract::SUBSCRIPTIONS_BATCH,
            'props' => Contract::MAX_PROPS, 'prop_length' => Contract::MAX_PROP_LENGTH,
        ]);
        self::assertSame($shared['subscription'], ['statuses' => Contract::SUBSCRIPTION_STATUSES, 'intervals' => Contract::SUBSCRIPTION_INTERVALS]);
        self::assertSame($shared['proxy'], [
            'path' => Contract::PROXY_PATH, 'max_bytes' => Contract::PROXY_MAX_BYTES, 'max_events' => Contract::PROXY_MAX_EVENTS,
            'types' => Contract::PROXY_TYPES, 'fields' => Contract::PROXY_FIELDS, 'script_cache_seconds' => Contract::SCRIPT_CACHE_SECONDS,
            'script_retry_seconds' => Contract::SCRIPT_RETRY_SECONDS,
        ]);
        self::assertSame($shared['timeout_seconds'], Contract::TIMEOUT_SECONDS);
        self::assertSame($shared['response_time_sample'], Contract::RESPONSE_TIME_SAMPLE);
        self::assertSame($shared['crawler_pattern'], Contract::CRAWLER_PATTERN);
        self::assertSame($shared['cloudflare'], Contract::CLOUDFLARE);
        unset($shared['mcp']['about']);
        self::assertSame($shared['mcp'], [
            'methods' => Contract::MCP_METHODS, 'props' => Contract::MCP_PROPS, 'outcomes' => Contract::MCP_OUTCOMES,
            'error_length' => Contract::MCP_ERROR_LENGTH, 'meta' => Contract::MCP_META, 'session_header' => Contract::MCP_SESSION_HEADER,
        ]);
    }

    /**
     * @return array<string, array{0: string|null, 1: string|null, 2: string|null}>
     */
    public static function addresses(): array
    {
        return [
            'cloudflare, ipv4' => ['104.16.0.1', '198.51.100.9', '198.51.100.9'],
            'cloudflare, ipv6' => ['2a06:98c0::1', ' 2001:db8::9 ', '2001:db8::9'],
            'cloudflare, whole bytes' => ['2606:4700::1', '198.51.100.9', '198.51.100.9'],
            'cloudflare, a partial byte' => ['172.64.0.1', '198.51.100.9', '198.51.100.9'],
            'not cloudflare' => ['203.0.113.7', '198.51.100.9', '203.0.113.7'],
            'next to a partial byte' => ['172.80.0.1', '198.51.100.9', '172.80.0.1'],
            'no header' => ['104.16.0.1', null, '104.16.0.1'],
            'a header that is no address' => ['104.16.0.1', 'evil', '104.16.0.1'],
            'no relay' => [null, '198.51.100.9', null],
            'an empty relay' => ['', null, null],
            'a relay that is no address' => ['unix-socket', null, 'unix-socket'],
            'a dual-stack socket' => ['::ffff:127.0.0.1', null, '127.0.0.1'],
        ];
    }

    #[DataProvider('addresses')]
    public function test_the_visitors_address(?string $relay, ?string $connecting, ?string $expected): void
    {
        self::assertSame($expected, Visitor::ip($relay, $connecting));
    }

    public function test_the_current_visitor(): void
    {
        $this->user = 42;

        $visitor = Visitor::current([
            'HTTPS' => 'on',
            'HTTP_HOST' => 'example.com',
            'REQUEST_URI' => '/pricing?x=1',
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.9, 10.0.0.1',
            'HTTP_USER_AGENT' => 'Mozilla/5.0',
            'HTTP_REFERER' => 'https://example.com/',
        ], true, false);

        self::assertEquals(new Visitor('https://example.com/pricing?x=1', '198.51.100.9', 'Mozilla/5.0', '42', false, 'https://example.com/'), $visitor);

        $this->user = 0;
        self::assertEquals(new Visitor('http://localhost/', '10.0.0.1', null, null, true), Visitor::current(['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => 'x', 'HTTP_USER_AGENT' => ['not', 'text']], true, true));
        self::assertSame('https://localhost/', Visitor::current(['HTTPS' => '1'], false, false)->url);
    }

    /**
     * @param array<string, mixed> $server
     * @return array<string, string|float>|null
     */
    private static function placed(array $server, bool $worker = false): ?array
    {
        return Visitor::current($server + ['REMOTE_ADDR' => '104.16.0.1'], false, false, $worker)->place;
    }

    public function test_the_place_in_cloudflares_headers(): void
    {
        self::assertSame(
            ['country' => 'PL', 'region' => 'Lesser Poland', 'region_code' => '12', 'city' => 'Kraków', 'lat' => 50.06, 'lon' => 19.94, 'timezone' => 'Europe/Warsaw'],
            self::placed([
                'HTTP_CF_IPCOUNTRY' => 'PL', 'HTTP_CF_REGION' => 'Lesser Poland', 'HTTP_CF_REGION_CODE' => '12', 'HTTP_CF_IPCITY' => 'Kraków',
                'HTTP_CF_IPLATITUDE' => '50.06', 'HTTP_CF_IPLONGITUDE' => '19.94', 'HTTP_CF_TIMEZONE' => 'Europe/Warsaw',
            ]),
        );
        self::assertSame(['country' => 'UA'], self::placed(['HTTP_CF_IPCOUNTRY' => 'UA', 'HTTP_CF_IPCITY' => "\xC3", 'HTTP_CF_IPLATITUDE' => '91', 'HTTP_CF_TIMEZONE' => 'a b']));
    }

    public function test_no_place_without_a_country_or_away_from_cloudflare(): void
    {
        self::assertNull(self::placed([]));
        self::assertNull(self::placed(['HTTP_CF_IPCOUNTRY' => 'XX']));
        self::assertNull(self::placed(['HTTP_CF_IPCOUNTRY' => 'T1']));
        self::assertNull(self::placed(['HTTP_CF_IPCOUNTRY' => 'UA', 'REMOTE_ADDR' => '203.0.113.7']));
    }

    public function test_the_relay_may_be_the_visitors_address_already(): void
    {
        $from = static fn (string $relay, string $connecting): ?array => self::placed(['HTTP_CF_IPCOUNTRY' => 'UA', 'HTTP_CF_CONNECTING_IP' => $connecting, 'REMOTE_ADDR' => $relay]);

        self::assertSame(['country' => 'UA'], $from('::ffff:203.0.113.9', '203.0.113.9'));
        self::assertSame(['country' => 'UA'], $from('2001:db8::7', '2001:DB8:0::7'));
        self::assertNull($from('198.51.100.4', '203.0.113.9'));
        self::assertNull($from('nonsense', 'nonsense'));
    }

    public function test_the_workers_place_once_it_is_on(): void
    {
        $kyiv = ['country' => 'UA', 'city' => 'Kyiv'];
        $handed = static fn (mixed $place): array => ['HTTP_METTR_PLACE' => rawurlencode((string) json_encode($place)), 'HTTP_CF_IPCOUNTRY' => 'DE'];

        self::assertSame('HTTP_' . strtoupper(str_replace('-', '_', Contract::PLACE_HEADER)), Place::WORKER);
        self::assertSame(['country' => 'DE'], self::placed($handed($kyiv)));
        self::assertSame($kyiv, self::placed($handed($kyiv), true));
        self::assertSame(['country' => 'DE'], self::placed($handed('nonsense'), true));
        self::assertSame(['country' => 'DE'], self::placed(['HTTP_CF_IPCOUNTRY' => 'DE'], true));
        self::assertFalse((new Settings())->worker());
    }

    public function test_settings_read_the_option_over_the_defaults(): void
    {
        $this->options = ['secret_key' => 'sk', 'public_key' => 'pk', 'proxy' => false, 'ignore' => "/health\n\n /status/* "];
        $settings = new Settings();

        self::assertSame(['sk', 'pk', 'https://mettr.app', true], [$settings->secret_key(), $settings->public_key(), $settings->endpoint(), $settings->enabled()]);
        self::assertNull($settings->proxy_path());
        self::assertSame(['/up', '/health', '/status/*'], $settings->ignore());
        self::assertFalse($settings->from_config('secret_key'));

        $this->options = ['secret_key' => 'sk'];
        self::assertSame('_live', (new Settings())->proxy_path());

        $this->options = [];
        self::assertSame(['', false, null], [(new Settings())->secret_key(), (new Settings())->enabled(), (new Settings())->proxy_path()]);
    }

    public function test_settings_are_off_on_a_local_site(): void
    {
        $this->environment = 'local';
        self::assertFalse((new Settings())->enabled());

        $this->options = 'not an array';
        self::assertSame(Settings::DEFAULTS, (new Settings())->all());
    }

    public function test_the_settings_page_sends_clean_values(): void
    {
        self::assertSame(
            array_merge(Settings::DEFAULTS, ['secret_key' => 'sk', 'inject' => false, 'proxy' => false, 'exclude_staff' => false, 'not_found' => false, 'crawlers' => false, 'errors' => false, 'logins' => false, 'signups' => false, 'woocommerce' => false, 'ignore' => '/health']),
            Settings::sanitize(['secret_key' => ' <b>sk</b> ', 'ignore' => '/health', 'trust_forwarded' => '']),
        );
        self::assertTrue(Settings::sanitize(['inject' => '1'])['inject']);
        self::assertSame('', Settings::sanitize('nonsense')['secret_key']);
    }
}
