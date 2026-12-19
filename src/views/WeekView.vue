<template>
	<div class="tp-page week">
		<header class="tp-page__header">
			<div class="tp-page__heading">
				<h2 class="tp-page__title">
					Woche
				</h2>
				<p class="tp-page__subtitle">
					KW {{ weekNumber }} · {{ rangeLabel }}
				</p>
			</div>
			<div class="week__nav">
				<NcButton variant="tertiary" aria-label="Vorige Woche" :disabled="offset <= 0" @click="offset--">
					<template #icon>
						<IconLeft :size="20" />
					</template>
				</NcButton>
				<NcButton :disabled="offset === 0" @click="offset = 0">
					Diese Woche
				</NcButton>
				<NcButton variant="tertiary" aria-label="Nächste Woche" :disabled="offset >= 50" @click="offset++">
					<template #icon>
						<IconRight :size="20" />
					</template>
				</NcButton>
			</div>
		</header>

		<p class="week__hint tp-muted">
			<IconCursorMove :size="16" />
			Einmalige Posts lassen sich mit der Maus auf einen anderen Tag oder eine andere Uhrzeit ziehen.
			Wiederkehrende Posts änderst du im Post selbst.
		</p>

		<div class="tp-card week__frame">
			<div class="week__head" :style="gridStyle">
				<span />
				<div v-for="d in days"
					:key="d.key"
					class="week__dayhead"
					:class="{ 'week__dayhead--today': d.key === today, 'week__dayhead--past': d.past }">
					<span class="week__wd">{{ d.weekday }}</span>
					<span class="week__date tp-tabular">{{ d.date }}</span>
					<span class="week__count">{{ d.count ? (d.count === 1 ? '1 Post' : `${d.count} Posts`) : '' }}</span>
				</div>
			</div>

			<div ref="scroller" class="week__scroll">
				<div v-if="loading && !data" class="week__loading">
					<NcLoadingIcon :size="28" />
				</div>
				<div class="week__grid" :style="gridStyle">
					<div class="week__hours">
						<span v-for="h in 24" :key="h" class="week__hour tp-tabular" :style="{ top: (h - 1) * HOUR + 'px' }">
							{{ String(h - 1).padStart(2, '0') }}:00
						</span>
					</div>
					<div v-for="d in days"
						:key="d.key"
						class="week__col"
						:class="{ 'week__col--today': d.key === today, 'week__col--past': d.past, 'week__col--drop': dropDay === d.key }"
						@dragover.prevent="onDragOver($event, d)"
						@dragleave="onDragLeave(d)"
						@drop.prevent="onDrop($event, d)">
						<div v-if="d.sunset !== null" class="week__sunset" :style="{ top: d.sunset + 'px' }" :title="'Sonnenuntergang ' + d.sunsetLabel">
							<IconSunset :size="13" />
							<span class="tp-tabular">{{ d.sunsetLabel }}</span>
						</div>
						<div v-if="d.key === today" class="week__now" :style="{ top: nowTop + 'px' }" />
						<div v-if="dropDay === d.key && dropTop !== null" class="week__ghost" :style="{ top: dropTop + 'px' }">
							{{ dropLabel }}
						</div>
						<button v-for="it in d.items"
							:key="it.key"
							type="button"
							class="event"
							:class="{
								'event--sent': it.sent,
								'event--failed': it.failed,
								'event--missed': it.missed,
								'event--pending': it.approval === 'pending',
								'event--rejected': it.approval === 'rejected',
								'event--movable': it.movable,
								'event--more': it.more,
							}"
							:style="{ top: it.top + 'px', left: it.left, width: it.width, '--tp-channel': channelColor(it.channelId) }"
							:draggable="it.movable ? 'true' : 'false'"
							:title="it.tooltip"
							@dragstart="onDragStart($event, it)"
							@dragend="dragging = null; dropDay = null"
							@click="it.postId && go('edit', it.postId)">
							<span v-if="it.time" class="event__time tp-tabular">{{ it.time }}</span>
							<span class="event__title">{{ it.title }}</span>
						</button>
					</div>
				</div>
			</div>
		</div>

		<div class="week__legend tp-muted">
			<span v-for="c in legendChannels" :key="c.id" class="week__legend-item">
				<ChannelDot :channel-id="c.id" small />
				{{ c.name }}
			</span>
			<span class="week__legend-item">
				<span class="week__swatch week__swatch--sent" /> gesendet
			</span>
			<span class="week__legend-item">
				<span class="week__swatch week__swatch--dusk" /> Sonnenuntergang
			</span>
		</div>
	</div>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { showError, showSuccess } from '@nextcloud/dialogs'
