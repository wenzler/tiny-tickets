/**
 * Shared Doc Drawer UI helpers: sidebar loading, file URLs, modal forms and
 * Markdown rendering through the locally vendored renderer.
 */
import { apiBaseUrl } from '../data/index.js';
import { drawerDataSource as dataSource } from './drawer/data.js';
import { renderAlert } from './components.js';
import { store } from '../core/store.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
import { openModal, openFormModal } from './modal.js';
import { renderDrawerSidebar } from './drawer/sidebar.js';
import { renderDrawerMarkdown } from '../../vendor/doc-drawer/doc-drawer-renderer.js';
import { initDataTable } from './table.js';
import { t } from '../i18n/messages.js';

import { fileContentUrl, drawerAssetUrl, formatBytes, drawerVisibilityBadge } from './drawer-utils.js';
export { fileContentUrl, drawerAssetUrl, formatBytes, drawerVisibilityBadge };

function drawioErrorHtml(message) {
  return renderAlert({ tone: 'warning', icon: 'bi-exclamation-triangle', className: 'my-2', role: 'alert', dataAttrs: { 'data-drawio-embed-error': '' }, contentHtml: escapeHtml(message) });
}

function drawioFigureHtml(fileId, caption = '', height = '') {
  return `<figure class="tt-drawio-embed" data-drawio-embed data-drawio-file-id="${escapeHtml(fileId)}"${caption ? ` data-drawio-caption="${escapeHtml(caption)}"` : ''}${height ? ` data-drawio-height="${escapeHtml(String(height))}"` : ''}>
    <div class="tt-drawio-toolbar"><span class="tt-chip"><i class="bi bi-diagram-3" aria-hidden="true"></i>${escapeHtml(t('ui.drawerCommon.drawioDiagram'))}</span><a class="btn btn-sm btn-outline-secondary" href="${escapeHtml(fileContentUrl(fileId, true))}" data-drawio-download="${escapeHtml(fileId)}"><i class="bi bi-download me-1" aria-hidden="true"></i>${escapeHtml(t('ui.drawerCommon.downloadDrawio'))}</a></div>
    <div class="tt-drawio-canvas" data-drawio-canvas><div class="small text-body-secondary">${escapeHtml(t('ui.drawerCommon.loadingDrawio'))}</div></div>
    ${caption ? `<figcaption class="small text-body-secondary mt-2">${escapeHtml(caption)}</figcaption>` : ''}
  </figure>`;
}

function connectorErrorHtml(message) {
  return renderAlert({ tone: 'warning', icon: 'bi-exclamation-triangle', className: 'my-2', role: 'alert', dataAttrs: { 'data-connector-embed-error': '' }, contentHtml: escapeHtml(message) });
}

function connectorMetaBadge(mode) {
  return mode === 'live'
    ? badge(t('ui.drawerCommon.liveData'), 'warning', 'bi-broadcast')
    : badge(t('ui.drawerCommon.snapshot'), 'info', 'bi-snow');
}

function connectorFigureHtml(config, lineNo) {
  const mode = config.mode === 'live' ? 'live' : 'snapshot';
  const normalized = {
    connector: String(config.connector || ''),
    operation: String(config.operation || (String(config.connector || '').startsWith('scope_crepe.') ? 'items' : '')),
    mode,
    title: config.title != null ? String(config.title).trim() : '',
    params: config.params && typeof config.params === 'object' && !Array.isArray(config.params) ? config.params : {},
    key: `line:${lineNo}`,
  };
  const title = normalized.title || normalized.operation;
  return `<figure class="tt-connector-embed" data-connector-embed data-connector-id="${escapeHtml(normalized.connector)}" data-connector-operation="${escapeHtml(normalized.operation)}" data-connector-mode="${escapeHtml(mode)}" data-connector-key="${escapeHtml(normalized.key)}" data-connector-config="${escapeHtml(JSON.stringify(normalized))}">
    <div class="tt-connector-toolbar"><div class="d-flex flex-wrap align-items-center gap-2"><span class="tt-chip"><i class="bi bi-plug" aria-hidden="true"></i>${escapeHtml(t('ui.drawerCommon.connector'))}</span>${connectorMetaBadge(mode)}<span class="small fw-semibold" data-connector-title>${escapeHtml(title)}</span></div><span class="small text-body-secondary" data-connector-meta>${escapeHtml(t(mode === 'live' ? 'ui.drawerCommon.fetchedLive' : 'ui.drawerCommon.frozenSnapshot'))}</span></div>
    <div class="tt-connector-canvas" data-connector-canvas><div class="small text-body-secondary">${escapeHtml(t('ui.drawerCommon.loadingConnectorData'))}</div></div>
  </figure>`;
}

