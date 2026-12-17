<template>
	<div class="topics">
		<label :for="inputId" class="topics__label">{{ label }}</label>
		<div class="topics__box" @click="focus">
			<span v-for="(t, i) in modelValue" :key="t" class="topics__chip">
				{{ t }}
				<button type="button"
					class="topics__remove"
					:aria-label="`Thema ${t} entfernen`"
					@click.stop="remove(i)">
					<IconClose :size="14" />
				</button>
			</span>
			<input :id="inputId"
				ref="input"
				v-model="draft"
				class="topics__input"
				type="text"
				maxlength="40"
				:list="listId"
				:placeholder="modelValue.length ? '' : placeholder"
				:disabled="modelValue.length >= max"
				@keydown="onKey"
				@change="addIfKnown"
				@blur="add">
		</div>
		<datalist :id="listId">
			<option v-for="s in suggestions" :key="s" :value="s" />
		</datalist>
	</div>
</template>

<script setup>
import { computed, ref } from 'vue'
import IconClose from 'vue-material-design-icons/Close.vue'

const props = defineProps({
	modelValue: { type: Array, default: () => [] },
	options: { type: Array, default: () => [] },
	label: { type: String, default: 'Themen' },
	placeholder: { type: String, default: 'Thema eingeben und Enter drücken' },
	max: { type: Number, default: 10 },
})
const emit = defineEmits(['update:modelValue'])

const uid = Math.random().toString(36).slice(2, 8)
const inputId = `topics-${uid}`
const listId = `topics-list-${uid}`
const input = ref(null)
const draft = ref('')

const suggestions = computed(() => {
	const taken = new Set(props.modelValue.map(t => t.toLowerCase()))
	return props.options.filter(o => !taken.has(o.toLowerCase()))
})

function focus() {
	input.value?.focus()
}

function add() {
	const value = draft.value.trim().replace(/,$/, '').trim()
	draft.value = ''
	if (value === '' || props.modelValue.length >= props.max) {
		return
	}
	if (props.modelValue.some(t => t.toLowerCase() === value.toLowerCase())) {
		return
	}
	const known = props.options.find(o => o.toLowerCase() === value.toLowerCase())
	emit('update:modelValue', [...props.modelValue, known || value])
}

function addIfKnown() {
	if (props.options.some(o => o.toLowerCase() === draft.value.trim().toLowerCase())) {
		add()
	}
}

function remove(i) {
	const list = [...props.modelValue]
	list.splice(i, 1)
	emit('update:modelValue', list)
}

function onKey(event) {
	if (event.key === 'Enter' || event.key === ',') {
		event.preventDefault()
		add()
	} else if (event.key === 'Backspace' && draft.value === '' && props.modelValue.length) {
		remove(props.modelValue.length - 1)
	}
}
</script>

<style scoped>
.topics {
	display: flex;
	flex-direction: column;
	gap: 4px;
}
.topics__label {
	font-size: 0.9em;
	color: var(--color-text-maxcontrast);
}
.topics__box {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 6px;
	min-height: var(--default-clickable-area, 44px);
	padding: 4px 8px;
	border: 2px solid var(--color-border-maxcontrast);
	border-radius: var(--border-radius-element, 8px);
	background: var(--color-main-background);
	cursor: text;
}
.topics__box:focus-within {
	border-color: var(--color-primary-element);
}
.topics__chip {
	display: inline-flex;
	align-items: center;
	gap: 2px;
	padding: 2px 4px 2px 10px;
	border-radius: var(--border-radius-pill, 999px);
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
	font-size: 0.92em;
}
.topics__remove {
	display: inline-flex;
	align-items: center;
	justify-content: center;
	width: 22px;
	min-width: 22px;
	height: 22px;
	min-height: 22px;
	margin: 0;
	padding: 0;
	border: none;
	border-radius: 50%;
	background: transparent;
	color: inherit;
}
.topics__remove:hover,
.topics__remove:focus-visible {
	background: rgba(127, 127, 127, 0.2);
}
.topics__input {
	flex: 1 1 140px;
	min-width: 100px;
	height: 32px;
	min-height: 32px;
	margin: 0;
	padding: 0 4px;
	border: none !important;
	background: transparent;
	box-shadow: none !important;
	outline: none;
}
</style>
