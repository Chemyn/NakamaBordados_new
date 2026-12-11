import { copyFile, mkdir, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

export async function prepareStaticDeployment({ rootDir, buildId }) {
  const outDir = path.join(rootDir, 'out');
  const appMetadataDir = path.join(outDir, 'app');
  const checkoutPluginDir = path.join(
    outDir,
    'wp-content',
    'plugins',
    'nakama-checkout-tools',
  );
  await mkdir(appMetadataDir, { recursive: true });
  await mkdir(checkoutPluginDir, { recursive: true });
  await copyFile(path.join(rootDir, '.htaccess'), path.join(outDir, '.htaccess'));
  await copyFile(
    path.join(rootDir, 'nakama-checkout-tools.php'),
    path.join(checkoutPluginDir, 'nakama-checkout-tools.php'),
  );
  for (const file of [
    'nakama-sales-carts.php',
    'nakama-sales-carts-admin.php',
    'nakama-meta-purchase.php',
    'nakama-checkout-restock.php',
    'nakama-checkout-restock.css',
    'nakama-review-requests.php',
    'nakama-static-snapshots.php',
  ]) {
    await copyFile(path.join(rootDir, file), path.join(checkoutPluginDir, file));
  }
  // MU-plugin: medición y modo rápido del API de catálogo (apagado por defecto).
  const muPluginsDir = path.join(outDir, 'wp-content', 'mu-plugins');
  await mkdir(muPluginsDir, { recursive: true });
  await copyFile(
    path.join(rootDir, 'nakama-rest-fastpath.php'),
    path.join(muPluginsDir, 'nakama-rest-fastpath.php'),
  );
  await writeFile(
    path.join(appMetadataDir, 'web-version.json'),
    `${JSON.stringify({ buildId })}\n`,
    'utf8',
  );
}

const isDirectRun = process.argv[1]
  && path.resolve(process.argv[1]) === path.resolve(fileURLToPath(import.meta.url));

if (isDirectRun) {
  const rootDir = process.cwd();
  const buildId = process.env.NEXT_PUBLIC_BUILD_ID || 'local';
  await prepareStaticDeployment({ rootDir, buildId });
}
