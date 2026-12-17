<template>
	<section class="comments" aria-label="Kommentare im Team">
		<h3 class="comments__title">
			Kommentare im Team
			<span v-if="list.length" class="comments__count">{{ list.length }}</span>
		</h3>
		<p v-if="loading && !list.length" class="tp-muted">
			Kommentare werden geladen …
		</p>
		<p v-else-if="!list.length" class="comments__empty tp-muted">
			Noch keine Kommentare. Hinweise zum Post landen hier; wer am Post beteiligt ist, wird benachrichtigt.
		</p>
		<ol v-else class="comments__list">
			<li v-for="c in list" :key="c.id" class="comment" :class="{ 'comment--own': c.own }">
				<div class="comment__head">
					<NcAvatar :user="c.userId" :display-name="c.userName" :size="24" />
					<strong>{{ c.userName }}</strong>
					<span class="tp-muted" :title="fmtDateTimeShort(c.createdAt, tz)">{{ fmtRelative(c.createdAt) }}</span>
					<NcButton v-if="c.own"
						class="comment__delete"
						variant="tertiary"
						:aria-label="'Kommentar löschen'"
						@click="remove(c)">
						<template #icon>
							<IconDelete :size="16" />
						</template>
					</NcButton>
				</div>
				<p class="comment__text">
					{{ c.text }}
				</p>
			</li>
		</ol>
		<form class="comments__form" @submit.prevent="add">
			<NcTextArea v-model="text"
				label="Kommentar schreiben"
				resize="vertical"
				:rows="2"
				:maxlength="2000"
				@keydown.ctrl.enter.prevent="add"
				@keydown.meta.enter.prevent="add" />
			<NcButton type="submit" :disabled="sending || text.trim() === ''">
				<template #icon>
					<NcLoadingIcon v-if="sending" :size="18" />
					<IconSend v-else :size="18" />
				</template>
				Senden
			</NcButton>
		</form>
	</section>
</template>

<script setup>
import { onMounted, ref } from 'vue'
import NcAvatar from '@nextcloud/vue/components/NcAvatar'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import { showError } from '@nextcloud/dialogs'
import IconDelete from 'vue-material-design-icons/Delete.vue'
import IconSend from 'vue-material-design-icons/Send.vue'
import { api, errorMessage } from '../api.js'
import { timezone } from '../store.js'
import { fmtDateTimeShort, fmtRelative } from '../utils.js'

const props = defineProps({
	postId: { type: Number, required: true },
})
const emit = defineEmits(['count'])

const tz = timezone()
const list = ref([])
const loading = ref(false)
const sending = ref(false)
const text = ref('')

async function load() {
	loading.value = true
	try {
		list.value = await api.comments(props.postId)
		emit('count', list.value.length)
	} catch {
		// Kommentare sind nicht kritisch
	} finally {
		loading.value = false
	}
}

async function add() {
	const value = text.value.trim()
	if (value === '' || sending.value) {
		return
	}
	sending.value = true
	try {
		list.value = await api.addComment(props.postId, value)
		text.value = ''
		emit('count', list.value.length)
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		sending.value = false
	}
}

async function remove(c) {
	if (!window.confirm('Diesen Kommentar löschen?')) {
		return
	}
	try {
		await api.deleteComment(props.postId, c.id)
		list.value = list.value.filter(x => x.id !== c.id)
		emit('count', list.value.length)
	} catch (e) {
		showError(errorMessage(e))
	}
}

onMounted(load)
defineExpose({ load })
</script>

<style scoped>
.comments {
	display: flex;
	flex-direction: column;
	gap: 12px;
}
.comments__title {
	display: flex;
	align-items: center;
	gap: 8px;
	margin: 0;
	padding-bottom: 6px;
	border-bottom: 1px solid var(--color-border);
	font-size: 1.15em;
	font-weight: 600;
}
.comments__count {
	padding: 0 8px;
	border-radius: var(--border-radius-pill, 999px);
	background: var(--color-background-dark);
	font-size: 0.8em;
	font-weight: 600;
}
.comments__empty {
	max-width: 70ch;
	margin: 0;
}
.comments__list {
	display: flex;
	flex-direction: column;
	gap: 10px;
	margin: 0;
	padding: 0;
	list-style: none;
}
.comment {
	padding: 8px 12px 10px;
	border-radius: var(--border-radius-large, 12px);
	background: var(--color-background-hover);
}
.comment--own {
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
}
.comment__head {
	display: flex;
	align-items: center;
	gap: 8px;
	min-height: 32px;
}
.comment__delete {
	margin-left: auto;
}
.comment__text {
	margin: 2px 0 0 32px;
	white-space: pre-wrap;
	overflow-wrap: anywhere;
	line-height: 1.45;
}
.comments__form {
	display: flex;
	align-items: flex-end;
	gap: 8px;
}
.comments__form > :first-child {
	flex: 1 1 auto;
}
</style>
