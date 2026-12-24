<p align="center"><img src=".wordpress-org/icon-256x256.png" alt="" width="88"></p>

<h1 align="center">Axle Agent Approvals</h1>

<p align="center">
  <a href="https://try.axlewp.com/axle-agent-approvals"><img src="https://img.shields.io/badge/Try%20in-WordPress%20Playground-3858e9?logo=wordpress&logoColor=white" alt="Try in WordPress Playground"></a>
  <a href="https://github.com/aryanjasala/axle-agent-approvals/releases/latest"><img src="https://img.shields.io/github/v/release/aryanjasala/axle-agent-approvals?label=release&color=2271b1" alt="Latest release"></a>
  <img src="https://img.shields.io/badge/WordPress-6.9%2B-3858e9?logo=wordpress&logoColor=white" alt="WordPress 6.9+">
  <img src="https://img.shields.io/badge/PHP-7.4%2B-777bb4?logo=php&logoColor=white" alt="PHP 7.4+">
  <a href="LICENSE.md"><img src="https://img.shields.io/badge/license-GPL--2.0--or--later-blue" alt="License: GPL-2.0-or-later"></a>
  <br>
  <a href="https://github.com/aryanjasala/axle-agent-approvals/actions/workflows/phpcs.yml"><img src="https://github.com/aryanjasala/axle-agent-approvals/actions/workflows/phpcs.yml/badge.svg" alt="PHPCS"></a>
  <a href="https://github.com/aryanjasala/axle-agent-approvals/actions/workflows/phpstan.yml"><img src="https://github.com/aryanjasala/axle-agent-approvals/actions/workflows/phpstan.yml/badge.svg" alt="PHPStan"></a>
  <a href="https://github.com/aryanjasala/axle-agent-approvals/actions/workflows/unit-tests.yml"><img src="https://github.com/aryanjasala/axle-agent-approvals/actions/workflows/unit-tests.yml/badge.svg" alt="Unit tests"></a>
  <a href="https://github.com/aryanjasala/axle-agent-approvals/actions/workflows/e2e-tests.yml"><img src="https://github.com/aryanjasala/axle-agent-approvals/actions/workflows/e2e-tests.yml/badge.svg" alt="E2E tests"></a>
  <a href="https://github.com/aryanjasala/axle-agent-approvals/actions/workflows/plugin-check.yml"><img src="https://github.com/aryanjasala/axle-agent-approvals/actions/workflows/plugin-check.yml/badge.svg" alt="Plugin Check"></a>
</p>

<p align="center">An AI agent is about to delete something? Hold the call until a person approves it, preview the change, and roll back edits.</p>

<p align="center">
  <img src=".github/media/demo.gif" alt="An agent's page edit held for approval: the waiting count, the before and after preview, Approve and run, and the activity log" width="880">
</p>

---

AI agents now work on WordPress through the Abilities API, the MCP adapter and application passwords. You can already limit which abilities an agent may call. Axle Agent Approvals adds a person in the loop: it holds risky agent calls until someone approves them, shows what each one would change, logs what agents call, and rolls back what an agent did in a session.

It governs agents and adds no way in: no REST routes of its own, and one read-only ability that tells an agent what was decided about its own held calls. Approving, rejecting, rolling back and changing policies happen in wp-admin, by a signed-in person with the capability, or with WP-CLI on the server.

