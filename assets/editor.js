/**
 * Agent changes, in the editor.
 *
 * When an agent changed the post, the Document sidebar gets a panel that says
 * who and when, shows what changed, and offers "Undo this change" (this post
 * only). When a request is held on the post, approvers see it with Approve and
 * Reject. The server decides what a person may see: the REST routes answer 403
 * for a post they cannot edit, and then nothing is drawn at all.
 *
 * JS hooks (wp.hooks):
 *
 * - filter axleAgentApprovals.editorPanelTitle ( title ): the panel's heading.
 * - action axleAgentApprovals.changeUndone ( postId, action ): a change was undone.
 * - action axleAgentApprovals.requestDecided ( requestId, decision ): a request was approved or rejected.
 */
( function ( wp ) {
	'use strict';

	if ( ! wp || ! wp.plugins || ! wp.element || ! wp.data || ! wp.apiFetch ) {
		return;
	}

	const el = wp.element.createElement;
	const Fragment = wp.element.Fragment;
	const useState = wp.element.useState;
	const useEffect = wp.element.useEffect;
	const __ = wp.i18n.__;
	const sprintf = wp.i18n.sprintf;
	const components = wp.components;
	const Button = components.Button;
	const Spinner = components.Spinner;
	const Panel = ( wp.editor && wp.editor.PluginDocumentSettingPanel ) || ( wp.editPost && wp.editPost.PluginDocumentSettingPanel );
	const config = window.axleAgentApprovalsEditor || {};

	if ( ! Panel || ! config.ajaxUrl || ! config.actions ) {
		return;
	}

	/** Posts to one of the panel's wp-admin actions, with the panel's nonce. */
	function call( action, fields ) {
		const body = new window.FormData();
		body.append( 'action', config.actions[ action ] );
		body.append( '_ajax_nonce', config.nonce || '' );
		Object.keys( fields ).forEach( function ( key ) {
			body.append( key, String( fields[ key ] ) );
		} );

		return wp.apiFetch( { url: config.ajaxUrl, method: 'POST', body: body } );
	}

	function speak( text ) {
		if ( wp.a11y && wp.a11y.speak ) {
			wp.a11y.speak( text, 'polite' );
		}
	}

	/** One field's before and after, each side labelled for people who cannot see the colours. */
	function Diff( props ) {
		return el(
			'div',
			{ className: 'axle-agent-approvals-editor-diff' },
			el( 'strong', { className: 'axle-agent-approvals-editor-diff__field' }, props.field ),
			el(
				'div',
				{ className: 'axle-agent-approvals-editor-diff__side axle-agent-approvals-editor-diff__side--before' },
				el( 'span', { className: 'axle-agent-approvals-editor-diff__label' }, __( 'Before', 'axle-agent-approvals' ) ),
				el( 'div', { className: 'axle-agent-approvals-editor-diff__text', dir: 'auto' }, props.before || __( '(empty)', 'axle-agent-approvals' ) )
			),
			el(
				'div',
				{ className: 'axle-agent-approvals-editor-diff__side axle-agent-approvals-editor-diff__side--after' },
				el( 'span', { className: 'axle-agent-approvals-editor-diff__label' }, __( 'After', 'axle-agent-approvals' ) ),
				el( 'div', { className: 'axle-agent-approvals-editor-diff__text', dir: 'auto' }, props.after || __( '(empty)', 'axle-agent-approvals' ) )
			)
		);
	}

	function Fields( props ) {
		return el(
			'div',
			{ className: 'axle-agent-approvals-editor-fields' },
			props.fields.map( function ( f, i ) {
				return el( Diff, { key: i, field: f.field, before: f.before, after: f.after } );
			} )
		);
	}

	function errorText( error ) {
		return ( error && error.message ) || __( 'That did not work.', 'axle-agent-approvals' );
	}

	/** The latest change by an agent, with View changes and Undo. */
	function Change( props ) {
		const change = props.change;
		const dirty = props.dirty;
		const view = useState( false );
		const confirm = useState( false );
		const busy = useState( false );
		const error = useState( '' );
		const stale = useState( false );

		function undo( force ) {
			busy[ 1 ]( true );
			error[ 1 ]( '' );
			call( 'undo', { post_id: props.postId, log_id: change.log_id, force: force ? 1 : 0 } ).then(
				function ( result ) {
					busy[ 1 ]( false );
					confirm[ 1 ]( false );
					speak( __( 'The change was undone. Reload the editor to see the post as it is now.', 'axle-agent-approvals' ) );
					if ( wp.hooks ) {
						wp.hooks.doAction( 'axleAgentApprovals.changeUndone', props.postId, result.action );
					}
					props.onDone( true );
				},
				function ( e ) {
					busy[ 1 ]( false );
					if ( e && 'axle_agent_approvals_edited_since' === e.code ) {
						stale[ 1 ]( true );
						return;
					}
					error[ 1 ]( errorText( e ) );
					speak( errorText( e ) );
				}
			);
		}

		const heading = 'created' === change.action
			/* translators: 1: agent name, 2: time such as "2 hours ago". */
			? sprintf( __( '%1$s created this post %2$s.', 'axle-agent-approvals' ), change.agent, change.ago )
			/* translators: 1: agent name, 2: time such as "2 hours ago". */
			: sprintf( __( '%1$s changed this %2$s.', 'axle-agent-approvals' ), change.agent, change.ago );

		if ( change.undone ) {
			return el(
				'div',
				{ className: 'axle-agent-approvals-editor-change' },
				/* translators: 1: agent name, 2: time such as "2 hours ago". */
				el( 'p', null, sprintf( __( 'The change by %1$s was undone %2$s. Reload the editor if it still shows the old version.', 'axle-agent-approvals' ), change.agent, change.undone_ago ) )
			);
		}

		return el(
			'div',
			{ className: 'axle-agent-approvals-editor-change' },
			el( 'p', { className: 'axle-agent-approvals-editor-change__line' }, heading ),
			change.edited_since || stale[ 0 ]
				? el(
					'div',
					{ className: 'axle-agent-approvals-editor-warning', role: 'note' },
					__( 'Somebody saved this post after the agent changed it. Undoing now would also remove their changes. What the post is now stays in its revisions.', 'axle-agent-approvals' )
				)
				: null,
			change.fields.length || 'created' === change.action
				? el(
					'div',
					null,
					el(
						Button,
						{
							variant: 'link',
							'aria-expanded': view[ 0 ],
							onClick: function () {
								view[ 1 ]( ! view[ 0 ] );
							},
						},
						view[ 0 ] ? __( 'Hide changes', 'axle-agent-approvals' ) : __( 'View changes', 'axle-agent-approvals' )
					),
					view[ 0 ]
						? 'created' === change.action
							? el( 'p', { className: 'axle-agent-approvals-editor-note' }, __( 'The agent created this post. Undo moves it to the trash.', 'axle-agent-approvals' ) )
							: el( Fields, { fields: change.fields } )
						: null
				)
				: null,
			change.note ? el( 'p', { className: 'axle-agent-approvals-editor-note' }, change.note ) : null,
			error[ 0 ] ? el( 'p', { className: 'axle-agent-approvals-editor-error', role: 'alert' }, error[ 0 ] ) : null,
			change.can_undo
				? el(
					'div',
					{ className: 'axle-agent-approvals-editor-actions' },
					dirty
						? el( 'p', { className: 'axle-agent-approvals-editor-note' }, __( 'Save your changes first. Undoing while the editor holds unsaved edits would let the next save bring the agent’s version back.', 'axle-agent-approvals' ) )
						: null,
					confirm[ 0 ] || stale[ 0 ] || change.edited_since
						? el(
							'div',
							{ className: 'axle-agent-approvals-editor-confirm', role: 'group', 'aria-label': __( 'Confirm undo', 'axle-agent-approvals' ) },
							el( 'p', null, 'created' === change.action
								? __( 'Move this post to the trash?', 'axle-agent-approvals' )
								: __( 'Put the title, content, excerpt and status of this post back as they were before the agent changed it? Custom fields, categories, tags and the featured image stay as they are.', 'axle-agent-approvals' ) ),
							el(
								Button,
								{
									variant: 'primary',
									isDestructive: true,
									isBusy: busy[ 0 ],
									disabled: busy[ 0 ] || dirty,
									onClick: function () {
										undo( change.edited_since || stale[ 0 ] );
									},
								},
								change.edited_since || stale[ 0 ] ? __( 'Undo anyway', 'axle-agent-approvals' ) : __( 'Undo this change', 'axle-agent-approvals' )
							),
							el(
								Button,
								{
									variant: 'tertiary',
									disabled: busy[ 0 ],
									onClick: function () {
										confirm[ 1 ]( false );
										stale[ 1 ]( false );
									},
								},
								__( 'Cancel', 'axle-agent-approvals' )
							)
						)
						: el(
							Button,
							{
								variant: 'secondary',
								disabled: dirty,
								onClick: function () {
									confirm[ 1 ]( true );
								},
							},
							__( 'Undo this change', 'axle-agent-approvals' )
						)
				)
				: null
		);
	}

	/** A request held on this post, with Approve and Reject. */
	function Held( props ) {
		const request = props.request;
		const dirty = props.dirty;
		const mode = useState( '' );
		const reason = useState( '' );
		const busy = useState( false );
		const error = useState( '' );

		function decide( decision ) {
			busy[ 1 ]( true );
			error[ 1 ]( '' );
			call( 'decide', { request_id: request.id, decision: decision, reason: reason[ 0 ] } ).then(
				function ( result ) {
					busy[ 1 ]( false );
					mode[ 1 ]( '' );
					speak( 'approve' === decision ? __( 'Approved. The call ran. Reload the editor to see the change.', 'axle-agent-approvals' ) : __( 'Rejected. The agent will see your reason.', 'axle-agent-approvals' ) );
					if ( wp.hooks ) {
						wp.hooks.doAction( 'axleAgentApprovals.requestDecided', request.id, decision );
					}
					props.onDone( 'approve' === decision, result );
				},
				function ( e ) {
					busy[ 1 ]( false );
					error[ 1 ]( errorText( e ) );
					speak( errorText( e ) );
				}
			);
		}

		return el(
			'div',
			{ className: 'axle-agent-approvals-editor-held' },
			/* translators: 1: agent name, 2: time such as "2 hours ago". */
			el( 'p', { className: 'axle-agent-approvals-editor-change__line' }, sprintf( __( '%1$s asked to change this post %2$s. It waits for approval.', 'axle-agent-approvals' ), request.agent, request.ago ) ),
			request.summary ? el( 'p', null, request.summary ) : null,
			request.fields.length ? el( Fields, { fields: request.fields } ) : null,
			el( 'p', null, el( 'a', { href: request.url }, __( 'Open the full request', 'axle-agent-approvals' ) ) ),
			error[ 0 ] ? el( 'p', { className: 'axle-agent-approvals-editor-error', role: 'alert' }, error[ 0 ] ) : null,
			dirty
				? el( 'p', { className: 'axle-agent-approvals-editor-note' }, __( 'Save your changes first. Approving changes this post, and the next save would overwrite it.', 'axle-agent-approvals' ) )
				: null,
			'approve' === mode[ 0 ]
				? el(
					'div',
					{ className: 'axle-agent-approvals-editor-confirm', role: 'group', 'aria-label': __( 'Confirm approval', 'axle-agent-approvals' ) },
					el( 'p', null, __( 'Approving runs the call now, as the user the agent signed in as. It cannot be undone from here.', 'axle-agent-approvals' ) ),
					el( Button, { variant: 'primary', isBusy: busy[ 0 ], disabled: busy[ 0 ] || dirty, onClick: function () { decide( 'approve' ); } }, __( 'Approve and run', 'axle-agent-approvals' ) ),
					el( Button, { variant: 'tertiary', disabled: busy[ 0 ], onClick: function () { mode[ 1 ]( '' ); } }, __( 'Cancel', 'axle-agent-approvals' ) )
				)
				: 'reject' === mode[ 0 ]
					? el(
						'div',
						{ className: 'axle-agent-approvals-editor-confirm', role: 'group', 'aria-label': __( 'Confirm rejection', 'axle-agent-approvals' ) },
						el( 'label', { htmlFor: 'axle-agent-approvals-editor-reason-' + request.id }, __( 'Reason, shown to the agent', 'axle-agent-approvals' ) ),
						el( 'textarea', {
							id: 'axle-agent-approvals-editor-reason-' + request.id,
							className: 'components-textarea-control__input',
							rows: 3,
							value: reason[ 0 ],
							onChange: function ( e ) {
								reason[ 1 ]( e.target.value );
							},
						} ),
						el( Button, { variant: 'primary', isDestructive: true, isBusy: busy[ 0 ], disabled: busy[ 0 ], onClick: function () { decide( 'reject' ); } }, __( 'Reject this call', 'axle-agent-approvals' ) ),
						el( Button, { variant: 'tertiary', disabled: busy[ 0 ], onClick: function () { mode[ 1 ]( '' ); } }, __( 'Cancel', 'axle-agent-approvals' ) )
					)
					: el(
						'div',
						{ className: 'axle-agent-approvals-editor-actions' },
						el( Button, { variant: 'primary', disabled: dirty, onClick: function () { mode[ 1 ]( 'approve' ); } }, __( 'Approve', 'axle-agent-approvals' ) ),
						el( Button, { variant: 'secondary', isDestructive: true, onClick: function () { mode[ 1 ]( 'reject' ); } }, __( 'Reject', 'axle-agent-approvals' ) )
					)
		);
	}

	function AgentChangesPanel() {
		const postId = wp.data.useSelect( function ( select ) {
			return select( 'core/editor' ).getCurrentPostId();
		}, [] );
		const dirty = wp.data.useSelect( function ( select ) {
			return select( 'core/editor' ).isEditedPostDirty();
		}, [] );
		const state = useState( null );
		const reload = useState( false );

		function load() {
			if ( ! postId ) {
				return;
			}
			call( 'state', { post_id: postId } ).then(
				function ( data ) {
					state[ 1 ]( data );
				},
				function () {
					// Not allowed, or no longer there: nothing is shown.
					state[ 1 ]( { change: null, requests: [] } );
				}
			);
		}

		useEffect( load, [ postId ] );

		// A panel starts closed, whatever initialOpen says: open it once when there is something to read.
		const hasNews = !! ( state[ 0 ] && ( state[ 0 ].change || state[ 0 ].requests.length ) );
		useEffect(
			function () {
				if ( ! hasNews ) {
					return;
				}
				const editor = wp.data.select( 'core/editor' );
				const name = 'axle-agent-approvals/axle-agent-approvals';
				if ( editor && editor.isEditorPanelOpened && ! editor.isEditorPanelOpened( name ) ) {
					wp.data.dispatch( 'core/editor' ).toggleEditorPanelOpened( name );
				}
			},
			[ hasNews ]
		);

		// Say it once, where people look first: a notice above the content.
		useEffect(
			function () {
				if ( ! state[ 0 ] || ! wp.data.dispatch( 'core/notices' ) ) {
					return;
				}
				const notices = wp.data.dispatch( 'core/notices' );
				const change = state[ 0 ].change;
				if ( change && ! change.undone ) {
					notices.createNotice(
						'info',
						'created' === change.action
							/* translators: 1: agent name, 2: time such as "2 hours ago". */
							? sprintf( __( '%1$s created this post %2$s.', 'axle-agent-approvals' ), change.agent, change.ago )
							/* translators: 1: agent name, 2: time such as "2 hours ago". */
							: sprintf( __( '%1$s changed this %2$s.', 'axle-agent-approvals' ), change.agent, change.ago ),
						{
							id: 'axle-agent-approvals-change',
							isDismissible: true,
							actions: [
								{
									label: __( 'View changes', 'axle-agent-approvals' ),
									onClick: function () {
										const post = wp.data.dispatch( 'core/edit-post' );
										if ( post && post.openGeneralSidebar ) {
											post.openGeneralSidebar( 'edit-post/document' );
										}
									},
								},
							],
						}
					);
				}
				if ( state[ 0 ].requests.length ) {
					notices.createNotice(
						'warning',
						__( 'A request to change this post is waiting for approval.', 'axle-agent-approvals' ),
						{
							id: 'axle-agent-approvals-held',
							isDismissible: true,
							actions: [
								{
									label: __( 'Review it', 'axle-agent-approvals' ),
									onClick: function () {
										const post = wp.data.dispatch( 'core/edit-post' );
										if ( post && post.openGeneralSidebar ) {
											post.openGeneralSidebar( 'edit-post/document' );
										}
									},
								},
							],
						}
					);
				}
			},
			[ state[ 0 ] && state[ 0 ].change && state[ 0 ].change.log_id, state[ 0 ] && state[ 0 ].requests.length ]
		);

		if ( ! state[ 0 ] || ( ! state[ 0 ].change && ! state[ 0 ].requests.length ) ) {
			return null;
		}

		const title = wp.hooks ? wp.hooks.applyFilters( 'axleAgentApprovals.editorPanelTitle', __( 'Agent changes', 'axle-agent-approvals' ) ) : __( 'Agent changes', 'axle-agent-approvals' );

		return el(
			Panel,
			{ name: 'axle-agent-approvals', title: title, className: 'axle-agent-approvals-editor-panel', initialOpen: true },
			state[ 0 ].requests.map( function ( request ) {
				return el( Held, {
					key: request.id,
					request: request,
					dirty: dirty,
					onDone: function ( approved ) {
						if ( approved ) {
							reload[ 1 ]( true );
						}
						load();
					},
				} );
			} ),
			state[ 0 ].change
				? el( Change, {
					postId: postId,
					change: state[ 0 ].change,
					dirty: dirty,
					onDone: function () {
						reload[ 1 ]( true );
						load();
					},
				} )
				: null,
			reload[ 0 ]
				? el(
					'p',
					{ className: 'axle-agent-approvals-editor-reload' },
					el(
						Button,
						{
							variant: 'secondary',
							onClick: function () {
								window.location.reload();
							},
						},
						__( 'Reload the editor', 'axle-agent-approvals' )
					)
				)
				: null
		);
	}

	wp.plugins.registerPlugin( 'axle-agent-approvals', { render: AgentChangesPanel } );
}( window.wp ) );
