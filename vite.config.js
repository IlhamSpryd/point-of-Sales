import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js'],
            refresh: true,
        }),
        tailwindcss(),
    ],
    build: {
        rollupOptions: {
            output: {
                manualChunks(id) {
                    if (id.includes('echarts/core')) {
                        return 'vendor-echarts-a-core';
                    }
                    if (id.includes('echarts/lib/chart/')) {
                        return 'vendor-echarts-b-charts';
                    }
                    if (id.includes('echarts/lib/component/')) {
                        return 'vendor-echarts-c-components';
                    }
                    if (id.includes('echarts/lib/renderer/')) {
                        return 'vendor-echarts-d-renderer';
                    }
                    if (id.includes('echarts')) {
                        return 'vendor-echarts-e-other';
                    }
                    if (id.includes('gsap')) {
                        return 'vendor-gsap';
                    }
                },
            },
        },
    },
});
