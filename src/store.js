import { reactive } from 'vue'
import { getCurrentUser } from '@nextcloud/auth'
import { generateUrl } from '@nextcloud/router'
import { loadState } from '@nextcloud/initial-state'
import { api } from './api.js'

const blocks = loadState('telegramplaner', 'blocks', { verseModes: {}, poolModes: {}, bible: 'Luther 1912' })
/** Mitgelieferte Übersetzung */
export const BIBLE = blocks.bible
export const VERSE_MODES = blocks.verseModes
export const POOL_MODES = blocks.poolModes

const features = loadState('telegramplaner', 'features', {})
export const TRANSLATIONS = features.translations || { SLT: 'Schlachter 2000' }
export const IMAGE_FORMATS = features.imageFormats || { square: 'Quadrat (1080 × 1080)' }
export const POSITIONS = features.positions || { br: 'unten rechts' }
export const IMAGES_AVAILABLE = features.imagesAvailable !== false
export const CRESCENT_LABELS = features.crescentLabels || {}
export const MAX_DELETE_MINUTES = features.maxDeleteMinutes || 47 * 60
export const IS_ADMIN = loadState('telegramplaner', 'is-admin', false)

export const store = reactive({
	channels: [],
	posts: [],
	collections: [],
	settings: null,
	loaded: false,
	route: { view: 'upcoming', id: null },
	dirty: false,
	settingsOpen: false,
	settingsSection: null,
	/** Vorbelegung für einen neuen Post (aus Vorlage, Datei oder Verlauf) */
	prefill: null,
	series: [],
	/** Hinweisleiste: läuft der Versand, was ist seit dem letzten Blick in den Verlauf passiert? */
	status: null,
})

export async function loadAll() {
	const [channels, posts, settings, collections] = await Promise.all([api.channels(), api.posts(), api.settings(), api.collections()])
	store.channels = channels
	store.posts = posts
	store.settings = settings
	store.collections = collections
	store.loaded = true
}

let statusTimer = null

export async function loadStatus() {
	try {
		store.status = await api.status()
	} catch (e) {
		// Hinweisleiste ist Zusatz – ohne sie geht alles weiter
	}
	if (statusTimer === null) {
		statusTimer = window.setInterval(loadStatus, 5 * 60 * 1000)
	}
}

/** Verlauf gesehen: Zähler zurücksetzen. */
export async function markLogSeen() {
	if (store.status) {
		store.status = { ...store.status, failed: 0, missed: 0 }
	}
	try {
		await api.logSeen()
	} catch (e) {
		// nicht kritisch
	}
}

export async function reloadPosts() {
	store.posts = await api.posts()
}

export async function reloadCollections() {
	store.collections = await api.collections()
}

export async function reloadChannels() {
	store.channels = await api.channels()
}

export async function reloadSeries() {
	store.series = await api.series()
	return store.series
}

/** Alle Themen, die in Posts bereits vergeben sind (für die Auswahl). */
export function knownTopics() {
	const seen = new Map()
	for (const p of store.posts) {
		for (const t of (p.options?.topics || [])) {
			if (!seen.has(t.toLowerCase())) {
				seen.set(t.toLowerCase(), t)
			}
		}
	}
	return [...seen.values()].sort((a, b) => a.localeCompare(b, 'de'))
}

/** Neuen Post mit Vorbelegung öffnen. */
export function newPostWith(prefill) {
	store.prefill = prefill
	go('edit', 'new')
}

export function upsertPost(post) {
	const index = store.posts.findIndex(p => p.id === post.id)
	if (index === -1) {
		store.posts.unshift(post)
	} else {
		store.posts.splice(index, 1, post)
	}
}

export function removePost(id) {
	store.posts = store.posts.filter(p => p.id !== id)
}

export const currentUserId = getCurrentUser()?.uid ?? ''

export const ROLE_LABELS = {
	owner: 'Eigentümer',
	moderator: 'Freigeben',
	editor: 'Mitarbeit',
}

export function channelById(id) {
	return store.channels.find(c => c.id === id) || null
}

/** Darf der Benutzer in diesem Kanal Posts freigeben? */
export function canApproveIn(channel) {
	return !!channel && channel.requireApproval && (channel.role === 'owner' || channel.role === 'moderator')
}

/** Posts, die der Benutzer freigeben kann und die darauf warten. */
export function pendingForMe() {
	// Entwürfe von Agenten zählen erst, wenn sie aktiviert sind
	return store.posts.filter(p => p.approval === 'pending' && p.permissions?.approve && p.state !== 'draft' && p.state !== 'submitted')
}

export function channelName(id) {
	return store.channels.find(c => c.id === id)?.name ?? 'Unbekannter Kanal'
}

export function timezone() {
	return store.settings?.timezone || Intl.DateTimeFormat().resolvedOptions().timeZone || 'Europe/Berlin'
}

// ---- Navigation ohne Router-Bibliothek -------------------------------------

const root = generateUrl('/apps/telegramplaner')

function parse(pathname) {
	const rest = pathname.startsWith(root) ? pathname.slice(root.length) : ''
	let m = rest.match(/^\/post\/(new|\d+)\/?$/)
	if (m) {
		return { view: 'edit', id: m[1] === 'new' ? 'new' : Number(m[1]) }
	}
	m = rest.match(/^\/collection\/(\d+)\/?$/)
	if (m) {
		return { view: 'collection', id: Number(m[1]) }
	}
	m = rest.match(/^\/event\/(new|\d+)\/?$/)
	if (m) {
		return { view: 'event', id: m[1] === 'new' ? 'new' : Number(m[1]) }
	}
	m = rest.match(/^\/view\/(posts|week|channels|log|review|collections|day|events|templates|trash|polls|agents|stats|calendar|live)\/?$/)
	if (m) {
		return { view: m[1], id: null }
	}
	return { view: 'upcoming', id: null }
}

function pathFor(view, id) {
	if (view === 'edit') {
		return `${root}/post/${id}`
	}
	if (view === 'collection') {
		return `${root}/collection/${id}`
	}
	if (view === 'event') {
		return `${root}/event/${id}`
	}
	if (view === 'upcoming') {
		return root + '/'
	}
	return `${root}/view/${view}`
}

const LEAVE_TEXT = 'Es gibt ungespeicherte Änderungen. Trotzdem verlassen?'

export function go(view, id = null, { replace = false } = {}) {
	if (store.dirty && !(store.route.view === view && store.route.id === id)) {
		if (!window.confirm(LEAVE_TEXT)) {
			return
		}
		store.dirty = false
	}
	store.route = { view, id }
	const path = pathFor(view, id)
	if (replace) {
		window.history.replaceState({}, '', path)
	} else if (window.location.pathname !== path) {
		window.history.pushState({}, '', path)
	}
}

export function initRouter() {
	store.route = parse(window.location.pathname)
	window.addEventListener('popstate', () => {
		const next = parse(window.location.pathname)
		if (store.dirty && !window.confirm(LEAVE_TEXT)) {
			window.history.pushState({}, '', pathFor(store.route.view, store.route.id))
			return
		}
		store.dirty = false
		store.route = next
	})
	window.addEventListener('beforeunload', (event) => {
		if (store.dirty) {
			event.preventDefault()
			event.returnValue = LEAVE_TEXT
		}
	})
}
