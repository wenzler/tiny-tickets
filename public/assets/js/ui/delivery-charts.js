/**
 * Dependency-free SVG/CSS chart helpers for Scope Crepe delivery insights.
 * Every chart renders an accessible table fallback from the same data.
 */
import { t } from '../i18n/messages.js';
import { escapeHtml } from '../core/dom.js';

const WIDTH = 640;
const HEIGHT = 250;
const PAD = { left: 46, right: 16, top: 18, bottom: 34 };

function numberText(value, digits = 1) {
  const n = Number(value);
  if (!Number.isFinite(n)) return '';
  const rounded = Number.isInteger(n) ? String(n) : n.toFixed(digits).replace(/0+$/, '').replace(/\.$/, '');
  return rounded;
}

function niceMax(values) {
  let max = 0;
  for (const value of values) {
    if (value === null || value === undefined || value === '') continue;
    const n = Number(value);
    if (Number.isFinite(n) && n > max) max = n;
  }
  if (max <= 0) max = 1;
  const magnitude = 10 ** Math.floor(Math.log10(max));
  const scaled = max / magnitude;
  let step = 1;
  if (scaled <= 1) step = 1;
  else if (scaled <= 2) step = 2;
  else if (scaled <= 5) step = 5;
  else step = 10;
  return step * magnitude;
}

function xAt(index, count) {
  const plotW = WIDTH - PAD.left - PAD.right;
  if (count <= 1) return PAD.left + plotW / 2;
  return PAD.left + (index / (count - 1)) * plotW;
}

function yAt(value, max) {
  const plotH = HEIGHT - PAD.top - PAD.bottom;
  return PAD.top + plotH * (1 - (Number(value) / max));
}

function shortLabel(label) {
  const text = String(label || '');
  const m = text.match(/^(\d{4})-(\d{2})-(\d{2})/);
  if (!m) return text;
  return `${m[3]}/${m[2]}`;
}

function legendHtml(series) {
  return `<div class="tt-chart-legend">${series.map((s) => `<span class="tt-chart-legend-item"><span class="tt-chart-swatch tt-chart-swatch-${escapeHtml(s.color || 'primary')}${s.dashed ? ' is-dashed' : ''}" aria-hidden="true"></span>${escapeHtml(s.label || s.key)}</span>`).join('')}</div>`;
}

function tableFallbackHtml(columns, rows, caption) {
  return `<details class="tt-chart-table">
    <summary>${escapeHtml(t('ui.deliveryCharts.dataTable'))}</summary>
    <div class="table-responsive">
      <table class="table table-sm table-striped tt-table align-middle mb-0">
        <caption class="visually-hidden">${escapeHtml(caption || t('ui.deliveryCharts.chartData'))}</caption>
        <thead><tr>${columns.map((c) => `<th scope="col">${escapeHtml(c)}</th>`).join('')}</tr></thead>
        <tbody>${rows.map((row) => `<tr>${row.map((cell) => `<td>${escapeHtml(cell ?? '')}</td>`).join('')}</tr>`).join('')}</tbody>
      </table>
    </div>
  </details>`;
}

/**
 * Render a responsive line chart with optional markers and table fallback.
 */
