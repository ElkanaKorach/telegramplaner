<template>
	<div class="tp-page posts">
		<header class="tp-page__header">
			<div class="tp-page__heading">
				<h2 class="tp-page__title">
					{{ review ? 'Zur Freigabe' : 'Alle Posts' }}
				</h2>
				<p class="tp-page__subtitle">
					{{ review
						? 'Posts aus Kanälen mit Freigabepflicht, die auf deine Bestätigung warten. Erst nach der Freigabe werden sie gesendet.'
						: headline }}
				</p>
			</div>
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
				<div class="tp-segmented" role="group" aria-label="Nach Status filtern">
					<button v-for="f in filters"
						:key="f.id"
						type="button"
						class="tp-segmented__item"
						:class="{ 'tp-segmented__item--on': filter === f.id }"
						:aria-pressed="filter === f.id ? 'true' : 'false'"
						@click="filter = f.id">
						{{ f.label }}
						<span class="tp-segmented__count" :class="{ 'tp-segmented__count--alert': f.id === 'error' && counts.error > 0 }">{{ counts[f.id] }}</span>
					</button>
				</div>
				<div class="posts__filter-fields">
					<NcSelect v-if="store.channels.length > 1"
						v-model="channelOption"
						class="posts__channel"
						:options="channelOptions"
						:clearable="false"
						input-label="Kanal"
						label-outside
						aria-label-combobox="Kanal" />
					<NcTextField v-model="search"
						class="posts__search"
						label="Suchen"
						trailing-button-icon="close"
						:show-trailing-button="search !== ''"
						@trailing-button-click="search = ''">
						<template #icon>
							<IconMagnify :size="18" />
						</template>
					</NcTextField>
				</div>
			</div>

			<p v-if="visible.length === 0 && !review" class="posts__none tp-muted">
				Keine Posts für diese Auswahl.
			</p>

			<ul class="tp-list">
				<li v-for="post in visible"
					:key="post.id"
					class="tp-card post"
					:class="{
						'post--off': ['paused', 'done', 'draft', 'submitted'].includes(post.state),
						'post--overdue': isOverdue(post),
						'post--error': post.lastStatus === 'error',
					}"
					:style="{ '--tp-channel': channelColor(post.channelId) }">
					<button type="button" class="post__main" @click="go('edit', post.id)">
						<ChannelDot :channel-id="post.channelId" />
						<span class="post__body">
							<span class="post__titleline">
								<span class="post__title">{{ post.title }}</span>
								<IconRobot v-if="post.options && post.options.agent" :size="16" class="post__flag" title="Von einem Agenten" />
							</span>
							<span v-if="excerpt(post.content)" class="post__excerpt">{{ excerpt(post.content, 220) }}</span>
							<span class="post__meta">
								<span class="post__schedule">
									<IconPoll v-if="post.options && post.options.kind === 'poll'" :size="15" title="Umfrage" />
									<IconLink v-else-if="post.schedule && post.schedule.type === 'follow'" :size="15" title="Folgepost" />
									<IconMoonCrescent v-else-if="post.schedule && post.schedule.type === 'sighting'" :size="15" title="Nach bestätigter Sichtung" />
									<IconRepeat v-else-if="post.schedule && post.schedule.type !== 'once'" :size="15" />
									<IconCalendar v-else :size="15" />
									{{ post.scheduleSummary }}
								</span>
								<span class="post__byline">{{ byline(post) }}</span>
							</span>
							<span v-if="post.options && post.options.topics && post.options.topics.length" class="post__topics">
								<span v-for="t in post.options.topics" :key="t" class="tp-chip tp-chip--plain post__topic">{{ t }}</span>
							</span>
							<span v-if="post.approval === 'rejected' && needsApproval(post)" class="post__problem">
								<IconClose :size="16" /> Abgelehnt von {{ post.approvedByName }}: {{ post.reviewNote }}
							</span>
							<span v-else-if="post.lastStatus === 'error'" class="post__problem">
								<IconAlert :size="16" /> {{ post.lastError }}
							</span>
						</span>
						<img v-if="post.mediaFileId && !brokenThumbs[post.id]"
							class="post__thumb"
							:src="thumb(post)"
							alt=""
							loading="lazy"
							@error="brokenThumbs[post.id] = true">
					</button>
					<div class="post__side">
						<span v-if="needsApproval(post) && post.approval !== 'approved' && !isDraft(post)"
							class="tp-chip"
							:class="post.approval === 'pending' ? 'tp-chip--warning' : 'tp-chip--error'">
							{{ post.approval === 'pending' ? 'Wartet auf Freigabe' : 'Abgelehnt' }}
						</span>
						<StateChip v-else :state="post.state" :overdue="isOverdue(post)" />
						<template v-if="post.nextRun && post.state !== 'done'">
							<span class="post__when tp-tabular" :title="fmtDateTime(post.nextRun, tzOf(post))">{{ fmtWhen(post.nextRun, tzOf(post)) }}</span>
							<span class="post__in tp-tabular" :class="{ 'post__in--late': isOverdue(post) }">{{ fmtIn(post.nextRun) }}</span>
						</template>
						<span v-else-if="post.lastRun" class="post__in tp-tabular">
							zuletzt {{ fmtWhen(post.lastRun, tzOf(post)) }}
						</span>
					</div>
					<div class="post__actions">
						<NcButton v-if="review && post.permissions.approve"
							variant="primary"
							@click="approve(post)">
							<template #icon>
								<IconCheck :size="20" />
							</template>
							Freigeben
						</NcButton>
						<NcButton v-else-if="isOverdue(post) && post.permissions.send"
							variant="secondary"
							@click="sendNow(post)">
							<template #icon>
								<IconSend :size="18" />
							</template>
							Jetzt senden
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
import { computed, reactive, ref } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { generateUrl } from '@nextcloud/router'
import { showError, showSuccess } from '@nextcloud/dialogs'
import IconAlert from 'vue-material-design-icons/AlertCircle.vue'
import IconMoonCrescent from 'vue-material-design-icons/MoonWaxingCrescent.vue'
import IconBullhorn from 'vue-material-design-icons/Bullhorn.vue'
import IconCalendarClock from 'vue-material-design-icons/CalendarClock.vue'
import IconCheck from 'vue-material-design-icons/Check.vue'
import IconCheckDecagram from 'vue-material-design-icons/CheckDecagramOutline.vue'
import IconClose from 'vue-material-design-icons/Close.vue'
import IconCopy from 'vue-material-design-icons/ContentCopy.vue'
import IconDelete from 'vue-material-design-icons/Delete.vue'
import IconCalendar from 'vue-material-design-icons/CalendarBlankOutline.vue'
import IconLink from 'vue-material-design-icons/LinkVariant.vue'
import IconPoll from 'vue-material-design-icons/Poll.vue'
import IconTable from 'vue-material-design-icons/TableArrowUp.vue'
import IconPause from 'vue-material-design-icons/Pause.vue'
import IconPencil from 'vue-material-design-icons/Pencil.vue'
import IconPlay from 'vue-material-design-icons/Play.vue'
import IconMagnify from 'vue-material-design-icons/Magnify.vue'
import IconPlus from 'vue-material-design-icons/Plus.vue'
import IconRepeat from 'vue-material-design-icons/Repeat.vue'
import IconSend from 'vue-material-design-icons/Send.vue'

