/**
 * Privacy & data trust centre and GDPR request centre. Shared by the public
 * email-footer route and authenticated shell: public request intake, signed
 * verification/status tracking, and a staff privacy queue for handlers.
 */
import { dataSource, apiBaseUrl } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell, renderPublicLayout } from '../ui/shell.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
import { emptyBlock } from '../ui/project-widgets.js';
import { openModal } from '../ui/modal.js';

function supportLabel(supportEmail, publicView) {
  return supportEmail
    ? `<a href="mailto:${escapeHtml(supportEmail)}" class="fw-semibold">${escapeHtml(supportEmail)}</a>`
    : (publicView ? 'the service desk address shown in your incident email' : 'your service desk administrator');
}

function privacyCards(supportEmail, publicView) {
  const contact = supportLabel(supportEmail, publicView);
  return [
    {
      icon: 'bi-database-lock',
      title: 'What we store for an incident',
      items: [
        '<strong>Requester details:</strong> name and email address, plus whether update emails are enabled.',
        '<strong>Incident content:</strong> summary, description, category, impact, urgency, priority, status, SLA timestamps, linked configuration items and assignment.',
        '<strong>Conversation:</strong> public replies, internal notes and an audit timeline of changes.',
        '<strong>Email record:</strong> queued update emails, delivery status and attempts.',
      ],
      footer: 'Tiny Tickets has no analytics, advertising pixels, third-party embeds or remote fonts.',
    },
    {
      icon: 'bi-folder2',
      title: 'Where the data lives',
      items: [
        'Incidents, tenants, groups, routing rules, counters and the email outbox are JSON documents in a protected <code>data/</code> directory outside the public web root.',
        'Users, password hashes, role assignments and support-group memberships live in <code>secrets.json</code>. Passwords are stored only as <code>password_hash()</code> digests.',
        'The data directory is denied by web-server rules and <code>secrets.json</code> is restricted to the application owner on POSIX hosts.',
        'All front-end libraries are bundled locally; the browser talks only to this installation.',
      ],
    },
    {
      icon: 'bi-envelope-check',
      title: 'Email updates on incidents',
      items: [
        '<strong>Lawful basis:</strong> handling your incident request and keeping you informed is necessary to respond to you (steps prior to a contract / the organisation\'s legitimate interest in resolving IT incidents). These are transactional service updates, never marketing.',
        'Emails go only to the requester\'s address - never CC, BCC, marketing lists or other requesters.',
        '<strong>Never included:</strong> internal notes, resolution notes, assignee names, priority, SLA data, routing rules, linked configuration items or other incidents.',
        'No tracking pixels, remote images or rewritten links. Messages are plain, minimal and state why they were sent.',
        'Every email links to this page and includes a personal unsubscribe link. Using it stops future incident emails immediately; the preference change is recorded in the incident timeline.',
        'Internal notes and internal resolution notes are never emailed, whatever the preference.',
      ],
    },
    {
      icon: 'bi-person-check',
      title: 'Your choices and rights',
      items: [
        '<strong>Access, portability &amp; rectification:</strong> submit a privacy request below for a copy of your data or to correct it.',
        '<strong>Erasure, restriction &amp; objection:</strong> submit a request below. Requests are handled under the organisation\'s GDPR procedures and applicable retention/legal-hold obligations.',
        '<strong>Withdraw email updates:</strong> use the unsubscribe link in any incident email, submit a consent withdrawal request below, or ask the service desk.',
        '<strong>Complaints:</strong> you may contact the service desk first and also lodge a complaint with your local data protection supervisory authority.',
      ],
      footer: 'Do not put special-category or unrelated personal data in free-text fields; describe only what is needed for your request.',
    },
    {
      icon: 'bi-clock-history',
      title: 'Retention, verification and security',
      items: [
        'The operating organisation decides how long incident records and email logs are kept. Define a retention schedule and legal-hold procedure before production use.',
        'Privacy requests are acknowledged and verified through a signed email link before any personal data is disclosed or erased. Status links are signed and time-limited.',
        'Role-based access is enforced on every API request. Privacy requests are visible only to authorised privacy handlers (tenant administrators and the privacy officer role).',
        'Tenant isolation is enforced in the data layer: every query is scoped to the tenant of the request or signed-in user.',
      ],
    },
  ].map((card) => `
    <section class="tt-card tt-privacy-card">
      <div class="tt-card-head"><h2 class="tt-card-title"><i class="bi ${card.icon}" aria-hidden="true"></i>${card.title}</h2></div>
      <div class="tt-card-body pt-0">
        <ul>${card.items.map((item) => `<li>${item}</li>`).join('')}</ul>
        ${card.footer ? `<p class="small text-body-secondary mt-3 mb-0">${card.footer}</p>` : ''}
      </div>
    </section>`).join('');
}

function routeQuery() {
  const hash = String(window.location.hash || '');
  const idx = hash.indexOf('?');
  return new URLSearchParams(idx >= 0 ? hash.slice(idx + 1) : '');
}

const STATUS_TONES = {
  submitted: 'secondary', identity_pending: 'warning', verified: 'info', in_progress: 'primary',
  awaiting_requester: 'warning', completed: 'success', rejected: 'danger', withdrawn: 'secondary',
};

function statusLabel(status) {
  return String(status || 'submitted').replace(/_/g, ' ').replace(/^\w/, (c) => c.toUpperCase());
}