import IconCursorMove from 'vue-material-design-icons/CursorMove.vue'
import IconLeft from 'vue-material-design-icons/ChevronLeft.vue'
import IconRight from 'vue-material-design-icons/ChevronRight.vue'
import IconSunset from 'vue-material-design-icons/WeatherSunsetDown.vue'

import ChannelDot from '../components/ChannelDot.vue'
import { api, errorMessage } from '../api.js'
import { go, store, timezone, upsertPost } from '../store.js'
import { channelColor, dayKey, fmtTime, todayIso } from '../utils.js'

/** Höhe einer Stunde im Raster */
const HOUR = 44
const EVENT_MINUTES = 50

const offset = ref(0)
const data = ref(null)
const sent = ref([])
const loading = ref(false)
const scroller = ref(null)
const now = ref(Date.now() / 1000)
let clock = null

const tz = computed(() => data.value?.timezone || timezone())
const today = computed(() => todayIso(tz.value))
const gridStyle = { gridTemplateColumns: '56px repeat(7, minmax(0, 1fr))' }

function addDays(key, n) {
	const [y, m, d] = key.split('-').map(Number)
	return new Date(Date.UTC(y, m - 1, d + n, 12)).toISOString().slice(0, 10)
}
function weekdayIndex(key) {
	const [y, m, d] = key.split('-').map(Number)
	return (new Date(Date.UTC(y, m - 1, d, 12)).getUTCDay() + 6) % 7
}
const monday = computed(() => addDays(addDays(today.value, -weekdayIndex(today.value)), offset.value * 7))
const dayKeys = computed(() => Array.from({ length: 7 }, (_, i) => addDays(monday.value, i)))

const weekNumber = computed(() => {
	const [y, m, d] = monday.value.split('-').map(Number)
	const date = new Date(Date.UTC(y, m - 1, d + 3))
	const firstThursday = new Date(Date.UTC(date.getUTCFullYear(), 0, 4))
	return 1 + Math.round(((date - firstThursday) / 86400000 - 3 + ((firstThursday.getUTCDay() + 6) % 7)) / 7)
})
const rangeLabel = computed(() => {
	const fmt = (key, opts) => {
		const [y, m, d] = key.split('-').map(Number)
		return new Date(Date.UTC(y, m - 1, d, 12)).toLocaleDateString('de-DE', { ...opts, timeZone: 'UTC' })
	}
	const first = dayKeys.value[0]
	const last = dayKeys.value[6]
	return `${fmt(first, { day: 'numeric', month: 'long' })} bis ${fmt(last, { day: 'numeric', month: 'long', year: 'numeric' })}`
})

/** Minuten seit Mitternacht in der Zeitzone */
function minutesOf(ts) {
	const [h, m] = fmtTime(ts, tz.value).split(':').map(Number)
	return h * 60 + m
}

const postsById = computed(() => new Map(store.posts.map(p => [p.id, p])))

function movable(postId) {
	const p = postsById.value.get(postId)
	return !!p && p.permissions?.edit && p.schedule?.type === 'once' && (p.schedule.timeMode || 'fixed') === 'fixed'
}

