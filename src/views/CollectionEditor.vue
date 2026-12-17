<template>
	<div class="tp-page coll">
		<div v-if="loading && !data" class="coll__loading">
			<NcLoadingIcon :size="32" />
		</div>

		<NcEmptyContent v-else-if="notFound" name="Sammlung nicht gefunden" description="Sie wurde vielleicht gelöscht.">
			<template #action>
				<NcButton @click="go('collections')">
					Zu den Sammlungen
				</NcButton>
			</template>
		</NcEmptyContent>

		<template v-else-if="data">
			<header class="coll__header">
				<NcButton variant="tertiary" aria-label="Zurück zu den Sammlungen" @click="go('collections')">
					<template #icon>
						<IconBack :size="20" />
					</template>
				</NcButton>
				<input v-if="data.canEdit"
					v-model="nameDraft"
					class="coll__title"
					type="text"
					maxlength="255"
					aria-label="Name der Sammlung"
					@blur="saveName"
					@keydown.enter.prevent="$event.target.blur()">
				<h2 v-else class="coll__title coll__title--static">
					{{ data.name }}
				</h2>
				<NcActions>
					<NcActionLink v-if="data.source === 'list'" :href="exportUrl" download>
						<template #icon>
							<IconDownload :size="20" />
						</template>
						Als CSV-Datei herunterladen
					</NcActionLink>
					<NcActionButton v-if="data.canEdit" close-after-click @click="remove">
						<template #icon>
							<IconDelete :size="20" />
						</template>
						Sammlung löschen
					</NcActionButton>
				</NcActions>
			</header>

			<p class="coll__byline tp-muted">
				{{ byline }}
			</p>

			<!-- Verslisten -->
			<template v-if="data.kind === 'verses'">
				<section v-if="data.items.length && data.todayIndex !== undefined" class="now" aria-label="Was gerade dran ist">
					<div class="now__card">
						<span class="now__label">Vers des Tages, heute</span>
						<strong class="now__ref">{{ today.reference }}</strong>
						<p class="now__text">
							{{ today.text }}
						</p>
						<template v-if="today.reference2">
							<strong class="now__ref">{{ today.reference2 }}</strong>
							<p class="now__text">
								{{ today.text2 }}
							</p>
						</template>
						<span class="tp-muted now__no">Nr. {{ data.todayIndex + 1 }} von {{ data.items.length }}</span>
					</div>
					<div class="now__card">
						<span class="now__label">Vers der Woche, KW {{ isoWeek }}</span>
						<strong class="now__ref">{{ week.reference }}</strong>
						<p class="now__text">
							{{ week.text }}
						</p>
						<template v-if="week.reference2">
							<strong class="now__ref">{{ week.reference2 }}</strong>
							<p class="now__text">
								{{ week.text2 }}
							</p>
						</template>
						<span class="tp-muted now__no">Nr. {{ data.weekIndex + 1 }} von {{ data.items.length }}</span>
					</div>
					<p class="now__hint tp-muted">
						Nr. 1 ist am 1. Januar dran, Nr. 2 am 2. Januar und so weiter. Beim Vers der Woche zählt die Kalenderwoche.
						Ist die Liste kürzer, beginnt sie von vorn. „Der Reihe nach“ und „zufällig“ wählst du im Post.
					</p>
				</section>

				<section class="block">
					<h3 class="block__title">
						Übersetzung
					</h3>
					<p class="block__hint tp-muted">
						Verse ohne eigenen Text kommen aus der {{ BIBLE }}. Trägst du einen eigenen Text ein, etwa aus deiner Schlachter 2000, steht dieser Name hinter der Stelle.
					</p>
					<NcTextField v-if="data.canEdit"
						v-model="labelDraft"
						class="block__field"
						label="Übersetzung eigener Texte"
						placeholder="z. B. Schlachter 2000"
						@blur="saveLabel"
						@keydown.enter.prevent="saveLabel" />
					<p v-else>
						{{ data.translationLabel || 'Nicht angegeben' }}
					</p>
				</section>

				<section v-if="data.canEdit" class="block">
					<h3 class="block__title">
						{{ data.pairs ? 'Doppelvers hinzufügen' : 'Vers hinzufügen' }}
					</h3>
					<form class="add" @submit.prevent="addVerse">
						<NcTextField ref="refInput"
							v-model="add.reference"
							class="add__ref"
							label="Stelle"
							placeholder="Joh 3,16 oder Ps 23,1-3"
							:error="lookup.state === 'error'"
							:success="lookup.state === 'ok'"
							:helper-text="lookupHelper" />
						<NcTextArea v-model="add.text"
							class="add__text"
							label="Eigener Text (optional)"
							:placeholder="lookup.state === 'ok' ? lookup.text : `Leer lassen für den Text der ${BIBLE}`"
							resize="vertical"
							:rows="3" />
						<template v-if="data.pairs">
							<NcTextField v-model="add.reference2"
								class="add__ref"
								label="Zugehörige Stelle im Neuen Testament"
								placeholder="Mt 1,23" />
							<NcTextArea v-model="add.text2"
								class="add__text"
								label="Eigener Text dazu (optional)"
								:placeholder="`Leer lassen für den Text der ${BIBLE}`"
								resize="vertical"
								:rows="2" />
						</template>
						<div class="add__actions">
							<NcButton type="submit" variant="primary" :disabled="adding || add.reference.trim() === '' || (data.pairs && add.reference2.trim() === '')">
								<template #icon>
									<NcLoadingIcon v-if="adding" :size="20" />
									<IconPlus v-else :size="20" />
								</template>
								Hinzufügen
							</NcButton>
						</div>
					</form>
				</section>
			</template>

			<!-- Zufall: Ordner -->
			<section v-if="data.kind === 'pool' && data.source === 'folder'" class="block">
				<h3 class="block__title">
					Ordner
				</h3>
				<div class="folder">
					<span class="folder__path">
						<IconFolder :size="20" />
						<span>{{ data.folderPath }}</span>
						<span v-if="!isOwner" class="tp-muted">aus den Dateien von {{ data.ownerName }}</span>
					</span>
					<NcButton v-if="isOwner" @click="changeFolder">
						Anderen Ordner wählen
					</NcButton>
					<NcButton :disabled="loading" @click="load">
						<template #icon>
							<NcLoadingIcon v-if="loading" :size="20" />
							<IconRefresh v-else :size="20" />
						</template>
						Neu einlesen
					</NcButton>
				</div>
				<p class="block__hint tp-muted">
					Jede Datei ist ein Eintrag: Bilder und Videos werden mit dem Post gesendet, Textdateien (.txt, .md) ergeben den Text für <code>{zufall}</code>.
					Ein Bild und eine Textdatei mit gleichem Namen gehören zusammen, z. B. <code>garten.jpg</code> und <code>garten.txt</code>.
					Das Bild ersetzt dann die feste Datei des Posts.
				</p>
				<NcNoteCard v-if="data.folderError" type="error">
					{{ data.folderError }}
				</NcNoteCard>
				<NcEmptyContent v-else-if="data.entries.length === 0"
					name="Der Ordner ist leer"
					description="Lege Bilder, Videos oder Textdateien hinein und lies den Ordner neu ein." />
				<ul v-else class="tiles">
					<li v-for="e in data.entries" :key="e.key" class="tile">
						<img v-if="e.fileId && (e.mime || '').startsWith('image/') && !failed[e.key]"
							class="tile__thumb"
							:src="thumb(e.fileId)"
							alt=""
							loading="lazy"
							@error="failed[e.key] = true">
						<span v-else class="tile__thumb tile__thumb--icon" aria-hidden="true">
							<IconVideo v-if="(e.mime || '').startsWith('video/')" :size="28" />
							<IconImage v-else-if="e.fileId" :size="28" />
							<IconText v-else :size="28" />
						</span>
						<span class="tile__name">{{ e.name }}</span>
						<span v-if="e.text" class="tile__text">{{ e.text }}</span>
						<span v-else class="tile__text tp-muted">ohne Text</span>
					</li>
				</ul>
			</section>

			<!-- Zufall: Liste -->
			<section v-if="data.kind === 'pool' && data.source === 'list' && data.canEdit" class="block">
				<h3 class="block__title">
					Text hinzufügen
				</h3>
				<form class="add" @submit.prevent="addText">
					<NcTextArea v-model="add.text"
						class="add__text add__text--wide"
						label="Text"
						placeholder="z. B. Schabbat Schalom und einen gesegneten Ruhetag!"
						resize="vertical"
						:rows="3" />
					<div class="add__actions">
						<NcButton type="submit" variant="primary" :disabled="adding || add.text.trim() === ''">
							<template #icon>
								<NcLoadingIcon v-if="adding" :size="20" />
								<IconPlus v-else :size="20" />
							</template>
							Hinzufügen
						</NcButton>
					</div>
				</form>
				<p class="block__hint tp-muted">
					Ist der Post auf „Formatierung“ gestellt, darfst du hier auch &lt;b&gt;, &lt;i&gt; und Links verwenden.
				</p>
			</section>

			<!-- Einträge einer Liste -->
			<section v-if="data.source === 'list'" class="block">
				<div class="list-head">
					<h3 class="block__title list-head__title">
						{{ data.kind === 'verses' ? (data.pairs ? 'Doppelverse' : 'Verse') : 'Texte' }}
						<span class="tp-muted list-head__count">{{ data.items.length }}</span>
					</h3>
					<div class="list-head__tools">
						<div v-if="data.items.length > 8" class="list-head__filter">
							<NcTextField v-model="filter"
								label="Suchen"
								:show-trailing-button="filter !== ''"
								trailing-button-icon="close"
								@trailing-button-click="filter = ''">
								<template #icon>
									<IconMagnify :size="18" />
								</template>
							</NcTextField>
						</div>
						<NcButton v-if="data.canEdit" :disabled="importing" @click="importFile">
							<template #icon>
								<NcLoadingIcon v-if="importing" :size="20" />
								<IconImport v-else :size="20" />
							</template>
							Aus Datei importieren
						</NcButton>
						<select v-if="data.kind === 'verses' && data.items.length > 1" v-model="sortMode" class="sort" aria-label="Sortierung">
							<option value="list">Reihenfolge der Liste</option>
							<option value="longest">Am längsten nicht gesendet</option>
							<option value="most">Am häufigsten gesendet</option>
						</select>
						<NcButton v-if="data.canEdit && data.kind === 'verses' && data.items.length > 1" @click="shuffle">
							<template #icon>
								<IconShuffle :size="20" />
							</template>
							Mischen
						</NcButton>
					</div>
				</div>

				<details v-if="data.canEdit" class="format">
					<summary>Aufbau der Importdatei</summary>
					<template v-if="data.pairs">
						<p>
							Eine Textdatei (.txt oder .csv, UTF-8) mit einem Paar pro Zeile: Stelle im Tanach, Stelle im Neuen Testament,
							getrennt durch Semikolon oder senkrechten Strich. Eigene Texte stehen jeweils hinter ihrer Stelle.
						</p>
						<pre>Jes 7,14 | Mt 1,23
