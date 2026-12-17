<template>
	<section class="crescent" aria-label="Sichtbarkeit der ersten Mondsichel">
		<header class="crescent__head">
			<MoonIcon phase="crescent" :size="20" />
			<h3 class="crescent__title">
				Erste Sichel nach Neumond
			</h3>
			<span v-if="data" class="tp-muted crescent__place">{{ data.location.name || 'dein Standort' }}</span>
		</header>
		<p v-if="error" class="tp-muted crescent__error">
			{{ error }}
			<a href="#" @click.prevent="store.settingsOpen = true">Standort festlegen</a>
		</p>
		<div v-else-if="!data" class="crescent__loading">
			<NcLoadingIcon :size="22" />
		</div>
		<div v-else class="crescent__months">
			<div v-for="m in data.months" :key="m.conjunction" class="month">
				<p class="month__new">
					Neumond {{ fmtDateTimeShort(m.conjunction, data.timezone) }} Uhr
				</p>
				<ol class="month__evenings">
					<li v-for="e in m.evenings"
						:key="e.date"
						class="evening"
						:class="'evening--' + quality(e.code)"
						:title="detail(e)">
						<span class="evening__code" aria-hidden="true">{{ e.code }}</span>
						<span class="evening__text">
							<strong>{{ dayLabel(e.date) }}</strong>
							<span>{{ e.label }}</span>
							<span v-if="e.sunset && e.lagMinutes !== null && e.lagMinutes > 0" class="tp-muted">
								Sonnenuntergang {{ fmtTime(e.sunset, data.timezone) }}, Mond folgt {{ e.lagMinutes }} Min. später
							</span>
						</span>
					</li>
				</ol>
			</div>
			<p class="tp-muted crescent__note">
				Berechnet nach dem Yallop-Kriterium (q-Wert) für klaren Himmel. Dunst, Wolken und Horizont können die Sicht verhindern;
				A und B bedeuten mit bloßem Auge sichtbar. In Posts: Zeitplan „Mondphase → Erste Sichel“ oder Platzhalter {sichel}.
			</p>
		</div>
	</section>
</template>

<script setup>
import { onMounted, ref } from 'vue'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import MoonIcon from './MoonIcon.vue'
import { api, errorMessage } from '../api.js'
import { store } from '../store.js'
import { fmtDateTimeShort, fmtTime } from '../utils.js'

const data = ref(null)
const error = ref('')

function quality(code) {
	if (code === 'A' || code === 'B') {
		return 'good'
	}
	if (code === 'C') {
		return 'maybe'
	}
	return 'none'
}

function dayLabel(iso) {
	const [y, m, d] = iso.split('-').map(Number)
	return new Date(Date.UTC(y, m - 1, d, 12)).toLocaleDateString('de-DE', { weekday: 'short', day: 'numeric', month: 'short', timeZone: 'UTC' }) + ' abends'
}

function detail(e) {
	if (e.q === null || e.q === undefined) {
		return e.label
	}
	return `q = ${e.q.toLocaleString('de-DE')}, Mondalter ${Math.round(e.ageHours)} Std., Höhe ${e.moonAltitude.toLocaleString('de-DE')}°`
}

onMounted(async () => {
	try {
		data.value = await api.crescent(2)
	} catch (e) {
		error.value = errorMessage(e)
	}
})
</script>

<style scoped>
.crescent {
	margin: 0 0 24px;
	padding: 14px 16px;
	border-radius: var(--border-radius-large, 12px);
	background: var(--color-background-hover);
}
.crescent__head {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px;
	margin-bottom: 8px;
	color: var(--tp-night);
}
.crescent__title {
	margin: 0;
	font-size: 1.05em;
	font-weight: 600;
	color: var(--color-main-text);
}
.crescent__place {
	margin-left: auto;
}
.crescent__loading {
	display: flex;
	padding: 6px 0;
}
.crescent__error {
	margin: 0;
}
.crescent__error a {
	text-decoration: underline;
}
.crescent__months {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
	gap: 12px 28px;
}
.month__new {
	margin: 0 0 6px;
	font-weight: 600;
}
.month__evenings {
	display: flex;
	flex-direction: column;
	gap: 6px;
	margin: 0;
	padding: 0;
	list-style: none;
}
.evening {
	display: flex;
	align-items: flex-start;
	gap: 10px;
}
.evening__code {
	display: inline-flex;
	flex: 0 0 auto;
	align-items: center;
	justify-content: center;
	width: 24px;
	height: 24px;
	border-radius: 6px;
	background: var(--color-background-dark);
	color: var(--color-text-maxcontrast);
	font-weight: 700;
	font-size: 0.85em;
}
.evening--good .evening__code {
	background: var(--tp-moonlight);
	color: #3b3410;
}
.evening--maybe .evening__code {
	border: 2px solid var(--tp-moonlight);
}
.evening__text {
	display: flex;
	flex-direction: column;
	line-height: 1.35;
}
.evening--none .evening__text {
	color: var(--color-text-maxcontrast);
}
.crescent__note {
	grid-column: 1 / -1;
	margin: 4px 0 0;
	font-size: 0.85em;
	line-height: 1.45;
}
</style>
