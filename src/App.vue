<template>
	<NcContent app-name="telegramplaner" class="tp-root">
		<NcAppNavigation aria-label="Telegram-Planer">
			<template #list>
				<NcAppNavigationNew text="Neuer Post" @click="go('edit', 'new')">
					<template #icon>
						<IconPlus :size="20" />
					</template>
				</NcAppNavigationNew>

				<NcAppNavigationCaption name="Planen" />
				<NcAppNavigationItem name="Demnächst"
					:active="store.route.view === 'upcoming'"
					@click="go('upcoming')">
					<template #icon>
						<IconCalendarClock :size="20" />
					</template>
					<template v-if="overdueCount > 0" #counter>
						<NcCounterBubble :count="overdueCount" type="highlighted" />
					</template>
				</NcAppNavigationItem>
				<NcAppNavigationItem name="Woche"
					:active="store.route.view === 'week'"
					@click="go('week')">
					<template #icon>
						<IconCalendarWeek :size="20" />
					</template>
				</NcAppNavigationItem>
				<NcAppNavigationItem name="Livestreams"
					:active="store.route.view === 'live'"
					@click="go('live')">
					<template #icon>
						<IconBroadcast :size="20" />
					</template>
				</NcAppNavigationItem>
				<NcAppNavigationItem name="Alle Posts"
					:active="store.route.view === 'posts' || store.route.view === 'edit'"
					@click="go('posts')">
					<template #icon>
						<IconList :size="20" />
					</template>
					<template v-if="errorCount > 0 || store.posts.length > 0" #counter>
						<NcCounterBubble :count="errorCount > 0 ? errorCount : store.posts.length"
							:type="errorCount > 0 ? 'highlighted' : ''" />
					</template>
				</NcAppNavigationItem>
				<NcAppNavigationItem v-if="isModerator"
					name="Zur Freigabe"
					:active="store.route.view === 'review'"
					@click="go('review')">
					<template #icon>
						<IconCheckDecagram :size="20" />
					</template>
					<template v-if="pendingCount > 0" #counter>
						<NcCounterBubble :count="pendingCount" type="highlighted" />
					</template>
				</NcAppNavigationItem>
				<NcAppNavigationItem name="Tagesvorschau"
					:active="store.route.view === 'day'"
					@click="go('day')">
					<template #icon>
						<IconChat :size="20" />
					</template>
				</NcAppNavigationItem>
				<NcAppNavigationItem name="Verlauf"
					:active="store.route.view === 'log'"
					@click="go('log')">
					<template #icon>
						<IconHistory :size="20" />
					</template>
					<template v-if="logProblems > 0" #counter>
						<NcCounterBubble :count="logProblems" type="highlighted" />
					</template>
				</NcAppNavigationItem>
				<NcAppNavigationItem name="Auswertung"
					:active="store.route.view === 'stats'"
					@click="go('stats')">
					<template #icon>
						<IconChart :size="20" />
					</template>
				</NcAppNavigationItem>

				<NcAppNavigationCaption name="Inhalte" />
				<NcAppNavigationItem name="Biblischer Kalender"
					:active="store.route.view === 'calendar'"
					@click="go('calendar')">
					<template #icon>
						<IconMoon :size="20" />
					</template>
				</NcAppNavigationItem>
				<NcAppNavigationItem name="Vorlagen"
					:active="store.route.view === 'templates'"
					@click="go('templates')">
					<template #icon>
						<IconTemplate :size="20" />
					</template>
				</NcAppNavigationItem>
				<NcAppNavigationItem name="Sammlungen"
					:active="store.route.view === 'collections' || store.route.view === 'collection'"
					@click="go('collections')">
					<template #icon>
						<IconBookshelf :size="20" />
					</template>
				</NcAppNavigationItem>
				<NcAppNavigationItem name="Veranstaltungen"
					:active="store.route.view === 'events' || store.route.view === 'event'"
					@click="go('events')">
					<template #icon>
						<IconCalendarStar :size="20" />
					</template>
				</NcAppNavigationItem>
				<NcAppNavigationItem name="Umfragen"
					:active="store.route.view === 'polls'"
					@click="go('polls')">
					<template #icon>
						<IconPoll :size="20" />
					</template>
				</NcAppNavigationItem>

				<NcAppNavigationCaption name="Einrichten" />
				<NcAppNavigationItem name="Kanäle"
					:active="store.route.view === 'channels'"
					@click="go('channels')">
					<template #icon>
						<IconBullhorn :size="20" />
					</template>
				</NcAppNavigationItem>
				<NcAppNavigationItem v-if="agentsAvailable"
					name="Agenten"
					:active="store.route.view === 'agents'"
					@click="go('agents')">
					<template #icon>
						<IconRobot :size="20" />
					</template>
				</NcAppNavigationItem>
			</template>
			<template #footer>
				<div class="tp-nav-footer">
					<NcAppNavigationItem name="Papierkorb"
						:active="store.route.view === 'trash'"
						@click="go('trash')">
						<template #icon>
							<IconTrash :size="20" />
						</template>
					</NcAppNavigationItem>
					<NcAppNavigationItem name="Einstellungen" @click="store.settingsOpen = true">
						<template #icon>
							<IconCog :size="20" />
						</template>
					</NcAppNavigationItem>
				</div>
			</template>
		</NcAppNavigation>

		<NcAppContent :page-heading="heading">
			<div v-if="loadError" class="tp-page">
				<NcEmptyContent name="Die App konnte nicht geladen werden" :description="loadError">
					<template #icon>
						<IconAlert />
					</template>
					<template #action>
						<NcButton @click="load">
							Erneut versuchen
						</NcButton>
					</template>
				</NcEmptyContent>
			</div>
			<div v-else-if="!store.loaded" class="tp-loading">
				<NcLoadingIcon :size="44" />
			</div>
			<template v-else>
				<StatusBanner v-if="store.route.view !== 'edit' && store.route.view !== 'event'" />
				<UpcomingView v-if="store.route.view === 'upcoming'" />
				<WeekView v-else-if="store.route.view === 'week'" />
				<PostsView v-else-if="store.route.view === 'posts'" key="posts" />
				<PostsView v-else-if="store.route.view === 'review'" key="review" review />
				<PostEditor v-else-if="store.route.view === 'edit'" :key="String(store.route.id)" :post-id="store.route.id" />
				<ChannelsView v-else-if="store.route.view === 'channels'" />
				<CollectionsView v-else-if="store.route.view === 'collections'" />
				<CollectionEditor v-else-if="store.route.view === 'collection'" :key="'c' + store.route.id" :collection-id="store.route.id" />
				<LogView v-else-if="store.route.view === 'log'" />
				<DayView v-else-if="store.route.view === 'day'" />
				<EventsView v-else-if="store.route.view === 'events'" />
				<EventEditor v-else-if="store.route.view === 'event'" :key="'e' + store.route.id" :event-id="store.route.id" />
				<TemplatesView v-else-if="store.route.view === 'templates'" />
				<TrashView v-else-if="store.route.view === 'trash'" />
				<PollsView v-else-if="store.route.view === 'polls'" />
				<AgentsView v-else-if="store.route.view === 'agents'" />
				<StatsView v-else-if="store.route.view === 'stats'" />
				<CalendarView v-else-if="store.route.view === 'calendar'" />
				<LivestreamView v-else-if="store.route.view === 'live'" />
			</template>
		</NcAppContent>

		<SettingsDialog v-if="store.loaded" />
	</NcContent>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcAppNavigation from '@nextcloud/vue/components/NcAppNavigation'
