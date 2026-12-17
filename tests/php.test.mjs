import test from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';

const phpCheck = spawnSync('php', ['-v'], { encoding: 'utf8' });
const hasPhp = phpCheck.status === 0;

const phpFiles = [
  'template.php',
  'public/ip.php',
  'public/webhook.php',
  'public/geoip.php',
  'public/lib/client_ip.php',
  'public/lib/logger.php',
];

test('php -l syntax check on all PHP files', { skip: !hasPhp && 'php binary not installed on PATH' }, () => {
  for (const file of phpFiles) {
    const res = spawnSync('php', ['-l', file], { encoding: 'utf8' });
    assert.equal(res.status, 0, `${file} failed php -l: ${res.stderr}`);
  }
});
