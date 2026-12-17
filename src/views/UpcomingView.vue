<template>
	<div class="tp-page upcoming">
		<header class="tp-page__header">
			<h2 class="tp-page__title">
				Demnächst
			</h2>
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
			<CrescentCard v-if="showCrescent" />
			<p v-if="data.items.length === 0" class="upcoming__none">
				In diesem Zeitraum ist nichts geplant.
				<NcButton variant="tertiary" @click="go('edit', 'new')">
					Post planen
				</NcButton>
			</p>

			<section v-for="month in months" :key="month.key" class="upcoming__month">
				<h3 class="upcoming__month-name">
					{{ month.name }}
				</h3>
				<ol class="upcoming__days">
					<li v-for="day in month.days"
						:key="day.key"
						class="day"
						:class="{ 'day--today': day.key === today, 'day--quiet': day.items.length === 0 }">
						<div class="day__date" :aria-label="day.label">
							<span class="day__num tp-tabular">{{ day.num }}</span>
							<span class="day__wd">{{ day.weekdayShort }}</span>
						</div>
						<div class="day__body">
							<div class="day__sky">
								<span v-for="m in day.moon" :key="m.timestamp" class="day__moon">
									<MoonIcon :phase="m.phase" :size="15" />
									{{ MOON_LABELS[m.phase] }} <span class="tp-tabular">{{ fmtTime(m.timestamp, tz) }}</span>
								</span>
								<span v-if="day.sun && day.sun.sunset" class="day__sun">
									<IconSunset :size="16" />
									Sonnenuntergang <span class="tp-tabular">{{ fmtTime(day.sun.sunset, tz) }}</span>
								</span>
								<span v-if="day.key === today" class="day__today">Heute</span>
							</div>
							<ul v-if="day.items.length" class="day__items">
								<li v-for="item in day.items" :key="item.postId + '-' + item.timestamp">
									<button type="button" class="slot" :class="{ 'slot--blocked': item.approval === 'rejected', 'slot--pending': item.approval === 'pending' }" @click="go('edit', item.postId)">
										<span class="slot__time tp-tabular">{{ fmtTime(item.timestamp, tz) }}</span>
										<span class="slot__title">{{ item.title }}</span>
										<span class="slot__meta">
											<span v-if="item.approval === 'pending'" class="slot__flag slot__flag--pending">wartet auf Freigabe</span>
											<span v-else-if="item.approval === 'rejected'" class="slot__flag slot__flag--rejected">abgelehnt, wird nicht gesendet</span>
											<span v-if="item.retry" class="slot__retry">neuer Versuch</span>
											<IconImage v-if="item.hasMedia" :size="16" title="Mit Datei" />
											{{ metaLine(item) }}
										</span>
									</button>
								</li>
							</ul>
						</div>
					</li>
				</ol>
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
import { showError } from '@nextcloud/dialogs'
import IconBullhorn from 'vue-material-design-icons/Bullhorn.vue'
import IconImage from 'vue-material-design-icons/ImageOutline.vue'
import IconSunset from 'vue-material-design-icons/WeatherSunsetDown.vue'

import CrescentCard from '../components/CrescentCard.vue'
import MoonIcon from '../components/MoonIcon.vue'
import { api, errorMessage } from '../api.js'
import { go, store, timezone } from '../store.js'
import { dayKey, dayParts, fmtDate, fmtTime, MOON_LABELS, todayIso } from '../utils.js'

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

function metaLine(item) {
	const parts = []
	if (multiChannel.value) {
		parts.push(item.channelName)
	}
	if (teamwork.value) {
		parts.push(item.authorName)
	}
	return parts.join(', ')
}
const data = ref(null)
const loading = ref(false)

const tz = computed(() => data.value?.timezone || timezone())
const today = computed(() => todayIso(tz.value))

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

watch(range, load)
onMounted(load)

