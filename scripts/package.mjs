import { cp, mkdir, mkdtemp, readdir, readFile, writeFile } from 'node:fs/promises'
import { join } from 'node:path'
import { execFileSync } from 'node:child_process'

const id = 'fadenstack_agent'
const version = JSON.parse(await readFile('package.json', 'utf8')).version
await mkdir('build', { recursive: true })
const stage = await mkdtemp(join('build', 'package-'))
const app = join(stage, id)
await mkdir(app)
if (!(await readFile('composer.lock')).equals(await readFile('build/php-runtime/composer.lock'))) throw new Error('Prepare production PHP dependencies from the current lock before packaging.')
const phpLock = JSON.parse(await readFile('composer.lock', 'utf8'))
const phpInstalled = JSON.parse(await readFile('build/php-runtime/vendor/composer/installed.json', 'utf8'))
if (phpInstalled.dev !== false || JSON.stringify(phpInstalled.packages.map(p => p.name).sort()) !== JSON.stringify(phpLock.packages.map(p => p.name).sort())) throw new Error('Package only the exact production PHP dependency set.')
await cp('build/php-runtime/vendor', join(app, 'vendor'), { recursive: true })
for (const item of ['appinfo', 'lib', 'templates', 'img', 'js', 'css', 'dist', 'l10n', 'docs', 'contracts', 'src', 'tests', 'vite.config.ts', 'vitest.config.ts', 'tsconfig.json', 'eslint.config.js', 'stylelint.config.cjs', '.php-cs-fixer.dist.php', 'README.md', 'LICENSE', 'SECURITY.md', 'CHANGELOG.md', 'composer.json', 'composer.lock', 'package.json', 'package-lock.json']) {
  await cp(item, join(app, item), { recursive: true, filter: source => !source.endsWith('.map') })
}
await mkdir(join(app, 'scripts'))
await cp('scripts/package.mjs', join(app, 'scripts', 'package.mjs'))
await cp('scripts/prepare-php.mjs', join(app, 'scripts', 'prepare-php.mjs'))
await cp('scripts/clean.mjs', join(app, 'scripts', 'clean.mjs'))
await cp('scripts/command-sdk.ts', join(app, 'scripts', 'command-sdk.ts'))
await cp('scripts/l10n.mjs', join(app, 'scripts', 'l10n.mjs'))
await cp('scripts/seed-search.mjs', join(app, 'scripts', 'seed-search.mjs'))
const attribution = join(app, 'third-party')
await cp('scripts/configure-pilot-cors.py', join(app, 'scripts', 'configure-pilot-cors.py'))
await mkdir(attribution)
const lock = JSON.parse(await readFile('package-lock.json', 'utf8'))
const inventory = []
for (const dependency of JSON.parse(await readFile('composer.lock', 'utf8')).packages) inventory.push(`PHP ${dependency.name}: ${dependency.version}; ${dependency.license.join(', ')}`)
for (const [path, metadata] of Object.entries(lock.packages)) {
  // npm 11 marks what only an optional peer reaches (sass's watcher under vite) as optional; production never installs it.
  if (!path.startsWith('node_modules/') || metadata.dev || metadata.devOptional || (metadata.optional && metadata.peer)) continue
  const name = path.replaceAll('node_modules/', '').replaceAll('/', '_')
  // The lock omits some licences; the package's own manifest then names it.
  const declared = metadata.license || await readFile(join(path, 'package.json'), 'utf8').then(text => JSON.parse(text).license, () => undefined)
  const license = typeof declared === 'string' ? declared : declared?.type
  // fsevents, the optional macOS file watcher under vite and rollup, names its licence only in its own manifest, which a
  // Linux or Windows build does not install; no copy of it ships. Any other package without a licence stops the package.
  const absent = metadata.optional && metadata.os && !metadata.os.includes(process.platform) ? `not installed (optional, ${metadata.os.join(', ')} only)` : undefined
  if (!license && !absent) throw new Error(`${path} names no licence in the lock or its manifest: review it before packaging.`)
  inventory.push(`${path}: ${metadata.version}; ${license || absent}`)
  for (const file of await readdir(path).catch(() => [])) {
    if (/^(license|licence|notice|copyright)(\.|$)/i.test(file)) await cp(join(path, file), join(attribution, `${name}-${file}`), { recursive: true })
  }
}
// webdav's npm package ships a prebuilt browser file, and the app ships that file. It holds its own copies of some libraries,
// in versions this app's lock does not name. The inventory lists them, and a lock file of their own brings them into the SBOM.
const bundle = JSON.parse(await readFile('scripts/webdav-bundle/parts.json', 'utf8'))
const webdav = lock.packages['node_modules/webdav']?.version
if (webdav !== bundle.webdav) throw new Error(`scripts/webdav-bundle lists the parts of webdav ${bundle.webdav}, the lock has ${webdav}: list the new version's parts and review .vex/openvex.json before packaging.`)
const parts = Object.entries(bundle.packages)
for (const [name, part] of parts) inventory.push(`node_modules/webdav/dist/web/index.js contains ${name}: ${part.version}; ${part.license}`)
const bundled = join(attribution, 'webdav-bundle')
await mkdir(bundled)
for (const file of await readdir('scripts/webdav-bundle')) if (file.startsWith('LICENSE-')) await cp(join('scripts/webdav-bundle', file), join(bundled, file))
await writeFile(join(bundled, 'package-lock.json'), JSON.stringify({
  name: 'webdav-bundle', version: bundle.webdav, lockfileVersion: 3, requires: true,
  packages: { '': { name: 'webdav-bundle', version: bundle.webdav }, ...Object.fromEntries(parts.map(([name, part]) => [`node_modules/${name}`, part])) },
}, null, 2) + '\n')
await writeFile(join(attribution, 'inventory.txt'), inventory.sort().join('\n') + '\n')
const output = join('build', `${id}-${version}.tar.gz`)
execFileSync('tar', ['-czf', output, '-C', stage, id], { stdio: 'inherit' })
console.log(`Installable app: ${output}`)
