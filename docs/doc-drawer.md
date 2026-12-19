# Doc Drawer documentation workspace plugin

Doc Drawer is a tenant-configurable Tiny Tickets workspace plugin (brand **Doc Drawer**, rail entry **DD**) for Confluence-style service documentation, maintenance summaries and project status reports. It runs behind the Option B app rail: on `/drawer` routes the whole context sidebar is replaced by the Doc Drawer navigation; Tiny Tickets entries return via the TT rail icon.

## Slice 1 delivered (foundation)

### Drawers, folders, pages and files
- **Drawer spaces** (`DrawerDTO`) have an immutable uppercase key (2–10 chars), name, description, read visibility (`tenant` or `restricted`) and archive flag.
- **Tree nodes** (`DrawerNodeDTO`) are `folder`, `page` or `file`. Pages and folders can nest; files cannot have children.
- The drawer sidebar shows all accessible drawers and the active drawer's nested tree; each drawer page shows a section index of its pages/files.
- **Public within tenant** means every authenticated user in the tenant can read a `tenant` drawer/page/file. Restricted drawers/pages require drawer-scoped reader/author/reviewer/publisher/admin roles (or tenant-wide drawer permissions). No anonymous/public share links exist.
- Tenant deletion includes all drawer JSON files and removes drawer blobs with the tenant tree.

### WYSIWYG Markdown editor and dynamic renderer
- **Editor:** Milkdown Crepe 7.25.0 is bundled locally in `public/assets/vendor/doc-drawer/doc-drawer-editor.js` + `.css` (`MILKDOWN-LICENSE.txt`). No CDN, external requests or runtime build step are needed. The editor exposes WYSIWYG formatting, tables, code blocks, lists and image upload; users do not edit raw Markdown by default (a plain textarea fallback is used only if the browser cannot initialise the editor).
- Paste/drop images upload immediately through `POST /api/drawer/drawers/{id}/images`. Markdown stores stable `drawer-file://<fileId>` references; the editor rewrites them to authenticated content URLs for preview and the renderer does the same on pages.
- **Renderer:** `public/assets/vendor/doc-drawer/doc-drawer-renderer.js` bundles markdown-it 14.1.0 locally. Markdown renders dynamically in the browser; raw HTML is disabled, external links get `noopener noreferrer`, headings receive stable slugs for the **section index**, and `drawer-file://` image references resolve to authenticated file content endpoints.
- No static HTML files are generated as canonical storage.

### Immutable revisions and diff
- Every page save creates a new immutable `DrawerRevisionDTO` in `drawer_revisions.json` with revision number, parent revision, SHA-256 manifest hash (title + Markdown + sorted attachment hashes), author, message, timestamp and attachment metadata snapshot. Old revisions are never modified.
- The page history route `#/drawer/pages/:id/history` lists all revisions and computes a line-by-line client-side diff between any two revisions.
- Page view `#/drawer/pages/:id` renders the current revision with:
  - section index from `h2`–`h4` headings;
  - child **Contents** section index;
  - referenced file list;
  - **Print / PDF** action using CVeditor-style print CSS (`@page A4`, hidden app chrome, repeating table headers, page-break rules). PDF export is browser Print → Save as PDF; **there is no server-side Chrome/Node/PDF renderer**.

### Files and upload limits
- Binary files and inline images are stored content-addressed by SHA-256 under the tenant data tree (`drawer_blobs/<sha256>.bin`, denied web access with `.htaccess`) and served only through permission-checked API endpoints with integrity verification.
- First-class file nodes have immutable versions; uploading a new version creates a new `DrawerFileDTO` id and moves `currentFileId` while previous versions remain downloadable.
- Upload validation uses `config/itsm/drawer.json` (`allowed` extensions/MIME specs, magic checks for images/PDF/ZIP/Office, UTF-8 checks for text, safe filenames, size limit).
- Effective upload limit is `min(config maxBytes, PHP upload_max_filesize, post_max_size - overhead)`. The limits are exposed in meta (`drawerLimits`) and FFI validation returns a clear error. On the local PHP runtime the observed defaults were `upload_max_filesize=2M`, `post_max_size=8M`, `max_file_uploads=20`; production admins can raise those in `php.ini` / PHP-FPM / web-server body limits. Tiny Tickets' existing attachment default is 10 MiB.

