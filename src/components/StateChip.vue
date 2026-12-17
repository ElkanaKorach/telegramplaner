<template>
	<span class="state-chip" :class="'state-chip--' + kind">{{ text }}</span>
</template>

<script setup>
import { computed } from 'vue'
import { STATE_LABELS, LOG_LABELS } from '../utils.js'

const props = defineProps({
	state: { type: String, default: '' },
	log: { type: String, default: '' },
})

const kind = computed(() => {
	const s = props.log || props.state
	return {
		ok: 'success', scheduled: 'primary', retry: 'warning', paused: 'muted', done: 'muted',
		error: 'error', skipped: 'warning', draft: 'muted', submitted: 'warning',
	}[s] || 'muted'
})

const text = computed(() => props.log ? (LOG_LABELS[props.log] || props.log) : (STATE_LABELS[props.state] || props.state))
</script>

<style scoped>
.state-chip {
	display: inline-flex;
	align-items: center;
	gap: 4px;
	padding: 1px 8px;
	border-radius: var(--border-radius-pill, 999px);
	font-size: 0.85em;
	line-height: 1.6;
	white-space: nowrap;
	border: 1px solid transparent;
}
.state-chip--primary {
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
}
.state-chip--success {
	background: var(--color-success);
	color: var(--color-success-text, #fff);
}
.state-chip--warning {
	background: var(--color-warning);
	color: var(--color-warning-text, #000);
}
.state-chip--error {
	background: var(--color-error);
	color: var(--color-error-text, #fff);
}
.state-chip--muted {
	border-color: var(--color-border-dark);
	color: var(--color-text-maxcontrast);
}
</style>
