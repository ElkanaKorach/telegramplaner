<template>
	<div class="tp-page cal">
		<header class="tp-page__header">
			<div class="tp-page__heading">
				<h2 class="tp-page__title">
					Biblischer Kalender
				</h2>
				<p class="tp-page__subtitle">
					Neumond-Sichtung, Zählung bis Schawuot und Wochenabschnitt – je Kanal.
				</p>
			</div>
			<NcSelect v-if="store.channels.length > 1"
				v-model="channelOption"
				class="cal__channel"
				:options="channelOptions"
				:clearable="false"
				input-label="Kanal"
				label-outside
				aria-label-combobox="Kanal" />
		</header>

		<div v-if="store.channels.length === 0" class="tp-card tp-card--pad">
			<NcEmptyContent name="Noch kein Kanal" description="Lege zuerst unter „Kanäle“ einen Kanal an.">
				<template #icon>
					<IconMoon />
				</template>
			</NcEmptyContent>
		</div>

		<NcNoteCard v-if="error" type="error">
			{{ error }}
		</NcNoteCard>
		<div v-if="loading && !data" class="cal__loading">
			<NcLoadingIcon :size="40" />
		</div>

		<template v-if="data">
			<!-- ======================= Neumond-Sichtung ======================= -->
			<section class="tp-section">
				<h3 class="tp-section__title">
					<IconMoon :size="20" class="cal__icon" />
					Neumond-Sichtung
					<span v-if="sg.settings.enabled" class="tp-chip tp-chip--success">eingeschaltet</span>
					<span v-else class="tp-chip">aus</span>
				</h3>
				<div class="tp-card cal__card">
					<NcNoteCard v-if="!sg.hasLocation" type="warning">
						Für Prognose und Sichtung braucht der Kanal einen Standort (Kanal bearbeiten oder persönliche Einstellungen).
					</NcNoteCard>

					<!-- aktueller Monat -->
					<div v-if="cur" class="moon">
						<div class="moon__state">
							<MoonIcon :phase="cur.status === 'seen' ? 'crescent' : 'new'" :size="44" />
							<div>
								<div class="moon__headline">
									{{ headline }}
								</div>
								<div class="tp-muted">
									Neumond am {{ fmtTs(cur.conjunction) }} · Prognose erste Sichel: {{ fmtIso(cur.predicted) }}
								</div>
								<div v-if="cur.status === 'seen'" class="moon__meta">
									Bestätigt von {{ cur.confirmedBy || '–' }}<template v-if="cur.confirmedAt">, {{ fmtTs(cur.confirmedAt, true) }}</template>
								</div>
							</div>
						</div>

						<div v-if="cur.status === 'seen' && sg.mayConfirm" class="moon__actions">
							<label class="field field--inline">
								<span>Monat</span>
								<select :value="cur.monthNo ?? ''" @change="setMonth($event.target.value)">
									<option value="">
										ohne Zählung
									</option>
									<option v-for="m in 13" :key="m" :value="m">
										{{ m }}. Monat
									</option>
								</select>
							</label>
							<NcButton variant="tertiary" :disabled="busy" @click="resetSighting">
								Bestätigung zurücknehmen
							</NcButton>
						</div>
						<div v-else-if="sg.mayConfirm" class="moon__actions">
							<label class="field field--inline">
								<span>Abend</span>
								<select v-model="confirmDate">
									<option v-for="d in cur.choices" :key="d" :value="d">
										{{ fmtIso(d) }}
									</option>
								</select>
							</label>
							<NcButton variant="primary" :disabled="busy" @click="confirmSighting">
								<template #icon>
									<IconCheck :size="20" />
								</template>
								Sichel gesehen
							</NcButton>
							<NcButton :disabled="busy" @click="declineSighting">
								Nicht gesehen
							</NcButton>
						</div>
					</div>
					<p v-else-if="sg.hasLocation" class="tp-muted">
						Noch kein Neumond erfasst.
					</p>

					<p v-if="sg.next" class="tp-muted cal__small">
						Nächster Neumond: {{ fmtTs(sg.next.conjunction) }} – erste Sichel voraussichtlich am {{ fmtIso(sg.next.date) }}
						({{ sg.next.label }}).
					</p>

					<!-- Posts nach der Sichtung -->
					<div class="cal__sub">
						<h4>Posts nach bestätigter Sichtung</h4>
						<ul v-if="sg.posts.length" class="cal__posts">
							<li v-for="p in sg.posts" :key="p.id">
								<a :href="postUrl(p.id)" @click.prevent="go('edit', p.id)">{{ p.title }}</a>
								<span class="tp-muted">{{ p.summary }}</span>
								<span v-if="!p.enabled" class="tp-chip">pausiert</span>
								<span v-else-if="p.nextRun" class="tp-chip tp-chip--primary">{{ fmtTs(p.nextRun, true) }}</span>
								<span v-else class="tp-chip tp-chip--plain">wartet</span>
							</li>
						</ul>
						<p v-else class="tp-muted cal__small">
							Noch keiner. Ein solcher Post wartet, bis die Sichel bestätigt ist, und geht dann sofort oder zu einer
							gewählten Zeit raus.
						</p>
						<NcButton variant="secondary" @click="newSightingPost">
							<template #icon>
								<IconPlus :size="20" />
							</template>
							Post „Neuer Monat“ anlegen
						</NcButton>
					</div>

					<!-- Einstellungen -->
					<details class="cal__settings" :open="!sg.settings.enabled && data.canEdit">
						<summary>So wird gefragt</summary>
						<p class="tp-muted cal__small">
							Am Abend der Prognose fragt der Bot per Telegram mit zwei Knöpfen: „Ja, gesehen“ oder „Nein“. Bei „Ja“ gehen
							die Posts nach der Sichtung raus, bei „Nein“ fragt er am nächsten Abend wieder. Wer Telegram nicht verbunden
							hat, bekommt eine Nextcloud-Benachrichtigung und bestätigt hier.
						</p>
						<NcCheckboxRadioSwitch v-model="sgForm.enabled" type="switch" :disabled="!data.canEdit">
							Neumond-Sichtung für diesen Kanal bestätigen lassen
						</NcCheckboxRadioSwitch>
						<div class="cal__grid">
							<label class="field">
								<span>Fragen nach Sonnenuntergang</span>
								<select v-model.number="sgForm.askMinutes" :disabled="!data.canEdit">
									<option v-for="m in [0, 15, 30, 45, 60, 90, 120]" :key="m" :value="m">
										{{ m === 0 ? 'bei Sonnenuntergang' : `${m} Minuten danach` }}
									</option>
								</select>
							</label>
							<label class="field">
								<span>Höchstens fragen an</span>
								<select v-model.number="sgForm.maxEvenings" :disabled="!data.canEdit">
									<option :value="1">
										1 Abend
									</option>
									<option :value="2">
										2 Abenden
									</option>
									<option :value="3">
										3 Abenden
									</option>
								</select>
							</label>
						</div>
						<NcSelect v-if="data.canEdit && memberOptions.length > 1"
							v-model="sgConfirmers"
							:options="memberOptions"
							multiple
							input-label="Wer wird gefragt?"
							placeholder="Eigentümer und alle mit dem Recht „Freigeben“"
							aria-label-combobox="Wer wird gefragt" />
						<p class="tp-muted cal__small">
							Gefragt werden:
							<template v-for="(c, i) in sg.confirmers" :key="c.id">
								{{ i ? ', ' : '' }}{{ c.name }} ({{ c.telegram ? 'Telegram' : 'nur Nextcloud' }})
							</template>
						</p>
						<NcButton v-if="data.canEdit"
							variant="primary"
							:disabled="busy || !sgDirty"
							@click="saveSighting">
							Speichern
						</NcButton>
					</details>

					<!-- Verlauf -->
					<details v-if="sg.history.length > 1" class="cal__settings">
						<summary>Bisherige Monate</summary>
						<table class="cal__table">
							<thead>
								<tr>
									<th>Neumond</th>
									<th>Prognose</th>
									<th>Gesehen</th>
									<th>Monat</th>
								</tr>
							</thead>
							<tbody>
								<tr v-for="h in sg.history" :key="h.id">
									<td>{{ fmtTs(h.conjunction) }}</td>
									<td>{{ fmtIso(h.predicted) }}</td>
									<td>{{ h.seenDay ? fmtIso(h.seenDay) : statusLabel(h.status) }}</td>
									<td>{{ h.monthNo ? `${h.monthNo}.` : '–' }}</td>
								</tr>
							</tbody>
						</table>
					</details>
				</div>
			</section>

			<!-- ======================= Zählung bis Schawuot ======================= -->
			<section class="tp-section">
				<h3 class="tp-section__title">
					<IconCounter :size="20" class="cal__icon" />
					Zählung bis Schawuot
				</h3>
				<div class="tp-card cal__card">
					<p class="tp-muted cal__small">
						Fünfzig Tage, jeden Tag gezählt. Trage den Tag der ersten Zählung ein, dann zählen <code>{omer}</code>,
						<code>{omer_tag}</code>, <code>{omer_wochen}</code> und <code>{omer_rest}</code> in allen Posts dieses Kanals.
					</p>
					<div class="cal__row">
						<label class="field">
							<span>Erste Zählung (Tag 1)</span>
							<input v-model="omerStart" type="date" :disabled="!data.canEdit">
						</label>
						<NcButton v-if="data.canEdit" :disabled="busy || omerStart === (data.omer.start || '')" @click="saveOmer">
							Speichern
						</NcButton>
					</div>
					<p v-if="data.omer.start" class="cal__omer">
						Tag 1 am {{ fmtIso(data.omer.start) }}, Tag 50 (Schawuot) am {{ fmtIso(data.omer.end) }}.
						<template v-if="data.omer.today">
							<br><strong>{{ data.omer.today }}</strong>
						</template>
					</p>
					<NcButton variant="secondary" :disabled="!omerStart" @click="newOmerPost">
						<template #icon>
							<IconPlus :size="20" />
						</template>
						Täglichen Post für die Zählung anlegen
					</NcButton>
				</div>
			</section>

			<!-- ======================= Parascha ======================= -->
			<section class="tp-section">
				<h3 class="tp-section__title">
					<IconBook :size="20" class="cal__icon" />
					Wochenabschnitt (Parascha)
				</h3>
				<div class="tp-card cal__card">
					<div class="tp-segmented" role="radiogroup" aria-label="Leseplan">
						<button v-for="m in planModes"
							:key="m.id"
							type="button"
							role="radio"
							class="tp-segmented__item"
							:class="{ 'tp-segmented__item--on': plan.mode === m.id }"
							:aria-checked="plan.mode === m.id ? 'true' : 'false'"
							:disabled="!data.canEdit"
							@click="plan.mode = m.id">
							{{ m.label }}
						</button>
					</div>
					<p class="tp-muted cal__small">
						{{ planModes.find(m => m.id === plan.mode).hint }}
					</p>

					<template v-if="plan.mode === 'custom'">
						<div class="cal__grid">
							<label class="field">
								<span>Bereschit wird gelesen am (Samstag)</span>
								<input v-model="plan.start" type="date" :disabled="!data.canEdit">
							</label>
							<NcCheckboxRadioSwitch v-model="plan.last" :disabled="!data.canEdit">
								„Wesot haBeracha“ als eigene Woche
							</NcCheckboxRadioSwitch>
						</div>
						<fieldset class="cal__pairs">
							<legend>Doppelabschnitte (zusammen in einer Woche)</legend>
							<NcCheckboxRadioSwitch v-for="p in data.parasha.pairs"
								:key="p.first"
								:model-value="plan.combine.includes(p.first)"
								:disabled="!data.canEdit"
								@update:model-value="togglePair(p.first, $event)">
								{{ p.label }}
							</NcCheckboxRadioSwitch>
						</fieldset>
						<label class="field">
							<span>Pausen – Sabbate ohne neuen Abschnitt (ein Datum je Zeile, z. B. Festtage)</span>
							<textarea v-model="pausesText"
								rows="3"
								placeholder="2027-04-24"
								:disabled="!data.canEdit" />
						</label>
					</template>

					<NcNoteCard v-if="planError" type="error">
						{{ planError }}
					</NcNoteCard>
					<ol v-if="planPreview.length" class="readings">
						<li v-for="r in planPreview" :key="r.date">
							<span class="readings__date tp-tabular">{{ fmtIso(r.date, true) }}</span>
							<span class="readings__name">{{ r.name }}</span>
							<span class="readings__hebrew" lang="he" dir="rtl">{{ r.hebrew }}</span>
							<span class="readings__range tp-muted">{{ r.range }}</span>
						</li>
					</ol>

					<div class="cal__row">
						<NcButton v-if="data.canEdit"
							variant="primary"
							:disabled="busy || !planDirty"
							@click="savePlan">
							Leseplan speichern
						</NcButton>
						<NcButton variant="secondary" @click="newParashaPost">
							<template #icon>
								<IconPlus :size="20" />
							</template>
							Wöchentlichen Post anlegen
						</NcButton>
					</div>
					<p class="tp-muted cal__small">
						Platzhalter: <code>{parascha}</code>, <code>{parascha_stellen}</code>, <code>{parascha_hebr}</code>,
						<code>{parascha_vers}</code>, <code>{parascha_datum}</code>, <code>{parascha_naechste}</code>. Sie gelten für den
						Sabbat am oder nach dem Sendetag.
					</p>
				</div>
			</section>
		</template>
	</div>
