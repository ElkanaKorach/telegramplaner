<template>
	<NcAppSettingsDialog v-model:open="store.settingsOpen"
		name="Einstellungen"
		:show-navigation="true">
		<NcAppSettingsSection id="tp-location" name="Standort">
			<p class="tp-muted settings__intro">
				Gilt für deine Posts in Kanälen ohne eigenen Standort. Hat ein Kanal einen Standort, gilt dieser für das ganze Team.
				<template v-if="store.settings.usesDefaultLocation && store.settings.effectiveLocation">
					Ohne eigene Angabe gilt der Standard der Administration: {{ store.settings.effectiveLocation.name || 'ohne Namen' }}.
				</template>
			</p>
			<div class="settings__grid">
				<NcTextField v-model="loc.name" label="Ortsname (für dich)" />
				<NcTextField v-model="loc.latitude" label="Breitengrad" helper-text="z. B. 50.6047" inputmode="decimal" />
				<NcTextField v-model="loc.longitude" label="Längengrad" helper-text="z. B. 8.3828" inputmode="decimal" />
			</div>
			<div class="settings__row">
				<NcButton :disabled="locating" @click="useBrowserLocation">
					<template #icon>
						<NcLoadingIcon v-if="locating" :size="20" />
						<IconGps v-else :size="20" />
					</template>
					Aktuellen Standort verwenden
				</NcButton>
				<NcButton variant="primary" :disabled="saving" @click="saveLocation">
					Standort speichern
				</NcButton>
			</div>
			<p v-if="sun" class="settings__sun">
				<IconSunset :size="18" />
				Heute an diesem Ort: Aufgang {{ fmtTime(sun.sunrise, tz) }}, Untergang {{ fmtTime(sun.sunset, tz) }} Uhr
			</p>
			<p v-if="locationError" class="settings__error">
				{{ locationError }}
			</p>
		</NcAppSettingsSection>

		<NcAppSettingsSection id="tp-defaults" name="Vorgaben">
			<p class="tp-muted settings__intro">
				Gelten für neue Posts. Jeder Post kann eine eigene Zeitzone haben.
			</p>
			<div class="settings__stack">
				<label class="settings__label" for="tp-tz">Zeitzone</label>
				<NcTimezonePicker id="tp-tz" v-model="timezoneValue" />
				<NcSelect v-model="defaultChannel"
					:options="channelOptions"
					input-label="Standardkanal"
					placeholder="Erster Kanal in der Liste"
					aria-label-combobox="Standardkanal wählen" />
				<div>
					<NcButton variant="primary" :disabled="saving" @click="saveDefaults">
						Vorgaben speichern
					</NcButton>
				</div>
			</div>
		</NcAppSettingsSection>

		<NcAppSettingsSection id="tp-telegram" name="Telegram-Benachrichtigungen">
			<p class="tp-muted settings__intro">
				Verbinde dein Telegram-Konto mit dem Bot eines Kanals. Dann bekommst du Hinweise zu Freigaben, Kommentaren und
				Problemen zusätzlich als Telegram-Nachricht und kannst Posts direkt dort per Knopf freigeben oder ablehnen.
			</p>
			<div v-if="tgLoading && !bots" class="settings__loading">
				<NcLoadingIcon :size="24" />
			</div>
			<p v-else-if="bots && !bots.length" class="tp-muted">
				Noch kein Kanal mit Bot vorhanden.
			</p>
			<ul v-else-if="bots" class="settings__bots">
				<li v-for="b in bots" :key="b.botId" class="bot">
					<div class="bot__info">
						<strong>@{{ b.username }}</strong>
						<span class="tp-muted">{{ botChannels(b) }}</span>
						<span v-if="b.linked" class="bot__linked">
							<IconCheck :size="16" /> Verbunden{{ b.telegramName ? ` mit ${b.telegramName}` : '' }}
						</span>
					</div>
					<NcButton v-if="b.linked" variant="tertiary" @click="unlink(b)">
						Trennen
					</NcButton>
					<NcButton v-else :disabled="linking === b.botId" @click="link(b)">
						<template #icon>
							<NcLoadingIcon v-if="linking === b.botId" :size="20" />
							<IconOpen v-else :size="20" />
						</template>
						Telegram verbinden
					</NcButton>
				</li>
			</ul>
			<NcNoteCard v-if="pendingLink" type="info" heading="Fast geschafft">
				<p>
					In Telegram hat sich der Bot geöffnet. Tippe dort auf <strong>Starten</strong>. Falls sich nichts geöffnet hat:
					<a :href="pendingLink.url" target="_blank" rel="noopener noreferrer" class="settings__link">Link öffnen</a>
					(gilt eine Stunde).
				</p>
				<NcButton @click="loadTelegram">
					Ist erledigt – Status prüfen
				</NcButton>
			</NcNoteCard>
			<p class="tp-muted settings__note">
				Die Antwort von Telegram kommt beim nächsten Cron-Lauf an, also nach höchstens einer bis fünf Minuten.
			</p>
		</NcAppSettingsSection>

		<NcAppSettingsSection id="tp-report" name="Wochenbericht">
			<p class="tp-muted settings__intro">
				Einmal in der Woche eine kurze Zusammenfassung deiner Kanäle: neue Abonnenten, gesendete Posts, Reaktionen,
				der beliebteste Post und was schiefging.
			</p>
			<div class="settings__grid">
				<label class="settings__field">
					<span class="settings__label">Zustellen</span>
					<select v-model="report.mode">
						<option value="off">Nicht senden</option>
						<option value="telegram">Per Telegram</option>
						<option value="nextcloud">Als Nextcloud-Benachrichtigung</option>
						<option value="both">Beides</option>
					</select>
				</label>
				<label class="settings__field">
					<span class="settings__label">Am</span>
					<select v-model.number="report.weekday" :disabled="report.mode === 'off'">
						<option v-for="(d, i) in weekdayNames" :key="i" :value="i + 1">{{ d }}</option>
					</select>
				</label>
				<label class="settings__field">
					<span class="settings__label">Ab</span>
					<select v-model.number="report.hour" :disabled="report.mode === 'off'">
						<option v-for="h in 24" :key="h" :value="h - 1">{{ String(h - 1).padStart(2, '0') }}:00 Uhr</option>
					</select>
				</label>
			</div>
			<p v-if="report.mode === 'telegram' && bots && !bots.some(b => b.linked)" class="settings__error">
				Für Telegram bitte oben dein Konto mit einem Bot verbinden – sonst kommt der Bericht als Nextcloud-Benachrichtigung.
			</p>
			<div class="settings__row">
				<NcButton variant="primary" :disabled="reportSaving" @click="saveReport">
					Speichern
				</NcButton>
				<NcButton :disabled="reportSaving" @click="sendReportNow">
					Jetzt einen Bericht senden
				</NcButton>
			</div>
		</NcAppSettingsSection>

		<NcAppSettingsSection id="tp-places" name="Orte">
			<p class="tp-muted settings__intro">
				Für Platzhalter wie <code>{sonnenuntergang:Jerusalem}</code> in einem Post, z. B. für Mitglieder an verschiedenen Orten.
				Die Uhrzeit erscheint in der Ortszeit. Mitgeliefert sind u. a. {{ builtinSample }}.
			</p>
			<ul v-if="ownPlaces.length" class="settings__places">
				<li v-for="pl in ownPlaces" :key="pl.id">
					<span class="settings__place">
						<strong>{{ pl.name }}</strong>
						<span class="tp-muted">{{ pl.latitude.toFixed(3) }}, {{ pl.longitude.toFixed(3) }}, {{ pl.timezone }}{{ pl.scope === 'all' ? ', für alle' : '' }}</span>
					</span>
					<NcButton v-if="pl.scope === 'mine' || IS_ADMIN"
						variant="tertiary"
						:aria-label="`${pl.name} löschen`"
						@click="removePlace(pl)">
						<template #icon>
							<IconDelete :size="18" />
						</template>
					</NcButton>
				</li>
			</ul>
			<div class="settings__grid">
				<NcTextField v-model="place.name" label="Name" helper-text="z. B. Haifa-Karmel" />
				<NcTextField v-model="place.latitude" label="Breitengrad" inputmode="decimal" />
				<NcTextField v-model="place.longitude" label="Längengrad" inputmode="decimal" />
			</div>
			<div class="settings__stack settings__stack--place">
				<label class="settings__label" for="tp-place-tz">Zeitzone des Ortes</label>
				<NcTimezonePicker id="tp-place-tz" v-model="place.timezone" />
				<NcCheckboxRadioSwitch v-if="IS_ADMIN" v-model="place.forAll" type="switch">
					Für alle Benutzer anlegen
				</NcCheckboxRadioSwitch>
				<div>
					<NcButton :disabled="placeSaving || !place.name.trim()" @click="addPlace">
						Ort hinzufügen
					</NcButton>
				</div>
			</div>
		</NcAppSettingsSection>

		<NcAppSettingsSection id="tp-moon" name="Mondphasen">
			<ul class="settings__moon">
				<li v-for="p in moonOrder" :key="p">
					<MoonIcon :phase="p" :size="18" />
					<span>{{ MOON_LABELS[p] }}</span>
					<span class="tp-tabular tp-muted">{{ fmtDateTime(store.settings.moon[p], tz) }}</span>
				</li>
			</ul>
			<p class="tp-muted">
				Astronomisch berechnete Zeitpunkte (Konjunktion bzw. Phasenwinkel), auf die Minute genau.
			</p>
		</NcAppSettingsSection>

		<NcAppSettingsSection id="tp-cron" name="Versand">
			<NcNoteCard :type="store.settings.cron.ok ? 'success' : 'warning'">
				{{ store.settings.cron.message }}
				<template v-if="store.settings.cron.lastRun">
					Letzter Lauf: {{ fmtDateTime(store.settings.cron.lastRun, tz) }}.
				</template>
			</NcNoteCard>
			<p class="tp-muted">
				Posts gehen beim nächsten Cron-Lauf nach dem geplanten Zeitpunkt raus, üblicherweise innerhalb von fünf Minuten.
				Wer es minutengenau braucht, lässt zusätzlich jede Minute <code>occ telegramplaner:dispatch</code> laufen.
			</p>
		</NcAppSettingsSection>
	</NcAppSettingsDialog>
