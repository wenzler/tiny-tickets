# Doc Drawer documentation workspace plugin

Doc Drawer is a tenant-configurable Tiny Tickets workspace plugin (brand **Doc Drawer**, rail entry **DD**) for Confluence-style service documentation, maintenance summaries and project status reports. It runs behind the Option B app rail: on `/drawer` routes the whole context sidebar is replaced by the Doc Drawer navigation; Tiny Tickets entries return via the TT rail icon.

## Slice 1 delivered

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
- **Not yet in Slice 1:** approval workflow/restricted admin self-approval rules (Slice 2), AD/LDAP group → drawer-role mapping UI/inheritance rules (Slice 2), comments, connectors (Scope Crepe project/backlog first; Jira/generic HTTP/HTML later on backlog), draw.io viewer/import-export, full transfer export/import of drawer data.

## API endpoints

All endpoints require an authenticated session, the tenant's `doc_drawer` plugin to be enabled, and tenant scoping.

| Method | Endpoint | Purpose |
| --- | --- | --- |
| GET | `/api/drawer/drawers` | Accessible drawers with counts/tree/permissions/limits |
| POST | `/api/drawer/drawers` | Create drawer (tenant `drawer.manage`) |
| GET | `/api/drawer/drawers/{id}` | Drawer detail, tree, recent pages, permissions |
| PATCH | `/api/drawer/drawers/{id}` | Update drawer name/description/visibility/archive |
| POST | `/api/drawer/drawers/{id}/nodes` | Create page or folder |
| POST | `/api/drawer/drawers/{id}/files` | Upload first-class file node |
| POST | `/api/drawer/drawers/{id}/images` | Upload inline image for the editor |
| GET | `/api/drawer/nodes/{id}` | Node detail (page revision/revisions or file versions) |
| PATCH | `/api/drawer/nodes/{id}` | Rename/move/restrict node |
| DELETE | `/api/drawer/nodes/{id}` | Archive node and descendants |
| POST | `/api/drawer/nodes/{id}/revisions` | Save new immutable page revision |
| GET | `/api/drawer/nodes/{id}/revisions` | Revision metadata list |
| GET | `/api/drawer/nodes/{id}/revisions/{revId}` | Full revision content |
| POST | `/api/drawer/nodes/{id}/files` | Upload new immutable file version |
| GET | `/api/drawer/files/{id}/content` | Inline authenticated content (add `?download=1` for attachment disposition) |

## Data files

Per tenant under `data/tenants/<tenantId>/`:
- `drawer_drawers.json`, `drawer_nodes.json`, `drawer_revisions.json`, `drawer_files.json`
- `drawer_blobs/<sha256>.bin` + `.htaccess`

## Configuration, forms and demo

- `config/itsm/drawer.json` — allowed upload types, max bytes, max page bytes.
- `config/forms/drawer.json` — create/edit drawer modal.
- `DrawerModule::contributeMeta` contributes `drawers`, `drawerVisibilities`, `drawerPermissions` and `drawerLimits` only when the plugin is enabled.
- Demo seeding enables Doc Drawer and creates an `OPS` drawer with a Core services folder and handover/maintenance pages.
- Vendored assets are documented in `public/assets/vendor/doc-drawer/README.md`.

## Backlog / later slices

- **Slice 2:** draft → in review → approved → published workflow, immutable publish snapshots, 4-eyes approval (author cannot self-approve normal content; restricted content requires drawer admin/higher, self-approval allowed by admin author with explicit audit; tenant-wide admin escalation), approval signature manifests, AD/LDAP group → drawer-role mappings and inheritance, comments, publish-time live/snapshot embed flags.
- **Slice 3:** Scope Crepe project-items and backlog connectors (server-side proxy), external connector backlog (Jira, generic HTTP/JSON, generic HTML) with admin-managed encrypted service credentials, draw.io renderer/import-export, transfer/import/clone wiring for drawer data, templates.
- **Later:** signed PDF workflow (client-generated PDF attached/registered against immutable revision manifests; no server Chrome dependency), inline text-anchored comments.