function formatWhen(value) {
  if (!value) return '-';
  return String(value).slice(0, 16).replace('T', ' ') + ' UTC';
}

function permissionList(perms = {}) {
  const keys = ['view', 'edit', 'review', 'publish', 'manage'].filter((key) => perms[key]);
  return keys.length ? keys.join(', ') : 'none';
}

function requesterStatusHtml(status) {
  const events = Array.isArray(status.events) ? status.events : [];
  const verifyButton = status.verified
    ? badge('Identity verified', 'success', 'bi-person-check')
    : '<button type="button" class="btn btn-sm btn-primary" data-privacy-verify-token><i class="bi bi-envelope-check me-1" aria-hidden="true"></i>Verify my email</button>';
  const download = status.exportReady
    ? `<a class="btn btn-sm btn-success" data-privacy-download-export href="${escapeHtml(apiBaseUrl() + (status.downloadPath || ''))}"><i class="bi bi-download me-1" aria-hidden="true"></i>Download my export</a>`
    : '';
  return `<div class="d-flex flex-wrap justify-content-between gap-2 align-items-start mb-3">
      <div>
        <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
          <span class="tt-mono fw-semibold" data-privacy-status-reference>${escapeHtml(status.reference || '')}</span>
          ${badge(statusLabel(status.status), STATUS_TONES[status.status] || 'secondary', 'bi-shield-check')}
          ${status.overdue ? badge('Overdue', 'danger', 'bi-exclamation-octagon') : ''}
        </div>
        <div class="small text-body-secondary">Type: <strong>${escapeHtml(String(status.type || '').replace(/_/g, ' '))}</strong> - Submitted ${escapeHtml(formatWhen(status.submittedAt))} - Due ${escapeHtml(formatWhen(status.dueAt))}</div>
      </div>
      <div class="d-flex flex-wrap gap-2">${verifyButton} ${download}</div>
    </div>
    ${status.outcomeMessage ? `<div class="alert alert-info small" role="note" data-privacy-outcome>${escapeHtml(status.outcomeMessage)}</div>` : ''}
    <dl class="tt-info-list mb-3">
      <div class="tt-info-row"><dt>Verification</dt><dd>${status.verified ? 'Verified' : 'Pending verification - verify using the signed link emailed to you'}</dd></div>
      <div class="tt-info-row"><dt>Response target</dt><dd>${escapeHtml(String(status.policy?.responseTargetDays ?? 30))} day(s)</dd></div>
      ${status.extendedAt ? `<div class="tt-info-row"><dt>Deadline extended</dt><dd>${escapeHtml(formatWhen(status.extendedAt))}</dd></div>` : ''}
      ${status.clockStoppedAt ? `<div class="tt-info-row"><dt>Clock stopped</dt><dd>${escapeHtml(formatWhen(status.clockStoppedAt))}</dd></div>` : ''}
    </dl>
    <h3 class="h6 fw-bold">Progress</h3>
    <div class="small" data-privacy-status-events>${events.length ? events.map((event) => `<div class="border-bottom py-1"><span class="text-body-secondary">${escapeHtml(formatWhen(event.at))}</span> - ${escapeHtml(event.summary || event.type || '')}</div>`).join('') : '<span class="text-body-secondary">No progress events yet.</span>'}</div>`;
}

function renderRequestFormHtml(options) {
  const types = Array.isArray(options.requestTypes) ? options.requestTypes : [];
  const contactEmail = options.contactEmail || options.supportEmail || '';
  return `<div class="alert alert-info small d-flex gap-2 align-items-start" role="note">
      <i class="bi bi-shield-check mt-1" aria-hidden="true"></i>
      <div>
        Submit a privacy request for <strong>${escapeHtml(options.tenant?.name || 'this service desk')}</strong>. We store only the details needed to handle your request, send a signed acknowledgement link to verify your email, and respond within the configured target of <strong>${escapeHtml(String(options.responseTargetDays ?? 30))}</strong> day(s). No personal data is disclosed until your email is verified.
        ${contactEmail ? `<div class="mt-1">Privacy contact: <a href="mailto:${escapeHtml(contactEmail)}">${escapeHtml(contactEmail)}</a></div>` : ''}
      </div>
    </div>
    <form class="row g-3" data-privacy-request-form novalidate>
      <div style="position:absolute;left:-10000px;top:auto;width:1px;height:1px;overflow:hidden;" aria-hidden="true">
        <label for="privacy-request-website">Website</label>
        <input id="privacy-request-website" name="website" type="text" tabindex="-1" autocomplete="off">
      </div>
      <input type="hidden" name="tenant" value="${escapeHtml(options.tenant?.slug || '')}">
      <div class="col-md-6"><label class="form-label fw-semibold" for="privacy-req-name">Your name</label><input class="form-control" id="privacy-req-name" name="name" maxlength="120" required></div>
      <div class="col-md-6"><label class="form-label fw-semibold" for="privacy-req-email">Email address</label><input class="form-control" id="privacy-req-email" name="email" type="email" maxlength="200" required></div>
      <div class="col-md-6"><label class="form-label fw-semibold" for="privacy-req-type">Request type</label><select class="form-select" id="privacy-req-type" name="type" required>${types.map((t) => `<option value="${escapeHtml(t.id)}">${escapeHtml(t.label || t.id)}</option>`).join('')}</select></div>
      <div class="col-md-6"><label class="form-label fw-semibold" for="privacy-req-contact">Preferred contact</label><select class="form-select" id="privacy-req-contact" name="preferredContact"><option value="email">Email</option><option value="phone">Phone</option><option value="portal">Portal</option></select></div>
      <div class="col-12"><label class="form-label fw-semibold" for="privacy-req-refs">Incident references (optional)</label><input class="form-control" id="privacy-req-refs" name="incidentReferences" placeholder="e.g. INC-000012, INC-000034" maxlength="1000"></div>
      <div class="col-12"><label class="form-label fw-semibold" for="privacy-req-details">Request details</label><textarea class="form-control" id="privacy-req-details" name="details" rows="4" maxlength="4000" required placeholder="Describe what you want us to do. Do not include unrelated or special-category data."></textarea></div>
      <div class="col-12 d-flex flex-wrap gap-2 align-items-center"><button type="submit" class="btn btn-primary" data-privacy-submit><i class="bi bi-send me-1" aria-hidden="true"></i>Submit privacy request</button><span class="small text-body-secondary">A signed verification link will be queued to your email address.</span></div>
    </form>
    <div class="mt-3" data-privacy-submit-result aria-live="polite"></div>`;
}

