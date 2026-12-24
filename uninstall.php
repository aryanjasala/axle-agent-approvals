<?php
/**
 * Removes the tables, settings, capability and schedule, on every site.
 *
 * @package AgentApprovals
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Removes Axle Agent Approvals data from the current site.
 */
function axle_agent_approvals_uninstall_site(): void {
	global $wpdb;

	// Both names: this plugin's, and agent_governance_ from 1.0.0, published as Agent Governance.
	foreach ( array( 'axle_agent_approvals_', 'agent_governance_' ) as $axle_agent_approvals_prefix ) {
		wp_clear_scheduled_hook( $axle_agent_approvals_prefix . 'cleanup' );
		wp_clear_scheduled_hook( $axle_agent_approvals_prefix . 'flush_notifications' );
		foreach ( array( 'settings', 'rules', 'db_version', 'outbox', 'last_notified', 'reminded', 'webhook_status', 'redo', 'starter_rules', 'uncovered' ) as $axle_agent_approvals_option ) {
			delete_option( $axle_agent_approvals_prefix . $axle_agent_approvals_option );
		}
		delete_transient( $axle_agent_approvals_prefix . 'suggestions' );
		delete_transient( $axle_agent_approvals_prefix . 'unknown_servers' );
		delete_option( $axle_agent_approvals_prefix . 'pending_gen' );
		// The short waiting-count transients.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Removing the plugin's own cached numbers on uninstall.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s', $wpdb->options, $wpdb->esc_like( '_transient_' . $axle_agent_approvals_prefix ) . '%', $wpdb->esc_like( '_transient_timeout_' . $axle_agent_approvals_prefix ) . '%' ) );

		foreach ( array( 'dismissed_suggestions', 'steps_dismissed', 'tried_policy', 'notify' ) as $axle_agent_approvals_meta ) {
			delete_metadata( 'user', 0, $axle_agent_approvals_prefix . $axle_agent_approvals_meta, '', true );
		}

		foreach ( wp_roles()->role_objects as $axle_agent_approvals_role ) {
			$axle_agent_approvals_role->remove_cap( $axle_agent_approvals_prefix . 'approve' );
		}
		foreach ( get_users( array( 'capability' => $axle_agent_approvals_prefix . 'approve' ) ) as $axle_agent_approvals_user ) {
			$axle_agent_approvals_user->remove_cap( $axle_agent_approvals_prefix . 'approve' );
		}

		foreach ( array( 'log', 'requests', 'posts' ) as $axle_agent_approvals_table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Removing the plugin's own table on uninstall.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $axle_agent_approvals_prefix . $axle_agent_approvals_table ) );
		}
	}

	wp_cache_delete( 'pending_count', 'axle_agent_approvals' );
	wp_cache_delete( 'pending_gen', 'axle_agent_approvals' );
	wp_cache_delete( 'identities', 'axle_agent_approvals' );
}

if ( is_multisite() ) {
	$axle_agent_approvals_offset = 0;
	do {
		$axle_agent_approvals_sites = get_sites(
			array(
				'fields' => 'ids',
				'number' => 100,
				'offset' => $axle_agent_approvals_offset,
			)
		);

		foreach ( $axle_agent_approvals_sites as $axle_agent_approvals_site ) {
			switch_to_blog( $axle_agent_approvals_site );
			axle_agent_approvals_uninstall_site();
			restore_current_blog();
		}

		$axle_agent_approvals_offset += 100;
	} while ( $axle_agent_approvals_sites );
} else {
	axle_agent_approvals_uninstall_site();
}

// Tables of sites deleted while the plugin was not loaded.
if ( is_multisite() ) {
	require_once __DIR__ . '/src/SiteTables.php';
	\AryanX\Axle\AgentApprovals\SiteTables::drop_orphaned();
}
