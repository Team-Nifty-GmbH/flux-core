import { Chart, registerables } from 'chart.js';
import 'chartjs-adapter-date-fns';
import { TreemapController, TreemapElement } from 'chartjs-chart-treemap';

const CIRCLE_TYPES = ['donut', 'pie', 'polarArea'];

const probe = document
    .createElement('canvas')
    .getContext('2d', { willReadFrequently: true });

function rgba(color, alpha = 1) {
    probe.clearRect(0, 0, 1, 1);
    probe.fillStyle = '#000';
    probe.fillStyle = color;
    probe.fillRect(0, 0, 1, 1);
    const [r, g, b, a] = probe.getImageData(0, 0, 1, 1).data;

    return `rgba(${r}, ${g}, ${b}, ${((a / 255) * alpha).toFixed(3)})`;
}

function cssVar(name, fallback) {
    return (
        getComputedStyle(document.documentElement)
            .getPropertyValue(name)
            .trim() || fallback
    );
}

function background(el) {
    for (
        let node = el;
        node && node !== document.documentElement;
        node = node.parentElement
    ) {
        const color = getComputedStyle(node).backgroundColor;

        if (color && !color.endsWith(', 0)') && color !== 'transparent') {
            return color;
        }
    }

    return null;
}

function theme(el) {
    const dark = document.body.classList.contains('dark');
    const pick = (lightVar, lightHex, darkVar, darkHex) =>
        dark ? cssVar(darkVar, darkHex) : cssVar(lightVar, lightHex);

    return {
        text: pick(
            '--color-gray-500',
            '#6b7280',
            '--color-gray-400',
            '#9ca3af',
        ),
        strong: pick(
            '--color-gray-700',
            '#374151',
            '--color-gray-200',
            '#e5e7eb',
        ),
        grid: rgba(
            pick('--color-gray-200', '#e5e7eb', '--color-dark-500', '#3f4554'),
            dark ? 0.6 : 1,
        ),
        track: pick(
            '--color-gray-100',
            '#f3f4f6',
            '--color-dark-600',
            '#2d3340',
        ),
        surface:
            background(el) ??
            pick('--color-white', '#ffffff', '--color-dark-700', '#252a35'),
        tooltip: pick(
            '--color-white',
            '#ffffff',
            '--color-dark-800',
            '#1c2029',
        ),
        tooltipBorder: pick(
            '--color-gray-200',
            '#e5e7eb',
            '--color-dark-600',
            '#2d3340',
        ),
        font: getComputedStyle(document.body).fontFamily,
    };
}

function asArray(value) {
    if (value === undefined || value === null) {
        return [];
    }

    return Array.isArray(value) ? value : [value];
}

function num(value, fallback) {
    const parsed = parseFloat(value);

    return isNaN(parsed) ? fallback : parsed;
}

function sum(values) {
    return values.reduce((a, b) => a + num(b, 0), 0);
}

function pointValue(point) {
    if (Array.isArray(point)) {
        return num(point[1], null);
    }

    if (point !== null && typeof point === 'object') {
        return Array.isArray(point.y)
            ? num(point.y[1], 0) - num(point.y[0], 0)
            : num(point.y, null);
    }

    return num(point, null);
}

function call(fn, fallback, ...args) {
    if (typeof fn !== 'function') {
        return fallback;
    }

    try {
        return fn(...args);
    } catch (e) {
        return fallback;
    }
}

function drawText(ctx, text, x, y, font, color, background = null) {
    ctx.save();
    ctx.font = font;
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';

    if (background) {
        const width = ctx.measureText(text).width + 8;
        ctx.fillStyle = background;
        ctx.fillRect(x - width / 2, y - 9, width, 18);
    }

    ctx.fillStyle = color;
    ctx.fillText(text, x, y);
    ctx.restore();
}

function textWidth(ctx, text, font) {
    ctx.save();
    ctx.font = font;
    const width = ctx.measureText(text).width;
    ctx.restore();

    return width;
}

const dataLabelsPlugin = {
    id: 'apexDataLabels',
    afterDatasetsDraw(chart, args, options) {
        if (!options.enabled) {
            return;
        }

        const { ctx } = chart;
        const font = `600 ${options.fontSize}px ${chart.options.font.family}`;
        const horizontal = chart.options.indexAxis === 'y';

        chart.data.datasets.forEach((dataset, datasetIndex) => {
            const meta = chart.getDatasetMeta(datasetIndex);

            if (meta.hidden || meta.type === 'treemap') {
                return;
            }

            meta.data.forEach((element, index) => {
                const text = options.format(datasetIndex, index);

                if (text === null || text === undefined || text === '') {
                    return;
                }

                const label = String(text);
                const width = textWidth(ctx, label, font);
                const { x, y } = element.getCenterPoint();

                if (meta.type === 'line') {
                    drawText(
                        ctx,
                        label,
                        element.x,
                        element.y - 12,
                        font,
                        options.outsideColor,
                    );

                    return;
                }

                if (element.width === undefined) {
                    drawText(ctx, label, x, y, font, options.color);

                    return;
                }

                const fits = horizontal
                    ? Math.abs(element.width) >= width + 8 &&
                      Math.abs(element.height) >= 14
                    : Math.abs(element.height) >= 18 &&
                      Math.abs(element.width) >= width + 4;
                const outside =
                    options.position === 'top' || (!fits && options.outside);

                if (outside) {
                    const offset = options.offsetY || 0;
                    drawText(
                        ctx,
                        label,
                        horizontal ? element.x + width / 2 + 8 : element.x,
                        horizontal ? element.y : element.y - 10 + offset,
                        font,
                        options.outsideColor,
                    );
                } else if (fits) {
                    drawText(ctx, label, x, y, font, options.color);
                }
            });
        });
    },
};

