# Saved views (cross-entity search profiles)

**Views** (`#/views`, API `/api/views`) are tenant-scoped saved search profiles. A view contains one or more sections; each section watches one artifact type with its own filters:

- **Incidents**: status preset (`open`, `unassigned`, individual statuses), keyword search, one or more support groups, unassigned / assigned-to-me / opened-by-me.
- **Changes**: status preset (`awaiting_approval`, `upcoming`, `in_progress`, `past`, individual status), support groups via affected CIs, keyword, opened-by-me.
- **Problems / Service requests / Knowledge / CIs**: status presets, support groups, keywords, owned/authored-by-me and type/lifecycle filters for CIs.

A single view can combine these sections (for example: unassigned incidents in Service Desk + Network, plus changes awaiting approval, plus new service requests). Results are grouped per section with counts and links to normal detail views; existing permission and tenant scoping rules are applied to every section. Up to 100 rows per section are shown with the full total count.

## Sharing and default views

- `shared` views are visible to all tenant users; `private` views are visible only to their owner (master administrators can see all).
- `views.manage` (staff roles) is required to create/edit/delete views. Owners can edit their own shared/private views; master/tenant admins can edit shared views.
- One **shared default** view can be marked with `isDefault` (creating/updating another shared default clears the previous one).
- Any user can pin any accessible view as their **personal default** (`POST /api/views/{id}/default` with `{"default":true|false}`). `GET /api/views` returns `{views, defaultViewId, sharedDefaultViewId}` with personal preference winning, then shared default, then first accessible view.
- Opening **Views** without `?view=...` loads the effective default view automatically. Default filter/preset state is stored and can be changed at any time.

## API

`GET /api/views`, `POST /api/views`, `GET /api/views/{id}`, `PATCH /api/views/{id}`, `DELETE /api/views/{id}`, `GET /api/views/{id}/results`, `POST /api/views/{id}/default`.

Views are included in tenant export/import/clone (shared views; personal defaults are not exported) and deleted with the tenant. Changing filters/presets on existing list pages is preserved; Views provide explicit cross-entity saved dashboards.