// Tage mit Posts oder Mondphasen, nach Monaten gruppiert
const months = computed(() => {
	if (!data.value) {
		return []
	}
	const days = new Map()
	const ensure = (ts) => {
		const key = dayKey(ts, tz.value)
		if (!days.has(key)) {
			const p = dayParts(ts, tz.value)
			days.set(key, {
				key,
				num: p.day,
				weekdayShort: p.weekdayShort.replace('.', ''),
				month: p.month,
				label: fmtDate(ts, tz.value),
				items: [],
				moon: [],
				sun: data.value.sun?.[key] || null,
			})
		}
		return days.get(key)
	}
	for (const item of data.value.items) {
		ensure(item.timestamp).items.push(item)
	}
	for (const m of data.value.moon) {
		ensure(m.timestamp).moon.push(m)
	}
	const sorted = [...days.values()].sort((a, b) => a.key.localeCompare(b.key))
	const groups = []
	for (const day of sorted) {
		let group = groups[groups.length - 1]
		if (!group || group.name !== day.month) {
			group = { key: day.key.slice(0, 7), name: day.month, days: [] }
			groups.push(group)
		}
		group.days.push(day)
	}
	return groups
})
</script>

<style scoped>
.upcoming__range {
	width: 200px;
	min-width: 0 !important;
}
.upcoming__loading {
	display: flex;
	justify-content: center;
	padding: 48px;
}
.upcoming__none {
	margin: 0 0 24px 40px;
	color: var(--color-text-maxcontrast);
}
.upcoming__month {
	margin-bottom: 28px;
}
.upcoming__month-name {
	margin: 0 0 8px 40px;
	font-size: 1.15em;
	font-weight: 600;
}
.upcoming__days {
	list-style: none;
	margin: 0;
	padding: 0;
}

.day {
	display: grid;
	grid-template-columns: 72px 1fr;
	gap: 0 16px;
	padding: 10px 0;
	border-top: 1px solid var(--color-border);
}
.day:last-child {
	border-bottom: 1px solid var(--color-border);
}
.day__date {
	display: flex;
	flex-direction: column;
	align-items: flex-end;
	line-height: 1;
	padding-top: 2px;
}
.day__num {
	font-size: 2.1em;
	font-weight: 300;
	letter-spacing: -0.02em;
}
.day__wd {
	margin-top: 4px;
	color: var(--color-text-maxcontrast);
}
.day--today .day__num {
	font-weight: 600;
	color: var(--color-primary-element);
}
.day--quiet .day__num {
	font-size: 1.4em;
	color: var(--color-text-maxcontrast);
}
.day__sky {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 4px 16px;
	min-height: 24px;
	color: var(--color-text-maxcontrast);
}
.day__moon {
	display: inline-flex;
	align-items: center;
	gap: 6px;
	color: var(--tp-night);
	font-weight: 500;
}
.day__sun {
	display: inline-flex;
	align-items: center;
	gap: 4px;
	color: var(--tp-dusk);
}
.day__today {
	color: var(--color-primary-element);
	font-weight: 600;
}
.day__items {
	list-style: none;
	margin: 4px 0 0;
	padding: 0;
}
.slot {
	display: grid;
	grid-template-columns: 56px minmax(0, 1fr) auto;
	align-items: baseline;
	gap: 12px;
	width: 100%;
	margin: 0;
	padding: 8px 10px;
	border: 0;
	border-radius: var(--border-radius-element, 8px);
	background: transparent;
	color: var(--color-main-text);
	text-align: start;
	font-weight: normal;
	cursor: pointer;
}
.slot:hover {
	background: var(--color-background-hover);
}
.slot:focus-visible {
	outline: 2px solid var(--color-main-text);
	outline-offset: -2px;
}
.slot__time {
	font-weight: 600;
}
.slot__title {
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}
.slot__meta {
	display: inline-flex;
	align-items: center;
	gap: 6px;
	color: var(--color-text-maxcontrast);
	white-space: nowrap;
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
.slot__flag {
	padding: 0 6px;
	border-radius: var(--border-radius-pill, 999px);
	font-size: 0.85em;
	line-height: 1.6;
}
.slot__flag--pending {
	background: var(--color-warning);
	color: var(--color-warning-text, #000);
}
.slot__flag--rejected {
	background: var(--color-error);
	color: var(--color-error-text, #fff);
}
.slot__retry {
	color: var(--color-warning-text, var(--color-warning));
	font-weight: 600;
}
.upcoming__legend {
	margin: 8px 0 0 88px;
	font-size: 0.92em;
}
.upcoming__legend a {
	text-decoration: underline;
}
@media (max-width: 700px) {
	.day {
		grid-template-columns: 48px 1fr;
		gap: 0 10px;
	}
	.slot {
		grid-template-columns: 48px minmax(0, 1fr);
	}
	.slot__meta {
		grid-column: 2;
	}
	.upcoming__legend {
		margin-left: 0;
	}
}
</style>
