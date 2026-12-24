<?php
/**
 * Tests the "Works well with" line.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Tests\Unit;

use AryanX\Axle\AgentApprovals\Admin\FamilyLine;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

/**
 * When the line shows and when it does not.
 */
class FamilyLineTest extends TestCase {

	/**
	 * Active plugins.
	 *
	 * @var string[]
	 */
	private array $active = array();

	protected function setUp(): void {
		parent::setUp();

		$this->active = array();

		Functions\when( 'is_plugin_active' )->alias( fn( $plugin ) => in_array( $plugin, $this->active, true ) );
		Functions\when( 'wp_kses' )->returnArg();
	}

	/**
	 * What the screen prints above its footer.
	 */
	private function screen(): string {
		ob_start();
		( new FamilyLine() )->render();
		return (string) ob_get_clean();
	}

	public function test_it_links_the_other_plugin(): void {
		$pair = array(
			'name'   => 'Axle Sessions',
			'url'    => 'https://axlewp.com/plugins/axle-sessions/',
			'active' => 'axle-sessions/axle-sessions.php',
			/* translators: %s: name of another plugin, linked. */
			'text'   => __( 'Works well with %s: a reported sign-in ends that person\'s waiting requests.', 'axle-agent-approvals' ),
		);

		$this->assertStringContainsString( '<a href="' . $pair['url'] . '">' . $pair['name'] . '</a>', $this->screen() );
	}

	public function test_it_hides_once_the_other_plugin_is_active(): void {
		$pair         = array(
			'name'   => 'Axle Sessions',
			'url'    => 'https://axlewp.com/plugins/axle-sessions/',
			'active' => 'axle-sessions/axle-sessions.php',
			/* translators: %s: name of another plugin, linked. */
			'text'   => __( 'Works well with %s: a reported sign-in ends that person\'s waiting requests.', 'axle-agent-approvals' ),
		);
		$this->active = array( $pair['active'] );

		$this->assertSame( '', $this->screen() );
	}

	public function test_the_filter_can_hide_it(): void {
		Filters\expectApplied( 'axle_agent_approvals_works_with' )->once()->andReturn( array() );

		$this->assertSame( '', $this->screen() );
	}

	public function test_a_filtered_value_with_a_part_missing_prints_nothing(): void {
		Filters\expectApplied( 'axle_agent_approvals_works_with' )->once()->andReturn( array( 'name' => 'Only a name' ) );

		$this->assertSame( '', $this->screen() );
	}
}
