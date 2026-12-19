<template>
	<div class="tp-page upcoming">
		<header class="tp-page__header">
			<div class="tp-page__heading">
				<h2 class="tp-page__title">
					Demnächst
				</h2>
				<p class="tp-page__subtitle">
					{{ summary }}
				</p>
			</div>
			<NcSelect v-model="range"
				class="upcoming__range"
				:options="ranges"
				:clearable="false"
				input-label="Zeitraum"
				label-outside
				aria-label-combobox="Zeitraum wählen" />
		</header>

		<div v-if="loading && !data" class="upcoming__loading">
			<NcLoadingIcon :size="32" />
		</div>

		<NcEmptyContent v-else-if="store.channels.length === 0"
			name="Noch kein Kanal eingerichtet"
			description="Lege zuerst einen Telegram-Bot und den Kanal an, in den gesendet werden soll.">
			<template #icon>
				<IconBullhorn />
			</template>
			<template #action>
				<NcButton variant="primary" @click="go('channels')">
					Kanal einrichten
				</NcButton>
			</template>
		</NcEmptyContent>

		<template v-else-if="data">
			<!-- Überfällig: Termin vorbei, aber nicht gesendet -->
			<section v-if="overdue.length" class="tp-section upcoming__overdue">
				<h3 class="tp-section__title">
					<IconAlert :size="18" class="upcoming__overdue-icon" />
					Überfällig
					<span class="tp-section__count">{{ overdue.length }}</span>
				</h3>
				<ul class="tp-card upcoming__items">
					<li v-for="post in overdue" :key="'o' + post.id" class="slot slot--overdue">
						<button type="button" class="slot__main" @click="go('edit', post.id)">
							<span class="slot__time">
								<span class="tp-tabular">{{ fmtTime(post.nextRun, tz) }}</span>
								<span class="slot__day">{{ fmtWhen(post.nextRun, tz).split(',')[0] }}</span>
							</span>
							<span class="slot__bar" :style="{ background: channelColor(post.channelId) }" />
							<span class="slot__body">
								<span class="slot__title">{{ post.title }}</span>
								<span class="slot__excerpt">{{ excerpt(post.content, 140) || post.scheduleSummary }}</span>
							</span>
							<span class="slot__aside">
								<span class="tp-chip tp-chip--error">Seit {{ fmtIn(post.nextRun).replace('vor ', '') }}</span>
							</span>
						</button>
						<div class="slot__actions">
							<NcButton v-if="post.permissions && post.permissions.send" variant="secondary" @click="sendNow(post)">
								<template #icon>
									<IconSend :size="18" />
								</template>
								Jetzt senden
							</NcButton>
						</div>
					</li>
				</ul>
			</section>

			<CrescentCard v-if="showCrescent" compact class="upcoming__sky" />

			<NcEmptyContent v-if="data.items.length === 0 && overdue.length === 0"
				name="Nichts geplant"
				:description="`In den nächsten ${range.label} ist kein Post vorgesehen.`">
				<template #icon>
					<IconCalendarBlank />
				</template>
				<template #action>
					<NcButton variant="primary" @click="go('edit', 'new')">
						Post planen
					</NcButton>
				</template>
			</NcEmptyContent>

			<section v-for="group in groups" :key="group.key" class="tp-section">
				<h3 class="tp-section__title">
					{{ group.name }}
					<span v-if="group.count" class="tp-section__count">{{ group.count === 1 ? '1 Post' : `${group.count} Posts` }}</span>
				</h3>
				<div class="tp-card upcoming__group">
					<div v-for="day in group.days" :key="day.key" class="day" :class="{ 'day--today': day.key === today }">
						<div class="day__head">
							<span class="day__label">{{ day.label }}</span>
							<span v-for="m in day.moon" :key="m.timestamp" class="day__moon">
								<MoonIcon :phase="m.phase" :size="14" />
								{{ MOON_LABELS[m.phase] }} <span class="tp-tabular">{{ fmtTime(m.timestamp, tz) }}</span>
							</span>
							<span v-if="day.sun && day.sun.sunset && day.items.length" class="day__sun">
								<IconSunset :size="15" />
								<span class="tp-tabular">{{ fmtTime(day.sun.sunset, tz) }}</span>
							</span>
						</div>
						<ul v-if="day.items.length" class="upcoming__items">
							<li v-for="item in day.items"
								:key="item.postId + '-' + item.timestamp"
								class="slot"
								:class="{ 'slot--blocked': item.approval === 'rejected', 'slot--pending': item.approval === 'pending' }">
								<button type="button" class="slot__main" @click="go('edit', item.postId)">
									<span class="slot__time tp-tabular">{{ fmtTime(item.timestamp, tz) }}</span>
									<span class="slot__bar" :style="{ background: channelColor(item.channelId) }" />
									<span class="slot__body">
										<span class="slot__title">{{ item.title }}</span>
										<span v-if="textOf(item)" class="slot__excerpt">{{ textOf(item) }}</span>
										<span class="slot__meta">
											<span v-if="multiChannel" class="slot__channel">
												<ChannelDot :channel-id="item.channelId" small />
												{{ item.channelName }}
											</span>
											<span v-if="teamwork">{{ item.authorName }}</span>
											<IconImage v-if="item.hasMedia" :size="15" title="Mit Datei" />
										</span>
									</span>
									<span class="slot__aside">
										<span v-if="item.approval === 'pending'" class="tp-chip tp-chip--warning">Wartet auf Freigabe</span>
										<span v-else-if="item.approval === 'rejected'" class="tp-chip tp-chip--error">Abgelehnt</span>
										<span v-else-if="item.retry" class="tp-chip tp-chip--warning">Neuer Versuch</span>
										<span class="slot__in tp-tabular">{{ fmtIn(item.timestamp) }}</span>
									</span>
								</button>
							</li>
						</ul>
						<p v-else class="day__quiet">
							Heute steht nichts mehr an.
						</p>
					</div>
				</div>
			</section>

			<p class="upcoming__legend tp-muted">
				Mondphasen und Sonnenuntergang beziehen sich auf
				<template v-if="store.settings?.effectiveLocation">
					{{ store.settings.effectiveLocation.name || 'deinen Standort' }}.
				</template>
				<template v-else>
					deine Zeitzone. Für Sonnenzeiten
					<a href="#" @click.prevent="store.settingsOpen = true">Standort festlegen</a>.
				</template>
			</p>
		</template>
	</div>
