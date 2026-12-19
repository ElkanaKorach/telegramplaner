<template>
	<figure class="tg" aria-label="Vorschau, wie der Post im Kanal erscheint">
		<div class="tg__head">
			<span class="tg__avatar" :style="channelId !== null ? { background: channelColor(channelId), color: '#fff' } : null" aria-hidden="true">{{ initial }}</span>
			<span class="tg__channel">{{ channelName || 'Kanal' }}</span>
		</div>
		<TelegramBubble :html="html"
			:media="media"
			:buttons="buttons"
			:poll="poll"
			:time-label="timeLabel"
			:silent="silent"
			:pin="pin"
			:protect="protect"
			:delete-after="deleteAfter" />
	</figure>
</template>

<script setup>
import { computed } from 'vue'
import TelegramBubble from './TelegramBubble.vue'
import { channelColor, initialOf } from '../utils.js'

const props = defineProps({
	html: { type: String, default: '' },
	media: { type: Object, default: null },
	buttons: { type: Array, default: () => [] },
	poll: { type: Object, default: null },
	channelName: { type: String, default: '' },
	channelId: { type: Number, default: null },
	timeLabel: { type: String, default: '' },
	silent: { type: Boolean, default: false },
	pin: { type: Boolean, default: false },
	protect: { type: Boolean, default: false },
	deleteAfter: { type: String, default: '' },
})

const initial = computed(() => initialOf(props.channelName || 'K'))
</script>

<style scoped>
.tg {
	margin: 0;
	padding: 14px;
	border-radius: var(--border-radius-large, 12px);
	background-color: var(--tp-chat);
	background-image: radial-gradient(circle at 1px 1px, rgba(127, 127, 127, 0.18) 1px, transparent 0);
	background-size: 14px 14px;
}
.tg__head {
	display: flex;
	align-items: center;
	gap: 8px;
	margin-bottom: 10px;
}
.tg__avatar {
	display: inline-flex;
	align-items: center;
	justify-content: center;
	width: 28px;
	height: 28px;
	border-radius: 50%;
	background: var(--color-primary-element);
	color: var(--color-primary-element-text);
	font-weight: 600;
	font-size: 0.9em;
}
.tg__channel {
	font-weight: 600;
}
</style>
