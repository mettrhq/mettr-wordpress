<?php
/**
 * The settings page.
 *
 * @package Mettr
 */

namespace Mettr\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * Settings, mettr: the site's keys and what is sent.
 */
final class Admin {

	/**
	 * The settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * The page on the settings.
	 *
	 * @param Settings $settings The settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Hooks it in.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_init', array( $this, 'fields' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( METTR_FILE ), array( $this, 'links' ) );
	}

	/**
	 * Settings, mettr.
	 *
	 * @return void
	 */
	public function menu() {
		add_options_page( 'mettr', 'mettr', 'manage_options', 'mettr', array( $this, 'page' ) );
	}

	/**
	 * A Settings link on the plugins page.
	 *
	 * @param array<int|string, string> $links The plugin's links.
	 * @return array<int|string, string>
	 */
	public function links( array $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=mettr' ) ) . '">' . esc_html__( 'Settings', 'mettr' ) . '</a>' );

		return $links;
	}

	/**
	 * The option and its fields.
	 *
	 * @return void
	 */
	public function fields() {
		register_setting(
			'mettr',
			Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( Settings::class, 'sanitize' ),
				'default'           => Settings::DEFAULTS,
			)
		);

		add_settings_section( 'mettr_keys', __( 'Keys', 'mettr' ), array( $this, 'keys_intro' ), 'mettr' );
		add_settings_field( 'mettr_secret_key', __( 'Secret key', 'mettr' ), array( $this, 'key_field' ), 'mettr', 'mettr_keys', array( 'key' => 'secret_key' ) );
		add_settings_field( 'mettr_public_key', __( 'Public key', 'mettr' ), array( $this, 'key_field' ), 'mettr', 'mettr_keys', array( 'key' => 'public_key' ) );

		add_settings_section( 'mettr_sent', __( 'What is sent', 'mettr' ), '__return_false', 'mettr' );

		$switches = array(
			'inject'          => __( 'Add the script to every page (page views, sources, who is online)', 'mettr' ),
			'proxy'           => __( 'Serve the script and its events from this site (ad blockers mostly let them through)', 'mettr' ),
			'crawlers'        => __( "Crawlers' visits (search engines, AI crawlers), which never run the script", 'mettr' ),
			'not_found'       => __( "People's 404s", 'mettr' ),
			'errors'          => __( 'Fatal errors, by their class only', 'mettr' ),
			'logins'          => __( 'Sign-ins', 'mettr' ),
			'signups'         => __( 'Sign-ups', 'mettr' ),
			'woocommerce'     => __( 'WooCommerce: added to cart, orders and refunds, and WooCommerce Subscriptions', 'mettr' ),
			'exclude_staff'   => __( 'Leave out administrators', 'mettr' ),
			'trust_forwarded' => __( "Read the visitor's address from X-Forwarded-For (only behind a proxy of your own)", 'mettr' ),
		);

		foreach ( $switches as $key => $label ) {
			add_settings_field(
				'mettr_' . $key,
				'',
				array( $this, 'switch_field' ),
				'mettr',
				'mettr_sent',
				array(
					'key'   => $key,
					'label' => $label,
				)
			);
		}

		add_settings_field( 'mettr_ignore', __( 'Paths that send nothing', 'mettr' ), array( $this, 'ignore_field' ), 'mettr', 'mettr_sent' );
	}

	/**
	 * Where the keys are.
	 *
	 * @return void
	 */
	public function keys_intro() {
		echo '<p>' . esc_html__( "Both keys are in mettr, the site's settings, API keys. The secret key can live in wp-config.php instead: define( 'METTR_SECRET_KEY', '...' );", 'mettr' ) . '</p>';
	}

	/**
	 * A key's field, locked when wp-config.php sets it.
	 *
	 * @param array{key: string} $field The field.
	 * @return void
	 */
	public function key_field( array $field ) {
		$key = $field['key'];

		if ( $this->settings->from_config( $key ) ) {
			echo '<p class="description">' . esc_html__( 'Set in wp-config.php', 'mettr' ) . '</p>';

			return;
		}

		printf(
			'<input type="%1$s" class="regular-text code" name="%2$s[%3$s]" value="%4$s" autocomplete="off" spellcheck="false">',
			'secret_key' === $key ? 'password' : 'text',
			esc_attr( Settings::OPTION ),
			esc_attr( $key ),
			esc_attr( (string) $this->settings->all()[ $key ] )
		);
	}

	/**
	 * A switch.
	 *
	 * @param array{key: string, label: string} $field The field.
	 * @return void
	 */
	public function switch_field( array $field ) {
		printf(
			'<label><input type="checkbox" name="%1$s[%2$s]" value="1"%3$s> %4$s</label>',
			esc_attr( Settings::OPTION ),
			esc_attr( $field['key'] ),
			checked( $this->settings->track( $field['key'] ), true, false ),
			esc_html( $field['label'] )
		);
	}

	/**
	 * The ignored paths, one a line.
	 *
	 * @return void
	 */
	public function ignore_field() {
		printf(
			'<textarea class="large-text code" rows="3" name="%1$s[ignore]" placeholder="/health">%2$s</textarea><p class="description">%3$s</p>',
			esc_attr( Settings::OPTION ),
			esc_textarea( (string) $this->settings->all()['ignore'] ),
			esc_html__( 'One a line; a * matches anything. /up sends nothing already', 'mettr' )
		);
	}

	/**
	 * The page.
	 *
	 * @return void
	 */
	public function page() {
		echo '<div class="wrap"><h1>mettr</h1>';

		if ( ! $this->settings->enabled() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Nothing is sent yet: add the keys, on a site that is not local or in development (or define METTR_ENABLED in wp-config.php)', 'mettr' ) . '</p></div>';
		}

		echo '<form method="post" action="options.php">';
		settings_fields( 'mettr' );
		do_settings_sections( 'mettr' );
		submit_button();
		echo '</form></div>';
	}
}
