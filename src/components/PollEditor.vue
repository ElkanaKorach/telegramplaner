<template>
	<div class="poll">
		<p class="poll__hint tp-muted">
			Der Text oben ist die Frage (höchstens 300 Zeichen, ohne Formatierung). In Kanälen sind Umfragen immer anonym.
		</p>
		<ol class="poll__options">
			<li v-for="(o, i) in modelValue.options" :key="i" class="poll__option">
				<input v-if="modelValue.quiz"
					type="radio"
					name="poll-correct"
					:checked="modelValue.correct === i"
					:aria-label="`Antwort ${i + 1} ist richtig`"
					@change="update({ correct: i })">
				<input :value="o"
					type="text"
					maxlength="100"
					:placeholder="`Antwort ${i + 1}`"
					:aria-label="`Antwort ${i + 1}`"
					@input="setOption(i, $event.target.value)">
				<NcButton v-if="modelValue.options.length > 2"
					variant="tertiary"
					:aria-label="`Antwort ${i + 1} entfernen`"
					@click="removeOption(i)">
					<template #icon>
						<IconClose :size="18" />
					</template>
				</NcButton>
			</li>
		</ol>
		<NcButton v-if="modelValue.options.length < 10" @click="update({ options: [...modelValue.options, ''] })">
			<template #icon>
				<IconPlus :size="18" />
			</template>
			Antwort hinzufügen
		</NcButton>
		<div class="poll__settings">
			<NcCheckboxRadioSwitch :model-value="modelValue.quiz" type="switch" @update:model-value="update({ quiz: $event, multiple: false })">
				Quiz mit richtiger Antwort
			</NcCheckboxRadioSwitch>
			<NcCheckboxRadioSwitch v-if="!modelValue.quiz" :model-value="modelValue.multiple" type="switch" @update:model-value="update({ multiple: $event })">
				Mehrere Antworten erlaubt
			</NcCheckboxRadioSwitch>
			<NcCheckboxRadioSwitch :model-value="modelValue.save !== false" type="switch" @update:model-value="update({ save: $event })">
				Ergebnis nach dem Schließen in Nextcloud speichern
			</NcCheckboxRadioSwitch>
		</div>
		<NcTextField v-if="modelValue.quiz"
			:model-value="modelValue.explanation"
			label="Erklärung nach dem Antworten (optional)"
			:maxlength="200"
			@update:model-value="update({ explanation: $event })" />
		<label class="poll__close">
			<span>Umfrage schließen</span>
			<select :value="modelValue.closeHours" @change="update({ closeHours: Number($event.target.value) })">
				<option v-for="c in closeOptions" :key="c.value" :value="c.value">
					{{ c.label }}
				</option>
			</select>
		</label>
		<p v-if="modelValue.save !== false" class="poll__hint tp-muted">
			Die Stimmen erscheinen im Verlauf unter „Umfragen“. Beim Schließen landet eine Tabelle unter „Telegram-Planer/Umfragen“ in deinen Dateien.
		</p>
	</div>
</template>

<script setup>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import IconClose from 'vue-material-design-icons/Close.vue'
import IconPlus from 'vue-material-design-icons/Plus.vue'

const props = defineProps({
	modelValue: { type: Object, required: true },
})
const emit = defineEmits(['update:modelValue'])

const closeOptions = [
	{ value: 0, label: 'nie (bleibt offen)' },
	{ value: 1, label: 'nach 1 Stunde' },
	{ value: 6, label: 'nach 6 Stunden' },
	{ value: 24, label: 'nach 1 Tag' },
	{ value: 72, label: 'nach 3 Tagen' },
	{ value: 168, label: 'nach 1 Woche' },
]

function update(changes) {
	emit('update:modelValue', { ...props.modelValue, ...changes })
}
function setOption(i, value) {
	const options = [...props.modelValue.options]
	options[i] = value
	update({ options })
}
function removeOption(i) {
	const options = props.modelValue.options.filter((_, j) => j !== i)
	const correct = Math.min(props.modelValue.correct || 0, options.length - 1)
	update({ options, correct })
}
</script>

<style scoped>
.poll {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	gap: 10px;
}
.poll__hint {
	margin: 0;
	line-height: 1.45;
}
.poll__options {
	display: flex;
	flex-direction: column;
	gap: 6px;
	width: 100%;
	max-width: 520px;
	margin: 0;
	padding: 0;
	list-style: none;
}
.poll__option {
	display: flex;
	align-items: center;
	gap: 6px;
}
.poll__option input[type='text'] {
	flex: 1 1 auto;
	margin: 0;
}
.poll__settings {
	display: flex;
	flex-direction: column;
}
.poll__close {
	display: inline-flex;
	align-items: center;
	gap: 8px;
}
.poll__close select {
	margin: 0;
}
</style>