const centerLabelPlugin = {
    id: 'apexCenterLabel',
    afterDraw(chart, args, options) {
        if (!options.enabled) {
            return;
        }

        const arc = chart.getDatasetMeta(0).data[0];

        if (!arc) {
            return;
        }

        const [label, value] = options.content(chart.getActiveElements()[0]);
        const family = chart.options.font.family;
        const valueText = String(value ?? '');
        const hole = chart.getDatasetMeta(chart.data.datasets.length - 1)
            .data[0].innerRadius;
        const fit =
            (hole * 1.6) /
            textWidth(
                chart.ctx,
                valueText,
                `700 ${options.valueSize}px ${family}`,
            );
        const valueSize = Math.max(
            10,
            Math.floor(options.valueSize * Math.min(1, fit)),
        );

        drawText(
            chart.ctx,
            String(label ?? ''),
            arc.x,
            arc.y - 12,
            `500 13px ${family}`,
            options.labelColor,
        );
        drawText(
            chart.ctx,
            valueText,
            arc.x,
            arc.y + 11,
            `700 ${valueSize}px ${family}`,
            options.valueColor,
        );
    },
};

const noDataPlugin = {
    id: 'apexNoData',
    afterDraw(chart, args, options) {
        const hasData = chart.data.datasets.some(
            (dataset) => dataset.data?.length,
        );

        if (!options.text || hasData) {
            return;
        }

        const { left, right, top, bottom } = chart.chartArea;

        drawText(
            chart.ctx,
            options.text,
            (left + right) / 2,
            (top + bottom) / 2,
            `14px ${chart.options.font.family}`,
            options.color,
        );
    },
};

function position(scale, value) {
    if (scale.type === 'category' && typeof value === 'string') {
        return scale.getPixelForValue(scale.getLabels().indexOf(value));
    }

    return scale.getPixelForValue(scale.parse(value));
}

function relative(value, size) {
    if (typeof value === 'string' && value.trim().endsWith('%')) {
        return (num(value, 0) / 100) * size;
    }

    return num(value, 0);
}

