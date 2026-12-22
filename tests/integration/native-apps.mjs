// Contract tests: our requests and the answer shapes fit the installed versions of Notes, Deck, Bookmarks, Forms, Tables
// and Collectives, on a real Nextcloud. Start one with `node scripts/native-apps.mjs up <32..35>`, then run
//   NEXTCLOUD_URL=http://localhost:<port> NATIVE_APPS_CONTAINER=native-apps-nc<v> node tests/integration/native-apps.mjs
// The data is made up. The two people and their passwords are disposable fixtures of the local instance.
import assert from 'node:assert/strict'
import { execFileSync } from 'node:child_process'
import { metrics, User } from './client.mjs'

const container = process.env.NATIVE_APPS_CONTAINER ?? ''
assert.match(container, /^native-apps-nc3[2-5]$/, 'Name the instance that scripts/native-apps.mjs started.')
const occ = (...args) => execFileSync('docker', ['exec', '-u', 'www-data', container, 'php', 'occ', ...args], { encoding: 'utf8' })
const installed = JSON.parse(occ('app:list', '--output=json')).enabled
const APIS = { notes: 'notes-v1', deck: 'deck-v1.0', bookmarks: 'bookmarks-api', forms: 'forms-v3', tables: 'tables-v1', collectives: 'collectives-v1.0' }
console.log(`Nextcloud ${JSON.parse(occ('status', '--output=json')).versionstring}:`, Object.fromEntries(Object.keys(APIS).map((app) => [app, installed[app]])))

const alice = new User('pilot-alice')
const bob = new User('pilot-bob')
await alice.login()
await bob.login()

/** A native app's own route, as its web page calls it. */
async function native(user, method, path, body, expected = [200, 201]) {
	const response = await user.request(path, { method, headers: { 'OCS-APIRequest': 'true', Accept: 'application/json', 'Content-Type': 'application/json' },
		body: body === undefined ? undefined : JSON.stringify(body) })
	const text = await response.text()
	assert.ok(expected.includes(response.status), `${method} ${path}: ${response.status} ${text.slice(0, 300)}`)
	const data = text ? JSON.parse(text) : null
	return data?.ocs ? data.ocs.data : data
}
const read = (user, route, body, expected = 200) => user.api(route, body, expected)
const check = (name, fn) => { fn(); metrics.checks++; console.log('ok', name) }