### Slice 2: approval workflow and drawer access control

#### Publishing approval (always required)
- Saving a page creates an immutable **draft** revision; it is not visible to readers until it is submitted, approved and published.
- State machine: `draft` → `in_review` → `approved` → `published` with `changes_requested`/`withdrawn` loops; old published revisions become `superseded` and remain in history.
- Readers (no draft visibility) only see `publishedRevisionId`; history/revision APIs for them hide draft/in-review/approved revisions. Authors, reviewers, publishers and admins see the current draft and workflow controls.
- Approval rules:
  - **Normal content:** a non-author `drawer_publisher` or `drawer_admin` must approve; a drawer admin (space owner) or higher tenant-wide admin may self-approve, recorded explicitly as `selfApproved: true` in the revision workflow log.
  - **Restricted content:** only a `drawer_admin` (drawer ACL/scoped role) or higher tenant-wide admin (`drawer.manage`, including tenant administrators) may approve. A drawer admin author may self-approve; non-admin authors cannot.
  - The author cannot approve normal content unless they have drawer-admin authority. Editing a revision in review is blocked (`409 revision_in_review`) until withdrawn.
- `POST /api/drawer/nodes/{id}/workflow` supports `submit`, `withdraw`, `approve`, `reject` (requires a reason), and `publish`. Each transition writes a workflow event (actor, time, note, `selfApproved` on approval) to the immutable revision metadata.
- The page UI shows workflow status/notice, approval info, unpublished-draft warning and action buttons (Edit draft, Submit for review, Withdraw, Approve, Request changes, Publish, Print/PDF). The history page shows statuses, approval records and workflow logs alongside the line diff.

#### Drawer access management (ACL) and AD/LDAP group mappings
- Drawer settings now has an **Access** panel (`PATCH /api/drawer/drawers/{id}/access`) for drawer admins/tenant admins:
  - entries for **Users**, **Tiny Tickets support groups**, and **AD/LDAP directory groups**, each mapped to one of `drawer_reader`, `drawer_author`, `drawer_reviewer`, `drawer_publisher`, `drawer_admin`;
  - validation of roles/principals, up to 200 entries per drawer; the creator receives an initial `drawer_admin` entry;
  - `DrawerAccessService` combines tenant-wide permissions, drawer-scoped role assignments from the Users page, and drawer ACL entries. Roles inherit to all folders/pages/files in the drawer; page-level `restricted` flag is a restrict-only tightening that requires a drawer role.
- AD/LDAP group mappings: directory users' last-synchronised group DNs/names are stored on the user (`directoryGroups` during DirectoryProvisioningService sync), and drawer ACL `directory_group` entries match full DN or CN case-insensitively. Changes apply on the user's next LDAP sign-in/provisioning or after an administrator triggers **Refresh directory groups** (Administration -> Authentication, `POST /api/tenants/{id}/directory/sync-groups`); manual user/group entries apply immediately.
- Drawer editors can toggle **Restricted** on a page in the editor; restricted pages require drawer read scope and drawer-admin approval.

### Roles and scoping foundation
- New roles in `config/itsm/roles.json` / `permissions.json`:
  - `drawer_reader` — `drawer.view`
  - `drawer_author` — `drawer.view`, `drawer.edit`
  - `drawer_reviewer` — `drawer.view`, `drawer.review`
  - `drawer_publisher` — `drawer.view`, `drawer.edit`, `drawer.review`, `drawer.publish`
  - `drawer_admin` — all `drawer.*`
- Tenant administrators hold all `drawer.*` permissions.
- `RoleAssignmentDTO` supports `scopeType=drawer`; user create/update validates the drawer exists in the tenant, and the user form renders a drawer scope selector from `meta.drawers`.
- Drawer access checks live in `DrawerAccessService`: tenant-wide roles or drawer-scoped assignments; tenant-public drawers remain readable by all tenant users.
- **Not yet implemented (later slices):** connectors (Scope Crepe project/backlog first; Jira/generic HTTP/HTML later on backlog). Draw.io in-browser editing is deferred; render-only upload/embed/versioning is implemented in Slice 8.

### Slice 3: page templates

