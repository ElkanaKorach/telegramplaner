<template>
	<NcDialog :open="open"
		:name="channel ? `Team für ${channel.name}` : 'Team'"
		size="normal"
		:buttons="buttons"
		@update:open="$emit('update:open', $event)">
		<div v-if="channel" class="team">
			<p class="team__intro tp-muted">
				Wer hier eingetragen ist, sieht den Kanal und seine Posts und kann mitplanen. Der Bot-Token bleibt bei dir.
			</p>

			<dl class="team__roles">
				<dt>Mitarbeit</dt>
				<dd>Posts anlegen und bearbeiten, eigene Posts löschen. Bei Freigabepflicht warten Änderungen auf Bestätigung.</dd>
				<dt>Freigeben</dt>
				<dd>Zusätzlich Posts freigeben oder ablehnen, sofort senden, alle Posts löschen, Testnachrichten senden.</dd>
			</dl>

			<div class="team__search">
				<NcTextField v-model="query"
					label="Person oder Gruppe hinzufügen"
					trailing-button-icon="close"
					:show-trailing-button="query !== ''"
					@trailing-button-click="query = ''" />
				<ul v-if="results.length" class="team__results" role="listbox" aria-label="Suchergebnisse">
					<li v-for="r in results" :key="r.type + r.with">
						<button type="button" class="team__result" @click="add(r)">
							<IconGroup v-if="r.type === 'group'" :size="20" />
							<IconAccount v-else :size="20" />
							<span>{{ r.name }}</span>
							<span class="tp-muted">{{ r.type === 'group' ? 'Gruppe' : r.subline }}</span>
						</button>
					</li>
				</ul>
				<p v-else-if="query.trim().length >= 2 && !searching" class="tp-muted team__none">
					Niemand gefunden.
				</p>
			</div>

			<ul class="team__list">
				<li class="member member--owner">
					<IconAccount :size="20" />
					<span class="member__name">{{ channel.ownerName }}</span>
					<span class="member__role tp-muted">Eigentümer</span>
				</li>
				<li v-for="(s, i) in shares" :key="s.type + s.with" class="member">
					<IconGroup v-if="s.type === 'group'" :size="20" />
					<IconAccount v-else :size="20" />
					<span class="member__name">
						{{ s.name }}<span v-if="s.type === 'group'" class="tp-muted"> (Gruppe)</span>
					</span>
					<select v-model="s.role" class="member__role" :aria-label="`Rolle von ${s.name}`">
						<option value="editor">
							Mitarbeit
						</option>
						<option value="moderator">
							Freigeben
						</option>
					</select>
					<NcButton variant="tertiary" :aria-label="`${s.name} entfernen`" @click="shares.splice(i, 1)">
						<template #icon>
							<IconClose :size="20" />
						</template>
					</NcButton>
				</li>
			</ul>

			<section v-if="channel.requireApproval" class="stages">
				<h3 class="stages__title">
					Freigabe in Stufen
				</h3>
				<p class="tp-muted stages__hint">
					Ohne Stufen genügt eine Freigabe durch eine Person mit „Freigeben“. Mit Stufen geben nacheinander verschiedene
					Personen frei, z. B. erst die inhaltliche Prüfung, dann der Vorstand. Als Eigentümer kannst du jede Stufe freigeben.
				</p>
				<p v-if="!moderators.length" class="tp-muted stages__hint">
					Trage dafür zuerst Personen oder Gruppen mit der Rolle „Freigeben“ ein.
				</p>
				<ol v-if="stages.length" class="stages__list">
					<li v-for="(st, i) in stages" :key="i" class="stage">
						<div class="stage__head">
							<span class="stage__num" aria-hidden="true">{{ i + 1 }}</span>
							<input v-model="st.name"
								type="text"
								maxlength="60"
								:placeholder="i === 0 ? 'z. B. Inhaltliche Prüfung' : 'z. B. Vorstand'"
								:aria-label="`Name der Stufe ${i + 1}`">
							<NcButton variant="tertiary" :aria-label="`Stufe ${i + 1} entfernen`" @click="stages.splice(i, 1)">
								<template #icon>
									<IconClose :size="20" />
								</template>
							</NcButton>
						</div>
						<div class="stage__members">
							<label v-for="m in moderators" :key="m.type + m.with" class="stage__member">
								<input type="checkbox" :checked="inStage(st, m)" @change="toggleMember(st, m)">
								{{ m.name }}<span v-if="m.type === 'group'" class="tp-muted"> (Gruppe)</span>
							</label>
						</div>
					</li>
				</ol>
				<NcButton v-if="stages.length < 5 && moderators.length" @click="stages.push({ name: '', members: [] })">
					<template #icon>
						<IconPlus :size="20" />
					</template>
					{{ stages.length ? 'Weitere Stufe' : 'Stufen einrichten' }}
				</NcButton>
			</section>

			<details v-if="userShares.length" class="team__transfer">
				<summary>Eigentum übertragen</summary>
				<p class="tp-muted">
					Die neue Person verwaltet dann Token, Team und Kanal. Du bleibst mit der Rolle „Freigeben“ im Team.
				</p>
				<div class="team__transfer-row">
					<select v-model="transferTo" aria-label="Neuer Eigentümer">
						<option value="">
							Person wählen
						</option>
						<option v-for="u in userShares" :key="u.with" :value="u.with">
							{{ u.name }}
						</option>
					</select>
					<NcButton :disabled="!transferTo || busy" @click="transfer">
						Übertragen
					</NcButton>
				</div>
			</details>
		</div>
	</NcDialog>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { showError, showSuccess } from '@nextcloud/dialogs'
