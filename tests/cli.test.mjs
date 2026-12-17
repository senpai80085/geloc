import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { execFileSync, spawnSync } from 'node:child_process';

const root = process.cwd();

function findBash() {
  const candidates = [
    'C:\\Program Files\\Git\\bin\\bash.exe',
    '/bin/bash',
    '/usr/bin/bash',
  ];
  for (const c of candidates) {
    if (fs.existsSync(c)) return c;
  }
  return 'bash';
}

const bashBin = findBash();

test('geloc.sh and install.sh pass bash -n syntax check', () => {
  execFileSync(bashBin, ['-n', 'geloc.sh'], { cwd: root });
  execFileSync(bashBin, ['-n', 'install.sh'], { cwd: root });
});

test('geloc.sh --help exits 0 and documents CLI flags', () => {
  const res = spawnSync(bashBin, ['geloc.sh', '--help'], { cwd: root, encoding: 'utf8' });
  assert.equal(res.status, 0);
  assert.match(res.stdout, /--local/);
  assert.match(res.stdout, /--tunnel/);
  assert.match(res.stdout, /--port/);
  assert.match(res.stdout, /--ui-port/);
  assert.match(res.stdout, /--no-ui/);
  assert.match(res.stdout, /--setup/);
  assert.match(res.stdout, /--non-interactive/);
});

test('geloc.sh rejects invalid flags and invalid ports with exit 2', () => {
  const badFlag = spawnSync(bashBin, ['geloc.sh', '--not-a-flag'], { cwd: root, encoding: 'utf8' });
  assert.equal(badFlag.status, 2);

  const badPort = spawnSync(bashBin, ['geloc.sh', '--port', '99999'], { cwd: root, encoding: 'utf8' });
  assert.equal(badPort.status, 2);

  const badUiPort = spawnSync(bashBin, ['geloc.sh', '--ui-port', '99999'], { cwd: root, encoding: 'utf8' });
  assert.equal(badUiPort.status, 2);

  const nonNumPort = spawnSync(bashBin, ['geloc.sh', '--port=abc'], { cwd: root, encoding: 'utf8' });
  assert.equal(nonNumPort.status, 2);
});

test('static security and rebrand invariants hold across tracked files', () => {
  const gelocSh = fs.readFileSync(path.join(root, 'geloc.sh'), 'utf8');
  assert.ok(!gelocSh.includes('--no-check-certificate'));
  assert.ok(!gelocSh.includes('killall'));
  assert.ok(!gelocSh.includes('pkill'));
  assert.ok(gelocSh.includes('senpai80085'));

  const indexHtml = fs.readFileSync(path.join(root, 'index_chat.html'), 'utf8');
  assert.ok(!indexHtml.includes('flaticon.com'));
  assert.equal(fs.existsSync(path.join(root, 'payload')), false);
  assert.equal(fs.existsSync(path.join(root, 'hound.sh')), false);

  const grepRes = spawnSync(
    'git',
    ['grep', '-niE', 'hound|techchip|anil|parashar', '--', ':!.planning', ':!.git', ':!tests/cli.test.mjs'],
    { cwd: root, encoding: 'utf8' }
  );
  assert.equal(grepRes.stdout.trim(), '', `Found legacy brand/author references:\n${grepRes.stdout}`);
});
