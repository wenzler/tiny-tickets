# Doc Drawer external connectors

Doc Drawer can embed read-only data from admin-managed external systems in Markdown pages through a tenant-scoped server-side proxy. Connectors cover Jira Cloud/Server issues (JQL, project and issue queries), generic HTTP/JSON endpoints and generic sanitized HTML snippets. Document content can reference only a configured connector and named operation with scalar params; it can never supply an arbitrary URL, header or credential.

## Policy and security configuration

`config/itsm/drawer_connectors.json` (`drawer_connectors.security`) controls installation-wide connector guards:

- `requireHttps` (default `true`): external connector URLs must use HTTPS unless `allowInsecureHttp` is explicitly enabled.
- `allowInsecureHttp` (default `false`): test/local-development override for HTTP connectors; keep off in production.
- `allowPrivateNetworks` (default `false`): blocks loopback, private, link-local, reserved, multicast and cloud-metadata addresses/domains (`localhost`, `*.localhost`, `*.local`, `*.internal`, `metadata`) and DNS results resolving to them.
- `allowedRequestHeaders` (default `Accept`, `X-API-Version`, `X-Atlassian-Token`): admin-managed static request header allowlist; reserved headers (`Authorization`, `Host`, `Cookie`, `Content-Length`, `Connection`, `Proxy-Authorization`, `Transfer-Encoding`) are always rejected.
- `allowedApiKeyHeaders` (default `X-API-Key`, `X-Auth-Token`): allowed header names for API-key authentication.
- `timeoutSeconds` (default 5), `maxResponseBytes` (default 262144), `maxRows` (default 200), `maxColumns` (default 40), `rateLimitPerMinute` (default 30):
  bounded proxy execution and normalization limits.
- `htmlAllowedTags`: strict HTML allowlist used by the server-side sanitizer.

The proxy never follows redirects, verifies TLS peers, strips credentials and raw upstream bodies from errors/audit, and treats non-2xx, invalid JSON, oversized bodies and malformed responses as sanitized `502` errors (`drawer_connector_upstream_error`, `drawer_connector_invalid_response`, `drawer_connector_response_too_large`, `drawer_connector_unreachable`).

## Connector definitions (`drawer_connectors.json`)

Connectors are managed by tenant administrators/drawer managers with `app:doc_drawer:drawer.manage` from **Doc Drawer home -> Connectors**, or through the API:

- `name` (unique per tenant), `type` (`jira`, `http_json`, `html`), `description`, `baseUrl` (HTTPS origin plus optional base path; no query/fragment/userinfo), `active`, `rateLimitPerMinute`.
- `authMode`: `none`, `bearer`, `basic` (username + password/API token) or `api_key` (API key header from `allowedApiKeyHeaders`).
- `headers`: optional static headers restricted to `allowedRequestHeaders`.
- `operations`: up to 20 read-only operations:
  - `id`, `label`, `method` (`GET` or `POST`; HTML connectors are GET-only), `path` (relative path starting with `/`; absolute URLs, `..`, query strings, fragments and backslashes are rejected), `query` (map of template strings), `bodyTemplate` (POST JSON template using `{{param}}` placeholders), `dataPath` (dot path to array/object in JSON response), `columns` (`[{key,label}]` with dot paths), `requiredParams`.
  - Placeholders use `{{param_name}}`; params are scalar values up to 500 chars and only names used by the operation are allowed. Path placeholders are URL-encoded, query values built with `http_build_query`, and body placeholders JSON-string escaped.
- Jira connectors with no explicit operations get built-in `search` (JQL), `project` and `issue` operations returning Key/Summary/Status/Type/Priority/Assignee/Updated columns from `/rest/api/2/search` and `/rest/api/2/issue/{key}`; custom base URL path prefixes are supported. OAuth/service-account token exchange can be added later; current auth supports basic (email/API token) and bearer PATs.

Credentials are entered write-only in the admin form/API (`credentials: {token, username, password, apiKey}`), encrypted at rest with AES-256-GCM using `Crypto` and the application secret (`credentialCiphertext`), and never returned by API responses, audit entries, logs or tenant export bundles. Updating a connector with blank credential fields keeps the existing encrypted values; changing auth mode requires new credentials. Multiple managers can share and rotate the stored credential.