- **Registry:** `config/itsm/drawer.json` (`drawer.templates`) defines built-in Markdown-first starter templates: **Service overview & runbook**, **Maintenance summary / change record**, and **Project status report**. Each template has `id`, `label`, `description`, `titlePrefix`, `icon`, optional expected `headings`, and a Markdown scaffold supporting `{{title}}` and `{{date}}` placeholders.
- **Tenant custom templates:** kept per tenant in `drawer_templates.json` (`DrawerService` built-ins + tenant custom entries). Drawer managers can create, update, activate/deactivate and delete custom templates through `GET/POST /api/drawer/templates` and `PATCH/DELETE /api/drawer/templates/{id}`; built-ins are read-only in tenant storage (`409 drawer_template_builtin`). `DrawerModule::contributeMeta` exposes active templates as `drawerTemplates` when the Doc Drawer plugin is enabled.
- **Creation flow:** the **New document** modal on the Doc Drawer home and drawer space includes a **Template** select (Blank page plus available templates). Selecting a template fills the default title prefix when the title is empty; submitting sends `templateId` with `createDrawerNode`. The backend resolves the active template, renders `{{title}}`/`{{date}}` into the initial immutable revision Markdown, records `Created from template: <label>` as the initial revision message, and leaves title/format completely editable. Invalid/inactive template ids return `422 validation_failed`; folder creation rejects `templateId`. Existing blank-page creation remains unchanged.
- **Template manager UI:** drawer managers get a **Templates** action on Doc Drawer home opening a modal with built-in/custom template list, custom template create/edit/delete, activation state, headings and Markdown scaffold form. Optional heading declarations are metadata only (no mandatory fields or hard validation on page content).
- **Transfer and lifecycle:** custom tenant templates are exported as `drawerTemplates` in blueprints/full bundles, cloned/imported with fresh ids and creator reference remapping, and purged on tenant deletion (`drawer_templates.json`). Built-ins remain configuration and are not exported as tenant data.
- **Demo fixture:** the restricted verification drawer seeds a tenant custom template (`VER service verification runbook`) and a draft page created from it (`VER template verification runbook`) so the template select/manager and rendered scaffold are manually testable.
- **Tests:** PHP covers built-in registry, custom CRUD/validation/permissions, inactive/unknown template handling, scaffold rendering/placeholders/revision message, existing pages surviving template deletion, built-in immutability, export/clone and deletion. DOM covers template selection/default title prefix/payload in the New document modal and tenant template creation through the manager modal.

### Slice 4: tenant transfer, clone and import of Doc Drawer data

- Full tenant exports now carry `drawerDrawers`, `drawerNodes`, `drawerRevisions`, `drawerFiles` and content-addressed `drawerBlobs` (SHA-256 verified base64 payloads; missing or corrupt blobs are skipped with warnings).
- Import/clone rebuilds drawer, node, revision, file and parent/published link ids deterministically; drawer keys that collide with an existing tenant drawer reuse the existing drawer id, while nodes/revisions/files always receive fresh ids. Drawer ACL users and support groups are remapped (missing users/groups are degraded safely with warnings; `directory_group` principal strings are preserved), drawer-scoped role assignments on users are remapped to cloned drawer ids, and workflow/author/uploader references are remapped with fallback to the importing administrator when an actor was skipped.
- Markdown `drawer-file://<fileId>` references and revision attachment manifests are rewritten to cloned file ids; revision hashes are recomputed over the remapped title, Markdown and manifest. Published/superseded/draft/in-review statuses, workflow logs, archived node state and file version history survive round-trips.
- Files whose blob is absent/invalid are skipped without failing the drawer import; blob writes remain content-addressed under the target tenant tree and are removed by cascade tenant deletion. Deletion summaries now report drawer metadata, versions and files together with the tenant tree purge.
- Tests cover full-bundle round-trip: drawer/page/file/version/archived nodes, blobs, inline image download, Markdown reference remapping, revision hash/workflow actor remapping, ACL remapping with missing-principal degradation, drawer-scoped role assignment, missing-blob skip, clone counts/warnings and deletion cleanup. The demo verification drawer remains the manual fixture for transfer checks.

### Slice 5: page comments and inline review anchors

