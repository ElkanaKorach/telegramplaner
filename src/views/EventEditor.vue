<template>
	<div class="tp-page ev">
		<div v-if="loading" class="ev__loading">
			<NcLoadingIcon :size="32" />
		</div>
		<NcEmptyContent v-else-if="notFound" name="Veranstaltung nicht gefunden">
			<template #action>
				<NcButton @click="go('events')">
					Zur Übersicht
				</NcButton>
			</template>
		</NcEmptyContent>
		<NcEmptyContent v-else-if="!channelOptions.length"
			name="Zuerst einen Kanal einrichten"
			description="Die Erinnerungen werden in einen Kanal gesendet.">
			<template #action>
				<NcButton variant="primary" @click="go('channels')">
					Kanal einrichten
				</NcButton>
			</template>
		</NcEmptyContent>

		<form v-else class="ev__form" @submit.prevent="save">
			<header class="tp-page__header ev__header">
				<NcButton variant="tertiary" aria-label="Zurück zur Übersicht" @click="go('events')">
					<template #icon>
						<IconBack :size="20" />
					</template>
				</NcButton>
				<h2 class="tp-page__title">
					{{ isNew ? 'Neue Veranstaltung' : form.title || 'Veranstaltung' }}
				</h2>
				<NcButton variant="primary" type="submit" :disabled="saving">
					<template #icon>
						<NcLoadingIcon v-if="saving" :size="20" />
						<IconCheck v-else :size="20" />
					</template>
					{{ isNew ? 'Veranstaltung planen' : 'Speichern' }}
				</NcButton>
				<NcActions v-if="!isNew">
					<NcActionButton close-after-click @click="remove(true)">
						<template #icon>
							<IconDelete :size="20" />
						</template>
						Mit allen Erinnerungen löschen
					</NcActionButton>
					<NcActionButton close-after-click @click="remove(false)">
						<template #icon>
							<IconLinkOff :size="20" />
						</template>
						Löschen, Erinnerungen behalten
					</NcActionButton>
				</NcActions>
			</header>

			<div class="ev__grid">
				<section class="block">
					<h3 class="block__title">
						Veranstaltung
					</h3>
					<NcTextField v-model="form.title" label="Titel" placeholder="z. B. Gemeindeabend zum Laubhüttenfest" />
					<div class="ev__mode" role="radiogroup" aria-label="Termin">
						<button type="button"
							role="radio"
							class="ev__mode-btn"
							:class="{ 'ev__mode-btn--on': !recurring }"
							:aria-checked="!recurring ? 'true' : 'false'"
							@click="recurring = false">
							<IconCalendar :size="18" />
							Einmalig
						</button>
						<button type="button"
							role="radio"
							class="ev__mode-btn"
							:class="{ 'ev__mode-btn--on': recurring }"
							:aria-checked="recurring ? 'true' : 'false'"
							@click="recurring = true">
							<IconRepeat :size="18" />
							Wiederholt sich
						</button>
					</div>
					<div v-if="!recurring" class="ev__row">
						<label class="field">
							<span>Datum</span>
							<input v-model="form.date" type="date" required>
						</label>
						<label class="field">
							<span>Beginn</span>
							<input v-model="form.time" type="time" required>
						</label>
					</div>
					<template v-else>
						<ScheduleEditor v-model="rule"
							:allowed-types="RECURRING_TYPES"
							:location="rulePreview?.location || null"
							:sun="rulePreview?.sun || null" />
						<div class="ev__next">
							<strong>{{ rulePreview?.summary || 'Wiederholung' }}</strong>
							<span v-if="rulePreview?.occurrences?.length" class="tp-muted">
								Nächste Termine: {{ rulePreview.occurrences.slice(0, 4).map(ts => fmtDateTimeShort(ts, rule.timezone)).join('; ') }}
							</span>
							<span v-else-if="rulePreviewError" class="ev__error">{{ rulePreviewError }}</span>
						</div>
					</template>
					<div class="ev__row">
						<label class="field">
							<span>Dauer</span>
							<select v-model.number="form.duration">
								<option v-for="d in durations" :key="d" :value="d">
									{{ durationLabel(d) }}
								</option>
							</select>
						</label>
						<label class="field ev__channel">
							<span>Kanal</span>
							<select v-model.number="form.channelId" :disabled="!isNew">
								<option v-for="c in channelOptions" :key="c.id" :value="c.id">
									{{ c.name }}
								</option>
							</select>
						</label>
					</div>
					<NcTextField v-model="form.location" label="Ort (optional)" placeholder="z. B. Gemeindehaus Ehringshausen" />
					<NcTextField v-model="form.link" label="Link (optional)" placeholder="https://… für Livestream oder Anmeldung" />
					<NcTextArea v-model="form.description"
						label="Beschreibung (optional, erscheint mit {ereignis_text})"
						resize="vertical"
						:rows="4" />
					<div v-if="isNew" class="ev__media">
						<template v-if="form.mediaPath">
							<span class="tp-muted">Bild zur ersten Erinnerung: <strong>{{ form.mediaPath.split('/').pop() }}</strong></span>
							<NcButton variant="tertiary" @click="form.mediaPath = null; form.mediaFileId = null">
								Entfernen
							</NcButton>
						</template>
						<NcButton v-else @click="pickImage">
							<template #icon>
								<IconPaperclip :size="20" />
							</template>
							Bild für die erste Erinnerung
						</NcButton>
					</div>
				</section>

				<section v-if="isNew" class="block">
					<h3 class="block__title">
						Erinnerungen
					</h3>
					<p class="block__hint tp-muted">
						<template v-if="recurring">Bei wiederkehrenden Veranstaltungen wandern die Erinnerungen nach jedem Termin zum nächsten. </template>
						Jede Erinnerung wird ein eigener Post, den du danach noch einzeln bearbeiten kannst.
						Platzhalter: {ereignis}, {ereignis_datum_lang}, {ereignis_uhrzeit}, {ereignis_ort}, {ereignis_link}, {ereignis_text}, {countdown:ereignis}.
					</p>
					<ol class="stages">
						<li v-for="(s, i) in stages" :key="s.key + i" class="stage" :class="{ 'stage--off': !s.enabled }">
							<div class="stage__head">
								<NcCheckboxRadioSwitch v-model="s.enabled">
									<strong>{{ s.label }}</strong>
								</NcCheckboxRadioSwitch>
								<span class="tp-muted tp-tabular">{{ stageWhen(s) }}</span>
							</div>
							<template v-if="s.enabled">
								<div class="stage__timing">
									<template v-if="s.minutesBefore !== null">
										<input v-model.number="s.minutesBefore"
											type="number"
											min="0"
											max="1440"
											aria-label="Minuten vor Beginn">
										<span>Minuten vor Beginn</span>
									</template>
									<template v-else>
										<input v-model.number="s.daysBefore"
											type="number"
											min="0"
											max="60"
											aria-label="Tage vorher">
										<span>{{ s.daysBefore === 0 ? 'am Tag selbst' : (s.daysBefore === 1 ? 'Tag vorher' : 'Tage vorher') }} um</span>
										<input v-model="s.time" type="time" aria-label="Uhrzeit">
									</template>
									<label class="stage__delete">
										<span>Löschen</span>
										<select v-model.number="s.deleteAfter">
											<option :value="0">nie</option>
											<option :value="60">nach 1 Std.</option>
											<option :value="180">nach 3 Std.</option>
											<option :value="360">nach 6 Std.</option>
											<option :value="1440">nach 1 Tag</option>
										</select>
									</label>
									<NcCheckboxRadioSwitch v-model="s.pin">
										anpinnen
									</NcCheckboxRadioSwitch>
								</div>
								<textarea v-model="s.text"
									class="stage__text"
									rows="3"
									:aria-label="`Text für ${s.label}`" />
							</template>
						</li>
					</ol>
					<NcButton @click="addStage">
						<template #icon>
							<IconPlus :size="20" />
						</template>
						Weitere Erinnerung
					</NcButton>
				</section>

				<section v-else class="block">
					<h3 class="block__title">
						Geplante Erinnerungen
					</h3>
					<p class="block__hint tp-muted">
						{{ recurring
							? 'Nach jedem Termin wandern die Erinnerungen zum nächsten. Änderst du die Wiederholung, werden noch nicht gesendete mit verschoben.'
							: 'Änderst du Datum oder Beginn, werden noch nicht gesendete Erinnerungen automatisch verschoben.' }}
					</p>
					<ul v-if="event && event.posts.length" class="ev__posts">
						<li v-for="p in event.posts" :key="p.id">
							<a :href="postUrl(p.id)" class="ev__post" @click.prevent="go('edit', p.id)">
								<strong>{{ p.title }}</strong>
								<span class="tp-muted">{{ postState(p) }}</span>
							</a>
						</li>
					</ul>
					<p v-else class="tp-muted">
						Zu dieser Veranstaltung gibt es keine Posts (mehr).
					</p>
				</section>
			</div>

			<section class="block ev__countdown" aria-labelledby="ev-countdown-title">
				<h3 id="ev-countdown-title" class="block__title">
					Countdown-Nachricht
				</h3>
				<div class="ev__switch">
					<NcCheckboxRadioSwitch v-model="countdown.enabled" type="switch">
						<strong>Countdown bis zur Veranstaltung posten</strong>
					</NcCheckboxRadioSwitch>
					<p class="block__hint tp-muted">
						Eine angepinnte Nachricht zählt bis zum Beginn herunter – „Noch 5 Tage, 3 Std.“, in der letzten Stunde
						minutengenau. Zum Beginn kommt „Jetzt geht’s los“, danach ein Rückblick{{ recurring ? ' mit dem nächsten Termin. Für jeden Termin beginnt der Countdown neu' : '' }}.
						Auf Wunsch auch in anderen Kanälen, mit Knopf zu diesem Kanal.
					</p>
				</div>

				<div v-if="openStreams.length" class="ev__cards">
					<CountdownCard v-for="st in openStreams"
						:key="st.id"
						:stream="st"
						:can-act="true"
						:editable="false"
						@changed="onStreamChanged" />
				</div>

				<CountdownSettingsForm v-if="countdown.enabled && form.channelId"
					v-model="countdown"
					kind="event"
					:channel-id="form.channelId"
					:channel-name="channelName(form.channelId)"
					:channels="targetChannels"
					:auto-link="autoLink"
					:sample="sample" />
			</section>
		</form>
	</div>