import IconAccount from 'vue-material-design-icons/Account.vue'
import IconClose from 'vue-material-design-icons/Close.vue'
import IconGroup from 'vue-material-design-icons/AccountGroup.vue'
import IconPlus from 'vue-material-design-icons/Plus.vue'

import { api, errorMessage } from '../api.js'
import { debounce } from '../utils.js'

const props = defineProps({
	open: { type: Boolean, default: false },
	channel: { type: Object, default: null },
})
const emit = defineEmits(['update:open', 'saved'])

const shares = ref([])
const query = ref('')
const results = ref([])
const searching = ref(false)
const busy = ref(false)
const transferTo = ref('')
const stages = ref([])
let stagesBefore = '[]'

watch(() => props.open, (open) => {
	if (open && props.channel) {
		shares.value = props.channel.shares.map(s => ({ ...s }))
		query.value = ''
		results.value = []
		transferTo.value = ''
		stages.value = (props.channel.options?.approvalStages || []).map(st => ({ name: st.name, members: st.members.map(m => ({ type: m.type, with: m.with })) }))
		stagesBefore = JSON.stringify(stages.value)
	}
}, { immediate: true })

const moderators = computed(() => shares.value.filter(s => s.role === 'moderator'))

function inStage(stage, m) {
	return stage.members.some(x => x.type === m.type && x.with === m.with)
}

function toggleMember(stage, m) {
	const i = stage.members.findIndex(x => x.type === m.type && x.with === m.with)
	if (i === -1) {
		stage.members.push({ type: m.type, with: m.with })
	} else {
		stage.members.splice(i, 1)
	}
}

const userShares = computed(() => shares.value.filter(s => s.type === 'user'))

const buttons = computed(() => [
	{ label: 'Abbrechen', callback: () => emit('update:open', false) },
	{ label: 'Team speichern', variant: 'primary', disabled: busy.value, callback: () => { save(); return false } },
])

const search = debounce(async (term) => {
	if (term.trim().length < 2) {
		results.value = []
		searching.value = false
		return
	}
	try {
		const found = await api.sharees(term)
		results.value = found.filter(r => !shares.value.some(s => s.type === r.type && s.with === r.with)
			&& !(r.type === 'user' && r.with === props.channel.ownerId))
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		searching.value = false
	}
}, 300)

watch(query, (term) => {
	searching.value = true
	search(term)
})

function add(r) {
	shares.value.push({ type: r.type, with: r.with, name: r.name, role: 'editor' })
	query.value = ''
	results.value = []
}

async function save() {
	const cleaned = stages.value.map((st, i) => ({
		name: st.name.trim() || `Stufe ${i + 1}`,
		members: st.members.filter(m => moderators.value.some(x => x.type === m.type && x.with === m.with)),
	}))
	const empty = cleaned.find(st => st.members.length === 0)
	if (empty) {
		showError(`Die Stufe „${empty.name}“ braucht mindestens eine Person oder Gruppe mit „Freigeben“.`)
		return
	}
	busy.value = true
	try {
		let channel = await api.setShares(props.channel.id, shares.value.map(s => ({ type: s.type, with: s.with, role: s.role })))
		if (props.channel.requireApproval && JSON.stringify(cleaned) !== stagesBefore) {
			channel = await api.updateChannel(props.channel.id, { options: { approvalStages: cleaned }, verify: false })
		}
		showSuccess('Team gespeichert')
		emit('saved', channel)
		emit('update:open', false)
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		busy.value = false
	}
}

