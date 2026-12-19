<template>
	<div class="tp-page agents">
		<header class="tp-page__header">
			<h2 class="tp-page__title">
				Agenten
			</h2>
			<NcButton v-if="data && data.allowed" variant="primary" @click="openNew">
				<template #icon>
					<IconPlus :size="20" />
				</template>
				Neuer Agent
			</NcButton>
		</header>

		<p class="agents__intro tp-muted">
			Ein Agent ist ein Programm, das über die Schnittstelle im Telegram-Planer arbeitet – etwa eine KI, die Entwürfe schreibt.
			Er handelt in deinem Namen, kann nie mehr als du und nur das, was du ihm hier erlaubst.
		</p>

		<div v-if="loading && !data" class="agents__loading">
			<NcLoadingIcon :size="32" />
		</div>

		<NcEmptyContent v-else-if="data && !data.enabled"
			name="Die Agenten-Schnittstelle ist ausgeschaltet"
			description="Die Verwaltung schaltet sie unter Verwaltung → Telegram-Planer ein und legt fest, wer Agenten verwenden darf.">
			<template #icon>
				<IconRobot />
			</template>
		</NcEmptyContent>

		<NcEmptyContent v-else-if="data && !data.allowed && !data.keys.length"
			name="Für dich nicht freigeschaltet"
			description="Agenten dürfen nur Personen aus den Gruppen verwenden, die die Verwaltung freigegeben hat.">
			<template #icon>
				<IconRobot />
			</template>
		</NcEmptyContent>

		<template v-else-if="data">
			<NcEmptyContent v-if="!data.keys.length"
				name="Noch kein Agent"
				description="Lege einen Zugang an. Du bekommst einen Schlüssel, den du dem Programm gibst – er wird nur einmal angezeigt.">
				<template #icon>
					<IconKey />
				</template>
				<template #action>
					<NcButton variant="primary" @click="openNew">
						Agent anlegen
					</NcButton>
				</template>
			</NcEmptyContent>

			<ul v-else class="agents__list">
				<li v-for="k in data.keys" :key="k.id" class="agent" :class="{ 'agent--off': !k.enabled || k.expired }">
					<div class="agent__main">
						<div class="agent__head">
							<strong class="agent__name">{{ k.name }}</strong>
							<span class="tp-chip" :class="{ on: 'tp-chip--success', expired: 'tp-chip--warning', off: 'tp-chip--muted' }[stateOf(k)]">{{ stateLabel(k) }}</span>
						</div>
						<span class="agent__scopes">
							<span v-for="s in k.scopes"
								:key="s"
								class="agent__scope"
								:class="{ 'agent__scope--risk': scopeInfo(s).risk, 'agent__scope--blocked': !k.effectiveScopes.includes(s) }"
								:title="k.effectiveScopes.includes(s) ? scopeInfo(s).help : 'Von der Verwaltung gesperrt'">
								{{ scopeInfo(s).label }}
							</span>
						</span>
						<span class="tp-muted">
							{{ k.channels.map(c => c.name).join(', ') }}
						</span>
						<span class="tp-muted agent__meta">
							<code>{{ k.prefix }}</code>
							· gültig bis {{ k.expiresAt ? fmtDay(k.expiresAt) : 'unbegrenzt' }}
							· {{ k.lastUsedAt ? `zuletzt ${fmtRelative(k.lastUsedAt)} von ${k.lastIp}` : 'noch nie benutzt' }}
							<template v-if="k.ipAllow.length"> · nur von {{ k.ipAllow.join(', ') }}</template>
						</span>
					</div>
					<div class="agent__actions">
						<NcButton @click="showLog(k)">
							<template #icon>
								<IconHistory :size="20" />
							</template>
							Protokoll
						</NcButton>
						<NcActions :force-menu="true">
							<NcActionButton close-after-click :disabled="!data.allowed" @click="openEdit(k)">
								<template #icon>
									<IconPencil :size="20" />
								</template>
								Bearbeiten
							</NcActionButton>
							<NcActionButton v-if="k.enabled" close-after-click @click="disable(k)">
								<template #icon>
									<IconLock :size="20" />
								</template>
								Sperren
							</NcActionButton>
							<NcActionButton v-else close-after-click :disabled="!data.allowed" @click="enable(k)">
								<template #icon>
									<IconLockOpen :size="20" />
								</template>
								Wieder einschalten
							</NcActionButton>
							<NcActionButton close-after-click :disabled="!data.allowed" @click="regenerate(k)">
								<template #icon>
									<IconRefresh :size="20" />
								</template>
								Neuer Schlüssel
							</NcActionButton>
							<NcActionButton close-after-click @click="remove(k)">
								<template #icon>
									<IconDelete :size="20" />
								</template>
								Löschen
							</NcActionButton>
						</NcActions>
					</div>
				</li>
			</ul>

			<section class="agents__connect">
				<h3>So verbindest du ein Programm</h3>
				<p class="tp-muted">
					Das Programm schickt bei jeder Anfrage den Schlüssel im Kopf <code>Authorization: Bearer tgpa_…</code> mit.
					Welche Endpunkte und Felder es gibt, steht in der Beschreibung der Schnittstelle (OpenAPI) – viele KI-Werkzeuge können sie direkt einlesen.
				</p>
				<dl class="agents__facts">
					<dt>Adresse</dt>
					<dd><code>{{ apiBase }}</code></dd>
					<dt>Beschreibung</dt>
					<dd><a :href="apiBase + '/openapi.json'" target="_blank" rel="noopener">{{ apiBase }}/openapi.json</a></dd>
				</dl>
				<pre class="agents__example">{{ exampleCurl }}</pre>
				<ul class="agents__rules tp-muted">
					<li>Entwürfe eines Agenten werden nie gesendet, bis ein Mensch sie aktiviert. Sie erscheinen unter „Alle Posts“ mit dem Hinweis „Entwurf“.</li>
					<li>In Kanälen mit Freigabe wartet jeder Post eines Agenten auf die Freigabe durch einen Menschen – auch wenn du selbst freigeben dürftest.</li>
					<li>Ein Agent ändert und löscht nur Posts, die er selbst angelegt hat, und arbeitet nur in den Kanälen seines Zugangs.</li>
					<li>Jede Anfrage steht im Protokoll des Zugangs (90 Tage). Falsche Schlüssel bremst Nextcloud nach wenigen Versuchen aus.</li>
				</ul>
			</section>
		</template>

		<!-- Anlegen / Bearbeiten -->
		<NcDialog v-model:open="editOpen"
			:name="form.id ? `Agent „${form.name}“ bearbeiten` : 'Neuer Agent'"
			size="normal"
			:buttons="editButtons"
			is-form
			@submit="save">
			<div class="form">
				<NcTextField v-model="form.name"
					label="Name"
					placeholder="z. B. Redaktions-KI"
					:maxlength="100"
					required />

				<fieldset class="form__group">
					<legend>Was darf der Agent?</legend>
					<div class="form__presets" role="group" aria-label="Vorschläge">
						<NcButton v-for="p in presets"
							:key="p.id"
							:variant="presetActive(p) ? 'primary' : 'secondary'"
							:disabled="!presetAllowed(p)"
							@click="applyPreset(p)">
							{{ p.label }}
						</NcButton>
					</div>
					<div v-for="s in data?.scopes || []" :key="s.id" class="form__scope">
						<NcCheckboxRadioSwitch :model-value="form.scopes.includes(s.id)"
							:disabled="!s.allowed"
							@update:model-value="toggleScope(s.id, $event)">
							{{ s.label }}
							<span v-if="s.risk" class="form__risk">ohne Prüfung</span>
						</NcCheckboxRadioSwitch>
						<p class="form__help tp-muted">
							{{ s.allowed ? s.help : 'Von der Verwaltung für Agenten gesperrt.' }}
						</p>
					</div>
					<NcNoteCard v-if="hasRisk" type="warning">
						Mit „Direkt planen“ oder „Sofort senden“ kann der Agent in Kanälen ohne Freigabe veröffentlichen, ohne dass ein Mensch den Text gesehen hat.
						Gib das nur Programmen, denen du so viel zutraust wie einem Teammitglied.
					</NcNoteCard>
				</fieldset>

				<fieldset class="form__group">
					<legend>In welchen Kanälen?</legend>
					<NcCheckboxRadioSwitch v-for="c in data?.channels || []"
						:key="c.id"
						:model-value="form.channelIds.includes(c.id)"
						:disabled="writes && !c.canWrite"
						@update:model-value="toggleChannel(c.id, $event)">
						{{ c.name }}<span v-if="writes && !c.canWrite" class="tp-muted"> (nur lesen)</span>
					</NcCheckboxRadioSwitch>
				</fieldset>

				<label class="field">
					<span>Gültig bis{{ data?.maxDays ? ` (höchstens ${data.maxDays} Tage)` : '' }}</span>
					<input v-model="form.expiresAt"
						type="date"
						:min="today"
						:max="maxDate"
						:required="!!data?.maxDays">
				</label>

				<details class="form__more">
					<summary>Weitere Schutzmaßnahmen</summary>
					<NcTextArea v-model="form.ipAllow"
						label="Nur von diesen IP-Adressen (eine pro Zeile, leer = von überall)"
						placeholder="192.168.178.0/24"
						resize="vertical"
						:rows="3" />
					<div class="form__row">
						<NcTextField v-model="form.rateLimit"
							type="number"
							label="Anfragen pro Minute"
							min="1"
							max="600" />
						<NcTextField v-model="form.dailyLimit"
							type="number"
							label="Neue Posts pro Tag"
							min="1"
							max="1000" />
					</div>
					<NcTextField v-if="form.scopes.includes('media')"
						v-model="form.mediaFolder"
						label="Ordner für Dateien des Agenten"
						:placeholder="`/Telegram-Planer/Agenten/${form.name || 'Name'}`" />
				</details>

				<p class="tp-muted form__note">
					Zum Speichern fragt Nextcloud zur Sicherheit noch einmal nach deinem Passwort.
				</p>
			</div>
		</NcDialog>

		<!-- Schlüssel einmalig zeigen -->
		<NcDialog v-model:open="tokenOpen"
			name="Schlüssel für den Agenten"
			size="normal"
			:buttons="tokenButtons">
			<div class="token">
				<NcNoteCard type="warning">
					Kopiere den Schlüssel jetzt. Er wird nur dieses eine Mal angezeigt – gespeichert ist nur ein Prüfwert.
					Wer den Schlüssel hat, kann als dieser Agent arbeiten; gib ihn nicht weiter und schreibe ihn nicht in öffentliche Dateien.
				</NcNoteCard>
				<div class="token__box">
					<code class="token__value">{{ token }}</code>
					<NcButton :aria-label="'Schlüssel kopieren'" @click="copy(token)">
						<template #icon>
							<IconCopy :size="20" />
						</template>
						Kopieren
					</NcButton>
				</div>
				<p class="tp-muted">
					Test im Terminal:
				</p>
				<pre class="agents__example">curl -H "Authorization: Bearer {{ token }}" \
  {{ apiBase }}/me</pre>
			</div>
		</NcDialog>

		<!-- Protokoll -->
		<NcDialog v-model:open="logOpen"
			:name="logKey ? `Protokoll: ${logKey.name}` : 'Protokoll'"
			size="large">
			<div class="log">
				<NcLoadingIcon v-if="logLoading" :size="28" />
				<p v-else-if="!logEntries.length" class="tp-muted">
					Noch keine Anfragen.
				</p>
				<table v-else class="log__table">
					<thead>
						<tr>
							<th>Zeit</th>
							<th>Aktion</th>
							<th>Ergebnis</th>
							<th>IP-Adresse</th>
							<th>Post</th>
						</tr>
					</thead>
					<tbody>
						<tr v-for="(e, i) in logEntries" :key="i" :class="{ 'log__row--error': e.status >= 400 }">
							<td class="tp-tabular">
								{{ fmtDateTimeShort(e.at) }}
							</td>
							<td>{{ actionLabel(e.action) }}</td>
							<td :title="e.detail || ''">
								{{ e.status }}<span v-if="e.detail" class="tp-muted"> – {{ e.detail }}</span>
							</td>
							<td><code>{{ e.ip }}</code></td>
							<td>
								<a v-if="e.postId" href="#" @click.prevent="openPost(e.postId)">#{{ e.postId }}</a>
							</td>
						</tr>
					</tbody>
				</table>
			</div>
		</NcDialog>
	</div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { confirmPassword } from '@nextcloud/password-confirmation'