const annotationsPlugin = {
    id: 'apexAnnotations',
    beforeDatasetsDraw(chart, args, options) {
        const { ctx, chartArea: area, scales } = chart;
        const horizontal = chart.options.indexAxis === 'y';
        const xScale = horizontal ? scales.y : scales.x;
        const yScale = horizontal ? scales.x : scales.y;
        const font = `500 11px ${chart.options.font.family}`;

        if (!xScale || !yScale) {
            return;
        }

        ctx.save();
        ctx.beginPath();
        ctx.rect(area.left, area.top, area.width, area.height);
        ctx.clip();

        asArray(options.xaxis).forEach((annotation) => {
            const from = position(xScale, annotation.x);
            const to =
                annotation.x2 !== undefined
                    ? position(xScale, annotation.x2)
                    : null;

            if (isNaN(from)) {
                return;
            }

            if (to !== null && !isNaN(to)) {
                ctx.fillStyle = rgba(
                    annotation.fillColor || '#c2c2c2',
                    num(annotation.opacity, 0.3),
                );
                horizontal
                    ? ctx.fillRect(
                          area.left,
                          Math.min(from, to),
                          area.width,
                          Math.abs(to - from),
                      )
                    : ctx.fillRect(
                          Math.min(from, to),
                          area.top,
                          Math.abs(to - from),
                          area.height,
                      );
            } else {
                ctx.strokeStyle = annotation.borderColor || options.line;
                ctx.setLineDash(annotation.strokeDashArray === 0 ? [] : [4, 4]);
                ctx.beginPath();
                horizontal
                    ? (ctx.moveTo(area.left, from),
                      ctx.lineTo(area.right, from))
                    : (ctx.moveTo(from, area.top),
                      ctx.lineTo(from, area.bottom));
                ctx.stroke();
            }

            if (annotation.label?.text) {
                const x = horizontal
                    ? area.right - 40
                    : to !== null
                      ? (from + to) / 2
                      : from;
                drawText(
                    ctx,
                    annotation.label.text,
                    x,
                    horizontal ? from - 8 : area.top + 10,
                    font,
                    options.text,
                );
            }
        });

        asArray(options.yaxis).forEach((annotation) => {
            const from = position(yScale, annotation.y);
            const to =
                annotation.y2 !== undefined
                    ? position(yScale, annotation.y2)
                    : null;

            if (isNaN(from)) {
                return;
            }

            if (to !== null && !isNaN(to)) {
                ctx.fillStyle = rgba(
                    annotation.fillColor || '#c2c2c2',
                    num(annotation.opacity, 0.3),
                );
                ctx.fillRect(
                    area.left,
                    Math.min(from, to),
                    area.width,
                    Math.abs(to - from),
                );
            } else {
                ctx.strokeStyle = annotation.borderColor || options.line;
                ctx.setLineDash(annotation.strokeDashArray === 0 ? [] : [4, 4]);
                ctx.beginPath();
                ctx.moveTo(area.left, from);
                ctx.lineTo(area.right, from);
                ctx.stroke();
            }

            if (annotation.label?.text) {
                drawText(
                    ctx,
                    annotation.label.text,
                    area.right - 40,
                    from - 9,
                    font,
                    options.text,
                );
            }
        });

        ctx.restore();
    },
    afterDatasetsDraw(chart, args, options) {
        const { ctx, chartArea: area, scales } = chart;
        const font = `600 12px ${chart.options.font.family}`;

        asArray(options.points).forEach((point) => {
            if (
                point.x === null ||
                point.x === undefined ||
                !scales.x ||
                !scales.y
            ) {
                return;
            }

            const x = position(scales.x, point.x);
            const y = position(scales.y, point.y);

            if (isNaN(x) || isNaN(y)) {
                return;
            }

            const size = num(point.marker?.size, 4);
            if (size > 0) {
                ctx.save();
                ctx.beginPath();
                ctx.arc(x, y, size, 0, Math.PI * 2);
                ctx.fillStyle = point.marker?.fillColor || options.line;
                ctx.strokeStyle = point.marker?.strokeColor || '#fff';
                ctx.lineWidth = 2;
                ctx.fill();
                ctx.stroke();
                ctx.restore();
            }

            if (point.label?.text) {
                drawText(
                    ctx,
                    point.label.text,
                    x + num(point.label.offsetX, 0),
                    y - 16 + num(point.label.offsetY, 0),
                    font,
                    point.label.style?.color || options.text,
                    point.label.style?.background || null,
                );
            }
        });

        asArray(options.texts).forEach((text) => {
            drawText(
                ctx,
                text.text ?? '',
                relative(text.x, chart.width),
                relative(text.y, chart.height),
                `${text.fontWeight || 500} ${num(text.fontSize, 13)}px ${chart.options.font.family}`,
                text.foreColor || options.text,
                text.backgroundColor || null,
            );
        });
    },
};

Chart.register(
    ...registerables,
    TreemapController,
    TreemapElement,
    dataLabelsPlugin,
    centerLabelPlugin,
    noDataPlugin,
    annotationsPlugin,
);

function context(o) {
    const type = o.chart?.type;
    const series = asArray(o.series);
    const scalar = CIRCLE_TYPES.includes(type) || type === 'radialBar';
    const categories = asArray(o.xaxis?.categories).length
        ? asArray(o.xaxis.categories)
        : asArray(o.labels);
    const values = series.map((s) =>
        typeof s === 'object' && s !== null
            ? asArray(s.data).map(pointValue)
            : num(s, 0),
    );
    const w = {
        config: o,
        globals: {
            series: values,
            seriesTotals: scalar ? values : values.map((v) => sum(v)),
            seriesNames: scalar
                ? asArray(o.labels)
                : series.map((s) => s?.name),
            labels: categories,
            categoryLabels: categories,
            collapsedSeriesIndices: [],
        },
    };

    return {
        w,
        opts: (seriesIndex, dataPointIndex, extra = {}) => ({
            seriesIndex,
            dataPointIndex,
            series: values,
            w,
            ...extra,
        }),
    };
}

