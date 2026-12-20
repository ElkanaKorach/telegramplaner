<template>
	<div class="tp-page stats">
		<header class="tp-page__header">
			<div class="tp-page__heading">
				<h2 class="tp-page__title">
					Auswertung
				</h2>
				<p class="tp-page__subtitle">
					Abonnenten, Reaktionen und Klicks – was im Kanal ankommt.
				</p>
			</div>
		</header>

		<div v-if="store.channels.length === 0" class="tp-card tp-card--pad">
			<NcEmptyContent name="Noch kein Kanal" description="Lege zuerst unter „Kanäle“ einen Kanal an.">
				<template #icon>
					<IconChart />
				</template>
			</NcEmptyContent>
		</div>

		<template v-else>
			<div class="stats__controls">
				<NcSelect v-if="store.channels.length > 1"
					v-model="channelOption"
					class="stats__channel"
					:options="channelOptions"
					:clearable="false"
					input-label="Kanal"
					label-outside
					aria-label-combobox="Kanal" />
				<div class="tp-segmented" role="group" aria-label="Zeitraum">
					<button v-for="r in ranges"
						:key="r.days"
						type="button"
						class="tp-segmented__item"
						:class="{ 'tp-segmented__item--on': days === r.days }"
						:aria-pressed="days === r.days ? 'true' : 'false'"
						@click="days = r.days">
						{{ r.label }}
					</button>
				</div>
			</div>

			<NcNoteCard v-if="error" type="error">
				{{ error }}
			</NcNoteCard>
			<div v-if="loading && !data" class="stats__loading">
				<NcLoadingIcon :size="40" />
			</div>

			<template v-if="data">
				<!-- Kennzahlen -->
				<section class="stats__kpis" aria-label="Kennzahlen">
					<div class="tp-card stats__kpi">
						<span class="stats__kpi-label">Abonnenten</span>
						<span class="stats__kpi-value tp-tabular">{{ data.members.now !== null ? num(data.members.now) : '–' }}</span>
						<span v-if="data.members.delta !== null" class="stats__kpi-note tp-tabular" :class="deltaClass(data.members.delta)">
							{{ signed(data.members.delta) }} {{ rangeLabel }}
						</span>
						<span v-else class="stats__kpi-note tp-muted">Verlauf ab {{ trackedLabel }}</span>
					</div>
					<div class="tp-card stats__kpi">
						<span class="stats__kpi-label">Posts gesendet</span>
						<span class="stats__kpi-value tp-tabular">{{ num(data.posts) }}</span>
						<span class="stats__kpi-note tp-muted">{{ rangeLabel }}</span>
					</div>
					<div class="tp-card stats__kpi">
						<span class="stats__kpi-label">Reaktionen</span>
						<span class="stats__kpi-value tp-tabular">{{ num(data.reactions) }}</span>
						<span class="stats__kpi-note tp-muted">{{ data.avgReactions !== null ? `Ø ${String(data.avgReactions).replace('.', ',')} je Post` : 'noch keine Posts' }}</span>
					</div>
					<div class="tp-card stats__kpi">
						<span class="stats__kpi-label">Klicks auf Knöpfe</span>
						<span class="stats__kpi-value tp-tabular">{{ data.clicksEnabled || data.clicks > 0 ? num(data.clicks) : '–' }}</span>
						<span class="stats__kpi-note tp-muted">{{ data.clicksEnabled ? rangeLabel : 'Zählung ist aus (Kanal-Optionen)' }}</span>
					</div>
				</section>

				<!-- Abonnenten -->
				<section class="tp-section">
					<h3 class="tp-section__title">
						Abonnenten
					</h3>
					<div class="tp-card tp-card--pad">
						<div v-if="series.length >= 2"
							ref="chartEl"
							class="chart"
							@mouseleave="hover = null">
							<svg :viewBox="`0 0 ${W} ${H}`"
								class="chart__svg"
								role="img"
								:aria-label="`Abonnenten von ${series[0].date} bis ${series[series.length - 1].date}: ${num(series[0].members)} bis ${num(series[series.length - 1].members)}`"
								@mousemove="onMove"
								@touchstart.passive="onMove">
								<g class="chart__grid">
									<line v-for="t in yTicks"
										:key="'g' + t.value"
										:x1="PAD.l"
										:x2="W - PAD.r"
										:y1="t.y"
										:y2="t.y" />
								</g>
								<g class="chart__axis">
									<text v-for="t in yTicks"
										:key="'y' + t.value"
										:x="PAD.l - 8"
										:y="t.y + 4"
										text-anchor="end">{{ num(t.value) }}</text>
									<text v-for="t in xTicks"
										:key="'x' + t.i"
										:x="t.x"
										:y="H - 6"
										:text-anchor="t.anchor">{{ t.label }}</text>
								</g>
								<path class="chart__area" :d="areaPath" />
								<path class="chart__line" :d="linePath" />
								<template v-if="hover !== null">
									<line class="chart__cross"
										:x1="points[hover].x"
										:x2="points[hover].x"
										:y1="PAD.t"
										:y2="H - PAD.b" />
									<circle class="chart__dot"
										:cx="points[hover].x"
										:cy="points[hover].y"
										r="5" />
								</template>
							</svg>
							<div v-if="hover !== null"
								class="chart__tip"
								:style="{ left: `${(points[hover].x / W) * 100}%` }">
								<strong class="tp-tabular">{{ num(series[hover].members) }}</strong>
								<span>{{ fmtDay(series[hover].date) }}</span>
							</div>
						</div>
						<p v-else class="stats__empty tp-muted">
							Die Zahl der Abonnenten wird einmal am Tag erfasst. Die Kurve erscheint ab dem zweiten Tag.
						</p>
						<details v-if="series.length >= 2" class="stats__table">
							<summary>Als Tabelle</summary>
							<table>
								<thead>
									<tr><th>Tag</th><th>Abonnenten</th></tr>
								</thead>
								<tbody>
									<tr v-for="p in [...series].reverse()" :key="p.date">
										<td>{{ fmtDay(p.date) }}</td>
										<td class="tp-tabular">
											{{ num(p.members) }}
										</td>
									</tr>
								</tbody>
							</table>
						</details>
					</div>
				</section>

				<div class="stats__split">
					<!-- Beste Sendezeit -->
					<section class="tp-section">
						<h3 class="tp-section__title">
							Beste Sendezeit
							<span v-if="data.provisional" class="tp-chip tp-chip--plain">vorläufig</span>
						</h3>
						<div class="tp-card tp-card--pad">
							<p class="stats__hint tp-muted">
								Durchschnittliche Reaktionen je Post nach Wochentag und Tageszeit ({{ data.timezone.replace('_', ' ') }}).
								<template v-if="data.provisional">
									Noch {{ data.sample }} ausgewertete Posts – belastbar wird es ab etwa 20.
								</template>
							</p>
							<div class="heat" role="table" aria-label="Reaktionen nach Wochentag und Tageszeit">
								<div class="heat__row heat__row--head" role="row">
									<span role="columnheader" />
									<span v-for="b in blocks" :key="b" role="columnheader" class="heat__col">{{ b * 3 }}</span>
								</div>
								<div v-for="row in data.heatmap"
									:key="row.weekday"
									class="heat__row"
									role="row">
									<span class="heat__label" role="rowheader">{{ row.label }}</span>
									<span v-for="(cell, b) in row.cells"
										:key="b"
										class="heat__cell"
										:class="{ 'heat__cell--empty': cell.posts === 0 }"
										:style="cell.posts ? { '--heat': heatLevel(cell.avg) } : null"
										role="cell"
										:title="cellTitle(row, b, cell)"
										:aria-label="cellTitle(row, b, cell)" />
								</div>
								<div class="heat__legend tp-muted">
									<span>weniger</span>
									<span v-for="l in [0.15, 0.4, 0.65, 0.9]" :key="l" class="heat__cell" :style="{ '--heat': l }" />
									<span>mehr Reaktionen</span>
									<span class="heat__cell heat__cell--empty" />
									<span>kein Post</span>
								</div>
							</div>
							<ol v-if="data.best.length" class="stats__best">
								<li v-for="b in data.best" :key="b.label">
									<span>{{ b.label }}</span>
									<span class="tp-muted tp-tabular">Ø {{ String(b.avg).replace('.', ',') }} · {{ b.posts }} Posts</span>
								</li>
							</ol>
							<p v-else class="stats__empty tp-muted">
								Sobald zu einer Zeit mindestens zwei Posts mit Reaktionen gesendet wurden, stehen hier die besten Zeiten.
							</p>
						</div>
					</section>

					<!-- Reaktionen nach Emoji -->
					<section class="tp-section">
						<h3 class="tp-section__title">
							Reaktionen
						</h3>
						<div class="tp-card tp-card--pad">
							<ul v-if="data.emojis.length" class="bars">
								<li v-for="e in data.emojis" :key="e.emoji" class="bars__row">
									<span class="bars__emoji" aria-hidden="true">{{ emo(e.emoji) }}</span>
									<span class="bars__track">
										<span class="bars__fill" :style="{ width: `${(e.count / data.emojis[0].count) * 100}%` }" />
									</span>
									<span class="bars__value tp-tabular" :aria-label="`${e.emoji}: ${e.count}`">{{ num(e.count) }}</span>
								</li>
							</ul>
							<p v-else class="stats__empty tp-muted">
								Noch keine Reaktionen erfasst. Telegram meldet sie dem Bot, wenn er Administrator im Kanal ist –
								gezählt wird ab dem Update auf Version 1.7.
							</p>
						</div>
					</section>
				</div>

				<!-- Beste Posts -->
				<section class="tp-section">
					<h3 class="tp-section__title">
						Die stärksten Posts
						<span class="tp-section__count">{{ data.top.length }}</span>
					</h3>
					<ol v-if="data.top.length" class="tp-list">
						<li v-for="(p, i) in data.top" :key="p.logId" class="tp-card top">
							<span class="top__rank tp-tabular" aria-hidden="true">{{ i + 1 }}</span>
							<div class="top__main">
								<div class="top__title">
									{{ p.title }}
								</div>
								<div v-if="p.excerpt" class="top__excerpt tp-muted">
									{{ p.excerpt }}
								</div>
								<div class="top__meta">
									<span class="tp-muted">{{ fmtDateTime(p.sentAt, data.timezone) }}</span>
									<span v-for="(n, emoji) in p.counts" :key="emoji" class="top__emoji">{{ emo(emoji) }} {{ n }}</span>
								</div>
							</div>
							<div class="top__numbers">
								<span class="tp-tabular"><strong>{{ num(p.reactions) }}</strong> Reaktionen</span>
								<span v-if="p.clicks" class="tp-tabular tp-muted">{{ num(p.clicks) }} Klicks</span>
							</div>
							<NcActions :aria-label="`Aktionen für ${p.title}`">
								<NcActionLink v-if="p.link" :href="p.link" target="_blank">
									<template #icon>
										<IconOpen :size="20" />
									</template>
									In Telegram öffnen
								</NcActionLink>
								<NcActionButton v-if="p.postId && postExists(p.postId)" @click="go('edit', p.postId)">
									<template #icon>
										<IconPencil :size="20" />
									</template>
									Post öffnen
								</NcActionButton>
							</NcActions>
						</li>
					</ol>
					<div v-else class="tp-card tp-card--pad stats__empty tp-muted">
						Im gewählten Zeitraum hat noch kein Post Reaktionen oder Klicks bekommen.
					</div>
				</section>

				<!-- Knöpfe -->
				<section v-if="data.buttons.length" class="tp-section">
					<h3 class="tp-section__title">
						Knöpfe
					</h3>
					<div class="tp-card tp-card--pad">
						<ul class="bars">
							<li v-for="b in data.buttons" :key="b.postId + b.url" class="bars__row bars__row--wide">
								<span class="bars__name" :title="b.url">{{ b.label }}</span>
								<span class="bars__track">
									<span class="bars__fill" :style="{ width: `${(b.clicks / data.buttons[0].clicks) * 100}%` }" />
								</span>
								<span class="bars__value tp-tabular">{{ num(b.clicks) }}</span>
							</li>
						</ul>
						<p class="stats__hint tp-muted">
							Klicks seit Beginn der Zählung, über alle Sendungen des jeweiligen Posts.
						</p>
					</div>
				</section>

				<p class="stats__foot tp-muted">
					Aufrufzahlen („👁“) gibt Telegram nur in der App selbst aus, nicht an Bots. Reaktionen sind in Kanälen anonym –
					gespeichert werden nur Anzahlen je Emoji.
				</p>
			</template>
		</template>
	</div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionLink from '@nextcloud/vue/components/NcActionLink'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import IconChart from 'vue-material-design-icons/ChartLine.vue'
