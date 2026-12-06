/**
 * Image build step (docker/renderer/Dockerfile): copies the browser files of every package in vendor.lock.json from
 * the npm ci install to the vendor folder, after checking the installed version and the sha256 of each file
 * (lib/vendor.mjs installVendorPackage). Exit 1, nothing trusted, on any difference.
 *
 *   node bin/install-vendor.mjs <vendor.lock.json> <modules dir with node_modules/> <vendor root>
 */
import { installVendorPackage, readVendorLock } from '../lib/vendor.mjs';

const [lockFile, modulesDir, vendorRoot] = process.argv.slice(2);
if (!lockFile || !modulesDir || !vendorRoot) {
  process.stderr.write('usage: node bin/install-vendor.mjs <vendor.lock.json> <modules dir> <vendor root>\n');
  process.exit(2);
}

try {
  for (const entry of await readVendorLock(lockFile)) {
    const target = await installVendorPackage(entry, { modulesDir, vendorRoot });
    process.stdout.write(`vendor: ${entry.name}@${entry.version} -> ${target} (${entry.files.map((item) => item.name).join(', ')}; sha256 checked)\n`);
  }
} catch (error) {
  process.stderr.write(`vendor install failed: ${error.message}\n`);
  process.exitCode = 1;
}
