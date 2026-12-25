# Mail agent and message gateway

Tiny Tickets core no longer speaks SMTP or IMAP. It renders notifications, queues them in the outbox against a tenant **mail account** (one sender/mailbox email address per account) and exposes a token-authenticated message-gateway API. A separate CLI process, `bin/mail-agent`, leases queued messages, delivers them through locally configured SMTP accounts, retries transient failures and reports sent/failed status. Its IMAP polling is used **only** to inspect mail-daemon delivery-status notifications (DSNs/bounces) for undelivered mail.

```text
ticket/event --> core NotificationService --> outbox.json (queued, queueId/messageId)
                                                   ^
                                                   | lease / ack / fail / bounce (Bearer API token)
                                                   |
                                      bin/mail-agent --> SMTP (account config)
                                                   +--> IMAP (DSN/bounce checks + filter plugins)
```

This keeps mail network access/credentials in a DMZ-friendly process, lets operators replace SMTP/IMAP with their own agent against the API, and keeps core focused on queues and message state.

## Mail accounts, outbox and support queues

- **Mail accounts** (legacy class/API naming `MailQueue` / `/api/mail-queues`; preferred alias `/api/mail-accounts`) are central kernel sender/mailbox identities. Fields: account name, From/mailbox address, enabled, default notification account, outbound capability and inbound capability. They do not store SMTP/IMAP credentials and are not support queues.
- **Bulk import/export:** `#/admin/mail` provides **Import**, **Export CSV** and **Export JSON** buttons (admin `core:admin.mail`). `GET /api/mail-accounts/export?format=csv|json` downloads portable account rows (`name`, `email`, `enabled`, `isDefault`, `outboundEnabled`, `inboundEnabled`; no internal ids, tenant ids, timestamps or credentials). `POST /api/mail-accounts/import` accepts a multipart `file` (CSV or JSON, max 2 MB / 1000 rows; optional `dryRun=1`), matches existing accounts by mailbox email and updates them, creates new accounts, enforces a single default and returns `{format,total,created,updated,skipped,errors,errorCount,dryRun}`. Legacy `/api/mail-queues/export|import` aliases exist.
- **Agent config generator:** `#/admin/mail` -> **Agent config** opens a guided modal that builds a ready-to-fill `mail-agent.json` in the browser from the selected profile (Tiny Tickets notifications `core` with `mail_gateway` token / `core:message_gateway` role, or Sale Sail CRM `sale_sail` with `sale_sail_mail_gateway` token / `app:sale_sail:mail_agent` role and `mailProfile: "sale_sail"`), compatible active API-only service accounts, enabled outbound mail accounts and non-secret SMTP/IMAP defaults. The admin can create a gateway token for the selected service account inside the modal (plaintext shown once, inserted into the preview, copy-token button; never persisted by core) or paste an existing token/leave `<FILL_API_TOKEN>` for env use. Generated configs contain `<FILL_SMTP_PASSWORD>` / `<FILL_IMAP_PASSWORD>` placeholders - SMTP/IMAP passwords never reach core. Includes preview, Copy JSON and Download JSON plus `chmod 600` / `bin/mail-agent test` instructions. `GET /api/mail-agent/setup?profile=core|sale_sail` returns the non-secret blueprint (profiles, API URL, eligible accounts, compatible service accounts, token type/role and default agent/transport settings) guarded by `core:admin.mail` (service accounts only when the actor can manage users).
- **Outbox** is the actual delivery queue: messages with queueId/mail-account id, lease token, attempts, sent/failed status, bounce state and retry.
- **Applications bind accounts to their own use cases.** In Tiny Tickets, Setup -> Mail accounts owns the transport identities, while Tiny Tickets -> Notification settings chooses the app default mail account plus optional per-support-queue account and inbound eligibility. Support queues themselves are configured in Tiny Tickets -> Support queues over shared Teams & groups; routing strategy is TT-owned. Sale Sail binds a default shared account under **Administration -> Messaging -> Sale Sail mail** (`#/admin/sale-sail/mail`) for plain-text CRM mail.
- Resolution order for Tiny Tickets notifications: per-support-queue linked account -> Tiny Tickets app default account -> mail account marked default -> first enabled outbound account. Legacy fallback to first enabled account remains for migrated data.
- **Support queues cannot currently receive mail from distinct agents.** A support queue is a workflow routing/ownership queue. The existing inbound agent skeleton only appends a requester reply to an existing incident when In-Reply-To/References matches a prior notification Message-ID and sender matches the requester; it never creates tickets or routes to a support queue.


