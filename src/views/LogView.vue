<template>
	<div class="tp-page log">
		<header class="tp-page__header">
			<div class="tp-page__heading">
				<h2 class="tp-page__title">
					Verlauf
				</h2>
				<p class="tp-page__subtitle">
					Jede Sendung mit Ergebnis. Verpasste und fehlgeschlagene Posts lassen sich hier direkt nachholen.
				</p>
			</div>
			<NcButton v-if="entries.length && ownsChannel" variant="tertiary" @click="clear">
				<template #icon>
					<IconDelete :size="20" />
				</template>
				Verlauf leeren
			</NcButton>
		</header>

		<div class="log__toolbar">
			<div class="tp-segmented" role="group" aria-label="Nach Ergebnis filtern">
				<button v-for="f in filters"
					:key="f.id"
					type="button"
					class="tp-segmented__item"
					:class="{ 'tp-segmented__item--on': status === f.id }"
					:aria-pressed="status === f.id ? 'true' : 'false'"
					@click="status = f.id">
					{{ f.label }}
				</button>
			</div>
			<div class="log__fields">
				<NcSelect v-if="store.channels.length > 1"
					v-model="channelOption"
					class="log__channel"
					:options="channelOptions"
					:clearable="false"
					input-label="Kanal"
					label-outside
					aria-label-combobox="Kanal" />
				<NcTextField v-model="query"
					class="log__query"
					label="Gesendete Posts durchsuchen"
					placeholder="z. B. Laubhütten oder Joh 3,16"
					trailing-button-icon="close"
					:show-trailing-button="query !== ''"
					@trailing-button-click="query = ''">
					<template #icon>
						<IconMagnify :size="18" />
					</template>
				</NcTextField>
			</div>
		</div>
		<p v-if="query.trim()" class="tp-muted log__hint">
			{{ total === 1 ? '1 Treffer' : `${total} Treffer` }} im Text, Titel und Hinweis. Alle Suchwörter müssen vorkommen.
			Die Suche steht auch in der Nextcloud-Suche oben rechts zur Verfügung.
		</p>

		<div v-if="loading && entries.length === 0" class="log__loading">
			<NcLoadingIcon :size="32" />
		</div>
		<NcEmptyContent v-else-if="entries.length === 0"
			:name="query.trim() ? 'Nichts gefunden' : (status ? 'Keine Einträge mit diesem Ergebnis' : 'Noch nichts gesendet')"
			:description="query.trim() || status ? '' : 'Hier erscheint jede Sendung, sobald der erste Post verschickt wurde.'">
			<template #icon>
				<IconHistory />
			</template>
		</NcEmptyContent>

		<section v-for="group in groups" :key="group.key" class="tp-section">
			<h3 class="tp-section__title">
				{{ group.label }}
				<span class="tp-section__count">{{ group.entries.length === 1 ? '1 Eintrag' : `${group.entries.length} Einträge` }}</span>
			</h3>
			<ul class="tp-card log__list">
				<li v-for="e in group.entries"
					:id="'log-' + e.id"
					:key="e.id"
					class="entry"
					:class="['entry--' + e.status, { 'entry--focus': focusId === e.id }]">
					<span class="entry__icon" :title="LOG_LABELS[e.status]">
						<IconCheck v-if="e.status === 'ok'" :size="16" />
						<IconClose v-else-if="e.status === 'error'" :size="16" />
						<IconSkip v-else-if="e.status === 'skipped'" :size="16" />
						<IconRetry v-else :size="16" />
					</span>
					<div class="entry__body">
						<div class="entry__head">
							<span class="entry__time tp-tabular">{{ fmtTime(e.sentAt, tz) }}</span>
							<a v-if="postExists(e.postId)" href="#" class="entry__title" @click.prevent="go('edit', e.postId)">{{ e.postTitle }}</a>
							<span v-else class="entry__title">{{ e.postTitle }}</span>
							<StateChip :log="e.status" />
						</div>
						<div class="entry__meta">
							<span v-if="e.channelId" class="entry__channel">
								<ChannelDot :channel-id="e.channelId" small />
								{{ e.channelName || channelName(e.channelId) }}
							</span>
							<span v-if="e.occurrence && Math.abs(e.occurrence - e.sentAt) > 120 && !e.manual">
								geplant {{ fmtWhen(e.occurrence, tz) }}
							</span>
							<span v-if="e.manual">von Hand{{ e.actorName ? ': ' + e.actorName : '' }}</span>
							<span v-if="e.detail">{{ e.detail }}</span>
						</div>
						<p v-if="e.error" class="entry__error">
							{{ e.error }}
						</p>
						<span v-if="e.topics && e.topics.length" class="entry__topics">
							<span v-for="t in e.topics" :key="t" class="tp-chip tp-chip--plain entry__topic">{{ t }}</span>
						</span>
						<!-- eslint-disable-next-line vue/no-v-html -->
						<span v-if="query.trim() && e.content && open !== e.id" class="entry__excerpt" v-html="excerpt(e)" />
						<!-- eslint-disable-next-line vue/no-v-html -->
						<div v-if="open === e.id" class="entry__content" v-html="preview(e.content)" />
					</div>
					<div class="entry__actions">
						<NcButton v-if="(e.status === 'skipped' || e.status === 'error') && canSend(e)"
							variant="secondary"
							@click="sendNow(e)">
							<template #icon>
								<IconSend :size="18" />
							</template>
							Jetzt senden
						</NcButton>
						<NcActions :force-menu="true">
							<NcActionButton v-if="e.content" close-after-click @click="open = open === e.id ? null : e.id">
								<template #icon>
									<IconText :size="20" />
								</template>
								{{ open === e.id ? 'Text ausblenden' : 'Gesendeten Text zeigen' }}
							</NcActionButton>
							<NcActionLink v-if="messageUrl(e)" :href="messageUrl(e)" target="_blank">
								<template #icon>
									<IconOpen :size="20" />
								</template>
								In Telegram öffnen
							</NcActionLink>
							<NcActionButton v-if="e.content || postExists(e.postId)" close-after-click @click="planAgain(e)">
								<template #icon>
									<IconCalendarPlus :size="20" />
								</template>
								Erneut planen
							</NcActionButton>
							<NcActionButton v-if="postExists(e.postId)" close-after-click @click="go('edit', e.postId)">
								<template #icon>
									<IconPencil :size="20" />
								</template>
								Post öffnen
							</NcActionButton>
						</NcActions>
					</div>
				</li>
			</ul>
		</section>

		<div v-if="entries.length < total" class="log__more">
			<NcButton :disabled="loading" @click="loadMore">
				Ältere Einträge laden
			</NcButton>
		</div>
	</div>
