import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');

function walk(dir) {
  const out = [];
  for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
    const full = path.join(dir, entry.name);
    if (entry.isDirectory()) out.push(...walk(full));
    else if (entry.name.endsWith('.js')) out.push(full);
  }
  return out;
}

const LIFECYCLE_RELOAD_ALLOWLIST = new Set([
  'public/assets/js/pages/setup.js',
  'public/assets/js/ui/shell.js',
]);

test('browser action pages never trigger full document reloads; only setup/logout lifecycle boundaries may reload', () => {
  const offenders = [];
  const lifecycle = [];
  for (const file of walk(path.join(root, 'public/assets/js'))) {
    const relative = path.relative(root, file).split(path.sep).join('/');
    const source = fs.readFileSync(file, 'utf8');
    const lines = source.split('\n');
    lines.forEach((line, index) => {
      if (/location\.reload\s*\(/.test(line)) {
        const entry = `${relative}:${index + 1}: ${line.trim()}`;
        if (LIFECYCLE_RELOAD_ALLOWLIST.has(relative) && /window\.location\.reload\s*\(/.test(line)) lifecycle.push(entry);
        else offenders.push(entry);
      }
    });
  }
  assert.deepEqual(offenders, [], `Full document reloads are not allowed outside setup/logout lifecycle boundaries; use page-local refresh/re-render:\n${offenders.join('\n')}`);
  assert.equal(lifecycle.length, 2, `Expected exactly the setup completion and logout lifecycle reloads:\n${lifecycle.join('\n')}`);
});
