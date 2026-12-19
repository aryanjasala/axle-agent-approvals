<?php
/**
 * Scopes an application password to a purpose with ready-made policy rules.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals;

use const AryanX\Axle\AgentApprovals\PLUGIN_FILE;
use const AryanX\Axle\AgentApprovals\VERSION;

defined( 'ABSPATH' ) || exit;

/**
 * A preset is a short list of rules that refuse or hold what one purpose does
 * not need. A person picks one when they create an application password on their
 * profile (or sends it with the REST request that creates one), the rules are
 * saved for that password's UUID, and they are removed again when the password
 * is revoked.
 *
 * Presets only ever add rules that refuse or hold. They cannot allow, so a
 * preset can never loosen a site's policy.
 */
final class Presets implements Service {

	public const PARAM  = 'axle_agent_approvals_preset';
	public const HANDLE = 'axle-agent-approvals-preset';

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Adds the profile field, the REST parameter and the clean-up.
	 */
	public function register(): void {
		add_action( 'wp_create_application_password_form', array( $this, 'render_field' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'rest_after_insert_application_password', array( $this, 'after_insert' ), 10, 3 );
		add_action( 'wp_delete_application_password', array( $this, 'after_delete' ), 10, 2 );
	}

	/**
	 * The presets that can be chosen.
	 *
	 * @return array<string, array{label: string, description: string, rules: array<int, array{pattern: string, action: string}>}>
	 */
	public static function all(): array {
		$defaults = array(
			'reader' => array(
				'label'       => __( 'Reader: reads only', 'axle-agent-approvals' ),
				'description' => __( 'Every write, upload and delete is refused. Reads keep working.', 'axle-agent-approvals' ),
				'rules'       => array(
					array(
						'pattern' => 'POST|PUT|PATCH|DELETE *',
						'action'  => Settings::DENY,
					),
				),
			),
			'drafts' => array(
				'label'       => __( 'Content editor: changes wait for approval', 'axle-agent-approvals' ),
				'description' => __( 'Changes to users, plugins, themes and settings are refused. Every other write waits for a person.', 'axle-agent-approvals' ),
				'rules'       => array(
					array(
						'pattern' => 'POST|PUT|PATCH|DELETE /wp/v2/users*',
						'action'  => Settings::DENY,
					),
					array(
						'pattern' => 'POST|PUT|PATCH|DELETE /wp/v2/plugins*',
						'action'  => Settings::DENY,
					),
					array(
						'pattern' => 'POST|PUT|PATCH|DELETE /wp/v2/themes*',
						'action'  => Settings::DENY,
					),
					array(
						'pattern' => 'POST|PUT|PATCH|DELETE /wp/v2/settings*',
						'action'  => Settings::DENY,
					),
					array(
						'pattern' => 'POST|PUT|PATCH|DELETE *',
						'action'  => Settings::REQUIRE_APPROVAL,
					),
				),
			),
			'shop'   => array(
				'label'       => __( 'Shop only: leaves the site alone', 'axle-agent-approvals' ),
				'description' => __( 'Writes to WordPress content, users, plugins, themes and settings are refused. Shop routes (/wc/) work as the site policy says, and deletes there wait for a person.', 'axle-agent-approvals' ),
				'rules'       => array(
					array(
						'pattern' => 'POST|PUT|PATCH|DELETE /wp/v2/*',
						'action'  => Settings::DENY,
					),
					array(
						'pattern' => 'DELETE /wc/*',
						'action'  => Settings::REQUIRE_APPROVAL,
					),
				),
			),
		);

		/**
		 * Filters the presets offered when an application password is created.
		 *
		 * Each preset is an array with label, description and rules (a list of
		 * pattern and action). Only the actions deny and require_approval are kept:
		 * a preset cannot allow anything.
		 *
		 * @param array $presets Preset key to its definition. Default reader, drafts and shop.
		 */
		$filtered = (array) apply_filters( 'axle_agent_approvals_credential_presets', $defaults );
		$clean    = array();
		foreach ( $filtered as $key => $preset ) {
			$key = sanitize_key( (string) $key );
			if ( '' === $key || ! is_array( $preset ) || empty( $preset['label'] ) ) {
				continue;
			}

			$rules = array();
			foreach ( isset( $preset['rules'] ) && is_array( $preset['rules'] ) ? $preset['rules'] : array() as $rule ) {
				$action  = is_array( $rule ) ? (string) ( $rule['action'] ?? '' ) : '';
				$pattern = is_array( $rule ) ? trim( (string) ( $rule['pattern'] ?? '' ) ) : '';
				if ( '' !== $pattern && in_array( $action, array( Settings::DENY, Settings::REQUIRE_APPROVAL ), true ) ) {
					$rules[] = array(
						'pattern' => $pattern,
						'action'  => $action,
					);
				}
			}

			if ( $rules ) {
				$clean[ $key ] = array(
					'label'       => (string) $preset['label'],
					'description' => (string) ( $preset['description'] ?? '' ),
					'rules'       => $rules,
				);
			}
		}

		return $clean;
	}

	/**
	 * Saves a preset's rules for one application password.
	 *
	 * @param string $uuid   Application password UUID.
	 * @param string $preset Preset key.
	 * @return array[]|\WP_Error The rules saved, or an error for a preset that does not exist.
	 */
	public function apply( string $uuid, string $preset ) {
		$presets = self::all();
		if ( '' === $uuid || ! isset( $presets[ $preset ] ) ) {
			return new \WP_Error( 'axle_agent_approvals_unknown_preset', __( 'That preset does not exist.', 'axle-agent-approvals' ), array( 'status' => 400 ) );
		}

		$saved = array();
		foreach ( $presets[ $preset ]['rules'] as $rule ) {
			$added = $this->settings->add_rule(
				array(
					'scope'   => 'agent',
					'subject' => $uuid,
					'pattern' => $rule['pattern'],
					'action'  => $rule['action'],
				)
			);
			if ( $added ) {
				$saved[] = $added;
			}
		}

		/**
		 * Fires after a preset's rules were saved for an application password.
		 *
		 * @param string $uuid   Application password UUID.
		 * @param string $preset Preset key.
		 * @param array  $rules  The rules saved.
		 */
		do_action( 'axle_agent_approvals_preset_applied', $uuid, $preset, $saved );

		return $saved;
	}

	/**
	 * Removes the rules of one application password.
	 *
	 * @param string $uuid Application password UUID.
	 * @return int Rules removed.
	 */
	public function forget( string $uuid ): int {
		if ( '' === $uuid ) {
			return 0;
		}

		$rules = $this->settings->rules();
		$kept  = array_values(
			array_filter(
				$rules,
				static function ( array $rule ) use ( $uuid ): bool {
					return ! ( 'agent' === $rule['scope'] && ( $uuid === $rule['subject'] || 'app:' . $uuid === $rule['subject'] ) );
				}
			)
		);

		$removed = count( $rules ) - count( $kept );
		if ( $removed ) {
			$this->settings->save_rules( $kept );

			/**
			 * Fires after the rules of a revoked application password were removed.
			 *
			 * @param string $uuid    Application password UUID.
			 * @param int    $removed How many rules were removed.
			 */
			do_action( 'axle_agent_approvals_preset_forgotten', $uuid, $removed );
		}

		return $removed;
	}

	/**
	 * The field under "New Application Password Name" on the profile screen.
	 */
	public function render_field(): void {
		$presets = self::all();
		if ( ! $presets ) {
			return;
		}

		echo '<div class="form-field axle-agent-approvals-preset">';
		printf( '<label for="%1$s">%2$s</label>', esc_attr( self::HANDLE ), esc_html__( 'What may this agent do?', 'axle-agent-approvals' ) );
		printf( '<select id="%1$s" name="%2$s" aria-describedby="%1$s-desc">', esc_attr( self::HANDLE ), esc_attr( self::PARAM ) );
		echo '<option value="">' . esc_html__( 'Whatever the site policy says', 'axle-agent-approvals' ) . '</option>';
		foreach ( $presets as $key => $preset ) {
			printf( '<option value="%1$s">%2$s</option>', esc_attr( $key ), esc_html( $preset['label'] ) );
		}
		echo '</select>';
		printf(
			'<p class="description" id="%1$s-desc">%2$s</p>',
			esc_attr( self::HANDLE ),
			esc_html__( 'A choice here adds rules for this password only, on Tools > AI Agents > Policies. They go when the password is revoked.', 'axle-agent-approvals' )
		);
		echo '</div>';
	}

	/**
	 * Loads the script that sends the choice along with the create request.
	 *
	 * @param string $hook Admin page.
	 */
	public function enqueue( $hook ): void {
		if ( ! in_array( $hook, array( 'profile.php', 'user-edit.php' ), true ) || ! self::all() ) {
			return;
		}

		wp_enqueue_script( self::HANDLE, plugins_url( 'assets/app-password-preset.js', PLUGIN_FILE ), array( 'jquery', 'application-passwords' ), VERSION, true );
	}

	/**
	 * Applies the chosen preset to a password that was just created.
	 *
	 * @param array            $item     The application password, with its uuid.
	 * @param \WP_REST_Request $request  The request.
	 * @param bool             $creating Whether it was created, not updated.
	 */
	public function after_insert( array $item, \WP_REST_Request $request, bool $creating ): void {
		if ( ! $creating ) {
			return;
		}

		$preset = sanitize_key( (string) $request->get_param( self::PARAM ) );
		if ( '' !== $preset ) {
			$this->apply( (string) ( $item['uuid'] ?? '' ), $preset );
		}
	}

	/**
	 * Removes the rules of a revoked password.
	 *
	 * @param int   $user_id The user.
	 * @param array $item    The application password.
	 */
	public function after_delete( int $user_id, array $item ): void {
		$this->forget( (string) ( $item['uuid'] ?? '' ) );
	}
}
