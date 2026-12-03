<?php

declare(strict_types=1);

namespace Mettr\WordPress\Tests;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mettr\WordPress\Admin;
use Mettr\WordPress\Settings;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

final class AdminTest extends TestCase
{
    /** @var list<array<int, mixed>> */
    private array $fields = [];

    protected function setUp(): void
    {
        parent::setUp();

        Functions\stubs([
            'esc_url' => static fn ($value) => $value,
            'esc_attr' => static fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES),
            'esc_html' => static fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES),
            'esc_textarea' => static fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES),
            'esc_html__' => static fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES),
            '__' => static fn ($value) => $value,
            'admin_url' => static fn ($path) => 'https://example.com/wp-admin/' . $path,
            'plugin_basename' => 'mettr/mettr.php',
            'checked' => static fn ($checked, $current, $echo) => $checked === $current ? ' checked=\'checked\'' : '',
            'add_settings_section' => null,
            'settings_fields' => null,
            'do_settings_sections' => null,
            'submit_button' => static function (): void {
                echo '<button>Save</button>';
            },
        ]);

        Functions\when('add_settings_field')->alias(function (...$args): void {
            $this->fields[] = $args;
        });
    }

    private function admin(): Admin
    {
        return new Admin(new Settings());
    }

    public function test_it_hooks_into_the_admin(): void
    {
        Actions\expectAdded('admin_menu')->once();
        Actions\expectAdded('admin_init')->once();
        Filters\expectAdded('plugin_action_links_mettr/mettr.php')->once();
        Functions\expect('add_options_page')->once()->with('mettr', 'mettr', 'manage_options', 'mettr', \Mockery::type('array'));

        $admin = $this->admin();
        $admin->register();
        $admin->menu();
    }

    public function test_a_settings_link_comes_first(): void
    {
        self::assertSame(
            ['<a href="https://example.com/wp-admin/options-general.php?page=mettr">Settings</a>', 'deactivate' => 'x'],
            $this->admin()->links(['deactivate' => 'x']),
        );
    }

    public function test_the_fields(): void
    {
        Functions\expect('register_setting')->once()->with('mettr', Settings::OPTION, \Mockery::on(static fn ($args) => [Settings::class, 'sanitize'] === $args['sanitize_callback']));

        $this->admin()->fields();

        self::assertSame(
            ['mettr_secret_key', 'mettr_public_key', 'mettr_inject', 'mettr_proxy', 'mettr_crawlers', 'mettr_not_found', 'mettr_errors', 'mettr_logins', 'mettr_signups', 'mettr_woocommerce', 'mettr_exclude_staff', 'mettr_trust_forwarded', 'mettr_ignore'],
            array_column($this->fields, 0),
        );
    }

    public function test_the_page_and_its_fields(): void
    {
        $this->options = ['secret_key' => 'sk_"x', 'public_key' => 'pk_test', 'logins' => false, 'ignore' => '/health'];
        $admin = $this->admin();

        ob_start();
        $admin->page();
        $admin->keys_intro();
        $admin->key_field(['key' => 'secret_key']);
        $admin->key_field(['key' => 'public_key']);
        $admin->switch_field(['key' => 'inject', 'label' => 'Add the script']);
        $admin->switch_field(['key' => 'logins', 'label' => 'Sign-ins']);
        $admin->ignore_field();
        $html = (string) ob_get_clean();

        self::assertStringNotContainsString('notice-warning', $html);
        self::assertStringContainsString('<button>Save</button>', $html);
        self::assertStringContainsString('<input type="password" class="regular-text code" name="mettr_settings[secret_key]" value="sk_&quot;x"', $html);
        self::assertStringContainsString('<input type="text" class="regular-text code" name="mettr_settings[public_key]" value="pk_test"', $html);
        self::assertStringContainsString('name="mettr_settings[inject]" value="1" checked=\'checked\'> Add the script', $html);
        self::assertStringContainsString('name="mettr_settings[logins]" value="1"> Sign-ins', $html);
        self::assertStringContainsString('>/health</textarea>', $html);
    }

    public function test_the_page_says_when_nothing_is_sent(): void
    {
        $this->options = [];

        ob_start();
        $this->admin()->page();

        self::assertStringContainsString('Nothing is sent yet', (string) ob_get_clean());
    }

    #[RunInSeparateProcess]
    public function test_a_key_in_wp_config_is_not_shown(): void
    {
        define('METTR_SECRET_KEY', 'sk_config');

        ob_start();
        $this->admin()->key_field(['key' => 'secret_key']);
        $html = (string) ob_get_clean();

        self::assertStringContainsString('Set in wp-config.php', $html);
        self::assertStringNotContainsString('sk_config', $html);
    }
}
