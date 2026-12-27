<template>
	<NcDialog :open="open"
		:name="stream ? 'Livestream bearbeiten' : 'Livestream eintragen'"
		size="normal"
		:buttons="buttons"
		@update:open="$emit('update:open', $event)">
		<form class="ld" @submit.prevent="save">
			<p v-if="!stream" class="ld__intro tp-muted">
				Für Livestreams außerhalb von Telegram, z. B. auf YouTube. Livestreams, die du in Telegram planst, erscheinen
				von selbst, wenn die Automatik des Kanals an ist.
			</p>
			<NcNoteCard v-if="isTelegram" type="info">
				Dieser Livestream ist in Telegram geplant. Datum und Uhrzeit änderst du dort – der Countdown zieht mit.
			</NcNoteCard>

			<label v-if="!stream && channels.length > 1" class="ld__field">
				<span>Kanal</span>
				<select v-model.number="form.channelId" required>
					<option v-for="c in channels" :key="c.channelId" :value="c.channelId">
						{{ c.name }}
					</option>
				</select>
			</label>

			<label class="ld__field">
				<span>Titel</span>
				<input v-model="form.title"
					type="text"
					maxlength="255"
					required
					placeholder="z. B. Sabbat-Lehre live">
			</label>

			<div class="ld__row">
				<label class="ld__field">
					<span>Datum</span>
					<input v-model="form.date"
						type="date"
						:min="today"
						:disabled="isTelegram || started"
						required>
				</label>
				<label class="ld__field">
					<span>Beginn</span>
					<input v-model="form.time"
						type="time"
						:disabled="isTelegram || started"
						required>
				</label>
				<label class="ld__field">
					<span>Dauer</span>
					<select v-model.number="form.duration">
						<option v-for="d in durations" :key="d" :value="d">
							{{ durationLabel(d) }}
						</option>
					</select>
				</label>
			</div>
			<p v-if="!isTelegram" class="ld__hint tp-muted">
				Zur Startzeit sendet der Planer „Jetzt live“, nach der Dauer wird der Countdown zum Rückblick.
				Startest du früher oder später, nimm die Knöpfe „Jetzt live“ und „Beenden“ in der Übersicht.
			</p>

			<label class="ld__field">
				<span>Link zum Livestream</span>
				<input v-model="form.link"
					type="url"
					inputmode="url"
					placeholder="https://youtube.com/live/…">
				<small class="tp-muted">Erscheint als Knopf unter dem Countdown. Leer lassen, wenn es keinen gibt.</small>
			</label>

			<fieldset v-if="targetChoices.length && !finished" class="ld__targets">
				<legend>Auch in anderen Kanälen ankündigen</legend>
				<p class="ld__hint tp-muted">
					Dort erscheinen Countdown, Erinnerungen und „Jetzt live“ ebenfalls – mit Knopf zum Livestream.
				</p>
				<div class="ld__channels">
					<NcCheckboxRadioSwitch v-for="c in targetChoices"
						:key="c.channelId"
						:model-value="form.targets.includes(c.channelId)"
						@update:model-value="toggleTarget(c.channelId, $event)">
						{{ c.name }}
					</NcCheckboxRadioSwitch>
				</div>
			</fieldset>

			<p v-if="previewLine" class="ld__summary">
				{{ previewLine }}
			</p>
			<button type="submit" hidden />
		</form>
	</NcDialog>
</template>

<script setup>
import { computed, reactive, ref, watch } from 'vue'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { api, errorMessage } from '../api.js'
import { dayKey, fmtTime, todayIso } from '../utils.js'

const props = defineProps({
	open: { type: Boolean, default: false },
	/** null = neu */
	stream: { type: Object, default: null },
	/** Kanäle, in denen die Person Livestreams anlegen darf */
	channels: { type: Array, default: () => [] },
	initialChannelId: { type: Number, default: null },
})
const emit = defineEmits(['update:open', 'saved'])

const BASE_DURATIONS = [15, 30, 45, 60, 75, 90, 120, 150, 180, 240]
const form = reactive({ channelId: null, title: '', date: '', time: '', duration: 90, link: '', targets: [] })
const saving = ref(false)
const durations = computed(() => [...new Set([...BASE_DURATIONS, form.duration])].sort((a, b) => a - b))

const isTelegram = computed(() => props.stream?.source === 'telegram')
const started = computed(() => !!props.stream && props.stream.status !== 'planned')
const finished = computed(() => !!props.stream && !['planned', 'live'].includes(props.stream.status))
const targetChoices = computed(() => props.channels.filter(c => c.canCreate && c.channelId !== form.channelId))

function toggleTarget(id, on) {
	const set = new Set(form.targets)
	if (on) {
		set.add(id)
	} else {
		set.delete(id)
	}
	form.targets = [...set]
}

