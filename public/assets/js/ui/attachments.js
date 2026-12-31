/**
 * Shared attachments panel for every workspace record: incident, change,
 * problem, service request, knowledge article and configuration item.
 * Uploads use multipart FormData with the session CSRF token; downloads are
 * fetched as blobs so errors are handled consistently (never direct public
 * URLs); filenames and metadata are always escaped in the DOM.
 */
import { serviceDeskDataSource as dataSource } from './tiny-tickets/data.js';
import { t } from '../i18n/messages.js';
import { escapeHtml, toast, confirmDialog, formatDateTime, browserTimeZone } from '../core/dom.js';

function formatBytes(bytes) {
  const n = Number(bytes) || 0;
  if (n < 1024) return `${n} B`;
  if (n < 1024 * 1024) return `${(n / 1024).toFixed(1)} KB`;
  return `${(n / (1024 * 1024)).toFixed(1)} MB`;
}

function iconFor(mime, extension) {
  if (mime === 'application/pdf' || extension === 'pdf') return 'bi-file-earmark-pdf';
  if ((mime || '').startsWith('image/')) return 'bi-file-earmark-image';
  if (['docx', 'xlsx', 'pptx', 'csv'].includes(extension)) return 'bi-file-earmark-spreadsheet';
  if (extension === 'zip') return 'bi-file-earmark-zip';
  if (extension === 'json') return 'bi-filetype-json';
  return 'bi-file-earmark-text';
}

function formatWhen(iso) {
  if (!iso) return '';
  try { return formatDateTime(iso, browserTimeZone()); } catch (error) { return String(iso); }
}

