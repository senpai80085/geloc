import test from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';

const phpCheck = spawnSync('php', ['-v'], { encoding: 'utf8' });
const hasPhp = phpCheck.status === 0;

const phpFiles = [
  'template.php',
  'public/ip.php',
  'public/router.php',
  'public/webhook.php',
  'public/geoip.php',
  'public/lib/client_ip.php',
  'public/lib/logger.php',
  'dashboard/api/analytics.php',
  'dashboard/api/control.php',
  'dashboard/api/logs.php',
  'dashboard/api/pages.php',
  'dashboard/api/setup.php',
  'dashboard/lib/system.php',
];

test('php -l syntax check on all PHP files', { skip: !hasPhp && 'php binary not installed on PATH' }, () => {
  for (const file of phpFiles) {
    const res = spawnSync('php', ['-l', file], { encoding: 'utf8' });
    assert.equal(res.status, 0, `${file} failed php -l: ${res.stderr}`);
  }
});

test('dashboard/api/analytics.php returns valid JSON payload', { skip: !hasPhp && 'php binary not installed on PATH' }, () => {
  const res = spawnSync('php', ['dashboard/api/analytics.php'], { encoding: 'utf8' });
  assert.equal(res.status, 0, res.stderr);
  const parsed = JSON.parse(res.stdout);
  assert.ok(parsed.kpis);
  assert.ok(Array.isArray(parsed.sessions));
});

test('dashboard/api/pages.php lists built-in default page', { skip: !hasPhp && 'php binary not installed on PATH' }, () => {
  const res = spawnSync('php', ['dashboard/api/pages.php'], { encoding: 'utf8' });
  assert.equal(res.status, 0, res.stderr);
  const parsed = JSON.parse(res.stdout);
  assert.ok(Array.isArray(parsed.pages));
  assert.ok(parsed.pages.some((p) => p.id === 'default' && p.builtin === true));
});

test('dashboard/api/control.php returns valid control state JSON', { skip: !hasPhp && 'php binary not installed on PATH' }, () => {
  const res = spawnSync('php', ['dashboard/api/control.php'], { encoding: 'utf8' });
  assert.equal(res.status, 0, res.stderr);
  const parsed = JSON.parse(res.stdout);
  assert.equal(typeof parsed.service_running, 'boolean');
  assert.equal(typeof parsed.tunnel_running, 'boolean');
  assert.equal(typeof parsed.tunnel_status, 'string');
  assert.equal(typeof parsed.dns_verified, 'boolean');
  assert.equal(typeof parsed.tunnel_provider, 'string');
  assert.equal(typeof parsed.tracking_enabled, 'boolean');
});

test('dashboard/api/logs.php returns valid logs and highlights JSON', { skip: !hasPhp && 'php binary not installed on PATH' }, () => {
  const res = spawnSync('php', ['dashboard/api/logs.php'], { encoding: 'utf8' });
  assert.equal(res.status, 0, res.stderr);
  const parsed = JSON.parse(res.stdout);
  assert.equal(parsed.source, 'app');
  assert.ok(parsed.highlights && Array.isArray(parsed.highlights.errors));
  assert.ok(Array.isArray(parsed.highlights.warnings));
});

test('dashboard/api/setup.php detects OS and returns prerequisite status', { skip: !hasPhp && 'php binary not installed on PATH' }, () => {
  const res = spawnSync('php', ['dashboard/api/setup.php'], { encoding: 'utf8' });
  assert.equal(res.status, 0, res.stderr);
  const parsed = JSON.parse(res.stdout);
  assert.ok(parsed.os);
  assert.ok(parsed.installer === 'install.ps1' || parsed.installer === 'install.sh');
  assert.ok(parsed.checks && typeof parsed.checks.php === 'boolean');
});
