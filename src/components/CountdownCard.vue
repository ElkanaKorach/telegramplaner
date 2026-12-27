<template>
	<article class="tp-card stream" :class="{ 'stream--live': s.status === 'live' }">
		<div class="stream__main">
			<CountdownClock :starts-at="s.startsAt" :status="s.status" :started-at="s.startedAt" />

			<div class="stream__head">
				<h4 class="stream__title">
					{{ s.title }}
				</h4>
				<span class="tp-chip" :class="statusChip(s.status)">{{ statusLabel(s.status) }}</span>
			</div>
			<p class="stream__meta">
				{{ whenLine }}
			</p>
			<p class="stream__meta tp-muted">
				<span class="stream__dot" :style="{ background: channelColor(s.channelId) }" aria-hidden="true" />
				{{ originLine }}
			</p>
			<p v-if="s.targets && s.targets.length" class="stream__meta tp-muted">
				<IconShare :size="16" />
				Auch in {{ s.targets.map(t => t.name).join(', ') }}
			</p>

			<ol class="timeline" aria-label="Ablauf">
				<li v-for="step in s.steps"
					:key="step.key"
					class="timeline__item"
					:class="{ 'timeline__item--done': step.done, 'timeline__item--skipped': step.skipped }">
					<span class="timeline__icon" aria-hidden="true">
						<IconCheck v-if="step.done" :size="14" />
						<IconSkip v-else-if="step.skipped" :size="14" />
					</span>
					<span class="timeline__label">{{ step.label }}</span>
					<span class="timeline__at tp-muted">{{ stepTime(step) }}</span>
				</li>
			</ol>

			<div v-if="canAct && (s.status === 'planned' || s.status === 'live')" class="stream__actions">
				<NcButton v-if="s.status === 'planned' && missingCountdown"
					:disabled="busy"
					@click="act('countdown')">
					<template #icon>
						<IconTimer :size="20" />
					</template>
					Countdown jetzt posten
				</NcButton>
				<NcButton v-if="s.status === 'planned' && s.source !== 'telegram'"
					variant="primary"
					:disabled="busy"
					@click="act('live')">
					<template #icon>
						<IconLive v-if="!isEvent" :size="20" />
						<IconPlay v-else :size="20" />
					</template>
					{{ isEvent ? 'Jetzt beginnen' : 'Jetzt live' }}
				</NcButton>
				<NcButton v-if="s.status === 'live'"
					variant="primary"
					:disabled="busy"
					@click="act('end')">
					<template #icon>
						<IconStop :size="20" />
					</template>
					Beenden
				</NcButton>
				<NcButton v-if="editable" variant="tertiary" @click="$emit('edit', s)">
					<template #icon>
						<IconPencil :size="20" />
					</template>
					Bearbeiten
				</NcButton>
				<NcActions :aria-label="`Weitere Aktionen für ${s.title}`" :force-menu="true">
					<NcActionLink v-if="s.countdownLink" :href="s.countdownLink" target="_blank">
						<template #icon>
							<IconOpen :size="20" />
						</template>
						Nachricht in Telegram öffnen
					</NcActionLink>
					<NcActionLink v-for="t in (s.targets || []).filter(x => x.countdownLink)"
						:key="t.channelId"
						:href="t.countdownLink"
						target="_blank">
						<template #icon>
							<IconOpen :size="20" />
						</template>
						Hinweis in „{{ t.name }}“ öffnen
					</NcActionLink>
					<NcActionButton v-if="s.status === 'planned' && s.source === 'telegram'" @click="act('live')">
						<template #icon>
							<IconLive :size="20" />
						</template>
						Als live markieren
					</NcActionButton>
					<NcActionButton v-if="s.status === 'planned'" @click="cancel">
						<template #icon>
							<IconCancel :size="20" />
						</template>
						{{ isEvent ? 'Diesen Termin absagen' : 'Absagen' }}
					</NcActionButton>
				</NcActions>
			</div>
		</div>

		<div class="stream__preview">
			<div class="stream__preview-head">
				<span class="stream__preview-label tp-muted">Gerade im Kanal</span>
				<div v-if="s.targetPreview" class="stream__tabs" role="group" aria-label="Kanal für die Vorschau">
					<button type="button"
						class="stream__tab"
						:class="{ 'stream__tab--on': !showTarget }"
						:aria-pressed="!showTarget ? 'true' : 'false'"
						@click="showTarget = false">
						{{ s.channelName }}
					</button>
					<button type="button"
						class="stream__tab"
						:class="{ 'stream__tab--on': showTarget }"
						:aria-pressed="showTarget ? 'true' : 'false'"
						@click="showTarget = true">
						{{ s.targetPreview.name }}
					</button>
				</div>
			</div>
			<template v-if="countdownPosted || (showTarget && targetPosted)">
				<TelegramPreview v-if="showTarget && s.targetPreview"
					:html="s.targetPreview.html"
					:buttons="s.targetPreview.buttons"
					:channel-name="s.targetPreview.name"
					:channel-id="s.targetPreview.channelId"
					:pin="s.pinned && open"
					time-label="bearbeitet" />
				<TelegramPreview v-else
					:html="s.preview"
					:buttons="s.buttons"
					:channel-name="s.channelName"
					:channel-id="s.channelId"
					:pin="s.pinned && open"
					time-label="bearbeitet" />
			</template>
			<div v-else class="stream__pending tp-muted">
				<IconTimer :size="28" />
				<span>{{ pendingText }}</span>
			</div>
		</div>
	</article>