function staffQueueHtml(data) {
  const rows = Array.isArray(data.requests) ? data.requests : [];
  const counts = data.counts || {};
  const filters = `<div class="tt-filter-bar" role="search" aria-label="Filter privacy requests">
      <div class="tt-filter"><label for="privacy-queue-status">Status</label><select class="form-select" id="privacy-queue-status">
        <option value="">All statuses</option>
        ${Object.keys(STATUS_TONES).map((s) => `<option value="${s}">${escapeHtml(statusLabel(s))} (${escapeHtml(String(counts[s] ?? 0))})</option>`).join('')}
      </select></div>
      <div class="tt-filter tt-filter-grow"><label>Summary</label><div class="d-flex flex-wrap gap-2 pt-1">
        <span class="tt-chip" data-privacy-total>${escapeHtml(String(data.total ?? rows.length))} shown</span>
        <span class="tt-chip"><i class="bi bi-exclamation-octagon" aria-hidden="true"></i>${escapeHtml(String(counts.overdue ?? 0))} overdue</span>
        <span class="tt-chip"><i class="bi bi-person-check" aria-hidden="true"></i>${escapeHtml(String(data.policy?.responseTargetDays ?? 30))} day target</span>
      </div></div>
    </div>`;
  if (!rows.length) {
    return filters + `<div data-privacy-queue>${emptyBlock('bi-shield-check', 'No privacy requests match this filter', 'New requests submitted from the public Privacy & data page appear here.')}</div>`;
  }
  return filters + `<div class="table-responsive" data-privacy-queue><table class="table table-sm align-middle mb-0">
    <thead><tr><th>Reference</th><th>Requester</th><th>Type</th><th>Status</th><th>Due</th><th>Export</th><th></th></tr></thead>
    <tbody>${rows.map((row) => `<tr data-privacy-request-id="${escapeHtml(row.id)}" data-privacy-status="${escapeHtml(row.status)}">
      <td><span class="tt-mono fw-semibold">${escapeHtml(row.reference)}</span><div class="small text-body-secondary">${escapeHtml(formatWhen(row.submittedAt))}</div></td>
      <td>${escapeHtml(row.requesterName)}<div class="small text-body-secondary">${escapeHtml(row.requesterEmail)}</div></td>
      <td>${escapeHtml(String(row.type || '').replace(/_/g, ' '))}</td>
      <td>${badge(statusLabel(row.status), STATUS_TONES[row.status] || 'secondary', 'bi-shield-check')} ${row.overdue ? badge('Overdue', 'danger', 'bi-exclamation-octagon') : ''}</td>
      <td class="small">${escapeHtml(formatWhen(row.dueAt))}</td>
      <td class="small">${row.exportReleased ? badge('Released', 'success') : (row.hasExport ? badge('Prepared', 'info') : '<span class="text-body-secondary">-</span>')}</td>
      <td class="text-end"><button type="button" class="btn btn-sm btn-outline-secondary" data-privacy-open="${escapeHtml(row.id)}" data-privacy-action="open-request">Open</button></td>
    </tr>`).join('')}</tbody>
  </table></div>`;
}