let connectorTableCounter = 0;

function connectorResultHtml(payload) {
  const kind = String(payload?.kind || 'table');
  if (kind === 'html') {
    return `<iframe class="tt-connector-html-frame" data-connector-html-frame sandbox="" referrerpolicy="no-referrer" title="${escapeHtml(t('ui.drawerCommon.connectorHtmlTitle'))}"></iframe>`;
  }
  const columns = Array.isArray(payload?.columns) ? payload.columns : [];
  const rows = Array.isArray(payload?.rows) ? payload.rows : [];
  if (!columns.length) return `<div class="small text-body-secondary">${escapeHtml(t('ui.drawerCommon.noConnectorColumns'))}</div>`;
  const tableId = `tt-connector-table-${++connectorTableCounter}`;
  const escRows = rows.map((row) => {
    const out = {};
    columns.forEach((column, index) => {
      out[`c${index}`] = escapeHtml(String(row?.[column.key] ?? ''));
    });
    return out;
  });
  const colDefs = columns.map((column, index) => ({
    field: `c${index}`,
    title: escapeHtml(String(column.label || column.key || '')),
    sortable: true,
  }));
  return `<div class="tt-connector-table-wrap" data-connector-table-wrap><table id="${tableId}" data-connector-table></table></div>`;
}

function connectorFallbackTableHtml(payload) {
  const columns = Array.isArray(payload?.columns) ? payload.columns : [];
  const rows = Array.isArray(payload?.rows) ? payload.rows : [];
  return `<div class="table-responsive"><table class="table table-sm table-striped tt-table align-middle mb-0" data-connector-table><thead><tr>${columns.map((c) => `<th>${escapeHtml(String(c.label || c.key || ''))}</th>`).join('')}</tr></thead><tbody>${rows.map((row) => `<tr>${columns.map((c) => `<td>${escapeHtml(String(row?.[c.key] ?? ''))}</td>`).join('')}</tr>`).join('')}</tbody></table></div>`;
}

function hydrateConnectorIntoFigure(figure, canvas, payload, entry) {
  if (!canvas) return;
  const kind = String(payload?.kind || 'table');
  if (kind === 'html') {
    canvas.innerHTML = connectorResultHtml(payload);
    const frame = canvas.querySelector('[data-connector-html-frame]');
    if (frame) {
      frame.setAttribute('title', String(entry?.title || figure.dataset.connectorOperation || t('ui.drawerCommon.connectorHtmlTitle')));
      frame.srcdoc = String(payload.html || '');
    }
  } else {
    const html = connectorResultHtml(payload);
    canvas.innerHTML = html;
    const tableEl = canvas.querySelector('[data-connector-table]');
    if (tableEl && tableEl.id) {
      const columns = Array.isArray(payload?.columns) ? payload.columns : [];
      const rows = Array.isArray(payload?.rows) ? payload.rows : [];
      const data = rows.map((row) => {
        const out = {};
        columns.forEach((column, index) => {
          out[`c${index}`] = escapeHtml(String(row?.[column.key] ?? ''));
        });
        return out;
      });
      try {
        initDataTable(`#${tableEl.id}`, {
          columns: columns.map((column, index) => ({ field: `c${index}`, title: escapeHtml(String(column.label || column.key || '')), sortable: true })),
          data,
          pagination: data.length > 10,
          search: data.length > 5,
          entityLabel: t('ui.drawerCommon.rowsEntity'),
        });
      } catch (error) {
        canvas.innerHTML = connectorFallbackTableHtml(payload);
      }
    } else {
      canvas.innerHTML = connectorFallbackTableHtml(payload);
    }
    const meta = figure.querySelector('[data-connector-meta]');
    if (meta) {
      const count = rowsCount(payload);
      const truncatedNote = payload?.truncated ? t('ui.drawerCommon.truncatedSuffix') : '';
      const fetched = entry?.fetchedAt ? t('ui.drawerCommon.fetchedAtSuffix', { time: String(entry.fetchedAt).slice(0, 16).replace('T', ' ') }) : '';
      meta.textContent = t('ui.drawerCommon.connectorMeta', {
        mode: entry?.mode === 'live' ? t('ui.drawerCommon.liveData') : t('ui.drawerCommon.snapshot'),
        fetched,
        count,
        truncated: truncatedNote,
      });
    }
  }
  figure.dataset.connectorLoaded = '1';
}