</template>

<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { getFilePickerBuilder, showError, showSuccess, showWarning } from '@nextcloud/dialogs'
import { generateUrl } from '@nextcloud/router'
import IconBack from 'vue-material-design-icons/ArrowLeft.vue'
import IconCalendar from 'vue-material-design-icons/CalendarOutline.vue'
import IconRepeat from 'vue-material-design-icons/Repeat.vue'
import IconCheck from 'vue-material-design-icons/Check.vue'
import IconDelete from 'vue-material-design-icons/Delete.vue'
import IconLinkOff from 'vue-material-design-icons/LinkOff.vue'
import IconPaperclip from 'vue-material-design-icons/Paperclip.vue'
import IconPlus from 'vue-material-design-icons/Plus.vue'

import CountdownCard from '../components/CountdownCard.vue'
import CountdownSettingsForm from '../components/CountdownSettingsForm.vue'
import ScheduleEditor from '../components/ScheduleEditor.vue'
import { api, errorMessage } from '../api.js'
import { channelName, go, reloadPosts, store, timezone } from '../store.js'
import { dayKey, debounce, fmtDateTimeShort, fmtTime, todayIso } from '../utils.js'

const props = defineProps({
	eventId: { type: [Number, String], required: true },
})

const isNew = computed(() => props.eventId === 'new')
const loading = ref(false)
const saving = ref(false)
const notFound = ref(false)
const event = ref(null)
const stages = ref([])
let stagesTouched = false