function privacyDetailHtml(request) {
  const events = Array.isArray(request.events) ? request.events : [];
  const linked = request.linked || {};
  const counts = linked.counts || {};
  const exportData = request.export || null;
  const statusOptions = Object.keys(STATUS_TONES).map((s) => `<option value="${s}"${s === request.status ? ' selected' : ''}>${escapeHtml(statusLabel(s))}</option>`).join('');
  const restrictions = Array.isArray(request.restrictions) ? request.restrictions : [];
  const isRestricted = restrictions.some((row) => String(row.email || '').toLowerCase() === String(request.requesterEmail || '').toLowerCase());
  const erasureUi = request.type === 'erasure' ? `<hr><h3 class="h6 fw-bold">Erasure / anonymisation</h3>
      <p class="small text-body-secondary">Run a preview first, review affected records and legal holds, then confirm the irreversible anonymisation.</p>
      <button type="button" class="btn btn-sm btn-outline-danger" data-privacy-action="erasure-preview"><i class="bi bi-search me-1" aria-hidden="true"></i>Preview erasure</button>
      <div class="mt-2" data-privacy-erasure-host></div>` : '';
  const restrictionUi = request.type === 'restriction' || request.type === 'consent_withdrawal'
    ? `<hr><h3 class="h6 fw-bold">Processing restriction / consent</h3>
       <div class="d-flex flex-wrap gap-2">
         ${request.type === 'consent_withdrawal'
            ? '<button type="button" class="btn btn-sm btn-outline-secondary" data-privacy-action="withdraw-consent">Withdraw email updates</button>'
            : `<button type="button" class="btn btn-sm btn-outline-warning" data-privacy-action="apply-restriction">Apply processing restriction</button>
               <button type="button" class="btn btn-sm btn-outline-secondary" data-privacy-action="lift-restriction">Lift restriction</button>`}
       </div>
       <div class="small text-body-secondary mt-1">Current status: ${isRestricted ? 'outbound email/processing suppression active' : 'not restricted'}</div>` : '';
  const rectificationUi = request.type === 'rectification' ? `<hr><h3 class="h6 fw-bold">Apply rectification</h3>
      <div class="row g-2">
        <div class="col-md-4"><label class="form-label small mb-0" for="privacy-fix-name">Name</label><input class="form-control form-control-sm" id="privacy-fix-name" data-privacy-fix="name" value="${escapeHtml(request.requesterName || '')}"></div>
        <div class="col-md-4"><label class="form-label small mb-0" for="privacy-fix-email">Email</label><input class="form-control form-control-sm" id="privacy-fix-email" data-privacy-fix="email" value="${escapeHtml(request.requesterEmail || '')}"></div>
        <div class="col-md-4"><label class="form-label small mb-0" for="privacy-fix-phone">Phone</label><input class="form-control form-control-sm" id="privacy-fix-phone" data-privacy-fix="phone" value=""></div>
        <div class="col-md-6"><label class="form-label small mb-0" for="privacy-fix-title">Job title</label><input class="form-control form-control-sm" id="privacy-fix-title" data-privacy-fix="jobTitle" value=""></div>
        <div class="col-md-6"><label class="form-label small mb-0" for="privacy-fix-location">Location</label><input class="form-control form-control-sm" id="privacy-fix-location" data-privacy-fix="location" value=""></div>
        <div class="col-12"><button type="button" class="btn btn-sm btn-outline-primary" data-privacy-action="apply-rectification">Apply correction</button></div>
      </div>` : '';
  return `<div data-privacy-detail-modal="${escapeHtml(request.id)}">
    <div class="d-flex flex-wrap justify-content-between gap-2 align-items-start mb-3">
      <div>
        <div class="d-flex flex-wrap gap-2 align-items-center mb-1">
          <span class="tt-mono fw-semibold">${escapeHtml(request.reference)}</span>
          ${badge(statusLabel(request.status), STATUS_TONES[request.status] || 'secondary', 'bi-shield-check')}
          ${badge(String(request.type || '').replace(/_/g, ' '), 'info')}
          ${request.overdue ? badge('Overdue', 'danger', 'bi-exclamation-octagon') : ''}
          ${request.verified ? badge('Verified', 'success', 'bi-person-check') : badge('Unverified', 'warning', 'bi-hourglass-split')}
        </div>
        <div class="small text-body-secondary">${escapeHtml(request.requesterName)} - ${escapeHtml(request.requesterEmail)} - submitted ${escapeHtml(formatWhen(request.submittedAt))} - due ${escapeHtml(formatWhen(request.dueAt))}</div>
      </div>
      ${!request.verified ? '<button type="button" class="btn btn-sm btn-primary" data-privacy-action="verify-manually"><i class="bi bi-person-check me-1" aria-hidden="true"></i>Verify manually</button>' : ''}
    </div>
    <div class="mb-3"><div class="small fw-semibold">Requester details</div><div class="small tt-prose">${escapeHtml(request.details || '')}</div>${(request.incidentReferences || []).length ? `<div class="small text-body-secondary mt-1">References: ${escapeHtml((request.incidentReferences || []).join(', '))}</div>` : ''}</div>
    <div class="row g-2 mb-3 small">
      <div class="col-md-6"><div class="border rounded p-2 h-100"><div class="fw-semibold mb-1">Linked data preview</div>${escapeHtml(String(counts.tickets ?? 0))} ticket(s), ${escapeHtml(String(counts.serviceRequests ?? 0))} request(s), ${escapeHtml(String(counts.contacts ?? 0))} contact(s), ${escapeHtml(String(counts.attachments ?? 0))} attachment(s), ${escapeHtml(String(counts.outbox ?? 0))} outbox message(s), ${escapeHtml(String(counts.feedback ?? 0))} feedback response(s)</div></div>
      <div class="col-md-6"><div class="border rounded p-2 h-100"><div class="fw-semibold mb-1">Restrictions and legal holds</div>${isRestricted ? badge('Outbound email restricted', 'warning', 'bi-slash-circle') : 'No active restriction'} ${(linked.legalHolds || []).length ? badge(`${linked.legalHolds.length} legal hold(s)`, 'danger', 'bi-lock') : 'No linked legal holds'}</div></div>
    </div>
    <div class="border rounded p-3 mb-3" data-privacy-status-update>
      <h3 class="h6 fw-bold">Status, outcome and internal notes</h3>
      <div class="row g-2">
        <div class="col-md-4"><label class="form-label small mb-0" for="privacy-update-status">Status</label><select class="form-select form-select-sm" id="privacy-update-status" data-privacy-update-status>${statusOptions}</select></div>
        <div class="col-md-8"><label class="form-label small mb-0" for="privacy-update-outcome">Requester-visible outcome message</label><input class="form-control form-control-sm" id="privacy-update-outcome" data-privacy-update-outcome maxlength="4000" value="${escapeHtml(request.outcomeMessage || '')}"></div>
        <div class="col-12"><label class="form-label small mb-0" for="privacy-update-note">Internal handler note (never shown to requester)</label><textarea class="form-control form-control-sm" id="privacy-update-note" data-privacy-update-note rows="2" maxlength="4000"></textarea></div>
        <div class="col-12 d-flex flex-wrap gap-2 align-items-end">
          <button type="button" class="btn btn-sm btn-primary" data-privacy-action="update-status">Save status/outcome</button>
          <div class="d-flex gap-1 align-items-end"><div><label class="form-label small mb-0" for="privacy-extend-days">Extend days</label><input class="form-control form-control-sm" id="privacy-extend-days" data-privacy-extend-days type="number" min="1" max="90" value="14" style="max-width:90px"></div><div><label class="form-label small mb-0" for="privacy-extend-reason">Reason</label><input class="form-control form-control-sm" id="privacy-extend-reason" data-privacy-extend-reason maxlength="300" placeholder="Reason"></div><button type="button" class="btn btn-sm btn-outline-secondary" data-privacy-action="extend">Extend</button></div>
          ${request.clockStoppedAt ? '<button type="button" class="btn btn-sm btn-outline-secondary" data-privacy-action="clock-resume">Resume clock</button>' : '<button type="button" class="btn btn-sm btn-outline-secondary" data-privacy-action="clock-stop">Stop clock</button>'}
        </div>
      </div>
    </div>
    <div class="border rounded p-3 mb-3" data-privacy-export-panel>
      <h3 class="h6 fw-bold">Subject export bundle</h3>
      <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
        <div class="form-check small"><input class="form-check-input" type="checkbox" id="privacy-export-internal" data-privacy-export-internal><label class="form-check-label" for="privacy-export-internal">Include policy-permitted internal notes</label></div>
        <button type="button" class="btn btn-sm btn-outline-primary" data-privacy-action="prepare-export">${exportData ? 'Rebuild export' : 'Prepare export'}</button>
        ${exportData ? '<button type="button" class="btn btn-sm btn-success" data-privacy-action="release-export">Release export link</button><button type="button" class="btn btn-sm btn-outline-secondary" data-privacy-action="download-export"><i class="bi bi-download me-1" aria-hidden="true"></i>Download for review</button>' : ''}
      </div>
      ${exportData ? `<div class="small text-body-secondary" data-privacy-export-meta>Prepared ${escapeHtml(formatWhen(exportData.preparedAt))} by ${escapeHtml(exportData.preparedByName || 'handler')} - expires ${escapeHtml(formatWhen(exportData.expiresAt))} - downloads ${escapeHtml(String(exportData.downloadCount ?? 0))} - ${exportData.releasedAt ? `released ${escapeHtml(formatWhen(exportData.releasedAt))}` : 'not released'}</div>` : '<div class="small text-body-secondary">No export prepared. The server builds a JSON bundle from current tenant data and enforces a short expiry.</div>'}
    </div>
    ${restrictionUi}
    ${rectificationUi}
    ${erasureUi}
    <hr>
    <h3 class="h6 fw-bold">Audit history</h3>
    <div class="small" data-privacy-detail-events>${events.length ? events.slice().reverse().map((event) => `<div class="border-bottom py-1"><span class="text-body-secondary">${escapeHtml(formatWhen(event.at))}</span> ${badge(event.visibility === 'requester' ? 'Requester-visible' : 'Internal', event.visibility === 'requester' ? 'info' : 'secondary')} <strong>${escapeHtml(event.byName || 'System')}</strong> - ${escapeHtml(event.summary || event.type || '')}</div>`).join('') : '<span class="text-body-secondary">No audit events yet.</span>'}</div>
  </div>`;
}

