/**
 * First-run setup wizard. The three steps and all fields come from
 * config/forms/setup.json; this page only orchestrates step navigation,
 * collects values, pre-fills the slug and submits to /api/setup/complete.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderPublicLayout } from '../ui/shell.js';
import { FormRenderer } from '../ui/form-renderer.js';
import { localizedText } from '../ui/i18n-text.js';
import { escapeHtml, setButtonLoading } from '../core/dom.js';
import { t } from '../i18n/messages.js';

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
    : [{ id: '', title: t('pages.setup.defaultSectionTitle'), description: template.description || '' }];

  const app = renderPublicLayout({
    contentHtml: `
      <div class="tt-setup-wrap">
        <div class="tt-setup-head">
          <span class="tt-eyebrow">${escapeHtml(t('pages.setup.eyebrow'))}</span>
          <h1>${escapeHtml(t('pages.setup.heading'))}</h1>
          <p>${escapeHtml(t('pages.setup.lead'))}</p>
        </div>
        <div class="tt-steps" data-steps aria-label="${escapeHtml(t('pages.setup.progressAria'))}"></div>
        <div class="tt-setup-grid">
          <section class="tt-setup-card" aria-live="polite">
            <div class="alert alert-danger d-none" data-setup-error role="alert"></div>
            <div class="tt-setup-step-head" data-step-head></div>
            <div data-form-host></div>
            <div class="tt-setup-wizard-foot">
              <button type="button" class="btn btn-outline-secondary" data-action="back">
                <i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('pages.problemDetail.actionBack'))}
              </button>
              <span class="text-body-secondary small ms-auto me-1" data-step-count></span>
              <button type="button" class="btn btn-primary" data-action="next">
                <span data-next-label>${escapeHtml(t('pages.setup.continue'))}</span><i class="bi bi-arrow-right ms-1" aria-hidden="true"></i>
              </button>
            </div>
          </section>
          <aside class="tt-setup-aside">
            <h3><i class="bi bi-stars me-2 text-warning" aria-hidden="true"></i>${escapeHtml(t('pages.setup.benefitsTitle'))}</h3>
            <ul class="tt-aside-list">
              <li><i class="bi bi-diagram-3" aria-hidden="true"></i><span>${escapeHtml(t('pages.setup.benefit1Title'))}<small>${escapeHtml(t('pages.setup.benefit1Text'))}</small></span></li>
              <li><i class="bi bi-signpost-split" aria-hidden="true"></i><span>${escapeHtml(t('pages.setup.benefit2Title'))}<small>${escapeHtml(t('pages.setup.benefit2Text'))}</small></span></li>
              <li><i class="bi bi-envelope-check" aria-hidden="true"></i><span>${escapeHtml(t('pages.setup.benefit3Title'))}<small>${escapeHtml(t('pages.setup.benefit3Text'))}</small></span></li>
              <li><i class="bi bi-shield-lock" aria-hidden="true"></i><span>${escapeHtml(t('pages.setup.benefit4Title'))}<small>${escapeHtml(t('pages.setup.benefit4Text'))}</small></span></li>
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
          <span class="tt-step-num">${num}</span>${escapeHtml(localizedText(section.title, t('pages.setup.stepFallback', { number: index + 1 })))}
        </span>`;
    }).join('');
  }

  function renderReview() {
    const rows = [
      [t('pages.setup.reviewOrganisation'), collected.tenantName],
      [t('pages.setup.reviewWorkspaceSlug'), collected.tenantSlug],
      [t('pages.setup.reviewMasterAdmin'), collected.adminEmail],
      [t('shell.authentication'), collected.authBackend === 'ldap' ? t('pages.setup.authLdap') : t('pages.setup.authLocal')],
      [t('pages.setup.reviewFirstGroup'), collected.groupName],
      [t('pages.setup.reviewDemoTenant'), collected.includeDemoTenant === false ? t('pages.setup.demoNotIncluded') : t('pages.setup.demoIncluded')],
    ];
    reviewEl.innerHTML = rows.map(([label, value]) => (
      `<div><span>${escapeHtml(label)}</span><span>${escapeHtml(value || t('pages.setup.notSetYet'))}</span></div>`
    )).join('');
  }

  function nextLabelText() {
    return stepIndex === sections.length - 1 ? localizedText(template.submitLabel, t('pages.setup.createWorkspaceFallback')) : t('pages.setup.continue');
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
      <span class="tt-eyebrow">${escapeHtml(t('pages.setup.stepOf', { current: stepIndex + 1, total: sections.length }))}</span>
      <h2>${escapeHtml(localizedText(section.title, ''))}</h2>
      <p>${escapeHtml(localizedText(section.description, ''))}</p>`;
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
    setButtonLoading(nextBtn, true, t('pages.setup.creatingWorkspace'));
    backBtn.disabled = true;
    try {
      await dataSource.completeSetup(collected);
      const context = await dataSource.getContext();
      store.applyContext(context);
      window.location.hash = '#/dashboard';
      window.dispatchEvent(new (window.HashChangeEvent || window.Event)('hashchange'));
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
          showError(t('pages.setup.fixHighlightedFields'));
        } else {
          renderer.setErrors(error.fields);
        }
      } else {
        showError(error && error.message ? error.message : t('pages.setup.completeFailed'));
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