const channelOptions = computed(() => store.channels.filter(c => !!c.role))

const form = reactive({
	title: '',
	channelId: store.settings?.defaultChannelId && store.channels.some(c => c.id === store.settings.defaultChannelId)
		? store.settings.defaultChannelId
		: (store.channels[0]?.id ?? null),
	date: '',
	time: '19:00',
	duration: 120,
	location: '',
	link: '',
	description: '',
	mediaPath: null,
	mediaFileId: null,
})

const RECURRING_TYPES = ['daily', 'weekly', 'monthly', 'yearly', 'moon']
const COUNTDOWN_DEFAULTS = {
	enabled: false,
	countdown: true,
	countdownDays: 7,
	pin: true,
	day: false,
	dayTime: '18:00',
	soon: false,
	soonMinutes: 15,
	live: true,
	spontaneous: false,
	end: true,
	cleanup: true,
	texts: {},
	targets: [],
	channelLink: '',
	linkLabel: '',
}
const BASE_DURATIONS = [30, 45, 60, 90, 120, 150, 180, 240, 300, 360, 480, 720, 1440]

const recurring = ref(false)
const rule = ref(defaultRule())
const countdown = ref({ ...COUNTDOWN_DEFAULTS, enabled: true })
const rulePreview = ref(null)
const rulePreviewError = ref('')