- Comments are stored separately in tenant file `drawer_comments.json` (`DrawerService`), bound to page node ids and optionally a revision id; they never modify revision Markdown, hashes, workflow status or ceremony artifacts.
- Threads support root page comments, threaded replies (`parentId`), resolve/reopen with resolver actor/timestamps and append-only per-thread audit events (`created`, `reply`, `resolved`, `reopened`). Deleting a root removes its replies; the author or a drawer editor/admin can delete; only drawer authors, reviewers, publishers/admins (permission checks via `DrawerAccessService`) can resolve or reopen. Readers with drawer view can view and add page comments/replies to visible published pages; readers never see or comment on unpublished drafts (`404 drawer_page_unpublished`), and resolved threads reject replies (`409 drawer_comment_thread_resolved`).
- **Inline anchors** store the selected `quote`, character offsets `start`/`end` and `revisionId`. Anchors must reference a revision of the same page; readers can anchor only to the published revision. Comment responses include `isInline` and computed `orphaned`: anchors remain on reload while the quoted text is present in the displayed revision and flip to orphaned once the quote is edited or deleted (editors see draft changes immediately; readers after a new revision is published). Orphaned anchors remain visible with a warning badge rather than disappearing.
- Page view adds a **Comments** side panel showing open/resolved status, thread replies, inline quote + orphaned badges, and buttons to add page comments, comment on selected article text, reply, resolve, reopen. Existing drawer review workflow, page/history views and immutable revisions remain unchanged.
- APIs: `GET/POST /api/drawer/nodes/{id}/comments` (`{body, parentId?, anchor?: {quote, start, end, revisionId?}}`), `POST /api/drawer/comments/{id}/resolve`, `POST /api/drawer/comments/{id}/reopen`, `DELETE /api/drawer/comments/{id}`.
- Transfer/clone includes `drawerComments`: comment ids, node/drawer ids, parent threads, revision ids, inline anchor revision ids and workflow actor references remap; comments whose page/revision is missing are skipped safely. Tenant deletion purges `drawer_comments.json` with the tenant tree. Verification drawer seeds a page comment thread with reply, an inline comment and a resolved thread, plus an orphaned inline anchor after editing the quote text.
- Tests cover permissions (`403` resolve for readers, no comments on unpublished drafts), thread replies and resolved-thread guard, inline anchor validation, reload persistence, orphan detection for drafts and readers after publish, deletion, tenant isolation, transfer/clone remapping and deletion cleanup; DOM covers side panel rendering, orphan badge, resolve/reopen, page comment and reply modals.

### Slice 6: node ACL inheritance, restrict-only overrides and directory group refresh

- **Node ACL overrides:** folders and pages store `inheritAccess` (default `true`) and an `access` allowlist of user, support group and AD/LDAP directory-group entries mapped to drawer roles. Entries are validated against the drawer-level role ceiling for each principal, so a node override can only narrow permissions and never grant access beyond the drawer. Attempts to grant a role the principal lacks at drawer level, self/unknown roles, missing users/groups and more than 200 entries return `422 validation_failed`. File nodes reject node ACL overrides.
- **Inheritance semantics:** effective node permissions are the drawer-level permissions intersected with every inherited restrict-only allowlist from root ancestors down to the node. A node with `inheritAccess: false` explicitly breaks parent folder/page restrictions for itself and its descendants, but is still bounded by the drawer-level ceiling. Legacy `restricted` flags propagate down the ancestor chain unless inheritance is broken, and node ACL overrides also govern view, edit, review, publish and manage decisions for page/node APIs, comments, uploads, moves and deletes.
- **Effective access preview and coverage:** drawer detail and `GET /api/drawer/nodes/{id}/access` return active-user effective access rows (`roles`, `drawerPermissions`, node `permissions`, `blockedByNode`, `tenantAdminOverride`, `directDrawerAdmin`, directory group sync status) computed from the same resolver used by backend enforcement. Restricted drawers warn when they have no active direct drawer admin (`tenantAdminBreakGlass: true` documents tenant-admin escalation). The Access modal and node access modal render these previews, coverage warnings, directory-sync hints and audit event history.
- **Audit:** `DrawerDTO::$accessEvents` records `drawer_access_updated`, `node_access_updated` and `node_inheritance_changed` events (actor, timestamp, scope, node id/title, summaries, entry/inheritance metadata, capped at 100); page/folder restricted flag changes also append node visibility audit events. Events survive tenant export/clone with user and node ids remapped.
- **Directory group refresh:** `POST /api/tenants/{id}/directory/sync-groups` (`DirectoryProvisioningService::syncTenantGroups`) is available to master administrators and the tenant's own administrators with `core:admin.users`, `core:admin.tenant` or `core:admin.auth`. It refreshes directory groups/profile/mapped roles for active LDAP/AD users without waiting for logins, updates `directoryGroupsSyncedAt`, clears `directoryGroupsSyncError` on success and stores per-user errors on failure while preserving last-known groups and the last successful sync timestamp. Responses include processed/synced/failed counts, per-user `errors` and `groupSync` status; `GET /api/tenants/{id}/directory` and the platform overview expose last group sync and failure counts, and **Administration -> Authentication** provides a **Refresh directory groups** action with inline success/error reporting. Unconfigured or disabled directories return `409 directory_not_configured`.
- **Transfer, demo and tests:** node ACL entries and inheritance mode are exported/cloned with user/group id remapping, directory-group strings preserved and safe warnings for missing principals; node audit events remap node/user references. The verification drawer seeds an inherited restrict-only folder allowlist and a break-inheritance page fixture. PHP tests cover ceiling validation, inheritance intersection/break, blocked reader edits, effective preview matching enforcement, coverage warnings, audit events, transfer/clone and directory sync success/failure/permission paths; DOM tests cover the drawer/node access modals, previews and the directory refresh action.

