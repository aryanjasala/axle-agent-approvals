# Reference

Axle Agent Approvals governs agents. It holds, refuses and logs the calls agents make through abilities and the REST API, and it adds no way in of its own: it registers no REST routes, and one read-only ability, described under Deciding a call. Approving, rejecting, rolling back and changing policies happen in wp-admin, by a signed-in person with the capability and a nonce, or with WP-CLI on the server.

## Agent calls

A call counts as an agent's when it carries a sign of an agent:

- it comes in on a REST route under `/mcp/`, where the MCP adapter and other MCP servers live, or it is any MCP adapter tool call, which covers `wp mcp-adapter serve` over STDIO
- it is a REST request signed in with an application password, the Abilities REST API (`/wp-abilities/v1/...`) included

A person in a browser, signed in with the login cookie and a REST nonce, is not an agent, even when a screen runs a destructive ability through the Abilities REST API. Everything else, such as a person saving a post in wp-admin or code calling an ability from PHP, passes straight through and is not logged. `axle_agent_approvals_is_agent_request` changes that, for example to hold cookie calls to the Abilities API as well:

```php
add_filter( 'axle_agent_approvals_is_agent_request', function ( $is_agent, array $signals ) {
	return $is_agent || 0 === strpos( $signals['route'], '/wp-abilities/v1/' );
}, 10, 2 );
```

Each agent has an **identity**: `app:<uuid>` for an application password, so each one is its own agent, or `user:<id>` without one. The label is the application password's name, or the user's login. MCP calls over HTTP also carry their MCP session.

## Agent connections

**Tools > AI Agents > Policies** lists each way an agent can reach the site, as **Covered**, **Partly covered** or **Not covered**, with the reason and the last call seen.

| Connection | Coverage |
| --- | --- |
| MCP adapter | Covered. Its tools run abilities, and each one is checked |
| Application passwords | Covered |
| AI Engine's MCP server | Covered. Each tool is checked by name |
| Royal MCP | Covered. Each tool is checked by name |
| Another route that looks like an MCP server | Under `/mcp/`, partly covered in the same way. Elsewhere, not covered yet |

A route looks like an MCP server when its last part is `mcp`, `sse` or `messages`, or its namespace contains `mcp`. The list of those is worked out on this screen, in Site Health and in WP-CLI, and kept for an hour.

While a connection in use is not fully covered, Site Health recommends a look and names it. `wp axle-agent-approvals connections` prints the same list and exits with code 1. It is not offered as an ability, because that would tell agents which connections are not covered.

## Tools of AI Engine and Royal MCP

Each tool call on these two servers is a call of its own, with the target `<server>:<tool>`, such as `ai-engine:wp_delete_post` or `royal-mcp:wp_get_posts`. Rules, the pause, the rate limit, the log, suggestions and the policy try-out treat it like any other call. `ai-engine:*` matches every AI Engine tool.

The kind comes from what the server says about the tool: its read-only and destructive hints. A tool that says neither is a write. Tools that run SQL, write files or change options, plugins, themes or users are destructive. `axle_agent_approvals_tool_kind` changes it.

A tool that only runs an ability or a REST route is checked as that ability or route, so one request makes one log row. A person using AI Engine's screens in wp-admin is not an agent and is not held. When this site's policy holds or refuses a call, AI Engine does not also ask its own question.

**Approving.** For most AI Engine tools the call runs as soon as it is approved, as the user the server signed in. For Royal MCP, for AI Engine's `mcp_list_changes` and `mcp_undo_change`, and for a call that carried a file, the request shows **Approved, waiting for the agent**: the agent sends the same call with the same arguments, and it is let through once, within 15 minutes. The approval is bound to the user, the tool and the arguments. The pause stops it too. The bytes of a file are never stored, only its size and hash.

A tool call cannot be previewed, rehearsed or approved in part. The approver reads what the agent sent. A rollback undoes what WordPress recorded as changed, not what a server's own tools keep elsewhere.

If a newer version of either plugin runs a tool without asking first, its connection shows as **Not covered** until the version changes.

A check that fails refuses a write and lets a read through, and says so in the PHP error log.

## Deciding a call

| Kind | What counts | Default |
| --- | --- | --- |
| Read-only | Abilities with the `readonly` annotation, REST `GET`, `HEAD` and `OPTIONS` | Allow and log |
| Write | Other abilities, REST `POST`, `PUT` and `PATCH` | Allow and log |
| Destructive | Abilities with the `destructive` annotation, REST `DELETE` | Hold for approval |

The policy engine decides each call in this order:

1. While agents are **paused**, every write is refused with HTTP 423.
2. Over the **rate limit** (60 calls a minute per agent by default, refused calls not counted), HTTP 429 with a `Retry-After` header: the seconds until the oldest counted call leaves the one-minute window.
3. A REST call that would deactivate, delete or update Axle Agent Approvals itself (`/wp/v2/plugins/axle-agent-approvals/axle-agent-approvals`) waits for approval, whatever the rules say, so an agent cannot switch off what governs it.
4. The first matching **rule** of the most specific scope: the agent (application password), then its user, then its role, then every agent.
5. The **default** for the kind of call.

`axle_agent_approvals_policy` then has the last word on every call, except that it cannot let a write through while agents are paused.

A call another plugin refuses before Axle Agent Approvals sees it, such as a write Axle Read-Only Mode stops during a freeze, is still logged, as **refused** with the other plugin's error code. So is an allowed call that another plugin refuses from inside with one of the codes in `axle_agent_approvals_refusal_codes`.

### Rules

A rule has a scope (`agent`, `user`, `role` or `default` for every agent), a subject (the application password UUID, a user ID, login or email, or a role), a pattern and an action (`allow`, `deny` or `require_approval`).

Patterns match the ability name or the REST route. `*` matches anything, slashes included, and `?` one character. A pattern can start with HTTP methods, which then only match REST calls with that method:

| Pattern | Matches |
| --- | --- |
| `my-plugin/*` | every ability of my-plugin |
| `core/get-*` | core's read abilities |
| `/wp/v2/users*` | every users route |
| `DELETE /wp/v2/*` | deletes through the core REST API |
| `POST\|PUT /wp/v2/pages/*` | page edits |

Rules are saved under **Tools > AI Agents > Policies** or with `wp axle-agent-approvals add-rule`, and can be added in code with `axle_agent_approvals_rules`.

### One password per purpose

When you create an application password on your profile, **What may this agent do?** offers a preset: **Reader** (every write refused), **Content editor** (changes to users, plugins, themes and settings refused, every other write waits for approval) and **Shop only** (writes to `/wp/v2/` refused, deletes under `/wc/` wait). The choice adds rules of the agent scope for that password's UUID, shown on the Policies tab, and they are removed when the password is revoked. The same choice is the `axle_agent_approvals_preset` parameter of the REST request that creates a password, so scripts can send it too, and `wp axle-agent-approvals apply-preset <uuid> <preset>` adds it to a password that exists.

Presets only deny or hold, never allow, so one can never loosen the site's policy. They match REST routes and abilities run over REST by method and route; an ability run through MCP has no HTTP method, so a preset that matches on a method does not reach it. Add rules by ability name for those. A password with rules of its own cannot sign in over XML-RPC, whatever the XML-RPC setting says.

### XML-RPC

