<template>
	<div class="btns">
		<ul v-if="modelValue.length" class="btns__list">
			<li v-for="(b, i) in modelValue" :key="i" class="btns__row">
				<input :value="b.text"
					type="text"
					maxlength="64"
					class="btns__text"
					:aria-label="`Beschriftung Knopf ${i + 1}`"
					placeholder="Beschriftung"
					@input="set(i, 'text', $event.target.value)">
				<input :value="b.url"
					type="url"
					class="btns__url"
					:aria-label="`Link Knopf ${i + 1}`"
					placeholder="https://…"
					@input="set(i, 'url', $event.target.value)">
				<label class="btns__row-toggle" :title="i === 0 ? '' : 'In einer neuen Zeile beginnen'">
					<input :checked="!!b.newRow"
						type="checkbox"
						:disabled="i === 0"
						@change="set(i, 'newRow', $event.target.checked)">
					<span>neue Zeile</span>
				</label>
				<NcButton variant="tertiary" :aria-label="`Knopf ${i + 1} entfernen`" @click="remove(i)">
					<template #icon>
						<IconClose :size="18" />
					</template>
				</NcButton>
			</li>
		</ul>
		<NcButton v-if="modelValue.length < max" @click="add">
			<template #icon>
				<IconPlus :size="18" />
			</template>
			Knopf hinzufügen
		</NcButton>
	</div>
</template>

<script setup>
import NcButton from '@nextcloud/vue/components/NcButton'
import IconClose from 'vue-material-design-icons/Close.vue'
import IconPlus from 'vue-material-design-icons/Plus.vue'

const props = defineProps({
	modelValue: { type: Array, default: () => [] },
	max: { type: Number, default: 8 },
})
const emit = defineEmits(['update:modelValue'])

function set(i, key, value) {
	const list = props.modelValue.map(b => ({ ...b }))
	list[i][key] = value
	emit('update:modelValue', list)
}
function add() {
	emit('update:modelValue', [...props.modelValue, { text: '', url: 'https://', newRow: false }])
}
function remove(i) {
	emit('update:modelValue', props.modelValue.filter((_, j) => j !== i))
}
</script>

<style scoped>
.btns {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	gap: 8px;
}
.btns__list {
	display: flex;
	flex-direction: column;
	gap: 6px;
	width: 100%;
	margin: 0;
	padding: 0;
	list-style: none;
}
.btns__row {
	display: grid;
	grid-template-columns: minmax(100px, 1fr) minmax(160px, 2fr) auto auto;
	align-items: center;
	gap: 6px;
}
.btns__row input[type='text'],
.btns__row input[type='url'] {
	width: 100%;
	margin: 0;
}
.btns__row-toggle {
	display: inline-flex;
	align-items: center;
	gap: 4px;
	font-size: 0.9em;
	color: var(--color-text-maxcontrast);
	white-space: nowrap;
}
@media (max-width: 600px) {
	.btns__row {
		grid-template-columns: 1fr auto;
	}
	.btns__url {
		grid-column: 1 / -1;
		grid-row: 2;
	}
}
</style>