## Setup checklist

1. **Mail account**: in **Setup -> Mail accounts & delivery** (`#/admin/mail`), create/edit the tenant mail account (or use **Import**/**Export CSV** for bulk setup/backups). An account is associated 1:1 with one mailbox/From address (default `no-reply@<slug>.example` is created automatically, marked default and outbound). Mark additional accounts inbound-capable only when an agent/app binding needs that capability.
2. **Gateway user and token**:
   - Create a tenant-bound service account with the `message_gateway` role (for example `mail-agent@example.org`). In an LDAP tenant provision it from a directory entry and set account type **Service account** (forced API-key-only); in a local tenant create a local service account without a password.
   - Create a token of type **Mail gateway** when prompted (or under **Users & roles -> API tokens**). The plaintext token `tt_...` is shown once; only its SHA-256 hash is stored.
3. **Agent config** with the API URL/token and account SMTP/IMAP credentials (chmod `600`). Use **Agent config** on `#/admin/mail` to generate the config from current accounts and a selected gateway service account, then fill the password placeholders.
4. Run `bin/mail-agent` as a service or via cron/systemd. One agent per mailbox is recommended; distributed agents are safe at the queue level via leases, but duplicate agents serving the same mailbox can race leases.

## Agent configuration

Example `/etc/tiny-tickets/mail-agent.json`:

```json
{
  "apiUrl": "https://tickets.example.org/tickets/api",
  "token": "tt_replace_with_gateway_api_token",
  "agentName": "mail-agent-1",
  "pollInterval": 30,
  "leaseBatch": 20,
  "leaseSeconds": 300,
  "maxAttempts": 3,
  "retryDelaySeconds": 3,
  "stateFile": "/var/lib/tiny-tickets-mail-agent/state.json",
  "logFile": "/var/log/tiny-tickets-mail-agent.log",
  "accounts": [
    {
      "id": "noreply",
      "email": "no-reply@example.org",
      "fromName": "Example Service Desk",
      "smtp": {
        "host": "smtp.example.org",
        "port": 587,
        "encryption": "tls",
        "tlsVerify": true,
        "username": "no-reply@example.org",
        "password": "smtp-app-password",
        "timeout": 10
      },
      "imap": {
        "host": "imap.example.org",
        "port": 993,
        "encryption": "ssl",
        "tlsVerify": true,
        "username": "no-reply@example.org",
        "password": "imap-app-password",
        "folder": "INBOX",
        "timeout": 10
      },
      "filters": [
        {
          "command": "/usr/local/bin/my-outbound-filter",
          "args": ["--policy", "default"],
          "timeout": 5,
          "onError": "accept"
        }
      ]
    }
  ]
}
```

- `apiUrl` can include a subdirectory and ends in `/api`; alternatively use `baseUrl` (e.g. `https://tickets.example.org`) plus optional `basePath` (e.g. `/tickets`). `TINY_TICKETS_URL`/`TINY_TICKETS_TOKEN` environment variables are fallbacks.
- `smtp.encryption`: `tls` (STARTTLS), `ssl` (implicit TLS) or `none`; `tlsVerify` controls certificate validation.
- SMTP AUTH uses SASL PLAIN or LOGIN when `username` is present.
- The agent only leases outbox messages whose mail account email matches a configured account email; aliases, extra recipient rules or custom mail backends belong in your own agent/filter extensions.
- The `Message-ID` generated by core for each queued message is preserved in the MIME message so a DSN bounce can be matched back to the original outbox message.

### Commands

```sh
bin/mail-agent --config /etc/tiny-tickets/mail-agent.json test    # validate config + API token/queues
bin/mail-agent --config /etc/tiny-tickets/mail-agent.json once    # one poll cycle
bin/mail-agent --config /etc/tiny-tickets/mail-agent.json run     # foreground daemon loop
bin/mail-agent --config /etc/tiny-tickets/mail-agent.json queues  # print queues visible to token
```

Systemd unit example:

```ini
[Unit]
Description=Tiny Tickets mail agent
After=network-online.target

[Service]
ExecStart=/var/www/tiny-tickets/bin/mail-agent --config /etc/tiny-tickets/mail-agent.json run
Restart=always
User=tiny-tickets-mail
NoNewPrivileges=true
PrivateTmp=true
ProtectSystem=strict
ReadWritePaths=/var/lib/tiny-tickets-mail-agent /var/log

[Install]
WantedBy=multi-user.target
```

## Queue, delivery and retry behaviour

- Tiny Tickets notification messages are queued as plain-text + HTML and are no-reply (`Reply-To` is empty); customer messages contain only a generic incident pointer/status and reply text explicitly marked as via email. Sale Sail CRM mail uses a separate message store and is **plain text only**: reps and managers send their own drafts directly (`draft -> queued`; no mail approval step), lease payloads set `textOnly: true` with no HTML part, preserve To/Cc and reply headers, and may carry protected attachments.
- `bin/mail-agent` leases a batch (`POST /api/agent/mail/lease`), sends each message and reports `ack` (sent) or `fail` (after local retries). Core outbox statuses: `queued`, `leased`, `sent`, `failed`.
- Agent retries transient SMTP failures automatically (`maxAttempts`, `retryDelaySeconds`) and writes errors to its log; a final failure is reported to core as `failed` and appears as a failed marker/timeline event on the ticket and in the Email log.
- **Bounce/DSN checking**: the agent polls each account's IMAP folder for new mail, extracts `Message-ID` values and DSN diagnostics (`Final-Recipient`, `Diagnostic-Code`), and calls `POST /api/agent/mail/bounce`. Core matches the original `Message-ID` and marks that message `failed` with the diagnostic. IMAP state (`UIDVALIDITY`/last UID) is tracked in `stateFile`; processed messages are marked seen by default (`imap.markSeen: false` to change). It never deletes mail.
- Email log **Retry** (`POST /api/notifications/{id}/retry`) requeues a non-sent message (`queued`) for the next agent poll.

## Filter plugins ("milter-style")

Per-account `filters` run in order before outbound delivery (and are used by the inbound skeleton). A filter is an executable in any language receiving a JSON envelope on stdin:

```json
{
  "direction": "outbound",
  "agent": "mail-agent-1",
  "account": { "email": "no-reply@example.org" },
  "message": { "id": "msg_...", "toEmail": "...", "subject": "...", "textBody": "...", "htmlBody": "...", "messageId": "<...@...>" }
}
```

It writes a JSON decision on stdout:

```json
{"action": "accept"}
```

or `{"action": "drop", "reason": "..."}`, `{"action": "reject", "reason": "..."}`, optionally with `"message": { ... }` to replace the message object for subsequent filters/delivery. On timeout/crash the configured `onError` action (`accept` fail-open by default, or `reject`) is used and the error is logged. Outbound `drop` acknowledges the message with transport `filter-drop`; `reject` reports failure with transport `filter`.

## Sale Sail plain-text CRM mail profile

`bin/mail-agent` can also deliver Sale Sail CRM mail from its own message store without touching Tiny Tickets notification outbox messages. Set `"mailProfile": "sale_sail"` (or `"saleSailMail": true`) in the agent config and use a service account with the `app:sale_sail:mail_agent` role and a **Sale Sail mail gateway** (`sale_sail_mail_gateway`) token:

- The same SMTP account credentials and filter plugin config are used; API calls target `/api/sale-sail/agent/mail/*` (`queues`, `lease`, `ack`, `fail`, `bounce`, `heartbeat`) instead of `/api/agent/mail/*`.
- Lease payloads carry `textOnly: true`, plain `textBody`, optional protected attachments (`filename`, `mime`, `contentBase64`) and `toEmails`/`ccEmails`; `MimeBuilder` emits a `text/plain` message wrapped only in `multipart/mixed` when attachments exist, never a `text/html` part. `SmtpClient` sends to all To/Cc recipients.
- Sale Sail settings live at **Administration -> Messaging -> Sale Sail mail** (`#/admin/sale-sail/mail`): default shared sender account, explicit allowed inbound domains, unknown-sender policy (`create_lead` or `ignore`) and read-only known prospect domains derived from company websites and contact/lead emails (free-mail/own domains excluded).
- For CRM inbound filtering, the inbound agent with `"saleSailInbound": true` calls `GET /api/sale-sail/inbound-policy` (or uses the static `domainWhitelist` only for Tiny Tickets core replies) and forwards accepted messages with To/Cc, `inReplyTo`/`references`, Date, converted text body and attachments to `POST /api/sale-sail/inbound`. Sale Sail re-runs policy server-side, converts HTML to plain text, stores attachments on `sale_sail_mail_message` and routes matching threads/leads/contacts/known prospect domains.

## Skeleton inbound agent (not recommended)

`bin/mail-inbound-agent` is a separate isolated script for optional inbound mail experiments. Email is **not** the primary incident channel and inbound parsing is deliberately a minimal, not-recommended skeleton:

- It polls an IMAP folder per account (use a different folder/account from `bin/mail-agent` bounce checking).
- A non-empty `domainWhitelist` is required for core Tiny Tickets reply forwarding; when `"saleSailInbound": true` is set for CRM forwarding, the agent fetches Sale Sail's known/allowed prospect-domain policy and can run with an empty static whitelist (core replies are skipped unless a static whitelist matches).
- It parses full MIME bodies via `MessageParser::parseMessage()` (preferring `text/plain`, converting HTML with `HtmlToText`, preserving reply references and decoded attachments), runs account filter plugins and forwards permitted messages to `POST /api/agent/mail/inbound` (core) and/or `POST /api/sale-sail/inbound` (Sale Sail).
- Core **never creates tickets** from inbound mail. It only appends a public reply when `In-Reply-To`/`References` matches the `Message-ID` of a previously queued notification for an incident **and** the sender email matches the incident requester email. Everything else is ignored; core inbound still does not attach files to incidents.
- **Sale Sail CRM forwarding:** set `"saleSailInbound": true` on an account (or at the top level of the agent config) to post accepted messages to `POST /api/sale-sail/inbound` with To/Cc, reply references, converted text and attachments. Sale Sail de-duplicates by `messageId`, matches stored thread refs -> lead email -> contact email -> known prospect domain (colleagues at a known company domain join the existing company/thread without duplicating it) -> explicit allowed domain, and applies the configured unknown-sender policy (`create_lead`/`ignore`). The token/service account needs `app:sale_sail:inbound.receive` (`app:sale_sail:inbound_agent` role + `sale_sail_inbound` token) or `core:mail.agent`/`mail_gateway` token; forwarding is logged separately (`saleSailForwarded` run stat) and cannot change the core incident reply result. See [`sale-sail.md`](sale-sail.md).

Example config skeleton:

```json
{
  "apiUrl": "https://tickets.example.org/api",
  "token": "tt_mail_gateway_token",
  "agentName": "inbound-agent-1",
  "pollInterval": 30,
  "domainWhitelist": ["example.org", "partner.example"],
  "accounts": [
    {
      "email": "servicedesk@example.org",
      "inboundFolder": "INBOX",
      "imap": { "host": "imap.example.org", "port": 993, "encryption": "ssl", "username": "servicedesk@example.org", "password": "...", "tlsVerify": true },
      "saleSailInbound": false,
      "filters": []
    }
  ]
}
```

## Message-gateway API endpoints (Bearer token, `mail.agent`)

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/api/mail-agent/setup?profile=core\|sale_sail` | Non-secret mail agent setup blueprint: profiles/token types/required roles, API URL, eligible outbound mail accounts, compatible active API-only service accounts, and default agent/transport values (`core:admin.mail`; service accounts only with user-management permission). |
| GET | `/api/agent/mail/queues` | Tenant mail accounts visible to the token (legacy path name; id/name/email/enabled). |
| POST | `/api/agent/mail/lease` | Atomically lease queued messages: `{accountEmails:[...], limit?, leaseSeconds?}`. Expired leases can be reclaimed. |
| POST | `/api/agent/mail/messages/{id}/ack` | Mark leased message sent: `{leaseToken, transport?}`. |
| POST | `/api/agent/mail/messages/{id}/fail` | Mark leased message failed: `{leaseToken, error, transport?}`. |
| POST | `/api/agent/mail/bounce` | Report DSN bounce by `{messageId, recipient?, diagnostic?}`. |
| POST | `/api/agent/mail/heartbeat` | Record agent name/version/accounts/last error heartbeat. |
| POST | `/api/agent/mail/inbound` | Skeleton inbound reply submission `{accountEmail, from, inReplyTo, references, body}`. |
| POST | `/api/sale-sail/inbound` | Sale Sail CRM capture `{from, fromName?, toEmails?/to?, ccEmails?/cc?, subject?, messageId?, inReplyTo?, references?, body/htmlBody, attachments?: [{filename, contentBase64}]}`; use a `sale_sail_inbound` token (`app:sale_sail:inbound.receive`), `sale_sail_mail_gateway` token or `mail_gateway` token. |
| GET | `/api/sale-sail/inbound-policy` | Known prospect domains + explicit allowed domains + unknown-sender policy for inbound agent caching (`app:sale_sail:inbound.receive`, `mail.agent`, `core:mail.agent` or mail manager). |
| GET | `/api/sale-sail/agent/mail/queues` | Shared central mail accounts enabled for Sale Sail outbound delivery (`app:sale_sail:mail.agent` or `core:mail.agent`). |
| POST | `/api/sale-sail/agent/mail/lease` | Lease queued Sale Sail plain-text mail (`textOnly: true`, attachment payloads) for configured account emails. |
| POST | `/api/sale-sail/agent/mail/messages/{id}/ack` | Mark leased Sale Sail message sent `{leaseToken, transport?}`. |
| POST | `/api/sale-sail/agent/mail/messages/{id}/fail` | Mark leased Sale Sail message failed `{leaseToken, error, transport?}`. |
| POST | `/api/sale-sail/agent/mail/bounce` | Mark a Sale Sail message failed from a DSN bounce by original `Message-ID`. |
| POST | `/api/sale-sail/agent/mail/heartbeat` | Record a Sale Sail mail-agent heartbeat. |

Bearer API tokens bypass CSRF (they are not ambient session cookies) and are bound to the owning user's tenant. Tokens are further restricted by their type; mail gateway endpoints require the user to hold the `message_gateway` role and a token granting `mail.agent`.

## Core notifications, mail accounts and unsubscribe (moved from README)

> Reference material moved from the former README during the #75 documentation cleanup; kept here so no detail is lost.

Core renders and queues notifications but **never talks SMTP or IMAP**. Each tenant has one or more **mail queues** (`mail_queues.json`), each associated 1:1 with one mailbox email address (default `no-reply@<slug>.example`). Messages are stored in `outbox.json` with a stable `messageId` and queue email; a message-gateway agent (`bin/mail-agent`, see [`docs/mail-agent.md`](mail-agent.md)) leases queued messages, sends them via its configured SMTP account, retries transient failures locally, reports sent/failed status and polls IMAP only for mail-daemon DSN/bounce notifications. All outbound messages are **no-reply** (`Reply-To` empty) and point generically to the incident in the UI.

**What triggers an email**

- **Customer (requester only, no CC/BCC):**
  - A new incident acknowledgement, when the requester's `notifyRequester` preference is enabled.
  - Public status changes (assigned, in progress, on hold, resolved, closed, reopened, cancelled).
  - A staff public reply **only when explicitly marked as via email** (`viaEmail: true` on the comment); requesters are never emailed their own replies.
- **Staff notifications (new incident / updates):** active assignee and active members of the incident's support group (who have incident-working permissions), excluding the acting user and requester email. New incidents queue `agent_created` mail; status, assignment/support-group changes and public replies queue generic `agent_update` mail. Internal notes are never emailed, even as staff pointers.
- Customer emails contain only the incident number/title/status, the generic portal/privacy/unsubscribe links, and the public reply text that was explicitly marked as via email. Staff emails contain only the incident pointer/title/status/priority and a portal link.

**What emails never include**

- Internal notes, internal resolution notes, assignee names, routing decisions, linked CI details or other incidents (customer mail).
- Sensitive ticket description/note bodies in staff update mail (it is a generic pointer to sign in).
- Tracking pixels, remote images, rewritten links or marketing content. Templates use inline content and local links.

**Outbox, delivery and retries**

- Outbox statuses: `queued` -> `leased` -> `sent` / `failed` (expired leases can be reclaimed). Core attempts no direct delivery and has no background retry worker; the mail agent is responsible for SMTP delivery/retries and reports final failures with error text.
- Queueing creates an internal `notification_queued` timeline event; agent `ack` appends `notification_sent`, and agent `fail`/DSN bounce appends `notification_failed` with a failed marker on the ticket. Outbox list responses mask recipients and omit bodies; `canRetry` is true for non-sent messages.
- A user with `core:admin.notifications` can requeue a failed/queued/leased message from the Email log page via `POST /api/notifications/{id}/retry`; requeuing resets it to `queued` with lease/error cleared. Retrying a sent message returns `409 already_sent`.
- IMAP is used by the agent only to scan for delivery-status notifications and report bounces by original `Message-ID`; the optional `bin/mail-inbound-agent` skeleton is **not recommended**, requires a sender-domain whitelist (or, for `saleSailInbound`, fetches Sale Sail's known/allowed prospect-domain policy and converts HTML parts/attachments before forwarding) and only appends requester public replies whose `In-Reply-To`/`References` match an existing notification. The standalone `mail-agent` profile `saleSailMail`/`mailProfile: "sale_sail"` handles Sale Sail mail leases.
- The Email log page (`#/admin/notifications`) shows masked outbox records; **Mail queues & agents** (`#/admin/mail`) manages tenant queue email addresses and shows agent heartbeats.

**Unsubscribe flow**

1. Customer emails link to `/#/unsubscribe?token=...`; opening the page only shows a confirmation card (GET never changes state).
2. Confirming sends `POST /api/privacy/unsubscribe` with the token (CSRF-protected for browser sessions).
3. On success, `notifyRequester` is set to `false` for that requester on that incident, an `email_unsubscribed` event is added to the public timeline, and further customer emails for the incident are suppressed. Calling it again is safe and reports `alreadyUnsubscribed: true`.

The token is `base64url(tenantId|ticketId)` followed by `.` and an HMAC-SHA256 signature using the application secret from `secrets.json`. It contains only internal IDs and no personal data.

**Privacy page, request centre and retention**

`/#/privacy` is the dedicated sidebar-free privacy page for all apps (tenant/neutral branding, no app shell/sidebar/rail; reachable from the user dropdown in every app) with requester intake (access, portability, erasure, rectification, restriction, objection, consent withdrawal, complaint/other) and signed email status links. Privacy handlers - tenant administrators, `core:governance_manager` and the dedicated `core:governance_privacy_officer` role holding `core:governance.privacy.manage` - work the cross-app queue in Governance -> Privacy & data rights (`#/governance/privacy`): manual identity verification, statutory deadlines/extensions/clock stops, prepared/released short-lived JSON subject exports, cross-app erasure previews with legal-hold override reasons, irreversible anonymisation/redaction and rectification/restriction/consent withdrawal across Tiny Tickets, Doc Drawer, Scope Crepe, Sale Sail, Work Plaza, core accounts and archive stages, with audit history on every action. Restriction flags suppress outbound notification composition and Sale Sail mail sends. Policy defaults live in `config/itsm/privacy.json`; tenant files are `privacy_requests.json` and `privacy_restrictions.json`, included in export/clone (temporary export bundles stripped) and cascade purged. Legacy `app:tiny_tickets:privacy_officer`/`app:tiny_tickets:privacy.manage` role assignments migrate offline with `bin/migrate-governance-privacy-roles`. See [`docs/privacy-requests.md`](privacy-requests.md). Tiny Tickets does not automatically purge incident history outside executed erasure requests; retention and deletion are operator-managed. Protect `outbox.json`, `privacy_requests.json`, `privacy_restrictions.json`, `secrets.json`, `tenant_directories.json` and mail-agent configuration files (credentials) accordingly; mail-agent logs may contain recipient/mail metadata.
