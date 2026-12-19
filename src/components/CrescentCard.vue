<template>
	<section class="crescent" :class="{ 'crescent--compact': compact, 'crescent--open': open }" aria-label="Sichtbarkeit der ersten Mondsichel">
		<component :is="compact ? 'button' : 'header'"
			:type="compact ? 'button' : undefined"
			class="crescent__head"
			:aria-expanded="compact ? (open ? 'true' : 'false') : undefined"
			@click="compact && (open = !open)">
			<MoonIcon phase="crescent" :size="20" />
			<h3 class="crescent__title">
				Erste Sichel nach Neumond
			</h3>
			<span v-if="compact && nextGood" class="crescent__summary">
				{{ nextGood }}
			</span>
			<span v-if="data && (!compact || open)" class="tp-muted crescent__place">{{ data.location.name || 'dein Standort' }}</span>
			<IconChevron v-if="compact" :size="20" class="crescent__chevron" />
		</component>
		<p v-if="error" class="tp-muted crescent__error">
			{{ error }}
			<a href="#" @click.prevent="store.settingsOpen = true">Standort festlegen</a>
		</p>
		<div v-else-if="!data && (!compact || open)" class="crescent__loading">
			<NcLoadingIcon :size="22" />
		</div>
		<div v-else-if="data && (!compact || open)" class="crescent__months">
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
import { computed, onMounted, ref } from 'vue'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import IconChevron from 'vue-material-design-icons/ChevronDown.vue'
import MoonIcon from './MoonIcon.vue'
import { api, errorMessage } from '../api.js'
import { store } from '../store.js'
import { fmtDateTimeShort, fmtTime } from '../utils.js'

const props = defineProps({
	/** Nur eine Zeile mit der nächsten sichtbaren Sichel, aufklappbar */
	compact: { type: Boolean, default: false },
})
const data = ref(null)
const error = ref('')
const open = ref(false)

/** Nächster Abend, an dem die Sichel mit bloßem Auge zu sehen ist */
const nextGood = computed(() => {
	if (!data.value) {
		return ''
	}
	for (const m of data.value.months) {
		const e = m.evenings.find(x => quality(x.code) === 'good')
		if (e) {
			return `${dayLabel(e.date)}: ${e.label}`
		}
	}
	return ''
})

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
	border-radius: var(--tp-radius, 12px);
	border: 1px solid var(--tp-line, var(--color-border));
	background: var(--tp-surface-raised, var(--color-main-background));
	box-shadow: var(--tp-shadow, none);
}
.crescent--compact {
	padding: 0;
}
.crescent--compact .crescent__months,
.crescent--compact .crescent__loading,
.crescent--compact .crescent__error {
	padding: 0 16px 14px;
}
button.crescent__head {
	width: 100%;
	margin: 0;
	padding: 12px 12px 12px 16px;
	border: 0;
	border-radius: var(--tp-radius, 12px);
	background: transparent;
	text-align: start;
	font-weight: normal;
	cursor: pointer;
}
button.crescent__head:hover {
	background: var(--color-background-hover);
}
button.crescent__head:focus-visible {
	outline: 2px solid var(--color-main-text);
	outline-offset: -2px;
}
.crescent--compact .crescent__head {
	margin-bottom: 0;
}
.crescent__summary {
	color: var(--color-text-maxcontrast);
	min-width: 0;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}
.crescent__chevron {
	margin-left: auto;
	color: var(--color-text-maxcontrast);
	transition: transform 0.15s ease;
}
.crescent--open .crescent__chevron {
	transform: rotate(180deg);
}
.crescent--compact .crescent__place + .crescent__chevron {
	margin-left: 8px;
}
@media (prefers-reduced-motion: reduce) {
	.crescent__chevron {
		transition: none;
	}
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
