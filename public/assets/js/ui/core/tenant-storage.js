/**
 * Tenant administrator storage setup: configure and test the isolated tenant
 * volume backend (JSON directory, SQLite file or PostgreSQL database) and its
 * blob storage/region. Credentials are write-only and never returned.
 */
import { coreDataSource as dataSource } from './data.js';
import { store } from '../../core/store.js';
import { renderShell } from './shell.js';
import { renderCardHead, renderAlert, renderChip } from '../components.js';
import { renderTableSkeleton } from '../components.js';
import { escapeHtml, badge, toast, setButtonLoading } from '../../core/dom.js';
import { pageErrorHtml } from '../page-error.js';
import { t } from '../../i18n/messages.js';

export async function renderTenantStoragePage(navCtx) {
  const path = '/admin/storage';
  const tenant = store.state.tenant;
  const shell = renderShell({
    path,
    title: t('pages.storage.setupTitle'),
    subtitle: t('pages.storage.setupSubtitle'),
    actionsHtml: '',
    contentHtml: `<section class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">${renderTableSkeleton()}</div></section>`,
  });
  let summary;
  try {
    summary = await dataSource.getTenantStorage(tenant.id);
  } catch (error) {
    if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.storage.loadFailed'));
    return;
  }
  if (!navCtx.isCurrent()) return;

  const render = () => {
    const driver = summary.driver || 'json';
    const stateBadge = summary.state === 'active'
      ? badge(t('pages.storage.stateActive'), 'success', 'bi-check2-circle')
      : badge(summary.state || 'unknown', 'warning', 'bi-exclamation-triangle');
    shell.contentEl.innerHTML = `
      <section class="tt-card" aria-labelledby="tenant-storage-title">
        ${renderCardHead({
          titleHtml: `<i class="bi bi-hdd-network" aria-hidden="true"></i>${escapeHtml(t('pages.storage.cardTitle'))}`,
          subtitleHtml: escapeHtml(t('pages.storage.cardSubtitle')),
          actionsHtml: `${renderChip({ contentHtml: `${escapeHtml(t('pages.storage.tenantPrefix'))} ${escapeHtml(summary.tenantSlug || '')}` })} ${stateBadge}`,
          headingId: 'tenant-storage-title',
        })}
        <div class="tt-card-body pt-1">
          ${renderAlert({ tone: 'info', icon: 'bi-info-circle', contentHtml: escapeHtml(t('pages.storage.resetNotice')) })}
          <form id="tenant-storage-form" class="row g-3" novalidate>
            <div class="col-md-4">
              <label class="form-label fw-semibold" for="storage-driver">${escapeHtml(t('pages.storage.driver'))}</label>
              <select class="form-select" id="storage-driver" name="driver">
                ${['json', 'sqlite', 'pgsql'].map((id) => `<option value="${id}"${id === driver ? ' selected' : ''}>${escapeHtml(t('pages.storage.driver_' + id))}</option>`).join('')}
              </select>
            </div>
            <div class="col-md-4">
              <label class="form-label fw-semibold" for="storage-region">${escapeHtml(t('pages.storage.region'))}</label>
              <input class="form-control" id="storage-region" name="region" value="${escapeHtml(summary.region || 'local')}" maxlength="64">
            </div>
            <div class="col-md-4">
              <label class="form-label fw-semibold" for="storage-blob-region">${escapeHtml(t('pages.storage.blobRegion'))}</label>
              <input class="form-control" id="storage-blob-region" name="blobRegion" value="${escapeHtml(summary.blobRegion || 'local')}" maxlength="64">
            </div>
            <div class="col-12" data-storage-json>
              <label class="form-label fw-semibold" for="storage-path">${escapeHtml(t('pages.storage.pathJsonSqlite'))}</label>
              <input class="form-control" id="storage-path" name="path" maxlength="500" placeholder="${escapeHtml(t('pages.storage.pathPlaceholder'))}">
              <div class="form-text">${escapeHtml(t('pages.storage.pathHelp'))}</div>
            </div>
            <div class="col-12" data-storage-pg>
              <label class="form-label fw-semibold" for="storage-dsn">${escapeHtml(t('pages.storage.dsn'))}</label>
              <input class="form-control" id="storage-dsn" name="dsn" maxlength="2000" placeholder="pgsql:host=db.region.example;port=5432;dbname=tenant;sslmode=require">
              <div class="form-text">${escapeHtml(t('pages.storage.dsnHelp'))}</div>
              <div class="row g-2 mt-1">
                <div class="col-md-3"><label class="form-label small" for="storage-host">${escapeHtml(t('pages.storage.host'))}</label><input class="form-control" id="storage-host" name="host"></div>
                <div class="col-md-2"><label class="form-label small" for="storage-port">${escapeHtml(t('pages.storage.port'))}</label><input class="form-control" id="storage-port" name="port" type="number" min="1" max="65535" value="5432"></div>
                <div class="col-md-3"><label class="form-label small" for="storage-dbname">${escapeHtml(t('pages.storage.database'))}</label><input class="form-control" id="storage-dbname" name="dbname"></div>
                <div class="col-md-2"><label class="form-label small" for="storage-user">${escapeHtml(t('pages.storage.user'))}</label><input class="form-control" id="storage-user" name="user" autocomplete="off"></div>
                <div class="col-md-2"><label class="form-label small" for="storage-password">${escapeHtml(t('pages.storage.password'))}</label><input class="form-control" id="storage-password" name="password" type="password" autocomplete="new-password" placeholder="${escapeHtml(t('pages.storage.passwordKeep'))}"></div>
              </div>
            </div>
            <div class="col-12">
              <label class="form-label fw-semibold" for="storage-blob-path">${escapeHtml(t('pages.storage.blobPath'))}</label>
              <input class="form-control" id="storage-blob-path" name="blobPath" maxlength="500" placeholder="${escapeHtml(t('pages.storage.blobPathPlaceholder'))}">
              <div class="form-text">${escapeHtml(t('pages.storage.blobHelp'))}</div>
            </div>
            <div class="col-12">
              <label class="form-check"><input class="form-check-input" type="checkbox" id="storage-reset" name="confirmStorageReset"> <span class="form-check-label">${escapeHtml(t('pages.storage.resetConfirm'))}</span></label>
            </div>
            <div class="col-12 d-flex flex-wrap gap-2">
              <button type="button" class="btn btn-outline-secondary" id="storage-test"><i class="bi bi-plug me-1" aria-hidden="true"></i>${escapeHtml(t('pages.storage.testConnection'))}</button>
              <button type="submit" class="btn btn-primary" id="storage-save"><i class="bi bi-check2-circle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.storage.save'))}</button>
            </div>
            <div class="col-12" id="storage-result" aria-live="polite"></div>
          </form>
        </div>
      </section>`;
    const form = shell.contentEl.querySelector('#tenant-storage-form');
    const driverEl = shell.contentEl.querySelector('#storage-driver');
    const jsonBlock = shell.contentEl.querySelector('[data-storage-json]');
    const pgBlock = shell.contentEl.querySelector('[data-storage-pg]');
    const resultEl = shell.contentEl.querySelector('#storage-result');
    const syncDriver = () => {
      if (jsonBlock) jsonBlock.hidden = driverEl.value === 'pgsql';
      if (pgBlock) pgBlock.hidden = driverEl.value !== 'pgsql';
    };
    driverEl.addEventListener('change', syncDriver);
    syncDriver();
    const payload = () => {
      const data = { driver: driverEl.value };
      ['region', 'blobRegion', 'path', 'dsn', 'host', 'port', 'dbname', 'user', 'password', 'blobPath'].forEach((key) => {
        const input = form.querySelector(`[name="${key}"]`);
        if (input && String(input.value || '').trim() !== '') data[key] = input.value;
      });
      if (form.querySelector('#storage-reset')?.checked) data.confirmStorageReset = true;
      return data;
    };
    const showResult = (ok, message) => {
      resultEl.innerHTML = renderAlert({ tone: ok ? 'success' : 'danger', icon: ok ? 'bi-check2-circle' : 'bi-exclamation-triangle', contentHtml: escapeHtml(message) });
    };
    shell.contentEl.querySelector('#storage-test').addEventListener('click', async () => {
      const btn = shell.contentEl.querySelector('#storage-test');
      setButtonLoading(btn, true, t('pages.storage.testing'));
      try {
        const result = await dataSource.testTenantStorage(tenant.id, payload());
        showResult(Boolean(result.ok), result.message || t('pages.storage.testSuccess'));
      } catch (error) {
        showResult(false, error.message || t('pages.storage.testFailed'));
      } finally { setButtonLoading(btn, false); }
    });
    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      const btn = shell.contentEl.querySelector('#storage-save');
      setButtonLoading(btn, true, t('pages.storage.saving'));
      try {
        summary = await dataSource.saveTenantStorage(tenant.id, payload());
        toast(t('pages.storage.savedToast'), { type: 'success', title: t('pages.storage.savedTitle') });
        render();
      } catch (error) {
        showResult(false, error.message || t('pages.storage.saveFailed'));
      } finally { setButtonLoading(btn, false); }
    });
  };
  render();
}
