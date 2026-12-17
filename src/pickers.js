import { getFilePickerBuilder } from '@nextcloud/dialogs'

/**
 * Ordner aus den eigenen Dateien wählen.
 *
 * @param {string} title Überschrift des Dialogs
 * @return {Promise<string|null>} Pfad wie „/Telegram/Bilder“ oder null bei Abbruch
 */
export async function pickFolder(title) {
	let chosen = null
	const picker = getFilePickerBuilder(title)
		.setMultiSelect(false)
		.allowDirectories(true)
		.setMimeTypeFilter(['httpd/unix-directory'])
		.addButton({
			label: 'Diesen Ordner wählen',
			variant: 'primary',
			callback: (nodes) => {
				const node = nodes[0]
				if (node) {
					chosen = node.path || '/'
				}
			},
		})
		.build()
	try {
		await picker.pick()
	} catch {
		// abgebrochen
	}
	return chosen
}

/**
 * Textdatei (TXT, CSV) aus den eigenen Dateien wählen.
 *
 * @param {string} title Überschrift des Dialogs
 * @return {Promise<string|null>} Pfad oder null bei Abbruch
 */
export async function pickTextFile(title) {
	let chosen = null
	const picker = getFilePickerBuilder(title)
		.setMultiSelect(false)
		.allowDirectories(false)
		.setMimeTypeFilter(['text/plain', 'text/csv', 'text/markdown', 'text/tab-separated-values'])
		.addButton({
			label: 'Importieren',
			variant: 'primary',
			callback: (nodes) => {
				if (nodes[0]) {
					chosen = nodes[0].path
				}
			},
		})
		.build()
	try {
		await picker.pick()
	} catch {
		// abgebrochen
	}
	return chosen
}
