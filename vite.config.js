import { fileURLToPath } from 'node:url'
import { createAppConfig } from '@nextcloud/vite-config'

export default createAppConfig({
	main: 'src/main.js',
	admin: 'src/admin.js',
	files: 'src/files.js',
}, {
	inlineCSS: { relativeCSSInjection: true },
	extractLicenseInformation: false,
	config: {
		build: {
			rollupOptions: {
				output: {
					// Alle Bibliotheken in einen gemeinsamen Chunk. Sonst importiert ein nachgeladener
					// Chunk (z. B. die Dateiauswahl) aus dem Einstiegspunkt; ältere Nextcloud-Versionen
					// laden diesen dann ohne Versionsparameter ein zweites Mal und die App startet doppelt.
					manualChunks: (id) => (id.includes('/node_modules/') || id.includes('/src/compat/')) ? 'vendor' : undefined,
				},
			},
		},
		resolve: {
			alias: [
				// Nextcloud 29–31: siehe src/compat/initial-state.js
				{ find: /^@nextcloud\/initial-state$/, replacement: fileURLToPath(new URL('./src/compat/initial-state.js', import.meta.url)) },
			],
		},
	},
})