const days = computed(() => {
	const nowKey = today.value
	const out = dayKeys.value.map((key) => {
		const [y, m, d] = key.split('-').map(Number)
		const date = new Date(Date.UTC(y, m - 1, d, 12))
		const sun = data.value?.sun?.[key]
		return {
			key,
			weekday: date.toLocaleDateString('de-DE', { weekday: 'short', timeZone: 'UTC' }).replace('.', ''),
			date: date.toLocaleDateString('de-DE', { day: 'numeric', month: 'numeric', timeZone: 'UTC' }),
			past: key < nowKey,
			sunset: sun?.sunset ? minutesOf(sun.sunset) / 60 * HOUR : null,
			sunsetLabel: sun?.sunset ? fmtTime(sun.sunset, tz.value) : '',
			items: [],
		}
	})
	const byKey = new Map(out.map(d => [d.key, d]))
	for (const it of data.value?.items || []) {
		const key = dayKey(it.timestamp, tz.value)
		const day = byKey.get(key)
		if (!day) {
			continue
		}
		day.items.push({
			key: `p${it.postId}-${it.timestamp}`,
			postId: it.postId,
			ts: it.timestamp,
			title: it.title,
			channelId: it.channelId,
			approval: it.approval,
			movable: movable(it.postId) && it.timestamp > now.value,
			tooltip: `${fmtTime(it.timestamp, tz.value)} ${it.title} – ${it.channelName}`,
		})
	}
	for (const e of sent.value) {
		const day = byKey.get(dayKey(e.sentAt, tz.value))
		if (!day) {
			continue
		}
		day.items.push({
			key: `l${e.id}`,
			postId: postsById.value.has(e.postId) ? e.postId : null,
			ts: e.occurrence || e.sentAt,
			title: e.postTitle,
			channelId: e.channelId,
			sent: e.status === 'ok',
			failed: e.status === 'error',
			missed: e.status === 'skipped',
			movable: false,
			tooltip: `${fmtTime(e.sentAt, tz.value)} ${e.postTitle} – ${e.status === 'ok' ? 'gesendet' : e.status === 'skipped' ? 'verpasst' : 'fehlgeschlagen'}`,
		})
	}
	// Spalten innerhalb eines Tages, wenn sich Termine überlappen
	for (const day of out) {
		day.items.sort((a, b) => a.ts - b.ts)
		let cluster = []
		let clusterEnd = -1
		const extra = []
		const flush = () => {
			const lanes = []
			for (const it of cluster) {
				let lane = lanes.findIndex(end => end <= it.minutes)
				if (lane === -1) {
					lane = lanes.length
					lanes.push(0)
				}
				lanes[lane] = it.minutes + EVENT_MINUTES
				it.lane = lane
			}
			// Mehr als drei gleichzeitige Termine: die übrigen zu „+N“ zusammenfassen
			const shown = Math.min(lanes.length, 3)
			const hidden = lanes.length > 3 ? cluster.filter(it => it.lane >= 2) : []
			for (const it of cluster) {
				it.hidden = hidden.includes(it)
				it.left = `calc(${(it.lane / shown) * 100}% + 2px)`
				it.width = `calc(${100 / shown}% - 4px)`
			}
			if (hidden.length) {
				extra.push({
					key: 'more-' + day.key + '-' + hidden[0].ts,
					postId: null,
					ts: hidden[0].ts,
					minutes: hidden[0].minutes,
					top: hidden[0].top,
					time: '',
					title: `+${hidden.length} weitere`,
					more: true,
					movable: false,
					channelId: null,
					left: `calc(${(2 / 3) * 100}% + 2px)`,
					width: `calc(${100 / 3}% - 4px)`,
					tooltip: hidden.map(it => `${it.time} ${it.title}`).join('\n'),
				})
			}
			cluster = []
		}
		for (const it of day.items) {
			it.minutes = minutesOf(it.ts)
			it.time = fmtTime(it.ts, tz.value)
			it.top = it.minutes / 60 * HOUR
			if (it.minutes >= clusterEnd) {
				flush()
			}
			cluster.push(it)
			clusterEnd = Math.max(clusterEnd, it.minutes + EVENT_MINUTES)
		}
		flush()
		day.count = day.items.length
		day.items = day.items.filter(it => !it.hidden).concat(extra)
	}
	return out
})

const legendChannels = computed(() => {
	const ids = new Set(days.value.flatMap(d => d.items.map(i => i.channelId)).filter(id => id !== null))
	return store.channels.filter(c => ids.has(c.id)).slice(0, 8)
})

const nowTop = computed(() => minutesOf(now.value) / 60 * HOUR)

async function load() {
	loading.value = true
	try {
		const end = addDays(monday.value, 7)
		const [y, m, d] = end.split('-').map(Number)
		const daysAhead = Math.min(366, Math.max(1, Math.ceil((Date.UTC(y, m - 1, d) / 1000 - Date.now() / 1000) / 86400) + 1))
		const [upcoming, log] = await Promise.all([
			api.upcoming(daysAhead),
			offset.value === 0 ? api.log({ limit: 100 }) : Promise.resolve({ entries: [] }),
		])
		data.value = upcoming
		const keys = new Set(dayKeys.value)
		sent.value = (log.entries || []).filter(e => e.status !== 'retry' && keys.has(dayKey(e.sentAt, upcoming.timezone || tz.value)))
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		loading.value = false
	}
}

function scrollToMorning() {
	nextTick(() => {
		if (!scroller.value) {
			return
		}
		const times = days.value.flatMap(d => d.items.map(i => i.minutes))
		const first = times.length ? Math.min(...times) / 60 : 8
		scroller.value.scrollTop = Math.max(0, Math.min(first, 8) - 1) * HOUR
	})
}

