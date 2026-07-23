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

delete_option( 'honest_lastmod_settings' );
delete_option( 'honest_lastmod_log' );

// Remove post meta added by the plugin.
delete_post_meta_by_key( '_honest_lastmod_freeze' );
delete_post_meta_by_key( '_honest_lastmod_last' );
