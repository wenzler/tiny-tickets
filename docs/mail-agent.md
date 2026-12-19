# Mail agent and message gateway

Tiny Tickets core no longer speaks SMTP or IMAP. It renders notifications, queues them in the outbox against a tenant **mail account** (one sender/mailbox email address per account) and exposes a token-authenticated message-gateway API. A separate CLI process, `bin/mail-agent`, leases queued messages, delivers them through locally configured SMTP accounts, retries transient failures and reports sent/failed status. Its IMAP polling is used **only** to inspect mail-daemon delivery-status notifications (DSNs/bounces) for undelivered mail.

```text
ticket/event ──► core NotificationService ──► outbox.json (queued, queueId/messageId)
                                                   ▲
                                                   │ lease / ack / fail / bounce (Bearer API token)
                                                   │
                                      bin/mail-agent ──► SMTP (account config)
                                                   └──► IMAP (DSN/bounce checks + filter plugins)
```

This keeps mail network access/credentials in a DMZ-friendly process, lets operators replace SMTP/IMAP with their own agent against the API, and keeps core focused on queues and message state.

## Mail accounts, outbox and support queues

- **Mail accounts** (legacy class/API naming `MailQueue` / `/api/mail-queues`; preferred alias `/api/mail-accounts`) are central kernel sender/mailbox identities. Fields: account name, From/mailbox address, enabled, default notification account, outbound capability and inbound capability. They do not store SMTP/IMAP credentials and are not support queues.
- **Outbox** is the actual delivery queue: messages with queueId/mail-account id, lease token, attempts, sent/failed status, bounce state and retry.
- **Applications bind accounts to their own use cases.** In Tiny Tickets, Setup → Mail accounts owns the transport identities, while Tiny Tickets → Notification settings chooses the app default mail account plus optional per-support-queue account and inbound eligibility. Support queues themselves are configured in Tiny Tickets → Support queues over shared Teams & groups; routing strategy is TT-owned.
- Resolution order for Tiny Tickets notifications: per-support-queue linked account → Tiny Tickets app default account → mail account marked default → first enabled outbound account. Legacy fallback to first enabled account remains for migrated data.
- **Support queues cannot currently receive mail from distinct agents.** A support queue is a workflow routing/ownership queue. The existing inbound agent skeleton only appends a requester reply to an existing incident when In-Reply-To/References matches a prior notification Message-ID and sender matches the requester; it never creates tickets or routes to a support queue.


## Setup checklist

1. **Mail account**: in **Setup → Mail accounts & delivery** (`#/admin/mail`), create/edit the tenant mail account. An account is associated 1:1 with one mailbox/From address (default `no-reply@<slug>.example` is created automatically, marked default and outbound). Mark additional accounts inbound-capable only when an agent/app binding needs that capability.
2. **Gateway user and token**:
   - Create a tenant-bound service account with the `message_gateway` role (for example `mail-agent@example.org`). In an LDAP tenant provision it from a directory entry and set account type **Service account** (forced API-key-only); in a local tenant create a local service account without a password.
   - Create a token of type **Mail gateway** when prompted (or under **Users & roles → API tokens**). The plaintext token `tt_…` is shown once; only its SHA-256 hash is stored.
3. **Agent config** with the API URL/token and account SMTP/IMAP credentials (chmod `600`).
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

- Core queues rendered plain-text + HTML messages; all outgoing mail is no-reply (`Reply-To` is empty) and customer messages contain only a generic incident pointer/status and reply text explicitly marked as via email.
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
  "message": { "id": "msg_…", "toEmail": "…", "subject": "…", "textBody": "…", "htmlBody": "…", "messageId": "<…@…>" }
}
```

It writes a JSON decision on stdout:

```json
{"action": "accept"}
```

or `{"action": "drop", "reason": "…"}`, `{"action": "reject", "reason": "…"}`, optionally with `"message": { ... }` to replace the message object for subsequent filters/delivery. On timeout/crash the configured `onError` action (`accept` fail-open by default, or `reject`) is used and the error is logged. Outbound `drop` acknowledges the message with transport `filter-drop`; `reject` reports failure with transport `filter`.

## Skeleton inbound agent (not recommended)

`bin/mail-inbound-agent` is a separate isolated script for optional inbound mail experiments. Email is **not** the primary incident channel and inbound parsing is deliberately a minimal, not-recommended skeleton:

- It polls an IMAP folder per account (use a different folder/account from `bin/mail-agent` bounce checking).
- A non-empty `domainWhitelist` is required; messages from other sender domains are ignored.
- It runs account filter plugins and forwards accepted messages to `POST /api/agent/mail/inbound`.
- Core **never creates tickets** from inbound mail. It only appends a public reply when `In-Reply-To`/`References` matches the `Message-ID` of a previously queued notification for an incident **and** the sender email matches the incident requester email. Everything else is ignored. Attachments are not supported.
- **Optional Sale Sail CRM forwarding:** set `"saleSailInbound": true` on an account (or at the top level of the agent config) to also post each whitelisted, filter-accepted message to `POST /api/sale-sail/inbound`. Sale Sail uses it as an inbound email activity on an existing lead matched by sender email, or creates an isolated prospect company/contact/lead for an unknown sender; `messageId` de-duplicates retries. Forwarding happens after the core inbound attempt, is logged separately (`saleSailForwarded` run stat) and cannot change the core incident reply result. The token/service account needs `app:sale_sail:inbound.receive` (assign the `app:sale_sail:inbound_agent` role and use a dedicated `sale_sail_inbound` API token) or `core:mail.agent` (for example a `core:message_gateway` service account with a `mail_gateway` token). See [`sale-sail.md`](sale-sail.md).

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
      "imap": { "host": "imap.example.org", "port": 993, "encryption": "ssl", "username": "servicedesk@example.org", "password": "…", "tlsVerify": true },
      "saleSailInbound": false,
      "filters": []
    }
  ]
}
```

## Message-gateway API endpoints (Bearer token, `mail.agent`)

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/api/agent/mail/queues` | Tenant mail accounts visible to the token (legacy path name; id/name/email/enabled). |
| POST | `/api/agent/mail/lease` | Atomically lease queued messages: `{accountEmails:[...], limit?, leaseSeconds?}`. Expired leases can be reclaimed. |
| POST | `/api/agent/mail/messages/{id}/ack` | Mark leased message sent: `{leaseToken, transport?}`. |
| POST | `/api/agent/mail/messages/{id}/fail` | Mark leased message failed: `{leaseToken, error, transport?}`. |
| POST | `/api/agent/mail/bounce` | Report DSN bounce by `{messageId, recipient?, diagnostic?}`. |
| POST | `/api/agent/mail/heartbeat` | Record agent name/version/accounts/last error heartbeat. |
| POST | `/api/agent/mail/inbound` | Skeleton inbound reply submission `{accountEmail, from, inReplyTo, references, body}`. |
| POST | `/api/sale-sail/inbound` | Optional Sale Sail CRM capture `{from, fromName?, subject?, messageId?, body}` (separate Sale Sail module; use a `sale_sail_inbound` token with `app:sale_sail:inbound.receive` or a `mail_gateway` token with `core:mail.agent`). |

Bearer API tokens bypass CSRF (they are not ambient session cookies) and are bound to the owning user's tenant. Tokens are further restricted by their type; mail gateway endpoints require the user to hold the `message_gateway` role and a token granting `mail.agent`.
