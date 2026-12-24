=== Axle Agent Approvals ===
Contributors: aryanjasala
Tags: ai agent, mcp, approval, audit log, security
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.4.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

An AI agent is about to delete something? Hold the call until a person approves it, preview the change, and roll back edits.

== Description ==

AI agents now work on WordPress sites through the Abilities API, the MCP adapter and application passwords. You can already limit which abilities an agent may call. Axle Agent Approvals adds a person in the loop: it stops a risky call before it runs, shows what it would change, and lets you roll back the posts, settings, custom fields and term lists an agent changed in a session.

It governs agents: it only holds, refuses and records what they do, and it refuses application passwords over XML-RPC, where it cannot do that, unless you allow them. It adds no REST routes and no other way into your site, only one read-only ability that tells an agent what was decided about its own held calls. Approving, rejecting, rolling back and changing policies happen in wp-admin, by a signed-in person with the right capability, or with WP-CLI on the server.

**Set it up from scratch:**

1. Install and activate the plugin. Administrators get the approver capability (`axle_agent_approvals_approve`), and the plugin adds Tools > AI Agents.
2. Give each AI agent its own application password under Users > Profile > Application Passwords, or connect it through the MCP adapter plugin. Each application password counts as its own agent.
3. Open Tools > AI Agents > Policies. By default, read-only calls run, writes run and are logged, and destructive calls and abilities that do not say whether they read or change data wait for approval. A new site also starts with rules that hold plugin, theme, user, application password and settings changes made by an agent. They are ordinary rules: edit or remove them. Add rules for an agent, a user, a role or every agent, and use **Try this policy** to see what they would have done to past calls before you save them.
4. Under **Notifications and webhook** on the same tab, choose whether approvers get an email and a count in the toolbar, and set a webhook address if you want a message in Slack or another tool. Both are optional.
5. When a call is held, open it from the email, the toolbar or Tools > AI Agents, read the preview of what it would change, and approve or reject it.

**When emails and webhook messages are sent:**

* An email goes to each approver who may decide the request when a call is held. Requests that arrive close together are sent in one email, and a reminder goes out once, 4 hours before a request expires.
* Emails go only to users of this site, through `wp_mail()`, so they use whatever your site already uses to send email, such as PHP mail or an SMTP plugin. The plugin does not contact any mail service itself. The Policies tab turns emails off for everyone, and each approver can turn them off on their profile.
* A webhook message is only sent if you entered a webhook address, at the same moments, and when you click "Save and send a test". See External services below.

**Knows which calls are agents:**

* Calls through the MCP adapter (over HTTP or `wp mcp-adapter serve`), and any REST request signed in with an application password, the Abilities REST API included.
* Application passwords are refused over XML-RPC by default, because calls made there cannot be held, logged or paused. A setting allows passwords without rules of their own again.
* Each application password is its own agent, so "Shop assistant" and "Content assistant" get their own rules, limits and log.
* A person in wp-admin is not an agent, even when a screen of another plugin runs abilities in the browser. Those calls run straight away.

**Says what is covered:**

* The Policies tab lists each agent connection on the site as covered, partly covered or not covered, with the reason and the last call seen. Site Health and `wp axle-agent-approvals connections` say the same.
* The MCP adapter, application passwords, AI Engine's MCP server and Royal MCP are covered. A server the plugin does not know is partly covered or not covered yet.
* On AI Engine and Royal MCP each tool is checked by name, so a delete waits for approval and a read passes. Most AI Engine calls run when you approve them. For Royal MCP the agent sends the same call again within 15 minutes, and it is let through once.

**Holds risky calls for approval:**

