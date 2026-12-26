<template>
	<div class="bubble-wrap">
		<div class="tg__bubble" :class="{ 'tg__bubble--empty': !html && !media && !poll }">
			<template v-if="media">
				<img v-if="imageSrc"
					class="tg__image"
					:src="imageSrc"
					alt=""
					@error="imageFailed = true">
				<div v-else class="tg__file">
					<span class="tg__file-icon"><component :is="fileIcon" :size="22" /></span>
					<span class="tg__file-name">{{ media.name }}</span>
				</div>
			</template>

			<div v-if="poll" class="tg__poll">
				<p class="tg__poll-question">
					{{ poll.question || 'Frage der Umfrage' }}
				</p>
				<p class="tg__poll-kind">
					{{ poll.quiz ? 'Quiz' : 'Umfrage' }}{{ poll.multiple ? ', mehrere Antworten' : '' }}
				</p>
				<ul class="tg__poll-options">
					<li v-for="(o, i) in poll.options" :key="i" :class="{ 'tg__poll-correct': poll.quiz && poll.correct === i }">
						<span class="tg__poll-dot" :class="{ 'tg__poll-dot--square': poll.multiple }" aria-hidden="true" />
						<span>{{ o || `Antwort ${i + 1}` }}</span>
					</li>
				</ul>
			</div>
			<template v-else>
				<div v-if="html" class="tg__text" v-html="previewHtml" />
				<div v-else-if="!media" class="tg__text tg__text--empty">
					{{ emptyText }}
				</div>
			</template>

			<div class="tg__meta">
				<IconTimer v-if="deleteAfter" :size="13" :title="`Wird nach ${deleteAfter} gelöscht`" />
				<IconPin v-if="pin" :size="13" title="Wird angepinnt" />
				<IconBellOff v-if="silent" :size="13" title="Stumm" />
				<IconShield v-if="protect" :size="13" title="Weiterleiten verhindert" />
				<span class="tp-tabular">{{ timeLabel }}</span>
			</div>
		</div>
		<div v-if="buttons && buttons.length" class="tg__keyboard">
			<div v-for="(row, r) in buttons" :key="r" class="tg__kb-row">
				<a v-for="(b, i) in row"
					:key="i"
					class="tg__kb-button"
					:href="b.url"
					target="_blank"
					rel="noopener noreferrer"
					:title="b.url">
					<span>{{ b.text }}</span>
					<IconOpen :size="12" class="tg__kb-icon" />
				</a>
			</div>
		</div>
	</div>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { generateUrl } from '@nextcloud/router'
import IconBellOff from 'vue-material-design-icons/BellOff.vue'
import IconFile from 'vue-material-design-icons/FileOutline.vue'
import IconImage from 'vue-material-design-icons/ImageOutline.vue'
import IconMusic from 'vue-material-design-icons/Music.vue'
import IconOpen from 'vue-material-design-icons/ArrowTopRight.vue'
import IconPin from 'vue-material-design-icons/Pin.vue'
import IconShield from 'vue-material-design-icons/ShieldLock.vue'
import IconTimer from 'vue-material-design-icons/TimerSandComplete.vue'
import IconVideo from 'vue-material-design-icons/Video.vue'
import { telegramHtmlToPreview } from '../utils.js'

const props = defineProps({
	html: { type: String, default: '' },
	/** { name, fileId?, mime?, kind?, url? } */
	media: { type: Object, default: null },
	/** Zeilen mit Knöpfen [[{ text, url }]] */
	buttons: { type: Array, default: () => [] },
	/** { question, options, quiz, correct, multiple } */
	poll: { type: Object, default: null },
	timeLabel: { type: String, default: '' },
	silent: { type: Boolean, default: false },
	pin: { type: Boolean, default: false },
	protect: { type: Boolean, default: false },
	deleteAfter: { type: String, default: '' },
	emptyText: { type: String, default: 'Hier erscheint die Vorschau.' },
})

const imageFailed = ref(false)
watch(() => [props.media?.fileId, props.media?.url], () => { imageFailed.value = false })

const previewHtml = computed(() => telegramHtmlToPreview(props.html))
const mime = computed(() => props.media?.mime || '')
const isImage = computed(() => !imageFailed.value && (mime.value.startsWith('image/') || /\.(jpe?g|png|webp|gif)$/i.test(props.media?.name || '')))
const imageSrc = computed(() => {
	if (imageFailed.value || !props.media) {
		return null
	}
	if (props.media.url) {
		return props.media.url
	}
	return isImage.value && props.media.fileId
		? generateUrl(`/core/preview?fileId=${props.media.fileId}&x=640&y=640&a=1`)
		: null
})
const fileIcon = computed(() => {
	if (props.media?.kind === 'verseImage') {
		return IconImage
	}
	return mime.value.startsWith('video/') ? IconVideo : (mime.value.startsWith('audio/') ? IconMusic : IconFile)
})
</script>

