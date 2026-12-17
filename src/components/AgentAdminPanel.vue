<template>
	<NcSettingsSection name="Agenten-Schnittstelle"
		description="Programme (zum Beispiel KI-Assistenten) können über eine Schnittstelle Posts entwerfen, einreichen oder planen. Jeder Zugang handelt im Namen einer Person und kann nie mehr als sie.">
		<NcLoadingIcon v-if="!data" :size="28" />
		<div v-else class="agent-admin">
			<NcCheckboxRadioSwitch v-model="form.enabled" type="switch">
				Agenten-Schnittstelle einschalten
			</NcCheckboxRadioSwitch>

			<template v-if="form.enabled">
				<div class="agent-admin__field">
					<label for="agent-groups">Wer darf Agenten anlegen?</label>
					<NcSelect v-model="form.groups"
						input-id="agent-groups"
						:options="data.groups"
						label="name"
						:reduce="g => g.id"
						multiple
						input-label="Gruppen"
						placeholder="Nur Administratoren"
						:close-on-select="false" />
					<p class="tp-muted">
						Leer lassen: nur Administratoren. Wer die Gruppe verlässt, dessen Agenten hören sofort auf zu arbeiten.
					</p>
				</div>

				<fieldset class="agent-admin__field">
					<legend>Berechtigungen, die Agenten bekommen dürfen</legend>
					<NcCheckboxRadioSwitch v-for="s in data.scopes"
						:key="s.id"
						:model-value="form.scopes.includes(s.id)"
						@update:model-value="toggle(s.id, $event)">
						{{ s.label }}<span v-if="s.risk" class="agent-admin__risk">ohne Prüfung</span>
					</NcCheckboxRadioSwitch>
					<p class="tp-muted">
						Was hier fehlt, verlieren auch bestehende Zugänge sofort.
					</p>
				</fieldset>

				<NcCheckboxRadioSwitch v-model="form.requireHttps" type="switch">
					Nur über HTTPS (empfohlen; Anfragen vom Server selbst sind ausgenommen)
				</NcCheckboxRadioSwitch>

				<div class="agent-admin__days">
					<NcTextField v-model="form.maxDays"
						type="number"
						label="Längste Gültigkeit eines Zugangs in Tagen (0 = unbegrenzt)"
						min="0"
						max="3650" />
				</div>
			</template>

			<div class="agent-admin__buttons">
				<NcButton variant="primary" :disabled="saving" @click="save">
					Speichern
				</NcButton>
				<NcButton v-if="data.settings.enabled" variant="error" :disabled="saving" @click="stop">
					<template #icon>
						<IconStop :size="20" />
					</template>
					Alle Agenten sofort sperren
				</NcButton>
			</div>

			<div v-if="data.keys.length" class="agent-admin__keys">
				<h3>Alle Zugänge</h3>
				<table>
					<thead>
						<tr>
							<th>Agent</th>
							<th>Person</th>
							<th>Berechtigungen</th>
							<th>Zuletzt benutzt</th>
							<th />
						</tr>
					</thead>
					<tbody>
						<tr v-for="k in data.keys" :key="k.id">
							<td>
								{{ k.name }}
								<span v-if="!k.enabled" class="tp-muted">(gesperrt)</span>
								<span v-else-if="k.expired" class="tp-muted">(abgelaufen)</span>
							</td>
							<td>{{ k.ownerName }}</td>
							<td>{{ k.scopes.map(label).join(', ') }}</td>
							<td>{{ k.lastUsedAt ? `${fmtDateTimeShort(k.lastUsedAt)} (${k.lastIp})` : '–' }}</td>
							<td>
								<NcButton variant="tertiary" :aria-label="`Zugang ${k.name} löschen`" @click="remove(k)">
									<template #icon>
										<IconDelete :size="20" />
									</template>
								</NcButton>
							</td>
						</tr>
					</tbody>
				</table>
			</div>
		</div>
	</NcSettingsSection>
</template>

<script setup>
import { onMounted, reactive, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { confirmPassword } from '@nextcloud/password-confirmation'
import '@nextcloud/password-confirmation/style.css'
import IconDelete from 'vue-material-design-icons/Delete.vue'
import IconStop from 'vue-material-design-icons/AlertOctagon.vue'
import { api, errorMessage } from '../api.js'
import { fmtDateTimeShort } from '../utils.js'

const data = ref(null)
const saving = ref(false)
const form = reactive({ enabled: false, groups: [], scopes: [], requireHttps: true, maxDays: '365' })

async function load() {
	try {
		data.value = await api.agentAdmin()
		const s = data.value.settings
		Object.assign(form, { enabled: s.enabled, groups: [...s.groups], scopes: [...s.scopes], requireHttps: s.requireHttps, maxDays: String(s.maxDays) })
	} catch (e) {
		showError(errorMessage(e))
	}
}
onMounted(load)

const label = (id) => data.value?.scopes.find(s => s.id === id)?.label || id

function toggle(id, on) {
	form.scopes = on ? [...new Set([...form.scopes, id])] : form.scopes.filter(s => s !== id)
}

async function save() {
	try {
		await confirmPassword()
	} catch {
		return
	}
	saving.value = true
	try {
		await api.saveAgentAdmin({ ...form, maxDays: Number(form.maxDays) })
		showSuccess('Gespeichert')
		await load()
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		saving.value = false
	}
}

async function stop() {
	if (!window.confirm('Alle Agenten sofort sperren? Die Zugänge bleiben erhalten; nach dem Einschalten arbeiten sie wieder.')) {
		return
	}
	saving.value = true
	try {
		await api.stopAgents()
		showSuccess('Die Agenten-Schnittstelle ist aus.')
		await load()
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		saving.value = false
	}
}

async function remove(k) {
	if (!window.confirm(`Zugang „${k.name}“ von ${k.ownerName} löschen? Der Schlüssel gilt sofort nicht mehr.`)) {
		return
	}
	try {
		await api.deleteAgentAdmin(k.id)
		await load()
	} catch (e) {
		showError(errorMessage(e))
	}
}
</script>

<style scoped>
.agent-admin {
	display: flex;
	flex-direction: column;
	gap: 14px;
	max-width: 720px;
}
.agent-admin__field {
	display: flex;
	flex-direction: column;
	gap: 4px;
	margin: 0;
	padding: 0;
	border: none;
}
.agent-admin__field legend,
.agent-admin__field > label {
	font-weight: bold;
	margin-bottom: 4px;
}
.agent-admin__field p {
	margin: 2px 0 0;
}
.agent-admin__risk {
	margin-left: 6px;
	padding: 0 6px;
	border-radius: var(--border-radius-pill, 999px);
	border: 1px solid var(--color-warning);
	background: transparent;
	color: var(--color-main-text);
	font-size: 0.8em;
}
.agent-admin__days {
	max-width: 420px;
}
.agent-admin__buttons {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
}
.agent-admin__keys h3 {
	margin: 12px 0 6px;
	font-size: 1.05em;
}
.agent-admin__keys table {
	width: 100%;
	border-collapse: collapse;
}
.agent-admin__keys th,
.agent-admin__keys td {
	padding: 6px 8px;
	text-align: left;
	border-bottom: 1px solid var(--color-border);
}
</style>
