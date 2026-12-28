#!/usr/bin/env node
/**
 * Offline i18n catalog checker: verifies referenced stable message keys exist
 * in the English catalog and that en/de/ru catalogs share keys and placeholder
 * structure. No server or network access is used.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const locales = ['en', 'de', 'ru'];
const catalogs = {};
for (const locale of locales) {
  const module = await import(pathToFileURL(path.join(root, 'public/assets/js/i18n/locales', `${locale}.js`)).href);
  catalogs[locale] = module.default || {};
}

function walk(dir, results = []) {
  for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
    const full = path.join(dir, entry.name);
    if (entry.isDirectory()) {
      if (entry.name === 'vendor' || entry.name === 'locales') continue;
      walk(full, results);
    } else if (/\.(js|html|json)$/.test(entry.name)) {
      results.push(full);
    }
  }
  return results;
}

function placeholders(value) {
  return [...String(value).matchAll(/\{([a-zA-Z0-9_]+)\}/g)].map((m) => m[1]).sort().join(',');
}

const referenced = new Map();
function addKey(key, file) {
  if (!key) return;
  if (!referenced.has(key)) referenced.set(key, new Set());
  referenced.get(key).add(path.relative(root, file));
}

// Every page module must use the shared browser runtime so page chrome and
// newly added copy stay aligned with the static catalogs.
for (const entry of fs.readdirSync(path.join(root, 'public/assets/js/pages')).filter((name) => name.endsWith('.js'))) {
  const source = fs.readFileSync(path.join(root, 'public/assets/js/pages', entry), 'utf8');
  if (!/i18n\/messages\.js/.test(source)) {
    console.error(`Page module ${entry} must import ../i18n/messages.js for UI copy.`);
    process.exitCode = 1;
  }
}

const files = [...walk(path.join(root, 'public/assets/templates')), ...walk(path.join(root, 'public/assets/js')), ...walk(path.join(root, 'public/assets/pages'))];
for (const file of files) {
  const text = fs.readFileSync(file, 'utf8')
    .split('\n')
    .filter((line) => !/^\s*(?:\/\/|\/\*|\*)/.test(line))
    .join('\n');
  for (const match of text.matchAll(/data-i18n="([^"]+)"/g)) addKey(match[1], file);
  for (const match of text.matchAll(/data-i18n-attr="([^"]+)"/g)) {
    for (const pair of match[1].split(';')) {
      const key = pair.split(':').slice(1).join(':').trim();
      if (key) addKey(key, file);
    }
  }
  for (const match of text.matchAll(/\bt\(\s*['"]([a-zA-Z0-9_.-]+)['"]\s*(?:,|\))/g)) addKey(match[1], file);
  for (const match of text.matchAll(/(?:titleKey|messageKey|hintKey|contentKey|subtitleKey|introKey|ariaLabelKey|entityLabelKey|searchPlaceholderKey|eventKey)\s*["']?\s*:\s*['"]([a-zA-Z0-9_.-]+)['"]/g)) addKey(match[1], file);
}

// Form descriptors keep localized text blocks directly in their JSON data
// structure (en/de/ru) and must not carry pointer keys or translate literals.
const formFiles = fs.readdirSync(path.join(root, 'config/forms')).filter((name) => name.endsWith('.json'));
const forbiddenFormKey = /^(?:.*MessageKey|titleKey|descriptionKey|submitLabelKey|labelKey)$/;
const formLocales = new Set(locales);
function scanFormNode(node, file, trail = '') {
  if (Array.isArray(node)) {
    node.forEach((item, index) => scanFormNode(item, file, `${trail}[${index}]`));
    return;
  }
  if (!node || typeof node !== 'object') return;
  const keys = Object.keys(node);
  const isLocalized = typeof node.en === 'string' && keys.some((key) => key === 'de' || key === 'ru');
  if (isLocalized) {
    const weekdayLabels = new Set(['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday']);
    if (/\.options\[\d+\]\.label$/.test(trail) && !weekdayLabels.has(node.en)) {
      console.error(`Dropdown option labels are literal data values and must not be localized (${file}:${trail})`);
      process.exitCode = 1;
    }
    if (['Incident', 'Incidents', 'Change', 'Changes', 'Asset', 'Assets', 'Problem', 'Problems'].includes(node.en)) {
      console.error(`ITIL term must remain literal text without a locale map (${file}:${trail})`);
      process.exitCode = 1;
    }
    for (const key of keys) {
      if (!formLocales.has(key)) {
        console.error(`Unknown locale "${key}" in form localized block ${file}:${trail}`);
        process.exitCode = 1;
      }
    }
    if (!node.en || !String(node.en).trim()) {
      console.error(`Empty English source text in form block ${file}:${trail}`);
      process.exitCode = 1;
    }
    for (const locale of ['de', 'ru']) {
      if (!(locale in node)) {
        console.error(`Missing ${locale} value in form block ${file}:${trail}`);
        process.exitCode = 1;
        continue;
      }
      if (typeof node[locale] !== 'string') {
        console.error(`Non-string ${locale} value in form block ${file}:${trail}`);
        process.exitCode = 1;
        continue;
      }
      const translated = node[locale].trim();
      if (translated !== '' && placeholders(node[locale]) !== placeholders(node.en)) {
        console.error(`Form placeholder mismatch for ${locale} in ${file}:${trail}`);
        process.exitCode = 1;
      }
    }
    return;
  }
  for (const [key, value] of Object.entries(node)) {
    if (forbiddenFormKey.test(key)) {
      console.error(`Translation pointer ${key} must be replaced by a localized text block (${file}:${trail || key})`);
      process.exitCode = 1;
    }
    scanFormNode(value, file, trail ? `${trail}.${key}` : key);
  }
}
for (const file of formFiles) {
  const full = path.join(root, 'config/forms', file);
  scanFormNode(JSON.parse(fs.readFileSync(full, 'utf8')), file);
}

// Data-management metadata is literal data (user/admin values and technical
// names) and must not carry translation pointer keys.
function scanMetaKeys(node, file, trail = '') {
  if (Array.isArray(node)) {
    node.forEach((item, index) => scanMetaKeys(item, file, `${trail}[${index}]`));
    return;
  }
  if (!node || typeof node !== 'object') return;
  for (const [key, value] of Object.entries(node)) {
    if (['labelKey', 'descriptionKey', 'shortLabelKey'].includes(key)) {
      console.error(`Metadata label pointer ${key} is not allowed (${file}:${trail || key})`);
      process.exitCode = 1;
    }
    scanMetaKeys(value, file, trail ? `${trail}.${key}` : key);
  }
}
for (const file of fs.readdirSync(path.join(root, 'config/itsm')).filter((name) => name.endsWith('.json'))) {
  scanMetaKeys(JSON.parse(fs.readFileSync(path.join(root, 'config/itsm', file), 'utf8')), file);
}

// Validate dynamically selected visual-editor field type labels.
const editorSource = fs.readFileSync(path.join(root, 'public/assets/js/ui/request-fields-editor.js'), 'utf8');
const fieldTypesMatch = editorSource.match(/REQUEST_FIELD_TYPES\s*=\s*\[([\s\S]*?)\];/);
if (fieldTypesMatch) {
  for (const match of fieldTypesMatch[1].matchAll(/'([a-z-]+)'/g)) {
    const key = `catalogue.fields.type.${match[1]}`;
    if (!(key in catalogs.en)) {
      console.error(`Missing visual editor field type label key: ${key}`);
      process.exitCode = 1;
    }
  }
}

const supportedIds = new Set(['en', 'de', 'ru']);
for (const key of referenced.keys()) {
  if (key.startsWith('locale.') && supportedIds.has(key.slice('locale.'.length))) continue;
  if (!(key in catalogs.en)) {
    console.error(`Missing English message key: ${key} (referenced in ${[...referenced.get(key)].join(', ')})`);
    process.exitCode = 1;
  }
}

const enKeys = new Set(Object.keys(catalogs.en));
for (const locale of locales) {
  const keys = new Set(Object.keys(catalogs[locale]));
  for (const key of enKeys) {
    if (!keys.has(key)) {
      console.error(`Locale ${locale} is missing key: ${key}`);
      process.exitCode = 1;
    }
  }
  for (const key of keys) {
    if (!enKeys.has(key)) {
      console.error(`Locale ${locale} has extra key not in English: ${key}`);
      process.exitCode = 1;
    }
    if (locale !== 'en' && String(catalogs[locale][key] ?? '').trim() === '') continue;
    if (placeholders(catalogs[locale][key]) !== placeholders(catalogs.en[key])) {
      console.error(`Placeholder mismatch for ${locale}/${key}`);
      process.exitCode = 1;
    }
  }
}

// Validate descriptor labelKey prefixes against configured metadata IDs.
const metadataMappings = [
  ['incidents.json', 'statuses', 'domain.incident.status'],
  ['incidents.json', 'priorities', 'domain.incident.priority'],
  ['changes.json', 'changeTypes', 'domain.change.type'],
  ['changes.json', 'changeRisks', 'domain.change.risk'],
  ['changes.json', 'changeStatuses', 'domain.change.status'],
  ['changes.json', 'releaseStatuses', 'domain.release.status'],
  ['assets.json', 'assetTypes', 'domain.asset.type'],
  ['assets.json', 'assetLifecycleStatuses', 'domain.asset.lifecycle'],
  ['assets.json', 'criticalities', 'domain.priority'],
  ['projects.json', 'projectTypes', 'domain.project.type'],
  ['projects.json', 'projectStatuses', 'domain.project.status'],
  ['projects.json', 'workItemTypes', 'domain.workItem.type'],
  ['projects.json', 'workItemStatuses', 'domain.workItem.status'],
  ['projects.json', 'sprintStatuses', 'domain.sprint.status'],
];
for (const [file, listName, prefix] of metadataMappings) {
  const config = JSON.parse(fs.readFileSync(path.join(root, 'config/itsm', file), 'utf8'));
  for (const item of config[listName] || []) {
    const key = `${prefix}.${item.id}`;
    if (!(key in catalogs.en)) {
      console.error(`Missing metadata descriptor key ${key} (${file}:${listName})`);
      process.exitCode = 1;
    }
  }
}
const skywriterConfig = JSON.parse(fs.readFileSync(path.join(root, 'config/itsm/skywriter.json'), 'utf8')).skywriter || {};
const skywriterDomainMappings = [
  ['providerFeatures', 'providerFeature'],
  ['planTypes', 'planType'],
  ['planStates', 'planState'],
  ['planStepStates', 'planStepState'],
  ['planStepKinds', 'planStepKind'],
  ['siteCellStates', 'siteCellState'],
  ['siteCellRoles', 'siteCellRole'],
  ['siteCellProtocols', 'siteCellProtocol'],
  ['siteCellAutonomyModes', 'siteCellAutonomyMode'],
  ['siteCellSharedScopes', 'siteCellSharedScope'],
  ['siteCellSnapshotAlgorithms', 'siteCellSnapshotAlgorithm'],
  ['haModes', 'haMode'],
  ['controlPlaneNodeRoles', 'controlPlaneNodeRole'],
  ['controlPlaneNodeStates', 'controlPlaneNodeState'],
  ['controlPlaneReadinessStates', 'controlPlaneReadinessState'],
  ['fencingReasons', 'fencingReason'],
  ['migrationModes', 'migrationMode'],
  ['migrationStates', 'migrationState'],
  ['hostDrainStates', 'hostDrainState'],
  ['drainPolicies', 'drainPolicy'],
  ['maintenanceReasons', 'maintenanceReason'],
  ['leaderStates', 'leaderState'],
  ['fencingStates', 'fencingState'],
  ['maintenanceWindowModes', 'maintenanceWindowMode'],
  ['upgradeStrategies', 'upgradeStrategy'],
  ['selfHealingModes', 'selfHealingMode'],
  ['rolloutScopes', 'rolloutScope'],
  ['rolloutOrderings', 'rolloutOrdering'],
  ['rolloutStatuses', 'rolloutStatus'],
  ['healingScopes', 'healingScope'],
  ['healingResourceTypes', 'healingResourceType'],
  ['healingTriggers', 'healingTrigger'],
  ['healingActions', 'healingAction'],
  ['healingActionStatuses', 'healingActionStatus'],
  ['healingEscalationTargets', 'healingEscalationTarget'],
  ['backupPolicyScopes', 'backupPolicyScope'],
  ['backupSchedules', 'backupSchedule'],
  ['backupDestinations', 'backupDestination'],
  ['backupResourceTypes', 'backupResourceType'],
  ['replicationModes', 'replicationMode'],
  ['replicationDirections', 'replicationDirection'],
  ['restorePointVerificationStates', 'restorePointVerificationState'],
  ['recoveryPlanTypes', 'recoveryPlanType'],
  ['recoveryRunStates', 'recoveryRunState'],
  ['recoveryRunKinds', 'recoveryRunKind'],
  ['backupStates', 'backupState'],
  ['replicationStates', 'replicationState'],
  ['recoveryStates', 'recoveryState'],
  ['enrollmentTargetTypes', 'enrollmentTargetType'],
  ['enrollmentStatuses', 'enrollmentStatus'],
  ['cmdbLinkScopes', 'cmdbLinkScope'],
  ['cmdbResourceTypes', 'cmdbResourceType'],
  ['cmdbLinkSyncModes', 'cmdbLinkSyncMode'],
  ['cmdbLinkStatuses', 'cmdbLinkStatus'],
  ['guestImageScopes', 'guestImageScope'],
  ['guestImageDistros', 'guestImageDistro'],
  ['guestImageArchitectures', 'guestImageArchitecture'],
  ['guestImageFormats', 'guestImageFormat'],
  ['guestImageFirmwares', 'guestImageFirmware'],
  ['guestImageSourceTypes', 'guestImageSourceType'],
  ['guestImageProvisioningModes', 'guestImageProvisioningMode'],
  ['guestImageStatuses', 'guestImageStatus'],
  ['credentialTargetTypes', 'credentialTargetType'],
  ['credentialStatuses', 'credentialStatus'],
  ['deploymentModes', 'deploymentMode'],
  ['productionReadinessChecks', 'productionReadinessCheck'],
  ['alertScopes', 'alertScope'],
  ['alertComparators', 'alertComparator'],
  ['alertMetrics', 'alertMetric'],
  ['alertStatuses', 'alertStatus'],
  ['alertSeverities', 'alertSeverity'],
];
for (const [listName, prefix] of skywriterDomainMappings) {
  for (const item of skywriterConfig[listName] || []) {
    const key = `domain.skywriter.${prefix}.${item.id}`;
    if (!(key in catalogs.en)) {
      console.error(`Missing Skywriter metadata descriptor key ${key} (skywriter.json:${listName})`);
      process.exitCode = 1;
    }
  }
}

// Validate every statically emitted API HttpException code has a browser
// catalog entry (the server English message stays as fallback for unknown
// runtime codes, but known codes must not silently miss localization).
function walkPhp(dir, results = []) {
  for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
    const full = path.join(dir, entry.name);
    if (entry.isDirectory()) walkPhp(full, results);
    else if (entry.name.endsWith('.php')) results.push(full);
  }
  return results;
}
const defaultErrorCodes = {
  validation: 'validation_failed',
  conflict: 'conflict',
  forbidden: 'forbidden',
  notFound: 'not_found',
  badRequest: 'bad_request',
};
const staticErrorCodes = new Map();
const phpErrorPattern = /HttpException::(validation|conflict|forbidden|notFound|badRequest)\(\s*(['"])((?:\\.|(?!\2).)*)\2\s*(?:,\s*(['"])([a-z0-9_]+)\4)?/g;
for (const file of walkPhp(path.join(root, 'src'))) {
  const source = fs.readFileSync(file, 'utf8');
  for (const match of source.matchAll(phpErrorPattern)) {
    const code = match[5] || defaultErrorCodes[match[1]];
    if (!staticErrorCodes.has(code)) staticErrorCodes.set(code, new Set());
    staticErrorCodes.get(code).add(path.relative(root, file));
  }
}
for (const [code, files] of staticErrorCodes) {
  if (!(`errors.code.${code}` in catalogs.en)) {
    console.error(`Missing browser error code catalog entry: errors.code.${code} (${[...files].join(', ')})`);
    process.exitCode = 1;
  }
}

// Validate stable-ID configuration catalogue keys against the system config
// files so adding/renaming checklist items or ceremony steps cannot silently
// leave the browser falling back to English.
const catalogKeyPrefixes = ['catalog.projects.', 'catalog.saleSail.'];
const requiredCatalogKeys = new Set();
const projectConfig = JSON.parse(fs.readFileSync(path.join(root, 'config/itsm/projects.json'), 'utf8'));
for (const tech of projectConfig.planningTechniques || []) {
  requiredCatalogKeys.add(`catalog.projects.planning.${tech.id}.label`);
  requiredCatalogKeys.add(`catalog.projects.planning.${tech.id}.bestFor`);
  requiredCatalogKeys.add(`catalog.projects.planning.${tech.id}.description`);
  (tech.steps || []).forEach((_, index) => requiredCatalogKeys.add(`catalog.projects.planning.${tech.id}.steps.${index}`));
}
for (const item of projectConfig.standupChecklist || []) {
  requiredCatalogKeys.add(`catalog.projects.standup.${item.id}.label`);
  if (item.placeholder) requiredCatalogKeys.add(`catalog.projects.standup.${item.id}.placeholder`);
}
for (const item of projectConfig.sprintReviewChecklist || []) {
  requiredCatalogKeys.add(`catalog.projects.review.${item.id}.label`);
  requiredCatalogKeys.add(`catalog.projects.review.${item.id}.description`);
}
(projectConfig.retrospectivePrompts || []).forEach((_, index) => requiredCatalogKeys.add(`catalog.projects.retrospective.${index}`));
(projectConfig.definitionOfDone || []).forEach((_, index) => requiredCatalogKeys.add(`catalog.projects.dod.${index}`));
for (const phase of projectConfig.waterfallPhases || []) {
  requiredCatalogKeys.add(`catalog.projects.waterfall.${phase.id}.label`);
  requiredCatalogKeys.add(`catalog.projects.waterfall.${phase.id}.description`);
}
const ceremonyKinds = new Set();
for (const ceremony of projectConfig.ceremonyDefinitions || []) {
  requiredCatalogKeys.add(`catalog.projects.ceremony.${ceremony.id}.label`);
  requiredCatalogKeys.add(`catalog.projects.ceremony.${ceremony.id}.description`);
  for (const step of ceremony.steps || []) {
    const stepPrefix = `catalog.projects.ceremony.${ceremony.id}.step.${step.id}`;
    requiredCatalogKeys.add(`${stepPrefix}.label`);
    if (step.prompt) requiredCatalogKeys.add(`${stepPrefix}.prompt`);
    if (step.notesLabel) requiredCatalogKeys.add(`${stepPrefix}.notesLabel`);
    if (step.kind) ceremonyKinds.add(step.kind);
    for (const item of step.checklistItems || []) requiredCatalogKeys.add(`${stepPrefix}.check.${item.id}.label`);
  }
}
for (const kind of ceremonyKinds) requiredCatalogKeys.add(`catalog.projects.ceremonyKind.${kind}`);
for (const status of ['planned', 'active', 'completed', 'closed']) requiredCatalogKeys.add(`catalog.projects.standupStatus.${status}`);
const saleConfig = JSON.parse(fs.readFileSync(path.join(root, 'config/itsm/sale_sail.json'), 'utf8')).saleSail || {};
const fieldToken = (key) => String(key || '').replace(/[^A-Za-z0-9_-]+/g, '_');
for (const item of saleConfig.checklist || []) {
  requiredCatalogKeys.add(`catalog.saleSail.checklist.${item.id}.label`);
  requiredCatalogKeys.add(`catalog.saleSail.checklist.${item.id}.hint`);
  for (const field of item.fields || []) {
    const prefix = `catalog.saleSail.checklist.${item.id}.field.${fieldToken(field.key)}`;
    requiredCatalogKeys.add(`${prefix}.label`);
    if (field.placeholder) requiredCatalogKeys.add(`${prefix}.placeholder`);
  }
}
for (const item of saleConfig.onboardingChecklist || []) requiredCatalogKeys.add(`catalog.saleSail.onboarding.${item.id}`);
for (const key of requiredCatalogKeys) {
  if (!(key in catalogs.en)) {
    console.error(`Missing config catalogue translation key: ${key}`);
    process.exitCode = 1;
  }
}
for (const key of enKeys) {
  if (catalogKeyPrefixes.some((prefix) => key.startsWith(prefix)) && !requiredCatalogKeys.has(key)) {
    console.error(`Unused config catalogue translation key: ${key}`);
    process.exitCode = 1;
  }
}

if (!process.exitCode) {
  console.log(`i18n-check: ${enKeys.size} keys in ${locales.join('/')}, ${referenced.size} referenced keys, ${staticErrorCodes.size} API error codes and config catalog keys verified.`);
}
