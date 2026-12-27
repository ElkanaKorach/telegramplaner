<template>
	<div class="cs">
		<div class="cs__form">
			<slot name="top" />

			<h3 class="cs__heading">
				Was im Kanal passiert
			</h3>
			<ol class="cs__steps">
				<li v-for="step in steps"
					:key="step.key"
					class="cs__step"
					:class="{ 'cs__step--off': !form[step.flag], 'cs__step--focus': focus === step.key }"
					@focusin="focus = step.key">
					<span class="cs__marker" aria-hidden="true">
						<component :is="step.icon" :size="18" />
					</span>
					<div class="cs__step-body">
						<div class="cs__step-head">
							<NcCheckboxRadioSwitch v-model="form[step.flag]" type="switch" :disabled="!canEdit">
								{{ step.title }}
							</NcCheckboxRadioSwitch>
							<span class="cs__when tp-muted">{{ step.when() }}</span>
						</div>
						<p class="cs__hint tp-muted">
							{{ step.hint }}
						</p>

						<div v-if="form[step.flag]" class="cs__opts">
							<template v-if="step.key === 'countdown'">
								<label class="cs__inline">
									<span>Posten</span>
									<select v-model.number="form.countdownDays" :disabled="!canEdit">
										<option :value="0">{{ isEvent ? 'sofort nach dem Speichern' : 'sobald der Livestream geplant ist' }}</option>
										<option :value="1">1 Tag vorher</option>
										<option :value="2">2 Tage vorher</option>
										<option :value="3">3 Tage vorher</option>
										<option :value="7">1 Woche vorher</option>
										<option :value="14">2 Wochen vorher</option>
										<option :value="30">1 Monat vorher</option>
									</select>
								</label>
								<NcCheckboxRadioSwitch v-model="form.pin" :disabled="!canEdit">
									oben im Kanal anpinnen (ohne Benachrichtigung)
								</NcCheckboxRadioSwitch>
								<label class="cs__inline">
									<span>Text des Link-Knopfs</span>
									<input v-model="form.linkLabel"
										type="text"
										maxlength="40"
										class="cs__label"
										:placeholder="isEvent ? '🔗 Mehr dazu' : '🔔 Zum Livestream'"
										:disabled="!canEdit">
								</label>
							</template>
							<label v-else-if="step.key === 'day'" class="cs__inline">
								<span>Uhrzeit am Vortag</span>
								<input v-model="form.dayTime" type="time" :disabled="!canEdit">
							</label>
							<label v-else-if="step.key === 'soon'" class="cs__inline">
								<span>Minuten vor dem Start</span>
								<input v-model.number="form.soonMinutes"
									type="number"
									min="1"
									max="180"
									class="cs__num"
									:disabled="!canEdit">
							</label>
							<NcCheckboxRadioSwitch v-else-if="step.key === 'live' && !isEvent" v-model="form.spontaneous" :disabled="!canEdit">
								auch wenn ein Livestream ohne Planung gestartet wird
							</NcCheckboxRadioSwitch>
							<NcCheckboxRadioSwitch v-else-if="step.key === 'end'" v-model="form.cleanup" :disabled="!canEdit">
								Erinnerungen und Startnachricht danach löschen, damit nur der Rückblick bleibt
							</NcCheckboxRadioSwitch>

							<details class="cs__text" :open="!!form.texts[step.key]">
								<summary @click="focus = step.key">
									Text anpassen{{ form.texts[step.key] ? ' (eigener Text)' : '' }}
								</summary>
								<textarea :ref="el => { if (el) areas[step.key] = el }"
									:value="form.texts[step.key] || texts[step.key]"
									rows="4"
									:disabled="!canEdit"
									:aria-label="`Text: ${step.title}`"
									@input="setText(step.key, $event.target.value)"
									@focus="focus = step.key" />
								<div v-if="canEdit" class="cs__chips" aria-label="Platzhalter einfügen">
									<button v-for="p in placeholders"
										:key="p.key"
										type="button"
										class="cs__chip"
										:title="p.help"
										@click="insert(step.key, p.key)">
										{{ tok(p.key) }}
									</button>
									<NcButton v-if="form.texts[step.key]"
										variant="tertiary"
										size="small"
										@click="setText(step.key, '')">
										Standardtext
									</NcButton>
								</div>
							</details>
						</div>
					</div>
				</li>
			</ol>

			<!-- Weitere Kanäle -->
			<section class="cs__targets" @focusin="focus = 'target'">
				<h3 class="cs__heading">
					Auch in anderen Kanälen ankündigen
				</h3>
				<p class="cs__hint tp-muted">
					Dort erscheinen dieselben Nachrichten – Countdown, Erinnerungen, Start und Rückblick – mit einem fertigen Knopf
					{{ isEvent ? `zu „${channelName}“` : 'zum Livestream' }}.
				</p>
				<p v-if="!targetChoices.length" class="cs__hint tp-muted">
					Du arbeitest in keinem weiteren Kanal mit.
				</p>
				<div v-else class="cs__channels" role="group" aria-label="Weitere Kanäle">
					<NcCheckboxRadioSwitch v-for="c in targetChoices"
						:key="c.channelId"
						:model-value="form.targets.includes(c.channelId)"
						:disabled="!canEdit"
						@update:model-value="toggleTarget(c.channelId, $event)">
						{{ c.name }}
					</NcCheckboxRadioSwitch>
				</div>
				<label v-if="form.targets.length" class="cs__field">
					<span>Link zum Kanal „{{ channelName }}“</span>
					<input v-model="form.channelLink"
						type="url"
						inputmode="url"
						:placeholder="autoLink || 'https://t.me/+Einladungslink'"
						:disabled="!canEdit">
					<small class="tp-muted">
						{{ autoLink
							? `Leer lassen für ${autoLink}. Bei Bedarf einen Einladungslink eintragen.`
							: 'Der Kanal hat keinen öffentlichen @Namen. Trag einen Einladungslink ein, sonst fehlt der Knopf zum Kanal.' }}
					</small>
				</label>
			</section>

			<details class="cs__legend">
				<summary>Was bedeuten die Platzhalter?</summary>
				<dl>
					<template v-for="p in placeholders" :key="p.key">
						<dt><code>{{ tok(p.key) }}</code></dt>
						<dd>{{ p.help }}</dd>
					</template>
				</dl>
			</details>
		</div>

		<aside class="cs__preview" aria-label="Vorschau">
			<div class="cs__preview-head">
				<span class="cs__preview-title">So sieht es aus</span>
				<NcLoadingIcon v-if="previewLoading" :size="18" />
			</div>
			<div class="cs__picker" role="group" aria-label="Nachricht für die Vorschau">
				<button v-for="(item, i) in preview"
					:key="i"
					type="button"
					class="cs__pick"
					:class="{ 'cs__pick--on': previewIndex === i }"
					:aria-pressed="previewIndex === i ? 'true' : 'false'"
					@click="pickPreview(i)">
					{{ item.label }}
				</button>
			</div>
			<TelegramPreview v-if="current"
				:html="current.html"
				:buttons="current.buttons || []"
				:channel-name="current.key === 'target' ? (current.channelName || 'Anderer Kanal') : channelName"
				:channel-id="current.key === 'target' ? (form.targets[0] || 0) : channelId"
				:pin="['countdown', 'target'].includes(current.key) && form.pin"
				:time-label="['countdown', 'target'].includes(current.key) ? 'bearbeitet' : ''" />
			<p class="cs__hint tp-muted">
				Datum und Uhrzeit (gepunktet unterstrichen) zeigt Telegram allen in ihrer eigenen Zeitzone an.
			</p>
			<NcNoteCard v-if="previewError" type="warning">
				{{ previewError }}
			</NcNoteCard>
		</aside>
	</div>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import IconBell from 'vue-material-design-icons/BellOutline.vue'
