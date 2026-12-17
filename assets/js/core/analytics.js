/**
 * CafeFlow POS - Shared Analytics Narrative & Chart.js v4 Helper Layer
 *
 * Uses local assets/js/vendor/chart.umd.min.js (Chart.js v4.4.4).
 * Provides verified theme token reading, per-modal chart lifecycle registry,
 * safe DOM insight rendering, and unified Sales + Predictive chart builders.
 */
'use strict';

window.CafeFlow = window.CafeFlow || {};

(() => {
  const { escapeHtml, h, money } = window.CafeFlow.utils;

  function withAlpha(color, alpha) {
    const c = String(color || '').trim();
    if (!c) return `rgba(200, 125, 75, ${alpha})`;
    if (c.startsWith('#')) {
      let hex = c.slice(1);
      if (hex.length === 3) {
        hex = hex.split('').map(ch => ch + ch).join('');
      }
      if (hex.length >= 6) {
        const r = parseInt(hex.slice(0, 2), 16);
        const g = parseInt(hex.slice(2, 4), 16);
        const b = parseInt(hex.slice(4, 6), 16);
        if (Number.isFinite(r) && Number.isFinite(g) && Number.isFinite(b)) {
          return `rgba(${r}, ${g}, ${b}, ${alpha})`;
        }
      }
    }
    const rgbMatch = c.match(/^rgba?\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)/i);
    if (rgbMatch) {
      return `rgba(${rgbMatch[1]}, ${rgbMatch[2]}, ${rgbMatch[3]}, ${alpha})`;
    }
    return c;
  }

  function getThemeTokens(scopeEl) {
    const el = scopeEl || document.documentElement;
    const cs = getComputedStyle(el);
    const rootCs = getComputedStyle(document.documentElement);
    const pick = (name, fallback) => {
      const v = (cs.getPropertyValue(name) || rootCs.getPropertyValue(name) || '').trim();
      return v || fallback;
    };
    const isDark = document.documentElement.getAttribute('data-theme') === 'dark' || document.body.classList.contains('dark-mode');
    return {
      isDark,
      fontSans: pick('--font-sans', 'system-ui, -apple-system, sans-serif'),
      bg: pick('--bg', isDark ? '#18120D' : '#FAF7F2'),
      surface: pick('--surface', isDark ? '#221913' : '#FAF7F2'),
      surfaceCard: pick('--surface-card', isDark ? '#2C211A' : '#FFFFFF'),
      ink: pick('--ink', isDark ? '#FAF7F2' : '#2C1E16'),
      muted: pick('--muted', isDark ? '#B8A89A' : '#6F5E53'),
      line: pick('--line', isDark ? '#453429' : '#E6DDD3'),
      caramel: pick('--caramel', isDark ? '#D98F5E' : '#C87D4B'),
      green: pick('--green', isDark ? '#389B72' : '#2E7D5B'),
      violet: pick('--violet', isDark ? '#A285D4' : '#7B5EA7'),
      blue: pick('--blue', isDark ? '#A285D4' : '#7B5EA7'),
      red: pick('--red', isDark ? '#E05353' : '#C93B3B'),
      amber: pick('--amber', isDark ? '#E59846' : '#D9822B')
    };
  }

  function createChartRegistry() {
    const store = Object.create(null);
    return {
      set(key, instance) {
        this.destroy(key);
        if (instance) store[key] = instance;
        return instance;
      },
      destroy(key) {
        if (store[key]) {
          try { store[key].destroy(); } catch (_) {}
          delete store[key];
        }
        return null;
      },
      destroyAll() {
        Object.keys(store).forEach(k => this.destroy(k));
      }
    };
  }

  function formatPhpCompact(val) {
    const n = Number(val);
    if (!Number.isFinite(n)) return '₱0';
    if (Math.abs(n) >= 1000000) return '₱' + (n / 1000000).toFixed(1) + 'M';
    if (Math.abs(n) >= 1000) return '₱' + (n / 1000).toFixed(n % 1000 === 0 ? 0 : 1) + 'k';
    return '₱' + n.toFixed(0);
  }

  function statusReadable(st) {
    switch (st) {
      case 'observed': return 'Observed';
      case 'partial': return 'Partial / In Progress';
      case 'future': return 'Future (Not Yet Recorded)';
      case 'unobserved': return 'Unobserved / No Recorded Activity';
      default: return String(st || '');
    }
  }

  function renderSalesTrendChart(canvas, opts) {
    if (!canvas || typeof Chart === 'undefined') return null;
    const series = Array.isArray(opts.series) ? opts.series : [];
    const metric = opts.metric || 'revenue'; // 'revenue' | 'orders' | 'aov'
    const granularity = opts.granularity || 'daily';
    const showMovingAvg = Boolean(opts.showMovingAvg);
    const t = opts.theme || getThemeTokens(canvas.closest('#reportModal'));

    const isHourly = granularity === 'hourly';
    const chartType = 'line';

    const labels = series.map(p => p.label || p.key);
    const values = series.map(p => {
      if (p.status === 'future' || p.status === 'unobserved') return null;
      const v = p[metric];
      return (v === null || v === undefined) ? null : Number(v);
    });

    const metricMeta = {
      revenue: { label: 'Revenue (₱)', color: t.caramel, isCurrency: true },
      orders:  { label: 'Completed Orders', color: t.green, isCurrency: false },
      aov:     { label: 'Average Order Value (₱)', color: t.violet, isCurrency: true }
    }[metric] || { label: 'Revenue (₱)', color: t.caramel, isCurrency: true };

    // Identify observed mean & peak index strictly from non-null observed/partial points
    let observedSum = 0;
    let observedCount = 0;
    let peakVal = -Infinity;
    let peakIdx = -1;
    let activePositiveCount = 0;

    values.forEach((v, idx) => {
      if (v === null || !Number.isFinite(v)) return;
      observedSum += v;
      observedCount++;
      if (v > 0) activePositiveCount++;
      if (v > peakVal) {
        peakVal = v;
        peakIdx = idx;
      }
    });
    const observedMean = observedCount >= 2 ? (observedSum / observedCount) : null;
    const hasDistinctPeak = peakIdx >= 0 && peakVal > 0 && observedCount >= 2;

    // Optional trailing 7-point Moving Average over non-null observed buckets (null gaps preserved)
    const movingAvgValues = showMovingAvg
      ? values.map((v, idx) => {
          if (v === null || !Number.isFinite(v)) return null;
          let sum = 0;
          let cnt = 0;
          for (let j = idx; j >= 0 && cnt < 7; j--) {
            if (values[j] !== null && Number.isFinite(values[j])) {
              sum += values[j];
              cnt++;
            }
          }
          return cnt > 0 ? Number((sum / cnt).toFixed(2)) : null;
        })
      : [];

    const formatValLabel = (val) => {
      if (!Number.isFinite(val)) return '';
      if (metric === 'orders') return `${Math.round(val).toLocaleString()} ord`;
      return formatPhpCompact(val);
    };

    const gradientFill = (ctx) => {
      const chart = ctx.chart;
      const area = chart.chartArea;
      if (!area) return withAlpha(metricMeta.color, 0.14);
      const grad = chart.ctx.createLinearGradient(0, area.top, 0, area.bottom);
      grad.addColorStop(0, withAlpha(metricMeta.color, t.isDark ? 0.30 : 0.24));
      grad.addColorStop(0.75, withAlpha(metricMeta.color, t.isDark ? 0.08 : 0.06));
      grad.addColorStop(1, withAlpha(metricMeta.color, 0.0));
      return grad;
    };

    const trendEnhancerPlugin = {
      id: 'cfSalesTrendEnhancer',
      beforeDatasetsDraw(chart) {
        const { ctx, chartArea, scales } = chart;
        const xScale = scales.x;
        if (!chartArea || !xScale || !series.length) return;
        const n = series.length;
        const step = n > 1 ? (chartArea.right - chartArea.left) / (n - 1) : (chartArea.right - chartArea.left);

        ctx.save();
        for (let i = 0; i < n; i++) {
          const st = series[i].status;
          if (st !== 'unobserved' && st !== 'future') continue;
          const xCenter = xScale.getPixelForValue(i);
          const half = Math.max(2, step * 0.48);
          const xLeft = Math.max(chartArea.left, xCenter - half);
          const xRight = Math.min(chartArea.right, xCenter + half);
          if (xRight <= xLeft) continue;
          ctx.fillStyle = st === 'unobserved'
            ? withAlpha(t.muted, t.isDark ? 0.08 : 0.06)
            : withAlpha(t.line, t.isDark ? 0.12 : 0.16);
          ctx.fillRect(xLeft, chartArea.top, xRight - xLeft, chartArea.bottom - chartArea.top);
        }
        ctx.restore();
      },
      afterDatasetsDraw(chart) {
        const { ctx, chartArea, scales, tooltip } = chart;
        const yScale = scales.y;
        const xScale = scales.x;
        if (!chartArea || !yScale || !xScale) return;

        ctx.save();

        // 1. Observed Period Average dashed reference line
        if (observedMean !== null && observedMean > 0) {
          const yAvg = yScale.getPixelForValue(observedMean);
          if (yAvg >= chartArea.top && yAvg <= chartArea.bottom) {
            ctx.beginPath();
            ctx.setLineDash([4, 4]);
            ctx.strokeStyle = withAlpha(t.muted, t.isDark ? 0.65 : 0.55);
            ctx.lineWidth = 1.25;
            ctx.moveTo(chartArea.left, yAvg);
            ctx.lineTo(chartArea.right, yAvg);
            ctx.stroke();
            ctx.setLineDash([]);

            const avgText = `Avg ${formatValLabel(observedMean)}`;
            ctx.font = `700 10.5px ${t.fontSans}`;
            const tw = ctx.measureText(avgText).width + 12;
            const bx = chartArea.right - tw - 6;
            const by = Math.max(chartArea.top + 4, yAvg - 18);
            ctx.fillStyle = withAlpha(t.surfaceCard, 0.92);
            ctx.strokeStyle = withAlpha(t.line, 0.95);
            ctx.lineWidth = 1;
            ctx.beginPath();
            if (ctx.roundRect) ctx.roundRect(bx, by, tw, 16, 4);
            else ctx.rect(bx, by, tw, 16);
            ctx.fill();
            ctx.stroke();
            ctx.fillStyle = t.muted;
            ctx.textBaseline = 'middle';
            ctx.fillText(avgText, bx + 6, by + 8.5);
          }
        }

        // 2. Peak point inline callout
        if (hasDistinctPeak) {
          const meta = chart.getDatasetMeta(0);
          const peakEl = meta && meta.data ? meta.data[peakIdx] : null;
          if (peakEl && Number.isFinite(peakEl.x) && Number.isFinite(peakEl.y)) {
            const pText = `Peak ${formatValLabel(peakVal)}`;
            ctx.font = `700 10.5px ${t.fontSans}`;
            const pw = ctx.measureText(pText).width + 12;
            let px = peakEl.x - pw / 2;
            px = Math.max(chartArea.left + 4, Math.min(chartArea.right - pw - 4, px));
            const py = Math.max(chartArea.top + 3, peakEl.y - 24);
            ctx.fillStyle = t.isDark ? '#140E0A' : '#2C1E16';
            ctx.beginPath();
            if (ctx.roundRect) ctx.roundRect(px, py, pw, 17, 5);
            else ctx.rect(px, py, pw, 17);
            ctx.fill();
            ctx.fillStyle = '#FAF7F2';
            ctx.textBaseline = 'middle';
            ctx.fillText(pText, px + 6, py + 9);
          }
        }

        // 3. Subtle vertical hover crosshair
        if (tooltip && typeof tooltip.getActiveElements === 'function') {
          const activeEls = tooltip.getActiveElements();
          if (activeEls && activeEls.length > 0) {
            const ax = activeEls[0].element.x;
            if (Number.isFinite(ax) && ax >= chartArea.left && ax <= chartArea.right) {
              ctx.beginPath();
              ctx.setLineDash([3, 3]);
              ctx.strokeStyle = withAlpha(metricMeta.color, 0.45);
              ctx.lineWidth = 1;
              ctx.moveTo(ax, chartArea.top);
              ctx.lineTo(ax, chartArea.bottom);
              ctx.stroke();
              ctx.setLineDash([]);
            }
          }
        }

        ctx.restore();
      }
    };

    const dataset = {
      label: metricMeta.label,
      data: values,
      borderColor: metricMeta.color,
      backgroundColor: gradientFill,
      borderWidth: 2.5,
      fill: true,
      cubicInterpolationMode: 'monotone',
      tension: 0.28,
      spanGaps: false,
      pointRadius: series.map((p, idx) => {
        if (p.status === 'future' || p.status === 'unobserved') return 0;
        const val = values[idx];
        if (hasDistinctPeak && idx === peakIdx) return 6;
        if (p.status === 'partial') return 5.5;
        if (val === 0 && activePositiveCount > 0) return series.length > 24 ? 1.25 : 2;
        return series.length > 35 ? 2.8 : 4;
      }),
      pointHoverRadius: 6.5,
      pointStyle: series.map(p => p.status === 'partial' ? 'rectRot' : 'circle'),
      pointBackgroundColor: series.map((p, idx) => {
        if (p.status === 'partial') return t.amber;
        if (values[idx] === 0 && activePositiveCount > 0) return withAlpha(metricMeta.color, 0.45);
        return metricMeta.color;
      }),
      pointBorderColor: series.map((p, idx) => {
        if (values[idx] === 0 && activePositiveCount > 0 && idx !== peakIdx && p.status !== 'partial') return 'transparent';
        return t.surfaceCard;
      }),
      pointBorderWidth: series.map((p, idx) => (hasDistinctPeak && idx === peakIdx) ? 2.5 : 1.5)
    };

    const datasets = [dataset];
    if (showMovingAvg && movingAvgValues.some(v => v !== null)) {
      const maColor = metric === 'revenue' ? t.green : t.caramel;
      datasets.push({
        label: '7-Period Moving Avg',
        data: movingAvgValues,
        borderColor: withAlpha(maColor, 0.88),
        backgroundColor: 'transparent',
        borderWidth: 2,
        borderDash: [6, 4],
        fill: false,
        cubicInterpolationMode: 'monotone',
        tension: 0.3,
        spanGaps: false,
        pointRadius: 0,
        pointHoverRadius: 4
      });
    }

    return new Chart(canvas.getContext('2d'), {
      type: chartType,
      data: { labels, datasets },
      plugins: [trendEnhancerPlugin],
      options: {
        responsive: true,
        maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false },
        plugins: {
          legend: { display: false },
          tooltip: {
            backgroundColor: t.isDark ? '#140E0A' : '#2C1E16',
            titleColor: '#FAF7F2',
            bodyColor: '#FAF7F2',
            padding: 10,
            cornerRadius: 8,
            callbacks: {
              label(ctx) {
                const pt = series[ctx.dataIndex];
                const raw = ctx.parsed.y;
                if (ctx.datasetIndex === 1) {
                  if (raw === null || raw === undefined) return '7-Period Moving Avg: —';
                  return `7-Period Moving Avg: ${metric === 'orders' ? raw.toFixed(1) + ' orders' : money(raw)}`;
                }
                if (raw === null || raw === undefined || !pt || pt.status === 'future' || pt.status === 'unobserved') {
                  return `${metricMeta.label}: No data (${statusReadable(pt ? pt.status : 'unobserved')})`;
                }
                if (metric === 'revenue') return `Revenue: ${money(raw)}`;
                if (metric === 'aov') return `AOV: ${money(raw)}`;
                return `Orders: ${Math.round(raw).toLocaleString()}`;
              },
              afterBody(items) {
                if (!items.length) return [];
                const pt = series[items[0].dataIndex];
                if (!pt) return [];
                const lines = [`Status: ${statusReadable(pt.status)}`];
                if (pt.status !== 'future' && pt.status !== 'unobserved') {
                  lines.push(`Orders: ${(pt.orders || 0).toLocaleString()} · Revenue: ${money(pt.revenue || 0)}`);
                  if (pt.aov !== null && pt.aov !== undefined) {
                    lines.push(`AOV: ${money(pt.aov)}`);
                  }
                }
                return lines;
              }
            }
          }
        },
        scales: {
          x: {
            grid: { display: false },
            ticks: {
              color: t.muted,
              font: { family: t.fontSans, size: 11, weight: '600' },
              maxRotation: 0,
              autoSkip: true,
              maxTicksLimit: isHourly ? 12 : 10
            }
          },
          y: {
            beginAtZero: true,
            grace: '14%',
            grid: { color: withAlpha(t.line, 0.7) },
            ticks: {
              color: t.muted,
              font: { family: t.fontSans, size: 11, weight: '600' },
              precision: metric === 'orders' ? 0 : undefined,
              callback(v) {
                return metricMeta.isCurrency ? formatPhpCompact(v) : Number(v).toLocaleString();
              }
            }
          }
        }
      }
    });
  }

  function renderTopProductsHorizontalChart(canvas, opts) {
    if (!canvas || typeof Chart === 'undefined') return null;
    const products = Array.isArray(opts.products) ? opts.products : [];
    const t = opts.theme || getThemeTokens(canvas.closest('#reportModal'));
    const compactWidth = (canvas.parentElement && canvas.parentElement.clientWidth > 0 && canvas.parentElement.clientWidth < 430);

    const labels = products.map(p => String(p.name || 'Item'));
    const units = products.map(p => Number(p.units || 0));

    const directLabelsPlugin = {
      id: 'cfHorizontalBarLabels',
      afterDatasetsDraw(chart) {
        if (compactWidth) return;
        const { ctx, chartArea } = chart;
        const meta = chart.getDatasetMeta(0);
        if (!meta || !meta.data) return;
        ctx.save();
        ctx.font = `600 11px ${t.fontSans}`;
        ctx.fillStyle = t.ink;
        ctx.textBaseline = 'middle';
        meta.data.forEach((bar, i) => {
          const item = products[i];
          if (!item) return;
          const text = `${Number(item.units || 0).toLocaleString()} units · ${money(item.revenue || 0)}`;
          const x = Math.min(bar.x + 8, chartArea.right + (chart.options.layout.padding.right - 6));
          ctx.fillText(text, x, bar.y);
        });
        ctx.restore();
      }
    };

    const barColors = products.map((_, idx) => {
      if (idx === 0) return t.caramel;
      if (idx === 1) return t.green;
      if (idx === 2) return t.violet;
      return withAlpha(t.caramel, 0.68);
    });

    return new Chart(canvas.getContext('2d'), {
      type: 'bar',
      data: {
        labels,
        datasets: [{
          label: 'Units Sold',
          data: units,
          backgroundColor: barColors,
          borderRadius: 6,
          barThickness: products.length > 7 ? 20 : 24
        }]
      },
      plugins: [directLabelsPlugin],
      options: {
        indexAxis: 'y',
        responsive: true,
        maintainAspectRatio: false,
        layout: {
          padding: {
            right: compactWidth ? 10 : 145
          }
        },
        plugins: {
          legend: { display: false },
          tooltip: {
            backgroundColor: t.isDark ? '#140E0A' : '#2C1E16',
            titleColor: '#FAF7F2',
            bodyColor: '#FAF7F2',
            padding: 10,
            cornerRadius: 8,
            callbacks: {
              title(items) {
                const it = items.length ? products[items[0].dataIndex] : null;
                return it ? it.name : '';
              },
              label(ctx) {
                const it = products[ctx.dataIndex];
                if (!it) return '';
                return [
                  `Units Sold: ${Number(it.units || 0).toLocaleString()} (${Number(it.share_units_pct || 0).toFixed(1)}% of scope)`,
                  `Allocated Net Revenue: ${money(it.revenue || 0)}`,
                  `Gross Line Revenue: ${money(it.gross_revenue ?? it.revenue ?? 0)}`,
                  `Orders Containing Item: ${Number(it.distinct_orders || 0).toLocaleString()} (non-additive)`
                ];
              }
            }
          }
        },
        scales: {
          x: {
            beginAtZero: true,
            grid: { color: withAlpha(t.line, 0.6) },
            ticks: {
              color: t.muted,
              precision: 0,
              font: { family: t.fontSans, size: 11, weight: '600' }
            }
          },
          y: {
            grid: { display: false },
            ticks: {
              color: t.ink,
              autoSkip: false,
              font: { family: t.fontSans, size: 11.5, weight: '600' },
              callback(value) {
                const lbl = String(this.getLabelForValue(value) || '');
                return lbl.length > 26 ? lbl.slice(0, 24) + '…' : lbl;
              }
            }
          }
        }
      }
    });
  }

  function renderPaymentDonutChart(canvas, opts) {
    if (!canvas || typeof Chart === 'undefined') return null;
    const pay = opts.payments || {};
    const t = opts.theme || getThemeTokens(canvas.closest('#reportModal'));

    const cash = Number(pay.cash || 0);
    const gcash = Number(pay.gcash || 0);
    const other = Number(pay.other || 0);
    const total = cash + gcash + other;
    if (total <= 0) return null;

    const slices = [
      { label: 'Cash', val: cash, color: t.green },
      { label: 'GCash', val: gcash, color: t.violet }
    ];
    if (other > 0) {
      slices.push({ label: 'Other', val: other, color: t.amber });
    }

    const centerTextPlugin = {
      id: 'cfPaymentDonutCenter',
      afterDatasetsDraw(chart) {
        const meta = chart.getDatasetMeta(0);
        if (!meta || !meta.data || !meta.data.length) return;
        const arc = meta.data[0];
        const cx = arc.x;
        const cy = arc.y;
        if (!Number.isFinite(cx) || !Number.isFinite(cy)) return;
        const { ctx } = chart;
        ctx.save();
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.font = `800 17px ${t.fontSans}`;
        ctx.fillStyle = t.ink;
        ctx.fillText(formatPhpCompact(total), cx, cy - 8);
        ctx.font = `600 10.5px ${t.fontSans}`;
        ctx.fillStyle = t.muted;
        ctx.fillText('TOTAL TENDER', cx, cy + 12);
        ctx.restore();
      }
    };

    return new Chart(canvas.getContext('2d'), {
      type: 'doughnut',
      data: {
        labels: slices.map(s => s.label),
        datasets: [{
          data: slices.map(s => s.val),
          backgroundColor: slices.map(s => s.color),
          borderColor: t.surfaceCard,
          borderWidth: 2.5,
          hoverOffset: 5
        }]
      },
      plugins: [centerTextPlugin],
      options: {
        responsive: true,
        maintainAspectRatio: false,
        cutout: '66%',
        plugins: {
          legend: { display: false },
          tooltip: {
            backgroundColor: t.isDark ? '#140E0A' : '#2C1E16',
            titleColor: '#FAF7F2',
            bodyColor: '#FAF7F2',
            padding: 10,
            cornerRadius: 8,
            callbacks: {
              label(ctx) {
                const v = Number(ctx.parsed || 0);
                const pct = total > 0 ? ((v / total) * 100).toFixed(1) : '0.0';
                return `${ctx.label}: ${money(v)} (${pct}%)`;
              }
            }
          }
        }
      }
    });
  }

  function renderPaymentMixChart(canvas, opts) {
    if (!canvas || typeof Chart === 'undefined') return null;
    const series = Array.isArray(opts.series) ? opts.series : [];
    const activeFilter = opts.paymentFilter || 'all';
    if (activeFilter !== 'all') return null;

    const mode = opts.mode === 'volume' ? 'volume' : 'share';
    const isVol = mode === 'volume';
    const t = opts.theme || getThemeTokens(canvas.closest('#reportModal'));
    const hasOther = series.some(p => Number(p.other_payment || 0) > 0);
    const labels = series.map(p => p.label || p.key);

    const makeSeries = (pctField, amtField) => series.map(p => {
      if (p.status === 'future' || p.status === 'unobserved') return null;
      const tot = Number(p.cash || 0) + Number(p.gcash || 0) + Number(p.other_payment || 0);
      if (tot <= 0) return null;
      const field = isVol ? amtField : pctField;
      return p[field] !== null && p[field] !== undefined ? Number(p[field]) : null;
    });

    const datasets = [
      {
        label: isVol ? 'Cash (₱)' : 'Cash %',
        data: makeSeries('cash_pct', 'cash'),
        backgroundColor: t.green,
        borderRadius: 3,
        maxBarThickness: 28
      },
      {
        label: isVol ? 'GCash (₱)' : 'GCash %',
        data: makeSeries('gcash_pct', 'gcash'),
        backgroundColor: t.violet,
        borderRadius: 3,
        maxBarThickness: 28
      }
    ];
    if (hasOther) {
      datasets.push({
        label: isVol ? 'Other (₱)' : 'Other %',
        data: makeSeries('other_pct', 'other_payment'),
        backgroundColor: t.amber,
        borderRadius: 3,
        maxBarThickness: 28
      });
    }

    const mixGapPlugin = {
      id: 'cfPaymentMixGaps',
      beforeDatasetsDraw(chart) {
        const { ctx, chartArea, scales } = chart;
        const xScale = scales.x;
        if (!chartArea || !xScale || !series.length) return;
        const n = series.length;
        const step = n > 0 ? (chartArea.right - chartArea.left) / n : 0;
        if (step <= 0) return;
        ctx.save();
        for (let i = 0; i < n; i++) {
          const st = series[i].status;
          if (st !== 'unobserved' && st !== 'future') continue;
          const xLeft = chartArea.left + i * step;
          ctx.fillStyle = st === 'unobserved'
            ? withAlpha(t.muted, t.isDark ? 0.08 : 0.05)
            : withAlpha(t.line, t.isDark ? 0.10 : 0.14);
          ctx.fillRect(xLeft, chartArea.top, step, chartArea.bottom - chartArea.top);
        }
        ctx.restore();
      }
    };

    return new Chart(canvas.getContext('2d'), {
      type: 'bar',
      data: { labels, datasets },
      plugins: [mixGapPlugin],
      options: {
        responsive: true,
        maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false },
        plugins: {
          legend: {
            position: 'top',
            labels: {
              color: t.ink,
              boxWidth: 12,
              font: { family: t.fontSans, size: 11.5, weight: '600' }
            }
          },
          tooltip: {
            backgroundColor: t.isDark ? '#140E0A' : '#2C1E16',
            titleColor: '#FAF7F2',
            bodyColor: '#FAF7F2',
            padding: 10,
            cornerRadius: 8,
            callbacks: {
              label(ctx) {
                const pt = series[ctx.dataIndex];
                const raw = ctx.parsed.y;
                if (!pt || raw === null || raw === undefined) return `${ctx.dataset.label}: No payments`;
                const name = ctx.dataset.label.replace(/ \(₱\)| %/g, '');
                const amt = ctx.datasetIndex === 0 ? (pt.cash || 0) : (ctx.datasetIndex === 1 ? (pt.gcash || 0) : (pt.other_payment || 0));
                const pct = ctx.datasetIndex === 0 ? (pt.cash_pct ?? 0) : (ctx.datasetIndex === 1 ? (pt.gcash_pct ?? 0) : (pt.other_pct ?? 0));
                return `${name}: ${money(amt)} (${Number(pct).toFixed(1)}%)`;
              }
            }
          }
        },
        scales: {
          x: {
            stacked: true,
            grid: { display: false },
            ticks: {
              color: t.muted,
              autoSkip: true,
              maxRotation: 0,
              maxTicksLimit: 10,
              font: { family: t.fontSans, size: 11, weight: '600' }
            }
          },
          y: {
            stacked: true,
            min: 0,
            max: isVol ? undefined : 100,
            grace: isVol ? '10%' : undefined,
            grid: { color: withAlpha(t.line, 0.7) },
            ticks: {
              color: t.muted,
              font: { family: t.fontSans, size: 11, weight: '600' },
              callback: v => isVol ? formatPhpCompact(v) : `${v}%`
            }
          }
        }
      }
    });
  }

  function renderForecastTrendChart(canvas, opts) {
    if (!canvas || typeof Chart === 'undefined') return null;
    const series = Array.isArray(opts.series) ? opts.series : [];
    const metric = opts.metric || 'revenue'; // 'revenue' | 'orders'
    const viewMode = opts.viewMode || 'combined'; // 'combined' | 'actual' | 'expected'
    const band = opts.band || {};
    const cutoffKey = opts.cutoffKey || null;
    const cutoffLabel = opts.cutoffLabel || 'Cutoff';
    const t = opts.theme || getThemeTokens(canvas.closest('#predictiveModal'));

    const labels = series.map(p => p.label || p.key);
    const isRev = metric === 'revenue';
    const actField = isRev ? 'actual_revenue' : 'actual_orders';
    const expField = isRev ? 'expected_revenue' : 'expected_orders';

    const showActual = viewMode === 'combined' || viewMode === 'actual';
    const showExpected = viewMode === 'combined' || viewMode === 'expected';
    const showBand = showExpected && isRev && band && band.available && series.some(p => p.lower_revenue !== null && p.upper_revenue !== null);

    const datasets = [];
    if (showBand) {
      datasets.push({
        label: '__band_lower',
        data: series.map(p => p.lower_revenue !== null && p.lower_revenue !== undefined ? Number(p.lower_revenue) : null),
        borderColor: 'transparent',
        backgroundColor: 'transparent',
        pointRadius: 0,
        pointHoverRadius: 0,
        fill: false,
        tension: 0.15,
        spanGaps: false
      });
      datasets.push({
        label: '__band_upper',
        data: series.map(p => p.upper_revenue !== null && p.upper_revenue !== undefined ? Number(p.upper_revenue) : null),
        borderColor: withAlpha(t.caramel, 0.25),
        borderWidth: 1,
        backgroundColor: withAlpha(t.caramel, 0.13),
        pointRadius: 0,
        pointHoverRadius: 0,
        fill: '-1',
        tension: 0.15,
        spanGaps: false
      });
    }

    if (showExpected) {
      datasets.push({
        label: isRev ? 'Expected Sales (₱)' : 'Expected Orders',
        data: series.map(p => p[expField] !== null && p[expField] !== undefined ? Number(p[expField]) : null),
        borderColor: t.caramel,
        backgroundColor: showBand ? 'transparent' : withAlpha(t.caramel, 0.1),
        borderDash: [6, 4],
        borderWidth: 2.5,
        fill: !showBand,
        tension: 0.15,
        spanGaps: false,
        pointRadius: series.length > 35 ? 2 : 3.5,
        pointHoverRadius: 6,
        pointBackgroundColor: t.caramel
      });
    }

    if (showActual) {
      const actualVals = series.map(p => p[actField] !== null && p[actField] !== undefined ? Number(p[actField]) : null);
      datasets.push({
        label: isRev ? 'Actual Sales (₱)' : 'Actual Orders',
        data: actualVals,
        borderColor: t.green,
        backgroundColor: withAlpha(t.green, 0.1),
        borderWidth: 2.8,
        fill: false,
        tension: 0.15,
        spanGaps: false,
        pointRadius: series.map((p, idx) => {
          if (actualVals[idx] === null) return 0;
          const prevNull = idx === 0 || actualVals[idx - 1] === null;
          const nextNull = idx === actualVals.length - 1 || actualVals[idx + 1] === null;
          if (prevNull && nextNull) return 5.5; // Always show isolated point clearly
          return series.length > 35 ? 2.5 : 4;
        }),
        pointHoverRadius: 6.5,
        pointStyle: series.map(p => p.status === 'partial' ? 'rectRot' : 'circle'),
        pointBackgroundColor: series.map(p => p.status === 'partial' ? t.amber : t.green),
        pointBorderColor: t.surfaceCard,
        pointBorderWidth: 1.5
      });
    }

    const cutoffIdx = cutoffKey ? series.findIndex(p => p.key === cutoffKey) : -1;
    const cutoffDividerPlugin = {
      id: 'cfCutoffDivider',
      afterDraw(chart) {
        if (cutoffIdx < 0) return;
        const xScale = chart.scales.x;
        const { top, bottom } = chart.chartArea;
        if (!xScale || !Number.isFinite(top) || !Number.isFinite(bottom)) return;
        const x = xScale.getPixelForValue(cutoffIdx);
        if (!Number.isFinite(x)) return;
        const { ctx } = chart;
        ctx.save();
        ctx.beginPath();
        ctx.setLineDash([4, 4]);
        ctx.strokeStyle = t.muted;
        ctx.lineWidth = 1.5;
        ctx.moveTo(x, top);
        ctx.lineTo(x, bottom);
        ctx.stroke();

        ctx.setLineDash([]);
        ctx.font = `700 10.5px ${t.fontSans}`;
        const tw = ctx.measureText(cutoffLabel).width + 12;
        const bx = Math.min(Math.max(x - tw / 2, chart.chartArea.left), chart.chartArea.right - tw);
        ctx.fillStyle = t.isDark ? '#2C211A' : '#FFFFFF';
        ctx.strokeStyle = t.line;
        ctx.lineWidth = 1;
        ctx.fillRect(bx, top + 4, tw, 18);
        ctx.strokeRect(bx, top + 4, tw, 18);
        ctx.fillStyle = t.ink;
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.fillText(cutoffLabel, bx + tw / 2, top + 13);
        ctx.restore();
      }
    };

    return new Chart(canvas.getContext('2d'), {
      type: 'line',
      data: { labels, datasets },
      plugins: [cutoffDividerPlugin],
      options: {
        responsive: true,
        maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false },
        plugins: {
          legend: {
            position: 'top',
            labels: {
              color: t.ink,
              boxWidth: 14,
              font: { family: t.fontSans, size: 12, weight: '600' },
              filter: item => !String(item.text || '').startsWith('__band_')
            },
            onClick(e, legendItem, legend) {
              const ci = legend.chart;
              const idx = legendItem.datasetIndex;
              const ds = ci.data.datasets[idx];
              const isVisible = ci.isDatasetVisible(idx);
              if (isVisible) {
                ci.hide(idx);
              } else {
                ci.show(idx);
              }
              if (ds && String(ds.label || '').startsWith('Expected')) {
                ci.data.datasets.forEach((d, dIdx) => {
                  if (String(d.label || '').startsWith('__band_')) {
                    if (isVisible) ci.hide(dIdx);
                    else ci.show(dIdx);
                  }
                });
              }
              ci.update();
            }
          },
          tooltip: {
            backgroundColor: t.isDark ? '#140E0A' : '#2C1E16',
            titleColor: '#FAF7F2',
            bodyColor: '#FAF7F2',
            padding: 10,
            cornerRadius: 8,
            filter: item => !String(item.dataset.label || '').startsWith('__band_'),
            callbacks: {
              label(ctx) {
                const v = ctx.parsed.y;
                if (v === null || v === undefined) return `${ctx.dataset.label}: Null (Not Observed)`;
                return isRev ? `${ctx.dataset.label}: ${money(v)}` : `${ctx.dataset.label}: ${Math.round(v).toLocaleString()}`;
              },
              afterBody(items) {
                if (!items.length) return [];
                const pt = series[items[0].dataIndex];
                if (!pt) return [];
                const notes = [`Bucket status: ${statusReadable(pt.status)}`];
                if (showBand && pt.lower_revenue !== null && pt.upper_revenue !== null) {
                  notes.push(`Typical error range (± daily RMSE): ${money(pt.lower_revenue)} – ${money(pt.upper_revenue)}`);
                }
                if (pt.variance_unavailable_reason) {
                  notes.push(pt.variance_unavailable_reason);
                }
                return notes;
              }
            }
          }
        },
        scales: {
          x: {
            grid: { display: false },
            ticks: {
              color: t.muted,
              autoSkip: true,
              maxRotation: 0,
              maxTicksLimit: 12,
              font: { family: t.fontSans, size: 11, weight: '600' }
            }
          },
          y: {
            beginAtZero: true,
            grid: { color: withAlpha(t.line, 0.7) },
            ticks: {
              color: t.muted,
              precision: isRev ? undefined : 0,
              font: { family: t.fontSans, size: 11, weight: '600' },
              callback: v => isRev ? formatPhpCompact(v) : Number(v).toLocaleString()
            }
          }
        }
      }
    });
  }

  function renderForecastResidualChart(canvas, opts) {
    if (!canvas || typeof Chart === 'undefined') return null;
    const series = Array.isArray(opts.series) ? opts.series : [];
    const metric = opts.metric || 'revenue'; // 'revenue' | 'orders'
    const t = opts.theme || getThemeTokens(canvas.closest('#predictiveModal'));
    const isRev = metric === 'revenue';

    const labels = series.map(p => p.label || p.key);
    const residuals = series.map(p => {
      const act = isRev ? p.actual_revenue : p.actual_orders;
      const cmpExp = isRev ? p.expected_comparable_revenue : p.expected_comparable_orders;
      if (act === null || act === undefined || cmpExp === null || cmpExp === undefined) return null;
      return Number((Number(act) - Number(cmpExp)).toFixed(isRev ? 2 : 0));
    });

    const validAbs = residuals.filter(v => v !== null).map(v => Math.abs(v));
    const maxAbs = validAbs.length ? Math.max(...validAbs) : (isRev ? 100 : 5);
    const symBound = Math.ceil(Math.max(maxAbs * 1.15, isRev ? 10 : 1));

    return new Chart(canvas.getContext('2d'), {
      type: 'bar',
      data: {
        labels,
        datasets: [{
          label: isRev ? 'Residual (Actual - Expected ₱)' : 'Residual (Actual - Expected Orders)',
          data: residuals,
          backgroundColor: residuals.map(v => v === null ? 'transparent' : (v >= 0 ? withAlpha(t.green, 0.82) : withAlpha(t.red, 0.82))),
          borderColor: residuals.map(v => v === null ? 'transparent' : (v >= 0 ? t.green : t.red)),
          borderWidth: 1.5,
          borderRadius: 4,
          maxBarThickness: 32
        }]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false },
        plugins: {
          legend: { display: false },
          tooltip: {
            backgroundColor: t.isDark ? '#140E0A' : '#2C1E16',
            titleColor: '#FAF7F2',
            bodyColor: '#FAF7F2',
            padding: 10,
            cornerRadius: 8,
            callbacks: {
              label(ctx) {
                const pt = series[ctx.dataIndex];
                const v = ctx.parsed.y;
                if (v === null || v === undefined) {
                  return pt && pt.variance_unavailable_reason
                    ? `Unavailable: ${pt.variance_unavailable_reason}`
                    : 'Residual: Not comparable / future';
                }
                const sign = v > 0 ? '+' : (v < 0 ? '-' : '');
                const formatted = isRev ? `${sign}${money(Math.abs(v))}` : `${sign}${Math.abs(Math.round(v)).toLocaleString()} orders`;
                return `Residual (Actual - Expected): ${formatted}`;
              }
            }
          }
        },
        scales: {
          x: {
            grid: { display: false },
            ticks: {
              color: t.muted,
              autoSkip: true,
              maxRotation: 0,
              maxTicksLimit: 12,
              font: { family: t.fontSans, size: 11, weight: '600' }
            }
          },
          y: {
            min: -symBound,
            max: symBound,
            grid: {
              color(ctx) {
                return ctx.tick && ctx.tick.value === 0 ? t.ink : withAlpha(t.line, 0.6);
              },
              lineWidth(ctx) {
                return ctx.tick && ctx.tick.value === 0 ? 1.8 : 1;
              }
            },
            ticks: {
              color: t.muted,
              precision: isRev ? undefined : 0,
              font: { family: t.fontSans, size: 11, weight: '600' },
              callback(v) {
                const n = Number(v);
                const sign = n > 0 ? '+' : (n < 0 ? '-' : '');
                return isRev ? `${sign}${formatPhpCompact(Math.abs(n))}` : `${sign}${Math.abs(Math.round(n)).toLocaleString()}`;
              }
            }
          }
        }
      }
    });
  }

  function renderInsightsGrid(container, insights) {
    if (!container) return;
    container.textContent = '';
    const list = Array.isArray(insights) ? insights : [];
    if (!list.length) return;

    const iconFor = (sev) => sev === 'positive' ? '▲' : (sev === 'warning' ? '!' : (sev === 'muted' ? '•' : 'i'));
    const stageLabelFor = (ins) => {
      const raw = String(ins.stage || '').toLowerCase();
      if (raw === 'prescriptive') return 'Prescriptive';
      if (raw === 'predictive') return 'Predictive';
      if (raw === 'diagnostic') return 'Diagnostic';
      return 'Descriptive';
    };
    const desktopCols = list.length <= 3
      ? list.length
      : (list.length === 5 || list.length === 6 ? 3 : 4);
    const desktopRem = list.length % desktopCols;
    const isOddCount = list.length % 2 === 1;

    const grid = h('div', {
      class: 'cf-insights-grid',
      dataset: { cols: String(desktopCols) }
    },
      list.map((ins, idx) => {
        const isLast = idx === list.length - 1;
        const spanClasses = [];
        if (isLast && desktopCols > 1 && desktopRem === desktopCols - 1) {
          spanClasses.push('is-span-2');
        } else if (isLast && desktopCols > 2 && desktopRem === 1) {
          spanClasses.push('is-span-full');
        }
        if (isLast && isOddCount) {
          spanClasses.push('is-odd-last');
        }
        const sev = ins.severity || 'info';
        const stLabel = stageLabelFor(ins);
        const stKey = stLabel.toLowerCase();
        return h('article', {
          class: `cf-insight-card sev-${sev}${spanClasses.length ? ' ' + spanClasses.join(' ') : ''}`,
          'aria-label': ins.title || 'Analytics insight'
        },
          h('div', { class: 'cf-insight-head' },
            h('div', { class: 'cf-insight-title-wrap' },
              h('span', { class: 'cf-insight-icon', 'aria-hidden': 'true', text: iconFor(sev) }),
              h('strong', { class: 'cf-insight-title', text: ins.title || 'Insight' })
            ),
            h('div', { class: 'cf-insight-badges' },
              h('span', { class: `cf-insight-stage stage-${stKey}`, text: stLabel }),
              !ins.available ? h('span', { class: 'cf-insight-badge', text: 'Unavailable' }) : null
            )
          ),
          h('p', { class: 'cf-insight-msg', text: ins.message || '' }),
          (!ins.available && ins.reason)
            ? h('span', { class: 'cf-insight-reason', text: `Reason: ${ins.reason}` })
            : null
        );
      })
    );
    container.append(grid);
  }

  window.CafeFlow.analytics = {
    withAlpha,
    getThemeTokens,
    createChartRegistry,
    formatPhpCompact,
    statusReadable,
    renderSalesTrendChart,
    renderTopProductsHorizontalChart,
    renderPaymentDonutChart,
    renderPaymentMixChart,
    renderForecastTrendChart,
    renderForecastResidualChart,
    renderInsightsGrid
  };
})();