import '@nextcloud/password-confirmation/style.css'
import IconCopy from 'vue-material-design-icons/ContentCopy.vue'
import IconDelete from 'vue-material-design-icons/Delete.vue'
import IconHistory from 'vue-material-design-icons/History.vue'
import IconKey from 'vue-material-design-icons/KeyVariant.vue'
import IconLock from 'vue-material-design-icons/Lock.vue'
import IconLockOpen from 'vue-material-design-icons/LockOpenVariant.vue'
import IconPencil from 'vue-material-design-icons/Pencil.vue'
import IconPlus from 'vue-material-design-icons/Plus.vue'
import IconRefresh from 'vue-material-design-icons/Refresh.vue'
import IconRobot from 'vue-material-design-icons/RobotOutline.vue'
import { api, errorMessage } from '../api.js'
import { go } from '../store.js'
import { fmtDateTimeShort, fmtRelative } from '../utils.js'

const data = ref(null)
const loading = ref(false)
const apiBase = api.agentApiBase()

const presets = [
	{ id: 'read', label: 'Nur lesen', scopes: ['read'] },
	{ id: 'draft', label: 'Entwürfe', scopes: ['read', 'draft'] },
	{ id: 'review', label: 'Entwürfe + einreichen', scopes: ['read', 'draft', 'submit', 'media'] },
	{ id: 'full', label: 'Selbstständig', scopes: ['read', 'draft', 'submit', 'media', 'delete', 'schedule', 'send'] },
]

