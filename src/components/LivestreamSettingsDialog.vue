<template>
	<NcDialog :open="open"
		:name="entry ? `Livestream-Automatik: ${entry.name}` : 'Livestream-Automatik'"
		size="large"
		:buttons="buttons"
		@update:open="$emit('update:open', $event)">
		<div v-if="entry" class="ls">
			<div class="ls__form">
				<NcNoteCard v-if="!entry.canEdit" type="info">
					Nur die Person, der der Kanal gehört, kann die Automatik ändern.
				</NcNoteCard>

				<div class="ls__master">
					<NcCheckboxRadioSwitch v-model="form.enabled" type="switch" :disabled="!entry.canEdit">
						<strong>In Telegram geplante Livestreams automatisch übernehmen</strong>
					</NcCheckboxRadioSwitch>
					<p class="ls__hint tp-muted">
						Planst oder startest du in diesem Kanal einen Livestream, sieht der Planer das sofort und sendet die
						Nachrichten unten. Der Bot muss dafür Admin im Kanal sein. Livestreams auf YouTube & Co. trägst du in der
						Übersicht von Hand ein – für sie gelten dieselben Nachrichten.
					</p>
				</div>

				<label class="ls__field">
					<span>Name des Livestreams</span>
					<input v-model="form.title"
						type="text"
						maxlength="120"
						placeholder="z. B. Bibelabend live"
						:disabled="!entry.canEdit">
					<small class="tp-muted">Telegram überträgt keinen Titel. Einzelne Livestreams kannst du in der Übersicht umbenennen.</small>
				</label>

				<h3 class="ls__heading">
					Was im Kanal passiert
				</h3>
				<ol class="ls__steps">
					<li v-for="step in steps"
						:key="step.key"
						class="ls__step"
						:class="{ 'ls__step--off': !form[step.flag], 'ls__step--focus': focus === step.key }"
						@focusin="focus = step.key">
						<span class="ls__marker" aria-hidden="true">
							<component :is="step.icon" :size="18" />
						</span>
						<div class="ls__step-body">
							<div class="ls__step-head">
								<NcCheckboxRadioSwitch v-model="form[step.flag]" type="switch" :disabled="!entry.canEdit">
									{{ step.title }}
								</NcCheckboxRadioSwitch>
								<span class="ls__when tp-muted">{{ step.when() }}</span>
							</div>
							<p class="ls__hint tp-muted">
								{{ step.hint }}
							</p>

							<div v-if="form[step.flag]" class="ls__opts">
								<template v-if="step.key === 'countdown'">
									<label class="ls__inline">
										<span>Posten</span>
										<select v-model.number="form.countdownDays" :disabled="!entry.canEdit">
											<option :value="0">sobald der Livestream geplant ist</option>
											<option :value="1">1 Tag vorher</option>
											<option :value="2">2 Tage vorher</option>
											<option :value="3">3 Tage vorher</option>
											<option :value="7">1 Woche vorher</option>
										</select>
									</label>
									<NcCheckboxRadioSwitch v-model="form.pin" :disabled="!entry.canEdit">
										oben im Kanal anpinnen (ohne Benachrichtigung)
									</NcCheckboxRadioSwitch>
								</template>
								<label v-else-if="step.key === 'day'" class="ls__inline">
									<span>Uhrzeit am Vortag</span>
									<input v-model="form.dayTime" type="time" :disabled="!entry.canEdit">
								</label>
								<label v-else-if="step.key === 'soon'" class="ls__inline">
									<span>Minuten vor dem Start</span>
									<input v-model.number="form.soonMinutes"
										type="number"
										min="1"
										max="180"
										class="ls__num"
										:disabled="!entry.canEdit">
								</label>
								<NcCheckboxRadioSwitch v-else-if="step.key === 'live'" v-model="form.spontaneous" :disabled="!entry.canEdit">
									auch wenn ein Livestream ohne Planung gestartet wird
								</NcCheckboxRadioSwitch>
								<NcCheckboxRadioSwitch v-else-if="step.key === 'end'" v-model="form.cleanup" :disabled="!entry.canEdit">
									Erinnerungen und „Jetzt live“ danach löschen, damit nur der Rückblick bleibt
								</NcCheckboxRadioSwitch>

								<details class="ls__text" :open="!!form.texts[step.key]">
									<summary @click="focus = step.key">
										Text anpassen{{ form.texts[step.key] ? ' (eigener Text)' : '' }}
									</summary>
									<textarea :ref="el => { if (el) areas[step.key] = el }"
										:value="form.texts[step.key] || defaults[step.key]"
										rows="4"
										:disabled="!entry.canEdit"
										@input="setText(step.key, $event.target.value)"
										@focus="focus = step.key" />
									<div v-if="entry.canEdit" class="ls__chips" aria-label="Platzhalter einfügen">
										<button v-for="p in placeholders"
											:key="p.key"
											type="button"
											class="ls__chip"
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

				<details class="ls__legend">
					<summary>Was bedeuten die Platzhalter?</summary>
					<dl>
						<template v-for="p in placeholders" :key="p.key">
							<dt><code>{{ tok(p.key) }}</code></dt>
							<dd>{{ p.help }}</dd>
						</template>
					</dl>
				</details>
			</div>

			<aside class="ls__preview" aria-label="Vorschau">
				<div class="ls__preview-head">
					<span class="ls__preview-title">So sieht es im Kanal aus</span>
					<NcLoadingIcon v-if="previewLoading" :size="18" />
				</div>
				<div class="ls__picker" role="group" aria-label="Nachricht für die Vorschau">
					<button v-for="(item, i) in preview"
						:key="i"
						type="button"
						class="ls__pick"
						:class="{ 'ls__pick--on': previewIndex === i }"
						:aria-pressed="previewIndex === i ? 'true' : 'false'"
						@click="pickPreview(i)">
						{{ item.label }}
					</button>
				</div>
				<TelegramPreview v-if="current"
					:html="current.html"
					:buttons="previewButtons"
					:channel-name="entry.name"
					:channel-id="entry.channelId"
					:pin="current.key === 'countdown' && form.pin"
					:time-label="current.key === 'countdown' ? 'bearbeitet' : ''" />
				<p class="ls__hint tp-muted">
					Datum und Uhrzeit (gepunktet unterstrichen) zeigt Telegram allen in ihrer eigenen Zeitzone an.
				</p>
				<NcNoteCard v-if="previewError" type="warning">
					{{ previewError }}
				</NcNoteCard>
			</aside>
		</div>
	</NcDialog>
