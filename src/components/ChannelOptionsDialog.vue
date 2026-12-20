<template>
	<NcDialog :open="open"
		:name="channel ? `Optionen: ${channel.name}` : 'Optionen'"
		size="large"
		:buttons="buttons"
		@update:open="$emit('update:open', $event)">
		<div v-if="channel" class="co">
			<nav class="co__nav" aria-label="Bereiche">
				<button v-for="s in sections"
					:key="s.id"
					type="button"
					class="co__tab"
					:class="{ 'co__tab--on': section === s.id }"
					:aria-current="section === s.id ? 'true' : undefined"
					@click="section = s.id">
					<component :is="s.icon" :size="18" />
					<span>{{ s.label }}</span>
					<span v-if="s.id === 'health' && healthBad" class="co__dot" aria-label="Problem" />
				</button>
			</nav>

			<div class="co__body">
				<!-- Fußzeile -->
				<section v-if="section === 'footer'" class="co__section">
					<p class="co__hint tp-muted">
						Der feste Abschluss wird an jeden Post dieses Kanals angehängt, z. B. Name des Vereins und Website.
						Im Post lässt er sich einzeln abschalten. Telegram-HTML ist erlaubt.
					</p>
					<label class="field">
						<span>Text der Fußzeile</span>
						<textarea v-model="form.footer"
							class="co__textarea"
							rows="4"
							placeholder="— Gemeinschaft NazarenerJuden e.V. | nazarenerjuden.de"
							:disabled="!owner" />
					</label>
					<p class="co__label">
						Knöpfe unter jedem Post
					</p>
					<ButtonsEditor v-if="owner" v-model="form.footerButtons" :max="8" />
					<p v-else class="tp-muted">
						{{ form.footerButtons.length ? form.footerButtons.map(b => b.text).join(', ') : 'Keine' }}
					</p>
					<p class="co__hint tp-muted">
						Haben Post und Fußzeile Knöpfe, stehen die Knöpfe des Posts oben.
					</p>
				</section>

				<!-- Bibelstellen -->
				<section v-else-if="section === 'bible'" class="co__section">
					<NcCheckboxRadioSwitch v-model="form.linkRefs" type="switch" :disabled="!owner">
						Bibelstellen in allen Posts automatisch verlinken
					</NcCheckboxRadioSwitch>
					<p class="co__hint tp-muted">
						Aus „Joh 3,16“ oder „1. Korinther 13,4-7“ wird ein Link auf den Bibeltext. Im Post lässt sich das einzeln
						an- oder abschalten. Stellen in Links und Code bleiben unverändert.
					</p>
					<label class="field">
						<span>Linkziel</span>
						<select v-model="targetChoice" :disabled="!owner">
							<option v-for="(label, code) in TRANSLATIONS" :key="code" :value="'bibleserver:' + code">
								bibleserver.com – {{ label }}
							</option>
							<option value="custom">Eigene Adresse …</option>
						</select>
					</label>
					<template v-if="targetChoice === 'custom'">
						<NcTextField v-model="form.customTarget"
							label="Adresse mit Platzhaltern"
							placeholder="https://example.org/bibel/{buch}/{kapitel}/{vers}"
							:disabled="!owner" />
						<p class="co__hint tp-muted">
							Platzhalter: {buch}, {kapitel}, {vers} und {stelle}.
						</p>
					</template>
					<p class="co__hint tp-muted">
						Beispiel: <a :href="exampleUrl" target="_blank" rel="noopener noreferrer" class="co__link">{{ exampleUrl }}</a>
					</p>
				</section>

				<!-- Bilder -->
				<section v-else-if="section === 'images'" class="co__section">
					<p class="co__hint tp-muted">
						Das Wasserzeichen kommt beim Senden auf jedes Foto und jedes Versbild dieses Kanals. Am besten eignet sich
						ein PNG mit transparentem Hintergrund. Im Post lässt es sich einzeln abschalten.
					</p>
					<div class="co__file">
						<template v-if="form.watermark">
							<img v-if="form.watermark.fileId"
								class="co__thumb"
								:src="thumb(form.watermark.fileId)"
								alt="">
							<span class="co__filename">{{ form.watermark.path }}</span>
							<NcButton v-if="owner" variant="tertiary" @click="form.watermark = null">
								Entfernen
							</NcButton>
						</template>
						<NcButton v-if="owner" @click="pickWatermark">
							<template #icon>
								<IconImage :size="20" />
							</template>
							{{ form.watermark ? 'Anderes Bild' : 'Logo oder Wasserzeichen wählen' }}
						</NcButton>
					</div>
					<div v-if="form.watermark" class="co__grid">
						<label class="field">
							<span>Position</span>
							<select v-model="form.watermark.position" :disabled="!owner">
								<option v-for="(label, id) in POSITIONS" :key="id" :value="id">
									{{ label }}
								</option>
							</select>
						</label>
						<label class="field">
							<span>Größe: {{ form.watermark.size }} % der Bildbreite</span>
							<input v-model.number="form.watermark.size"
								type="range"
								min="5"
								max="60"
								:disabled="!owner">
						</label>
						<label class="field">
							<span>Deckkraft: {{ form.watermark.opacity }} %</span>
							<input v-model.number="form.watermark.opacity"
								type="range"
								min="10"
								max="100"
								step="5"
								:disabled="!owner">
						</label>
					</div>
					<NcCheckboxRadioSwitch v-model="form.unpinPrevious" type="switch" :disabled="!owner">
						Beim Anpinnen den vorher angepinnten Post lösen
					</NcCheckboxRadioSwitch>
					<p class="co__hint tp-muted">
						Gilt für Posts, die die App angepinnt hat. So bleibt immer nur der aktuelle Hinweis oben.
					</p>
				</section>

				<!-- Werte -->
				<section v-else-if="section === 'values'" class="co__section">
					<p class="co__hint tp-muted">
						Eine Tabelle aus deinen Dateien (CSV, Excel oder OpenDocument): Spalte A ist der Name, Spalte B der Wert.
						Im Post schreibst du dann z. B. <code>{wert:Spendenstand}</code>. Wer die Tabelle pflegt, ändert damit die Posts –
						die Tabelle lässt sich direkt in Nextcloud Office bearbeiten.
					</p>
					<div class="co__file">
						<span v-if="form.valuesFile" class="co__filename">{{ form.valuesFile.path }}</span>
						<NcButton v-if="owner" @click="pickValues">
							<template #icon>
								<IconTable :size="20" />
							</template>
							{{ form.valuesFile ? 'Andere Tabelle' : 'Tabelle wählen' }}
						</NcButton>
						<NcButton v-if="owner && form.valuesFile" variant="tertiary" @click="form.valuesFile = null; values = null">
							Entfernen
						</NcButton>
					</div>
					<div v-if="valuesLoading" class="co__loading">
						<NcLoadingIcon :size="24" />
					</div>
					<p v-else-if="valuesError" class="co__error">
						{{ valuesError }}
					</p>
					<table v-else-if="values && values.length" class="co__table">
						<thead>
							<tr>
								<th>Platzhalter</th>
								<th>Aktueller Wert</th>
							</tr>
						</thead>
						<tbody>
							<tr v-for="v in values" :key="v.name">
								<td><code>{{ '{wert:' + v.name + '}' }}</code></td>
								<td>{{ v.value }}</td>
							</tr>
						</tbody>
					</table>
					<p v-else-if="values" class="tp-muted">
						Die Tabelle enthält keine Werte.
					</p>
				</section>

				<!-- Themenverzeichnis -->
				<section v-else-if="section === 'index'" class="co__section">
					<NcCheckboxRadioSwitch v-model="form.index.enabled" type="switch" :disabled="!owner">
						Angepinntes Themenverzeichnis führen
					</NcCheckboxRadioSwitch>
					<p class="co__hint tp-muted">
						Posts mit Themen werden in einem Inhaltsverzeichnis gesammelt, das die App anpinnt und nach jedem
						passenden Post selbst aktualisiert. Jeder Eintrag verlinkt auf den Post im Kanal.
					</p>
					<NcTextField v-if="form.index.enabled"
						v-model="form.index.title"
						label="Überschrift"
						placeholder="📚 Themenverzeichnis"
						:disabled="!owner" />
					<div v-if="form.index.enabled" class="co__row">
						<NcButton :disabled="indexing || dirty" @click="refreshIndex">
							<template #icon>
								<NcLoadingIcon v-if="indexing" :size="20" />
								<IconRefresh v-else :size="20" />
							</template>
							Jetzt aktualisieren
						</NcButton>
						<span v-if="dirty" class="tp-muted">Erst speichern.</span>
						<span v-else-if="channel.indexMessageId" class="tp-muted">Nachricht {{ channel.indexMessageId }} im Kanal</span>
					</div>
				</section>

				<!-- Website-Feed und Klickzählung -->
				<section v-else-if="section === 'web'" class="co__section">
					<NcCheckboxRadioSwitch v-model="form.feed.enabled" type="switch" :disabled="!owner">
						Gesendete Posts als Feed für die Website anbieten
					</NcCheckboxRadioSwitch>
					<p class="co__hint tp-muted">
						Die Website zeigt dann die neuesten Posts dieses Kanals – als fertiges Element, als RSS oder als JSON.
						Erreichbar ist der Feed nur über die geheime Adresse unten. Einzelne Posts lassen sich im Post-Editor ausnehmen;
						Umfragen erscheinen nicht.
					</p>
					<template v-if="form.feed.enabled">
						<div class="co__grid">
							<label class="field">
								<span>Anzahl Posts im Feed</span>
								<input v-model.number="form.feed.limit"
									type="number"
									min="3"
									max="50"
									:disabled="!owner">
							</label>
							<NcCheckboxRadioSwitch v-model="form.feed.media" :disabled="!owner">
								Bilder mitliefern
							</NcCheckboxRadioSwitch>
						</div>
						<p v-if="dirty || !channel.feedUrls" class="tp-muted">
							Nach dem Speichern erscheinen hier die Adressen zum Einbinden.
						</p>
						<template v-else>
							<p class="co__label">
								Auf der Website einbinden
							</p>
							<p class="co__hint tp-muted">
								Diese zwei Zeilen an die Stelle der Seite setzen, an der die Posts erscheinen sollen. Farben lassen sich mit
								den CSS-Variablen <code>--nj-braun</code>, <code>--nj-gold</code> und <code>--nj-creme</code> anpassen.
							</p>
							<div class="co__code">
								<pre>{{ embedSnippet }}</pre>
								<NcButton variant="tertiary" aria-label="Code kopieren" @click="copy(embedSnippet)">
									<template #icon>
										<IconCopy :size="18" />
									</template>
								</NcButton>
							</div>
							<div class="co__urls">
								<div v-for="u in feedLinks" :key="u.label" class="co__url">
									<span class="tp-muted">{{ u.label }}</span>
									<a :href="u.url" target="_blank" rel="noopener noreferrer" class="co__link">{{ u.url }}</a>
									<NcButton variant="tertiary" :aria-label="u.label + ' kopieren'" @click="copy(u.url)">
										<template #icon>
											<IconCopy :size="18" />
										</template>
									</NcButton>
								</div>
							</div>
							<div v-if="feedItems.length" class="co__feedpreview">
								<p class="co__label">
									So sieht der Feed gerade aus
								</p>
								<article v-for="item in feedItems" :key="item.id" class="co__feeditem">
									<time class="tp-muted">{{ fmtDate(item.timestamp) }}</time>
									<p>{{ excerpt(item.text, 180) }}</p>
								</article>
							</div>
							<div v-if="owner" class="co__row">
								<NcButton variant="tertiary" @click="regenerateFeed">
									<template #icon>
										<IconRefresh :size="20" />
									</template>
									Neue geheime Adresse erzeugen
								</NcButton>
								<span class="tp-muted">Die bisherige Adresse funktioniert danach nicht mehr.</span>
							</div>
						</template>
					</template>

					<hr class="co__sep">
					<NcCheckboxRadioSwitch v-model="form.clicks" type="switch" :disabled="!owner">
						Klicks auf Knöpfe zählen
					</NcCheckboxRadioSwitch>
					<p class="co__hint tp-muted">
						Links in Knöpfen führen dann über eine kurze Weiterleitung dieser Nextcloud. In der Auswertung steht, wie oft
						jeder Knopf angeklickt wurde. Gespeichert wird nur die Zahl – nichts über die Person. Die Nextcloud muss dafür
						aus dem Internet erreichbar sein.
					</p>
				</section>

				<!-- Prüfung -->
				<section v-else-if="section === 'health'" class="co__section">
					<p class="co__hint tp-muted">
						Die App prüft täglich, ob der Bot-Token noch gilt und der Bot im Kanal die nötigen Rechte hat.
						Bei einem Problem bekommst du eine Benachrichtigung, bevor ein Post scheitert.
					</p>
					<NcNoteCard v-if="!health" type="info">
						Noch nicht geprüft.
					</NcNoteCard>
					<template v-else>
						<NcNoteCard v-if="health.ok && !(health.warnings || []).length" type="success">
							Alles in Ordnung (geprüft {{ fmtRelative(health.checkedAt) }}).
						</NcNoteCard>
						<NcNoteCard v-for="p in health.problems || []" :key="p" type="error">
							{{ p }}
						</NcNoteCard>
						<NcNoteCard v-for="w in health.warnings || []" :key="w" type="warning">
							{{ w }}
						</NcNoteCard>
						<p v-if="!health.ok || (health.warnings || []).length" class="tp-muted">
							Zuletzt geprüft {{ fmtRelative(health.checkedAt) }}.
						</p>
					</template>
					<div class="co__row">
						<NcButton :disabled="checking" @click="checkHealth">
							<template #icon>
								<NcLoadingIcon v-if="checking" :size="20" />
								<IconShield v-else :size="20" />
							</template>
							Jetzt prüfen
						</NcButton>
					</div>
				</section>

				<!-- Archiv -->
				<section v-else-if="section === 'archive'" class="co__section">
					<p class="co__hint tp-muted">
						Alle gesendeten Posts eines Jahres mit Datum, Text und Bildern als PDF – für Vereinsunterlagen oder die Chronik.
						Emojis werden im PDF weggelassen.
					</p>
					<div class="co__row">
						<label class="field">
							<span>Jahr</span>
							<select v-model.number="year">
								<option v-for="y in years" :key="y" :value="y">
									{{ y }}
								</option>
							</select>
						</label>
						<NcButton :disabled="archiving" @click="saveArchive">
							<template #icon>
								<NcLoadingIcon v-if="archiving" :size="20" />
								<IconSave v-else :size="20" />
							</template>
							In meinen Dateien speichern
						</NcButton>
						<NcButton variant="tertiary" :disabled="archiving" @click="downloadArchive">
							<template #icon>
								<IconDownload :size="20" />
							</template>
							Herunterladen
						</NcButton>
					</div>
				</section>
			</div>
		</div>
	</NcDialog>
