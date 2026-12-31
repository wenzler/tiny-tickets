# Knowledge quality loop: feedback, review dates, versions and resolution suggestions

Issue #11 extends the KCS knowledge workspace so published articles stay useful and connected to incident resolution without adding an external search or AI dependency.

## Data model

Tenant files:

- `knowledge.json` articles gain `ownerId` (active tenant article owner; defaults to the author), `reviewIntervalDays` (`0-3650`, default `90`; `0` disables automatic review scheduling), `reviewDueAt` and `lastReviewedAt`. `status`, `audience` (`internal` default / `end_user`), asset links and versions remain tenant-scoped.
- `knowledge_feedback.json` stores helpfulness votes: `id`, `tenantId`, `articleId`, `source` (`staff`/`requester`/`public_token`), `helpful`, optional `comment` (max 1000 chars), `submittedById`/`submittedByName`/`submitterRole` for authenticated readers, optional `tokenHash` for public links and `createdAt`.
- `knowledge_versions.json` stores immutable content snapshots (`articleId`, sequential `version`, title/summary/body/category/audience/assets/tags/owner/review settings/status, `source` = `created|update|published|restored|migrated`, optional note, `createdById`, `createdAt`).
- Tickets gain `knowledgeArticleIds` (published article links). Only published, non-archived articles can be linked; requesters see only linked `end_user` articles in response projections while staff see all linked published articles.
- SQLite/PostgreSQL collection catalogs include `knowledge_feedback` and `knowledge_versions` tables (SQLite schema migration 8, PostgreSQL schema migration 4). Existing tenant documents are normalized offline with `php bin/migrate-knowledge-quality [--data-dir=DIR] [--sqlite=FILE] [--dry-run]`, which backfills owner/review fields and creates initial version snapshots idempotently.

## Feedback and helpfulness

- Authenticated readers with knowledge read access can submit one helpful/not-helpful vote per article per user (duplicate votes return `409 knowledge_feedback_exists`; unpublished articles return `409 knowledge_not_published`). Staff/agent sources store actor/role metadata; comments are optional and validated.
- Published `end_user` articles expose a signed, expiring public feedback link/token (HMAC-SHA256 with the installation secret, 30-day expiry, random nonce per link). `GET/POST /api/public/knowledge-feedback/{token}` requires no login; each token can submit once (dedupe by token hash), and invalid/expired links return `404 invalid_knowledge_feedback_token` / `410 knowledge_feedback_expired`. Internal articles never expose public tokens.
- `GET /api/knowledge/{id}` and list rows include `feedbackSummary` (`total`, `helpful`, `notHelpful`, `helpfulPercent`, and for staff managers recent `comments`; non-managers receive only the comment count). `GET /api/knowledge/{id}/feedback` returns the same summary. A 0-vote article has `helpfulPercent: null`.
- Reporting/KPI output includes `feedbackCount`, `helpfulCount`, `helpfulPercent` and `reviewDue` alongside lifecycle counts.

## Review cadence and freshness

- Publishing recomputes `reviewDueAt` from the article's `reviewIntervalDays`; updating the cadence while published recalculates from `lastReviewedAt` or `publishedAt`; `mark_reviewed` sets `lastReviewedAt` and the next `reviewDueAt`. `reviewIntervalDays: 0` leaves no due date.
- Article projections include `reviewState` (`overdue`, `due_soon` within 14 days, `ok`, or `none`), `reviewOverdue`, `reviewDueSoon` and `daysUntilDue`. `GET /api/knowledge?reviewStatus=overdue|due_soon|none` filters articles; list counts include `staleReviews`, `dueSoon` and `reviewDue`.
- `php bin/knowledge-review [--tenant=<slug|id>] [--due-days=14] [--json]` is a read-only CLI report of published articles that are overdue or entering the review window.
- Marking reviewed requires `knowledge.manage`/coordinator authority (author draft ownership still applies to editing); review events are appended to article events.

## Version history and restore

