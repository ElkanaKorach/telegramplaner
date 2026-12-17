<template>
	<div class="tp-page log">
		<header class="tp-page__header">
			<h2 class="tp-page__title">
				Verlauf
			</h2>
			<NcButton v-if="entries.length && ownsChannel" variant="tertiary" @click="clear">
				<template #icon>
					<IconDelete :size="20" />
				</template>
				Verlauf leeren
			</NcButton>
		</header>

		<div class="log__search">
			<NcTextField v-model="query"
				class="log__query"
				label="Gesendete Posts durchsuchen"
				placeholder="z. B. Laubhütten oder Joh 3,16"
				trailing-button-icon="close"
				:show-trailing-button="query !== ''"
				@trailing-button-click="query = ''">
				<template #icon>
					<IconMagnify :size="20" />
				</template>
			</NcTextField>
			<select v-if="store.channels.length > 1" v-model="channelId" class="log__channel-filter" aria-label="Kanal">
				<option :value="null">
					Alle Kanäle
				</option>
				<option v-for="c in store.channels" :key="c.id" :value="c.id">
					{{ c.name }}
				</option>
			</select>
		</div>
		<p v-if="query.trim()" class="tp-muted log__hint">
			{{ total === 1 ? '1 Treffer' : `${total} Treffer` }} im Text, Titel und Hinweis. Alle Suchwörter müssen vorkommen.
			Die Suche steht auch in der Nextcloud-Suche oben rechts zur Verfügung.
		</p>

		<div class="log__filters" role="group" aria-label="Nach Ergebnis filtern">
			<button v-for="f in filters"
				:key="f.id"
				type="button"
				class="log__filter"
				:class="{ 'log__filter--on': status === f.id }"
				:aria-pressed="status === f.id ? 'true' : 'false'"
				@click="status = f.id">
				{{ f.label }}
			</button>
		</div>

		<div v-if="loading && entries.length === 0" class="log__loading">
			<NcLoadingIcon :size="32" />
		</div>
		<p v-else-if="entries.length === 0" class="tp-muted">
			{{ query.trim() ? 'Nichts gefunden.' : (status ? 'Keine Einträge mit diesem Ergebnis.' : 'Hier erscheint jede Sendung, sobald der erste Post verschickt wurde.') }}
		</p>

		<table v-else class="log__table">
			<thead>
				<tr>
					<th scope="col">
						Zeitpunkt
					</th>
					<th scope="col">
						Post
					</th>
					<th scope="col">
						Ergebnis
					</th>
					<th scope="col">
						Hinweis
					</th>
				</tr>
			</thead>
			<tbody>
				<tr v-for="e in entries"
					:id="'log-' + e.id"
					:key="e.id"
					:class="{ 'log__row--focus': focusId === e.id }">
					<td class="tp-tabular log__time">
						{{ fmtDateTimeShort(e.sentAt, tz) }}
						<span v-if="e.occurrence && Math.abs(e.occurrence - e.sentAt) > 120 && !e.manual" class="tp-muted log__planned">
							geplant {{ fmtDateTimeShort(e.occurrence, tz) }}
						</span>
					</td>
					<td>
						<a v-if="postExists(e.postId)" href="#" @click.prevent="go('edit', e.postId)">{{ e.postTitle }}</a>
						<span v-else>{{ e.postTitle }}</span>
						<span v-if="e.manual" class="tp-muted"> (von Hand{{ e.actorName ? ': ' + e.actorName : '' }})</span>
						<span v-if="e.channelName" class="tp-muted log__channel">{{ e.channelName }}</span>
						<span v-if="e.detail" class="log__detail">{{ e.detail }}</span>
						<span v-if="e.topics && e.topics.length" class="log__topics">
							<span v-for="t in e.topics" :key="t" class="log__topic">{{ t }}</span>
						</span>
						<!-- eslint-disable-next-line vue/no-v-html -->
						<span v-if="query.trim() && e.content && open !== e.id" class="log__excerpt" v-html="excerpt(e)" />
						<span v-if="e.content || messageUrl(e)" class="log__tools">
							<button v-if="e.content"
								type="button"
								class="log__toggle"
								:aria-expanded="open === e.id ? 'true' : 'false'"
								@click="open = open === e.id ? null : e.id">
								{{ open === e.id ? 'Text ausblenden' : 'Gesendeten Text zeigen' }}
							</button>
							<a v-if="messageUrl(e)"
								:href="messageUrl(e)"
								target="_blank"
								rel="noopener noreferrer">In Telegram öffnen</a>
							<button v-if="e.content && e.status === 'ok'"
								type="button"
								class="log__toggle"
								@click="planAgain(e)">
								Erneut planen
							</button>
						</span>
						<!-- eslint-disable-next-line vue/no-v-html -->
						<div v-if="open === e.id" class="log__content" v-html="preview(e.content)" />
					</td>
					<td>
						<StateChip :log="e.status" />
					</td>
					<td class="log__error">
						{{ e.error }}
					</td>
				</tr>
			</tbody>
		</table>

		<div v-if="entries.length < total" class="log__more">
			<NcButton :disabled="loading" @click="loadMore">
				Ältere Einträge laden
			</NcButton>
		</div>
	</div>