import NcAppNavigationCaption from '@nextcloud/vue/components/NcAppNavigationCaption'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcAppNavigationNew from '@nextcloud/vue/components/NcAppNavigationNew'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcContent from '@nextcloud/vue/components/NcContent'
import NcCounterBubble from '@nextcloud/vue/components/NcCounterBubble'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import IconAlert from 'vue-material-design-icons/AlertCircle.vue'
import IconBookshelf from 'vue-material-design-icons/Bookshelf.vue'
import IconBullhorn from 'vue-material-design-icons/Bullhorn.vue'
import IconBroadcast from 'vue-material-design-icons/Broadcast.vue'
import IconCalendarClock from 'vue-material-design-icons/CalendarClock.vue'
import IconCalendarStar from 'vue-material-design-icons/CalendarStar.vue'
import IconCalendarWeek from 'vue-material-design-icons/CalendarWeek.vue'
import IconChart from 'vue-material-design-icons/ChartLine.vue'
import IconMoon from 'vue-material-design-icons/MoonWaxingCrescent.vue'
import IconChat from 'vue-material-design-icons/ChatOutline.vue'
import IconCheckDecagram from 'vue-material-design-icons/CheckDecagramOutline.vue'
import IconCog from 'vue-material-design-icons/Cog.vue'
import IconHistory from 'vue-material-design-icons/History.vue'
import IconList from 'vue-material-design-icons/FormatListBulleted.vue'
import IconPlus from 'vue-material-design-icons/Plus.vue'
import IconPoll from 'vue-material-design-icons/Poll.vue'
import IconRobot from 'vue-material-design-icons/RobotOutline.vue'
import IconTemplate from 'vue-material-design-icons/FileDocumentEdit.vue'
import IconTrash from 'vue-material-design-icons/TrashCanOutline.vue'

