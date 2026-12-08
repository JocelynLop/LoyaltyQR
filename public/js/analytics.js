/**
 * Gráficas de la página de Analíticas (`/dashboard/analiticas`), con Chart.js
 * (vendorizado en `js/vendor/chart.umd.min.js`). Los datos vienen embebidos por el
 * servidor en `<script type="application/json" id="an-chart-data">` (ver controlador
 * `Business\AnalyticsController`) y aquí solo se leen con `JSON.parse` y se dibujan.
 *
 * Los colores de los ejes/leyendas se toman de las variables `--lq-*` para que combinen
 * con el modo oscuro, y se re-leen cuando el usuario usa el interruptor de tema
 * (`[data-theme-toggle]`, manejado en `app-base.js`) para que las gráficas ya abiertas
 * se actualicen sin recargar la página.
 */
document.addEventListener('DOMContentLoaded', () => {
    const dataEl = document.getElementById('an-chart-data');
    if (!dataEl || typeof Chart === 'undefined') {
        return;
    }

    const data = JSON.parse(dataEl.textContent);

    const cssVar = (name) => getComputedStyle(document.documentElement).getPropertyValue(name).trim();

    const palette = () => ({
        text: cssVar('--lq-text-secondary'),
        grid: cssVar('--lq-border-subtle'),
        brand: cssVar('--lq-brand-color') || '#2563eb',
        success: cssVar('--lq-success-solid') || '#059669',
        info: cssVar('--lq-info-text') || '#1e40af',
        segments: [
            cssVar('--lq-brand-color') || '#2563eb',
            cssVar('--lq-success-solid') || '#059669',
            cssVar('--lq-warning-text') || '#92400e',
            cssVar('--lq-danger-text') || '#b91c1c',
        ],
    });

    Chart.defaults.font.family = getComputedStyle(document.body).fontFamily;

    const charts = [];

    const themedOptions = (extra = {}) => {
        const p = palette();

        return Object.assign({
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { labels: { color: p.text } },
            },
            scales: {
                x: { ticks: { color: p.text }, grid: { color: p.grid } },
                y: { ticks: { color: p.text }, grid: { color: p.grid }, beginAtZero: true },
            },
        }, extra);
    };

    const activityCanvas = document.getElementById('an-activity-chart');
    if (activityCanvas) {
        const p = palette();
        charts.push(new Chart(activityCanvas, {
            type: 'line',
            data: {
                labels: data.labels,
                datasets: [
                    {
                        label: 'Tarjetas nuevas',
                        data: data.newCards,
                        borderColor: p.brand,
                        backgroundColor: p.brand,
                        tension: 0.3,
                    },
                    {
                        label: 'Sellos otorgados',
                        data: data.stamps,
                        borderColor: p.success,
                        backgroundColor: p.success,
                        tension: 0.3,
                    },
                    {
                        label: 'Premios canjeados',
                        data: data.redeems,
                        borderColor: p.info,
                        backgroundColor: p.info,
                        tension: 0.3,
                    },
                ],
            },
            options: themedOptions(),
        }));
    }

    const programsCanvas = document.getElementById('an-programs-chart');
    if (programsCanvas) {
        const p = palette();
        charts.push(new Chart(programsCanvas, {
            type: 'bar',
            data: {
                labels: data.programLabels,
                datasets: [{
                    label: 'Tarjetas emitidas',
                    data: data.programCounts,
                    backgroundColor: p.brand,
                }],
            },
            options: themedOptions({ plugins: { legend: { display: false } } }),
        }));
    }

    const sexCanvas = document.getElementById('an-sex-chart');
    if (sexCanvas) {
        const p = palette();
        charts.push(new Chart(sexCanvas, {
            type: 'doughnut',
            data: {
                labels: data.sexLabels,
                datasets: [{ data: data.sexCounts, backgroundColor: p.segments }],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { labels: { color: p.text }, position: 'bottom' } },
            },
        }));
    }

    const birthdateCanvas = document.getElementById('an-birthdate-chart');
    if (birthdateCanvas) {
        const p = palette();
        charts.push(new Chart(birthdateCanvas, {
            type: 'bar',
            data: {
                labels: data.monthLabels,
                datasets: [{
                    label: 'Clientes',
                    data: data.monthCounts,
                    backgroundColor: p.brand,
                }],
            },
            options: themedOptions({ plugins: { legend: { display: false } } }),
        }));
    }

    // Reacciona al interruptor de modo oscuro: Chart.js no relee variables CSS por sí
    // solo, así que reconstruimos los colores de cada gráfica ya dibujada.
    document.querySelectorAll('[data-theme-toggle]').forEach((input) => {
        input.addEventListener('change', () => {
            setTimeout(() => {
                const p = palette();
                charts.forEach((chart) => {
                    const scales = chart.options.scales;
                    if (scales) {
                        if (scales.x) {
                            scales.x.ticks.color = p.text;
                            scales.x.grid.color = p.grid;
                        }
                        if (scales.y) {
                            scales.y.ticks.color = p.text;
                            scales.y.grid.color = p.grid;
                        }
                    }
                    if (chart.options.plugins && chart.options.plugins.legend) {
                        chart.options.plugins.legend.labels.color = p.text;
                    }
                    chart.update();
                });
            }, 0);
        });
    });
});
