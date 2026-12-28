/**
 * Skywriter metered billing, showback/chargeback and invoice-draft page.
 * Billing is disabled by default; the server enforces enablement, permissions,
 * approvals and deterministic calculations rather than trusting this UI.
 */
import { dataSource } from '../data/index.js';
import { enhanceSkywriterTables } from '../ui/skywriter-tables.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge, toast, confirmDialog } from '../core/dom.js';
import { openFormModal, openModal } from '../ui/modal.js';
import { renderAlert, renderCardHead, renderEmptyState } from '../ui/components.js';
import { pageErrorHtml, errorStatus } from '../ui/page-error.js';
import { renderSkywriterSidebar } from '../ui/plugin-sidebar.js';
import { t, tOptional } from '../i18n/messages.js';
import { skywriterDate, skywriterEscape, skywriterStatusBadge, skywriterStateLabel, skywriterStatusTone } from '../ui/skywriter-widgets.js';

function fixed(value) {
  const raw = String(value ?? '').trim();
  if (!raw) return '0';
  return raw.replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, '') || '0';
}

function optionHtml(options, selected, emptyLabel = '', labelKey = 'label') {
  const rows = Array.isArray(options) ? options : [];
  const empty = emptyLabel ? `<option value="">${escapeHtml(emptyLabel)}</option>` : '';
  return empty + rows.map((row) => {
    const id = String(row?.id ?? row?.value ?? '');
    let label = String(row?.[labelKey] ?? row?.name ?? id);
    if (labelKey === 'label') {
      const translated = tOptional(`domain.skywriter.billingOption.${id}`);
      if (translated) label = translated;
    }
    return `<option value="${escapeHtml(id)}"${id === String(selected || '') ? ' selected' : ''}>${escapeHtml(label)}</option>`;
  }).join('');
}

function downloadContent(filename, content, mime) {
  const blob = new window.Blob([content], { type: mime });
  const url = window.URL.createObjectURL(blob);
  const anchor = document.createElement('a');
  anchor.href = url;
  anchor.download = filename;
  document.body.appendChild(anchor);
  anchor.click();
  anchor.remove();
  window.URL.revokeObjectURL(url);
}

function rateCardPricingSummary(card) {
  const lines = Array.isArray(card?.pricing) ? card.pricing : [];
  if (!lines.length) return '-';
  return lines.map((line) => {
    const unit = line.unit === 'currency' ? (line.currency || 'currency') : 'token';
    const included = Number(fixed(line.includedQuantity)) > 0 ? ` (${skywriterEscape(fixed(line.includedQuantity))} included)` : '';
    const tiers = Array.isArray(line.tiers) && line.tiers.length ? ` · ${skywriterEscape(String(line.tiers.length))} tier(s)` : '';
    return `${skywriterEscape(fixed(line.amount))} ${skywriterEscape(String(unit))}/${skywriterEscape(String(line.cadence || 'monthly'))}${included}${tiers}`;
  }).join('<br>');
}

function invoiceTotalsHtml(invoice) {
  const totals = Array.isArray(invoice?.totals) ? invoice.totals : [];
  if (!totals.length) return '-';
  return totals.map((total) => {
    const unit = total.unit === 'currency' ? (total.currency || 'currency') : 'token';
    return `${skywriterEscape(fixed(total.amount))} ${skywriterEscape(String(unit))}`;
  }).join('<br>');
}