</template>

<script setup>
import { computed, reactive, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { getFilePickerBuilder, showError, showSuccess } from '@nextcloud/dialogs'
import { generateUrl } from '@nextcloud/router'
import IconArchive from 'vue-material-design-icons/ArchiveOutline.vue'
import IconBook from 'vue-material-design-icons/BookOpenVariant.vue'
import IconDownload from 'vue-material-design-icons/Download.vue'
import IconFooter from 'vue-material-design-icons/DockBottom.vue'
import IconImage from 'vue-material-design-icons/ImageOutline.vue'
import IconIndex from 'vue-material-design-icons/TagMultiple.vue'
import IconRefresh from 'vue-material-design-icons/Refresh.vue'
import IconSave from 'vue-material-design-icons/ContentSave.vue'
import IconShield from 'vue-material-design-icons/ShieldCheck.vue'
import IconTable from 'vue-material-design-icons/FileTableOutline.vue'
import IconWeb from 'vue-material-design-icons/Web.vue'
import IconCopy from 'vue-material-design-icons/ContentCopy.vue'

import ButtonsEditor from './ButtonsEditor.vue'
import { api, blobErrorMessage, errorMessage, saveBlob } from '../api.js'
import { POSITIONS, TRANSLATIONS } from '../store.js'
import { excerpt, fmtRelative } from '../utils.js'

const props = defineProps({
	open: { type: Boolean, default: false },
	channel: { type: Object, default: null },
	initialSection: { type: String, default: 'footer' },
})
const emit = defineEmits(['update:open', 'saved'])

const owner = computed(() => !!props.channel?.isOwner)
const allSections = [
	{ id: 'footer', label: 'Fußzeile', icon: IconFooter, owner: true },
	{ id: 'bible', label: 'Bibelstellen', icon: IconBook, owner: true },
	{ id: 'images', label: 'Bilder und Anpinnen', icon: IconImage, owner: true },
	{ id: 'values', label: 'Wertetabelle', icon: IconTable, owner: true },
	{ id: 'index', label: 'Themenverzeichnis', icon: IconIndex, owner: true },
	{ id: 'web', label: 'Website und Klicks', icon: IconWeb, owner: true },
	{ id: 'health', label: 'Kanal-Prüfung', icon: IconShield, owner: false },
	{ id: 'archive', label: 'Jahresarchiv', icon: IconArchive, owner: false },
]
const sections = computed(() => allSections.filter(s => owner.value || !s.owner))
const section = ref('footer')

const form = reactive({
	footer: '',
	footerButtons: [],
	linkRefs: false,
	customTarget: '',
	watermark: null,
	unpinPrevious: true,
	valuesFile: null,
	index: { enabled: false, title: '' },
	feed: { enabled: false, limit: 20, media: true },
	clicks: false,
})
const targetChoice = ref('bibleserver:SLT')
const snapshot = ref('')
const health = ref(null)
const saving = ref(false)

const dirty = computed(() => snapshot.value !== '' && snapshot.value !== JSON.stringify({ ...form, targetChoice: targetChoice.value }))
const healthBad = computed(() => health.value && (!health.value.ok || (health.value.warnings || []).length > 0))

function reset() {
	const o = props.channel?.options || {}
	const target = o.linkTarget || 'bibleserver:SLT'
	Object.assign(form, {
		footer: o.footer || '',
		footerButtons: (o.footerButtons || []).map(b => ({ ...b })),
		linkRefs: !!o.linkRefs,
		customTarget: target.startsWith('bibleserver:') ? '' : target,
		watermark: o.watermark ? { position: 'br', size: 18, opacity: 85, ...o.watermark } : null,
		unpinPrevious: o.unpinPrevious !== false,
		valuesFile: o.valuesFile ? { ...o.valuesFile } : null,
		index: { enabled: !!o.index?.enabled, title: o.index?.title || '' },
		feed: { enabled: !!o.feed?.enabled, limit: o.feed?.limit || 20, media: o.feed?.media !== false },
		clicks: !!o.clicks?.enabled,
	})
	feedItems.value = []
	targetChoice.value = target.startsWith('bibleserver:') ? target : 'custom'
	health.value = props.channel?.health || null
	snapshot.value = JSON.stringify({ ...form, targetChoice: targetChoice.value })
	values.value = null
	valuesError.value = ''
}

watch(() => props.open, (open) => {
	if (open) {
		reset()
		section.value = sections.value.some(s => s.id === props.initialSection) ? props.initialSection : sections.value[0].id
	}
})

watch(section, (s) => {
	if (s === 'values' && form.valuesFile && values.value === null) {
		loadValues()
	}
	if (s === 'web' && form.feed.enabled && props.channel?.feedUrls && feedItems.value.length === 0) {
		loadFeed()
	}
})

// ---- Website-Feed ----
const feedItems = ref([])
const embedSnippet = computed(() => {
	const u = props.channel?.feedUrls
	if (!u) {
		return ''
	}
	const close = '<' + '/script>'
	return `<script src="${u.script}" defer>${close}\n<nj-telegram-feed src="${u.json}" anzahl="5"></nj-telegram-feed>`
})
const feedLinks = computed(() => {
	const u = props.channel?.feedUrls
	return u ? [{ label: 'JSON', url: u.json }, { label: 'RSS', url: u.rss }] : []
})

async function loadFeed() {
	try {
		feedItems.value = (await api.feedPreview(props.channel.id)).items || []
	} catch (e) {
		feedItems.value = []
	}
}

async function copy(text) {
	try {
		await navigator.clipboard.writeText(text)
		showSuccess('Kopiert')
	} catch (e) {
		showError('Kopieren nicht möglich – bitte von Hand markieren.')
	}
}

async function regenerateFeed() {
	if (!window.confirm('Neue geheime Adresse erzeugen? Websites mit der bisherigen Adresse zeigen dann keine Posts mehr, bis sie angepasst sind.')) {
		return
	}
	try {
		const saved = await api.updateChannel(props.channel.id, { options: { feed: { ...form.feed, regenerate: true } }, verify: false })
		emit('saved', saved)
		showSuccess('Neue Adresse erzeugt')
	} catch (e) {
		showError(errorMessage(e))
	}
}

function fmtDate(ts) {
	return new Date(ts * 1000).toLocaleDateString('de-DE', { weekday: 'short', day: 'numeric', month: 'long', year: 'numeric' })
}

const exampleUrl = computed(() => {
	const target = targetChoice.value === 'custom' ? form.customTarget : targetChoice.value
	if (!target || target.startsWith('bibleserver:')) {
		const code = (target || 'bibleserver:SLT').slice(12) || 'SLT'
		return `https://www.bibleserver.com/${code}/Johannes3%2C16`
	}
	return target.replace('{buch}', 'Johannes').replace('{kapitel}', '3').replace('{vers}', '16').replace('{stelle}', 'Johannes%203%2C16')
})

function thumb(fileId) {
	return generateUrl(`/core/preview?fileId=${fileId}&x=96&y=96&a=1`)
}

async function pick(title, mimes, callback) {
	const picker = getFilePickerBuilder(title)
		.setMultiSelect(false)
		.setMimeTypeFilter(mimes)
		.addButton({
			label: 'Übernehmen',
			variant: 'primary',
			callback: (nodes) => nodes[0] && callback(nodes[0]),
		})
		.build()
	try {
		await picker.pick()
	} catch {
		// abgebrochen
	}
}

function pickWatermark() {
	pick('Wasserzeichen wählen', ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], (node) => {
		form.watermark = { position: 'br', size: 18, opacity: 85, ...(form.watermark || {}), path: node.path, fileId: node.fileid ?? null }
	})
}