</template>

<script setup>
import { computed, ref } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionLink from '@nextcloud/vue/components/NcActionLink'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import { showError, showSuccess } from '@nextcloud/dialogs'
import IconCancel from 'vue-material-design-icons/CloseCircleOutline.vue'
import IconCheck from 'vue-material-design-icons/Check.vue'
import IconLive from 'vue-material-design-icons/Broadcast.vue'
import IconOpen from 'vue-material-design-icons/OpenInNew.vue'
import IconPencil from 'vue-material-design-icons/PencilOutline.vue'
import IconPlay from 'vue-material-design-icons/PlayCircleOutline.vue'
import IconShare from 'vue-material-design-icons/ShareVariantOutline.vue'
import IconSkip from 'vue-material-design-icons/Minus.vue'
import IconStop from 'vue-material-design-icons/StopCircleOutline.vue'
import IconTimer from 'vue-material-design-icons/TimerOutline.vue'
import CountdownClock from './CountdownClock.vue'
import TelegramPreview from './TelegramPreview.vue'
import { api, errorMessage } from '../api.js'
import { channelColor, fmtWhen } from '../utils.js'

const props = defineProps({
	/** Termin aus der API (LivestreamService::present) */
	stream: { type: Object, required: true },
	canAct: { type: Boolean, default: false },
	editable: { type: Boolean, default: true },
})
const emit = defineEmits(['changed', 'edit'])

const s = computed(() => props.stream)
const isEvent = computed(() => s.value.kind === 'event')
const busy = ref(false)
const showTarget = ref(false)

const STATUS = {
	planned: ['Geplant', 'tp-chip--primary'],
	live: ['Live', 'tp-chip--error'],
	ended: ['Beendet', 'tp-chip--success'],
	cancelled: ['Abgesagt', 'tp-chip--muted'],
	expired: ['Nicht gestartet', 'tp-chip--warning'],
}
const statusLabel = (st) => (st === 'live' && isEvent.value ? 'Läuft' : (STATUS[st] || [st])[0])
const statusChip = (st) => (STATUS[st] || [null, 'tp-chip--muted'])[1]

const open = computed(() => s.value.status === 'planned' || s.value.status === 'live')

function durationLabel(min) {
	if (min < 60) {
		return `${min} Min.`
	}
	const h = Math.floor(min / 60)
	const m = min % 60
	return m ? `${h} Std. ${m} Min.` : `${h} Std.`
}

const whenLine = computed(() => {
	if (s.value.status === 'live') {
		return `Läuft seit ${fmtWhen(s.value.startedAt || s.value.startsAt, s.value.timezone).replace(/^Heute, /, '')} Uhr`
	}
	const where = s.value.location ? `, ${s.value.location}` : ''
	return `${fmtWhen(s.value.startsAt, s.value.timezone)} Uhr, etwa ${durationLabel(s.value.duration)}${where}`
})

const originLine = computed(() => {
	const source = {
		telegram: 'in Telegram geplant',
		manual: 'von Hand eingetragen',
		event: 'Veranstaltung',
	}[s.value.source] || ''
	let host = ''
	if (s.value.source === 'manual' && s.value.link) {
		try {
			const h = new URL(s.value.link).hostname.replace(/^www\./, '')
			host = /youtu\.?be/.test(h) ? ', YouTube' : `, ${h}`
		} catch (e) {
			host = ''
		}
	}
	return `${s.value.channelName}, ${source}${host}`
})

function stepTime(step) {
	if (step.skipped) {
		return 'übersprungen'
	}
	if (step.key === 'end' && !step.done) {
		return s.value.source === 'telegram' ? 'wenn er endet' : fmtWhen(step.at, s.value.timezone)
	}
	if (step.key === 'live' && !step.done && s.value.source === 'telegram') {
		return 'wenn er startet'
	}
	const text = fmtWhen(step.at, s.value.timezone)
	const short = step.done ? text.replace(/^Heute, /, '') : text
	return step.removed ? `${short}, aufgeräumt` : short
}

const countdownPosted = computed(() => s.value.steps.some(st => st.key === 'countdown' && st.done))
const targetPosted = computed(() => (s.value.targets || []).some(t => t.posted))
const missingCountdown = computed(() => !countdownPosted.value || (s.value.targets || []).some(t => !t.posted))

