<template>
	<div class="tp-page collections">
		<header class="tp-page__header">
			<h2 class="tp-page__title">
				Sammlungen
			</h2>
			<NcButton @click="openDialog('verses')">
				<template #icon>
					<IconBookPlus :size="20" />
				</template>
				Neue Versliste
			</NcButton>
			<NcButton @click="openDialog('pool')">
				<template #icon>
					<IconShuffle :size="20" />
				</template>
				Neue Zufallssammlung
			</NcButton>
		</header>

		<p class="collections__intro">
			Sammlungen liefern die wechselnden Teile eines Posts. Im Post wählst du sie unter „Bausteine“.
			Alle im Team können sie verwenden; ändern kann sie, wer sie angelegt hat.
		</p>

		<section class="group">
			<h3 class="group__title">
				Verslisten
			</h3>
			<p class="group__hint tp-muted">
				Für „Vers des Tages“, „Vers der Woche“ oder Verse der Reihe nach. Im Text steht der Vers dort, wo <code>{vers}</code> steht.
			</p>

			<ul v-if="verseLists.length" class="rows">
				<li v-for="c in verseLists" :key="c.id">
					<a class="row" :href="href(c)" @click.prevent="go('collection', c.id)">
						<span class="row__icon" aria-hidden="true"><IconBook :size="22" /></span>
						<span class="row__info">
							<strong class="row__name">{{ c.name }}</strong>
							<span class="tp-muted">{{ verseLine(c) }}</span>
						</span>
						<span class="row__meta tp-muted">{{ metaLine(c) }}</span>
					</a>
				</li>
			</ul>

			<div class="starter" :class="{ 'starter--first': verseLists.length === 0 }">
				<p v-if="verseLists.length === 0" class="starter__lead">
					Noch keine Versliste. Am schnellsten geht es mit einer fertigen Startliste:
				</p>
				<p v-else class="starter__lead tp-muted">
					Startliste hinzufügen:
				</p>
				<div class="starter__buttons">
					<NcButton :variant="verseLists.length === 0 ? 'primary' : 'secondary'" :disabled="!!creating" @click="starter('day')">
						<template #icon>
							<NcLoadingIcon v-if="creating === 'day'" :size="20" />
							<IconCalendarToday v-else :size="20" />
						</template>
						Vers des Tages (366 Verse)
					</NcButton>
					<NcButton :disabled="!!creating" @click="starter('week')">
						<template #icon>
							<NcLoadingIcon v-if="creating === 'week'" :size="20" />
							<IconCalendarWeek v-else :size="20" />
						</template>
						Vers der Woche (52 Verse)
					</NcButton>
					<NcButton :disabled="!!creating" @click="starter('pairs')">
						<template #icon>
							<NcLoadingIcon v-if="creating === 'pairs'" :size="20" />
							<IconBookOpen v-else :size="20" />
						</template>
						Doppelvers (53 Paare)
					</NcButton>
				</div>
				<p class="starter__lead tp-muted starter__note">
					Doppelvers: je ein Vers aus dem Tanach und die zugehörige Stelle im Neuen Testament, etwa Jes 7,14 und Mt 1,23.
				</p>
			</div>

			<NcNoteCard type="info" class="bible-note">
				<p>
					Mitgeliefert ist der gemeinfreie Text der <strong>Lutherbibel 1912</strong>. Ihre Verszählung entspricht der Schlachter-Bibel.
				</p>
				<p>
					Die <strong>Schlachter 2000</strong> ist urheberrechtlich geschützt und kann deshalb nicht mitgeliefert werden.
					Ihre Texte kannst du in einer eigenen Versliste eintragen oder aus einer Datei importieren und als Übersetzung „Schlachter 2000“ angeben.
					Wer sie regelmäßig in einem Kanal veröffentlicht, braucht die Erlaubnis der Genfer Bibelgesellschaft.
				</p>
			</NcNoteCard>
		</section>

		<section class="group">
			<h3 class="group__title">
				Zufallssammlungen
			</h3>
			<p class="group__hint tp-muted">
				Bilder, Videos oder Texte, von denen bei jedem Termin einer gesendet wird. Im Text steht der Eintrag dort, wo <code>{zufall}</code> steht.
			</p>

			<ul v-if="pools.length" class="rows">
				<li v-for="c in pools" :key="c.id">
					<a class="row" :href="href(c)" @click.prevent="go('collection', c.id)">
						<span class="row__icon" aria-hidden="true">
							<IconFolderImage v-if="c.source === 'folder'" :size="22" />
							<IconTextBoxMultiple v-else :size="22" />
						</span>
						<span class="row__info">
							<strong class="row__name">{{ c.name }}</strong>
							<span class="tp-muted">{{ poolLine(c) }}</span>
						</span>
						<span class="row__meta tp-muted">{{ metaLine(c) }}</span>
					</a>
				</li>
			</ul>
			<div v-else class="empty-pool">
				<p class="tp-muted">
					Noch keine Zufallssammlung. Lege einen Ordner mit Bildern an, etwa „Telegram/Schabbat“, oder schreibe eine Liste kurzer Texte.
				</p>
				<NcButton variant="primary" @click="openDialog('pool')">
					Zufallssammlung anlegen
				</NcButton>
			</div>
		</section>

		<CollectionDialog v-model:open="dialogOpen" :kind="dialogKind" @created="created" />
	</div>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { generateUrl } from '@nextcloud/router'
