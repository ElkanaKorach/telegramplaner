/**
 * Nextcloud 29 kennt einige Design-Variablen noch nicht, die @nextcloud/vue 9 voraussetzt
 * (Rundungen, Abstände von Schaltflächen und Eingabefeldern). Nur dort werden sie ergänzt;
 * neuere Server behalten ihre eigenen Werte.
 */
import './legacy.css'

export function applyLegacyCompat() {
	const version = window.OC?.config?.version ?? ''
	const major = parseInt(String(version).split('.')[0], 10)
	if (Number.isFinite(major) && major < 30) {
		document.body.classList.add('tp-legacy')
	}
}