// Made-up data in each app, as Alice.
const notes = []
for (let i = 0; i < 55; i++) {
	notes.push((await native(alice, 'POST', '/index.php/apps/notes/api/v1/notes', { title: `Note ${String(i).padStart(2, '0')}`, content: `# Note ${i}\n\nText of note ${i}.`, category: i % 2 ? 'Work' : '' })).id)
}
// One long note, read in parts; and one category each that Alice shares with Bob later.
const LONG = `# Long note\n\n${'abcdefghij'.repeat(12000)}`
const longNote = (await native(alice, 'POST', '/index.php/apps/notes/api/v1/notes', { title: 'Long note', content: LONG, category: 'Archive' })).id
const TEAM = '# Shared plan\n\nThe text Bob may not download.'
const OPEN = '# Open plan\n\nThe text Bob may read.'
await native(alice, 'POST', '/index.php/apps/notes/api/v1/notes', { title: 'Shared plan', content: TEAM, category: 'Team' })
await native(alice, 'POST', '/index.php/apps/notes/api/v1/notes', { title: 'Open plan', content: OPEN, category: 'Open' })
const deck = '/index.php/apps/deck/api/v1.0'
const board = (await native(alice, 'POST', `${deck}/boards`, { title: 'Launch', color: '0082c9' })).id
const privateBoard = (await native(alice, 'POST', `${deck}/boards`, { title: 'Private plan', color: '0082c9' })).id
await native(alice, 'POST', `${deck}/boards/${board}/acl`, { type: 0, participant: 'pilot-bob', permissionEdit: false, permissionShare: false, permissionManage: false })
const stack = (await native(alice, 'POST', `${deck}/boards/${board}/stacks`, { title: 'To do', order: 0 })).id
const doneStack = (await native(alice, 'POST', `${deck}/boards/${board}/stacks`, { title: 'Done', order: 1 })).id
const card = (await native(alice, 'POST', `${deck}/boards/${board}/stacks/${stack}/cards`, { title: 'Book the room', type: 'plain', order: 1, description: 'Room 12.', duedate: '2027-01-11T09:00:00+00:00' })).id
await native(alice, 'POST', `${deck}/boards/${board}/stacks/${doneStack}/cards`, { title: 'Send the invitation', type: 'plain', order: 1 })
// Bob is assigned to the card, which gets the board's first label.
await native(alice, 'PUT', `${deck}/boards/${board}/stacks/${stack}/cards/${card}/assignUser`, { userId: 'pilot-bob' })
const label = (await native(alice, 'GET', `${deck}/boards/${board}`)).labels[0]
await native(alice, 'PUT', `${deck}/boards/${board}/stacks/${stack}/cards/${card}/assignLabel`, { labelId: label.id })
// A board with more cards than one answer shows.
const bigBoard = (await native(alice, 'POST', `${deck}/boards`, { title: 'Big board', color: '0082c9' })).id
const bigStack = (await native(alice, 'POST', `${deck}/boards/${bigBoard}/stacks`, { title: 'Many', order: 0 })).id
for (let i = 0; i < 55; i++) await native(alice, 'POST', `${deck}/boards/${bigBoard}/stacks/${bigStack}/cards`, { title: `Card ${i}`, type: 'plain', order: i })
for (let i = 0; i < 55; i++) {
	await native(alice, 'POST', '/index.php/apps/bookmarks/bookmark', { url: `https://example.invalid/page-${i}`, title: `Page ${i}`, description: '', tags: i % 5 ? [] : ['docs'] })
}
// A bookmark whose address carries a user name and password.
await native(alice, 'POST', '/index.php/apps/bookmarks/bookmark', { url: 'https://reader:fixture-secret@example.invalid/private', title: 'Private page', description: '', tags: [] })
const formsBase = '/ocs/v2.php/apps/forms/api/v3/forms'
const form = (await native(alice, 'POST', formsBase, {})).id
await native(alice, 'PATCH', `${formsBase}/${form}`, { keyValuePairs: { title: 'Lunch order', description: 'For the workshop' } })
const question = (await native(alice, 'POST', `${formsBase}/${form}/questions`, { type: 'multiple_unique', text: 'Which menu?' })).id
await native(alice, 'POST', `${formsBase}/${form}/questions/${question}/options`, { optionTexts: ['Soup', 'Salad'] })
const allergies = (await native(alice, 'POST', `${formsBase}/${form}/questions`, { type: 'short', text: 'Allergies?' })).id
// A form Alice keeps to herself; the first one she shares with Bob, who answers it.
const privateForm = (await native(alice, 'POST', formsBase, {})).id
await native(alice, 'PATCH', `${formsBase}/${privateForm}`, { keyValuePairs: { title: 'Private survey' } })
await native(alice, 'POST', `${formsBase}/${form}/shares`, { shareType: 0, shareWith: 'pilot-bob', permissions: ['submit'] })
await native(bob, 'POST', `${formsBase}/${form}/submissions`, { answers: { [allergies]: ['fixture-answer-nuts'] } })
const tablesBase = '/index.php/apps/tables/api/1'
const table = (await native(alice, 'POST', `${tablesBase}/tables`, { title: 'Suppliers', emoji: '', template: 'custom' })).id
const column = (await native(alice, 'POST', `${tablesBase}/tables/${table}/columns`, { title: 'Name', type: 'text', subtype: 'line', mandatory: false })).id
const stage = (await native(alice, 'POST', `${tablesBase}/tables/${table}/columns`, { title: 'Stage', type: 'selection', subtype: '', mandatory: false,
	selectionOptions: JSON.stringify([{ id: 1, label: 'Offer' }, { id: 2, label: 'Order' }]) })).id