const pendingText = computed(() => {
	if (!s.value.countdownEnabled) {
		return 'Die Countdown-Nachricht ist ausgeschaltet. Mit „Countdown jetzt posten“ kommt sie trotzdem.'
	}
	const step = s.value.steps.find(st => st.key === 'countdown')
	return step ? `Die Countdown-Nachricht kommt ${fmtWhen(step.at, s.value.timezone)} Uhr.` : 'Die Countdown-Nachricht kommt mit dem nächsten Durchlauf.'
})

const DONE = {
	countdown: 'Countdown-Nachricht gepostet.',
	live: 'Startnachricht gesendet.',
	end: 'Beendet. Der Countdown zeigt jetzt den Rückblick.',
	cancel: 'Abgesagt.',
}

async function act(verb) {
	busy.value = true
	try {
		const fresh = await api.streamAction(s.value.id, verb)
		emit('changed', fresh)
		showSuccess(DONE[verb])
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		busy.value = false
	}
}

function cancel() {
	let hint = ''
	if (s.value.source === 'telegram') {
		hint = ' In Telegram bleibt er geplant – lösche ihn dort ebenfalls.'
	} else if (isEvent.value) {
		hint = ' Wiederholt sich die Veranstaltung, geht es danach mit dem nächsten Termin weiter.'
	}
	if (window.confirm(`„${s.value.title}“ absagen? Die Countdown-Nachricht zeigt dann „fällt aus“.${hint}`)) {
		act('cancel')
	}
}
</script>

<style scoped>
.stream {
	display: grid;
	grid-template-columns: minmax(0, 1fr) minmax(240px, 320px);
	gap: 20px 28px;
	padding: 20px 22px;
	margin-bottom: 14px;
}
.stream--live {
	box-shadow: inset 4px 0 0 var(--tp-live);
}
.stream__main {
	display: flex;
	flex-direction: column;
	gap: 6px;
	min-width: 0;
}
.stream__head {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px 12px;
	margin-top: 10px;
}
.stream__title {
	margin: 0;
	font-size: 1.2em;
	font-weight: 700;
}
.stream__meta {
	margin: 0;
	display: flex;
	align-items: center;
	gap: 6px;
}
.stream__dot {
	flex: none;
	width: 10px;
	height: 10px;
	border-radius: 50%;
}
.stream__actions {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px;
	margin-top: 10px;
}
.stream__preview {
	display: flex;
	flex-direction: column;
	gap: 6px;
	min-width: 0;
}
.stream__preview-head {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: space-between;
	gap: 6px;
}
.stream__preview-label {
	font-size: 0.9em;
}
.stream__tabs {
	display: inline-flex;
	gap: 2px;
	padding: 2px;
	border-radius: 999px;
	background: var(--color-background-dark);
}
.stream__tab {
	min-height: 28px;
	max-width: 140px;
	margin: 0;
	padding: 0 10px;
	overflow: hidden;
	border: 0;
	border-radius: 999px;
	background: transparent;
	color: var(--color-main-text);
	font-size: 0.85em;
	font-weight: normal;
	text-overflow: ellipsis;
	white-space: nowrap;
	cursor: pointer;
}
.stream__tab--on {
	background: var(--color-main-background);
	font-weight: 600;
	box-shadow: 0 1px 2px rgba(0, 0, 0, 0.15);
}
.stream__tab:focus-visible {
	outline: 2px solid var(--color-main-text);
	outline-offset: 1px;
}
.stream__pending {
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: center;
	gap: 8px;
	min-height: 140px;
	padding: 16px;
	border: 2px dashed var(--tp-line);
	border-radius: var(--tp-radius);
	text-align: center;
	line-height: 1.4;
}

/* ---- Ablauf ---- */
.timeline {
	list-style: none;
	margin: 10px 0 0;
	padding: 0;
	display: flex;
	flex-direction: column;
	gap: 2px;
}
.timeline__item {
	display: grid;
	grid-template-columns: 22px minmax(0, 1fr) auto;
	align-items: center;
	gap: 8px;
	min-height: 28px;
}
.timeline__icon {
	display: inline-flex;
	align-items: center;
	justify-content: center;
	width: 18px;
	height: 18px;
	border: 2px solid var(--tp-line-strong);
	border-radius: 50%;
}
.timeline__item--done .timeline__icon {
	border-color: var(--color-element-success, var(--color-success));
	background: var(--color-element-success, var(--color-success));
	color: var(--color-element-success-text, #fff);
}
.timeline__item--skipped {
	color: var(--color-text-maxcontrast);
}
.timeline__item--skipped .timeline__label {
	text-decoration: line-through;
}
.timeline__at {
	font-size: 0.9em;
	white-space: nowrap;
}

@media (max-width: 820px) {
	.stream {
		grid-template-columns: minmax(0, 1fr);
	}
}
@media (max-width: 520px) {
	.stream {
		padding: 16px;
	}
}
</style>