### Slice 7: signed PDF snapshot manifests and cryptographic approval signatures

- **Revision snapshot manifests (`drawer_manifests.json`):** approved or published page revisions can be registered once as immutable snapshot manifests (`POST /api/drawer/nodes/{id}/manifests`). Each manifest pins the revision source hash (`revisionHash`), revision number/title/message/author/time, sorted attachment metadata/hashes, normalised workflow events, connector snapshot placeholder array and optional PDF snapshot metadata (`filename`, `sizeBytes`, `sha256`). The manifest content hash is SHA-256 over canonical JSON of those fields. Draft/unapproved revisions return `409 drawer_manifest_not_eligible`; duplicate manifests for a revision return `409 drawer_manifest_exists`.
- **Client-side PDF snapshots (no server Chrome/PDF renderer):** users generate the PDF with the existing Print / PDF browser flow and optionally upload it when creating the manifest (`pdfBase64`, `pdfFilename`) or later via `POST /api/drawer/manifests/{id}/pdf` before cryptographic signing. PDFs must pass `%PDF-` magic and upload-size checks; bytes are stored content-addressed in `drawer_blobs` and the hash is bound into the manifest. Attaching a PDF recomputes the manifest hash and refreshes approval audit signatures. PDFs cannot be attached once a cryptographic signature exists (`409 drawer_manifest_signed`) or after revocation (`409 drawer_manifest_revoked`). `GET /api/drawer/manifests/{id}/pdf` downloads the verified snapshot (integrity mismatch returns `409 drawer_manifest_pdf_integrity`).
- **Approval audit vs cryptographic signatures:** each manifest automatically records approval `audit` signatures from the revision workflow (`approved` and `published`) with signer id/name, drawer role, time, note, `selfApproved` flag and signed hash. The UI labels these explicitly as identity audit records, not cryptographic signatures. Optional detached cryptographic signatures (`type: crypto`, `algorithm: ES256`) are added with `POST /api/drawer/manifests/{id}/signatures`; the client signs the lowercase hex manifest hash with an ECDSA P-256 Web Crypto browser key (or PEM public key/certificate) and sends the raw 64-byte or DER signature plus public JWK/PEM. The server verifies with OpenSSL and stores signer identity/role/time, key label/fingerprint, public key and signature; invalid signatures return `422 validation_failed`. Both `audit` and `crypto` signatures can be revoked with a mandatory reason (signer or drawer publisher/admin; signature revoke `POST .../signatures/{sigId}/revoke`), and a whole manifest can be revoked with a reason (`POST .../revoke`, verification reports `revoked`/invalid).
- **Verification and tamper detection:** `GET /api/drawer/manifests/{id}/verify` returns structured `verification` with `valid`, `contentValid`, `revisionValid`, `pdfValid`, `signatureValid`, `status` (`active`/`superseded`/`revoked`), per-signature validity/revocation and issues. Verification recomputes the manifest hash, recomputes the referenced revision hash from its title/Markdown/attachments, checks stored PDF length/SHA-256, and verifies every non-revoked audit/crypto signature. Tampered manifest content, revision content, PDF bytes or signatures are detected. Manifests tied to superseded revisions report `superseded`.
- **Exportable audit bundle and offline CLI:** `GET /api/drawer/manifests/{id}/bundle` downloads a JSON bundle containing `schema`, exported manifest, referenced revision (title/Markdown/hash/attachments/workflow), PDF metadata/download path, verification result and verification instructions. `php bin/verify-drawer-manifest <bundle.json> [--pdf=<snapshot.pdf>]` verifies the bundle independently without bootstrapping the app and exits `0` for valid, `2` for invalid/mismatched/tampered content. UI provides Download PDF, Export bundle, Verify, Sign manifest, Attach PDF and Revoke actions plus separate audit/crypto signature sections and verification summaries.
- **Permissions and lifecycle:** reading manifests/PDF/bundles requires normal page view permissions (readers only see manifests for published/superseded revisions); creating/signing/attaching/revoking requires drawer publisher/admin permission. Tenant export/clone includes `drawerManifests` and referenced PDF blobs with node/drawer/revision/user reference remapping, recomputed hashes/audit signatures, safe omission with warnings for crypto signatures whose content hash changed during remapping, and PDF blob integrity checks; cascade tenant deletion purges `drawer_manifests.json`, PDF blobs and tenant metadata.
- **Demo fixture:** the verification drawer seeds a published **Signed snapshot manifest verification** page with an attached `verification-signed-snapshot.pdf`, approval audit signatures and a verified ES256 crypto signature.
- **Tests:** PHP covers revision eligibility/permissions, manifest creation/PDF attachment/hash recomputation, audit/crypto signature validation, raw WebCrypto-style ES256 verification, tamper detection for manifest/revision/PDF, JSON bundle + PDF HTTP routes, offline CLI valid/invalid checks, signature/manifest revocation, clone remapping and deletion. DOM covers signed snapshot card rendering, distinct audit/crypto labels, PDF/bundle links, verify/create/signing modals (real WebCrypto ECDSA P-256), audit-only state and PDF attach.