const ACTIONS = {
	me: 'Zugang abgefragt',
	channels: 'Kanäle abgefragt',
	collections: 'Sammlungen abgefragt',
	'post.list': 'Posts aufgelistet',
	'post.get': 'Post gelesen',
	'post.create': 'Post angelegt',
	'post.update': 'Post geändert',
	'post.submit': 'Eingereicht',
	'post.send': 'Gesendet',
	'post.delete': 'Gelöscht',
	preview: 'Vorschau',
	upcoming: 'Termine abgefragt',
	log: 'Verlauf gelesen',
	'media.upload': 'Datei hochgeladen',
	auth: 'Anmeldung abgelehnt',
}

async function load() {
	loading.value = true
	try {
		data.value = await api.agents()
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		loading.value = false
	}
}
onMounted(load)

function scopeInfo(id) {
	return data.value?.scopes.find(s => s.id === id) || { label: id, help: '', risk: false }
}

function stateOf(k) {
	if (!k.enabled) {
		return 'off'
	}
	if (k.expired) {
		return 'expired'
	}
	return k.effectiveScopes.length ? 'on' : 'off'
}

function stateLabel(k) {
	return { off: 'Gesperrt', expired: 'Abgelaufen', on: 'Aktiv' }[stateOf(k)]
}

function fmtDay(ts) {
	return new Date(ts * 1000).toLocaleDateString('de-DE', { day: 'numeric', month: 'long', year: 'numeric' })
}