function translate(o, emit, el) {
    const t = theme(el);
    const type = o.chart?.type || 'line';
    const bar = o.plotOptions?.bar || {};
    const series = asArray(o.series);
    const palette = asArray(o.colors).length ? asArray(o.colors) : ['#38bdf8'];
    const colorAt = (i) => palette[i % palette.length];
    const { w, opts } = context(o);
    const animations = o.chart?.animations || {};
    const tooltipFormatter = o.tooltip?.y?.formatter;

    const base = {
        responsive: true,
        maintainAspectRatio: false,
        animation:
            animations.enabled === false
                ? false
                : {
                      duration: num(animations.speed, 450),
                      easing: 'easeOutQuart',
                  },
        font: { family: t.font },
        layout: { padding: o.grid?.padding ?? { top: 6, right: 6 } },
        plugins: {
            title: {
                display: Boolean(o.title?.text),
                text: o.title?.text,
                align:
                    { left: 'start', right: 'end' }[o.title?.align] ?? 'center',
                color: t.strong,
                font: {
                    family: t.font,
                    size: num(o.title?.style?.fontSize, 14),
                    weight: o.title?.style?.fontWeight || '600',
                },
            },
            legend: {
                display: o.legend?.show !== false,
                position: o.legend?.position || 'bottom',
                align:
                    { left: 'start', right: 'end' }[
                        o.legend?.horizontalAlign
                    ] ?? 'center',
                labels: {
                    color:
                        typeof o.legend?.labels?.colors === 'string'
                            ? o.legend.labels.colors
                            : t.text,
                    font: { family: t.font, size: num(o.legend?.fontSize, 12) },
                    usePointStyle: true,
                    pointStyle: 'circle',
                    boxWidth: 8,
                    boxHeight: 8,
                    padding: 14,
                },
            },
            tooltip: {
                enabled: o.tooltip?.enabled !== false,
                backgroundColor: t.tooltip,
                borderColor: t.tooltipBorder,
                borderWidth: 1,
                titleColor: t.strong,
                bodyColor: t.text,
                titleFont: { family: t.font, size: 12, weight: '600' },
                bodyFont: { family: t.font, size: 12 },
                padding: 10,
                cornerRadius: 8,
                boxPadding: 4,
                usePointStyle: true,
                caretSize: 0,
                callbacks: {},
            },
            apexDataLabels: {
                enabled: Boolean(o.dataLabels?.enabled),
                color: asArray(o.dataLabels?.style?.colors)[0] || '#fff',
                outsideColor:
                    asArray(o.dataLabels?.style?.colors)[0] || t.strong,
                fontSize: num(o.dataLabels?.style?.fontSize, 12),
                position: bar.dataLabels?.position,
                offsetY: num(o.dataLabels?.offsetY, 0),
                format: () => null,
            },
            apexCenterLabel: { enabled: false },
            apexNoData: {
                text: o.noData?.text,
                color: o.noData?.style?.color || t.text,
            },
            apexAnnotations: {
                ...(o.annotations || {}),
                line: t.text,
                text: t.strong,
            },
        },
    };

    base.plugins.legend.onClick = (event, item, legend) => {
        const chart = legend.chart;
        const index = item.datasetIndex ?? item.index;
        const perPoint = item.datasetIndex === undefined;
        const visible = perPoint
            ? chart.getDataVisibility(index)
            : chart.isDatasetVisible(index);

        w.globals.collapsedSeriesIndices = visible ? [] : [index];
        emit('legendClick', null, index, w);

        if (perPoint) {
            chart.toggleDataVisibility(index);
        } else {
            chart.setDatasetVisibility(index, !visible);
        }

        chart.update();
    };

    base.onClick = (event, elements, chart) => {
        emit('click', event.native, null, {});

        const [hit] = chart.getElementsAtEventForMode(
            event,
            'nearest',
            { intersect: true },
            false,
        );

        if (!hit) {
            return;
        }

        const { datasetIndex, index } = hit;
        const seriesIndex = CIRCLE_TYPES.includes(type) ? index : datasetIndex;
        const config = {
            seriesIndex,
            dataPointIndex: index,
            selectedDataPoints: [],
            w,
            config: o,
        };

        emit('dataPointSelection', event.native, null, config);

        if (chart.getDatasetMeta(datasetIndex).type === 'line') {
            emit('markerClick', event.native, null, config);
        }
    };

    if (CIRCLE_TYPES.includes(type)) {
        return circle(o, t, base, { series, colorAt, w, opts });
    }

    if (type === 'radialBar') {
        return radial(o, t, base, { series, colorAt, w });
    }

    if (type === 'treemap') {
        return treemap(o, t, base, { series, colorAt, opts });
    }

    const isRange = type === 'rangeBar';
    const isFunnel = Boolean(bar.isFunnel);
    const horizontal = Boolean(bar.horizontal) || isFunnel || isRange;
    const datetime = o.xaxis?.type === 'datetime';
    const stacked = Boolean(o.chart?.stacked);
    const xaxis = o.xaxis || {};
    const yaxis = asArray(o.yaxis)[0] || {};
    const categoryAxis = horizontal ? 'y' : 'x';
    const valueAxis = horizontal ? 'x' : 'y';
    const categoryFormatter = horizontal
        ? yaxis.labels?.formatter
        : xaxis.labels?.formatter;
    const valueFormatter = horizontal
        ? xaxis.labels?.formatter
        : yaxis.labels?.formatter;
    const categories = asArray(xaxis.categories).length
        ? asArray(xaxis.categories)
        : asArray(o.labels);
    const widths = asArray(o.stroke?.width);
    const dashes = asArray(o.stroke?.dashArray);
    const markerSizes = asArray(o.markers?.size);
    const curve = o.stroke?.curve;
    const radius = num(bar.borderRadius, 4);
    const forecast = parseInt(o.forecastDataPoints?.count || 0);
    const columnWidth =
        num(
            horizontal ? bar.barHeight : bar.columnWidth,
            horizontal ? 70 : 60,
        ) / 100;
    const stackOf = (s) => s.group ?? 'default';
    const lastInStack = {};
    series.forEach((s, i) => (lastInStack[stackOf(s)] = i));

    const datasets = series.map((s, i) => {
        const seriesType = s.type || (isRange || isFunnel ? 'bar' : type);
        const line = ['line', 'area'].includes(seriesType);
        const color = s.color || colorAt(i);
        const raw = asArray(s.data);
        const pointColors = raw.map((p, index) =>
            p && typeof p === 'object' && p.fillColor
                ? p.fillColor
                : bar.distributed
                  ? colorAt(index)
                  : color,
        );
        const data = raw.map((p) => {
            if (isFunnel) {
                const v = num(p, 0);

                return [-v / 2, v / 2];
            }

            if (Array.isArray(p)) {
                return { x: p[0], y: num(p[1], null) };
            }

            if (p !== null && typeof p === 'object') {
                const value = Array.isArray(p.y)
                    ? p.y.map((v) => num(v, v))
                    : num(p.y, null);

                return horizontal ? { y: p.x, x: value } : { x: p.x, y: value };
            }

            return num(p, null);
        });

        const dataset = {
            type: line ? 'line' : 'bar',
            label: s.name ?? '',
            data,
            backgroundColor: color,
            borderColor: color,
            hidden: Boolean(s.hidden),
            order: line ? 0 : 1,
        };

        if (s.zIndex !== undefined) {
            dataset.order = -num(s.zIndex, 0);
        }

        if (line) {
            const area = seriesType === 'area';
            const dash = num(dashes[i] ?? dashes[0], 0);
            const marker = num(markerSizes[i] ?? markerSizes[0], 0);

            Object.assign(dataset, {
                borderWidth: num(widths[i] ?? widths[0], 2) || 2,
                borderDash: dash ? [dash, dash] : [],
                tension: 0,
                cubicInterpolationMode:
                    curve === 'smooth' ? 'monotone' : 'default',
                stepped: curve === 'stepline' ? 'middle' : false,
                pointRadius: marker,
                pointHoverRadius: num(
                    o.markers?.hover?.size,
                    Math.max(marker + 2, 5),
                ),
                pointBackgroundColor: color,
                pointBorderColor:
                    asArray(o.markers?.strokeColors)[0] || t.surface,
                pointBorderWidth: num(o.markers?.strokeWidth, 2),
                fill: area ? 'origin' : false,
                backgroundColor: area
                    ? (ctx) => {
                          const chartArea = ctx.chart.chartArea;

                          if (!chartArea) {
                              return rgba(color, 0.2);
                          }

                          const gradient = ctx.chart.ctx.createLinearGradient(
                              0,
                              chartArea.top,
                              0,
                              chartArea.bottom,
                          );
                          gradient.addColorStop(0, rgba(color, 0.35));
                          gradient.addColorStop(1, rgba(color, 0.02));

                          return gradient;
                      }
                    : color,
            });

            if (forecast > 0) {
                const start = data.length - forecast - 1;
                dataset.segment = {
                    borderDash: (ctx) =>
                        ctx.p0DataIndex >= start ? [6, 4] : undefined,
                };
            }

            return dataset;
        }

        Object.assign(dataset, {
            backgroundColor: pointColors,
            borderColor: pointColors,
            borderWidth: 0,
            borderRadius:
                isFunnel || (stacked && lastInStack[stackOf(s)] !== i)
                    ? 0
                    : radius,
            borderSkipped: isRange ? false : 'start',
            categoryPercentage: isFunnel ? 1 : columnWidth,
            barPercentage: isFunnel
                ? columnWidth
                : stacked || series.length === 1
                  ? 1
                  : 0.85,
            maxBarThickness: isFunnel ? undefined : 56,
            stack: stacked ? String(stackOf(s)) : undefined,
        });

        if (isRange) {
            Object.assign(dataset, {
                barPercentage: 0.7,
                categoryPercentage: 0.9,
                grouped: false,
            });
        }

        return dataset;
    });

    const tick = (formatter) =>
        function (value) {
            const v =
                this.type === 'category' ? this.getLabelForValue(value) : value;

            return call(formatter, v, v);
        };

    const gridLines = {
        x: o.grid?.xaxis?.lines?.show ?? (horizontal && !isFunnel),
        y: o.grid?.yaxis?.lines?.show ?? (!horizontal && !isFunnel),
    };

    if (o.grid?.show === false) {
        gridLines.x = gridLines.y = false;
    }

    const axis = (key, options) => ({
        border: {
            display: false,
            dash: o.grid?.strokeDashArray === 0 ? [] : [3, 3],
        },
        grid: { color: t.grid, drawTicks: false, display: gridLines[key] },
        title: {
            display: Boolean(options.title?.text),
            text: options.title?.text,
            color: t.text,
            font: { family: t.font, size: 12, weight: '500' },
        },
        ticks: {
            color: t.text,
            font: { family: t.font, size: 12 },
            padding: 8,
        },
        stacked,
    });

    const rotate = Math.abs(num(xaxis.labels?.rotate, -45));
    const scales = {
        [categoryAxis]: {
            ...axis(categoryAxis, horizontal ? yaxis : xaxis),
            type: datetime && !horizontal ? 'time' : 'category',
            display:
                !isFunnel &&
                (horizontal ? yaxis : xaxis).labels?.show !== false &&
                (horizontal ? yaxis : xaxis).show !== false,
        },
        [valueAxis]: {
            ...axis(valueAxis, horizontal ? xaxis : yaxis),
            type: isRange && datetime ? 'time' : 'linear',
            display: !isFunnel && (horizontal ? xaxis : yaxis).show !== false,
            min: isFunnel ? undefined : yaxis.min,
            max: isFunnel ? undefined : yaxis.max,
            reverse: Boolean(yaxis.reversed),
            beginAtZero: !isRange && datasets.some((d) => d.type === 'bar'),
        },
    };

    Object.assign(scales[categoryAxis].ticks, {
        autoSkipPadding: 12,
        maxRotation: horizontal ? 0 : rotate,
        minRotation: !horizontal && xaxis.labels?.rotateAlways ? rotate : 0,
        callback: tick(categoryFormatter),
    });
    Object.assign(scales[valueAxis].ticks, {
        maxTicksLimit: yaxis.tickAmount ? parseInt(yaxis.tickAmount) + 1 : 7,
        display: (horizontal ? xaxis : yaxis).labels?.show !== false,
        callback: tick(valueFormatter),
    });

    if (isRange) {
        scales[valueAxis].ticks.maxTicksLimit = 7;
    }

    if (datetime) {
        const timeScale = isRange ? scales[valueAxis] : scales[categoryAxis];

        if (
            typeof xaxis.labels?.formatter !== 'function' ||
            timeScale.type !== 'time'
        ) {
            delete timeScale.ticks.callback;
        }

        timeScale.time = o.tooltip?.x?.format
            ? { tooltipFormat: o.tooltip.x.format }
            : {};
    }

    if (isFunnel) {
        const widest = Math.max(
            0,
            ...datasets.flatMap((d) => d.data.map((v) => v[1])),
        );
        Object.assign(scales[valueAxis], { min: -widest, max: widest });
    }

    const labels =
        scales[categoryAxis].type !== 'category'
            ? []
            : categories.length
              ? [...categories]
              : Array.from(
                    {
                        length: Math.max(
                            0,
                            ...series.map((s) =>
                                asArray(s.data).some(
                                    (p) => p !== null && typeof p === 'object',
                                )
                                    ? 0
                                    : asArray(s.data).length,
                            ),
                        ),
                    },
                    (_, i) => i + 1,
                );

    const config = {
        type: 'bar',
        data: {
            xLabels: horizontal ? [] : labels,
            yLabels: horizontal ? labels : [],
            datasets,
        },
        options: {
            ...base,
            indexAxis: horizontal ? 'y' : 'x',
            scales,
            interaction:
                isRange || isFunnel || bar.distributed
                    ? { mode: 'nearest', intersect: true }
                    : { mode: 'index', intersect: false },
        },
    };

    if (isRange) {
        scales.x.position = 'bottom';
        scales.y.grid.display = false;
        scales.x.grid.display = true;
    }

    const plugins = config.options.plugins;
    plugins.legend.display =
        plugins.legend.display &&
        !isFunnel &&
        !isRange &&
        !bar.distributed &&
        series.length > 1;

    plugins.tooltip.callbacks.title = (items) => {
        const item = items[0];

        if (!item) {
            return '';
        }

        return isFunnel || isRange || scales[categoryAxis].type === 'time'
            ? item.label
            : call(categoryFormatter, item.label, item.label);
    };

    plugins.tooltip.callbacks.label = (item) => {
        const s = series[item.datasetIndex] || {};
        const raw = asArray(s.data)[item.dataIndex];

        if (isRange) {
            const format = xaxis.labels?.formatter;
            const [from, to] = raw.y;

            return ` ${call(format, from, from)} – ${call(format, to, to)}`;
        }

        const value = isFunnel ? num(raw, 0) : pointValue(raw);
        const formatted = call(
            tooltipFormatter,
            value,
            value,
            opts(item.datasetIndex, item.dataIndex),
        );

        return s.name ? ` ${s.name}: ${formatted}` : ` ${formatted}`;
    };

    plugins.tooltip.callbacks.labelColor = (item) => {
        const color = Array.isArray(item.dataset.backgroundColor)
            ? item.dataset.backgroundColor[item.dataIndex]
            : item.dataset.borderColor;

        return { borderColor: color, backgroundColor: color };
    };

    plugins.apexDataLabels.outside = isFunnel;
    plugins.apexDataLabels.format = (datasetIndex, index) => {
        const raw = asArray(series[datasetIndex]?.data)[index];
        const value = isFunnel ? num(raw, 0) : pointValue(raw);

        if (value === null || value === 0) {
            return null;
        }

        return call(
            o.dataLabels?.formatter,
            value,
            value,
            opts(datasetIndex, index),
        );
    };

    return config;
}