* By default, read-only calls run, writes run and are logged, and destructive calls (abilities marked destructive, REST DELETE) and abilities that do not say whether they read or change data wait for approval.
* A held call gets HTTP 202, a request ID and a message that a person will review it. Nothing changes until a person approves it.
* Approvers get an email and a webhook message if you set one, and see the call under Tools > AI Agents with a **dry-run preview**: each field before and after, for posts, pages, terms, users, settings and plugins. Abilities can add their own preview; the rest show what the ability says it does.
* Approve runs the call as the user the agent signed in as. The agent can read what you decided, with your reason, through the `axle-agent-approvals/get-decision` ability (WordPress 6.9 and later). Requests nobody decides expire after a day.
* An agent can never approve or reject a request, its own or another's. Deciding happens only in wp-admin, after a person signs in, or with WP-CLI.
* An agent cannot switch the plugin off either: an agent's REST call that would deactivate, delete or update Axle Agent Approvals waits for a person. People signed in to wp-admin activate and deactivate plugins as usual; the plugin never holds them and never activates or deactivates any plugin by itself.
* An approved call runs as the user the agent signed in as, so a request made with an application password that was revoked since is refused and ends. If Axle Sessions reports a sign-in that was not the person's, or a sign-out everywhere, the requests their application passwords still hold expire.

**Policies:**

* Rules per agent, per user, per role or for every agent, on ability names and REST routes with `*` patterns: allow, deny or hold for approval.
* A rate limit per agent (60 calls a minute by default, with a `Retry-After` header) and a **Pause** button that refuses agent writes through abilities and the REST API, while read-only calls keep working. An ability that does not say it is read-only counts as a write. A person can still approve a held call while agents are paused, and XML-RPC calls, if you allowed them, are not paused.

**Audit log and rollback:**

* Agent calls through abilities, MCP and the REST API: who, what, the input (with passwords, tokens and keys removed), the outcome and, for calls that ran, how long it took. Calls another plugin refused at the ability or REST request, such as Axle Read-Only Mode during a freeze, are in the log too. A call WordPress refuses on its own permission or input check may leave no entry, listing abilities over REST is not logged, and neither are XML-RPC calls.
* Calls are grouped into sessions. **Roll back session** restores each post the agent edited to how it was before the first change (its revision, or a saved copy of title, content and excerpt for types without revisions) and moves posts it created to the trash, after showing you the plan. It also puts menu items back, including deleted ones, and puts back the settings, custom fields and term lists the agent changed, listing each old value first, and **Put the agent's version back** undoes that step. Other changes are listed as not reversible here.

**Agent changes, in the editor:**

* Open a post an agent changed in the block editor and the sidebar says "Content assistant changed this 2 hours ago", with **View changes** (each field before and after) and **Undo this change**. It undoes this post only, not the whole session.
* If a person saved the post since, it warns first, and **Undo anyway** is a second, explicit click. What the post is now stays in its revisions, so the undo can be undone.
* When a request is held on the post, approvers see it there with **Approve** and **Reject**.
* The panel is only for people who can edit the post. Nobody sees a change, an agent or a held request on something they could not edit themselves.

**Try a policy before you switch it on:**

* On the Policies tab, **Try this policy** replays the last 30 days of the log against the rules in the form. It shows, per agent, how many calls would be allowed, held, refused or rate limited, and what changes from today, such as "14 calls that ran would have waited for approval", with example calls. Nothing is saved.
* The replay uses the same decision code as live calls.
* When you approve the same kind of call from an agent five times and never reject it, the queue suggests an allow rule and shows what it would have done. You accept it, and can undo it.

**Approvers need the rights for what the call would do:**

* An approved call runs as the agent's user, so the approver must have the capability for that action themselves: `install_plugins` to approve installing a plugin, `activate_plugins` to switch one on or off, `delete_plugins`, `manage_options` for settings, `create_users` and `promote_users` for users, `edit_post` or `delete_post` for that post, and so on.
* A call the plugin does not know, such as another plugin's ability, needs `manage_options`, and its own permission check has to pass for the approver too. The `axle_agent_approvals_approval_caps` filter changes the list.
* A preview, input or result is hidden, and deciding is refused, when the approver lacks those rights. Rolling back a session leaves posts the person may not edit alone.

**Evidence:**

* Download a session as a JSON file with its calls, decisions, approvers and timings, signed by your site. `wp axle-agent-approvals verify-evidence` says whether it changed.
* Approvers see the number of waiting requests in the toolbar (also on phones), the menu and the browser tab title, which follows the queue without a reload. The number counts only the requests that person may open and decide, so one approver never learns about another's.

