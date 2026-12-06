/**
 * Unit tests for static/js/module/threadWatcher.js polling pace and change detection.
 * No dependencies: node --test tests/js/
 *
 * The browser globals the watcher touches are replaced by small fakes, and its DOM-drawing
 * methods by recorders, so only the poll logic runs.
 */
const test = require('node:test')
const assert = require('node:assert/strict')

/** A localStorage stand-in. */
function memoryStorage() {
	const data = {}
	return {
		getItem: key => (key in data ? data[key] : null),
		setItem: (key, value) => { data[key] = String(value) },
		removeItem: key => { delete data[key] },
		data,
	}
}

global.localStorage = memoryStorage()
global.kkStore = {
	sets: [],
	isReady: () => true,
	set(key, value) { this.sets.push(key); localStorage.setItem(key, value) },
}
global.document = { hidden: false, readyState: 'complete', querySelector: () => null }
global.navigator = { onLine: true }
global._kkSetting = () => false

const originalLog = console.log
console.log = () => {}
const kktwch = require('../../static/js/module/threadWatcher.js')
console.log = originalLog

/** Swap the watcher's DOM-facing methods for recorders. */
function stubDrawing() {
	const calls = []
	const names = ['updateRefreshUi', 'flushViewportProgress', 'commitViewportProgress', 'observeIndexThreads',
		'renderWatchList', 'syncStars', 'updatePageTitle', 'updateUpdatedLabel', 'handleNewThreads',
		'sendNotification', 'clearRefreshPending', 'scheduleRefreshRetry']
	names.forEach(name => { kktwch[name] = () => { calls.push(name) } })
	kktwch.markVisibleThreadsAsRead = () => false
	return calls
}

/** Fresh storage, a watched thread and the endpoint meta tag. */
function setUp(entry) {
	Object.keys(localStorage.data).forEach(key => delete localStorage.data[key])
	kkStore.sets = []
	document.hidden = false
	document.querySelector = sel => (sel.includes('threadWatcherApiUrl') ? { content: '/counts' } : null)
	localStorage.setItem('threadWatcher', JSON.stringify({ t1: entry }))
	return stubDrawing()
}

/** A fetch answering with one thread's info, or failing. */
function answer(info, ok = true) {
	global.fetch = () => Promise.resolve({ ok, json: () => Promise.resolve({ threads: { t1: info }, deleted: [] }) })
}

const seededEntry = () => ({
	threadUid: 't1', boardId: 1, postCount: 5, lastSeenCount: 5, seenQuoteCount: 0, quoteCount: 0,
	firstUnreadNo: null, firstUnreadAt: 5, stamp: '20261207000000', closed: false,
	boardTitle: 'b', url: '/b/res/1', label: 'x', firstUnreadQuoteNo: null, firstQuoteAt: 0, lastChecked: 1,
})
const sameInfo = () => ({ post_count: 5, first_unread_no: null, stamp: '20261207000000', closed: false,
	board_title: 'b', url: '/b/res/1', label: 'x', quote_count: 0, first_unread_quote_no: null })

test('visible tab steps 15s, 30s, 60s as quiet polls pile up', () => {
	assert.equal(kktwch.pollDelay(false, 0, 0), 15000)
	assert.equal(kktwch.pollDelay(false, 3, 0), 15000)
	assert.equal(kktwch.pollDelay(false, 4, 0), 30000)
	assert.equal(kktwch.pollDelay(false, 8, 0), 60000)
	assert.equal(kktwch.pollDelay(false, 99, 0), 60000)
})

test('hidden tab never polls faster than 60s', () => {
	assert.equal(kktwch.pollDelay(true, 0, 0), 60000)
	assert.equal(kktwch.pollDelay(true, 8, 0), 60000)
})

test('failures double from 30s and stop at 5 minutes', () => {
	assert.equal(kktwch.pollDelay(false, 0, 1), 30000)
	assert.equal(kktwch.pollDelay(false, 0, 2), 60000)
	assert.equal(kktwch.pollDelay(false, 0, 3), 120000)
	assert.equal(kktwch.pollDelay(false, 0, 4), 240000)
	assert.equal(kktwch.pollDelay(false, 0, 5), 300000)
	assert.equal(kktwch.pollDelay(true, 0, 10), 300000)
})

test('an unchanged answer is not saved and counts as quiet', async () => {
	const calls = setUp(seededEntry())
	answer(sameInfo())

	await kktwch.checkAllThreads()

	assert.ok(!kkStore.sets.includes('threadWatcher'), 'watch list was rewritten')
	assert.ok(!calls.includes('renderWatchList'))
	assert.equal(kktwch.getSharedInt('kktwch_quiet'), 1)
	assert.equal(kktwch.getSharedInt('kktwch_errors'), 0)
})

test('a new reply is saved, notified and resets the quiet streak', async () => {
	const calls = setUp(seededEntry())
	localStorage.setItem('kktwch_quiet', '7')
	answer(Object.assign(sameInfo(), { post_count: 6, first_unread_no: 9, stamp: '20261207000100' }))

	await kktwch.checkAllThreads()

	assert.ok(kkStore.sets.includes('threadWatcher'))
	assert.ok(calls.includes('sendNotification'))
	assert.ok(calls.includes('renderWatchList'))
	assert.equal(JSON.parse(localStorage.getItem('threadWatcher')).t1.postCount, 6)
	assert.equal(kktwch.getSharedInt('kktwch_quiet'), 0)
})

test('a failed poll grows the error streak and leaves the quiet streak', async () => {
	setUp(seededEntry())
	localStorage.setItem('kktwch_quiet', '3')
	answer(sameInfo(), false)

	await kktwch.checkAllThreads()

	assert.equal(kktwch.getSharedInt('kktwch_errors'), 1)
	assert.equal(kktwch.getSharedInt('kktwch_quiet'), 3)
})

test('the cross-tab lock follows the current pace', async () => {
	setUp(seededEntry())
	answer(sameInfo())
	let fetches = 0
	const realFetch = global.fetch
	global.fetch = (...args) => { fetches++; return realFetch(...args) }

	// Slowed to 30s: a poll 20s ago blocks this one.
	localStorage.setItem('kktwch_quiet', '4')
	localStorage.setItem('kktwch_lastPoll', String(Date.now() - 20000))
	await kktwch.checkAllThreads()
	assert.equal(fetches, 0)

	// At full pace the same gap lets it through.
	localStorage.setItem('kktwch_quiet', '0')
	await kktwch.checkAllThreads()
	assert.equal(fetches, 1)
})

test('own-post tokens are cached until the stored list changes', () => {
	localStorage.setItem('kkOwnPosts', JSON.stringify({ '1_5': 10, '1_9': 20 }))
	const first = kktwch.getOwnPostTokens()
	assert.deepEqual(first, ['1:9', '1:5'])
	assert.equal(kktwch.getOwnPostTokens(), first)

	localStorage.setItem('kkOwnPosts', JSON.stringify({ '1_5': 10, '1_9': 20, '2_3': 30 }))
	assert.deepEqual(kktwch.getOwnPostTokens(), ['2:3', '1:9', '1:5'])
})
