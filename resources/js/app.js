import '../css/app.css'
import { createInertiaApp } from '@inertiajs/vue3'
import { createApp, h } from 'vue'
import Layout from './Components/Layout.vue'

const pages = import.meta.glob('./Pages/*.vue', { eager: true })
const outside = ['Login', 'Register', 'Setup', 'Connect', 'Recover']

createInertiaApp({
  title: title => (title ? `${title} · nomeat` : 'nomeat'),
  resolve: name => {
    const page = pages[`./Pages/${name}.vue`]
    if (!outside.includes(name)) page.default.layout ??= Layout
    return page
  },
  setup: ({ el, App, props, plugin }) => createApp({ render: () => h(App, props) }).use(plugin).mount(el),
  progress: { color: '#16a34a' },
})
