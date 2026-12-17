/**
 * Kompatibilität mit Nextcloud 29–31.
 *
 * @nextcloud/vue 9 erwartet den Initial-State „core/apps“ als Liste (ab Nextcloud 32).
 * Ältere Versionen liefern ein Objekt mit der App-ID als Schlüssel. Dieser Wrapper
 * gibt der Bibliothek in diesem einen Fall eine Liste zurück, ohne den Zustand der
 * Seite selbst zu verändern.
 */
import { loadState as originalLoadState } from '../../node_modules/@nextcloud/initial-state/dist/index.js'

export function loadState(app, key, fallback) {
	const value = originalLoadState(app, key, fallback)
	if (app === 'core' && key === 'apps' && value !== null && typeof value === 'object' && !Array.isArray(value)) {
		return Object.values(value)
	}
	return value
}