async function initPrivacyPage(host, context) {
  const statusHost = host.querySelector('[data-privacy-status-host]');
  const formHost = host.querySelector('[data-privacy-request-form-host]');
  const staffHost = host.querySelector('[data-privacy-staff-host]');
  const options = await dataSource.getPrivacyRequestOptions(context.tenantSlug ? { tenant: context.tenantSlug } : {}).catch(() => null);
  if (options && formHost) {
    formHost.innerHTML = renderRequestFormHtml(options);
    const form = formHost.querySelector('[data-privacy-request-form]');
    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      const resultEl = formHost.querySelector('[data-privacy-submit-result]');
      resultEl.innerHTML = '';
      const payload = {
        tenant: form.querySelector('[name="tenant"]')?.value || options.tenant?.slug || '',
        name: form.querySelector('[name="name"]').value.trim(),
        email: form.querySelector('[name="email"]').value.trim(),
        type: form.querySelector('[name="type"]').value,
        preferredContact: form.querySelector('[name="preferredContact"]').value,
        incidentReferences: form.querySelector('[name="incidentReferences"]').value.trim(),
        details: form.querySelector('[name="details"]').value.trim(),
        website: form.querySelector('[name="website"]').value,
      };
      const button = form.querySelector('[data-privacy-submit]');
      button.disabled = true;
      try {
        const result = await dataSource.submitPrivacyRequest(payload);
        resultEl.innerHTML = `<div class="alert alert-success small mb-0" role="status" data-privacy-submit-ack>${escapeHtml(result.message || 'Your request has been received. Check your email for a signed status and verification link.')}${result.reference ? ` Reference: <strong class="tt-mono">${escapeHtml(result.reference)}</strong>.` : ''}</div>`;
        form.reset();
      } catch (error) {
        const fields = error?.fields || {};
        resultEl.innerHTML = `<div class="alert alert-danger small mb-0" role="alert">${escapeHtml(Object.values(fields)[0] || error.message || 'Unable to submit the privacy request.')}</div>`;
      } finally {
        button.disabled = false;
      }
    });
  } else if (formHost) {
    formHost.innerHTML = '<div class="alert alert-secondary small mb-0">Privacy request intake is unavailable right now. Please contact the service desk shown in your incident email.</div>';
  }

  const loadStatus = async () => {
    if (!statusHost || !context.token) return;
    try {
      let status = await dataSource.getPrivacyRequestStatus(context.token);
      const render = () => {
        statusHost.innerHTML = requesterStatusHtml(status);
        const verifyBtn = statusHost.querySelector('[data-privacy-verify-token]');
        if (verifyBtn) {
          verifyBtn.addEventListener('click', async () => {
            verifyBtn.disabled = true;
            try {
              status = await dataSource.verifyPrivacyRequest(context.token);
              toast('Email identity verified.', { type: 'success', title: 'Privacy request' });
              render();
            } catch (error) {
              toast(error.message || 'Unable to verify this privacy request.', { type: 'danger' });
              verifyBtn.disabled = false;
            }
          });
        }
      };
      render();
    } catch (error) {
      statusHost.innerHTML = `<div class="alert alert-danger small mb-0" role="alert">${escapeHtml(error.message || 'This privacy request link is invalid or has expired.')}</div>`;
    }
  };

  let staffState = { status: '', requests: [] };
  const loadStaff = async () => {
    if (!staffHost) return;
    try {
      const data = await dataSource.listPrivacyRequests(staffState.status ? { status: staffState.status } : {});
      staffState.requests = data.requests || [];
      staffHost.innerHTML = staffQueueHtml(data);
      const select = staffHost.querySelector('#privacy-queue-status');
      if (select) {
        select.value = staffState.status;
        select.addEventListener('change', () => { staffState.status = select.value; loadStaff(); });
      }
    } catch (error) {
      staffHost.innerHTML = `<div class="alert alert-danger small mb-0" role="alert">${escapeHtml(error.message || 'Unable to load privacy requests.')}</div>`;
    }
  };

  const downloadBlob = (blob, filename) => {
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = filename || 'privacy-export.json';
    document.body.appendChild(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(url);
  };

  const openRequest = async (id) => {
    let request;
    try {
      request = await dataSource.getPrivacyRequest(id);
    } catch (error) {
      toast(error.message || 'Unable to load privacy request.', { type: 'danger' });
      return;
    }
    const modal = openModal({
      title: `Privacy request ${request.reference}`,
      size: 'modal-xl',
      scrollable: true,
      bodyHtml: privacyDetailHtml(request),
      footerHtml: '<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>',
    });
    const afterAction = async (message) => {
      toast(message, { type: 'success' });
      modal.hide();
      await loadStaff();
    };
    const callUpdate = async (payload, message) => {
      try {
        await dataSource.updatePrivacyRequest(id, payload);
        await afterAction(message);
      } catch (error) {
        const fields = error?.fields || {};
        toast(Object.values(fields)[0] || error?.message || 'Privacy request update failed.', { type: 'danger' });
      }
    };
    modal.el.addEventListener('click', async (event) => {
      const btn = event.target.closest('[data-privacy-action]');
      if (!btn) return;
      const action = btn.dataset.privacyAction;
      const body = modal.el;
      if (action === 'verify-manually') {
        btn.disabled = true;
        try {
          await dataSource.verifyPrivacyRequestStaff(id, { method: 'manual', note: body.querySelector('[data-privacy-update-note]')?.value.trim() || '' });
          await afterAction('Privacy request identity verified.');
        } catch (error) { toast(error.message || 'Unable to verify request.', { type: 'danger' }); btn.disabled = false; }
        return;
      }
      if (action === 'update-status') {
        const status = body.querySelector('[data-privacy-update-status]')?.value || '';
        const outcomeMessage = body.querySelector('[data-privacy-update-outcome]')?.value.trim() || '';
        const note = body.querySelector('[data-privacy-update-note]')?.value.trim() || '';
        await callUpdate({ action: 'update_status', status, outcomeMessage, note }, 'Privacy request status updated.');
        return;
      }
      if (action === 'extend') {
        await callUpdate({ action: 'extend', days: Number(body.querySelector('[data-privacy-extend-days]')?.value || 0), reason: body.querySelector('[data-privacy-extend-reason]')?.value.trim() || '' }, 'Privacy request deadline extended.');
        return;
      }
      if (action === 'clock-stop' || action === 'clock-resume') {
        const note = body.querySelector('[data-privacy-update-note]')?.value.trim() || body.querySelector('[data-privacy-extend-reason]')?.value.trim() || '';
        await callUpdate({ action: action === 'clock-stop' ? 'clock_stop' : 'clock_resume', reason: note, note }, action === 'clock-stop' ? 'Response clock stopped.' : 'Response clock resumed.');
        return;
      }
      if (action === 'prepare-export') {
        btn.disabled = true;
        try {
          await dataSource.preparePrivacyExport(id, { includeInternalNotes: Boolean(body.querySelector('[data-privacy-export-internal]')?.checked) });
          await afterAction('Subject export bundle prepared.');
        } catch (error) {
          const fields = error?.fields || {};
          toast(Object.values(fields)[0] || error?.message || 'Unable to prepare export.', { type: 'danger' });
          btn.disabled = false;
        }
        return;
      }
      if (action === 'release-export') {
        await callUpdate({ action: 'release_export' }, 'Signed export download link released to the requester.');
        return;
      }
      if (action === 'download-export') {
        try {
          const result = await dataSource.downloadPrivacyExport(id);
          downloadBlob(result.blob, result.filename);
          toast('Staff export copy downloaded.', { type: 'success' });
        } catch (error) { toast(error.message || 'Unable to download export.', { type: 'danger' }); }
        return;
      }
      if (action === 'erasure-preview') {
        btn.disabled = true;
        try {
          const result = await dataSource.previewPrivacyErasure(id);
          const preview = result.preview || {};
          const hostEl = body.querySelector('[data-privacy-erasure-host]');
          const holds = Array.isArray(preview.legalHolds) ? preview.legalHolds : [];
          hostEl.innerHTML = `<div class="alert alert-warning small" data-privacy-erasure-preview>
            <strong>Preview affected records:</strong> ${escapeHtml(String(preview.counts?.tickets ?? 0))} ticket(s), ${escapeHtml(String(preview.counts?.serviceRequests ?? 0))} request(s), ${escapeHtml(String(preview.counts?.contacts ?? 0))} contact(s), ${escapeHtml(String(preview.counts?.outbox ?? 0))} outbox message(s), ${escapeHtml(String(preview.counts?.feedback ?? 0))} feedback response(s), ${escapeHtml(String(preview.counts?.attachments ?? 0))} attachment(s), ${escapeHtml(String(preview.counts?.users ?? 0))} account(s).
            ${holds.length ? `<div class="mt-1 text-danger"><strong>Legal hold/retention blocks:</strong> ${holds.map((h) => escapeHtml(h.reference || h.id)).join(', ')}. Explicit override with a mandatory reason is required.</div>` : ''}
            <div class="form-check mt-2"><input class="form-check-input" type="checkbox" id="privacy-erasure-confirm" data-privacy-erasure-confirm><label class="form-check-label small" for="privacy-erasure-confirm">I understand this irreversibly anonymises personal data across matching records.</label></div>
            ${holds.length ? `<div class="form-check mt-1"><input class="form-check-input" type="checkbox" id="privacy-erasure-override" data-privacy-erasure-override><label class="form-check-label small" for="privacy-erasure-override">Override legal hold (requires reason)</label></div><input class="form-control form-control-sm mt-1" data-privacy-erasure-reason maxlength="500" placeholder="Mandatory legal-hold override reason">` : ''}
            <button type="button" class="btn btn-sm btn-danger mt-2" data-privacy-action="erasure-execute">Execute erasure/anonymisation</button>
          </div>`;
        } catch (error) { toast(error.message || 'Unable to preview erasure.', { type: 'danger' }); btn.disabled = false; }
        return;
      }
      if (action === 'erasure-execute') {
        if (!body.querySelector('[data-privacy-erasure-confirm]')?.checked) {
          toast('Confirm the erasure preview before executing.', { type: 'warning' });
          return;
        }
        btn.disabled = true;
        try {
          await dataSource.executePrivacyErasure(id, {
            confirm: true,
            overrideLegalHold: Boolean(body.querySelector('[data-privacy-erasure-override]')?.checked),
            overrideReason: body.querySelector('[data-privacy-erasure-reason]')?.value.trim() || '',
          });
          await afterAction('Erasure/anonymisation executed.');
        } catch (error) { toast(error.message || 'Erasure execution failed.', { type: 'danger' }); btn.disabled = false; }
        return;
      }
      if (action === 'apply-restriction') {
        await callUpdate({ action: 'apply_restriction', note: body.querySelector('[data-privacy-update-note]')?.value.trim() || '' }, 'Processing restriction applied.');
        return;
      }
      if (action === 'lift-restriction') {
        await callUpdate({ action: 'lift_restriction', note: body.querySelector('[data-privacy-update-note]')?.value.trim() || '' }, 'Processing restriction lifted.');
        return;
      }
      if (action === 'withdraw-consent') {
        await callUpdate({ action: 'withdraw_consent' }, 'Email updates withdrawn.');
        return;
      }
      if (action === 'apply-rectification') {
        const fields = {};
        body.querySelectorAll('[data-privacy-fix]').forEach((input) => { fields[input.dataset.privacyFix] = input.value.trim(); });
        await callUpdate({ action: 'apply_rectification', fields }, 'Rectification applied.');
        return;
      }
    });
    modal.show();
  };

  staffHost?.addEventListener('click', (event) => {
    const open = event.target.closest('[data-privacy-open]');
    if (open) openRequest(open.dataset.privacyOpen);
  });

  await Promise.all([loadStatus(), loadStaff()]);
}