function defaultRule(date, time) {
	const tz = timezone()
	const day = date ? new Date(`${date}T12:00:00`) : new Date()
	const weekday = ((day.getDay() + 6) % 7) + 1
	return {
		type: 'weekly',
		timezone: tz,
		timeMode: 'fixed',
		time: time || '19:00',
		offset: 0,
		interval: 1,
		weekdays: [weekday],
		dayMode: 'day',
		monthDay: day.getDate(),
		nth: 1,
		nthWeekday: weekday,
		month: day.getMonth() + 1,
		moonPhase: 'new',
		moonOffset: 0,
		dayOffset: 0,
		crescentLevel: 'B',
		start: todayIso(tz),
		end: null,
		maxRuns: null,
		months: [],
	}
}

// Beim Umschalten auf „Wiederholt sich“ Tag und Uhrzeit übernehmen
watch(recurring, (on) => {
	if (on && !event.value?.recurrence) {
		rule.value = defaultRule(form.date, form.time)
	}
})

const loadRulePreview = debounce(async () => {
	if (!recurring.value) {
		return
	}
	try {
		rulePreview.value = await api.previewSchedule(rule.value, 0, form.channelId, 5)
		rulePreviewError.value = ''
	} catch (e) {
		rulePreview.value = null
		rulePreviewError.value = errorMessage(e)
	}
}, 300)
watch(() => [recurring.value, JSON.stringify(rule.value), form.channelId], loadRulePreview)

const durations = computed(() => [...new Set([...BASE_DURATIONS, form.duration])].sort((a, b) => a - b))
function durationLabel(min) {
	if (min >= 1440) {
		return 'ganzer Tag'
	}
	if (min < 60) {
		return `${min} Min.`
	}
	const h = Math.floor(min / 60)
	const m = min % 60
	return m ? `${h} Std. ${m} Min.` : `${h} Std.`
}

const targetChannels = computed(() => channelOptions.value.map(c => ({ channelId: c.id, name: c.name, canCreate: true })))
const autoLink = computed(() => {
	const id = store.channels.find(c => c.id === form.channelId)?.chatId || ''
	return id.startsWith('@') ? `https://t.me/${id.slice(1)}` : ''
})
const sample = computed(() => ({ title: form.title, location: form.location, link: form.link, recurring: recurring.value }))
const openStreams = computed(() => (event.value?.streams || []).filter(st => st.status === 'planned' || st.status === 'live'))

function onStreamChanged(fresh) {
	const list = event.value?.streams || []
	const i = list.findIndex(x => x.id === fresh.id)
	if (i >= 0) {
		list.splice(i, 1, fresh)
	}
}


function initDate() {
	const tz = timezone()
	const [y, m, d] = todayIso(tz).split('-').map(Number)
	form.date = new Date(Date.UTC(y, m - 1, d + 14, 12)).toISOString().slice(0, 10)
}

async function loadDefaults() {
	try {
		const list = await api.eventDefaults(form.location.trim() !== '', form.link.trim() !== '')
		// Die Countdown-Nachricht übernimmt die Ankündigung eine Woche vorher
		stages.value = list.map(s => ({ ...s, enabled: s.key === 'week' && countdown.value.enabled ? false : s.enabled }))
	} catch (e) {
		showError(errorMessage(e))
	}
}

watch(stages, () => { stagesTouched = true }, { deep: true, flush: 'sync' })
watch(() => countdown.value.enabled, (on) => {
	if (!isNew.value || stagesTouched) {
		return
	}
	const week = stages.value.find(s => s.key === 'week')
	if (week) {
		week.enabled = !on
		stagesTouched = false
	}
})
watch(() => [form.location.trim() !== '', form.link.trim() !== ''], async () => {
	if (!isNew.value || stagesTouched) {
		return
	}
	await loadDefaults()
	stagesTouched = false
})

function addStage() {
	stages.value.push({ key: 'extra' + stages.value.length, label: 'Weitere Erinnerung', enabled: true, daysBefore: 3, time: '18:00', minutesBefore: null, deleteAfter: 0, pin: false, text: '📅 <b>{ereignis}</b>\n{ereignis_datum_lang}, {ereignis_uhrzeit} Uhr' })
}

// Bezugstermin für die Erinnerungen: Datum und Uhrzeit, bei Wiederholung der nächste Termin
const base = computed(() => {
	if (recurring.value) {
		const ts = rulePreview.value?.occurrences?.[0]
		return ts ? { date: dayKey(ts, rule.value.timezone), time: fmtTime(ts, rule.value.timezone) } : null
	}
	return form.date && form.time ? { date: form.date, time: form.time } : null
})