function circle(o, t, base, { series, colorAt, w, opts }) {
    const type = o.chart.type;
    const values = series.map((v) => num(v, 0));
    const colors = values.map((v, i) => colorAt(i));
    const pie = o.plotOptions?.pie || {};
    const labels = pie.donut?.labels || {};

    const config = {
        type: type === 'donut' ? 'doughnut' : type,
        data: {
            labels: asArray(o.labels),
            datasets: [
                {
                    data: values,
                    backgroundColor:
                        type === 'polarArea'
                            ? colors.map((c) => rgba(c, 0.85))
                            : colors,
                    hoverBackgroundColor: colors,
                    borderColor: t.surface,
                    borderWidth: o.stroke?.show === false ? 0 : 2,
                    hoverOffset:
                        type === 'polarArea' || pie.expandOnClick === false
                            ? 0
                            : 6,
                    borderRadius: type === 'donut' ? 4 : 0,
                },
            ],
        },
        options: {
            ...base,
            cutout: type === 'donut' ? pie.donut?.size || '68%' : undefined,
            layout: { padding: 8 },
        },
    };

    if (type === 'polarArea') {
        config.options.scales = {
            r: {
                grid: { color: t.grid },
                angleLines: { color: t.grid },
                ticks: { display: false },
            },
        };
    }

    const plugins = config.options.plugins;

    plugins.tooltip.callbacks.label = (item) =>
        ` ${item.label}: ${call(o.tooltip?.y?.formatter, item.raw, item.raw, opts(item.dataIndex, item.dataIndex))}`;
    plugins.tooltip.callbacks.labelColor = (item) => ({
        borderColor: colors[item.dataIndex],
        backgroundColor: colors[item.dataIndex],
    });

    plugins.apexDataLabels.format = (datasetIndex, index) => {
        const total = sum(values);
        const percent = total ? (values[index] / total) * 100 : 0;

        return percent
            ? call(
                  o.dataLabels?.formatter,
                  `${percent.toFixed(1)}%`,
                  percent,
                  opts(index, index),
              )
            : null;
    };

    if (
        type === 'donut' &&
        labels.show !== false &&
        labels.total?.show !== false
    ) {
        plugins.tooltip.enabled = false;
        plugins.apexCenterLabel = {
            enabled: true,
            labelColor: t.text,
            valueColor: t.strong,
            valueSize: 20,
            content: (active) => {
                if (active && !labels.total?.showAlways) {
                    return [
                        asArray(o.labels)[active.index] ?? '',
                        call(
                            labels.value?.formatter,
                            values[active.index],
                            values[active.index],
                            opts(active.index, active.index),
                        ),
                    ];
                }

                return [
                    labels.total?.label ?? 'Total',
                    call(labels.total?.formatter, sum(values), w),
                ];
            },
        };
    }

    return config;
}

