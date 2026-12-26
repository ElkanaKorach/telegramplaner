<template>
	<div class="clock" :class="`clock--${mode}`" role="timer" :aria-label="spoken">
		<template v-if="mode === 'planned'">
			<div v-for="part in parts"
				:key="part.unit"
				class="clock__part">
				<span class="clock__num tp-tabular">{{ part.value }}</span>
				<span class="clock__unit">{{ part.unit }}</span>
			</div>
		</template>
		<template v-else-if="mode === 'live'">
			<span class="clock__live">
				<span class="clock__pulse" aria-hidden="true" />
				Live
			</span>
			<span class="clock__since tp-tabular">seit {{ elapsed }}</span>
		</template>
		<span v-else-if="mode === 'soon'" class="clock__soon">
			Beginnt gleich
		</span>
		<span v-else class="clock__done">{{ doneLabel }}</span>
	</div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'

const props = defineProps({
	startsAt: { type: Number, required: true },
	status: { type: String, default: 'planned' },
	startedAt: { type: Number, default: null },
	compact: { type: Boolean, default: false },
})

// Eine gemeinsame Uhr für alle Countdowns auf der Seite
const now = ref(Math.floor(Date.now() / 1000))
let timer = null
onMounted(() => {
	timer = window.setInterval(() => { now.value = Math.floor(Date.now() / 1000) }, 1000)
})
onBeforeUnmount(() => window.clearInterval(timer))

const left = computed(() => props.startsAt - now.value)

const mode = computed(() => {
	if (props.status === 'live') {
		return 'live'
	}
	if (props.status !== 'planned') {
		return 'done'
	}
	return left.value > 0 ? 'planned' : 'soon'
})

const pad = (n) => String(n).padStart(2, '0')

const parts = computed(() => {
	const s = Math.max(0, left.value)
	const days = Math.floor(s / 86400)
	const hours = Math.floor((s % 86400) / 3600)
	const minutes = Math.floor((s % 3600) / 60)
	const seconds = s % 60
	const out = []
	if (days > 0) {
		out.push({ unit: days === 1 ? 'Tag' : 'Tage', value: String(days) })
	}
	if (days > 0 || hours > 0) {
		out.push({ unit: 'Std.', value: days > 0 ? pad(hours) : String(hours) })
	}
	out.push({ unit: 'Min.', value: pad(minutes) })
	if (!props.compact || days === 0) {
		out.push({ unit: 'Sek.', value: pad(seconds) })
	}
	return out
})

const elapsed = computed(() => {
	const s = Math.max(0, now.value - (props.startedAt || props.startsAt))
	const h = Math.floor(s / 3600)
	const m = Math.floor((s % 3600) / 60)
	return h > 0 ? `${h}:${pad(m)}:${pad(s % 60)}` : `${m}:${pad(s % 60)} Min.`
})

const doneLabel = computed(() => ({
	ended: 'Beendet',
	cancelled: 'Abgesagt',
	expired: 'Nicht gestartet',
}[props.status] || 'Vorbei'))

const spoken = computed(() => {
	if (mode.value === 'planned') {
		return 'Noch ' + parts.value.filter(p => p.unit !== 'Sek.').map(p => `${Number(p.value)} ${p.unit}`).join(' ')
	}
	if (mode.value === 'live') {
		return `Live seit ${elapsed.value}`
	}
	return mode.value === 'soon' ? 'Beginnt gleich' : doneLabel.value
})
</script>

<style scoped>
.clock {
	display: flex;
	align-items: flex-end;
	gap: 6px;
	min-height: 64px;
}
.clock__part {
	display: flex;
	flex-direction: column;
	align-items: center;
	min-width: 58px;
	padding: 8px 6px 6px;
	border-radius: var(--border-radius-large, 12px);
	background: var(--color-background-dark);
}
.clock__num {
	font-size: 28px;
	font-weight: 700;
	line-height: 1.1;
	letter-spacing: -0.02em;
}
.clock__unit {
	font-size: 12px;
	color: var(--color-text-maxcontrast);
}
.clock--live {
	flex-direction: column;
	align-items: flex-start;
	justify-content: center;
	gap: 2px;
}
.clock__live {
	display: inline-flex;
	align-items: center;
	gap: 8px;
	padding: 4px 12px;
	border-radius: 999px;
	background: var(--tp-live);
	color: #fff;
	font-size: 18px;
	font-weight: 700;
	letter-spacing: 0.04em;
}
.clock__pulse {
	width: 10px;
	height: 10px;
	border-radius: 50%;
	background: #fff;
	animation: clock-pulse 1.6s ease-in-out infinite;
}
.clock__since {
	color: var(--color-text-maxcontrast);
}
.clock__soon {
	align-self: center;
	font-size: 22px;
	font-weight: 700;
	color: var(--tp-live-text);
}
.clock__done {
	align-self: center;
	font-size: 18px;
	font-weight: 600;
	color: var(--color-text-maxcontrast);
}
@keyframes clock-pulse {
	0%, 100% { opacity: 1; }
	50% { opacity: 0.35; }
}
@media (prefers-reduced-motion: reduce) {
	.clock__pulse {
		animation: none;
	}
}
@media (max-width: 520px) {
	.clock__part {
		min-width: 48px;
	}
	.clock__num {
		font-size: 22px;
	}
}
</style>
