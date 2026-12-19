<template>
	<div class="tp-page trash">
		<header class="tp-page__header">
			<h2 class="tp-page__title">
				Papierkorb
			</h2>
		</header>
		<p class="trash__intro tp-muted">
			Gelöschte Posts bleiben 30 Tage hier und lassen sich mit allen Einstellungen wiederherstellen.
			Wiederhergestellte Posts sind zunächst pausiert, damit nichts unerwartet gesendet wird.
		</p>

		<div v-if="loading && !list" class="trash__loading">
			<NcLoadingIcon :size="32" />
		</div>
		<NcEmptyContent v-else-if="list && !list.length" name="Der Papierkorb ist leer">
			<template #icon>
				<IconTrash />
			</template>
		</NcEmptyContent>
		<ul v-else-if="list" class="trash__list">
			<li v-for="t in list" :key="t.id" class="item">
				<div class="item__info">
					<strong>{{ t.title || 'Ohne Titel' }}</strong>
					<span class="tp-muted">
						{{ channelName(t.channelId) }}, gelöscht {{ fmtRelative(t.deletedAt) }} von {{ t.deletedByName }}
					</span>
					<span v-if="t.content" class="item__excerpt">{{ excerpt(t.content) }}</span>
					<span class="tp-muted item__purge">Wird {{ fmtRelative(t.purgeAt) }} endgültig gelöscht</span>
				</div>
				<div class="item__actions">
					<NcButton :disabled="busy === t.id" @click="restore(t)">
						<template #icon>
							<NcLoadingIcon v-if="busy === t.id" :size="20" />
							<IconRestore v-else :size="20" />
						</template>
						Wiederherstellen
					</NcButton>
					<NcActions>
						<NcActionButton close-after-click @click="purge(t)">
							<template #icon>
								<IconDelete :size="20" />
							</template>
							Endgültig löschen
						</NcActionButton>
					</NcActions>
				</div>
			</li>
		</ul>
	</div>
</template>

<script setup>
import { onMounted, ref } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { showError, showSuccess } from '@nextcloud/dialogs'
import IconDelete from 'vue-material-design-icons/Delete.vue'
import IconRestore from 'vue-material-design-icons/Restore.vue'
import IconTrash from 'vue-material-design-icons/TrashCanOutline.vue'

import { api, errorMessage } from '../api.js'
import { channelName, go, upsertPost } from '../store.js'
import { fmtRelative } from '../utils.js'

const list = ref(null)
const loading = ref(false)
const busy = ref(null)

function excerpt(text) {
	const plain = text.replace(/<[^>]+>/g, '').replace(/\s+/g, ' ').trim()
	return plain.length > 160 ? plain.slice(0, 160) + ' …' : plain
}

async function restore(t) {
	busy.value = t.id
	try {
		const post = await api.restoreTrash(t.id)
		upsertPost(post)
		list.value = list.value.filter(x => x.id !== t.id)
		showSuccess(`„${post.title}“ wiederhergestellt (pausiert)`)
		go('edit', post.id)
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		busy.value = null
	}
}

async function purge(t) {
	if (!window.confirm(`„${t.title}“ endgültig löschen? Das lässt sich nicht rückgängig machen.`)) {
		return
	}
	try {
		await api.purgeTrash(t.id)
		list.value = list.value.filter(x => x.id !== t.id)
		showSuccess('Endgültig gelöscht')
	} catch (e) {
		showError(errorMessage(e))
	}
}

onMounted(async () => {
	loading.value = true
	try {
		list.value = await api.trash()
	} catch (e) {
		showError(errorMessage(e))
		list.value = []
	} finally {
		loading.value = false
	}
})
</script>

<style scoped>
.trash__intro {
	max-width: 75ch;
	margin: -8px 0 24px 40px;
	line-height: 1.5;
}
.trash__loading {
	display: flex;
	justify-content: center;
	padding: 48px;
}
.trash__list {
	margin: 0;
	padding: 0;
	list-style: none;
	background: var(--tp-surface-raised);
	border: 1px solid var(--tp-line);
	border-radius: var(--tp-radius);
	box-shadow: var(--tp-shadow);
	overflow: hidden;
}
.item {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: space-between;
	gap: 12px;
	padding: 12px 16px;
}
.item + .item {
	border-top: 1px solid var(--tp-line);
}
.item__info {
	display: flex;
	flex: 1 1 320px;
	flex-direction: column;
	gap: 3px;
	min-width: 0;
}
.item__excerpt {
	max-width: 80ch;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}
.item__purge {
	font-size: 0.85em;
}
.item__actions {
	display: flex;
	align-items: center;
	gap: 4px;
}
@media (max-width: 700px) {
	.trash__intro {
		margin-left: 0;
	}
}
</style>
