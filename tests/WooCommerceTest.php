<?php

declare(strict_types=1);

namespace Mettr\WordPress\Tests;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Mettr\WordPress\Plugin;
use Mettr\WordPress\WooCommerce;

final class WooCommerceTest extends TestCase
{
    /** @var array<int, object> */
    private array $orders = [];

    /** @var array<int, object> */
    private array $products = [];

    private Plugin $plugin;

    protected function setUp(): void
    {
        parent::setUp();

        Functions\when('wc_get_order')->alias(fn ($id) => $this->orders[$id] ?? false);
        Functions\when('wc_get_product')->alias(fn ($id) => $this->products[$id] ?? false);

        $this->plugin = new Plugin($this->client(), ['HTTP_HOST' => 'example.com', 'REQUEST_URI' => '/shop', 'REMOTE_ADDR' => '203.0.113.7']);
    }

    private function shop(): WooCommerce
    {
        return new WooCommerce($this->plugin);
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function order(array $values): object
    {
        return new class ($values) {
            /** @var array<string, string> */
            public array $meta = [];

            public int $saved = 0;

            /** @param array<string, mixed> $values */
            public function __construct(private array $values)
            {
            }

            public function get_meta(string $key): string
            {
                return $this->meta[$key] ?? '';
            }

            public function update_meta_data(string $key, string $value): void
            {
                $this->meta[$key] = $value;
            }

            public function save_meta_data(): void
            {
                $this->saved++;
            }

            /** @param list<mixed> $arguments */
            public function __call(string $name, array $arguments): mixed
            {
                $key = substr($name, 4);

                if ('get_date' === $name || 'get_time' === $name) {
                    return $this->values[$name . ':' . $arguments[0]] ?? 0;
                }

                return $this->values[$key];
            }
        };
    }

    public function test_it_hooks_into_the_shop(): void
    {
        Actions\expectAdded('woocommerce_add_to_cart')->once();
        Actions\expectAdded('woocommerce_payment_complete')->once();
        Actions\expectAdded('woocommerce_order_status_processing')->once();
        Actions\expectAdded('woocommerce_order_status_completed')->once();
        Actions\expectAdded('woocommerce_order_refunded')->once();
        Actions\expectAdded('woocommerce_subscription_status_updated')->once();
        Actions\expectAdded('woocommerce_subscription_payment_complete')->once();

        $this->shop()->register();
    }

    public function test_added_to_cart_is_the_visitors(): void
    {
        $this->products = [5 => self::order(['name' => 'Mug']), 6 => self::order(['name' => 'Mug, blue'])];
        $shop = $this->shop();

        $shop->added_to_cart('k', 5, '2', 0);
        $shop->added_to_cart('k', 5, 1, 6);
        $shop->added_to_cart('k', 404, 1, 0);
        $this->plugin->client()->flush();

        self::assertSame([
            ['type' => 'event', 'name' => 'add_to_cart', 'props' => ['product' => 'Mug', 'quantity' => 2], 'url' => 'http://example.com/shop', 'ip' => '203.0.113.7'],
            ['type' => 'event', 'name' => 'add_to_cart', 'props' => ['product' => 'Mug, blue', 'quantity' => 1], 'url' => 'http://example.com/shop', 'ip' => '203.0.113.7'],
        ], $this->events());
    }

    public function test_an_order_is_revenue_before_tax_once_as_the_customers(): void
    {
        $order = self::order(['total' => '121.00', 'total_tax' => '21.00', 'currency' => 'EUR', 'item_count' => 3, 'customer_id' => 7]);
        $guest = self::order(['total' => '10', 'total_tax' => '0', 'currency' => 'USD', 'item_count' => 1, 'customer_id' => 0]);
        $this->orders = [1 => $order, 2 => $guest];
        $shop = $this->shop();

        $shop->paid(1);
        $shop->paid(1);
        $shop->paid(2);
        $shop->paid(3);
        $this->plugin->client()->flush();

        self::assertSame([
            ['type' => 'revenue', 'name' => 'order', 'revenue' => ['amount' => 100, 'currency' => 'EUR'], 'props' => ['items' => 3], 'user_id' => '7'],
            ['type' => 'revenue', 'name' => 'order', 'revenue' => ['amount' => 10, 'currency' => 'USD'], 'props' => ['items' => 1]],
        ], $this->events());
        self::assertSame(['_mettr_sent' => '1'], $order->meta);
        self::assertSame(1, $order->saved);
    }

    public function test_a_refund_is_negative_revenue(): void
    {
        $this->orders = [
            1 => self::order(['currency' => 'EUR', 'customer_id' => 7]),
            9 => self::order(['total' => '-60.50', 'total_tax' => '-10.50']),
        ];
        $shop = $this->shop();

        $shop->refunded(1, 9);
        $shop->refunded(1, 10);
        $this->plugin->client()->flush();

        self::assertSame([
            ['type' => 'revenue', 'name' => 'refund', 'revenue' => ['amount' => -50, 'currency' => 'EUR'], 'user_id' => '7'],
        ], $this->events());
    }

    public function test_nothing_from_the_shop_when_told_not_to(): void
    {
        $this->options['woocommerce'] = false;
        $this->products = [5 => self::order(['name' => 'Mug'])];
        $this->orders = [1 => self::order([]), 9 => self::order([])];
        $shop = $this->shop();

        $shop->added_to_cart('k', 5, 1, 0);
        $shop->paid(1);
        $shop->refunded(1, 9);
        $shop->subscription(self::order([]));

        self::assertFalse($this->plugin->client()->pending());
    }

    /**
     * @param array<string, mixed> $values
     */
    private function subscription(array $values): object
    {
        $item = new class {
            public function get_name(): string
            {
                return 'Pro';
            }
        };

        return self::order($values + [
            'id' => 31,
            'total' => '24.20',
            'total_tax' => '4.20',
            'currency' => 'EUR',
            'billing_period' => 'month',
            'billing_interval' => '1',
            'customer_id' => 7,
            'items' => [12 => $item],
            'get_date:start' => '2026-11-01 10:00:00',
        ]);
    }

    public function test_subscriptions_by_their_status(): void
    {
        $shop = $this->shop();

        $shop->subscription($this->subscription(['status' => 'active']));
        $shop->subscription($this->subscription(['status' => 'active', 'get_time:trial_end' => time() + 86400, 'items' => [], 'customer_id' => 0, 'billing_interval' => '0']));
        $shop->subscription($this->subscription(['status' => 'pending-cancel']));
        $shop->subscription($this->subscription(['status' => 'on-hold']));
        $shop->subscription($this->subscription(['status' => 'cancelled', 'get_date:cancelled' => '2026-12-02 08:30:00']));
        $shop->subscription($this->subscription(['status' => 'expired', 'get_date:end' => '2026-12-01 00:00:00']));
        $shop->subscription($this->subscription(['status' => 'pending']));
        $shop->subscription('not a subscription');
        $this->plugin->client()->flush();

        $sent = array_merge(...array_map(static fn ($sent) => $sent['body']['subscriptions'], $this->sent));
        $base = ['id' => '31', 'amount' => 20, 'currency' => 'EUR', 'interval' => 'month', 'interval_count' => 1];

        self::assertSame([
            ['status' => 'active'] + $base + ['user_id' => '7', 'plan' => 'Pro', 'started_at' => '2026-11-01T10:00:00Z'],
            ['status' => 'trialing'] + $base + ['started_at' => '2026-11-01T10:00:00Z'],
            ['status' => 'active'] + $base + ['user_id' => '7', 'plan' => 'Pro', 'started_at' => '2026-11-01T10:00:00Z'],
            ['status' => 'past_due'] + $base + ['user_id' => '7', 'plan' => 'Pro', 'started_at' => '2026-11-01T10:00:00Z'],
            ['status' => 'canceled'] + $base + ['user_id' => '7', 'plan' => 'Pro', 'started_at' => '2026-11-01T10:00:00Z', 'canceled_at' => '2026-12-02T08:30:00Z'],
            ['status' => 'canceled'] + $base + ['user_id' => '7', 'plan' => 'Pro', 'started_at' => '2026-11-01T10:00:00Z', 'canceled_at' => '2026-12-01T00:00:00Z'],
        ], array_map(static function (array $subscription): array {
            $ordered = ['status' => $subscription['status']] + $subscription;

            return $ordered;
        }, $sent));
    }
}