export function lineChartHtml({
  chartId = 'chart',
  title = t('ui.deliveryCharts.lineTitle'),
  description = '',
  labels = [],
  series = [],
  markers = [],
  columns = [],
  rows = [],
  ySuffix = '',
  emptyMessage = '',
} = {}) {
  if (!labels.length || !series.length) {
    return `<div class="tt-chart tt-chart-empty" data-chart="${escapeHtml(chartId)}"><div class="small text-body-secondary">${escapeHtml(emptyMessage || t('ui.deliveryCharts.empty'))}</div></div>`;
  }
  const allValues = [];
  for (const s of series) {
    for (const value of (s.values || [])) allValues.push(value);
  }
  const max = niceMax(allValues);
  const plotH = HEIGHT - PAD.top - PAD.bottom;
  const gridLines = [0, 0.25, 0.5, 0.75, 1].map((fraction) => {
    const value = max * fraction;
    const y = PAD.top + plotH * (1 - fraction);
    return `<line class="tt-chart-grid" x1="${PAD.left}" y1="${y.toFixed(1)}" x2="${WIDTH - PAD.right}" y2="${y.toFixed(1)}"></line>
      <text class="tt-chart-axis" x="${PAD.left - 8}" y="${(y + 4).toFixed(1)}" text-anchor="end">${escapeHtml(numberText(value) + ySuffix)}</text>`;
  }).join('');

  const labelIndexes = new Set([0, labels.length - 1]);
  for (let i = 1; i < 4; i++) {
    labelIndexes.add(Math.round(((labels.length - 1) * i) / 4));
  }
  const sortedLabelIndexes = Array.from(labelIndexes).filter((i) => i >= 0 && i < labels.length).sort((a, b) => a - b);
  const xLabels = sortedLabelIndexes.map((idx) => `<text class="tt-chart-axis" x="${xAt(idx, labels.length).toFixed(1)}" y="${HEIGHT - 10}" text-anchor="${idx === 0 ? 'start' : idx === labels.length - 1 ? 'end' : 'middle'}">${escapeHtml(shortLabel(labels[idx]))}</text>`).join('');

  const markerLines = (markers || []).map((marker) => {
    const idx = Number(marker.index);
    if (!Number.isInteger(idx) || idx < 0 || idx >= labels.length) return '';
    const x = xAt(idx, labels.length);
    const tip = marker.label
      ? t('ui.deliveryCharts.scopeChangeWithLabel', { label: marker.label })
      : t('ui.deliveryCharts.scopeChange');
    return `<g class="tt-chart-marker" data-marker-index="${idx}"><line x1="${x.toFixed(1)}" y1="${PAD.top}" x2="${x.toFixed(1)}" y2="${HEIGHT - PAD.bottom}" stroke-dasharray="3 3"></line><circle cx="${x.toFixed(1)}" cy="${PAD.top + 5}" r="4"><title>${escapeHtml(`${shortLabel(labels[idx])} ${tip}`)}</title></circle></g>`;
  }).join('');

  const lines = series.map((s) => {
    const values = s.values || [];
    const color = escapeHtml(s.color || 'primary');
    const dash = s.dashed ? ' stroke-dasharray="6 4"' : '';
    const width = s.width || (s.dashed ? 2 : 2.5);
    const segments = [];
    let current = [];
    values.forEach((value, idx) => {
      if (value === null || value === undefined || value === '' || !Number.isFinite(Number(value))) {
        if (current.length > 1) segments.push(current);
        current = [];
        return;
      }
      current.push(`${xAt(idx, labels.length).toFixed(1)},${yAt(Number(value), max).toFixed(1)}`);
    });
    if (current.length > 1) segments.push(current);
    const polylines = segments.map((seg) => `<polyline class="tt-chart-line tt-chart-line-${color}" points="${seg.join(' ')}" fill="none" stroke-width="${width}"${dash}></polyline>`).join('');
    const dots = labels.length <= 32 ? values.map((value, idx) => {
      if (value === null || value === undefined || value === '' || !Number.isFinite(Number(value))) return '';
      return `<circle class="tt-chart-dot tt-chart-dot-${color}" cx="${xAt(idx, labels.length).toFixed(1)}" cy="${yAt(Number(value), max).toFixed(1)}" r="2.5"><title>${escapeHtml(t('ui.deliveryCharts.dotTitle', { series: s.label || s.key, value: `${numberText(value)}${ySuffix}`, label: labels[idx] }))}</title></circle>`;
    }).join('') : '';
    return `<g data-series="${escapeHtml(s.key || '')}">${polylines}${dots}</g>`;
  }).join('');

  const svg = `<svg class="tt-chart-svg" viewBox="0 0 ${WIDTH} ${HEIGHT}" role="img" aria-label="${escapeHtml(description || title)}" preserveAspectRatio="xMidYMid meet">
    <title>${escapeHtml(title)}</title>
    ${gridLines}
    ${markerLines}
    ${lines}
    ${xLabels}
  </svg>`;

  return `<figure class="tt-chart" data-chart="${escapeHtml(chartId)}">
    ${legendHtml(series)}
    ${svg}
    ${columns.length && rows.length ? tableFallbackHtml(columns, rows, title) : ''}
  </figure>`;
}

/**
 * Render a compact dependency-free SVG bar chart (for sprint velocity) plus
 * an accessible table fallback.
 */
export function barChartHtml({
  chartId = 'bars',
  title = t('ui.deliveryCharts.barTitle'),
  description = '',
  labels = [],
  values = [],
  seriesLabel = t('catalogue.fields.optionValue'),
  color = 'success',
  columns = [],
  rows = [],
  ySuffix = '',
  emptyMessage = '',
} = {}) {
  if (!labels.length) {
    return `<div class="tt-chart tt-chart-empty" data-chart="${escapeHtml(chartId)}"><div class="small text-body-secondary">${escapeHtml(emptyMessage || t('ui.deliveryCharts.empty'))}</div></div>`;
  }
  const max = niceMax(values);
  const plotW = WIDTH - PAD.left - PAD.right;
  const plotH = HEIGHT - PAD.top - PAD.bottom;
  const slot = plotW / labels.length;
  const barWidth = Math.max(12, Math.min(54, slot * 0.55));
  const gridLines = [0, 0.5, 1].map((fraction) => {
    const y = PAD.top + plotH * (1 - fraction);
    return `<line class="tt-chart-grid" x1="${PAD.left}" y1="${y.toFixed(1)}" x2="${WIDTH - PAD.right}" y2="${y.toFixed(1)}"></line>
      <text class="tt-chart-axis" x="${PAD.left - 8}" y="${(y + 4).toFixed(1)}" text-anchor="end">${escapeHtml(numberText(max * fraction) + ySuffix)}</text>`;
  }).join('');
  const bars = labels.map((label, idx) => {
    const value = Number(values[idx]) || 0;
    const x = PAD.left + slot * idx + (slot - barWidth) / 2;
    const height = Math.max(0, (value / max) * plotH);
    const y = PAD.top + plotH - height;
    return `<g data-bar-index="${idx}">
      <rect class="tt-chart-bar tt-chart-bar-${escapeHtml(color)}" x="${x.toFixed(1)}" y="${y.toFixed(1)}" width="${barWidth.toFixed(1)}" height="${height.toFixed(1)}" rx="3"><title>${escapeHtml(t('ui.deliveryCharts.barValueTitle', { label, value: `${numberText(value)}${ySuffix}` }))}</title></rect>
      <text class="tt-chart-axis" x="${(x + barWidth / 2).toFixed(1)}" y="${HEIGHT - 10}" text-anchor="middle">${escapeHtml(shortLabel(label))}</text>
    </g>`;
  }).join('');
  const svg = `<svg class="tt-chart-svg" viewBox="0 0 ${WIDTH} ${HEIGHT}" role="img" aria-label="${escapeHtml(description || title)}" preserveAspectRatio="xMidYMid meet">
    <title>${escapeHtml(title)}</title>
    ${gridLines}
    ${bars}
  </svg>`;
  return `<figure class="tt-chart" data-chart="${escapeHtml(chartId)}">
    ${legendHtml([{ key: 'bars', label: seriesLabel, color }])}
    ${svg}
    ${columns.length && rows.length ? tableFallbackHtml(columns, rows, title) : ''}
  </figure>`;
}
