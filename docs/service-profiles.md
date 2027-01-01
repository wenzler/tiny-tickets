# Service profiles

The **Service profile workspace** is the first role-oriented governance read view in Tiny Tickets. It gives service managers (primary), product area owners, service operations managers, product owners, portfolio/strategic roles and team leads a single service-centric view that composes existing data instead of creating another silo.

## Routes and API

- UI: `#/services` (services list) and `#/services/{serviceId}` (profile).
- API:
  - `GET /api/services` - visible service CIs with owner/support group, open counts, resolution SLO %, CSAT %, vulnerability count and KCS gap flag.
  - `GET /api/services/{serviceId}/profile` - full service profile.
- Visibility uses existing `AssetService` rules: staff with tenant `assets.view`/`assets.manage` see all services; scoped CI/queue roles and service owners see their visible services; unscoped requesters and other tenants receive 404. Non-service CIs return `404 service_not_found`.

## What the profile contains

- **Identity & ownership**: CI number/name/description, criticality, environment, lifecycle, category, location/country, owner, support group, customer organisation, site, raw + labelled service hours/availability target.
- **Commitments**: SLA level for the CI criticality x environment (response/resolution/availability), contract name/reference/status/dates, contract support hours/availability target, incident SLA overrides, site service hours.
- **Live health**: open incidents, active changes, open problems, open service requests, total linked incidents, current vs last-year SLO trends (response/resolution compliance, breaches), KCS coverage (published/draft/gaps), owned-service CSAT (responses/average/satisfaction %), vulnerability exposure across the service and its transitive `dependsOnIds` dependency closure.
- **Risks / attention**: derived list from CMDB refresh/EOL/vendor-support/compliance dates and non-compliant flags (service + dependencies), critical/high vulnerabilities, missing KCS coverage, open major incidents and open SLA resolution breaches.
- **Dependencies**: direct `dependsOn`, direct dependents and full dependency closure.
- **Backlog & recent activity**: current open incidents/changes/problems/requests plus recent linked incidents/changes/problems/requests and linked PIRs.
- **Improvement actions**: tenant improvement actions whose source id matches linked problems/changes/service requests/PIRs/incidents/ticket numbers, with owner, status, due date and overdue state.

## Implementation

- `src/Services/ServiceProfileService.php` is the shared read model:
  - `snapshot(string $tenantId)` loads the tenant dataset once;
  - `analyzeService(AssetDTO $asset, array $snapshot)` computes service-level analysis;
  - `publicSummary(array $analysis)` exposes the service row used by the service-owner report;
  - `profile(AuthContextDTO $ctx, string $serviceId)` builds the full profile;
  - `listServices(AuthContextDTO $ctx)` feeds the list view.
- `ReportingService::serviceOwnerReport()` delegates per-service rows and backlog extraction to the same `ServiceProfileService` analysis, so profile and report calculations do not drift.
- The service-profile and reporting methods are declared on `TinyTicketsAppModel`/`TinyTicketsAppProvider` and exposed through the generated AppModel runtime; the legacy `ServiceProfileController`/`SlaModule` route wrappers were removed.
- `public/assets/js/ui/tiny-tickets/services.js` renders both framework-projected AppModel screens (`/services`, `/services/:id`); projected calls route through `ui/tiny-tickets/data.js` (`listServiceProfiles()` / `getServiceProfile(id)`).
- No new persisted files/format: the profile is computed live from current components. Operational risk signals here and Governance risk/control assessments/findings provide foundations; a unified service/product risk register with owners, mitigations and portfolio rollup remains `gap_service_risk_register` in `docs/product/application-model.json`.

## Role fit

In `docs/product/application-model.json` the `service_profile` view is rated:

- **4 (primary)** - Service manager
- **3 (operational)** - Service operations manager, Product area owner
- **2 (oversight)** - Product owner, Portfolio manager, Strategic product manager
- **1 (context)** - People manager / team lead

## Tests

- PHP (`tests/run.php`): service profile aggregation (ownership/labels/SLA/dependencies/CSAT/KCS/vulnerabilities/risks/actions/backlog/recent), list visibility, non-service/requester/other-tenant 404 isolation, and consistency with the service-owner report.
- DOM (`tests/dom/features.test.mjs`): services list rendering and service profile page rendering of commitments, risks, dependencies, vulnerabilities, actions, PIRs, backlog and links.