import IconCalendar from 'vue-material-design-icons/CalendarClock.vue'
import IconCheck from 'vue-material-design-icons/CheckCircleOutline.vue'
import IconLive from 'vue-material-design-icons/Broadcast.vue'
import IconPlay from 'vue-material-design-icons/PlayCircleOutline.vue'
import IconTimer from 'vue-material-design-icons/TimerOutline.vue'
import TelegramPreview from './TelegramPreview.vue'
import { api, errorMessage } from '../api.js'
import { debounce } from '../utils.js'

/** Einstellungen: countdown, countdownDays, pin, day, dayTime, soon, soonMinutes, live, spontaneous, end, cleanup, texts, targets, channelLink, linkLabel */
const form = defineModel({ type: Object, required: true })

const props = defineProps({
	kind: { type: String, default: 'livestream' },
	channelId: { type: Number, required: true },
	channelName: { type: String, default: '' },
	/** Kanäle für „Auch in anderen Kanälen“: [{ channelId, name, canCreate }] */
	channels: { type: Array, default: () => [] },
	/** Link zum Kanal, wenn er öffentlich ist */
	autoLink: { type: String, default: '' },
	defaults: { type: Object, default: () => ({}) },
	canEdit: { type: Boolean, default: true },
	/** Beispielwerte für die Vorschau: { title, location, link, recurring } */
	sample: { type: Object, default: () => ({}) },
	/** Vorschau laden (aus, solange z. B. ein Dialog geschlossen ist) */
	active: { type: Boolean, default: true },
})

