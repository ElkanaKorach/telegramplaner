<template>
	<span class="channel-dot"
		:class="{ 'channel-dot--small': small }"
		:style="{ '--tp-channel': color }"
		:title="name"
		aria-hidden="true">{{ initialOf(name) }}</span>
</template>

<script setup>
import { computed } from 'vue'
import { channelColor, initialOf } from '../utils.js'
import { channelName } from '../store.js'

const props = defineProps({
	channelId: { type: Number, default: null },
	small: { type: Boolean, default: false },
})
const name = computed(() => channelName(props.channelId))
const color = computed(() => channelColor(props.channelId))
</script>

<style scoped>
.channel-dot {
	display: inline-flex;
	align-items: center;
	justify-content: center;
	flex: none;
	width: 32px;
	height: 32px;
	border-radius: 50%;
	background: var(--tp-channel);
	color: #fff;
	font-weight: 700;
	font-size: 0.9em;
	line-height: 1;
	user-select: none;
}
.channel-dot--small {
	width: 20px;
	height: 20px;
	font-size: 0.68em;
}
</style>
