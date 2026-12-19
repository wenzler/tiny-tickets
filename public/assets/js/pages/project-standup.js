/**
 * Live standup workspace: team members prepare private notes for the dated
 * standup, the team agrees a speaking order, and a shared-screen facilitator
 * panel shows the current speaker's notes with a pace timer. Other people's
 * notes are never rendered until that speaker's turn begins.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal } from '../ui/modal.js';
import { escapeHtml, toast, badge } from '../core/dom.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import { projectHeaderHtml, formatDate, emptyBlock } from '../ui/project-widgets.js';
import { renderProjectSidebar } from '../ui/plugin-sidebar.js';

function formatClock(seconds) {
  const s = Math.max(0, Math.round(Number(seconds) || 0));
  return `${String(Math.floor(s / 60)).padStart(2, '0')}:${String(s % 60).padStart(2, '0')}`;
}

function notesHtml(notes, { own = false } = {}) {
  if (!notes) return '';
  return `<dl class="tt-standup-lines mb-0">
    <div><dt>Yesterday</dt><dd>${notes.yesterday ? escapeHtml(notes.yesterday) : '<span class="text-body-secondary">Nothing recorded</span>'}</dd></div>
    <div><dt>Today</dt><dd>${notes.today ? escapeHtml(notes.today) : '<span class="text-body-secondary">Nothing recorded</span>'}</dd></div>
    <div><dt>Blockers</dt><dd${notes.hasBlockers ? ' class="text-danger-emphasis"' : ''}>${notes.blockers ? escapeHtml(notes.blockers) : '<span class="text-body-secondary">None</span>'}</dd></div>
  </dl>`;
}

function statusBadge(status) {
  const map = {
    planned: ['Planned', 'secondary', 'bi-hourglass'],
    active: ['In progress', 'primary', 'bi-broadcast'],
    completed: ['Round complete', 'success', 'bi-check2-circle'],
    closed: ['Closed', 'secondary', 'bi-lock'],
  };
  const [label, color, icon] = map[status] || map.planned;
  return badge(label, color, icon);
}

export async function renderProjectStandupPage(navCtx) {
  const id = navCtx.params.id;
  const queryDate = navCtx.query?.date || '';
  let data;
  try {
    data = await dataSource.getStandupBoard(id, queryDate ? { date: queryDate } : {});
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/projects', title: 'Unable to load standup', notFoundLabel: 'Project', backHref: '#/projects', backLabel: 'Back to projects' });
    return;
  }
  if (!navCtx.isCurrent()) return;
  const project = data.project;
  const perms = data.permissions || {};
  const canPrepare = Boolean(perms.canPrepare);
  const canModerate = Boolean(perms.canModerate);
  const canSetOrder = Boolean(perms.canSetOrder);
  const checklist = data.checklist || [];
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
    title: `${project.name} daily standup`,
    subtitle: 'Prepare privately, agree the speaking order and run a focused live round.',
    actionsHtml: canPrepare ? `<button type="button" class="btn btn-primary" data-action="prepare-notes"><i class="bi bi-journal-text me-1" aria-hidden="true"></i>${own ? 'Edit my prep notes' : 'Prepare my notes'}</button>` : '',
    contentHtml: '',
  });

  const orderHtml = order.length ? order.map((row) => `<li class="tt-order-row${row.isCurrent ? ' is-current' : ''}${row.isSpoken ? ' is-spoken' : ''}" data-order-user="${escapeHtml(row.userId)}">
      <span class="tt-order-pos">${escapeHtml(String(row.position))}</span>
      <span class="min-w-0 flex-grow-1"><strong>${escapeHtml(row.name)}</strong> <span class="small text-body-secondary">${row.prepared ? 'prepared' : 'no notes yet'}${store.state.user?.id === row.userId ? ' · you' : ''}</span></span>
      <span class="d-flex flex-wrap gap-1">
        ${row.isCurrent ? badge('Speaking', 'primary', 'bi-mic') : row.isSpoken ? badge('Done', 'success', 'bi-check2') : ''}
        ${canSetOrder ? `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-order-up="${escapeHtml(row.userId)}" aria-label="Move ${escapeHtml(row.name)} up" title="Move up"${row.position === 1 ? ' disabled' : ''}><i class="bi bi-arrow-up" aria-hidden="true"></i></button>
        <button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-order-down="${escapeHtml(row.userId)}" aria-label="Move ${escapeHtml(row.name)} down" title="Move down"${row.position === order.length ? ' disabled' : ''}><i class="bi bi-arrow-down" aria-hidden="true"></i></button>
        <button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-order-remove="${escapeHtml(row.userId)}" aria-label="Remove ${escapeHtml(row.name)} from the order" title="Remove"><i class="bi bi-x-lg" aria-hidden="true"></i></button>` : ''}
      </span>
    </li>`).join('') : emptyBlock('bi-list-ol', 'No speaking order yet', canSetOrder ? 'Adopt the suggested team order or add speakers.' : 'The team has not agreed an order yet.');

  renderProjectSidebar(shell, project, 'standup', { sprint: navCtx.query?.sprintId ? { id: navCtx.query.sprintId, name: '' } : null });
  shell.contentEl.innerHTML = `${projectHeaderHtml(project, 'standup')}
    ${project.archived ? '<div class="alert alert-secondary" role="note"><i class="bi bi-archive me-1" aria-hidden="true"></i>Archived projects are read-only.</div>' : ''}
    <div class="tt-filter-bar" role="search" aria-label="Standup date">
      <div class="tt-filter"><label for="standup-date">Standup date</label><input class="form-control" type="date" id="standup-date" value="${escapeHtml(date)}"></div>
      <div class="tt-filter tt-filter-grow"><label>Preparation</label><div class="d-flex flex-wrap gap-2 pt-1">
        ${statusBadge(session.status)}
        ${badge(`${data.totalPrepared ?? team.filter((m) => m.prepared).length} prepared`, 'primary', 'bi-journal-check')}
        ${own ? badge('Your private notes are saved', 'success', 'bi-lock') : badge('You have not prepared notes yet', 'secondary', 'bi-pencil')}
      </div></div>
    </div>
    <div class="row g-4">
      <div class="col-xl-8">
        <section class="tt-card tt-standup-stage mb-4" aria-labelledby="standup-stage-title" data-standup-session>
          <div class="tt-card-head">
            <div>
              <h2 class="tt-card-title" id="standup-stage-title"><i class="bi bi-broadcast" aria-hidden="true"></i>Shared-screen facilitator</h2>
              <p class="tt-card-subtitle">Only the current speaker's notes appear here. Notes stay private until their turn starts.</p>
            </div>
            <div class="d-flex flex-wrap gap-2 align-items-center">
              ${canModerate ? `<button type="button" class="btn btn-sm btn-primary" data-session-action="start"><i class="bi bi-play-fill me-1" aria-hidden="true"></i>${session.status === 'planned' || !session.id ? 'Start session' : 'Restart round'}</button>
              <button type="button" class="btn btn-sm btn-outline-secondary" data-session-action="previous"><i class="bi bi-skip-backward" aria-hidden="true"></i> Previous</button>
              <button type="button" class="btn btn-sm btn-success" data-session-action="advance"><i class="bi bi-skip-forward" aria-hidden="true"></i> Next speaker</button>
              <button type="button" class="btn btn-sm btn-outline-secondary" data-session-action="close"><i class="bi bi-stop-fill" aria-hidden="true"></i> Close</button>` : ''}
            </div>
          </div>
          <div class="tt-card-body">
            <div class="tt-standup-stage-grid">
              <div class="tt-standup-now">
                <div class="small text-body-secondary text-uppercase">Now speaking</div>
                <div class="tt-standup-speaker" data-current-speaker>${escapeHtml(currentRow?.name || session.currentSpeakerName || 'Waiting to start')}</div>
                <div class="small text-body-secondary">${nextRow ? `Up next: ${escapeHtml(nextRow.name)}${nextRow.isCurrent ? ' (after this turn)' : ''}` : 'No further speakers queued'}</div>
                ${canModerate && order.length ? `<div class="mt-2"><label class="form-label small mb-1" for="standup-jump-speaker">Jump to speaker</label><select class="form-select form-select-sm" id="standup-jump-speaker" data-jump-speaker><option value="">Select speaker…</option>${order.map((row) => `<option value="${escapeHtml(row.userId)}"${row.isCurrent ? ' selected' : ''}>${escapeHtml(row.name)}</option>`).join('')}</select></div>` : ''}
              </div>
              <div class="tt-standup-timer-box">
                <div class="tt-standup-timer" data-standup-timer aria-live="polite">${formatClock(timerSeconds)}</div>
                <div class="d-flex flex-wrap gap-2 justify-content-center mt-2">
                  <button type="button" class="btn btn-sm btn-outline-primary" data-timer-toggle><i class="bi bi-play-fill me-1" aria-hidden="true"></i>Start timer</button>
                  <button type="button" class="btn btn-sm btn-outline-secondary" data-timer-reset><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>Reset</button>
                </div>
                ${canModerate ? `<div class="input-group input-group-sm mt-2 mt-0" style="max-width:190px;margin:auto"><span class="input-group-text">Seconds</span><input class="form-control" type="number" min="15" max="3600" step="15" value="${escapeHtml(String(timerSeconds))}" data-timer-seconds aria-label="Speaker timer seconds"></div>` : ''}
              </div>
            </div>
            <div class="tt-standup-focus mt-3" data-current-notes>
              ${currentId ? (currentNotes ? `<div class="d-flex align-items-center justify-content-between gap-2 mb-2"><strong><i class="bi bi-mic me-1" aria-hidden="true"></i>${escapeHtml(currentNotes.userName)}'s speaking notes</strong>${currentNotes.hasBlockers ? badge('Blocker', 'danger', 'bi-exclamation-octagon') : badge('On track', 'success', 'bi-check-circle')}</div>${notesHtml(currentNotes)}` : `<div class="small text-body-secondary">${escapeHtml(currentRow?.name || 'This speaker')} has not prepared notes for this standup yet.</div>`) : '<div class="small text-body-secondary">Start the session to bring the first speaker\'s notes onto the shared screen. Every other speaker\'s notes remain private.</div>'}
            </div>
          </div>
        </section>

        <div class="row g-4">
          <div class="col-lg-6">
            <section class="tt-card h-100" aria-labelledby="standup-order-title">
              <div class="tt-card-head"><div><h2 class="tt-card-title" id="standup-order-title"><i class="bi bi-list-ol" aria-hidden="true"></i>Speak order <span class="tt-chip">${escapeHtml(String(order.length))}</span></h2><p class="tt-card-subtitle">Team-decided order; anyone in the team can adjust it.</p></div></div>
              <div class="tt-card-body">
                <ol class="tt-order-list" data-order-list>${orderHtml}</ol>
                ${canSetOrder ? `<div class="d-flex flex-wrap gap-2 mt-3">
                  ${order.length === 0 && suggested.length ? '<button type="button" class="btn btn-sm btn-primary" data-adopt-order><i class="bi bi-magic me-1" aria-hidden="true"></i>Adopt suggested order</button>' : ''}
                  ${remainingUsers.length ? `<select class="form-select form-select-sm" data-add-speaker aria-label="Add speaker to order"><option value="">Add speaker…</option>${remainingUsers.map((m) => `<option value="${escapeHtml(m.id)}">${escapeHtml(m.name)}</option>`).join('')}</select>` : ''}
                </div>` : ''}
              </div>
            </section>
          </div>
          <div class="col-lg-6">
            <section class="tt-card h-100" aria-labelledby="standup-team-title">
              <div class="tt-card-head"><div><h2 class="tt-card-title" id="standup-team-title"><i class="bi bi-people" aria-hidden="true"></i>Team preparation</h2><p class="tt-card-subtitle">Notes are private; this only shows who is ready.</p></div></div>
              <div class="tt-card-body">
                ${team.length ? `<div class="tt-team-status">${team.map((member) => `<div class="tt-team-row${member.isCurrent ? ' is-current' : ''}"><span><strong>${escapeHtml(member.name)}</strong>${member.isMember ? ' <span class="tt-chip">Team</span>' : ''}${store.state.user?.id === member.id ? ' <span class="tt-chip">You</span>' : ''}</span><span class="d-flex gap-1">${member.isCurrent ? badge('Speaking', 'primary', 'bi-mic') : member.isSpoken ? badge('Spoken', 'success', 'bi-check2') : ''}${member.prepared ? badge('Prepared', 'success', 'bi-check2-circle') : badge('Not prepared', 'secondary', 'bi-hourglass')}</span></div>`).join('')}</div>` : '<span class="small text-body-secondary">No active team members.</span>'}
              </div>
            </section>
          </div>
        </div>
      </div>
      <div class="col-xl-4">
        <section class="tt-card mb-4" aria-labelledby="standup-own-title">
          <div class="tt-card-head">
            <div><h2 class="tt-card-title" id="standup-own-title"><i class="bi bi-lock" aria-hidden="true"></i>My private prep notes</h2><p class="tt-card-subtitle">Only visible to you until you start speaking.</p></div>
            ${canPrepare ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-action="prepare-notes"><i class="bi bi-pencil me-1" aria-hidden="true"></i>${own ? 'Edit' : 'Prepare'}</button>` : ''}
          </div>
          <div class="tt-card-body">${own ? notesHtml(own, { own: true }) : '<span class="small text-body-secondary">No notes prepared for this date yet. Prepare what you completed, what you will do today and any blockers.</span>'}</div>
        </section>
        <section class="tt-card mb-4" aria-labelledby="standup-checklist">
          <div class="tt-card-head"><div><h2 class="tt-card-title" id="standup-checklist"><i class="bi bi-list-check" aria-hidden="true"></i>Standup checklist</h2><p class="tt-card-subtitle">Keep the round short and focused.</p></div></div>
          <div class="tt-card-body"><ol class="tt-standup-checklist small ps-3 mb-0">${checklist.map((item) => `<li><strong>${escapeHtml(item.label || item.id)}</strong>${item.placeholder ? `<span class="d-block text-body-secondary">${escapeHtml(item.placeholder)}</span>` : ''}</li>`).join('') || '<li>Yesterday · Today · Blockers</li>'}</ol></div>
        </section>
        <section class="tt-card" aria-labelledby="standup-recent">
          <div class="tt-card-head"><h2 class="tt-card-title" id="standup-recent"><i class="bi bi-clock-history" aria-hidden="true"></i>My recent prep</h2></div>
          <div class="tt-card-body">
            ${(data.recent || []).length ? (data.recent || []).map((r) => `<div class="d-flex justify-content-between gap-2 py-2 border-bottom small"><span><strong>${escapeHtml(r.userName)}</strong> · ${escapeHtml(formatDate(r.date))}</span>${r.hasBlockers ? badge('Blocker', 'danger', 'bi-exclamation-triangle') : badge('Clear', 'success', 'bi-check')}</div>`).join('') : '<span class="small text-body-secondary">No recent preparation notes.</span>'}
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
    if (toggleBtn) toggleBtn.innerHTML = '<i class="bi bi-play-fill me-1" aria-hidden="true"></i>Start timer';
  };
  const startTimer = () => {
    if (timerId) return;
    if (toggleBtn) toggleBtn.innerHTML = '<i class="bi bi-pause-fill me-1" aria-hidden="true"></i>Pause timer';
    timerId = window.setInterval(() => {
      remaining = Math.max(0, remaining - 1);
      renderTimer();
      if (remaining === 0) stopTimer();
    }, 1000);
  };
  renderTimer();

  const saveOrder = async (nextOrder) => {
    try {
      await dataSource.setStandupOrder(project.id, { date, speakingOrder: nextOrder, timerSeconds });
      toast('Speaking order saved.', { type: 'success', title: 'Standup order' });
      location.reload();
    } catch (error) { toast(error.message || 'Unable to save speaking order.', { type: 'danger', title: 'Order failed' }); }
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
        location.reload();
      } catch (error) { toast(error.message || 'Unable to change speaker.', { type: 'danger' }); }
      return;
    }
    if (event.target.matches('[data-timer-seconds]')) {
      const seconds = Number(event.target.value);
      try {
        await dataSource.standupSession(project.id, { date, action: 'settings', timerSeconds: seconds });
        remaining = seconds;
        renderTimer();
        toast('Speaker timer updated.', { type: 'success' });
      } catch (error) { toast(error.message || 'Unable to save timer.', { type: 'danger' }); }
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
        location.reload();
      } catch (error) { toast(error.message || 'Unable to update the standup session.', { type: 'danger', title: 'Standup session' }); }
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
        title: own ? 'Edit my private standup notes' : 'Prepare my private standup notes',
        formName: 'standup',
        values,
        submitLabel: 'Save private notes',
        onSubmit: (payload) => dataSource.saveStandup(project.id, { ...payload, date: payload.date || date }),
      });
      if (saved) {
        toast('Private preparation notes saved.', { type: 'success', title: 'Standup prepared' });
        window.location.hash = `#/projects/${encodeURIComponent(project.id)}/standup?date=${encodeURIComponent(saved.date || values.date)}`;
        location.reload();
      }
    } catch (error) { toast(error.message || 'Unable to save standup notes.', { type: 'danger', title: 'Standup failed' }); }
  });
}