const isEvent = computed(() => props.kind === 'event')
const focus = ref('countdown')
const areas = {}

const targetChoices = computed(() => props.channels.filter(c => c.canCreate && c.channelId !== props.channelId))

function toggleTarget(id, on) {
	const set = new Set(form.value.targets || [])
	if (on) {
		set.add(id)
	} else {
		set.delete(id)
	}
	form.value.targets = [...set]
}

const placeholders = computed(() => [
	{ key: 'titel', help: isEvent.value ? 'Name der Veranstaltung' : 'Name des Livestreams' },
	{ key: 'countdown', help: '„Noch 2 Tage, 4 Std.“ – zählt herunter, in der letzten Stunde minutengenau' },
	{ key: 'beginn', help: 'Wochentag, Datum und Uhrzeit des Beginns, in der Zeitzone der Lesenden' },
	{ key: 'datum', help: 'Datum ausgeschrieben, z. B. Sonntag, 28. Dezember 2026' },
	{ key: 'uhrzeit', help: 'Uhrzeit des Beginns, z. B. 19:00' },
	...(isEvent.value
		? [
			{ key: 'ort', help: 'Ort der Veranstaltung (ohne Ort fällt die Zeile weg)' },
			{ key: 'naechstes', help: 'Nächster Termin, wenn sie sich wiederholt (sonst fällt die Zeile weg)' },
		]
		: [{ key: 'dauer', help: 'Wie lange der Livestream lief (nach dem Ende)' }]),
	{ key: 'minuten', help: 'Minuten bis zum Beginn (für die Erinnerung kurz vorher)' },
	{ key: 'wo', help: '„hier im Kanal“ – in anderen Kanälen „im Kanal …“ mit Link' },
	{ key: 'kanal', help: 'Name des Kanals mit Link' },
	{ key: 'link', help: 'Link (ohne Link fällt die Zeile weg)' },
])

const daysLabel = (d) => ({ 1: '1 Tag', 7: '1 Woche', 14: '2 Wochen', 30: '1 Monat' }[d] || `${d} Tage`)

const steps = computed(() => [
	{
		key: 'countdown',
		flag: 'countdown',
		icon: IconTimer,
		title: 'Countdown-Nachricht',
		hint: `Eine einzige Nachricht, die herunterzählt. Bis eine Stunde vorher passt der Planer sie alle 5 Minuten an, in der letzten Stunde zählt Telegram selbst jede Minute. Zum Beginn wird daraus „${isEvent.value ? 'Jetzt geht’s los' : 'Jetzt live'}“.`,
		when: () => form.value.countdownDays > 0 ? `${daysLabel(form.value.countdownDays)} vorher` : 'sofort',
	},
	{
		key: 'day',
		flag: 'day',
		icon: IconCalendar,
		title: 'Erinnerung am Vortag',
		hint: 'Eine kurze Nachricht am Abend davor, mit Benachrichtigung.',
		when: () => `am Vortag, ${form.value.dayTime || '18:00'} Uhr`,
	},
	{
		key: 'soon',
		flag: 'soon',
		icon: IconBell,
		title: 'Erinnerung kurz vorher',
		hint: 'Holt alle rechtzeitig dazu.',
		when: () => `${form.value.soonMinutes || 10} Min. vorher`,
	},
	{
		key: 'live',
		flag: 'live',
		icon: isEvent.value ? IconPlay : IconLive,
		title: isEvent.value ? '„Jetzt geht’s los“ zum Beginn' : '„Jetzt live“ zum Start',
		hint: isEvent.value
			? 'Zur eingetragenen Uhrzeit.'
			: 'Sobald der Livestream in Telegram startet. Bei von Hand eingetragenen zur geplanten Zeit oder per Knopf.',
		when: () => 'zum Beginn',
	},
	{
		key: 'end',
		flag: 'end',
		icon: IconCheck,
		title: 'Rückblick nach dem Ende',
		hint: isEvent.value
			? 'Die Countdown-Nachricht zeigt danach, dass es vorbei ist – bei wiederkehrenden Veranstaltungen mit dem nächsten Termin – und wird losgelöst.'
			: 'Die Countdown-Nachricht zeigt danach, dass der Livestream vorbei ist und wie lange er lief, und wird losgelöst.',
		when: () => 'nach dem Ende',
	},
])