Mi 5,1;Mt 2,6
Jes 53,5;eigener Text;1. Petr 2,24;eigener Text</pre>
					</template>
					<template v-else-if="data.kind === 'verses'">
						<p>
							Eine Textdatei (.txt oder .csv, UTF-8) mit einem Vers pro Zeile: zuerst die Stelle, dann ein Semikolon und der Text.
							Ohne Text wird der Vers aus der {{ BIBLE }} übernommen. Gibt es eine Stelle schon, bekommt sie den neuen Text.
						</p>
						<pre>Joh 3,16;Text aus deiner Bibelausgabe
Ps 23,1
1. Kor 13,4-7;Text aus deiner Bibelausgabe</pre>
						<p>Aus einer Tabelle: Spalte A Stelle, Spalte B Text, als CSV mit Semikolon speichern.</p>
					</template>
					<p v-else>
						Eine Textdatei mit einem Eintrag pro Zeile. Für einen Zeilenumbruch innerhalb eines Eintrags schreibe <code>\n</code>.
					</p>
				</details>

				<NcNoteCard v-if="importResult" :type="importResult.errors.length ? 'warning' : 'success'">
					<p>
						{{ importResult.added }} hinzugefügt, {{ importResult.updated }} mit neuem Text.
						<template v-if="importResult.errors.length">
							{{ importResult.errors.length }} Zeilen übersprungen:
						</template>
					</p>
					<ul v-if="importResult.errors.length" class="import-errors">
						<li v-for="err in importResult.errors" :key="err">
							{{ err }}
						</li>
					</ul>
				</NcNoteCard>

				<NcEmptyContent v-if="data.items.length === 0"
					:name="data.kind === 'verses' ? 'Noch keine Verse' : 'Noch keine Texte'"
					:description="data.canEdit ? 'Füge oben Einträge hinzu oder importiere eine Datei.' : ''" />
				<p v-else-if="shown.length === 0" class="tp-muted">
					Nichts gefunden.
				</p>

				<ol v-else class="items">
					<li v-for="{ item, index } in shown"
						:key="item.id"
						class="item"
						:class="{ 'item--now': data.kind === 'verses' && (index === data.todayIndex || index === data.weekIndex) }">
						<span class="item__no tp-tabular">{{ index + 1 }}</span>
						<div class="item__body">
							<div v-if="data.kind === 'verses'" class="item__head">
								<strong>{{ item.reference }}</strong>
								<span class="source" :class="{ 'source--custom': item.custom }">
									{{ item.custom ? (data.translationLabel || 'eigener Text') : BIBLE }}
								</span>
								<span v-if="index === data.todayIndex" class="mark">heute</span>
								<span v-if="index === data.weekIndex" class="mark">diese Woche</span>
							</div>
							<template v-if="editingId === item.id">
								<NcTextArea v-model="editText"
									:label="data.kind === 'verses' ? 'Text des Verses' : 'Text'"
									resize="vertical"
									:rows="4" />
								<template v-if="data.pairs">
									<NcTextField v-model="editRef2" label="Zugehörige Stelle im Neuen Testament" />
									<NcTextArea v-model="editText2"
										label="Text dazu (leer = Text der mitgelieferten Bibel)"
										resize="vertical"
										:rows="3" />
								</template>
								<div class="item__edit">
									<NcButton variant="primary" :disabled="savingItem || editText.trim() === ''" @click="saveItem(item, editText)">
										Speichern
									</NcButton>
									<NcButton v-if="data.kind === 'verses' && item.custom" :disabled="savingItem" @click="saveItem(item, '')">
										Text der {{ BIBLE }} verwenden
									</NcButton>
									<NcButton variant="tertiary" @click="editingId = null">
										Abbrechen
									</NcButton>
								</div>
							</template>
							<template v-else>
								<p class="item__text">
									{{ item.text }}
								</p>
								<template v-if="item.reference2">
									<div class="item__head item__head--second">
										<strong>{{ item.reference2 }}</strong>
										<span class="source" :class="{ 'source--custom': item.custom2 }">
											{{ item.custom2 ? (data.translationLabel || 'eigener Text') : BIBLE }}
										</span>
									</div>
									<p class="item__text">
										{{ item.text2 }}
									</p>
								</template>
							</template>
							<p v-if="data.kind === 'verses' && editingId !== item.id" class="item__stats tp-muted">
								{{ statLine(item) }}
							</p>
						</div>
						<NcActions v-if="data.canEdit && editingId !== item.id">
							<NcActionButton close-after-click @click="startEdit(item)">
								<template #icon>
									<IconPencil :size="20" />
								</template>
								{{ data.kind === 'verses' ? 'Text ändern' : 'Bearbeiten' }}
							</NcActionButton>
							<NcActionButton close-after-click @click="removeItem(item)">
								<template #icon>
									<IconDelete :size="20" />
								</template>
								Entfernen
							</NcActionButton>
						</NcActions>
					</li>
				</ol>
			</section>

			<section v-if="data.kind === 'verses'" class="block">
				<h3 class="block__title">
					Versverlauf
				</h3>
				<p v-if="!(data.history || []).length" class="tp-muted">
					Noch nichts gesendet. Hier steht später, wann welcher Vers in welchem Post kam.
				</p>
				<template v-else>
					<p class="tp-muted history__summary">
						{{ historySummary }}
					</p>
					<ol class="history">
						<li v-for="(h, i) in historyShown" :key="i" class="history__row">
							<span class="tp-tabular history__date">{{ fmtDateTimeShort(h.sentAt, tz) }}</span>
							<strong>{{ h.reference }}</strong>
							<span class="tp-muted">{{ h.postTitle }}{{ h.manual ? ' (von Hand)' : '' }}</span>
						</li>
					</ol>
					<NcButton v-if="data.history.length > historyLimit" variant="tertiary" @click="historyLimit += 30">
						Mehr anzeigen
					</NcButton>
				</template>
			</section>
		</template>
	</div>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionLink from '@nextcloud/vue/components/NcActionLink'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { generateUrl } from '@nextcloud/router'