const actionLabel = (a) => ACTIONS[a] || a

const exampleCurl = computed(() => `curl -X POST ${apiBase}/posts \\
  -H "Authorization: Bearer tgpa_…" -H "Content-Type: application/json" \\
  -d '{"channelId": ${data.value?.channels[0]?.id ?? 1}, "content": "Hallo aus dem Agenten", "status": "draft"}'`)

// ---------- Formular ----------

const editOpen = ref(false)
const saving = ref(false)
const form = reactive({ id: null, name: '', scopes: [], channelIds: [], expiresAt: '', ipAllow: '', rateLimit: '30', dailyLimit: '50', mediaFolder: '' })

const today = new Date().toISOString().slice(0, 10)
const maxDate = computed(() => data.value?.maxDays ? isoIn(data.value.maxDays) : '')
const writes = computed(() => form.scopes.some(s => s !== 'read'))
const hasRisk = computed(() => form.scopes.some(s => scopeInfo(s).risk))

function isoIn(days) {
	return new Date(Date.now() + days * 86400000).toISOString().slice(0, 10)
}

function openNew() {
	Object.assign(form, {
		id: null,
		name: '',
		scopes: presets[2].scopes.filter(s => scopeInfo(s).allowed),
		channelIds: (data.value?.channels || []).filter(c => c.canWrite).map(c => c.id).slice(0, 1),
		expiresAt: isoIn(data.value?.defaultDays || 90),
		ipAllow: '',
		rateLimit: '30',
		dailyLimit: '50',
		mediaFolder: '',
	})
	editOpen.value = true
}