function rateCardRowHtml(card, enabled = false) {
  const perms = card.permissions || {};
  const access = card.access || {};
  const canManage = enabled && (perms.canManage === true || access.manage === true);
  const canDelete = enabled && (perms.canDelete === true || access.delete === true);
  const canApprove = enabled && (perms.canApprove === true || (card.approvalState === 'pending_approval' && access.approve === true));
  const scope = [card.scopeLabel || card.scope, card.projectName || card.siteName].filter(Boolean).join(' / ');
  return `<tr data-skywriter-rate-card-row="${skywriterEscape(card.id)}">
    <td><span class="fw-semibold">${skywriterEscape(card.name || card.id)}</span><div class="small text-body-secondary tt-mono">${skywriterEscape(card.id)}</div>${card.description ? `<div class="small text-body-secondary">${skywriterEscape(card.description)}</div>` : ''}</td>
    <td>${skywriterEscape(scope || '-')}</td>
    <td><span class="fw-semibold">${skywriterEscape(card.metricLabel || card.metric || '-')}</span><div class="small text-body-secondary">${skywriterEscape(card.resourceClassLabel || card.resourceClass || '-')}</div></td>
    <td class="small">${rateCardPricingSummary(card)}</td>
    <td>${skywriterStatusBadge(card.approvalState || 'pending_approval', card.approvalStateLabel || skywriterStateLabel(card.approvalState || 'pending_approval'))}${card.approvalTitle ? `<div class="small text-body-secondary">${skywriterEscape(card.approvalTitle)}</div>` : ''}${card.active === false ? ` ${badge(t('pages.skywriter.disabled'), 'secondary')}` : ''}</td>
    <td class="text-end text-nowrap">
      ${canApprove ? `<button type="button" class="btn btn-outline-success btn-sm" data-skywriter-approve-rate-card="${skywriterEscape(card.id)}" data-approval-action="approve">${escapeHtml(t('pages.skywriter.approvals.approve'))}</button> <button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-reject-rate-card="${skywriterEscape(card.id)}" data-approval-action="reject">${escapeHtml(t('pages.skywriter.approvals.reject'))}</button>` : ''}
      ${canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-edit-rate-card="${skywriterEscape(card.id)}">${escapeHtml(t('pages.skywriter.edit'))}</button>` : ''}
      ${canDelete ? `<button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-delete-rate-card="${skywriterEscape(card.id)}" data-skywriter-rate-card-name="${skywriterEscape(card.name || card.id)}">${escapeHtml(t('pages.skywriter.delete'))}</button>` : ''}
    </td>
  </tr>`;
}

function billingAccountRowHtml(account, enabled = false) {
  const perms = account.permissions || {};
  const access = account.access || {};
  const canManage = enabled && (perms.canManage === true || access.manage === true);
  const canDelete = enabled && (perms.canDelete === true || access.delete === true);
  const refs = [account.customerOrganisationName || account.customerOrganisationId, account.contractName || account.contractId, account.projectName || account.projectId].filter(Boolean).join(' · ');
  return `<tr data-skywriter-billing-account-row="${skywriterEscape(account.id)}">
    <td><span class="fw-semibold">${skywriterEscape(account.name || account.id)}</span><div class="small text-body-secondary tt-mono">${skywriterEscape(account.id)}</div>${account.description ? `<div class="small text-body-secondary">${skywriterEscape(account.description)}</div>` : ''}</td>
    <td class="small">${skywriterEscape(refs || '-')}${account.costCenter ? `<div class="small text-body-secondary">${skywriterEscape(t('pages.skywriter.billing.costCenterValue', { value: account.costCenter }))}</div>` : ''}</td>
    <td class="tt-mono">${skywriterEscape(account.currency || '-')}</td>
    <td>${skywriterEscape(account.statementCadenceLabel || account.statementCadence || '-')}</td>
    <td>${skywriterStatusBadge(account.status || 'active', account.statusLabel || skywriterStateLabel(account.status || 'active'))}${account.billingContactRef ? `<div class="small text-body-secondary">${skywriterEscape(account.billingContactRef)}</div>` : ''}</td>
    <td class="text-end text-nowrap">
      ${canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-edit-billing-account="${skywriterEscape(account.id)}">${escapeHtml(t('pages.skywriter.edit'))}</button>` : ''}
      ${canDelete ? `<button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-delete-billing-account="${skywriterEscape(account.id)}" data-skywriter-account-name="${skywriterEscape(account.name || account.id)}">${escapeHtml(t('pages.skywriter.delete'))}</button>` : ''}
    </td>
  </tr>`;
}

