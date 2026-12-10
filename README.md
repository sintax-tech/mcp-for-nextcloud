<div align="center">

# MCP for Cloud

**A native Nextcloud app that turns your Nextcloud into an MCP server.**
Let Claude and other MCP clients work with your files, notes, calendars, contacts, tasks, Deck, Talk, Mail, Tables, Forms, Polls and Collectives, with each user's own permissions, and nothing leaves your server that the admin did not allow.

[![Tests](https://github.com/sintax-tech/mcp-for-nextcloud/actions/workflows/tests.yml/badge.svg)](https://github.com/sintax-tech/mcp-for-nextcloud/actions/workflows/tests.yml)
[![Nextcloud 34–35](https://img.shields.io/badge/Nextcloud-34--35-0082c9?logo=nextcloud&logoColor=white)](https://nextcloud.com)
[![Nextcloud App Store](https://img.shields.io/badge/App%20Store-mcp-0082c9?logo=nextcloud&logoColor=white)](https://apps.nextcloud.com/apps/mcp)
[![PHP 8.2+](https://img.shields.io/badge/PHP-8.2%2B-777bb4?logo=php&logoColor=white)](https://www.php.net)
[![MCP](https://img.shields.io/badge/MCP-2025--06--18%20%7C%202026--07--28-111)](https://modelcontextprotocol.io)
[![License: AGPL-3.0](https://img.shields.io/badge/License-AGPL--3.0-blue)](#license)
[![XERJ Corpus Hub contributor](https://hub.xerj.org/contributors/jhowjaw/badge.svg)](https://hub.xerj.org/contributors/jhowjaw)

English · [Português (Brasil)](README.pt-BR.md) · [Deutsch](README.de.md) · [Español](README.es.md)

</div>

---

## Contents

- [What's new in 1.6.0](#whats-new-in-160) · [Why](#why) · [Features](#features)
- [Requirements](#requirements) · [Installation](#installation) · [Connecting a client](#connecting-a-client)
- [Security](#security) · [Development](#development)
- [Changelog](#changelog) · [License](#license) · [Credits](#credits)

## ✨ What's new in 1.6.0

- **Files:** `files_hash` returns md5 and sha256, reading covers ODS, XLSX and PPTX text, and chat attachments can be saved as files.
- **Office editing:** replace text in DOCX/PPTX and set XLSX cells inside Nextcloud with `files_replace`.
- **Tasks:** reminders relative to the due date or start, or at a fixed time.
- **Calendar:** invite people without an account by email (`calendar.external_guests`).
- **Deck:** clone a card and read the card color.
- **Mail and notifications:** send a notification to yourself; list, search and set Mail tags.
- **Permissions:** new Files, Calendar and Mail level structure with a one-time migration and an admin review notice.

[Full changes](CHANGELOG.md) · Earlier releases: [History](HISTORY.md)

## 🎯 Why

AI assistants are most useful when they can reach the tools a team already uses. Plugging them into Nextcloud usually means scripts with shared passwords, broad API tokens or data copied elsewhere. **MCP for Cloud** runs **inside** your Nextcloud:

- **One URL per instance.** `https://cloud.example.com/apps/mcp/`. No subdomain, no extra service, no Node/Docker/AppAPI.
- **Sign in with Nextcloud.** Clients such as claude.ai use OAuth ("Sign in"): the user logs into their own Nextcloud and clicks **Allow**. App passwords (HTTP Basic) still work for other clients.
- **Admin in control.** Service on/off switch, per-user eligibility, **user × permission matrix** and **grants by native Nextcloud group**. Reading is on by default for eligible users; every write, move, delete, transfer, restore or share is **off until the admin grants it**, sharing a file and creating a public link being two separate grants. Groups only grant permissions; individual user overrides (`Allow` or `Deny`) always take precedence.
- **Nextcloud ACLs always apply.** The app never widens what a user can already do in Nextcloud. An optional per-resource scope lets an administrator narrow a user's MCP access to specific folders, calendars and task lists, edited on the admin page itself.
- **Exclude sensitive files from MCP access by system tag.** Administrators can configure system tags (recommended: restricted or invisible) to make tagged files and folders completely invisible to the tools and resources of this MCP connector, including everything below a tagged folder (the server log tools only while "Hide the text of log messages" is on). While any exclusion tag is configured, folder sharing, folder public links, folder copying and moving a folder to another directory are refused in MCP so a hidden descendant cannot be exposed indirectly. It fails closed: if a tag lookup errors, the item stays hidden. Backups taken by the app inherit the tag before they receive any content.

## 🧰 Features

| Module | Read | Write (each one needs an admin grant) |
|---|---|---|
| **Files** | list, search (name/content/tags/date), image and batch previews, read text (TXT/MD, PDF, DOCX, ODT, ODS, XLSX, PPTX), versions, tags, comments, favorites | edit text, organize folders, share and public links, delete (separate opt-in), restore versions, Office editing, hash, save chat attachments |
| **Notes** | list, read, search | create, edit, move, delete |
| **Calendar** | list calendars and events (recurrence, time zones, subscriptions) | create, edit, move, delete, transfer, external guests — each returns a plan first |
| **Contacts** | list address books, search, read contacts | create, edit, delete (with verified backup) |
| **Tasks** | list task lists and VTODO tasks | create, edit, complete, delete, reminders |
| **Deck** | boards, stacks, cards, labels, file associations, follow-up | create, edit, move, delete cards, manage and clone labels, create boards and lists |
| **Server log** | list and summarize `nextcloud.log` (admin-granted, masked) | — (read only) |
| **Talk** | conversations and messages | reply, direct message, share or quote a file, create a conversation — plan + confirmation |
| **Tables** (optional) | tables, views, columns, authorized rows | edit rows, schema, share or revoke access |
| **Forms** (optional) | structure, links, authorized submissions | create forms, point-edit questions and options |
| **Polls** (optional) | polls, options, votes, results, links | create, configure, options, share, invite |
| **Collectives** (optional) | list, read and search pages, list members | create, edit, move pages, create a collective, manage members |
| **Mail** (optional) | accounts, folders, messages, threads, attachment text | flags, move, drafts (incl. HTML), send, save attachments, tags — plan + confirmation |
| **Activity** (opt-in) | your own Activity feed | — (read only) |
| **Notifications** (opt-in) | your own notifications | dismiss, send a notification to yourself |
| **Availability** (opt-in) | free/busy and suggested times, own absence | set your own absence |
| **User status** (opt-in) | your own status | set your own status |
| **Routines** (opt-in) | read-only dossier for one meeting | create a Talk room, agenda, event and Deck card |

Plus:

- **Confirmation before every write:** a tool that changes data only runs with `confirm: true`; without it the server returns the plan and changes nothing. No approval state is kept on the server.
- **MCP resources** (`mcp://guide`, `nc://files/{path}`, `nc://notes/{id}`), filtered by the user's grants and failing closed.
- **`mcp_guide`:** the model can ask the server what each tool does, its parameters, limits and confirmation needs; friendly tool titles and MCP annotations in the client.
- **Safety confirmations** for resources of other people (`confirm_shared: true`); tools of disabled apps are hidden.
- **Localized UI** (English, Brazilian Portuguese, Spanish, German); both MCP protocol eras on one endpoint.

[Full feature reference, permission model and security details](docs/en/features.md)

## ✅ Requirements

- Nextcloud **34 and 35** are supported in 1.6.0. The app still installs on **32 to 35** (`info.xml` is unchanged) and keeps its existing 32/33 code, but nothing new targets 32 or 33 and the CI tests only 34 and 35; mentions of 32/33 elsewhere describe that existing code. The API contract tests check the oldest build of 34 and of 35, with the matching Deck and Talk, up to Deck 1.19 and Talk 25 on 35
- PHP **8.2+** with `zip`, `mbstring` and `dom`
- Optional apps, only for their own tools (hidden while the app is disabled): Notes, Calendar, Contacts, Deck, Talk (`spreed`), Versions (`files_versions`, required for edits), Deleted files (`files_trashbin`, required for deletes)
- Deck and Talk are optional: their tools appear only when the app is enabled in a supported version; an older release counts as disabled, its tools stay hidden and the admin page says which version brings them back
- Optional integration floors: Mail **5.0.0** (attachment text **5.10.11**), Tables **1.0.0**, Forms **5.3.0**, Polls **8.6.3**, Collectives **4.4.0** (NC34), **4.5.0** (NC35), below **4.8.0**; creating collectives and managing members need Teams (Circles) of the same release. The app must be enabled for the actor; incompatible/unavailable APIs fail closed. Supported pins and per-tool limits are detailed in the [technical README](mcp/README.md).

## 📦 Installation

**From the App Store (recommended).** As an administrator, open *Apps*, search for **MCP for Cloud** and click **Download and enable**. From a terminal, the equivalent is `sudo -u www-data php /var/www/nextcloud/occ app:install mcp`. The store package is signed, and updates arrive through the normal Nextcloud app updater.

**Manual build (alternative, for development).**

1. **Build the package** (on any machine with PHP and Composer):

   ```bash
   cd mcp
   ./scripts/package.sh          # creates build/mcp-<version>.tar.gz
   ```

   The script bundles only production files and checks the archive, including macOS metadata (`._*`), extra top-level folders and missing assets.

2. **Copy and enable it on the server:**

   ```bash
   scp build/mcp-<version>.tar.gz user@server:/tmp/
   ssh user@server
   sudo tar -xzf /tmp/mcp-<version>.tar.gz -C /var/www/nextcloud/apps/
   sudo chown -R www-data:www-data /var/www/nextcloud/apps/mcp
   sudo -u www-data php /var/www/nextcloud/occ app:enable mcp
   ```

   Adjust paths and the web server user to your setup. With Docker, run `occ` inside the container.

Then, **configure** in *Administration settings → MCP for Cloud* (the app has its own entry with an icon in the settings menu): turn the service on, mark who may connect (individually or by native Nextcloud group), grant write permissions where needed, and select the system tags that exclude sensitive files from MCP access (restricting users to specific folders, calendars and task lists is described in [Per-resource scope](#per-resource-scope)). The page has five tabs, each with its own address: **Overview** (endpoint to copy, service switch, app version, eligible/connected users, active connections and the editable checkout upload limit in MiB, shown next to PHP's `post_max_size` ceiling), **Access and permissions** (the **Permissions** matrix — with search, group, "who can connect / connected" and app filters, a fixed column of names, one level per module in every cell (None, Read, Edit, Full, with an Operations view), only the real exceptions marked, an actions menu per row, a selection bar that changes several people after a confirmation that counts who changes, "Undo" for 10 seconds, and pagers on top and bottom — and the **Group grants** editor to grant *Can connect* and module operations to native Nextcloud groups with a preview before saving; with a reset of individual overrides to group inheritance (preview, undo) and an **Access inspector**, see [Individual overrides, reset and the access inspector](#individual-overrides-reset-and-the-access-inspector); and the **Resource scope** editor, with the restriction of one user to folders, calendars and task lists, see [Per-resource scope](#per-resource-scope)), **Clients and connections** (OAuth clients and active connections), **Data protection** (**Excluded from MCP access**, the system tags that exclude files) and **Advanced** (**Server log**: the groups whose members may read it besides the administrators, **Log privacy**: the switch that hides the text of log messages while files are excluded by tags, and **OCR**).

Server log access groups, group grants, policy revisions and per-resource scopes are stored in the app's own versioned tables, created automatically by its native migrations without any terminal command. Existing appconfig server log groups are imported on first read. The admin APIs return a `version`/`revision` with GET and require it on writes; stale saves get 409 without overwriting concurrent changes.

## 🔌 Connecting a client

Every client talks to the same URL, `https://cloud.example.com/apps/mcp/`, and authenticates as the person using it, with that person's own permissions. Only the authentication step differs:

| Client | Authentication | Something the administrator has to do first |
|---|---|---|
| **Claude** — claude.ai, Claude Desktop, Cowork, Claude Code | OAuth **Sign in**, Claude's published identity (CIMD) | Nothing: `claude.ai` is allowed by default |
| **ChatGPT** | OAuth **Sign in**, OpenAI's published identity (CIMD) | Nothing: `chatgpt.com` is allowed by default |
| **Gemini CLI** | OAuth with the app's built-in native client | Tick **Allow local programs** and copy the `client_id` |
| **Self-hosted harness** that takes a `client_id` and returns to its own domain | OAuth with a self-hosted client the administrator adds | **Add client** under *Self-hosted clients*: name it, list the harness's redirect URI and copy its `client_id` |
| **Any other MCP client** | App password (HTTP Basic) | Nothing |

### Claude (claude.ai, Claude Desktop, Cowork and Claude Code)

1. *Settings → Connectors → Add custom connector*.
2. URL: `https://cloud.example.com/apps/mcp/`.
3. Authentication: **Sign in** (OAuth), client: **Claude's published identity** (CIMD). No headers needed.
4. **Connect**: your Nextcloud opens, you log in and click **Allow**.

`claude.ai` is in the allowed client hosts out of the box, so nothing has to be changed on the server. If an administrator narrowed that list, Claude is refused with `invalid_client` before the login page even opens: ask them to put `claude.ai` back in *Administration settings → MCP for Cloud → OAuth clients → Allowed client hosts*.

### ChatGPT

1. In ChatGPT, add a new connector for an MCP server and paste `https://cloud.example.com/apps/mcp/` as its URL.
2. Authentication: **Sign in** (OAuth). ChatGPT identifies itself with the client identity document published at `chatgpt.com`; the app downloads that document to learn the redirect URIs it registered. No headers, no app password.
3. **Connect**: your Nextcloud opens, you log in and click **Allow**.

`chatgpt.com` is allowed by default, so an installation that was never configured already accepts ChatGPT. If an administrator narrowed the list to other hosts, ChatGPT is refused with `invalid_client` before the login page opens — ask them to add `chatgpt.com` back in *Administration settings → MCP for Cloud → OAuth clients → Allowed client hosts*.

### Gemini CLI

Two steps, one from the administrator and one from the user, with no terminal on the server.

**Administrator** — *Administration settings → MCP for Cloud → OAuth clients*:

1. Tick **Allow local programs (native client)**. It is off by default.
2. The section then reveals the `client_id` to copy — `nextcloud-mcp-native` — and the redirect URIs it accepts.

**User** — create or edit `~/.gemini/settings.json` on your own machine:

```json
{
  "mcpServers": {
    "nextcloud": {
      "url": "https://cloud.example.com/apps/mcp/",
      "oauth": {
        "clientId": "nextcloud-mcp-native"
      }
    }
  }
}
```

3. In Gemini CLI, run `/mcp auth` (or `/mcp auth nextcloud`).
4. Your Nextcloud opens in the browser: log in and click **Allow**. Gemini CLI is listening on a free port it picked itself, so the browser returns to `http://localhost:<port>/oauth/callback`. The app accepts `http://localhost/oauth/callback`, `http://127.0.0.1/oauth/callback` and `http://[::1]/oauth/callback`, and ignores the port for loopback addresses (RFC 8252 7.3), so the random port still matches.

Why a built-in client: Gemini CLI has no published client identity document, so the app ships one fixed public client for local programs. Its id is the same for everyone on the instance, and that is safe because it grants nothing by itself — the login, the eligibility, the personal connection, the administrator's grants, the consent screen and PKCE all still apply. Turning the switch off also stops the client from exchanging an authorization code and from refreshing a token.

### Self-hosted harnesses (custom redirect URI)

For an MCP harness you run yourself (on your own domain) that supports OAuth and lets you type a `client_id`, but publishes no client identity document of its own. A harness that does publish one only needs its host added to **Allowed client hosts**.

**Administrator** — *Administration settings → MCP for Cloud → OAuth clients*:

1. Under **Self-hosted clients (custom redirect URIs)**, click **Add client**. There are none by default, and none is accepted until one is added.
2. Give it a **Name**, for example `QwenPaw`. People see this name on the consent screen ("Allow QwenPaw to access MCP with your account?") and in their connections. It must be unique and at most 64 characters.
3. In **Accepted redirect URIs**, enter the harness's callback URL, one per line, exactly as the harness sends it (for example `https://harness.example.com/oauth/callback`), and click **Save**. Each one must be an absolute `https` URI without user name, `*` or `#fragment`, up to 2000 bytes; plain `http` is accepted only for loopback addresses (`127.0.0.1`, `localhost`, `[::1]`). From 1 to 20.
4. Copy the `client_id` shown after saving, for example `nextcloud-mcp-custom-3f9c2a7b1d04`. Each client gets its own random id, which does not change when it is renamed.

Add one client per harness: each has its own name, redirect URIs, **Enabled** setting and `client_id`, so one can be turned off or deleted without touching the others. At most 20 clients.

**In the harness**: add an MCP server with the URL `https://cloud.example.com/apps/mcp/`, choose OAuth, and set the client id to the copied `client_id` with no client secret (it is a public client with PKCE). Connecting opens your Nextcloud: log in and click **Allow**; the consent screen shows the client's name, says it was added by your administrator, and names the host it returns to.

The redirect URI has to match one of that client's URIs character for character — a different path, query, **port** (also on `127.0.0.1`, `localhost` and `[::1]`: register `http://127.0.0.1:8080/cb` and only port 8080 returns) or trailing slash, or another client's URI, is refused before the login page. Unticking **Enabled**, deleting the client or removing one of its URIs revokes every connection, code and refresh token of that client, and only of that client (the same people's other clients stay connected): the change and the deletion are one all-or-nothing step, so if the server cannot delete them the change is not saved either. A consent page that was already open, a code exchange or a refresh that started before the change never succeeds after it, and a client that is turned on again, or a URI that is added back, does not bring an old connection or an old consent page back: connect again. Renaming it, adding a URI or enabling it signs no one out. A save made from an out-of-date page (another window or administrator saved first) is refused and the page reloads, so it can never turn a client back on or put a removed URI back. The `client_id` grants nothing by itself: the login, eligibility, personal connection, administrator grants, consent and PKCE all still apply.

### Administrators: OAuth clients

*Administration settings → MCP for Cloud → OAuth clients* decides which clients may connect, without any terminal step:

- **Allowed client hosts** — the hosts whose published client identity document the app is willing to download, separated by commas; `claude.ai` and `chatgpt.com` by default. Exact host names only: no `https://`, no port, no path, no `*`, and at least one host has to stay. The host is the one in the URL the client uses as its `client_id`. Saving replaces the whole list. Removing a host revokes its existing connections, pending consent pages, authorization codes, access tokens and refresh tokens. Adding the host again requires a new authorization; old credentials remain revoked.
- **Allow local programs (native client)** — enables the `nextcloud-mcp-native` client described above and shows the `client_id` and the accepted redirect URIs to copy.
- **Self-hosted clients (custom redirect URIs)** — the clients described above, each with its name, **Enabled** setting, `client_id` and the exact redirect URIs it may return to, port included.

How the three kinds of client differ: a client that publishes an identity document (Claude, ChatGPT) must have its host in **Allowed client hosts**; the **native client** (Gemini CLI and other local programs) is one fixed client that may return only to `http://localhost`, `http://127.0.0.1` or `http://[::1]` at `/oauth/callback` and may choose its port, because it cannot know it in advance (RFC 8252 7.3); a **self-hosted client** returns only to the exact URIs the administrator registered for it and never gets the free-port exception. App passwords (HTTP Basic) are independent of every OAuth client: deleting a client does not revoke them, and they are revoked in *Personal settings → Security*.

These controls are administrator-only and CSRF-protected, and they report a refused save. A configuration you set yourself is not overwritten by the defaults: an `oauth_client_hosts` value saved before 0.8.0 keeps being used as it is.

### Other MCP clients (app password)

Create an app password in *Personal settings → Security*, enable the connection in *Personal settings → MCP for Cloud*, then configure the client with the URL above and HTTP Basic auth (`username:app-password`). Quick check:

```bash
curl -u 'alice:APP-PASSWORD' \
  -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"curl","version":"0"}}}' \
  https://cloud.example.com/apps/mcp/
```

### Revoking access

- **User**: *Personal settings → MCP for Cloud → Disconnect* blocks the next request and revokes OAuth tokens. The same page lists the user's own OAuth clients (client, signed in, expires) with **Revoke** for each one. App passwords are revoked in *Security*.
- **Admin**: remove eligibility (individually or by removing the group grant / group membership) or turn the service off. Both apply on the next request. *Administration settings → MCP for Cloud → Active connections* lists every OAuth connection (user, client, signed in, expires) and revokes one, or all of a user, at once; the user can sign in again while they may connect.

## 🔒 Security

- **Sign in with your own Nextcloud account** (OAuth for claude.ai and friends, app passwords for other clients) — no shared passwords, no broad tokens, nothing leaves your server that the admin did not allow.
- **Admin in control:** service switch, per-user eligibility, user × permission matrix and group grants; every write is off until granted, and individual overrides always win.
- **Nextcloud ACLs always apply;** an optional per-resource scope can narrow access, and system-tag exclusions hide sensitive files completely (fail closed).
- **Nothing is written without your explicit confirmation** (`confirm: true`); the server keeps no approval state, tokens or records.

[Security model, guarantees, limits and exclusions in the feature reference](docs/en/features.md#security)

## 🛠️ Development

Read the [contribution guide](CONTRIBUTING.md) (also in [Português (Brasil)](CONTRIBUTING.pt-BR.md), [Español](CONTRIBUTING.es.md), [Deutsch](CONTRIBUTING.de.md)) before proposing a substantial change. Quick start: `cd mcp && composer install`. Developer documentation: [docs/en/README.md](docs/en/README.md).

## 📜 Changelog

See [`CHANGELOG.md`](CHANGELOG.md).

## ⚖️ License

AGPL-3.0-or-later, with the additional section 7(b) attribution term in [NOTICE](NOTICE). The complete license is in [LICENSES/AGPL-3.0-or-later.txt](LICENSES/AGPL-3.0-or-later.txt). Preserve the Sintax attribution in the administration page, documentation and copyright notices when redistributing or making modified versions available over a network.

## 🙌 Credits

The package includes Smalot PdfParser, Symfony Polyfill Mbstring and the Composer autoloader. See versions, licenses, copyright and development dependencies in [THIRD-PARTY-NOTICES.md](mcp/THIRD-PARTY-NOTICES.md).

**Contributors:**

- @Beluluz (HTML mail drafts, [#30](https://github.com/sintax-tech/mcp-for-nextcloud/issues/30))
- @cfriedrichh (saving mail attachments to Files, [#36](https://github.com/sintax-tech/mcp-for-nextcloud/issues/36))
- @johkoenig (file read limit, now configurable, [#33](https://github.com/sintax-tech/mcp-for-nextcloud/pull/33); Team folder moves, server icons and Mail synchronization guidance, [#46](https://github.com/sintax-tech/mcp-for-nextcloud/pull/46), [#51](https://github.com/sintax-tech/mcp-for-nextcloud/pull/51), [#54](https://github.com/sintax-tech/mcp-for-nextcloud/pull/54), [#60](https://github.com/sintax-tech/mcp-for-nextcloud/pull/60); changelog in the app manager, [#32](https://github.com/sintax-tech/mcp-for-nextcloud/issues/32))
- @marcjoancr (capability-module architecture proposal, [#14](https://github.com/sintax-tech/mcp-for-nextcloud/pull/14))
- @matt-ek (German translation, [#10](https://github.com/sintax-tech/mcp-for-nextcloud/issues/10); hidden-tags audit, [#4](https://github.com/sintax-tech/mcp-for-nextcloud/issues/4))
- @michael-heuer (ODS text extraction, [#79](https://github.com/sintax-tech/mcp-for-nextcloud/pull/79))
- @mturgeonferland (subtasks in the Tasks tools, [#18](https://github.com/sintax-tech/mcp-for-nextcloud/pull/18); code basis for task status support, [#29](https://github.com/sintax-tech/mcp-for-nextcloud/pull/29))
- @NightDragon1 (root visibility check, [#5](https://github.com/sintax-tech/mcp-for-nextcloud/pull/5))
- @nkboedecker (subscribed calendars, [#51](https://github.com/sintax-tech/mcp-for-nextcloud/pull/51))
- @Roman991 (Deck label management, [#37](https://github.com/sintax-tech/mcp-for-nextcloud/pull/37))
- @Zegorax (OAuth clients registered by the administrator, [#8](https://github.com/sintax-tech/mcp-for-nextcloud/pull/8))

## About Sintax

Built and maintained by [Sintax](https://sintax.tech).

- Website: https://sintax.tech
- GitHub: https://github.com/sintax-tech
- Contact: contato@sintax.tech
- Other Nextcloud apps by Sintax: [MCP for Cloud](https://apps.nextcloud.com/apps/mcp) · [Audiolog](https://apps.nextcloud.com/apps/audiolog)
