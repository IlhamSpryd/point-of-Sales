import focus from '@alpinejs/focus';
import Swal from './vendor/swal-bridge';
import commandPalette from './components/commandPalette';
import dashboardEcharts from './components/dashboardEcharts';
import { erpMotion, initErpMotion, registerGsapAlpineDirectives } from './motion/erp-motion';
import { initSidebarPersistence } from './navigation/sidebar-persistence';
import dashboardNavigation from './navigation/dashboard-navigation';

/**
 * Dynamic proxy component for the accessible SVG analytics kit (dashboardCharts).
 * Asynchronously loads ./components/dashboardCharts only on pages mounting dashboardChart().
 */
function dashboardChart(config = {}) {
    let instance = null;
    let destroyed = false;

    return {
        type: config.type || 'line',
        chartData: config.data || {},
        options: {
            currency: false,
            percentage: false,
            height: config.options?.height || (config.type === 'sparkline' ? 40 : (config.type === 'stacked-bar' ? 220 : 240)),
            interactive: config.options?.interactive !== false && config.type !== 'sparkline',
            ariaLabel: config.options?.ariaLabel || '',
            onDrillDown: config.options?.onDrillDown || null,
            ...(config.options || {}),
        },
        width: 600,
        height: config.options?.height || (config.type === 'sparkline' ? 40 : (config.type === 'stacked-bar' ? 220 : 240)),
        activeIndex: null,
        tooltipVisible: false,
        tooltipX: 0,
        tooltipY: 0,
        announcement: '',
        svgEl: null,
        tipEl: null,
        srEl: null,

        init() {
            import('./components/dashboardCharts')
                .then(({ default: factory }) => {
                    if (destroyed) return;
                    instance = factory.call(this, config);
                    Object.assign(this, instance);
                    if (typeof instance.init === 'function') {
                        instance.init.call(this);
                    }
                })
                .catch((err) => {
                    console.error('[dashboardChart] Dynamic component import failed:', err);
                });
        },

        destroy() {
            destroyed = true;
            if (instance && typeof instance.destroy === 'function') {
                instance.destroy.call(this);
                instance = null;
            }
        },
    };
}

let echoLoadPromise = null;

/**
 * Lazy-loads Laravel Echo and pusher-js only for real-time workspaces (e.g., KDS).
 */
function loadEcho() {
    if (typeof window === 'undefined') {
        return Promise.resolve(null);
    }
    if (window.Echo) {
        return Promise.resolve(window.Echo);
    }
    if (!echoLoadPromise) {
        echoLoadPromise = import('./echo')
            .then((mod) => mod?.default ?? window.Echo ?? null)
            .catch((err) => {
                echoLoadPromise = null;
                console.error('[Echo] Dynamic import failed:', err);
                return null;
            });
    }
    return echoLoadPromise;
}

function mountEchoIfNeeded() {
    if (typeof document !== 'undefined' && document.querySelector('[data-echo-required]')) {
        void loadEcho();
    }
}

/**
 * Dynamic proxy component for erpChart.
 * Only loads ./components/erpChart (and Apache ECharts) asynchronously when an
 * x-data="erpChart(...)" component is mounted.
 */
function erpChart(...args) {
    let instance = null;
    let destroyed = false;

    return {
        chartOptions: args[0]?.options || {},
        loading: true,
        chartError: false,

        init() {
            this.loading = true;
            this.chartError = false;
            import('./components/erpChart')
                .then(({ default: factory }) => {
                    if (destroyed) return;
                    instance = factory(...args);
                    Object.assign(this, instance);
                    if (typeof instance.init === 'function') {
                        instance.init.call(this);
                    }
                })
                .catch((err) => {
                    if (destroyed) return;
                    this.loading = false;
                    this.chartError = true;
                    console.error('[erpChart] Dynamic component import failed:', err);
                });
        },

        retryChart() {
            this.init();
        },

        destroy() {
            destroyed = true;
            if (instance && typeof instance.destroy === 'function') {
                instance.destroy.call(this);
                instance = null;
            }
        },
    };
}

/**
 * Canonical Apeiron Design System Theme Controller (Directive 2)
 * Zero-FOUC, persistent across Livewire wire:navigate, synchronized with cookie & localStorage.
 */
const ApeironTheme = {
    getTheme() {
        const saved = localStorage.getItem('apeiron-theme');
        if (saved === 'dark' || saved === 'light') return saved;
        return window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
    },
    isDark() {
        return this.getTheme() === 'dark';
    },
    setTheme(theme) {
        const isDark = theme === 'dark';
        document.documentElement.classList.toggle('dark', isDark);
        document.documentElement.style.colorScheme = isDark ? 'dark' : 'light';
        try {
            localStorage.setItem('apeiron-theme', isDark ? 'dark' : 'light');
            localStorage.removeItem('theme');
            localStorage.removeItem('color-theme');
            document.cookie = 'apeiron_theme=' + (isDark ? 'dark' : 'light') + '; path=/; max-age=31536000; SameSite=Lax';
        } catch (_) {}
        window.dispatchEvent(new CustomEvent('apeiron:theme-changed', { detail: { theme: isDark ? 'dark' : 'light', isDark } }));
        window.dispatchEvent(new CustomEvent('theme-changed', { detail: { theme: isDark ? 'dark' : 'light', isDark } }));
    },
    toggle() {
        this.setTheme(this.isDark() ? 'light' : 'dark');
    },
    sync() {
        const isDark = this.isDark();
        document.documentElement.classList.toggle('dark', isDark);
        document.documentElement.style.colorScheme = isDark ? 'dark' : 'light';
    }
};

if (typeof window !== 'undefined') {
    window.Swal = Swal;
    window.erpMotion = erpMotion;
    window.ApeironMotion = erpMotion;
    window.ApeironTheme = ApeironTheme;
    window.erpChart = erpChart;
    window.dashboardEcharts = dashboardEcharts;
    window.apeironCommandPalette = commandPalette;
    window.dashboardChart = dashboardChart;
    window.loadEcho = loadEcho;
    window.loadGsap = erpMotion.loadGsap;
    // window.gsap = gsap dynamically provided by loadGsap

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', mountEchoIfNeeded, { once: true });
    } else {
        mountEchoIfNeeded();
    }

    document.addEventListener('livewire:navigating', () => window.ApeironTheme.sync());
    document.addEventListener('livewire:navigate', () => window.ApeironTheme.sync());
    document.addEventListener('livewire:navigated', () => {
        window.ApeironTheme.sync();
        mountEchoIfNeeded();
    });
    window.addEventListener('storage', (e) => {
        if (e.key === 'apeiron-theme') window.ApeironTheme.sync();
    });
}

initErpMotion();
initSidebarPersistence();

document.addEventListener('alpine:init', () => {
    if (window.Alpine) {
        try {
            window.Alpine.plugin(focus);
        } catch (_) {
            // Plugin already registered
        }
        window.Alpine.data('erpChart', erpChart);
        window.Alpine.data('dashboardEcharts', dashboardEcharts);
        window.Alpine.data('dashboardChart', dashboardChart);
        window.Alpine.data('dashboardNavigation', dashboardNavigation);
        window.Alpine.data('apeironCommandPalette', commandPalette);
        registerGsapAlpineDirectives(window.Alpine);
    }
});