export function createAttachmentsPanel({ entityType, entityId, canUpload = false, title = t('ui.attachments.title') }) {
  const panel = document.createElement('section');
  panel.className = 'tt-card tt-attachments mt-4 mb-4';
  panel.dataset.attachmentsPanel = '';
  panel.innerHTML = `
    <div class="tt-card-head">
      <div>
        <h2 class="tt-card-title"><i class="bi bi-paperclip" aria-hidden="true"></i>${escapeHtml(title)} <span class="tt-attachments-count" data-att-count></span></h2>
        <p class="tt-card-subtitle">${escapeHtml(t('ui.attachments.subtitle'))}</p>
      </div>
    </div>
    <div class="tt-card-body pt-1">
      <div data-att-list><div class="small text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(t('ui.attachments.loading'))}</div></div>
      ${canUpload ? `
      <form class="tt-attachment-form mt-3" data-att-form novalidate>
        <div class="row g-2 align-items-end">
          <div class="col-12 col-md-5">
            <label class="form-label tt-label" for="att_file_${escapeHtml(entityType)}_${escapeHtml(entityId)}">${escapeHtml(t('ui.attachments.addLabel'))}</label>
            <input class="form-control form-control-sm" type="file" name="file" required
              accept=".pdf,.png,.jpg,.jpeg,.gif,.webp,.txt,.log,.trace,.csv,.json,.docx,.xlsx,.pptx,.zip">
          </div>
          <div class="col-12 col-md-4">
            <label class="form-label tt-label" for="att_desc_${escapeHtml(entityType)}_${escapeHtml(entityId)}">${escapeHtml(t('ui.attachments.descriptionLabel'))} <span class="text-body-secondary fw-normal">${escapeHtml(t('ui.attachments.optional'))}</span></label>
            <input class="form-control form-control-sm" type="text" name="description" maxlength="500" placeholder="${escapeHtml(t('ui.attachments.descriptionPlaceholder'))}">
          </div>
          <div class="col-12 col-md-3">
            <button class="btn btn-sm btn-primary w-100" type="submit" data-att-upload><i class="bi bi-upload me-1" aria-hidden="true"></i>${escapeHtml(t('ui.attachments.upload'))}</button>
          </div>
        </div>
        <div class="form-text" data-att-hint></div>
        <div class="small text-danger mt-1 d-none" data-att-error role="alert"></div>
      </form>` : ''}
    </div>`;
  const listEl = panel.querySelector('[data-att-list]');
  const countEl = panel.querySelector('[data-att-count]');
  const form = panel.querySelector('[data-att-form]');
  const hintEl = panel.querySelector('[data-att-hint]');
  const errorEl = panel.querySelector('[data-att-error]');
  let maxBytes = 10 * 1024 * 1024;

  function renderItems(items) {
    countEl.textContent = items.length ? `(${items.length})` : '';
    if (!items.length) {
      listEl.innerHTML = `<div class="small text-body-secondary">${escapeHtml(t('ui.attachments.empty'))}</div>`;
      return;
    }
    listEl.innerHTML = `<div class="tt-attachment-list">${items.map((item) => `
      <div class="tt-attachment-row" data-attachment-id="${escapeHtml(item.id)}">
        <span class="tt-attachment-icon"><i class="bi ${iconFor(item.mime, item.extension)}" aria-hidden="true"></i></span>
        <div class="tt-attachment-main">
          <div class="tt-attachment-name">${escapeHtml(item.filename)}</div>
          <div class="tt-attachment-meta">${escapeHtml(formatBytes(item.sizeBytes))} - ${escapeHtml(item.uploadedByName || t('pages.problemDetail.unknown'))} - ${escapeHtml(formatWhen(item.uploadedAt))}${item.scanStatus === 'clean' ? ` - <span class="text-success" data-att-scan-status="clean">${escapeHtml(t('ui.attachments.scanClean'))}</span>` : item.scanStatus === 'error' ? ` - <span class="text-warning" data-att-scan-status="error" title="${escapeHtml(item.scanError || '')}">${escapeHtml(t('ui.attachments.scanError'))}</span>` : ''}</div>
          ${item.description ? `<div class="tt-attachment-desc">${escapeHtml(item.description)}</div>` : ''}
        </div>
        <div class="tt-attachment-actions">
          <button type="button" class="btn btn-sm btn-outline-secondary" data-attachment-action="download" data-id="${escapeHtml(item.id)}" title="${escapeHtml(t('ui.attachments.downloadFile', { filename: item.filename }))}"><i class="bi bi-download" aria-hidden="true"></i><span class="visually-hidden">${escapeHtml(t('ui.attachments.downloadFile', { filename: item.filename }))}</span></button>
          ${(item.access ? Boolean(item.access.delete) : item.canDelete) ? `<button type="button" class="btn btn-sm btn-outline-danger" data-attachment-action="delete" data-id="${escapeHtml(item.id)}" data-filename="${escapeHtml(item.filename)}" title="${escapeHtml(t('ui.attachments.removeFile', { filename: item.filename }))}"><i class="bi bi-trash" aria-hidden="true"></i><span class="visually-hidden">${escapeHtml(t('ui.attachments.removeFile', { filename: item.filename }))}</span></button>` : ''}
        </div>
      </div>`).join('')}</div>`;
  }

  async function load() {
    try {
      const data = await dataSource.listAttachments(entityType, entityId);
      if (data.limits && data.limits.maxBytes) maxBytes = data.limits.maxBytes;
      if (hintEl) {
        const max = data.limits?.maxBytes ? Math.round(data.limits.maxBytes / (1024 * 1024) * 10) / 10 : 10;
        const maxCount = data.limits?.maxPerEntity || 20;
        hintEl.textContent = t('ui.attachments.hint', { max, maxCount });
      }
      renderItems(data.items || []);
    } catch (error) {
      listEl.innerHTML = `<div class="small text-body-secondary">${escapeHtml(error.message || t('ui.attachments.loadFailed'))}</div>`;
    }
  }

  panel.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-attachment-action]');
    if (!button) return;
    event.preventDefault();
    event.stopPropagation();
    const action = button.dataset.attachmentAction;
    const id = button.dataset.id;
    if (action === 'download') {
      button.disabled = true;
      try {
        const { blob, filename } = await dataSource.downloadAttachment(id);
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = filename || 'attachment';
        link.rel = 'noopener';
        document.body.appendChild(link);
        link.click();
        link.remove();
        window.setTimeout(() => URL.revokeObjectURL(url), 1000);
      } catch (error) {
        toast(error.message || t('ui.attachments.downloadFailed'), { type: 'danger', title: t('ui.attachments.downloadFailedTitle') });
      } finally {
        button.disabled = false;
      }
      return;
    }
    if (action === 'delete') {
      const filename = button.dataset.filename || t('ui.attachments.thisAttachment');
      const ok = await confirmDialog({
        title: t('ui.attachments.removeConfirmTitle'),
        message: t('ui.attachments.removeConfirmMessage', { filename }),
        confirmLabel: t('ui.attachments.removeConfirmLabel'),
        variant: 'danger',
        iconName: 'bi-trash',
      });
      if (!ok) return;
      try {
        await dataSource.deleteAttachment(id);
        toast(t('ui.attachments.removed'), { type: 'success' });
        await load();
      } catch (error) {
        toast(error.message || t('ui.attachments.removeFailed'), { type: 'danger', title: t('ui.attachments.removeFailedTitle') });
      }
    }
  });

  if (form) {
    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      event.stopPropagation();
      const fileInput = form.querySelector('input[type="file"]');
      const descriptionInput = form.querySelector('input[name="description"]');
      const button = form.querySelector('[data-att-upload]');
      const file = fileInput?.files?.[0];
      if (errorEl) { errorEl.classList.add('d-none'); errorEl.textContent = ''; }
      if (!file) {
        if (errorEl) { errorEl.textContent = t('ui.attachments.chooseFile'); errorEl.classList.remove('d-none'); }
        return;
      }
      if (file.size > maxBytes) {
        if (errorEl) { errorEl.textContent = t('ui.attachments.tooLarge', { max: formatBytes(maxBytes) }); errorEl.classList.remove('d-none'); }
        return;
      }
      button.disabled = true;
      const original = button.innerHTML;
      button.innerHTML = `<span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>${escapeHtml(t('ui.attachments.uploading'))}`;
      try {
        await dataSource.uploadAttachment(entityType, entityId, file, descriptionInput?.value || '');
        form.reset();
        toast(t('ui.attachments.uploaded'), { type: 'success' });
        await load();
      } catch (error) {
        const message = error?.fields?.file || error?.fields?.description || error?.message || t('ui.attachments.uploadFailed');
        if (errorEl) { errorEl.textContent = message; errorEl.classList.remove('d-none'); }
        toast(message, { type: 'danger', title: t('ui.attachments.uploadFailedTitle') });
      } finally {
        button.disabled = false;
        button.innerHTML = original;
      }
    });
  }

  load();
  return panel;
}