const tok = (name) => '{' + name + '}'

function setText(key, value) {
	const v = value.trim() === '' || value === texts.value[key] ? '' : value
	const next = { ...(form.value.texts || {}) }
	if (v === '') {
		delete next[key]
	} else {
		next[key] = v
	}
	form.value.texts = next
}

function insert(key, name) {
	const el = areas[key]
	const text = form.value.texts[key] || texts.value[key] || ''
	const token = `{${name}}`
	const at = el && typeof el.selectionStart === 'number' ? el.selectionStart : text.length
	const end = el && typeof el.selectionEnd === 'number' ? el.selectionEnd : at
	setText(key, text.slice(0, at) + token + text.slice(end))
	focus.value = key
	window.requestAnimationFrame(() => {
		if (el) {
			el.focus()
			el.setSelectionRange(at + token.length, at + token.length)
		}
	})
}

// ---- Vorschau ----
const preview = ref([])
const previewIndex = ref(0)
const previewLoading = ref(false)
const previewError = ref('')
let manualPick = false

const current = computed(() => preview.value[previewIndex.value] || null)
const serverDefaults = ref({})
/** Standardtexte: vom Aufrufer oder aus der Vorschau */
const texts = computed(() => Object.keys(props.defaults || {}).length ? props.defaults : serverDefaults.value)

const FOCUS_INDEX = { countdown: 0, day: 2, soon: 3, live: 4, end: 5, target: 6 }
watch(focus, (key) => {
	if (!manualPick && FOCUS_INDEX[key] !== undefined) {
		previewIndex.value = FOCUS_INDEX[key]
	}
	manualPick = false
})
function pickPreview(i) {
	manualPick = true
	previewIndex.value = i
	window.setTimeout(() => { manualPick = false }, 0)
}

function payload() {
	const out = JSON.parse(JSON.stringify(form.value))
	out.dayTime = /^\d{2}:\d{2}$/.test(out.dayTime || '') ? out.dayTime : '18:00'
	out.enabled = true
	return out
}

async function loadPreview() {
	if (!props.active || !props.channelId) {
		return
	}
	previewLoading.value = true
	try {
		const data = await api.streamPreview(props.channelId, payload(), props.kind, props.sample)
		preview.value = data.items
		serverDefaults.value = data.defaults || {}
		previewError.value = ''
	} catch (e) {
		previewError.value = errorMessage(e)
	} finally {
		previewLoading.value = false
	}
}
const loadPreviewSoon = debounce(loadPreview, 350)

watch(() => [props.active, props.channelId, props.kind], ([active]) => {
	if (active) {
		focus.value = 'countdown'
		previewIndex.value = 0
		loadPreview()
	}
}, { immediate: true })
watch(() => JSON.stringify([form.value, props.sample]), () => {
	if (props.active) {
		loadPreviewSoon()
	}
})
</script>