import SettingsDialog from './components/SettingsDialog.vue'
import StatusBanner from './components/StatusBanner.vue'
import AgentsView from './views/AgentsView.vue'
import CalendarView from './views/CalendarView.vue'
import LivestreamView from './views/LivestreamView.vue'
import StatsView from './views/StatsView.vue'
import ChannelsView from './views/ChannelsView.vue'
import CollectionEditor from './views/CollectionEditor.vue'
import CollectionsView from './views/CollectionsView.vue'
import DayView from './views/DayView.vue'
import EventEditor from './views/EventEditor.vue'
import EventsView from './views/EventsView.vue'
import LogView from './views/LogView.vue'
import PostEditor from './views/PostEditor.vue'
import PollsView from './views/PollsView.vue'
import PostsView from './views/PostsView.vue'
import TemplatesView from './views/TemplatesView.vue'
import TrashView from './views/TrashView.vue'
import UpcomingView from './views/UpcomingView.vue'
import WeekView from './views/WeekView.vue'
import { loadState } from '@nextcloud/initial-state'
import { errorMessage } from './api.js'
import { canApproveIn, go, initRouter, loadAll, loadStatus, pendingForMe, store } from './store.js'
import { isOverdue } from './utils.js'

const loadError = ref('')
const agentsAvailable = loadState('telegramplaner', 'agents', false)

const errorCount = computed(() => store.posts.filter(p => p.lastStatus === 'error').length)
const isModerator = computed(() => store.channels.some(c => canApproveIn(c)))
const pendingCount = computed(() => pendingForMe().length)
const overdueCount = computed(() => store.posts.filter(p => isOverdue(p)).length)
const logProblems = computed(() => (store.status?.failed || 0) + (store.status?.missed || 0))

const heading = computed(() => ({
	upcoming: 'Demnächst',
	posts: 'Alle Posts',
	review: 'Zur Freigabe',
	edit: 'Post bearbeiten',
	channels: 'Kanäle',
	collections: 'Sammlungen',
	collection: 'Sammlung',
	log: 'Verlauf',
	day: 'Tagesvorschau',
	events: 'Veranstaltungen',
	event: 'Veranstaltung',
	templates: 'Vorlagen',
	trash: 'Papierkorb',
	polls: 'Umfragen',
	agents: 'Agenten',
	stats: 'Auswertung',
	calendar: 'Biblischer Kalender',
	live: 'Livestreams',
}[store.route.view] || 'Telegram-Planer'))

