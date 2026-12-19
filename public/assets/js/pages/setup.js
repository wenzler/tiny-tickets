/**
 * First-run setup wizard. The three steps and all fields come from
 * config/forms/setup.json; this page only orchestrates step navigation,
 * collects values, pre-fills the slug and submits to /api/setup/complete.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderPublicLayout } from '../ui/shell.js';
import { FormRenderer } from '../ui/form-renderer.js';
import { escapeHtml, setButtonLoading } from '../core/dom.js';

function slugify(value) {
  const slug = String(value || '')
    .normalize('NFKD')
    .replace(/[\u0300-\u036f]/g, '')
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '')
    .slice(0, 32)
    .replace(/-+$/g, '');
  return slug;
}

export async function renderSetupPage() {
  const status = await dataSource.setupStatus();
  if (status.initialized) {
    window.location.hash = '#/login';
    return;
  }
  const template = await dataSource.getForm('setup');
  const meta = {
    timezones: Array.isArray(status.timezones) ? status.timezones : ['UTC'],
    app: { name: status.appName || 'Tiny Tickets' },
  };
  const sections = Array.isArray(template.sections) && template.sections.length
    ? template.sections
    : [{ id: '', title: 'Get started', description: template.description || '' }];

  const app = renderPublicLayout({
    contentHtml: `
      <div class="tt-setup-wrap">
        <div class="tt-setup-head">
          <span class="tt-eyebrow">First-run setup</span>
          <h1>Launch your incident desk in a few short steps</h1>
          <p>Create the first tenant, its master administrator, authentication source and a first support group. You can add more groups, people and routing rules straight after.</p>
        </div>
        <div class="tt-steps" data-steps aria-label="Setup progress"></div>
        <div class="tt-setup-grid">
          <section class="tt-setup-card" aria-live="polite">
            <div class="alert alert-danger d-none" data-setup-error role="alert"></div>
            <div class="tt-setup-step-head" data-step-head></div>
            <div data-form-host></div>
            <div class="tt-setup-wizard-foot">
              <button type="button" class="btn btn-outline-secondary" data-action="back">
                <i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Back
              </button>
              <span class="text-body-secondary small ms-auto me-1" data-step-count></span>
              <button type="button" class="btn btn-primary" data-action="next">
                <span data-next-label>Continue</span><i class="bi bi-arrow-right ms-1" aria-hidden="true"></i>
              </button>
            </div>
          </section>
          <aside class="tt-setup-aside">
            <h3><i class="bi bi-stars me-2 text-warning" aria-hidden="true"></i>What you get</h3>
            <ul class="tt-aside-list">
              <li><i class="bi bi-diagram-3" aria-hidden="true"></i><span>ITSM incident handling<small>Priority matrix, SLA clocks, workflow and full audit timeline.</small></span></li>
              <li><i class="bi bi-signpost-split" aria-hidden="true"></i><span>Rule-based routing<small>Round robin, least-load or group queue, per tenant.</small></span></li>
              <li><i class="bi bi-envelope-check" aria-hidden="true"></i><span>Privacy-first email updates<small>Minimal transactional emails with an unsubscribe link. Internal notes never leave the desk.</small></span></li>
              <li><i class="bi bi-shield-lock" aria-hidden="true"></i><span>Protected by design<small>Hashed passwords in secrets.json, role-based access and tenant isolation.</small></span></li>
            </ul>
            <div class="tt-aside-review" data-review></div>
          </aside>
        </div>
      </div>`,
  });

  const stepsEl = app.querySelector('[data-steps]');
  const stepHeadEl = app.querySelector('[data-step-head]');
  const errorEl = app.querySelector('[data-setup-error]');
  const host = app.querySelector('[data-form-host]');
  const backBtn = app.querySelector('[data-action="back"]');
  const nextBtn = app.querySelector('[data-action="next"]');
  const stepCount = app.querySelector('[data-step-count]');
  const reviewEl = app.querySelector('[data-review]');

  let stepIndex = 0;
  let renderer = null;
  let collected = {};
  let slugTouched = false;
  let pendingErrors = null;

  function showError(message) {
    if (!message) {
      errorEl.classList.add('d-none');
      errorEl.textContent = '';
      return;
    }
    errorEl.textContent = message;
    errorEl.classList.remove('d-none');
  }

  function renderSteps() {
    stepsEl.innerHTML = sections.map((section, index) => {
      const stateClass = index === stepIndex ? 'active' : index < stepIndex ? 'done' : '';
      const num = index < stepIndex ? '<i class="bi bi-check-lg" aria-hidden="true"></i>' : String(index + 1);
      return `${index > 0 ? '<span class="tt-step-sep" aria-hidden="true"></span>' : ''}
        <span class="tt-step ${stateClass}"${index === stepIndex ? ' aria-current="step"' : ''}>
          <span class="tt-step-num">${num}</span>${escapeHtml(section.title || `Step ${index + 1}`)}
        </span>`;
    }).join('');
  }

  function renderReview() {
    const rows = [
      ['Organisation', collected.tenantName],
      ['Workspace slug', collected.tenantSlug],
      ['Master admin', collected.adminEmail],
      ['Authentication', collected.authBackend === 'ldap' ? 'LDAP / Active Directory' : 'Local accounts'],
      ['First group', collected.groupName],
      ['Demo tenant', collected.includeDemoTenant === false ? 'Not included' : 'Northwind (Demo) — demo@northwind.example / demo'],
    ];
    reviewEl.innerHTML = rows.map(([label, value]) => (
      `<div><span>${escapeHtml(label)}</span><span>${escapeHtml(value || 'Not set yet')}</span></div>`
    )).join('');
  }

  function nextLabelText() {
    return stepIndex === sections.length - 1 ? (template.submitLabel || 'Create workspace') : 'Continue';
  }

  function updateNextLabel() {
    const label = nextBtn.querySelector('[data-next-label]');
    if (label) label.textContent = nextLabelText();
  }

  function currentErrors() {
    if (!pendingErrors) return null;
    const names = new Set((sections[stepIndex].fields || []).map((field) => field.name));
    const relevant = {};
    Object.keys(pendingErrors).forEach((key) => {
      if (names.has(key)) relevant[key] = pendingErrors[key];
    });
    return Object.keys(relevant).length ? relevant : null;
  }

  function renderStep() {
    const section = sections[stepIndex];
    renderSteps();
    stepHeadEl.innerHTML = `
      <span class="tt-eyebrow">Step ${stepIndex + 1} of ${sections.length}</span>
      <h2>${escapeHtml(section.title || '')}</h2>
      <p>${escapeHtml(section.description || '')}</p>`;
    backBtn.hidden = stepIndex === 0;
    backBtn.disabled = false;
    setButtonLoading(nextBtn, false);
    nextBtn.disabled = false;
    updateNextLabel();
    stepCount.textContent = `${stepIndex + 1} / ${sections.length}`;
    renderReview();
    showError('');

    renderer = new FormRenderer({
      form: template,
      section: section.id,
      meta,
      permissions: [],
      values: collected,
      showSubmit: false,
      onSubmit: async () => {
        await goNext();
      },
      onValuesChange: (values) => {
        renderReview();
      },
    });
    renderer.mount(host);

    if (section.id === 'organisation') {
      const nameInput = host.querySelector('[name="tenantName"]');
      const slugInput = host.querySelector('[name="tenantSlug"]');
      if (nameInput && slugInput) {
        if (collected.tenantSlug) slugTouched = true;
        slugInput.addEventListener('input', () => {
          slugTouched = slugInput.value.trim() !== '';
        });
        nameInput.addEventListener('input', () => {
          if (!slugTouched) slugInput.value = slugify(nameInput.value);
        });
      }
    }

    const relevantErrors = currentErrors();
    if (relevantErrors) {
      renderer.setErrors(relevantErrors);
      pendingErrors = null;
    } else {
      const first = host.querySelector('input:not([type="hidden"]), select, textarea');
      if (first) first.focus();
    }
  }

  async function goNext() {
    if (!renderer) return;
    if (!renderer.validate()) return;
    Object.assign(collected, renderer.getValues());

    if (stepIndex < sections.length - 1) {
      stepIndex += 1;
      renderStep();
      return;
    }

    // Final step: submit everything.
    showError('');
    setButtonLoading(nextBtn, true, 'Creating workspace…');
    backBtn.disabled = true;
    try {
      await dataSource.completeSetup(collected);
      window.location.hash = '#/dashboard';
      window.location.reload();
    } catch (error) {
      setButtonLoading(nextBtn, false);
      nextBtn.disabled = false;
      updateNextLabel();
      backBtn.disabled = false;
      if (error && error.fields) {
        pendingErrors = error.fields;
        const fieldNames = Object.keys(error.fields);
        const targetSection = sections.findIndex((sec) => fieldNames.some((name) => fieldNames.includes(name) && (template.fields || []).some((f) => f.name === name && f.section === sec.id)));
        if (targetSection >= 0 && targetSection !== stepIndex) {
          stepIndex = targetSection;
          renderStep();
          showError('Please correct the highlighted fields from this step.');
        } else {
          renderer.setErrors(error.fields);
        }
      } else {
        showError(error && error.message ? error.message : 'Setup could not be completed. Please try again.');
      }
    }
  }

  backBtn.addEventListener('click', () => {
    if (stepIndex === 0 || !renderer) return;
    Object.assign(collected, renderer.getValues());
    stepIndex -= 1;
    pendingErrors = null;
    renderStep();
  });

  nextBtn.addEventListener('click', () => {
    goNext();
  });

  renderStep();
  return { isCurrent: () => true, store };
}
