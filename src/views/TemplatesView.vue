<template>
	<div class="tp-page templates">
		<header class="tp-page__header">
			<h2 class="tp-page__title">
				Vorlagen
			</h2>
		</header>

		<p class="templates__intro tp-muted">
			Eine Vorlage fragt nur das ab, was sich ändert – etwa Thema, Referent und Datum – und baut daraus den fertigen Post.
			Vorlagen entstehen im Post-Editor über „Als Vorlage speichern“; Felder schreibst du dort als <code>[[Thema]]</code>.
		</p>

		<div v-if="loading && !list" class="templates__loading">
			<NcLoadingIcon :size="32" />
		</div>
		<NcEmptyContent v-else-if="list && !list.length"
			name="Noch keine Vorlage"
			description="Öffne einen Post, setze Felder wie [[Thema]] in Titel oder Text und wähle im Menü „Als Vorlage speichern“.">
			<template #icon>
				<IconTemplate />
			</template>
			<template #action>
				<NcButton variant="primary" @click="newExample">
					Beispiel „Gemeindeabend“ anlegen
				</NcButton>
			</template>
		</NcEmptyContent>

		<ul v-else-if="list" class="templates__list">
			<li v-for="t in list" :key="t.id" class="tpl">
				<div class="tpl__info">
					<strong class="tpl__name">{{ t.name }}</strong>
					<span class="tp-muted">{{ templateLine(t) }}</span>
					<span v-if="t.fields.length" class="tpl__fields">
						<span v-for="f in t.fields" :key="f.name" class="tpl__field">{{ f.name }}</span>
					</span>
				</div>
				<div class="tpl__actions">
					<NcButton variant="primary" @click="use(t)">
						<template #icon>
							<IconPlus :size="20" />
						</template>
						Post anlegen
					</NcButton>
					<NcActions v-if="t.canEdit">
						<NcActionButton close-after-click @click="edit(t)">
							<template #icon>
								<IconPencil :size="20" />
							</template>
							Bearbeiten
						</NcActionButton>
						<NcActionButton close-after-click @click="remove(t)">
							<template #icon>
								<IconDelete :size="20" />
							</template>
							Löschen
						</NcActionButton>
					</NcActions>
				</div>
			</li>
		</ul>

		<!-- Felder ausfüllen -->
		<NcDialog v-model:open="fillOpen"
			:name="filling ? `Neuer Post: ${filling.name}` : ''"
			size="normal"
			:buttons="fillButtons"
			is-form
			@submit="createFromTemplate">
			<div v-if="filling" class="fill">
				<template v-for="f in filling.fields" :key="f.name">
					<NcTextArea v-if="f.type === 'textarea'"
						v-model="values[f.name]"
						:label="f.name"
						resize="vertical"
						:rows="3" />
					<label v-else-if="f.type === 'date' || f.type === 'time'" class="field">
						<span>{{ f.name }}</span>
						<input v-model="values[f.name]" :type="f.type" required>
					</label>
					<NcTextField v-else v-model="values[f.name]" :label="f.name" />
				</template>
				<template v-if="oneTime">
					<p class="fill__sep">
						Wann soll der Post gesendet werden?
					</p>
					<div class="fill__row">
						<label class="field">
							<span>Datum</span>
							<input v-model="sendDate" type="date" required>
						</label>
						<label class="field">
							<span>Uhrzeit</span>
							<input v-model="sendTime" type="time" required>
						</label>
					</div>
				</template>
				<p class="tp-muted fill__hint">
					Datumsfelder erscheinen im Text ausgeschrieben, z. B. „Freitag, 4. Dezember 2026“.
					Danach öffnet sich der fertige Post im Editor; erst mit „Speichern“ wird er geplant.
				</p>
			</div>
		</NcDialog>

		<!-- Vorlage bearbeiten -->
		<NcDialog v-model:open="editOpen"
			name="Vorlage bearbeiten"
			size="large"
			:buttons="editButtons"
			is-form
			@submit="saveEdit">
			<div v-if="editing" class="edit">
				<NcTextField v-model="editing.name" label="Name der Vorlage" />
				<NcTextField v-model="editing.post.title" label="Titel des Posts" />
				<label class="field">
					<span>Text des Posts</span>
					<textarea v-model="editing.post.content" class="edit__text" rows="9" />
				</label>
				<div v-if="editFields.length" class="edit__types">
					<p class="fill__sep">
						Art der Felder
					</p>
					<label v-for="f in editFields" :key="f" class="edit__type">
						<span>{{ f }}</span>
						<select v-model="editing.fieldTypes[f]">
							<option :value="undefined">automatisch</option>
							<option value="text">Text</option>
							<option value="textarea">mehrzeiliger Text</option>
							<option value="date">Datum</option>
							<option value="time">Uhrzeit</option>
						</select>
					</label>
				</div>
				<p class="tp-muted">
					Kanal, Datei, Bausteine, Knöpfe und Zeitplan bleiben, wie sie beim Speichern der Vorlage waren.
				</p>
			</div>
		</NcDialog>
	</div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { showError, showSuccess } from '@nextcloud/dialogs'
