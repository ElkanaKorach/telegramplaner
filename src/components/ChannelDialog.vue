<template>
	<NcDialog :open="open"
		:name="channel ? 'Kanal bearbeiten' : 'Kanal hinzufügen'"
		size="normal"
		:buttons="buttons"
		is-form
		@update:open="$emit('update:open', $event)"
		@submit="save(true)">
		<div class="cd">
			<NcPasswordField v-model="form.botToken"
				:label="channel ? 'Neuer Bot-Token (leer lassen, um den bisherigen zu behalten)' : 'Bot-Token von @BotFather'"
				:helper-text="channel && channel.tokenHint ? `Gespeichert: ${channel.tokenHint}` : 'Sieht aus wie 123456789:AAH…'"
				autocomplete="off" />
			<NcTextField v-model="form.chatId"
				label="Kanal"
				helper-text="@kanalname, t.me-Link oder numerische ID wie -1001234567890" />
			<NcTextField v-model="form.name"
				label="Anzeigename (optional)"
				helper-text="Leer lassen, um den Namen des Kanals zu übernehmen" />
			<NcCheckboxRadioSwitch v-model="form.requireApproval" type="switch">
				Freigabe vor dem Senden
			</NcCheckboxRadioSwitch>
			<p class="cd__hint tp-muted">
				Posts von Personen mit der Rolle „Mitarbeit“ werden erst gesendet, wenn jemand mit Freigaberecht sie bestätigt hat.
			</p>

			<details class="cd__more" :open="!!form.latitude">
				<summary>Standort für Sonnenzeiten</summary>
				<p class="cd__hint tp-muted">
					Gilt für alle Posts in diesem Kanal, egal wer sie plant. Leer lassen, um den persönlichen Standort der Person zu verwenden, die den Post angelegt hat.
				</p>
				<div class="cd__loc">
					<NcTextField v-model="form.locationName" label="Ortsname" />
					<NcTextField v-model="form.latitude" label="Breitengrad" inputmode="decimal" />
					<NcTextField v-model="form.longitude" label="Längengrad" inputmode="decimal" />
				</div>
			</details>

			<details class="cd__more" :open="!!form.threadId">
				<summary>Gruppe mit Themen</summary>
				<NcTextField v-model="form.threadId"
					label="Themen-ID (optional)"
					type="number"
					helper-text="Nur für Gruppen mit Themen: die ID des Themas, in das gesendet wird" />
			</details>

			<div class="cd__check">
				<NcButton :disabled="checking || !canCheck" @click="check">
					<template #icon>
						<NcLoadingIcon v-if="checking" :size="20" />
						<IconRefresh v-else :size="20" />
					</template>
					Verbindung prüfen
				</NcButton>
			</div>

			<NcNoteCard v-if="error" type="error">
				{{ error }}
				<p v-if="canSaveUnchecked" class="cd__unchecked">
					<NcButton variant="tertiary" @click="save(false)">
						Ohne Prüfung speichern
					</NcButton>
				</p>
			</NcNoteCard>

			<div v-if="result" class="cd__result">
				<NcNoteCard :type="result.ok && result.warnings.length === 0 ? 'success' : 'warning'">
					<p>
						Bot <strong>@{{ result.bot.username }}</strong> erreicht
						<strong>{{ result.chat.title }}</strong> ({{ chatTypes[result.chat.type] || result.chat.type }}).
					</p>
					<p v-if="result.member.status">
						Rolle des Bots: {{ roles[result.member.status] || result.member.status }}.
						{{ result.member.canPost ? 'Darf senden.' : 'Darf nicht senden.' }}
						{{ result.member.canPin ? 'Darf anpinnen.' : '' }}
					</p>
					<ul v-if="result.warnings.length" class="cd__warnings">
						<li v-for="w in result.warnings" :key="w">
							{{ w }}
						</li>
					</ul>
				</NcNoteCard>
			</div>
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
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { showSuccess } from '@nextcloud/dialogs'
import IconRefresh from 'vue-material-design-icons/Refresh.vue'

import { api, errorMessage } from '../api.js'