// anderer Hauptkanal: dessen Voreinstellung für weitere Kanäle übernehmen
watch(() => form.channelId, (id, old) => {
	if (!props.stream && old !== undefined && id !== old) {
		form.targets = [...(props.channels.find(c => c.channelId === id)?.settings?.targets || [])].filter(t => t !== id)
	}
})
const tz = computed(() => props.stream?.timezone
	|| props.channels.find(c => c.channelId === form.channelId)?.timezone
	|| 'Europe/Berlin')
const today = computed(() => props.stream ? undefined : todayIso(tz.value))

function durationLabel(min) {
	if (min < 60) {
		return `${min} Min.`
	}
	const h = Math.floor(min / 60)
	const m = min % 60
	return m ? `${h} Std. ${m} Min.` : `${h} Std.`
}

watch(() => props.open, (open) => {
	if (!open) {
		return
	}
	const s = props.stream
	if (s) {
		Object.assign(form, {
			channelId: s.channelId,
			title: s.title,
			date: dayKey(s.startsAt, s.timezone),
			time: fmtTime(s.startsAt, s.timezone),
			duration: s.duration || 90,
			link: s.link || '',
			targets: (s.targets || []).map(t => t.channelId),
		})
	} else {
		const channelId = props.initialChannelId ?? props.channels[0]?.channelId ?? null
		const zone = props.channels.find(c => c.channelId === channelId)?.timezone || 'Europe/Berlin'
		Object.assign(form, {
			channelId,
			title: props.channels.find(c => c.channelId === channelId)?.settings?.title || 'Livestream',
			date: todayIso(zone),
			time: '19:00',
			duration: 90,
			link: '',
			targets: [...(props.channels.find(c => c.channelId === channelId)?.settings?.targets || [])].filter(t => t !== channelId),
		})
	}
}, { immediate: true })

const previewLine = computed(() => {
	if (!form.date || !form.time) {
		return ''
	}
	const d = new Date(`${form.date}T12:00:00`)
	const day = d.toLocaleDateString('de-DE', { weekday: 'long', day: 'numeric', month: 'long' })
	return `${form.title || 'Livestream'}: ${day}, ${form.time} bis ${endTime()} Uhr`
})

function endTime() {
	const [h, m] = form.time.split(':').map(Number)
	const total = (h * 60 + m + form.duration) % 1440
	return `${String(Math.floor(total / 60)).padStart(2, '0')}:${String(total % 60).padStart(2, '0')}`
}

async function save() {
	if (!form.title.trim()) {
		showError('Bitte einen Titel angeben.')
		return false
	}
	saving.value = true
	try {
		const data = { title: form.title, duration: form.duration, link: form.link }
		if (!finished.value) {
			data.targets = form.targets.filter(t => t !== form.channelId)
		}
		if (!isTelegram.value && !started.value) {
			data.date = form.date
			data.time = form.time
		}
		const saved = props.stream
			? await api.updateStream(props.stream.id, data)
			: await api.createStream({ ...data, channelId: form.channelId })
		showSuccess(props.stream ? 'Gespeichert.' : 'Eingetragen. Der Countdown ist unterwegs.')
		emit('saved', saved)
		emit('update:open', false)
	} catch (e) {
		showError(errorMessage(e))
		return false
	} finally {
		saving.value = false
	}
	return true
}

const buttons = computed(() => [
	{ label: 'Abbrechen', callback: () => {} },
	{ label: saving.value ? 'Speichert …' : (props.stream ? 'Speichern' : 'Eintragen'), variant: 'primary', disabled: saving.value, callback: async () => { await save(); return false } },
])
</script>

<style scoped>
.ld {
	display: flex;
	flex-direction: column;
	gap: 14px;
	padding-bottom: 8px;
}
.ld__intro,
.ld__hint {
	margin: 0;
	line-height: 1.45;
}
.ld__hint {
	margin-top: -6px;
	font-size: 0.92em;
}
.ld__field {
	display: flex;
	flex-direction: column;
	gap: 4px;
	min-width: 0;
}
.ld__field > span {
	font-weight: 600;
}
.ld__field input,
.ld__field select {
	width: 100%;
	margin: 0;
}
.ld__row {
	display: grid;
	grid-template-columns: 1.3fr 1fr 1.1fr;
	gap: 10px;
}
.ld__targets {
	margin: 0;
	padding: 10px 12px;
	border: 1px solid var(--tp-line);
	border-radius: var(--tp-radius-small);
}
.ld__targets legend {
	padding: 0 4px;
	font-weight: 600;
}
.ld__channels {
	display: flex;
	flex-wrap: wrap;
	gap: 0 16px;
}
.ld__summary {
	margin: 0;
	padding: 10px 12px;
	border-radius: var(--tp-radius-small);
	background: var(--color-background-hover);
	font-weight: 600;
}
@media (max-width: 520px) {
	.ld__row {
		grid-template-columns: 1fr 1fr;
	}
	.ld__row .ld__field:last-child {
		grid-column: 1 / -1;
	}
}
</style>
