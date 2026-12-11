import assert from 'node:assert/strict';
import { mkdtemp, mkdir, readFile, writeFile } from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';

import { prepareStaticDeployment } from '../scripts/prepare-static-deployment.mjs';

const pluginModules = [
  'nakama-sales-carts.php',
  'nakama-sales-carts-admin.php',
  'nakama-meta-purchase.php',
  'nakama-checkout-restock.php',
  'nakama-checkout-restock.css',
  'nakama-review-requests.php',
  'nakama-static-snapshots.php',
];

test('packages server rules, the checkout plugin, and a readable version with the static export', async () => {
  const rootDir = await mkdtemp(path.join(os.tmpdir(), 'nakama-deploy-'));
  await mkdir(path.join(rootDir, 'out'), { recursive: true });
  await writeFile(path.join(rootDir, '.htaccess'), '# cache rules\n', 'utf8');
  await writeFile(path.join(rootDir, 'nakama-checkout-tools.php'), '<?php // checkout tools\n', 'utf8');
  await writeFile(path.join(rootDir, 'nakama-rest-fastpath.php'), '<?php // fast path\n', 'utf8');
  for (const file of pluginModules) {
    await writeFile(path.join(rootDir, file), file, 'utf8');
  }

  await prepareStaticDeployment({ rootDir, buildId: 'commit-abc123' });

  assert.equal(await readFile(path.join(rootDir, 'out', '.htaccess'), 'utf8'), '# cache rules\n');
  assert.equal(
    await readFile(
      path.join(
        rootDir,
        'out',
        'wp-content',
        'plugins',
        'nakama-checkout-tools',
        'nakama-checkout-tools.php',
      ),
      'utf8',
    ),
    '<?php // checkout tools\n',
  );
  assert.deepEqual(
    JSON.parse(await readFile(path.join(rootDir, 'out', 'app', 'web-version.json'), 'utf8')),
    { buildId: 'commit-abc123' },
  );
  assert.equal(
    await readFile(path.join(rootDir, 'out', 'wp-content', 'mu-plugins', 'nakama-rest-fastpath.php'), 'utf8'),
    '<?php // fast path\n',
  );
  for (const file of pluginModules) {
    const pluginDir = path.join(rootDir, 'out', 'wp-content', 'plugins', 'nakama-checkout-tools');
    assert.equal(await readFile(path.join(pluginDir, file), 'utf8'), file);
  }
});
