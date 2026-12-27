<template>
	<div class="tp-page live">
		<header class="tp-page__header">
			<div class="tp-page__heading">
				<h2 class="tp-page__title">
					Livestreams
				</h2>
				<p class="tp-page__subtitle">
					Livestream planen – der Planer kündigt ihn im Kanal an und zählt herunter.
				</p>
			</div>
			<NcButton v-if="creatable.length" variant="primary" @click="openCreate()">
				<template #icon>
					<IconPlus :size="20" />
				</template>
				Livestream eintragen
			</NcButton>
		</header>

		<NcNoteCard v-if="error" type="error">
			{{ error }}
		</NcNoteCard>

		<div v-if="!data && loading" class="live__loading">
			<NcLoadingIcon :size="40" />
		</div>

		<div v-else-if="data && data.channels.length === 0" class="tp-card tp-card--pad">
			<NcEmptyContent name="Noch kein Kanal" description="Lege zuerst unter „Kanäle“ einen Kanal an.">
				<template #icon>
					<IconLive />
				</template>
			</NcEmptyContent>
		</div>

		<template v-else-if="data">
			<!-- So funktioniert’s: groß, solange noch nichts eingerichtet ist -->
			<section v-if="showGuide" class="tp-card guide" aria-labelledby="guide-title">
				<div class="guide__intro">
					<h3 id="guide-title" class="guide__title">
						So funktioniert’s
					</h3>
					<p class="tp-muted">
						Du planst den Livestream wie gewohnt in Telegram. Alles Weitere erledigt der Planer.
					</p>
				</div>
				<ol class="guide__steps">
					<li class="guide__step">
						<span class="guide__num" aria-hidden="true">1</span>
						<div>
							<strong>Livestream in Telegram planen</strong>
							<p class="tp-muted">
								Im Kanal auf den Kanalnamen tippen, „Livestream“ wählen und „Livestream planen“.
								Für YouTube & Co. trägst du ihn hier ein.
							</p>
						</div>
					</li>
					<li class="guide__step">
						<span class="guide__num" aria-hidden="true">2</span>
						<div>
							<strong>Eine Nachricht zählt herunter</strong>
							<p class="tp-muted">
								Angepinnt im Kanal: „Noch 2 Tage, 4 Std.“ – in der letzten Stunde jede Minute. Auf Wunsch mit
								Erinnerung am Vortag und kurz vor dem Start.
							</p>
						</div>
					</li>
					<li class="guide__step">
						<span class="guide__num" aria-hidden="true">3</span>
						<div>
							<strong>Live und danach</strong>
							<p class="tp-muted">
								Zum Start wird daraus „🔴 Jetzt live“ mit Knopf zum Zuschauen. Danach bleibt ein kurzer Rückblick, die
								Erinnerungen werden aufgeräumt.
							</p>
						</div>
					</li>
				</ol>
				<div class="guide__example" aria-hidden="true">
					<TelegramBubble :html="exampleHtml"
						:buttons="[[{ text: '🔔 Zum Livestream', url: '#' }]]"
						time-label="bearbeitet"
						:pin="true" />
				</div>
				<div v-if="firstOwned" class="guide__action">
					<NcButton variant="primary" @click="openSettings(firstOwned)">
						Automatik für „{{ firstOwned.name }}“ einrichten
					</NcButton>
				</div>
			</section>

			<!-- Anstehend und live -->
			<section class="tp-section" aria-labelledby="upcoming-title">
				<h3 id="upcoming-title" class="tp-section__title">
					Anstehend
					<span v-if="upcoming.length" class="tp-section__count">{{ upcoming.length }}</span>
				</h3>
				<div v-if="upcoming.length === 0" class="tp-card tp-card--pad live__empty">
					<p>
						Gerade ist kein Livestream geplant.
					</p>
					<p class="tp-muted">
						{{ anyEnabled
							? 'Plane einen in Telegram – er erscheint hier nach wenigen Minuten mit Countdown.'
							: 'Schalte unten die Automatik für einen Kanal ein oder trage einen Livestream von Hand ein.' }}
					</p>
				</div>

				<CountdownCard v-for="s in upcoming"
					:key="s.id"
					:stream="s"
					:can-act="canAct(s)"
					@changed="replace"
					@edit="openEdit" />
			</section>

			<!-- Automatik je Kanal -->
			<section class="tp-section" aria-labelledby="auto-title">
				<h3 id="auto-title" class="tp-section__title">
					Automatik je Kanal
				</h3>
				<ul class="tp-card auto">
					<li v-for="c in data.channels" :key="c.channelId" class="auto__row">
						<span class="auto__dot" :style="{ background: channelColor(c.channelId) }" aria-hidden="true" />
						<div class="auto__info">
							<strong>{{ c.name }}</strong>
							<span class="tp-muted">{{ summary(c) }}</span>
						</div>
						<span class="tp-chip" :class="c.settings.enabled ? 'tp-chip--success' : 'tp-chip--muted'">
							{{ c.settings.enabled ? 'An' : 'Aus' }}
						</span>
						<NcButton variant="secondary" @click="openSettings(c)">
							{{ c.canEdit ? (c.settings.enabled ? 'Einstellen' : 'Einrichten') : 'Ansehen' }}
						</NcButton>
					</li>
				</ul>
				<details v-if="!showGuide" class="live__how">
					<summary>So funktioniert’s</summary>
					<p class="tp-muted">
						Plane den Livestream in Telegram (Kanalname → „Livestream“ → „Livestream planen“). Der Planer postet dann eine
						Countdown-Nachricht, die bis eine Stunde vorher alle 5 Minuten weiterzählt und in der letzten Stunde minutengenau
						von Telegram selbst. Zum Start wird daraus „Jetzt live“, nach dem Ende ein Rückblick. Verschiebst oder löschst
						du den Livestream in Telegram, passt sich alles an.
					</p>
				</details>
			</section>

			<!-- Vorbei -->
			<section v-if="past.length" class="tp-section" aria-labelledby="past-title">
				<h3 id="past-title" class="tp-section__title">
					Vorbei
					<span class="tp-section__count">{{ past.length }}</span>
				</h3>
				<ul class="tp-card past">
					<li v-for="s in past" :key="s.id" class="past__row">
						<div class="past__info">
							<strong>{{ s.title }}</strong>
							<span class="tp-muted">{{ pastLine(s) }}</span>
						</div>
						<span class="tp-chip" :class="statusChip(s.status)">{{ statusLabel(s.status) }}</span>
						<NcActions :aria-label="`Aktionen für ${s.title}`">
							<NcActionLink v-if="s.countdownLink" :href="s.countdownLink" target="_blank">
								<template #icon>
									<IconOpen :size="20" />
								</template>
								Nachricht in Telegram öffnen
							</NcActionLink>
							<NcActionButton v-if="canModerate(s)" @click="remove(s)">
								<template #icon>
									<IconDelete :size="20" />
								</template>
								Aus der Liste entfernen
							</NcActionButton>
						</NcActions>
					</li>
				</ul>
			</section>
		</template>

		<LivestreamSettingsDialog v-model:open="settingsOpen"
			:entry="settingsEntry"
			:channels="data?.channels || []"
			:defaults="data?.defaults || {}"
			@saved="load" />
		<LivestreamDialog v-model:open="editOpen"
			:stream="editStream"
			:channels="creatable"
			@saved="load" />
	</div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionLink from '@nextcloud/vue/components/NcActionLink'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { showError, showSuccess } from '@nextcloud/dialogs'
