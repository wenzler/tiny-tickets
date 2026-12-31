/**
 * Shared release create/edit modal helpers. The release form stores the
 * go/no-go checklist as one line per check; lines prefixed with [x] are done.
 */
import { serviceDeskDataSource as dataSource } from './tiny-tickets/data.js';
import { t } from '../i18n/messages.js';
import { store } from '../core/store.js';
import { openFormModal } from './modal.js';

export function goNoGoToText(items = []) {
  return (Array.isArray(items) ? items : []).map((item) => {
    const notes = item && item.notes ? ` - ${item.notes}` : '';
    return `${item && item.done ? '[x]' : '[ ]'} ${item?.label || ''}${notes}`.trim();
  }).join('\n');
}

export function parseGoNoGoText(text = '') {
  return String(text || '')
    .split(/\r?\n/)
    .map((line) => line.trim())
    .filter(Boolean)
    .map((line) => {
      const match = line.match(/^\[([^\]]*)\]\s*(.*)$/);
      const marker = match ? match[1].trim().toLowerCase() : '';
      const done = marker === 'x' || marker === '*';
      let remainder = (match ? match[2] : line).trim();
      let notes = '';
      const parts = remainder.split(/\s+-\s+/);
      if (parts.length > 1) {
        remainder = parts.shift().trim();
        notes = parts.join(' - ').trim();
      }
      return { label: remainder, done, notes };
    });
}

export function releaseFormValues(release = {}) {
  return {
    name: release.name || '',
    version: release.version || '1.0',
    description: release.description || '',
    ownerId: release.ownerId || store.state.user?.id || '',
    supportGroupId: release.supportGroupId || '',
    plannedStart: release.plannedStart ? String(release.plannedStart).slice(0, 16) : '',
    plannedEnd: release.plannedEnd ? String(release.plannedEnd).slice(0, 16) : '',
    maintenanceWindowId: release.maintenanceWindowId || '',
    changeIds: Array.isArray(release.changeIds) ? [...release.changeIds] : [],
    goNoGo: goNoGoToText(release.goNoGo || []),
  };
}

export async function openReleaseEditor(release = null) {
  return openFormModal({
    title: release ? t('ui.releaseEditor.editTitle', { reference: release.reference, name: release.name }) : t('pages.releases.newRelease'),
    formName: 'release',
    size: 'modal-xl',
    values: releaseFormValues(release || {}),
    submitLabel: release ? t('ui.releaseEditor.saveSubmit') : t('ui.releaseEditor.createSubmit'),
    busyLabel: release ? t('ui.releaseEditor.saveBusy') : t('ui.releaseEditor.createBusy'),
    onSubmit: async (values) => {
      const payload = { ...values, goNoGo: parseGoNoGoText(values.goNoGo) };
      return release ? dataSource.updateRelease(release.id, payload) : dataSource.createRelease(payload);
    },
  });
}