</template>

<script setup>
import { computed, reactive, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { generateUrl } from '@nextcloud/router'
import IconBook from 'vue-material-design-icons/BookOpenPageVariantOutline.vue'
import IconCheck from 'vue-material-design-icons/Check.vue'
import IconCounter from 'vue-material-design-icons/Counter.vue'
import IconMoon from 'vue-material-design-icons/MoonWaxingCrescent.vue'
import IconPlus from 'vue-material-design-icons/Plus.vue'
import MoonIcon from '../components/MoonIcon.vue'
import { api, errorMessage } from '../api.js'
import { channelById, go, newPostWith, reloadChannels, store, timezone } from '../store.js'
import { debounce } from '../utils.js'

const channelOptions = computed(() => store.channels.map(c => ({ id: c.id, label: c.name })))
const channelOption = ref(store.channels[0] ? { id: store.channels[0].id, label: store.channels[0].name } : null)
const channel = computed(() => channelById(channelOption.value?.id))
const data = ref(null)
const loading = ref(false)
const busy = ref(false)
const error = ref('')

const sg = computed(() => data.value.sighting)
const cur = computed(() => data.value?.sighting.current || null)

async function load() {
	const id = channelOption.value?.id
	if (!id) {
		return
	}
	loading.value = true
	error.value = ''
	try {
		apply(await api.calendar(id))
	} catch (e) {
		error.value = errorMessage(e)
		data.value = null
	} finally {
		loading.value = false
	}
}

function apply(result) {
	data.value = result
	const s = result.sighting.settings
	Object.assign(sgForm, { enabled: !!s.enabled, askMinutes: s.askMinutes ?? 30, maxEvenings: s.maxEvenings ?? 2 })
	sgConfirmers.value = memberOptions.value.filter(m => (s.confirmers || []).includes(m.id))
	sgSnapshot.value = sgState()
	const p = result.parasha.plan
	Object.assign(plan, { mode: p.mode, start: p.start || nextSaturday(), combine: [...(p.combine || [21, 26, 28, 31, 41])], last: p.last !== false })
	pausesText.value = (p.pauses || []).join('\n')
	planSnapshot.value = planState()
	planPreview.value = result.parasha.upcoming
	omerStart.value = result.omer.start || ''
	const current = result.sighting.current
	confirmDate.value = current ? (current.askedDay && current.status === 'asked' ? current.askedDay : current.predicted) : null
}

watch(channelOption, load, { immediate: true })

// ---- Darstellung ----
const WEEKDAYS = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa']
function fmtIso(iso, short = false) {
	if (!iso) {
		return '–'
	}
	const [y, m, d] = iso.split('-').map(Number)
	const date = new Date(y, m - 1, d)
	return short
		? `${WEEKDAYS[date.getDay()]}, ${date.toLocaleDateString('de-DE', { day: 'numeric', month: 'short' })}`
		: date.toLocaleDateString('de-DE', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })
}
function fmtTs(ts, withTime = false) {
	return new Date(ts * 1000).toLocaleString('de-DE', {
		timeZone: timezone(),
		weekday: 'short',
		day: 'numeric',
		month: 'long',
		...(withTime ? { hour: '2-digit', minute: '2-digit' } : {}),
	})
}
function statusLabel(status) {
	return {
		open: 'noch nicht gefragt',
		asked: 'Frage ist offen',
		declined: 'nicht gesehen',
		expired: 'keine Bestätigung',
		seen: 'gesehen',
	}[status] || status
}
const headline = computed(() => {
	const c = cur.value
	if (!c) {
		return ''
	}
	if (c.status === 'seen') {
		return `Sichel gesehen: ${fmtIso(c.seenDay)}` + (c.monthNo ? ` – ${c.monthNo}. Monat` : '')
	}
	if (c.status === 'asked') {
		return `Frage für ${fmtIso(c.askedDay)} (abends) ist offen`
	}
	if (c.status === 'declined') {
		return `Am ${fmtIso(c.askedDay)} nicht gesehen` + (sg.value.settings.enabled && c.asks < sg.value.settings.maxEvenings ? ' – der Bot fragt am nächsten Abend wieder' : '')
	}
	if (c.status === 'expired') {
		return 'Keine Sichtung bestätigt – hier lässt sie sich nachtragen'
	}
	return sg.value.settings.enabled ? `Der Bot fragt am ${fmtIso(c.predicted)} nach Sonnenuntergang` : 'Sichtung noch nicht bestätigt'
})
function postUrl(id) {
	return generateUrl(`/apps/telegramplaner/post/${id}`)
}

