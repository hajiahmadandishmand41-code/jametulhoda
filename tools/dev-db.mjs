/**
 * tools/dev-db.mjs — Node twin of bin/dev-db.php for machines without PHP CLI.
 *
 * Builds the local SQLite development database from the same fixtures
 * (tests/fixtures/{schema,seed}.sqlite.sql), splitting statements exactly the
 * way the PHP script does. Development only; never used in production.
 *
 *   node tools/dev-db.mjs [path]           # default: test-results/dev.sqlite
 *   SQLITE_PATH=/abs/path.sqlite node tools/dev-db.mjs
 */
import { DatabaseSync } from 'node:sqlite';
import fs from 'node:fs';
import path from 'node:path';

const root = path.resolve(import.meta.dirname, '..');
const target = path.resolve(process.argv[2] || process.env.SQLITE_PATH || path.join(root, 'test-results', 'dev.sqlite'));
if (!path.isAbsolute(target) || target.includes('..')) {
  console.error('SQLITE_PATH must be an absolute path without ".."');
  process.exit(1);
}
fs.mkdirSync(path.dirname(target), { recursive: true });
if (fs.existsSync(target)) fs.unlinkSync(target);

const db = new DatabaseSync(target);
db.exec('PRAGMA foreign_keys=ON');
let applied = 0, failed = 0;
for (const fixture of ['tests/fixtures/schema.sqlite.sql', 'tests/fixtures/seed.sqlite.sql']) {
  const sql = fs.readFileSync(path.join(root, fixture), 'utf8');
  for (const raw of sql.split(/;\s*\n/)) {
    const statement = raw.split('\n').filter(l => l.trim() !== '' && !l.trim().startsWith('--')).join('\n').trim();
    if (!statement) continue;
    try { db.exec(statement); applied++; }
    catch (error) { failed++; console.error(`FAILED in ${fixture}: ${statement.slice(0, 120)}\n  → ${error.message}`); }
  }
}
console.log(`SQLite database: ${target}`);
console.log(`Statements applied: ${applied}, failed: ${failed}`);
for (const table of ['users', 'posts', 'topics', 'books', 'lessons', 'media_files', 'categories', 'settings']) {
  try { console.log(`  ${table.padEnd(18)} ${db.prepare(`SELECT COUNT(*) c FROM ${table}`).get().c} rows`); }
  catch { console.log(`  ${table.padEnd(18)} missing`); failed++; }
}
db.close();
console.log('Seeded administrator: admin / TestAdmin123!@# (local testing only)');
process.exit(failed === 0 ? 0 : 1);
