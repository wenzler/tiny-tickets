# Vulnerability management (generic vulnerability objects)

In ITIL 4 this capability sits under **Information Security Management** (with IT Asset Management / Service Configuration Management for CI context). "Vulnerability management" is the operational practice/process, not a separate ITIL practice name. NIST NVD is one external source of CVE data.

## Generic vulnerability object

Tiny Tickets stores a provider-neutral **vulnerability definition** (`vulnerabilities.json` -> `VulnerabilityDTO`):

```json
{
  "cveId": "CVE-2026-1001",
  "title": "...",
  "description": "...",
  "severity": "critical|high|medium|low|unknown",
  "cvssScore": 9.8,
  "cvssVector": "CVSS:3.1/...",
  "publishedAt": "...",
  "modifiedAt": "...",
  "affectedProducts": [{
    "vendor": "microsoft", "product": "windows_server", "version": "2022",
    "criteria": "cpe:2.3:o:microsoft:windows_server:2022:*...",
    "versionStartIncluding": null, "versionStartExcluding": null,
    "versionEndIncluding": null, "versionEndExcluding": null
  }],
  "references": ["https://nvd.nist.gov/vuln/detail/CVE-2026-1001"],
  "source": "nist_nvd"
}
```

## External ingestion, provider adapter only

Core does **not** fetch NVD, schedule imports, paginate, retry or retain API keys - that belongs to an external integration/background worker (the core durable job queue/worker is available for scheduled work; feed fetching remains external). Core exposes:

- `VulnerabilityProviderInterface` (`name()`, `parse(mixed $payload): array`) converting a vendor payload to generic vulnerability arrays.
- `NistNvdProvider` (`src/Security/NistNvdProvider.php`, provider key `nist_nvd`) as an example adapter for NIST NVD API 2.0 JSON payloads (CVE description/severity/metrics/CPE `cpeMatch` version ranges). Fetching the feed is up to the caller.
- `VulnerabilityService::importVulnerabilities($tenantId, $items)` for generic objects posted by an integration; `importWithProvider($tenantId, $provider, $payload)` for provider payloads. Existing identifiers are upserted per tenant.

## Roles and permissions

- `security_manager` (Security Manager) is the dedicated role for vulnerability management. It grants `vulnerabilities.view` and `vulnerabilities.manage` (plus `assets.view` for CI context and `views.manage`) without granting full CMDB write access (`assets.manage`). Create a service account with this role and an API token for the external NVD/feed worker.
- `vulnerabilities.view` - read imported definitions/findings (`GET /api/vulnerabilities`): granted to `security_manager`, `tenant_administrator`, `incident_manager`, `incident_coordinator` and `asset_manager`.
- `vulnerabilities.manage` - import vulnerability data (`POST /api/vulnerabilities/import`): granted to `security_manager`, `tenant_administrator`, `incident_manager` and `asset_manager`. Master administrators have wildcard access. Directory group mappings may grant `security_manager` like other non-privileged tenant roles.

API: `POST /api/vulnerabilities/import` (master admin or `vulnerabilities.manage`) accepts either generic objects:

```json
{"vulnerabilities":[{ "identifier": "GHSA-...", "title": "...", "severity": "high", "affectedProducts": [{"vendor":"...","product":"...","versionEndExcluding":"2.3"}] }]}
```

or a provider payload:

```json
{"provider":"nist_nvd","payload":{ /* raw NVD API 2.0 JSON */ }}
```

`GET /api/vulnerabilities` returns imported definitions, matched findings and summary counts for staff with `vulnerabilities.view` or `vulnerabilities.manage` (or master administrators).

## CI matching

Matching is computed live against CMDB CI properties (`name`, `vendor`, `model`, `operatingSystem`, `version`, `notes`, and custom fields such as database `engine`):

- product/alias matching (`ubuntu_linux` -> ubuntu, `enterprise_linux` -> RHEL/Red Hat, `esxi` -> VMware ESXi, `catalyst_9300`, etc.) uses product tokens/names; vendor is not required because OS/image vendors often differ from hardware vendors and managed-list vendors can be normalized to "Other / third party";
- version ranges (`version`, start/end including/excluding) are compared numerically against versions extracted from CI `version`, `operatingSystem` and engine/runtime fields;
- if a product matches but the CI has no usable version, the finding is flagged `versionUnknown: true`;
- decommissioned CIs are excluded.

## Service-owner report

`ReportingService::serviceOwnerReport` includes `vulnerabilities: {summary, findings, importedCount}` for the owner's CIs plus transitive `dependsOnIds` closure, and per-service `vulnerabilities` findings/counts. The service report page (`#/reports`) renders a vulnerability section (CVE links, severity/CVSS, affected CI, matched product/version) and a per-service summary. Demo data seeds sample NIST-shaped CVEs through `NistNvdProvider` so the report is populated out of the box.

Vulnerability definitions are tenant-scoped, included in tenant export/import/clone, and cascade-deleted with the tenant.