// ---- Sichtung ----
const confirmDate = ref(null)
const sgForm = reactive({ enabled: false, askMinutes: 30, maxEvenings: 2 })
const sgConfirmers = ref([])
const sgSnapshot = ref('')
const memberOptions = computed(() => {
	const c = channel.value
	if (!c) {
		return []
	}
	const list = [{ id: c.ownerId, label: c.ownerName || c.ownerId }]
	for (const s of c.shares || []) {
		if (s.type === 'user' && !list.some(m => m.id === s.with)) {
			list.push({ id: s.with, label: s.name || s.with })
		}
	}
	return list
})
function sgState() {
	return JSON.stringify({ ...sgForm, c: sgConfirmers.value.map(m => m.id) })
}
const sgDirty = computed(() => sgSnapshot.value !== sgState())

async function run(fn, success) {
	busy.value = true
	try {
		const result = await fn()
		if (result?.sighting) {
			data.value = { ...data.value, sighting: result.sighting }
		}
		if (success) {
			showSuccess(typeof success === 'function' ? success(result) : success)
		}
		return result
	} catch (e) {
		showError(errorMessage(e))
		return null
	} finally {
		busy.value = false
	}
}

function confirmSighting() {
	run(() => api.sightingConfirm(channelOption.value.id, cur.value.id, confirmDate.value),
		r => r.triggered ? `Sichtung bestätigt – ${r.triggered} ${r.triggered === 1 ? 'Post ist' : 'Posts sind'} eingeplant` : 'Sichtung bestätigt')
}
function declineSighting() {
	run(() => api.sightingDecline(channelOption.value.id, cur.value.id, confirmDate.value), 'Eingetragen: nicht gesehen')
}
function resetSighting() {
	if (!window.confirm('Bestätigung zurücknehmen? Noch nicht gesendete Posts nach der Sichtung warten dann wieder.')) {
		return
	}
	run(() => api.sightingReset(channelOption.value.id, cur.value.id), 'Bestätigung zurückgenommen')
}
function setMonth(value) {
	run(() => api.sightingMonth(channelOption.value.id, cur.value.id, value === '' ? null : Number(value)), 'Monat gespeichert')
}
async function saveSighting() {
	const result = await run(() => api.updateChannel(channelOption.value.id, {
		options: { sighting: { ...sgForm, confirmers: sgConfirmers.value.map(m => m.id) } },
		verify: false,
	}), 'Gespeichert')
	if (result) {
		await reloadChannels()
		await load()
	}
}
function newSightingPost() {
	newPostWith({
		title: 'Neuer Monat',
		channelId: channelOption.value.id,
		content: '🌙 Die erste Sichel ist gesehen – der {bibl_monat} hat begonnen.\n\nGesehen am Abend des {sichtung_datum}.',
		parseMode: 'HTML',
		schedule: { type: 'sighting', dayOffset: 0, timeMode: 'immediate', timezone: timezone() },
	})
}

