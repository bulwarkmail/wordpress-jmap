<?php
/**
 * Removes the settings, which hold the mail password, and the mail log when the
 * plugin is deleted.
 *
 * @package Bulwark_JMAP_Mail
 * @license AGPL-3.0-or-later
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$bulwark_jmap_sites = is_multisite() ? get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) : array( get_current_blog_id() );

foreach ( $bulwark_jmap_sites as $bulwark_jmap_site ) {
	if ( is_multisite() ) {
		switch_to_blog( $bulwark_jmap_site );
	}

	delete_option( 'bulwark_jmap_settings' );
	delete_option( 'bulwark_jmap_mail_log' );
	delete_option( 'bulwark_jmap_state' );

	if ( is_multisite() ) {
		restore_current_blog();
	}
}
