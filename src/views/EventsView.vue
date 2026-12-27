<template>
	<div class="tp-page events">
		<header class="tp-page__header">
			<h2 class="tp-page__title">
				Veranstaltungen
			</h2>
			<NcButton variant="primary" @click="go('event', 'new')">
				<template #icon>
					<IconPlus :size="20" />
				</template>
				Neue Veranstaltung
			</NcButton>
		</header>

		<p class="events__intro tp-muted">
			Eine Veranstaltung einmal eingeben – die App plant daraus die Erinnerungen „in einer Woche“, „morgen“ und „heute“,
			auf Wunsch eine Countdown-Nachricht, die bis zum Beginn herunterzählt, auch in weiteren Kanälen. Veranstaltungen
			können sich wiederholen, z. B. jeden Mittwoch oder freitags vor Sonnenuntergang.
		</p>

		<div v-if="loading && !list" class="events__loading">
			<NcLoadingIcon :size="32" />
		</div>
		<NcEmptyContent v-else-if="list && !list.length"
			name="Noch keine Veranstaltung"
			description="Zum Beispiel ein Gemeindeabend, ein Lehrabend oder ein Livestream zu einem Fest.">
			<template #icon>
				<IconCalendarStar />
			</template>
			<template #action>
				<NcButton variant="primary" @click="go('event', 'new')">
					Erste Veranstaltung anlegen
				</NcButton>
			</template>
		</NcEmptyContent>

		<template v-else-if="list">
			<section v-for="group in groups" :key="group.key" class="events__group">
				<h3 class="events__group-title">
					{{ group.title }}
				</h3>
				<ul class="events__list">
					<li v-for="e in group.items" :key="e.id">
						<a class="event" :href="eventUrl(e.id)" @click.prevent="go('event', e.id)">
							<span class="event__date" aria-hidden="true">
								<span class="event__day tp-tabular">{{ dayNum(e) }}</span>
								<span class="event__month">{{ monthShort(e) }}</span>
							</span>
							<span class="event__info">
								<strong class="event__title">{{ e.title }}</strong>
								<span class="tp-muted">{{ when(e) }}{{ e.location ? `, ${e.location}` : '' }}</span>
								<span v-if="e.recurrenceSummary || e.countdown?.enabled" class="event__tags">
									<span v-if="e.recurrenceSummary" class="event__tag">
										<IconRepeat :size="14" />
										{{ e.recurrenceSummary }}
									</span>
									<span v-if="e.countdown?.enabled" class="event__tag">
										<IconTimer :size="14" />
										Countdown{{ e.countdown.targets?.length ? ` in ${e.countdown.targets.length + 1} Kanälen` : '' }}
									</span>
								</span>
								<span class="tp-muted">{{ channelName(e.channelId) }}, {{ postsLine(e) }}</span>
							</span>
						</a>
					</li>
				</ul>
			</section>
		</template>
	</div>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { showError } from '@nextcloud/dialogs'
import { generateUrl } from '@nextcloud/router'
import IconCalendarStar from 'vue-material-design-icons/CalendarStar.vue'
import IconPlus from 'vue-material-design-icons/Plus.vue'
import IconRepeat from 'vue-material-design-icons/Repeat.vue'
import IconTimer from 'vue-material-design-icons/TimerOutline.vue'

import { api, errorMessage } from '../api.js'
import { channelName, go } from '../store.js'
import { fmtDateTimeShort } from '../utils.js'

const list = ref(null)
const loading = ref(false)

const groups = computed(() => {
	const now = Date.now() / 1000
	const upcoming = (list.value || []).filter(e => e.startsAt >= now - 3 * 3600).sort((a, b) => a.startsAt - b.startsAt)
	const past = (list.value || []).filter(e => e.startsAt < now - 3 * 3600)
	const out = []
	if (upcoming.length) {
		out.push({ key: 'next', title: 'Bevorstehend', items: upcoming })
	}
	if (past.length) {
		out.push({ key: 'past', title: 'Vergangen', items: past })
	}
	return out
})

function eventUrl(id) {
	return generateUrl(`/apps/telegramplaner/event/${id}`)
}

function parts(e) {
	return new Date(e.startsAt * 1000)
}
function dayNum(e) {
	return parts(e).toLocaleDateString('de-DE', { day: 'numeric', timeZone: e.timezone })
}
function monthShort(e) {
	return parts(e).toLocaleDateString('de-DE', { month: 'short', timeZone: e.timezone })
}
function when(e) {
	return (e.recurrenceSummary ? 'Nächster Termin ' : '') + fmtDateTimeShort(e.startsAt, e.timezone) + ' Uhr'
}
function postsLine(e) {
	const posts = e.posts || []
	const open = posts.filter(p => p.nextRun && !p.lastRun).length
	if (!posts.length) {
		return 'keine Erinnerungen'
	}
	return `${posts.length} ${posts.length === 1 ? 'Erinnerung' : 'Erinnerungen'}${open ? `, ${open} noch offen` : ''}`
}

onMounted(async () => {
	loading.value = true
	try {
		list.value = await api.events()
	} catch (e) {
		showError(errorMessage(e))
		list.value = []
	} finally {
		loading.value = false
	}
})
</script>

<style scoped>
.events__intro {
	max-width: 75ch;
	margin: -8px 0 24px 40px;
	line-height: 1.5;
}
.events__loading {
	display: flex;
	justify-content: center;
	padding: 48px;
}
.events__group {
	margin-bottom: 28px;
}
.events__group-title {
	margin: 0 0 8px;
	font-size: 1.1em;
	font-weight: 600;
}
.events__list {
	margin: 0;
	padding: 0;
	list-style: none;
	background: var(--tp-surface-raised);
	border: 1px solid var(--tp-line);
	border-radius: var(--tp-radius);
	box-shadow: var(--tp-shadow);
	overflow: hidden;
}
.event {
	display: flex;
	align-items: center;
	gap: 16px;
	padding: 12px 16px;
	color: inherit;
}
.event + .event {
	border-top: 1px solid var(--tp-line);
}
.event:hover,
.event:focus-visible {
	background: var(--color-background-hover);
}
.event__date {
	display: inline-flex;
	flex: 0 0 auto;
	flex-direction: column;
	align-items: center;
	justify-content: center;
	width: 52px;
	height: 52px;
	border: 1px solid var(--color-border-dark);
	border-radius: var(--border-radius-large, 12px);
	line-height: 1.1;
}
.event__day {
	font-size: 1.3em;
	font-weight: 700;
}
.event__month {
	font-size: 0.8em;
	color: var(--color-text-maxcontrast);
}
.event__info {
	display: flex;
	flex-direction: column;
	gap: 2px;
	min-width: 0;
}
.event__title {
	font-size: 1.05em;
}
.event__tags {
	display: flex;
	flex-wrap: wrap;
	gap: 4px 8px;
	margin-top: 2px;
}
.event__tag {
	display: inline-flex;
	align-items: center;
	gap: 4px;
	padding: 1px 8px;
	border-radius: 999px;
	background: var(--color-background-dark);
	font-size: 0.85em;
}
@media (max-width: 700px) {
	.events__intro {
		margin-left: 0;
	}
}
</style>