import IconBack from 'vue-material-design-icons/ArrowLeft.vue'
import IconDelete from 'vue-material-design-icons/Delete.vue'
import IconDownload from 'vue-material-design-icons/TrayArrowDown.vue'
import IconFolder from 'vue-material-design-icons/FolderOutline.vue'
import IconImage from 'vue-material-design-icons/ImageOutline.vue'
import IconImport from 'vue-material-design-icons/TrayArrowUp.vue'
import IconMagnify from 'vue-material-design-icons/Magnify.vue'
import IconPencil from 'vue-material-design-icons/Pencil.vue'
import IconPlus from 'vue-material-design-icons/Plus.vue'
import IconRefresh from 'vue-material-design-icons/Refresh.vue'
import IconShuffle from 'vue-material-design-icons/ShuffleVariant.vue'
import IconText from 'vue-material-design-icons/TextBoxOutline.vue'
import IconVideo from 'vue-material-design-icons/VideoOutline.vue'

import { api, errorMessage } from '../api.js'
import { pickFolder, pickTextFile } from '../pickers.js'
import { BIBLE, currentUserId, go, reloadCollections, timezone } from '../store.js'
import { debounce, fmtDate, fmtDateTimeShort } from '../utils.js'

const props = defineProps({
	collectionId: { type: Number, required: true },
})