XML-RPC calls do not go through the policy, so they cannot be held, logged one by one or paused. Every application password is therefore refused at XML-RPC sign-in, on new and existing sites. Older apps that sign in over XML-RPC with an application password, such as some mobile and desktop publishing apps, stop working.

To let them in again, tick **Allow application passwords without rules of their own over XML-RPC** under **Tools > AI Agents > Policies**, or run `wp axle-agent-approvals settings --allow-xmlrpc=on`. Their XML-RPC calls are then not held, logged or paused, and Site Health says the setting is on. A password with a preset, or with its own deny or approval rules, stays refused. `axle_agent_approvals_allow_xmlrpc` has the last word in both cases. Signing in over XML-RPC with the account password is not affected.

A refused sign-in is logged as **denied**, with the user, the application password's name and no password, at most once an hour for each application password (`axle_agent_approvals_xmlrpc_log_interval`). The client is told why (`axle_agent_approvals_xmlrpc_message`).

### Abilities and REST routes

On WordPress 7.1 and later, abilities are checked in the `wp_pre_execute_ability` filter, before they run. Held calls are only queued when the ability's own input and permission checks would pass, so nothing waits that could never run. On 6.9 and 7.0, which have no such filter, a wrapper around each ability's execute callback checks it, after core's checks. `WP_Filter_Sentinel`, which arrived with the filter, tells the two apart. A REST call is held the same way only when the route's own permission check would let the agent make it: otherwise it is not queued, nobody is emailed, and the agent gets the route's own 401 or 403. A route that does not exist is not held either.

REST requests outside the Abilities API are checked in `rest_pre_dispatch`. The Abilities API, the routes of the servers the MCP adapter registered and `/batch/v1` are left to the ability check and to each request inside the batch.

On any other server under `/mcp/`, the messages that set up a session or list what it offers are not checked. A tool call is checked once the server has signed the caller in, as one write on its route, and a held one answers as a tool error that carries the request number.

Abilities that only run other abilities, such as the MCP adapter's `mcp-adapter/execute-ability`, are not checked or logged themselves. The ability they run is, as an MCP call.

## Held requests

A held call is stored with its full input and a dry-run preview, and the agent gets:

```json
{
  "code": "axle_agent_approvals_pending",
  "message": "This call needs approval from a person before it runs. It was saved as request #12. ...",
  "data": { "status": 202, "request_id": 12 }
}
```

Through MCP only the message gets through, so it names the request. The agent does not need to send the call again: if a person approves it, it runs then.

