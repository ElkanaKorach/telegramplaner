import { createApp } from 'vue'
import { applyLegacyCompat } from './compat/legacy.js'
import AdminSettings from './views/AdminSettings.vue'

applyLegacyCompat()
createApp(AdminSettings).mount('#telegramplaner-admin')
