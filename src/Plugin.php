<?php
/**
 * Plugin bootstrap.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals;

use AryanX\Axle\AgentApprovals\Admin\Page;
use AryanX\Axle\AgentApprovals\Admin\FamilyLine;
use AryanX\Axle\AgentApprovals\Cli\Command;
use AryanX\Axle\AgentApprovals\Guards\AbilityGuard;
use AryanX\Axle\AgentApprovals\Guards\RestGuard;
use AryanX\Axle\AgentApprovals\Guards\XmlRpcGuard;
use AryanX\Axle\AgentApprovals\Health\SiteHealth;
use AryanX\Axle\AgentApprovals\ToolServers\Servers;

defined( 'ABSPATH' ) || exit;

/**
 * Creates the services once and registers their hooks.
 */
final class Plugin {

	/**
	 * The running instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Settings and rules.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Request signals.
	 *
	 * @var Context
	 */
	private Context $context;

	/**
	 * Agent detection.
	 *
	 * @var Classifier
	 */
	private Classifier $classifier;

	/**
	 * The audit log.
	 *
	 * @var Log
	 */
	private Log $log;

	/**
	 * The approval queue.
	 *
	 * @var Requests
	 */
	private Requests $requests;

	/**
	 * The policy engine.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Tells approvers.
	 *
	 * @var Notifier
	 */
	private Notifier $notifier;

	/**
	 * Applies the policy.
	 *
	 * @var Gate
	 */
	private Gate $gate;

	/**
	 * Approvals.
	 *
	 * @var Approvals
	 */
	private Approvals $approvals;

	/**
	 * Session rollback.
	 *
	 * @var Rollback
	 */
	private Rollback $rollback;

	/**
	 * Replays the log against a policy.
	 *
	 * @var Simulator
	 */
	private Simulator $simulator;

	/**
	 * Allow rules the approvals suggest.
	 *
	 * @var Suggestions
	 */
	private Suggestions $suggestions;

	/**
	 * Signed session evidence.
	 *
	 * @var Evidence
	 */
	private Evidence $evidence;

	/**
	 * From a post to the agent calls that changed it.
	 *
	 * @var PostIndex
	 */
	private PostIndex $post_index;

	/**
	 * The editor panel's back end.
	 *
	 * @var Editor
	 */
	private Editor $editor;

	/**
	 * Tool calls on other plugins' MCP servers.
	 *
	 * @var Servers
	 */
	private Servers $servers;

	/**
	 * The agent connections on the site.
	 *
	 * @var Connections
	 */
	private Connections $connections;

	/**
	 * Starts the plugin. Runs on `plugins_loaded`.
	 */
	public static function boot(): void {
		if ( null !== self::$instance ) {
			return;
		}

		self::$instance = new self();
		self::$instance->register();
	}

	/**
	 * The running instance.
	 *
	 * @return Plugin|null
	 */
	public static function instance(): ?Plugin {
		return self::$instance;
	}

	/**
	 * Builds the shared objects.
	 */
	private function __construct() {
		$this->settings   = new Settings();
		$this->context    = new Context();
		$this->classifier = new Classifier( $this->context );
		$this->log        = new Log();
		$this->requests   = new Requests();
		$this->policy     = new Policy( $this->settings, $this->log );
		$this->notifier   = new Notifier( $this->settings, $this->requests );
		$this->gate       = new Gate( $this->settings, $this->context, $this->classifier, $this->policy, $this->log, $this->requests, new DryRun(), $this->notifier );
		$this->approvals  = new Approvals( $this->requests, $this->context );
		$this->servers    = new Servers( $this->gate, $this->context, $this->requests, $this->settings );
		$this->approvals->use_tool_servers( $this->servers );
		$this->rollback    = new Rollback( $this->log );
		$this->simulator   = new Simulator( $this->settings, $this->log );
		$this->suggestions = new Suggestions( $this->settings, $this->requests, $this->simulator );
		$this->evidence    = new Evidence( $this->log, $this->requests );
		$this->post_index  = new PostIndex( $this->settings );
		$this->connections = new Connections( $this->log, $this->servers );
		$this->editor      = new Editor( $this->post_index, $this->log, $this->requests, $this->approvals, $this->rollback, $this->classifier );
	}

	/**
	 * Settings and rules, for other plugins.
	 *
	 * @return Settings
	 */
	public function settings(): Settings {
		return $this->settings;
	}

	/**
	 * The approval queue, for other plugins.
	 *
	 * @return Requests
	 */
	public function requests(): Requests {
		return $this->requests;
	}

	/**
	 * Approvals, for other plugins.
	 *
	 * @return Approvals
	 */
	public function approvals(): Approvals {
		return $this->approvals;
	}

	/**
	 * The audit log, for other plugins.
	 *
	 * @return Log
	 */
	public function log(): Log {
		return $this->log;
	}

	/**
	 * The editor panel's back end, for other plugins and WP-CLI.
	 *
	 * @return Editor
	 */
	public function editor(): Editor {
		return $this->editor;
	}

	/**
	 * The index from posts to agent calls, for other plugins and WP-CLI.
	 *
	 * @return PostIndex
	 */
	public function post_index(): PostIndex {
		return $this->post_index;
	}

	/**
	 * Registers the services.
	 */
	private function register(): void {
		Schema::maybe_upgrade();
		SiteTables::register();

		$services = array(
			$this->context,
			$this->connections,
			$this->servers,
			new Capability(),
			new Changes( $this->context ),
			new AbilityGuard( $this->gate, $this->context ),
			new RestGuard( $this->gate ),
			new XmlRpcGuard( $this->settings, $this->log, $this->context ),
			$this->notifier,
			new Preferences(),
			new Presets( $this->settings ),
			new Cleanup( $this->settings, $this->log, $this->requests, $this->approvals ),
			new Privacy( $this->settings, $this->log, $this->requests ),
			new Page( $this->settings, $this->log, $this->requests, $this->approvals, $this->rollback, $this->suggestions, $this->simulator, $this->evidence, $this->connections ),
			new SiteHealth( $this->settings, $this->requests, $this->connections ),
			$this->post_index,
			$this->editor,
			new Abilities( $this->requests, $this->classifier ),
			new SessionSignals( $this->approvals ),
			new FamilyLine(),
		);

		foreach ( $services as $service ) {
			$service->register();
		}

		// A REST route that ends the request with exit still gets its log row.
		add_action( 'shutdown', array( $this->gate, 'close_open_frames' ), 0 );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'axle-agent-approvals', new Command( $this->settings, $this->log, $this->requests, $this->approvals, $this->rollback, $this->simulator, $this->evidence, $this->notifier, $this->editor, $this->connections ) );
		}
	}
}
