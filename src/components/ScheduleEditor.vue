<template>
	<div class="schedule">
		<div class="schedule__types" role="radiogroup" aria-label="Wiederholung">
			<button v-for="t in shownTypes"
				:key="t.id"
				type="button"
				role="radio"
				class="type"
				:class="{ 'type--on': s.type === t.id }"
				:aria-checked="s.type === t.id ? 'true' : 'false'"
				@click="setType(t.id)">
				<span class="type__name">
					<MoonIcon v-if="t.id === 'moon'" phase="first" :size="15" />
					{{ t.label }}
				</span>
				<span class="type__hint">{{ t.hint }}</span>
			</button>
		</div>

		<!-- Regel -->
		<div class="schedule__rule">
			<template v-if="s.type === 'once'">
				<label class="field">
					<span class="field__label">Datum</span>
					<input v-model="s.date" type="date" :min="today" required>
				</label>
			</template>

			<template v-else-if="s.type === 'daily'">
				<label class="inline">
					<span>Wiederholen</span>
					<select v-model.number="s.interval">
						<option v-for="o in intervalOptions('daily')" :key="o.value" :value="o.value">
							{{ o.label }}
						</option>
					</select>
				</label>
			</template>

			<template v-else-if="s.type === 'weekly'">
				<div class="field">
					<span class="field__label">An diesen Tagen</span>
					<PillToggle v-model="s.weekdays" :options="WEEKDAYS" label="Wochentage" />
				</div>
				<label class="inline">
					<span>Wiederholen</span>
					<select v-model.number="s.interval">
						<option v-for="o in intervalOptions('weekly')" :key="o.value" :value="o.value">
							{{ o.label }}
						</option>
					</select>
				</label>
			</template>

			<template v-else-if="s.type === 'monthly' || s.type === 'yearly'">
				<div v-if="s.type === 'yearly'" class="inline">
					<span>Im</span>
					<select v-model.number="s.month" aria-label="Monat">
						<option v-for="m in MONTHS" :key="m.value" :value="m.value">
							{{ m.long }}
						</option>
					</select>
				</div>
				<fieldset class="daymode">
					<legend class="field__label">
						Tag
					</legend>
					<label class="daymode__row">
						<input v-model="s.dayMode" type="radio" value="day">
						<span>am</span>
						<input v-model.number="s.monthDay"
							type="number"
							min="1"
							max="31"
							class="num"
							aria-label="Tag im Monat"
							@focus="s.dayMode = 'day'">
						<span>.</span>
						<span v-if="s.monthDay > 28" class="tp-muted">in kürzeren Monaten am letzten Tag</span>
					</label>
					<label class="daymode__row">
						<input v-model="s.dayMode" type="radio" value="weekday">
						<span>am</span>
						<select v-model.number="s.nth" aria-label="Der wievielte" @focus="s.dayMode = 'weekday'">
							<option v-for="n in nths" :key="n.value" :value="n.value">
								{{ n.label }}
							</option>
						</select>
						<select v-model.number="s.nthWeekday" aria-label="Wochentag" @focus="s.dayMode = 'weekday'">
							<option v-for="d in WEEKDAYS" :key="d.value" :value="d.value">
								{{ d.long }}
							</option>
						</select>
					</label>
					<label class="daymode__row">
						<input v-model="s.dayMode" type="radio" value="last">
						<span>am letzten Tag des Monats</span>
					</label>
				</fieldset>
				<label class="inline">
					<span>Wiederholen</span>
					<select v-model.number="s.interval">
						<option v-for="o in intervalOptions(s.type)" :key="o.value" :value="o.value">
							{{ o.label }}
						</option>
					</select>
				</label>
			</template>

			<template v-else-if="s.type === 'follow'">
				<label class="field">
					<span class="field__label">Gesendet nach dem Post</span>
					<select v-model.number="s.afterPostId" required>
						<option :value="null" disabled>
							Post wählen …
						</option>
						<option v-for="p in leaderOptions" :key="p.id" :value="p.id">
							{{ p.title }}
						</option>
					</select>
				</label>
				<div class="inline">
					<span>mit Abstand</span>
					<input v-model.number="delayValue"
						type="number"
						min="0"
						max="10080"
						class="num"
						aria-label="Abstand">
					<select v-model="delayUnit" aria-label="Einheit">
						<option value="1">
							Minuten
						</option>
						<option value="60">
							Stunden
						</option>
						<option value="1440">
							Tagen
						</option>
					</select>
				</div>
				<p class="hint">
					Jedes Mal, wenn der gewählte Post planmäßig gesendet wurde, folgt dieser Post nach dem Abstand. „Jetzt senden“ löst ihn nicht aus.
				</p>
			</template>

			<template v-else-if="s.type === 'sighting'">
				<div class="inline">
					<span>Gesendet wird</span>
					<select v-model.number="s.dayOffset" aria-label="Abstand zur Sichtung">
						<option v-for="o in sightingOffsets" :key="o.value" :value="o.value">
							{{ o.label }}
						</option>
					</select>
				</div>
				<p class="hint">
					Der Post wartet, bis jemand die erste Sichel bestätigt – per Knopf in Telegram oder unter „Biblischer Kalender“.
					Wird sie an einem Abend nicht gesehen, verschiebt sich alles um einen Tag. Die Neumond-Sichtung muss für den Kanal
					eingeschaltet sein.
				</p>
			</template>

			<template v-else-if="s.type === 'moon'">
				<div class="field">
					<span class="field__label">Mondphase</span>
					<div class="phases" role="radiogroup" aria-label="Mondphase">
						<button v-for="p in phases"
							:key="p.id"
							type="button"
							role="radio"
							class="phase"
							:class="{ 'phase--on': s.moonPhase === p.id }"
							:aria-checked="s.moonPhase === p.id ? 'true' : 'false'"
							@click="s.moonPhase = p.id">
							<MoonIcon :phase="p.id" :size="22" />
							<span>{{ p.label }}</span>
							<span v-if="nextPhase(p.id)" class="phase__next tp-tabular">{{ nextPhase(p.id) }}</span>
						</button>
					</div>
				</div>
				<div v-if="s.moonPhase === 'crescent'" class="inline">
					<span>Sichtbar</span>
					<select v-model="s.crescentLevel" aria-label="Sichtbarkeit">
						<option value="A">
							leicht mit bloßem Auge
						</option>
						<option value="B">
							mit bloßem Auge bei klarem Himmel
						</option>
						<option value="C">
							eventuell mit bloßem Auge (erst mit Fernglas finden)
						</option>
						<option value="D">
							mit Fernglas
						</option>
					</select>
				</div>
				<div class="inline">
					<span>Gesendet wird</span>
					<select v-model.number="s.moonOffset" aria-label="Tagesversatz">
						<option v-for="o in moonOffsets" :key="o.value" :value="o.value">
							{{ o.label }}
						</option>
					</select>
				</div>
				<p v-if="s.moonPhase === 'crescent'" class="hint">
					Berechnet für den Standort des Kanals nach dem Kriterium von Yallop: der erste Abend nach dem Neumond,
					an dem die junge Sichel in der gewählten Stärke sichtbar sein dürfte. Wetter wird nicht berücksichtigt.
				</p>
				<p v-else class="hint">
					Maßgeblich ist der Kalendertag, an dem die Phase in deiner Zeitzone eintritt (astronomisch berechnet).
					Für den Tag nach dem Neumond wähle „1 Tag danach“.
				</p>
			</template>
		</div>

		<!-- Uhrzeit -->
		<div v-if="s.type !== 'follow'" class="schedule__time">
			<NcRadioGroup v-model="s.timeMode" label="Uhrzeit">
				<NcRadioGroupButton v-if="s.type === 'sighting' && !s.dayOffset" value="immediate" label="Sofort" />
				<NcRadioGroupButton value="fixed" label="Feste Uhrzeit" />
				<NcRadioGroupButton value="sunrise" label="Sonnenaufgang" />
				<NcRadioGroupButton value="sunset" label="Sonnenuntergang" />
				<NcRadioGroupButton v-if="s.type === 'moon' && s.moonPhase !== 'crescent'" value="moment" label="Exakter Zeitpunkt" />
			</NcRadioGroup>

			<p v-if="s.timeMode === 'immediate'" class="hint">
				Direkt nachdem die Sichtung bestätigt wurde.
			</p>
			<div v-else-if="s.timeMode === 'fixed'" class="inline">
				<span>um</span>
				<input v-model="s.time" type="time" required aria-label="Uhrzeit">
				<span>Uhr</span>
			</div>
			<template v-else>
				<div class="inline">
					<input v-model.number="offsetAbs"
						type="number"
						min="0"
						max="720"
						class="num"
						aria-label="Minuten">
					<span>Minuten</span>
					<select v-model="offsetDir" aria-label="Davor oder danach">
						<option value="-1">
							vor
						</option>
						<option value="1">
							nach
						</option>
					</select>
					<span>{{ eventName }}</span>
				</div>
				<p v-if="s.timeMode !== 'moment' && location" class="hint hint--sun">
					<IconSunset :size="16" />
					Ort: {{ location.name || `${location.latitude}, ${location.longitude}` }}.
					<template v-if="sun && sun.sunrise && sun.sunset">
						Heute: Aufgang {{ fmtTime(sun.sunrise, s.timezone) }}, Untergang {{ fmtTime(sun.sunset, s.timezone) }} Uhr.
					</template>
				</p>
				<NcNoteCard v-if="s.timeMode !== 'moment' && !location" type="warning">
					Für Sonnenzeiten fehlt ein Standort.
					<NcButton variant="tertiary" @click="store.settingsOpen = true">
						Standort festlegen
					</NcButton>
				</NcNoteCard>
			</template>
		</div>

		<!-- Zeitraum -->
		<details v-if="s.type !== 'once' && s.type !== 'follow' && s.type !== 'sighting'" class="schedule__range" :open="rangeOpen">
			<summary>Zeitraum, Anzahl und Zeitzone</summary>
			<div class="range-grid">
				<label class="field">
					<span class="field__label">Beginnt am</span>
					<input v-model="s.start" type="date">
				</label>
				<label class="field">
					<span class="field__label">Endet am (optional)</span>
					<input :value="s.end || ''" type="date" :min="s.start" @input="s.end = $event.target.value || null">
				</label>
				<label class="field">
					<span class="field__label">Höchstens so oft senden (optional)</span>
					<input :value="s.maxRuns || ''"
						type="number"
						min="1"
						class="num num--wide"
						@input="s.maxRuns = $event.target.value ? Number($event.target.value) : null">
				</label>
			</div>
			<div v-if="s.type !== 'yearly'" class="field">
				<span class="field__label">Nur in diesen Monaten (keine Auswahl = alle)</span>
				<PillToggle v-model="s.months" :options="MONTHS" label="Monate" />
			</div>
			<div class="field field--tz">
				<NcTimezonePicker v-model="s.timezone" />
			</div>
		</details>
		<div v-else-if="s.type === 'once'" class="field field--tz">
			<NcTimezonePicker v-model="s.timezone" />
		</div>
	</div>
