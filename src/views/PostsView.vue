<template>
	<div class="tp-page posts">
		<header class="tp-page__header">
			<h2 class="tp-page__title">
				{{ review ? 'Zur Freigabe' : 'Alle Posts' }}
			</h2>
			<NcButton v-if="!review" :disabled="store.channels.length === 0" @click="importOpen = true">
				<template #icon>
					<IconTable :size="20" />
				</template>
				Aus Tabelle importieren
			</NcButton>
			<NcButton v-if="!review" variant="primary" :disabled="store.channels.length === 0" @click="go('edit', 'new')">
				<template #icon>
					<IconPlus :size="20" />
				</template>
				Neuer Post
			</NcButton>
		</header>
		<ImportDialog v-model:open="importOpen" />

		<p v-if="review" class="posts__intro tp-muted">
			Posts aus Kanälen mit Freigabepflicht, die auf deine Bestätigung warten. Erst nach der Freigabe werden sie zu ihren Terminen gesendet.
		</p>

		<NcEmptyContent v-if="store.channels.length === 0"
			name="Noch kein Kanal eingerichtet"
			description="Bevor du Posts planen kannst, braucht der Planer einen Bot und einen Kanal – oder jemand gibt dir einen Kanal frei.">
			<template #icon>
				<IconBullhorn />
			</template>
			<template #action>
				<NcButton variant="primary" @click="go('channels')">
					Kanal einrichten
				</NcButton>
			</template>
		</NcEmptyContent>

		<NcEmptyContent v-else-if="review && visible.length === 0"
			name="Nichts zu prüfen"
			description="Sobald jemand aus dem Team einen Post anlegt oder ändert, erscheint er hier.">
			<template #icon>
				<IconCheckDecagram />
			</template>
		</NcEmptyContent>

		<NcEmptyContent v-else-if="store.posts.length === 0"
			name="Noch keine Posts"
			description="Plane den ersten Beitrag – einmalig, jede Woche oder zu jedem Neumond.">
			<template #icon>
				<IconCalendarClock />
			</template>
			<template #action>
				<NcButton variant="primary" @click="go('edit', 'new')">
					Ersten Post planen
				</NcButton>
			</template>
		</NcEmptyContent>

		<template v-else>
			<div v-if="!review" class="posts__filters">
				<div class="posts__filter-buttons" role="group" aria-label="Nach Status filtern">
					<button v-for="f in filters"
						:key="f.id"
						type="button"
						class="posts__filter"
						:class="{ 'posts__filter--on': filter === f.id }"
						:aria-pressed="filter === f.id ? 'true' : 'false'"
						@click="filter = f.id">
						{{ f.label }} <span class="tp-muted tp-tabular">{{ counts[f.id] }}</span>
					</button>
				</div>
				<div class="posts__filter-fields">
					<select v-if="store.channels.length > 1" v-model="channelFilter" aria-label="Kanal">
						<option :value="null">
							Alle Kanäle
						</option>
						<option v-for="c in store.channels" :key="c.id" :value="c.id">
							{{ c.name }}
						</option>
					</select>
					<NcTextField v-model="search"
						class="posts__search"
						label="Suchen"
						trailing-button-icon="close"
						:show-trailing-button="search !== ''"
						@trailing-button-click="search = ''" />
				</div>
			</div>

			<p v-if="visible.length === 0 && !review" class="tp-muted">
				Keine Posts für diese Auswahl.
			</p>

			<ul class="posts__list">
				<li v-for="post in visible" :key="post.id" class="post-row" :class="{ 'post-row--off': ['paused', 'done', 'draft', 'submitted'].includes(post.state) }">
					<button type="button" class="post-row__main" @click="go('edit', post.id)">
						<span class="post-row__title">{{ post.title }}</span>
						<span class="post-row__schedule">
							<IconPoll v-if="post.options && post.options.kind === 'poll'" :size="16" title="Umfrage" />
							<IconImage v-else-if="post.mediaPath" :size="16" />
							<IconLink v-if="post.schedule && post.schedule.type === 'follow'" :size="16" title="Folgepost" />
							<IconRobot v-if="post.options && post.options.agent" :size="16" title="Von einem Agenten" />
							{{ post.scheduleSummary }}
						</span>
						<span v-if="post.options && post.options.topics && post.options.topics.length" class="post-row__topics">
							<span v-for="t in post.options.topics" :key="t" class="post-row__topic">{{ t }}</span>
						</span>
						<span class="post-row__channel tp-muted">{{ byline(post) }}</span>
						<span v-if="post.approval === 'rejected' && needsApproval(post)" class="post-row__error">
							<IconClose :size="16" /> Abgelehnt von {{ post.approvedByName }}: {{ post.reviewNote }}
						</span>
						<span v-else-if="post.lastStatus === 'error'" class="post-row__error">
							<IconAlert :size="16" /> {{ post.lastError }}
						</span>
					</button>
					<div class="post-row__when">
						<span v-if="needsApproval(post) && post.approval !== 'approved' && !isDraft(post)" class="approval-chip" :class="'approval-chip--' + post.approval">
							{{ post.approval === 'pending' ? 'Wartet auf Freigabe' : 'Abgelehnt' }}
						</span>
						<StateChip v-else :state="post.state" />
						<span v-if="post.nextRun && post.state !== 'done'" class="tp-tabular" :title="fmtDateTime(post.nextRun, tzOf(post))">
							{{ fmtDateTimeShort(post.nextRun, tzOf(post)) }}
						</span>
						<span v-else-if="post.lastRun" class="tp-muted tp-tabular">
							zuletzt {{ fmtDateTimeShort(post.lastRun, tzOf(post)) }}
						</span>
					</div>
					<div class="post-row__actions">
						<NcButton v-if="review && post.permissions.approve"
							variant="primary"
							@click="approve(post)">
							<template #icon>
								<IconCheck :size="20" />
							</template>
							Freigeben
						</NcButton>
						<NcActions :force-menu="true">
							<NcActionButton close-after-click @click="go('edit', post.id)">
								<template #icon>
									<IconPencil :size="20" />
								</template>
								{{ review ? 'Prüfen und bearbeiten' : 'Bearbeiten' }}
							</NcActionButton>
							<NcActionButton v-if="!review && post.permissions.approve && post.approval !== 'approved'" close-after-click @click="approve(post)">
								<template #icon>
									<IconCheck :size="20" />
								</template>
								Freigeben
							</NcActionButton>
							<NcActionButton v-if="post.permissions.send" close-after-click @click="sendNow(post)">
								<template #icon>
									<IconSend :size="20" />
								</template>
								Jetzt senden
							</NcActionButton>
							<NcActionButton v-if="post.permissions.edit" close-after-click @click="toggle(post)">
								<template #icon>
									<IconPause v-if="post.enabled" :size="20" />
									<IconPlay v-else :size="20" />
								</template>
								{{ post.enabled ? 'Pausieren' : 'Fortsetzen' }}
							</NcActionButton>
							<NcActionButton v-if="post.permissions.edit" close-after-click @click="duplicate(post)">
								<template #icon>
									<IconCopy :size="20" />
								</template>
								Duplizieren
							</NcActionButton>
							<NcActionButton v-if="post.permissions.delete" close-after-click @click="remove(post)">
								<template #icon>
									<IconDelete :size="20" />
								</template>
								In den Papierkorb
							</NcActionButton>
						</NcActions>
					</div>
				</li>
			</ul>
		</template>
	</div>