### Slice 8: offline draw.io diagram embeds and immutable diagram files

- **Upload and versioning:** `.drawio` XML files are accepted through the existing file upload modal/file node API, validated at upload (size limit `config/itsm/drawer.json` `drawer.maxDiagramBytes` default 1 MiB, well-formed draw.io XML, visible cells, cell limit) and stored as immutable content-addressed `DrawerFileDTO` versions with the normal `Download`/`Upload new version` lifecycle. In-browser diagram editing is explicitly deferred (Phase 2); users edit in draw.io and upload a new version.
- **Embed syntax:** Markdown pages embed a diagram with a single-line directive:
  `:::drawio{"fileId":"drf_...","caption":"Optional caption","height":360}`
  `fileId` is required; `caption` is optional (up to 300 chars); `height` is optional (80-2000 px max render height). Malformed blocks are rejected on save (`422 validation_failed` with `fields.markdown`), while lines inside fenced code blocks are left as literal code. `DrawerService::createRevision` detects `:::drawio` blocks and pins the referenced `.drawio` file id, filename, MIME, size and SHA-256 in the immutable revision attachment manifest (and therefore in signed snapshot manifests when registered).
- **Offline renderer (`DrawioRenderer`):** dependency-free PHP parser/renderer (no DOM/SimpleXML extension required, no network/CDN/external viewer) accepts `mxfile`, `diagram` or `mxGraphModel`, including uncompressed diagrams and deflate-compressed/base64 draw.io diagram payloads. It renders the first page (multi-page files report a warning) with rectangles, rounded shapes, ellipses/circles, rhombus/triangles, cylinders, documents, clouds, groups/containers, relative child geometry, edge anchors/waypoints/arrows/dashed lines and labels into sanitized inline SVG with a white canvas and accessible title. Plugin `GET /api/drawer/files/{id}/diagram` enforces normal file/drawer/node view permissions and integrity checks; `GET /api/drawer/drawers/{id}/diagrams` lists visible `.drawio` file nodes for the editor insert dialog.
- **Sanitization and errors:** raw SVG/HTML from diagram files is never passed through. DOCTYPE/ENTITY declarations are rejected; XML labels are decoded, tags stripped and text/attributes XML-escaped; styles are whitelisted/validated (colors, numeric sizes, fixed fonts); cell count (`1500`) and coordinate-dimension bounds limit complexity. Missing blobs, corrupted content hashes, invalid XML, unsupported declarations or missing files return clear errors (`404 drawer_file_not_found`, `500 drawer_file_corrupt`, `422 drawer_diagram_invalid` / `drawer_diagram_too_large`), and the page/file UI displays an explicit error alert next to the embed/preview.
- **Page, file and editor UI:** page view replaces each embed with the rendered SVG (caption, diagram toolbar, Download `.drawio` link, optional max height), preserves fenced examples as code and shows an error alert for broken/missing diagrams. Print/PDF styles print the rendered SVG (`break-inside: avoid`, toolbar hidden, SVG scaled to page width). File pages show rendered SVG previews for `.drawio` files with warning/error states. The editor adds **Insert draw.io** from visible drawer diagrams with caption/height fields, writing the embed block into the current Markdown draft.
- **Transfer/lifecycle:** existing drawer file/blob export/clone/deletion covers `.drawio` payloads; tenant transfer rewrites `fileId` values inside `:::drawio` blocks to cloned file ids alongside `drawer-file://` references and recomputes revision hashes/manifests. Verification drawer demo fixtures include an uploaded `verification-architecture.drawio` diagram and a published **Draw.io diagram embed verification** page.
- **Tests:** PHP covers invalid/oversized upload rejection, valid content-addressed upload, offline SVG rendering of uncompressed/compressed payloads, DOCTYPE rejection, label sanitization, embed syntax parsing/fenced-code ignore, save validation, manifest attachment hash pinning, missing/corrupt/non-diagram errors, diagram listing/HTTP routes, transfer/clone `fileId` remapping + blob cleanup and demo fixtures. DOM covers published page SVG hydration/caption/download/height, fenced examples, missing/corrupt/malformed error alerts, file-page preview/error, upload modal `.drawio` acceptance and editor insert modal.