// A people column: its cells hold user IDs and display names. A link column: Tables keeps a link as JSON text.
const owner = (await native(alice, 'POST', `${tablesBase}/tables/${table}/columns`, { title: 'Owner', type: 'usergroup', subtype: '', mandatory: false })).id
const site = (await native(alice, 'POST', `${tablesBase}/tables/${table}/columns`, { title: 'Site', type: 'text', subtype: 'link', textAllowedPattern: 'url', mandatory: false })).id
const links = [{ title: 'Our site', value: 'https://reader:fixture-secret@example.org/desc', providerId: 'url' }, { title: 'https://example.org', value: 'https://example.org', providerId: 'url' }]
for (let i = 0; i < 20; i++) {
	await native(alice, 'POST', `${tablesBase}/tables/${table}/rows`, { data: { [column]: `Supplier ${i}`, [stage]: i % 2 ? 2 : 1,
		...(i ? {} : { [owner]: [{ id: 'pilot-bob', type: 0 }] }), ...(i < 2 ? { [site]: JSON.stringify(links[i]) } : {}) } })
}
const privateTable = (await native(alice, 'POST', `${tablesBase}/tables`, { title: 'Private numbers', emoji: '', template: 'custom' })).id
await native(alice, 'POST', `${tablesBase}/tables/${table}/shares`, { receiver: 'pilot-bob', receiverType: 'user', permissionRead: true, permissionCreate: false,
	permissionUpdate: false, permissionDelete: false, permissionManage: false })
// Alice's collective Handbook, with Bob as a member (its team), and her own collective Private notes.
const collectivesBase = '/ocs/v2.php/apps/collectives/api/v1.0/collectives'
const handbook = (await native(alice, 'POST', collectivesBase, { name: 'Handbook' })).collective
const collective = handbook.id
const privateCollective = (await native(alice, 'POST', collectivesBase, { name: 'Private notes' })).collective.id
await native(alice, 'POST', `/ocs/v2.php/apps/circles/circles/${handbook.circleId}/members`, { userId: 'pilot-bob', type: 1 })
const root = (await native(alice, 'GET', `${collectivesBase}/${collective}/pages`)).pages[0].id
// A page's text is its Markdown file, written as the Text editor saves it.
const writePage = async (title, text) => {
	const page = (await native(alice, 'POST', `${collectivesBase}/${collective}/pages/${root}`, { title })).page
	const put = await alice.dav([page.collectivePath, page.filePath, page.fileName].filter(Boolean).join('/'), 'PUT', text)
	assert.ok([201, 204].includes(put.status), `PUT ${title}: ${put.status}`)
	return page.id
}
const TRAVEL = '# Travel rules\n\nTrains first. Flights need a reason.\n'
const travelPage = await writePage('Travel rules', TRAVEL)
const LONG_PAGE = Array.from({ length: 12000 }, (_, i) => `Rule ${i}.`.padEnd(10, ' ')).join('')
const longPage = await writePage('Long handbook', LONG_PAGE)

// The administrator turns the six apps on for reading (development apps are set with occ, as the settings page keeps them).
const section = (collections) => ({ enabled: true, collections, sourceClass: 'standard' })
occ('config:app:set', 'fadenstack_agent', 'provider_policy', `--value=${JSON.stringify({ version: 1, notes: section(['personal']), bookmarks: section(['personal']),
	forms: section(['personal']), collectives: section(['personal']), deck: section(['personal']), tables: section(['personal']) })}`)

