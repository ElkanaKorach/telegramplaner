<template>
	<NcDialog :open="open"
		:name="entry ? `Livestream-Automatik: ${entry.name}` : 'Livestream-Automatik'"
		size="large"
		:buttons="buttons"
		@update:open="$emit('update:open', $event)">
		<CountdownSettingsForm v-if="entry && ready"
			v-model="form"
			kind="livestream"
			class="ls"
			:channel-id="entry.channelId"
			:channel-name="entry.name"
			:channels="channels"
			:auto-link="entry.channelLink || ''"
			:defaults="defaults"
			:can-edit="entry.canEdit"
			:active="open">
			<template #top>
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
			</template>
		</CountdownSettingsForm>
	</NcDialog>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { showError, showSuccess } from '@nextcloud/dialogs'
import CountdownSettingsForm from './CountdownSettingsForm.vue'
import { api, errorMessage } from '../api.js'

const props = defineProps({
	open: { type: Boolean, default: false },
	/** Eintrag aus api.streams().channels */
	entry: { type: Object, default: null },
	/** alle Kanäle aus api.streams().channels (für „Auch in anderen Kanälen“) */
	channels: { type: Array, default: () => [] },
	defaults: { type: Object, default: () => ({}) },
})
const emit = defineEmits(['update:open', 'saved'])

const form = ref({ texts: {}, targets: [] })
const original = ref('')
const saving = ref(false)
const ready = ref(false)

function reset() {
	const s = props.entry?.settings || {}
	form.value = { ...JSON.parse(JSON.stringify(s)), texts: { ...(s.texts || {}) }, targets: [...(s.targets || [])], channelLink: s.channelLink || '', linkLabel: s.linkLabel || '' }
	original.value = JSON.stringify(form.value)
	ready.value = true
}

watch(() => [props.open, props.entry?.channelId], ([open]) => {
	if (open) {
		reset()
	}
}, { immediate: true })

const dirty = computed(() => JSON.stringify(form.value) !== original.value)

async function save() {
	if (!/^\d{2}:\d{2}$/.test(form.value.dayTime || '')) {
		showError('Bitte eine gültige Uhrzeit für die Erinnerung am Vortag angeben.')
		return
	}
	saving.value = true
	try {
		await api.updateChannel(props.entry.channelId, { options: { livestream: form.value }, verify: false })
		original.value = JSON.stringify(form.value)
		showSuccess(form.value.enabled ? 'Gespeichert. Die Automatik ist an.' : 'Gespeichert.')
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
	padding-bottom: 8px;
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
.ls__field > span {
	font-weight: 600;
}
.ls__field input {
	width: 100%;
	max-width: 420px;
	margin: 0;
}
</style>