</template>

<script setup>
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { showError, showSuccess } from '@nextcloud/dialogs'
import IconDelete from 'vue-material-design-icons/Delete.vue'
import IconMagnify from 'vue-material-design-icons/Magnify.vue'

import StateChip from '../components/StateChip.vue'
import { api, errorMessage } from '../api.js'
import { go, newPostWith, store, timezone } from '../store.js'
import { debounce, fmtDateTimeShort, telegramHtmlToPreview } from '../utils.js'

const filters = [
	{ id: '', label: 'Alle' },
	{ id: 'ok', label: 'Gesendet' },
	{ id: 'error', label: 'Fehlgeschlagen' },
	{ id: 'retry', label: 'Wiederholt' },
	{ id: 'skipped', label: 'Verpasst' },
]
const PAGE = 50
const status = ref('')
const entries = ref([])
const total = ref(0)
const loading = ref(false)
const tz = timezone()
const params = new URLSearchParams(window.location.search)
const query = ref(params.get('q') || '')
const channelId = ref(null)
const open = ref(null)
const focusId = ref(params.get('entry') ? Number(params.get('entry')) : null)

function escapeHtml(text) {
	return text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
}

function plain(html) {
	const doc = new DOMParser().parseFromString((html || '').replace(/<br\s*\/?>/gi, '\n'), 'text/html')
	return (doc.body.textContent || '').replace(/\s+/g, ' ').trim()
}

/** Ausschnitt um den ersten Treffer, Suchwörter hervorgehoben. */
function excerpt(e) {
	const text = plain(e.content)
	const words = query.value.trim().toLowerCase().split(/\s+/).filter(Boolean)
	const lower = text.toLowerCase()
	let at = -1
	for (const w of words) {
		const i = lower.indexOf(w)
		if (i !== -1 && (at === -1 || i < at)) {
			at = i
		}
	}
	const start = Math.max(0, at - 60)
	let part = (start > 0 ? '… ' : '') + text.slice(start, start + 180) + (start + 180 < text.length ? ' …' : '')
	part = escapeHtml(part)
	for (const w of words) {
		const re = new RegExp('(' + escapeHtml(w).replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + ')', 'gi')
		part = part.replace(re, '<mark>$1</mark>')
	}
	return part
}

function preview(html) {
	return telegramHtmlToPreview(html)
}

function messageUrl(e) {
	const id = e.messageIds?.[0] ?? e.messageId
	const chat = e.chatId || ''
	if (!id || !chat) {
		return null
	}
	if (chat.startsWith('@')) {
		return `https://t.me/${chat.slice(1)}/${id}`
	}
	if (chat.startsWith('-100')) {
		return `https://t.me/c/${chat.slice(4)}/${id}`
	}
	return null
}

function planAgain(e) {
	newPostWith({ title: e.postTitle, channelId: e.channelId, content: e.content, parseMode: 'HTML' })
}

const postExists = (id) => store.posts.some(p => p.id === id)
const ownsChannel = computed(() => store.channels.some(c => c.isOwner))

async function load(reset = true) {
	loading.value = true
	try {
		const params = { limit: PAGE, offset: reset ? 0 : entries.value.length, status: status.value }
		if (query.value.trim()) {
			params.q = query.value.trim()
		}
		if (channelId.value) {
			params.channelId = channelId.value
		}
		const result = await api.log(params)
		entries.value = reset ? result.entries : entries.value.concat(result.entries)
		total.value = result.total
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		loading.value = false
	}
}

const loadMore = () => load(false)