// ---- Zählung ----
const omerStart = ref('')
async function saveOmer() {
	const result = await run(() => api.updateChannel(channelOption.value.id, { options: { omerStart: omerStart.value }, verify: false }), 'Gespeichert')
	if (result) {
		await reloadChannels()
		await load()
	}
}
function addDays(iso, n) {
	const [y, m, d] = iso.split('-').map(Number)
	const date = new Date(Date.UTC(y, m - 1, d + n))
	return date.toISOString().slice(0, 10)
}
function newOmerPost() {
	newPostWith({
		title: 'Zählung bis Schawuot',
		channelId: channelOption.value.id,
		content: `🌾 {omer:${omerStart.value}}`,
		parseMode: 'HTML',
		schedule: {
			type: 'daily',
			interval: 1,
			timezone: timezone(),
			timeMode: 'sunset',
			offset: 20,
			start: omerStart.value,
			end: addDays(omerStart.value, 49),
		},
	})
}

// ---- Parascha ----
const planModes = [
	{ id: 'diaspora', label: 'Üblicher Zyklus', hint: 'Die verbreitete Einteilung außerhalb Israels. Sie folgt der festen jüdischen Kalenderrechnung, weil sich der übliche Lesezyklus nur so nachbilden lässt.' },
	{ id: 'israel', label: 'Zyklus in Israel', hint: 'Wie der übliche Zyklus, aber mit der Einteilung in Israel (dort ist an manchen Sabbaten schon der nächste Abschnitt dran).' },
	{ id: 'custom', label: 'Eigener Leseplan', hint: 'Ohne festen Kalender: ab dem gewählten Sabbat jede Woche ein Abschnitt, mit selbst gewählten Doppelabschnitten und Pausen. Nach dem letzten Abschnitt beginnt der Plan von vorn.' },
]
const plan = reactive({ mode: 'diaspora', start: '', combine: [], last: true })
const pausesText = ref('')
const planSnapshot = ref('')
const planPreview = ref([])
const planError = ref('')

