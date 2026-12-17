<template>
	<div class="message">
		<div class="message__bar" role="toolbar" aria-label="Formatierung">
			<template v-if="parseMode === 'HTML' && formatting">
				<NcButton v-for="tool in tools"
					:key="tool.tag"
					variant="tertiary"
					size="small"
					:aria-label="tool.label + (tool.key ? ` (Strg+${tool.key.toUpperCase()})` : '')"
					:title="tool.label + (tool.key ? ` (Strg+${tool.key.toUpperCase()})` : '')"
					@click="wrap(tool)">
					<template #icon>
						<component :is="tool.icon" :size="18" />
					</template>
				</NcButton>
				<NcButton variant="tertiary" size="small" aria-label="Link (Strg+K)" title="Link (Strg+K)" @click="openLink">
					<template #icon>
						<IconLink :size="18" />
					</template>
				</NcButton>
				<span class="message__sep" aria-hidden="true" />
			</template>
			<NcActions :force-name="true" menu-name="Platzhalter" :inline="0">
				<template #icon>
					<IconBraces :size="18" />
				</template>
				<NcActionButton v-for="p in placeholders"
					:key="p.key"
					close-after-click
					:description="p.label"
					@click="insert(p.key)">
					{{ p.key }}
				</NcActionButton>
			</NcActions>
			<span class="message__spacer" />
			<NcCheckboxRadioSwitch v-if="formatting"
				:model-value="parseMode === 'HTML'"
				type="switch"
				@update:model-value="$emit('update:parseMode', $event ? 'HTML' : 'plain')">
				Formatierung
			</NcCheckboxRadioSwitch>
		</div>

		<textarea ref="area"
			:value="modelValue"
			class="message__text"
			rows="9"
			aria-label="Text des Posts"
			:placeholder="placeholderText"
			@input="$emit('update:modelValue', $event.target.value)"
			@keydown="shortcut" />

		<div class="message__foot">
			<span class="tp-muted">
				<template v-if="!formatting">Umfragefragen werden ohne Formatierung gesendet.</template>
				<template v-else-if="parseMode === 'HTML'">Telegram-HTML: &lt;b&gt;, &lt;i&gt;, &lt;u&gt;, &lt;s&gt;, &lt;a href&gt;, &lt;code&gt;, &lt;pre&gt;, &lt;blockquote&gt;</template>
				<template v-else>Der Text wird ohne Formatierung gesendet.</template>
			</span>
			<span class="message__count tp-tabular" :class="{ 'message__count--over': length > limit, 'message__count--near': length > limit * 0.9 && length <= limit }">
				{{ length }} / {{ limit }}
				<template v-if="hasMedia && length > 1024">(Text folgt als eigene Nachricht)</template>
			</span>
		</div>

		<NcDialog v-model:open="linkOpen"
			name="Link einfügen"
			size="small"
			:buttons="linkButtons"
			is-form
			@submit="insertLink">
			<div class="message__link">
				<NcTextField ref="linkInput" v-model="linkUrl" label="Adresse (https://…)" type="url" />
				<NcTextField v-model="linkText" label="Angezeigter Text" />
			</div>
		</NcDialog>
	</div>
</template>

<script setup>
import { computed, nextTick, ref } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { loadState } from '@nextcloud/initial-state'
import IconBold from 'vue-material-design-icons/FormatBold.vue'
import IconBraces from 'vue-material-design-icons/CodeBraces.vue'
import IconCode from 'vue-material-design-icons/CodeTags.vue'
import IconItalic from 'vue-material-design-icons/FormatItalic.vue'
import IconLink from 'vue-material-design-icons/Link.vue'
import IconQuote from 'vue-material-design-icons/FormatQuoteClose.vue'
import IconSpoiler from 'vue-material-design-icons/EyeOff.vue'
import IconStrike from 'vue-material-design-icons/FormatStrikethrough.vue'
import IconUnderline from 'vue-material-design-icons/FormatUnderline.vue'

const props = defineProps({
	modelValue: { type: String, required: true },
	parseMode: { type: String, default: 'HTML' },
	length: { type: Number, default: 0 },
	hasMedia: { type: Boolean, default: false },
	limit: { type: Number, default: 4096 },
	formatting: { type: Boolean, default: true },
	placeholderText: { type: String, default: 'Was soll im Kanal erscheinen?' },
})
const emit = defineEmits(['update:modelValue', 'update:parseMode'])