function invoiceRowHtml(invoice, enabled = false) {
  const perms = invoice.permissions || {};
  const status = String(invoice.status || 'draft');
  const canApprove = enabled && perms.canApprove === true && status === 'pending_approval';
  const canExport = enabled && perms.canExport === true && status === 'approved';
  const canVoid = enabled && perms.canVoid === true && status !== 'void';
  return `<tr data-skywriter-invoice-draft-row="${skywriterEscape(invoice.id)}">
    <td><span class="fw-semibold">${skywriterEscape(invoice.billingAccountName || invoice.billingAccountId || '-')}</span><div class="small text-body-secondary tt-mono">${skywriterEscape(invoice.id)}</div><div class="small text-body-secondary">${skywriterEscape(invoice.currency || '')}</div></td>
    <td class="small">${skywriterEscape(skywriterDate(invoice.periodStart))}<br>${skywriterEscape(skywriterDate(invoice.periodEnd))}</td>
    <td>${skywriterStatusBadge(status, invoice.statusLabel || skywriterStateLabel(status))}${invoice.approvalTitle ? `<div class="small text-body-secondary">${skywriterEscape(invoice.approvalTitle)}</div>` : ''}${invoice.externalRef ? `<div class="small text-body-secondary tt-mono">${skywriterEscape(invoice.externalRef)}</div>` : ''}</td>
    <td class="small">${escapeHtml(t('pages.skywriter.billing.linesCount', { count: String((invoice.lines || []).length), rollups: String((invoice.sourceRollupIds || []).length) }))}</td>
    <td class="small">${invoiceTotalsHtml(invoice)}</td>
    <td class="text-end text-nowrap">
      ${canApprove ? `<button type="button" class="btn btn-outline-success btn-sm" data-skywriter-approve-invoice="${skywriterEscape(invoice.id)}" data-approval-action="approve">${escapeHtml(t('pages.skywriter.approvals.approve'))}</button> <button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-reject-invoice="${skywriterEscape(invoice.id)}" data-approval-action="reject">${escapeHtml(t('pages.skywriter.approvals.reject'))}</button>` : ''}
      ${canExport ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-export-invoice="${skywriterEscape(invoice.id)}">${escapeHtml(t('pages.skywriter.billing.export'))}</button>` : ''}
      ${canVoid ? `<button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-void-invoice="${skywriterEscape(invoice.id)}">${escapeHtml(t('pages.skywriter.billing.void'))}</button>` : ''}
    </td>
  </tr>`;
}

function showbackTableHtml(report) {
  const items = Array.isArray(report?.items) ? report.items : [];
  const totals = Array.isArray(report?.totals) ? report.totals : [];
  if (!items.length) return renderEmptyState({ icon: 'bi-graph-up', contentHtml: escapeHtml(t('pages.skywriter.billing.showbackEmpty')) });
  const columns = [
    { key: 'metricLabel', label: t('pages.skywriter.billing.colMetric') },
    { key: 'resourceClassLabel', label: t('pages.skywriter.billing.colResourceClass') },
    { key: 'projectId', label: t('pages.skywriter.billing.colProject') },
    { key: 'siteId', label: t('pages.skywriter.billing.colSite') },
    { key: 'costCenter', label: t('pages.skywriter.billing.costCenter') },
    { key: 'quantity', label: t('pages.skywriter.billing.colQuantity') },
    { key: 'unit', label: t('pages.skywriter.billing.colUnit') },
    { key: 'amount', label: t('pages.skywriter.billing.colAmount') },
  ];
  return `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-skywriter-showback-table>
    <thead><tr>${columns.map((column) => `<th scope="col">${escapeHtml(column.label)}</th>`).join('')}<th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.billing.colRollups'))}</th></tr></thead>
    <tbody>${items.map((row) => `<tr data-skywriter-showback-row>
      <td><span class="fw-semibold">${skywriterEscape(row.metricLabel || row.metric || '-')}</span><div class="small text-body-secondary tt-mono">${skywriterEscape(row.metric || '')}</div></td>
      <td>${skywriterEscape(row.resourceClassLabel || row.resourceClass || '-')}</td>
      <td class="small tt-mono">${skywriterEscape(row.projectId || '-')}</td>
      <td>${skywriterEscape(row.siteId || '-')}</td>
      <td class="small">${skywriterEscape(row.costCenter || '-')}</td>
      <td class="text-end">${skywriterEscape(fixed(row.quantity))}</td>
      <td>${skywriterEscape(row.unit || '')}${row.currency ? ` <span class="text-body-secondary">${skywriterEscape(row.currency)}</span>` : ''}</td>
      <td class="text-end fw-semibold">${skywriterEscape(fixed(row.amount))}</td>
      <td class="text-end small text-body-secondary">${skywriterEscape(String(row.rollupCount ?? 0))}${row.unratedCount ? ` (${skywriterEscape(t('pages.skywriter.billing.unratedCount', { count: String(row.unratedCount) }))})` : ''}</td>
    </tr>`).join('')}</tbody>
  </table></div>
  ${totals.length ? `<div class="d-flex flex-wrap gap-2 mt-2" data-skywriter-showback-totals>${totals.map((total) => badge(`${fixed(total.amount)} ${total.unit === 'currency' ? (total.currency || 'currency') : 'token'}`, 'info')).join('')}</div>` : ''}`;
}

export async function renderSkywriterBillingPage(ctx = {}) {
  const shell = renderShell({ path: ctx.path || '/skywriter/billing', title: t('pages.skywriter.billing.title'), contentHtml: '' });
  renderSkywriterSidebar(shell, 'billing');
  let showbackFilters = {};

  const load = async () => {
    const [rateRes, accountRes, invoiceRes] = await Promise.all([
      dataSource.listSkywriterRateCards({}),
      dataSource.listSkywriterBillingAccounts({}),
      dataSource.listSkywriterInvoiceDrafts({}),
    ]);
    const rateData = rateRes || {};
    const accountData = accountRes || {};
    const invoiceData = invoiceRes || {};
    const rateCards = Array.isArray(rateData.items) ? rateData.items : [];
    const accounts = Array.isArray(accountData.items) ? accountData.items : [];
    const invoices = Array.isArray(invoiceData.items) ? invoiceData.items : [];
    const billing = rateData.billing || accountData.billing || invoiceData.billing || { mode: 'disabled', enabled: false };
    const enabled = billing.enabled === true;
    const ratePerms = rateData.permissions || {};
    const accountPerms = accountData.permissions || {};
    const invoicePerms = invoiceData.permissions || {};
    const options = rateData.options || accountData.options || invoiceData.options || {};
    const meta = store.state.meta || {};
    const metricOptions = Array.isArray(meta.skywriterMetrics) && meta.skywriterMetrics.length ? meta.skywriterMetrics : (options.metrics || []);
    const classOptions = Array.isArray(meta.skywriterBillingResourceClasses) && meta.skywriterBillingResourceClasses.length ? meta.skywriterBillingResourceClasses : (options.resourceClasses || []);
    const groupings = Array.isArray(meta.skywriterBillingShowbackGroupings) && meta.skywriterBillingShowbackGroupings.length ? meta.skywriterBillingShowbackGroupings : (options.showbackGroupings || []);
    const sites = Array.isArray(meta.skywriterSites) ? meta.skywriterSites : [];
    const currencies = Array.from(new Set(accounts.map((account) => String(account.currency || '')).filter(Boolean))).sort();
    let showback = null;
    let showbackError = '';
    if (enabled) {
      try {
        showback = await dataSource.getSkywriterBillingShowback({ ...showbackFilters });
      } catch (error) {
        showbackError = error?.message || t('pages.skywriter.billing.showbackLoadFailed');
      }
    }

    shell.setHeader({
      title: t('pages.skywriter.billing.title'),
      subtitle: t('pages.skywriter.billing.subtitle'),
      actionsHtml: `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-refresh><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.refresh'))}</button>`,
    });
    shell.contentEl.innerHTML = `<div data-skywriter-billing>
      ${enabled
        ? renderAlert({ tone: 'warning', icon: 'bi-receipt', contentHtml: escapeHtml(t('pages.skywriter.billing.enabledNotice', { mode: billing.mode || 'showback' })) })
        : renderAlert({ tone: 'info', icon: 'bi-slash-circle', contentHtml: `${escapeHtml(t('pages.skywriter.billing.disabledNotice'))} <a href="#/admin/skywriter/settings">${escapeHtml(t('pages.skywriter.billing.openSettings'))}</a>` })}
      <section class="tt-card tt-table-card mb-3" data-skywriter-rate-cards>
        ${renderCardHead({ titleHtml: `<i class="bi bi-tags me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.billing.rateCardsTitle'))} (${rateCards.length})`, subtitleHtml: escapeHtml(t('pages.skywriter.billing.rateCardsSubtitle')), actionsHtml: enabled && ratePerms.canCreate ? `<button type="button" class="btn btn-primary btn-sm" data-skywriter-create-rate-card><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.billing.createRateCard'))}</button>` : '' })}
        <div class="tt-card-body">${rateCards.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-skywriter-rate-cards-table>
          <thead><tr><th scope="col">${escapeHtml(t('pages.skywriter.colName'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.billing.colScope'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.billing.colMetric'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.billing.colPricing'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th></tr></thead>
          <tbody>${rateCards.map((card) => rateCardRowHtml(card, enabled)).join('')}</tbody>
        </table></div>` : renderEmptyState({ icon: 'bi-tags', contentHtml: escapeHtml(t('pages.skywriter.billing.noRateCards')) })}</div>
      </section>
      <section class="tt-card tt-table-card mb-3" data-skywriter-billing-accounts>
        ${renderCardHead({ titleHtml: `<i class="bi bi-person-vcard me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.billing.accountsTitle'))} (${accounts.length})`, subtitleHtml: escapeHtml(t('pages.skywriter.billing.accountsSubtitle')), actionsHtml: enabled && accountPerms.canCreate ? `<button type="button" class="btn btn-primary btn-sm" data-skywriter-create-billing-account><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.billing.createAccount'))}</button>` : '' })}
        <div class="tt-card-body">${accounts.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-skywriter-billing-accounts-table>
          <thead><tr><th scope="col">${escapeHtml(t('pages.skywriter.colName'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.billing.colReferences'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.billing.colCurrency'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.billing.colCadence'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th></tr></thead>
          <tbody>${accounts.map((account) => billingAccountRowHtml(account, enabled)).join('')}</tbody>
        </table></div>` : renderEmptyState({ icon: 'bi-person-vcard', contentHtml: escapeHtml(t('pages.skywriter.billing.noAccounts')) })}</div>
      </section>
      <section class="tt-card tt-table-card mb-3" data-skywriter-invoice-drafts>
        ${renderCardHead({ titleHtml: `<i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.billing.invoicesTitle'))} (${invoices.length})`, subtitleHtml: escapeHtml(t('pages.skywriter.billing.invoicesSubtitle')), actionsHtml: enabled && invoicePerms.canCreate ? `<button type="button" class="btn btn-primary btn-sm" data-skywriter-create-invoice-draft><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.billing.createInvoice'))}</button>` : '' })}
        <div class="tt-card-body">${invoices.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-skywriter-invoice-drafts-table>
          <thead><tr><th scope="col">${escapeHtml(t('pages.skywriter.billing.colAccount'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.billing.colPeriod'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.billing.colLines'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.billing.colTotals'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th></tr></thead>
          <tbody>${invoices.map((invoice) => invoiceRowHtml(invoice, enabled)).join('')}</tbody>
        </table></div>` : renderEmptyState({ icon: 'bi-file-earmark-text', contentHtml: escapeHtml(t('pages.skywriter.billing.noInvoices')) })}</div>
      </section>
      <section class="tt-card tt-table-card" data-skywriter-billing-showback>
        ${renderCardHead({ titleHtml: `<i class="bi bi-graph-up-arrow me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.billing.showbackTitle'))}`, subtitleHtml: escapeHtml(t('pages.skywriter.billing.showbackSubtitle')) })}
        <div class="tt-card-body">
          ${!enabled ? renderAlert({ tone: 'info', icon: 'bi-lock', contentHtml: escapeHtml(t('pages.skywriter.billing.showbackDisabled')) }) : `
          <form class="row g-2 align-items-end mb-3" data-skywriter-showback-filters novalidate>
            <div class="col-6 col-md-2"><label class="form-label small mb-1" for="skywriter-showback-start">${escapeHtml(t('pages.skywriter.billing.periodStart'))}</label><input class="form-control form-control-sm" id="skywriter-showback-start" name="periodStart" type="date" value="${skywriterEscape(showbackFilters.periodStart || '')}"></div>
            <div class="col-6 col-md-2"><label class="form-label small mb-1" for="skywriter-showback-end">${escapeHtml(t('pages.skywriter.billing.periodEnd'))}</label><input class="form-control form-control-sm" id="skywriter-showback-end" name="periodEnd" type="date" value="${skywriterEscape(showbackFilters.periodEnd || '')}"></div>
            <div class="col-6 col-md-2"><label class="form-label small mb-1" for="skywriter-showback-metric">${escapeHtml(t('pages.skywriter.billing.colMetric'))}</label><select class="form-select form-select-sm" id="skywriter-showback-metric" name="metric">${optionHtml(metricOptions, showbackFilters.metric || '', t('pages.skywriter.usage.allMetrics'))}</select></div>
            <div class="col-6 col-md-2"><label class="form-label small mb-1" for="skywriter-showback-class">${escapeHtml(t('pages.skywriter.billing.colResourceClass'))}</label><select class="form-select form-select-sm" id="skywriter-showback-class" name="resourceClass">${optionHtml(classOptions, showbackFilters.resourceClass || '', t('pages.skywriter.usage.allResourceTypes'))}</select></div>
            <div class="col-6 col-md-2"><label class="form-label small mb-1" for="skywriter-showback-site">${escapeHtml(t('pages.skywriter.billing.colSite'))}</label><select class="form-select form-select-sm" id="skywriter-showback-site" name="siteId">${optionHtml(sites, showbackFilters.siteId || '', t('pages.skywriter.usage.allSites'))}</select></div>
            <div class="col-6 col-md-2"><label class="form-label small mb-1" for="skywriter-showback-project">${escapeHtml(t('pages.skywriter.billing.colProject'))}</label><input class="form-control form-control-sm" id="skywriter-showback-project" name="projectId" maxlength="80" value="${skywriterEscape(showbackFilters.projectId || '')}"></div>
            <div class="col-6 col-md-2"><label class="form-label small mb-1" for="skywriter-showback-cost-center">${escapeHtml(t('pages.skywriter.billing.costCenter'))}</label><input class="form-control form-control-sm" id="skywriter-showback-cost-center" name="costCenter" maxlength="80" value="${skywriterEscape(showbackFilters.costCenter || '')}"></div>
            <div class="col-6 col-md-2"><label class="form-label small mb-1" for="skywriter-showback-ci">${escapeHtml(t('pages.skywriter.billing.colCi'))}</label><input class="form-control form-control-sm" id="skywriter-showback-ci" name="ciId" maxlength="80" value="${skywriterEscape(showbackFilters.ciId || '')}"></div>
            <div class="col-6 col-md-2"><label class="form-label small mb-1" for="skywriter-showback-service">${escapeHtml(t('pages.skywriter.billing.colService'))}</label><input class="form-control form-control-sm" id="skywriter-showback-service" name="serviceId" maxlength="80" value="${skywriterEscape(showbackFilters.serviceId || '')}"></div>
            <div class="col-6 col-md-2"><label class="form-label small mb-1" for="skywriter-showback-team">${escapeHtml(t('pages.skywriter.billing.colTeam'))}</label><input class="form-control form-control-sm" id="skywriter-showback-team" name="teamId" maxlength="80" value="${skywriterEscape(showbackFilters.teamId || '')}"></div>
            <div class="col-6 col-md-2"><label class="form-label small mb-1" for="skywriter-showback-account">${escapeHtml(t('pages.skywriter.billing.colAccount'))}</label><select class="form-select form-select-sm" id="skywriter-showback-account" name="billingAccountId">${optionHtml(accounts, showbackFilters.billingAccountId || '', t('pages.skywriter.billing.allAccounts'))}</select></div>
            <div class="col-6 col-md-2"><label class="form-label small mb-1" for="skywriter-showback-currency">${escapeHtml(t('pages.skywriter.billing.colCurrency'))}</label><select class="form-select form-select-sm" id="skywriter-showback-currency" name="currency">${optionHtml(currencies.map((code) => ({ id: code, label: code })), showbackFilters.currency || '', t('pages.skywriter.billing.allCurrencies'), 'name')}</select></div>
            <div class="col-6 col-md-2"><label class="form-label small mb-1" for="skywriter-showback-group">${escapeHtml(t('pages.skywriter.billing.colGroupBy'))}</label><select class="form-select form-select-sm" id="skywriter-showback-group" name="groupBy" multiple size="4" aria-label="${escapeHtml(t('pages.skywriter.billing.colGroupBy'))}">${groupings.map((row) => {
              const id = String(row?.id ?? '');
              const selectedGroups = String(showbackFilters.groupBy || 'metric,resourceClass,unit,currency').split(',').map((value) => value.trim());
              const label = tOptional(`domain.skywriter.billingOption.${id}`) || String(row?.label ?? id);
              return `<option value="${escapeHtml(id)}"${selectedGroups.includes(id) ? ' selected' : ''}>${escapeHtml(label)}</option>`;
            }).join('')}</select></div>
            <div class="col-12 d-flex flex-wrap gap-2 mt-2">
              <button type="submit" class="btn btn-primary btn-sm" data-skywriter-filter-showback><i class="bi bi-funnel me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.billing.applyFilters'))}</button>
              <button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-export-showback-csv><i class="bi bi-filetype-csv me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.billing.exportCsv'))}</button>
              <button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-export-showback-json><i class="bi bi-filetype-json me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.billing.exportJson'))}</button>
            </div>
          </form>
          ${showbackError ? renderAlert({ tone: 'danger', icon: 'bi-exclamation-triangle', contentHtml: escapeHtml(showbackError) }) : showback ? showbackTableHtml(showback) : ''}
          `}
        </div>
      </section>
    </div>`;
    enhanceSkywriterTables(shell.contentEl);

    const reload = () => load().catch(showLoadFailed);
    shell.actionsEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', reload);
    shell.contentEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', reload);

    const bindCreate = (selector, handler) => {
      const button = shell.contentEl.querySelector(selector);
      if (!button) return;
      button.addEventListener('click', async () => {
        try {
          await handler();
        } catch (error) {
          toast(error?.message || t('pages.skywriter.billing.actionFailed'), { type: 'danger', title: t('pages.skywriter.billing.title') });
        }
      });
    };

    bindCreate('[data-skywriter-create-rate-card]', async () => {
      const result = await openFormModal({
        title: t('pages.skywriter.billing.createRateCard'),
        formName: 'skywriter_rate_card',
        values: { scope: 'tenant', resourceClass: classOptions[0]?.id || '', metric: metricOptions[0]?.id || '', active: true, pricing: [{ unit: 'token', amount: '', cadence: 'monthly', perSeat: 'false' }] },
        submitLabel: t('pages.skywriter.billing.saveRateCard'),
        onSubmit: async (payload) => dataSource.createSkywriterRateCard(payload),
      });
      if (!result) return;
      toast(t('pages.skywriter.billing.rateCardCreated'), { type: 'success', title: t('pages.skywriter.billing.title') });
      await reload();
    });

    shell.contentEl.querySelectorAll('[data-skywriter-edit-rate-card]').forEach((button) => {
      const card = rateCards.find((row) => row.id === button.dataset.skywriterEditRateCard);
      if (!card) return;
      button.addEventListener('click', async () => {
        const values = {
          ...card,
          pricing: (card.pricing || []).map((line) => ({
            ...line,
            perSeat: line.perSeat === true ? 'true' : 'false',
            tiers: Array.isArray(line.tiers) && line.tiers.length ? JSON.stringify(line.tiers) : '',
          })),
        };
        const result = await openFormModal({
          title: t('pages.skywriter.billing.editRateCard'),
          formName: 'skywriter_rate_card',
          values,
          submitLabel: t('pages.skywriter.billing.saveRateCard'),
          onSubmit: async (payload) => dataSource.updateSkywriterRateCard(card.id, payload),
        });
        if (!result) return;
        toast(t('pages.skywriter.billing.rateCardUpdated'), { type: 'success', title: t('pages.skywriter.billing.title') });
        await reload();
      });
    });

    shell.contentEl.querySelectorAll('[data-skywriter-delete-rate-card]').forEach((button) => {
      button.addEventListener('click', async () => {
        const ok = await confirmDialog({ title: t('pages.skywriter.billing.deleteRateCardTitle'), message: t('pages.skywriter.billing.deleteRateCardMessage', { name: button.dataset.skywriterRateCardName || button.dataset.skywriterDeleteRateCard || '' }), confirmLabel: t('pages.skywriter.delete'), variant: 'danger' });
        if (!ok) return;
        button.disabled = true;
        try {
          await dataSource.deleteSkywriterRateCard(button.dataset.skywriterDeleteRateCard);
          toast(t('pages.skywriter.billing.rateCardDeleted'), { type: 'success', title: t('pages.skywriter.billing.title') });
          await reload();
        } catch (error) { button.disabled = false; toast(error?.message || t('pages.skywriter.billing.actionFailed'), { type: 'danger', title: t('pages.skywriter.billing.title') }); }
      });
    });

    const bindApproval = (selector, presetAttr, action, successKey) => {
      shell.contentEl.querySelectorAll(selector).forEach((button) => {
        button.addEventListener('click', async () => {
          const id = button.dataset[action.dataAttr];
          const preset = button.dataset[presetAttr] || action.preset || 'approve';
          try {
            const result = await openFormModal({
              title: t('pages.skywriter.approvals.decideTitle'),
              formName: 'skywriter_approval_decision',
              values: { action: preset, note: '' },
              submitLabel: t('pages.skywriter.approvals.submitDecision'),
              onSubmit: async (payload) => action.endpoint(id, payload),
            });
            if (!result) return;
            toast(t(successKey), { type: 'success', title: t('pages.skywriter.billing.title') });
            await reload();
          } catch (error) { toast(error?.message || t('pages.skywriter.billing.actionFailed'), { type: 'danger', title: t('pages.skywriter.billing.title') }); }
        });
      });
    };
    bindApproval('[data-skywriter-approve-rate-card]', 'approvalAction', { dataAttr: 'skywriterApproveRateCard', endpoint: (id, payload) => dataSource.decideSkywriterRateCardApproval(id, payload) }, 'pages.skywriter.billing.approvalDecided');
    bindApproval('[data-skywriter-reject-rate-card]', 'approvalAction', { dataAttr: 'skywriterRejectRateCard', endpoint: (id, payload) => dataSource.decideSkywriterRateCardApproval(id, payload) }, 'pages.skywriter.billing.approvalDecided');

    bindCreate('[data-skywriter-create-billing-account]', async () => {
      const result = await openFormModal({
        title: t('pages.skywriter.billing.createAccount'),
        formName: 'skywriter_billing_account',
        values: { currency: 'GBP', statementCadence: 'monthly', status: 'active' },
        submitLabel: t('pages.skywriter.billing.saveAccount'),
        onSubmit: async (payload) => dataSource.createSkywriterBillingAccount(payload),
      });
      if (!result) return;
      toast(t('pages.skywriter.billing.accountCreated'), { type: 'success', title: t('pages.skywriter.billing.title') });
      await reload();
    });

    shell.contentEl.querySelectorAll('[data-skywriter-edit-billing-account]').forEach((button) => {
      const account = accounts.find((row) => row.id === button.dataset.skywriterEditBillingAccount);
      if (!account) return;
      button.addEventListener('click', async () => {
        const result = await openFormModal({
          title: t('pages.skywriter.billing.editAccount'),
          formName: 'skywriter_billing_account',
          values: account,
          submitLabel: t('pages.skywriter.billing.saveAccount'),
          onSubmit: async (payload) => dataSource.updateSkywriterBillingAccount(account.id, payload),
        });
        if (!result) return;
        toast(t('pages.skywriter.billing.accountUpdated'), { type: 'success', title: t('pages.skywriter.billing.title') });
        await reload();
      });
    });

    shell.contentEl.querySelectorAll('[data-skywriter-delete-billing-account]').forEach((button) => {
      button.addEventListener('click', async () => {
        const ok = await confirmDialog({ title: t('pages.skywriter.billing.deleteAccountTitle'), message: t('pages.skywriter.billing.deleteAccountMessage', { name: button.dataset.skywriterAccountName || '' }), confirmLabel: t('pages.skywriter.delete'), variant: 'danger' });
        if (!ok) return;
        button.disabled = true;
        try {
          await dataSource.deleteSkywriterBillingAccount(button.dataset.skywriterDeleteBillingAccount);
          toast(t('pages.skywriter.billing.accountDeleted'), { type: 'success', title: t('pages.skywriter.billing.title') });
          await reload();
        } catch (error) { button.disabled = false; toast(error?.message || t('pages.skywriter.billing.actionFailed'), { type: 'danger', title: t('pages.skywriter.billing.title') }); }
      });
    });

    bindCreate('[data-skywriter-create-invoice-draft]', async () => {
      const result = await openFormModal({
        title: t('pages.skywriter.billing.createInvoice'),
        formName: 'skywriter_invoice_draft',
        values: { billingAccountId: accounts.find((account) => account.status === 'active')?.id || '', periodStart: '', periodEnd: '', credits: [], adjustments: [], taxNotes: '' },
        submitLabel: t('pages.skywriter.billing.saveInvoice'),
        onSubmit: async (payload) => dataSource.createSkywriterInvoiceDraft(payload),
      });
      if (!result) return;
      toast(t(result.idempotentReplay ? 'pages.skywriter.billing.invoiceReplayed' : 'pages.skywriter.billing.invoiceCreated'), { type: 'success', title: t('pages.skywriter.billing.title') });
      await reload();
    });

    bindApproval('[data-skywriter-approve-invoice]', 'approvalAction', { dataAttr: 'skywriterApproveInvoice', endpoint: (id, payload) => dataSource.decideSkywriterInvoiceDraftApproval(id, payload), preset: 'approve' }, 'pages.skywriter.billing.approvalDecided');
    bindApproval('[data-skywriter-reject-invoice]', 'approvalAction', { dataAttr: 'skywriterRejectInvoice', endpoint: (id, payload) => dataSource.decideSkywriterInvoiceDraftApproval(id, payload), preset: 'reject' }, 'pages.skywriter.billing.approvalDecided');

    shell.contentEl.querySelectorAll('[data-skywriter-export-invoice]').forEach((button) => {
      button.addEventListener('click', async () => {
        const id = button.dataset.skywriterExportInvoice;
        try {
          const result = await openFormModal({
            title: t('pages.skywriter.billing.exportInvoiceTitle'),
            formName: 'skywriter_invoice_export',
            values: { format: 'json', externalRef: '' },
            submitLabel: t('pages.skywriter.billing.export'),
            onSubmit: async (payload) => dataSource.exportSkywriterInvoiceDraft(id, payload),
          });
          if (!result) return;
          const exportData = result.export || {};
          openModal({
            title: t('pages.skywriter.billing.exportReadyTitle'),
            size: 'modal-lg',
            scrollable: true,
            bodyHtml: `<div data-skywriter-invoice-export="${skywriterEscape(id)}"><p class="small text-body-secondary">${escapeHtml(t('pages.skywriter.billing.exportBoundaryNotice'))}</p><div class="small mb-2"><span class="tt-mono" data-skywriter-invoice-export-filename>${skywriterEscape(exportData.filename || '')}</span> · ${skywriterEscape(result.invoice?.externalRef || '')}</div><pre class="small bg-body-tertiary rounded p-2 mb-0" data-skywriter-invoice-export-content>${skywriterEscape(exportData.content || '')}</pre></div>`,
            footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('ui.modal.close'))}</button>`,
          });
          toast(t('pages.skywriter.billing.invoiceExported'), { type: 'success', title: t('pages.skywriter.billing.title') });
          await reload();
        } catch (error) { toast(error?.message || t('pages.skywriter.billing.actionFailed'), { type: 'danger', title: t('pages.skywriter.billing.title') }); }
      });
    });

    shell.contentEl.querySelectorAll('[data-skywriter-void-invoice]').forEach((button) => {
      button.addEventListener('click', async () => {
        const id = button.dataset.skywriterVoidInvoice;
        try {
          const result = await openFormModal({
            title: t('pages.skywriter.billing.voidInvoiceTitle'),
            formName: 'skywriter_invoice_void',
            values: { reason: '' },
            submitLabel: t('pages.skywriter.billing.void'),
            onSubmit: async (payload) => dataSource.voidSkywriterInvoiceDraft(id, payload),
          });
          if (!result) return;
          toast(t('pages.skywriter.billing.invoiceVoided'), { type: 'success', title: t('pages.skywriter.billing.title') });
          await reload();
        } catch (error) { toast(error?.message || t('pages.skywriter.billing.actionFailed'), { type: 'danger', title: t('pages.skywriter.billing.title') }); }
      });
    });

    shell.contentEl.querySelector('[data-skywriter-showback-filters]')?.addEventListener('submit', async (event) => {
      event.preventDefault();
      const form = event.currentTarget;
      showbackFilters = {
        periodStart: form.querySelector('[name="periodStart"]')?.value || '',
        periodEnd: form.querySelector('[name="periodEnd"]')?.value || '',
        metric: form.querySelector('[name="metric"]')?.value || '',
        resourceClass: form.querySelector('[name="resourceClass"]')?.value || '',
        siteId: form.querySelector('[name="siteId"]')?.value || '',
        projectId: (form.querySelector('[name="projectId"]')?.value || '').trim(),
        costCenter: (form.querySelector('[name="costCenter"]')?.value || '').trim(),
        ciId: (form.querySelector('[name="ciId"]')?.value || '').trim(),
        serviceId: (form.querySelector('[name="serviceId"]')?.value || '').trim(),
        teamId: (form.querySelector('[name="teamId"]')?.value || '').trim(),
        billingAccountId: form.querySelector('[name="billingAccountId"]')?.value || '',
        currency: form.querySelector('[name="currency"]')?.value || '',
        groupBy: Array.from(form.querySelector('[name="groupBy"]')?.selectedOptions || []).map((option) => option.value).join(',') || 'metric,resourceClass,unit,currency',
      };
      try { await load(); } catch (error) { showLoadFailed(error); }
    });
    shell.contentEl.querySelector('[data-skywriter-export-showback-csv]')?.addEventListener('click', async () => {
      try {
        const result = await dataSource.getSkywriterBillingShowback({ ...showbackFilters, format: 'csv' });
        downloadContent(result.filename || 'skywriter-showback.csv', result.content || '', result.mime || 'text/csv;charset=utf-8');
        toast(t('pages.skywriter.billing.showbackExported'), { type: 'success', title: t('pages.skywriter.billing.title') });
      } catch (error) { toast(error?.message || t('pages.skywriter.billing.showbackLoadFailed'), { type: 'danger', title: t('pages.skywriter.billing.title') }); }
    });
    shell.contentEl.querySelector('[data-skywriter-export-showback-json]')?.addEventListener('click', async () => {
      try {
        const result = await dataSource.getSkywriterBillingShowback({ ...showbackFilters, format: 'json' });
        downloadContent('skywriter-showback.json', JSON.stringify(result, null, 2), 'application/json');
        toast(t('pages.skywriter.billing.showbackExported'), { type: 'success', title: t('pages.skywriter.billing.title') });
      } catch (error) { toast(error?.message || t('pages.skywriter.billing.showbackLoadFailed'), { type: 'danger', title: t('pages.skywriter.billing.title') }); }
    });
  };

  const showLoadFailed = (error) => {
    shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.billing.loadFailed'));
    enhanceSkywriterTables(shell.contentEl);
  };
  try {
    await load();
  } catch (error) {
    if (errorStatus(error) === 403) throw error;
    showLoadFailed(error);
  }
}
