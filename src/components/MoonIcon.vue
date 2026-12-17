<template>
	<svg class="moon-icon"
		:width="size"
		:height="size"
		viewBox="0 0 16 16"
		:aria-label="label || undefined"
		:aria-hidden="label ? undefined : 'true'"
		role="img">
		<circle cx="8" cy="8" r="6.5" class="moon-icon__dark" />
		<circle v-if="phase === 'full'" cx="8" cy="8" r="6.5" class="moon-icon__lit" />
		<path v-else-if="phase === 'first'" d="M8 1.5 A6.5 6.5 0 0 1 8 14.5 Z" class="moon-icon__lit" />
		<path v-else-if="phase === 'last'" d="M8 1.5 A6.5 6.5 0 0 0 8 14.5 Z" class="moon-icon__lit" />
		<path v-else-if="phase === 'crescent'" d="M8 1.5 A6.5 6.5 0 0 1 8 14.5 A5 6.5 0 0 0 8 1.5 Z" class="moon-icon__lit" />
		<circle cx="8" cy="8" r="6.5" class="moon-icon__rim" />
	</svg>
</template>

<script setup>
defineProps({
	phase: { type: String, required: true },
	size: { type: Number, default: 16 },
	label: { type: String, default: '' },
})
</script>

<style scoped>
.moon-icon {
	flex-shrink: 0;
	vertical-align: middle;
}
.moon-icon__dark {
	fill: var(--tp-moon-shadow);
}
.moon-icon__lit {
	fill: var(--tp-moonlight);
}
.moon-icon__rim {
	fill: none;
	stroke: var(--tp-night);
	stroke-width: 1;
}
</style>