function rowsCount(payload) {
  if (Array.isArray(payload?.rows)) return payload.rows.length;
  return 0;
}

export function renderMarkdownHtml(markdown) {
  const source = String(markdown || '');
  const lines = source.split(/\r?\n/);
  let html = '';
  let headings = [];
  let buffer = [];
  const flush = () => {
    if (buffer.length) {
      const text = buffer.join('\n');
      if (text.trim() !== '') {
        const rendered = renderDrawerMarkdown(text, { fileUrl: (id) => fileContentUrl(id) });
        html += rendered.html || '';
        if (Array.isArray(rendered.headings)) headings = headings.concat(rendered.headings);
      }
      buffer = [];
    }
  };
  let fenceChar = null;
  for (let lineIndex = 0; lineIndex < lines.length; lineIndex += 1) {
    const line = lines[lineIndex];
    const fenceMatch = line.trim().match(/^(`{3,}|~{3,})/);
    if (fenceMatch) {
      const char = fenceMatch[1][0];
      if (fenceChar === null) fenceChar = char;
      else if (fenceChar === char) fenceChar = null;
      buffer.push(line);
      continue;
    }
    if (fenceChar === null && /^[ \t]*:::connector(?:\b|\{)/.test(line)) {
      flush();
      const match = line.match(/^[ \t]*:::connector[ \t]*(\{[^\r\n]*\})[ \t]*$/);
      if (!match) {
        html += connectorErrorHtml(t('ui.drawerCommon.invalidConnectorBlock'));
        continue;
      }
      let config = null;
      try {
        config = JSON.parse(match[1]);
      } catch (error) {
        config = null;
      }
      if (!config || typeof config !== 'object' || Array.isArray(config)) {
        html += connectorErrorHtml(t('ui.drawerCommon.invalidConnectorConfigJson'));
        continue;
      }
      const connectorId = String(config.connector || '');
      if (!/^[A-Za-z0-9_.-]{1,100}$/.test(connectorId)) {
        html += connectorErrorHtml(t('ui.drawerCommon.connectorIdRequired'));
        continue;
      }
      const builtInShape = connectorId.startsWith('scope_crepe.');
      const operation = String(config.operation || (builtInShape ? 'items' : '')).trim();
      if (!/^[A-Za-z0-9_-]{1,60}$/.test(operation)) {
        html += connectorErrorHtml(t('ui.drawerCommon.operationIdRequired'));
        continue;
      }
      if (builtInShape && !['items', 'default'].includes(operation)) {
        html += connectorErrorHtml(t('ui.drawerCommon.builtinConnectorOperation'));
        continue;
      }
      if (config.mode != null && !['snapshot', 'live'].includes(String(config.mode))) {
        html += connectorErrorHtml(t('ui.drawerCommon.connectorModeInvalid'));
        continue;
      }
      const params = config.params && typeof config.params === 'object' && !Array.isArray(config.params) ? { ...config.params } : {};
      if (builtInShape) {
        Object.entries(config).forEach(([key, value]) => {
          if (['connector', 'operation', 'mode', 'title', 'params'].includes(key)) return;
          if (typeof value === 'string' || typeof value === 'number' || typeof value === 'boolean') params[key] = String(value);
        });
      }
      html += connectorFigureHtml({ ...config, operation, params }, lineIndex + 1);
      continue;
    }
    if (fenceChar === null && /^[ \t]*:::drawio(?:\b|\{)/.test(line)) {
      flush();
      const match = line.match(/^[ \t]*:::drawio[ \t]*(\{[^\r\n]*\})[ \t]*$/);
      if (!match) {
        html += drawioErrorHtml(t('ui.drawerCommon.invalidDrawioBlock'));
        continue;
      }
      let config = null;
      try {
        config = JSON.parse(match[1]);
      } catch (error) {
        config = null;
      }
      if (!config || typeof config !== 'object' || Array.isArray(config)) {
        html += drawioErrorHtml(t('ui.drawerCommon.invalidDrawioConfigJson'));
        continue;
      }
      const fileId = String(config.fileId || '').trim();
      if (!/^[A-Za-z0-9_]+$/.test(fileId)) {
        html += drawioErrorHtml(t('ui.drawerCommon.drawioFileIdRequired'));
        continue;
      }
      const caption = config.caption != null ? String(config.caption).trim() : '';
      let height = '';
      if (config.height != null && config.height !== '') {
        const numeric = Number(config.height);
        if (!Number.isFinite(numeric)) {
          html += drawioErrorHtml(t('ui.drawerCommon.drawioHeightNumber'));
          continue;
        }
        height = String(Math.max(80, Math.min(2000, Math.round(numeric))));
      }
      html += drawioFigureHtml(fileId, caption, height);
    } else {
      buffer.push(line);
    }
  }
  flush();
  return { html, headings };
}

export async function hydrateDrawioEmbeds(container) {
  if (!container) return;
  const figures = Array.from(container.querySelectorAll('[data-drawio-embed]'));
  await Promise.all(figures.map(async (figure) => {
    const fileId = figure.dataset.drawioFileId || '';
    const canvas = figure.querySelector('[data-drawio-canvas]');
    if (!fileId || !canvas) return;
    try {
      const diagram = await dataSource.getDrawerDiagram(fileId);
      const svg = String(diagram?.svg || '').trim();
      if (!svg.startsWith('<svg')) throw new Error(t('ui.drawerCommon.invalidDiagramPayload'));
      canvas.innerHTML = svg;
      const svgEl = canvas.querySelector('svg');
      if (svgEl) {
        svgEl.setAttribute('data-drawio-svg', fileId);
        if (figure.dataset.drawioHeight) {
          svgEl.style.maxHeight = `${figure.dataset.drawioHeight}px`;
          svgEl.style.width = 'auto';
          svgEl.style.maxWidth = '100%';
        }
      }
      if (Array.isArray(diagram?.warnings) && diagram.warnings.length && typeof diagram.warnings[0] === 'string') {
        const note = document.createElement('div');
        note.className = 'small text-body-secondary mt-1';
        note.dataset.drawioWarning = '1';
        note.textContent = diagram.warnings.join(' ');
        canvas.insertAdjacentElement('afterend', note);
      }
      figure.dataset.drawioLoaded = '1';
    } catch (error) {
      const raw = error?.message || t('ui.drawerCommon.diagramMissingOrInvalid');
      const prefix = t('ui.drawerCommon.drawioRenderFailedPrefix');
      const message = raw.toLowerCase().startsWith(prefix.toLowerCase()) ? raw : t('ui.drawerCommon.drawioRenderFailed', { message: raw });
      canvas.innerHTML = drawioErrorHtml(message);
      figure.dataset.drawioError = '1';
      const errorEl = canvas.querySelector('[data-drawio-embed-error]');
      if (errorEl) errorEl.setAttribute('data-drawio-error', fileId);
    }
  }));
}

export async function hydrateConnectorEmbeds(container, { nodeId = '', connectorSnapshots = [] } = {}) {
  if (!container) return;
  const figures = Array.from(container.querySelectorAll('[data-connector-embed]'));
  const snapshots = Array.isArray(connectorSnapshots) ? connectorSnapshots : [];
  await Promise.all(figures.map(async (figure) => {
    const canvas = figure.querySelector('[data-connector-canvas]');
    if (!canvas) return;
    let config;
    try {
      config = JSON.parse(figure.dataset.connectorConfig || '{}');
    } catch (error) {
      config = null;
    }
    if (!config || !config.connector || !config.operation) {
      canvas.innerHTML = connectorErrorHtml(t('ui.drawerCommon.invalidConnectorConfig'));
      figure.dataset.connectorError = '1';
      return;
    }
    try {
      let entry = null;
      if (config.mode === 'live') {
        entry = await dataSource.invokeDrawerConnector(nodeId, config.connector, {
          operation: config.operation,
          params: config.params || {},
          mode: 'live',
        });
      } else {
        entry = snapshots.find((row) => row && row.key === config.key) || null;
        if (!entry) throw new Error(t('ui.drawerCommon.snapshotUnavailable'));
      }
      const payload = entry?.payload || entry;
      if (!payload || typeof payload !== 'object') throw new Error(t('ui.drawerCommon.invalidConnectorResponse'));
      hydrateConnectorIntoFigure(figure, canvas, payload, entry);
    } catch (error) {
      const message = error?.message || t('ui.drawerCommon.unableToLoadConnector');
      canvas.innerHTML = connectorErrorHtml(message);
      figure.dataset.connectorError = '1';
      const errorEl = canvas.querySelector('[data-connector-embed-error]');
      if (errorEl) errorEl.setAttribute('data-connector-error', String(config.connector || ''));
    }
  }));
}

export * from './drawer-modals.js';