</template>

<script setup>
import { computed, reactive, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { showError, showSuccess } from '@nextcloud/dialogs'
import IconBell from 'vue-material-design-icons/BellOutline.vue'
import IconCalendar from 'vue-material-design-icons/CalendarClock.vue'
import IconCheck from 'vue-material-design-icons/CheckCircleOutline.vue'
import IconLive from 'vue-material-design-icons/Broadcast.vue'
import IconTimer from 'vue-material-design-icons/TimerOutline.vue'
import TelegramPreview from './TelegramPreview.vue'
import { api, errorMessage } from '../api.js'
import { debounce } from '../utils.js'

const props = defineProps({
	open: { type: Boolean, default: false },
	/** Eintrag aus api.streams().channels */
	entry: { type: Object, default: null },
	defaults: { type: Object, default: () => ({}) },
})
const emit = defineEmits(['update:open', 'saved'])

const form = reactive({ texts: {} })
const original = ref('')
const saving = ref(false)
const focus = ref('countdown')
const areas = {}

function reset() {
	const s = props.entry?.settings || {}
	Object.assign(form, JSON.parse(JSON.stringify(s)))
	form.texts = { ...(s.texts || {}) }
	original.value = JSON.stringify(form)
	focus.value = 'countdown'
	previewIndex.value = 0
}

const dirty = computed(() => JSON.stringify(form) !== original.value)

const placeholders = [
	{ key: 'titel', help: 'Name des Livestreams' },
	{ key: 'countdown', help: '„Noch 2 Tage, 4 Std.“ – zählt herunter, in der letzten Stunde minutengenau' },
	{ key: 'beginn', help: 'Wochentag, Datum und Uhrzeit des Starts, in der Zeitzone der Lesenden' },
	{ key: 'datum', help: 'Datum ausgeschrieben, z. B. Sonntag, 28. Dezember 2026' },
	{ key: 'uhrzeit', help: 'Uhrzeit des Starts, z. B. 19:00' },
	{ key: 'minuten', help: 'Minuten bis zum Start (für die Erinnerung kurz vorher)' },
	{ key: 'dauer', help: 'Wie lange der Livestream lief (nach dem Ende)' },
	{ key: 'link', help: 'Link zum Livestream' },
]

const steps = [
	{
		key: 'countdown',
		flag: 'countdown',
		icon: IconTimer,
		title: 'Countdown-Nachricht',
		hint: 'Eine einzige Nachricht, die herunterzählt. Bis eine Stunde vorher passt der Planer sie alle 5 Minuten an, in der letzten Stunde zählt Telegram selbst jede Minute. Zum Start wird daraus „Jetzt live“.',
		when: () => form.countdownDays > 0 ? `${form.countdownDays === 7 ? '1 Woche' : form.countdownDays === 1 ? '1 Tag' : `${form.countdownDays} Tage`} vorher` : 'sofort',
	},
	{
		key: 'day',
		flag: 'day',
		icon: IconCalendar,
		title: 'Erinnerung am Vortag',
		hint: 'Eine kurze Nachricht am Abend davor, mit Benachrichtigung.',
		when: () => `am Vortag, ${form.dayTime || '18:00'} Uhr`,
	},
	{
		key: 'soon',
		flag: 'soon',
		icon: IconBell,
		title: 'Erinnerung kurz vorher',
		hint: 'Holt alle rechtzeitig dazu.',
		when: () => `${form.soonMinutes || 10} Min. vorher`,
	},
	{
		key: 'live',
		flag: 'live',
		icon: IconLive,
		title: '„Jetzt live“ zum Start',
		hint: 'Sobald der Livestream in Telegram startet. Bei von Hand eingetragenen zur geplanten Zeit oder per Knopf.',
		when: () => 'beim Start',
	},
	{
		key: 'end',
		flag: 'end',
		icon: IconCheck,
		title: 'Rückblick nach dem Ende',
		hint: 'Die Countdown-Nachricht zeigt danach, dass der Livestream vorbei ist und wie lange er lief, und wird losgelöst.',
		when: () => 'nach dem Ende',
	},
]

const tok = (name) => '{' + name + '}'

function setText(key, value) {
	const v = value.trim() === '' || value === props.defaults[key] ? '' : value
	if (v === '') {
		delete form.texts[key]
	} else {
		form.texts[key] = v
	}
}

function insert(key, name) {
	const el = areas[key]
	const text = form.texts[key] || props.defaults[key] || ''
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
const previewButtons = computed(() => {
	const key = current.value?.key
	if (!current.value || current.value.label === 'Nach dem Ende' || !['countdown', 'live'].includes(key)) {
		return []
	}
	return [[{ text: key === 'live' ? '▶️ Jetzt zuschauen' : '🔔 Zum Livestream', url: '#' }]]
})

const FOCUS_INDEX = { countdown: 0, day: 2, soon: 3, live: 4, end: 5 }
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

async function loadPreview() {
	if (!props.entry) {
		return
	}
	previewLoading.value = true
	try {
		const data = await api.streamPreview(props.entry.channelId, payload())
		preview.value = data.items
		previewError.value = ''
	} catch (e) {
		previewError.value = errorMessage(e)
	} finally {
		previewLoading.value = false
	}
}
const loadPreviewSoon = debounce(loadPreview, 350)

function payload() {
	const out = JSON.parse(JSON.stringify(form))
	out.dayTime = /^\d{2}:\d{2}$/.test(out.dayTime || '') ? out.dayTime : '18:00'
	return out
}

watch(() => [props.open, props.entry?.channelId], ([open]) => {
	if (open) {
		reset()
		preview.value = []
		loadPreview()
	}
}, { immediate: true })
watch(() => JSON.stringify(form), () => {
	if (props.open) {
		loadPreviewSoon()
	}
})

async function save() {
	if (!/^\d{2}:\d{2}$/.test(form.dayTime || '')) {
		showError('Bitte eine gültige Uhrzeit für die Erinnerung am Vortag angeben.')
		return
	}
	saving.value = true
	try {
		await api.updateChannel(props.entry.channelId, { options: { livestream: payload() }, verify: false })
		original.value = JSON.stringify(form)
		showSuccess(form.enabled ? 'Gespeichert. Die Automatik ist an.' : 'Gespeichert.')
		emit('saved')
		emit('update:open', false)
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		saving.value = false
	}
}

const buttons = computed(() => props.entry?.canEdit
	? [
		{ label: 'Abbrechen', callback: () => {} },
		{ label: saving.value ? 'Speichert …' : 'Speichern', variant: 'primary', disabled: saving.value || !dirty.value, callback: async () => { await save(); return false } },
	]
	: [{ label: 'Schließen', callback: () => {} }])
</script>

<style scoped>
.ls {
	display: grid;
	grid-template-columns: minmax(0, 1fr) minmax(260px, 340px);
	gap: 24px;
	align-items: start;
	padding-bottom: 8px;
}
.ls__form {
	display: flex;
	flex-direction: column;
	gap: 14px;
	min-width: 0;
}
.ls__master {
	padding: 12px 14px;
	border-radius: var(--tp-radius);
	background: var(--color-background-hover);
}
.ls__hint {
	margin: 2px 0 0;
	font-size: 0.92em;
	line-height: 1.45;
}
.ls__field {
	display: flex;
	flex-direction: column;
	gap: 4px;
}
.ls__field > span,
.ls__inline > span {
	font-weight: 600;
}
.ls__field input {
	width: 100%;
	max-width: 420px;
	margin: 0;
}
.ls__heading {
	margin: 6px 0 0;
	font-size: 1.05em;
	font-weight: 700;
}
.ls__steps {
	list-style: none;
	margin: 0;
	padding: 0;
}
.ls__step {
	position: relative;
	display: grid;
	grid-template-columns: 34px minmax(0, 1fr);
	gap: 10px;
	padding-bottom: 16px;
}
/* Verbindungslinie zwischen den Schritten */
.ls__step:not(:last-child)::before {
	content: '';
	position: absolute;
	top: 34px;
	bottom: 0;
	left: 16px;
	width: 2px;
	background: var(--tp-line);
}
.ls__marker {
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
.ls__step--off .ls__marker {
	background: var(--color-background-dark);
	color: var(--color-text-maxcontrast);
}
.ls__step--focus .ls__marker {
	box-shadow: 0 0 0 2px var(--color-primary-element);
}
.ls__step-head {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: space-between;
	gap: 4px 12px;
}
.ls__step-head :deep(.checkbox-radio-switch__text) {
	font-weight: 600;
}
.ls__when {
	font-size: 0.9em;
}
.ls__step--off .ls__hint {
	display: none;
}
.ls__opts {
	display: flex;
	flex-direction: column;
	gap: 8px;
	margin-top: 8px;
}
.ls__inline {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px;
}
.ls__inline select,
.ls__inline input {
	margin: 0;
}
.ls__num {
	width: 90px;
}
.ls__text summary {
	cursor: pointer;
	color: var(--color-primary-element);
	font-weight: 600;
	width: fit-content;
}
.ls__text textarea {
	display: block;
	width: 100%;
	margin: 8px 0 6px;
	font-family: inherit;
	resize: vertical;
}
.ls__chips {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 6px;
}
.ls__chip {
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
.ls__chip:hover {
	background: var(--color-background-hover);
}
.ls__legend summary {
	cursor: pointer;
	color: var(--color-text-maxcontrast);
}
.ls__legend dl {
	display: grid;
	grid-template-columns: max-content 1fr;
	gap: 4px 12px;
	margin: 8px 0 0;
}
.ls__legend dd {
	margin: 0;
}
.ls__preview {
	position: sticky;
	top: 0;
	display: flex;
	flex-direction: column;
	gap: 10px;
}
.ls__preview-head {
	display: flex;
	align-items: center;
	justify-content: space-between;
}
.ls__preview-title {
	font-weight: 700;
}
.ls__picker {
	display: flex;
	flex-wrap: wrap;
	gap: 4px;
}
.ls__pick {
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
.ls__pick:hover {
	background: var(--color-background-hover);
}
.ls__pick--on,
.ls__pick--on:hover {
	border-color: var(--color-primary-element);
	background: var(--color-primary-element);
	color: var(--color-primary-element-text);
}
.ls__pick:focus-visible,
.ls__chip:focus-visible {
	outline: 2px solid var(--color-main-text);
	outline-offset: 2px;
}
@media (max-width: 820px) {
	.ls {
		grid-template-columns: minmax(0, 1fr);
	}
	.ls__preview {
		position: static;
	}
}
</style>
