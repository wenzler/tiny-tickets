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

const referenced = new Map();
function addKey(key, file) {
  if (!key) return;
  if (!referenced.has(key)) referenced.set(key, new Set());
  referenced.get(key).add(path.relative(root, file));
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

// Form descriptors carry stable message keys alongside their fallback copy.
const formFiles = fs.readdirSync(path.join(root, 'config/forms')).filter((name) => name.endsWith('.json'));
function scanFormNode(node, file) {
  if (Array.isArray(node)) {
    for (const item of node) scanFormNode(item, file);
    return;
  }
  if (!node || typeof node !== 'object') return;
  for (const [key, value] of Object.entries(node)) {
    if (typeof value === 'string' && (key.endsWith('MessageKey') || ['titleKey', 'descriptionKey', 'submitLabelKey'].includes(key))) {
      addKey(value, file);
    }
    scanFormNode(value, file);
  }
}
function scanFormFieldNames(node, file) {
  if (Array.isArray(node)) {
    for (const item of node) scanFormFieldNames(item, file);
    return;
  }
  if (!node || typeof node !== 'object') return;
  if (typeof node.name === 'string' && (typeof node.label === 'string' || typeof node.labelMessageKey === 'string')) {
    const key = `fields.${node.name}`;
    if (!(key in catalogs.en)) {
      console.error(`Missing shared field key ${key} (${file})`);
      process.exitCode = 1;
    }
  }
  for (const value of Object.values(node)) scanFormFieldNames(value, file);
}
for (const file of formFiles) {
  const full = path.join(root, 'config/forms', file);
  const parsed = JSON.parse(fs.readFileSync(full, 'utf8'));
  scanFormNode(parsed, full);
  scanFormFieldNames(parsed, full);
}

// Validate config metadata label keys (base lists, option lists, categories).
function scanMetaNode(node, file) {
  if (Array.isArray(node)) {
    for (const item of node) scanMetaNode(item, file);
    return;
  }
  if (!node || typeof node !== 'object') return;
  for (const [key, value] of Object.entries(node)) {
    if (typeof value === 'string' && (key === 'labelKey' || key === 'descriptionKey' || key === 'shortLabelKey')) {
      addKey(value, file);
    }
    scanMetaNode(value, file);
  }
}
for (const file of fs.readdirSync(path.join(root, 'config/itsm')).filter((name) => name.endsWith('.json'))) {
  scanMetaNode(JSON.parse(fs.readFileSync(path.join(root, 'config/itsm', file), 'utf8')), file);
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
function placeholders(value) {
  return [...String(value).matchAll(/\{([a-zA-Z0-9_]+)\}/g)].map((m) => m[1]).sort().join(',');
}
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

if (!process.exitCode) {
  console.log(`i18n-check: ${enKeys.size} keys in ${locales.join('/')}, ${referenced.size} referenced keys and metadata descriptor keys verified.`);
}
