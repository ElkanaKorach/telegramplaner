<template>
	<div class="tp-page channels">
		<header class="tp-page__header">
			<h2 class="tp-page__title">
				Kanäle
			</h2>
			<NcButton variant="primary" @click="openDialog(null)">
				<template #icon>
					<IconPlus :size="20" />
				</template>
				Kanal hinzufügen
			</NcButton>
		</header>

		<ul v-if="store.channels.length" class="channels__list">
			<li v-for="c in store.channels" :key="c.id" class="channel">
				<span class="channel__avatar" :style="{ background: channelColor(c.id) }" aria-hidden="true">{{ initialOf(c.name) }}</span>
				<div class="channel__info">
					<strong class="channel__name">{{ c.name }}</strong>
					<span class="tp-muted">{{ chatLine(c) }}</span>
					<span v-if="c.isOwner" class="tp-muted">{{ botLine(c) }}</span>
					<span class="channel__team">
						<span class="role-chip" :class="'role-chip--' + c.role">{{ ROLE_LABELS[c.role] }}</span>
						<span class="tp-muted">{{ teamLine(c) }}</span>
					</span>
					<span v-if="c.requireApproval" class="channel__approval">
						<IconCheckDecagram :size="16" /> Freigabe vor dem Senden{{ stagesLine(c) }}
					</span>
					<span v-if="featureLine(c)" class="tp-muted">{{ featureLine(c) }}</span>
					<button v-if="c.health && !c.health.ok"
						type="button"
						class="channel__health channel__health--bad"
						@click="openOptions(c, 'health')">
						<IconAlert :size="16" /> {{ c.health.problems[0] }}
					</button>
					<button v-else-if="c.health && c.health.warnings && c.health.warnings.length"
						type="button"
						class="channel__health"
						@click="openOptions(c, 'health')">
						<IconAlertOutline :size="16" /> {{ c.health.warnings.length === 1 ? c.health.warnings[0] : `${c.health.warnings.length} Hinweise zur Kanal-Prüfung` }}
					</button>
				</div>
				<div class="channel__actions">
					<NcButton v-if="c.isOwner" @click="openTeam(c)">
						<template #icon>
							<IconGroup :size="20" />
						</template>
						Team
					</NcButton>
					<NcButton @click="openOptions(c, c.isOwner ? 'footer' : 'health')">
						<template #icon>
							<IconTune :size="20" />
						</template>
						Optionen
					</NcButton>
					<NcButton v-if="c.role !== 'editor'" :disabled="testing === c.id" @click="test(c)">
						<template #icon>
							<NcLoadingIcon v-if="testing === c.id" :size="20" />
							<IconSend v-else :size="20" />
						</template>
						Testnachricht
					</NcButton>
					<NcActions v-if="c.isOwner">
						<NcActionButton close-after-click @click="openDialog(c)">
							<template #icon>
								<IconPencil :size="20" />
							</template>
							Bearbeiten
						</NcActionButton>
						<NcActionButton close-after-click @click="remove(c)">
							<template #icon>
								<IconDelete :size="20" />
							</template>
							Löschen
						</NcActionButton>
					</NcActions>
				</div>
			</li>
		</ul>

		<p v-if="store.channels.length === 0" class="channels__shared-hint tp-muted">
			Arbeitest du in einem bestehenden Team mit? Dann muss dir der Eigentümer des Kanals Zugriff geben; er erscheint danach hier automatisch.
		</p>

		<section class="guide" :class="{ 'guide--first': store.channels.length === 0 }">
			<h3 class="guide__title">
				{{ store.channels.length === 0 ? 'So verbindest du deinen ersten Kanal' : 'Einen weiteren Kanal verbinden' }}
			</h3>
			<ol class="guide__steps">
				<li>
					Öffne in Telegram <strong>@BotFather</strong>, sende <code>/newbot</code> und folge den Schritten.
					Am Ende erhältst du den <strong>Bot-Token</strong>.
				</li>
				<li>
					Öffne deinen Kanal, gehe zu <em>Verwalten → Administratoren → Administrator hinzufügen</em>
					und füge den Bot hinzu. Er braucht das Recht <em>Nachrichten senden</em>,
					zum Anpinnen zusätzlich <em>Nachrichten bearbeiten</em>.
				</li>
				<li>
					Trage hier Token und Kanal ein: bei öffentlichen Kanälen <code>@kanalname</code>,
					bei privaten Kanälen die numerische ID (beginnt mit <code>-100</code>).
				</li>
				<li>Mit „Verbindung prüfen“ siehst du sofort, ob alles passt.</li>
			</ol>
			<NcButton v-if="store.channels.length === 0" variant="primary" @click="openDialog(null)">
				Kanal hinzufügen
			</NcButton>
		</section>

		<ChannelDialog v-model:open="dialogOpen" :channel="editing" @saved="saved" />
		<TeamDialog v-model:open="teamOpen" :channel="teamChannel" @saved="saved" />
		<ChannelOptionsDialog v-model:open="optionsOpen"
			:channel="optionsChannel"
			:initial-section="optionsSection"
			@saved="optionsSaved" />
	</div>