async function transfer() {
	const person = userShares.value.find(u => u.with === transferTo.value)
	if (!window.confirm(`Kanal „${props.channel.name}“ an ${person.name} übertragen? Danach kannst du Token und Team nicht mehr ändern.`)) {
		return
	}
	busy.value = true
	try {
		await api.setShares(props.channel.id, shares.value.map(s => ({ type: s.type, with: s.with, role: s.role })))
		const channel = await api.transferChannel(props.channel.id, transferTo.value)
		showSuccess(`Kanal gehört jetzt ${person.name}`)
		emit('saved', channel)
		emit('update:open', false)
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		busy.value = false
	}
}
</script>

<style scoped>
.stages {
	display: flex;
	flex-direction: column;
	gap: 10px;
	margin-top: 16px;
}
.stages__title {
	margin: 0;
	font-size: 1.05em;
	font-weight: 600;
}
.stages__hint {
	margin: 0;
	line-height: 1.5;
}
.stages__list {
	display: flex;
	flex-direction: column;
	gap: 10px;
	margin: 0;
	padding: 0;
	list-style: none;
}
.stage {
	padding: 8px 10px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large, 12px);
}
.stage__head {
	display: flex;
	align-items: center;
	gap: 8px;
}
.stage__head input {
	flex: 1 1 auto;
	margin: 0;
}
.stage__num {
	display: inline-flex;
	flex: 0 0 auto;
	align-items: center;
	justify-content: center;
	width: 24px;
	height: 24px;
	border-radius: 50%;
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
	font-weight: 600;
	font-size: 0.85em;
}
.stage__members {
	display: flex;
	flex-wrap: wrap;
	gap: 4px 16px;
	padding: 6px 0 0 32px;
}
.stage__member {
	display: inline-flex;
	align-items: center;
	gap: 6px;
}
.stage__member input {
	margin: 0;
}
.team {
	display: flex;
	flex-direction: column;
	gap: 16px;
	padding-bottom: 8px;
}
.team__intro {
	margin: 0;
}
.team__roles {
	display: grid;
	grid-template-columns: max-content 1fr;
	gap: 4px 12px;
	margin: 0;
	padding: 10px 12px;
	border-radius: var(--border-radius-large, 12px);
	background: var(--color-background-hover);
}
.team__roles dt {
	font-weight: 600;
}
.team__roles dd {
	margin: 0;
	color: var(--color-text-maxcontrast);
}
.team__search {
	position: relative;
}
.team__results {
	margin: 4px 0 0;
	padding: 4px;
	list-style: none;
	border: 1px solid var(--color-border-dark);
	border-radius: var(--border-radius-large, 12px);
	background: var(--color-main-background);
}
.team__result {
	display: flex;
	align-items: center;
	gap: 10px;
	width: 100%;
	margin: 0;
	padding: 8px 10px;
	border: 0;
	border-radius: var(--border-radius-element, 8px);
	background: transparent;
	color: var(--color-main-text);
	font-weight: normal;
	text-align: start;
	cursor: pointer;
}
.team__result:hover,
.team__result:focus-visible {
	background: var(--color-background-hover);
}
.team__none {
	margin: 6px 0 0;
}
.team__list {
	margin: 0;
	padding: 0;
	list-style: none;
	border-top: 1px solid var(--color-border);
}
.member {
	display: grid;
	grid-template-columns: 24px minmax(0, 1fr) auto auto;
	align-items: center;
	gap: 10px;
	min-height: 48px;
	border-bottom: 1px solid var(--color-border);
}
.member--owner {
	grid-template-columns: 24px minmax(0, 1fr) auto;
}
.member__name {
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}
select.member__role {
	margin: 0;
}
.team__transfer summary {
	cursor: pointer;
	font-weight: 600;
	padding: 4px 0;
}
.team__transfer p {
	margin: 6px 0;
}
.team__transfer-row {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px;
}
.team__transfer-row select {
	margin: 0;
}
</style>
