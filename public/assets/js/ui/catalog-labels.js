/**
 * Browser-side translation for stable IDs in system configuration catalogues
 * (project/ceremony definitions, Sale Sail preparation checklist, weekdays).
 * The API stays locale-neutral and returns the English config source text;
 * catalogs provide translated UI copy keyed by the stable catalogue IDs.
 */
import { getLocale, tOptional } from '../i18n/messages.js';

export function catalogText(key, fallback = '') {
  if (!key) return fallback;
  if (getLocale() === 'en' && fallback !== '') return fallback;
  const translated = tOptional(key);
  return typeof translated === 'string' && translated !== '' ? translated : fallback;
}

function catalogList(values) {
  return Array.isArray(values) ? values : [];
}

export function catalogProjectPlanningTechniques(techniques) {
  return catalogList(techniques).map((technique) => {
    const id = String(technique?.id || '');
    return {
      ...technique,
      label: catalogText(`catalog.projects.planning.${id}.label`, technique?.label || id),
      bestFor: catalogText(`catalog.projects.planning.${id}.bestFor`, technique?.bestFor || ''),
      description: catalogText(`catalog.projects.planning.${id}.description`, technique?.description || ''),
      steps: catalogList(technique?.steps).map((step, index) => {
        const fallback = typeof step === 'string' ? step : (step?.label || '');
        return catalogText(`catalog.projects.planning.${id}.steps.${index}`, fallback);
      }),
    };
  });
}

export function catalogProjectStandupChecklist(items) {
  return catalogList(items).map((item) => {
    const id = String(item?.id || '');
    return {
      ...item,
      label: catalogText(`catalog.projects.standup.${id}.label`, item?.label || id),
      placeholder: item?.placeholder
        ? catalogText(`catalog.projects.standup.${id}.placeholder`, item.placeholder)
        : item?.placeholder,
    };
  });
}

export function catalogProjectSprintReviewChecklist(items) {
  return catalogList(items).map((item) => {
    const id = String(item?.id || '');
    return {
      ...item,
      label: catalogText(`catalog.projects.review.${id}.label`, item?.label || id),
      description: catalogText(`catalog.projects.review.${id}.description`, item?.description || ''),
    };
  });
}

export function catalogProjectRetrospectivePrompts(prompts) {
  return catalogList(prompts).map((prompt, index) => {
    const fallback = typeof prompt === 'string' ? prompt : (prompt?.label || '');
    return catalogText(`catalog.projects.retrospective.${index}`, fallback);
  });
}

export function catalogProjectDefinitionOfDone(items) {
  return catalogList(items).map((item, index) => {
    const fallback = typeof item === 'string' ? item : (item?.label || '');
    return catalogText(`catalog.projects.dod.${index}`, fallback);
  });
}

export function catalogProjectWaterfallPhases(phases) {
  return catalogList(phases).map((phase) => {
    const id = String(phase?.id || '');
    return {
      ...phase,
      label: catalogText(`catalog.projects.waterfall.${id}.label`, phase?.label || id),
      description: catalogText(`catalog.projects.waterfall.${id}.description`, phase?.description || ''),
    };
  });
}

export function catalogCeremonyLabel(ceremonyId, fallback = '') {
  const id = String(ceremonyId || '');
  return catalogText(`catalog.projects.ceremony.${id}.label`, fallback || id);
}

export function catalogCeremonyDescription(ceremonyId, fallback = '') {
  const id = String(ceremonyId || '');
  return catalogText(`catalog.projects.ceremony.${id}.description`, fallback || '');
}

export function catalogCeremonyStepNotesLabel(ceremonyId, stepId, fallback = '') {
  return catalogText(`catalog.projects.ceremony.${ceremonyId}.step.${stepId}.notesLabel`, fallback || '');
}

function localizeCeremonyStep(ceremonyId, step) {
  const stepId = String(step?.id || '');
  const prefix = `catalog.projects.ceremony.${ceremonyId}.step.${stepId}`;
  return {
    ...step,
    label: catalogText(`${prefix}.label`, step?.label || stepId),
    prompt: step?.prompt !== undefined ? catalogText(`${prefix}.prompt`, step.prompt) : step?.prompt,
    notesLabel: step?.notesLabel !== undefined ? catalogText(`${prefix}.notesLabel`, step.notesLabel) : step?.notesLabel,
    checklistItems: catalogList(step?.checklistItems).map((item) => {
      const itemId = String(item?.id || '');
      return {
        ...item,
        label: catalogText(`${prefix}.check.${itemId}.label`, item?.label || itemId),
      };
    }),
  };
}

export function catalogCeremonyDefinition(definition) {
  if (!definition || typeof definition !== 'object') return definition;
  const id = String(definition.id || '');
  return {
    ...definition,
    label: catalogCeremonyLabel(id, definition.label || ''),
    description: catalogCeremonyDescription(id, definition.description || ''),
    steps: catalogList(definition.steps).map((step) => localizeCeremonyStep(id, step)),
  };
}

export function catalogCeremonyDefinitions(definitions) {
  return catalogList(definitions).map((definition) => catalogCeremonyDefinition(definition));
}

export function catalogCeremonyRecord(record) {
  if (!record || typeof record !== 'object') return record;
  const ceremonyId = String(record.ceremonyId || '');
  const steps = catalogList(record.steps).map((step) => {
    const stepId = String(step?.id || '');
    const prefix = `catalog.projects.ceremony.${ceremonyId}.step.${stepId}`;
    const base = localizeCeremonyStep(ceremonyId, { ...step, checklistItems: [] });
    return {
      ...base,
      checklist: catalogList(step?.checklist).map((item) => {
        const itemId = String(item?.id || '');
        return {
          ...item,
          label: catalogText(`${prefix}.check.${itemId}.label`, item?.label || itemId),
        };
      }),
    };
  });
  return {
    ...record,
    ceremonyDescription: catalogCeremonyDescription(ceremonyId, record.ceremonyDescription || ''),
    steps,
    definition: record.definition ? catalogCeremonyDefinition({ ...record.definition, id: record.definition.id || ceremonyId }) : record.definition,
  };
}

export function catalogSaleSailChecklistItem(item) {
  if (!item || typeof item !== 'object') return item;
  const id = String(item.id || '');
  return {
    ...item,
    label: catalogText(`catalog.saleSail.checklist.${id}.label`, item.label || id),
    hint: item.hint ? catalogText(`catalog.saleSail.checklist.${id}.hint`, item.hint) : item.hint,
    fields: catalogList(item.fields).map((field) => {
      const fieldKey = String(field?.key || '').replace(/[^A-Za-z0-9_-]+/g, '_');
      const prefix = `catalog.saleSail.checklist.${id}.field.${fieldKey}`;
      return {
        ...field,
        label: catalogText(`${prefix}.label`, field?.label || field?.key || ''),
        placeholder: field?.placeholder ? catalogText(`${prefix}.placeholder`, field.placeholder) : field?.placeholder,
      };
    }),
  };
}

export function catalogSaleSailChecklistItems(items) {
  return catalogList(items).map(catalogSaleSailChecklistItem);
}

export function catalogSaleSailOnboardingLabel(id, fallback = '') {
  return catalogText(`catalog.saleSail.onboarding.${id}`, fallback);
}