import IconBook from 'vue-material-design-icons/BookOpenVariant.vue'
import IconBookPlus from 'vue-material-design-icons/BookPlus.vue'
import IconCalendarToday from 'vue-material-design-icons/CalendarToday.vue'
import IconBookOpen from 'vue-material-design-icons/BookOpenVariant.vue'
import IconCalendarWeek from 'vue-material-design-icons/CalendarWeek.vue'
import IconFolderImage from 'vue-material-design-icons/FolderImage.vue'
import IconShuffle from 'vue-material-design-icons/ShuffleVariant.vue'
import IconTextBoxMultiple from 'vue-material-design-icons/TextBoxMultipleOutline.vue'

import CollectionDialog from '../components/CollectionDialog.vue'
import { api, errorMessage } from '../api.js'
import { BIBLE, currentUserId, go, reloadCollections, store } from '../store.js'

const dialogOpen = ref(false)
const dialogKind = ref('verses')
const creating = ref('')

const verseLists = computed(() => store.collections.filter(c => c.kind === 'verses'))
const pools = computed(() => store.collections.filter(c => c.kind === 'pool'))

function href(c) {
	return generateUrl(`/apps/telegramplaner/collection/${c.id}`)
}

function count(n, one, many) {
	return n === 1 ? `1 ${one}` : `${n} ${many}`
}

function verseLine(c) {
	const parts = [c.pairs ? `Doppelvers, ${count(c.count, 'Paar', 'Paare')}` : count(c.count, 'Vers', 'Verse')]
	parts.push(c.translationLabel ? `${BIBLE}, eigene Texte: ${c.translationLabel}` : BIBLE)
	return parts.join(', ')
}

function poolLine(c) {
	if (c.source === 'folder') {
		return `Ordner ${c.folderPath}, ${count(c.count, 'Eintrag', 'Einträge')}`
	}
	return count(c.count, 'Text', 'Texte')
}

function metaLine(c) {
	const parts = []
	if (c.ownerId !== currentUserId) {
		parts.push(`von ${c.ownerName}`)
	}
	parts.push(c.usage === 0 ? 'nicht verwendet' : `in ${count(c.usage, 'Post', 'Posts')}`)
	return parts.join(', ')
}

function openDialog(kind) {
	dialogKind.value = kind
	dialogOpen.value = true
}

async function created(collection) {
	await reloadCollections()
	go('collection', collection.id)
}

async function starter(which) {
	creating.value = which
	try {
		const collection = await api.starter(which)
		await reloadCollections()
		showSuccess(`„${collection.name}“ mit ${collection.count} Versen angelegt`)
		go('collection', collection.id)
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		creating.value = ''
	}
}

onMounted(() => {
	reloadCollections().catch(() => {})
})
</script>

<style scoped>
.collections__intro {
	max-width: 70ch;
	margin: -8px 0 24px 40px;
	line-height: 1.5;
}
.group {
	margin-bottom: 40px;
}
.group__title {
	margin: 0;
	padding-bottom: 6px;
	border-bottom: 1px solid var(--color-border);
	font-size: 1.15em;
	font-weight: 600;
}
.group__hint {
	max-width: 70ch;
	margin: 8px 0 12px;
}
.group code {
	padding: 0 4px;
	border-radius: 4px;
	background: var(--color-background-dark);
}
.rows {
	list-style: none;
	margin: 0 0 16px;
	padding: 0;
	background: var(--tp-surface-raised);
	border: 1px solid var(--tp-line);
	border-radius: var(--tp-radius);
	box-shadow: var(--tp-shadow);
	overflow: hidden;
}
.row {
	display: grid;
	grid-template-columns: auto minmax(0, 1fr) auto;
	align-items: center;
	gap: 14px;
	padding: 12px 16px;
	color: inherit;
}
.row + .row {
	border-top: 1px solid var(--tp-line);
}
.row:hover,
.row:focus-visible {
	background: var(--color-background-hover);
}
.row:focus-visible {
	outline: 2px solid var(--color-primary-element);
	outline-offset: -2px;
}
.row__icon {
	display: inline-flex;
	align-items: center;
	justify-content: center;
	width: 40px;
	height: 40px;
	border-radius: var(--border-radius-element, 8px);
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
}
.row__info {
	display: flex;
	flex-direction: column;
	min-width: 0;
}
.row__info > * {
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}
.row__name {
	font-size: 1.05em;
}
.row__meta {
	white-space: nowrap;
}
.starter {
	margin: 0 0 16px;
}
.starter--first {
	padding: 16px;
	border: 1px dashed var(--color-border-dark);
	border-radius: var(--border-radius-large, 12px);
}
.starter__lead {
	margin: 0 0 10px;
}
.starter__note {
	margin-top: 10px;
	font-size: 0.9em;
}
.starter__buttons {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
}
.bible-note {
	max-width: 80ch;
}
.bible-note p + p {
	margin-top: 6px;
}
.empty-pool p {
	max-width: 70ch;
	margin: 0 0 10px;
}
@media (max-width: 700px) {
	.collections__intro {
		margin-left: 0;
	}
	.row {
		grid-template-columns: auto minmax(0, 1fr);
	}
	.row__meta {
		grid-column: 2;
	}
}
</style>