## Proxy execution and embed blocks

Markdown pages embed connectors with:

`:::connector{"connector":"dcon_...","operation":"search","params":{"jql":"project = OPS"},"mode":"snapshot","title":"Optional title"}`

- `mode` defaults to `snapshot`: during page save/revision creation the server invokes the configured operation once, stores the normalized payload in the immutable revision `connectorSnapshots` (keyed by source line) and includes it in the revision hash and signed snapshot manifest `connectorSnapshots` content. Later upstream changes do not alter the frozen revision; workflow approval covers the snapshot payload. Snapshot fetch failures reject the save with `422 validation_failed` (`fields.markdown`).
- `mode` `live`: not fetched during save; page view calls `POST /api/drawer/nodes/{id}/connectors/{connectorId}/invoke` through the proxy after normal page/drawer view ACL checks. Live responses are excluded from revision snapshots/manifests and the UI displays a clear **Live data** badge; snapshot blocks display **Snapshot**.
- JSON responses normalize to `{kind:"table", columns:[{key,label}], rows:[{key:value}], total, truncated}` and render in the page as accessible Bootstrap Tables with escaped cell values. Unconfigured fields are not projected; values are truncated at 2000 chars and rows/columns capped by security limits.
- HTML connector responses normalize to `{kind:"html", html}` after strict server-side sanitization: dangerous elements (`script`, `style`, `iframe`, `object`, `embed`, `svg`, `math`, `form`, `template`, `noscript`, `link`, `meta`, `base`) are removed with content; only allowlisted tags survive; event/style attributes are stripped; links allow only `https://`/`mailto:` and receive `rel="noopener noreferrer" target="_blank"`; text is entity-normalized and escaped. The UI renders sanitized HTML inside a sandboxed `<iframe sandbox="" referrerpolicy="no-referrer">`.
- Errors render a clear warning in the embed (never credentials or raw upstream bodies). Connector blocks inside fenced code blocks remain literal examples. Malformed embed config or unknown operation/param returns validation errors.
- The editor adds **Insert connector**, listing active connector options (id/name/type/descriptions/operation params hints only, no base URLs or credentials) with operation, snapshot/live mode, title and JSON params fields.

## APIs

| Method | Endpoint | Purpose |
| --- | --- | --- |
| GET | `/api/drawer/connectors` | List tenant connectors with masked credential state, last test and security limits (`drawer.manage`). |
| GET | `/api/drawer/connectors/options` | Active connector metadata/operations for embed authors (no base URL or credentials). |
| POST | `/api/drawer/connectors` | Create connector with encrypted write-only credentials. |
| GET | `/api/drawer/connectors/{id}` | Show sanitized connector metadata. |
| PATCH | `/api/drawer/connectors/{id}` | Update connector; blank credentials preserve encrypted values. |
| DELETE | `/api/drawer/connectors/{id}` | Delete connector definition (audit remains, snapshots still render). |
| POST | `/api/drawer/connectors/{id}/test` | Test an operation/params through the proxy and record masked `lastTest` + audit. |
| GET | `/api/drawer/connectors/audit` | Recent connector changes, tests and calls (newest first, optional `connectorId`, `limit`). |
| POST | `/api/drawer/nodes/{id}/connectors/{connectorId}/invoke` | Live embed proxy call with page/drawer view ACL enforcement. |

Per-connector rate limiting uses a fixed one-minute window stored in `drawer_connector_usage.json` and returns `429 drawer_connector_rate_limited`. Audit entries live in `drawer_connector_audit.json` (bounded to the last 1000 entries) with action (`connector_created`/`updated`/`deleted`/`tested`/`invoked`), connector id/name/type, operation, mode/node, actor, upstream HTTP status, row count, duration, error code and safe summary; secrets, raw params and raw upstream bodies are never logged.

## Built-in Scope Crepe connectors

The connector registry also exposes internal, credential-free Scope Crepe connectors through the same `:::connector` snapshot/live embed framework and `POST /api/drawer/nodes/{id}/connectors/{connectorId}/invoke` proxy:

- `scope_crepe.project_items` - accessible project work items with optional filters `projectId` (required), `sprintId`, `type`, `status`, `assigneeId` and `search`.
- `scope_crepe.backlog` - accessible project backlog table with the same filters plus bounded ordering `order` (`rank` default, `reference`, `priority`, `status`, `updated`, `title`) and `direction` (`asc`/`desc`; `updated` defaults to `desc`).

Embed syntax supports top-level filter fields (as well as a nested `params` object) and defaults the operation to `items`:

`:::connector{"connector":"scope_crepe.project_items","projectId":"prj_...","type":"story","status":"ready","mode":"snapshot","title":"Project items"}`

- Execution uses the internal `WorkItemService` and `ProjectService`, so tenant isolation and `ProjectAccessService` visibility/project-role/ACL rules always apply to the caller. Unauthorized projects return `403 forbidden`; missing projects return `404 project_not_found`; drawers without page view are rejected before execution. No external network or credentials are involved.
- Columns are bounded and escaped: project items show Reference, Type, Title, Status, Priority, Assignee, Sprint, Points and Updated; backlog shows Reference, Type, Title, Status, Priority, Assignee, Sprint, Epic and Points. Rows respect `maxRows`/`maxColumns`, values are stringified/truncated and rendered through Bootstrap Tables.
- Snapshot mode freezes the table into revision `connectorSnapshots` and signed revision/manifest hashes exactly like external snapshot blocks; live mode fetches at view time, shows the **Live data** badge and is excluded from snapshot data. Adding/changing project work items does not alter an approved snapshot.
- `GET /api/drawer/connectors/options` includes built-in definitions (`builtin: true`, operations/allowed-required param metadata, no base URL/credentials) alongside active external connectors; the editor **Insert connector** modal lists them and generates top-level filter config for built-in connectors. The admin **Connectors** manager manages only external connector definitions; built-ins are code-managed and always available.
- Built-in calls are audited (`connectorType: scope_crepe`) and share the connector usage/rate-limit framework. Demo fixtures seed a published **Scope Crepe connector embed verification** page with a frozen `scope_crepe.project_items` snapshot of the `VER` project.

## Tenant lifecycle and transfer

- `drawer_connectors.json` definitions are exported in full/blueprint bundles **without** `credentialCiphertext`/credentials and imported/cloned with fresh connector ids; a bundle warning reminds administrators to reconfigure credentials.
- Markdown `:::connector` embed `connector` ids and revision `connectorSnapshots.connectorId` references are remapped on import/clone; snapshot payloads remain frozen.
- `drawer_connectors.json`, `drawer_connector_audit.json` and `drawer_connector_usage.json` are purged on cascade tenant deletion.

## UI, demo fixture and tests

- **Doc Drawer home -> Connectors** opens the admin manager: connector list (type/auth/active/last test badges, operations, rate limit, base URL, description), create/edit form with write-only auth fields, JSON headers/operations editors, active flag, throttle, test operation/params and test result, plus recent audit table. Test/delete/edit actions are available per row.
- Demo verification fixtures seed an inactive **Example Jira (inactive sample)** connector with no credentials so administrators can inspect the manager and configure/test a real or mock endpoint.
- PHP tests start a local mock HTTP server and cover SSRF/HTTP/private-network validation, permissions, allowed headers/paths/params, AES-GCM credential encryption/write-only API/export stripping, Jira basic auth + JQL/project operations, generic GET query and POST body templates with bearer auth/column projection, strict HTML sanitization, sanitized upstream failures and oversized responses, rate limiting, snapshot-vs-live embed behavior/hash/manifest freezing, audit, HTTP routes, transfer/clone remapping and deletion. DOM tests cover snapshot/live table hydration, sandboxed HTML iframe, error states, fenced examples, admin connector manager create/test/audit flows and editor insert connector modal. Built-in connectors are covered by PHP scope/filter/order/authorization/snapshot/live/audit/route tests and DOM snapshot/live built-in embed + editor insertion tests.