</template>

<script setup>
import { computed, reactive, ref, watch } from 'vue'
import NcAppSettingsDialog from '@nextcloud/vue/components/NcAppSettingsDialog'
import NcAppSettingsSection from '@nextcloud/vue/components/NcAppSettingsSection'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcTimezonePicker from '@nextcloud/vue/components/NcTimezonePicker'
import { showError, showSuccess } from '@nextcloud/dialogs'
import IconCheck from 'vue-material-design-icons/Check.vue'
import IconDelete from 'vue-material-design-icons/Delete.vue'
import IconGps from 'vue-material-design-icons/CrosshairsGps.vue'
import IconOpen from 'vue-material-design-icons/OpenInNew.vue'
import IconSunset from 'vue-material-design-icons/WeatherSunsetDown.vue'

import MoonIcon from './MoonIcon.vue'
import { api, errorMessage } from '../api.js'
import { IS_ADMIN, store } from '../store.js'
import { debounce, fmtDateTime, fmtTime, MOON_LABELS } from '../utils.js'

const loc = reactive({ name: '', latitude: '', longitude: '' })
const timezoneValue = ref(store.settings.timezone)
const sun = ref(store.settings.sun)
const saving = ref(false)
const locating = ref(false)
const locationError = ref('')

const tz = computed(() => store.settings.timezone)