Snapshots are taken on creation, content update, publish and restore (and legacy articles during migration). `GET /api/knowledge/{id}/versions` lists newest-first versions for staff with `knowledge.viewAll`/manage/publish/archive authority; readers with only `knowledge.viewPublished` get `403 forbidden`. `POST /api/knowledge/{id}/versions/{version}/restore` requires manage authority, restores content/audience/tags/assets/owner/review cadence from the snapshot as a new **draft** (clearing publication/archive/review-due state), records a `knowledge_restored` event and creates a new snapshot with source `restored`. Missing versions return `404 knowledge_version_not_found`.

## Search, ranking and resolution suggestions

- `GET /api/knowledge` supports `search`, `status`, `category`, `audience`, `tag`, `assetId`, `mine` and `reviewStatus`. Search uses deterministic relevance ranking over title/summary/body/tags/category/CI links with filters first and visibility/tenant isolation always applied.
- Ranking lives behind `KnowledgeSearchProviderInterface` (`src/Contracts/KnowledgeSearchProviderInterface.php`); `LocalKnowledgeSearchProvider` is the dependency-free in-memory implementation. An external search index or embedding provider can replace it in `App` without changing services, API shapes or frontend callers.
- `GET /api/knowledge/suggestions?ticketId=...` (or direct `title`, `description`, `category`, `subcategory`, `assetIds`, `tags`, `limit` while logging an incident) returns ranked published articles only. Ticket-id lookups verify incident read access; visibility and tenant isolation are re-checked, so drafts, archived and other-tenant articles never appear. Each suggestion includes `relevanceScore`, `matchedOn`, helpfulness summary and linked incident count.
- Incident create/update accepts `knowledgeArticleIds` for staff with ticket update/create-on-behalf authority; only published tenant articles are accepted (`422 validation_failed` otherwise). Ticket detail responses expose `knowledgeArticles` summaries and `linkedIncidentCount` appears on articles. The incident detail knowledge panel suggests/link/unlinks articles, and the new-incident page shows suggestions as the form is filled.

## Permissions and UI

- Existing knowledge permissions remain additive: `knowledge.viewAll`/`viewPublished`/`create`/`manage`/`publish`/`archive`; new policy operations `feedback`, `view_versions`, `restore_version` and `mark_reviewed` are registered in `KnowledgePolicies` and exposed in standard access maps.
- `#/knowledge` adds review-status filtering, a due/overdue alert, review badges, helpfulness summary on cards/modal, helpful/not-helpful voting with optional comment, Mark reviewed, History modal with previous content and Restore as draft, owner/cadence/due metadata, and a public feedback link for published end-user articles.
- `#/knowledge-feedback?token=...` is a public token page showing the article and helpfulness form without login. Work Plaza Help continues to expose only published `end_user` articles; requesters never see drafts/internal articles or internal linked articles on incidents.
- Knowledge form `config/forms/knowledge.json` adds owner and review cadence fields; ticket create/update forms gain a linked-published-articles selector backed by `meta.knowledgeArticles` contributed by `TinyTicketsAppProvider` (#148).

## Transfer, deletion, demo and tests

- Tenant export always includes `knowledgeVersions` (both blueprint and full) with article ids remapped on import/clone; `knowledgeFeedback` is transactional and included in full exports only with article/user references remapped. Full ticket imports remap `knowledgeArticleIds` via the article id map. Cascade tenant deletion purges `knowledge_feedback.json` and `knowledge_versions.json` together with knowledge articles.
- Demo seeding sets owners, mixed overdue/due-soon/future review dates and helpfulness votes on published articles so the review dashboard, cards and modal feedback summary are populated.
- Verifications: PHP suite covers feedback validation/dedupe/summary/public token flow, version snapshots/restore, review filters/counts/CLI, deterministic suggestions/scoping, ticket linking/requester projection, reporting metrics, blueprint/full export and clone remapping, cascade deletion and offline migration; DOM suite covers feedback/review indicators, voting, version history/restore, public token page, incident suggestion/link panel and the table-padding regression for quotas/support-queue bindings.
