<template>
	<div class="tp-admin">
		<div class="tp-admin__head">
			<h2 class="tp-admin__title">
				Telegram-Planer
			</h2>
			<nav class="tp-admin__tabs" role="tablist" aria-label="Bereiche">
				<button v-for="t in tabs"
					:id="'tp-tab-' + t.id"
					:key="t.id"
					type="button"
					role="tab"
					class="tp-admin__tab"
					:class="{ 'tp-admin__tab--on': tab === t.id }"
					:aria-selected="tab === t.id ? 'true' : 'false'"
					:aria-controls="'tp-panel-' + t.id"
					@click="selectTab(t.id)">
					<component :is="t.icon" :size="18" />
					{{ t.label }}
					<span v-if="t.id === 'dispatch' && dispatchProblem" class="tp-admin__dot" aria-label="Problem" />
				</button>
			</nav>
		</div>
		<div v-show="tab === 'dispatch'" id="tp-panel-dispatch" role="tabpanel" aria-labelledby="tp-tab-dispatch">
			<DispatchPanel @health="onHealth" />
		</div>
		<div v-show="tab === 'updates'" id="tp-panel-updates" role="tabpanel" aria-labelledby="tp-tab-updates">
			<UpdatePanel />
		</div>
		<div v-show="tab === 'agents'" id="tp-panel-agents" role="tabpanel" aria-labelledby="tp-tab-agents">
			<AgentAdminPanel />
		</div>
		<div v-show="tab === 'general'" id="tp-panel-general" role="tabpanel" aria-labelledby="tp-tab-general">
		<NcSettingsSection name="Allgemein"
			description="Gilt für alle Benutzer, die die App verwenden.">
			<div class="tp-admin__grid">
				<NcTextField v-model="form.catchupMinutes"
					type="number"
					label="Nachholfenster in Minuten"
					helper-text="Verpasste Termine werden nur so lange nachgeholt. 0 = nie nachholen." />
				<NcTextField v-model="form.maxRetries"
					type="number"
					label="Wiederholversuche bei Netzwerkfehlern"
					helper-text="Nach 1, 5, 15, 30 und 60 Minuten. Höchstens 10." />
				<NcTextField v-model="form.logRetentionDays"
					type="number"
					label="Verlauf aufbewahren (Tage)" />
			</div>

			<h3 class="tp-admin__h">
				Standard-Standort
			</h3>
			<p class="tp-admin__p">
				Für Sonnenauf- und -untergang, solange Benutzer keinen eigenen Ort eingetragen haben.
			</p>
			<div class="tp-admin__grid">
				<NcTextField v-model="form.defaultLocation.name" label="Ortsname" />
				<NcTextField v-model="form.defaultLocation.latitude" label="Breitengrad" inputmode="decimal" />
				<NcTextField v-model="form.defaultLocation.longitude" label="Längengrad" inputmode="decimal" />
			</div>

			<h3 class="tp-admin__h">
				Rechtschreibprüfung (optional)
			</h3>
			<p class="tp-admin__p">
				Die Prüfung vor dem Senden findet häufige Tippfehler auch ohne Zusatzdienst. Mit einem LanguageTool-Server
				kommt eine vollständige Rechtschreib- und Grammatikprüfung dazu. Der Text der Posts wird dafür an diesen Server geschickt –
				am besten einen eigenen verwenden.
			</p>
			<div class="tp-admin__grid">
				<NcTextField v-model="form.languageToolUrl"
					label="Adresse des LanguageTool-Servers"
					placeholder="https://languagetool.example.org"
					helper-text="Leer lassen, um nur die eingebaute Prüfung zu verwenden." />
			</div>

			<details class="tp-admin__more" :open="form.apiBase !== defaultApi">
				<summary>Eigener Bot-API-Server</summary>
				<NcTextField v-model="form.apiBase"
					label="Adresse der Bot-API"
					:helper-text="`Standard: ${defaultApi}. Ein eigener telegram-bot-api-Server erlaubt Dateien bis 2 GB.`" />
			</details>

			<div class="tp-admin__actions">
				<NcButton variant="primary" :disabled="saving" @click="save">
					Speichern
				</NcButton>
			</div>
		</NcSettingsSection>
		</div>

		<div v-show="tab === 'backup'" id="tp-panel-backup" role="tabpanel" aria-labelledby="tp-tab-backup">
		<NcSettingsSection name="Sicherung in die Nextcloud-Dateien"
			description="Sichert regelmäßig alle Kanäle, Posts, Sammlungen, Vorlagen und Veranstaltungen als JSON-Datei.">
			<NcCheckboxRadioSwitch v-model="backup.enabled" type="switch">
				Automatische Sicherung
			</NcCheckboxRadioSwitch>
			<div class="tp-admin__grid">
				<div class="tp-admin__field">
					<NcTextField v-model="backup.folder" label="Ordner" :helper-text="`In den Dateien von ${backupUser}`" />
					<NcButton variant="tertiary" @click="pickBackupFolder">
						Ordner wählen
					</NcButton>
				</div>
				<label class="tp-admin__select">
					<span>Rhythmus</span>
					<select v-model="backup.interval">
						<option value="daily">täglich</option>
						<option value="weekly">wöchentlich</option>
					</select>
				</label>
				<NcTextField v-model="backup.keep"
					type="number"
					label="Aufbewahren"
					helper-text="Anzahl der neuesten Sicherungen; ältere werden gelöscht." />
			</div>
			<p class="tp-admin__p">
				Die Bot-Token werden mit dem Schlüssel dieses Servers verschlüsselt gespeichert. Die Sicherung lässt sich daher nur hier
				wieder einspielen; für einen Umzug unten einen Export mit Passwort erstellen.
			</p>
			<NcNoteCard v-if="state.backup.lastError" type="error">
				Letzte Sicherung fehlgeschlagen: {{ state.backup.lastError }}
			</NcNoteCard>
			<p v-else-if="state.backup.lastRun" class="tp-admin__p">
				Letzte Sicherung: {{ fmtTs(state.backup.lastRun) }}<template v-if="state.backup.lastFile">, {{ state.backup.lastFile }}</template>
			</p>
			<div class="tp-admin__actions">
				<NcButton variant="primary" :disabled="saving" @click="saveBackup">
					Speichern
				</NcButton>
				<NcButton :disabled="backingUp" @click="backupNow">
					Jetzt sichern
				</NcButton>
			</div>
		</NcSettingsSection>

		<NcSettingsSection name="Gesamtexport und -import"
			description="Alles auf einmal – Kanäle, Teams, Posts, Sammlungen, Vorlagen, Veranstaltungen und auf Wunsch den Verlauf –, z. B. für einen Serverumzug.">
			<h3 class="tp-admin__h">
				Exportieren
			</h3>
			<div class="tp-admin__grid">
				<label class="tp-admin__select">
					<span>Bot-Token</span>
					<select v-model="exp.tokens">
						<option value="password">mit Passwort (für den Umzug)</option>
						<option value="server">mit Serverschlüssel (nur hier lesbar)</option>
						<option value="none">weglassen</option>
					</select>
				</label>
				<NcPasswordField v-if="exp.tokens === 'password'"
					v-model="exp.password"
					label="Passwort für die Token"
					helper-text="Mindestens 8 Zeichen. Wird beim Import gebraucht."
					autocomplete="new-password" />
			</div>
			<NcCheckboxRadioSwitch v-model="exp.history" type="switch">
				Verlauf der gesendeten Posts mitnehmen
			</NcCheckboxRadioSwitch>
			<div class="tp-admin__actions">
				<NcButton :disabled="exporting || !exportReady" @click="doExport(false)">
					Herunterladen
				</NcButton>
				<NcButton :disabled="exporting || !exportReady" @click="doExport(true)">
					In meinen Dateien speichern
				</NcButton>
			</div>

			<h3 class="tp-admin__h">
				Importieren
			</h3>
			<p class="tp-admin__p">
				Fügt die Daten aus einer Export- oder Sicherungsdatei hinzu; vorhandene Einträge bleiben bestehen. Benutzer, die es auf
				diesem Server nicht gibt, werden durch dich ersetzt.
			</p>
			<div class="tp-admin__file">
				<span v-if="imp.path" class="tp-admin__filename">{{ imp.path }}</span>
				<NcButton @click="pickImport">
					{{ imp.path ? 'Andere Datei' : 'Datei aus Nextcloud wählen' }}
				</NcButton>
			</div>
			<div class="tp-admin__grid">
				<NcPasswordField v-model="imp.password"
					label="Passwort der Token (falls verschlüsselt)"
					autocomplete="off" />
			</div>
			<NcCheckboxRadioSwitch v-model="imp.pausePosts" type="switch">
				Importierte Posts zunächst pausieren
			</NcCheckboxRadioSwitch>
			<p class="tp-admin__p">
				Empfohlen, solange der alte Server noch sendet – sonst gehen Posts doppelt raus.
			</p>
			<div class="tp-admin__actions">
				<NcButton variant="primary" :disabled="importing || !imp.path" @click="doImport">
					Importieren
				</NcButton>
			</div>
			<NcNoteCard v-if="importResult" type="success" heading="Import abgeschlossen">
				{{ importSummary }}
			</NcNoteCard>
		</NcSettingsSection>
		</div>
	</div>