function openEdit(k) {
	Object.assign(form, {
		id: k.id,
		name: k.name,
		scopes: [...k.scopes],
		channelIds: [...k.channelIds],
		expiresAt: k.expiresAt ? new Date(k.expiresAt * 1000).toISOString().slice(0, 10) : '',
		ipAllow: k.ipAllow.join('\n'),
		rateLimit: String(k.rateLimit),
		dailyLimit: String(k.dailyLimit),
		mediaFolder: k.mediaFolder,
	})
	editOpen.value = true
}

function toggleScope(id, on) {
	form.scopes = on ? [...new Set([...form.scopes, id])] : form.scopes.filter(s => s !== id)
	if (writes.value) {
		const writable = new Set((data.value?.channels || []).filter(c => c.canWrite).map(c => c.id))
		form.channelIds = form.channelIds.filter(c => writable.has(c))
	}
}

function toggleChannel(id, on) {
	form.channelIds = on ? [...new Set([...form.channelIds, id])] : form.channelIds.filter(c => c !== id)
}

function presetAllowed(p) {
	return p.scopes.every(s => data.value?.scopes.find(x => x.id === s)?.allowed)
}

function presetActive(p) {
	return p.scopes.length === form.scopes.length && p.scopes.every(s => form.scopes.includes(s))
}

function applyPreset(p) {
	form.scopes = [...p.scopes]
	toggleScope('read', true)
}

const editButtons = computed(() => [
	{ label: 'Abbrechen', callback: () => { editOpen.value = false } },
	{ label: form.id ? 'Speichern' : 'Anlegen', type: 'submit', variant: 'primary', disabled: saving.value || !form.name.trim() || !form.scopes.length || !form.channelIds.length },
])

async function withPassword(fn) {
	try {
		await confirmPassword()
	} catch {
		return null
	}
	return fn()
}

async function save() {
	saving.value = true
	const payload = {
		name: form.name,
		scopes: form.scopes,
		channelIds: form.channelIds,
		expiresAt: form.expiresAt,
		ipAllow: form.ipAllow,
		rateLimit: Number(form.rateLimit),
		dailyLimit: Number(form.dailyLimit),
		mediaFolder: form.mediaFolder,
	}
	try {
		const result = await withPassword(() => form.id ? api.updateAgent(form.id, payload) : api.createAgent(payload))
		if (result === null) {
			return
		}
		editOpen.value = false
		if (result.token) {
			token.value = result.token
			tokenOpen.value = true
		} else {
			showSuccess('Gespeichert')
		}
		await load()
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		saving.value = false
	}
}

