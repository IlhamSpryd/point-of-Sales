let echartsCore = null;
let echartsLoadPromise = null;

/**
 * Dynamic loader untuk Apache ECharts core dan modul chart.
 * Memastikan halaman tanpa visualisasi ECharts tidak menanggung overhead bundle synchronous.
 */
export async function loadEcharts() {
    if (echartsCore) {
        return echartsCore;
    }
    if (!echartsLoadPromise) {
        echartsLoadPromise = Promise.all([
            import('echarts/core'),
            import('echarts/lib/component/aria/install.js'),
            import('echarts/lib/chart/line/install.js'),
            import('echarts/lib/chart/bar/install.js'),
            import('echarts/lib/chart/heatmap/install.js'),
            import('echarts/lib/component/tooltip/install.js'),
            import('echarts/lib/component/grid/install.js'),
            import('echarts/lib/component/legend/install.js'),
            import('echarts/lib/component/visualMap/installVisualMapContinuous.js'),
            import('echarts/lib/renderer/installCanvasRenderer.js'),
        ]).then(([core, aria, line, bar, heatmap, tooltip, grid, legend, visualMap, canvas]) => {
            core.use([
                aria.install,
                line.install,
                bar.install,
                heatmap.install,
                tooltip.install,
                grid.install,
                legend.install,
                visualMap.install,
                canvas.install,
            ]);
            echartsCore = core;
            return echartsCore;
        }).catch(error => {
            echartsLoadPromise = null;
            throw error;
        });
    }
    return echartsLoadPromise;
}
