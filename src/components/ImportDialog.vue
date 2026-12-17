<template>
	<NcDialog :open="open"
		name="Jahresplanung aus einer Tabelle"
		size="large"
		:buttons="buttons"
		@update:open="$emit('update:open', $event)">
		<div class="imp">
			<p class="imp__hint tp-muted">
				Viele Posts auf einmal anlegen: eine Zeile pro Post mit den Spalten <strong>Datum</strong>, <strong>Uhrzeit</strong>,
				<strong>Kanal</strong>, <strong>Titel</strong> und <strong>Text</strong>; optional <em>Datei</em>, <em>Formatierung</em>,
				<em>Stumm</em>, <em>Anpinnen</em>, <em>Themen</em> und <em>Aktiv</em>. Als Uhrzeit geht auch „Sonnenuntergang-30“.
				Speichere die Tabelle als CSV (Semikolon oder Komma).
			</p>
			<p>
				<a :href="templateUrl" class="imp__link" download>Vorlage mit Beispielen herunterladen</a>
			</p>

			<div class="imp__source">
				<NcButton @click="pickFromNextcloud">
					<template #icon>
						<IconFolder :size="20" />
					</template>
					Aus Nextcloud wählen
				</NcButton>
				<NcButton @click="fileInput.click()">
					<template #icon>
						<IconUpload :size="20" />
					</template>
					Vom Computer hochladen
				</NcButton>
				<input ref="fileInput"
					type="file"
					accept=".csv,.txt,text/csv,text/plain"
					class="imp__file"
					@change="readLocal">
				<span v-if="sourceName" class="imp__name">{{ sourceName }}</span>
			</div>

			<label class="imp__field">
				<span>Kanal für Zeilen ohne Kanal</span>
				<select v-model="channelId">
					<option :value="null">Keiner (Spalte „Kanal“ muss gefüllt sein)</option>
					<option v-for="c in store.channels" :key="c.id" :value="c.id">
						{{ c.name }}
					</option>
				</select>
			</label>

			<div v-if="checking" class="imp__loading">
				<NcLoadingIcon :size="28" />
			</div>
			<p v-else-if="error" class="imp__error">
				{{ error }}
			</p>
			<template v-else-if="result">
				<NcNoteCard v-if="committed" type="success">
					{{ result.created === 1 ? '1 Post angelegt.' : `${result.created} Posts angelegt.` }}
					<template v-if="invalidCount">
						{{ invalidCount }} Zeilen wurden übersprungen.
					</template>
				</NcNoteCard>
				<p v-else class="imp__summary">
					{{ result.valid }} von {{ result.rows.length }} Zeilen sind in Ordnung.
					<template v-if="invalidCount">
						Fehlerhafte Zeilen werden übersprungen.
					</template>
				</p>
				<div class="imp__table-wrap">
					<table class="imp__table">
						<thead>
							<tr>
								<th>Zeile</th>
								<th>Datum</th>
								<th>Uhrzeit</th>
								<th>Kanal</th>
								<th>Titel</th>
								<th>Prüfung</th>
							</tr>
						</thead>
						<tbody>
							<tr v-for="r in result.rows" :key="r.line" :class="{ 'imp__row--bad': r.errors.length }">
								<td class="tp-tabular">
									{{ r.line }}
								</td>
								<td class="tp-tabular">
									{{ r.date }}
								</td>
								<td class="tp-tabular">
									{{ r.time }}
								</td>
								<td>{{ r.channel }}</td>
								<td>
									<a v-if="r.postId" href="#" @click.prevent="openPost(r.postId)">{{ r.title }}</a>
									<template v-else>
										{{ r.title }}
									</template>
								</td>
								<td>
									<span v-if="!r.errors.length" class="imp__ok"><IconCheck :size="16" /> {{ r.postId ? 'angelegt' : 'in Ordnung' }}</span>
									<span v-for="e in r.errors" v-else :key="e" class="imp__bad">{{ e }}</span>
								</td>
							</tr>
						</tbody>
					</table>
				</div>
			</template>
		</div>
	</NcDialog>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { getFilePickerBuilder, showError } from '@nextcloud/dialogs'
import IconCheck from 'vue-material-design-icons/Check.vue'
import IconFolder from 'vue-material-design-icons/FolderOutline.vue'
import IconUpload from 'vue-material-design-icons/Upload.vue'

import { api, errorMessage } from '../api.js'
import { go, reloadPosts, store } from '../store.js'

const props = defineProps({
	open: { type: Boolean, default: false },
})
const emit = defineEmits(['update:open'])

const templateUrl = api.importTemplateUrl()
const fileInput = ref(null)
const source = ref(null)
const sourceName = ref('')
const channelId = ref(store.settings?.defaultChannelId ?? store.channels[0]?.id ?? null)
const checking = ref(false)
const committing = ref(false)
const committed = ref(false)
const result = ref(null)
const error = ref('')

