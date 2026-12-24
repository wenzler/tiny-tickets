# Personal notification inbox and topbar appearance

Every authenticated user has a personal in-app notification inbox distinct from both the admin email outbox (`outbox.json` / `/api/notifications`) and the app-to-app event bus (`AppEventService`). The inbox is tenant-scoped operational state; entries never grant access and clicking one always re-checks the target domain's normal authorization.

## Storage and model

- `UserNotificationDTO` (`src/Dto/UserNotificationDTO.php`) / tenant `user_notifications.json` (version 1 document `{version, items}`, stored through `TenantStorageRouter`): `id`, `tenantId`, `userId` (recipient), `appId`, stable `type` event code, `entityType`, `entityId`, `reference`, safe scalar `params`, `actionHref`, nullable `actorId`/`actorName`, `createdAt`, nullable `readAt` and optional `dedupeKey`.
- `JsonUserNotificationRepository` (`src/Data/Json/JsonUserNotificationRepository.php`) implements `UserNotificationRepositoryInterface`. Saves are atomic: a non-empty `dedupeKey` prevents duplicate entries for the same tenant/user, and each user's history is trimmed to the newest 200 entries. Other users' entries are never modified by trimming.
- `UserNotificationService` strips sensitive parameter keys (passwords, secrets, tokens, hashes, bodies/content, attachments, bytes and internal prose) and only accepts safe internal `#/...` action links. Core/API-only users and inactive users are never recipients. Self-notifications for the acting user are suppressed.
- Email outbox templates and delivery semantics are unchanged; the inbox does not send email.

## API

All routes require an authenticated user in the active tenant and are own-scoped (no admin permission needed). Responses use the standard `{data: ...}` envelope.

| Method | Path | Description |
| --- | --- | --- |
| GET | `/api/me/notifications?limit=10` | Newest-first entries for the current user in the active tenant; `limit` defaults to 10 and is clamped to 1..50. Returns `{items, total, unreadCount}`. |
| POST | `/api/me/notifications/{id}/read` | Mark one own notification read; returns `{notification, unreadCount}`. Missing/cross-user/cross-tenant ids return `404 user_notification_not_found`. |
| POST | `/api/me/notifications/read-all` | Mark all own notifications read; returns `{updated, unreadCount}`. |

Read-only deployments allow listing/reading but reject both read-state mutations with `403 read_only`.

## Event feed

The service resolves recipients through existing services and domain rules rather than duplicating ACLs:

- **Shared approvals (`ApprovalService`)**: approval requested notifies current pending approvers (user, role and group steps; ordered chains only notify the actionable lowest-order step). Step approval notifies the next approver when the chain remains pending; final approval/rejection, delegation and expiry notify the requester and/or next approver as appropriate; cancellation/expiry notifies pending approvers and the requester. Governance approval chains reuse the same hooks.
- **Work Plaza service requests (`ServiceRequestService`, `TinyTicketsPortalApi`)**: requests needing approval notify eligible approvers (`#/plaza/approvals`); requester follow-up messages notify pending approvers; approval/rejection and status changes notify the requester (`#/plaza/requests`). Service-request decisions emit one requester notification (no duplicate generic approval entry).
- **Incidents (`TicketService`)**: assignment/routing notifies the assignee and active support-queue members; requester-visible status changes and public replies notify the requester user and relevant staff. Internal notes never create inbox entries and note/reply bodies are never copied into notification params.
- **Tasks (`TaskService`)**: task assignment, reassignment and due-date changes notify the assigned user with a link to the parent record (ticket/change/problem/request/PIR/governance).
- **Sale Sail offers (`SaleSailService`)**: submitting an offer notifies active tenant users with offer-approval capability; approval or return for changes notifies the submitter. Existing Sale Sail offer approval rules/four-eyes checks are unchanged.
- Notifications only carry stable codes, references and safe metadata so browser i18n can localize titles/bodies in `en`/`de`/`ru`.

## Shell UI

`ui/shell.js` renders a topbar bell dropdown before the user menu, hydrated asynchronously by `ui/notification-inbox.js` after shell render without blocking the page:

- unread badge hidden at 0 and capped at `9+`,
- latest 10 entries newest first with type icon, localized title/body, actor/reference, relative timestamp and unread marker,
- clicking an entry marks it read and navigates to its safe internal `actionHref`; **Mark all as read** clears the unread state,
- loading, empty, error and retry states with keyboard/ARIA labels and mobile-friendly panel width.

The former standalone topbar theme button moved into the user dropdown as a labeled **Colour mode** row (`data-theme-toggle` and `bindThemeToggles` behavior preserved). Public layouts without a user menu keep their standalone theme toggle.

## Lifecycle and transfer

- `user_notifications.json` is personal operational state like outbox/runtime jobs: it is **excluded** from tenant blueprint/full export, clone, import and backup packages.
- Cascade tenant deletion counts and removes `user_notifications.json` with the rest of the tenant volume.
- No offline migration is required for this first generation (`version: 1`).

## Tests

`tests/run.php` covers recipient resolution, ordered/group approvals, Work Plaza request/follow-up/decision events, incident public vs internal updates, task assignment/due changes, dedupe and the 200-entry cap, own-scoped API read/mark-all behavior, cross-user/cross-tenant 404s, read-only handling, export exclusion and cascade deletion. `tests/dom/user-notifications.test.mjs` covers unread badge caps, list rendering, mark-one read/navigation, mark-all, empty/error/retry states and the theme toggle moved inside the user menu.