// ---- Verschieben per Ziehen ----

const dragging = ref(null)
const dropDay = ref(null)
const dropTop = ref(null)
const dropMinutes = ref(null)
const dropLabel = computed(() => {
	if (dropMinutes.value === null) {
		return ''
	}
	const h = Math.floor(dropMinutes.value / 60)
	const m = dropMinutes.value % 60
	return `${String(h).padStart(2, '0')}:${String(m).padStart(2, '0')}`
})

function onDragStart(event, it) {
	if (!it.movable) {
		event.preventDefault()
		return
	}
	dragging.value = it
	event.dataTransfer.effectAllowed = 'move'
	event.dataTransfer.setData('text/plain', String(it.postId))
}

function minutesAt(event) {
	const rect = event.currentTarget.getBoundingClientRect()
	const y = event.clientY - rect.top
	return Math.max(0, Math.min(23 * 60 + 45, Math.round(y / HOUR * 4) * 15))
}

function onDragOver(event, day) {
	if (!dragging.value) {
		return
	}
	dropDay.value = day.key
	dropMinutes.value = minutesAt(event)
	dropTop.value = dropMinutes.value / 60 * HOUR
}

function onDragLeave(day) {
	if (dropDay.value === day.key) {
		dropTop.value = null
	}
}

async function onDrop(event, day) {
	const it = dragging.value
	dragging.value = null
	dropDay.value = null
	if (!it) {
		return
	}
	const minutes = minutesAt(event)
	const time = `${String(Math.floor(minutes / 60)).padStart(2, '0')}:${String(minutes % 60).padStart(2, '0')}`
	const post = postsById.value.get(it.postId)
	if (!post) {
		return
	}
	if (day.key < today.value || (day.key === today.value && minutes <= minutesOf(Date.now() / 1000))) {
		showError('Dieser Zeitpunkt liegt in der Vergangenheit.')
		return
	}
	if (post.schedule.date === day.key && post.schedule.time === time) {
		return
	}
	try {
		const updated = await api.updatePost(post.id, {
			schedule: { ...post.schedule, date: day.key, time },
			baseUpdatedAt: post.updatedAt,
		})
		upsertPost(updated)
		showSuccess(`„${post.title}“ verschoben auf ${day.weekday}, ${day.date} um ${time}`)
		await load()
	} catch (e) {
		showError(errorMessage(e))
	}
}

watch(offset, async () => {
	await load()
	scrollToMorning()
})
onMounted(async () => {
	await load()
	scrollToMorning()
	clock = window.setInterval(() => {
		now.value = Date.now() / 1000
	}, 60000)
})
onBeforeUnmount(() => window.clearInterval(clock))
</script>