function radial(o, t, base, { series, colorAt, w }) {
    const values = series.map((v) => Math.min(100, Math.max(0, num(v, 0))));
    const names = asArray(o.labels);
    const dataLabels = o.plotOptions?.radialBar?.dataLabels || {};
    const total = dataLabels.total || {};
    const hollow = o.plotOptions?.radialBar?.hollow?.size;

    const config = {
        type: 'doughnut',
        data: {
            labels: names,
            datasets: values.map((v, i) => ({
                label: names[i] ?? '',
                data: [v, 100 - v],
                backgroundColor: [colorAt(i), t.track],
                hoverBackgroundColor: [colorAt(i), t.track],
                borderColor: t.surface,
                borderWidth: values.length > 1 ? 3 : 0,
            })),
        },
        options: {
            ...base,
            cutout: hollow || (values.length > 1 ? '50%' : '72%'),
            layout: { padding: 8 },
        },
    };

    const plugins = config.options.plugins;
    plugins.legend.display =
        o.legend?.show === true ||
        (o.legend?.show !== false && values.length > 1);
    plugins.legend.labels.generateLabels = (chart) =>
        chart.data.datasets.map((dataset, i) => ({
            text: dataset.label,
            fillStyle: colorAt(i),
            strokeStyle: colorAt(i),
            fontColor: t.text,
            hidden: !chart.isDatasetVisible(i),
            datasetIndex: i,
            pointStyle: 'circle',
            lineWidth: 0,
        }));
    plugins.tooltip.filter = (item) => item.dataIndex === 0;
    plugins.tooltip.callbacks.label = (item) =>
        ` ${item.dataset.label}: ${item.raw} %`;
    plugins.tooltip.callbacks.labelColor = (item) => ({
        borderColor: colorAt(item.datasetIndex),
        backgroundColor: colorAt(item.datasetIndex),
    });

    const valueText = (i) =>
        call(dataLabels.value?.formatter, `${values[i]}%`, values[i]);

    plugins.apexCenterLabel = {
        enabled: dataLabels.show !== false,
        labelColor: dataLabels.name?.color || t.text,
        valueColor: dataLabels.value?.color || t.strong,
        valueSize: 18,
        content: (active) => {
            if (active && active.index === 0) {
                return [
                    names[active.datasetIndex] ?? '',
                    valueText(active.datasetIndex),
                ];
            }

            if (total.show !== false && (values.length > 1 || total.label)) {
                return [
                    total.label ?? 'Total',
                    call(total.formatter, sum(values), w),
                ];
            }

            return [
                dataLabels.name?.show === false ? '' : (names[0] ?? ''),
                valueText(0),
            ];
        },
    };

    return config;
}