</template>

<script setup>
import { channelColor, initialOf } from '../utils.js'
import { ref } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { showError, showSuccess } from '@nextcloud/dialogs'
import IconAlert from 'vue-material-design-icons/AlertCircle.vue'
import IconAlertOutline from 'vue-material-design-icons/AlertOutline.vue'
import IconCheckDecagram from 'vue-material-design-icons/CheckDecagramOutline.vue'
import IconDelete from 'vue-material-design-icons/Delete.vue'
import IconGroup from 'vue-material-design-icons/AccountGroup.vue'
import IconPencil from 'vue-material-design-icons/Pencil.vue'
import IconPlus from 'vue-material-design-icons/Plus.vue'
import IconSend from 'vue-material-design-icons/Send.vue'
import IconTune from 'vue-material-design-icons/Tune.vue'

import ChannelDialog from '../components/ChannelDialog.vue'
import ChannelOptionsDialog from '../components/ChannelOptionsDialog.vue'
import TeamDialog from '../components/TeamDialog.vue'
import { api, errorMessage } from '../api.js'
import { reloadChannels, reloadPosts, ROLE_LABELS, store } from '../store.js'

const chatTypes = { channel: 'Kanal', supergroup: 'Gruppe', group: 'Gruppe', private: 'Privatchat' }

const dialogOpen = ref(false)
const editing = ref(null)
const teamOpen = ref(false)
const teamChannel = ref(null)

const optionsOpen = ref(false)
const optionsChannel = ref(null)
const optionsSection = ref('footer')

function openOptions(channel, section) {
	optionsChannel.value = channel
	optionsSection.value = section
	optionsOpen.value = true
}

async function optionsSaved(channel) {
	await reloadChannels()
	if (optionsChannel.value) {
		optionsChannel.value = store.channels.find(c => c.id === optionsChannel.value.id) || channel || optionsChannel.value
	}
}

function stagesLine(c) {
	const n = c.options?.approvalStages?.length || 0
	return n > 1 ? ` in ${n} Stufen` : ''
}

function featureLine(c) {
	const o = c.options || {}
	const parts = []
	if (o.footer || o.footerButtons?.length) {
		parts.push('Fußzeile')
	}
	if (o.linkRefs) {
		parts.push('Bibelstellen-Links')
	}
	if (o.watermark) {
		parts.push('Wasserzeichen')
	}
	if (o.valuesFile) {
		parts.push('Wertetabelle')
	}
	if (o.index?.enabled) {
		parts.push('Themenverzeichnis')
	}
	return parts.length ? 'Mit ' + parts.join(', ') : ''
}

function openTeam(channel) {
	teamChannel.value = channel
	teamOpen.value = true
}

function teamLine(c) {
	const posts = usage(c.id)
	if (!c.isOwner) {
		return `Kanal von ${c.ownerName}, ${posts}`
	}
	if (c.shares.length === 0) {
		return `Nur du, ${posts}`
	}
	const names = c.shares.map(s => s.name)
	const shown = names.slice(0, 3).join(', ') + (names.length > 3 ? ` und ${names.length - 3} weitere` : '')
	return `Mit ${shown}, ${posts}`
}
const testing = ref(null)

function chatLine(c) {
	let line = c.chatId
	if (c.threadId) {
		line += `, Thema ${c.threadId}`
	}
	if (c.chatType) {
		line += ` (${chatTypes[c.chatType] || c.chatType})`
	}
	return line
}

