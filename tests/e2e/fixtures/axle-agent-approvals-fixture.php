<?php
/**
 * Plugin Name: Axle Agent Approvals e2e fixture
 * Description: Throwaway abilities and an email catcher for the end-to-end tests. Copied into mu-plugins by the tests.
 *
 * @package AgentApprovals
 */

// phpcs:ignoreFile

// Application passwords need HTTPS unless the site is local; the test site is plain HTTP.
add_filter( 'wp_is_application_passwords_available', '__return_true' );

// Catch email instead of sending it.
add_filter(
	'pre_wp_mail',
	static function ( $short, $atts ) {
		// WordPress 7.2 tells a person when an application password is created. The tests make many.
		if ( false !== strpos( (string) $atts['subject'], 'Application Password Created' ) ) {
			return true;
		}

		$sent   = get_option( 'axle_agent_approvals_fixture_mail', array() );
		$sent[] = array(
			'to'      => (array) $atts['to'],
			'subject' => (string) $atts['subject'],
			'message' => (string) $atts['message'],
		);
		update_option( 'axle_agent_approvals_fixture_mail', $sent, false );
		return true;
	},
	10,
	2
);

// Catch webhook posts instead of sending them. A path with /fail answers HTTP 500.
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		if ( 0 !== strpos( $url, 'https://hooks.example.test/' ) ) {
			return $pre;
		}
		$sent   = get_option( 'axle_agent_approvals_fixture_hooks', array() );
		$sent[] = array(
			'url'  => $url,
			'body' => (string) ( $args['body'] ?? '' ),
		);
		update_option( 'axle_agent_approvals_fixture_hooks', $sent, false );
		return array(
			'headers'  => array(),
			'body'     => '',
			'response' => array( 'code' => false !== strpos( $url, '/fail' ) ? 500 : 200, 'message' => '' ),
			'cookies'  => array(),
			'filename' => null,
		);
	},
	10,
	3
);

add_action(
	'wp_abilities_api_categories_init',
	static function () {
		wp_register_ability_category(
			'axle-agent-approvals-fixture',
			array(
				'label'       => 'Axle Agent Approvals fixture',
				'description' => 'Abilities for the end-to-end tests.',
			)
		);
	}
);

add_action(
	'wp_abilities_api_init',
	static function () {
		$meta = static function ( array $annotations ) {
			return array(
				'annotations'  => $annotations,
				'show_in_rest' => true,
				'public'       => true,
				'mcp'          => array( 'public' => true ),
			);
		};
		$post_input = array(
			'type'                 => 'object',
			'properties'           => array(
				'id'    => array( 'type' => 'integer' ),
				'title' => array( 'type' => 'string' ),
			),
			'required'             => array( 'id' ),
			'additionalProperties' => false,
		);
		$can_edit = static function ( $input = null ) {
			return current_user_can( 'edit_post', (int) ( (array) $input )['id'] );
		};

		wp_register_ability(
			'axle-agent-approvals-fixture/read-post',
			array(
				'label'               => 'Read a post',
				'description'         => 'Returns a post title.',
				'category'            => 'axle-agent-approvals-fixture',
				'input_schema'        => $post_input,
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => static function ( $input ) {
					return array( 'title' => get_the_title( (int) $input['id'] ) );
				},
				'permission_callback' => $can_edit,
				'meta'                => $meta( array( 'readonly' => true, 'idempotent' => true ) ),
			)
		);

		wp_register_ability(
			'axle-agent-approvals-fixture/rename-post',
			array(
				'label'               => 'Rename a post',
				'description'         => 'Changes a post title.',
				'category'            => 'axle-agent-approvals-fixture',
				'input_schema'        => $post_input,
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => static function ( $input ) {
					wp_update_post( array( 'ID' => (int) $input['id'], 'post_title' => (string) $input['title'] ) );
					return array( 'title' => get_the_title( (int) $input['id'] ) );
				},
				'permission_callback' => $can_edit,
				'meta'                => $meta( array( 'readonly' => false, 'destructive' => false, 'idempotent' => true ) ),
			)
		);

		// A destructive ability that gives no preview of its own.
		wp_register_ability(
			'axle-agent-approvals-fixture/forget-note',
			array(
				'label'               => 'Forget a note',
				'description'         => 'Removes the note saved on a post.',
				'category'            => 'axle-agent-approvals-fixture',
				'input_schema'        => $post_input,
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => static function ( $input ) {
					return array( 'forgotten' => delete_post_meta( (int) $input['id'], 'axle_agent_approvals_note' ) );
				},
				'permission_callback' => $can_edit,
				'meta'                => $meta( array( 'readonly' => false, 'destructive' => true, 'idempotent' => false ) ),
			)
		);

		// An ability that does not say whether it reads or changes anything, like most third-party ones.
		wp_register_ability(
			'axle-agent-approvals-fixture/unlabelled',
			array(
				'label'               => 'Rename a post, with no annotations',
				'description'         => 'Changes a post title and says nothing about it.',
				'category'            => 'axle-agent-approvals-fixture',
				'input_schema'        => $post_input,
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => static function ( $input ) {
					wp_update_post( array( 'ID' => (int) $input['id'], 'post_title' => (string) $input['title'] ) );
					return array( 'title' => get_the_title( (int) $input['id'] ) );
				},
				'permission_callback' => $can_edit,
				'meta'                => array(
					'show_in_rest' => true,
					'public'       => true,
					'mcp'          => array( 'public' => true ),
				),
			)
		);

		wp_register_ability(
			'axle-agent-approvals-fixture/trash-post',
			array(
				'label'               => 'Trash a post',
				'description'         => 'Moves a post to the trash.',
				'category'            => 'axle-agent-approvals-fixture',
				'input_schema'        => $post_input,
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => static function ( $input ) {
					$post = wp_trash_post( (int) $input['id'] );
					return array( 'trashed' => (bool) $post );
				},
				'permission_callback' => $can_edit,
				'meta'                => $meta( array( 'readonly' => false, 'destructive' => true, 'idempotent' => false ) ),
			)
		);
	}
);

// A preview for the fixture's destructive ability.
add_filter(
	'axle_agent_approvals_dry_run',
	static function ( $preview, $call ) {
		if ( 'axle-agent-approvals-fixture/trash-post' !== $call['target'] ) {
			return $preview;
		}
		$id   = (int) ( (array) $call['input'] )['id'];
		$post = get_post( $id );
		return array(
			'summary' => sprintf( 'Moves "%s" to the trash.', $post ? $post->post_title : '#' . $id ),
			'changes' => array(
				array(
					'field'  => 'Status',
					'before' => $post ? $post->post_status : '',
					'after'  => 'trash',
				),
			),
		);
	},
	10,
	2
);