const data = ref(null)
const loading = ref(false)
const notFound = ref(false)
const nameDraft = ref('')
const labelDraft = ref('')
const filter = ref('')
const adding = ref(false)
const importing = ref(false)
const importResult = ref(null)
const editingId = ref(null)
const editText = ref('')
const savingItem = ref(false)
const failed = reactive({})
const refInput = ref(null)
const add = reactive({ reference: '', text: '', reference2: '', text2: '' })
const editRef2 = ref('')
const editText2 = ref('')
const sortMode = ref('list')
const historyLimit = ref(15)
const tz = timezone()
const historyShown = computed(() => (data.value?.history || []).slice(0, historyLimit.value))

function stat(item) {
	return data.value?.itemStats?.[item.id] || null
}

function statLine(item) {
	const st = stat(item)
	if (!st) {
		return 'Noch nie gesendet'
	}
	const days = Math.floor((Date.now() / 1000 - st.last) / 86400)
	const ago = days <= 0 ? 'heute' : (days === 1 ? 'gestern' : `vor ${days} Tagen`)
	return `${st.count === 1 ? 'Einmal' : `${st.count}-mal`} gesendet, zuletzt ${ago} (${fmtDate(st.last, tz)})`
}

const historySummary = computed(() => {
	const items = data.value?.items || []
	const never = items.filter(i => !stat(i)).length
	const sent = items.length - never
	return `${sent} von ${items.length} ${data.value?.pairs ? 'Paaren' : 'Versen'} wurden schon gesendet${never ? `, ${never} noch nie` : ''}.`
})
const lookup = reactive({ state: 'idle', reference: '', text: '', message: '' })