const props = defineProps({
	open: { type: Boolean, default: false },
	channel: { type: Object, default: null },
})
const emit = defineEmits(['update:open', 'saved'])

const chatTypes = { channel: 'Kanal', supergroup: 'Gruppe', group: 'Gruppe', private: 'Privatchat' }
const roles = { administrator: 'Administrator', creator: 'Eigentümer', member: 'Mitglied', restricted: 'eingeschränkt', left: 'nicht Mitglied', kicked: 'entfernt' }

const form = reactive({ botToken: '', chatId: '', name: '', threadId: '', requireApproval: false, locationName: '', latitude: '', longitude: '' })
const checking = ref(false)
const saving = ref(false)
const result = ref(null)
const error = ref('')
const canSaveUnchecked = ref(false)

watch(() => props.open, (open) => {
	if (open) {
		Object.assign(form, {
			botToken: '',
			chatId: props.channel?.chatId || '',
			name: props.channel?.name || '',
			threadId: props.channel?.threadId ? String(props.channel.threadId) : '',
			requireApproval: !!props.channel?.requireApproval,
			locationName: props.channel?.location?.name || '',
			latitude: props.channel?.location?.latitude ?? '',
			longitude: props.channel?.location?.longitude ?? '',
		})
		result.value = null
		error.value = ''
		canSaveUnchecked.value = false
	}
}, { immediate: true })

const canCheck = computed(() => form.chatId.trim() !== '' && (form.botToken.trim() !== '' || !!props.channel))

const buttons = computed(() => [
	{ label: 'Abbrechen', callback: () => emit('update:open', false) },
	{ label: 'Speichern', type: 'submit', variant: 'primary', disabled: saving.value || !canCheck.value },
])

function data(verify) {
	const d = {
		name: form.name.trim(),
		chatId: form.chatId.trim(),
		threadId: form.threadId === '' ? null : Number(form.threadId),
		requireApproval: form.requireApproval,
		location: {
			name: form.locationName,
			latitude: String(form.latitude ?? '').replace(',', '.'),
			longitude: String(form.longitude ?? '').replace(',', '.'),
		},
		verify,
	}
	if (form.botToken.trim() !== '') {
		d.botToken = form.botToken.trim()
	}
	return d
}

async function check() {
	checking.value = true
	error.value = ''
	result.value = null
	try {
		result.value = await api.checkChannel({
			botToken: form.botToken.trim(),
			chatId: form.chatId.trim(),
			channelId: props.channel?.id ?? null,
			threadId: form.threadId === '' ? null : Number(form.threadId),
		})
		form.chatId = result.value.normalizedChatId
	} catch (e) {
		error.value = errorMessage(e)
	} finally {
		checking.value = false
	}
}

async function save(verify) {
	saving.value = true
	error.value = ''
	try {
		const saved = props.channel
			? await api.updateChannel(props.channel.id, data(verify))
			: await api.createChannel(data(verify))
		showSuccess(props.channel ? 'Kanal gespeichert' : 'Kanal hinzugefügt')
		emit('saved', saved)
		emit('update:open', false)
	} catch (e) {
		error.value = errorMessage(e)
		canSaveUnchecked.value = verify && /nicht erreichbar/.test(error.value)
	} finally {
		saving.value = false
	}
}
</script>

<style scoped>
.cd {
	display: flex;
	flex-direction: column;
	gap: 14px;
	padding-bottom: 8px;
}
.cd__more summary {
	cursor: pointer;
	padding: 4px 0;
	color: var(--color-text-maxcontrast);
}
.cd__more[open] summary {
	margin-bottom: 8px;
}
.cd__warnings {
	margin: 6px 0 0;
	padding-inline-start: 18px;
	list-style: disc;
}
.cd__unchecked {
	margin-top: 6px;
}
.cd__hint {
	margin: -8px 0 0;
	font-size: 0.92em;
}
.cd__more .cd__hint {
	margin: 0 0 10px;
}
.cd__loc {
	display: grid;
	grid-template-columns: 2fr 1fr 1fr;
	gap: 10px;
}
@media (max-width: 600px) {
	.cd__loc {
		grid-template-columns: 1fr;
	}
}
</style>
