<template>
	<div class="pills" role="group" :aria-label="label">
		<button v-for="option in options"
			:key="option.value"
			type="button"
			class="pills__item"
			:class="{ 'pills__item--on': modelValue.includes(option.value) }"
			:aria-pressed="modelValue.includes(option.value) ? 'true' : 'false'"
			:title="option.long"
			@click="toggle(option.value)">
			{{ option.short }}
		</button>
	</div>
</template>

<script setup>
const props = defineProps({
	modelValue: { type: Array, required: true },
	options: { type: Array, required: true },
	label: { type: String, required: true },
})
const emit = defineEmits(['update:modelValue'])

function toggle(value) {
	const set = new Set(props.modelValue)
	if (set.has(value)) {
		set.delete(value)
	} else {
		set.add(value)
	}
	emit('update:modelValue', [...set].sort((a, b) => a - b))
}
</script>

<style scoped>
.pills {
	display: flex;
	flex-wrap: wrap;
	gap: 6px;
}
.pills__item {
	min-width: 44px;
	min-height: 36px;
	margin: 0;
	padding: 0 10px;
	border: 1px solid var(--color-border-dark);
	border-radius: var(--border-radius-element, 8px);
	background: var(--color-main-background);
	color: var(--color-main-text);
	font-weight: normal;
	cursor: pointer;
}
.pills__item:hover {
	background: var(--color-background-hover);
}
.pills__item--on,
.pills__item--on:hover {
	background: var(--color-primary-element);
	border-color: var(--color-primary-element);
	color: var(--color-primary-element-text);
	font-weight: bold;
}
.pills__item:focus-visible {
	outline: 2px solid var(--color-main-text);
	outline-offset: 2px;
}
</style>
