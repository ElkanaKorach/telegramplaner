<template>
	<NcSettingsSection name="Versand"
		description="Prüft, ob fällige Posts pünktlich hinausgehen, und behebt hängende Versandläufe.">
		<div class="dsp">
			<p v-if="!health" class="dsp__meta">
				<NcLoadingIcon :size="18" /> Wird geprüft …
			</p>
			<template v-else>
				<p v-if="health.ok" class="dsp__ok">
					<IconCheck :size="18" /> Der Versand läuft.
				</p>
				<NcNoteCard v-for="p in health.problems" :key="p" type="warning">
					{{ p }}
				</NcNoteCard>
				<NcNoteCard v-for="n in health.notices" :key="n" type="info">
					{{ n }}
				</NcNoteCard>

				<div class="dsp__facts">
					<div class="dsp__fact">
						<span class="dsp__label">Hintergrundjobs</span>
						<span>{{ modeLabel }}, zuletzt {{ ago(health.cron.lastRun) }}</span>
					</div>
					<div class="dsp__fact">
						<span class="dsp__label">Versand-Job</span>
						<span>{{ health.job ? `zuletzt ${ago(health.job.lastRun)}` : 'fehlt' }}</span>
					</div>
					<div class="dsp__fact">
						<span class="dsp__label">Überfällige Posts</span>
						<span>{{ health.overdue }}</span>
					</div>
					<div class="dsp__fact">
						<span class="dsp__label">PHP-Arbeitsspeicher</span>
						<span>{{ health.memoryLimit === '-1' ? 'unbegrenzt' : health.memoryLimit }}</span>
					</div>
				</div>
			</template>

			<div class="dsp__actions">
				<NcButton v-if="health && health.repairable" variant="primary" :disabled="busy" @click="repair">
					<template #icon>
						<IconWrench :size="20" />
					</template>
					Reparieren
				</NcButton>
				<NcButton :disabled="busy" @click="dispatch">
					<template #icon>
						<NcLoadingIcon v-if="dispatching" :size="20" />
						<IconSend v-else :size="20" />
					</template>
					Fällige Posts jetzt senden
				</NcButton>
				<NcButton variant="tertiary" :disabled="busy" @click="load">
					<template #icon>
						<NcLoadingIcon v-if="loading" :size="20" />
						<IconRefresh v-else :size="20" />
					</template>
					Erneut prüfen
				</NcButton>
			</div>
			<p class="dsp__meta">
				Im Terminal: <code>sudo -u www-data php occ telegramplaner:diagnose</code>
			</p>
		</div>
	</NcSettingsSection>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import { showError, showSuccess } from '@nextcloud/dialogs'
import IconCheck from 'vue-material-design-icons/Check.vue'
import IconRefresh from 'vue-material-design-icons/Refresh.vue'
import IconSend from 'vue-material-design-icons/Send.vue'
import IconWrench from 'vue-material-design-icons/Wrench.vue'
import { api, errorMessage } from '../api.js'

const emit = defineEmits(['health'])
const health = ref(null)
const loading = ref(false)
const dispatching = ref(false)
const repairing = ref(false)
const busy = computed(() => loading.value || dispatching.value || repairing.value)

const modeLabel = computed(() => ({ cron: 'Cron', webcron: 'Webcron', ajax: 'AJAX' })[health.value?.cron.mode] ?? health.value?.cron.mode)

function ago(ts) {
	if (!ts) {
		return 'nie'
	}
	const minutes = Math.floor((Date.now() / 1000 - ts) / 60)
	if (minutes < 2) {
		return 'gerade eben'
	}
	if (minutes < 120) {
		return `vor ${minutes} Minuten`
	}
	const hours = Math.floor(minutes / 60)
	if (hours < 48) {
		return `vor ${hours} Stunden`
	}
	return new Date(ts * 1000).toLocaleString('de-DE', { dateStyle: 'medium', timeStyle: 'short' })
}

async function load() {
	loading.value = true
	try {
		health.value = await api.dispatchHealth()
		emit('health', health.value)
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		loading.value = false
	}
}

async function repair() {
	repairing.value = true
	try {
		const r = await api.dispatchRepair()
		health.value = r.health
		emit('health', health.value)
		showSuccess(r.done.length ? r.done.join(' ') : 'Nichts zu reparieren.')
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		repairing.value = false
	}
}

async function dispatch() {
	dispatching.value = true
	try {
		const r = await api.dispatchNow()
		if (r.health) {
			health.value = r.health
			emit('health', health.value)
		}
		if (r.locked) {
			showSuccess('Ein Versand läuft gerade bereits.')
		} else {
			showSuccess(`Gesendet: ${r.sent}, fehlgeschlagen: ${r.failed}, neu geplant: ${r.retry}, verpasst: ${r.skipped}`)
		}
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		dispatching.value = false
	}
}

onMounted(load)
</script>

<style scoped>
.dsp {
	display: flex;
	flex-direction: column;
	gap: 12px;
	max-width: 760px;
}
.dsp :deep(.notecard) {
	margin: 0;
}
.dsp__ok {
	display: flex;
	align-items: center;
	gap: 6px;
	margin: 0;
	color: var(--color-success-text, var(--color-success));
}
.dsp__facts {
	display: flex;
	flex-wrap: wrap;
	gap: 8px 40px;
}
.dsp__fact {
	display: flex;
	flex-direction: column;
	font-variant-numeric: tabular-nums;
}
.dsp__label {
	font-size: 0.9em;
	color: var(--color-text-maxcontrast);
}
.dsp__actions {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
}
.dsp__meta {
	display: flex;
	align-items: center;
	gap: 6px;
	margin: 0;
	font-size: 0.9em;
	color: var(--color-text-maxcontrast);
}
.dsp__meta code {
	padding: 0 4px;
	border-radius: 4px;
	background: var(--color-background-dark);
}
</style>