function nextSaturday() {
	const d = new Date()
	d.setDate(d.getDate() + ((6 - d.getDay() + 7) % 7))
	return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
}
function planPayload() {
	if (plan.mode !== 'custom') {
		return { mode: plan.mode }
	}
	return {
		mode: 'custom',
		start: plan.start,
		combine: [...plan.combine].sort((a, b) => a - b),
		pauses: pausesText.value.split(/[\s,;]+/).map(s => s.trim()).filter(Boolean),
		last: plan.last,
	}
}
function planState() {
	return JSON.stringify(planPayload())
}
const planDirty = computed(() => planSnapshot.value !== planState())
function togglePair(first, on) {
	plan.combine = on ? [...new Set([...plan.combine, first])] : plan.combine.filter(x => x !== first)
}

const refreshPreview = debounce(async () => {
	planError.value = ''
	try {
		planPreview.value = (await api.parashaPreview(planPayload(), null, 6)).upcoming
	} catch (e) {
		planError.value = errorMessage(e)
		planPreview.value = []
	}
}, 400)
watch(() => planState(), () => {
	if (data.value && planDirty.value) {
		refreshPreview()
	}
})

async function savePlan() {
	const result = await run(() => api.updateChannel(channelOption.value.id, { options: { parasha: planPayload() }, verify: false }), 'Leseplan gespeichert')
	if (result) {
		await reloadChannels()
		await load()
	}
}
function newParashaPost() {
	newPostWith({
		title: 'Parascha der Woche',
		channelId: channelOption.value.id,
		content: '📖 <b>Parascha {parascha}</b> ({parascha_hebr})\n{parascha_stellen}\n\n<i>{parascha_vers}</i>',
		parseMode: 'HTML',
		schedule: { type: 'weekly', interval: 1, weekdays: [5], timezone: timezone(), timeMode: 'sunset', offset: -60 },
	})
}
</script>