async function load() {
	loadError.value = ''
	try {
		await loadAll()
		loadStatus()
	} catch (e) {
		loadError.value = errorMessage(e)
	}
}

onMounted(() => {
	initRouter()
	load()
})
</script>

<style>
/* Farben für Sonne und Mond, passend zu hellem und dunklem Design.
   Global, weil Dialoge außerhalb des App-Containers gerendert werden. */
:root {
	--tp-dusk: #b4621b;
	--tp-dusk-soft: #f6e6d3;
	--tp-night: #39477a;
	--tp-moon-shadow: #39477a;
	--tp-moonlight: #f3e7b8;
	--tp-chat: #dfe7ee;
	--tp-live: #d22f43;
	--tp-live-text: #b81f33;
	--tp-radius: var(--border-radius-container, 12px);
	--tp-radius-small: var(--border-radius-element, 8px);
	--tp-gap: calc(var(--default-grid-baseline, 4px) * 4);
	--tp-surface: var(--color-main-background);
	--tp-surface-raised: var(--color-main-background);
	--tp-line: var(--color-border);
	--tp-line-strong: var(--color-border-dark);
	--tp-shadow: 0 1px 2px rgba(0, 0, 0, 0.04), 0 2px 8px rgba(0, 0, 0, 0.04);
}
body[data-themes*='dark'] {
	--tp-dusk: #e8a25c;
	--tp-dusk-soft: #3a2a1b;
	--tp-night: #8f9fe0;
	--tp-moon-shadow: #2b3352;
	--tp-moonlight: #f3e7b8;
	--tp-chat: #1c242c;
	--tp-live-text: #ff7a8a;
	--tp-surface-raised: var(--color-background-hover);
	--tp-shadow: none;
}
@media (prefers-color-scheme: dark) {
	body[data-themes*='default'] {
		--tp-dusk: #e8a25c;
		--tp-dusk-soft: #3a2a1b;
		--tp-night: #8f9fe0;
		--tp-moon-shadow: #2b3352;
		--tp-chat: #1c242c;
		--tp-live-text: #ff7a8a;
		--tp-surface-raised: var(--color-background-hover);
		--tp-shadow: none;
	}
}

/* ---- Seitenrahmen ---- */
.tp-page {
	max-width: 1120px;
	margin: 0 auto;
	padding: calc(var(--default-grid-baseline, 4px) * 4) calc(var(--default-grid-baseline, 4px) * 8) 72px;
}
.tp-page__header {
	display: flex;
	align-items: center;
	flex-wrap: wrap;
	gap: 8px 12px;
	min-height: var(--default-clickable-area, 44px);
	margin: 0 0 24px 40px;
}
.tp-page__heading {
	flex: 1 1 auto;
	min-width: 0;
}
.tp-page__title {
	margin: 0;
	font-size: 1.55em;
	font-weight: 650;
	line-height: 1.25;
	letter-spacing: -0.01em;
	flex: 1 1 auto;
}
.tp-page__subtitle {
	margin: 2px 0 0;
	color: var(--color-text-maxcontrast);
	max-width: 70ch;
}
.tp-muted {
	color: var(--color-text-maxcontrast);
}
.tp-tabular {
	font-variant-numeric: tabular-nums;
}

/* ---- Abschnitte und Karten ---- */
.tp-section {
	margin: 0 0 28px;
}
.tp-section__title {
	display: flex;
	align-items: baseline;
	gap: 8px;
	margin: 0 0 10px;
	font-size: 1em;
	font-weight: 650;
}
.tp-section__count {
	color: var(--color-text-maxcontrast);
	font-weight: 500;
	font-variant-numeric: tabular-nums;
}
.tp-card {
	background: var(--tp-surface-raised);
	border: 1px solid var(--tp-line);
	border-radius: var(--tp-radius);
	box-shadow: var(--tp-shadow);
}
.tp-card--pad {
	padding: 16px 20px;
}
.tp-list {
	list-style: none;
	margin: 0;
	padding: 0;
	display: flex;
	flex-direction: column;
	gap: 8px;
}