async function clear() {
	if (!window.confirm('Den Verlauf deiner eigenen Kanäle löschen? Die Posts selbst bleiben erhalten.')) {
		return
	}
	try {
		await api.clearLog()
		await load(true)
		showSuccess('Verlauf geleert')
	} catch (e) {
		showError(errorMessage(e))
	}
}

const search = debounce(() => load(true), 350)
watch(status, () => load(true))
watch(channelId, () => load(true))
watch(query, () => search())
onMounted(async () => {
	if (params.has('q') || params.has('entry')) {
		window.history.replaceState({}, '', window.location.pathname)
	}
	await load(true)
	if (focusId.value) {
		open.value = focusId.value
		await nextTick()
		document.getElementById('log-' + focusId.value)?.scrollIntoView({ block: 'center' })
	}
})
</script>

<style scoped>
.log__search {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-end;
	gap: 12px;
	margin-bottom: 8px;
}
.log__query {
	flex: 1 1 320px;
	max-width: 560px;
}
.log__channel-filter {
	margin: 0;
	min-width: 180px;
}
.log__hint {
	margin: 0 0 8px;
	font-size: 0.9em;
}
.log__topics {
	display: flex;
	flex-wrap: wrap;
	gap: 4px;
	margin-top: 4px;
}
.log__topic {
	padding: 0 6px;
	border-radius: var(--border-radius-pill, 999px);
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
	font-size: 0.8em;
}
.log__excerpt {
	display: block;
	max-width: 52ch;
	overflow-wrap: anywhere;
	margin-top: 4px;
	font-size: 0.9em;
	color: var(--color-text-maxcontrast);
}
.log__excerpt :deep(mark) {
	padding: 0 1px;
	border-radius: 2px;
	background: var(--color-warning);
	color: var(--color-warning-text, #000);
}
.log__tools {
	display: flex;
	flex-wrap: wrap;
	gap: 4px 14px;
	margin-top: 4px;
	font-size: 0.88em;
}
.log__toggle {
	min-height: 0;
	margin: 0;
	padding: 0;
	border: none;
	background: transparent;
	color: var(--color-primary-element);
	font-weight: normal;
	text-decoration: underline;
}
.log__content {
	max-width: 52ch;
	margin-top: 8px;
	padding: 10px 12px;
	border-radius: var(--border-radius-large, 12px);
	background: var(--color-background-hover);
	white-space: pre-wrap;
	overflow-wrap: anywhere;
	line-height: 1.45;
}
.log__content :deep(a) {
	color: var(--color-primary-element);
}
.log__row--focus td {
	background: var(--color-primary-element-light);
}
.log__filters {
	display: flex;
	flex-wrap: wrap;
	gap: 4px;
	margin-bottom: 16px;
}
.log__filter {
	margin: 0;
	min-height: 36px;
	padding: 0 12px;
	border: 0;
	border-radius: var(--border-radius-pill, 999px);
	background: transparent;
	color: var(--color-main-text);
	font-weight: normal;
	cursor: pointer;
}
.log__filter:hover {
	background: var(--color-background-hover);
}
.log__filter--on,
.log__filter--on:hover {
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
	font-weight: 600;
}
.log__filter:focus-visible {
	outline: 2px solid var(--color-main-text);
}
.log__loading {
	display: flex;
	justify-content: center;
	padding: 32px;
}
.log__table {
	width: 100%;
	border-collapse: collapse;
}
.log__table th {
	padding: 8px;
	text-align: start;
	font-weight: 600;
	color: var(--color-text-maxcontrast);
	border-bottom: 1px solid var(--color-border-dark);
}
.log__table td {
	padding: 10px 8px;
	vertical-align: top;
	border-bottom: 1px solid var(--color-border);
}
.log__table a {
	text-decoration: underline;
}
.log__time {
	white-space: nowrap;
}
.log__planned,
.log__channel,
.log__detail {
	display: block;
	font-size: 0.88em;
}
.log__error {
	max-width: 44ch;
	color: var(--color-text-maxcontrast);
	overflow-wrap: anywhere;
}
.log__more {
	display: flex;
	justify-content: center;
	margin-top: 16px;
}
@media (max-width: 700px) {
	.log__table thead {
		display: none;
	}
	.log__table tr {
		display: grid;
		grid-template-columns: 1fr auto;
		gap: 4px 8px;
		padding: 10px 0;
		border-bottom: 1px solid var(--color-border);
	}
	.log__table td {
		padding: 0;
		border: 0;
	}
	.log__error {
		grid-column: 1 / -1;
	}
}
</style>