function pickValues() {
	pick('Wertetabelle wählen', [
		'text/csv', 'text/plain',
		'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
		'application/vnd.oasis.opendocument.spreadsheet',
	], (node) => {
		form.valuesFile = { path: node.path, fileId: node.fileid ?? null }
		loadValues(true)
	})
}

const values = ref(null)
const valuesLoading = ref(false)
const valuesError = ref('')

async function loadValues(fromFile = false) {
	if (!form.valuesFile) {
		return
	}
	valuesLoading.value = true
	valuesError.value = ''
	try {
		values.value = fromFile
			? await api.valuesPreview({ fileId: form.valuesFile.fileId, path: form.valuesFile.path })
			: await api.valuesPreview({ channelId: props.channel.id })
	} catch (e) {
		valuesError.value = errorMessage(e)
		values.value = null
	} finally {
		valuesLoading.value = false
	}
}

function optionsPayload() {
	const target = targetChoice.value === 'custom' ? form.customTarget.trim() : targetChoice.value
	return {
		footer: form.footer,
		footerButtons: form.footerButtons,
		linkRefs: form.linkRefs,
		linkTarget: target,
		unpinPrevious: form.unpinPrevious,
		watermark: form.watermark,
		valuesFile: form.valuesFile,
		index: form.index,
		feed: form.feed,
		clicks: { enabled: form.clicks },
	}
}