</template>

<script setup>
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionLink from '@nextcloud/vue/components/NcActionLink'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { showError, showSuccess } from '@nextcloud/dialogs'
import IconCalendarPlus from 'vue-material-design-icons/CalendarPlus.vue'
import IconCheck from 'vue-material-design-icons/Check.vue'
import IconClose from 'vue-material-design-icons/Close.vue'
import IconDelete from 'vue-material-design-icons/Delete.vue'
import IconHistory from 'vue-material-design-icons/History.vue'
import IconMagnify from 'vue-material-design-icons/Magnify.vue'
import IconOpen from 'vue-material-design-icons/OpenInNew.vue'
import IconPencil from 'vue-material-design-icons/Pencil.vue'
import IconRetry from 'vue-material-design-icons/Refresh.vue'
import IconSend from 'vue-material-design-icons/Send.vue'
import IconSkip from 'vue-material-design-icons/SkipNext.vue'
import IconText from 'vue-material-design-icons/TextLong.vue'

import ChannelDot from '../components/ChannelDot.vue'
import StateChip from '../components/StateChip.vue'
import { api, errorMessage } from '../api.js'
import { channelName, go, loadStatus, markLogSeen, newPostWith, reloadPosts, store, timezone } from '../store.js'
import { dayKey, debounce, fmtTime, fmtWhen, LOG_LABELS, telegramHtmlToPreview, todayIso } from '../utils.js'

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
const channelOptions = computed(() => [{ id: null, label: 'Alle Kanäle' }, ...store.channels.map(c => ({ id: c.id, label: c.name }))])
const channelOption = ref({ id: null, label: 'Alle Kanäle' })
const channelId = computed(() => channelOption.value?.id ?? null)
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
	const post = store.posts.find(p => p.id === e.postId)
	if (e.content) {
		newPostWith({ title: e.postTitle, channelId: e.channelId, content: e.content, parseMode: 'HTML' })
	} else if (post) {
		newPostWith({ title: post.title, channelId: post.channelId, content: post.content, parseMode: post.parseMode })
	}
}

function canSend(e) {
	return !!store.posts.find(p => p.id === e.postId)?.permissions?.send
}

async function sendNow(e) {
	const post = store.posts.find(p => p.id === e.postId)
	if (!post || !window.confirm(`„${post.title}“ jetzt sofort an ${channelName(post.channelId)} senden? Der Zeitplan bleibt unverändert.`)) {
		return
	}
	try {
		const result = await api.sendNow(post.id)
		showSuccess(result.note ? 'Gesendet. ' + result.note : 'Gesendet')
		await Promise.all([load(true), reloadPosts()])
		loadStatus()
	} catch (err) {
		showError(errorMessage(err))
	}
}