import IconDelete from 'vue-material-design-icons/Delete.vue'
import IconPencil from 'vue-material-design-icons/Pencil.vue'
import IconPlus from 'vue-material-design-icons/Plus.vue'
import IconTemplate from 'vue-material-design-icons/FileDocumentEdit.vue'

import { api, errorMessage } from '../api.js'
import { channelName, currentUserId, newPostWith, store, timezone } from '../store.js'
import { todayIso } from '../utils.js'

const list = ref(null)
const loading = ref(false)

const WEEKDAYS = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag']
const MONTHS = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember']

function templateLine(t) {
	const parts = []
	if (t.post.channelId) {
		parts.push(channelName(t.post.channelId))
	}
	if (t.ownerId !== currentUserId) {
		parts.push(`von ${t.ownerName}`)
	}
	parts.push(t.fields.length ? `${t.fields.length} ${t.fields.length === 1 ? 'Feld' : 'Felder'}` : 'ohne Felder')
	return parts.join(', ')
}

async function load() {
	loading.value = true
	try {
		list.value = await api.templates()
	} catch (e) {
		showError(errorMessage(e))
		list.value = []
	} finally {
		loading.value = false
	}
}

// ---- Ausfüllen ----------------------------------------------------------

const fillOpen = ref(false)
const filling = ref(null)
const values = reactive({})
const sendDate = ref('')
const sendTime = ref('09:00')
const oneTime = computed(() => {
	const type = filling.value?.post?.schedule?.type
	return !type || type === 'once'
})
const fillButtons = computed(() => [
	{ label: 'Abbrechen', callback: () => { fillOpen.value = false } },
	{ label: 'Post erstellen', type: 'submit', variant: 'primary' },
])

function tomorrow() {
	const [y, m, d] = todayIso(timezone()).split('-').map(Number)
	return new Date(Date.UTC(y, m - 1, d + 1, 12)).toISOString().slice(0, 10)
}

function use(t) {
	filling.value = t
	for (const key of Object.keys(values)) {
		delete values[key]
	}
	for (const f of t.fields) {
		values[f.name] = ''
	}
	const s = t.post.schedule || {}
	sendDate.value = s.date && s.date > todayIso(timezone()) ? s.date : tomorrow()
	sendTime.value = s.time || '09:00'
	if (!t.fields.length && !oneTime.value) {
		createFromTemplate()
		return
	}
	fillOpen.value = true
}

function formatValue(field, value) {
	if (field.type === 'date' && /^\d{4}-\d{2}-\d{2}$/.test(value)) {
		const [y, m, d] = value.split('-').map(Number)
		const date = new Date(Date.UTC(y, m - 1, d, 12))
		return `${WEEKDAYS[date.getUTCDay()]}, ${d}. ${MONTHS[m - 1]} ${y}`
	}
	return value
}

function fillText(text, html) {
	let out = text || ''
	for (const f of filling.value.fields) {
		let value = formatValue(f, (values[f.name] || '').trim())
		if (html) {
			value = value.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
		}
		out = out.split(`[[${f.name}]]`).join(value)
	}
	return out
}

function createFromTemplate() {
	const t = filling.value
	const post = JSON.parse(JSON.stringify(t.post))
	post.title = fillText(post.title, false)
	post.content = fillText(post.content, post.parseMode !== 'plain')
	if (oneTime.value) {
		post.schedule = { ...(post.schedule || {}), type: 'once', timeMode: 'fixed', date: sendDate.value, time: sendTime.value, start: sendDate.value }
	}
	fillOpen.value = false
	newPostWith(post)
}

// ---- Beispiel und Bearbeiten -------------------------------------------------