<style scoped>
.bubble-wrap {
	display: flex;
	flex-direction: column;
	gap: 4px;
	max-width: 100%;
}
.tg__bubble {
	position: relative;
	max-width: 100%;
	overflow: hidden;
	border-radius: 14px 14px 14px 4px;
	background: var(--color-main-background);
	box-shadow: 0 1px 1px rgba(0, 0, 0, 0.12);
}
.tg__image {
	display: block;
	width: 100%;
	max-height: 340px;
	object-fit: cover;
}
.tg__file {
	display: flex;
	align-items: center;
	gap: 10px;
	padding: 10px 12px 0;
}
.tg__file-icon {
	display: inline-flex;
	flex: 0 0 auto;
	align-items: center;
	justify-content: center;
	width: 40px;
	height: 40px;
	border-radius: 50%;
	background: var(--color-primary-element);
	color: var(--color-primary-element-text);
}
.tg__file-name {
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
	font-weight: 600;
}
.tg__text {
	padding: 8px 12px 0;
	white-space: pre-wrap;
	overflow-wrap: anywhere;
	line-height: 1.42;
}
.tg__text--empty {
	color: var(--color-text-maxcontrast);
	font-style: italic;
}
.tg__text :deep(a) {
	color: var(--color-primary-element);
	text-decoration: underline;
}
.tg__text :deep(code) {
	font-family: var(--font-face-monospace, monospace);
	font-size: 0.92em;
	padding: 0 3px;
	border-radius: 4px;
	background: var(--color-background-dark);
}
.tg__text :deep(pre) {
	margin: 4px 0;
	padding: 8px;
	border-radius: 6px;
	background: var(--color-background-dark);
	white-space: pre-wrap;
	font-family: var(--font-face-monospace, monospace);
}
.tg__text :deep(blockquote) {
	margin: 4px 0;
	padding: 2px 8px;
	border-inline-start: 3px solid var(--color-primary-element);
	border-radius: 2px;
	background: var(--color-primary-element-light);
}
.tg__text :deep(.tg-spoiler) {
	border-radius: 3px;
	background: var(--color-text-maxcontrast);
	color: transparent;
	transition: color 0.15s, background 0.15s;
}
.tg__text :deep(.tg-spoiler:hover) {
	color: inherit;
	background: var(--color-background-dark);
}
/* Datum und Uhrzeit, die Telegram in der Zeitzone der Lesenden anzeigt */
.tg__text :deep(.tg-time) {
	text-decoration: underline dotted;
	text-underline-offset: 3px;
}
.tg__poll {
	padding: 10px 12px 0;
}
.tg__poll-question {
	margin: 0;
	font-weight: 600;
	line-height: 1.35;
	white-space: pre-wrap;
	overflow-wrap: anywhere;
}
.tg__poll-kind {
	margin: 2px 0 8px;
	font-size: 0.85em;
	color: var(--color-text-maxcontrast);
}
.tg__poll-options {
	margin: 0;
	padding: 0;
	list-style: none;
}
.tg__poll-options li {
	display: flex;
	align-items: center;
	gap: 10px;
	padding: 6px 0;
	border-top: 1px solid var(--color-border);
}
.tg__poll-dot {
	flex: 0 0 auto;
	width: 16px;
	height: 16px;
	border: 2px solid var(--color-border-dark);
	border-radius: 50%;
}
.tg__poll-dot--square {
	border-radius: 4px;
}
.tg__poll-correct .tg__poll-dot {
	border-color: var(--color-success);
	background: var(--color-success);
}
.tg__meta {
	display: flex;
	justify-content: flex-end;
	align-items: center;
	gap: 4px;
	padding: 2px 10px 6px;
	font-size: 0.78em;
	color: var(--color-text-maxcontrast);
}
.tg__keyboard {
	display: flex;
	flex-direction: column;
	gap: 4px;
}
.tg__kb-row {
	display: flex;
	gap: 4px;
}
.tg__kb-button {
	position: relative;
	display: flex;
	flex: 1 1 0;
	align-items: center;
	justify-content: center;
	min-width: 0;
	min-height: 34px;
	padding: 4px 18px;
	border-radius: 8px;
	background: color-mix(in srgb, var(--color-main-background) 55%, transparent);
	color: var(--color-main-text);
	font-weight: 600;
	font-size: 0.92em;
	text-align: center;
	backdrop-filter: blur(2px);
}
.tg__kb-button span {
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}
.tg__kb-button:hover,
.tg__kb-button:focus-visible {
	background: var(--color-main-background);
}
.tg__kb-icon {
	position: absolute;
	top: 3px;
	right: 4px;
	opacity: 0.7;
}
@media (prefers-reduced-motion: reduce) {
	.tg__text :deep(.tg-spoiler) {
		transition: none;
	}
}
</style>