/** Einträge nach Kalendertag gruppiert: Heute, Gestern, dann mit Datum */
const groups = computed(() => {
	const out = []
	const today = todayIso(tz)
	const [y, m, d] = today.split('-').map(Number)
	const yesterday = new Date(Date.UTC(y, m - 1, d - 1, 12)).toISOString().slice(0, 10)
	for (const e of entries.value) {
		const key = dayKey(e.sentAt, tz)
		let g = out[out.length - 1]
		if (!g || g.key !== key) {
			const [yy, mm, dd] = key.split('-').map(Number)
			const label = key === today
				? 'Heute'
				: key === yesterday
					? 'Gestern'
					: new Date(Date.UTC(yy, mm - 1, dd, 12)).toLocaleDateString('de-DE', { weekday: 'long', day: 'numeric', month: 'long', year: yy === y ? undefined : 'numeric', timeZone: 'UTC' })
			g = { key, label, entries: [] }
			out.push(g)
		}
		g.entries.push(e)
	}
	return out
})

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
	markLogSeen()
	if (focusId.value) {
		open.value = focusId.value
		await nextTick()
		document.getElementById('log-' + focusId.value)?.scrollIntoView({ block: 'center' })
	}
})
</script>

<style scoped>
.log__toolbar {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: space-between;
	gap: 12px;
	margin-bottom: 18px;
}
.log__fields {
	display: flex;
	align-items: center;
	gap: 8px;
}
.log__channel {
	width: 180px;
	min-width: 0 !important;
}
.log__query {
	width: 280px;
}
.log__hint {
	margin: -8px 0 16px;
	font-size: 0.9em;
}
.log__loading {
	display: flex;
	justify-content: center;
	padding: 48px;
}
.log__list {
	list-style: none;
	margin: 0;
	padding: 0;
	overflow: hidden;
}
.entry {
	display: grid;
	grid-template-columns: 28px minmax(0, 1fr) auto;
	align-items: start;
	gap: 12px;
	padding: 12px 10px 12px 16px;
}
.entry + .entry {
	border-top: 1px solid var(--tp-line);
}
.entry--focus {
	background: color-mix(in srgb, var(--color-primary-element) 8%, transparent);
}
.entry__icon {
	display: inline-flex;
	align-items: center;
	justify-content: center;
	width: 26px;
	height: 26px;
	margin-top: 1px;
	border-radius: 50%;
	color: #fff;
	background: var(--color-text-maxcontrast);
}
.entry--ok .entry__icon {
	background: var(--color-success);
}
.entry--error .entry__icon {
	background: var(--color-error);
}
.entry--skipped .entry__icon,
.entry--retry .entry__icon {
	background: var(--color-warning);
}
.entry__body {
	display: flex;
	flex-direction: column;
	gap: 3px;
	min-width: 0;
}
.entry__head {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 4px 10px;
	min-width: 0;
}
.entry__time {
	font-weight: 650;
}
.entry__title {
	font-weight: 600;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
	min-width: 0;
}
a.entry__title:hover {
	text-decoration: underline;
}
.entry__meta {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 2px 14px;
	color: var(--color-text-maxcontrast);
	font-size: 0.9em;
}
.entry__channel {
	display: inline-flex;
	align-items: center;
	gap: 6px;
}
.entry__error {
	margin: 2px 0 0;
	padding: 6px 10px;
	border-radius: var(--tp-radius-small);
	background: color-mix(in srgb, var(--color-error) 9%, transparent);
	color: var(--color-main-text);
	font-size: 0.92em;
	max-width: 80ch;
}
.entry--skipped .entry__error {
	background: color-mix(in srgb, var(--color-warning) 12%, transparent);
}
.entry__topics {
	display: flex;
	flex-wrap: wrap;
	gap: 4px;
}
.entry__topic {
	--tp-chip: var(--color-primary-element);
	font-weight: 500;
}
.entry__excerpt {
	color: var(--color-text-maxcontrast);
	font-size: 0.92em;
}
.entry__excerpt :deep(mark) {
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
	border-radius: 3px;
	padding: 0 2px;
}
.entry__content {
	margin-top: 6px;
	padding: 10px 14px;
	border-radius: 14px 14px 14px 4px;
	background: var(--tp-chat);
	max-width: 60ch;
	white-space: pre-wrap;
	line-height: 1.45;
}
.entry__actions {
	display: flex;
	align-items: center;
	gap: 4px;
}
.log__more {
	display: flex;
	justify-content: center;
	margin-top: 8px;
}
@media (max-width: 760px) {
	.entry {
		grid-template-columns: 28px minmax(0, 1fr);
	}
	.entry__actions {
		grid-column: 2;
	}
	.log__fields,
	.log__query,
	.log__channel {
		width: 100%;
	}
}
</style>
