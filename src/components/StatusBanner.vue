<template>
	<div v-if="visible" class="status-banner" :class="'status-banner--' + tone" role="status">
		<component :is="tone === 'error' ? IconAlert : IconInfo" :size="22" class="status-banner__icon" />
		<div class="status-banner__text">
			<strong>{{ title }}</strong>
			<span>{{ message }}</span>
		</div>
		<div class="status-banner__actions">
			<NcButton v-if="showLog" variant="secondary" @click="openLog">
				Im Verlauf ansehen
			</NcButton>
			<NcButton v-if="status.dispatch && !status.dispatch.ok && status.isAdmin"
				variant="secondary"
				:href="adminUrl">
				Zur Verwaltung
			</NcButton>
			<NcButton v-if="dismissible"
				variant="tertiary"
				aria-label="Hinweis schließen"
				@click="dismiss">
				<template #icon>
					<IconClose :size="20" />
				</template>
			</NcButton>
		</div>
	</div>
</template>

<script setup>
import { computed } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import { generateUrl } from '@nextcloud/router'
import IconAlert from 'vue-material-design-icons/AlertCircle.vue'
import IconClose from 'vue-material-design-icons/Close.vue'
import IconInfo from 'vue-material-design-icons/InformationOutline.vue'
import { go, markLogSeen, store } from '../store.js'

const adminUrl = generateUrl('/settings/admin/telegramplaner')
const status = computed(() => store.status || {})
const broken = computed(() => status.value.dispatch && !status.value.dispatch.ok)
const problems = computed(() => (status.value.failed || 0) + (status.value.missed || 0))

const visible = computed(() => broken.value || (problems.value > 0 && store.route.view !== 'log'))
const tone = computed(() => broken.value || status.value.failed ? 'error' : 'warning')
const showLog = computed(() => problems.value > 0 && store.route.view !== 'log')
const dismissible = computed(() => !broken.value)

const title = computed(() => {
	if (broken.value) {
		return 'Der Versand läuft nicht.'
	}
	const parts = []
	if (status.value.failed) {
		parts.push(status.value.failed === 1 ? '1 Post ist fehlgeschlagen' : `${status.value.failed} Posts sind fehlgeschlagen`)
	}
	if (status.value.missed) {
		parts.push(status.value.missed === 1 ? '1 Termin wurde verpasst' : `${status.value.missed} Termine wurden verpasst`)
	}
	return parts.join(', ') + '.'
})

const message = computed(() => {
	if (broken.value) {
		return status.value.dispatch.message
	}
	return 'Seit du zuletzt in den Verlauf geschaut hast. Von dort lässt sich jeder Post sofort senden oder neu planen.'
})

function openLog() {
	go('log')
}

function dismiss() {
	markLogSeen()
}
</script>

<style scoped>
.status-banner {
	display: flex;
	align-items: center;
	gap: 12px;
	max-width: 1056px;
	margin: 16px auto 0;
	padding: 12px 12px 12px 16px;
	border-radius: var(--tp-radius);
	border: 1px solid color-mix(in srgb, var(--tp-tone) 40%, transparent);
	background: color-mix(in srgb, var(--tp-tone) 10%, var(--color-main-background));
}
.status-banner--error {
	--tp-tone: var(--color-error);
}
.status-banner--warning {
	--tp-tone: var(--color-warning);
}
.status-banner__icon {
	flex: none;
	color: var(--tp-tone);
}
.status-banner__text {
	display: flex;
	flex-direction: column;
	gap: 2px;
	flex: 1 1 auto;
	min-width: 0;
}
.status-banner__actions {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 6px;
}
@media (min-width: 701px) {
	.status-banner {
		margin-left: max(72px, calc((100% - 1056px) / 2));
		margin-right: max(32px, calc((100% - 1056px) / 2));
	}
}
@media (max-width: 700px) {
	.status-banner {
		flex-wrap: wrap;
		margin: 56px 12px 0;
	}
}
</style>
