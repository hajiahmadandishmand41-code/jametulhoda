import fs from 'node:fs';
import assert from 'node:assert/strict';

const workflow = fs.readFileSync('.github/workflows/production-e2e.yml', 'utf8');
const probe = fs.readFileSync('tests/production-probe.mjs', 'utf8');

assert.ok(!workflow.includes('jametulhoda-git-{0}'), 'never invent a hostname from a branch containing slashes');
assert.match(workflow, /sha: process\.env\.DEPLOYMENT_SHA/, 'select deployment by exact commit');
assert.match(workflow, /status\.environment_url/, 'use deployment platform URL');
assert.match(workflow, /PIPESTATUS\[0\]/, 'tee must not hide the probe exit code');
assert.match(workflow, /probe_status=inconclusive/, 'WAF interruption must be reported as inconclusive');
assert.match(workflow, /steps\.probe\.outputs\.probe_status == 'failed'/, 'real application probe failures must still fail the job');
assert.match(workflow, /TEST_BASE_URL: \$\{\{ needs\.probe\.outputs\.url \}\}/, 'authenticated audit targets the same deployment');
assert.match(probe, /process\.exit\(failed\.length \? 1 : 78\)/, 'WAF or request-budget interruption has a distinct non-success exit code');
assert.match(probe, /vercel security checkpoint|vercel attack challenge/i, 'recognize Vercel challenge responses');
assert.match(probe, /Supabase CORS permits the direct signed PUT headers/, 'probe the actual signed PUT preflight');
assert.match(probe, /SUPABASE_STORAGE_ORIGIN/, 'Storage CORS probe must be pointed at the project Storage host');
assert.match(workflow, /PROBE_SITE_ORIGIN: 'https:\/\/jametulhoda\.vercel\.app'/, 'check CORS for the actual public site origin');
assert.doesNotMatch(probe, /process\.exit\(0\).*challenge/i, 'never turn a WAF interruption into a successful probe');
assert.doesNotMatch(probe, /\/includes\/auth\.php|\/includes\/storage\.php/, 'do not send exploit-scanner-like source-path probes to the live WAF');
assert.match(workflow, /JHD_ADMIN_IDENTIFIER/, 'authenticated E2E must remain credential-gated');

console.log('15 production probe and workflow contract checks passed');