function stageWhen(s) {
	if (!base.value) {
		return ''
	}
	const [y, m, d] = base.value.date.split('-').map(Number)
	const [hh, mm] = base.value.time.split(':').map(Number)
	if (s.minutesBefore !== null && s.minutesBefore !== undefined) {
		const total = hh * 60 + mm - Number(s.minutesBefore || 0)
		const day = new Date(Date.UTC(y, m - 1, d, 0, total))
		return day.toLocaleString('de-DE', { weekday: 'short', day: 'numeric', month: 'numeric', hour: '2-digit', minute: '2-digit', timeZone: 'UTC' })
	}
	const day = new Date(Date.UTC(y, m - 1, d - Number(s.daysBefore || 0), 12))
	return `${day.toLocaleDateString('de-DE', { weekday: 'short', day: 'numeric', month: 'numeric', timeZone: 'UTC' })}, ${s.time}`
}

function postUrl(id) {
	return generateUrl(`/apps/telegramplaner/post/${id}`)
}

function postState(p) {
	const tz = event.value?.timezone || timezone()
	if (p.lastRun) {
		return `gesendet ${fmtDateTimeShort(p.lastRun, tz)}`
	}
	if (p.approval === 'pending') {
		return 'wartet auf Freigabe'
	}
	if (!p.enabled) {
		return 'pausiert'
	}
	return p.nextRun ? `geplant ${fmtDateTimeShort(p.nextRun, tz)}` : 'kein Termin'
}

async function pickImage() {
	const picker = getFilePickerBuilder('Bild für die Ankündigung wählen')
		.setMultiSelect(false)
		.setMimeTypeFilter(['image/jpeg', 'image/png', 'image/webp', 'image/gif'])
		.addButton({
			label: 'Übernehmen',
			variant: 'primary',
			callback: (nodes) => {
				if (nodes[0]) {
					form.mediaPath = nodes[0].path
					form.mediaFileId = nodes[0].fileid ?? null
				}
			},
		})
		.build()
	try {
		await picker.pick()
	} catch {
		// abgebrochen
	}
}

function payload() {
	return {
		...form,
		timezone: recurring.value ? rule.value.timezone : timezone(),
		recurrence: recurring.value ? rule.value : null,
		countdown: countdown.value,
	}
}

async function save() {
	saving.value = true
	try {
		if (isNew.value) {
			const result = await api.createEvent({ ...payload(), stages: stages.value })
			await reloadPosts()
			const created = result.created
			const parts = [created === 1 ? '1 Erinnerung geplant' : `${created} Erinnerungen geplant`]
			if (countdown.value.enabled) {
				parts.push('Countdown eingerichtet')
			}
			showSuccess(parts.join(', '))
			if (result.skipped?.length) {
				showWarning(`Nicht geplant, weil schon vorbei: ${result.skipped.join(', ')}`)
			}
			go('event', result.id, { replace: true })
			event.value = result
		} else {
			const result = await api.updateEvent(event.value.id, payload())
			event.value = result
			await reloadPosts()
			showSuccess(result.moved ? `Gespeichert. ${result.moved} Erinnerung(en) verschoben.` : 'Gespeichert')
		}
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		saving.value = false
	}
}

async function remove(withPosts) {
	const question = withPosts
		? `„${event.value.title}“ und alle zugehörigen Erinnerungen löschen? Die Posts landen im Papierkorb.`
		: `„${event.value.title}“ löschen? Die Erinnerungen bleiben als normale Posts erhalten.`
	if (!window.confirm(question)) {
		return
	}
	try {
		await api.deleteEvent(event.value.id, withPosts)
		await reloadPosts()
		showSuccess('Veranstaltung gelöscht')
		go('events')
	} catch (e) {
		showError(errorMessage(e))
	}
}

onMounted(async () => {
	if (isNew.value) {
		initDate()
		await loadDefaults()
		stagesTouched = false
		return
	}
	loading.value = true
	try {
		const e = await api.event(props.eventId)
		event.value = e
		Object.assign(form, { title: e.title, channelId: e.channelId, date: e.date, time: e.time, duration: e.duration || 120, location: e.location, link: e.link, description: e.description })
		if (e.recurrence) {
			rule.value = { ...defaultRule(e.date, e.time), ...e.recurrence, end: e.recurrence.end ?? null, maxRuns: e.recurrence.maxRuns ?? null, months: e.recurrence.months ?? [] }
		}
		recurring.value = !!e.recurrence
		countdown.value = e.countdown
			? { ...COUNTDOWN_DEFAULTS, ...e.countdown, texts: { ...(e.countdown.texts || {}) }, targets: [...(e.countdown.targets || [])] }
			: { ...COUNTDOWN_DEFAULTS }
	} catch (e) {
		if (e?.response?.status === 404) {
			notFound.value = true
		} else {
			showError(errorMessage(e))
		}
	} finally {
		loading.value = false
	}
})
</script>

