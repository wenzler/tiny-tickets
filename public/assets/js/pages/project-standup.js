/**
 * Live standup workspace: team members prepare private notes for the dated
 * standup, the team agrees a speaking order, and a shared-screen facilitator
 * panel shows the current speaker's notes with a pace timer. Other people's
 * notes are never rendered until that speaker's turn begins.
 */
import { dataSource } from '../data/index.js';
import { formatClock } from '../ui/formatters.js';
import { store } from '../core/store.js';
import { canOperation } from '../core/authorization.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal } from '../ui/modal.js';
import { escapeHtml, toast, badge } from '../core/dom.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import { projectHeaderHtml, formatDate, emptyBlock } from '../ui/project-widgets.js';
import { renderProjectSidebar } from '../ui/plugin-sidebar.js';
import { renderDecoration } from '../ui/decoration.js';
import { standupStatusBadge } from '../ui/decorators/projects.js';
import { renderFilterBar, renderAlert, renderChip, renderCardHead } from '../ui/components.js';
import { t } from '../i18n/messages.js';
import { catalogProjectStandupChecklist } from '../ui/catalog-labels.js';

function notesHtml(notes, { own = false } = {}) {
  if (!notes) return '';
  return `<dl class="tt-standup-lines mb-0">
    <div><dt>${escapeHtml(t('pages.projectStandup.yesterday'))}</dt><dd>${notes.yesterday ? escapeHtml(notes.yesterday) : `<span class="text-body-secondary">${escapeHtml(t('pages.projectStandup.nothingRecorded'))}</span>`}</dd></div>
    <div><dt>${escapeHtml(t('pages.projectStandup.today'))}</dt><dd>${notes.today ? escapeHtml(notes.today) : `<span class="text-body-secondary">${escapeHtml(t('pages.projectStandup.nothingRecorded'))}</span>`}</dd></div>
    <div><dt>${escapeHtml(t('pages.projectStandup.blockers'))}</dt><dd${notes.hasBlockers ? ' class="text-danger-emphasis"' : ''}>${notes.blockers ? escapeHtml(notes.blockers) : `<span class="text-body-secondary">${escapeHtml(t('pages.projectStandup.none'))}</span>`}</dd></div>
  </dl>`;
}