async function save() {
	saving.value = true
	try {
		const saved = await api.updateChannel(props.channel.id, { options: optionsPayload(), verify: false })
		emit('saved', saved)
		snapshot.value = JSON.stringify({ ...form, targetChoice: targetChoice.value })
		showSuccess('Optionen gespeichert')
		return true
	} catch (e) {
		showError(errorMessage(e))
		return false
	} finally {
		saving.value = false
	}
}

const buttons = computed(() => owner.value
	? [
		{ label: 'Schließen', callback: () => {} },
		{ label: 'Speichern', variant: 'primary', disabled: saving.value || !dirty.value, callback: async () => { await save(); return false } },
	]
	: [{ label: 'Schließen', callback: () => {} }])

const checking = ref(false)
async function checkHealth() {
	checking.value = true
	try {
		health.value = await api.channelHealth(props.channel.id)
		emit('saved', null)
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		checking.value = false
	}
}

const indexing = ref(false)
async function refreshIndex() {
	indexing.value = true
	try {
		const result = await api.channelIndex(props.channel.id)
		showSuccess(result.messageId ? 'Themenverzeichnis aktualisiert und angepinnt' : 'Es gibt noch keine gesendeten Posts mit Themen.')
		emit('saved', null)
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		indexing.value = false
	}
}

