/**
 * Shared attachments panel for every workspace record: incident, change,
 * problem, service request, knowledge article and configuration item.
 * Uploads use multipart FormData with the session CSRF token; downloads are
 * fetched as blobs so errors are handled consistently (never direct public
 * URLs); filenames and metadata are always escaped in the DOM.
 */
import { dataSource } from '../data/index.js';
import { escapeHtml, toast, confirmDialog } from '../core/dom.js';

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
  try {
    return new Date(iso).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
  } catch (error) {
    return String(iso);
  }
}

export function createAttachmentsPanel({ entityType, entityId, canUpload = false, title = 'Attachments' }) {
  const panel = document.createElement('section');
  panel.className = 'tt-card tt-attachments mb-4';
  panel.dataset.attachmentsPanel = '';
  panel.innerHTML = `
    <div class="tt-card-head">
      <div>
        <h2 class="tt-card-title"><i class="bi bi-paperclip" aria-hidden="true"></i>${escapeHtml(title)} <span class="tt-attachments-count" data-att-count></span></h2>
        <p class="tt-card-subtitle">Files are stored privately and checked for type and integrity. Downloads are served as attachments.</p>
      </div>
    </div>
    <div class="tt-card-body pt-1">
      <div data-att-list><div class="small text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Loading attachments…</div></div>
      ${canUpload ? `
      <form class="tt-attachment-form mt-3" data-att-form novalidate>
        <div class="row g-2 align-items-end">
          <div class="col-12 col-md-5">
            <label class="form-label tt-label" for="att_file_${escapeHtml(entityType)}_${escapeHtml(entityId)}">Add attachment</label>
            <input class="form-control form-control-sm" type="file" name="file" required
              accept=".pdf,.png,.jpg,.jpeg,.gif,.webp,.txt,.log,.trace,.csv,.json,.docx,.xlsx,.pptx,.zip">
          </div>
          <div class="col-12 col-md-4">
            <label class="form-label tt-label" for="att_desc_${escapeHtml(entityType)}_${escapeHtml(entityId)}">Description <span class="text-body-secondary fw-normal">(optional)</span></label>
            <input class="form-control form-control-sm" type="text" name="description" maxlength="500" placeholder="Short note about the file">
          </div>
          <div class="col-12 col-md-3">
            <button class="btn btn-sm btn-primary w-100" type="submit" data-att-upload><i class="bi bi-upload me-1" aria-hidden="true"></i>Upload</button>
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
      listEl.innerHTML = '<div class="small text-body-secondary">No attachments yet.</div>';
      return;
    }
    listEl.innerHTML = `<div class="tt-attachment-list">${items.map((item) => `
      <div class="tt-attachment-row" data-attachment-id="${escapeHtml(item.id)}">
        <span class="tt-attachment-icon"><i class="bi ${iconFor(item.mime, item.extension)}" aria-hidden="true"></i></span>
        <div class="tt-attachment-main">
          <div class="tt-attachment-name">${escapeHtml(item.filename)}</div>
          <div class="tt-attachment-meta">${escapeHtml(formatBytes(item.sizeBytes))} · ${escapeHtml(item.uploadedByName || 'Unknown')} · ${escapeHtml(formatWhen(item.uploadedAt))}</div>
          ${item.description ? `<div class="tt-attachment-desc">${escapeHtml(item.description)}</div>` : ''}
        </div>
        <div class="tt-attachment-actions">
          <button type="button" class="btn btn-sm btn-outline-secondary" data-attachment-action="download" data-id="${escapeHtml(item.id)}" title="Download ${escapeHtml(item.filename)}"><i class="bi bi-download" aria-hidden="true"></i><span class="visually-hidden">Download ${escapeHtml(item.filename)}</span></button>
          ${item.canDelete ? `<button type="button" class="btn btn-sm btn-outline-danger" data-attachment-action="delete" data-id="${escapeHtml(item.id)}" data-filename="${escapeHtml(item.filename)}" title="Remove ${escapeHtml(item.filename)}"><i class="bi bi-trash" aria-hidden="true"></i><span class="visually-hidden">Remove ${escapeHtml(item.filename)}</span></button>` : ''}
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
        hintEl.textContent = `Allowed: PDF, images, text/CSV/JSON, Office documents and ZIP. Max ${max} MB per file, up to ${maxCount} files.`;
      }
      renderItems(data.items || []);
    } catch (error) {
      listEl.innerHTML = `<div class="small text-body-secondary">${escapeHtml(error.message || 'Unable to load attachments.')}</div>`;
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
        toast(error.message || 'Unable to download the attachment.', { type: 'danger', title: 'Download failed' });
      } finally {
        button.disabled = false;
      }
      return;
    }
    if (action === 'delete') {
      const filename = button.dataset.filename || 'this attachment';
      const ok = await confirmDialog({
        title: 'Remove attachment?',
        message: `“${filename}” will be permanently deleted from this record.`,
        confirmLabel: 'Remove attachment',
        variant: 'danger',
        iconName: 'bi-trash',
      });
      if (!ok) return;
      try {
        await dataSource.deleteAttachment(id);
        toast('Attachment removed.', { type: 'success' });
        await load();
      } catch (error) {
        toast(error.message || 'Unable to remove the attachment.', { type: 'danger', title: 'Remove failed' });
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
        if (errorEl) { errorEl.textContent = 'Choose a file to upload.'; errorEl.classList.remove('d-none'); }
        return;
      }
      if (file.size > maxBytes) {
        if (errorEl) { errorEl.textContent = `That file is too large (max ${formatBytes(maxBytes)}).`; errorEl.classList.remove('d-none'); }
        return;
      }
      button.disabled = true;
      const original = button.innerHTML;
      button.innerHTML = '<span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>Uploading…';
      try {
        await dataSource.uploadAttachment(entityType, entityId, file, descriptionInput?.value || '');
        form.reset();
        toast('Attachment uploaded.', { type: 'success' });
        await load();
      } catch (error) {
        const message = error?.fields?.file || error?.fields?.description || error?.message || 'Unable to upload the attachment.';
        if (errorEl) { errorEl.textContent = message; errorEl.classList.remove('d-none'); }
        toast(message, { type: 'danger', title: 'Upload failed' });
      } finally {
        button.disabled = false;
        button.innerHTML = original;
      }
    });
  }

  load();
  return panel;
}
