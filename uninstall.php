<?php
/**
 * Runs when the plugin is deleted (not just deactivated).
 * Removes everything the plugin stored so nothing is left behind.
 *
 * @package HonestLastmod
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'hlm_settings' );
delete_option( 'hlm_log' );

// Remove post meta added by the plugin.
delete_post_meta_by_key( '_hlm_freeze' );
delete_post_meta_by_key( '_hlm_last' );