async function newExample() {
	const channelId = store.settings?.defaultChannelId || store.channels[0]?.id || null
	try {
		await api.createTemplate({
			name: 'Gemeindeabend',
			post: {
				title: 'Gemeindeabend: [[Thema]]',
				channelId,
				parseMode: 'HTML',
				content: '📖 <b>Gemeindeabend: [[Thema]]</b>\n\nAm [[Datum]] um [[Uhrzeit]] Uhr spricht [[Referent]].\n\nHerzliche Einladung!',
				schedule: { type: 'once', timeMode: 'fixed', time: '10:00' },
			},
			fieldTypes: {},
		})
		await load()
		showSuccess('Beispielvorlage angelegt')
	} catch (e) {
		showError(errorMessage(e))
	}
}

const editOpen = ref(false)
const editing = ref(null)
const editFields = computed(() => {
	if (!editing.value) {
		return []
	}
	const found = new Set()
	for (const text of [editing.value.post.title, editing.value.post.content]) {
		for (const m of (text || '').matchAll(/\[\[([^[\]]{1,40})\]\]/g)) {
			found.add(m[1].trim())
		}
	}
	return [...found]
})
const editButtons = computed(() => [
	{ label: 'Abbrechen', callback: () => { editOpen.value = false } },
	{ label: 'Speichern', type: 'submit', variant: 'primary', disabled: !editing.value || editing.value.name.trim() === '' },
])

function edit(t) {
	const fieldTypes = {}
	for (const f of t.fields) {
		fieldTypes[f.name] = f.type
	}
	editing.value = { id: t.id, name: t.name, post: JSON.parse(JSON.stringify(t.post)), fieldTypes }
	editOpen.value = true
}

async function saveEdit() {
	const e = editing.value
	const fieldTypes = {}
	for (const [k, v] of Object.entries(e.fieldTypes)) {
		if (v && editFields.value.includes(k)) {
			fieldTypes[k] = v
		}
	}
	try {
		await api.updateTemplate(e.id, { name: e.name.trim(), post: e.post, fieldTypes })
		editOpen.value = false
		await load()
		showSuccess('Vorlage gespeichert')
	} catch (err) {
		showError(errorMessage(err))
	}
}

async function remove(t) {
	if (!window.confirm(`Vorlage „${t.name}“ löschen? Bereits angelegte Posts bleiben erhalten.`)) {
		return
	}
	try {
		await api.deleteTemplate(t.id)
		list.value = list.value.filter(x => x.id !== t.id)
		showSuccess('Vorlage gelöscht')
	} catch (e) {
		showError(errorMessage(e))
	}
}

onMounted(load)
</script>

<style scoped>
.templates__intro {
	max-width: 75ch;
	margin: -8px 0 24px 40px;
	line-height: 1.5;
}
.templates__intro code {
	padding: 0 4px;
	border-radius: 4px;
	background: var(--color-background-dark);
}
.templates__loading {
	display: flex;
	justify-content: center;
	padding: 48px;
}
.templates__list {
	margin: 0;
	padding: 0;
	list-style: none;
	background: var(--tp-surface-raised);
	border: 1px solid var(--tp-line);
	border-radius: var(--tp-radius);
	box-shadow: var(--tp-shadow);
	overflow: hidden;
}
.tpl {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: space-between;
	gap: 12px;
	padding: 12px 16px;
}
.tpl + .tpl {
	border-top: 1px solid var(--tp-line);
}
.tpl__info {
	display: flex;
	flex-direction: column;
	gap: 3px;
	min-width: 0;
}
.tpl__name {
	font-size: 1.05em;
}
.tpl__fields {
	display: flex;
	flex-wrap: wrap;
	gap: 4px;
}
.tpl__field {
	padding: 0 8px;
	border-radius: var(--border-radius-pill, 999px);
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
	font-size: 0.85em;
}
.tpl__actions {
	display: flex;
	align-items: center;
	gap: 4px;
}
.fill,
.edit {
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding-bottom: 8px;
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
.field input {
	margin: 0;
}
.fill__sep {
	margin: 8px 0 0;
	font-weight: 600;
}
.fill__row {
	display: flex;
	flex-wrap: wrap;
	gap: 16px;
}
.fill__hint {
	margin: 0;
	line-height: 1.5;
}
.edit__text {
	width: 100%;
	margin: 0;
	resize: vertical;
	font-family: var(--font-face-monospace, monospace);
	font-size: 0.92em;
}
.edit__types {
	display: flex;
	flex-direction: column;
	gap: 6px;
}
.edit__type {
	display: flex;
	align-items: center;
	gap: 12px;
}
.edit__type span {
	min-width: 140px;
}
.edit__type select {
	margin: 0;
}
@media (max-width: 700px) {
	.templates__intro {
		margin-left: 0;
	}
}
</style>
