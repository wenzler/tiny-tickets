import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { reportsTreeHtml } from '../ui/reports-tree.js';

export async function renderReportsPage(navCtx) {
  const serviceId = navCtx.query?.serviceId || '';
  const shell = renderShell({ path: '/reports', title: 'Reports', subtitle: 'Service reports, operations and improvement — select a service to inspect detailed performance.', contentHtml: '<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">Loading report…</div></div>' });
  let r;
  let profileData = { items: [] };
  try {
    const [report, profiles] = await Promise.all([dataSource.getServiceOwnerReport(serviceId), dataSource.listServiceProfiles().catch(() => ({ items: [] }))]);
    r = report;
    profileData = profiles || { items: [] };
  } catch (e) { if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(e, 'Unable to load report'); return; }
  if (!navCtx.isCurrent()) return;
  const assetHref = (id) => `#/${store.can('app:tiny_tickets:assets.view') ? 'configuration' : 'my-cis'}?view=${encodeURIComponent(id)}`;
  const health = r.cmdbHealth || {};
  const sevTone = (sev) => ({ critical: 'danger', high: 'danger', medium: 'warning', low: 'info', unknown: 'secondary' }[sev] || 'secondary');
  const vulnSummary = (sum) => {
    const c = sum?.bySeverity || {};
    return `<span class="tt-chip me-1"><i class="bi bi-shield-exclamation" aria-hidden="true"></i>${sum?.total || 0} finding${(sum?.total || 0) === 1 ? '' : 's'}</span>` +
      (c.critical ? ' ' + badge(`Critical ${c.critical}`, 'danger', 'bi-exclamation-octagon-fill') : '') +
      (c.high ? ' ' + badge(`High ${c.high}`, 'danger', 'bi-exclamation-triangle-fill') : '') +
      (c.medium ? ' ' + badge(`Medium ${c.medium}`, 'warning', 'bi-exclamation-triangle') : '') +
      (c.low ? ' ' + badge(`Low ${c.low}`, 'info', 'bi-info-circle') : '');
  };
  const csatLine = (sat) => {
    if (!sat || !sat.responses) return '<span class="text-body-secondary">No feedback responses yet' + (sat?.pending ? ` (${escapeHtml(String(sat.pending))} awaiting)` : '') + '</span>';
    const tone = sat.satisfactionPercent >= 80 ? 'success' : sat.satisfactionPercent >= 60 ? 'warning' : 'danger';
    return `${badge(`${sat.satisfactionPercent}% satisfied`, tone, 'bi-emoji-smile')} <span class="small text-body-secondary">${escapeHtml(String(sat.averageScore))} / 5 avg · ${escapeHtml(String(sat.responses))} response${sat.responses === 1 ? '' : 's'}${sat.pending ? ` · ${escapeHtml(String(sat.pending))} awaiting` : ''}</span>`;
  };
  const hRow = (label, rows) => `<div class="tt-card mb-3"><div class="tt-card-head"><h2 class="tt-card-title">${label}</h2></div><div class="tt-card-body">${(rows||[]).length ? `<div class="table-responsive"><table class="table table-sm tt-table"><thead><tr><th>CI</th><th>Name</th><th>Date</th><th>Status</th></tr></thead><tbody>${rows.map(x=>`<tr><td class="tt-mono"><a href="${assetHref(x.id)}">${escapeHtml(x.ciNumber)}</a></td><td>${escapeHtml(x.name)}</td><td>${escapeHtml(x.date||'—')}</td><td>${x.status ? badge(x.status.replace(/_/g,' '), 'danger') : x.overdue ? badge('Overdue','danger') : badge('Due within 90 days','warning')}</td></tr>`).join('')}</tbody></table></div>` : '<div class="text-body-secondary small">Nothing due.</div>'}</div></div>`;
  const services = (r.services||[]).map(s => {
    const cur = s.years?.[s.trend?.currentYear] || {}; const last = s.years?.[s.trend?.lastYear] || {};
    const cmp = (a,b) => `${a ?? '—'} vs ${b ?? '—'}`;
    return `<div class="tt-card mb-3"><div class="tt-card-head"><div><h2 class="tt-card-title"><a href="${assetHref(s.id)}">${escapeHtml(s.ciNumber)} · ${escapeHtml(s.name)}</a></h2><p class="tt-card-subtitle">${escapeHtml(s.criticality)} · ${escapeHtml(s.environment)} · SLA ${escapeHtml(s.slaLevel?.name || 'not set')} (${s.slaLevel?.responseMinutes ?? '—'}m / ${s.slaLevel?.resolutionMinutes ?? '—'}m)</p></div></div><div class="tt-card-body">
      <div class="row g-3 mb-3">
        <div class="col-md-3"><div class="tt-rule-test-result"><div class="small text-body-secondary">Incidents (${s.trend.currentYear} vs ${s.trend.lastYear})</div><div class="h4 fw-bold">${cur.total ?? 0} <span class="small text-body-secondary">vs ${last.total ?? 0}</span></div></div></div>
        <div class="col-md-3"><div class="tt-rule-test-result"><div class="small text-body-secondary">Resolution SLO met %</div><div class="h4 fw-bold">${cur.resolutionCompliance ?? '—'}% <span class="small text-body-secondary">vs ${last.resolutionCompliance ?? '—'}%</span></div></div></div>
        <div class="col-md-3"><div class="tt-rule-test-result"><div class="small text-body-secondary">Response SLO met %</div><div class="h4 fw-bold">${cur.responseCompliance ?? '—'}% <span class="small text-body-secondary">vs ${last.responseCompliance ?? '—'}%</span></div></div></div>
        <div class="col-md-3"><div class="tt-rule-test-result"><div class="small text-body-secondary">KCS coverage</div><div class="h4 fw-bold">${s.kcs.publishedCount} <span class="small text-body-secondary">published</span></div>${s.kcs.missingCoverage ? badge('Missing coverage','danger','bi-exclamation-triangle') : badge('Covered','success','bi-check-circle')}</div></div>
      </div>
      <div class="small text-body-secondary">Open incidents ${s.counts.openIncidents} · Active changes ${s.counts.activeChanges} · Open problems ${s.counts.openProblems} · Open service requests ${s.counts.openServiceRequests}</div>
      <div class="mt-2 small d-flex flex-wrap align-items-center gap-1" data-service-satisfaction><span class="text-body-secondary me-1"><i class="bi bi-emoji-smile me-1" aria-hidden="true"></i>Service satisfaction (linked incidents):</span>${csatLine(s.satisfaction)}</div>
      ${s.vulnerabilities ? `<div class="mt-2 small d-flex flex-wrap align-items-center gap-1"><span class="text-body-secondary me-1"><i class="bi bi-shield-exclamation me-1" aria-hidden="true"></i>Vulnerabilities (service + dependencies):</span>${vulnSummary(s.vulnerabilities.summary)}</div>` : ''}
    </div></div>`;
  }).join('');
  const backlog = r.backlog || {};
  const reportHref = (key, id) => {
    if (key === 'incidents') return `#/tickets/${encodeURIComponent(id)}`;
    if (key === 'changes') return `#/changes/${encodeURIComponent(id)}`;
    if (key === 'problems') return `#/problems/${encodeURIComponent(id)}`;
    if (key === 'serviceRequests') return `#/service-requests?open=${encodeURIComponent(id)}`;
    return '#/dashboard';
  };
  const bList = (label, key) => `<div class="tt-card mb-3"><div class="tt-card-head"><h2 class="tt-card-title">${label} (${backlog[key]?.length || 0})</h2></div><div class="tt-card-body">${(backlog[key]||[]).length ? `<div class="tt-report-list">${(backlog[key]||[]).map(x=>`<a class="tt-report-item" href="${reportHref(key, x.id)}" title="Open ${escapeHtml(x.reference)}"><span class="tt-report-item-main"><strong>${escapeHtml(x.reference)}</strong> · ${escapeHtml(x.title)} <span class="text-body-secondary">(${escapeHtml((x.status||'').replace(/_/g,' '))}${x.service?', '+escapeHtml(x.service):''})</span></span><i class="bi bi-chevron-right text-body-secondary" aria-hidden="true"></i></a>`).join('')}</div>` : '<span class="text-body-secondary small">None</span>'}</div></div>`;
  const serviceOptions = (profileData.items || []).map((item) => `<option value="${escapeHtml(item.id)}"${item.id === serviceId ? ' selected' : ''}>${escapeHtml(item.ciNumber ? item.ciNumber + ' · ' : '')}${escapeHtml(item.name || '')}</option>`).join('');
  const reportsHeader = `${reportsTreeHtml('service')}
    <div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-4">
      <div><h2 class="h5 fw-bold mb-1">Service reports</h2><p class="small text-body-secondary mb-0">Detailed service performance, SLO trends, CSAT, vulnerabilities and backlog for visible services.</p></div>
      <div class="d-flex align-items-center gap-2"><label class="form-label small fw-semibold mb-0" for="reports-service-select">Service</label>
        <select class="form-select form-select-sm" id="reports-service-select" style="max-width:320px" aria-label="Select service report"><option value="">All visible services</option>${serviceOptions}</select>
      </div>
    </div>`;
  shell.contentEl.innerHTML = `${reportsHeader}
    <div class="row g-3 mb-4">
      <div class="col-md-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">Owned CIs</span><span class="tt-stat-icon"><i class="bi bi-hdd-stack"></i></span></div><div class="tt-stat-value">${r.ownedCiCount}</div></div></div>
      <div class="col-md-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">Owned services</span><span class="tt-stat-icon"><i class="bi bi-diagram-3"></i></span></div><div class="tt-stat-value">${r.ownedServiceCount}</div></div></div>
      <div class="col-md-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">KCS gaps</span><span class="tt-stat-icon"><i class="bi bi-journal-bookmark"></i></span></div><div class="tt-stat-value">${r.kcsMissingCoverage?.length || 0}</div></div></div>
      <div class="col-md-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">Backlog items</span><span class="tt-stat-icon"><i class="bi bi-list-task"></i></span></div><div class="tt-stat-value">${Object.values(backlog.counts||{}).reduce((a,b)=>a+b,0)}</div></div></div>
    </div>
    <h2 class="h5 fw-bold mb-3">Customer satisfaction (CSAT) — owned CIs & services</h2>
    <div class="tt-card mb-4" data-satisfaction-report>
      <div class="tt-card-body">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">${csatLine(r.satisfaction)}</div>
        ${(r.services || []).length ? `<div class="small text-body-secondary">${(r.services || []).map((s) => `${escapeHtml(s.ciNumber)} · ${escapeHtml(s.name)}: ${s.satisfaction?.responses ? `${escapeHtml(String(s.satisfaction.satisfactionPercent))}% (${escapeHtml(String(s.satisfaction.responses))} response${s.satisfaction.responses === 1 ? '' : 's'})` : 'no feedback yet'}`).join(' · ')}</div>` : '<div class="small text-body-secondary">Feedback is tenant-wide on the improvement page; per-service satisfaction appears here for incidents linked to owned services.</div>'}
      </div>
    </div>
    <h2 class="h5 fw-bold mb-3">Owned services & SLO trends</h2>
    ${services || '<div class="tt-empty text-center py-4">You do not own any service CIs yet.</div>'}
    <h2 class="h5 fw-bold mb-3">KCS coverage gaps</h2>
    <div class="tt-card mb-4"><div class="tt-card-body">${(r.kcsMissingCoverage||[]).length ? r.kcsMissingCoverage.map(s=>`<a class="tt-chip me-1 mb-1" href="${assetHref(s.id)}">${escapeHtml(s.ciNumber)} · ${escapeHtml(s.name)}</a>`).join('') : '<span class="text-body-secondary">All owned services have published knowledge coverage.</span>'}</div></div>
    <h2 class="h5 fw-bold mb-3">Vulnerability management — NIST NVD findings</h2>
    <div class="tt-card mb-4" data-vulnerability-report>
      <div class="tt-card-body">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-3">${vulnSummary(r.vulnerabilities?.summary)}<span class="small text-body-secondary">· ${escapeHtml(String(r.vulnerabilities?.importedCount ?? 0))} CVE definition${(r.vulnerabilities?.importedCount ?? 0) === 1 ? '' : 's'} imported · ${escapeHtml(String(r.vulnerabilities?.summary?.affectedCiCount ?? 0))} affected CI${(r.vulnerabilities?.summary?.affectedCiCount ?? 0) === 1 ? '' : 's'}</span></div>
        ${(r.vulnerabilities?.findings || []).length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0"><thead><tr><th>CVE</th><th>Severity</th><th>CI</th><th>Matched product / version</th><th>Summary</th></tr></thead><tbody>${(r.vulnerabilities.findings || []).map(f=>`<tr><td class="tt-mono"><a href="https://nvd.nist.gov/vuln/detail/${encodeURIComponent(f.cveId)}" target="_blank" rel="noopener noreferrer">${escapeHtml(f.cveId)}</a></td><td>${badge(`${f.severity.charAt(0).toUpperCase() + f.severity.slice(1)}${f.cvssScore !== null && f.cvssScore !== undefined ? ' · ' + Number(f.cvssScore).toFixed(1) : ''}`, sevTone(f.severity), 'bi-shield-exclamation')}</td><td><a href="${assetHref(f.asset.id)}"><span class="tt-mono">${escapeHtml(f.asset.ciNumber)}</span> · ${escapeHtml(f.asset.name)}</a><div class="small text-body-secondary">${escapeHtml(f.asset.type)} · ${escapeHtml(f.asset.environment)} · ${escapeHtml(f.asset.criticality)}</div></td><td class="small"><div class="tt-mono">${escapeHtml(f.matchedProduct)}</div>${f.matchedVersion ? `<div class="text-body-secondary">matched ${escapeHtml(f.matchedVersion)}${f.versionUnknown ? ' (version unknown)' : ''}</div>` : f.versionUnknown ? '<div class="text-warning">version unknown</div>' : ''}</td><td class="small"><div class="fw-semibold">${escapeHtml(f.title)}</div><div class="text-body-secondary">${escapeHtml(f.description || '')}</div></td></tr>`).join('')}</tbody></table></div>` : '<div class="small text-body-secondary">No imported vulnerabilities match the CIs and service dependencies you own. External integrations can post generic vulnerability objects or a NIST NVD payload via <code>POST /api/vulnerabilities/import</code>.</div>'}
      </div>
    </div>
    <h2 class="h5 fw-bold mb-3">CMDB health — refresh, EOL, vendor support & compliance</h2>
    ${hRow('CI refresh / revalidation due', health.refreshDue)}
    ${hRow('End of support / EOL', health.eol)}
    ${hRow('Vendor support ending', health.vendorSupport)}
    ${hRow('Compliance flags expiring / issues', health.compliance)}
    <h2 class="h5 fw-bold mb-3">Backlog</h2>
    ${bList('Open incidents','incidents')}${bList('Active changes','changes')}${bList('Open problems','problems')}${bList('Open service requests','serviceRequests')}`;
  const serviceSelect = shell.contentEl.querySelector('#reports-service-select');
  if (serviceSelect) {
    serviceSelect.addEventListener('change', () => {
      window.location.hash = serviceSelect.value ? `#/reports?serviceId=${encodeURIComponent(serviceSelect.value)}` : '#/reports';
    });
  }
}
