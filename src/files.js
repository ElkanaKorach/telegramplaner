/**
 * „Als Telegram-Post planen“ im Kontextmenü der Dateien-App.
 * Nextcloud 29–31 lesen Dateiaktionen aus window._nc_fileactions (@nextcloud/files 3),
 * neuere Versionen aus dem Registry von @nextcloud/files 4. Die Aktion wird in beiden angemeldet.
 */
import { registerFileAction } from '@nextcloud/files'
import { generateUrl } from '@nextcloud/router'

const ID = 'telegramplaner-plan'
const ICON = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path d="M2,21L23,12L2,3V10L17,12L2,14V21Z" /></svg>'
const MIMES = /^(image|video|audio)\/|^application\/pdf$/

function nodesOf(arg) {
	if (Array.isArray(arg)) {
		return arg
	}
	if (arg && Array.isArray(arg.nodes)) {
		return arg.nodes
	}
	return arg ? [arg] : []
}

function enabled(arg) {
	const nodes = nodesOf(arg)
	return nodes.length === 1 && nodes[0].type === 'file' && MIMES.test(nodes[0].mime || '')
}

function open(arg) {
	const node = nodesOf(arg)[0]
	if (!node) {
		return Promise.resolve(null)
	}
	const params = new URLSearchParams({ file: node.path, fileId: String(node.fileid ?? '') })
	window.location.href = generateUrl('/apps/telegramplaner/post/new') + '?' + params.toString()
	return Promise.resolve(null)
}

const action = {
	id: ID,
	displayName: () => 'Als Telegram-Post planen',
	iconSvgInline: () => ICON,
	enabled,
	exec: open,
	order: 60,
}

try {
	registerFileAction(action)
} catch (e) {
	// ältere Dateien-App: nur die Liste unten
}

window._nc_fileactions = window._nc_fileactions || []
if (!window._nc_fileactions.find(a => a.id === ID)) {
	window._nc_fileactions.push(action)
}