import IconDelete from 'vue-material-design-icons/DeleteOutline.vue'
import IconOpen from 'vue-material-design-icons/OpenInNew.vue'
import IconPlus from 'vue-material-design-icons/Plus.vue'
import CountdownCard from '../components/CountdownCard.vue'
import LivestreamDialog from '../components/LivestreamDialog.vue'
import LivestreamSettingsDialog from '../components/LivestreamSettingsDialog.vue'
import TelegramBubble from '../components/TelegramBubble.vue'
import { api, errorMessage } from '../api.js'
import { channelColor, fmtDateTimeShort } from '../utils.js'

const data = ref(null)
const loading = ref(false)
const error = ref('')

async function load() {
	loading.value = true
	try {
		data.value = await api.streams()
		error.value = ''
	} catch (e) {
		error.value = errorMessage(e)
	} finally {
		loading.value = false
	}
}

// Status und Ablauf alle 30 Sekunden auffrischen, die Uhr tickt im Browser
let timer = null
onMounted(() => {
	load()
	timer = window.setInterval(() => { if (!document.hidden && !settingsOpen.value && !editOpen.value) { load() } }, 30 * 1000)
})
onBeforeUnmount(() => window.clearInterval(timer))

const channelsById = computed(() => Object.fromEntries((data.value?.channels || []).map(c => [c.channelId, c])))
const creatable = computed(() => (data.value?.channels || []).filter(c => c.canCreate))
const firstOwned = computed(() => (data.value?.channels || []).find(c => c.canEdit) || null)
const anyEnabled = computed(() => (data.value?.channels || []).some(c => c.settings.enabled))
const showGuide = computed(() => !anyEnabled.value && (data.value?.streams || []).length === 0)