## API endpoints

All endpoints require an authenticated session, the tenant's `doc_drawer` plugin to be enabled, and tenant scoping.

| Method | Endpoint | Purpose |
| --- | --- | --- |
| GET | `/api/drawer/drawers` | Accessible drawers with counts/tree/permissions/limits |
| POST | `/api/drawer/drawers` | Create drawer (tenant `drawer.manage`) |
| GET | `/api/drawer/drawers/{id}` | Drawer detail, tree, recent pages, permissions |
| PATCH | `/api/drawer/drawers/{id}` | Update drawer name/description/visibility/archive |
| PATCH | `/api/drawer/drawers/{id}/access` | Replace drawer ACL entries (users, support groups, AD/LDAP groups → drawer roles) |
| POST | `/api/drawer/drawers/{id}/nodes` | Create page or folder |
| POST | `/api/drawer/drawers/{id}/files` | Upload first-class file node |
| POST | `/api/drawer/drawers/{id}/images` | Upload inline image for the editor |
| GET | `/api/drawer/nodes/{id}` | Node detail (page revision/revisions or file versions) |
| PATCH | `/api/drawer/nodes/{id}` | Rename/move/restrict node |
| GET | `/api/drawer/nodes/{id}/access` | Node ACL/inheritance settings, effective access preview, coverage warnings and audit events (drawer manager) |
| PATCH | `/api/drawer/nodes/{id}/access` | Replace node restrict-only allowlist and `inheritAccess` mode (drawer manager) |
| DELETE | `/api/drawer/nodes/{id}` | Archive node and descendants |
| POST | `/api/drawer/nodes/{id}/revisions` | Save new immutable page revision |
| POST | `/api/drawer/nodes/{id}/workflow` | Submit / withdraw / approve / reject / publish current revision |
| GET | `/api/drawer/nodes/{id}/revisions` | Revision metadata list |
| GET | `/api/drawer/nodes/{id}/revisions/{revId}` | Full revision content |
| POST | `/api/drawer/nodes/{id}/files` | Upload new immutable file version |
| GET | `/api/drawer/files/{id}/content` | Inline authenticated content (add `?download=1` for attachment disposition) |
| GET | `/api/drawer/files/{id}/diagram` | Render a `.drawio` file as sanitized inline SVG JSON (normal view ACL/integrity checks) |
| GET | `/api/drawer/drawers/{id}/diagrams` | List visible `.drawio` diagram files for the editor insert dialog |
| GET/POST | `/api/drawer/nodes/{id}/manifests` | List or create immutable signed snapshot manifests |
| GET | `/api/drawer/manifests/{id}` | Manifest metadata, signatures and verification |
| POST/GET | `/api/drawer/manifests/{id}/pdf` | Attach or download the registered PDF snapshot |
| GET | `/api/drawer/manifests/{id}/bundle` | Download JSON audit/verification bundle |
| POST | `/api/drawer/manifests/{id}/signatures` | Add detached ES256 cryptographic signature |
| POST | `/api/drawer/manifests/{id}/signatures/{sigId}/revoke` | Revoke a cryptographic signature with reason |
| POST | `/api/drawer/manifests/{id}/revoke` | Revoke manifest with reason |
| GET | `/api/drawer/manifests/{id}/verify` | Recompute hashes and verify signatures/PDF |

