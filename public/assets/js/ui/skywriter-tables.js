/**
 * Progressive Bootstrap Table enhancement for Skywriter collection tables.
 *
 * Skywriter pages render semantic HTML tables from data fetched through
 * dataSource. Tables that can grow large must be searchable, sortable and
 * paginated via bootstrap-table.com; this adapter converts the rendered
 * table markup in place before page events are bound, preserving row/table
 * data-* hooks, cell markup and action buttons.
 */
import { initDataTable } from './table.js';

let generatedId = 0;

function rowAttributesFrom(tr) {
  const attrs = {};
  for (const attr of Array.from(tr.attributes)) {
    if (attr.name === 'class') {
      if (attr.value) attrs.class = attr.value;
      continue;
    }
    if (attr.name.startsWith('data-')) attrs[attr.name] = attr.value;
  }
  return attrs;
}

function wrapCell(cell) {
  if (!cell) return '';
  const attrs = [];
  for (const attr of Array.from(cell.attributes)) {
    if (attr.name === 'class') {
      const classes = attr.value.split(/\s+/).filter((name) => name && name !== 'text-end' && !name.startsWith('tt-col-'));
      if (classes.length) {
        const value = classes.join(' ').replace(/&/g, '&amp;').replace(/"/g, '&quot;');
        attrs.push(`class="${value}"`);
      }
      continue;
    }
    if (attr.name.startsWith('data-') || ['title', 'aria-label', 'aria-hidden', 'role'].includes(attr.name)) {
      const value = String(attr.value).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;');
      attrs.push(`${attr.name}="${value}"`);
    }
  }
  const inner = cell.innerHTML;
  if (!attrs.length) return inner;
  return `<span ${attrs.join(' ')}>${inner}</span>`;
}

export function enhanceSkywriterTables(root = document) {
  if (!root || !window.jQuery) return;
  const tables = Array.from(root.querySelectorAll('table.tt-table'));
  for (const table of tables) {
    if (table.closest('.bootstrap-table')) continue;
    if (table.dataset.skywriterBootstrap === '1') continue;
    const headerCells = Array.from(table.querySelectorAll('thead tr:first-child > th, thead tr:first-child > td'));
    const rowElements = Array.from(table.querySelectorAll('tbody > tr'));
    if (!rowElements.length) continue;
    const cellRows = rowElements.map((tr) => Array.from(tr.children).filter((cell) => cell.tagName === 'TD' || cell.tagName === 'TH'));
    const maxCells = Math.max(headerCells.length, ...cellRows.map((cells) => cells.length));
    if (!maxCells) continue;
    const hasHeader = headerCells.length > 0;
    const columns = [];
    for (let index = 0; index < maxCells; index += 1) {
      const th = headerCells[index] || null;
      const title = th ? String(th.textContent || '').trim() : '';
      const alignRight = Boolean((th && th.classList.contains('text-end')) || cellRows.some((cells) => cells[index]?.classList.contains('text-end')));
      columns.push({
        field: `col${index}`,
        title,
        sortable: Boolean(title),
        ...(alignRight ? { align: 'right' } : {}),
        formatter: (value) => value,
      });
    }
    const data = cellRows.map((cells, index) => {
      const tr = rowElements[index];
      const row = {
        id: tr.getAttribute('data-id') || `row-${index}`,
        __rowAttributes: rowAttributesFrom(tr),
      };
      for (let indexCell = 0; indexCell < maxCells; indexCell += 1) {
        row[`col${indexCell}`] = wrapCell(cells[indexCell]);
      }
      return row;
    });
    if (!table.id) table.id = `skywriter-bootstrap-table-${++generatedId}`;
    const responsive = table.closest('.table-responsive');
    const body = table.closest('.tt-card-body');
    const card = table.closest('.tt-card');
    if (card) card.classList.add('tt-table-card');
    if (body && responsive && responsive.parentElement === body && body.children.length === 1) {
      responsive.replaceWith(table);
      body.classList.add('tt-card-body-flush');
    } else if (body && body.firstElementChild === table && body.children.length === 1) {
      body.classList.add('tt-card-body-flush');
    }
    table.dataset.skywriterBootstrap = '1';
    initDataTable(table, {
      columns,
      data,
      pageSize: 25,
      pageList: [10, 25, 50, 100],
      search: true,
      pagination: true,
      showHeader: hasHeader,
      rowAttributes: (row) => row.__rowAttributes || {},
    });
  }
}
