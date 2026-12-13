export default function dashboardNavigation() {
    let root;
    let request;
    let retryUrl;

    return {
        pending: '',
        error: false,

        init() {
            root = this.$el;
        },

        follow(event) {
            const link = event.target.closest('a[data-dashboard-link]');
            if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey
                || event.ctrlKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            this.load(link.href, link.dataset.dashboardLabel);
        },

        async load(url, label, push = true) {
            request?.abort();
            const current = new AbortController();
            request = current;
            retryUrl = url;
            this.pending = label ? `Memuat ${label}…` : 'Memuat dashboard…';
            this.error = false;
            root.querySelector('[data-dashboard-view]')?.setAttribute('aria-busy', 'true');

            try {
                const response = await fetch(url, {
                    signal: current.signal,
                    cache: 'no-store',
                    headers: { 'X-Dashboard-Fragment': '1' },
                });
                if (request !== current || current.signal.aborted) return;
                if (response.redirected && new URL(response.url).origin === location.origin) {
                    location.assign(response.url);
                    return;
                }
                if (!response.ok || response.headers.get('X-Dashboard-Fragment') !== '1') throw new Error();
                const parsed = new DOMParser().parseFromString(await response.text(), 'text/html');
                if (request !== current || current.signal.aborted) return;
                const incoming = parsed.querySelector('[data-dashboard-view]');
                const previous = root.querySelector('[data-dashboard-view]');
                if (!incoming || !previous) throw new Error();
                const workspace = document.importNode(incoming, true);
                const keepFocus = root.contains(document.activeElement) || document.activeElement === document.body;
                window.Alpine.mutateDom(() => {
                    window.Alpine.destroyTree(previous);
                    previous.replaceWith(workspace);
                    window.Alpine.initTree(workspace);
                });
                window.dispatchEvent(new CustomEvent('dashboard-report-scope', {
                    detail: { scope: workspace.dataset.dashboardReportScope || '' },
                }));
                if (push && location.href !== url) history.pushState(null, '', url);
                if (keepFocus) {
                    const focusTarget = workspace.querySelector(`[data-dashboard-link][aria-current="true"][href="${CSS.escape(url)}"]`)
                        || workspace.querySelector('[data-dashboard-heading]');
                    focusTarget?.focus({ preventScroll: true });
                }
            } catch {
                if (request === current && !current.signal.aborted) this.error = true;
            } finally {
                if (request === current) {
                    request = null;
                    this.pending = '';
                    root.querySelector('[data-dashboard-view]')?.removeAttribute('aria-busy');
                }
            }
        },

        retry() {
            if (retryUrl) this.load(retryUrl);
        },

        restore() {
            if (location.pathname === root.dataset.dashboardPath) this.load(location.href, '', false);
        },

        destroy() {
            request?.abort();
            request = null;
        },
    };
}