const upcoming = computed(() => (data.value?.streams || [])
	.filter(s => s.status === 'planned' || s.status === 'live')
	.sort((a, b) => (a.status === 'live' ? -1 : 0) - (b.status === 'live' ? -1 : 0) || a.startsAt - b.startsAt))
const past = computed(() => (data.value?.streams || [])
	.filter(s => s.status !== 'planned' && s.status !== 'live'))

const exampleHtml = '🔴 <b>Bibelabend live</b>\n📅 <span class="tg-time">So., 28.12.2026, 19:00 Uhr</span>\n📺 Live hier im Kanal\n⏳ <b>Noch 2 Tage, 4 Std.</b>'

const STATUS = {
	planned: ['Geplant', 'tp-chip--primary'],
	live: ['Live', 'tp-chip--error'],
	ended: ['Beendet', 'tp-chip--success'],
	cancelled: ['Abgesagt', 'tp-chip--muted'],
	expired: ['Nicht gestartet', 'tp-chip--warning'],
}
const statusLabel = (st) => (STATUS[st] || [st])[0]
const statusChip = (st) => (STATUS[st] || [null, 'tp-chip--muted'])[1]

function pastLine(s) {
	const when = fmtDateTimeShort(s.startedAt || s.startsAt, s.timezone) + ' Uhr'
	if (s.status === 'ended' && s.startedAt && s.endedAt) {
		return `${when}, ${durationLabel(Math.max(1, Math.round((s.endedAt - s.startedAt) / 60)))}, ${s.channelName}`
	}
	return `${when}, ${s.channelName}`
}

function durationLabel(min) {
	if (min < 60) {
		return `${min} Min.`
	}
	const h = Math.floor(min / 60)
	const m = min % 60
	return m ? `${h} Std. ${m} Min.` : `${h} Std.`
}

const canAct = (s) => !!channelsById.value[s.channelId]?.canCreate
const canModerate = (s) => !!channelsById.value[s.channelId]?.canModerate

function summary(c) {
	const s = c.settings
	if (!s.enabled) {
		return 'Livestreams aus Telegram werden nicht übernommen.'
	}
	const parts = []
	if (s.countdown) {
		parts.push(s.countdownDays > 0 ? `Countdown ${s.countdownDays === 7 ? '1 Woche' : s.countdownDays === 1 ? '1 Tag' : `${s.countdownDays} Tage`} vorher` : 'Countdown sofort')
	}
	if (s.day) {
		parts.push(`Vortag ${s.dayTime} Uhr`)
	}
	if (s.soon) {
		parts.push(`${s.soonMinutes} Min. vorher`)
	}
	if (s.live) {
		parts.push('„Jetzt live“')
	}
	if (s.end) {
		parts.push('Rückblick')
	}
	return parts.length ? parts.join(', ') : 'Keine Nachrichten eingeschaltet.'
}

