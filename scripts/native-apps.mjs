// A throw-away Nextcloud with the six apps the agent reads, for the contract tests (tests/integration/native-apps.mjs).
//
//   node scripts/native-apps.mjs up <32..35>     start it, install this app and the newest version of each app
//   node scripts/native-apps.mjs down <32..35>   stop it; the container goes with everything in it
//
// NATIVE_APPS_PACKAGES  a folder of app packages (<app>-<version>.tar.gz with SHA256SUMS): install these, checked, and
//                       download nothing. Without it the App Store installs the newest version for that Nextcloud.
// NATIVE_APPS_PORT      the local port (default 8100 + version); NATIVE_APPS_LABEL  a docker label key=value.
// NATIVE_APPS_SHORT_ADDRESSES=off  run without short addresses (no htaccess.RewriteBase), as many installations do.
// Local development only: the instance listens on 127.0.0.1, with disposable fixture passwords.
import { execFileSync } from 'node:child_process'
import { createHash } from 'node:crypto'
import { existsSync, readFileSync } from 'node:fs'
import { join, resolve } from 'node:path'

const [command, version] = process.argv.slice(2)
if (!['up', 'down'].includes(command) || !['32', '33', '34', '35'].includes(version)) {
	throw new Error('Usage: node scripts/native-apps.mjs up|down 32|33|34|35')
}
const APPS = ['notes', 'deck', 'bookmarks', 'forms', 'tables', 'collectives']
// The newest store version per Nextcloud on 22 December 2026, for an offline run from NATIVE_APPS_PACKAGES.
const NEWEST = {
	32: { notes: '5.0.2', deck: '1.16.9', bookmarks: '16.2.8', forms: '5.3.11', tables: '1.0.10', collectives: '4.7.1' },
	33: { notes: '6.1.2', deck: '1.17.8', bookmarks: '16.2.8', forms: '5.5.1', tables: '2.5.0', collectives: '4.9.0' },
	34: { notes: '6.1.2', deck: '1.18.7', bookmarks: '16.2.8', forms: '5.5.1', tables: '2.5.0', collectives: '4.9.0' },
	35: { notes: '6.1.2', deck: '1.19.3', bookmarks: '17.0.3', forms: '5.5.1', tables: '2.5.0', collectives: '4.9.0' },
}
const name = `native-apps-nc${version}`
const port = process.env.NATIVE_APPS_PORT || String(8100 + Number(version))
const root = resolve(import.meta.dirname, '..')
const docker = (args, options = {}) => execFileSync('docker', args, { encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'], ...options })
const occ = (...args) => docker(['exec', '-u', 'www-data', name, 'php', 'occ', ...args])

if (command === 'down') {
	// With -v: the image's volume for /var/www/html goes with the container, so test runs leave no volumes behind.
	try { docker(['rm', '-f', '-v', name]) } catch { /* already gone */ }
	console.log(`Removed ${name}.`)
	process.exit(0)
}

const label = process.env.NATIVE_APPS_LABEL ? ['--label', process.env.NATIVE_APPS_LABEL] : []
docker(['run', '-d', '--rm', '--name', name, ...label, '-p', `127.0.0.1:${port}:80`, '-e', 'SQLITE_DATABASE=nextcloud',
	'-e', 'NEXTCLOUD_ADMIN_USER=pilot-admin', '-e', 'NEXTCLOUD_ADMIN_PASSWORD=local-pilot-only', '-e', 'NEXTCLOUD_TRUSTED_DOMAINS=localhost 127.0.0.1',
	`nextcloud:${version}-apache`])
let installed = false
for (let i = 0; i < 120 && !installed; i++) {
	try { installed = JSON.parse(occ('status', '--output=json')).installed === true } catch { /* still starting */ }
	if (!installed) await new Promise((done) => setTimeout(done, 2000))
}
if (!installed) throw new Error(`${name} did not finish its installation.`)
const nextcloud = JSON.parse(occ('status', '--output=json')).versionstring
console.log(`Nextcloud ${nextcloud} on http://localhost:${port}`)
occ('app:disable', 'firstrunwizard')
occ('config:system:set', 'auth.bruteforce.protection.enabled', '--value=false', '--type=boolean')
occ('config:system:set', 'ratelimit.protection.enabled', '--value=false', '--type=boolean')
if (process.env.NATIVE_APPS_SHORT_ADDRESSES === 'off') {
	// The image turns short addresses on; without them an app's route answers only through index.php.
	docker(['exec', name, 'rm', '-f', '/var/www/html/config/apache-pretty-urls.config.php'])
	try { occ('config:system:delete', 'htaccess.RewriteBase') } catch { /* not set */ }
	occ('maintenance:update:htaccess')
	const rewrite = docker(['exec', name, 'sh', '-c', 'grep -c "^ *RewriteBase" /var/www/html/.htaccess || true']).trim()
	console.log(`Short addresses off (RewriteBase lines in .htaccess: ${rewrite})`)
}

// This app, as the server runs it.
docker(['exec', name, 'mkdir', '-p', '/var/www/html/custom_apps/fadenstack_agent'])
// The panel's build (js, css) is copied when it exists; the contract tests call the server's routes and do not need it.
for (const part of ['appinfo', 'lib', 'templates', 'img', 'l10n', 'vendor', 'composer.json', ...['js', 'css'].filter((built) => existsSync(join(root, built)))]) {
	docker(['cp', join(root, part), `${name}:/var/www/html/custom_apps/fadenstack_agent/${part}`])
}

// The six apps: checked packages, or the App Store's newest version for this Nextcloud.
const packages = process.env.NATIVE_APPS_PACKAGES
if (packages) {
	const sums = Object.fromEntries(readFileSync(join(packages, 'SHA256SUMS'), 'utf8').trim().split('\n').map((line) => line.trim().split(/\s+\*?/).reverse()))
	let newest = NEWEST[version]
	// Deck 1.19.3 needs Nextcloud 35.0.2 or later.
	if (version === '35' && /^35\.0\.[01]$/.test(nextcloud)) newest = { ...newest, deck: '1.19.0' }
	for (const app of APPS) {
		const file = `${app}-${newest[app]}.tar.gz`
		const bytes = readFileSync(join(packages, file))
		if (createHash('sha256').update(bytes).digest('hex') !== sums[file]) throw new Error(`${file} does not match SHA256SUMS.`)
		docker(['cp', join(packages, file), `${name}:/tmp/${file}`])
		docker(['exec', name, 'sh', '-c', `tar -xzf /tmp/${file} -C /var/www/html/custom_apps && rm /tmp/${file}`])
	}
} else {
	occ('config:system:set', 'appstoreenabled', '--value=true', '--type=boolean')
	for (const app of APPS) occ('app:install', '--keep-disabled', app)
}
docker(['exec', name, 'chown', '-R', 'www-data:www-data', '/var/www/html/custom_apps'])
for (const app of [...APPS, 'fadenstack_agent']) occ('app:enable', app)
const enabled = JSON.parse(occ('app:list', '--output=json')).enabled
console.log(Object.fromEntries(APPS.map((app) => [app, enabled[app]])))

// The agent in development mode: the six apps are not released yet (Configuration::RELEASED_PROVIDERS).
for (const [key, value] of Object.entries({ server_url: 'https://fadenstack.example.invalid', agent: 'nextcloud-agent', integration_enabled: '1',
	development: '1', provider_reads_enabled: '1' })) {
	occ('config:app:set', 'fadenstack_agent', key, `--value=${value}`)
}
for (const user of ['pilot-alice', 'pilot-bob']) {
	docker(['exec', '-u', 'www-data', '-e', 'OC_PASS=local-pilot-user', name, 'php', 'occ', 'user:add', '--password-from-env', `--display-name=${user === 'pilot-alice' ? 'Alice' : 'Bob'}`, user])
}
console.log(`Ready: NEXTCLOUD_URL=http://localhost:${port} NATIVE_APPS_CONTAINER=${name}`)