// ---------- Schlüssel ----------

const token = ref('')
const tokenOpen = ref(false)
const tokenButtons = [{ label: 'Ich habe den Schlüssel gespeichert', variant: 'primary', callback: () => { token.value = '' } }]

async function copy(text) {
	try {
		await navigator.clipboard.writeText(text)
		showSuccess('Kopiert')
	} catch {
		showError('Kopieren ging nicht – bitte von Hand markieren und kopieren.')
	}
}

async function regenerate(k) {
	if (!window.confirm(`Neuen Schlüssel für „${k.name}“ erzeugen? Der bisherige gilt sofort nicht mehr.`)) {
		return
	}
	try {
		const result = await withPassword(() => api.regenerateAgent(k.id))
		if (result) {
			token.value = result.token
			tokenOpen.value = true
			await load()
		}
	} catch (e) {
		showError(errorMessage(e))
	}
}

async function disable(k) {
	try {
		await api.disableAgent(k.id)
		showSuccess(`„${k.name}“ ist gesperrt`)
		await load()
	} catch (e) {
		showError(errorMessage(e))
	}
}

async function enable(k) {
	try {
		const result = await withPassword(() => api.updateAgent(k.id, { enabled: true }))
		if (result) {
			await load()
		}
	} catch (e) {
		showError(errorMessage(e))
	}
}

async function remove(k) {
	if (!window.confirm(`Agent „${k.name}“ löschen? Sein Schlüssel gilt sofort nicht mehr. Posts, die er angelegt hat, bleiben.`)) {
		return
	}
	try {
		await api.deleteAgent(k.id)
		await load()
	} catch (e) {
		showError(errorMessage(e))
	}
}

// ---------- Protokoll ----------

const logOpen = ref(false)
const logKey = ref(null)
const logEntries = ref([])
const logLoading = ref(false)

async function showLog(k) {
	logKey.value = k
	logEntries.value = []
	logOpen.value = true
	logLoading.value = true
	try {
		logEntries.value = await api.agentLog(k.id)
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		logLoading.value = false
	}
}

function openPost(id) {
	logOpen.value = false
	go('edit', id)
}
</script>

