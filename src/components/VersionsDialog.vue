<template>
	<NcDialog :open="open"
		name="Frühere Fassungen"
		size="large"
		@update:open="$emit('update:open', $event)">
		<div class="versions">
			<p class="tp-muted versions__hint">
				Bei jedem Speichern wird die vorherige Fassung aufbewahrt (die letzten 50). Eine geladene Fassung
				erscheint im Formular; erst mit „Speichern“ wird sie wieder gültig.
			</p>
			<div v-if="loading" class="versions__loading">
				<NcLoadingIcon :size="28" />
			</div>
			<p v-else-if="!list.length" class="tp-muted">
				Es gibt noch keine früheren Fassungen. Sie entstehen, sobald der Post geändert und gespeichert wird.
			</p>
			<div v-else class="versions__grid">
				<ol class="versions__list" aria-label="Fassungen">
					<li v-for="v in list" :key="v.id">
						<button type="button"
							class="versions__item"
							:class="{ 'versions__item--active': selected && selected.id === v.id }"
							:aria-pressed="selected && selected.id === v.id ? 'true' : 'false'"
							@click="selected = v">
							<strong class="tp-tabular">{{ fmtDateTimeShort(v.createdAt, tz) }}</strong>
							<span class="tp-muted">{{ v.userName }}</span>
						</button>
					</li>
				</ol>
				<div v-if="selected" class="versions__detail">
					<h4 class="versions__title">
						{{ selected.title || 'Ohne Titel' }}
					</h4>
					<p v-if="selected.mediaPath" class="tp-muted">
						Datei: {{ selected.mediaPath }}
					</p>
					<pre class="versions__content">{{ selected.content || '(kein Text)' }}</pre>
					<NcButton variant="primary" :disabled="restoring" @click="restore">
						<template #icon>
							<NcLoadingIcon v-if="restoring" :size="20" />
							<IconRestore v-else :size="20" />
						</template>
						Diese Fassung ins Formular laden
					</NcButton>
				</div>
			</div>
		</div>
	</NcDialog>
</template>

<script setup>
import { ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { showError } from '@nextcloud/dialogs'
import IconRestore from 'vue-material-design-icons/Restore.vue'
import { api, errorMessage } from '../api.js'
import { timezone } from '../store.js'
import { fmtDateTimeShort } from '../utils.js'

const props = defineProps({
	open: { type: Boolean, default: false },
	postId: { type: Number, default: null },
})
const emit = defineEmits(['update:open', 'restore'])

const tz = timezone()
const list = ref([])
const loading = ref(false)
const restoring = ref(false)
const selected = ref(null)

watch(() => props.open, async (open) => {
	if (!open || !props.postId) {
		return
	}
	loading.value = true
	selected.value = null
	try {
		list.value = await api.versions(props.postId)
		selected.value = list.value[0] || null
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		loading.value = false
	}
})

async function restore() {
	restoring.value = true
	try {
		const data = await api.version(props.postId, selected.value.id)
		emit('restore', data, selected.value)
		emit('update:open', false)
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		restoring.value = false
	}
}
</script>

<style scoped>
.versions {
	display: flex;
	flex-direction: column;
	gap: 12px;
	min-height: 260px;
	padding-bottom: 12px;
}
.versions__hint {
	max-width: 75ch;
	margin: 0;
}
.versions__loading {
	display: flex;
	justify-content: center;
	padding: 32px;
}
.versions__grid {
	display: grid;
	grid-template-columns: minmax(180px, 240px) minmax(0, 1fr);
	gap: 16px;
	align-items: start;
}
.versions__list {
	display: flex;
	flex-direction: column;
	gap: 2px;
	max-height: 55vh;
	margin: 0;
	padding: 0;
	overflow-y: auto;
	list-style: none;
}
.versions__item {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	width: 100%;
	margin: 0;
	padding: 6px 10px;
	border: none;
	border-radius: var(--border-radius-element, 8px);
	background: transparent;
	text-align: start;
	font-weight: normal;
}
.versions__item:hover {
	background: var(--color-background-hover);
}
.versions__item--active {
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
}
.versions__detail {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	gap: 8px;
	min-width: 0;
}
.versions__title {
	margin: 0;
	font-size: 1.1em;
}
.versions__content {
	width: 100%;
	max-height: 40vh;
	margin: 0;
	padding: 10px 12px;
	overflow: auto;
	border-radius: var(--border-radius-element, 8px);
	background: var(--color-background-dark);
	white-space: pre-wrap;
	overflow-wrap: anywhere;
	font-family: var(--font-face-monospace, monospace);
	font-size: 0.9em;
}
@media (max-width: 700px) {
	.versions__grid {
		grid-template-columns: minmax(0, 1fr);
	}
}
</style>