const isOwner = computed(() => data.value?.ownerId === currentUserId)
const exportUrl = computed(() => api.exportUrl(props.collectionId))
const today = computed(() => data.value?.items?.[data.value.todayIndex] || {})
const week = computed(() => data.value?.items?.[data.value.weekIndex] || {})

const isoWeek = computed(() => {
	const d = new Date()
	const day = (d.getDay() + 6) % 7
	d.setDate(d.getDate() - day + 3)
	const firstThursday = new Date(d.getFullYear(), 0, 4)
	return 1 + Math.round(((d - firstThursday) / 86400000 - 3 + ((firstThursday.getDay() + 6) % 7)) / 7)
})

const byline = computed(() => {
	const d = data.value
	if (!d) {
		return ''
	}
	const parts = [d.ownerId === currentUserId ? 'Von dir angelegt' : `Angelegt von ${d.ownerName}`]
	parts.push(d.usage === 0 ? 'in keinem Post verwendet' : (d.usage === 1 ? 'in 1 Post verwendet' : `in ${d.usage} Posts verwendet`))
	if (!d.canEdit) {
		parts.push(`ändern können nur ${d.ownerName} und Administratoren`)
	}
	return parts.join(', ')
})

const shown = computed(() => {
	let items = (data.value?.items || []).map((item, index) => ({ item, index }))
	if (sortMode.value === 'longest') {
		items = items.slice().sort((a, b) => (stat(a.item)?.last || 0) - (stat(b.item)?.last || 0))
	} else if (sortMode.value === 'most') {
		items = items.slice().sort((a, b) => (stat(b.item)?.count || 0) - (stat(a.item)?.count || 0))
	}
	const q = filter.value.trim().toLowerCase()
	if (q === '') {
		return items
	}
	return items.filter(({ item }) => (item.reference || '').toLowerCase().includes(q) || (item.text || '').toLowerCase().includes(q)
		|| (item.reference2 || '').toLowerCase().includes(q) || (item.text2 || '').toLowerCase().includes(q))
})