<style scoped>
.agents__intro {
	max-width: 75ch;
	margin: -8px 0 24px 40px;
	line-height: 1.5;
}
.agents__loading {
	display: flex;
	justify-content: center;
	padding: 48px;
}
.agents__list {
	margin: 0;
	padding: 0;
	list-style: none;
	background: var(--tp-surface-raised);
	border: 1px solid var(--tp-line);
	border-radius: var(--tp-radius);
	box-shadow: var(--tp-shadow);
	overflow: hidden;
}
.agent {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: space-between;
	gap: 12px;
	padding: 12px 16px;
}
.agent + .agent {
	border-top: 1px solid var(--tp-line);
}
.agent--off .agent__name {
	color: var(--color-text-maxcontrast);
}
.agent__main {
	display: flex;
	flex-direction: column;
	gap: 4px;
	min-width: 0;
	flex: 1 1 420px;
}
.agent__head {
	display: flex;
	align-items: center;
	gap: 8px;
}
.agent__name {
	font-size: 1.05em;
}
.agent__state {
	padding: 0 8px;
	border-radius: var(--border-radius-pill, 999px);
	font-size: 0.85em;
	border: 1px solid var(--color-border-dark);
	color: var(--color-text-maxcontrast);
}
.agent__state--on {
	border-color: transparent;
	background: var(--color-success);
	color: var(--color-success-text, #fff);
}
.agent__state--expired {
	border-color: transparent;
	border: 1px solid var(--color-warning);
	background: transparent;
	color: var(--color-main-text);
}
.agent__scopes {
	display: flex;
	flex-wrap: wrap;
	gap: 4px;
}
.agent__scope {
	padding: 0 8px;
	border-radius: var(--border-radius-pill, 999px);
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
	font-size: 0.85em;
}
.agent__scope--risk {
	border: 1px solid var(--color-warning);
	background: transparent;
	color: var(--color-main-text);
}
.agent__scope--blocked {
	text-decoration: line-through;
	opacity: 0.6;
}
.agent__meta code,
.agents__connect code,
.log code {
	font-size: 0.9em;
}
.agent__actions {
	display: flex;
	align-items: center;
	gap: 4px;
}
.agents__connect {
	margin-top: 36px;
	max-width: 80ch;
}
.agents__connect h3 {
	margin: 0 0 6px;
	font-size: 1.1em;
}
.agents__connect p {
	line-height: 1.5;
}
.agents__facts {
	display: grid;
	grid-template-columns: max-content 1fr;
	gap: 4px 16px;
	margin: 12px 0;
}
.agents__facts dt {
	font-weight: bold;
}
.agents__facts dd {
	margin: 0;
	overflow-wrap: anywhere;
}
.agents__example {
	margin: 8px 0;
	padding: 10px 12px;
	border-radius: var(--border-radius-large, 10px);
	background: var(--color-background-dark);
	font-size: 0.85em;
	white-space: pre-wrap;
	overflow-wrap: anywhere;
}
.agents__rules {
	margin: 12px 0 0;
	padding-left: 20px;
	line-height: 1.5;
}
.agents__rules li {
	list-style: disc;
	margin-bottom: 4px;
}
.form {
	display: flex;
	flex-direction: column;
	gap: 14px;
	padding-bottom: 8px;
}
.form__group {
	display: flex;
	flex-direction: column;
	gap: 2px;
	margin: 0;
	padding: 0;
	border: none;
}
.form__group legend {
	margin-bottom: 6px;
	font-weight: bold;
}
.form__presets {
	display: flex;
	flex-wrap: wrap;
	gap: 6px;
	margin-bottom: 8px;
}
.form__scope .form__help {
	margin: -4px 0 4px 40px;
	font-size: 0.9em;
	line-height: 1.4;
}
.form__risk {
	margin-left: 6px;
	padding: 0 6px;
	border-radius: var(--border-radius-pill, 999px);
	border: 1px solid var(--color-warning);
	background: transparent;
	color: var(--color-main-text);
	font-size: 0.8em;
}
.form__more {
	display: flex;
	flex-direction: column;
	gap: 10px;
}
.form__more summary {
	cursor: pointer;
	margin-bottom: 8px;
}
.form__row {
	display: flex;
	gap: 12px;
	margin-top: 10px;
}
.form__note {
	margin: 0;
	font-size: 0.9em;
}
.field {
	display: flex;
	flex-direction: column;
	gap: 4px;
}
.field input {
	max-width: 220px;
}
.token {
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding-bottom: 8px;
}
.token__box {
	display: flex;
	align-items: center;
	gap: 8px;
	padding: 10px 12px;
	border: 2px solid var(--color-primary-element);
	border-radius: var(--border-radius-large, 10px);
}
.token__value {
	flex: 1;
	font-size: 0.95em;
	overflow-wrap: anywhere;
	user-select: all;
}
.log {
	padding-bottom: 12px;
	overflow-x: auto;
}
.log__table {
	width: 100%;
	border-collapse: collapse;
	font-size: 0.92em;
}
.log__table th,
.log__table td {
	padding: 6px 8px;
	text-align: left;
	border-bottom: 1px solid var(--color-border);
	vertical-align: top;
}
.log__row--error td {
	color: var(--color-error-text, var(--color-error));
}
@media (max-width: 700px) {
	.agents__intro {
		margin-left: 0;
	}
	.form__row {
		flex-direction: column;
	}
}
</style>