const moonOrder = computed(() => ['new', 'first', 'full', 'last']
	.slice()
	.sort((a, b) => store.settings.moon[a] - store.settings.moon[b]))

const channelOptions = computed(() => store.channels.map(c => ({ id: c.id, label: c.name })))
const defaultChannel = ref(null)

function sync() {
	const own = store.settings.location
	loc.name = own.name || ''
	loc.latitude = own.latitude ?? ''
	loc.longitude = own.longitude ?? ''
	timezoneValue.value = store.settings.timezone
	sun.value = store.settings.sun
	defaultChannel.value = channelOptions.value.find(o => o.id === store.settings.defaultChannelId) || null
}

watch(() => store.settingsOpen, (open) => {
	if (open) {
		sync()
		loadTelegram()
		loadPlaces()
		loadReport()
	}
}, { immediate: true })

// ---- Telegram ----------------------------------------------------------------

const bots = ref(null)
const tgLoading = ref(false)
const linking = ref(null)
const pendingLink = ref(null)

function botChannels(bot) {
	const names = [...new Set(bot.channels)]
	return names.length > 3 ? `${names.slice(0, 3).join(', ')} und ${names.length - 3} weitere` : names.join(', ')
}

async function loadTelegram() {
	tgLoading.value = true
	try {
		bots.value = await api.telegram()
		if (pendingLink.value && bots.value.some(b => b.botId === pendingLink.value.botId && b.linked)) {
			pendingLink.value = null
			showSuccess('Telegram ist verbunden')
		}
	} catch {
		bots.value = []
	} finally {
		tgLoading.value = false
	}
}