<style scoped>
.ev__loading {
	display: flex;
	justify-content: center;
	padding: 48px;
}
.ev__header {
	margin-left: 40px;
}
.ev__grid {
	display: grid;
	grid-template-columns: minmax(0, 1fr) minmax(0, 1.2fr);
	gap: 32px;
	align-items: start;
}
.block {
	display: flex;
	flex-direction: column;
	gap: 12px;
}
.block__title {
	margin: 0;
	padding-bottom: 6px;
	border-bottom: 1px solid var(--color-border);
	font-size: 1.15em;
	font-weight: 600;
}
.block__hint {
	margin: -4px 0 0;
	line-height: 1.5;
}
.ev__row {
	display: flex;
	flex-wrap: wrap;
	gap: 12px 16px;
}
.field {
	display: flex;
	flex-direction: column;
	gap: 4px;
}
.field > span {
	font-size: 0.9em;
	color: var(--color-text-maxcontrast);
}
.field input,
.field select {
	margin: 0;
}
.ev__channel {
	flex: 1 1 160px;
}
.ev__mode {
	display: inline-flex;
	align-self: flex-start;
	gap: 2px;
	padding: 3px;
	border-radius: 999px;
	background: var(--color-background-dark);
}
.ev__mode-btn {
	display: inline-flex;
	align-items: center;
	gap: 6px;
	min-height: 34px;
	margin: 0;
	padding: 0 14px;
	border: 0;
	border-radius: 999px;
	background: transparent;
	color: var(--color-main-text);
	font-weight: normal;
	cursor: pointer;
}
.ev__mode-btn--on {
	background: var(--color-main-background);
	font-weight: 600;
	box-shadow: 0 1px 2px rgba(0, 0, 0, 0.15);
}
.ev__mode-btn:focus-visible {
	outline: 2px solid var(--color-main-text);
	outline-offset: 1px;
}
.ev__next {
	display: flex;
	flex-direction: column;
	gap: 2px;
	padding: 10px 12px;
	border-radius: var(--border-radius-large, 12px);
	background: var(--color-background-hover);
	line-height: 1.45;
}
.ev__error {
	color: var(--color-error-text, var(--color-error));
}
.ev__countdown {
	margin-top: 32px;
}
.ev__switch {
	display: flex;
	flex-direction: column;
	gap: 2px;
	max-width: 80ch;
}
.ev__cards {
	display: flex;
	flex-direction: column;
}
.ev__media {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px;
}
.stages {
	display: flex;
	flex-direction: column;
	gap: 10px;
	margin: 0;
	padding: 0;
	list-style: none;
}
.stage {
	display: flex;
	flex-direction: column;
	gap: 8px;
	padding: 8px 12px 12px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large, 12px);
}
.stage--off {
	padding-bottom: 8px;
	opacity: 0.75;
}
.stage__head {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: space-between;
	gap: 8px;
}
.stage__timing {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 6px 10px;
}
.stage__timing input[type='number'] {
	width: 72px;
	margin: 0;
}
.stage__timing input[type='time'] {
	margin: 0;
}
.stage__delete {
	display: inline-flex;
	align-items: center;
	gap: 6px;
}
.stage__delete select {
	margin: 0;
}
.stage__text {
	width: 100%;
	min-height: 70px;
	margin: 0;
	resize: vertical;
	font-family: var(--font-face-monospace, monospace);
	font-size: 0.9em;
}
.ev__posts {
	margin: 0;
	padding: 0;
	list-style: none;
	border-top: 1px solid var(--color-border);
}
.ev__post {
	display: flex;
	flex-direction: column;
	padding: 10px 6px;
	border-bottom: 1px solid var(--color-border);
	color: inherit;
}
.ev__post:hover,
.ev__post:focus-visible {
	background: var(--color-background-hover);
}
@media (max-width: 1024px) {
	.ev__grid {
		grid-template-columns: minmax(0, 1fr);
	}
}
@media (max-width: 700px) {
	.ev__header {
		margin-left: 36px;
	}
}
</style>