const lookupHelper = computed(() => {
	switch (lookup.state) {
	case 'loading':
		return 'Suche …'
	case 'ok':
		return lookup.reference
	case 'error':
		return lookup.message
	default:
		return 'Buch, Kapitel und Vers, z. B. „1. Kor 13,4-7“'
	}
})

function thumb(fileId) {
	return generateUrl(`/core/preview?fileId=${fileId}&x=256&y=256&a=0`)
}

async function load() {
	loading.value = true
	try {
		data.value = await api.collection(props.collectionId)
		nameDraft.value = data.value.name
		labelDraft.value = data.value.translationLabel
	} catch (e) {
		if (e?.response?.status === 404) {
			notFound.value = true
		} else {
			showError(errorMessage(e))
		}
	} finally {
		loading.value = false
	}
}

async function update(fields, message) {
	try {
		const saved = await api.updateCollection(data.value.id, fields)
		Object.assign(data.value, saved)
		nameDraft.value = saved.name
		labelDraft.value = saved.translationLabel
		reloadCollections().catch(() => {})
		if (message) {
			showSuccess(message)
		}
		return true
	} catch (e) {
		showError(errorMessage(e))
		return false
	}
}

function saveName() {
	const name = nameDraft.value.trim()
	if (name === '') {
		nameDraft.value = data.value.name
		return
	}
	if (name !== data.value.name) {
		update({ name }, 'Name gespeichert')
	}
}

function saveLabel() {
	if (labelDraft.value.trim() !== (data.value.translationLabel || '')) {
		update({ translationLabel: labelDraft.value.trim() }, 'Übersetzung gespeichert')
	}
}

async function changeFolder() {
	const path = await pickFolder('Ordner für die Zufallssammlung wählen')
	if (path !== null && path !== data.value.folderPath) {
		if (await update({ folderPath: path }, 'Ordner geändert')) {
			load()
		}
	}
}

// ---- Nachschlagen ------------------------------------------------------------

let lookupRequest = 0
const runLookup = debounce(async () => {
	const ref = add.reference.trim()
	const id = ++lookupRequest
	if (ref === '') {
		Object.assign(lookup, { state: 'idle', reference: '', text: '', message: '' })
		return
	}
	lookup.state = 'loading'
	try {
		const result = await api.lookup(ref)
		if (id === lookupRequest) {
			Object.assign(lookup, { state: 'ok', reference: `${result.reference}: ${result.text}`, text: result.text, message: '' })
		}
	} catch (e) {
		if (id === lookupRequest) {
			Object.assign(lookup, { state: 'error', reference: '', text: '', message: errorMessage(e) })
		}
	}
}, 400)
watch(() => add.reference, runLookup)

// ---- Einträge ------------------------------------------------------------------

async function addVerse() {
	adding.value = true
	try {
		const fields = { reference: add.reference.trim(), text: add.text.trim() }
		if (data.value.pairs) {
			fields.reference2 = add.reference2.trim()
			fields.text2 = add.text2.trim()
		}
		const item = await api.addItem(data.value.id, fields)
		// neu laden, damit „heute“ und „diese Woche“ stimmen
		await load()
		showSuccess(`${item.reference} hinzugefügt`)
		add.reference = ''
		add.text = ''
		add.reference2 = ''
		add.text2 = ''
		reloadCollections().catch(() => {})
		await nextTick()
		refInput.value?.focus?.()
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		adding.value = false
	}
}

async function addText() {
	adding.value = true
	try {
		const item = await api.addItem(data.value.id, { text: add.text.trim() })
		data.value.items.push(item)
		add.text = ''
		reloadCollections().catch(() => {})
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		adding.value = false
	}
}

function startEdit(item) {
	editingId.value = item.id
	editText.value = item.text
	editRef2.value = item.reference2 || ''
	editText2.value = item.custom2 ? (item.text2 || '') : ''
}

async function saveItem(item, text) {
	savingItem.value = true
	try {
		const fields = { text }
		if (data.value.pairs) {
			fields.reference2 = editRef2.value.trim()
			fields.text2 = editText2.value.trim()
		}
		const saved = await api.updateItem(data.value.id, item.id, fields)
		Object.assign(item, saved)
		editingId.value = null
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		savingItem.value = false
	}
}

async function removeItem(item) {
	const label = item.reference || `„${(item.text || '').slice(0, 40)}…“`
	if (!window.confirm(`${label} aus der Sammlung entfernen?`)) {
		return
	}
	try {
		await api.deleteItem(data.value.id, item.id)
		await load()
		reloadCollections().catch(() => {})
	} catch (e) {
		showError(errorMessage(e))
	}
}

