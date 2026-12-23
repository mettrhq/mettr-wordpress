<?php
/**
 * The plugin's settings.
 *
 * @package Mettr
 */

namespace Mettr\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * The site's settings: the option "mettr_settings", with the keys in
 * wp-config.php winning (METTR_SECRET_KEY, METTR_PUBLIC_KEY, METTR_ENABLED,
 * METTR_ENDPOINT), as a secret is better kept out of the database.
 */
final class Settings {

	const OPTION = 'mettr_settings';

	const DEFAULTS = array(
		'secret_key'      => '',
		'public_key'      => '',
		'inject'          => true,
		'proxy'           => true,
		'exclude_staff'   => true,
		'trust_forwarded' => false,
		'not_found'       => true,
		'crawlers'        => true,
		'errors'          => true,
		'logins'          => true,
		'signups'         => true,
		'woocommerce'     => true,
		'ignore'          => '',
	);

	/**
	 * The stored values over the defaults.
	 *
	 * @return array<string, mixed>
	 */
	public function all() {
		$stored = get_option( self::OPTION, array() );

		return array_merge( self::DEFAULTS, is_array( $stored ) ? $stored : array() );
	}

	/**
	 * A value from wp-config.php, or null.
	 *
	 * @param string $name The constant's name.
	 * @return mixed
	 */
	private function constant( $name ) {
		return defined( $name ) ? constant( $name ) : null;
	}

	/**
	 * The secret key: wp-config.php's, or the setting's.
	 *
	 * @return string
	 */
	public function secret_key() {
		$constant = $this->constant( 'METTR_SECRET_KEY' );

		return is_string( $constant ) ? $constant : (string) $this->all()['secret_key'];
	}

	/**
	 * The public key: wp-config.php's, or the setting's.
	 *
	 * @return string
	 */
	public function public_key() {
		$constant = $this->constant( 'METTR_PUBLIC_KEY' );

		return is_string( $constant ) ? $constant : (string) $this->all()['public_key'];
	}

	/**
	 * Whether a key comes from wp-config.php (the settings page shows it locked).
	 *
	 * @param string $key secret_key or public_key.
	 * @return bool
	 */
	public function from_config( $key ) {
		return null !== $this->constant( 'METTR_' . strtoupper( $key ) );
	}

	/**
	 * Where mettr runs.
	 *
	 * @return string
	 */
	public function endpoint() {
		$constant = $this->constant( 'METTR_ENDPOINT' );

		return rtrim( is_string( $constant ) ? $constant : Contract::DEFAULT_ENDPOINT, '/' );
	}

	/**
	 * Whether a Cloudflare Worker in front of the site hands on the
	 * visitor's place: METTR_WORKER in wp-config.php.
	 *
	 * @return bool
	 */
	public function worker() {
		return (bool) $this->constant( 'METTR_WORKER' );
	}

	/**
	 * Whether anything is sent: METTR_ENABLED, or else once a key is set on
	 * a site that is not local or in development.
	 *
	 * @return bool
	 */
	public function enabled() {
		$constant = $this->constant( 'METTR_ENABLED' );

		if ( null !== $constant ) {
			return (bool) $constant;
		}

		return ( '' !== $this->secret_key() || '' !== $this->public_key() )
			&& ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true );
	}

	/**
	 * Whether the plugin sends a thing on its own (not_found, crawlers,
	 * errors, logins, signups, woocommerce) or does it (inject, proxy,
	 * exclude_staff, trust_forwarded).
	 *
	 * @param string $what The setting.
	 * @return bool
	 */
	public function track( $what ) {
		return (bool) $this->all()[ $what ];
	}

	/**
	 * The first-party path, or null when the script comes from mettr: the
	 * proxy sends with the secret key, so it needs one.
	 *
	 * @return string|null
	 */
	public function proxy_path() {
		return $this->track( 'proxy' ) && '' !== $this->secret_key() ? Contract::PROXY_PATH : null;
	}

	/**
	 * Paths that send nothing: /up and the setting's, one a line.
	 *
	 * @return array<int, string>
	 */
	public function ignore() {
		$lines = preg_split( '/\R/', (string) $this->all()['ignore'] );

		return array_values( array_filter( array_merge( array( '/up' ), array_map( 'trim', (array) $lines ) ) ) );
	}

	/**
	 * Cleans what the settings page sends.
	 *
	 * @param mixed $input The form's values.
	 * @return array<string, mixed>
	 */
	public static function sanitize( $input ) {
		$input = is_array( $input ) ? $input : array();
		$clean = array();

		foreach ( self::DEFAULTS as $key => $default ) {
			if ( is_bool( $default ) ) {
				$clean[ $key ] = ! empty( $input[ $key ] );
			} elseif ( 'ignore' === $key ) {
				$clean[ $key ] = sanitize_textarea_field( isset( $input[ $key ] ) ? (string) $input[ $key ] : '' );
			} else {
				$clean[ $key ] = sanitize_text_field( isset( $input[ $key ] ) ? (string) $input[ $key ] : '' );
			}
		}

		return $clean;
	}
}