</template>

<script setup>
import { computed, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcRadioGroup from '@nextcloud/vue/components/NcRadioGroup'
import NcRadioGroupButton from '@nextcloud/vue/components/NcRadioGroupButton'
import NcTimezonePicker from '@nextcloud/vue/components/NcTimezonePicker'
import IconSunset from 'vue-material-design-icons/WeatherSunsetDown.vue'

import MoonIcon from './MoonIcon.vue'
import PillToggle from './PillToggle.vue'
import { store } from '../store.js'
import { fmtDateTimeShort, fmtTime, MONTHS, todayIso, WEEKDAYS } from '../utils.js'

const s = defineModel({ type: Object, required: true })

// „Sofort“ gibt es nur am Abend der Sichtung
watch(() => s.value.dayOffset, (d) => {
	if (s.value.type === 'sighting' && d > 0 && s.value.timeMode === 'immediate') {
		s.value.timeMode = 'fixed'
	}
})
const props = defineProps({
	/** Ort, der für diesen Post gilt (Kanal, sonst persönlich, sonst Administration) */
	location: { type: Object, default: null },
	sun: { type: Object, default: null },
	/** Eigener Post (darf nicht auf sich selbst folgen) */
	postId: { type: [Number, String], default: null },
	/** nur diese Arten anbieten (z. B. für wiederkehrende Veranstaltungen) */
	allowedTypes: { type: Array, default: null },
})

const types = [
	{ id: 'once', label: 'Einmalig', hint: 'an einem bestimmten Tag' },
	{ id: 'daily', label: 'Täglich', hint: 'jeden Tag oder alle paar Tage' },
	{ id: 'weekly', label: 'Wöchentlich', hint: 'z. B. jeden Freitag' },
	{ id: 'monthly', label: 'Monatlich', hint: 'z. B. am 1. oder am 2. Dienstag' },
	{ id: 'yearly', label: 'Jährlich', hint: 'z. B. jedes Jahr am 1. April' },
	{ id: 'moon', label: 'Mondphase', hint: 'Neumond, erste Sichel, Vollmond' },
	{ id: 'follow', label: 'Nach einem Post', hint: 'z. B. 2 Std. nach der Ankündigung' },
	{ id: 'sighting', label: 'Nach der Sichtung', hint: 'wenn die erste Sichel bestätigt ist' },
]

const shownTypes = computed(() => props.allowedTypes ? types.filter(t => props.allowedTypes.includes(t.id)) : types)

const sightingOffsets = [
	{ value: 0, label: 'am Abend der Sichtung' },
	{ value: 1, label: 'am Tag danach (1. Tag des Monats)' },
	...Array.from({ length: 14 }, (_, i) => ({ value: i + 2, label: `${i + 2} Tage danach` })),
	{ value: 29, label: '29 Tage danach' },
]

const phases = [
	{ id: 'new', label: 'Neumond' },
	{ id: 'crescent', label: 'Erste Sichel' },
	{ id: 'first', label: 'Zunehmender Halbmond' },
	{ id: 'full', label: 'Vollmond' },
	{ id: 'last', label: 'Abnehmender Halbmond' },
]

const nths = [
	{ value: 1, label: '1.' },
	{ value: 2, label: '2.' },
	{ value: 3, label: '3.' },
	{ value: 4, label: '4.' },
	{ value: 5, label: '5.' },
	{ value: -1, label: 'letzten' },
]

const moonOffsets = computed(() => {
	const list = []
	for (let d = -7; d <= 15; d++) {
		let label
		if (d === 0) label = 'am Tag der Mondphase'
		else if (d === 1) label = '1 Tag danach'
		else if (d === -1) label = '1 Tag davor'
		else label = d > 0 ? `${d} Tage danach` : `${-d} Tage davor`
		list.push({ value: d, label })
	}
	return list
})

const today = computed(() => todayIso(s.value.timezone))

const leaderOptions = computed(() => store.posts
	.filter(p => p.id !== props.postId)
	.map(p => ({ id: p.id, title: `${p.title} (${p.scheduleSummary})` }))
	.sort((a, b) => a.title.localeCompare(b.title, 'de')))

const delayUnit = computed({
	get: () => {
		const m = s.value.delayMinutes || 0
		if (m > 0 && m % 1440 === 0) return '1440'
		if (m > 0 && m % 60 === 0) return '60'
		return s.value._unit || '1'
	},
	set: (unit) => {
		const value = delayValue.value
		s.value._unit = unit
		s.value.delayMinutes = Math.min(10080, value * Number(unit))
	},
})
const delayValue = computed({
	get: () => Math.round((s.value.delayMinutes || 0) / Number(delayUnit.value)),
	set: (v) => {
		s.value.delayMinutes = Math.min(10080, Math.max(0, Number(v) || 0) * Number(delayUnit.value))
	},
})
const location = computed(() => props.location || store.settings?.effectiveLocation || null)
const sun = computed(() => props.sun || (props.location ? null : store.settings?.sun) || null)
const rangeOpen = computed(() => !!(s.value.end || s.value.maxRuns || (s.value.months && s.value.months.length)))

const eventName = computed(() => ({
	sunrise: 'Sonnenaufgang',
	sunset: 'Sonnenuntergang',
	moment: 'dem exakten Zeitpunkt der Mondphase',
}[s.value.timeMode]))

const offsetAbs = computed({
	get: () => Math.abs(s.value.offset || 0),
	set: (v) => {
		const sign = (s.value.offset || 0) > 0 ? 1 : -1
		s.value.offset = sign * Math.min(720, Math.max(0, Number(v) || 0))
	},
})
const offsetDir = computed({
	get: () => ((s.value.offset || 0) > 0 ? '1' : '-1'),
	set: (v) => {
		s.value.offset = Math.abs(s.value.offset || 0) * Number(v)
	},
})

const INTERVALS = {
	daily: { max: 30, one: 'jeden Tag', many: (n) => `jeden ${n}. Tag` },
	weekly: { max: 12, one: 'jede Woche', many: (n) => `jede ${n}. Woche` },
	monthly: { max: 12, one: 'jeden Monat', many: (n) => `jeden ${n}. Monat` },
	yearly: { max: 10, one: 'jedes Jahr', many: (n) => `jedes ${n}. Jahr` },
}

function intervalOptions(type) {
	const def = INTERVALS[type]
	const list = [{ value: 1, label: def.one }]
	for (let n = 2; n <= def.max; n++) {
		list.push({ value: n, label: def.many(n) })
	}
	if (s.value.interval > def.max) {
		list.push({ value: s.value.interval, label: def.many(s.value.interval) })
	}
	return list
}

function setType(type) {
	s.value.type = type
	if (type !== 'moon' && s.value.timeMode === 'moment') {
		s.value.timeMode = 'fixed'
	}
	if (type === 'sighting') {
		s.value.dayOffset = s.value.dayOffset ?? 0
		if (!s.value.dayOffset) {
			s.value.timeMode = 'immediate'
		}
	} else if (s.value.timeMode === 'immediate') {
		s.value.timeMode = 'fixed'
	}
	if (type === 'follow' && s.value.delayMinutes === undefined) {
		s.value.delayMinutes = 120
		s.value.afterPostId = s.value.afterPostId ?? null
	}
	if (type === 'weekly' && (!s.value.weekdays || s.value.weekdays.length === 0)) {
		s.value.weekdays = [5]
	}
}

function nextPhase(phase) {
	if (phase === 'crescent') {
		return ''
	}
	const ts = store.settings?.moon?.[phase]
	return ts ? fmtDateTimeShort(ts, s.value.timezone) : ''
}
</script>

<style scoped>
.schedule {
	display: flex;
	flex-direction: column;
	gap: 20px;
}
.schedule__types {
	display: grid;
	grid-template-columns: repeat(3, minmax(0, 1fr));
	gap: 8px;
}
.type {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	gap: 2px;
	margin: 0;
	padding: 10px 12px;
	border: 1px solid var(--color-border-dark);
	border-radius: var(--border-radius-large, 12px);
	background: var(--color-main-background);
	color: var(--color-main-text);
	text-align: start;
	font-weight: normal;
	cursor: pointer;
}
.type:hover {
	background: var(--color-background-hover);
}
.type:focus-visible {
	outline: 2px solid var(--color-main-text);
	outline-offset: 2px;
}
.type--on,
.type--on:hover {
	border-color: var(--color-primary-element);
	background: var(--color-primary-element-light);
	box-shadow: inset 0 0 0 1px var(--color-primary-element);
}
.type__name {
	display: inline-flex;
	align-items: center;
	gap: 6px;
	font-weight: 600;
}
.type__hint {
	font-size: 0.88em;
	color: var(--color-text-maxcontrast);
}
.type--on .type__hint {
	color: var(--color-primary-element-light-text);
}

.schedule__rule,
.schedule__time {
	display: flex;
	flex-direction: column;
	gap: 12px;
}
.field {
	display: flex;
	flex-direction: column;
	gap: 6px;
}
.field__label {
	font-weight: 600;
	padding: 0;
}
.inline {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px;
}
.inline input,
.inline select,
.field input,
.daymode select,
.daymode input[type='number'] {
	margin: 0;
}
.num {
	width: 72px;
}
.num--wide {
	width: 110px;
}
.daymode {
	display: flex;
	flex-direction: column;
	gap: 8px;
	margin: 0;
	padding: 0;
	border: 0;
}
.daymode__row {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px;
}
.phases {
	display: grid;
	grid-template-columns: repeat(4, minmax(0, 1fr));
	gap: 8px;
}
.phase {
	display: flex;
	flex-direction: column;
	align-items: center;
	gap: 6px;
	margin: 0;
	padding: 12px 8px;
	border: 1px solid var(--color-border-dark);
	border-radius: var(--border-radius-large, 12px);
	background: var(--color-main-background);
	color: var(--color-main-text);
	font-weight: normal;
	text-align: center;
	line-height: 1.25;
	cursor: pointer;
}
.phase:hover {
	background: var(--color-background-hover);
}
.phase:focus-visible {
	outline: 2px solid var(--color-main-text);
	outline-offset: 2px;
}
.phase--on,
.phase--on:hover {
	border-color: var(--tp-night);
	box-shadow: inset 0 0 0 1px var(--tp-night);
	background: var(--color-background-hover);
	font-weight: 600;
}
.phase__next {
	font-size: 0.82em;
	color: var(--color-text-maxcontrast);
	font-weight: normal;
}
.hint {
	margin: 0;
	color: var(--color-text-maxcontrast);
	font-size: 0.92em;
	max-width: 62ch;
}
.hint--sun {
	display: flex;
	align-items: flex-start;
	gap: 6px;
	color: var(--tp-dusk);
}
.schedule__range {
	border-top: 1px solid var(--color-border);
	padding-top: 12px;
}
.schedule__range summary {
	cursor: pointer;
	font-weight: 600;
	padding: 4px 0;
}
.schedule__range[open] summary {
	margin-bottom: 12px;
}
.range-grid {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(190px, 1fr));
	gap: 12px 16px;
	margin-bottom: 16px;
}
.field--tz {
	margin-top: 12px;
	max-width: 360px;
}
@media (max-width: 560px) {
	.schedule__types {
		grid-template-columns: repeat(2, minmax(0, 1fr));
	}
	.phases {
		grid-template-columns: repeat(2, minmax(0, 1fr));
	}
}
</style>