</template>

<script setup>
import { computed, reactive, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { getCurrentUser } from '@nextcloud/auth'
import { getFilePickerBuilder, showError, showSuccess } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { api, blobErrorMessage, errorMessage, saveBlob } from '../api.js'
import AgentAdminPanel from '../components/AgentAdminPanel.vue'
import DispatchPanel from '../components/DispatchPanel.vue'
import UpdatePanel from '../components/UpdatePanel.vue'
import IconArchive from 'vue-material-design-icons/ArchiveArrowDownOutline.vue'
import IconCog from 'vue-material-design-icons/CogOutline.vue'
import IconRobot from 'vue-material-design-icons/RobotOutline.vue'
import IconSend from 'vue-material-design-icons/SendOutline.vue'
import IconUpdate from 'vue-material-design-icons/Update.vue'

const tabs = [
	{ id: 'dispatch', label: 'Versand', icon: IconSend },
	{ id: 'updates', label: 'Updates', icon: IconUpdate },
	{ id: 'agents', label: 'Agenten', icon: IconRobot },
	{ id: 'general', label: 'Allgemein', icon: IconCog },
	{ id: 'backup', label: 'Sicherung', icon: IconArchive },
]
const initialTab = (window.location.hash || '').replace('#', '')
const tab = ref(tabs.some(t => t.id === initialTab) ? initialTab : 'dispatch')
const dispatchProblem = ref(false)

function selectTab(id) {
	tab.value = id
	window.history.replaceState({}, '', '#' + id)
}

function onHealth(health) {
	dispatchProblem.value = !!health && !health.ok
}

const defaultApi = 'https://api.telegram.org'
const state = reactive(loadState('telegramplaner', 'admin-settings'))

function toForm(s) {
	return {
		catchupMinutes: String(s.catchupMinutes),
		maxRetries: String(s.maxRetries),
		logRetentionDays: String(s.logRetentionDays),
		apiBase: s.apiBase,
		languageToolUrl: s.languageToolUrl || '',
		defaultLocation: {
			name: s.defaultLocation.name || '',
			latitude: s.defaultLocation.latitude ?? '',
			longitude: s.defaultLocation.longitude ?? '',
		},
	}
}

const form = reactive(toForm(state))
const saving = ref(false)

async function save() {
	saving.value = true
	try {
		const result = await api.saveAdmin({
			catchupMinutes: Number(form.catchupMinutes),
			maxRetries: Number(form.maxRetries),
			logRetentionDays: Number(form.logRetentionDays),
			apiBase: form.apiBase,
			languageToolUrl: form.languageToolUrl,
			defaultLocation: {
				name: form.defaultLocation.name,
				latitude: String(form.defaultLocation.latitude).replace(',', '.'),
				longitude: String(form.defaultLocation.longitude).replace(',', '.'),
			},
		})
		Object.assign(state, result)
		Object.assign(form, toForm(result))
		showSuccess('Einstellungen gespeichert')
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		saving.value = false
	}
}

// ---- Sicherung -------------------------------------------------------------

const me = getCurrentUser()?.uid || ''
function toBackup(b) {
	return { enabled: !!b.enabled, folder: b.folder || '/Telegram-Planer/Sicherungen', interval: b.interval || 'daily', keep: String(b.keep || 14), userId: b.userId || '' }
}
const backup = reactive(toBackup(state.backup || {}))
const backupUser = computed(() => backup.userId || me)
const backingUp = ref(false)

function fmtTs(ts) {
	return new Date(ts * 1000).toLocaleString('de-DE', { dateStyle: 'medium', timeStyle: 'short' })
}

async function pickBackupFolder() {
	const picker = getFilePickerBuilder('Ordner für die Sicherungen')
		.setMultiSelect(false)
		.allowDirectories(true)
		.setMimeTypeFilter(['httpd/unix-directory'])
		.addButton({
			label: 'Ordner wählen',
			variant: 'primary',
			callback: (nodes) => {
				if (nodes[0]) {
					backup.folder = nodes[0].path
					backup.userId = me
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

async function saveBackup() {
	saving.value = true
	try {
		const result = await api.saveAdmin({ backup: { ...backup, keep: Number(backup.keep), userId: backup.userId || me } })
		Object.assign(state, result)
		Object.assign(backup, toBackup(result.backup))
		showSuccess('Sicherung eingestellt')
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		saving.value = false
	}
}

async function backupNow() {
	backingUp.value = true
	try {
		if (!state.backup.userId) {
			const saved = await api.saveAdmin({ backup: { ...backup, keep: Number(backup.keep), userId: me } })
			Object.assign(state, saved)
		}
		const result = await api.backupNow()
		state.backup = result.backup
		showSuccess(`Gesichert: ${result.path}`)
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		backingUp.value = false
	}
}

// ---- Export und Import ---------------------------------------------------------

const exp = reactive({ tokens: 'password', password: '', history: true })
const exporting = ref(false)
const exportReady = computed(() => exp.tokens !== 'password' || exp.password.length >= 8)

async function doExport(save) {
	exporting.value = true
	try {
		if (save) {
			const result = await api.exportAll({ ...exp })
			showSuccess(`Gespeichert: ${result.path}`)
		} else {
			saveBlob(await api.exportDownload({ ...exp }), 'telegramplaner-export.json')
		}
	} catch (e) {
		showError(save ? errorMessage(e) : await blobErrorMessage(e))
	} finally {
		exporting.value = false
	}
}

const imp = reactive({ path: '', password: '', pausePosts: true })
const importing = ref(false)
const importResult = ref(null)
const importSummary = computed(() => {
	const r = importResult.value
	if (!r) {
		return ''
	}
	const parts = [`${r.channels} Kanäle`, `${r.posts} Posts`, `${r.collections} Sammlungen`, `${r.templates} Vorlagen`, `${r.events} Veranstaltungen`]
	if (r.log) {
		parts.push(`${r.log} Verlaufseinträge`)
	}
	let text = `Übernommen: ${parts.join(', ')}.`
	if (r.paused) {
		text += ' Die Posts sind pausiert; aktiviere sie, sobald der alte Server nicht mehr sendet.'
	}
	if (r.tokensMissing) {
		text += ' Die Bot-Token waren nicht im Export – bitte bei den Kanälen neu eintragen.'
	}
	return text
})

async function pickImport() {
	const picker = getFilePickerBuilder('Export- oder Sicherungsdatei wählen')
		.setMultiSelect(false)
		.setMimeTypeFilter(['application/json', 'text/plain'])
		.addButton({
			label: 'Wählen',
			variant: 'primary',
			callback: (nodes) => {
				if (nodes[0]) {
					imp.path = nodes[0].path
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

async function doImport() {
	if (!window.confirm('Die Daten aus der Datei jetzt hinzufügen? Das lässt sich nicht automatisch rückgängig machen.')) {
		return
	}
	importing.value = true
	importResult.value = null
	try {
		importResult.value = await api.importAll({ ...imp })
		showSuccess('Import abgeschlossen')
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		importing.value = false
	}
}
</script>

<style scoped>
.tp-admin__head {
	padding: 24px 30px 0;
	border-bottom: 1px solid var(--color-border);
}
.tp-admin__title {
	margin: 0 0 12px;
	font-size: 1.5em;
	font-weight: 650;
}
.tp-admin__tabs {
	display: flex;
	flex-wrap: wrap;
	gap: 4px;
	margin-bottom: -1px;
}
.tp-admin__tabs .tp-admin__tab {
	position: relative;
	display: inline-flex;
	align-items: center;
	gap: 8px;
	margin: 0;
	min-height: 44px;
	padding: 0 14px;
	border: 0;
	border-bottom: 3px solid transparent;
	border-radius: var(--border-radius-element, 8px) var(--border-radius-element, 8px) 0 0;
	background: transparent;
	color: var(--color-text-maxcontrast);
	font-weight: 600;
	cursor: pointer;
}
.tp-admin__tabs .tp-admin__tab:hover {
	background: var(--color-background-hover);
	color: var(--color-main-text);
}
.tp-admin__tabs .tp-admin__tab--on,
.tp-admin__tabs .tp-admin__tab--on:hover {
	border-bottom-color: var(--color-primary-element);
	color: var(--color-main-text);
}
.tp-admin__tabs .tp-admin__tab:focus-visible {
	outline: 2px solid var(--color-main-text);
	outline-offset: -2px;
}
.tp-admin__dot {
	width: 8px;
	height: 8px;
	border-radius: 50%;
	background: var(--color-error);
}
.tp-admin__grid {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(240px, 1fr));
	gap: 12px 16px;
	max-width: 900px;
	margin: 16px 0;
}
.tp-admin__h {
	margin: 24px 0 4px;
	font-weight: 600;
}
.tp-admin__p {
	margin: 0;
	color: var(--color-text-maxcontrast);
}
.tp-admin__more {
	max-width: 600px;
	margin: 8px 0 16px;
}
.tp-admin__more summary {
	cursor: pointer;
	padding: 4px 0;
	margin-bottom: 8px;
}
.tp-admin__field {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	gap: 4px;
}
.tp-admin__field > :first-child {
	width: 100%;
}
.tp-admin__select {
	display: flex;
	flex-direction: column;
	gap: 4px;
}
.tp-admin__select span {
	font-size: 0.9em;
	color: var(--color-text-maxcontrast);
}
.tp-admin__select select {
	margin: 0;
	width: 100%;
}
.tp-admin__file {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 10px;
	margin: 12px 0;
}
.tp-admin__filename {
	font-weight: 600;
	overflow-wrap: anywhere;
}
.tp-admin__actions {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	margin-top: 8px;
}
</style>