import ImportDialog from '../components/ImportDialog.vue'
import IconRobot from 'vue-material-design-icons/RobotOutline.vue'
import ChannelDot from '../components/ChannelDot.vue'
import StateChip from '../components/StateChip.vue'
import { api, errorMessage } from '../api.js'
import { channelById, channelName, currentUserId, go, loadStatus, reloadPosts, removePost, store, timezone, upsertPost } from '../store.js'
import { channelColor, excerpt, fmtDateTime, fmtIn, fmtWhen, isOverdue } from '../utils.js'

const props = defineProps({
	review: { type: Boolean, default: false },
})
const importOpen = ref(false)

const filter = ref('all')
const search = ref('')
const channelOptions = computed(() => [{ id: null, label: 'Alle Kanäle' }, ...store.channels.map(c => ({ id: c.id, label: c.name }))])
const channelOption = ref({ id: null, label: 'Alle Kanäle' })
const channelFilter = computed(() => channelOption.value?.id ?? null)
const brokenThumbs = reactive({})

function thumb(post) {
	return generateUrl(`/core/preview?fileId=${post.mediaFileId}&x=128&y=128&a=0&mode=cover`)
}

const headline = computed(() => {
	const active = store.posts.filter(p => p.state === 'scheduled' || p.state === 'retry').length
	const late = store.posts.filter(p => isOverdue(p)).length
	const errors = store.posts.filter(p => p.lastStatus === 'error').length
	const parts = [active === 1 ? '1 Post ist geplant' : `${active} Posts sind geplant`]
	if (late) {
		parts.push(late === 1 ? '1 ist überfällig' : `${late} sind überfällig`)
	}
	if (errors) {
		parts.push(errors === 1 ? '1 hatte zuletzt einen Fehler' : `${errors} hatten zuletzt einen Fehler`)
	}
	return parts.join(', ') + '.'
})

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
	case 'scheduled': return post.state === 'scheduled' || post.state === 'retry' || post.state === 'waiting'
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
		return `${channel} · Agent „${agent.name}“ für ${post.authorName}`
	}
	if (post.updatedBy && post.updatedBy !== post.authorId) {
		return `${channel} · ${post.authorName}, geändert von ${post.updatedByName}`
	}
	return `${channel} · ${post.authorName}`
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
		await reloadPosts()
		loadStatus()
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
.posts__filters {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: space-between;
	gap: 12px;
	margin-bottom: 18px;
}
.posts__filter-fields {
	display: flex;
	align-items: center;
	gap: 8px;
}
.posts__channel {
	width: 180px;
	min-width: 0 !important;
}
.posts__search {
	width: 220px;
}
.posts__none {
	margin: 8px 0 16px;
}
.post {
	display: grid;
	grid-template-columns: minmax(0, 1fr) auto auto;
	align-items: center;
	gap: 12px;
	padding-inline-end: 10px;
	overflow: hidden;
	position: relative;
	transition: border-color 0.12s ease;
}
.post::before {
	content: '';
	position: absolute;
	inset: 0 auto 0 0;
	width: 3px;
	background: var(--tp-channel);
}
.post:hover {
	border-color: var(--tp-line-strong);
}
.post--overdue {
	border-color: color-mix(in srgb, var(--color-error) 50%, transparent);
}
.post__main {
	display: flex;
	align-items: flex-start;
	gap: 14px;
	min-width: 0;
	margin: 0;
	padding: 14px 8px 14px 18px;
	border: 0;
	background: transparent;
	color: var(--color-main-text);
	text-align: start;
	font-weight: normal;
	cursor: pointer;
}
.post__main:focus-visible {
	outline: 2px solid var(--color-main-text);
	outline-offset: -2px;
	border-radius: var(--tp-radius);
}
.post__body {
	display: flex;
	flex-direction: column;
	gap: 3px;
	flex: 1 1 auto;
	min-width: 0;
}
.post__titleline {
	display: flex;
	align-items: center;
	gap: 6px;
	min-width: 0;
}
.post__title {
	font-size: 1.05em;
	font-weight: 650;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}