</template>

<script setup>
import { computed, ref } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { showError, showSuccess } from '@nextcloud/dialogs'
import IconAlert from 'vue-material-design-icons/AlertCircle.vue'
import IconBullhorn from 'vue-material-design-icons/Bullhorn.vue'
import IconCalendarClock from 'vue-material-design-icons/CalendarClock.vue'
import IconCheck from 'vue-material-design-icons/Check.vue'
import IconCheckDecagram from 'vue-material-design-icons/CheckDecagramOutline.vue'
import IconClose from 'vue-material-design-icons/Close.vue'
import IconCopy from 'vue-material-design-icons/ContentCopy.vue'
import IconDelete from 'vue-material-design-icons/Delete.vue'
import IconImage from 'vue-material-design-icons/ImageOutline.vue'
import IconLink from 'vue-material-design-icons/LinkVariant.vue'
import IconPoll from 'vue-material-design-icons/Poll.vue'
import IconTable from 'vue-material-design-icons/TableArrowUp.vue'
import IconPause from 'vue-material-design-icons/Pause.vue'
import IconPencil from 'vue-material-design-icons/Pencil.vue'
import IconPlay from 'vue-material-design-icons/Play.vue'
import IconPlus from 'vue-material-design-icons/Plus.vue'
import IconSend from 'vue-material-design-icons/Send.vue'

