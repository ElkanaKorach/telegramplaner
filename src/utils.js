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
	waiting: 'Wartet',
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
		.replace(/<tg-time[^>]*>/g, '<span class="tg-time">')
		.replace(/<\/tg-time>/g, '</span>')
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

// ---- Darstellung -----------------------------------------------------------

/**
 * Feste Farbe je Kanal, damit Kanäle überall auf einen Blick unterscheidbar sind.
 * Die Töne sind gedämpft und in hellem wie dunklem Design lesbar.
 */
const CHANNEL_HUES = ['#2f7f86', '#5965c9', '#b07b16', '#b8456a', '#4f8a2f', '#8858bf', '#a8603a', '#4d6f8a']

export function channelColor(id) {
	if (id === null || id === undefined) {
		return 'var(--color-text-maxcontrast)'
	}
	const n = Math.abs(Number(id)) || 0
	return CHANNEL_HUES[n % CHANNEL_HUES.length]
}

/** Anfangsbuchstabe eines Kanalnamens, Emojis und Satzzeichen übersprungen. */
export function initialOf(name) {
	const m = (name || '').match(/[\p{L}\p{N}]/u)
	return m ? m[0].toUpperCase() : '#'
}

/**
 * Termin in Worten: „Heute, 14:00“, „Morgen, 09:30“, „Fr., 25. Dez., 16:26“.
 */
export function fmtWhen(ts, tz) {
	if (!ts) {
		return '–'
	}
	const key = dayKey(ts, tz)
	const now = Date.now() / 1000
	const time = fmtTime(ts, tz)
	if (key === dayKey(now, tz)) {
		return `Heute, ${time}`
	}
	if (key === dayKey(now + 86400, tz)) {
		return `Morgen, ${time}`
	}
	if (key === dayKey(now - 86400, tz)) {
		return `Gestern, ${time}`
	}
	return fmtDateTimeShort(ts, tz)
}

/** Kurz und relativ: „in 3 Std.“, „vor 13 Std.“, „in 6 Tagen“. */
export function fmtIn(ts) {
	if (!ts) {
		return ''
	}
	const diff = ts - Date.now() / 1000
	const abs = Math.abs(diff)
	const past = diff < 0
	let text
	if (abs < 90) {
		return past ? 'gerade eben' : 'gleich'
	} else if (abs < 3600) {
		text = `${Math.round(abs / 60)} Min.`
	} else if (abs < 86400) {
		text = `${Math.round(abs / 3600)} Std.`
	} else {
		const days = Math.round(abs / 86400)
		text = days === 1 ? '1 Tag' : `${days} Tagen`
	}
	return past ? `vor ${text}` : `in ${text}`
}

/** Fällig, aber nicht gesendet (Toleranz für den nächsten Cron-Lauf). */
export function isOverdue(post, graceSeconds = 10 * 60) {
	return !!post && post.enabled && !!post.nextRun
		&& (post.state === 'scheduled' || post.state === 'retry')
		&& post.nextRun < Date.now() / 1000 - graceSeconds
}

/** Klartext-Auszug aus dem Post-Text (HTML und Platzhalter entfernt). */
export function excerpt(content, max = 180) {
	const text = (content || '')
		.replace(/<br\s*\/?>/gi, ' ')
		.replace(/<[^>]+>/g, '')
		.replace(/&nbsp;/g, ' ')
		.replace(/&amp;/g, '&')
		.replace(/&lt;/g, '<')
		.replace(/&gt;/g, '>')
		.replace(/&quot;/g, '"')
		.replace(/\s+/g, ' ')
		.trim()
	return text.length > max ? text.slice(0, max - 1).trimEnd() + '…' : text
}
