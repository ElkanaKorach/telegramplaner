<template>
	<NcSettingsSection name="Updates"
		:description="`Neue Versionen kommen aus dem GitHub-Repository ${status.repo}.`">
		<div class="upd">
			<div class="upd__versions">
				<div class="upd__version">
					<span class="upd__label">Installiert</span>
					<strong class="upd__number">{{ status.installed }}</strong>
				</div>
				<div class="upd__version">
					<span class="upd__label">Neueste auf GitHub</span>
					<strong class="upd__number">{{ status.latest ? status.latest.version : '–' }}</strong>
					<span v-if="status.latest && status.latest.publishedAt" class="upd__meta">
						vom {{ fmtDate(status.latest.publishedAt) }}
					</span>
				</div>
			</div>

			<NcNoteCard v-if="done" type="success" :heading="done">
				Die Seite wird neu geladen …
			</NcNoteCard>
			<NcNoteCard v-else-if="status.available" type="info" :heading="`Version ${status.latest.version} ist verfügbar`">
				Das Update lädt das Paket von GitHub, prüft die Prüfsumme und ersetzt den App-Ordner. Posts, Kanäle und
				Einstellungen bleiben erhalten. Während des Updates (wenige Sekunden) bitte die Seite nicht schließen.
			</NcNoteCard>
			<p v-else-if="status.latest" class="upd__ok">
				<IconCheck :size="18" /> Du hast die neueste Version.
			</p>

			<NcNoteCard v-for="p in status.problems" :key="p" type="error">
				{{ p }}
			</NcNoteCard>

			<div class="upd__actions">
				<NcButton v-if="status.available && !done"
					variant="primary"
					:disabled="running || !status.writable"
					@click="run">
					<template #icon>
						<NcLoadingIcon v-if="running" :size="20" />
						<IconDownload v-else :size="20" />
					</template>
					{{ running ? 'Wird aktualisiert …' : `Auf ${status.latest.version} aktualisieren` }}
				</NcButton>
				<NcButton :disabled="checking || running" @click="check">
					<template #icon>
						<NcLoadingIcon v-if="checking" :size="20" />
						<IconRefresh v-else :size="20" />
					</template>
					Nach Updates suchen
				</NcButton>
				<a :href="status.repoUrl" target="_blank" rel="noopener noreferrer" class="upd__link">Repository auf GitHub</a>
			</div>
			<p v-if="status.checkedAt" class="upd__meta">
				Zuletzt gesucht: {{ fmtDateTime(status.checkedAt) }}
				<template v-if="status.lastUpdate">
					– letztes Update von {{ status.lastUpdate.from }} auf {{ status.lastUpdate.to }} am {{ fmtDateTime(status.lastUpdate.at) }}
				</template>
			</p>

			<details v-if="status.latest && status.latest.notes" class="upd__notes" :open="status.available">
				<summary>Was ist neu in {{ status.latest.version }}?</summary>
				<div class="upd__notes-text">
					{{ status.latest.notes }}
				</div>
			</details>

			<NcCheckboxRadioSwitch :model-value="status.autoCheck" type="switch" @update:model-value="setAuto">
				Täglich nach Updates suchen und die Administratoren benachrichtigen
			</NcCheckboxRadioSwitch>
			<p class="upd__meta">
				Im Terminal geht es auch: <code>sudo -u www-data php occ telegramplaner:update</code>
			</p>
		</div>
	</NcSettingsSection>
</template>

<script setup>
import { reactive, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import IconCheck from 'vue-material-design-icons/Check.vue'
import IconDownload from 'vue-material-design-icons/Download.vue'
import IconRefresh from 'vue-material-design-icons/Refresh.vue'
import { api, errorMessage } from '../api.js'

const status = reactive(loadState('telegramplaner', 'update-status', {
	installed: '?', repo: '', repoUrl: '#', latest: null, available: false, problems: [], autoCheck: true, writable: true,
}))
const checking = ref(false)
const running = ref(false)
const done = ref('')

function fmtDate(ts) {
	return new Date(ts * 1000).toLocaleDateString('de-DE', { day: 'numeric', month: 'long', year: 'numeric' })
}
function fmtDateTime(ts) {
	return new Date(ts * 1000).toLocaleString('de-DE', { dateStyle: 'medium', timeStyle: 'short' })
}

async function check() {
	checking.value = true
	try {
		Object.assign(status, await api.updateCheck())
		if (!status.problems.length) {
			showSuccess(status.available ? `Version ${status.latest.version} ist verfügbar` : 'Du hast die neueste Version')
		}
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		checking.value = false
	}
}

async function run() {
	if (!window.confirm(`Den Telegram-Planer jetzt von ${status.installed} auf ${status.latest.version} aktualisieren?`)) {
		return
	}
	running.value = true
	try {
		const result = await api.updateRun()
		done.value = result.message
		showSuccess(result.message)
		window.setTimeout(() => window.location.reload(), 2500)
	} catch (e) {
		showError(errorMessage(e))
		try {
			Object.assign(status, await api.updateStatus())
		} catch {
			// Stand bleibt wie angezeigt
		}
	} finally {
		running.value = false
	}
}

async function setAuto(value) {
	try {
		Object.assign(status, await api.updateSettings(value))
	} catch (e) {
		showError(errorMessage(e))
	}
}
</script>

<style scoped>
.upd {
	display: flex;
	flex-direction: column;
	gap: 12px;
	max-width: 760px;
}
.upd__versions {
	display: flex;
	flex-wrap: wrap;
	gap: 12px 40px;
}
.upd__version {
	display: flex;
	flex-direction: column;
}
.upd__label {
	font-size: 0.9em;
	color: var(--color-text-maxcontrast);
}
.upd__number {
	font-size: 1.6em;
	font-variant-numeric: tabular-nums;
	line-height: 1.2;
}
.upd__meta {
	margin: 0;
	font-size: 0.9em;
	color: var(--color-text-maxcontrast);
}
.upd__meta code {
	padding: 0 4px;
	border-radius: 4px;
	background: var(--color-background-dark);
}
.upd__ok {
	display: flex;
	align-items: center;
	gap: 6px;
	margin: 0;
	color: var(--color-success-text, var(--color-success));
}
.upd__actions {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px 12px;
}
.upd__link {
	color: var(--color-primary-element);
	text-decoration: underline;
}
.upd__notes summary {
	cursor: pointer;
	font-weight: 600;
}
.upd__notes-text {
	max-height: 320px;
	margin-top: 8px;
	padding: 10px 12px;
	overflow: auto;
	border-radius: var(--border-radius-large, 12px);
	background: var(--color-background-hover);
	white-space: pre-wrap;
	overflow-wrap: anywhere;
	line-height: 1.5;
}
</style>