import IconOpen from 'vue-material-design-icons/OpenInNew.vue'
import IconPencil from 'vue-material-design-icons/Pencil.vue'
import { api, errorMessage } from '../api.js'
import { go, store } from '../store.js'
import { fmtDateTime } from '../utils.js'

const ranges = [
	{ days: 30, label: '30 Tage', within: 'in 30 Tagen' },
	{ days: 90, label: '90 Tage', within: 'in 90 Tagen' },
	{ days: 365, label: '1 Jahr', within: 'im letzten Jahr' },
]
const days = ref(90)
const channelOptions = computed(() => store.channels.map(c => ({ id: c.id, label: c.name })))
const channelOption = ref(null)
const data = ref(null)
const loading = ref(false)
const error = ref('')

const rangeLabel = computed(() => ranges.find(r => r.days === days.value)?.within || `in ${days.value} Tagen`)
const trackedLabel = computed(() => data.value?.trackedSince
	? new Date(data.value.trackedSince * 1000).toLocaleDateString('de-DE', { day: 'numeric', month: 'long' })
	: 'heute')

const nf = new Intl.NumberFormat('de-DE')
function num(n) {
	return nf.format(n)
}
function signed(n) {
	return (n > 0 ? '+' : n < 0 ? '−' : '±') + nf.format(Math.abs(n))
}
function deltaClass(n) {
	return n > 0 ? 'stats__kpi-note--up' : n < 0 ? 'stats__kpi-note--down' : 'tp-muted'
}
function fmtDay(iso) {
	const [y, m, d] = iso.split('-').map(Number)
	return new Date(y, m - 1, d).toLocaleDateString('de-DE', { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' })
}
/** Zeichen wie ❤ ohne Varianten-Selektor als farbiges Emoji zeigen */
function emo(e) {
	return /^[\u2600-\u27BF]$/u.test(e) ? e + '\uFE0F' : e
}
function postExists(id) {
	return store.posts.some(p => p.id === id)
}

async function load() {
	const id = channelOption.value?.id
	if (!id) {
		return
	}
	loading.value = true
	error.value = ''
	try {
		data.value = await api.stats(id, days.value)
	} catch (e) {
		error.value = errorMessage(e)
		data.value = null
	} finally {
		loading.value = false
	}
}

watch([channelOption, days], load)

onMounted(() => {
	const first = store.channels[0]
	if (first) {
		channelOption.value = { id: first.id, label: first.name }
	}
})

// ---- Abonnenten-Kurve ----
// Breite folgt dem Platz, damit Beschriftungen in echter Pixelgröße erscheinen
const chartEl = ref(null)
const chartWidth = ref(720)
let observer = null
watch(chartEl, (el) => {
	observer?.disconnect()
	if (el && window.ResizeObserver) {
		observer = new ResizeObserver(([entry]) => {
			chartWidth.value = Math.max(280, Math.round(entry.contentRect.width))
		})
		observer.observe(el)
	}
})
onBeforeUnmount(() => observer?.disconnect())
const W = computed(() => chartWidth.value)
const H = 220
const PAD = { l: 56, r: 12, t: 12, b: 28 }
const hover = ref(null)
const series = computed(() => data.value?.members.series || [])

const yRange = computed(() => {
	const values = series.value.map(p => p.members)
	let min = Math.min(...values)
	let max = Math.max(...values)
	if (min === max) {
		min = Math.max(0, min - 5)
		max += 5
	}
	const step = niceStep((max - min) / 4)
	return { min: Math.floor(min / step) * step, max: Math.ceil(max / step) * step, step }
})

function niceStep(raw) {
	const pow = Math.pow(10, Math.floor(Math.log10(Math.max(raw, 1))))
	const n = raw / pow
	return (n <= 1 ? 1 : n <= 2 ? 2 : n <= 5 ? 5 : 10) * pow
}

const points = computed(() => {
	const n = series.value.length
	const { min, max } = yRange.value
	return series.value.map((p, i) => ({
		x: PAD.l + (n === 1 ? 0 : (i / (n - 1)) * (W.value - PAD.l - PAD.r)),
		y: PAD.t + (1 - (p.members - min) / (max - min || 1)) * (H - PAD.t - PAD.b),
	}))
})
const linePath = computed(() => points.value.map((p, i) => `${i ? 'L' : 'M'}${p.x.toFixed(1)},${p.y.toFixed(1)}`).join(''))
const areaPath = computed(() => {
	if (!points.value.length) {
		return ''
	}
	const base = H - PAD.b
	return `${linePath.value}L${points.value[points.value.length - 1].x.toFixed(1)},${base}L${points.value[0].x.toFixed(1)},${base}Z`
})
const yTicks = computed(() => {
	const { min, max, step } = yRange.value
	const ticks = []
	for (let v = min; v <= max + step / 2; v += step) {
		ticks.push({ value: v, y: PAD.t + (1 - (v - min) / (max - min || 1)) * (H - PAD.t - PAD.b) })
	}
	return ticks
})
const xTicks = computed(() => {
	const n = series.value.length
	if (n < 2) {
		return []
	}
	const idx = [...new Set([0, Math.round((n - 1) / 2), n - 1])]
	return idx.map((i, k) => {
		const [y, m, d] = series.value[i].date.split('-').map(Number)
		return {
			i,
			x: points.value[i].x,
			anchor: k === 0 ? 'start' : k === idx.length - 1 ? 'end' : 'middle',
			label: new Date(y, m - 1, d).toLocaleDateString('de-DE', { day: 'numeric', month: 'short' }),
		}
	})
})

function onMove(event) {
	const svg = event.currentTarget
	const rect = svg.getBoundingClientRect()
	const clientX = event.touches ? event.touches[0].clientX : event.clientX
	const x = ((clientX - rect.left) / rect.width) * W.value
	let best = 0
	points.value.forEach((p, i) => {
		if (Math.abs(p.x - x) < Math.abs(points.value[best].x - x)) {
			best = i
		}
	})
	hover.value = best
}

// ---- Beste Sendezeit ----
const blocks = [0, 1, 2, 3, 4, 5, 6, 7]
const maxAvg = computed(() => Math.max(0, ...(data.value?.heatmap || []).flatMap(r => r.cells.map(c => c.avg || 0))))
function heatLevel(avg) {
	return maxAvg.value > 0 ? 0.12 + 0.88 * ((avg || 0) / maxAvg.value) : 0.12
}
function cellTitle(row, b, cell) {
	const range = `${b * 3}–${b * 3 + 3} Uhr`
	if (!cell.posts) {
		return `${row.label}, ${range}: kein Post`
	}
	return `${row.label}, ${range}: ${cell.posts} ${cell.posts === 1 ? 'Post' : 'Posts'}, Ø ${String(cell.avg).replace('.', ',')} Reaktionen`
}
</script>

<style scoped>
.stats__controls {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-end;
	gap: 12px 16px;
	margin: 0 0 20px;
}
.stats__channel {
	min-width: 240px;
}
.stats__loading {
	display: flex;
	justify-content: center;
	padding: 48px 0;
}
.stats__kpis {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
	gap: 12px;
	margin: 0 0 28px;
}
.stats__kpi {
	display: flex;
	flex-direction: column;
	gap: 2px;
	padding: 14px 18px;
}
.stats__kpi-label {
	font-size: 0.9em;
	color: var(--color-text-maxcontrast);
}
.stats__kpi-value {
	font-size: 1.9em;
	font-weight: 650;
	line-height: 1.2;
}
.stats__kpi-note {
	font-size: 0.88em;
}
.stats__kpi-note--up {
	color: var(--color-success-text, var(--color-success));
}
.stats__kpi-note--down {
	color: var(--color-error-text, var(--color-error));
}
.stats__split {
	display: grid;
	grid-template-columns: minmax(0, 3fr) minmax(0, 2fr);
	gap: 0 20px;
}
.stats__hint {
	margin: 0 0 12px;
	font-size: 0.92em;
	line-height: 1.5;
}
.stats__empty {
	margin: 0;
	line-height: 1.5;
}
.stats__foot {
	margin: 8px 0 0;
	font-size: 0.88em;
	max-width: 80ch;
}

/* Kurve */
.chart {
	position: relative;
}
.chart__svg {
	display: block;
	width: 100%;
	height: auto;
	overflow: visible;
	touch-action: pan-y;
}
.chart__grid line {
	stroke: var(--color-border);
	stroke-width: 1;
}
.chart__axis text {
	fill: var(--color-text-maxcontrast);
	font-size: 12px;
	font-variant-numeric: tabular-nums;
}
.chart__line {
	fill: none;
	stroke: var(--color-primary-element);
	stroke-width: 2;
	stroke-linejoin: round;
	stroke-linecap: round;
}
.chart__area {
	fill: var(--color-primary-element);
	opacity: 0.08;
}
.chart__cross {
	stroke: var(--color-text-maxcontrast);
	stroke-width: 1;
	stroke-dasharray: 3 3;
}
.chart__dot {
	fill: var(--color-primary-element);
	stroke: var(--color-main-background);
	stroke-width: 2;
}
.chart__tip {
	position: absolute;
	top: 0;
	transform: translateX(-50%);
	display: flex;
	flex-direction: column;
	padding: 6px 10px;
	border-radius: var(--border-radius-element, 8px);
	background: var(--color-main-background);
	border: 1px solid var(--color-border);
	box-shadow: 0 2px 8px rgba(0, 0, 0, 0.12);
	font-size: 0.88em;
	white-space: nowrap;
	pointer-events: none;
}
.stats__table {
	margin-top: 10px;
	font-size: 0.92em;
}
.stats__table summary {
	cursor: pointer;
	color: var(--color-text-maxcontrast);
}
.stats__table table {
	margin-top: 8px;
	border-collapse: collapse;
}
.stats__table th,
.stats__table td {
	padding: 3px 16px 3px 0;
	text-align: start;
}

/* Wochentag × Tageszeit */
.heat {
	display: flex;
	flex-direction: column;
	gap: 3px;
}
.heat__row {
	display: grid;
	grid-template-columns: 28px repeat(8, minmax(0, 1fr));
	gap: 3px;
	align-items: center;
}
.heat__row--head {
	font-size: 0.8em;
	color: var(--color-text-maxcontrast);
}
.heat__col {
	text-align: start;
	font-variant-numeric: tabular-nums;
}
.heat__label {
	font-size: 0.85em;
	color: var(--color-text-maxcontrast);
}
.heat__cell {
	display: block;
	height: 26px;
	border-radius: 4px;
	background: color-mix(in srgb, var(--color-primary-element) calc(var(--heat, 0) * 100%), var(--color-background-dark));
}
.heat__cell--empty {
	background: repeating-linear-gradient(135deg, var(--color-background-dark) 0 4px, transparent 4px 7px);
}
.heat__legend {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 6px;
	margin-top: 8px;
	font-size: 0.82em;
}
.heat__legend .heat__cell {
	width: 18px;
	height: 12px;
	border-radius: 3px;
}
.heat__legend .heat__cell--empty {
	margin-left: 10px;
}
.stats__best {
	margin: 14px 0 0;
	padding: 0 0 0 20px;
	display: flex;
	flex-direction: column;
	gap: 4px;
}
.stats__best li {
	display: flex;
	flex-wrap: wrap;
	justify-content: space-between;
	gap: 2px 12px;
}

/* Balken */
.bars {
	list-style: none;
	margin: 0;
	padding: 0;
	display: flex;
	flex-direction: column;
	gap: 8px;
}
.bars__row {
	display: grid;
	grid-template-columns: 28px minmax(0, 1fr) 52px;
	align-items: center;
	gap: 10px;
}
.bars__row--wide {
	grid-template-columns: minmax(80px, 180px) minmax(0, 1fr) 52px;
}
.bars__emoji {
	font-size: 1.2em;
	text-align: center;
}
.bars__name {
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}
.bars__track {
	height: 10px;
	border-radius: 4px;
	background: var(--color-background-dark);
	overflow: hidden;
}
.bars__fill {
	display: block;
	height: 100%;
	min-width: 4px;
	border-radius: 4px;
	background: var(--color-primary-element);
}
.bars__value {
	text-align: end;
}

/* Beste Posts */
.top {
	display: grid;
	grid-template-columns: 32px minmax(0, 1fr) auto auto;
	align-items: center;
	gap: 12px;
	padding: 12px 8px 12px 16px;
}
.top__rank {
	font-size: 1.2em;
	font-weight: 650;
	color: var(--color-text-maxcontrast);
}
.top__title {
	font-weight: 600;
	overflow-wrap: anywhere;
}
.top__excerpt {
	display: -webkit-box;
	-webkit-line-clamp: 2;
	-webkit-box-orient: vertical;
	overflow: hidden;
	font-size: 0.92em;
	margin-top: 2px;
}
.top__meta {
	display: flex;
	flex-wrap: wrap;
	gap: 4px 12px;
	margin-top: 6px;
	font-size: 0.88em;
}
.top__emoji {
	font-variant-numeric: tabular-nums;
}
.top__numbers {
	display: flex;
	flex-direction: column;
	align-items: flex-end;
	gap: 2px;
	font-size: 0.92em;
	white-space: nowrap;
}
@media (max-width: 900px) {
	.stats__split {
		grid-template-columns: minmax(0, 1fr);
	}
}
@media (max-width: 600px) {
	.top {
		grid-template-columns: 24px minmax(0, 1fr) auto;
	}
	.top__numbers {
		grid-column: 2;
		flex-direction: row;
		gap: 12px;
	}
}
</style>