function botLine(c) {
	const parts = ['Bot']
	if (c.botUsername) {
		parts.push('@' + c.botUsername)
	}
	if (c.tokenHint) {
		parts.push(`mit Token ${c.tokenHint}`)
	}
	return parts.join(' ')
}

function usage(id) {
	const n = store.posts.filter(p => p.channelId === id).length
	return n === 0 ? 'Noch keine Posts' : (n === 1 ? '1 Post' : `${n} Posts`)
}

function openDialog(channel) {
	editing.value = channel
	dialogOpen.value = true
}

async function saved() {
	await Promise.all([reloadChannels(), reloadPosts()])
}

async function test(channel) {
	testing.value = channel.id
	try {
		await api.testChannel(channel.id)
		showSuccess(`Testnachricht an ${channel.name} gesendet`)
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		testing.value = null
	}
}

async function remove(channel) {
	if (!window.confirm(`Kanal „${channel.name}“ entfernen? Der Bot-Token wird gelöscht. Der Telegram-Kanal selbst bleibt bestehen.`)) {
		return
	}
	try {
		await api.deleteChannel(channel.id)
		await reloadChannels()
		showSuccess('Kanal entfernt')
	} catch (e) {
		showError(errorMessage(e))
	}
}
</script>

<style scoped>
.channels__list {
	list-style: none;
	margin: 0 0 32px;
	padding: 0;
	background: var(--tp-surface-raised);
	border: 1px solid var(--tp-line);
	border-radius: var(--tp-radius);
	box-shadow: var(--tp-shadow);
	overflow: hidden;
}
.channel {
	display: grid;
	grid-template-columns: auto minmax(0, 1fr) auto;
	align-items: center;
	gap: 16px;
	padding: 14px 16px;
}
.channel + .channel {
	border-top: 1px solid var(--tp-line);
}
.channel__avatar {
	display: inline-flex;
	align-items: center;
	justify-content: center;
	width: 44px;
	height: 44px;
	border-radius: 50%;
	color: #fff;
	font-size: 1.2em;
	font-weight: 600;
}
.channel__info {
	display: flex;
	flex-direction: column;
	gap: 2px;
	min-width: 0;
}
.channel__info > * {
	overflow: hidden;
	text-overflow: ellipsis;
}
.channel__name {
	font-size: 1.08em;
}
.channel__team {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 6px;
}
.channel__health {
	display: inline-flex;
	align-items: center;
	gap: 4px;
	width: fit-content;
	max-width: 100%;
	min-height: 0;
	margin: 2px 0 0;
	padding: 0;
	border: none;
	background: transparent;
	color: var(--color-warning-text, var(--color-warning));
	font-weight: normal;
	text-align: start;
	text-decoration: underline;
	white-space: normal;
}
.channel__health--bad {
	color: var(--color-error-text, var(--color-error));
	font-weight: 600;
}
.channel__approval {
	display: inline-flex;
	align-items: center;
	gap: 4px;
	color: var(--color-text-maxcontrast);
}
.role-chip {
	padding: 0 8px;
	border-radius: var(--border-radius-pill, 999px);
	font-size: 0.85em;
	line-height: 1.7;
	border: 1px solid var(--color-border-dark);
}
.role-chip--owner {
	border-color: var(--color-primary-element);
	color: var(--color-primary-element);
	font-weight: 600;
}
.role-chip--moderator {
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
	border-color: transparent;
}
.channel__actions {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: flex-end;
	gap: 4px;
}
.guide {
	max-width: 68ch;
}
.channels__shared-hint {
	max-width: 68ch;
	margin: 0 0 20px;
}
.guide--first {
	margin-top: 8px;
}
.guide__title {
	margin: 0 0 10px;
	font-size: 1.15em;
	font-weight: 600;
}
.guide__steps {
	margin: 0 0 16px;
	padding-inline-start: 22px;
	list-style: decimal;
	line-height: 1.55;
}
.guide__steps li {
	margin-bottom: 8px;
}
.guide code {
	padding: 0 4px;
	border-radius: 4px;
	background: var(--color-background-dark);
}
@media (max-width: 700px) {
	.channel {
		grid-template-columns: auto minmax(0, 1fr);
	}
	.channel__actions {
		grid-column: 2;
	}
}
</style>