</template>

<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import { showError, showSuccess } from '@nextcloud/dialogs'
import IconAlert from 'vue-material-design-icons/AlertCircle.vue'
import IconBullhorn from 'vue-material-design-icons/Bullhorn.vue'
import IconCalendarBlank from 'vue-material-design-icons/CalendarBlankOutline.vue'
import IconImage from 'vue-material-design-icons/ImageOutline.vue'
import IconSend from 'vue-material-design-icons/Send.vue'
import IconSunset from 'vue-material-design-icons/WeatherSunsetDown.vue'

import ChannelDot from '../components/ChannelDot.vue'
import CrescentCard from '../components/CrescentCard.vue'
import MoonIcon from '../components/MoonIcon.vue'
import { api, errorMessage } from '../api.js'
import { channelName, go, loadStatus, reloadPosts, store, timezone } from '../store.js'
import { channelColor, dayKey, excerpt, fmtIn, fmtTime, fmtWhen, isOverdue, MOON_LABELS, todayIso } from '../utils.js'

const ranges = [
	{ id: 14, label: '2 Wochen' },
	{ id: 45, label: '6 Wochen' },
	{ id: 92, label: '3 Monate' },
	{ id: 183, label: '6 Monate' },
	{ id: 366, label: '12 Monate' },
]
const range = ref(ranges[1])
/** Sichel-Prognose, sobald ein Standort bekannt ist */
const showCrescent = computed(() => !!store.settings?.effectiveLocation)
const multiChannel = computed(() => store.channels.length > 1)
const teamwork = computed(() => store.channels.some(c => c.teamSize > 0 || !c.isOwner))
const data = ref(null)
const loading = ref(false)

const tz = computed(() => data.value?.timezone || timezone())
const today = computed(() => todayIso(tz.value))

const overdue = computed(() => store.posts.filter(p => isOverdue(p)).sort((a, b) => a.nextRun - b.nextRun))

