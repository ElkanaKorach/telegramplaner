<template>
	<div v-if="cron && !cron.ok" class="tp-cron">
		<NcNoteCard type="warning" heading="Geplante Posts werden eventuell nicht pünktlich gesendet">
			<p>{{ cron.message }}</p>
			<p v-if="cron.mode !== 'cron'" class="tp-muted">
				Administratoren stellen das unter „Verwaltung → Grundeinstellungen → Hintergrund-Aufgaben“ um.
			</p>
		</NcNoteCard>
	</div>
</template>

<script setup>
import { computed } from 'vue'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { store } from '../store.js'

const cron = computed(() => store.settings?.cron)
</script>

<style scoped>
.tp-cron {
	max-width: 1100px;
	margin: 0 auto;
	padding: 12px 24px 0 64px;
}
@media (max-width: 700px) {
	.tp-cron {
		padding: 12px 12px 0;
	}
}
</style>
