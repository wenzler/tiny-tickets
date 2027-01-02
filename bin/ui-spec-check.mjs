#!/usr/bin/env node
/**
 * UI specification validator and Markdown renderer.
 *
 * The canonical baseline UI specification is docs/ui/ui-specification.json.
 * This script:
 *  - validates the specification tree shape and references;
 *  - renders docs/ui/ui-specification.md deterministically (--write-markdown);
 *  - checks that every baseline UI route still exists in the current UI route set
 *    (public app.js routes + current AppModel screen routes);
 *  - checks that every baseline HTTP endpoint still exists in docs/api/openapi.json;
 *  - checks shell/sidebar route references against the current UI route set.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const specPath = path.join(root, 'docs/ui/ui-specification.json');
const mdPath = path.join(root, 'docs/ui/ui-specification.md');
const openapiPath = path.join(root, 'docs/api/openapi.json');
const writeMarkdown = process.argv.includes('--write-markdown');
const verbose = process.argv.includes('--verbose');

const errors = [];
const fail = (message) => errors.push(message);
const normPath = (value) => String(value).replace(/\{[^}]+\}/g, '{*}').replace(/:[A-Za-z0-9_]+/g, '{*}');
const methods = new Set(['GET', 'POST', 'PUT', 'PATCH', 'DELETE']);

function loadJson(file) {
  return JSON.parse(fs.readFileSync(file, 'utf8'));
}

function renderEndpoints(endpoints = []) {
  return endpoints.map((e) => `\`${e.method} ${e.path}\``).join(', ');
}

function renderRouteList(routes = []) {
  return routes.map((r) => `\`${r}\``).join(', ');
}

function treeLines(nodes, prefix = '') {
  const lines = [];
  nodes.forEach((node, index) => {
    const last = index === nodes.length - 1;
    const branch = `${prefix}${last ? '└─ ' : '├─ '}`;
    const route = node.route ? ` → ${node.route}` : '';
    const when = node.when ? ` (${node.when})` : '';
    lines.push(`${branch}${node.label || node.title || node.id}${route}${when}`);
    if (Array.isArray(node.items) && node.items.length) {
      lines.push(...treeLines(node.items, `${prefix}${last ? '   ' : '│  '}`));
    }
    if (Array.isArray(node.sections) && node.sections.length) {
      lines.push(...treeLines(node.sections, `${prefix}${last ? '   ' : '│  '}`));
    }
    if (Array.isArray(node.groups) && node.groups.length) {
      lines.push(...treeLines(node.groups, `${prefix}${last ? '   ' : '│  '}`));
    }
  });
  return lines;
}

function renderMarkdown(spec) {
  const out = [];
  out.push('# Tiny Tickets UI Specification', '');
  out.push(`> **Baseline:** \`${spec.baseline.commit}\` — ${spec.baseline.subject}`, '');
  out.push(spec.baseline.description, '');
  out.push('This file is generated from `docs/ui/ui-specification.json`. Edit the JSON, then run `node bin/ui-spec-check.mjs --write-markdown`. The checker validates routes, endpoints, shell/sidebar references and Markdown synchronisation against the current commit.', '');
  out.push('## Conventions', '');
  for (const [key, value] of Object.entries(spec.conventions || {})) out.push(`- **${key}:** ${value}`);
  out.push('');
  out.push('## Global shell', '');
  const renderShellBlock = (shell) => {
    out.push(`### ${shell.title}`, '');
    out.push(shell.purpose, '');
    if (shell.elements?.length) {
      out.push('#### Elements', '');
      for (const el of shell.elements) {
        const eps = el.endpoints?.length ? ` — endpoints: ${renderEndpoints(el.endpoints)}` : '';
        out.push(`- **${el.name}** (\`${el.kind}\`): ${el.purpose}${eps}`);
      }
      out.push('');
    }
    if (shell.bootEndpoints?.length) {
      out.push(`**Boot/base endpoints:** ${renderEndpoints(shell.bootEndpoints)}`, '');
    }
  };
  renderShellBlock(spec.shell.public);
  renderShellBlock(spec.shell.authenticated);
  out.push('## Sidebars', '');
  const renderTree = (tree) => {
    out.push(`### ${tree.title}`, '');
    if (tree.purpose || tree.description) out.push(tree.purpose || tree.description, '');
    if (tree.groups?.length) {
      out.push('```text', ...treeLines(tree.groups), '```', '');
    } else if (tree.sections?.length) {
      out.push('```text', ...treeLines(tree.sections), '```', '');
    }
    if (tree.elements?.length) {
      for (const el of tree.elements) {
        const eps = el.endpoints?.length ? ` — endpoints: ${renderEndpoints(el.endpoints)}` : '';
        out.push(`- **${el.name}** (\`${el.kind}\`): ${el.purpose}${eps}`);
      }
      out.push('');
    }
    if (tree.extraElements?.length) {
      for (const el of tree.extraElements) {
        const eps = el.endpoints?.length ? ` — endpoints: ${renderEndpoints(el.endpoints)}` : '';
        out.push(`- **${el.name}** (\`${el.kind}\`): ${el.purpose}${eps}`);
      }
      out.push('');
    }
    if (tree.secondaryActions?.length) {
      out.push('**Secondary actions / menu links:**', '');
      for (const a of tree.secondaryActions) out.push(`- ${a.label}${a.location ? ` (${a.location})` : ''} → \`${a.route}\`${a.when ? ` — ${a.when}` : ''}`);
      out.push('');
    }
  };
  const sb = spec.shell.sidebars || {};
  const order = ['administration', 'tiny_tickets', 'scope_crepe', 'doc_drawer', 'sale_sail', 'skywriter', 'work_plaza', 'governance'];
  for (const id of order) if (sb[id]) renderTree(sb[id]);
  for (const [id, tree] of Object.entries(sb)) if (!order.includes(id)) renderTree(tree);

  for (const surface of spec.surfaces) {
    out.push(`## Surface: ${surface.title} (\`${surface.id}\`)`, '');
    if (surface.description) out.push(surface.description, '');
    if (surface.sidebar) {
      renderTree(surface.sidebar);
    }
    if (surface.endpoints?.length) {
      out.push(`### Shared surface endpoint inventory (${surface.endpoints.length})`, '');
      for (const ep of surface.endpoints) out.push(`- \`${ep.method} ${ep.path}\``);
      out.push('');
    }
    out.push('### Screens', '');
    for (const screen of surface.screens) {
      out.push(`#### ${screen.title} — ${renderRouteList(screen.routes)}`, '');
      out.push(screen.purpose, '');
      out.push('**Elements**', '');
      for (const el of screen.elements || []) out.push(`- **${el.name}** (\`${el.kind}\`): ${el.purpose}`);
      out.push('');
      if (screen.endpointSet === 'surface') {
        out.push(`**Endpoints:** shared \`${surface.id}\` surface inventory (${surface.endpoints?.length || 0} endpoints; see above).`, '');
      } else {
        out.push(`**Endpoints (${screen.endpoints?.length || 0}):** ${renderEndpoints(screen.endpoints || [])}`, '');
      }
    }
  }
  return out.join('\n').replace(/\n{3,}/g, '\n\n').trimEnd() + '\n';
}

function collectRouteRefs(value, target = []) {
  if (Array.isArray(value)) {
    for (const item of value) collectRouteRefs(item, target);
  } else if (value && typeof value === 'object') {
    if (typeof value.route === 'string' && value.route.startsWith('/')) target.push(value.route);
    for (const item of Object.values(value)) collectRouteRefs(item, target);
  }
  return target;
}

function loadCurrentOpenApiEndpoints() {
  const doc = loadJson(openapiPath);
  const exact = new Set();
  const normalized = new Set();
  for (const [p, operations] of Object.entries(doc.paths || {})) {
    for (const method of Object.keys(operations || {})) {
      if (!methods.has(method.toUpperCase())) continue;
      const key = `${method.toUpperCase()} ${p}`;
      exact.add(key);
      normalized.add(`${method.toUpperCase()} ${normPath(p)}`);
    }
  }
  return { exact, normalized };
}

function loadCurrentUiRoutes() {
  const routes = new Set();
  const appJs = fs.readFileSync(path.join(root, 'public/assets/js/app.js'), 'utf8');
  for (const m of appJs.matchAll(/\.add\('([^']+)'/g)) routes.add(m[1]);
  const appsDir = path.join(root, 'src/Apps');
  for (const file of fs.readdirSync(appsDir).filter((name) => name.endsWith('.php'))) {
    const source = fs.readFileSync(path.join(appsDir, file), 'utf8');
    for (const m of source.matchAll(/'route'\s*=>\s*'([^']+)'/g)) {
      if (m[1].startsWith('/')) routes.add(m[1]);
    }
  }
  return routes;
}

function validateSpec(spec) {
  if (!spec || spec.schema !== 'tiny-tickets-ui-specification-v1' || spec.schemaVersion !== 1) {
    fail('Spec schema must be tiny-tickets-ui-specification-v1 / schemaVersion 1');
  }
  if (!spec.baseline?.commit) fail('Spec baseline.commit missing');
  if (!spec.conventions || typeof spec.conventions !== 'object') fail('Spec conventions missing');
  if (!spec.shell?.public || !spec.shell?.authenticated) fail('Spec shell must define public and authenticated shells');
  const checkElements = (elements, where) => {
    if (!Array.isArray(elements)) { fail(`${where}: elements must be an array`); return; }
    const ids = new Set();
    elements.forEach((el, index) => {
      if (!el || typeof el.kind !== 'string' || !el.kind) fail(`${where}[${index}]: element kind missing`);
      if (!el || typeof el.name !== 'string' || !el.name) fail(`${where}[${index}]: element name missing`);
      if (!el || typeof el.purpose !== 'string' || !el.purpose) fail(`${where}[${index}]: element purpose missing`);
      if (el?.endpoints) checkEndpoints(el.endpoints, `${where}[${index}]`);
    });
  };
  const checkEndpoints = (endpoints, where) => {
    if (!Array.isArray(endpoints)) { fail(`${where}: endpoints must be an array`); return; }
    for (const ep of endpoints) {
      if (!ep || !methods.has(String(ep.method || '').toUpperCase())) fail(`${where}: invalid endpoint method ${ep?.method}`);
      if (!ep || typeof ep.path !== 'string' || !ep.path.startsWith('/api/')) fail(`${where}: invalid endpoint path ${ep?.path}`);
    }
  };
  checkElements(spec.shell.public.elements, 'shell.public');
  checkElements(spec.shell.authenticated.elements, 'shell.authenticated');
  const screenIds = new Set();
  const routeOwner = new Map();
  const surfaceIds = new Set();
  for (const surface of spec.surfaces || []) {
    if (!surface.id) fail('Surface id missing');
    if (surfaceIds.has(surface.id)) fail(`Duplicate surface id ${surface.id}`);
    surfaceIds.add(surface.id);
    if (!Array.isArray(surface.screens) || surface.screens.length === 0) fail(`Surface ${surface.id}: no screens`);
    if (surface.endpoints) checkEndpoints(surface.endpoints, `surface ${surface.id}`);
    for (const screen of surface.screens || []) {
      if (!screen.id) fail(`Surface ${surface.id}: screen id missing`);
      if (screenIds.has(screen.id)) fail(`Duplicate screen id ${screen.id}`);
      screenIds.add(screen.id);
      if (!Array.isArray(screen.routes) || screen.routes.length === 0) fail(`${screen.id}: routes missing`);
      for (const route of screen.routes || []) {
        if (typeof route !== 'string' || !route.startsWith('/')) fail(`${screen.id}: invalid route ${route}`);
        if (routeOwner.has(route)) fail(`Route ${route} appears in both ${routeOwner.get(route)} and ${screen.id}`);
        routeOwner.set(route, screen.id);
      }
      if (!screen.title || !screen.purpose) fail(`${screen.id}: title/purpose missing`);
      checkElements(screen.elements, `${screen.id}`);
      if (screen.endpointSet === 'surface') {
        if (!surface.endpoints?.length) fail(`${screen.id}: endpointSet surface but surface has no endpoints`);
      } else {
        if (!screen.endpoints?.length) fail(`${screen.id}: endpoints missing`);
        checkEndpoints(screen.endpoints, screen.id);
      }
    }
  }
  return { screenIds, routeOwner };
}

const spec = loadJson(specPath);
const { routeOwner } = validateSpec(spec);
const markdown = renderMarkdown(spec);
if (writeMarkdown) {
  fs.writeFileSync(mdPath, markdown);
  if (verbose) console.log(`Wrote ${path.relative(root, mdPath)}`);
} else if (!fs.existsSync(mdPath) || fs.readFileSync(mdPath, 'utf8') !== markdown) {
  fail('docs/ui/ui-specification.md is out of sync; run node bin/ui-spec-check.mjs --write-markdown');
}

const currentUiRoutes = loadCurrentUiRoutes();
const currentUiRoutesNormalized = new Set([...currentUiRoutes].map(normPath));
const missingRoutes = [];
for (const route of routeOwner.keys()) {
  if (!currentUiRoutes.has(route) && !currentUiRoutesNormalized.has(normPath(route))) missingRoutes.push(route);
}
for (const route of missingRoutes) fail(`Baseline UI route missing in current UI route set: ${route}`);

const shellRoutes = [...new Set(collectRouteRefs(spec.shell))];
const missingShellRoutes = shellRoutes.filter((route) => !currentUiRoutes.has(route) && !currentUiRoutesNormalized.has(normPath(route)));
for (const route of missingShellRoutes) fail(`Shell/sidebar route missing in current UI route set: ${route}`);

const api = loadCurrentOpenApiEndpoints();
const baselineEndpoints = new Map();
for (const ep of spec.shell.public.bootEndpoints || []) baselineEndpoints.set(`${ep.method} ${ep.path}`, 'shell.public');
for (const ep of spec.shell.authenticated.bootEndpoints || []) baselineEndpoints.set(`${ep.method} ${ep.path}`, 'shell.authenticated');
for (const el of [...(spec.shell.public.elements || []), ...(spec.shell.authenticated.elements || [])]) {
  for (const ep of el.endpoints || []) baselineEndpoints.set(`${ep.method} ${ep.path}`, el.name);
}
for (const surface of spec.surfaces || []) {
  for (const ep of surface.endpoints || []) baselineEndpoints.set(`${ep.method} ${ep.path}`, `surface ${surface.id}`);
  for (const screen of surface.screens || []) {
    for (const ep of screen.endpoints || []) baselineEndpoints.set(`${ep.method} ${ep.path}`, screen.id);
  }
}
const missingEndpoints = [];
for (const key of baselineEndpoints.keys()) {
  const [method, endpointPath] = key.split(' ');
  if (!api.normalized.has(`${method} ${normPath(endpointPath)}`)) missingEndpoints.push(key);
}
for (const key of missingEndpoints) fail(`Baseline endpoint missing in current OpenAPI: ${key}`);

if (errors.length) {
  console.error(`ui-spec-check: FAILED (${errors.length})`);
  for (const error of errors) console.error(`  - ${error}`);
  process.exit(1);
}

const screenCount = spec.surfaces.reduce((n, surface) => n + surface.screens.length, 0);
if (verbose) {
  for (const surface of spec.surfaces) {
    console.log(`  ${surface.id}: ${surface.screens.length} screens, ${surface.endpoints?.length || 0} surface endpoints`);
  }
}
console.log(`ui-spec-check: ok (${spec.surfaces.length} surfaces, ${screenCount} screens, ${routeOwner.size} baseline routes, ${baselineEndpoints.size} baseline endpoints, ${shellRoutes.length} shell routes; all present in current routes/OpenAPI; markdown synced)`);