function treemap(o, t, base, { series, colorAt, opts }) {
    const settings = o.plotOptions?.treemap || {};
    const datasets = series.map((s, i) => {
        const color = s.color || colorAt(i);
        const tree = asArray(s.data).map((p, index) => ({
            x: p.x,
            y: num(p.y, 0),
            fillColor: p.fillColor,
            index,
        }));
        const max = Math.max(0, ...tree.map((p) => p.y));
        const min = Math.min(0, ...tree.map((p) => p.y));
        const shade = num(settings.shadeIntensity, 0.5);

        return {
            type: 'treemap',
            label: s.name ?? '',
            data: tree,
            key: 'y',
            borderWidth: 0,
            spacing: 1.5,
            borderRadius: 4,
            backgroundColor: (ctx) => {
                const point = ctx.raw?._data;

                if (!point) {
                    return color;
                }

                if (point.fillColor) {
                    return point.fillColor;
                }

                if (settings.enableShades === false || max === min) {
                    return color;
                }

                return rgba(
                    color,
                    1 - shade * (1 - (point.y - min) / (max - min)),
                );
            },
            labels: {
                display: o.dataLabels?.enabled !== false,
                color: '#fff',
                font: { family: t.font, size: 13, weight: '600' },
                overflow: 'fit',
                formatter: (ctx) => {
                    const point = ctx.raw._data;

                    return call(
                        o.dataLabels?.formatter,
                        point.x,
                        point.x,
                        opts(i, point.index, { value: point.y }),
                    );
                },
            },
        };
    });

    const config = { type: 'treemap', data: { datasets }, options: base };
    const plugins = config.options.plugins;

    plugins.legend.display = false;
    plugins.apexDataLabels.enabled = false;
    plugins.tooltip.callbacks.title = (items) => items[0]?.raw?._data?.x ?? '';
    plugins.tooltip.callbacks.label = (item) =>
        ` ${call(o.tooltip?.y?.formatter, item.raw.v, item.raw.v, opts(item.datasetIndex, item.raw._data.index))}`;

    return config;
}

