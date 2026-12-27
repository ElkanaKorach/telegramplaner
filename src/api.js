import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

const base = (path) => generateUrl('/apps/telegramplaner/api' + path)

/**
 * Fehlermeldung aus einer Axios-Antwort lesen.
 *
 * @param {Error} error Fehler
 * @return {string}
 */
export function errorMessage(error) {
	return error?.response?.data?.message
		|| (error?.response ? `Fehler ${error.response.status}` : 'Keine Verbindung zum Server.')
}

export const api = {
	// Posts
	posts: () => axios.get(base('/posts')).then(r => r.data),
	post: (id) => axios.get(base(`/posts/${id}`)).then(r => r.data),
	createPost: (data) => axios.post(base('/posts'), data).then(r => r.data),
	updatePost: (id, data) => axios.put(base(`/posts/${id}`), data).then(r => r.data),
	deletePost: (id) => axios.delete(base(`/posts/${id}`)).then(r => r.data),
	setEnabled: (id, enabled) => axios.post(base(`/posts/${id}/enabled`), { enabled }).then(r => r.data),
	sendNow: (id) => axios.post(base(`/posts/${id}/send`)).then(r => r.data),
	approve: (id) => axios.post(base(`/posts/${id}/approve`)).then(r => r.data),
	reject: (id, note) => axios.post(base(`/posts/${id}/reject`), { note }).then(r => r.data),
	duplicate: (id) => axios.post(base(`/posts/${id}/duplicate`)).then(r => r.data),
	upcoming: (days = 45) => axios.get(base('/upcoming'), { params: { days } }).then(r => r.data),
	previewSchedule: (schedule, runCount = 0, channelId = null, count = 8) => axios.post(base('/schedule/preview'), { schedule, runCount, channelId, count }).then(r => r.data),
	previewText: (content, parseMode, schedule, runCount = 0, channelId = null, blocks = {}) => axios.post(base('/text/preview'), { content, parseMode, schedule, runCount, channelId, blocks }).then(r => r.data),
	previewDraft: (data) => axios.post(base('/draft/preview'), data).then(r => r.data),
	checkDraft: (data) => axios.post(base('/draft/check'), data).then(r => r.data),
	verseImage: (data) => axios.post(base('/draft/verse-image'), data).then(r => r.data),

	// Team: Kommentare, gleichzeitiges Bearbeiten, Fassungen, Freigabe, Papierkorb
	comments: (id) => axios.get(base(`/posts/${id}/comments`)).then(r => r.data),
	addComment: (id, text) => axios.post(base(`/posts/${id}/comments`), { text }).then(r => r.data),
	deleteComment: (id, commentId) => axios.delete(base(`/posts/${id}/comments/${commentId}`)).then(r => r.data),
	editing: (id, active = true) => axios.post(base(`/posts/${id}/editing`), { active }).then(r => r.data),
	versions: (id) => axios.get(base(`/posts/${id}/versions`)).then(r => r.data),
	version: (id, versionId) => axios.get(base(`/posts/${id}/versions/${versionId}`)).then(r => r.data),
	approvals: (id) => axios.get(base(`/posts/${id}/approvals`)).then(r => r.data),
	trash: () => axios.get(base('/trash')).then(r => r.data),
	restoreTrash: (trashId) => axios.post(base(`/trash/${trashId}/restore`)).then(r => r.data),
	purgeTrash: (trashId) => axios.delete(base(`/trash/${trashId}`)).then(r => r.data),

	// Umfragen
	polls: (postId = null) => axios.get(base('/polls'), { params: postId ? { postId } : {} }).then(r => r.data),
	savePolls: (postId = null) => axios.post(base('/polls/save'), postId ? { postId } : {}).then(r => r.data),
	pollsExportUrl: (postId = null) => base('/polls/export') + (postId ? `?postId=${postId}` : ''),

	// Telegram-Verbindung für Benachrichtigungen
	telegram: () => axios.get(base('/telegram')).then(r => r.data),
	telegramLink: (botId) => axios.post(base('/telegram/link'), { botId }).then(r => r.data),
	telegramUnlink: (botId) => axios.delete(base(`/telegram/${botId}`)).then(r => r.data),

	// Werkzeuge
	day: (date, channelId = null) => axios.get(base('/day'), { params: { date, ...(channelId ? { channelId } : {}) } }).then(r => r.data),
	crescent: (count = 3, channelId = null) => axios.get(base('/crescent'), { params: { count, ...(channelId ? { channelId } : {}) } }).then(r => r.data),
	series: () => axios.get(base('/series')).then(r => r.data),
	createSeries: (data) => axios.post(base('/series'), data).then(r => r.data),
	updateSeries: (id, data) => axios.put(base(`/series/${id}`), data).then(r => r.data),
	deleteSeries: (id) => axios.delete(base(`/series/${id}`)).then(r => r.data),
	templates: () => axios.get(base('/templates')).then(r => r.data),
	createTemplate: (data) => axios.post(base('/templates'), data).then(r => r.data),
	updateTemplate: (id, data) => axios.put(base(`/templates/${id}`), data).then(r => r.data),
	deleteTemplate: (id) => axios.delete(base(`/templates/${id}`)).then(r => r.data),
	events: () => axios.get(base('/events')).then(r => r.data),
	event: (id) => axios.get(base(`/events/${id}`)).then(r => r.data),
	eventDefaults: (location, link) => axios.get(base('/events/defaults'), { params: { location: location ? 1 : 0, link: link ? 1 : 0 } }).then(r => r.data),
	createEvent: (data) => axios.post(base('/events'), data).then(r => r.data),
	updateEvent: (id, data) => axios.put(base(`/events/${id}`), data).then(r => r.data),
	deleteEvent: (id, withPosts = true) => axios.delete(base(`/events/${id}`), { params: { withPosts: withPosts ? 1 : 0 } }).then(r => r.data),
	places: () => axios.get(base('/places')).then(r => r.data),
	savePlace: (data) => axios.post(base('/places'), data).then(r => r.data),
	deletePlace: (id) => axios.delete(base(`/places/${id}`)).then(r => r.data),
	importPosts: (data, commit = false) => axios.post(base('/import/posts') + (commit ? '?commit=1' : ''), data).then(r => r.data),
	importTemplateUrl: () => base('/import/template'),
	channelHealth: (id) => axios.post(base(`/channels/${id}/health`)).then(r => r.data),
	channelIndex: (id) => axios.post(base(`/channels/${id}/index`)).then(r => r.data),
	valuesPreview: (data) => axios.post(base('/values/preview'), data).then(r => r.data),
	archive: (channelId, year) => axios.post(base('/archive'), { channelId, year, save: true }).then(r => r.data),
	archiveDownload: (channelId, year) => axios.post(base('/archive'), { channelId, year, save: false }, { responseType: 'blob' }),

	// Sammlungen
	collections: () => axios.get(base('/collections')).then(r => r.data),
	collection: (id) => axios.get(base(`/collections/${id}`)).then(r => r.data),
	createCollection: (data) => axios.post(base('/collections'), data).then(r => r.data),
	updateCollection: (id, data) => axios.put(base(`/collections/${id}`), data).then(r => r.data),
	deleteCollection: (id) => axios.delete(base(`/collections/${id}`)).then(r => r.data),
	starter: (which) => axios.post(base('/collections/starter'), { which }).then(r => r.data),
	addItem: (id, data) => axios.post(base(`/collections/${id}/items`), data).then(r => r.data),
	updateItem: (id, itemId, data) => axios.put(base(`/collections/${id}/items/${itemId}`), data).then(r => r.data),
	deleteItem: (id, itemId) => axios.delete(base(`/collections/${id}/items/${itemId}`)).then(r => r.data),
	shuffle: (id) => axios.post(base(`/collections/${id}/shuffle`)).then(r => r.data),
	importItems: (id, path) => axios.post(base(`/collections/${id}/import`), { path }).then(r => r.data),
	exportUrl: (id) => base(`/collections/${id}/export`),
	lookup: (reference) => axios.post(base('/bible/lookup'), { reference }).then(r => r.data),

	// Kanäle
	channels: () => axios.get(base('/channels')).then(r => r.data),
	createChannel: (data) => axios.post(base('/channels'), data).then(r => r.data),
	updateChannel: (id, data) => axios.put(base(`/channels/${id}`), data).then(r => r.data),
	deleteChannel: (id) => axios.delete(base(`/channels/${id}`)).then(r => r.data),
	checkChannel: (data) => axios.post(base('/channels/check'), data).then(r => r.data),
	testChannel: (id) => axios.post(base(`/channels/${id}/test`)).then(r => r.data),
	setShares: (id, shares) => axios.put(base(`/channels/${id}/shares`), { shares }).then(r => r.data),
	transferChannel: (id, userId) => axios.post(base(`/channels/${id}/transfer`), { userId }).then(r => r.data),
	sharees: (search) => axios.get(base('/sharees'), { params: { search } }).then(r => r.data),

	// Verlauf
	log: (params) => axios.get(base('/log'), { params }).then(r => r.data),
	status: () => axios.get(base('/status')).then(r => r.data),
	logSeen: () => axios.post(base('/log/seen')).then(r => r.data),

	// Auswertung, biblischer Kalender, Wochenbericht, Feed
	stats: (channelId, days = 90) => axios.get(base('/stats'), { params: { channelId, days } }).then(r => r.data),
	bestTime: (channelId) => axios.get(base('/stats/best'), { params: { channelId } }).then(r => r.data),
	refreshMembers: () => axios.post(base('/stats/members')).then(r => r.data),
	calendar: (channelId) => axios.get(base('/calendar'), { params: { channelId } }).then(r => r.data),
	parashaPreview: (plan, from = null, count = 8) => axios.post(base('/calendar/parasha'), { plan, from, count }).then(r => r.data),
	sightingConfirm: (channelId, id, date, monthNo = null, trigger = true) => axios.post(base(`/calendar/${channelId}/sightings/${id}/confirm`), { date, monthNo, trigger }).then(r => r.data),
	sightingDecline: (channelId, id, date) => axios.post(base(`/calendar/${channelId}/sightings/${id}/decline`), { date }).then(r => r.data),
	sightingReset: (channelId, id) => axios.post(base(`/calendar/${channelId}/sightings/${id}/reset`)).then(r => r.data),
	sightingMonth: (channelId, id, monthNo) => axios.put(base(`/calendar/${channelId}/sightings/${id}/month`), { monthNo }).then(r => r.data),
	report: () => axios.get(base('/report')).then(r => r.data),
	saveReport: (data) => axios.put(base('/report'), data).then(r => r.data),
	sendReport: () => axios.post(base('/report/send')).then(r => r.data),
	feedPreview: (channelId) => axios.get(base(`/channels/${channelId}/feed`)).then(r => r.data),
	clearLog: () => axios.delete(base('/log')).then(r => r.data),

	// Livestreams
	streams: () => axios.get(base('/streams')).then(r => r.data),
	createStream: (data) => axios.post(base('/streams'), data).then(r => r.data),
	updateStream: (id, data) => axios.put(base(`/streams/${id}`), data).then(r => r.data),
	streamAction: (id, verb) => axios.post(base(`/streams/${id}/${verb}`)).then(r => r.data),
	deleteStream: (id) => axios.delete(base(`/streams/${id}`)).then(r => r.data),
	streamPreview: (channelId, settings, kind = 'livestream', sample = {}) => axios.post(base(`/streams/preview/${channelId}`), { settings, kind, sample }).then(r => r.data),

	// Einstellungen
	settings: () => axios.get(base('/settings')).then(r => r.data),
	saveSettings: (data) => axios.put(base('/settings'), data).then(r => r.data),
	sunPreview: (latitude, longitude) => axios.post(base('/settings/sun'), { latitude, longitude }).then(r => r.data),
	saveAdmin: (data) => axios.put(base('/admin/settings'), data).then(r => r.data),
	dispatchNow: () => axios.post(base('/admin/dispatch')).then(r => r.data),
	dispatchHealth: () => axios.get(base('/admin/dispatch/health')).then(r => r.data),
	dispatchRepair: () => axios.post(base('/admin/dispatch/repair')).then(r => r.data),
	exportAll: (data) => axios.post(base('/admin/export'), { ...data, save: true }).then(r => r.data),
	exportDownload: (data) => axios.post(base('/admin/export'), { ...data, save: false }, { responseType: 'blob' }),
	importAll: (data) => axios.post(base('/admin/import'), data).then(r => r.data),
	backupNow: () => axios.post(base('/admin/backup')).then(r => r.data),
	// Agenten
	agents: () => axios.get(base('/agents')).then(r => r.data),
	createAgent: (data) => axios.post(base('/agents'), data).then(r => r.data),
	updateAgent: (id, data) => axios.put(base(`/agents/${id}`), data).then(r => r.data),
	disableAgent: (id) => axios.post(base(`/agents/${id}/disable`)).then(r => r.data),
	regenerateAgent: (id) => axios.post(base(`/agents/${id}/regenerate`)).then(r => r.data),
	deleteAgent: (id) => axios.delete(base(`/agents/${id}`)).then(r => r.data),
	agentLog: (id) => axios.get(base(`/agents/${id}/log`)).then(r => r.data),
	agentAdmin: () => axios.get(base('/admin/agents')).then(r => r.data),
	saveAgentAdmin: (data) => axios.put(base('/admin/agents'), data).then(r => r.data),
	stopAgents: () => axios.post(base('/admin/agents/stop')).then(r => r.data),
	deleteAgentAdmin: (id) => axios.delete(base(`/admin/agents/${id}`)).then(r => r.data),
	agentApiBase: () => window.location.origin + base('/agent/v1'),

	updateStatus: () => axios.get(base('/admin/update')).then(r => r.data),
	updateCheck: () => axios.post(base('/admin/update/check')).then(r => r.data),
	updateRun: () => axios.post(base('/admin/update'), {}, { timeout: 600000 }).then(r => r.data),
	updateSettings: (autoCheck) => axios.put(base('/admin/update/settings'), { autoCheck }).then(r => r.data),
}

/**
 * Antwort mit Datei (Blob) im Browser speichern.
 *
 * @param {object} response Axios-Antwort mit responseType blob
 * @param {string} fallbackName Dateiname, falls der Server keinen nennt
 */
export function saveBlob(response, fallbackName) {
	const header = response.headers?.['content-disposition'] || ''
	const match = header.match(/filename\*?=(?:UTF-8'')?"?([^";]+)"?/i)
	const name = match ? decodeURIComponent(match[1]) : fallbackName
	const url = URL.createObjectURL(response.data)
	const a = document.createElement('a')
	a.href = url
	a.download = name
	document.body.appendChild(a)
	a.click()
	a.remove()
	setTimeout(() => URL.revokeObjectURL(url), 2000)
}

/**
 * Fehlermeldung aus einer Blob-Antwort (z. B. 422 beim PDF-Download) lesen.
 *
 * @param {Error} error Fehler
 * @return {Promise<string>}
 */
export async function blobErrorMessage(error) {
	const data = error?.response?.data
	if (data instanceof Blob) {
		try {
			return JSON.parse(await data.text()).message || errorMessage(error)
		} catch {
			return errorMessage(error)
		}
	}
	return errorMessage(error)
}
