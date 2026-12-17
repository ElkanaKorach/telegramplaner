/**
 * Formatierung von Zeitpunkten in der Zeitzone des Zeitplans.
 */

const cache = new Map()

function formatter(timeZone, options) {
	const key = timeZone + JSON.stringify(options)
	if (!cache.has(key)) {
		cache.set(key, new Intl.DateTimeFormat('de-DE', { timeZone, ...options }))
	}
	return cache.get(key)
}

export function fmtDateTime(ts, tz) {
	if (!ts) {
		return '–'
	}
	return formatter(tz, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }).format(ts * 1000)
}

export function fmtDateTimeShort(ts, tz) {
	if (!ts) {
		return '–'
	}
	return formatter(tz, { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }).format(ts * 1000)
}

export function fmtTime(ts, tz) {
	if (!ts) {
		return '–'
	}
	return formatter(tz, { hour: '2-digit', minute: '2-digit' }).format(ts * 1000)
}

export function fmtDate(ts, tz) {
	return formatter(tz, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }).format(ts * 1000)
}

/** Kalendertag als YYYY-MM-DD in der Zeitzone. */
export function dayKey(ts, tz) {
	const parts = formatter(tz, { year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(ts * 1000)
	const get = (type) => parts.find(p => p.type === type).value
	return `${get('year')}-${get('month')}-${get('day')}`
}

export function dayParts(ts, tz) {
	return {
		day: formatter(tz, { day: 'numeric' }).format(ts * 1000),
		weekday: formatter(tz, { weekday: 'long' }).format(ts * 1000),
		weekdayShort: formatter(tz, { weekday: 'short' }).format(ts * 1000),
		month: formatter(tz, { month: 'long', year: 'numeric' }).format(ts * 1000),
	}
}

const relative = new Intl.RelativeTimeFormat('de', { numeric: 'auto' })

export function fmtRelative(ts) {
	if (!ts) {
		return ''
	}
	const diff = ts - Date.now() / 1000
	const abs = Math.abs(diff)
	if (abs < 60) {
		return diff >= 0 ? 'gleich' : 'gerade eben'
	}
	if (abs < 3600) {
		return relative.format(Math.round(diff / 60), 'minute')
	}
	if (abs < 86400) {
		return relative.format(Math.round(diff / 3600), 'hour')
	}
	return relative.format(Math.round(diff / 86400), 'day')
}

export function todayIso(tz) {
	return dayKey(Date.now() / 1000, tz)
}

export const STATE_LABELS = {
	scheduled: 'Geplant',
	paused: 'Pausiert',
	draft: 'Entwurf',
	submitted: 'Eingereicht',
	done: 'Abgeschlossen',
	retry: 'Neuer Versuch geplant',
}

export const LOG_LABELS = {
	ok: 'Gesendet',
	error: 'Fehlgeschlagen',
	retry: 'Wird wiederholt',
	skipped: 'Verpasst',
}

export const MOON_LABELS = {
	new: 'Neumond',
	first: 'Zunehmender Halbmond',
	full: 'Vollmond',
	last: 'Abnehmender Halbmond',
}

export const WEEKDAYS = [
	{ value: 1, short: 'Mo', long: 'Montag' },
	{ value: 2, short: 'Di', long: 'Dienstag' },
	{ value: 3, short: 'Mi', long: 'Mittwoch' },
	{ value: 4, short: 'Do', long: 'Donnerstag' },
	{ value: 5, short: 'Fr', long: 'Freitag' },
	{ value: 6, short: 'Sa', long: 'Samstag' },
	{ value: 7, short: 'So', long: 'Sonntag' },
]

export const MONTHS = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember']
	.map((long, i) => ({ value: i + 1, long, short: long.slice(0, 3) }))

export function debounce(fn, wait) {
	let timer = null
	const debounced = (...args) => {
		clearTimeout(timer)
		timer = setTimeout(() => fn(...args), wait)
	}
	debounced.cancel = () => clearTimeout(timer)
	return debounced
}

/** Telegram-HTML (bereits serverseitig bereinigt) für die Vorschau im Browser umsetzen. */
export function telegramHtmlToPreview(html) {
	return (html || '')
		.replace(/<tg-spoiler>/g, '<span class="tg-spoiler">')
		.replace(/<\/tg-spoiler>/g, '</span>')
		.replace(/<tg-emoji[^>]*>/g, '')
		.replace(/<\/tg-emoji>/g, '')
		.replace(/<blockquote expandable>/g, '<blockquote class="expandable">')
		.replace(/<a href="/g, '<a target="_blank" rel="noopener noreferrer nofollow" href="')
}

export function formatBytes(bytes) {
	if (!bytes && bytes !== 0) {
		return ''
	}
	if (bytes < 1024 * 1024) {
		return Math.max(1, Math.round(bytes / 1024)) + ' KB'
	}
	return (bytes / 1024 / 1024).toLocaleString('de-DE', { maximumFractionDigits: 1 }) + ' MB'
}
