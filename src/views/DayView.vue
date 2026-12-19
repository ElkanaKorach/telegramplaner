<template>
	<div class="tp-page dayview">
		<header class="tp-page__header">
			<h2 class="tp-page__title">
				Tagesvorschau
			</h2>
			<div class="dayview__nav">
				<NcButton variant="tertiary" aria-label="Vorheriger Tag" @click="shift(-1)">
					<template #icon>
						<IconPrev :size="20" />
					</template>
				</NcButton>
				<input v-model="date"
					class="dayview__date"
					type="date"
					aria-label="Tag">
				<NcButton variant="tertiary" aria-label="Nächster Tag" @click="shift(1)">
					<template #icon>
						<IconNext :size="20" />
					</template>
				</NcButton>
				<NcButton v-if="date !== today" variant="tertiary" @click="date = today">
					Heute
				</NcButton>
			</div>
			<select v-if="store.channels.length > 1" v-model="channelId" class="dayview__channel" aria-label="Kanal">
				<option :value="null">
					Alle Kanäle
				</option>
				<option v-for="c in store.channels" :key="c.id" :value="c.id">
					{{ c.name }}
				</option>
			</select>
		</header>

		<p class="dayview__intro tp-muted">
			So sieht der Kanal am {{ longDate }} aus: alle geplanten Posts in der Reihenfolge, in der sie gesendet werden,
			mit Platzhaltern und Bausteinen für diesen Tag.
		</p>

		<div v-if="loading && !data" class="dayview__loading">
			<NcLoadingIcon :size="32" />
		</div>
		<p v-else-if="error" class="dayview__error">
			{{ error }}
		</p>
		<NcEmptyContent v-else-if="data && !data.items.length"
			name="An diesem Tag ist nichts geplant"
			:description="`Für den ${longDate} gibt es in ${channelId ? 'diesem Kanal' : 'deinen Kanälen'} keinen Termin.`">
			<template #icon>
				<IconChat />
			</template>
			<template #action>
				<NcButton @click="planHere">
					Post für diesen Tag planen
				</NcButton>
			</template>
		</NcEmptyContent>

		<div v-else-if="data" class="chats" :class="{ 'chats--single': groups.length === 1 }">
			<section v-for="g in groups" :key="g.channelId" class="chat" :aria-label="`Kanal ${g.channelName}`">
				<header class="chat__head">
					<span class="chat__avatar" :style="{ background: channelColor(g.channelId), color: '#fff' }" aria-hidden="true">{{ initialOf(g.channelName) }}</span>
					<span class="chat__name">{{ g.channelName }}</span>
					<span class="tp-muted">{{ g.items.length === 1 ? '1 Post' : `${g.items.length} Posts` }}</span>
				</header>
				<ol class="chat__list">
					<li v-for="item in g.items" :key="item.postId + '-' + item.timestamp" class="chat__msg">
						<TelegramBubble :html="item.poll ? '' : item.html"
							:media="mediaOf(item)"
							:buttons="item.buttons"
							:poll="item.poll"
							:time-label="fmtTime(item.timestamp, tz)"
							:silent="item.silent"
							:pin="item.pin"
							:protect="item.protect"
							:delete-after="item.deleteAfter ? deleteLabel(item.deleteAfter) : ''" />
						<div class="chat__meta">
							<a :href="postUrl(item.postId)" class="chat__title" @click.prevent="go('edit', item.postId)">{{ item.title }}</a>
							<span v-if="item.approval === 'pending'" class="chat__flag chat__flag--pending">wartet auf Freigabe</span>
							<span v-else-if="item.approval === 'rejected'" class="chat__flag chat__flag--rejected">abgelehnt</span>
							<span v-if="item.random" class="tp-muted">Zufallsauswahl: Beispiel</span>
						</div>
						<p v-for="n in item.notes" :key="n" class="chat__note">
							{{ n }}
						</p>
					</li>
				</ol>
			</section>
		</div>
	</div>
</template>

<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { generateUrl } from '@nextcloud/router'
import IconChat from 'vue-material-design-icons/ChatOutline.vue'
import IconNext from 'vue-material-design-icons/ChevronRight.vue'
import IconPrev from 'vue-material-design-icons/ChevronLeft.vue'

import TelegramBubble from '../components/TelegramBubble.vue'
import { api, errorMessage } from '../api.js'
import { go, newPostWith, store, timezone } from '../store.js'
import { fmtTime, todayIso, channelColor, initialOf } from '../utils.js'

const today = todayIso(timezone())
const date = ref(new URLSearchParams(window.location.search).get('date') || today)
const channelId = ref(null)
const data = ref(null)
const loading = ref(false)
const error = ref('')