const postsById = computed(() => new Map(store.posts.map(p => [p.id, p])))
function textOf(item) {
	return excerpt(postsById.value.get(item.postId)?.content, 120)
}

const summary = computed(() => {
	if (!data.value) {
		return 'Was in den nächsten Wochen gesendet wird.'
	}
	const now = Date.now() / 1000
	const next = data.value.items.find(i => i.timestamp > now && i.approval !== 'rejected')
	if (!next) {
		return `In den nächsten ${range.value.label} ist nichts geplant.`
	}
	return `Als Nächstes: „${next.title}“ ${fmtWhen(next.timestamp, tz.value).replace(/^Heute, /, 'heute um ').replace(/^Morgen, /, 'morgen um ')}`
		+ (multiChannel.value ? ` in ${channelName(next.channelId)}` : '') + '.'
})

async function load() {
	loading.value = true
	try {
		data.value = await api.upcoming(range.value.id)
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		loading.value = false
	}
}

async function sendNow(post) {
	if (!window.confirm(`„${post.title}“ jetzt sofort an ${channelName(post.channelId)} senden?`)) {
		return
	}
	try {
		const result = await api.sendNow(post.id)
		showSuccess(result.note ? 'Gesendet. ' + result.note : 'Gesendet')
		await reloadPosts()
		loadStatus()
	} catch (e) {
		showError(errorMessage(e))
	}
}

watch(range, load)
onMounted(load)

/** Kalendertag (YYYY-MM-DD) plus n Tage. */
function addDays(key, n) {
	const [y, m, d] = key.split('-').map(Number)
	const date = new Date(Date.UTC(y, m - 1, d + n, 12))
	return date.toISOString().slice(0, 10)
}
function weekdayOf(key) {
	const [y, m, d] = key.split('-').map(Number)
	return (new Date(Date.UTC(y, m - 1, d, 12)).getUTCDay() + 6) % 7 // 0 = Montag
}
function labelOf(key) {
	const [y, m, d] = key.split('-').map(Number)
	return new Date(Date.UTC(y, m - 1, d, 12)).toLocaleDateString('de-DE', { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'UTC' })
}
function monthOf(key) {
	const [y, m] = key.split('-').map(Number)
	return new Date(Date.UTC(y, m - 1, 15)).toLocaleDateString('de-DE', { month: 'long', year: 'numeric', timeZone: 'UTC' })
}

// Tage mit Posts (und Mondphasen an solchen Tagen), gruppiert nach Heute, Morgen, Woche, Monat
const groups = computed(() => {
	if (!data.value) {
		return []
	}
	const days = new Map()
	const ensure = (key) => {
		if (!days.has(key)) {
			days.set(key, { key, label: labelOf(key), items: [], moon: [], sun: data.value.sun?.[key] || null })
		}
		return days.get(key)
	}
	for (const item of data.value.items) {
		ensure(dayKey(item.timestamp, tz.value)).items.push(item)
	}
	for (const m of data.value.moon) {
		const key = dayKey(m.timestamp, tz.value)
		if (days.has(key)) {
			days.get(key).moon.push(m)
		}
	}
	const t = today.value
	const tomorrow = addDays(t, 1)
	const endOfWeek = addDays(t, 6 - weekdayOf(t))
	const endOfNextWeek = addDays(endOfWeek, 7)
	const out = []
	const push = (key, name) => {
		let g = out.find(x => x.key === key)
		if (!g) {
			g = { key, name, days: [], count: 0 }
			out.push(g)
		}
		return g
	}
	// Heute immer zeigen, auch ohne Post
	ensure(t)
	for (const day of [...days.values()].sort((a, b) => a.key.localeCompare(b.key))) {
		let g
		if (day.key === t) {
			g = push('today', 'Heute')
			day.label = labelOf(day.key)
		} else if (day.key === tomorrow) {
			g = push('tomorrow', 'Morgen')
		} else if (day.key <= endOfWeek) {
			g = push('week', 'Diese Woche')
		} else if (day.key <= endOfNextWeek) {
			g = push('next', 'Nächste Woche')
		} else {
			g = push(day.key.slice(0, 7), monthOf(day.key))
		}
		g.days.push(day)
		g.count += day.items.length
	}
	return out.filter(g => g.count > 0 || g.key === 'today')
})
</script>

