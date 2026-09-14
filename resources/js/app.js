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

let accessibleControlId = 0;

const applyAccessibilityDefaults = (root = document) => {
    root.querySelectorAll?.('label:not([for])').forEach((label) => {
        if (label.querySelector('input, select, textarea')) return;

        const control = label.parentElement?.querySelector('input, select, textarea');
        if (!control) return;

        if (!control.id) {
            accessibleControlId += 1;
            control.id = `gsh-control-${accessibleControlId}`;
        }

        label.htmlFor = control.id;
    });

    root.querySelectorAll?.('button[title]:not([aria-label])').forEach((button) => {
        if (!button.textContent.trim()) button.setAttribute('aria-label', button.title);
    });
};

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

        applyAccessibilityDefaults(el);
        new MutationObserver((mutations) => {
            mutations.forEach((mutation) => mutation.addedNodes.forEach((node) => {
                if (node.nodeType === Node.ELEMENT_NODE) applyAccessibilityDefaults(node);
            }));
        }).observe(el, { childList: true, subtree: true });
    },
    progress: {
        color: '#0f766e',
    },
});