async function importFile() {
	const path = await pickTextFile(data.value.kind === 'verses' ? 'Datei mit Versen wählen' : 'Datei mit Texten wählen')
	if (path === null) {
		return
	}
	importing.value = true
	importResult.value = null
	try {
		importResult.value = await api.importItems(data.value.id, path)
		await load()
		reloadCollections().catch(() => {})
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		importing.value = false
	}
}

async function shuffle() {
	if (!window.confirm('Reihenfolge zufällig mischen? Danach ist an jedem Tag und in jeder Woche ein anderer Vers dran.')) {
		return
	}
	try {
		await api.shuffle(data.value.id)
		await load()
		showSuccess('Gemischt')
	} catch (e) {
		showError(errorMessage(e))
	}
}

async function remove() {
	if (data.value.usage > 0) {
		showError(`Die Sammlung wird noch in ${data.value.usage === 1 ? '1 Post' : data.value.usage + ' Posts'} verwendet. Wähle dort zuerst eine andere.`)
		return
	}
	if (!window.confirm(`„${data.value.name}“ endgültig löschen?`)) {
		return
	}
	try {
		await api.deleteCollection(data.value.id)
		await reloadCollections()
		go('collections')
		showSuccess('Gelöscht')
	} catch (e) {
		showError(errorMessage(e))
	}
}

onMounted(load)
onBeforeUnmount(() => runLookup.cancel())
</script>

<style scoped>
.coll__loading {
	display: flex;
	justify-content: center;
	padding: 48px;
}
.coll__header {
	display: flex;
	align-items: center;
	gap: 8px 12px;
	margin-left: 40px;
}
.coll__title {
	flex: 1 1 280px;
	min-width: 0;
	height: auto;
	margin: 0;
	padding: 4px 8px;
	border: 1px solid transparent;
	border-radius: var(--border-radius-element, 8px);
	background: transparent;
	font-size: 1.6em;
	font-weight: 600;
	line-height: 1.3;
}
.coll__title:not(.coll__title--static):hover {
	border-color: var(--color-border-dark);
}
.coll__title:focus {
	border-color: var(--color-primary-element);
	outline: none;
	box-shadow: 0 0 0 1px var(--color-primary-element);
}
.coll__byline {
	margin: 4px 0 24px 92px;
}

/* Heute und diese Woche */
.now {
	display: grid;
	grid-template-columns: repeat(2, minmax(0, 1fr));
	gap: 12px 16px;
	margin-bottom: 32px;
}
.now__card {
	display: flex;
	flex-direction: column;
	gap: 4px;
	padding: 14px 16px;
	border-radius: var(--border-radius-large, 12px);
	background: var(--color-background-dark);
	border-inline-start: 4px solid var(--color-primary-element);
}
.now__label {
	color: var(--color-text-maxcontrast);
	font-size: 0.9em;
}
.now__ref {
	font-size: 1.15em;
}
.now__text {
	margin: 0;
	line-height: 1.5;
	font-family: Georgia, 'Times New Roman', serif;
	font-size: 1.05em;
}
.now__no {
	margin-top: auto;
	font-size: 0.88em;
}
.now__hint {
	grid-column: 1 / -1;
	max-width: 80ch;
	margin: 0;
	font-size: 0.92em;
	line-height: 1.5;
}

.block {
	display: flex;
	flex-direction: column;
	gap: 12px;
	margin-bottom: 32px;
}
.block__title {
	margin: 0;
	padding-bottom: 6px;
	border-bottom: 1px solid var(--color-border);
	font-size: 1.15em;
	font-weight: 600;
}
.block__hint {
	max-width: 80ch;
	margin: 0;
	line-height: 1.5;
}
.block__hint code,
.format code {
	padding: 0 4px;
	border-radius: 4px;
	background: var(--color-background-dark);
}
.block__field {
	max-width: 420px;
}

.add {
	display: grid;
	grid-template-columns: minmax(180px, 260px) minmax(0, 1fr);
	gap: 12px 16px;
	align-items: start;
}
.add__text--wide {
	grid-column: 1 / -1;
}
.add__actions {
	grid-column: 1 / -1;
}