Approvers (the `axle_agent_approvals_approve` capability, given to administrators on activation) get an email, a count in the toolbar and on the menu, and the request with its preview under **Tools > AI Agents**. See [Telling approvers](#telling-approvers).

A site is never left without an approver. If something takes `axle_agent_approvals_approve` off every role, such as a role clean-up tool, anyone with `manage_options` approves until a role has it again (`axle_agent_approvals_fallback_capability`). People who manage options see a notice on **Tools > AI Agents** with a **Give it back to Administrator** button, Site Health reports it as critical, and `wp axle-agent-approvals restore-capability` does the same from the command line.

- **Approve and run** runs the call right away as the user the agent signed in as: the current user is switched for the call and back after. Abilities run through the Abilities API again, so their checks still apply. REST calls are sent again with `rest_do_request()`. The request becomes `executed`, or `failed` with the error, and stores the result.
- **Run in rehearsal** runs the call for real as the agent's user, with its database writes inside a transaction that is always rolled back, and shows what it did: the tables and how many rows it inserted, updated and deleted, the settings and posts it wrote, and the web requests and emails it tried to send. The request stays waiting. See [Rehearsal](#rehearsal).
- **Approve in part**: when the preview lists more than one field that comes from its own input key (REST writes to posts, terms, users, settings and plugins, and abilities whose preview gives a `key`; an ability whose preview names fewer than two keys lists its top-level input fields instead), each field has an **Allow** box. Untick the ones to leave out and the call runs with the rest. The fields left out are removed from the input, the call must still pass its own input check without them (otherwise nothing runs), the request's reason says `Approved without: ...`, and the whole of what was asked stays in the stored input. Nothing ticked is an error, not an approval of everything. In WP-CLI, `approve <id> --only=title,excerpt`.
- **Telling the agent**: on WordPress 6.9 and later, the read-only ability `axle-agent-approvals/get-decision` takes `request_id` and returns `status`, `reason` and `left_out` (the input keys that did not run). Only the agent that made the request can read it, and the held message names the ability.
- **Reject** stores your reason, which the agent sees.
- A request nobody decides **expires** after a day.

Once a request is decided, its input is stored with secrets removed.

If the site's salts change while a request waits, its input can no longer be opened. It cannot be approved (the person is told why) and can only be rejected or left to expire. Without libsodium the input is stored as before.

A call that carries a file (a multipart upload, or a raw body with a `Content-Disposition` header, as `POST /wp/v2/media` takes it) is never held: a file cannot wait in the queue. When a rule would hold it, the agent gets a 422 with `axle_agent_approvals_upload_not_held`, nothing is changed, and the call is logged as refused. Add a rule that allows the agent to upload, or upload it in wp-admin.

Requests are decided only on the Requests tab, in the editor panel (both wp-admin, with the login cookie and a nonce) and with WP-CLI. There is no ability or REST route for it, and the editor panel's actions also refuse any caller signed in with an application password or coming through MCP, so an agent cannot approve its own request, or another agent's.

### Dry-run previews

The preview shows a summary and each field before and after, computed without saving anything. Built in for REST writes to:

- posts, pages and any post type in the REST API: title, content, excerpt, status, slug, author, parent, order, comments, date, password (masked), featured image and terms. Trash or permanent delete for `DELETE`
- terms: name, slug, description, parent, and how many posts use a term being deleted
- users: name, email, URL, roles and a password change (never shown). Deletes and who gets the content
- settings (`/wp/v2/settings`)
- plugins: activate, deactivate or delete

Statuses and roles show by their names, such as "Published" and "Administrator".

An ability without a preview of its own shows its label and what it says it does, such as `Runs "Reset to theme": Removes Site Editor changes to a template part.`, next to the input (`axle_agent_approvals_ability_preview`). Abilities supply a real preview through `axle_agent_approvals_dry_run`:

```php
add_filter( 'axle_agent_approvals_dry_run', function ( $preview, array $call ) {
	if ( 'my-shop/refund-order' !== $call['target'] ) {
		return $preview;
	}
	$order = wc_get_order( (int) $call['input']['order_id'] );
	return array(
		'summary' => sprintf( 'Refunds %s to %s.', $order->get_formatted_order_total(), $order->get_billing_email() ),
		'changes' => array(
			array( 'field' => 'Status', 'before' => $order->get_status(), 'after' => 'refunded' ),
		),
	);
}, 10, 2 );
```

## Rehearsal

A preview says what a call claims to do. **Run in rehearsal** (or `wp axle-agent-approvals rehearse <id>`) runs it. The approver needs the same rights as for approving, the request has to be waiting, and a confirm step says what a rehearsal cannot stop.

- The database writes run inside a transaction that is rolled back whatever the call does, also when it fails or ends the request. Statements that would end it (`COMMIT`, `SET autocommit`, `START TRANSACTION`) or change the schema (`CREATE`, `ALTER`, `DROP`, `TRUNCATE`) are swapped for a harmless one and counted in the report.
- It only runs when every table of the site is InnoDB. Otherwise the button says why it is not offered, and the request can only be approved or rejected.
- Web requests made with the WordPress HTTP API are blocked and listed by method and host, and `wp_mail()` is blocked and counted.
- The object cache is flushed afterwards, so it holds nothing from the rehearsal. The AUTO_INCREMENT counters of the tables move on, and the log row of the rehearsed call is rolled back with the rest.
- A REST call that installs, changes or deletes plugins, themes or media files is never rehearsed, because a rollback cannot bring files back. File changes made through WordPress (`WP_Filesystem`, uploads and sideloads, `wp_upload_bits()`, the image editor, `.htaccess` rewrites and `wp_delete_file()`) are refused and listed. A file a call writes or deletes with plain PHP cannot be caught: that change really happens and is not listed. Other databases and network calls that do not use WordPress are not stopped either. The screen and the report say so every time.
- One rehearsal runs at a time. The report is kept for ten minutes and is not stored in the database.

## Telling approvers

When a call is held, approvers hear about it by email and, if you set one, by webhook. A message holds the agent, the call, the dry-run summary with secrets removed, when the request expires and a link. The link opens the request in wp-admin. You sign in if you are not, read the preview and confirm. Nothing is approved from a message.

- **Bursts.** The first request after a quiet spell goes out at once. Requests that arrive within the group time (5 minutes by default) of the last message wait and go out together as one email per approver and one webhook message. Requests decided in the meantime are left out. `0` sends each one at once.
- **Reminders.** The hourly clean-up reminds approvers once about each request that expires within 4 hours. A request waits a day by default. The setting is in hours; `0` turns reminders off. A lead longer than half the waiting time counts as half of it.
- **Per person.** On their own profile, each approver turns off the email, the reminder and the count in the toolbar. `wp axle-agent-approvals notify-user <user>` does the same. Agents cannot change them.
- **Who is told.** Only approvers who could open what the call touches, as in [Approver rights](#approver-rights). The webhook has no person, so it shows details only for objects the user who saved it could open. For other requests it carries the request ID and the link. Nobody who is not an approver is told anything.
- **Webhook.** Set the address on **Tools > AI Agents > Policies**, pick JSON or Slack, and use **Save and send a test**. The address must be `http` or `https`, and WordPress refuses private network addresses. The last result shows next to the field, and Site Health warns while the webhook fails. Email is not affected when it does.

The JSON body:

```json
{
  "event": "requests_held",
  "site": "Example",
  "site_url": "https://example.com",
  "queue": "https://example.com/wp-admin/tools.php?page=axle-agent-approvals&tab=requests",
  "count": 1,
  "requests": [
    {
      "id": 12,
      "agent": "Shop assistant (maria)",
      "kind": "destructive",
      "review_url": "https://example.com/wp-admin/tools.php?page=axle-agent-approvals&tab=requests&request=12",
      "expires_at": "2026-11-14T10:00:00+00:00",
      "method": "DELETE",
      "target": "/wp/v2/posts/42",
      "summary": "Moves the Post \"Spring sale\" to the trash.",
      "changes": [ { "field": "Status", "before": "publish", "after": "trash" } ]
    }
  ]
}
```

`event` is `requests_expiring` for a reminder. The Slack format sends `text` and `blocks` that Slack and the services that copy its format accept. `changes` has at most 5 entries, each value cut at 120 characters, and values of secret-looking fields are `[redacted]`.

## Sessions and rollback

Calls of one agent with no gap longer than 30 minutes form a session (`axle_agent_approvals_session_gap`). MCP calls over HTTP are grouped by their MCP session instead. An approved call belongs to the session of the call it came from.

While an agent call runs, every post it changes is recorded against the call:

- before a post is updated or trashed, its current state is saved as a revision (the same revision WordPress would compare against) and that revision's ID is recorded, with the status. Post types without revisions get a copy of the title, content and excerpt
- posts it creates are recorded
- posts it deletes permanently are recorded as not reversible. Menu items are the exception: their fields, custom fields and menu are kept, so a deleted one can be created again
- the value of each setting, custom field and term list it is about to change is recorded first, with secret-looking values, values too large to keep and objects left out (see `axle_agent_approvals_change_value_limit`)

**Roll back session** first shows the plan, then restores each edited post to the revision saved before the agent's first change in the session, with its old status, and moves posts the agent created to the trash. Changed menu items get their title, description, place in the menu and link settings back, and deleted ones are created again with the same ID, as long as the menu still exists. This needs `edit_theme_options`. A deleted menu as a whole does not come back. Anything else the session wrote is listed as "not reversible here", with a link to Activity Log with Undo when it is active. A session is read in pages of 5000 calls, up to 50000. A longer one cannot be rolled back from the screen or WP-CLI, so nothing is restored in part and reported as done; narrow it with `--since` or raise the limit with `axle_agent_approvals_rollback_limit`. A post a person saved after the agent did is flagged in the plan and left alone unless ticked ("Roll back anyway", or `--include-edited` in WP-CLI); ticking it keeps their version as a revision, and a session with such a post left over stays open. The plan also lists each recorded setting, custom field and term list with its old value before anything moves, and flags one a person changed again since, which is left alone unless ticked. Putting a value back keeps the agent's version, so **Put the agent's version back** (or `wp axle-agent-approvals rollback-undo <session>`) undoes the rollback of those values. Rolled back calls are marked, so a second rollback does nothing.

## Agent changes in the editor

Open a post in the block editor after an agent changed it, and the Document sidebar has an **Agent changes** panel, with a notice above the content:

- **Who and when**: "Content assistant (maria) changed this 2 hours ago", or "created this post".
- **View changes**: each field the agent changed, title, content, excerpt and status, with the side before and the side after.
- **Undo this change**: puts this post back as it was just before the agent's latest call, or moves a post the agent created to the trash. It does not touch the agent's other posts; **Rollback** on the Sessions tab still undoes a whole session. What the post is now stays in its revisions first, so the undo can be undone.
- **A save in between**: when a person saved the post after the agent, the panel says so, and the button is **Undo anyway**. Nothing is undone without that second click. The same refusal comes from WP-CLI (`--force` overrides it).
- **Unsaved edits**: the buttons wait until you saved, since the next save would otherwise bring the agent's version back.
- **A held request on this post**: approvers see what it would change, with **Approve** (confirmed in place) and **Reject** (with a reason the agent sees). Approving changes the post, so the panel asks you to reload the editor afterwards.

Who sees what is decided by the server for each post. The panel talks to three wp-admin actions (`admin-ajax.php` with `axle_agent_approvals_editor_state`, `axle_agent_approvals_editor_undo` and `axle_agent_approvals_editor_decide`), which need the login cookie and the panel's nonce. They answer 403, with no data, for a person who cannot edit the post, so the panel never shows a change or a held request on an object its viewer cannot edit. Held requests need the approver capability too, and only those the person may review (`edit_post` of the object) are listed. Undo needs `edit_post`, or `delete_post` for a post the agent created, and `axle_agent_approvals_can_undo_change` changes that. Application passwords and MCP can never undo or decide.

The index behind it is the `{prefix}axle_agent_approvals_posts` table, written when a call is logged, so a post finds its calls without reading the whole log.

### Waiting counts

The toolbar item, the menu bubble, the tab title and the Requests tab count only the waiting requests the signed-in person may open and decide. An approver who cannot edit a draft does not count the request that touches it, and sees no title for it. The count is cached per person until a request changes, over the newest 500 waiting requests (`axle_agent_approvals_count_scan_limit`). Only the columns the access check needs are read, a route's permission check runs once per request for the whole queue, and a site with no persistent object cache keeps the number in a short transient (`axle_agent_approvals_count_cache_ttl`). WP-CLI, which has no signed-in person, shows the whole queue.

### Revoked credentials

An approved call runs as the user the agent signed in as, so it is refused, and the request expires, when the application password it was made with was revoked meanwhile, or the user is gone. The check runs when you approve, and again right before the call runs. Rejecting is always possible. If Axle Sessions is active, a report of a sign-in that was not theirs (`axle_sessions_not_me_reported`), or a sign-out everywhere (`axle_sessions_user_signed_out_everywhere`), expires the waiting requests that person's application passwords made, since their credentials may be in other hands. `axle_agent_approvals_expire_on_session_report` turns that off.

## Hooks

| Hook | Type | Use |
| --- | --- | --- |
| `axle_agent_approvals_is_agent_request` | filter | `( bool $is_agent, array $signals )`. Whether a call is an agent's. `$signals`: `user_id`, `app_password` (`uuid`, `name`, `user_id`, or null), `route`, `method`, `mcp_session`, `mcp` |
| `axle_agent_approvals_identity` | filter | `( array $identity, array $signals )`. `key` (max 191 characters), `label`, `user_id`, `via`, `session`. A result without a key is ignored |
| `axle_agent_approvals_agent_routes` | filter | `( array $routes )`. REST route prefix => label of the routes that make a call an agent call, whoever signs in. Default `/mcp/` |
| `axle_agent_approvals_policy` | filter | `( array $decision, array $call, array $identity )`. The final decision: `action` (`allow`, `deny`, `require_approval`), `reason`, `rule`. Invalid actions are ignored, and a pause still refuses writes |
| `axle_agent_approvals_default_rules` | filter | `( array $defaults )`. Action per kind: `readonly`, `write`, `destructive`. Invalid values keep the setting |
| `axle_agent_approvals_credential_presets` | filter | `( array $presets )`. The presets offered when an application password is created: `label`, `description` and `rules` (`pattern`, `action`). Only `deny` and `require_approval` are kept. Default reader, drafts and shop |
| `axle_agent_approvals_allow_xmlrpc` | filter | `( bool $allow, array $item, WP_User $user )`. Whether an application password may sign in over XML-RPC, where calls are not held, logged or paused and no rules are applied. Default true only when the XML-RPC setting is on and the password has no preset, deny or approval rules |
| `axle_agent_approvals_xmlrpc_message` | filter | `( string $message, array $item, bool $scoped )`. What an XML-RPC client is told when its application password is refused. An empty value keeps the default |
| `axle_agent_approvals_xmlrpc_log_interval` | filter | `( int $seconds )`. How long one application password's refused sign-ins count as one log entry. Default 3600, 60 to 86400 |
| `axle_agent_approvals_rules` | filter | `( array[] $rules )`. Add rules in code: `scope`, `subject`, `pattern`, `action`. Invalid rules are dropped |
| `axle_agent_approvals_simulation_days` | filter | `( int $days )`. Days of history a simulation replays. Default 30, 1 to 365 |
| `axle_agent_approvals_simulation_max_calls` | filter | `( int $calls )`. Most logged calls one replay reads, the newest kept. Default 20000, 100 to 200000 |
| `axle_agent_approvals_simulation_examples` | filter | `( int $examples )`. Example calls kept per agent and kind of change. Default 3, 0 to 10 |
| `axle_agent_approvals_simulation_seconds` | filter | `( int $seconds )`. Seconds a replay may run before it stops with a partial result. Default 20 |
| `axle_agent_approvals_policy_simulated` | action | `( array $result, array $policies, int $days )`. After a replay. Nothing was changed |
| `axle_agent_approvals_suggestion_threshold` | filter | `( int $times )`. Approvals, with no rejection, before an allow rule is suggested. Default 5, at least 2 |
| `axle_agent_approvals_suggestions_limit` | filter | `( int $limit )`. Suggestions shown at once. Default 3 |
| `axle_agent_approvals_suggestions` | filter | `( array[] $suggestions )`. The suggested rules: `key`, `identity`, `agent`, `pattern`, `approved`, `rule` |
| `axle_agent_approvals_suggestion_accepted` | action | `( array $rule, array $suggestion, int $user_id )`. Someone accepted a suggested rule |
| `axle_agent_approvals_suggestion_dismissed` | action | `( string $key, int $user_id )`. Someone hid a suggestion |
| `axle_agent_approvals_can_review_request` | filter | `( bool $allowed, array $request, int $user_id )`. Whether a user may see what a request touches and decide it |
| `axle_agent_approvals_show_admin_bar` | filter | `( bool $show )`. Whether approvers see the waiting count in the admin bar. Default true. The site's "Show the number of waiting calls in the toolbar" setting and each approver's own choice turn it off too |
| `axle_agent_approvals_mcp_adapter_active` | filter | `( bool $active )`. Whether the MCP adapter counts as active, for the Get started card. Default true when its main class is loaded |
| `axle_agent_approvals_evidence` | filter | `( array $payload, string $session )`. The evidence file before it is signed |
| `axle_agent_approvals_evidence_key` | filter | `( string $key )`. The key evidence is signed with. Default derived from the authentication salt |
| `axle_agent_approvals_evidence_exported` | action | `( string $session, int $calls )`. After an evidence file was made |
| `axle_agent_approvals_approver_capability` | filter | `( string $capability )`. Who may approve, reject, roll back and see the log. Default `axle_agent_approvals_approve` |
| `axle_agent_approvals_approver_roles` | filter | `( string[] $roles )`. Roles given the approver capability on activation and by the "Give it back" button. Default `administrator` |
| `axle_agent_approvals_fallback_capability` | filter | `( string $capability )`. Who approves while no role has the approver capability. Default `manage_options`. An empty value keeps the default |
| `axle_agent_approvals_remove_capability_on_deactivate` | filter | `( bool $remove )`. Whether deactivating takes the approver capability off every role. Default true. Activating gives it back |
| `axle_agent_approvals_no_approver_message` | filter | `( string $message )`. The notice on Tools > AI Agents while no role has the approver capability |
| `axle_agent_approvals_settings_capability` | filter | `( string $capability )`. Who may change policies and pause agents. Default `manage_options` |
| `axle_agent_approvals_rate_limit` | filter | `( int $per_minute, string $identity )`. 0 turns it off. Default from the setting, 60 |
| `axle_agent_approvals_request_ttl` | filter | `( int $seconds )`. How long a held call waits. Default one day, 60 seconds to 30 days |
| `axle_agent_approvals_redact_keys` | filter | `( string[] $keys )`. Key names whose values are hidden everywhere, matched as a word of the key: key, secret, token, password, pass, auth, bearer, credential, private, signature, salt, api, cookie, session, nonce and more |
| `axle_agent_approvals_redact_patterns` | filter | `( string[] $patterns )`. Regular expressions of values hidden wherever they appear. Default bearer and basic tokens, prefixed API keys and JWTs; application passwords and long random strings are always hidden |
| `axle_agent_approvals_preview_settings` | filter | `( string[] $options )`. Settings whose values a preview shows. Default the core settings of Settings > General, Writing and Reading |
| `axle_agent_approvals_approval_caps` | filter | `( array[]\|null $caps, array $request )`. The capabilities an approver needs to decide a call, each a capability and its arguments. Null applies the strictest rule |
| `axle_agent_approvals_hold_self_changes` | filter | `( bool $hold, array $call )`. Whether an agent's REST call that would deactivate, delete or update this plugin waits for a person. Default true. Never applies to people in wp-admin |
| `axle_agent_approvals_count_cache_ttl` | filter | `( int $seconds )`. How long a person's waiting count is kept between page loads on a site with no persistent object cache. Default 60, 0 to 3600 |
| `axle_agent_approvals_payload_limit` | filter | `( int $bytes, string $context )`. Most bytes stored per `input`, `result` (16384) or `dry_run` (65536). Bigger values become a marked preview |
| `axle_agent_approvals_input_key` | filter | `( string $secret )`. The secret the input of held requests is sealed with. Default derived from the secure-auth salt. Changing it makes waiting requests unreadable |
| `axle_agent_approvals_rollback_limit` | filter | `( int $rows )`. Most calls one rollback reads, in pages of 5000. A longer session is not rolled back in part. Default 50000, 100 to 500000 |
| `axle_agent_approvals_cleanup_budget` | filter | `( int $seconds )`. How long one clean-up may spend deleting old rows, 1000 at a time. Default 20, 1 to 300 |
| `axle_agent_approvals_retention_days` | filter | `( int $days )`. Days log entries and decided requests are kept. Default 30 |
| `axle_agent_approvals_starter_rules` | filter | `( array[] $rules )`. The rules a site starts with, which hold plugin, theme, user, application password and settings changes. Saved once, only on a site with no rules. Return an empty array to start with none |
| `axle_agent_approvals_dry_run` | filter | `( array\|null $preview, array $call )`. Your own preview: `summary`, `changes` (`field`, `before`, `after`, and optionally `key`, the input key it comes from, which lets an approver allow that field alone), optional `object` (`type`, `id`, `label`, `url`) |
| `axle_agent_approvals_ability_preview` | filter | `( array $preview, string $name, mixed $input )`. The preview of an ability without its own: `supported` (false) and `summary` from the ability's label and description |
| `axle_agent_approvals_notify_recipients` | filter | `( string[] $emails, array $request, string $kind )`. Who gets the email about a held call or a reminder (`held` or `reminder`). Default every approver who could open the call's object and has not turned the email off, at most 50 |
| `axle_agent_approvals_notification_email` | filter | `( array\|false $email, array $request, array $requests, string $kind )`. `to`, `subject`, `message`, `headers`. False skips it. `$requests` holds every request in the email, more than one for a burst |
| `axle_agent_approvals_batch_window` | filter | `( int $seconds )`. How long a burst of held requests is grouped into one message. Default from the setting, 5 minutes. 0 to 1 hour |
| `axle_agent_approvals_reminder_lead` | filter | `( int $seconds )`. How long before a request expires approvers are reminded. Default from the setting, 4 hours. 0 turns it off |
| `axle_agent_approvals_webhook_url` | filter | `( string $url )`. The webhook address, for example from a constant |
| `axle_agent_approvals_webhook_payload` | filter | `( array $payload, array $requests, string $kind )`. The body before it is sent as JSON. `$kind` is `held` or `reminder` |
| `axle_agent_approvals_webhook_args` | filter | `( array $args, string $kind )`. The `wp_safe_remote_post()` arguments, for a header such as a token |
| `axle_agent_approvals_default_preferences` | filter | `( array $defaults )`. What `email`, `reminder` and `notice` (the count in the toolbar) are for a person who has not chosen. Default all true |
| `axle_agent_approvals_notification_queued` | action | `( array $request, int $window )`. A held request waits for the next message because one just went out |
| `axle_agent_approvals_approvers_notified` | action | `( array $requests, string $kind, bool $sent )`. After approvers were told, by email or webhook |
| `axle_agent_approvals_reminder_sent` | action | `( array $requests )`. After approvers were reminded about requests that expire soon |
| `axle_agent_approvals_webhook_sent` | action | `( bool $ok, array $requests, string $kind )`. After a webhook message was sent, and whether the receiver accepted it |
| `axle_agent_approvals_preferences_saved` | action | `( int $user_id, array $new, array $old )`. A person changed their notification settings |
| `axle_agent_approvals_pending_message` | filter | `( string $message, int $id, array $call )`. What the agent reads when its call is held. Keep the request ID in it |
| `axle_agent_approvals_denied_message` | filter | `( string $message, array $call, array $decision )`. What the agent reads when its call is refused by a rule, the pause or the rate limit |
| `axle_agent_approvals_session_gap` | filter | `( int $seconds )`. Quiet time that starts a new session. Default 1800 |
| `axle_agent_approvals_list_per_page` | filter | `( int $per_page )`. Rows per page on the screens. Default 30 |
| `axle_agent_approvals_menu_title` | filter | `( string $title )`. The menu label under Tools. Default "AI Agents", short enough to fit on one line with the count. An empty value keeps the default |
| `axle_agent_approvals_via_labels` | filter | `( array $labels )`. How a call came in, as shown on the screens: `app-password` => "Application password", `mcp` => "MCP", `custom` => "Custom code" |
| `axle_agent_approvals_result_labels` | filter | `( array $labels )`. Result codes in words on the Activity tab, such as `axle_agent_approvals_pending` => "Waiting for approval". Other codes show as they are |
| `axle_agent_approvals_refusal_codes` | filter | `( string[] $codes )`. Error codes that mean another plugin refused an allowed call from inside it, so it is logged as refused. Default `site_read_only_mode` |
| `axle_agent_approvals_dispatch_abilities` | filter | `( string[] $abilities )`. Abilities that only run other abilities. Default `mcp-adapter/execute-ability` |
| `axle_agent_approvals_connections` | filter | `( array $connections )`. The connections listed, each with `id`, `label`, `active`, `coverage` (`full`, `partial` or `none`), `reason` and `last_seen`. Any other coverage counts as `none` |
| `axle_agent_approvals_tool_servers` | filter | `( ToolServer[] $servers )`. The MCP servers of other plugins whose tools are checked one by one. Default AI Engine and Royal MCP |
| `axle_agent_approvals_tool_kind` | filter | `( string $kind, string $server, string $tool, array $input )`. `readonly`, `write` or `destructive` |
| `axle_agent_approvals_pass_minutes` | filter | `( int $minutes )`. How long an approval waits for the agent to send the call again. Default 15, 1 to 60 |
| `axle_agent_approvals_pass_used` | action | `( array $request )`. An agent sent an approved call again and it was let through |
| `axle_agent_approvals_uncovered_connection_found` | action | `( array $connection )`. A connection that is not fully covered showed up for the first time |
| `axle_agent_approvals_passthrough_routes` | filter | `( string[] $routes )`. REST routes the REST check leaves to what runs inside them. Default the routes of the MCP adapter's servers, the MCP routes of AI Engine and Royal MCP, AI Engine's upload route when it is installed, `/wp-abilities/v1/` and `/batch/v1` |
| `axle_agent_approvals_rehearsal_enabled` | filter | `( bool $enabled )`. Return false to turn rehearsing off. Default true |
| `axle_agent_approvals_rehearsal_unsafe` | filter | `( bool $unsafe, array $request )`. Whether a held request is kept out of rehearsal because it changes files. Default true for REST calls to plugins, themes and media |
| `axle_agent_approvals_rehearsal_report` | filter | `( array $report, array $request )`. The report before it is shown |
| `axle_agent_approvals_untracked_options` | filter | `( string[] $options )`. Settings whose changes sessions do not record; `*` ends a prefix. Default WordPress housekeeping options, the active plugins and the active theme |
| `axle_agent_approvals_untracked_meta` | filter | `( string[] $keys )`. Custom fields whose changes sessions do not record. Default the edit lock and the trash bookkeeping |
| `axle_agent_approvals_change_value_limit` | filter | `( int $bytes )`. Most bytes of one setting, custom field or term list a session keeps. Default 16384, 512 to 1048576 |
| `axle_agent_approvals_change_data_limit` | filter | `( int $count )`. Most settings, custom fields and term lists one call records. Default 100, 1 to 1000 |
| `axle_agent_approvals_untracked_post_types` | filter | `( string[] $types )`. Post types sessions do not record. Default `revision`, `customize_changeset`, `oembed_cache`, `user_request` |
| `axle_agent_approvals_client_ip` | filter | `( string $ip )`. The IP address stored with each call. Return an empty string to store none |
| `axle_agent_approvals_undo_url` | filter | `( string $url )`. Where to undo changes a rollback cannot. Default Activity Log with Undo's screen when it is active |
| `axle_agent_approvals_call_logged` | action | `( array $row )`. An agent call was written to the log |
| `axle_agent_approvals_call_denied` | action | `( array $call, array $identity, array $decision )`. A call was refused by a rule, the pause or the rate limit |
| `axle_agent_approvals_call_refused` | action | `( array $call, array $identity, WP_Error $error )`. Another plugin refused an agent call before it ran, such as Axle Read-Only Mode during a freeze |
| `axle_agent_approvals_request_held` | action | `( array $request, array $call, array $decision )`. A call was held for approval |
| `axle_agent_approvals_request_rehearsed` | action | `( array $request, array $report )`. A held request was rehearsed and rolled back. `$report`: `status`, `code`, `result`, `tables`, `options`, `posts`, `http`, `mail`, `files`, `neutralised`, `duration_ms`, `notes` |
| `axle_agent_approvals_preset_applied` | action | `( string $uuid, string $preset, array $rules )`. A preset's rules were saved for an application password |
| `axle_agent_approvals_preset_forgotten` | action | `( string $uuid, int $removed )`. The rules of a revoked application password were removed |
| `axle_agent_approvals_xmlrpc_refused` | action | `( array $item, WP_User $user )`. An XML-RPC sign-in with an application password was refused |
| `axle_agent_approvals_request_partly_approved` | action | `( array $request, int $approver_id, string[] $left_out )`. A request was approved in part, before it runs with the allowed fields only. `$request['input']` is what will run |
| `axle_agent_approvals_request_approved` | action | `( array $request, int $approver_id )`. Before an approved call runs |
| `axle_agent_approvals_request_rejected` | action | `( array $request, int $approver_id, string $reason )`. A held call was rejected |
| `axle_agent_approvals_request_executed` | action | `( array $request, mixed $result )`. An approved call ran. `status` is `executed` or `failed` |
| `axle_agent_approvals_request_expired` | action | `( array $request, string $reason )`. A held call expired. `$reason` is empty when it only waited too long, and says why when a revoked application password or a session report ended it |
| `axle_agent_approvals_requests_expired_for_user` | action | `( int $user_id, int $expired, string $source )`. A report from Axle Sessions (`not_me` or `signed_out_everywhere`) expired requests |
| `axle_agent_approvals_expire_on_session_report` | filter | `( bool $expire, int $user_id, string $source )`. Whether a Axle Sessions report expires the requests the person's application passwords hold. Default true |
| `axle_agent_approvals_count_scan_limit` | filter | `( int $limit )`. How many of the newest waiting requests are checked when counting what a person may decide. Default 500, 10 to 5000 |
| `axle_agent_approvals_editor_panel` | filter | `( bool $show, WP_Post $post )`. Whether the editor shows the Agent changes panel for a post. Default true. It is only ever offered to people who can edit the post |
| `axle_agent_approvals_can_undo_change` | filter | `( bool $can, int $post_id, int $user_id )`. Whether a person may undo an agent's change to a post. Default: whoever may edit the post, or delete it when the agent created it |
| `axle_agent_approvals_edited_since_slack` | filter | `( int $seconds )`. How long after a call was logged a save still counts as the call's own. Default 5 |
| `axle_agent_approvals_editor_clip` | filter | `( int $length )`. Characters of a field the panel shows on each side. Default 1500, 100 to 20000 |
| `axle_agent_approvals_change_undone` | action | `( int $post_id, int $log_id, int $user_id, string $action )`. One change was undone from the editor, WP-CLI or the ability. `$action` is `restored` or `trashed`; `$user_id` is 0 for WP-CLI |
| `axle_agent_approvals_paused` | action | `( int $user_id )`. Agent writes were paused |
| `axle_agent_approvals_resumed` | action | `( int $user_id )`. Agent writes were allowed again |
| `axle_agent_approvals_session_rolled_back` | action | `( string $scope, array $result, array $plan )`. A session (or an agent's calls since a time) was rolled back. `$result`: `restored`, `trashed`, `failed`, `skipped`, `denied`, `edited` (left alone because a person saved the post since), `values` (settings, custom fields and term lists put back) |
| `axle_agent_approvals_session_rollback_undone` | action | `( string $scope, array $result )`. The settings, custom fields and term lists a rollback put back were set to the agent's version again. `$result`: `restored`, `failed`, `denied` |
| `axle_agent_approvals_settings_saved` | action | `( array $settings, array $old )`. The settings changed |
| `axle_agent_approvals_rules_saved` | action | `( array[] $rules, array[] $old )`. The saved rules changed |
| `axle_agent_approvals_starter_rules_added` | action | `( array[] $rules )`. The starter rules were saved on a site that had no rules |
| `axle_agent_approvals_cleaned_up` | action | `( array $result )`. After the hourly clean-up: `expired`, `log`, `requests` |
| `axle_agent_approvals_capability_restored` | action | `( string[] $roles, int $user_id )`. The approver capability was given back, from the notice on Tools > AI Agents or WP-CLI |
| `axle_agent_approvals_capability_removed` | action | `( string[] $roles )`. Deactivating took the approver capability off these roles |
| `axle_agent_approvals_works_with` | filter | `( array $pair )`. The "Works well with Axle Sessions" line above the footer: `name`, `url` and `text`, where `%s` becomes the linked name. It is hidden once that plugin is active. Return an empty array to hide it always |
| `axle_agent_approvals_before_footer` | action | Fires above the footer of the plugin's own screens |

`$call` is `source` (`ability` or `rest`), `target` (the ability name or REST route), `method`, `kind` (`readonly`, `write`, `destructive`) and `input`.

### JavaScript hooks

The screen's script reads these through `wp.hooks` on each use, so scripts loaded later can add them.

| Hook | Type | Use |
| --- | --- | --- |
| `axleAgentApprovals.confirmMessage` | filter | `( message, action, button )`. The question before approve, reject, rollback or pause. Return an empty string to skip it |
| `axleAgentApprovals.confirmed` | action | `( action, button )`. The person confirmed |
| `axleAgentApprovals.ruleAdded` | action | `( row )`. A row was added to the rules table |
| `axleAgentApprovals.editorPanelTitle` | filter | `( title )`. The heading of the editor panel |
| `axleAgentApprovals.changeUndone` | action | `( postId, action )`. A change was undone in the editor |
| `axleAgentApprovals.requestDecided` | action | `( requestId, decision )`. A request was approved or rejected in the editor |

### Examples

```php
// Hold every write by agents of contributors and authors, not just deletes.
add_filter( 'axle_agent_approvals_policy', function ( $decision, $call, $identity ) {
	$user = get_userdata( $identity['user_id'] );
	if ( $user && array_intersect( array( 'contributor', 'author' ), $user->roles ) && 'readonly' !== $call['kind'] && 'allow' === $decision['action'] ) {
		$decision['action'] = 'require_approval';
		$decision['reason'] = 'junior_role';
	}
	return $decision;
}, 10, 3 );

// Send held calls to a Slack channel as well.
add_action( 'axle_agent_approvals_request_held', function ( $request ) {
	wp_remote_post( MY_SLACK_WEBHOOK, array( 'body' => wp_json_encode( array( 'text' => sprintf( 'Agent request #%d: %s %s', $request['id'], $request['method'], $request['target'] ) ) ) ) );
} );

// Night shift: no agent writes between 22:00 and 06:00 site time.
add_filter( 'axle_agent_approvals_default_rules', function ( $defaults ) {
	$hour = (int) wp_date( 'G' );
	if ( $hour >= 22 || $hour < 6 ) {
		$defaults['write'] = 'require_approval';
	}
	return $defaults;
} );
```

## WP-CLI

```sh
wp axle-agent-approvals pending [--format=<format>]
wp axle-agent-approvals show <id> [--format=json|yaml]
wp axle-agent-approvals approve <id> [--only=<keys>]         # runs it as the agent's user; --only allows just those input keys
wp axle-agent-approvals rehearse <id> [--format=yaml|json]   # run it in a rolled-back transaction and print what it did
wp axle-agent-approvals reject <id> [--reason=<reason>]
wp axle-agent-approvals log [--identity=<agent>] [--status=allowed|denied|held|executed|failed|refused] [--session=<session>] [--limit=<n>] [--format=<format>]
wp axle-agent-approvals sessions [--identity=<agent>] [--format=<format>]
wp axle-agent-approvals rollback <agent> [--since=<when>] [--session=<session>] [--include-edited] [--dry-run] [--yes]
wp axle-agent-approvals rollback-undo <session> [--yes]             # put the agent's version of settings, fields and terms back
wp axle-agent-approvals post-changes <post_id> [--format=json|yaml]   # the latest agent change to one post
wp axle-agent-approvals undo-change <post_id> [--force] [--yes]       # undo it for this post only
wp axle-agent-approvals pause
wp axle-agent-approvals resume
wp axle-agent-approvals status [--format=<format>]
wp axle-agent-approvals connections [--format=<format>]          # exit 1 when one is not covered
wp axle-agent-approvals presets [--format=<format>]
wp axle-agent-approvals apply-preset <uuid> <preset>
wp axle-agent-approvals rules [--format=<format>]
wp axle-agent-approvals add-rule <pattern> <allow|deny|require_approval> [--scope=default|agent|user|role] [--subject=<subject>]
wp axle-agent-approvals delete-rule <id>
wp axle-agent-approvals simulate [--policy=<file>] [--without-rule=<id>] [--days=<n>] [--format=<format>]   # try a draft on past calls, saves nothing
wp axle-agent-approvals evidence <session> > evidence.json   # signed JSON evidence for a session, on standard output
wp axle-agent-approvals verify-evidence <file>               # check the signature
wp axle-agent-approvals settings [--rate-limit=<n>] [--retention-days=<n>] [--email=on|off] [--notice=on|off] [--webhook-url=<url>] [--webhook-format=json|slack] [--batch-minutes=<n>] [--reminder-hours=<n>] [--allow-xmlrpc=on|off] [--readonly=<action>] [--write=<action>] [--destructive=<action>] [--unknown=<action>]
wp axle-agent-approvals notify-test                       # send a test message to the webhook
wp axle-agent-approvals notify-user <user> [--email=on|off] [--reminder=on|off] [--notice=on|off] [--format=<format>]
wp axle-agent-approvals remind                            # remind about requests close to expiring now
wp axle-agent-approvals cleanup                           # expire overdue requests and purge old log rows now
wp axle-agent-approvals restore-capability                # give the approver capability back to Administrator
```

`--notice` turns the count of waiting requests in the toolbar on or off.

`<agent>` is an application password UUID, `app:<uuid>`, `user:<id>` or a user login. `--since` takes anything `strtotime()` reads, such as `"2 hours ago"`, and defaults to the start of the agent's latest session.

## Trying a policy

On the **Policies** tab, **Try this policy** replays the calls in the audit log (30 days by default, at most 20,000 calls, the newest if there are more) against the rules, defaults and rate limit as they are in the form, and against the policies live today. It shows per agent how many calls would be allowed, held for approval, refused or rate limited, which of them change ("14 calls that ran would have waited for approval") and example calls behind each change. Nothing is saved and no call is run. The form keeps the draft, so **Save policies** saves exactly what was tried.

The replay calls `Policy::resolve()`, the same function live calls use. The rate limit is counted over the replayed calls, one minute at a time. The replay leaves out the pause, and anything the `axle_agent_approvals_policy` filter decides in code. Rules defined in code with `axle_agent_approvals_rules` stay in the draft. Calls that ran after approval, calls another plugin refused and this plugin's own abilities are not replayed.

```sh
wp axle-agent-approvals simulate --policy=tighter.json --days=14
wp axle-agent-approvals simulate --without-rule=3fa9c1d2 --format=json
```

The policy file is JSON with `rules`, `defaults` and `rate_limit`. Anything left out keeps its live value. The same replay is **Try this policy** on the Policies tab, for people who may change policies.

### Suggested rules

When the same agent's same kind of call (an ability name, or a REST method and route with ID segments turned into `*`) has been approved 5 times in the last 30 days and never rejected, and it still waits for approval, the **Requests** tab suggests an allow rule for that agent. The card shows the replay of the rule over the same days. **Always allow it** adds the rule as the first rule and shows an **Undo** link. **Not now** hides the suggestion for you. Suggestions are only shown to people who may change policies, and nothing is applied by itself.

## Approver rights

The approver capability opens the queue. Deciding a request, and seeing its preview, input or result, also needs the capabilities for what the call would do, because an approved call runs as the agent's user. `Review::caps()` holds the one list every path uses: the Requests tab, the editor panel, emails, the webhook and WP-CLI.

| The call | The approver needs |
| --- | --- |
| A post, page or other post type that exists | `edit_post` on it, `delete_post` to delete it, and `publish_post` to publish it |
| A new post | the post type's `create_posts`, and `publish_posts` to publish it |
| A term | `edit_term` or `delete_term` on it; the taxonomy's `edit_terms` for a new one |
| A user | `edit_user` or `delete_user` on them, `promote_user` to change roles, `create_users` and `promote_users` for a new one |
| `POST /wp/v2/plugins` (install) | `install_plugins`, and `activate_plugins` to activate at once |
| `/wp/v2/plugins/<plugin>` | `activate_plugins` and `activate_plugin` or `deactivate_plugin` for that plugin, `delete_plugins` to delete, `manage_network_plugins` for network activation |
| Themes | `switch_themes` and `edit_theme_options` |
| Menus, widgets, sidebars, global styles, fonts | `edit_theme_options` |
| Comments | `moderate_comments`, and `edit_comment` on that comment |
| `/wp/v2/settings` | `manage_options` |
| Anything else, every ability included | `manage_options`, and the call's own permission check (the ability's permission callback, or the REST route's) passing for the approver |

`axle_agent_approvals_approval_caps` changes the list for a call; return null for the strictest rule. An approver without the rights sees a notice instead, is not emailed the summary, and deciding is refused with `axle_agent_approvals_forbidden`. Rolling back a session works the same way: posts the person may not edit are left alone and the session stays open. WP-CLI, which has no signed-in person, is trusted. `axle_agent_approvals_can_review_request` has the last word.

## Evidence

On a session's review screen, **Download signed evidence** gives a JSON file: the calls, what was decided for each, who approved, how long it took and when it was rolled back. Inputs and results are left out. The file carries an HMAC-SHA256 made with a key only this site has (`axle_agent_approvals_evidence_key` changes it), so `wp axle-agent-approvals verify-evidence <file>` can say whether the file changed. `wp axle-agent-approvals evidence <session>` prints the same file to standard output.

## Data

| Where | Contents |
| --- | --- |
| `{prefix}axle_agent_approvals_log` table | One row per agent call: time, identity, agent name, user, session, how it came in, ability or route, method, kind, outcome, reason, result, request ID, duration, IP address, input (secrets removed, cut at 16 KB), the posts it changed, and when it was rolled back |
| `{prefix}axle_agent_approvals_requests` table | One row per held call: time, identity, agent, user, session, ability or route, method, input (full until decided, then with secrets removed), status, who decided and when, reason, result, the dry-run preview and the object it names (type and ID), so a post can find the requests held on it |
| `{prefix}axle_agent_approvals_posts` table | One row per post an agent call created or updated: the post, the log row of the call, when, how, and when and by whom it was undone. Follows the log's retention |
| `axle_agent_approvals_settings` option | Pause, rate limit, retention, notifications, the XML-RPC switch and the defaults per kind |
| `axle_agent_approvals_rules` option | Saved rules |
| `axle_agent_approvals_outbox`, `axle_agent_approvals_last_notified`, `axle_agent_approvals_reminded` and `axle_agent_approvals_webhook_status` options | Requests waiting for the end of a burst, when the last message went out, requests already reminded about, and how the last webhook message went. Not loaded on every request |
| `axle_agent_approvals_notify` user meta | One person's email, reminder and toolbar count settings |
| `axle_agent_approvals_db_version` option | Table version. Removed on deactivation, so the next activation sets the capability up again |
| `axle_agent_approvals_approve` capability | Given to administrators on activation. Taken off every role on deactivation and on uninstall, so no role keeps it while the plugin is off |

The `axle_agent_approvals_flush_notifications` event sends a burst once its group time is over. The `axle_agent_approvals_cleanup` cron event runs hourly, reminds approvers about requests close to expiring, and it expires requests that waited too long and deletes log rows and decided requests older than the retention period, 1000 of each per run. The count of waiting requests is cached in the object cache per person until a request changes.

Sites that ran 1.0.0 from GitHub, when the plugin was called Agent Governance, keep their data. On the first request after the update, the three tables, the options, the user meta and the approver capability move from `agent_governance_` to `axle_agent_approvals_` (`src/Upgrade.php`), and the old scheduled events are cleared. A value already under the new name is never replaced.

Uninstalling drops all three tables, deletes the options and user meta, removes the capability and the cron event, on every site of a network, under both names.

## Privacy

The log and the queue hold user IDs, IP addresses and what agents sent, which can be personal data. So:

- secrets are removed before anything reaches the log, a stored preview, a screen, an email, the webhook, the privacy export or the evidence file: values under secret-looking keys (key, secret, token, password, auth, credential, private, signature, salt, api, cookie, session, nonce and more), JSON inside strings decoded and checked the same way, serialized PHP with a secret-looking key hidden whole without being unserialized, and anything that looks like a credential wherever it appears (bearer and basic tokens, prefixed API keys, JWTs, application passwords, long random hex or base64)
- a held request keeps its full input until it is decided, so it can run as sent. The input is sealed in the table (libsodium, with a key made from the secure-auth salt), so a copy of the database without `wp-config.php` does not carry keys or passwords in the clear, and it is only shown with secrets removed
- a settings preview shows values only for the core settings of Settings > General, Writing and Reading and for true or false switches; any other setting is only said to change, with its length, and a setting whose name or schema looks secret is not even read
- **Tools > Export Personal Data** lists a user's agent calls and held requests, the agent changes they undid, and their notification settings
- **Tools > Erase Personal Data** removes the user, IP address and input from their calls and requests, and their name from the changes they undid, keeping a record that the calls happened, and rejects their pending requests
- the webhook gets no secrets and, for objects its owner could not open, no details
- **Settings > Privacy** gets suggested text
- log entries are deleted after 30 days (`axle_agent_approvals_retention_days`), 1000 at a time until none are left or a 20 second budget ends (`axle_agent_approvals_cleanup_budget`), and `axle_agent_approvals_client_ip` can keep IP addresses out entirely

## Limits

- XML-RPC calls are not checked against the policy. Application passwords are refused at XML-RPC sign-in unless you allow it, see [XML-RPC](#xml-rpc). Agents use the REST API and the Abilities API.
- Agents that sign in some other way, such as a JWT or OAuth plugin, are not recognised by default. Mark their requests with `axle_agent_approvals_is_agent_request`.
- Undoing one change in the editor works on the latest agent change to a post. When a person saved the post since, it warns first, and **Undo anyway** keeps what they saved in the revisions.
- Posts, settings, custom fields and term lists can be rolled back here. Users, deleted menus, plugins and anything else deleted permanently are listed as not reversible, and a setting that looks like a secret is not recorded.
- A held REST call is sent again with the same route, query and JSON body. Calls that upload files are not replayed with the file.
- The rate limit counts calls in the log, which costs a small indexed query per agent call, and also counts each call when it is decided, in the object cache or a short transient, so a burst of parallel calls sees its own calls before any of them is logged. Without a persistent object cache the burst count is not atomic, so a very tight burst can still pass a few calls over the limit.
- A webhook has one address for the whole site and no sign-in, so it cannot tell who reads the channel. Use a private channel, and keep in mind that details are shown for what the person who saved it could open.
- Burst messages and reminders go out when WP-Cron runs. On a site with cron turned off, run it from the system.
- The IP address is the one PHP sees. Behind a proxy that does not pass the visitor's address through, it is the proxy's; use `axle_agent_approvals_client_ip` to read a trusted header.
