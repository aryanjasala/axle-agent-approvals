<?php
/**
 * The "Works well with" line.
 *
 * Generated from _dev/repo-template by apply-template.py, only for plugins with
 * a "family" section in their config. Do not edit it in a plugin; change the
 * template or the config and re-apply.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Admin;

use AryanX\Axle\AgentApprovals\Service;

defined( 'ABSPATH' ) || exit;

/**
 * One plain sentence about the plugin this one connects with. It is not an admin
 * notice, and nothing is stored or sent.
 */
final class FamilyLine implements Service {

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'axle_agent_approvals_before_footer', array( $this, 'render' ) );
	}

	/**
	 * Prints the line above the footer.
	 */
	public function render(): void {
		$line = self::line();
		if ( ! $line ) {
			return;
		}

		$link = '<a href="' . esc_url( $line['url'] ) . '">' . esc_html( $line['name'] ) . '</a>';

		echo '<p class="axle-muted axle-family">' . wp_kses( str_replace( '%s', $link, esc_html( $line['text'] ) ), array( 'a' => array( 'href' => array() ) ) ) . '</p>';
	}

	/**
	 * What the line says, or an empty array when there is nothing to show.
	 *
	 * @return array{}|array{name: string, url: string, text: string}
	 */
	public static function line(): array {
		$pair = self::pair();

		// The other plugin is active: the line has done its job.
		if ( $pair ) {
			if ( ! function_exists( 'is_plugin_active' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			if ( is_plugin_active( $pair['active'] ) ) {
				$pair = array();
			}
		}

		/**
		 * Filters the "Works well with" line. Return an empty array to hide it.
		 *
		 * @param array $pair name, url and text, where %s in text becomes the linked name.
		 */
		$pair = (array) apply_filters( 'axle_agent_approvals_works_with', $pair );

		foreach ( array( 'name', 'url', 'text' ) as $key ) {
			if ( empty( $pair[ $key ] ) || ! is_string( $pair[ $key ] ) ) {
				return array();
			}
		}

		return array(
			'name' => $pair['name'],
			'url'  => $pair['url'],
			'text' => $pair['text'],
		);
	}

	/**
	 * The plugin this one works with.
	 *
	 * @return array<string, string>
	 */
	private static function pair(): array {
		return array(
			'name'   => 'Axle Sessions',
			'url'    => 'https://axlewp.com/plugins/axle-sessions/',
			'active' => 'axle-sessions/axle-sessions.php',
			/* translators: %s: name of another plugin, linked. */
			'text'   => __( 'Works well with %s: a reported sign-in ends that person\'s waiting requests.', 'axle-agent-approvals' ),
		);
	}
}