// ---- Dialoge ----
const settingsOpen = ref(false)
const settingsEntry = ref(null)
function openSettings(c) {
	settingsEntry.value = c
	settingsOpen.value = true
}

const editOpen = ref(false)
const editStream = ref(null)
function openCreate() {
	editStream.value = null
	editOpen.value = true
}
function openEdit(s) {
	editStream.value = s
	editOpen.value = true
}

// ---- Aktionen ----
function replace(fresh) {
	const list = data.value.streams
	const i = list.findIndex(x => x.id === fresh.id)
	if (i >= 0) {
		list.splice(i, 1, fresh)
	} else {
		list.unshift(fresh)
	}
}

async function remove(s) {
	if (!window.confirm(`„${s.title}“ aus der Liste entfernen? Die Nachrichten im Kanal bleiben.`)) {
		return
	}
	try {
		await api.deleteStream(s.id)
		data.value.streams = data.value.streams.filter(x => x.id !== s.id)
	} catch (e) {
		showError(errorMessage(e))
	}
}
</script>

<style scoped>
.live__loading {
	display: flex;
	justify-content: center;
	padding: 48px 0;
}
.live__empty p {
	margin: 0;
}
.live__empty p + p {
	margin-top: 4px;
}

/* ---- So funktioniert’s ---- */
.guide {
	display: grid;
	grid-template-columns: minmax(0, 1.4fr) minmax(240px, 1fr);
	gap: 18px 28px;
	padding: 22px 24px;
	margin-bottom: 24px;
}
.guide__intro {
	grid-column: 1 / -1;
}
.guide__title {
	margin: 0 0 2px;
	font-size: 1.25em;
	font-weight: 700;
}
.guide__intro p {
	margin: 0;
}
.guide__steps {
	list-style: none;
	margin: 0;
	padding: 0;
	display: flex;
	flex-direction: column;
	gap: 16px;
}
.guide__step {
	display: grid;
	grid-template-columns: 32px minmax(0, 1fr);
	gap: 12px;
}
.guide__step p {
	margin: 2px 0 0;
	line-height: 1.45;
}
.guide__num {
	display: inline-flex;
	align-items: center;
	justify-content: center;
	width: 32px;
	height: 32px;
	border-radius: 50%;
	background: var(--color-primary-element);
	color: var(--color-primary-element-text);
	font-weight: 700;
}
.guide__example {
	align-self: center;
	padding: 16px;
	border-radius: var(--tp-radius);
	background-color: var(--tp-chat);
	background-image: radial-gradient(circle at 1px 1px, rgba(127, 127, 127, 0.18) 1px, transparent 0);
	background-size: 14px 14px;
}
.guide__action {
	grid-column: 1 / -1;
}

.auto__dot {
	flex: none;
	width: 10px;
	height: 10px;
	border-radius: 50%;
}

/* ---- Automatik ---- */
.auto,
.past {
	list-style: none;
	margin: 0;
	padding: 4px 0;
}
.auto__row,
.past__row {
	display: flex;
	align-items: center;
	gap: 12px;
	padding: 10px 16px;
}
.auto__row + .auto__row,
.past__row + .past__row {
	border-top: 1px solid var(--tp-line);
}
.auto__info,
.past__info {
	display: flex;
	flex-direction: column;
	flex: 1;
	min-width: 0;
}
.live__how {
	margin-top: 10px;
}
.live__how summary {
	cursor: pointer;
	color: var(--color-primary-element);
	font-weight: 600;
	width: fit-content;
}
.live__how p {
	max-width: 72ch;
	line-height: 1.5;
}

@media (max-width: 820px) {
	.guide {
		grid-template-columns: minmax(0, 1fr);
	}
}
@media (max-width: 520px) {
	.guide {
		padding: 16px;
	}
	.auto__row {
		flex-wrap: wrap;
	}
	.auto__info {
		flex-basis: calc(100% - 22px);
	}
}
</style>
