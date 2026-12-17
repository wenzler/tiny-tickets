import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';

export async function renderReportsPage(navCtx) {
  const shell = renderShell({ path: '/reports', title: 'Service owner report', subtitle: 'CMDB health, SLO trends, KCS coverage and backlog for the CIs and services you own.', contentHtml: '<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">Loading report…</div></div>' });
  let r;
  try { r = await dataSource.getServiceOwnerReport(); } catch (e) { if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(e, 'Unable to load report'); return; }
  if (!navCtx.isCurrent()) return;
  const assetHref = (id) => `#/${store.can('assets.view') ? 'admin/assets' : 'my-cis'}?view=${encodeURIComponent(id)}`;
  const health = r.cmdbHealth || {};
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
  shell.contentEl.innerHTML = `
    <div class="row g-3 mb-4">
      <div class="col-md-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">Owned CIs</span><span class="tt-stat-icon"><i class="bi bi-hdd-stack"></i></span></div><div class="tt-stat-value">${r.ownedCiCount}</div></div></div>
      <div class="col-md-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">Owned services</span><span class="tt-stat-icon"><i class="bi bi-diagram-3"></i></span></div><div class="tt-stat-value">${r.ownedServiceCount}</div></div></div>
      <div class="col-md-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">KCS gaps</span><span class="tt-stat-icon"><i class="bi bi-journal-bookmark"></i></span></div><div class="tt-stat-value">${r.kcsMissingCoverage?.length || 0}</div></div></div>
      <div class="col-md-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">Backlog items</span><span class="tt-stat-icon"><i class="bi bi-list-task"></i></span></div><div class="tt-stat-value">${Object.values(backlog.counts||{}).reduce((a,b)=>a+b,0)}</div></div></div>
    </div>
    <h2 class="h5 fw-bold mb-3">Owned services & SLO trends</h2>
    ${services || '<div class="tt-empty text-center py-4">You do not own any service CIs yet.</div>'}
    <h2 class="h5 fw-bold mb-3">KCS coverage gaps</h2>
    <div class="tt-card mb-4"><div class="tt-card-body">${(r.kcsMissingCoverage||[]).length ? r.kcsMissingCoverage.map(s=>`<a class="tt-chip me-1 mb-1" href="${assetHref(s.id)}">${escapeHtml(s.ciNumber)} · ${escapeHtml(s.name)}</a>`).join('') : '<span class="text-body-secondary">All owned services have published knowledge coverage.</span>'}</div></div>
    <h2 class="h5 fw-bold mb-3">CMDB health — refresh, EOL, vendor support & compliance</h2>
    ${hRow('CI refresh / revalidation due', health.refreshDue)}
    ${hRow('End of support / EOL', health.eol)}
    ${hRow('Vendor support ending', health.vendorSupport)}
    ${hRow('Compliance flags expiring / issues', health.compliance)}
    <h2 class="h5 fw-bold mb-3">Backlog</h2>
    ${bList('Open incidents','incidents')}${bList('Active changes','changes')}${bList('Open problems','problems')}${bList('Open service requests','serviceRequests')}`;
}