## Data files

Per tenant under `data/tenants/<tenantId>/`:
- `drawer_drawers.json`, `drawer_nodes.json`, `drawer_revisions.json`, `drawer_files.json`, `drawer_comments.json`, `drawer_templates.json`, `drawer_manifests.json`
- `drawer_blobs/<sha256>.bin` + `.htaccess`

## Files, upload limits and file-type feedback

- **Allowed uploads** (`config/itsm/drawer.json` → `drawer.allowed`): PNG, JPEG, GIF, WebP images; PDF; TXT/LOG/TRACE/MD text; CSV; JSON; DOCX/XLSX/PPTX; **OpenDocument ODT/ODS/ODP**; ZIP; `.drawio` XML. Images pasted/dropped into the editor are limited to PNG/JPEG/GIF/WebP. Extension + MIME/magic validation is enforced server-side (image probing, `%PDF-`, `PK` ZIP-based Office/OpenDocument header, UTF-8 checks).
- **Effective size limit** is `min(config 10 MiB, PHP upload_max_filesize, PHP post_max_size - 128 KiB)` and is returned in `limits.effectiveMaxBytes` plus PHP values in `limits.php`. The Upload file modal now displays the maximum size, the complete allowed-type list, and sets the file input's `accept` list from the backend `drawerLimits.allowed` metadata instead of showing only a generic rejection.
- **Previews**: images and PDF display inline in the file view; other types (including Office/OpenDocument/archives/text) provide Download and immutable version metadata.

## Configuration, forms and demo

- `config/itsm/drawer.json` - allowed upload types, max bytes, max page bytes, `maxDiagramBytes` (default 1 MiB for `.drawio` uploads/rendering) and built-in page `templates` (service overview/runbook, maintenance summary/change record, project status report).
- `config/forms/drawer.json` — create/edit drawer modal.
- `DrawerModule::contributeMeta` contributes `drawers`, `drawerVisibilities`, `drawerPermissions`, `drawerLimits` and active `drawerTemplates` (built-in plus tenant custom) only when the plugin is enabled.
- Demo seeding enables Doc Drawer and creates an `OPS` drawer with a Core services folder and handover/maintenance pages, plus a standing restricted **Feature verification drawer** (`VER`) covering workflow states (draft, in review, approved awaiting publish, changes requested, pending draft after publication, superseded history, published/restricted pages), user/support-group/AD-directory-group ACL entries, inherited restrict-only and break-inheritance node ACL fixtures, a versioned file node and an inline image attachment. The verification drawer includes a versioned text checklist, an OpenDocument `.odt` upload, an inline image page attachment, a tenant custom page template with a draft page created from its scaffold, and a page review-comment fixture with a thread reply, resolved thread, inline comment and orphaned inline anchor, plus a published **Signed snapshot manifest verification** page with an attached `verification-signed-snapshot.pdf`, approval audit signatures and a verified ES256 cryptographic signature, plus an uploaded `verification-architecture.drawio` diagram and published **Draw.io diagram embed verification** page. New Doc Drawer features should add their manual-test fixtures to the verification drawer.
- Vendored assets are documented in `public/assets/vendor/doc-drawer/README.md`.

## Backlog / later slices

- **Connectors:** Scope Crepe project-items and backlog connectors (server-side proxy); external connector backlog (Jira, generic HTTP/JSON, generic HTML) with admin-managed encrypted service credentials; publish-time live/snapshot embed flags.