const placeholders = loadState('telegramplaner', 'placeholders', [])

const tools = [
	{ tag: 'b', label: 'Fett', icon: IconBold, key: 'b' },
	{ tag: 'i', label: 'Kursiv', icon: IconItalic, key: 'i' },
	{ tag: 'u', label: 'Unterstrichen', icon: IconUnderline, key: 'u' },
	{ tag: 's', label: 'Durchgestrichen', icon: IconStrike },
	{ tag: 'tg-spoiler', label: 'Spoiler (verdeckt)', icon: IconSpoiler },
	{ tag: 'code', label: 'Code', icon: IconCode },
	{ tag: 'blockquote', label: 'Zitat', icon: IconQuote },
]

const area = ref(null)
const linkOpen = ref(false)
const linkUrl = ref('')
const linkText = ref('')
let linkRange = [0, 0]

const linkButtons = computed(() => [
	{ label: 'Abbrechen', callback: () => { linkOpen.value = false } },
	{ label: 'Einfügen', type: 'submit', variant: 'primary', disabled: !/^(https?:\/\/|tg:\/\/|mailto:)\S+$/i.test(linkUrl.value.trim()) },
])

function replaceRange(start, end, text, selectFrom, selectTo) {
	const value = props.modelValue
	emit('update:modelValue', value.slice(0, start) + text + value.slice(end))
	nextTick(() => {
		const el = area.value
		if (el) {
			el.focus()
			el.setSelectionRange(selectFrom, selectTo)
		}
	})
}

function wrap(tool) {
	const el = area.value
	const start = el.selectionStart
	const end = el.selectionEnd
	const selected = props.modelValue.slice(start, end)
	const open = `<${tool.tag}>`
	const close = `</${tool.tag}>`
	replaceRange(start, end, open + selected + close, start + open.length, start + open.length + selected.length)
}

function insert(text) {
	const el = area.value
	const start = el ? el.selectionStart : props.modelValue.length
	const end = el ? el.selectionEnd : start
	replaceRange(start, end, text, start + text.length, start + text.length)
}

function openLink() {
	const el = area.value
	linkRange = [el.selectionStart, el.selectionEnd]
	linkText.value = props.modelValue.slice(linkRange[0], linkRange[1])
	linkUrl.value = /^https?:\/\//.test(linkText.value) ? linkText.value : 'https://'
	linkOpen.value = true
}

function insertLink() {
	const url = linkUrl.value.trim().replace(/"/g, '%22')
	const text = (linkText.value || url).replace(/</g, '&lt;')
	const html = `<a href="${url}">${text}</a>`
	linkOpen.value = false
	replaceRange(linkRange[0], linkRange[1], html, linkRange[0] + html.length, linkRange[0] + html.length)
}

function shortcut(event) {
	if (!(event.ctrlKey || event.metaKey) || props.parseMode !== 'HTML') {
		return
	}
	const key = event.key.toLowerCase()
	if (key === 'k') {
		event.preventDefault()
		openLink()
		return
	}
	const tool = tools.find(t => t.key === key)
	if (tool) {
		event.preventDefault()
		wrap(tool)
	}
}
</script>

<style scoped>
.message {
	display: flex;
	flex-direction: column;
	gap: 6px;
}
.message__bar {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 2px;
}
.message__sep {
	width: 1px;
	height: 22px;
	margin: 0 6px;
	background: var(--color-border-dark);
}
.message__spacer {
	flex: 1 1 auto;
}
.message__text {
	width: 100%;
	min-height: 200px;
	margin: 0;
	padding: 12px;
	resize: vertical;
	font-family: inherit;
	font-size: 1em;
	line-height: 1.5;
	border-radius: var(--border-radius-large, 12px);
}
.message__foot {
	display: flex;
	flex-wrap: wrap;
	justify-content: space-between;
	gap: 4px 12px;
	font-size: 0.88em;
}
.message__count--near {
	color: var(--color-warning-text, var(--color-warning));
	font-weight: 600;
}
.message__count--over {
	color: var(--color-error-text, var(--color-error));
	font-weight: 600;
}
.message__link {
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding-bottom: 8px;
}
</style>