async function link(bot) {
	linking.value = bot.botId
	const win = window.open('', '_blank')
	try {
		const result = await api.telegramLink(bot.botId)
		pendingLink.value = { ...result, botId: bot.botId }
		if (win) {
			win.location.href = result.url
		}
	} catch (e) {
		if (win) {
			win.close()
		}
		showError(errorMessage(e))
	} finally {
		linking.value = null
	}
}

async function unlink(bot) {
	if (!window.confirm(`Verbindung mit @${bot.username} trennen? Du bekommst dann keine Telegram-Nachrichten mehr über diesen Bot.`)) {
		return
	}
	try {
		bots.value = await api.telegramUnlink(bot.botId)
		showSuccess('Verbindung getrennt')
	} catch (e) {
		showError(errorMessage(e))
	}
}

// ---- Wochenbericht ------------------------------------------------------------------

const weekdayNames = ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag']
const report = reactive({ mode: 'off', weekday: 7, hour: 18 })
const reportSaving = ref(false)

async function loadReport() {
	try {
		Object.assign(report, await api.report())
	} catch {
		// nicht kritisch
	}
}

async function saveReport() {
	reportSaving.value = true
	try {
		Object.assign(report, await api.saveReport({ ...report }))
		showSuccess(report.mode === 'off' ? 'Wochenbericht ausgeschaltet' : 'Wochenbericht eingerichtet')
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		reportSaving.value = false
	}
}

async function sendReportNow() {
	reportSaving.value = true
	try {
		await api.saveReport({ ...report })
		await api.sendReport()
		showSuccess('Bericht gesendet')
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		reportSaving.value = false
	}
}

// ---- Orte -------------------------------------------------------------------------

const places = ref([])
const place = reactive({ name: '', latitude: '', longitude: '', timezone: store.settings.timezone || 'Europe/Berlin', forAll: false })
const placeSaving = ref(false)
const ownPlaces = computed(() => places.value.filter(pl => pl.scope !== 'builtin'))
const builtinSample = computed(() => {
	const names = places.value.filter(pl => pl.scope === 'builtin').map(pl => pl.name)
	return names.length ? names.slice(0, 8).join(', ') + (names.length > 8 ? ` und ${names.length - 8} weitere` : '') : 'Berlin und Jerusalem'
})

async function loadPlaces() {
	try {
		places.value = await api.places()
	} catch {
		places.value = []
	}
}

async function addPlace() {
	placeSaving.value = true
	try {
		await api.savePlace({ ...place, latitude: String(place.latitude).replace(',', '.'), longitude: String(place.longitude).replace(',', '.') })
		showSuccess(`Ort „${place.name.trim()}“ gespeichert`)
		Object.assign(place, { name: '', latitude: '', longitude: '', forAll: false })
		await loadPlaces()
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		placeSaving.value = false
	}
}

async function removePlace(pl) {
	if (!window.confirm(`Ort „${pl.name}“ löschen? Posts mit {sonnenuntergang:${pl.name}} zeigen danach eine Lücke.`)) {
		return
	}
	try {
		await api.deletePlace(pl.id)
		await loadPlaces()
	} catch (e) {
		showError(errorMessage(e))
	}
}