const tz = computed(() => data.value?.timezone || timezone())
const longDate = computed(() => {
	const [y, m, d] = date.value.split('-').map(Number)
	if (!y) {
		return date.value
	}
	return new Date(Date.UTC(y, m - 1, d, 12)).toLocaleDateString('de-DE', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' })
})

const groups = computed(() => {
	const map = new Map()
	for (const item of data.value?.items || []) {
		if (!map.has(item.channelId)) {
			map.set(item.channelId, { channelId: item.channelId, channelName: item.channelName, items: [] })
		}
		map.get(item.channelId).items.push(item)
	}
	return [...map.values()]
})

function mediaOf(item) {
	const m = item.media
	if (!m) {
		return null
	}
	if (m.kind === 'verseImage') {
		return { kind: 'verseImage', name: m.name }
	}
	return { name: m.name, fileId: m.fileId, mime: m.mime || '' }
}

function deleteLabel(minutes) {
	return minutes < 60 ? `${minutes} Min.` : `${Math.round(minutes / 60)} Std.`
}

function postUrl(id) {
	return generateUrl(`/apps/telegramplaner/post/${id}`)
}

function shift(days) {
	const [y, m, d] = date.value.split('-').map(Number)
	const next = new Date(Date.UTC(y, m - 1, d + days, 12))
	date.value = next.toISOString().slice(0, 10)
}

function planHere() {
	newPostWith({
		channelId: channelId.value || undefined,
		schedule: { type: 'once', date: date.value, start: date.value },
	})
}

let request = 0
async function load() {
	if (!/^\d{4}-\d{2}-\d{2}$/.test(date.value)) {
		return
	}
	const id = ++request
	loading.value = true
	error.value = ''
	try {
		const result = await api.day(date.value, channelId.value)
		if (id === request) {
			data.value = result
		}
	} catch (e) {
		if (id === request) {
			error.value = errorMessage(e)
		}
	} finally {
		if (id === request) {
			loading.value = false
		}
	}
}

watch([date, channelId], load)
onMounted(load)
</script>

<style scoped>
.dayview__nav {
	display: flex;
	align-items: center;
	gap: 2px;
}
.dayview__date {
	margin: 0;
	min-height: var(--default-clickable-area, 44px);
}
.dayview__channel {
	margin: 0;
	min-width: 180px;
}
.dayview__intro {
	max-width: 75ch;
	margin: -8px 0 20px 40px;
	line-height: 1.5;
}
.dayview__loading {
	display: flex;
	justify-content: center;
	padding: 48px;
}
.dayview__error {
	color: var(--color-error-text, var(--color-error));
}
.chats {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(320px, 1fr));
	gap: 20px;
	align-items: start;
}
.chats--single {
	grid-template-columns: minmax(0, 460px);
}
.chat {
	padding: 14px;
	border-radius: var(--border-radius-large, 12px);
	background-color: var(--tp-chat);
	background-image: radial-gradient(circle at 1px 1px, rgba(127, 127, 127, 0.18) 1px, transparent 0);
	background-size: 14px 14px;
}
.chat__head {
	display: flex;
	align-items: center;
	gap: 8px;
	margin-bottom: 12px;
}
.chat__avatar {
	display: inline-flex;
	align-items: center;
	justify-content: center;
	width: 30px;
	height: 30px;
	border-radius: 50%;
	background: var(--color-primary-element);
	color: var(--color-primary-element-text);
	font-weight: 600;
}
.chat__name {
	flex: 1 1 auto;
	font-weight: 600;
}
.chat__list {
	display: flex;
	flex-direction: column;
	gap: 16px;
	margin: 0;
	padding: 0;
	list-style: none;
}
.chat__msg {
	display: flex;
	flex-direction: column;
	gap: 4px;
	max-width: 420px;
}
.chat__meta {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 4px 8px;
	padding: 0 4px;
	font-size: 0.85em;
}
.chat__title {
	color: var(--color-main-text);
	text-decoration: underline;
	text-decoration-color: var(--color-border-dark);
}
.chat__flag {
	padding: 0 6px;
	border-radius: var(--border-radius-pill, 999px);
}
.chat__flag--pending {
	background: color-mix(in srgb, var(--color-warning) 16%, transparent);
	color: var(--color-warning-text, var(--color-main-text));
	font-weight: 600;
}
.chat__flag--rejected {
	background: color-mix(in srgb, var(--color-error) 14%, transparent);
	color: var(--color-error-text, var(--color-error));
	font-weight: 600;
}
.chat__note {
	margin: 0;
	padding: 0 4px;
	font-size: 0.85em;
	color: var(--color-warning-text, var(--color-warning));
}
@media (max-width: 700px) {
	.dayview__intro {
		margin-left: 0;
	}
}
</style>