.folder {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px 12px;
}
.folder__path {
	display: inline-flex;
	align-items: center;
	flex-wrap: wrap;
	gap: 6px;
	flex: 1 1 260px;
	min-width: 0;
	font-weight: 600;
	overflow-wrap: anywhere;
}
.folder__path .tp-muted {
	font-weight: normal;
}
.tiles {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
	gap: 16px;
	margin: 0;
	padding: 0;
	list-style: none;
}
.tile {
	display: flex;
	flex-direction: column;
	gap: 4px;
	min-width: 0;
}
.tile__thumb {
	width: 100%;
	aspect-ratio: 1;
	border-radius: var(--border-radius-large, 12px);
	object-fit: cover;
	background: var(--color-background-dark);
}
.tile__thumb--icon {
	display: flex;
	align-items: center;
	justify-content: center;
	color: var(--color-text-maxcontrast);
}
.tile__name {
	font-weight: 600;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}
.tile__text {
	display: -webkit-box;
	-webkit-line-clamp: 3;
	-webkit-box-orient: vertical;
	overflow: hidden;
	font-size: 0.92em;
	line-height: 1.4;
}

.list-head {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-end;
	justify-content: space-between;
	gap: 8px 16px;
	border-bottom: 1px solid var(--color-border);
	padding-bottom: 8px;
}
.list-head__title {
	padding: 0;
	border: 0;
}
.list-head__count {
	margin-left: 6px;
	font-weight: normal;
}
.list-head__tools {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-end;
	gap: 8px;
}
.list-head__filter {
	flex: 0 0 240px;
}
.format {
	max-width: 80ch;
}
.format summary {
	cursor: pointer;
	color: var(--color-text-maxcontrast);
}
.format p {
	margin: 8px 0;
	line-height: 1.5;
}
.format pre {
	margin: 8px 0;
	padding: 8px 12px;
	border-radius: var(--border-radius-element, 8px);
	background: var(--color-background-dark);
	white-space: pre-wrap;
	font-size: 0.92em;
}
.import-errors {
	margin: 6px 0 0;
	padding-inline-start: 20px;
	list-style: disc;
}

.items {
	margin: 0;
	padding: 0;
	list-style: none;
}
.item {
	display: grid;
	grid-template-columns: 3.2em minmax(0, 1fr) auto;
	gap: 12px;
	align-items: start;
	padding: 12px 4px;
	border-bottom: 1px solid var(--color-border);
}
.item--now {
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
}
.item__no {
	padding-top: 2px;
	text-align: end;
	color: var(--color-text-maxcontrast);
}
.item--now .item__no {
	color: inherit;
}
.item__body {
	display: flex;
	flex-direction: column;
	gap: 4px;
	min-width: 0;
}
.item__head {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 6px 8px;
}
.item__head--second {
	margin-top: 8px;
}
.item__stats {
	margin: 4px 0 0;
	font-size: 0.85em;
}
.sort {
	margin: 0;
	min-height: var(--default-clickable-area, 44px);
}
.history__summary {
	margin: 0;
}
.history {
	margin: 0;
	padding: 0;
	list-style: none;
	border-top: 1px solid var(--color-border);
}
.history__row {
	display: grid;
	grid-template-columns: 9.5em minmax(8em, auto) minmax(0, 1fr);
	gap: 4px 12px;
	padding: 6px 2px;
	border-bottom: 1px solid var(--color-border);
}
.history__date {
	white-space: nowrap;
}
@media (max-width: 700px) {
	.history__row {
		grid-template-columns: minmax(0, 1fr);
	}
}
.item__text {
	max-width: 80ch;
	margin: 0;
	line-height: 1.5;
	white-space: pre-wrap;
	overflow-wrap: anywhere;
}
.item__edit {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	margin-top: 6px;
}
.source {
	padding: 0 8px;
	border: 1px solid var(--color-border-dark);
	border-radius: var(--border-radius-pill, 999px);
	font-size: 0.82em;
	line-height: 1.7;
	color: var(--color-text-maxcontrast);
}
.source--custom {
	border-color: var(--color-primary-element);
	color: var(--color-primary-element);
	font-weight: 600;
}
.item--now .source {
	color: inherit;
}
.mark {
	padding: 0 8px;
	border-radius: var(--border-radius-pill, 999px);
	background: var(--color-primary-element);
	color: var(--color-primary-element-text);
	font-size: 0.82em;
	line-height: 1.7;
}

@media (max-width: 700px) {
	.coll__header {
		margin-left: 36px;
	}
	.coll__byline {
		margin-left: 0;
	}
	.add,
	.now {
		grid-template-columns: minmax(0, 1fr);
	}
	.item {
		grid-template-columns: 2.4em minmax(0, 1fr) auto;
	}
	.list-head__filter {
		flex: 1 1 100%;
	}
}
</style>
