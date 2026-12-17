<template>
	<div class="tp-page polls">
		<header class="tp-page__header">
			<h2 class="tp-page__title">
				Umfragen
			</h2>
			<NcButton v-if="list && list.length" :disabled="saving" @click="saveAll">
				<template #icon>
					<NcLoadingIcon v-if="saving" :size="20" />
					<IconSave v-else :size="20" />
				</template>
				In Nextcloud speichern
			</NcButton>
			<NcButton v-if="list && list.length" :href="exportUrl" variant="tertiary">
				<template #icon>
					<IconDownload :size="20" />
				</template>
				CSV herunterladen
			</NcButton>
		</header>
		<p class="polls__intro tp-muted">
			Ergebnisse gesendeter Umfragen. Die Stimmen kommen laufend aus Telegram; geschlossene Umfragen werden – wenn beim Post
			eingestellt – automatisch als Tabelle unter „Telegram-Planer/Umfragen“ in deinen Dateien abgelegt.
		</p>

		<div v-if="loading && !list" class="polls__loading">
			<NcLoadingIcon :size="32" />
		</div>
		<NcEmptyContent v-else-if="list && !list.length"
			name="Noch keine Umfrage gesendet"
			description="Lege einen Post an und wähle oben im Editor „Umfrage“.">
			<template #icon>
				<IconPoll />
			</template>
			<template #action>
				<NcButton variant="primary" @click="newPoll">
					Umfrage planen
				</NcButton>
			</template>
		</NcEmptyContent>

		<div v-else-if="list" class="polls__list">
			<article v-for="p in list" :key="p.id" class="poll">
				<header class="poll__head">
					<h3 class="poll__question">
						{{ p.question }}
					</h3>
					<span class="poll__state" :class="{ 'poll__state--open': !p.closed }">
						{{ p.closed ? 'geschlossen' : 'läuft' }}
					</span>
				</header>
				<p class="tp-muted poll__meta">
					{{ p.quiz ? 'Quiz' : 'Umfrage' }}, gesendet {{ fmtDateTimeShort(p.createdAt, tz) }},
					{{ p.total === 1 ? '1 Teilnahme' : `${p.total} Teilnahmen` }}
					<template v-if="!p.closed && p.closeAt">
						, schließt {{ fmtRelative(p.closeAt) }}
					</template>
					<template v-if="p.postId">
						–
						<a :href="postUrl(p.postId)" class="poll__link" @click.prevent="go('edit', p.postId)">Post öffnen</a>
					</template>
				</p>
				<ol class="poll__answers">
					<li v-for="(a, i) in p.answers"
						:key="i"
						class="answer"
						:class="{ 'answer--top': isTop(p, a), 'answer--correct': a.correct }">
						<div class="answer__row">
							<span class="answer__text">
								<IconCheck v-if="a.correct" :size="16" class="answer__mark" />
								{{ a.text }}
							</span>
							<span class="answer__num tp-tabular">{{ fmtPercent(a.percent) }} <span class="tp-muted">({{ a.votes }})</span></span>
						</div>
						<div class="answer__bar" aria-hidden="true">
							<span :style="{ width: Math.max(a.percent, a.votes ? 1 : 0) + '%' }" />
						</div>
					</li>
				</ol>
			</article>
		</div>
	</div>
</template>

<script setup>
import { onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { generateUrl } from '@nextcloud/router'
import IconCheck from 'vue-material-design-icons/Check.vue'
import IconDownload from 'vue-material-design-icons/Download.vue'
import IconPoll from 'vue-material-design-icons/Poll.vue'
import IconSave from 'vue-material-design-icons/ContentSave.vue'

import { api, errorMessage } from '../api.js'
import { go, newPostWith, timezone } from '../store.js'
import { fmtDateTimeShort, fmtRelative } from '../utils.js'

const tz = timezone()
const list = ref(null)
const loading = ref(false)
const saving = ref(false)
const exportUrl = api.pollsExportUrl()

function postUrl(id) {
	return generateUrl(`/apps/telegramplaner/post/${id}`)
}

function fmtPercent(v) {
	return v.toLocaleString('de-DE', { maximumFractionDigits: 1 }) + ' %'
}

function isTop(p, a) {
	return a.votes > 0 && a.votes === Math.max(...p.answers.map(x => x.votes))
}

function newPoll() {
	newPostWith({ options: { kind: 'poll' } })
}

async function saveAll() {
	saving.value = true
	try {
		const result = await api.savePolls()
		showSuccess(`Gespeichert unter ${result.path}`)
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		saving.value = false
	}
}

onMounted(async () => {
	loading.value = true
	try {
		list.value = await api.polls()
	} catch (e) {
		showError(errorMessage(e))
		list.value = []
	} finally {
		loading.value = false
	}
})
</script>

<style scoped>
.polls__intro {
	max-width: 75ch;
	margin: -8px 0 24px 40px;
	line-height: 1.5;
}
.polls__loading {
	display: flex;
	justify-content: center;
	padding: 48px;
}
.polls__list {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(340px, 1fr));
	gap: 20px;
}
.poll {
	padding: 14px 16px 16px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large, 12px);
}
.poll__head {
	display: flex;
	align-items: flex-start;
	justify-content: space-between;
	gap: 12px;
}
.poll__question {
	margin: 0;
	font-size: 1.05em;
	font-weight: 600;
	line-height: 1.35;
	overflow-wrap: anywhere;
}
.poll__state {
	flex: 0 0 auto;
	padding: 0 8px;
	border-radius: var(--border-radius-pill, 999px);
	background: var(--color-background-dark);
	font-size: 0.85em;
}
.poll__state--open {
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
}
.poll__meta {
	margin: 4px 0 12px;
	font-size: 0.9em;
}
.poll__link {
	color: var(--color-primary-element);
	text-decoration: underline;
}
.poll__answers {
	display: flex;
	flex-direction: column;
	gap: 10px;
	margin: 0;
	padding: 0;
	list-style: none;
}
.answer__row {
	display: flex;
	justify-content: space-between;
	gap: 12px;
	margin-bottom: 3px;
}
.answer__text {
	display: inline-flex;
	align-items: center;
	gap: 4px;
	overflow-wrap: anywhere;
}
.answer__mark {
	color: var(--color-success-text, var(--color-success));
}
.answer__num {
	flex: 0 0 auto;
}
.answer--top .answer__text,
.answer--top .answer__num {
	font-weight: 600;
}
.answer__bar {
	height: 8px;
	overflow: hidden;
	border-radius: 4px;
	background: var(--color-background-dark);
}
.answer__bar span {
	display: block;
	height: 100%;
	border-radius: 4px;
	background: var(--color-text-maxcontrast);
}
.answer--top .answer__bar span {
	background: var(--color-primary-element);
}
.answer--correct .answer__bar span {
	background: var(--color-success);
}
@media (max-width: 700px) {
	.polls__intro {
		margin-left: 0;
	}
}
</style>