<style scoped>
.cal__channel {
	min-width: 240px;
}
.cal__loading {
	display: flex;
	justify-content: center;
	padding: 48px 0;
}
.cal__icon {
	align-self: center;
	color: var(--color-text-maxcontrast);
}
.cal__card {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	gap: 14px;
	padding: 18px 20px;
}
.cal__card > * {
	max-width: 100%;
}
.cal__small {
	margin: 0;
	font-size: 0.92em;
	line-height: 1.5;
	max-width: 75ch;
}
.cal__small code,
.cal__card code {
	padding: 0 4px;
	border-radius: 4px;
	background: var(--color-background-dark);
}
.cal__sub {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	gap: 8px;
	width: 100%;
	padding-top: 14px;
	border-top: 1px solid var(--tp-line);
}
.cal__sub h4 {
	margin: 0;
	font-size: 0.95em;
	font-weight: 650;
}
.cal__posts {
	list-style: none;
	margin: 0;
	padding: 0;
	display: flex;
	flex-direction: column;
	gap: 6px;
}
.cal__posts li {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 4px 10px;
}
.cal__posts a {
	font-weight: 600;
}
.cal__settings {
	width: 100%;
	padding-top: 12px;
	border-top: 1px solid var(--tp-line);
}
.cal__settings summary {
	cursor: pointer;
	font-weight: 600;
	margin-bottom: 10px;
}
.cal__settings > :not(summary) {
	margin-bottom: 10px;
}
.cal__grid {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
	gap: 12px 20px;
	width: 100%;
}
.cal__row {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-end;
	gap: 10px;
}
.cal__table {
	border-collapse: collapse;
	font-size: 0.92em;
}
.cal__table th,
.cal__table td {
	padding: 4px 18px 4px 0;
	text-align: start;
	border-bottom: 1px solid var(--tp-line);
}
.cal__table th {
	color: var(--color-text-maxcontrast);
	font-weight: 600;
}
.cal__omer {
	margin: 0;
	line-height: 1.6;
}
.cal__pairs {
	display: flex;
	flex-wrap: wrap;
	gap: 0 18px;
	margin: 0;
	padding: 0;
	border: 0;
}
.cal__pairs legend {
	margin-bottom: 4px;
	font-size: 0.9em;
	color: var(--color-text-maxcontrast);
}
.field {
	display: flex;
	flex-direction: column;
	gap: 4px;
	min-width: 0;
}
.field > span {
	font-size: 0.9em;
	color: var(--color-text-maxcontrast);
}
.field--inline {
	flex-direction: row;
	align-items: center;
	gap: 8px;
}
.field select,
.field input,
.field textarea {
	margin: 0;
}
.field textarea {
	width: min(420px, 100%);
	font-family: var(--font-face-monospace, monospace);
}

/* Mond */
.moon {
	display: flex;
	flex-direction: column;
	gap: 12px;
	width: 100%;
}
.moon__state {
	display: flex;
	align-items: center;
	gap: 14px;
}
.moon__headline {
	font-size: 1.08em;
	font-weight: 650;
	margin-bottom: 2px;
}
.moon__meta {
	margin-top: 2px;
	font-size: 0.92em;
}
.moon__actions {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 10px;
}

/* Lesungen */
.readings {
	list-style: none;
	margin: 0;
	padding: 0;
	width: 100%;
	display: flex;
	flex-direction: column;
}
.readings li {
	display: grid;
	grid-template-columns: 110px minmax(130px, 200px) 96px minmax(0, 1fr);
	align-items: baseline;
	gap: 6px 14px;
	padding: 7px 0;
	border-bottom: 1px solid var(--tp-line);
}
.readings li:first-child .readings__name {
	font-weight: 650;
}
.readings__hebrew {
	font-size: 1.05em;
	text-align: start;
}
@media (max-width: 700px) {
	.readings li {
		grid-template-columns: 90px minmax(0, 1fr);
	}
	.readings__range {
		grid-column: 2;
	}
	.readings__hebrew {
		grid-column: 2;
	}
}
</style>
