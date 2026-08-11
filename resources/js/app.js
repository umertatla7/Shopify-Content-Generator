import './bootstrap';
import '../css/app.css';

import { createInertiaApp, http } from '@inertiajs/vue3';
import { createApp, h } from 'vue';

http.onRequest(async (config) => {
    const token = await window.getShopifySessionToken?.();

    if (token) {
        config.headers = {
            ...(config.headers || {}),
            Authorization: `Bearer ${token}`,
        };
    }

    return config;
});

const pages = import.meta.glob('./Pages/**/*.vue');

createInertiaApp({
    title: (title) => (title ? `${title} - GrowShopHigh` : 'GrowShopHigh'),
    resolve: (name) => {
        const loadPage = pages[`./Pages/${name}.vue`];

        if (!loadPage) {
            throw new Error(`Unknown Inertia page: ${name}`);
        }

        return loadPage();
    },
    setup({ el, App, props, plugin }) {
        createApp({ render: () => h(App, props) })
            .use(plugin)
            .mount(el);
    },
    progress: {
        color: '#0f766e',
    },
});