.post__flag {
	color: var(--color-text-maxcontrast);
}
.post__excerpt {
	color: var(--color-text-maxcontrast);
	display: -webkit-box;
	-webkit-line-clamp: 2;
	-webkit-box-orient: vertical;
	overflow: hidden;
	line-height: 1.4;
}
.post__meta {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 2px 14px;
	margin-top: 2px;
	font-size: 0.9em;
	color: var(--color-text-maxcontrast);
}
.post__schedule {
	display: inline-flex;
	align-items: center;
	gap: 5px;
	color: var(--color-main-text);
}
.post__topics {
	display: flex;
	flex-wrap: wrap;
	gap: 4px;
	margin-top: 2px;
}
.post__topic {
	--tp-chip: var(--color-primary-element);
	font-weight: 500;
}
.post__problem {
	display: inline-flex;
	align-items: center;
	gap: 4px;
	margin-top: 2px;
	color: var(--color-error-text, var(--color-error));
	max-width: 100%;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}
.post__thumb {
	flex: none;
	width: 64px;
	height: 64px;
	border-radius: var(--tp-radius-small);
	object-fit: cover;
	background: var(--color-background-dark);
}
.post__side {
	display: flex;
	flex-direction: column;
	align-items: flex-end;
	gap: 4px;
	min-width: 132px;
	white-space: nowrap;
}
.post__when {
	font-weight: 600;
}
.post__in {
	color: var(--color-text-maxcontrast);
	font-size: 0.88em;
}
.post__in--late {
	color: var(--color-error-text, var(--color-error));
	font-weight: 600;
}
.post--off .post__title {
	color: var(--color-text-maxcontrast);
}
.post__actions {
	display: flex;
	align-items: center;
	gap: 4px;
}
@media (prefers-reduced-motion: reduce) {
	.post {
		transition: none;
	}
}
@media (max-width: 760px) {
	.post {
		grid-template-columns: minmax(0, 1fr) auto;
		gap: 4px 8px;
		padding-bottom: 8px;
	}
	.post__main {
		grid-column: 1 / -1;
		padding-bottom: 4px;
	}
	.post__side {
		grid-column: 1;
		grid-row: 2;
		flex-direction: row;
		flex-wrap: wrap;
		align-items: center;
		gap: 4px 8px;
		min-width: 0;
		padding-left: 18px;
	}
	.post__actions {
		grid-row: 2;
		grid-column: 2;
	}
	.post__thumb {
		width: 48px;
		height: 48px;
	}
	.posts__search,
	.posts__channel {
		width: 100%;
	}
	.posts__filter-fields {
		width: 100%;
	}
}
</style>
