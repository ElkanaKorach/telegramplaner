<template>
	<span class="tp-chip" :class="'tp-chip--' + kind">{{ text }}</span>
</template>

<script setup>
import { computed } from 'vue'
import { STATE_LABELS, LOG_LABELS } from '../utils.js'

const props = defineProps({
	state: { type: String, default: '' },
	log: { type: String, default: '' },
	/** Termin vorbei, aber nicht gesendet */
	overdue: { type: Boolean, default: false },
})

const kind = computed(() => {
	if (props.overdue) {
		return 'error'
	}
	const s = props.log || props.state
	return {
		ok: 'success', scheduled: 'primary', retry: 'warning', paused: 'muted', done: 'muted', waiting: 'plain',
		error: 'error', skipped: 'warning', draft: 'muted', submitted: 'warning',
	}[s] || 'muted'
})

const text = computed(() => {
	if (props.overdue) {
		return 'Überfällig'
	}
	return props.log ? (LOG_LABELS[props.log] || props.log) : (STATE_LABELS[props.state] || props.state)
})
</script>