**Notifications:**

* When a call is held, approvers get an email, and a webhook message in JSON or Slack format if you set an address on the Policies tab. It has the agent, the call, the dry-run summary with secrets removed and a link.
* The link opens the request in wp-admin. You sign in and confirm there. Nothing is approved from a message.
* The first request after a quiet spell goes out at once. A burst that follows is grouped into one message. A reminder goes out once, 4 hours before a request expires.
* Each approver turns their own email, reminder and toolbar count off on their profile.
* People are only told about requests on things they could change themselves. The webhook shows details only for what the person who saved it could open.

Free and open source under the GPL. No pro version, no upsells, no ads in wp-admin, no tracking. And it stays that way.

= WordPress versions =

Agents act through the Abilities API, which arrived in WordPress 6.9. On 7.1 and later the plugin checks each ability through the `wp_pre_execute_ability` filter; on 6.9 and 7.0 it wraps each ability's callback instead. If the Abilities API is missing, for example after a downgrade, the plugin keeps checking agent writes through the REST API, and its screen says that ability calls are not checked. The MCP adapter plugin is optional: without it, agents connect with an application password.

= External services =

The plugin itself calls one external service, and only if you set it up: the webhook on the Policies tab. It is off until you enter an address.

Approval emails are not sent to an external service by this plugin. They go to your own site's users through `wp_mail()`, using whatever your site already uses to send email. If that is an SMTP or email delivery plugin, its own terms apply.

* What it is: a web address you choose, such as a Slack incoming webhook or your own endpoint. It is used to tell approvers that agent calls are waiting.
* When data is sent: when a call is held for approval (requests that arrive close together are sent in one message), once before a waiting request expires, and when you click "Save and send a test".
* What is sent: the site name and address, the number of requests, and for each request its ID, the agent's name, the kind of call, when it expires and a link to it in wp-admin. When the person who saved the webhook could open what the call touches, it also has the method and the ability or route, the dry-run summary and up to five changed fields, each cut to 120 characters, with passwords, tokens and keys removed. It never has a way to approve a request.
* Where it goes: only to the address you entered, with a POST request. The plugin does not send data anywhere else.
* If you choose the Slack format and a Slack address, Slack's [terms of service](https://slack.com/terms-of-service) and [privacy policy](https://slack.com/trust/privacy/privacy-policy) apply to the message. For any other address, the terms and privacy policy of that service apply.

= Privacy =

The log and the queue hold user IDs, IP addresses and what agents sent. Inputs are stored with secret-looking keys and credential-looking values (tokens, API keys, passwords, also inside JSON text) removed, except for a held call, which keeps its full input until it is decided so it can run as sent. That full input is sealed in the database with a key made from your site's salts, so a copy of the database without wp-config.php does not carry it in the clear, and it is never shown, emailed or sent to the webhook. Previews of settings changes show values only for the core settings of Settings > General, Writing and Reading; other settings, such as a plugin's API key, are only said to change. When someone undoes an agent change, their user ID is kept with that change. The plugin takes part in Tools > Export Personal Data and Tools > Erase Personal Data (which keeps a record that calls happened, without the user, IP address or input, and removes a person from the changes they undid), adds suggested text to Settings > Privacy, and deletes log entries after 30 days.

= WP-CLI =

* `wp axle-agent-approvals rehearse <id>` runs a held request in a transaction that is rolled back and prints what it did.
* `wp axle-agent-approvals pending`, `show <id>`, `approve <id> [--only=<keys>]` and `reject <id> --reason=<reason>` work the approval queue. `--only` approves part of a request.
* `wp axle-agent-approvals log [--identity=<agent>] [--status=<status>]` lists agent calls.
* `wp axle-agent-approvals pause` and `resume` stop and restart agent writes.
* `wp axle-agent-approvals rollback <agent> [--since=<when>] [--dry-run]` rolls back what an agent changed.
* `wp axle-agent-approvals rollback-undo <session>` puts the agent's version of rolled back settings, custom fields and term lists back.
* `wp axle-agent-approvals post-changes <post_id>` shows the latest agent change to a post, and `undo-change <post_id> [--force]` undoes it for that post only.
* `wp axle-agent-approvals simulate --policy=<file> --days=<n>` tries a draft policy on past calls. `evidence <session>` prints signed session evidence to standard output (redirect it to save it), and `verify-evidence <file>` checks it.
* `wp axle-agent-approvals presets` lists the presets for application passwords, and `apply-preset <uuid> <preset>` adds one to a password.
* `wp axle-agent-approvals rules`, `add-rule`, `delete-rule`, `settings`, `sessions` and `cleanup` cover the rest.