<style scoped>
.week__nav {
	display: flex;
	align-items: center;
	gap: 4px;
}
.week__hint {
	display: flex;
	align-items: center;
	gap: 6px;
	margin: -12px 0 14px 40px;
	font-size: 0.9em;
}
.week__frame {
	overflow: hidden;
}
.week__head {
	display: grid;
	border-bottom: 1px solid var(--tp-line);
	background: var(--color-background-hover);
}
.week__dayhead {
	display: flex;
	flex-direction: column;
	align-items: center;
	gap: 1px;
	padding: 8px 4px;
	border-left: 1px solid var(--tp-line);
	line-height: 1.2;
}
.week__wd {
	color: var(--color-text-maxcontrast);
	font-size: 0.85em;
}
.week__date {
	font-size: 1.15em;
	font-weight: 650;
}
.week__count {
	min-height: 1.2em;
	color: var(--color-text-maxcontrast);
	font-size: 0.78em;
}
.week__dayhead--today .week__date {
	display: inline-flex;
	align-items: center;
	justify-content: center;
	min-width: 2.2em;
	padding: 0 6px;
	border-radius: var(--border-radius-pill, 999px);
	background: var(--color-primary-element);
	color: var(--color-primary-element-text);
}
.week__dayhead--past {
	opacity: 0.7;
}
.week__scroll {
	position: relative;
	height: min(62vh, 640px);
	overflow-y: auto;
}
.week__loading {
	position: absolute;
	inset: 0;
	display: flex;
	align-items: center;
	justify-content: center;
	z-index: 3;
}
.week__grid {
	display: grid;
	position: relative;
	height: calc(24 * 44px);
	background-image: repeating-linear-gradient(to bottom, var(--tp-line) 0, var(--tp-line) 1px, transparent 1px, transparent 44px);
}
.week__hours {
	position: relative;
}
.week__hour {
	position: absolute;
	right: 8px;
	transform: translateY(-50%);
	color: var(--color-text-maxcontrast);
	font-size: 0.75em;
	background: var(--tp-surface-raised);
	padding: 0 2px;
}
.week__hour:first-child {
	transform: none;
}
.week__col {
	position: relative;
	border-left: 1px solid var(--tp-line);
}
.week__col--today {
	background: color-mix(in srgb, var(--color-primary-element) 5%, transparent);
}
.week__col--past {
	background: color-mix(in srgb, var(--color-text-maxcontrast) 5%, transparent);
}
.week__col--drop {
	background: color-mix(in srgb, var(--color-primary-element) 10%, transparent);
}
.week__now {
	position: absolute;
	left: 0;
	right: 0;
	height: 2px;
	background: var(--color-error);
	z-index: 2;
	pointer-events: none;
}
.week__now::before {
	content: '';
	position: absolute;
	left: -4px;
	top: -3px;
	width: 8px;
	height: 8px;
	border-radius: 50%;
	background: var(--color-error);
}
.week__sunset {
	position: absolute;
	left: 0;
	right: 0;
	display: flex;
	align-items: center;
	justify-content: flex-end;
	gap: 2px;
	padding-right: 4px;
	border-top: 1px dashed var(--tp-dusk);
	color: var(--tp-dusk);
	font-size: 0.72em;
	pointer-events: none;
}
.week__ghost {
	position: absolute;
	left: 2px;
	right: 2px;
	height: calc(50 / 60 * 44px);
	border: 2px dashed var(--color-primary-element);
	border-radius: 6px;
	color: var(--color-primary-element);
	font-weight: 650;
	font-size: 0.85em;
	padding: 2px 6px;
	pointer-events: none;
	z-index: 1;
}
.event {
	position: absolute;
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	justify-content: flex-start;
	gap: 0;
	height: calc(50 / 60 * 44px);
	min-height: 0;
	margin: 0;
	padding: 3px 6px 3px 8px;
	border: 0;
	border-left: 3px solid var(--tp-channel);
	border-radius: 6px;
	background: color-mix(in srgb, var(--tp-channel) 16%, var(--color-main-background));
	color: var(--color-main-text);
	font-weight: normal;
	text-align: start;
	line-height: 1.25;
	overflow: hidden;
	cursor: pointer;
	z-index: 1;
}
.event:hover {
	background: color-mix(in srgb, var(--tp-channel) 26%, var(--color-main-background));
	z-index: 2;
}
.event:focus-visible {
	outline: 2px solid var(--color-main-text);
	outline-offset: 1px;
}
.event--movable {
	cursor: grab;
}
.event--movable:active {
	cursor: grabbing;
}
.event__time {
	font-size: 0.75em;
	font-weight: 650;
	color: var(--color-text-maxcontrast);
}
.event__title {
	max-width: 100%;
	font-size: 0.85em;
	font-weight: 600;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}
.event--sent {
	background: var(--color-background-hover);
	border-left-color: var(--color-success);
}
.event--sent .event__title {
	color: var(--color-text-maxcontrast);
}
.event--failed {
	background: color-mix(in srgb, var(--color-error) 12%, var(--color-main-background));
	border-left-color: var(--color-error);
}
.event--more {
	justify-content: center;
	border-left-color: var(--color-text-maxcontrast);
	background: var(--color-background-hover);
	cursor: default;
}
.event--missed {
	background: color-mix(in srgb, var(--color-warning) 14%, var(--color-main-background));
	border-left-color: var(--color-warning);
}
.event--missed .event__title {
	color: var(--color-text-maxcontrast);
}
.event--pending {
	border-left-style: dashed;
}
.event--rejected .event__title {
	text-decoration: line-through;
}
.week__legend {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 6px 18px;
	margin-top: 12px;
	font-size: 0.9em;
}
.week__legend-item {
	display: inline-flex;
	align-items: center;
	gap: 6px;
}
.week__swatch {
	display: inline-block;
	width: 14px;
	height: 10px;
	border-radius: 3px;
}
.week__swatch--sent {
	background: var(--color-background-hover);
	border-left: 3px solid var(--color-success);
}
.week__swatch--dusk {
	height: 0;
	border-top: 2px dashed var(--tp-dusk);
}
@media (max-width: 900px) {
	.week__frame {
		overflow-x: auto;
	}
	.week__head,
	.week__grid {
		min-width: 760px;
	}
	.week__hint {
		margin-left: 0;
	}
}
</style>