const updateSun = debounce(async () => {
	locationError.value = ''
	if (loc.latitude === '' || loc.longitude === '') {
		return
	}
	try {
		sun.value = await api.sunPreview(String(loc.latitude).replace(',', '.'), String(loc.longitude).replace(',', '.'))
	} catch (e) {
		locationError.value = errorMessage(e)
		sun.value = null
	}
}, 400)
watch(() => [loc.latitude, loc.longitude], updateSun)

function useBrowserLocation() {
	if (!navigator.geolocation) {
		locationError.value = 'Dieser Browser kann den Standort nicht ermitteln.'
		return
	}
	locating.value = true
	navigator.geolocation.getCurrentPosition((pos) => {
		loc.latitude = pos.coords.latitude.toFixed(4)
		loc.longitude = pos.coords.longitude.toFixed(4)
		locating.value = false
	}, (err) => {
		locationError.value = err.code === 1
			? 'Der Zugriff auf den Standort wurde verweigert.'
			: 'Der Standort konnte nicht ermittelt werden.'
		locating.value = false
	}, { timeout: 15000 })
}

async function persist(data, message) {
	saving.value = true
	try {
		store.settings = await api.saveSettings(data)
		sync()
		showSuccess(message)
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		saving.value = false
	}
}

function saveLocation() {
	persist({
		location: {
			name: loc.name,
			latitude: String(loc.latitude).replace(',', '.'),
			longitude: String(loc.longitude).replace(',', '.'),
		},
	}, 'Standort gespeichert')
}

function saveDefaults() {
	persist({
		timezone: timezoneValue.value,
		defaultChannelId: defaultChannel.value ? defaultChannel.value.id : null,
	}, 'Vorgaben gespeichert')
}
</script>

<style scoped>
.settings__intro {
	margin: 0 0 12px;
	max-width: 62ch;
}
.settings__grid {
	display: grid;
	grid-template-columns: 2fr 1fr 1fr;
	gap: 12px;
}
.settings__row {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	margin-top: 12px;
}
.settings__stack {
	display: flex;
	flex-direction: column;
	gap: 12px;
	max-width: 420px;
}
.settings__label {
	font-weight: 600;
	margin-bottom: -6px;
}
.settings__sun {
	display: flex;
	align-items: center;
	gap: 6px;
	margin-top: 12px;
	color: var(--tp-dusk);
}
.settings__error {
	margin-top: 8px;
	color: var(--color-error-text, var(--color-error));
}
.settings__moon {
	margin: 0 0 8px;
	padding: 0;
	list-style: none;
}
.settings__moon li {
	display: grid;
	grid-template-columns: 24px 1fr auto;
	align-items: center;
	gap: 8px;
	padding: 6px 0;
	border-bottom: 1px solid var(--color-border);
}
.settings__loading {
	display: flex;
	padding: 8px 0;
}
.settings__bots,
.settings__places {
	margin: 0 0 12px;
	padding: 0;
	list-style: none;
}
.bot,
.settings__places li {
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 12px;
	padding: 8px 0;
	border-bottom: 1px solid var(--color-border);
}
.bot__info {
	display: flex;
	flex-direction: column;
	gap: 2px;
	min-width: 0;
}
.bot__linked {
	display: inline-flex;
	align-items: center;
	gap: 4px;
	color: var(--color-success-text, var(--color-success));
}
.settings__place {
	display: flex;
	flex-wrap: wrap;
	gap: 2px 8px;
}
.settings__link {
	color: var(--color-primary-element);
	text-decoration: underline;
}
.settings__note {
	margin-top: 8px;
	font-size: 0.9em;
}
.settings__stack--place {
	margin-top: 12px;
}
code {
	padding: 0 4px;
	border-radius: 4px;
	background: var(--color-background-dark);
}
@media (max-width: 600px) {
	.settings__grid {
		grid-template-columns: 1fr;
	}
}
.settings__field {
	display: flex;
	flex-direction: column;
	gap: 4px;
}
.settings__field select {
	margin: 0;
}
</style>