> [!NOTE]
> Free and open source under the GPL. No pro version, no upsells, no ads in wp-admin, no tracking. And it stays that way.
>
> Part of [Axle](https://axlewp.com/) by AryanX, a family of free plugins for running WordPress sites safely.

## Features

- Knows which calls are agents: the MCP adapter (HTTP and `wp mcp-adapter serve`) and REST requests signed in with an application password, the Abilities REST API included. Each application password is its own agent. A person in wp-admin is never held, even when a screen runs abilities
- **Holds tools on AI Engine and Royal MCP**: each tool call on their MCP servers is checked by name, so a delete waits for approval and a read passes
- **Says what is covered**: each agent connection on the site is listed as covered, partly covered or not covered, on the Policies tab, in Site Health and in WP-CLI
- Approval queue: risky calls get HTTP 202 and a request ID, and wait. If a person approves one, it runs then. Approvers find them under **Tools > AI Agents**
- Dry-run preview: each field before and after, for posts, pages, terms, users, settings and plugins. Abilities add their own through a filter, and the rest show what the ability says it does
- **Run in rehearsal**: run a held call for real in a database transaction that is rolled back, with web requests and emails blocked, and see the tables, settings and posts it wrote
- **Approve and run** as the user the agent signed in as, approve only the fields you tick, or **reject** with a reason the agent sees. Unanswered requests expire after a day. An agent can never approve or reject a request, and a REST call that would switch Axle Agent Approvals off always waits for a person
- One agent per purpose: pick a preset (reader, content editor, shop only) when you create an application password, and its rules go when the password is revoked
- Policies per agent, user, role or for every agent, with `*` patterns on abilities and REST routes: allow, deny or hold for approval
- Abilities that do not say whether they read or change data, which most third-party abilities do not, wait for approval by default, with their own row under "When no rule matches"
- Rate limit per agent with a `Retry-After` header, and a **Pause** button that refuses agent writes through abilities and the REST API while read-only calls keep working
- Audit log of agent calls with the input (secrets removed), outcome and timing, grouped into sessions. Calls another plugin refused, such as Axle Read-Only Mode during a freeze, are in it too
- Roll back a session: edited posts go back to the revision saved before the agent touched them, created posts go to the trash, after a preview, with the settings, custom fields and term lists it changed put back too and a button to undo that. A post a person saved after the agent did is left alone unless you tick it
- Agent changes in the editor: open a post an agent changed and the sidebar says "Content assistant changed this 2 hours ago", shows what changed field by field, and offers **Undo this change** for this post only, not the whole session. It warns first when a person saved the post since, and keeps the version it replaces in the revisions. An approver sees a request held on the post with **Approve** and **Reject** right there. Nothing is shown for a post the person cannot edit
- Revoked credentials: an approved call runs as the agent's user, so a request made with an application password that was revoked since is refused and ends. When a person reports a sign-in that was not theirs, or signs out everywhere, in Axle Sessions, the requests their application passwords still hold expire
- Try a policy on past calls: replay the last 30 days of the log against the policy you are editing, and see per agent what would be allowed, held, refused or rate limited, and what changes from today. The replay uses the same decision code as live calls, and nothing is saved
- Suggested rules: when you approve the same kind of call from an agent five times and never reject it, the queue offers an allow rule with the replay result. You accept it, and can undo it
- Approvers only see what they could open: a preview, input or result is hidden, and deciding is refused, when the approver could not edit the post, term or user the call touches
- Signed evidence: download a session as a JSON file with its calls, decisions, approvers and timings, signed by the site, and check it later with WP-CLI
- Notifications: an email and a webhook message (JSON or Slack format) for each waiting request, with what it would change and a link. A burst is grouped into one message, a reminder goes out before a request expires, and each person sets their own email, reminder and toolbar count. Nobody can approve from a link: wp-admin asks you to sign in and confirm
- The toolbar, menu and tab title show how many requests wait for the signed-in person to decide: only requests on things they could open, so one approver never reads a number, or a title, that belongs to another. The tab title follows the queue without a reload, and the admin bar item stays on phones as an icon
- Never without an approver: if a role clean-up takes the approver capability off every role, administrators still approve, and a notice on the plugin's screen gives it back in one click
- Safe out of the box: a new site starts with ordinary, editable rules that hold plugin, theme, user, application password and settings changes made by an agent
- XML-RPC closed to application passwords: calls made there cannot be held, logged or paused, so sign-in is refused unless you allow it for passwords without rules of their own
- Privacy export and erase, WP-CLI for everything, and a Site Health check

## Install

1. Download `axle-agent-approvals.zip` from the [latest release](https://github.com/aryanjasala/axle-agent-approvals/releases/latest).
2. In WordPress, go to **Plugins > Add New Plugin > Upload Plugin**, choose the zip and activate it.

Or with WP-CLI:

```sh
wp plugin install https://github.com/aryanjasala/axle-agent-approvals/releases/latest/download/axle-agent-approvals.zip --activate
```

Needs WordPress 6.9+ and PHP 7.4+. To try it first, [try.axlewp.com/axle-agent-approvals](https://try.axlewp.com/axle-agent-approvals) opens a private WordPress in your browser with the latest release and some demo content. Nothing to install.

## Quick look

An agent deletes a post with its application password. The call is held, and the agent gets a request ID:

```sh
curl -u maria:"abcd efgh ijkl mnop qrst uvwx" -X DELETE https://example.com/wp-json/wp/v2/posts/42
# HTTP 202 {"code":"axle_agent_approvals_pending","data":{"status":202,"request_id":12, ...}}
```

Approve it from **Tools > AI Agents**, or from the command line:

```sh
wp axle-agent-approvals pending
wp axle-agent-approvals approve 12
wp axle-agent-approvals add-rule "DELETE /wp/v2/users*" deny
wp axle-agent-approvals rollback 6f0c2f8e-0a3e-4f53-9d1c-0d6a1f1c4b8a --dry-run
```

## Screenshots

<table>
  <tr>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-1.png" alt="The approval queue: agent calls waiting for a person, with what each would do"><br><sub>The approval queue: agent calls waiting for a person, with what each would do</sub></td>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-2.png" alt="A held request with its dry-run preview and the decision right below it, before approving or rejecting it"><br><sub>A held request with its dry-run preview and the decision right below it, before approving or rejecting it</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-3.png" alt="Activity: agent calls and their outcomes, with filters"><br><sub>Activity: agent calls and their outcomes, with filters</sub></td>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-4.png" alt="Reviewing an agent session before rolling it back"><br><sub>Reviewing an agent session before rolling it back</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-5.png" alt="Policies: rules per agent, user or role, the defaults, limits, notifications and webhook in their own cards, with Try this policy"><br><sub>Policies: rules per agent, user or role, the defaults, limits, notifications and webhook in their own cards, with Try this policy</sub></td>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-6.png" alt="The block editor: "Content assistant changed this", what changed, and Undo this change for this post only"><br><sub>The block editor: "Content assistant changed this", what changed, and Undo this change for this post only</sub></td>
  </tr>
</table>

## Documentation

| Doc | What it covers |
| --- | --- |
| [Reference](docs/REFERENCE.md) | How calls are classified and decided, held requests, previews, rollback, hooks, WP-CLI, data and privacy |
| [Development](docs/DEVELOPMENT.md) | Local setup, commands and tests |
| [Contributing](docs/CONTRIBUTING.md) | Pull requests, required checks and PR titles |
| [Releasing](docs/RELEASING.md) | How merged pull requests become releases |
| [Security](docs/SECURITY.md) | Reporting a vulnerability |
| [readme.txt](readme.txt) | What WordPress.org shows, with the FAQ and changelog |

## Project structure

```
axle-agent-approvals.php      plugin header and PSR-4 autoloader
src/
├── Plugin.php            creates the services
├── Requirements.php      the WordPress 6.9 check
├── Schema.php            tables, capability, schedule
├── Capability.php        the approver capability and its fallback
├── Settings.php          settings and rules
├── Context.php           what this request knows: app password, route, MCP
├── Classifier.php        agent or not, and which agent
├── Policy.php            the policy engine
├── Gate.php              applies decisions: log, refuse, hold
├── Guards/               the ability and REST checks
├── DryRun.php            before and after previews
├── Requests.php          the approval queue table
├── Approvals.php         approve, reject, run, expire
├── Log.php               the audit log table and sessions
├── Changes.php           post changes per agent call
├── PostIndex.php         from a post to the calls that changed it
├── Rollback.php          session rollback, and undo for one post
├── Editor.php            the editor panel and its wp-admin actions
├── SessionSignals.php    expires requests on Axle Sessions reports
├── Redactor.php          secrets out, size caps
├── Notifier.php          email, webhook and toolbar count for approvers
├── Cleanup.php           the hourly clean-up
├── Privacy.php           export, erase and policy text
├── Admin/                Tools > AI Agents
├── Health/SiteHealth.php the Site Health check
└── Cli/Command.php       wp axle-agent-approvals
assets/                   admin.css, admin.js, editor.js, editor.css
tests/
├── Unit/                 PHPUnit
└── e2e/                  Playwright specs, fixture and the Docker site
.wordpress-org/           screenshots
docs/                     reference, development, contributing, releasing
```

## More free plugins

Small plugins that each fill one gap in WordPress, all free with no pro version. Try them all together at [demo.axlewp.com](https://demo.axlewp.com/).

| | Plugin | What it does |
| --- | --- | --- |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-page-template-usage/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Page Template Usage](https://github.com/aryanjasala/axle-page-template-usage) | See which template every page uses, and fix the pages on a missing template |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-staging-guard/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Staging Guard](https://github.com/aryanjasala/axle-staging-guard) | Stops staging copies from emailing real people or getting indexed, and can block live API calls |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-category-tag-trash/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Category & Tag Trash](https://github.com/aryanjasala/axle-category-tag-trash) | A trash for categories, tags and custom terms, with undo and full restore |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-read-only-mode/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Read-Only Mode](https://github.com/aryanjasala/axle-read-only-mode) | Read-only mode for WordPress during migrations and deploys |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-block-restore/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Block Restore](https://github.com/aryanjasala/axle-block-restore) | Restore a single block from an old revision, not the whole post |
| <img src="https://raw.githubusercontent.com/aryanjasala/activity-log-with-undo/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Activity Log with Undo](https://github.com/aryanjasala/activity-log-with-undo) | An activity log where every change you can reverse has an Undo button |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-ai-guard/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle AI Guard](https://github.com/aryanjasala/axle-ai-guard) | See and control every AI call your plugins make: cost, data sent, budgets and a kill switch |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-config-sync/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Config Sync](https://github.com/aryanjasala/axle-config-sync) | Keep settings in git, diff them against the live site, apply with a preview and undo |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-leftovers/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Leftovers](https://github.com/aryanjasala/axle-leftovers) | Find what deleted plugins and themes left behind, see who owns it and why, and clean it up with undo |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-license-tracker/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle License Tracker](https://github.com/aryanjasala/axle-license-tracker) | See which premium plugins are licensed, which lapsed and stopped getting updates, and what renews when |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-review/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Review](https://github.com/aryanjasala/axle-review) | Share drafts through private links, collect outside feedback as block Notes, and know when an approval is out of date |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-runtime-doctor/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Runtime Doctor](https://github.com/aryanjasala/axle-runtime-doctor) | Check OPcache coverage, the object cache, PHP support and limits, cron and more, with the fix for your host |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-sessions/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Sessions](https://github.com/aryanjasala/axle-sessions) | See every device signed in, sign out one, and limit sessions per role |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-smoke-test/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Smoke Test](https://github.com/aryanjasala/axle-smoke-test) | Check key pages after every update or deploy, see what broke and roll it back |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-trash/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Trash](https://github.com/aryanjasala/axle-trash) | Templates, patterns, navigation menus, fonts and deleted users go to a trash first, with their original ID |
| <img src="https://raw.githubusercontent.com/aryanjasala/block-doctor/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Block Doctor](https://github.com/aryanjasala/block-doctor) | Scan the site for broken blocks and fix them in bulk, with undo. See which posts use each block before you switch a plugin off |
| <img src="https://raw.githubusercontent.com/aryanjasala/block-theme-ops/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Block Theme Ops](https://github.com/aryanjasala/block-theme-ops) | Find Site Editor changes that override your theme files, merge a theme update into them, reset them, send them to Git, move them to another site or lock them |
| <img src="https://raw.githubusercontent.com/aryanjasala/role-right-sizer/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Role Right-Sizer](https://github.com/aryanjasala/role-right-sizer) | Recommends the smallest role each user needs, from what they actually do |
| <img src="https://raw.githubusercontent.com/aryanjasala/update-rehearsal/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Update Rehearsal](https://github.com/aryanjasala/update-rehearsal) | Try plugin, theme, core and PHP updates, a new plugin, or life without one, on a disposable copy of your site in WordPress Playground first |

## License

Copyright Aryan Jasala. Licensed under [GPL-2.0-or-later](LICENSE.md).
