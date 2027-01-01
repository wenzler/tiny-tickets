# Governance: compliance assessments, service dossiers and ITIL/EU playbook

This document covers the Governance compliance layer added on top of the records/data lifecycle described in [`archiving.md`](archiving.md). The operator remains responsible for legal interpretation, applicability decisions and approval of risks/exceptions; the application provides workflow, evidence integrity and reporting aids, not legal certification.

## Architecture and boundaries

- **Governance app (framework AppModel port #147):** built-in `governance` app (`alwaysEnabled`, rail entry `/governance`, API `/api/governance`) is declared by `GovernanceAppModel` and bound by `GovernanceAppProvider`: 15 objects, 64 authenticated method routes, 6 explicit public privacy routes, 6 framework screens/custom slots, 8 contextual role slots and the app-owned `app:governance:role_pack.core` role pack. `GovernanceContextProvider` supplies actor/target/team context; `GovernancePolicies` supplies direct `can`/`accessMap` decisions (no legacy route-policy descriptors); `GovernanceAppProvider` owns metadata and the `DataAdminContributorInterface` contribution. Routes: `#/governance` (provider-driven lifecycle policies, stage-1 entries, pending destruction/reviews, four-eyes approvals, holds and ledger), `#/governance/compliance` (assessments, findings, schedules, frameworks/templates, service dossiers), `#/governance/services` and `#/governance/services/{id}`, and `#/governance/privacy` (cross-app privacy request queue), all mounted as projected framework slots from `public/assets/js/ui/governance/`. Archive providers register through `ArchiveObjectProviderRegistry`; see [`archiving.md`](archiving.md).
- **Compliance service:** `GovernanceComplianceService` coordinates data-driven frameworks/templates, the tenant obligation register and clock planner, tenant custom template versions, assessment cycles, risk scoring, screening branches, scheduling, findings/risk acceptance, ISO/IEC 27001:2013->2022 migration drafts and service dossiers.
- **Governance-wide audit/evidence ledger:** `GovernanceLedgerService` aggregates tenant-scoped audit sources through `GovernanceAuditSourceInterface`/`GovernanceAuditSourceRegistry` (data-lifecycle ledger, compliance audit, privacy request events, data-management log, app-grant audit, app-credential audit and Doc Drawer connector audit) and cross-app evidence providers through `GovernanceEvidenceProviderInterface`/`GovernanceEvidenceProviderRegistry` (assessment evidence snapshots/manifests, accessible Doc Drawer signed manifests, privacy export metadata and archive packages/tombstones). It is a live read model over existing bounded files (no new tenant file) with search/filtering, retention KPIs, a compliance exception dashboard and filtered JSON/CSV exports (integrity-hashed JSON bundle).
- **Privacy centre:** `PrivacyRequestService` owns public intake/tokens and the Governance privacy workflow; app/account/archive data access is delegated to `PrivacySubjectProviderInterface` providers registered in `PrivacySubjectProviderRegistry` (Tiny Tickets, Doc Drawer, Scope Crepe, Sale Sail, Work Plaza, archive stages and core accounts). Public links/tokens stay at the dedicated sidebar-free `#/privacy` page and `/api/privacy/*`; staff queue APIs live under `/api/governance/privacy/*`. Public privacy routes are explicit public AppModel routes in `GovernanceAppModel` bound through `GovernanceAppProvider` (with the thin `PrivacyController` facade) while keeping the stable `/api/privacy/*` paths. See [`privacy-requests.md`](privacy-requests.md).
- **Audit-safe evidence via Doc Drawer:** submitted assessments are sealed into the restricted `GOV` Doc Drawer (`DrawerService::writeGovernanceEvidenceSnapshot`). If Doc Drawer is disabled or unavailable, submission returns `409 governance_evidence_unavailable` and leaves the assessment in `draft`; no mutable-only fallback is stored. Approved assessments publish an immutable revision and register/verify a Doc Drawer snapshot manifest (`DrawerService::finalizeGovernanceEvidenceSnapshot`). Corrections are new events/revisions; approved snapshots are not edited in place. No blockchain is used.
- **Evidence ACLs:** the `GOV` drawer is `restricted` and its ACL is synchronised for active governance roles (`app:governance:manager`, `app:governance:risk_manager`, `app:governance:reviewer`, `app:governance:board`, `app:governance:auditor`, tenant administrators). Ordinary users receive no tenant-wide access; assigned respondents can access their own assessment evidence via Governance.
- **Scheduling worker:** durable job type `governance_assessments` (`GovernanceAssessmentJobHandler`) calls `runSchedulesSystem()` for a tenant or all tenants. Cycles are keyed by schedule id + period and are idempotent; cycles are never auto-approved.
- **Service ownership source of truth:** service/application CI ownership comes from Tiny Tickets `AssetDTO.ownerId` (read via `AssetRepositoryInterface`). Assessments snapshot subject id/name and owner id/name/email at cycle creation; later ownership changes never rewrite history and are flagged in the dossier/overview exceptions. Unowned services are explicit governance exceptions.

## Roles and permissions

Declared as app-owned capability roles in `GovernanceAppModel` (`app:governance:role_pack.core`, replacing legacy `config/itsm/roles.json`/`permissions.json` governance roles and permissions):

| Role | Capabilities | Use |
| --- | --- | --- |
| `app:governance:manager` | view, manage, privacy.manage, respond, review, compliance.access, audit.access | Governance/GRC lead: lifecycle policies, templates/schedules, privacy queue, assessment review and evidence |
| `app:governance:risk_manager` | respond, risk.manage, compliance.access, audit.access | Risk and obligation owner: creates risk/control/supplier assessments, owns findings/treatment plans, tenant obligation register and notification clocks; proposes risk acceptance to the board; does not manage archive lifecycle or approve its own high risks |
| `app:governance:reviewer` | view, respond, review, compliance.access, audit.access | Governance team reviewer: review queue, request changes, approve normal assessments and verify evidence |
| `app:governance:board` | view, approve, audit, compliance.access, audit.access | Governing Body: accepts/records risk decisions on findings without editing treatment plans, approves high residual risks/assessments via shared approval chains, management-review outputs and four-eyes manual lifecycle approvals (early expiry/anonymisation, hold release/override) |
| `app:governance:auditor` | view, audit, compliance.access, audit.access | Read-only internal/external auditor access to approved evidence, audit and reports |
| `app:governance:privacy_officer` | privacy.manage (+ Tiny Tickets read helpers) | Privacy Officer: handles cross-app privacy requests, exports, erasure previews and audit workflows |
| `app:governance:tenant_admin` (derived, non-assignable) | all governance capabilities | Tenant administration mapped from `core:tenant_administrator`/master/platform admin |
| `app:governance:scoped_responder` (derived, non-assignable) | respond.assigned, compliance.access | Default route-reachability mapping from requester/config manager with row scope enforced by services |

`app:governance:respond` is also assigned to `app:tiny_tickets:configuration_manager` so service-owner-like roles can participate. The scoped `app:governance:respond.assigned` capability is granted to `app:tiny_tickets:service_requester` (and is not a tenant-wide governance view): it only exposes the compliance page and service dossiers with data scoped to the user's owned services, assigned assessments, findings they own/created and obligations where they are the evidence owner. In addition, a user assigned as respondent or current service owner can respond to a service/asset-scoped cycle even without a governance role. Sensitive answers and list/detail views are scoped: governance viewers see the tenant, while other users only see cycles they are assigned to/own, their own service dossiers, their own obligation evidence tasks and findings they own or created. Governance option-list editing is performed by Data management roles (`core:data.manage`/`core:data.approve` plus legacy `app:tiny_tickets:data.*`) through the shared core DataAdminRegistry/CoreAppModel data-admin routes; governance roles do not bypass maker-checker. Lookup metadata is scoped server-side: governance managers/reviewers/risk managers receive subject, assessment, archived-hold-record and active-user pickers; non-staff users receive only the searchable active-user and service/application option lists when they have actual scoped respondent work (owned CI, assigned assessment or subject-owner snapshot), and ordinary requesters receive no tenant-wide user directory or lookup lists. Governance subject `service` question options are searchable over canonical CIs rather than hard-filtered by ownership.

## Searchable lookups and subject resolution

Governance forms and question widgets use the shared `FormRenderer` `autocomplete` field backed by `ui/autocomplete.js` (keyboard/mouse combobox with a hidden canonical id, metadata/static options, existing-value label resolution, dependent option filtering and optional custom entry). No Governance form asks users to type raw relational ids: assessment create/schedule create/finding forms search canonical subject records filtered by `subjectType`; finding forms search accessible assessments (with subject fields hidden when linked); schedule presets resolve the service/application CI to its label; archive holds search known stage-1/stage-2 records (or allow a custom record id within the selected object type); and obligation evidence-owner/assignee/remittance-owner pickers search active users. Rich question widgets (`owner`, `service`, `follow_up.ownerId`) use the same searchable widget, display existing ids as labels and no longer fall back to raw text inputs.

Server-side `GovernanceComplianceService::resolveSubject()` validates the selected tenant record for every configured subject type: `service` (service CI), `application` (application CI), `asset` (any CI), `customer` (customer organisation), `contract` (contract), `project` (project) and `supplier` (configured `asset_vendors` option list); `practice`/`custom` use the subject-name flow. Snapshot id/type/name and subject owner are derived from the resolved record. Assignment remains flexible and optional: assessment create and schedule create/preset default the respondent to the subject owner when available but accept any active tenant user, while finding owner remains optional. Invalid or cross-tenant subject selections return `422 validation_failed` with `subjectId`/`subjectName`; unknown assessment links on findings return `422` with `assessmentId` rather than a 404."

## Data-management option lists

Governance controlled vocabularies are contributed to the shared core Data administration framework through `GovernanceAppProvider::contributeDataAdmin()` (`DataAdminContributorInterface`, bound by `GovernanceAppModel`/`GovernanceAppProvider`). They appear in **Data management -> Option lists** with base entries from `config/itsm/governance.json`, immutable base IDs, tenant entries in `tenant_value_lists.json`, per-list action metadata and maker-checker change approval:

| Option list key | Config key | Tenant actions |
| --- | --- | --- |
| `governance_subject_types` | `subjectTypes` | create, update, deactivate |
| `governance_template_types` | `templateTypes` | create, update, deactivate |
| `governance_control_statuses` | `controlStatusOptions` | create, update, deactivate |
| `governance_obligation_recurrences` | `obligationRecurrences` | create, update, deactivate |
| `governance_clock_anchors` | `clockAnchors` | create, update, deactivate |
| `governance_clock_stages` | `clockStages` | create, update, deactivate |
| `governance_obligation_evidence_statuses` | `obligationEvidenceStatuses` | create, update, deactivate |
| `governance_follow_up_statuses` | `followUpStatuses` | create, update, deactivate |
| `governance_question_types` | `questionTypes` | read-only (ids are code-backed by renderer/validator) |
| `governance_intervals` | `intervals` | read-only (ids are code-backed by scheduling cadence logic) |

`GovernanceAppProvider::contributeMeta()` and `GovernanceComplianceService` read active options from `DataListService::optionsFor()` so tenant entries, labels and deactivations immediately drive form metadata, metadata selectors, template/scope/type validation, obligation recurrence/clock/evidence validation, follow-up statuses, control-status answers and subject resolution. Existing records keep stored values if a tenant entry is later deactivated; deactivated entries are omitted from new use. Tenant-defined subject types use the custom-name fallback in assessment/finding/schedule forms (the canonical record lookup remains only for tenant/service/asset/application/customer/contract/supplier/project), and tenant-defined template/control/template-type values are accepted by server validation. Base config entries remain immutable. The demo tenant seeds one tenant-added `governance_clock_stages` entry (`Board escalation`) to exercise the shared option-list path.

## Framework and template catalogue

Definitions live in `config/itsm/governance.json` (top-level `governance`) and are exposed in metadata/API; no questions are hard-coded in PHP.

### Shipped core packs (active by default)

- **GDPR & ePrivacy** (`gdpr`, version `2016/679 + ePrivacy`): pre-PIA/PTA screening (yearly default; yes on the high-risk trigger branches to a linked DPIA draft), PIA/DPIA, TIA, CIA confidentiality/integrity/availability classification (yearly default), ROPA Article 30 review (yearly), legitimate-interests assessment (LIA), supplier due diligence, and ROPA/DSR/breach/retention obligations.
- **ISO/IEC 27001:2013** (`iso27001`, version `2013`, with 27002:2013): risk assessment with likelihood x impact/treatment, 14 Annex A domain overview, **full 114-control Annex A self-assessment** (`iso27001_2013_annex_a_full`), a **dedicated ISO/IEC 27002:2013 implementation guidance template** (`iso27002_2013_controls`, 114 controls) and SoA review. **2013 remains the explicit baseline.** ISO/IEC 27001:2022 is an opt-in migration/version pack (below) and is not silently blended into 2013 results.
- **ITIL 4** (`itil4`, version `4 (2019-2020 practice guidance)`): derivative service governance and practice maturity review covering direction/GRC, service ownership, value streams, four dimensions, measurement/continual improvement and operational practice checks.

### Optional tenant-activated packs (inactive by default)

Managers activate optional packs in **Governance -> Compliance -> Framework settings** (`PATCH /api/governance/compliance/settings`):

- **NIS2 readiness** (`nis2`, version `2022/2555`): applicability screening (sector/size/cloud-managed services), management oversight/training, risk measures, supply-chain and incident-reporting readiness, with configurable tenant clocks for staged reporting (default 24h early warning, 72h notification and 1-month final report). ISO/IEC 27001 or NIST CSF mapping supports but does not equal NIS2 compliance; national transposition differences are recorded in notes.
- **NIST Cybersecurity Framework 2.0** (`nist_csf`, version `2.0`): optional voluntary crosswalk/profile reference, not a legal substitute.
- **BSI Standard 200-3** (`bsi200_3`, version `200-3`): optional complementary risk-analysis method reference.
- **ISO/IEC 27001:2022 migration/version pack** (`iso27001_2022`, version `2022`): 4 themes / 93 Annex A controls with a full `iso27001_2022_controls` template, obligations, 2013->2022 transition mappings and a migration action (`POST /api/governance/compliance/assessments/{id}/migrate-2022`) that creates a draft 2022 assessment carrying over mapped control statuses from a 2013/27002 assessment. Activation is required before migration.
- **PCI DSS v4.0**, **SOC 2 (2017 + 2022 points)**, **ISO/IEC 27701:2019**, **ISO/IEC 20000-1:2018** and **ISO 22301:2019** are also shipped as opt-in readiness packs with obligations, starter screening templates and crosswalks; they remain clearly version-labelled and do not replace external certification/QSA/CPA assessment.

DORA and TISAX are explicitly excluded from the catalogue. Further future packs (ISO 37301/31000/42001, CRA/AI Act, etc.) remain opt-in extension points.

### Yearly service-owner checklist preset

`config/itsm/governance.json` `assessment.schedulePresets` ships the **Service-owner yearly compliance checklist** (`service_owner_yearly`) bundle for `service`/`application` subjects: yearly **pre-PIA screening** (`gdpr_pre_pia`), **CIA impact classification** (`gdpr_cia`) and **ITIL 4 service governance review** (`itil4_governance_review`). `GET /api/governance/compliance/schedules/presets` lists presets and `POST /api/governance/compliance/schedules/presets/{id}/apply` creates any missing active schedules in one call (idempotent: active schedules already created for the same preset + subject + template are reported as `skipped`). Input accepts subject/respondent, optional `nextDueAt` and interval override; when due date is omitted the preset's `dueInDays`/`dueTimeLocal` (default 30 days at 09:00 tenant timezone) is used. Date-only due dates are interpreted at 09:00 in the tenant timezone and stored as UTC ISO; explicit date-times keep their offset semantics.

Schedule creation also uses each template's `defaultIntervalMonths` when `interval` is omitted (1 -> monthly, 3 -> quarterly, 12 -> yearly, other values -> custom days at 30 days/month). The UI schedule form prefills interval/custom days when the template selection changes, and both the Compliance overview and service dossiers expose the preset action. Service dossiers list all configured schedules with interval, next due, active state and last run.

### Cross-framework mappings

`config/itsm/governance.json` carries derivative mapping packs (`sourceFramework`, `sourceRef`, `sourceLabel`, `targetFramework`, `targetRef`, `targetLabel`, `relationship`, `note`). `GovernanceComplianceService::mappings()` and `GET /api/governance/compliance/mappings?frameworkId=&ref=` expose mappings with source/target active flags so optional packs are labelled rather than silently blended. The catalogue includes:

- **ISO/IEC 27001:2013 -> 2022 migration pack:** every one of the 114 Annex A controls maps to a 2022 control (`relationship: migrates`), used by the migration draft action.
- **NIS2 pack:** Article 21(2)(a)-(j) measures and Article 23(4) staged reporting (24h/72h/1-month) mapped to ISO/IEC 27001:2013, 2022, NIST CSF 2.0 and BSI 200-3.
- **NIST CSF 2.0 pack:** all 21 categories across GOVERN/IDENTIFY/PROTECT/DETECT/RESPOND/RECOVER mapped to ISO/IEC 27001:2013 and 2022.
- **BSI 200-3 pack:** risk-analysis, incident, continuity and review activities mapped to ISO 2013/2022.
- **GDPR, ITIL and opt-in future packs:** GDPR privacy/breach/retention/DSR->ISO 2013/2022, ITIL service practices->ISO/ISO 20000, and starter crosswalks for PCI DSS, SOC 2, ISO/IEC 27701, ISO/IEC 20000-1 and ISO 22301.

One answer/evidence set can therefore satisfy multiple standards while legal duties remain separately tracked; mappings never replace external certification or legal advice.

### Source/licence discipline

The repository stores original **derivative** summaries, references and question wording. It does not reproduce licensed ITIL/ISO/BSI/NIST text verbatim. Framework descriptors carry version labels and baseline notes (including the 2013 vs future 2022 distinction). Owner-supplied sources are local reference material only.

### Template versioning

Built-in templates come from config as immutable published definitions. The shipped ISO catalogue includes the 14-domain overview, the full **114-control ISO/IEC 27001:2013 Annex A** template, the dedicated **114-control ISO/IEC 27002:2013 implementation guidance** template, and the **93-control ISO/IEC 27001:2022** template across Organizational/People/Physical/Technological themes. Tenants can create custom templates (`POST /api/governance/compliance/templates`) and add immutable custom versions (`POST /api/governance/compliance/templates/{id}/versions`) through the **New template** / **New version** authoring modal on the compliance page (title, framework, type, interval/risk scale/board threshold, scope types, description, sections and questions including the richer widgets below), or through the API. Published versions are never edited; assessments persist `templateId` + `templateVersion`. Custom templates, optional-framework settings and tenant obligation register overrides/custom entries export/import with tenant blueprints/clones; governance assessment metadata, findings, schedules, operational audit and obligation audit are not exported (Doc Drawer evidence transfers with the full Doc Drawer bundle). All governance compliance files including `governance_obligations.json` are purged by cascade tenant deletion.

### Tenant obligation register and notification clocks

`governance_obligations.json` overlays the config baseline obligation catalogue with tenant-specific overrides and custom entries. Managers (`app:governance:manage`) and risk managers (`app:governance:risk.manage`) manage entries in **Governance -> Compliance -> Tenant obligation register** or via `/api/governance/compliance/obligations`; viewers can read the merged register. Assigned evidence owners see only their own entries in the compliance inbox/overview and can acknowledge/update evidence status (`POST /api/governance/compliance/obligations/{id}/acknowledge`).

- **Fields:** title, framework, reference, description, regulator/authority, recurrence from configured `obligationRecurrences`, evidence expectations, evidence owner (active tenant user), per-service applicability (`serviceIds`; empty = tenant-wide), `active`, evidence workflow state (`evidenceStatus` from configured `obligationEvidenceStatuses`: pending/in_progress/provided/verified/rejected/not_applicable, `evidenceNotes`, `lastAcknowledgedAt`, `lastAcknowledgedBy`, `lastAcknowledgedByName`). Risk/governance managers or the assigned evidence owner may update evidence state; ownership is enforced server-side.
- **Configurable clocks:** each obligation can carry up to 20 notification clocks with stage (`internal_escalation`, `early_warning`, `incident_notification`, `final_report`, `supervisory_authority`, `data_subject_notification`, `custom`), label, hours (1-8760), trigger anchor (`awareness`, `incident_start`, `confirmation`, `authority_request`), recipient and notes. Baseline GDPR breach defaults to 72h supervisory-authority and data-subject clocks; NIS2 defaults to 24h early warning, 72h incident notification and 720h (1-month) final report. These are tenant-editable defaults, not hard-coded legal advice.
- **Clock planner:** `GET /api/governance/compliance/obligations/{id}/clocks?detectedAt=...` computes each clock's UTC `dueAt` and overdue flag from the configured hours and tenant override; changing an obligation's clocks immediately changes the plan.
- **Override/reset semantics:** editing a config baseline entry stores a tenant override (`builtIn: true`, `overridden: true`); deleting the override restores the config baseline. Custom obligations are created with `gob_...` ids and deleted fully.
- **Dossier applicability:** service dossiers include only active tenant-wide obligations plus obligations whose `serviceIds` explicitly include that service, with regulator, evidence owner, evidence expectations and configured clock chips displayed alongside framework obligations.

## Assessments

### Types, questions and validation

Assessment types include screening/threshold, impact assessment (PIA/DPIA/TIA/CIA-style), risk assessment, control self-assessment/attestation, third-party/supplier due diligence, maturity review and periodic review, exposed via configurable `templateTypes` metadata. Question types supported by the schema and UI, all server-validated, are `boolean`, `single_select`, `multi_select`, `text`, `textarea`, `rich_text`, `date`, `number`, `rating`, `risk` (`likelihood x impact`), `control_status`, `owner`, `service`, `evidence_link` and `follow_up`. The richer widgets render a Markdown rich-text toolbar/preview (`rich_text`), searchable active-tenant owner autocomplete (`owner`), searchable service/application autocomplete (`service`), Drawer link/evidence URL picker (`evidence_link`) and a composite follow-up note/owner/due-date/status widget (`follow_up`). The server rejects unknown users/services, invalid Drawer/URL links, invalid follow-up owners/dates/statuses and overlong text. Required answers are validated on submit; drafts can be saved partially (blank required follow-ups are treated as missing). Risk questions compute scores and map to risk levels using the template's scale/board threshold.

### Lifecycle

`draft -> submitted -> in_review -> changes_requested -> draft/submitted (new revision) -> approved/rejected`, plus `withdrawn`. Every transition appends an assessment event and governance audit entry.

- **Submit:** validates answers, blocks if Doc Drawer is disabled (`409 governance_evidence_unavailable`), writes the immutable evidence snapshot to `GOV`, stores the snapshot node/revision/hash, and evaluates template `branchRules` (for example pre-PIA trigger -> linked DPIA draft for the same subject/respondent).
- **Review:** reviewers can start review, request changes with a reason, reject with a reason and approve. High residual risk (`requiresBoardApproval` from template threshold) requires `app:governance:approve` (`403 governance_board_approval_required`). Strict tenant four-eyes and the shared approval policy block reviewer self-approval (`403 governance_self_approval_blocked`; sole-approver and strict behavior follow `ApprovalPolicyService`). Approval publishes the evidence revision and registers/verifies a snapshot manifest with audit signatures.
- **Shared approval chain:** `config/itsm/governance.json` `assessment.approvalChain` enables an ordered shared approval chain for submissions. Submission creates/replaces a pending `ApprovalService` record with parent `governance_assessment` (governance reviewer step, plus a conditional governing-body step when `requiresBoardApproval`). Reviewer/board decisions made through the shared workflow API/panel (`/api/approvals/{id}/decide`) finalize or reject the assessment via `applyApprovalChainDecision` (final approval seals/verifies evidence; rejection records the reason); direct review decisions synchronize the approval record. The assessment modal embeds the shared tasks/checklists and approval-chain workflow panel, including governance-assessment task parents. Self-approval policy, delegation, expiry and cancellation are handled by the shared approval services.
- **Assignment/deadline:** managers/reviewers can reassign the respondent (owner snapshots stay immutable for history) and extend `dueAt` with a mandatory reason; overdue open cycles surface in overview, inbox and dossier exceptions.
- **ISO 2013->2022 migration:** when the optional `iso27001_2022` pack is active, the assessment modal offers **Create 2022 migration draft** (`POST /api/governance/compliance/assessments/{id}/migrate-2022`). It creates a draft `iso27001_2022_controls` assessment for the same subject/respondent, maps control-status answers through the 2013->2022 migration pack (using worst status when multiple 2013 controls map to one 2022 control), records `sourceAssessmentId`/`migrationSource` and emits a `migrated_from_2013` event. The draft is never auto-approved.
- **Evidence upload:** evidence files are uploaded through Governance into the `GOV` Drawer content-addressed storage (`POST /api/governance/compliance/assessments/{id}/evidence`), pinned by filename/SHA-256 in the evidence snapshot revision attachments and markdown links (`drawer-file://id`). Existing Drawer upload limits/allow-list apply.

### Evidence and verification

- Each submission creates a new revision on the assessment's page under framework/year folders in `GOV`; prior non-published revisions are marked `superseded` for history.
- Approval creates a manifest matching the existing Doc Drawer manifest schema with audit signatures. Verify via `GET /api/governance/compliance/evidence/{id}`, download the verifiable JSON bundle via `/bundle`, or verify offline with `php bin/verify-drawer-manifest`; optional PDF snapshots may be attached by users with Drawer admin access to the restricted drawer.
- The submitted answer set, evidence file hashes and metadata are sealed in the restricted Drawer snapshot (the authoritative audit evidence); Governance keeps workflow state, current answers/reporting extracts and links to the Drawer node/revision/manifest. All access checks are enforced server-side.

## Schedules

Schedules store template/version, subject snapshot, interval (`monthly`, `quarterly`, `yearly`, `one_off`, `event_triggered`, `custom` with days), preset id when created from a preset, next due date, optional assigned respondent and active state. Omitting `interval` derives monthly/quarterly/yearly/custom-days from the template's `defaultIntervalMonths`; date-only `nextDueAt` values use 09:00 tenant-local time converted to UTC. `runSchedulesSystem()` creates at most one cycle per schedule + period key (idempotent), advances `nextDueAt`/`lastRunAt`/`lastPeriodKey`, pauses one-off schedules, skips event-triggered schedules for automatic runs and never auto-approves. The same run also queues idempotent outbox reminders for open assessments due within `reminderDaysBefore` (default 3) days and escalations for overdue or unowned cycles to active governance managers/board/tenant administrators. Message bodies contain only the generic reference, title, due date and link (`#/governance/compliance`) - never answers or evidence files; dedupe state is stored per assessment/day and the run summary reports `reminders`/`escalations`. The same logic runs from **Run due schedules** (`POST /api/governance/compliance/schedules/run`) and the leased worker (`governance_assessments`; payload may include a test `now` for deterministic automation).

## Findings, risks and governing-body approval

Findings can be raised standalone or from an assessment, with severity (`low`/`medium`/`high`/`critical`), likelihood/impact risk score, residual score, treatment (`mitigate`/`transfer`/`avoid`/`accept`/`other`), owner, due date, status (`open`, `in_treatment`, `pending_board_approval`, `accepted`, `closed`) and audit events. Risk managers (`app:governance:risk.manage`), governance managers/reviewers and finding owners/creators own treatment fields (title, description, severity, treatment, owner, due date, likelihood/impact and residual score). Board members (`app:governance:approve`) use the dedicated **Record risk acceptance** decision path/modal (`status`, `residualScore`, `note`), which records a `board_decision` event; they cannot edit treatment fields. High/critical severity, scores at/above the board threshold (16 x 1) or exception wording require `app:governance:approve` to accept (`403 governance_board_approval_required`). Such findings also create a shared `ApprovalService` chain (`finding.approvalChain`, parent `governance_finding`, governing-board role step) storing `approvalId`/`approvalStatus`; a governing-board decision through the shared approval API/workflow panel applies acceptance (`accepted`) or rejection (`open`) and records an approval-chain event, while direct board acceptance synchronizes the shared record. Risk managers cannot accept a board-required finding directly. Overdue open findings appear in the overview/dossier exceptions. Governance managers/reviewers can promote a finding into a linked continual-improvement action (`POST /api/governance/compliance/findings/{id}/improvement-action`) using `ImprovementActionService::createFromGovernance()`; promotion is idempotent and records source type `audit`, source id/label, priority from severity, owner and due date, and a linked id on the finding. They can also create workflow checklist tasks attached to a `governance_finding` parent (`POST /api/governance/compliance/findings/{id}/task`); `WorkflowParentService`/`TaskService` recognise both `governance_finding` and `governance_assessment` parents, enforce parent visibility, default assignee/due date from the finding and allow governance managers/risk managers/reviewers to work governance-parent tasks without the Tiny Tickets task-manager role (board members can view but not create/edit tasks). Linked task ids are recorded on the finding and audit.

## Service compliance dossier

For every service/application CI visible to the actor:

- **Overview** (`GET /api/governance/compliance/services`): owner, criticality/environment, assessment/open/overdue counts, open findings, next due, max risk score, owner-changed flag; cross-service exceptions list unowned services, overdue assessments/findings and owner changes (governance viewers only).
- **Dossier** (`GET /api/governance/compliance/services/{id}`): live service ownership and CMDB fields, operations signals from `ServiceProfileService` (open incidents, active changes, open problems/requests, published/draft knowledge, vulnerability summary, satisfaction, dependency count), active frameworks and applicable tenant-register obligations (including regulator, evidence owner, evidence expectations and configured notification clocks), assessment cycles with risk/evidence status, findings, verified evidence manifest links and review/audit history.
- **Management review pack:** `GET /api/governance/compliance/services/{id}/management-review-pack` returns a formal pack (`tiny-tickets-governance-management-review-pack-v1`) containing generated metadata, summary counts, review agenda, operations/frameworks/obligations/clocks/assessments/findings/evidence/schedules/exceptions/history, a review-record sign-off form and a SHA-256 `integrity.contentHash`. `GET .../management-review-pack/pdf` renders the printable pack PDF (signed-off review record and integrity hash included). The dossier header offers **Management review pack (PDF)**; both endpoints use the same dossier access rule (governance viewers or current service owner).
- Access is limited to governance viewers or the current service owner (`ownerId`); unrelated users receive `403`. Ownership changes are detected against assessment owner snapshots instead of rewriting history.

## Governance-wide audit/evidence ledger

`#/governance/audit` (sidebar **Audit & evidence**) exposes the unified Governance audit and evidence view for governance staff (`app:governance:view`, `manage`, `risk.manage`, `review`, `approve` or `audit`). Scoped responders (`app:governance:respond.assigned`, service owners) cannot read the tenant-wide ledger.

- **Unified audit sources:** `GovernanceLedgerService` normalises every source into the same event shape (`id`, `at`, `source`, `sourceLabel`, `category`, `app`, `action`, `outcome`, `actorId`/`actorName`, `targetType`/`targetId`/`targetLabel`, `summary`, `details`):
  - `lifecycle` - data-lifecycle ledger (`governance_lifecycle_ledger.json`);
  - `compliance` - compliance audit trail (`governance_audit.json`);
  - `privacy` - privacy request lifecycle events (handler notes summarised generically; before/after personal-data values and internal note prose are never exported);
  - `data_management` - data-management maker-checker log (`data_management_log.json`; payload values are represented by keys only, not exported raw);
  - `grants` and `credentials` - app grant changes, app-token allow/deny calls and service-principal credential create/rotate/revoke audit (`app_grant_audit.json`);
  - `connectors` - Doc Drawer connector administration/test/invocation audit (`drawer_connector_audit.json`).
- **Search and filters:** free-text search (`q`) across events/evidence, audit source, category, outcome, actor, date range (`from`/`to`), evidence source, evidence status, event/evidence limits. Invalid dates return `422 validation_failed`.
- **Retention KPIs:** active record count from archive providers, enabled/total policies and coverage %, stage-1 packages, stage-2 packages, anonymised packages, tombstones, active holds, pending/blocked destruction, pending four-eyes approvals/reviews, lifecycle ledger count, last archive/policy activity, and evidence total/verified/pending/revoked counts.
- **Compliance exception dashboard:** live exceptions with severity, count, message and linked items: overdue assessment cycles/schedules/findings, board-required findings awaiting risk acceptance, high-risk assessments awaiting board approval, unowned services, service-owner snapshot changes, rejected/missing-owner/pending obligation evidence, overdue privacy requests, blocked/pending archive destruction, pending lifecycle approvals/reviews, active legal holds, denied cross-app calls, connector failures, revoked evidence and unverified evidence manifests. Exceptions only appear when their count is non-zero and are severity-sorted.
- **Cross-app evidence index:** normalised evidence rows from assessments (snapshot/revision/manifest links and verification state), Doc Drawer signed manifests (only drawers visible to the actor; verification/signature/PDF metadata), privacy subject exports (metadata only, never bundle contents or requester contact details) and archive packages/tombstones (stage/checksum/destruction status). Each row carries source/app/type/status/verified/hash/target/link for filtering and audit review.
- **Export:** `GET /api/governance/audit/export` returns a filtered `tiny-tickets-governance-audit-bundle-v1` JSON bundle (KPIs, exceptions, sources, events, evidence and a SHA-256 `integrity.contentHash` over the bundle content) by default, or CSV for `entity=events`/`evidence` with formula-leading cell neutralisation. The page offers export bundle, events CSV and evidence CSV buttons preserving the current filters.
- **Redaction boundary:** audit/evidence views intentionally omit secrets (password hashes, API tokens, credential secrets/ciphertexts), full data-change payload values, privacy handler note prose and personal-data before/after values. All filtering and tenant isolation are enforced server-side; source adapters receive only the tenant id/actor context.

## UI and API

### UI routes

- `#/governance/compliance` - framework settings, tenant obligation register CRUD/clocks and owner evidence acknowledgement, assessments/inbox/review queue, findings with board risk-acceptance action, schedules, frameworks/mappings, custom template authoring/versioning modal, and service dossier list. Route access includes the scoped `app:governance:respond.assigned` capability for service/obligation owners.
- `#/governance/services` and `#/governance/services/{id}` - service compliance dossiers (including **Management review pack (PDF)** export).
- `#/governance/audit` - unified audit/evidence ledger: search/filters, retention KPIs, compliance exception dashboard, cross-app evidence index and filtered JSON/CSV export.
- `#/governance/privacy` - Governance privacy queue, provider coverage, request detail/export/erasure/restriction/rectification workflows. The public/auth requester page stays at `#/privacy` as a dedicated sidebar-free page for all apps linked from the user dropdown (no Trust sidebar section).
- Assessment detail modal renders template questions dynamically (including rich text, searchable owner/service autocomplete widgets, evidence link picker and follow-up widget), supports draft save, evidence upload, submit, withdraw, deadline extension, reassignment, review actions, ISO 2013->2022 migration draft creation, evidence manifest verification/bundle download, linked findings/tasks and the shared workflow tasks/approval-chain panel. The compliance page and service dossier page offer the yearly service-owner checklist preset action; the dossier shows upcoming schedules alongside assessments, findings, obligations/clocks and evidence.

### API endpoints (`/api/governance/compliance`)

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/` | Compliance overview: frameworks, templates, obligations/clocks, settings, assessments/inbox/review queue, findings, schedules, dossiers, permissions |
| PATCH | `/settings` | Activate optional tenant frameworks |
| GET | `/mappings` | Cross-framework mappings (`frameworkId`, `ref`) with active flags |
| GET/POST | `/templates` | List catalogue / create custom template (authoring UI + API) |
| GET/POST | `/templates/{id}/versions` | List versions / add new immutable custom version (authoring UI + API) |
| GET/POST | `/assessments` | List scoped assessments / create cycle |
| GET | `/assessments/{id}` | Detail with template questions, answers, events, findings and capabilities |
| PATCH | `/assessments/{id}/answers` | Save/validate draft answers |
| POST | `/assessments/{id}/submit` | Validate, seal evidence snapshot in GOV, create branches and create/replace the configured shared approval chain (`governance_assessment` parent) |
| POST | `/assessments/{id}/review` | `start_review`, `request_changes`, `reject`, `approve` |
| POST | `/assessments/{id}/withdraw` | Withdraw open cycle with note |
| POST | `/assessments/{id}/migrate-2022` | Create an ISO/IEC 27001:2022 draft from a 2013/27002 assessment using the migration mapping pack (`app:governance:manage`; 2022 pack must be active). |
| POST | `/assessments/{id}/extend` | Extend deadline with reason |
| POST | `/assessments/{id}/assign` | Reassign respondent or return to unassigned queue (audited, snapshots unchanged) |
| POST | `/findings/{id}/improvement-action` | Promote finding to linked continual improvement action (idempotent; governance manager/reviewer) |
| POST | `/findings/{id}/task` | Create a workflow checklist task attached to a `governance_finding` parent (tasks also attach to `governance_assessment` via shared workflow API) |
| POST | `/assessments/{id}/evidence` | Multipart file upload to restricted GOV Drawer storage |
| GET/POST | `/obligations` | List merged tenant obligation register (scoped for evidence owners) / create custom obligation with regulator, recurrence, evidence owner, service applicability and clocks (`app:governance:manage` or `app:governance:risk.manage` for write). |
| PATCH/DELETE | `/obligations/{id}` | Override/update baseline or custom obligation / delete custom or reset baseline override (`app:governance:manage` or `app:governance:risk.manage`). |
| POST | `/obligations/{id}/acknowledge` | Evidence owner or risk/governance manager records `evidenceStatus`/`evidenceNotes` with acknowledgement audit/timestamp. |
| GET | `/obligations/{id}/clocks?detectedAt=` | Compute tenant-configured breach/notification clock due timestamps from a detection anchor. |
| GET/POST | `/findings` | List scoped findings / create finding |
| PATCH | `/findings/{id}` | Update status/treatment/owner/due/residual score |
| GET | `/schedules/presets` | List configured schedule presets (yearly service-owner bundle) |
| POST | `/schedules/presets/{id}/apply` | Apply preset idempotently for a subject (creates missing pre-PIA/CIA/ITIL yearly schedules) |
| GET/POST | `/schedules` | List / create schedule (interval defaults from template `defaultIntervalMonths`) |
| PATCH | `/schedules/{id}` | Pause/resume, change next due/assignee/title |
| POST | `/schedules/run` | Run due schedules now |
| GET | `/services`, `/services/{id}` | Service dossier list / detail |
| GET | `/services/{id}/management-review-pack` and `/pdf` | Formal management review pack JSON with integrity hash / printable PDF export (governance viewers or current service owner). |
| GET | `/evidence/{manifestId}` | Verify approved evidence manifest + bundle |
| GET | `/evidence/{manifestId}/bundle` | Download verifiable JSON bundle |
| GET | `/audit` | Filterable governance compliance audit log (legacy compliance-scoped view) |
| GET | `/api/governance/audit` | Unified Governance audit/evidence ledger overview with `q`, `source`, `category`, `outcome`, `actor`, `from`, `to`, `evidenceSource`, `evidenceStatus`, `evidenceApp`, `limit`, `evidenceLimit`; returns sources, KPIs, compliance exceptions and evidence index. |
| GET | `/api/governance/audit/export` | Filtered export: `format=json` audit bundle (`tiny-tickets-governance-audit-bundle-v1` with integrity content hash) or `format=csv&entity=events|evidence`. |

## Demo data: GOV drawer and derivative playbook

Demo seeding enables Doc Drawer and creates/uses the restricted `GOV` drawer (`GOV - Governance evidence & ITIL 4 playbook`) containing 48 published derivative pages from `config/itsm/governance.json` arranged under grouped folders in the `ITIL 4 & governance playbook` root folder. Every page is original derivative guidance with a no-licensed-text note; manual/out-of-system steps are marked throughout with evidence reference/date expectations.

1. **ITIL 4 overview & roles**
   - **ITIL 4 governance, GRC and value system** - dense SVS map (guiding principles, governance/GRC boundary, six service value chain activities, four dimensions, 34 practice groups), role accountability summary, direction/planning/improvement loop and manual/out-of-system steps.
   - **ITIL 4 roles, responsibilities and delegation map** - 17 role families with core responsibilities, safe-to-delegate work, retained decisions/approvals and Tiny Tickets screen/evidence anchors; Tiny Tickets governance/operational role mapping; delegation rules and anti-patterns.
2. **Service owner governance & readiness**
   - **Service owner operating manual**, **Service owner governance sketch** - mandate/boundaries, monthly/quarterly/annual cadence, service-owner RACI, input-gathering map and immediate red flags.
   - **Service owner audit scope and evidence inputs** - audit/assessment scope map (ITIL 4 governance, ISO/IEC 27001:2013 ISMS, GDPR/ePrivacy ROPA/DPIA/TIA/retention, NIS2 readiness, security/vulnerability/pen-test, internal/external audit, continuity/DR/BIA, supplier/contract, licence/asset/financial, change/release/problem quality), evidence-pack checklist, audit calendar, delegation and evidence-quality rules.
   - **Service readiness checklists** - design/transition/go-live, operations/security/supplier and audit/continuity/improvement pages with 245 `- [ ]` evidence-checked items, structured sections, go-live acceptance gates and explicit manual evidence.
3. **ITIL 4 practice guides (34)**
   - **ITIL 4 practices at a glance (34 numbered practices)** - one numbered header line plus 1-2 condensed explanation lines per practice, grouped into 14 general management, 17 service management and 3 technical management practices.
   - **ITIL 4 practice 01-34** - one deep guide per practice: purpose; value-stream activities; activity-level RACI; inputs/outputs; KPIs; risks and controls; Tiny Tickets screen/API mapping; manual/out-of-system evidence; numbered condensed advisory (header + 1-2 lines).
4. **Matrices & review templates**
   - **ITIL 4 practice RACI and KPI matrix (34 practices)** - cross-practice RACI/example KPI table, usage guidance and KPI hygiene.
   - **Annual service governance review template** and **Quarterly service governance review template** - pre-work, scoped agenda sections, decision/action tables, sign-off/review record and manual evidence references.
   - **Governance board calendar and escalation path** - monthly/quarterly/annual/event-driven cadence, escalation steps, escalation matrix and board reporting minimums.
5. **European compliance & evidence**
   - **European compliance procedures (GDPR, ISO 27001:2013, optional NIS2)** - procedures plus service-owner evidence/review linkage and audit evidence index expectations.

Demo seeding also checks page titles before creating nodes, so rerunning demo seeding on an existing demo tenant creates missing playbook pages/groups without replacing existing revisions.

Demo fixtures also include a completed approved ITIL 4 service governance review with sealed snapshot, verified manifest, attached PDF snapshot and a verified detached ES256 cryptographic signature (all visible in the unified `#/governance/audit` ledger/evidence view); an overdue pre-PIA screening cycle; an upcoming CIA classification draft cycle; a linked remediation finding with linked improvement action and tasks; a tenant obligation register fixture bound to the demo service with editable internal-escalation and 48h authority clocks; the yearly service-owner checklist preset schedules (pre-PIA, CIA and ITIL 4) for the payments service; and governance accounts `demo-governance-manager`, `demo-governance-risk-manager`, `demo-governance-board`, `demo-governance-reviewer` and `demo-governance-auditor` (password `demo`).

## Files and tenant lifecycle

Tenant files: `governance_assessments.json`, `governance_assessment_templates.json`, `governance_obligations.json`, `governance_schedules.json`, `governance_findings.json`, `governance_settings.json`, `governance_audit.json` (all bounded). Evidence lives in the `GOV` Doc Drawer (`drawer_*.json`, blobs, manifests). Template versions, optional-framework settings and tenant obligation overrides/custom entries (including evidence acknowledgement fields) export/import with blueprints/clones; operational assessment data/audit are not exported; cascade deletion removes all governance compliance files including `governance_obligations.json` and Drawer data. Existing installations upgrading to obligation evidence fields and assessment/finding approval-link fields can run the offline idempotent migration `php bin/migrate-governance-compliance` (supports `--dry-run`, JSON or `--sqlite`). The unified audit/evidence ledger is a live read model over the existing bounded files and does not introduce a new tenant file.

## Follow-ups / boundaries

- Privacy centre migration and cross-app provider hooks are implemented; see [`privacy-requests.md`](privacy-requests.md).
- Lifecycle archive providers now cover Tiny Tickets records/customers/contracts, Doc Drawer, Scope Crepe projects, Sale Sail closed CRM objects and Work Plaza product inventory; further app-specific providers can register through `ArchiveObjectProviderInterface` without changing the lifecycle engine.
- Rich-text answers use the shared Markdown renderer (toolbar + preview) and are stored as Markdown text; further future opt-in framework packs (ISO 37301/31000/42001, CRA/AI Act, etc.) remain extension points; the full 114-control ISO/IEC 27001:2013 and 27002:2013 banks, ISO/IEC 27001:2022 migration pack, obligation register/clocks/evidence workflow, management-review pack export and comprehensive mapping packs are implemented.
