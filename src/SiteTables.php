<?php
/**
 * This plugin's tables on the other sites of a network.
 *
 * @package AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals;

defined( 'ABSPATH' ) || exit;

/**
 * Drops a site's tables with the site. Core only drops its own.
 *
 * Kept free of other classes, so uninstall.php can require it on its own.
 */
final class SiteTables {

	/**
	 * Table names without the site prefix.
	 */
	public const NAMES = array(
		'axle_agent_approvals_log',
		'axle_agent_approvals_requests',
		'axle_agent_approvals_posts',
		'agent_governance_log',
		'agent_governance_requests',
		'agent_governance_posts',
	);

	/**
	 * Listens for site deletion.
	 */
	public static function register(): void {
		if ( is_multisite() ) {
			add_filter( 'wpmu_drop_tables', array( self::class, 'drop_with_site' ), 10, 2 );
		}
	}

	/**
	 * Adds this plugin's tables to the ones dropped with a site.
	 *
	 * @param mixed $tables  Tables core will drop.
	 * @param mixed $site_id Site being deleted.
	 * @return array
	 */
	public static function drop_with_site( $tables, $site_id ): array {
		global $wpdb;

		$tables = (array) $tables;
		$prefix = $wpdb->get_blog_prefix( (int) $site_id );
		foreach ( self::NAMES as $name ) {
			$tables[] = $prefix . $name;
		}

		return $tables;
	}

	/**
	 * Drops tables left by sites deleted while the plugin was not loaded. For uninstall.
	 */
	public static function drop_orphaned(): void {
		global $wpdb;

		foreach ( self::NAMES as $name ) {
			$pattern = $wpdb->esc_like( $wpdb->base_prefix ) . '%' . $wpdb->esc_like( '_' . $name );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Finds this plugin's own tables.
			foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $pattern ) ) as $table ) {
				if ( preg_match( '/^' . preg_quote( $wpdb->base_prefix, '/' ) . '\d+_' . $name . '$/', (string) $table ) ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Removing this plugin's own table.
					$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
				}
			}
		}
	}
}
