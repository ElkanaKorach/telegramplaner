<template>
	<NcDialog :open="open"
		:name="kind === 'verses' ? 'Neue Versliste' : 'Neue Zufallssammlung'"
		size="normal"
		:buttons="buttons"
		is-form
		@update:open="$emit('update:open', $event)"
		@submit="save">
		<div class="cdlg">
			<NcTextField v-model="form.name"
				label="Name"
				:helper-text="kind === 'verses' ? 'z. B. „Losungen Schlachter 2000“' : 'z. B. „Schabbat-Bilder“'" />

			<template v-if="kind === 'verses'">
				<NcTextField v-model="form.translationLabel"
					label="Übersetzung eigener Texte (optional)"
					:helper-text="`z. B. „Schlachter 2000“. Steht hinter der Stelle, wenn du einen eigenen Text einträgst. Verse ohne eigenen Text kommen aus der ${BIBLE}.`" />
			</template>

			<template v-else>
				<fieldset class="cdlg__source">
					<legend>Woher kommen die Einträge?</legend>
					<NcCheckboxRadioSwitch v-model="form.source" value="folder" name="source" type="radio">
						Aus einem Ordner in Nextcloud
					</NcCheckboxRadioSwitch>
					<p class="cdlg__hint tp-muted">
						Bilder, Videos und Textdateien. Ein Bild und eine Textdatei mit gleichem Namen
						(<code>gruss.jpg</code> und <code>gruss.txt</code>) werden zusammen gesendet. Neue Dateien im Ordner sind sofort dabei.
					</p>
					<NcCheckboxRadioSwitch v-model="form.source" value="list" name="source" type="radio">
						Liste mit Texten, die du hier schreibst
					</NcCheckboxRadioSwitch>
				</fieldset>

				<div v-if="form.source === 'folder'" class="cdlg__folder">
					<span class="cdlg__path" :class="{ 'tp-muted': !form.folderPath }">
						<IconFolder :size="20" />
						{{ form.folderPath || 'Noch kein Ordner gewählt' }}
					</span>
					<NcButton @click="pickFolder">
						{{ form.folderPath ? 'Anderen Ordner wählen' : 'Ordner wählen' }}
					</NcButton>
				</div>
			</template>

			<NcNoteCard v-if="error" type="error">
				{{ error }}
			</NcNoteCard>
		</div>
	</NcDialog>
</template>

<script setup>
import { computed, reactive, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import IconFolder from 'vue-material-design-icons/FolderOutline.vue'

import { api, errorMessage } from '../api.js'
import { BIBLE } from '../store.js'
import { pickFolder as choose } from '../pickers.js'

const props = defineProps({
	open: { type: Boolean, default: false },
	kind: { type: String, default: 'verses' },
})
const emit = defineEmits(['update:open', 'created'])

const form = reactive({ name: '', translationLabel: '', source: 'folder', folderPath: '' })
const saving = ref(false)
const error = ref('')

watch(() => props.open, (open) => {
	if (open) {
		Object.assign(form, { name: '', translationLabel: '', source: 'folder', folderPath: '' })
		error.value = ''
	}
})

const valid = computed(() => form.name.trim() !== '' && (props.kind === 'verses' || form.source === 'list' || form.folderPath !== ''))

const buttons = computed(() => [
	{ label: 'Abbrechen', callback: () => emit('update:open', false) },
	{ label: 'Anlegen', type: 'submit', variant: 'primary', disabled: !valid.value || saving.value },
])

async function pickFolder() {
	const path = await choose('Ordner für die Zufallssammlung wählen')
	if (path !== null) {
		form.folderPath = path
		if (form.name.trim() === '') {
			form.name = path.split('/').filter(Boolean).pop() || ''
		}
	}
}

async function save() {
	if (!valid.value) {
		return
	}
	saving.value = true
	error.value = ''
	try {
		const data = { kind: props.kind, name: form.name.trim() }
		if (props.kind === 'verses') {
			data.translationLabel = form.translationLabel.trim()
		} else {
			data.source = form.source
			if (form.source === 'folder') {
				data.folderPath = form.folderPath
			}
		}
		const collection = await api.createCollection(data)
		emit('update:open', false)
		emit('created', collection)
	} catch (e) {
		error.value = errorMessage(e)
	} finally {
		saving.value = false
	}
}
</script>

<style scoped>
.cdlg {
	display: flex;
	flex-direction: column;
	gap: 14px;
	padding-bottom: 8px;
}
.cdlg__source {
	display: flex;
	flex-direction: column;
	gap: 2px;
	margin: 0;
	padding: 0;
	border: 0;
}
.cdlg__source legend {
	margin-bottom: 4px;
	font-weight: 600;
}
.cdlg__hint {
	margin: 0 0 6px 36px;
	line-height: 1.45;
}
.cdlg__hint code {
	padding: 0 3px;
	border-radius: 4px;
	background: var(--color-background-dark);
}
.cdlg__folder {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px 12px;
}
.cdlg__path {
	display: inline-flex;
	align-items: center;
	gap: 6px;
	flex: 1 1 200px;
	min-width: 0;
	overflow-wrap: anywhere;
}
</style>