function mergeOptions(target, source) {
    Object.keys(source || {}).forEach((key) => {
        if (['__proto__', 'constructor', 'prototype'].includes(key)) {
            return;
        }

        const value = source[key];
        const isPlain =
            value && typeof value === 'object' && !Array.isArray(value);

        target[key] = isPlain
            ? mergeOptions(
                  target[key] &&
                      typeof target[key] === 'object' &&
                      !Array.isArray(target[key])
                      ? { ...target[key] }
                      : {},
                  value,
              )
            : value;
    });

    return target;
}

export default class ApexCharts {
    constructor(el, options = {}) {
        Object.defineProperty(this, '__v_skip', { value: true });
        this.el = typeof el === 'string' ? document.querySelector(el) : el;
        this.options = mergeOptions(
            {
                colors: [
                    '#38bdf8',
                    '#34d399',
                    '#fbbf24',
                    '#fb7185',
                    '#a78bfa',
                    '#22d3ee',
                    '#fb923c',
                    '#818cf8',
                ],
                stroke: { curve: 'smooth', width: 2 },
            },
            options,
        );
        this.instance = null;
    }

    emit(name, ...args) {
        call(
            this.options.chart?.events?.[name],
            undefined,
            ...args.map((a) => a ?? this),
        );
    }

    render() {
        this.instance?.destroy();

        const height = this.options.chart?.height;
        const width = this.options.chart?.width;
        const wrapper = document.createElement('div');
        wrapper.style.position = 'relative';
        wrapper.style.width =
            typeof width === 'number' ? `${width}px` : width || '100%';
        wrapper.style.height =
            typeof height === 'number'
                ? `${height}px`
                : height || (this.el.clientHeight > 0 ? '100%' : '350px');
        wrapper.appendChild(document.createElement('canvas'));
        this.el.replaceChildren(wrapper);

        const config = translate(
            this.options,
            (name, ...args) => this.emit(name, ...args),
            this.el,
        );
        this.emit('beforeMount', this, this.options);
        this.instance = new Chart(wrapper.firstChild, config);
        this.emit('mounted', this, this.options);

        return Promise.resolve(this);
    }

    updateOptions(options = {}, redraw = false, animate = true) {
        this.options = mergeOptions(this.options, options);

        if (!this.instance?.canvas?.isConnected) {
            return this.render();
        }

        const config = translate(
            this.options,
            (name, ...args) => this.emit(name, ...args),
            this.el,
        );

        if (config.type !== this.instance.config.type) {
            return this.render();
        }

        this.instance.data = config.data;
        this.instance.options = config.options;
        this.instance.update(animate ? undefined : 'none');
        this.emit('updated', this, this.options);

        return Promise.resolve(this);
    }

    updateSeries(series, animate = true) {
        return this.updateOptions({ series }, false, animate);
    }

    dataURI() {
        return Promise.resolve({
            imgURI: this.instance?.toBase64Image('image/png', 1),
        });
    }

    destroy() {
        this.instance?.destroy();
        this.instance = null;
    }
}
