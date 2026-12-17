import { createApp } from 'vue'
import { applyLegacyCompat } from './compat/legacy.js'
import App from './App.vue'

applyLegacyCompat()
const app = createApp(App)
app.mount('#content')
