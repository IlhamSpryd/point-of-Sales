import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig(({ command }) => ({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js'],
            refresh: true,
        }),
        tailwindcss(),
    ],
    publicDir: command === 'build' ? 'public' : false,
    experimental: {
        renderBuiltUrl(filename, { type }) {
            if (type === 'public') {
                return `/${filename}`;
            }
        },
    },
    build: {
        copyPublicDir: false,
        chunkSizeWarningLimit: 650,
        rollupOptions: {
            output: {
                manualChunks(id) {
                    if (id.includes('/node_modules/echarts/') || id.includes('/node_modules/zrender/')) {
                        return 'vendor-echarts';
                    }
                    if (id.includes('/node_modules/gsap/')) {
                        return 'vendor-gsap';
                    }
                },
            },
        },
    },
}));