const thisYear = new Date().getFullYear()
const years = Array.from({ length: 6 }, (_, i) => thisYear - i)
const year = ref(thisYear)
const archiving = ref(false)

async function saveArchive() {
	archiving.value = true
	try {
		const result = await api.archive(props.channel.id, year.value)
		showSuccess(`${result.count} Posts gespeichert unter ${result.path}`)
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		archiving.value = false
	}
}

async function downloadArchive() {
	archiving.value = true
	try {
		const response = await api.archiveDownload(props.channel.id, year.value)
		saveBlob(response, `${props.channel.name} Jahresarchiv ${year.value}.pdf`)
	} catch (e) {
		showError(await blobErrorMessage(e))
	} finally {
		archiving.value = false
	}
}
</script>

<style scoped>
.co {
	display: grid;
	grid-template-columns: 200px minmax(0, 1fr);
	gap: 20px;
	min-height: 420px;
	padding-bottom: 12px;
}
.co__nav {
	display: flex;
	flex-direction: column;
	gap: 2px;
}
.co__tab {
	position: relative;
	display: flex;
	align-items: center;
	gap: 8px;
	width: 100%;
	min-height: 40px;
	margin: 0;
	padding: 0 10px;
	border: none;
	border-radius: var(--border-radius-element, 8px);
	background: transparent;
	color: var(--color-main-text);
	text-align: start;
	font-weight: normal;
}
.co__tab:hover {
	background: var(--color-background-hover);
}
.co__tab--on {
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
	font-weight: 600;
}
.co__dot {
	width: 8px;
	height: 8px;
	margin-left: auto;
	border-radius: 50%;
	background: var(--color-error);
}
.co__body {
	min-width: 0;
}
.co__section {
	display: flex;
	flex-direction: column;
	gap: 12px;
}
.co__hint {
	max-width: 70ch;
	margin: 0;
	line-height: 1.5;
}
.co__hint code,
.co__table code {
	padding: 0 4px;
	border-radius: 4px;
	background: var(--color-background-dark);
}
.co__label {
	margin: 4px 0 0;
	font-weight: 600;
}
.co__textarea {
	width: 100%;
	margin: 0;
	resize: vertical;
	font-family: var(--font-face-monospace, monospace);
	font-size: 0.92em;
}
.field {
	display: flex;
	flex-direction: column;
	gap: 4px;
	min-width: 0;
}
.field > span {
	font-size: 0.9em;
	color: var(--color-text-maxcontrast);
}
.field select,
.field input {
	margin: 0;
}
.co__file {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 10px;
}
.co__thumb {
	width: 56px;
	height: 56px;
	border-radius: var(--border-radius-element, 8px);
	background: repeating-conic-gradient(var(--color-background-dark) 0% 25%, transparent 0% 50%) 50% / 12px 12px;
	object-fit: contain;
}
.co__filename {
	font-weight: 600;
	overflow-wrap: anywhere;
}
.co__grid {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
	gap: 12px 20px;
}
.co__row {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-end;
	gap: 10px;
}
.co__loading {
	display: flex;
	padding: 12px;
}
.co__error {
	margin: 0;
	color: var(--color-error-text, var(--color-error));
}
.co__table {
	width: 100%;
	border-collapse: collapse;
}
.co__table th,
.co__table td {
	padding: 6px 8px;
	border-bottom: 1px solid var(--color-border);
	text-align: start;
}
.co__table th {
	font-weight: 600;
	color: var(--color-text-maxcontrast);
}
.co__link {
	color: var(--color-primary-element);
	text-decoration: underline;
	overflow-wrap: anywhere;
}
.co__sep {
	width: 100%;
	margin: 8px 0;
	border: 0;
	border-top: 1px solid var(--color-border);
}
.co__code {
	display: flex;
	align-items: flex-start;
	gap: 6px;
	padding: 10px 12px;
	border-radius: var(--border-radius-element, 8px);
	background: var(--color-background-dark);
}
.co__code pre {
	flex: 1 1 auto;
	min-width: 0;
	margin: 0;
	white-space: pre-wrap;
	overflow-wrap: anywhere;
	font-family: var(--font-face-monospace, monospace);
	font-size: 0.85em;
}
.co__urls {
	display: flex;
	flex-direction: column;
	gap: 2px;
}
.co__url {
	display: grid;
	grid-template-columns: 44px minmax(0, 1fr) auto;
	align-items: center;
	gap: 8px;
	font-size: 0.92em;
}
.co__feedpreview {
	display: flex;
	flex-direction: column;
	gap: 8px;
}
.co__feeditem {
	padding: 8px 12px;
	border-left: 3px solid var(--color-primary-element);
	background: var(--color-background-hover);
	border-radius: 0 var(--border-radius-element, 8px) var(--border-radius-element, 8px) 0;
}
.co__feeditem time {
	font-size: 0.85em;
}
.co__feeditem p {
	margin: 2px 0 0;
}
@media (max-width: 700px) {
	.co {
		grid-template-columns: minmax(0, 1fr);
	}
	.co__nav {
		flex-direction: row;
		flex-wrap: wrap;
	}
	.co__tab {
		width: auto;
	}
}
</style>