= For developers =

Defaults, limits, lists and messages have filters, and decisions fire actions. The final decision for each call goes through `axle_agent_approvals_policy`, and abilities supply their dry-run preview through `axle_agent_approvals_dry_run`. The full list is in [the reference](https://github.com/aryanjasala/axle-agent-approvals/blob/main/docs/REFERENCE.md).

== Frequently Asked Questions ==

= Can a person confirm destructive actions before they run? =

Yes. By default, abilities marked destructive and REST DELETE requests are held, and so are abilities that do not say whether they read or change data. The agent gets a request ID, and nothing changes until a person with approval rights (administrators by default) approves it in wp-admin, or someone runs the approval with WP-CLI. An agent cannot approve through REST or MCP, so do not give it WP-CLI access. Calls over XML-RPC cannot be held, which is why application passwords are refused there by default.

= Can I see what an agent did, and as which user? =

Yes. Agent calls through the Abilities API, MCP and the REST API are logged with who, what, the input with secret-looking values such as passwords and keys removed, and the outcome, plus the time taken for calls that ran. A call WordPress refuses on its own permission or input check may leave no entry, listing abilities over REST is not logged, and XML-RPC calls are not logged. Entries are kept for 30 days by default.

= Can read-only calls run without asking while writes are checked? =

Yes. By default read-only calls run, writes run and are logged, and destructive calls wait. An ability that says neither waits for approval, and a new site also starts with rules that hold REST changes to plugins, themes, users, application passwords and settings. You can change this per agent, user or role.

= Is every write confirmed and logged? =

No, not every write is held: by default destructive calls and abilities that do not say what they do are held. A new install also starts with rules that hold REST changes to plugins, themes, users, application passwords and settings. Add a rule to hold more. Ability and REST calls are logged, but a call WordPress refuses on its own permission or input check may leave no entry. Application passwords are refused over XML-RPC by default. If you allow them with the XML-RPC setting, those calls are not held, logged or paused.

= Are refused calls recorded too? =

Yes. Calls this plugin refuses are in the log, and so are calls another plugin blocks at the ability or REST request, such as during a Read-Only Mode freeze. A refused XML-RPC sign-in is logged at most once an hour for each application password.

= Does it work with AI Engine or Royal MCP? =

Yes. Each tool call on their MCP servers is checked by name. With the default policy a delete waits for approval, and reads and ordinary writes run and are logged. A person using AI Engine's own screens in wp-admin is not held. A tool call cannot be previewed or rehearsed, so read what the agent sent before you approve it.

= Does it work with the MCP adapter? =

Yes, over HTTP and `wp mcp-adapter serve`, and it also covers REST calls signed in with an application password. Calls inside an MCP tool call count as agent calls, and without an application password the agent is the user given with `--user`. The adapter is optional. Needs WordPress 6.9 or later.

= What does the agent see when its call is held? =

An error with the code `axle_agent_approvals_pending`, HTTP status 202, the request ID and a message that a person will review it and that it should not send the call again. Over MCP, where only the message gets through, the message has the request ID in it. If a person approves it, the call runs then.

= What does Run in rehearsal do? =

It runs the held call for real, as the user the agent signed in as, with its database changes inside a transaction that is always rolled back. You see which tables, settings and posts it wrote, which web requests and emails it tried to send, and which files it tried to change through WordPress. Those requests, emails and file changes are blocked. That covers WP_Filesystem, uploads, the image editor and wp_delete_file(). A file a call writes or deletes with plain PHP cannot be caught: that change really happens. Network calls that do not use WordPress are not stopped either. The screen says so before you run it. It needs every table to be InnoDB; otherwise the button says why it is not offered. Nothing is kept and the request keeps waiting.

= Can I approve only some of the fields? =

Yes, when the preview lists the fields one by one, as it does for posts, terms, users, settings and plugins. For other abilities it lists the input fields the agent sent. Untick the fields to leave out. The call runs with the rest, the request records what was left out, and nothing runs if the call would no longer be valid without them. The agent can ask which fields were left out with the `axle-agent-approvals/get-decision` ability. In WP-CLI, use `approve <id> --only=title,excerpt`.

= Does approving run the call as me? =

No. It runs as the user the agent signed in as, so that user's permissions still apply. The current user is switched for the call and switched back after.

= What can a session rollback undo? =

Posts, pages and other post types: edits go back to the revision saved just before the agent's first change in the session, with the old status, and posts the agent created go to the trash. A post a person saved after the agent did is flagged and left alone unless you tick it. Settings, custom fields and term lists the agent changed are put back too, and the plan lists each old value first. Users, deleted menus, plugins and anything else deleted permanently are listed as not reversible here. With Activity Log with Undo active, the screen links to it for those.

= What counts as an agent call? =

Calls through the MCP adapter, over HTTP or `wp mcp-adapter serve`, and REST requests signed in with an application password. XML-RPC calls are not checked, so application passwords are refused there by default. A person signed in to wp-admin is not an agent, even when a screen calls the Abilities REST API with the login cookie, so their calls run straight away and are not logged. The `axle_agent_approvals_is_agent_request` filter changes that, for example for agents that sign in through a JWT or OAuth plugin.

= Can I undo one post an agent changed, without rolling back the session? =

Yes. Open the post in the editor. If an agent changed it, the sidebar has an Agent changes panel with Undo this change. It puts that post back as it was before the agent's latest call, or moves a post the agent created to the trash. If somebody saved the post after the agent did, you are told first and have to choose Undo anyway. WP-CLI has `undo-change`.

= Why does another approver see a different number of waiting requests? =

Each number counts only the requests that person could open and decide. Having the approver capability is not enough: they also need to be able to edit what the call touches. So one approver may see 3 waiting and another 1, and the second sees no titles of the other two.

= What happens to a request when its application password is revoked? =

Approving it is refused and the request ends, since the call would run as that user. Rejecting still works. The same happens to the waiting requests of a person who reports a sign-in that was not theirs in Axle Sessions.

= Can I limit one application password to one job? =

Yes. When you create an application password on your profile, **What may this agent do?** offers a preset: reader, content editor or shop only. It adds rules for that password only, shown under Tools > AI Agents > Policies, and removes them when the password is revoked. Presets only refuse or hold, they never allow. Scripts can send the same choice as the `axle_agent_approvals_preset` parameter when they create a password through the REST API.

= Can an application password with a preset be used over XML-RPC? =

No. Rules cannot be applied to XML-RPC calls, so a password with a preset, or with its own deny or approval rules, cannot sign in over XML-RPC, even when the XML-RPC setting is on. The `axle_agent_approvals_allow_xmlrpc` filter allows it if you need to.

= My publishing app stopped signing in. Why? =

It signs in over XML-RPC with an application password. Calls made there cannot be held, logged or paused, so application passwords are refused over XML-RPC. This affects older apps, such as some mobile and desktop publishing apps. To let them in again, tick Allow application passwords without rules of their own over XML-RPC under Tools > AI Agents > Policies, or run `wp axle-agent-approvals settings --allow-xmlrpc=on`. Their XML-RPC calls are then not held, logged or paused. Signing in with the account password is not affected.

= Can a call that uploads a file be held? =

No. A file cannot wait in the queue and run later, so a held upload is refused with a clear message and nothing is changed. A person can upload it in wp-admin, or you can add a rule that allows the agent to upload.

= Does it slow down people using wp-admin? =

No. Calls from people signed in to wp-admin are not agent calls, so they pass straight through. Agent calls add a few small database queries for the rate limit and the log.

= What if the approver capability is removed from every role? =

Approvals keep working. Administrators (anyone with `manage_options`) approve until a role has the `axle_agent_approvals_approve` capability again, Site Health flags it, and a notice on Tools > AI Agents gives it back to Administrator in one click. Deactivating the plugin takes the capability off every role, and activating gives it back.

= Does the plugin add abilities or REST routes that agents can call? =

It registers no REST routes, and one read-only ability, `axle-agent-approvals/get-decision`, which lets an agent read what was decided about a call of its own that was held. Nothing can be approved or changed through it. Apart from that it only checks the abilities and REST routes that WordPress and other plugins already have. The editor panel and the screens under Tools > AI Agents work through wp-admin with your login and a nonce, which an application password or MCP cannot use.

= Can I approve from the email or the Slack message? =

No. The link opens the request in wp-admin. You sign in, read the preview and confirm there. A message never carries a way to approve.

= Who gets told about a request? =

Approvers who could open what the call touches, for example the post it would trash. Each of them can turn the email and the reminder off on their own profile. The webhook is one address for the whole site, so it shows details only for what the person who saved it could open.

= Does trying a policy change anything? =

No. It decides each logged call again with the same function live calls use, under today's policies and under the draft, and shows the difference. It leaves out the pause and anything the `axle_agent_approvals_policy` filter decides in code.

= What happens to an ability that does not say whether it reads or changes data? =

It waits for approval. An ability that sets neither a read-only nor a destructive annotation is treated as unlabelled, and has its own row under "When no rule matches" on the Policies tab, and `--unknown` in WP-CLI. Abilities marked read-only run, and abilities marked as changing data but not destructive follow the write default.

= Does it work on multisite? =

Yes, per site. Each site has its own policies, queue and log.

== Screenshots ==

1. The approval queue: agent calls waiting for a person, with what each would do.
2. A held request with its dry-run preview and the decision right below it, before approving or rejecting it.
3. Activity: agent calls and their outcomes, with filters.
4. Reviewing an agent session before rolling it back.
5. Policies: rules per agent, user or role, the defaults, limits, notifications and webhook in their own cards, with Try this policy.
6. The block editor: "Content assistant changed this", what changed, and Undo this change for this post only.

== Changelog ==

= 1.4.0 =
* Fix: drop a deleted site's tables on multisite
* New: hold and log AI Engine and Royal MCP tool calls
* New: see which agent connections are covered
* Fix: give the first held request its right number

= 1.3.1 =
* Fix: answer and log each call inside a REST batch
* Fix: say what Pause agent writes does and does not stop

= 1.3.0 =
* New: refuse application passwords over XML-RPC by default
* New: block and list file changes during a rehearsal
* New: roll back an agent's menu item changes
* New: tell the agent what a partial approval left out
* Fix: exit with an error when an approved or rolled back change fails
* Fix: keep json output of settings, notify-user and post-changes clean
* Fix: link a held user change to the account it changes
* Fix: keep embeds and scripts when a rollback runs from WP-CLI

= 1.2.1 =
* Fix: refuse XML-RPC sign-in for scoped application passwords
* Fix: match REST routes in any letter case

= 1.2.0 =
* Fix: say which fields a session rollback puts back
* Fix: warn in Site Health about held calls that cannot be approved
* Fix: say a held request cannot be read and offer only Reject
* New: rehearse a held call and see what it did
* New: scope an application password to one job
* New: approve only the fields you tick in a request
* New: roll back settings, custom fields and terms an agent changed
* Fix: seal the input of a held request in the database
* Fix: count parallel calls against the rate limit
* Fix: do not roll back a session in part
* Fix: purge old log rows until none are left
* Fix: refuse a held upload with a clear message
* Fix: leave posts a person saved since alone in a rollback
* Fix: say what a rollback does not restore
* Fix: do not queue calls the route would refuse
* Fix: keep the waiting count cheap on every admin page
* Fix: hold abilities that do not say what they do
* Fix: hold plugin, user and settings changes by default

= 1.1.0 =
* New: wrap long code values on small screens

= 1.0.1 =
* Fix: rename to Axle Agent Approvals and address WordPress.org review

= 1.0.0 =
* First release.
