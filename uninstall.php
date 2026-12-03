<?php
/**
 * Removes the plugin's settings and cached script when it is deleted.
 *
 * @package Mettr
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'mettr_settings' );
delete_transient( 'mettr_script' );