import ImportDialog from '../components/ImportDialog.vue'
import IconRobot from 'vue-material-design-icons/RobotOutline.vue'
import StateChip from '../components/StateChip.vue'
import { api, errorMessage } from '../api.js'
import { channelById, channelName, currentUserId, go, removePost, store, timezone, upsertPost } from '../store.js'
import { fmtDateTime, fmtDateTimeShort } from '../utils.js'

const props = defineProps({
	review: { type: Boolean, default: false },
})
const importOpen = ref(false)

const filter = ref('all')
const search = ref('')
const channelFilter = ref(null)

const filters = [
	{ id: 'all', label: 'Alle' },
	{ id: 'mine', label: 'Von mir' },
	{ id: 'scheduled', label: 'Geplant' },
	{ id: 'approval', label: 'Wartet auf Freigabe' },
	{ id: 'drafts', label: 'Entwürfe' },
	{ id: 'paused', label: 'Pausiert' },
	{ id: 'done', label: 'Abgeschlossen' },
	{ id: 'error', label: 'Mit Fehler' },
]

const needsApproval = (post) => !!channelById(post.channelId)?.requireApproval
const isDraft = (post) => post.state === 'draft' || post.state === 'submitted'

function matches(post, f) {
	switch (f) {
	case 'all': return true
	case 'mine': return post.authorId === currentUserId
	case 'error': return post.lastStatus === 'error'
	case 'approval': return needsApproval(post) && post.approval !== 'approved' && !isDraft(post)
	case 'scheduled': return post.state === 'scheduled' || post.state === 'retry'
	case 'drafts': return post.state === 'draft' || post.state === 'submitted'
	default: return post.state === f
	}
}

const scoped = computed(() => store.posts.filter(p => channelFilter.value === null || p.channelId === channelFilter.value))
const counts = computed(() => Object.fromEntries(filters.map(f => [f.id, scoped.value.filter(p => matches(p, f.id)).length])))

const visible = computed(() => {
	if (props.review) {
		return store.posts
			.filter(p => p.approval === 'pending' && p.permissions?.approve && !isDraft(p))
			.slice()
			.sort((a, b) => (a.nextRun || Infinity) - (b.nextRun || Infinity))
	}
	const q = search.value.trim().toLowerCase()
	return scoped.value
		.filter(p => matches(p, filter.value))
		.filter(p => !q || p.title.toLowerCase().includes(q) || p.content.toLowerCase().includes(q)
			|| (p.options?.topics || []).some(t => t.toLowerCase().includes(q)))
		.slice()
		.sort((a, b) => {
			const an = a.state === 'scheduled' || a.state === 'retry' ? a.nextRun : Infinity
			const bn = b.state === 'scheduled' || b.state === 'retry' ? b.nextRun : Infinity
			return an === bn ? b.updatedAt - a.updatedAt : an - bn
		})
})

const tzOf = (post) => post.schedule?.timezone || timezone()

function byline(post) {
	const channel = channelName(post.channelId)
	const agent = post.options?.agent
	if (agent) {
		return `${channel}, von Agent „${agent.name}“ (für ${post.authorName})`
	}
	if (post.updatedBy && post.updatedBy !== post.authorId) {
		return `${channel}, von ${post.authorName}, zuletzt geändert von ${post.updatedByName}`
	}
	return `${channel}, von ${post.authorName}`
}

async function approve(post) {
	try {
		upsertPost(await api.approve(post.id))
		showSuccess(`„${post.title}“ freigegeben`)
	} catch (e) {
		showError(errorMessage(e))
	}
}

async function sendNow(post) {
	if (!window.confirm(`„${post.title}“ jetzt sofort an ${channelName(post.channelId)} senden? Der Zeitplan bleibt unverändert.`)) {
		return
	}
	try {
		const result = await api.sendNow(post.id)
		showSuccess(result.note ? 'Gesendet. ' + result.note : 'Gesendet')
	} catch (e) {
		showError(errorMessage(e))
	}
}

async function toggle(post) {
	try {
		upsertPost(await api.setEnabled(post.id, !post.enabled))
		showSuccess(post.enabled ? 'Pausiert' : 'Fortgesetzt')
	} catch (e) {
		showError(errorMessage(e))
	}
}