export function renderPrivacyPage() {
  const authenticated = Boolean(store.state.authenticated);
  const supportEmail = authenticated ? (store.state.tenant?.supportEmail || null) : null;
  const query = routeQuery();
  const token = query.get('token') || '';
  const tenantSlug = query.get('tenant') || (authenticated ? (store.state.tenant?.slug || '') : '');
  const canManage = authenticated && store.can('app:tiny_tickets:privacy.manage');
  const statusCard = token
    ? `<section class="tt-card mb-4" aria-labelledby="privacy-status-title"><div class="tt-card-head"><div><h2 class="tt-card-title" id="privacy-status-title"><i class="bi bi-shield-check" aria-hidden="true"></i>Privacy request status</h2><p class="tt-card-subtitle">Signed status link - no internal notes or other people's data are shown.</p></div></div><div class="tt-card-body" data-privacy-status-host><div class="small text-body-secondary">Loading privacy request status...</div></div></section>`
    : '';
  const requestCard = `<section class="tt-card mb-4" aria-labelledby="privacy-request-title"><div class="tt-card-head"><div><h2 class="tt-card-title" id="privacy-request-title"><i class="bi bi-envelope-paper" aria-hidden="true"></i>Make a privacy request</h2><p class="tt-card-subtitle">Access, export, erasure, rectification, restriction, objection, consent withdrawal or complaint.</p></div></div><div class="tt-card-body" data-privacy-request-form-host><div class="small text-body-secondary">Loading request form...</div></div></section>`;
  const staffCard = canManage
    ? `<section class="tt-card mb-4" aria-labelledby="privacy-staff-title" data-privacy-staff-section><div class="tt-card-head"><div><h2 class="tt-card-title" id="privacy-staff-title"><i class="bi bi-person-lock" aria-hidden="true"></i>Privacy request queue</h2><p class="tt-card-subtitle">Authorised privacy handlers only: verification, statutory deadlines, exports, erasure preview and audit history.</p></div></div><div class="tt-card-body" data-privacy-staff-host><div class="small text-body-secondary">Loading privacy request queue...</div></div></section>`
    : '';
  const interactive = `<div data-privacy-request-centre>${statusCard}${requestCard}${staffCard}</div>`;
  const content = `
    <div class="tt-card mb-4">
      <div class="tt-card-body d-flex flex-column flex-md-row gap-4 align-items-md-center">
        <span class="tt-stat-icon" style="--stat-color:#2fbf8f;width:58px;height:58px;font-size:1.55rem;flex:0 0 auto;"><i class="bi bi-shield-check" aria-hidden="true"></i></span>
        <div>
          <h2 class="h4 fw-bold mb-2">Privacy by design, not as an afterthought</h2>
          <p class="text-body-secondary mb-0" style="line-height:1.65;">Tiny Tickets collects only what is needed to log, route and resolve an incident. Update emails are deliberately minimal, internal working notes stay internal, and no tracking or third-party services are involved.</p>
        </div>
      </div>
    </div>
    ${interactive}
    <div class="tt-privacy-grid mb-4">${privacyCards(supportEmail, !authenticated)}</div>
    <div class="tt-card">
      <div class="tt-card-body d-flex flex-column flex-md-row justify-content-between gap-3 align-items-md-center">
        <div>
          <h2 class="tt-card-title mb-1"><i class="bi bi-envelope-at" aria-hidden="true"></i>Privacy contact</h2>
          <p class="small text-body-secondary mb-0">For access, correction, erasure, restriction or objection requests about an incident, use the request form above or contact ${supportLabel(supportEmail, !authenticated)}.</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
          ${!authenticated ? '<a class="btn btn-outline-secondary" href="#/login"><i class="bi bi-box-arrow-in-right me-1" aria-hidden="true"></i>Back to sign in</a>' : ''}
          ${supportEmail && authenticated ? '<span class="tt-chip"><i class="bi bi-envelope" aria-hidden="true"></i>Service desk contact configured</span>' : ''}
        </div>
      </div>
    </div>`;
  let host;
  if (authenticated) {
    const shell = renderShell({
      path: '/privacy',
      title: 'Privacy & data',
      subtitle: 'How Tiny Tickets handles incident data, email updates and your rights.',
      contentHtml: content,
    });
    host = shell.contentEl;
  } else {
    renderPublicLayout({
      showBrandLink: true,
      topRightHtml: '<a class="btn btn-sm btn-primary" href="#/login"><i class="bi bi-box-arrow-in-right me-1" aria-hidden="true"></i>Sign in</a>',
      contentHtml: `
        <div class="tt-public-card tt-public-card-wide" style="max-width:1060px;background:transparent;border:0;box-shadow:none;padding:0;">
          <div class="tt-setup-head" style="margin-bottom:22px;">
            <span class="tt-eyebrow">Trust centre</span>
            <h1>Privacy &amp; data</h1>
            <p>How this service desk handles your incident data, email updates and privacy requests.</p>
          </div>
          ${content}
        </div>`,
    });
    host = document.querySelector('[data-privacy-request-centre]')?.parentElement || document.body;
  }
  const centre = host?.matches?.('[data-privacy-request-centre]') ? host : host?.querySelector?.('[data-privacy-request-centre]');
  if (centre) {
    initPrivacyPage(centre, { token, tenantSlug, canManage, authenticated }).catch((error) => {
      const formHost = centre.querySelector('[data-privacy-request-form-host]');
      if (formHost) formHost.innerHTML = `<div class="alert alert-danger small mb-0" role="alert">${escapeHtml(error.message || 'Unable to initialise the privacy request centre.')}</div>`;
    });
  }
}
