import assert from 'node:assert/strict'
import { JSDOM } from 'jsdom'
import { User, base, metrics } from './client.mjs'
import { NextcloudSearchService } from '../../src/integrations/nextcloud/search.ts'

globalThis.DOMParser = new JSDOM('').window.DOMParser
const alice = new User('pilot-alice'), bob = new User('pilot-bob')
await alice.login(); await bob.login()
const folder = `search-security-${Date.now()}`
assert.equal((await alice.dav(folder,'MKCOL')).status,201)
const scope = `nextcloud:files:${await alice.id(folder)}`
const file = folder+'/Shared supplier contract.md'
assert.equal((await alice.dav(file,'PUT','# Synthetic contract\nTermination notice: 30 days.')).status,201)
const id = await alice.id(file)
const signal = new AbortController().signal
const a = new NextcloudSearchService(alice.files()), b = new NextcloudSearchService(bob.files())
const found = await a.search({query:'Shared supplier',scope},signal)
assert.equal(found.results[0].resource_id,`nextcloud:files:${id}`)
assert.equal((await b.search({query:folder},signal)).results.length,0)
assert.deepEqual(await bob.api('/search/resolve',{resourceIds:[`nextcloud:files:${id}`]}),[])
const share = await alice.ocs('/apps/files_sharing/api/v1/shares','POST',new URLSearchParams({path:'/'+file,shareType:'0',shareWith:'pilot-bob',permissions:'1'}))
const shared = await b.search({query:'Shared supplier contract'},signal)
assert.ok(shared.results.some(result=>result.resource_id===`nextcloud:files:${id}`))
const passage = await b.inFile(`nextcloud:files:${id}`,'termination','exact_phrase',10,signal)
assert.ok(passage.matches[0].excerpt.includes('30 days'))
const oldContext = b.cache.get(`nextcloud:files:${id}`).context
await alice.ocs('/apps/files_sharing/api/v1/shares/'+share.id,'DELETE')
await assert.rejects(b.inFile(`nextcloud:files:${id}`,'termination','exact_phrase',10,signal),/revoked/)
assert.equal(b.cache.size,0)
assert.equal((await b.search({query:'Shared supplier contract'},signal)).results.length,0)
await bob.api('/context/read',{contextId:oldContext.id},404)

for(const name of ['100% real_plan.md','100X realXplan.md','Überblick & <Plan>.md']) assert.equal((await alice.dav(folder+'/'+name,'PUT','# Search fixture')).status,201)
assert.equal((await a.search({query:'100%',scope},signal)).results.length,1)
assert.equal((await a.search({query:'real_',scope},signal)).results.length,1)
const favorite = '<d:propertyupdate xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:set><d:prop><oc:favorite>1</oc:favorite></d:prop></d:set></d:propertyupdate>'
assert.equal((await alice.dav(file,'PROPPATCH',favorite,{'Content-Type':'text/xml'})).status,207)
assert.equal((await a.search({scope,favorites_only:true},signal)).results[0].resource_id,`nextcloud:files:${id}`)
const serverVersion = await (await alice.request('/status.php')).json()
if (serverVersion.version.split('.')[0] >= 35) assert.ok((await a.search({scope,created_after:'2026-01-01T00:00:00.000Z'},signal)).results.length >= 1)
else await alice.api('/search/plan',{filters:{scope,created_after:'2026-01-01T00:00:00.000Z'}},422)

const first = await a.search({scope,sort_by:'name',sort_direction:'asc',limit:2},signal)
assert.ok(first.next_cursor)
const second = await a.search({scope,sort_by:'name',sort_direction:'asc',limit:2,cursor:first.next_cursor},signal)
assert.ok(second.results.length > 0)
assert.ok(second.results.every(row=>!first.results.some(old=>old.resource_id===row.resource_id)))
await alice.api('/search/plan',{filters:{scope,sort_by:'name',sort_direction:'asc',limit:2,cursor:first.next_cursor+'x'}},400)
await alice.api('/search/plan',{filters:{scope,sort_by:'name',sort_direction:'asc',limit:3,cursor:first.next_cursor}},400)
const anotherSession = new User('pilot-alice'); await anotherSession.login()
await anotherSession.api('/search/plan',{filters:{scope,sort_by:'name',sort_direction:'asc',limit:2,cursor:first.next_cursor}},400)

// The AI marks on files are always on, and this fixture has no Fadenstack sign-in to sign them: a nested create is
// refused before a preview and nothing is saved. The create protocol is covered by the unit tests and the governed run.
const c = await alice.files().select(Number(scope.split(':').at(-1)))
await alice.api('/proposals',{contextId:c.id,operation:'create',filename:'Approved nested summary.md',content:'# Approved nested summary'},401)
assert.equal((await alice.dav(folder+'/Approved nested summary.md','GET')).status,404)
console.log(`Search/share/cursor/write-refusal security assertions passed on ${base}; ${metrics.checks} authenticated API checks. Fixtures retained: ${folder}`)