/* ---- Chips ---- */
.tp-chip {
	display: inline-flex;
	align-items: center;
	gap: 5px;
	padding: 0 9px;
	min-height: 22px;
	border-radius: var(--border-radius-pill, 999px);
	font-size: 0.82em;
	font-weight: 600;
	line-height: 1;
	white-space: nowrap;
	background: color-mix(in srgb, var(--tp-chip, var(--color-text-maxcontrast)) 13%, transparent);
	color: var(--tp-chip-text, var(--color-main-text));
}
.tp-chip::before {
	content: '';
	width: 6px;
	height: 6px;
	border-radius: 50%;
	background: var(--tp-chip, var(--color-text-maxcontrast));
	flex: none;
}
.tp-chip--plain::before {
	display: none;
}
.tp-chip--primary {
	--tp-chip: var(--color-primary-element);
}
.tp-chip--success {
	--tp-chip: var(--color-element-success, var(--color-success));
	--tp-chip-text: var(--color-success-text, var(--color-main-text));
}
.tp-chip--warning {
	--tp-chip: var(--color-element-warning, var(--color-warning));
	--tp-chip-text: var(--color-warning-text, var(--color-main-text));
}
.tp-chip--error {
	--tp-chip: var(--color-element-error, var(--color-error));
	--tp-chip-text: var(--color-error-text, var(--color-error));
}
.tp-chip--muted {
	--tp-chip: var(--color-text-maxcontrast);
	--tp-chip-text: var(--color-text-maxcontrast);
}

/* ---- Filterleiste ---- */
.tp-segmented {
	display: inline-flex;
	flex-wrap: wrap;
	gap: 2px;
	padding: 3px;
	border-radius: var(--border-radius-pill, 999px);
	background: var(--color-background-dark);
}
.tp-segmented .tp-segmented__item {
	display: inline-flex;
	align-items: center;
	gap: 6px;
	margin: 0;
	min-height: 32px;
	padding: 0 12px;
	border: 0;
	border-radius: var(--border-radius-pill, 999px);
	background: transparent;
	color: var(--color-main-text);
	font-weight: 500;
	cursor: pointer;
}
.tp-segmented .tp-segmented__item:hover {
	background: var(--color-background-hover);
}
.tp-segmented .tp-segmented__item--on,
.tp-segmented .tp-segmented__item--on:hover {
	background: var(--color-main-background);
	box-shadow: 0 1px 3px rgba(0, 0, 0, 0.12);
	font-weight: 650;
}
.tp-segmented .tp-segmented__item:focus-visible {
	outline: 2px solid var(--color-main-text);
	outline-offset: -2px;
}
.tp-segmented__count {
	color: var(--color-text-maxcontrast);
	font-variant-numeric: tabular-nums;
	font-weight: 500;
}
.tp-segmented__count--alert {
	color: var(--color-error-text, var(--color-error));
	font-weight: 650;
}

@media (max-width: 700px) {
	.tp-page {
		padding: 12px 12px 64px;
	}
	.tp-page__header {
		margin-bottom: 16px;
	}
	.tp-segmented {
		flex-wrap: nowrap;
		max-width: 100%;
		overflow-x: auto;
		scrollbar-width: none;
	}
	.tp-segmented .tp-segmented__item {
		flex: none;
	}
}
</style>

<style scoped>
.tp-loading {
	display: flex;
	justify-content: center;
	padding-top: 20vh;
}
.tp-nav-footer {
	padding: calc(var(--default-grid-baseline, 4px) * 2);
}
</style>