// The installed version of each app is one the agent reads, under its one API name, and it only reads.
// The web server may keep the earlier settings for a short while (its local cache), so wait until they arrive.
let providers = []
for (let i = 0; i < 60 && Object.keys(APIS).some((app) => !providers.some((p) => p.provider === app)); i++) {
	if (i) await new Promise((done) => setTimeout(done, 2000))
	providers = (await read(alice, '/providers/capabilities', {})).providers
}
for (const [app, api] of Object.entries(APIS)) {
	check(`${app} ${installed[app]} is offered for reading as ${api}`, () => {
		const entry = providers.find((p) => p.provider === app)
		assert.ok(entry, `${app} is missing from the capabilities: ${JSON.stringify(providers.map((p) => [p.provider, p.nativeStatus]))}`)
		assert.equal(entry.apiVersion, api)
		assert.equal(entry.enabled, true)
		assert.equal(entry.canRead, true)
		assert.equal(entry.canWrite, false)
		assert.ok(entry.tools.includes(`nc_${app}_read`))
	})
}

// A long list is answered in part, in Calendar's shape.
const noteList = await read(alice, '/providers/content/read', { provider: 'notes', args: {} })
check('notes: the 50 changed last, and the answer says there are more', () => {
	assert.equal(noteList.notes.length, 50)
	assert.equal(noteList.complete, false)
	assert.equal(noteList.withheld, 0)
	assert.equal(typeof noteList.note, 'string')
})
check('notes: the list has the named fields of each note, never its text', () => {
	for (const note of noteList.notes) assert.deepEqual(Object.keys(note).sort(), ['category', 'changed', 'favourite', 'id', 'title'])
})
// A title fits with the whole phrase or half of the words; words of one or two letters count only without longer ones.
const searched = await read(alice, '/providers/content/read', { provider: 'notes', args: { query: 'Long' } })
check('notes: query searches the titles', () => {
	assert.deepEqual(searched.notes.map((note) => note.title), ['Long note'])
	assert.equal(searched.complete, true)
})
const phrase = await read(alice, '/providers/content/read', { provider: 'notes', args: { query: 'Note 07' } })
check('notes: the whole phrase comes first, then the other titles that fit', () => {
	assert.equal(phrase.notes[0].title, 'Note 07')
	assert.equal(phrase.notes.length, 50)
	assert.equal(phrase.complete, false)
	assert.match(phrase.note, /which fit the search best/)
})
const nothing = await read(alice, '/providers/content/read', { provider: 'notes', args: { query: 'xylophone' } })
check('notes: a search that fits nothing gives the 20 notes changed last, with a note', () => {
	assert.deepEqual(nothing.notes.map((note) => note.id), noteList.notes.slice(0, 20).map((note) => note.id))
	assert.equal(nothing.complete, false)
	assert.match(nothing.note, /^No note title fits these words\./)
})
const work = await read(alice, '/providers/content/read', { provider: 'notes', args: { category: 'Work' } })
check('notes: category filters', () => {
	assert.equal(work.notes.length, 27)
	assert.ok(work.notes.every((note) => note.category === 'Work'))
	assert.equal(work.complete, true)
})
const one = await read(alice, '/providers/content/read', { provider: 'notes', args: { noteId: notes[3] } })
check('notes: one note by its ID, with its text', () => {
	assert.equal(one.title, 'Note 03')
	assert.equal(one.text, '# Note 3\n\nText of note 3.')
	assert.equal(one.parts, 1)
	assert.equal(one.complete, true)
})
const longPart = await read(alice, '/providers/content/read', { provider: 'notes', args: { noteId: longNote, part: 2 } })
check('notes: a long text in parts of 50,000 characters', () => {
	assert.equal(longPart.parts, 3)
	assert.equal(longPart.text, LONG.slice(50000, 100000))
	assert.equal(longPart.complete, false)
	assert.match(longPart.note, /part 3/)
})
await read(alice, '/providers/content/read', { provider: 'notes', args: { noteId: longNote, part: 4 } }, 400)
check('notes: a part after the last is refused', () => true)
const bookmarkList = await read(alice, '/providers/content/read', { provider: 'bookmarks', args: {} })
check('bookmarks: 50, and the answer says there are more', () => {
	assert.equal(bookmarkList.bookmarks.length, 50)
	assert.equal(bookmarkList.complete, false)
	assert.match(bookmarkList.note, /page 2/)
	for (const entry of bookmarkList.bookmarks) assert.deepEqual(Object.keys(entry), ['id', 'title', 'address', 'tags', 'added'])
	assert.doesNotMatch(JSON.stringify(bookmarkList), /pilot-alice|userId|lastmodified|clickcount/)
})
const secondPage = await read(alice, '/providers/content/read', { provider: 'bookmarks', args: { page: 2 } })
check('bookmarks: page 2 gives the other 6, and the list is complete', () => {
	assert.equal(secondPage.bookmarks.length, 6)
	assert.equal(secondPage.complete, true)
	const ids = new Set([...bookmarkList.bookmarks, ...secondPage.bookmarks].map((b) => b.id))
	assert.equal(ids.size, 56)
})
const bookmarkSearch = await read(alice, '/providers/content/read', { provider: 'bookmarks', args: { query: 'Page 7' } })
check('bookmarks: query uses the app\'s own search', () => {
	assert.ok(bookmarkSearch.bookmarks.some((b) => b.title === 'Page 7'))
	assert.ok(bookmarkSearch.bookmarks.every((b) => b.title.includes('7')), JSON.stringify(bookmarkSearch.bookmarks.map((b) => b.title)))
})
const privatePage = [...bookmarkList.bookmarks, ...secondPage.bookmarks].find((b) => b.title === 'Private page')
check('bookmarks: an address keeps no user name or password', () => {
	assert.ok(privatePage, 'the bookmark is listed')
	assert.equal(privatePage.address, 'https://example.invalid/private')
	assert.doesNotMatch(JSON.stringify([bookmarkList, secondPage]), /fixture-secret|reader:/)
})
const collectivesRead = (args, user = alice, expected = 200) => read(user, '/providers/content/read', { provider: 'collectives', args }, expected)
const aliceCollectives = await collectivesRead({})
check('collectives: her collectives, by ID and title only', () => {
	assert.deepEqual(aliceCollectives.collectives, [{ id: collective, title: 'Handbook' }, { id: privateCollective, title: 'Private notes' }])
	assert.equal(aliceCollectives.complete, true)
})
const pages = await collectivesRead({ collectiveId: collective })
check('collectives: a collective gives its page titles: ID, title, parent and date changed', () => {
	assert.deepEqual(pages.collective, { id: collective, title: 'Handbook' })
	for (const page of pages.pages) assert.deepEqual(Object.keys(page), ['id', 'title', 'parent', 'changed'])
	assert.deepEqual(pages.pages.filter((page) => page.id !== root).map((page) => [page.id, page.title, page.parent]).sort(),
		[[travelPage, 'Travel rules', root], [longPage, 'Long handbook', root]].sort())
	assert.equal(pages.pages.find((page) => page.id === root).parent, null)
	assert.match(pages.pages[0].changed, /^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/)
	assert.equal(pages.complete, true)
})
const pageSearch = await collectivesRead({ collectiveId: collective, query: 'TRAVEL' })
check('collectives: query searches the page titles', () => {
	assert.deepEqual(pageSearch.pages.map((page) => page.id), [travelPage])
	assert.equal(pageSearch.complete, true)
})
const travel = await collectivesRead({ collectiveId: collective, pageId: travelPage })
check('collectives: a page gives its text through its file', () => {
	assert.equal(travel.page.text, TRAVEL)
	assert.deepEqual([travel.page.part, travel.page.parts, travel.complete, travel.note], [1, 1, true, null])
})
const longSecond = await collectivesRead({ collectiveId: collective, pageId: longPage, part: 2 })
check('collectives: a long page in parts of 50,000 characters', () => {
	assert.equal(longSecond.page.parts, 3)
	assert.equal(longSecond.page.text, LONG_PAGE.slice(50000, 100000))
	assert.match(longSecond.note, /part 3/)
})
await collectivesRead({ collectiveId: collective, query: 'x', pageId: travelPage }, alice, 400)
check('collectives: query with a page is refused', () => true)
check('collectives: no user ID, path, file name, team or share token', () => {
	assert.doesNotMatch(JSON.stringify([aliceCollectives, pages, pageSearch, travel]), /pilot-alice|pilot-bob|circleId|shareToken|\.Collectives|\.md"|lastUser|fileName|filePath|slug/)
})
const bobCollectives = await collectivesRead({}, bob)
check('collectives: Bob\'s list has the shared collective and not Alice\'s private one', () => {
	assert.deepEqual(bobCollectives.collectives, [{ id: collective, title: 'Handbook' }])
})
const bobTravel = await collectivesRead({ collectiveId: collective, pageId: travelPage }, bob)
check('collectives: Bob reads a page of the shared collective', () => assert.equal(bobTravel.page.text, TRAVEL))
await collectivesRead({ collectiveId: privateCollective }, bob, 404)
check('collectives: Bob cannot read Alice\'s private collective', () => true)
const forms = await read(alice, '/providers/content/read', { provider: 'forms', args: {} })
check('forms: her own forms, by ID, title, state and expiry only', () => {
	for (const id of [form, privateForm]) assert.ok(forms.forms.some((f) => f.id === id), String(id))
	for (const entry of forms.forms) assert.deepEqual(Object.keys(entry), ['id', 'title', 'state', 'expires'])
	assert.deepEqual(forms.forms.find((f) => f.id === form), { id: form, title: 'Lunch order', state: 'active', expires: null })
	assert.equal(forms.complete, true)
})
const oneForm = await read(alice, '/providers/content/read', { provider: 'forms', args: { formId: form } })
check('forms: one form gives its questions and their options', () => assert.deepEqual(oneForm.form.questions, [
	{ question: 'Which menu?', type: 'multiple_unique', required: false, options: ['Soup', 'Salad'] },
	{ question: 'Allergies?', type: 'short', required: false, options: [] },
]))
check('forms: no answer, number of answers, person it is shared with, user ID or link', () => {
	const plain = [forms, oneForm].map(({ resource, ...rest }) => rest)
	assert.doesNotMatch(JSON.stringify(plain), /fixture-answer|submission|pilot-bob|pilot-alice|ownerId|shareWith|hash|For the workshop/i)
})
const deckRead = (args, user = alice, expected = 200) => read(user, '/providers/structured/read', { provider: 'deck', args }, expected)
const boards = (await deckRead({})).snapshot
check('deck: her boards by ID and title, and nothing else', () => {
	for (const title of ['Launch', 'Private plan', 'Big board']) assert.ok(boards.boards.some((b) => b.title === title), title)
	for (const entry of boards.boards) assert.deepEqual(Object.keys(entry).sort(), ['id', 'title'])
	assert.equal(boards.complete, true)
})
const boardRead = (await deckRead({ boardId: board })).snapshot
check('deck: a board with its lists and cards, without their text', () => {
	assert.deepEqual(boardRead.stacks.map((s) => s.title), ['To do', 'Done'])
	const booked = boardRead.cards.find((c) => c.id === card)
	assert.deepEqual(booked, { id: card, title: 'Book the room', stackId: stack, due: '2027-01-11T09:00:00Z', done: null, labels: [label.title], assigned: ['Bob'] })
	assert.doesNotMatch(JSON.stringify(boardRead), /Room 12|pilot-bob|primaryKey|shareToken|acl/)
})
const narrowed = (await deckRead({ boardId: board, stackId: doneStack })).snapshot
check('deck: stackId narrows the board to one list', () => assert.deepEqual(narrowed.cards.map((c) => c.title), ['Send the invitation']))
const cardRead = (await deckRead({ boardId: board, cardId: card })).snapshot
check('deck: one card with its text', () => assert.equal(cardRead.card.text, 'Room 12.'))
const big = (await deckRead({ boardId: bigBoard })).snapshot
check('deck: a board with 55 cards answers 50, and says there are more', () => {
	assert.equal(big.cards.length, 50)
	assert.equal(big.complete, false)
	assert.match(big.note, /stackId/)
})
const tablesRead = async (args, user = alice, expected = 200) => (await read(user, '/providers/structured/read', { provider: 'tables', args }, expected))?.snapshot
const aliceTables = await tablesRead({})
check('tables: her tables, by ID and title only', () => {
	for (const id of [table, privateTable]) assert.ok(aliceTables.tables.some((t) => t.id === id), String(id))
	for (const entry of aliceTables.tables) assert.deepEqual(Object.keys(entry), ['id', 'title'])
	assert.equal(aliceTables.complete, true)
})
const oneTable = await tablesRead({ tableId: table })
const named = (rows) => rows.map((row) => Object.fromEntries(row.cells.map((cell) => [oneTable.columns.find((c) => c.id === cell.column).title, cell.value])))
check('tables: a table gives its columns and rows; a choice by its label, people by name, a link as title and address', () => {
	assert.deepEqual(oneTable.columns, [{ id: column, title: 'Name', type: 'text-line' }, { id: stage, title: 'Stage', type: 'selection' }, { id: owner, title: 'Owner', type: 'usergroup' },
		{ id: site, title: 'Site', type: 'text-link' }])
	assert.equal(oneTable.rows.length, 20)
	const first = named(oneTable.rows).find((row) => row.Name === 'Supplier 0')
	const second = named(oneTable.rows).find((row) => row.Name === 'Supplier 1')
	assert.deepEqual([first.Stage, first.Owner, first.Site], ['Offer', ['Bob'], 'Our site (https://example.org/desc)'])
	assert.deepEqual([second.Stage, second.Owner ?? [], second.Site], ['Order', [], 'https://example.org'])
	for (const row of oneTable.rows) assert.deepEqual(Object.keys(row), ['id', 'cells'])
	assert.equal(oneTable.complete, true)
	assert.equal(oneTable.note, null)
	assert.doesNotMatch(JSON.stringify(oneTable), /fixture-secret|providerId|"type":0/)
})
const fromOffset = await tablesRead({ tableId: table, offset: 15 })
check('tables: offset goes on from the 16th row', () => {
	assert.deepEqual(named(fromOffset.rows).map((row) => row.Name), ['Supplier 15', 'Supplier 16', 'Supplier 17', 'Supplier 18', 'Supplier 19'])
	assert.equal(fromOffset.complete, true)
})
check('tables: no user ID, owner, share right or date', () => {
	assert.doesNotMatch(JSON.stringify([aliceTables, oneTable, fromOffset]), /pilot-alice|pilot-bob|ownership|ownerDisplayName|createdBy|lastEditBy|createdAt|onSharePermissions|isShared/i)
})

// A second person: the shared board is read, Alice's own board and notes are not.
const bobBoards = (await deckRead({}, bob)).snapshot
check('deck: Bob\'s boards hold the shared board and not Alice\'s private one', () => {
	assert.ok(bobBoards.boards.some((b) => b.id === board))
	assert.ok(!bobBoards.boards.some((b) => b.id === privateBoard || b.id === bigBoard))
})
await deckRead({ boardId: board }, bob)
check('deck: Bob reads the board Alice shares with him', () => true)
await deckRead({ boardId: privateBoard }, bob, 404)
check('deck: Bob cannot read the board Alice does not share', () => true)
const bobTables = await tablesRead({}, bob)
check('tables: Bob\'s list has the table shared with him and not Alice\'s private one', () => {
	assert.ok(bobTables.tables.some((t) => t.id === table))
	assert.ok(!bobTables.tables.some((t) => t.id === privateTable))
})
const bobTable = await tablesRead({ tableId: table }, bob)
check('tables: Bob reads the rows of the shared table', () => assert.equal(bobTable.rows.length, 20))
await tablesRead({ tableId: privateTable }, bob, 404)
check('tables: Bob cannot read Alice\'s private table', () => true)
const bobForms = await read(bob, '/providers/content/read', { provider: 'forms', args: {} })
check('forms: Bob\'s list has the form shared with him and not Alice\'s private one', () => {
	assert.ok(bobForms.forms.some((f) => f.id === form))
	assert.ok(!bobForms.forms.some((f) => f.id === privateForm))
})
const bobForm = await read(bob, '/providers/content/read', { provider: 'forms', args: { formId: form } })
check('forms: Bob reads the questions of the shared form, and not his answer', () => {
	assert.deepEqual(bobForm.form.questions.map((q) => q.question), ['Which menu?', 'Allergies?'])
	assert.doesNotMatch(JSON.stringify(bobForm.form), /fixture-answer|submission/i)
})
await read(bob, '/providers/content/read', { provider: 'forms', args: { formId: privateForm } }, 403)
check('forms: Bob cannot read Alice\'s private form', () => true)
const bobBookmarks = await read(bob, '/providers/content/read', { provider: 'bookmarks', args: {} })
check('bookmarks: Bob sees none of Alice\'s bookmarks', () => {
	assert.equal(bobBookmarks.bookmarks.length, 0)
	assert.equal(bobBookmarks.complete, true)
})
const bobNotes = await read(bob, '/providers/content/read', { provider: 'notes', args: {} })
check('notes: Bob sees none of Alice\'s notes', () => {
	assert.equal(bobNotes.notes.length, 0)
	assert.equal(bobNotes.complete, true)
})

// Alice shares the category Team with Bob with download turned off, and the category Open with download on. Bob keeps
// both in his Notes folder, so his Notes app lists them as his notes.
for (const [folder, download] of [['Team', false], ['Open', true]]) {
	await alice.ocs('/apps/files_sharing/api/v1/shares', 'POST', new URLSearchParams({ path: `/Notes/${folder}`, shareType: '0', shareWith: 'pilot-bob', permissions: '1',
		attributes: JSON.stringify([{ scope: 'permissions', key: 'download', value: download }]) }))
}
const made = await bob.dav('Notes', 'MKCOL')
assert.ok([201, 405].includes(made.status), String(made.status))
for (const folder of ['Team', 'Open']) {
	const moved = await bob.dav(folder, 'MOVE', undefined, { Destination: `${process.env.NEXTCLOUD_URL}/remote.php/dav/files/pilot-bob/Notes/${folder}` })
	assert.equal(moved.status, 201, await moved.text())
}
const shared = await read(bob, '/providers/content/read', { provider: 'notes', args: {} })
const titled = (title) => shared.notes.find((note) => note.title === title)
check('notes: Bob\'s list has the two shared notes, by name only', () => {
	assert.deepEqual(shared.notes.map((note) => note.title).sort(), ['Open plan', 'Shared plan'])
	assert.ok(shared.notes.every((note) => !('text' in note)))
})
const closed = await read(bob, '/providers/content/read', { provider: 'notes', args: { noteId: titled('Shared plan').id } })
check('notes: a note in a share with download turned off shows its name, not its text', () => {
	assert.equal(closed.title, 'Shared plan')
	assert.equal(closed.text, null)
	assert.match(closed.note, /download turned off/)
	assert.doesNotMatch(JSON.stringify(closed), /may not download/)
})
const open = await read(bob, '/providers/content/read', { provider: 'notes', args: { noteId: titled('Open plan').id } })
check('notes: a note in a share with download on shows its text', () => assert.equal(open.text, OPEN))

console.log(`Native apps contract: ${metrics.checks} checks passed.`)