async function duplicate(post) {
	try {
		const copy = await api.duplicate(post.id)
		upsertPost(copy)
		go('edit', copy.id)
		showSuccess('Kopie angelegt. Sie ist pausiert, bis du sie aktivierst.')
	} catch (e) {
		showError(errorMessage(e))
	}
}

async function remove(post) {
	if (!window.confirm(`„${post.title}“ in den Papierkorb legen? Dort bleibt er 30 Tage und lässt sich wiederherstellen.`)) {
		return
	}
	try {
		await api.deletePost(post.id)
		removePost(post.id)
		showSuccess('In den Papierkorb gelegt')
	} catch (e) {
		showError(errorMessage(e))
	}
}
</script>

<style scoped>
.post-row__topics {
	display: flex;
	flex-wrap: wrap;
	gap: 4px;
}
.post-row__topic {
	padding: 0 6px;
	border-radius: var(--border-radius-pill, 999px);
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
	font-size: 0.8em;
}
.posts__intro {
	margin: -8px 0 20px 40px;
	max-width: 70ch;
}
.posts__filters {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: space-between;
	gap: 12px;
	margin-bottom: 16px;
}
.posts__filter-buttons {
	display: flex;
	flex-wrap: wrap;
	gap: 4px;
}
.posts__filter-fields {
	display: flex;
	align-items: center;
	gap: 8px;
}
.posts__filter-fields select {
	margin: 0;
}
.posts__filter {
	margin: 0;
	min-height: 36px;
	padding: 0 12px;
	border: 1px solid transparent;
	border-radius: var(--border-radius-pill, 999px);
	background: transparent;
	color: var(--color-main-text);
	font-weight: normal;
	cursor: pointer;
}
.posts__filter:hover {
	background: var(--color-background-hover);
}
.posts__filter--on,
.posts__filter--on:hover {
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
	font-weight: 600;
}
.posts__filter:focus-visible {
	outline: 2px solid var(--color-main-text);
}
.posts__search {
	max-width: 240px;
}
.posts__list {
	list-style: none;
	margin: 0;
	padding: 0;
	border-top: 1px solid var(--color-border);
}
.post-row {
	display: grid;
	grid-template-columns: minmax(0, 1fr) auto auto;
	align-items: center;
	gap: 12px;
	border-bottom: 1px solid var(--color-border);
}
.post-row__main {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	gap: 2px;
	min-width: 0;
	margin: 0;
	padding: 12px 8px;
	border: 0;
	background: transparent;
	color: var(--color-main-text);
	text-align: start;
	font-weight: normal;
	cursor: pointer;
	border-radius: var(--border-radius-element, 8px);
}
.post-row__main:hover {
	background: var(--color-background-hover);
}
.post-row__main:focus-visible {
	outline: 2px solid var(--color-main-text);
	outline-offset: -2px;
}
.post-row__title {
	font-weight: 600;
	max-width: 100%;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}
.post-row__schedule {
	display: inline-flex;
	align-items: center;
	gap: 6px;
}
.post-row__error {
	display: inline-flex;
	align-items: center;
	gap: 4px;
	color: var(--color-error-text, var(--color-error));
	max-width: 100%;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}
.post-row--off .post-row__title {
	color: var(--color-text-maxcontrast);
}
.post-row__when {
	display: flex;
	flex-direction: column;
	align-items: flex-end;
	gap: 4px;
	white-space: nowrap;
}
.post-row__actions {
	display: flex;
	align-items: center;
	gap: 4px;
}
.approval-chip {
	padding: 1px 8px;
	border-radius: var(--border-radius-pill, 999px);
	font-size: 0.85em;
	line-height: 1.6;
	white-space: nowrap;
}
.approval-chip--pending {
	background: var(--color-warning);
	color: var(--color-warning-text, #000);
}
.approval-chip--rejected {
	background: var(--color-error);
	color: var(--color-error-text, #fff);
}
@media (max-width: 700px) {
	.post-row {
		grid-template-columns: minmax(0, 1fr) auto;
	}
	.post-row__when {
		grid-column: 1;
		grid-row: 2;
		flex-direction: row;
		align-items: center;
		padding: 0 8px 10px;
	}
	.post-row__actions {
		grid-row: 1;
		grid-column: 2;
	}
	.posts__intro {
		margin-left: 0;
	}
}
</style>