<style scoped>
.cs {
	display: grid;
	grid-template-columns: minmax(0, 1fr) minmax(260px, 340px);
	gap: 24px;
	align-items: start;
}
.cs__form {
	display: flex;
	flex-direction: column;
	gap: 14px;
	min-width: 0;
}
.cs__hint {
	margin: 2px 0 0;
	font-size: 0.92em;
	line-height: 1.45;
}
.cs__field {
	display: flex;
	flex-direction: column;
	gap: 4px;
}
.cs__field > span,
.cs__inline > span {
	font-weight: 600;
}
.cs__field input {
	width: 100%;
	max-width: 420px;
	margin: 0;
}
.cs__heading {
	margin: 6px 0 0;
	font-size: 1.05em;
	font-weight: 700;
}
.cs__steps {
	list-style: none;
	margin: 0;
	padding: 0;
}
.cs__step {
	position: relative;
	display: grid;
	grid-template-columns: 34px minmax(0, 1fr);
	gap: 10px;
	padding-bottom: 16px;
}
/* Verbindungslinie zwischen den Schritten */
.cs__step:not(:last-child)::before {
	content: '';
	position: absolute;
	top: 34px;
	bottom: 0;
	left: 16px;
	width: 2px;
	background: var(--tp-line);
}
.cs__marker {
	position: relative;
	display: inline-flex;
	align-items: center;
	justify-content: center;
	width: 34px;
	height: 34px;
	border-radius: 50%;
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text, var(--color-primary-element));
}
.cs__step--off .cs__marker {
	background: var(--color-background-dark);
	color: var(--color-text-maxcontrast);
}
.cs__step--focus .cs__marker {
	box-shadow: 0 0 0 2px var(--color-primary-element);
}
.cs__step-head {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: space-between;
	gap: 4px 12px;
}
.cs__step-head :deep(.checkbox-radio-switch__text) {
	font-weight: 600;
}
.cs__when {
	font-size: 0.9em;
}
.cs__step--off .cs__hint {
	display: none;
}
.cs__opts {
	display: flex;
	flex-direction: column;
	gap: 8px;
	margin-top: 8px;
}
.cs__inline {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px;
}
.cs__inline select,
.cs__inline input {
	margin: 0;
}
.cs__num {
	width: 90px;
}
.cs__label {
	width: 200px;
}
.cs__text summary,
.cs__legend summary {
	cursor: pointer;
	width: fit-content;
}
.cs__text summary {
	color: var(--color-primary-element);
	font-weight: 600;
}
.cs__text textarea {
	display: block;
	width: 100%;
	margin: 8px 0 6px;
	font-family: inherit;
	resize: vertical;
}
.cs__chips {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 6px;
}
.cs__chip {
	min-height: 30px;
	margin: 0;
	padding: 0 8px;
	border: 1px solid var(--tp-line-strong);
	border-radius: var(--tp-radius-small);
	background: var(--color-main-background);
	color: var(--color-main-text);
	font-family: var(--font-face-monospace, monospace);
	font-size: 0.85em;
	font-weight: normal;
	cursor: pointer;
}
.cs__chip:hover {
	background: var(--color-background-hover);
}
.cs__targets {
	display: flex;
	flex-direction: column;
	gap: 8px;
	padding: 12px 14px;
	border-radius: var(--tp-radius);
	background: var(--color-background-hover);
}
.cs__targets .cs__heading {
	margin: 0;
}
.cs__channels {
	display: flex;
	flex-wrap: wrap;
	gap: 0 16px;
}
.cs__legend summary {
	color: var(--color-text-maxcontrast);
}
.cs__legend dl {
	display: grid;
	grid-template-columns: max-content 1fr;
	gap: 4px 12px;
	margin: 8px 0 0;
}
.cs__legend dd {
	margin: 0;
}
.cs__preview {
	position: sticky;
	top: 0;
	display: flex;
	flex-direction: column;
	gap: 10px;
}
.cs__preview-head {
	display: flex;
	align-items: center;
	justify-content: space-between;
}
.cs__preview-title {
	font-weight: 700;
}
.cs__picker {
	display: flex;
	flex-wrap: wrap;
	gap: 4px;
}
.cs__pick {
	min-height: 30px;
	margin: 0;
	padding: 0 10px;
	border: 1px solid var(--tp-line);
	border-radius: 999px;
	background: transparent;
	color: var(--color-main-text);
	font-size: 0.85em;
	font-weight: normal;
	cursor: pointer;
}
.cs__pick:hover {
	background: var(--color-background-hover);
}
.cs__pick--on,
.cs__pick--on:hover {
	border-color: var(--color-primary-element);
	background: var(--color-primary-element);
	color: var(--color-primary-element-text);
}
.cs__pick:focus-visible,
.cs__chip:focus-visible {
	outline: 2px solid var(--color-main-text);
	outline-offset: 2px;
}
@media (max-width: 820px) {
	.cs {
		grid-template-columns: minmax(0, 1fr);
	}
	.cs__preview {
		position: static;
	}
}
</style>