const invalidCount = computed(() => result.value ? result.value.rows.filter(r => r.errors.length).length : 0)

watch(() => props.open, (open) => {
	if (open) {
		source.value = null
		sourceName.value = ''
		result.value = null
		error.value = ''
		committed.value = false
	}
})

watch(channelId, () => {
	if (source.value && !committed.value) {
		check()
	}
})

async function pickFromNextcloud() {
	const picker = getFilePickerBuilder('Tabelle wählen (CSV)')
		.setMultiSelect(false)
		.setMimeTypeFilter(['text/csv', 'text/plain'])
		.addButton({
			label: 'Prüfen',
			variant: 'primary',
			callback: (nodes) => {
				if (nodes[0]) {
					source.value = { path: nodes[0].path }
					sourceName.value = nodes[0].path
					check()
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

function readLocal(event) {
	const file = event.target.files?.[0]
	event.target.value = ''
	if (!file) {
		return
	}
	if (file.size > 5 * 1024 * 1024) {
		showError('Die Datei ist größer als 5 MB.')
		return
	}
	const reader = new FileReader()
	reader.onload = () => {
		// Excel speichert CSV oft in Windows-1252; dann entsprechend lesen
		let text
		try {
			text = new TextDecoder('utf-8', { fatal: true }).decode(reader.result)
		} catch {
			text = new TextDecoder('windows-1252').decode(reader.result)
		}
		source.value = { content: text }
		sourceName.value = file.name
		check()
	}
	reader.readAsArrayBuffer(file)
}

async function check() {
	checking.value = true
	error.value = ''
	result.value = null
	committed.value = false
	try {
		result.value = await api.importPosts({ ...source.value, channelId: channelId.value }, false)
	} catch (e) {
		error.value = errorMessage(e)
	} finally {
		checking.value = false
	}
}

async function commit() {
	committing.value = true
	try {
		result.value = await api.importPosts({ ...source.value, channelId: channelId.value }, true)
		committed.value = true
		await reloadPosts()
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		committing.value = false
	}
}

function openPost(id) {
	emit('update:open', false)
	go('edit', id)
}

const buttons = computed(() => {
	if (committed.value) {
		return [{ label: 'Fertig', variant: 'primary', callback: () => {} }]
	}
	const valid = result.value?.valid || 0
	return [
		{ label: 'Abbrechen', callback: () => {} },
		{
			label: valid === 1 ? '1 Post anlegen' : `${valid} Posts anlegen`,
			variant: 'primary',
			disabled: !valid || committing.value || checking.value,
			callback: async () => { await commit(); return false },
		},
	]
})
</script>

<style scoped>
.imp {
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding-bottom: 12px;
}
.imp p {
	margin: 0;
}
.imp__hint {
	max-width: 80ch;
	line-height: 1.5;
}
.imp__link {
	color: var(--color-primary-element);
	text-decoration: underline;
}
.imp__source {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px;
}
.imp__file {
	display: none;
}
.imp__name {
	font-weight: 600;
	overflow-wrap: anywhere;
}
.imp__field {
	display: flex;
	flex-direction: column;
	gap: 4px;
	max-width: 420px;
}
.imp__field span {
	font-size: 0.9em;
	color: var(--color-text-maxcontrast);
}
.imp__field select {
	margin: 0;
}
.imp__loading {
	display: flex;
	justify-content: center;
	padding: 24px;
}
.imp__error {
	color: var(--color-error-text, var(--color-error));
}
.imp__summary {
	font-weight: 600;
}
.imp__table-wrap {
	max-height: 45vh;
	overflow: auto;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-element, 8px);
}
.imp__table {
	width: 100%;
	border-collapse: collapse;
	table-layout: fixed;
}
.imp__table th:nth-child(1) {
	width: 4em;
}
.imp__table th:nth-child(2) {
	width: 7em;
}
.imp__table th:nth-child(3) {
	width: 10em;
}
.imp__table th:nth-child(4),
.imp__table th:nth-child(5) {
	width: 18%;
}
.imp__table th,
.imp__table td {
	padding: 6px 8px;
	border-bottom: 1px solid var(--color-border);
	text-align: start;
	vertical-align: top;
}
.imp__table th {
	position: sticky;
	top: 0;
	background: var(--color-main-background);
	color: var(--color-text-maxcontrast);
	font-weight: 600;
}
.imp__row--bad td {
	background: color-mix(in srgb, var(--color-error) 8%, transparent);
}
.imp__ok {
	display: inline-flex;
	align-items: center;
	gap: 4px;
	color: var(--color-success-text, var(--color-success));
}
.imp__table td {
	overflow-wrap: anywhere;
}
.imp__bad {
	display: block;
	color: var(--color-error-text, var(--color-error));
}
</style>
