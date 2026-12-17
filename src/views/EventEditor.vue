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
					{{ isNew ? 'Erinnerungen planen' : 'Speichern' }}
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
					<div class="ev__row">
						<label class="field">
							<span>Datum</span>
							<input v-model="form.date" type="date" required>
						</label>
						<label class="field">
							<span>Beginn</span>
							<input v-model="form.time" type="time" required>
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
						Änderst du Datum oder Beginn, werden noch nicht gesendete Erinnerungen automatisch verschoben.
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
import IconCheck from 'vue-material-design-icons/Check.vue'
import IconDelete from 'vue-material-design-icons/Delete.vue'
import IconLinkOff from 'vue-material-design-icons/LinkOff.vue'
import IconPaperclip from 'vue-material-design-icons/Paperclip.vue'
import IconPlus from 'vue-material-design-icons/Plus.vue'

import { api, errorMessage } from '../api.js'
import { go, reloadPosts, store, timezone } from '../store.js'
import { fmtDateTimeShort, todayIso } from '../utils.js'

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
	location: '',
	link: '',
	description: '',
	mediaPath: null,
	mediaFileId: null,
})

function initDate() {
	const tz = timezone()
	const [y, m, d] = todayIso(tz).split('-').map(Number)
	form.date = new Date(Date.UTC(y, m - 1, d + 14, 12)).toISOString().slice(0, 10)
}

async function loadDefaults() {
	try {
		const list = await api.eventDefaults(form.location.trim() !== '', form.link.trim() !== '')
		stages.value = list.map(s => ({ ...s }))
	} catch (e) {
		showError(errorMessage(e))
	}
}

watch(stages, () => { stagesTouched = true }, { deep: true, flush: 'sync' })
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

function stageWhen(s) {
	if (!form.date || !form.time) {
		return ''
	}
	const [y, m, d] = form.date.split('-').map(Number)
	const [hh, mm] = form.time.split(':').map(Number)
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

async function save() {
	saving.value = true
	try {
		if (isNew.value) {
			const result = await api.createEvent({ ...form, timezone: timezone(), stages: stages.value })
			await reloadPosts()
			const created = result.created
			showSuccess(created === 1 ? '1 Erinnerung geplant' : `${created} Erinnerungen geplant`)
			if (result.skipped?.length) {
				showWarning(`Nicht geplant, weil schon vorbei: ${result.skipped.join(', ')}`)
			}
			go('event', result.id, { replace: true })
			event.value = result
		} else {
			const result = await api.updateEvent(event.value.id, { ...form })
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
		Object.assign(form, { title: e.title, channelId: e.channelId, date: e.date, time: e.time, location: e.location, link: e.link, description: e.description })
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