<style scoped>
.upcoming__range {
	width: 180px;
	min-width: 0 !important;
}
.upcoming__loading {
	display: flex;
	justify-content: center;
	padding: 48px;
}
.upcoming__sky {
	margin-bottom: 28px;
}
.upcoming__overdue .tp-section__title {
	color: var(--color-error-text, var(--color-error));
}
.upcoming__overdue-icon {
	align-self: center;
}
.upcoming__overdue .tp-card {
	border-color: color-mix(in srgb, var(--color-error) 45%, transparent);
}
.upcoming__group {
	overflow: hidden;
}
.upcoming__items {
	list-style: none;
	margin: 0;
	padding: 4px;
}

.day + .day {
	border-top: 1px solid var(--tp-line);
}
.day__head {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 4px 14px;
	padding: 10px 16px 2px;
	color: var(--color-text-maxcontrast);
	font-size: 0.92em;
}
.day__label {
	font-weight: 600;
	color: var(--color-main-text);
}
.day--today .day__label {
	color: var(--color-primary-element);
}
.day__moon {
	display: inline-flex;
	align-items: center;
	gap: 5px;
	color: var(--tp-night);
	font-weight: 500;
}
.day__sun {
	display: inline-flex;
	align-items: center;
	gap: 3px;
	color: var(--tp-dusk);
}
.day__quiet {
	margin: 0;
	padding: 4px 16px 12px;
	color: var(--color-text-maxcontrast);
}

.slot {
	display: flex;
	align-items: center;
	gap: 8px;
	border-radius: var(--tp-radius-small);
}
.slot + .slot {
	margin-top: 2px;
}
.slot__main {
	display: grid;
	grid-template-columns: 56px 3px minmax(0, 1fr) auto;
	align-items: center;
	gap: 0 14px;
	flex: 1 1 auto;
	min-width: 0;
	margin: 0;
	padding: 10px 12px;
	border: 0;
	border-radius: var(--tp-radius-small);
	background: transparent;
	color: var(--color-main-text);
	text-align: start;
	font-weight: normal;
	cursor: pointer;
}
.slot__main:hover {
	background: var(--color-background-hover);
}
.slot__main:focus-visible {
	outline: 2px solid var(--color-main-text);
	outline-offset: -2px;
}
.slot__time {
	display: flex;
	flex-direction: column;
	font-weight: 650;
	font-size: 1.05em;
}
.slot__day {
	font-size: 0.78em;
	font-weight: 500;
	color: var(--color-text-maxcontrast);
}
.slot__bar {
	align-self: stretch;
	width: 3px;
	border-radius: 2px;
}
.slot__body {
	display: flex;
	flex-direction: column;
	gap: 2px;
	min-width: 0;
}
.slot__title {
	font-weight: 600;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}
.slot__excerpt {
	color: var(--color-text-maxcontrast);
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}
.slot__meta {
	display: inline-flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 4px 12px;
	color: var(--color-text-maxcontrast);
	font-size: 0.88em;
}
.slot__channel {
	display: inline-flex;
	align-items: center;
	gap: 6px;
}
.slot__aside {
	display: flex;
	flex-direction: column;
	align-items: flex-end;
	gap: 4px;
	white-space: nowrap;
}
.slot__in {
	color: var(--color-text-maxcontrast);
	font-size: 0.9em;
}
.slot__actions {
	padding-inline-end: 8px;
}
.slot--pending .slot__title {
	color: var(--color-text-maxcontrast);
}
.slot--blocked .slot__time,
.slot--blocked .slot__title {
	color: var(--color-text-maxcontrast);
	text-decoration: line-through;
	text-decoration-thickness: 1px;
}
.upcoming__legend {
	margin: 4px 0 0;
	font-size: 0.9em;
}
.upcoming__legend a {
	text-decoration: underline;
}
@media (max-width: 700px) {
	.slot {
		flex-wrap: wrap;
	}
	.slot__main {
		grid-template-columns: 48px 3px minmax(0, 1fr);
		gap: 0 10px;
	}
	.slot__aside {
		grid-column: 3;
		flex-direction: row;
		align-items: center;
		margin-top: 6px;
	}
	.slot__actions {
		padding: 0 12px 10px 72px;
	}
}
</style>