export async function renderProjectStandupPage(navCtx) {
  const id = navCtx.params.id;
  const queryDate = navCtx.query?.date || '';
  let data;
  try {
    data = await dataSource.getStandupBoard(id, queryDate ? { date: queryDate } : {});
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/projects', title: t('pages.projectStandup.unableLoad'), notFoundLabel: t('pages.projectStandup.notFoundProject'), backHref: '#/projects', backLabel: t('pages.projectStandup.backToProjects') });
    return;
  }
  if (!navCtx.isCurrent()) return;
  const project = data.project;
  const accessSource = project?.access && !data.access ? project : data;
  const standupFallback = { capabilityFallback: ['app:scope_crepe:projects.work', 'app:scope_crepe:projects.manage'] };
  const canPrepare = canOperation('standup', 'prepare', accessSource, standupFallback) && !project.archived;
  const canModerate = canOperation('standup', 'moderate', accessSource, standupFallback) && !project.archived;
  const canSetOrder = canOperation('standup', 'set_order', accessSource, standupFallback) && !project.archived;
  const checklist = catalogProjectStandupChecklist(data.checklist || []);
  const own = data.own || null;
  const session = data.session || {};
  const team = data.team || [];
  const order = session.speakingOrder || [];
  const orderIds = order.map((row) => row.userId);
  const suggested = (session.suggestedOrder || []).filter((uid) => !orderIds.includes(uid));
  const currentId = session.currentSpeakerId || null;
  const currentNotes = data.currentNotes || null;
  const currentRow = order.find((row) => row.isCurrent) || null;
  const nextRow = currentRow ? order.find((row) => row.position === currentRow.position + 1) || null : (order[0] || null);
  const timerSeconds = Number(session.timerSeconds) || 120;
  const today = new Date().toISOString().slice(0, 10);
  const date = data.date || queryDate || today;
  const remainingUsers = team.filter((member) => !orderIds.includes(member.id));

  const shell = renderShell({
    path: '/projects',
    title: t('pages.projectStandup.titleWithProject', { project: project.name }),
    subtitle: t('pages.projectStandup.subtitle'),
    actionsHtml: canPrepare ? `<button type="button" class="btn btn-primary" data-action="prepare-notes"><i class="bi bi-journal-text me-1" aria-hidden="true"></i>${escapeHtml(own ? t('pages.projectStandup.editPrepNotes') : t('pages.projectStandup.prepareNotes'))}</button>` : '',
    contentHtml: '',
  });

  const orderHtml = order.length ? order.map((row) => `<li class="tt-order-row${row.isCurrent ? ' is-current' : ''}${row.isSpoken ? ' is-spoken' : ''}" data-order-user="${escapeHtml(row.userId)}">
      <span class="tt-order-pos">${escapeHtml(String(row.position))}</span>
      <span class="min-w-0 flex-grow-1"><strong>${escapeHtml(row.name)}</strong> <span class="small text-body-secondary">${escapeHtml(row.prepared ? t('pages.projectStandup.preparedStatus') : t('pages.projectStandup.noNotesYet'))}${store.state.user?.id === row.userId ? escapeHtml(t('pages.projectStandup.youSuffix')) : ''}</span></span>
      <span class="d-flex flex-wrap gap-1">
        ${row.isCurrent ? badge(t('pages.projectStandup.speaking'), 'primary', 'bi-mic') : row.isSpoken ? badge(t('domain.workItem.status.done'), 'success', 'bi-check2') : ''}
        ${canSetOrder ? `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-order-up="${escapeHtml(row.userId)}" aria-label="${escapeHtml(t('pages.projectStandup.moveUpAria', { name: row.name }))}" title="${escapeHtml(t('catalogue.fields.moveUp'))}"${row.position === 1 ? ' disabled' : ''}><i class="bi bi-arrow-up" aria-hidden="true"></i></button>
        <button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-order-down="${escapeHtml(row.userId)}" aria-label="${escapeHtml(t('pages.projectStandup.moveDownAria', { name: row.name }))}" title="${escapeHtml(t('catalogue.fields.moveDown'))}"${row.position === order.length ? ' disabled' : ''}><i class="bi bi-arrow-down" aria-hidden="true"></i></button>
        <button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-order-remove="${escapeHtml(row.userId)}" aria-label="${escapeHtml(t('pages.projectStandup.removeFromOrderAria', { name: row.name }))}" title="${escapeHtml(t('pages.projectStandup.removeTitle'))}"><i class="bi bi-x-lg" aria-hidden="true"></i></button>` : ''}
      </span>
    </li>`).join('') : emptyBlock('bi-list-ol', t('pages.projectStandup.noOrderTitle'), canSetOrder ? t('pages.projectStandup.noOrderAdopt') : t('pages.projectStandup.noOrderTeam'));

  renderProjectSidebar(shell, project, 'standup', { sprint: navCtx.query?.sprintId ? { id: navCtx.query.sprintId, name: '' } : null });
  shell.contentEl.innerHTML = `${projectHeaderHtml(project, 'standup')}
    ${project.archived ? renderAlert({ tone: "secondary", icon: "bi-archive", contentHtml: escapeHtml(t('pages.projectStandup.archivedReadOnly')) }) : ''}
    ${renderFilterBar({ ariaLabel: t('pages.projectStandup.standupDateAria'), filtersHtml: `      <div class="tt-filter"><label for="standup-date">${escapeHtml(t('pages.projectStandup.standupDateLabel'))}</label><input class="form-control" type="date" id="standup-date" value="${escapeHtml(date)}"></div>
      <div class="tt-filter tt-filter-grow"><label>${escapeHtml(t('pages.projectStandup.preparationLabel'))}</label><div class="d-flex flex-wrap gap-2 pt-1">
        ${renderDecoration(standupStatusBadge(session.status))}
        ${badge(t('pages.projectStandup.preparedCount', { count: data.totalPrepared ?? team.filter((m) => m.prepared).length }), 'primary', 'bi-journal-check')}
        ${own ? badge(t('pages.projectStandup.ownNotesSaved'), 'success', 'bi-lock') : badge(t('pages.projectStandup.ownNotesNotPrepared'), 'secondary', 'bi-pencil')}
      </div></div>
    ` })}
    <div class="row g-4">
      <div class="col-xl-8">
        <section class="tt-card tt-standup-stage mb-4" aria-labelledby="standup-stage-title" data-standup-session>
          ${renderCardHead({ titleHtml: `<i class="bi bi-broadcast" aria-hidden="true"></i>${escapeHtml(t('pages.projectStandup.sharedScreenFacilitator'))}`, subtitleHtml: escapeHtml(t('pages.projectStandup.sharedScreenSubtitle')), actionsHtml: `<div class="d-flex flex-wrap gap-2 align-items-center">
              ${canModerate ? `<button type="button" class="btn btn-sm btn-primary" data-session-action="start"><i class="bi bi-play-fill me-1" aria-hidden="true"></i>${escapeHtml(session.status === 'planned' || !session.id ? t('pages.projectStandup.startSession') : t('pages.projectStandup.restartRound'))}</button>
              <button type="button" class="btn btn-sm btn-outline-secondary" data-session-action="previous"><i class="bi bi-skip-backward" aria-hidden="true"></i> ${escapeHtml(t('pages.i18n.prev'))}</button>
              <button type="button" class="btn btn-sm btn-success" data-session-action="advance"><i class="bi bi-skip-forward" aria-hidden="true"></i> ${escapeHtml(t('pages.projectStandup.nextSpeaker'))}</button>
              <button type="button" class="btn btn-sm btn-outline-secondary" data-session-action="close"><i class="bi bi-stop-fill" aria-hidden="true"></i> ${escapeHtml(t('pages.routing.close'))}</button>` : ''}
            </div>`, headingId: "standup-stage-title" })}
          <div class="tt-card-body">
            <div class="tt-standup-stage-grid">
              <div class="tt-standup-now">
                <div class="small text-body-secondary text-uppercase">${escapeHtml(t('pages.projectStandup.nowSpeaking'))}</div>
                <div class="tt-standup-speaker" data-current-speaker>${escapeHtml(currentRow?.name || session.currentSpeakerName || t('pages.projectStandup.waitingToStart'))}</div>
                <div class="small text-body-secondary">${nextRow ? escapeHtml(nextRow.isCurrent ? t('pages.projectStandup.upNextAfter', { name: nextRow.name }) : t('pages.projectStandup.upNext', { name: nextRow.name })) : escapeHtml(t('pages.projectStandup.noFurtherSpeakers'))}</div>
                ${canModerate && order.length ? `<div class="mt-2"><label class="form-label small mb-1" for="standup-jump-speaker">${escapeHtml(t('pages.projectStandup.jumpToSpeaker'))}</label><select class="form-select form-select-sm" id="standup-jump-speaker" data-jump-speaker><option value="">${escapeHtml(t('pages.projectStandup.selectSpeaker'))}</option>${order.map((row) => `<option value="${escapeHtml(row.userId)}"${row.isCurrent ? ' selected' : ''}>${escapeHtml(row.name)}</option>`).join('')}</select></div>` : ''}
              </div>
              <div class="tt-standup-timer-box">
                <div class="tt-standup-timer" data-standup-timer aria-live="polite">${formatClock(timerSeconds)}</div>
                <div class="d-flex flex-wrap gap-2 justify-content-center mt-2">
                  <button type="button" class="btn btn-sm btn-outline-primary" data-timer-toggle><i class="bi bi-play-fill me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectStandup.startTimer'))}</button>
                  <button type="button" class="btn btn-sm btn-outline-secondary" data-timer-reset><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>${escapeHtml(t('pages.projectStandup.reset'))}</button>
                </div>
                ${canModerate ? `<div class="input-group input-group-sm mt-2 mt-0 tt-max-w-190" ><span class="input-group-text">${escapeHtml(t('pages.projectStandup.seconds'))}</span><input class="form-control" type="number" min="15" max="3600" step="15" value="${escapeHtml(String(timerSeconds))}" data-timer-seconds aria-label="${escapeHtml(t('pages.projectStandup.speakerTimerSecondsAria'))}"></div>` : ''}
              </div>
            </div>
            <div class="tt-standup-focus mt-3" data-current-notes>
              ${currentId ? (currentNotes ? `<div class="d-flex align-items-center justify-content-between gap-2 mb-2"><strong><i class="bi bi-mic me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectStandup.speakingNotesTitle', { name: currentNotes.userName }))}</strong>${currentNotes.hasBlockers ? badge(t('pages.projectStandup.blocker'), 'danger', 'bi-exclamation-octagon') : badge(t('pages.projectStandup.onTrack'), 'success', 'bi-check-circle')}</div>${notesHtml(currentNotes)}` : `<div class="small text-body-secondary">${escapeHtml(t('pages.projectStandup.speakerNoNotes', { name: currentRow?.name || t('pages.projectStandup.thisSpeaker') }))}</div>`) : `<div class="small text-body-secondary">${escapeHtml(t('pages.projectStandup.startSessionPrompt'))}</div>`}
            </div>
          </div>
        </section>

        <div class="row g-4">
          <div class="col-lg-6">
            <section class="tt-card h-100" aria-labelledby="standup-order-title">
              ${renderCardHead({ titleHtml: `<i class="bi bi-list-ol" aria-hidden="true"></i>${escapeHtml(t('pages.projectStandup.speakOrder'))} ${renderChip({ contentHtml: `${escapeHtml(String(order.length))}` })}`, subtitleHtml: escapeHtml(t('pages.projectStandup.speakOrderSubtitle')), headingId: "standup-order-title" })}
              <div class="tt-card-body">
                <ol class="tt-order-list" data-order-list>${orderHtml}</ol>
                ${canSetOrder ? `<div class="d-flex flex-wrap gap-2 mt-3">
                  ${order.length === 0 && suggested.length ? `<button type="button" class="btn btn-sm btn-primary" data-adopt-order><i class="bi bi-magic me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectStandup.adoptSuggestedOrder'))}</button>` : ''}
                  ${remainingUsers.length ? `<select class="form-select form-select-sm" data-add-speaker aria-label="${escapeHtml(t('pages.projectStandup.addSpeakerToOrderAria'))}"><option value="">${escapeHtml(t('pages.projectStandup.addSpeakerPlaceholder'))}</option>${remainingUsers.map((m) => `<option value="${escapeHtml(m.id)}">${escapeHtml(m.name)}</option>`).join('')}</select>` : ''}
                </div>` : ''}
              </div>
            </section>
          </div>
          <div class="col-lg-6">
            <section class="tt-card h-100" aria-labelledby="standup-team-title">
              ${renderCardHead({ titleHtml: `<i class="bi bi-people" aria-hidden="true"></i>${escapeHtml(t('pages.projectStandup.teamPreparationTitle'))}`, subtitleHtml: escapeHtml(t('pages.projectStandup.teamPreparationSubtitle')), headingId: "standup-team-title" })}
              <div class="tt-card-body">
                ${team.length ? `<div class="tt-team-status">${team.map((member) => `<div class="tt-team-row${member.isCurrent ? ' is-current' : ''}"><span><strong>${escapeHtml(member.name)}</strong>${member.isMember ? ` ${renderChip({ contentHtml: escapeHtml(t('pages.projectStandup.teamChip')) })}` : ''}${store.state.user?.id === member.id ? ` ${renderChip({ contentHtml: escapeHtml(t('pages.projectStandup.youChip')) })}` : ''}</span><span class="d-flex gap-1">${member.isCurrent ? badge(t('pages.projectStandup.speaking'), 'primary', 'bi-mic') : member.isSpoken ? badge(t('pages.projectStandup.spoken'), 'success', 'bi-check2') : ''}${member.prepared ? badge(t('domain.saleSail.offerStatus.prepared'), 'success', 'bi-check2-circle') : badge(t('pages.projectStandup.notPreparedBadge'), 'secondary', 'bi-hourglass')}</span></div>`).join('')}</div>` : `<span class="small text-body-secondary">${escapeHtml(t('pages.projectStandup.noActiveTeam'))}</span>`}
              </div>
            </section>
          </div>
        </div>
      </div>
      <div class="col-xl-4">
        <section class="tt-card mb-4" aria-labelledby="standup-own-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-lock" aria-hidden="true"></i>${escapeHtml(t('pages.projectStandup.myPrivatePrepNotes'))}`, subtitleHtml: escapeHtml(t('pages.projectStandup.privateNotesSubtitle')), actionsHtml: `${canPrepare ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-action="prepare-notes"><i class="bi bi-pencil me-1" aria-hidden="true"></i>${escapeHtml(own ? t('pages.releases.edit') : t('pages.projectStandup.prepare'))}</button>` : ''}`, headingId: "standup-own-title" })}
          <div class="tt-card-body">${own ? notesHtml(own, { own: true }) : `<span class="small text-body-secondary">${escapeHtml(t('pages.projectStandup.noNotesPrepared'))}</span>`}</div>
        </section>
        <section class="tt-card mb-4" aria-labelledby="standup-checklist">
          ${renderCardHead({ titleHtml: `<i class="bi bi-list-check" aria-hidden="true"></i>${escapeHtml(t('pages.projectStandup.standupChecklistTitle'))}`, subtitleHtml: escapeHtml(t('pages.projectStandup.standupChecklistSubtitle')), headingId: "standup-checklist" })}
          <div class="tt-card-body"><ol class="tt-standup-checklist small ps-3 mb-0">${checklist.map((item) => `<li><strong>${escapeHtml(item.label || item.id)}</strong>${item.placeholder ? `<span class="d-block text-body-secondary">${escapeHtml(item.placeholder)}</span>` : ''}</li>`).join('') || `<li>${escapeHtml(t('pages.projectStandup.yesterday'))} - ${escapeHtml(t('pages.projectStandup.today'))} - ${escapeHtml(t('pages.projectStandup.blockers'))}</li>`}</ol></div>
        </section>
        <section class="tt-card" aria-labelledby="standup-recent">
          ${renderCardHead({ titleHtml: `<i class="bi bi-clock-history" aria-hidden="true"></i>${escapeHtml(t('pages.projectStandup.myRecentPrep'))}`, headingId: "standup-recent" })}
          <div class="tt-card-body">
            ${(data.recent || []).length ? (data.recent || []).map((r) => `<div class="d-flex justify-content-between gap-2 py-2 border-bottom small"><span><strong>${escapeHtml(r.userName)}</strong> - ${escapeHtml(formatDate(r.date))}</span>${r.hasBlockers ? badge(t('pages.projectStandup.blocker'), 'danger', 'bi-exclamation-triangle') : badge(t('pages.projectStandup.clear'), 'success', 'bi-check')}</div>`).join('') : `<span class="small text-body-secondary">${escapeHtml(t('pages.projectStandup.noRecentPrep'))}</span>`}
          </div>
        </section>
      </div>
    </div>`;

  let timerId = null;
  let remaining = timerSeconds;
  const timerEl = shell.contentEl.querySelector('[data-standup-timer]');
  const toggleBtn = shell.contentEl.querySelector('[data-timer-toggle]');
  const renderTimer = () => { if (timerEl) timerEl.textContent = formatClock(remaining); };
  const stopTimer = () => {
    if (timerId) window.clearInterval(timerId);
    timerId = null;
    if (toggleBtn) toggleBtn.innerHTML = `<i class="bi bi-play-fill me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectStandup.startTimer'))}`;
  };
  const startTimer = () => {
    if (timerId) return;
    if (toggleBtn) toggleBtn.innerHTML = `<i class="bi bi-pause-fill me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectStandup.pauseTimer'))}`;
    timerId = window.setInterval(() => {
      remaining = Math.max(0, remaining - 1);
      renderTimer();
      if (remaining === 0) stopTimer();
    }, 1000);
  };
  renderTimer();

  const reloadPage = async (nextDate = null) => {
    stopTimer();
    if (nextDate && nextDate !== date) {
      const query = { ...(navCtx.query || {}), date: nextDate };
      window.history.replaceState(null, '', `${window.location.pathname}${window.location.search}#/projects/${encodeURIComponent(project.id)}/standup?date=${encodeURIComponent(nextDate)}`);
      await renderProjectStandupPage({ ...navCtx, query });
      return;
    }
    await renderProjectStandupPage(navCtx);
  };

  const saveOrder = async (nextOrder) => {
    try {
      await dataSource.setStandupOrder(project.id, { date, speakingOrder: nextOrder, timerSeconds });
      toast(t('pages.projectStandup.orderSavedToast'), { type: 'success', title: t('pages.projectStandup.standupOrderTitle') });
      await reloadPage();
    } catch (error) { toast(error.message || t('pages.projectStandup.saveOrderFailed'), { type: 'danger', title: t('pages.projectStandup.orderFailedTitle') }); }
  };

  shell.contentEl.addEventListener('change', async (event) => {
    if (event.target.id === 'standup-date') {
      const value = event.target.value;
      window.location.hash = `#/projects/${encodeURIComponent(project.id)}/standup${value ? `?date=${encodeURIComponent(value)}` : ''}`;
      window.dispatchEvent(new (window.HashChangeEvent || window.Event)('hashchange'));
      return;
    }
    if (event.target.matches('[data-add-speaker]')) {
      const userId = event.target.value;
      if (!userId) return;
      await saveOrder([...orderIds, userId]);
      return;
    }
    if (event.target.matches('[data-jump-speaker]')) {
      const userId = event.target.value;
      if (!userId) return;
      try {
        await dataSource.standupSession(project.id, { date, action: 'select', userId });
        await reloadPage();
      } catch (error) { toast(error.message || t('pages.projectStandup.changeSpeakerFailed'), { type: 'danger' }); }
      return;
    }
    if (event.target.matches('[data-timer-seconds]')) {
      const seconds = Number(event.target.value);
      try {
        await dataSource.standupSession(project.id, { date, action: 'settings', timerSeconds: seconds });
        remaining = seconds;
        renderTimer();
        toast(t('pages.projectStandup.timerUpdatedToast'), { type: 'success' });
      } catch (error) { toast(error.message || t('pages.projectStandup.saveTimerFailed'), { type: 'danger' }); }
    }
  });

  shell.contentEl.addEventListener('click', async (event) => {
    if (event.target.closest('[data-timer-toggle]')) {
      if (timerId) stopTimer(); else startTimer();
      return;
    }
    if (event.target.closest('[data-timer-reset]')) {
      stopTimer();
      remaining = timerSeconds;
      renderTimer();
      return;
    }
    if (event.target.closest('[data-adopt-order]')) {
      const nextOrder = [...orderIds, ...suggested, ...team.filter((m) => !orderIds.includes(m.id) && !suggested.includes(m.id)).map((m) => m.id)];
      if (nextOrder.length) await saveOrder(nextOrder);
      return;
    }
    const up = event.target.closest('[data-order-up]');
    if (up) {
      const uid = up.dataset.orderUp;
      const idx = orderIds.indexOf(uid);
      if (idx > 0) { const next = [...orderIds]; [next[idx - 1], next[idx]] = [next[idx], next[idx - 1]]; await saveOrder(next); }
      return;
    }
    const down = event.target.closest('[data-order-down]');
    if (down) {
      const uid = down.dataset.orderDown;
      const idx = orderIds.indexOf(uid);
      if (idx >= 0 && idx < orderIds.length - 1) { const next = [...orderIds]; [next[idx], next[idx + 1]] = [next[idx + 1], next[idx]]; await saveOrder(next); }
      return;
    }
    const remove = event.target.closest('[data-order-remove]');
    if (remove) {
      const uid = remove.dataset.orderRemove;
      await saveOrder(orderIds.filter((v) => v !== uid));
      return;
    }
    const sessionBtn = event.target.closest('[data-session-action]');
    if (sessionBtn) {
      const action = sessionBtn.dataset.sessionAction;
      try {
        await dataSource.standupSession(project.id, { date, action });
        await reloadPage();
      } catch (error) { toast(error.message || t('pages.projectStandup.sessionUpdateFailed'), { type: 'danger', title: t('pages.projectStandup.standupSessionTitle') }); }
    }
  });

  shell.app.addEventListener('click', async (event) => {
    if (!event.target.closest('[data-action="prepare-notes"]')) return;
    try {
      const values = {
        date: own?.date || date,
        yesterday: own?.yesterday || '',
        today: own?.today || '',
        blockers: own?.blockers || '',
      };
      const saved = await openFormModal({
        title: own ? t('pages.projectStandup.editPrivateNotesTitle') : t('pages.projectStandup.preparePrivateNotesTitle'),
        formName: 'standup',
        values,
        submitLabel: t('pages.projectStandup.savePrivateNotesSubmit'),
        onSubmit: (payload) => dataSource.saveStandup(project.id, { ...payload, date: payload.date || date }),
      });
      if (saved) {
        toast(t('pages.projectStandup.privateNotesSavedToast'), { type: 'success', title: t('pages.projectStandup.standupPreparedTitle') });
        await reloadPage(saved.date || values.date);
      }
    } catch (error) { toast(error.message || t('pages.projectStandup.saveNotesFailed'), { type: 'danger', title: t('pages.projectStandup.standupFailedTitle') }); }
  });
}
