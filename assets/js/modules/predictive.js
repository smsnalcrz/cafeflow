/**
 * CafeFlow POS — Predictive Machine Learning Analytics Module v3.0
 * ----------------------------------------------------------------
 * Simplified, executive-level demand forecasting dashboard for DK Cafe.
 *
 * Primary Forecasting Areas:
 *   1. Predicted Sales (Expected vs. Actual revenue, orders, AOV, variance)
 *   2. Products Sold (Expected units, demand ranking, share %, actual units)
 *   3. Materials / Ingredients Consumed (Recipe-driven raw ingredient burn,
 *      stockout projection, health badges)
 *   4. Peak Demand Intelligence (Peak hours, peak days, peak months)
 *   5. Model Evaluation (Outlier winsorization, chronological hold-out audit)
 *
 * Graph System:
 *   Unified Expected vs. Actual chart across all 4 horizons (Daily, 7-Day,
 *   Month, Year) with EXACTLY TWO primary datasets: Expected and Actual.
 *
 * RBAC: Strictly restricted to Store Managers.
 */
'use strict';

window.CafeFlow = window.CafeFlow || {};

(() => {
  const { $, $$, money, h, toast, emptyState, pad2, toIsoDate, parseIsoDate, addDays, addMonths } = window.CafeFlow.utils;
  const currentUser = (window.CafeFlow.config && window.CafeFlow.config.currentUser) || window.CafeFlowUser || { role: 'barista' };
  const api = window.CafeFlow.api;

  /* ------------------------------------------------------------------ *
   *  Predictive Horizon State
   * ------------------------------------------------------------------ */
  const now = new Date();
  const tomorrow = addDays(now, 1);
  const nextMonth = addMonths(now.getFullYear(), now.getMonth(), 1);

  let _predPeriod       = 'daily'; // 'daily' | '7days' | 'month' | 'year'
  let _targetDate       = toIsoDate(tomorrow);
  let _startDate7       = toIsoDate(tomorrow);
  let _targetMonth      = `${nextMonth.year}-${pad2(nextMonth.month + 1)}`;
  let _targetYear       = now.getFullYear();
  let _availablePredYears = [now.getFullYear()];

  function syncYearPickerOptions() {
    const yPicker = $('#predYearPicker');
    if (!yPicker) return;
    const curY = now.getFullYear();
    const minY = Math.min(curY, ..._availablePredYears.map(Number));
    const endY = Math.max(curY + 3, 2035);
    const firstOptY = yPicker.options.length > 0 ? parseInt(yPicker.options[0].value, 10) : null;
    if (yPicker.children.length === 0 || firstOptY !== minY) {
      yPicker.innerHTML = '';
      for (let y = minY; y <= endY; y++) {
        const opt = document.createElement('option');
        opt.value = String(y);
        opt.textContent = `Year ${y} (Full Forecast)`;
        yPicker.appendChild(opt);
      }
    }
    if (_targetYear < minY) _targetYear = minY;
    yPicker.value = String(_targetYear);
  }

  let _activeData       = null; // Cached API response
  let _forecastChart    = null; // Unified Expected vs. Actual Chart.js instance
  let _predReqSeq       = 0;    // Monotonic request token to prevent stale async race conditions
  let _exportInFlight   = false;

  let _chartView            = 'expected'; // 'expected' | 'actual' | 'compare'
  let _showDetailedProducts = false;
  let _showDetailedMaterials= false;
  let _showDetailedHours    = false;
  let _showMethodDetails    = false;

  let _prodFilterQuery  = '';
  let _matFilterQuery   = '';

  /* ------------------------------------------------------------------ *
   *  Formatting & Display Helpers
   * ------------------------------------------------------------------ */
  function formatSignedPct(val) {
    if (val === null || val === undefined || Number.isNaN(Number(val))) return 'Unavailable';
    const num = Number(val);
    if (num > 0) return `+${num}%`;
    if (num < 0) return `${num}%`;
    return '0%';
  }

  function formatSignedMoney(val) {
    if (val === null || val === undefined || Number.isNaN(Number(val))) return 'Unavailable';
    const num = Number(val);
    if (num > 0) return `+${money(num)}`;
    return money(num);
  }

  function renderSectionHeader(title, subtitle, rightEl = null) {
    return h('div', { class: 'chart-panel-head pred-section-head' },
      h('div', { class: 'chart-panel-title-wrap' },
        h('span', { class: 'chart-panel-title', text: title }),
        subtitle ? h('span', { class: 'chart-panel-subtitle', text: subtitle }) : null
      ),
      rightEl
    );
  }

  /* ------------------------------------------------------------------ *
   *  Color Palette & Theme Helpers
   * ------------------------------------------------------------------ */
  function getPredChartColors() {
    const isDark = (document.documentElement.getAttribute('data-theme') === 'dark') || document.body.classList.contains('dark-mode');
    return {
      isDark,
      // Dataset 1: Expected Projections (Warm Caramel)
      caramel: isDark ? '#D98F5E' : '#C87D4B',
      caramelSoft: isDark ? 'rgba(217, 143, 94, 0.28)' : 'rgba(200, 125, 75, 0.18)',
      caramelPale: isDark ? 'rgba(217, 143, 94, 0.08)' : 'rgba(200, 125, 75, 0.05)',
      // Dataset 2: Actual Recorded Sales (Emerald Forest)
      green: isDark ? '#389B72' : '#2E7D5B',
      greenSoft: isDark ? 'rgba(56, 155, 114, 0.35)' : 'rgba(46, 125, 91, 0.22)',
      // Interface Tokens
      text: isDark ? '#FAF7F2' : '#2C1E16',
      muted: isDark ? '#B8A89A' : '#6F5E53',
      grid: isDark ? 'rgba(250, 247, 242, 0.08)' : 'rgba(44, 30, 22, 0.08)',
      tooltipBg: isDark ? '#1F150F' : '#2C1E16',
      tooltipBorder: isDark ? '#3D2A1F' : 'rgba(255, 255, 255, 0.15)',
      cardBg: isDark ? '#2C211A' : '#FFFFFF',
      surface: isDark ? '#221913' : '#FAF7F2'
    };
  }

  function destroyAllPredCharts() {
    if (_forecastChart) {
      try { _forecastChart.destroy(); } catch (_) {}
      _forecastChart = null;
    }
  }

  /* ------------------------------------------------------------------ *
   *  Core Predictive View Loader
   * ------------------------------------------------------------------ */
  async function loadPredictiveView() {
    if (currentUser.role !== 'manager') {
      toast('Access denied: Predictive Analytics is reserved for Managers.', 'error');
      return;
    }

    const container = $('#predictiveBody');
    if (!container) return;

    container.innerHTML = '<div style="padding: 40px; text-align: center; color: var(--muted); font-size: 14px;">Generating machine learning forecast from historical transaction data...</div>';

    // Update contextual pickers in toolbar
    const dailyGrp = $('#predDailyPickerGroup');
    if (dailyGrp) dailyGrp.hidden = (_predPeriod !== 'daily');

    const sevenGrp = $('#pred7DayPickerGroup');
    if (sevenGrp) sevenGrp.hidden = (_predPeriod !== '7days');

    const monthGrp = $('#predMonthPickerGroup');
    if (monthGrp) monthGrp.hidden = (_predPeriod !== 'month');

    const yearGrp  = $('#predYearPickerGroup');
    if (yearGrp) yearGrp.hidden = (_predPeriod !== 'year');

    // Sync input values
    const dPicker = $('#predDatePicker');
    if (dPicker && dPicker.value !== _targetDate) dPicker.value = _targetDate;

    const s7Picker = $('#pred7DayPicker');
    if (s7Picker && s7Picker.value !== _startDate7) s7Picker.value = _startDate7;

    const mPicker = $('#predMonthPicker');
    if (mPicker && mPicker.value !== _targetMonth) mPicker.value = _targetMonth;

    syncYearPickerOptions();

    // Update active tab button in #predPeriodSeg
    $$('#predPeriodSeg button').forEach(btn => {
      btn.classList.toggle('on', btn.dataset.predPeriod === _predPeriod);
    });

    // Build API query URL
    let apiUrl = `api/predictive_api.php?mode=${_predPeriod}`;
    if (_predPeriod === 'daily') {
      apiUrl += `&date=${encodeURIComponent(_targetDate)}`;
    } else if (_predPeriod === '7days') {
      apiUrl += `&start_date=${encodeURIComponent(_startDate7)}`;
    } else if (_predPeriod === 'month') {
      apiUrl += `&month=${encodeURIComponent(_targetMonth)}`;
    } else if (_predPeriod === 'year') {
      apiUrl += `&year=${encodeURIComponent(_targetYear)}`;
    }

    const reqId = ++_predReqSeq;
    const recalcBtn = $('#predRecalculateBtn');
    if (recalcBtn) recalcBtn.disabled = true;

    try {
      const data = await api(apiUrl);
      if (reqId !== _predReqSeq) return; // Discard stale out-of-order response
      if (!data || !data.success) {
        throw new Error(data && data.error ? data.error : 'Failed to retrieve predictive data.');
      }
      _activeData = data;
      renderPredictiveDashboard(container, data);
    } catch (err) {
      if (reqId !== _predReqSeq) return;
      container.innerHTML = '';
      container.append(emptyState({
        icon: '',
        title: 'Predictive Model Offline',
        desc: err.message || 'Unable to generate sales forecast. Please verify transaction records.',
        compact: true
      }));
    } finally {
      if (reqId === _predReqSeq && recalcBtn) {
        recalcBtn.disabled = false;
      }
    }
  }

  /* ------------------------------------------------------------------ *
   *  Render Business-Oriented Predictive Dashboard (7 Logical Sections)
   * ------------------------------------------------------------------ */
  function renderPredictiveDashboard(container, data) {
    destroyAllPredCharts();
    container.innerHTML = '';

    const renderReqSeq = _predReqSeq;
    const period = data.period || {};
    const salesF = data.sales_forecast || {};
    const evalData = data.model_evaluation || {};
    if (Array.isArray(evalData.available_years) && evalData.available_years.length) {
      _availablePredYears = evalData.available_years;
      syncYearPickerOptions();
    }

    // Update toolbar status & picker badges
    const statusEl = $('#predStatusPeriod');
    if (statusEl) {
      statusEl.textContent = `${period.label || 'Forecast'}`;
    }

    const dailyBadge = $('#predDailyBadge');
    if (dailyBadge && _predPeriod === 'daily') {
      const hasRecorded = (salesF.actual_sales !== null && salesF.actual_sales !== undefined);
      dailyBadge.textContent = period.is_today
        ? 'Today (Live)'
        : (period.is_past ? 'Historical Date' : (hasRecorded ? 'Recorded Date' : 'Forecast Date'));
    }
    const sevenBadge = $('#pred7DayBadge');
    if (sevenBadge && _predPeriod === '7days' && period.start_date && period.end_date) {
      const sDt = parseIsoDate(period.start_date);
      const eDt = parseIsoDate(period.end_date);
      const fmt = (d) => d.toLocaleDateString('en-US', { month: 'short', day: 'numeric' });
      sevenBadge.textContent = `${fmt(sDt)} – ${fmt(eDt)}`;
    }
    const monthBadge = $('#predMonthBadge');
    if (monthBadge && _predPeriod === 'month') {
      monthBadge.textContent = period.start_date ? period.start_date.slice(0, 7) : 'Monthly Horizon';
    }
    const yearBadge = $('#predYearBadge');
    if (yearBadge && _predPeriod === 'year') {
      yearBadge.textContent = `${period.days_count ?? 365} Days`;
    }

    // 1. Sales Forecast Overview & 2. Sales Trend Visualization
    renderPredictedSalesSection(container, data, renderReqSeq);

    // 3. Understanding the Forecast ("How is the forecast calculated?")
    renderForecastExplanationSection(container, evalData);

    // 4. Peak Sales Periods
    renderPeakDemandSection(container, data);

    // 5. Product Demand Forecast
    renderProductsSoldSection(container, data.products_sold || {});

    // 6. Inventory and Ingredient Forecast
    renderMaterialsConsumedSection(container, data.materials_consumed || {});

    // 7. Forecast Method and Reliability
    renderModelAuditSection(container, evalData);
  }

  /* ------------------------------------------------------------------ *
   *  Section 1 & 2: Sales Forecast Overview + Sales Trend Chart Views
   * ------------------------------------------------------------------ */
  function renderPredictedSalesSection(container, data, renderReqSeq) {
    const salesF = data.sales_forecast || {};
    const period = data.period || {};
    const expSales = Number(salesF.expected_sales || 0);
    const expOrders = Number(salesF.expected_orders || 0);
    const expAov = Number(salesF.expected_aov || 0);
    const actSales = salesF.actual_sales;
    const actOrders = salesF.actual_orders;
    const varAmt = salesF.variance_amount;
    const varPct = salesF.variance_pct;
    const expToDate = salesF.expected_to_date;

    const hasActuals = (actSales !== null && actSales !== undefined);
    const hasVariance = hasActuals && (varAmt !== null && varAmt !== undefined);

    const overviewWrap = h('section', { class: 'pred-section' });
    overviewWrap.append(h('div', { class: 'pred-section-bar' },
      h('h3', { class: 'pred-section-heading', text: 'Sales Forecast Overview' }),
      h('span', {
        class: 'pred-section-meta',
        text: `${period.label || 'Selected period'} · ${Number(period.days_count || 1)} ${Number(period.days_count || 1) === 1 ? 'day' : 'days'}`
      })
    ));

    let actSalesValText = 'No recorded sales';
    let actSalesSubText = 'No completed sales recorded for this period';
    if (hasActuals) {
      actSalesValText = money(actSales);
      actSalesSubText = `${Number(actOrders || 0).toLocaleString()} completed orders recorded`;
    }

    let vsValText = 'Unavailable';
    let vsSubText = 'No recorded sales available for comparison';
    let vsBadge = h('span', { class: 'pred-var-pill neutral', text: 'No Actuals' });

    if (hasVariance) {
      const varNum = Number(varAmt);
      const pctText = (varPct !== null && varPct !== undefined) ? ` (${formatSignedPct(varPct)})` : '';
      vsValText = `${formatSignedMoney(varNum)}${pctText}`;

      let statusLabel = 'Matched forecast';
      let badgeClass = 'neutral';
      if (varNum > 0.005) {
        statusLabel = 'Above forecast';
        badgeClass = 'positive';
      } else if (varNum < -0.005) {
        statusLabel = 'Below forecast';
        badgeClass = 'negative';
      }
      vsBadge = h('span', { class: `pred-var-pill ${badgeClass}`, text: statusLabel });

      const isOngoingComparison = (expToDate !== null && expToDate !== undefined && Math.abs(Number(expToDate) - expSales) > 0.5);
      vsSubText = isOngoingComparison
        ? `Compared vs. ${money(expToDate)} expected to date (ongoing period)`
        : `Compared vs. ${money(expSales)} expected for this period`;
    }

    const kpiGrid = h('div', { class: 'pred-kpi-grid' },
      h('div', { class: 'pred-kpi-card hero' },
        h('span', { class: 'kpi-label', text: 'Expected Sales' }),
        h('span', { class: 'kpi-val', text: money(expSales) }),
        h('span', { class: 'kpi-sub', text: `${expOrders.toLocaleString()} expected orders` })
      ),
      h('div', { class: 'pred-kpi-card' },
        h('span', { class: 'kpi-label', text: 'Actual Sales' }),
        h('span', { class: 'kpi-val', text: actSalesValText }),
        h('span', { class: 'kpi-sub', text: actSalesSubText })
      ),
      h('div', { class: 'pred-kpi-card' },
        h('span', { class: 'kpi-label', text: 'Expected Average Order Value' }),
        h('span', { class: 'kpi-val', text: money(expAov) }),
        h('span', { class: 'kpi-sub', text: 'Estimated average spending per customer order' })
      ),
      h('div', { class: 'pred-kpi-card' },
        h('div', { class: 'pred-kpi-top-row' },
          h('span', { class: 'kpi-label', text: 'Sales vs. Forecast' }),
          vsBadge
        ),
        h('span', { class: 'kpi-val pred-kpi-val-sm', text: vsValText }),
        h('span', { class: 'kpi-sub', text: vsSubText })
      )
    );
    overviewWrap.append(kpiGrid);
    container.append(overviewWrap);

    // Section 2: Sales Trend Visualization
    const points = salesF.chart_points || [];
    let chartTitle = 'Hourly Sales Trend';
    let chartSubtitle = 'Displayed chart coverage: 6:00 AM – 10:00 PM hourly breakdown. Daily KPI totals include all completed transactions.';
    if (_predPeriod === '7days') {
      chartTitle = '7-Day Sales Trend';
      chartSubtitle = 'Daily sales across the selected 7-day window.';
    } else if (_predPeriod === 'month') {
      chartTitle = 'Daily Sales Trend';
      chartSubtitle = `Daily progression for ${period.label || 'selected month'}.`;
    } else if (_predPeriod === 'year') {
      chartTitle = 'Monthly Sales Trend';
      chartSubtitle = `Twelve-month view for ${period.label || 'selected year'}.`;
    }

    const chartCard = h('div', { class: 'pred-chart-card' });
    const chartBody = h('div', { class: 'pred-chart-body' });
    const canvas = h('canvas', { 'aria-label': `${chartTitle} chart` });
    const emptyEl = h('div', {
      class: 'pred-chart-empty',
      hidden: true,
      text: 'No actual sales have been recorded for this period.'
    });
    chartBody.append(canvas, emptyEl);

    const viewButtons = [
      { id: 'expected', label: 'Expected' },
      { id: 'actual',   label: 'Actual' },
      { id: 'compare',  label: 'Compare' }
    ].map(opt => h('button', {
      type: 'button',
      class: _chartView === opt.id ? 'on' : '',
      dataset: { chartView: opt.id },
      'aria-pressed': _chartView === opt.id ? 'true' : 'false',
      text: opt.label,
      onclick: () => {
        if (_chartView === opt.id) return;
        _chartView = opt.id;
        syncChartViewButtons(chartViewSeg);
        applyChartViewMode(canvas, emptyEl, points, salesF);
      }
    }));

    const chartViewSeg = h('div', {
      class: 'seg pred-chart-view-seg',
      role: 'group',
      'aria-label': 'Sales chart view'
    }, ...viewButtons);

    chartCard.append(renderSectionHeader(chartTitle, chartSubtitle, chartViewSeg));
    chartCard.append(chartBody);
    container.append(chartCard);

    requestAnimationFrame(() => {
      if (renderReqSeq !== _predReqSeq || !canvas.isConnected) return;
      renderUnifiedChart(canvas, points, salesF, emptyEl);
    });
  }

  function syncChartViewButtons(segEl) {
    if (!segEl) return;
    segEl.querySelectorAll('button[data-chart-view]').forEach(btn => {
      const active = btn.dataset.chartView === _chartView;
      btn.classList.toggle('on', active);
      btn.setAttribute('aria-pressed', active ? 'true' : 'false');
    });
  }

  function hasRecordedChartActuals(points) {
    return Array.isArray(points) && points.some(p => p.actual !== null && p.actual !== undefined);
  }

  function applyChartViewMode(canvas, emptyEl, points, salesF) {
    if (!points || points.length === 0) {
      if (canvas) canvas.hidden = true;
      if (emptyEl) {
        emptyEl.textContent = 'No forecast data points available for this period.';
        emptyEl.hidden = false;
      }
      return;
    }

    const hasActualPts = hasRecordedChartActuals(points);
    if (_chartView === 'actual' && !hasActualPts) {
      if (canvas) canvas.hidden = true;
      if (emptyEl) {
        emptyEl.textContent = 'No actual sales have been recorded for this period.';
        emptyEl.hidden = false;
      }
      return;
    }

    if (emptyEl) emptyEl.hidden = true;
    if (canvas) canvas.hidden = false;

    if (_forecastChart && _forecastChart.data && Array.isArray(_forecastChart.data.datasets) && _forecastChart.data.datasets.length >= 2) {
      _forecastChart.data.datasets[0].hidden = (_chartView === 'actual');
      _forecastChart.data.datasets[1].hidden = (_chartView === 'expected');
      _forecastChart.update('none');
    }
  }

  /* ------------------------------------------------------------------ *
   *  Unified Chart.js Implementation: Exactly 2 Datasets
   * ------------------------------------------------------------------ */
  function renderUnifiedChart(canvas, points, salesF = {}, emptyEl = null) {
    destroyAllPredCharts();
    if (!canvas || !window.Chart) return;
    if (!points || points.length === 0) {
      canvas.hidden = true;
      if (emptyEl) {
        emptyEl.textContent = 'No forecast data points available for this period.';
        emptyEl.hidden = false;
      }
      return;
    }

    const ctx = canvas.getContext('2d');
    const colors = getPredChartColors();
    const labels = points.map(p => p.label);
    const expectedData = points.map(p => p.expected);
    const actualData = points.map(p => p.actual); // null for future/unrecorded dates
    const isBar = (_predPeriod === 'daily' || _predPeriod === 'year');

    _forecastChart = new window.Chart(ctx, {
      type: isBar ? 'bar' : 'line',
      data: {
        labels: labels,
        datasets: [
          {
            label: 'Expected Sales',
            data: expectedData,
            hidden: (_chartView === 'actual'),
            borderColor: colors.caramel,
            backgroundColor: isBar ? colors.caramelSoft : colors.caramelPale,
            borderWidth: 2.5,
            fill: !isBar,
            tension: 0.35,
            pointRadius: (_predPeriod === 'month') ? 2.5 : 4,
            pointHoverRadius: 6,
            pointBackgroundColor: colors.caramel,
            maxBarThickness: 40,
            order: 2
          },
          {
            label: 'Actual Sales',
            data: actualData,
            hidden: (_chartView === 'expected'),
            borderColor: colors.green,
            backgroundColor: isBar ? 'rgba(56, 155, 114, 0.45)' : 'rgba(56, 155, 114, 0.15)',
            borderWidth: 2.5,
            fill: false,
            tension: 0.35,
            pointRadius: (_predPeriod === 'month') ? 2.5 : 4,
            pointHoverRadius: 6,
            pointBackgroundColor: colors.green,
            spanGaps: false, // Unrecorded future periods are never interpolated or zero-filled
            maxBarThickness: 40,
            order: 1
          }
        ]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        interaction: {
          mode: 'index',
          intersect: false
        },
        plugins: {
          legend: {
            display: true,
            position: 'top',
            labels: {
              color: colors.text,
              font: { family: "'Inter', system-ui, sans-serif", weight: '600', size: 13 },
              usePointStyle: true,
              boxWidth: 8,
              filter: (legendItem, chartData) => {
                if (_chartView === 'compare') return true;
                const ds = chartData.datasets && chartData.datasets[legendItem.datasetIndex];
                return ds ? !ds.hidden : true;
              }
            }
          },
          tooltip: {
            backgroundColor: colors.tooltipBg,
            titleColor: '#FFFFFF',
            bodyColor: '#FFFFFF',
            footerColor: '#FFFFFF',
            titleFont: { family: "'Inter', system-ui, sans-serif", size: 13, weight: '700' },
            bodyFont: { family: "'Inter', system-ui, sans-serif", size: 13, weight: '500' },
            borderColor: colors.tooltipBorder,
            borderWidth: 1,
            padding: 10,
            displayColors: true,
            boxPadding: 4,
            callbacks: {
              labelTextColor: () => '#FFFFFF',
              label: (context) => {
                const val = context.parsed.y;
                if (val === null || val === undefined) {
                  return `${context.dataset.label}: No transactions recorded`;
                }
                const pt = points[context.dataIndex] || {};
                if (context.dataset.label === 'Actual Sales' && pt.is_closed && Number(val) === 0) {
                  return 'Actual Sales: Store Closed (₱0.00)';
                }
                let ordText = '';
                if (context.dataset.label === 'Expected Sales' && pt.expected_orders) {
                  ordText = ` (~${pt.expected_orders} orders)`;
                } else if (context.dataset.label === 'Actual Sales' && pt.actual_orders !== null && pt.actual_orders !== undefined) {
                  ordText = ` (${pt.actual_orders} orders)`;
                }
                return `${context.dataset.label}: ${money(val)}${ordText}`;
              }
            }
          }
        },
        scales: {
          x: {
            grid: { color: colors.grid },
            ticks: {
              color: colors.muted,
              font: { family: "'Inter', system-ui, sans-serif", size: 12 },
              maxRotation: (_predPeriod === 'month') ? 45 : 0
            }
          },
          y: {
            grid: { color: colors.grid },
            ticks: {
              color: colors.muted,
              font: { family: "'Inter', system-ui, sans-serif", size: 12 },
              callback: (value) => '₱' + Number(value).toLocaleString()
            },
            beginAtZero: true
          }
        }
      }
    });

    applyChartViewMode(canvas, emptyEl, points, salesF);
  }

  /* ------------------------------------------------------------------ *
   *  Section 3: Understanding the Forecast ("How is the forecast calculated?")
   * ------------------------------------------------------------------ */
  function renderForecastExplanationSection(container, evalData) {
    const trainDays = (evalData.training_days !== null && evalData.training_days !== undefined) ? `${evalData.training_days}` : null;
    const baselineVal = (evalData.grand_daily_mean !== null && evalData.grand_daily_mean !== undefined) ? money(evalData.grand_daily_mean) : null;
    const paydayVal = (evalData.payday_lift_pct !== null && evalData.payday_lift_pct !== undefined) ? formatSignedPct(evalData.payday_lift_pct) : null;
    const weekendVal = (evalData.weekend_surge_pct !== null && evalData.weekend_surge_pct !== undefined) ? formatSignedPct(evalData.weekend_surge_pct) : null;
    const cutoffVal = evalData.observation_cutoff || null;

    const horizonNote = (_predPeriod === 'daily')
      ? 'For a single selected date, the forecast estimates operating-day sales before historical closure adjustments.'
      : 'For multi-day horizons (7-day, monthly, and yearly), daily estimates also account for historical monthly trading frequency.';

    const subtitleText = trainDays
      ? `Calibrated from ${trainDays} completed operating days${cutoffVal ? ` (records up to ${cutoffVal})` : ''}.`
      : 'Derived from historical completed transactions.';

    const sec = h('div', { class: 'pred-explain-section' },
      renderSectionHeader('How is the forecast calculated?', subtitleText),
      h('div', { class: 'pred-explain-intro' },
        h('p', {
          class: 'pred-explain-lead',
          text: `The system estimates future sales by analyzing historical sales records and recurring business patterns. It adjusts the historical sales baseline according to the selected period, recent sales trends, monthly demand, and payday-related spending patterns. ${horizonNote}`
        })
      ),
      h('div', { class: 'pred-explain-grid pred-factors-grid' },
        h('div', { class: 'pred-explain-card' },
          h('span', { class: 'pred-explain-title', text: 'Historical Sales Baseline' }),
          h('p', { class: 'pred-explain-desc', text: 'The adjusted average daily sales value used as the starting point for forecasting.' }),
          baselineVal ? h('span', { class: 'pred-factor-metric', text: `Baseline: ${baselineVal} / operating day` }) : null
        ),
        h('div', { class: 'pred-explain-card' },
          h('span', { class: 'pred-explain-title', text: 'Sales Patterns' }),
          h('p', { class: 'pred-explain-desc', text: 'Historical differences in sales across days of the week (Fri–Sun vs. Mon–Thu revenue) and months of the year.' }),
          weekendVal ? h('span', { class: 'pred-factor-metric', text: `Fri–Sun vs. Mon–Thu revenue: ${weekendVal}` }) : null
        ),
        h('div', { class: 'pred-explain-card' },
          h('span', { class: 'pred-explain-title', text: 'Recent Sales Trend' }),
          h('p', { class: 'pred-explain-desc', text: 'Recent changes in sales performance considered by the forecasting model.' }),
          h('span', { class: 'pred-factor-metric', text: 'Recent multi-week sales direction' })
        ),
        h('div', { class: 'pred-explain-card' },
          h('span', { class: 'pred-explain-title', text: 'Payday Sales Effect' }),
          h('p', { class: 'pred-explain-desc', text: 'The historical sales adjustment associated with the 15th, 30th, and 31st of the month.' }),
          paydayVal ? h('span', { class: 'pred-factor-metric', text: `Measured adjustment: ${paydayVal}` }) : null
        ),
        h('div', { class: 'pred-explain-card' },
          h('span', { class: 'pred-explain-title', text: 'Operating Frequency' }),
          h('p', { class: 'pred-explain-desc', text: 'Historical trading frequency considered by applicable multi-day forecast horizons.' }),
          h('span', {
            class: 'pred-factor-metric',
            text: _predPeriod === 'daily' ? 'Applied to 7-Day, Monthly, and Yearly horizons' : 'Included in this horizon total'
          })
        )
      )
    );

    container.append(sec);
  }

  /* ------------------------------------------------------------------ *
   *  Section 4: Peak Sales Periods (Hours, Days, Months)
   * ------------------------------------------------------------------ */
  function renderPeakDemandSection(container, data) {
    const peak = data.peak_demand || {};
    const period = data.period || {};
    const salesF = data.sales_forecast || {};

    const pHour = peak.peak_hour || {};
    const pDay  = peak.peak_day || {};
    const pMonth = peak.peak_month || {};

    // Core backend uses actual sales for Daily peak_hour when a non-today date has recorded sales
    const isActualDailyHour = (_predPeriod === 'daily') && (Boolean(period.is_past) || Boolean(period.is_future)) && Number(salesF.actual_sales || 0) > 0;

    const sec = h('section', { class: 'pred-section' });
    sec.append(h('div', { class: 'pred-section-bar' },
      h('h3', { class: 'pred-section-heading', text: 'Peak Sales Periods' }),
      h('span', { class: 'pred-section-meta', text: 'Use this information to prepare ingredients and plan staffing during periods of higher sales.' })
    ));

    const grid = h('div', { class: 'pred-peak-grid' });

    // 1. Peak Sales Hour
    const hourRanking = Array.isArray(pHour.ranking) ? pHour.ranking : [];
    const hourMetricPrefix = isActualDailyHour
      ? 'Recorded sales: '
      : (_predPeriod === 'daily' ? 'Expected sales: ' : 'Expected avg/day: ');

    const hourRankWrap = h('div', { class: 'pred-peak-ranking-wrap' });
    const renderHourRankList = () => {
      hourRankWrap.innerHTML = '';
      if (hourRanking.length === 0) return;
      const limit = _showDetailedHours ? 5 : 3;
      const rankList = h('div', { class: 'pred-peak-ranking' },
        ...hourRanking.slice(0, limit).map((r, idx) =>
          h('div', { class: 'pred-peak-rank-item' },
            h('span', { class: 'pred-peak-rank-hour', text: `#${idx + 1} ${r.window || r.label}` }),
            h('span', { class: 'pred-peak-rank-val', text: money(r.sales || 0) })
          )
        )
      );
      hourRankWrap.append(rankList);
      if (hourRanking.length > 3) {
        hourRankWrap.append(h('button', {
          type: 'button',
          class: 'pred-inline-toggle',
          text: _showDetailedHours ? 'Show top 3 hours' : 'Show top 5 hours',
          onclick: () => {
            _showDetailedHours = !_showDetailedHours;
            renderHourRankList();
          }
        }));
      }
    };
    renderHourRankList();

    const hourCard = h('div', { class: 'pred-peak-card' },
      h('div', { class: 'pred-peak-head' },
        h('span', { class: 'pred-peak-title', text: 'Peak Sales Hour' }),
        h('span', {
          class: `pred-peak-badge ${isActualDailyHour ? 'actual' : ''}`,
          text: isActualDailyHour ? 'Recorded Sales' : 'Expected Sales'
        })
      ),
      h('span', { class: 'pred-peak-highlight', text: pHour.label || 'No hourly data' }),
      h('div', { class: 'pred-peak-meta' },
        h('span', { text: `${hourMetricPrefix}${money(pHour.expected_sales || 0)}` })
      ),
      h('p', {
        class: 'pred-peak-sub',
        text: isActualDailyHour
          ? 'Highest recorded hourly sales for the selected date (ranked by sales revenue).'
          : 'Identifies the highest-sales period based on the available analytical data.'
      }),
      hourRankWrap
    );
    grid.append(hourCard);

    // 2. Selected Day / Peak Sales Day
    const dayTitle = (_predPeriod === 'daily') ? 'Selected Day' : 'Peak Sales Day';
    const dayHasActual = (pDay.actual_sales !== null && pDay.actual_sales !== undefined);
    const dayCard = h('div', { class: 'pred-peak-card' },
      h('div', { class: 'pred-peak-head' },
        h('span', { class: 'pred-peak-title', text: dayTitle }),
        h('span', { class: 'pred-peak-badge', text: pDay.day_name || 'N/A' })
      ),
      h('span', { class: 'pred-peak-highlight', text: pDay.label || pDay.day_name || 'No day data' }),
      h('div', { class: 'pred-peak-meta pred-peak-meta-stack' },
        h('span', { text: `Expected: ${money(pDay.expected_sales || 0)}` }),
        dayHasActual ? h('span', { class: 'pred-peak-actual', text: `Actual: ${money(pDay.actual_sales)}` }) : null
      ),
      h('p', {
        class: 'pred-peak-sub',
        text: (_predPeriod === 'daily')
          ? 'Expected and recorded sales summary for the selected date.'
          : 'Highest expected-sales day within the selected forecast horizon.'
      })
    );
    grid.append(dayCard);

    // 3. Selected Month / Peak Sales Month
    const monthTitle = (_predPeriod === 'month') ? 'Selected Month' : 'Peak Sales Month';
    const monthHasActual = (pMonth.actual_sales !== null && pMonth.actual_sales !== undefined);
    const monthCard = h('div', { class: 'pred-peak-card' },
      h('div', { class: 'pred-peak-head' },
        h('span', { class: 'pred-peak-title', text: monthTitle }),
        h('span', { class: 'pred-peak-badge', text: (_predPeriod === 'month') ? 'Selected Period' : 'Expected Sales' })
      ),
      h('span', { class: 'pred-peak-highlight', text: pMonth.month_name || 'No monthly data' }),
      h('div', { class: 'pred-peak-meta pred-peak-meta-stack' },
        h('span', { text: `Expected: ${money(pMonth.expected_sales || 0)}` }),
        monthHasActual ? h('span', { class: 'pred-peak-actual', text: `Actual: ${money(pMonth.actual_sales)}` }) : null
      ),
      h('p', {
        class: 'pred-peak-sub',
        text: (_predPeriod === 'month')
          ? 'Expected and recorded sales for the selected calendar month.'
          : 'Identifies the highest expected-sales month for the year based on historical monthly patterns.'
      })
    );
    grid.append(monthCard);

    sec.append(grid);
    container.append(sec);
  }

  /* ------------------------------------------------------------------ *
   *  Section 5: Product Demand Forecast
   * ------------------------------------------------------------------ */
  function renderProductsSoldSection(container, prods) {
    const items = prods.items || [];
    const macroCats = prods.macro_categories || {};
    const totExpectedUnits = prods.total_expected_units || 0;
    const totActualUnits = prods.total_actual_units;
    const topHistProd = items.length > 0 ? items[0] : null;

    const card = h('div', { class: 'pred-table-card' });

    let detailToggleBtn;
    detailToggleBtn = h('button', {
      type: 'button',
      class: `btn ghost small pred-detail-btn${_showDetailedProducts ? ' active' : ''}`,
      'aria-pressed': _showDetailedProducts ? 'true' : 'false',
      text: _showDetailedProducts ? 'Simple View' : 'Detailed View',
      onclick: () => {
        _showDetailedProducts = !_showDetailedProducts;
        detailToggleBtn.textContent = _showDetailedProducts ? 'Simple View' : 'Detailed View';
        detailToggleBtn.classList.toggle('active', _showDetailedProducts);
        detailToggleBtn.setAttribute('aria-pressed', _showDetailedProducts ? 'true' : 'false');
        filterProductsTable(card, items);
      }
    });

    const controls = h('div', { class: 'pred-toolbar-controls' },
      h('input', {
        id: 'predProdSearch',
        type: 'text',
        class: 'pred-search-input',
        placeholder: 'Search product or category...',
        value: _prodFilterQuery,
        oninput: (e) => {
          _prodFilterQuery = e.target.value.toLowerCase().trim();
          filterProductsTable(card, items);
        }
      }),
      detailToggleBtn
    );

    const toolbar = h('div', { class: 'pred-table-toolbar' },
      h('div', { class: 'chart-panel-title-wrap' },
        h('span', { class: 'chart-panel-title', text: 'Product Demand Forecast' }),
        h('span', { class: 'chart-panel-subtitle', text: 'Estimated product quantities for the selected period, based on historical purchasing patterns.' })
      ),
      controls
    );
    card.append(toolbar);

    // Compact Summary Metrics
    const summaryBar = h('div', { class: 'pred-mats-summary-bar' },
      h('div', { class: 'pred-mats-kpi' },
        h('span', { class: 'pred-mats-kpi-label', text: 'Total Expected Units' }),
        h('span', { class: 'pred-mats-kpi-val', text: Number(totExpectedUnits).toLocaleString() })
      ),
      h('div', { class: 'pred-mats-kpi' },
        h('span', { class: 'pred-mats-kpi-label', text: 'Actual Units Sold' }),
        h('span', {
          class: 'pred-mats-kpi-val',
          style: (totActualUnits !== null && totActualUnits !== undefined) ? 'color: var(--green);' : 'color: var(--muted);',
          text: (totActualUnits !== null && totActualUnits !== undefined) ? Number(totActualUnits).toLocaleString() : 'No recorded sales'
        })
      ),
      topHistProd ? h('div', { class: 'pred-mats-kpi' },
        h('span', { class: 'pred-mats-kpi-label', text: 'Historically Top-Selling Product' }),
        h('span', {
          class: 'pred-mats-kpi-val',
          text: topHistProd.share_pct !== null && topHistProd.share_pct !== undefined
            ? `${topHistProd.name} (${topHistProd.share_pct}% unit share)`
            : topHistProd.name
        })
      ) : null
    );
    card.append(summaryBar);

    // Historical Sales Mix by Category
    const catKeys = Object.keys(macroCats);
    if (catKeys.length > 0) {
      const catBar = h('div', { class: 'pred-cat-mix-bar' },
        h('div', { class: 'pred-cat-mix-head' },
          h('span', { class: 'pred-cat-mix-title', text: 'Historical Sales Mix by Category' }),
          h('span', { class: 'pred-cat-mix-sub', text: 'Historical product revenue distribution' })
        ),
        h('div', { class: 'pred-cat-mix-pills' },
          ...catKeys.map(k => {
            const cat = macroCats[k] || {};
            return h('div', { class: 'pred-cat-pill' },
              h('strong', { text: `${k}: ` }),
              h('span', { class: 'pred-cat-pill-pct', text: `${cat.share_pct ?? 0}%` })
            );
          })
        )
      );
      card.append(catBar);
    }

    const tableWrap = h('div', { id: 'predProductsTableWrap', class: 'pred-table-scroll' });
    card.append(tableWrap);

    const noteEl = h('div', { id: 'predProductsNote', class: 'pred-table-note' });
    card.append(noteEl);

    filterProductsTable(card, items);
    container.append(card);
  }

  function filterProductsTable(card, items) {
    const wrap = card.querySelector('#predProductsTableWrap');
    const noteEl = card.querySelector('#predProductsNote');
    if (!wrap) return;
    wrap.innerHTML = '';

    if (noteEl) {
      noteEl.textContent = _showDetailedProducts
        ? 'Historical Rank reflects past units sold. Expected Units uses whole-unit allocation (0 on short periods reflects rounding, not zero demand). Estimated Product Revenue sums allocated units × menu price and may differ from the main Sales Forecast.'
        : 'Historical Rank reflects past quantities sold. Expected Units uses whole-unit allocation; 0 units on shorter periods reflects rounding rather than zero product demand.';
    }

    const filtered = items.filter(it => {
      if (!_prodFilterQuery) return true;
      const name = (it.name || '').toLowerCase();
      const cat = (it.category || '').toLowerCase();
      return name.includes(_prodFilterQuery) || cat.includes(_prodFilterQuery);
    });

    if (filtered.length === 0) {
      wrap.append(h('div', { style: 'padding: 24px; text-align: center; color: var(--muted);', text: 'No products match the search filter.' }));
      return;
    }

    const headers = _showDetailedProducts
      ? [
          h('th', { style: 'width: 90px;', text: 'Historical Rank' }),
          h('th', { text: 'Product Name' }),
          h('th', { text: 'Category' }),
          h('th', { class: 'num', text: 'Unit Price' }),
          h('th', { class: 'num', text: 'Expected Units' }),
          h('th', { class: 'num', text: 'Estimated Product Revenue' }),
          h('th', { class: 'num', text: 'Historical Unit Share' }),
          h('th', { class: 'num', text: 'Actual Units Sold' })
        ]
      : [
          h('th', { style: 'width: 110px;', text: 'Historical Rank' }),
          h('th', { text: 'Product Name' }),
          h('th', { class: 'num', text: 'Expected Units' }),
          h('th', { class: 'num', text: 'Actual Units Sold' })
        ];

    const rows = filtered.map(p => {
      const actUnitsText = (p.actual_units !== null && p.actual_units !== undefined)
        ? Number(p.actual_units).toLocaleString()
        : '—';
      const expUnitsText = Number(p.expected_units || 0).toLocaleString();

      if (_showDetailedProducts) {
        return h('tr', {},
          h('td', { style: 'font-weight: 800; color: var(--caramel);', text: `#${p.rank || '—'}` }),
          h('td', { style: 'font-weight: 700;', text: p.name }),
          h('td', { style: 'color: var(--muted); font-size: 12px;', text: p.category || 'Standard' }),
          h('td', { class: 'num', text: money(p.unit_price) }),
          h('td', { class: 'num', style: 'font-weight: 800; color: var(--ink);', text: expUnitsText }),
          h('td', { class: 'num', style: 'font-weight: 700; color: var(--caramel);', text: money(p.expected_revenue) }),
          h('td', { class: 'num', text: `${p.share_pct}%` }),
          h('td', { class: 'num', style: p.actual_units ? 'font-weight: 700; color: var(--green);' : 'color: var(--muted);', text: actUnitsText })
        );
      }

      return h('tr', {},
        h('td', { style: 'font-weight: 800; color: var(--caramel);', text: `#${p.rank || '—'}` }),
        h('td', {},
          h('div', { style: 'font-weight: 700;', text: p.name }),
          h('div', { class: 'pred-sub-cell', text: p.category || 'Standard' })
        ),
        h('td', { class: 'num', style: 'font-weight: 800; color: var(--ink);', text: expUnitsText }),
        h('td', { class: 'num', style: p.actual_units ? 'font-weight: 700; color: var(--green);' : 'color: var(--muted);', text: actUnitsText })
      );
    });

    const table = h('table', { class: `table${_showDetailedProducts ? '' : ' pred-table-compact'}`, style: 'margin: 0;' },
      h('thead', {}, h('tr', {}, ...headers)),
      h('tbody', {}, ...rows)
    );
    wrap.append(table);
  }

  /* ------------------------------------------------------------------ *
   *  Section 6: Inventory & Ingredient Forecast
   * ------------------------------------------------------------------ */
  function renderMaterialsConsumedSection(container, mats) {
    const summary = mats.summary || {};
    const items = mats.items || [];

    const card = h('div', { class: 'pred-table-card' });

    let detailToggleBtn;
    detailToggleBtn = h('button', {
      type: 'button',
      class: `btn ghost small pred-detail-btn${_showDetailedMaterials ? ' active' : ''}`,
      'aria-pressed': _showDetailedMaterials ? 'true' : 'false',
      text: _showDetailedMaterials ? 'Simple View' : 'Detailed View',
      onclick: () => {
        _showDetailedMaterials = !_showDetailedMaterials;
        detailToggleBtn.textContent = _showDetailedMaterials ? 'Simple View' : 'Detailed View';
        detailToggleBtn.classList.toggle('active', _showDetailedMaterials);
        detailToggleBtn.setAttribute('aria-pressed', _showDetailedMaterials ? 'true' : 'false');
        filterMaterialsTable(card, items);
      }
    });

    const controls = h('div', { class: 'pred-toolbar-controls' },
      h('input', {
        id: 'predMatSearch',
        type: 'text',
        class: 'pred-search-input',
        placeholder: 'Search ingredient or supply...',
        value: _matFilterQuery,
        oninput: (e) => {
          _matFilterQuery = e.target.value.toLowerCase().trim();
          filterMaterialsTable(card, items);
        }
      }),
      detailToggleBtn
    );

    const toolbar = h('div', { class: 'pred-table-toolbar' },
      h('div', { class: 'chart-panel-title-wrap' },
        h('span', { class: 'chart-panel-title', text: 'Inventory & Ingredient Forecast' }),
        h('span', { class: 'chart-panel-subtitle', text: 'Estimated ingredient and packaging requirements based on projected product demand and existing recipes.' })
      ),
      controls
    );
    card.append(toolbar);

    const summaryBar = h('div', { class: 'pred-mats-summary-bar' },
      h('div', { class: 'pred-mats-kpi' },
        h('span', { class: 'pred-mats-kpi-label', text: 'Espresso Beans' }),
        h('span', { class: 'pred-mats-kpi-val', text: `${(summary.total_beans_g || 0).toLocaleString()} g` })
      ),
      h('div', { class: 'pred-mats-kpi' },
        h('span', { class: 'pred-mats-kpi-label', text: 'Milk & Dairy' }),
        h('span', { class: 'pred-mats-kpi-val', text: `${(summary.total_milk_ml || 0).toLocaleString()} ml` })
      ),
      h('div', { class: 'pred-mats-kpi' },
        h('span', { class: 'pred-mats-kpi-label', text: 'Paper Cups' }),
        h('span', { class: 'pred-mats-kpi-val', text: `${(summary.total_cups_pcs || 0).toLocaleString()} pcs` })
      ),
      h('div', { class: 'pred-mats-kpi' },
        h('span', { class: 'pred-mats-kpi-label', text: 'Lids & Straws' }),
        h('span', { class: 'pred-mats-kpi-val', text: `${((summary.total_lids_pcs || 0) + (summary.total_straws_pcs || 0)).toLocaleString()} pcs` })
      ),
      h('div', { class: 'pred-mats-kpi' },
        h('span', { class: 'pred-mats-kpi-label', text: 'Stock Alerts' }),
        h('span', {
          class: 'pred-mats-kpi-val',
          style: (summary.critical_items_count > 0) ? 'color: var(--red);' : 'color: var(--green);',
          text: `${summary.critical_items_count || 0} Critical / ${summary.low_stock_count || 0} Low`
        })
      )
    );
    card.append(summaryBar);

    const tableWrap = h('div', { id: 'predMaterialsTableWrap', class: 'pred-table-scroll' });
    card.append(tableWrap);

    card.append(h('div', {
      class: 'pred-table-note',
      text: 'Current Stock reflects live inventory as of now (not historical inventory for past dates). Estimated Days of Stock are projections based on recipe demand only (excluding waste) and are not guaranteed stockout dates.'
    }));

    filterMaterialsTable(card, items);
    container.append(card);
  }

  function filterMaterialsTable(card, items) {
    const wrap = card.querySelector('#predMaterialsTableWrap');
    if (!wrap) return;
    wrap.innerHTML = '';

    const filtered = items.filter(it => {
      if (!_matFilterQuery) return true;
      return (it.name || '').toLowerCase().includes(_matFilterQuery);
    });

    if (filtered.length === 0) {
      wrap.append(h('div', { style: 'padding: 24px; text-align: center; color: var(--muted);', text: 'No ingredients or supplies match the search filter.' }));
      return;
    }

    const headers = _showDetailedMaterials
      ? [
          h('th', { text: 'Ingredient or Supply' }),
          h('th', { text: 'Unit of Measurement' }),
          h('th', { class: 'num', text: 'Estimated Usage' }),
          h('th', { class: 'num', text: 'Actual Amount Used' }),
          h('th', { class: 'num', text: 'Current Stock' }),
          h('th', { class: 'num', text: 'Estimated Daily Usage' }),
          h('th', { class: 'num', text: 'Estimated Days of Stock' }),
          h('th', { text: 'Stock Status' })
        ]
      : [
          h('th', { text: 'Ingredient or Supply' }),
          h('th', { class: 'num', text: 'Estimated Usage' }),
          h('th', { class: 'num', text: 'Current Stock' }),
          h('th', { class: 'num', text: 'Estimated Days of Stock' }),
          h('th', { text: 'Stock Status' })
        ];

    const rows = filtered.map(m => {
      const actText = (m.actual_amount !== null && m.actual_amount !== undefined)
        ? `${Number(m.actual_amount).toLocaleString()} ${m.unit_measure}`
        : '—';

      const burnRate = (m.daily_burn_rate !== null && m.daily_burn_rate !== undefined) ? Number(m.daily_burn_rate) : 0;
      const hasDaysEstimate = (burnRate > 0) && (m.days_until_stockout !== null && m.days_until_stockout !== undefined);
      const daysRemain = hasDaysEstimate ? Number(m.days_until_stockout) : null;
      const daysText = !hasDaysEstimate
        ? 'Unavailable'
        : (daysRemain >= 90 ? '> 90 days (proj.)' : `${daysRemain.toFixed(1)} days (proj.)`);
      const daysStyle = !hasDaysEstimate
        ? 'color: var(--muted);'
        : (daysRemain < 7 ? 'color: var(--red); font-weight: 800;' : 'font-weight: 700;');

      if (_showDetailedMaterials) {
        return h('tr', {},
          h('td', { style: 'font-weight: 700;', text: m.name }),
          h('td', { style: 'color: var(--muted); font-size: 12px;', text: m.unit_measure }),
          h('td', { class: 'num', style: 'font-weight: 800; color: var(--ink);', text: `${Number(m.expected_amount).toLocaleString()} ${m.unit_measure}` }),
          h('td', { class: 'num', style: m.actual_amount ? 'font-weight: 700; color: var(--green);' : 'color: var(--muted);', text: actText }),
          h('td', { class: 'num', text: `${Number(m.current_stock).toLocaleString()} ${m.unit_measure}` }),
          h('td', { class: 'num', text: `${burnRate.toFixed(1)} / day` }),
          h('td', { class: 'num', style: daysStyle, text: daysText }),
          h('td', {}, h('span', { class: `stock-badge ${m.status_class || 'healthy'}`, text: m.status || 'Healthy' }))
        );
      }

      return h('tr', {},
        h('td', { style: 'font-weight: 700;', text: m.name }),
        h('td', { class: 'num', style: 'font-weight: 800; color: var(--ink);', text: `${Number(m.expected_amount).toLocaleString()} ${m.unit_measure}` }),
        h('td', { class: 'num', text: `${Number(m.current_stock).toLocaleString()} ${m.unit_measure}` }),
        h('td', { class: 'num', style: daysStyle, text: daysText }),
        h('td', {}, h('span', { class: `stock-badge ${m.status_class || 'healthy'}`, text: m.status || 'Healthy' }))
      );
    });

    const table = h('table', { class: `table${_showDetailedMaterials ? '' : ' pred-table-compact'}`, style: 'margin: 0;' },
      h('thead', {}, h('tr', {}, ...headers)),
      h('tbody', {}, ...rows)
    );
    wrap.append(table);
  }

  /* ------------------------------------------------------------------ *
   *  Section 7: Forecast Method & Reliability
   * ------------------------------------------------------------------ */
  function renderModelAuditSection(container, evalData) {
    const algoName = evalData.algorithm || 'Multi-Seasonal Decomposition & Linear Trend Regression';
    const hasAccuracy = (evalData.accuracy_pct !== null && evalData.accuracy_pct !== undefined);
    const hasWape = (evalData.wape_pct !== null && evalData.wape_pct !== undefined);
    const hasMae = (evalData.mae !== null && evalData.mae !== undefined);
    const trainDays = (evalData.training_days !== null && evalData.training_days !== undefined) ? `${evalData.training_days}` : '0';
    const cutoffStr = evalData.observation_cutoff || 'latest record';

    const sec = h('div', { class: 'pred-explain-section', style: 'margin-bottom: 24px;' });

    let detailsPanel;
    let toggleBtn;
    toggleBtn = h('button', {
      type: 'button',
      class: `btn ghost small pred-detail-btn${_showMethodDetails ? ' active' : ''}`,
      'aria-expanded': _showMethodDetails ? 'true' : 'false',
      text: _showMethodDetails ? 'Hide Technical Details' : 'Show Technical Details',
      onclick: () => {
        _showMethodDetails = !_showMethodDetails;
        if (detailsPanel) detailsPanel.hidden = !_showMethodDetails;
        toggleBtn.textContent = _showMethodDetails ? 'Hide Technical Details' : 'Show Technical Details';
        toggleBtn.classList.toggle('active', _showMethodDetails);
        toggleBtn.setAttribute('aria-expanded', _showMethodDetails ? 'true' : 'false');
      }
    });

    sec.append(renderSectionHeader(
      'Forecast Method & Reliability',
      algoName,
      toggleBtn
    ));

    // Concise default evaluation summary strip
    const summaryBar = h('div', { class: 'pred-mats-summary-bar' },
      h('div', { class: 'pred-mats-kpi' },
        h('span', { class: 'pred-mats-kpi-label', text: 'Historical Forecast Evaluation Score' }),
        h('span', {
          class: 'pred-mats-kpi-val',
          style: hasAccuracy ? 'color: var(--caramel);' : 'color: var(--muted);',
          text: hasAccuracy ? `${evalData.accuracy_pct}%` : 'Unavailable'
        })
      ),
      h('div', { class: 'pred-mats-kpi' },
        h('span', { class: 'pred-mats-kpi-label', text: 'Weighted Forecast Error (WAPE)' }),
        h('span', { class: 'pred-mats-kpi-val', text: hasWape ? `${evalData.wape_pct}%` : 'Unavailable' })
      ),
      h('div', { class: 'pred-mats-kpi' },
        h('span', { class: 'pred-mats-kpi-label', text: 'Average Forecast Error (MAE)' }),
        h('span', { class: 'pred-mats-kpi-val', text: hasMae ? money(evalData.mae) : 'Unavailable' })
      ),
      h('div', { class: 'pred-mats-kpi' },
        h('span', { class: 'pred-mats-kpi-label', text: 'Historical Data Coverage' }),
        h('span', { class: 'pred-mats-kpi-val', text: `${trainDays} operating days` })
      )
    );
    sec.append(summaryBar);

    const historyLimitation = (evalData.has_full_year_history === false || evalData.has_yoy_data === false)
      ? ` Limited history note: Fewer than 360 calendar days / no prior-year history are present up to ${cutoffStr}, so multi-year seasonal patterns are not yet established.`
      : '';

    sec.append(h('div', { class: 'pred-table-note' },
      h('span', { text: `Forecasts are estimates based on available historical records. Actual business performance may differ.${historyLimitation}` })
    ));

    // Expandable technical details
    detailsPanel = h('div', { class: 'pred-method-details', hidden: !_showMethodDetails },
      h('div', { class: 'pred-explain-grid' },
        h('div', { class: 'pred-explain-card' },
          h('span', { class: 'pred-explain-title', text: 'Historical Forecast Evaluation Score & WAPE' }),
          h('p', {
            class: 'pred-explain-desc',
            text: hasAccuracy
              ? `The reported ${evalData.accuracy_pct}% score equals 100% minus WAPE (${hasWape ? `${evalData.wape_pct}%` : 'N/A'}), measuring total absolute prediction error relative to total sales in the evaluated hold-out sample. It is not a guarantee or probability of future accuracy.`
              : 'Insufficient historical operating days to compute a hold-out evaluation score.'
          })
        ),
        h('div', { class: 'pred-explain-card' },
          h('span', { class: 'pred-explain-title', text: 'Historical Evaluation Method' }),
          h('p', {
            class: 'pred-explain-desc',
            text: `Evaluated chronologically on a trailing hold-out slice using the model's historical baseline, day-of-week, monthly, and payday components (recent trend slope and recipe usage are not scored inside hold-out). Average Forecast Error (MAE): ${hasMae ? money(evalData.mae) : 'Unavailable'} per evaluated day.`
          })
        ),
        h('div', { class: 'pred-explain-card' },
          h('span', { class: 'pred-explain-title', text: 'Unusual Sales Adjustments' }),
          h('p', {
            class: 'pred-explain-desc',
            text: 'During calibration, the forecasting model uses interquartile range (IQR) bounds to limit the influence of unusually high or low historical daily sales without changing saved transaction records.'
          })
        ),
        h('div', { class: 'pred-explain-card' },
          h('span', { class: 'pred-explain-title', text: 'Algorithm & Historical Viewing Note' }),
          h('p', {
            class: 'pred-explain-desc',
            text: `Algorithm: ${algoName}. Forecasts for past target dates may use records collected after those dates up to the calibration cutoff (${cutoffStr}).`
          })
        )
      )
    );
    sec.append(detailsPanel);

    container.append(sec);
  }

  /* ------------------------------------------------------------------ *
   *  Interactive Event Listeners
   * ------------------------------------------------------------------ */
  function initPredictiveEvents() {
    if (currentUser.role !== 'manager') return;

    // Period tab switching in #predPeriodSeg
    $$('#predPeriodSeg button').forEach(btn => {
      btn.addEventListener('click', () => {
        _predPeriod = btn.dataset.predPeriod;
        loadPredictiveView();
      });
    });

    // Toolbar Stepping (◀ / ▶)
    const prevBtn = $('#predPrevPeriodBtn');
    if (prevBtn) {
      prevBtn.addEventListener('click', () => {
        if (_predPeriod === 'daily') {
          _targetDate = toIsoDate(addDays(parseIsoDate(_targetDate), -1));
        } else if (_predPeriod === '7days') {
          _startDate7 = toIsoDate(addDays(parseIsoDate(_startDate7), -7));
        } else if (_predPeriod === 'month') {
          const [y, m] = _targetMonth.split('-').map(Number);
          const p = addMonths(y, m - 1, -1);
          _targetMonth = `${p.year}-${pad2(p.month + 1)}`;
        } else if (_predPeriod === 'year') {
          const yPicker = $('#predYearPicker');
          const minY = (yPicker && yPicker.options.length > 0) ? parseInt(yPicker.options[0].value, 10) : (new Date()).getFullYear();
          _targetYear = Math.max(minY, _targetYear - 1);
        }
        loadPredictiveView();
      });
    }

    const nextBtn = $('#predNextPeriodBtn');
    if (nextBtn) {
      nextBtn.addEventListener('click', () => {
        if (_predPeriod === 'daily') {
          _targetDate = toIsoDate(addDays(parseIsoDate(_targetDate), 1));
        } else if (_predPeriod === '7days') {
          _startDate7 = toIsoDate(addDays(parseIsoDate(_startDate7), 7));
        } else if (_predPeriod === 'month') {
          const [y, m] = _targetMonth.split('-').map(Number);
          const p = addMonths(y, m - 1, 1);
          _targetMonth = `${p.year}-${pad2(p.month + 1)}`;
        } else if (_predPeriod === 'year') {
          _targetYear = Math.min(2035, _targetYear + 1);
        }
        loadPredictiveView();
      });
    }

    // Quick Jump Buttons
    const jumpTomBtn = $('#predJumpTomorrowBtn');
    if (jumpTomBtn) {
      jumpTomBtn.addEventListener('click', () => {
        _targetDate = toIsoDate(addDays(new Date(), 1));
        loadPredictiveView();
      });
    }

    const jumpNext7Btn = $('#predJumpNext7Btn');
    if (jumpNext7Btn) {
      jumpNext7Btn.addEventListener('click', () => {
        _startDate7 = toIsoDate(addDays(new Date(), 1));
        loadPredictiveView();
      });
    }

    const jumpNextMBtn = $('#predJumpNextMonthBtn');
    if (jumpNextMBtn) {
      jumpNextMBtn.addEventListener('click', () => {
        const nm = addMonths(new Date().getFullYear(), new Date().getMonth(), 1);
        _targetMonth = `${nm.year}-${pad2(nm.month + 1)}`;
        loadPredictiveView();
      });
    }

    const jumpNextYBtn = $('#predJumpNextYearBtn');
    if (jumpNextYBtn) {
      jumpNextYBtn.addEventListener('click', () => {
        _targetYear = new Date().getFullYear() + 1;
        loadPredictiveView();
      });
    }

    // Input Change Listeners
    const dPicker = $('#predDatePicker');
    if (dPicker) {
      dPicker.addEventListener('change', () => {
        if (dPicker.value) { _targetDate = dPicker.value; loadPredictiveView(); }
      });
    }

    const s7Picker = $('#pred7DayPicker');
    if (s7Picker) {
      s7Picker.addEventListener('change', () => {
        if (s7Picker.value) { _startDate7 = s7Picker.value; loadPredictiveView(); }
      });
    }

    const mPicker = $('#predMonthPicker');
    if (mPicker) {
      mPicker.addEventListener('change', () => {
        if (mPicker.value) { _targetMonth = mPicker.value; loadPredictiveView(); }
      });
    }

    const yPicker = $('#predYearPicker');
    if (yPicker) {
      yPicker.addEventListener('change', () => {
        if (yPicker.value) { _targetYear = Number(yPicker.value); loadPredictiveView(); }
      });
    }

    // Recalculate Button
    const recalcBtn = $('#predRecalculateBtn');
    if (recalcBtn) {
      recalcBtn.addEventListener('click', () => {
        toast('Recalculating forecast model from latest transaction data...', 'info', 2000);
        loadPredictiveView();
      });
    }

    // Export Forecast Excel (.xlsx)
    const predExportBtn = $('#predExportExcelBtn');
    if (predExportBtn) {
      predExportBtn.addEventListener('click', () => {
        if (_exportInFlight) return;
        _exportInFlight = true;
        predExportBtn.disabled = true;
        setTimeout(() => {
          _exportInFlight = false;
          predExportBtn.disabled = false;
        }, 2500);

        let url = `api/export_excel.php?type=predictive&mode=${encodeURIComponent(_predPeriod)}`;
        if (_predPeriod === 'year') {
          url += `&start=${encodeURIComponent(_targetYear)}-01-01&end=${encodeURIComponent(_targetYear)}-12-31&year=${encodeURIComponent(_targetYear)}`;
        } else if (_predPeriod === 'month') {
          const [y, m] = _targetMonth.split('-').map(Number);
          const lastD = new Date(y, m, 0).getDate();
          url += `&start=${encodeURIComponent(_targetMonth)}-01&end=${encodeURIComponent(_targetMonth)}-${pad2(lastD)}&month=${encodeURIComponent(_targetMonth)}`;
        } else if (_predPeriod === '7days') {
          const end7 = toIsoDate(addDays(parseIsoDate(_startDate7), 6));
          url += `&start=${encodeURIComponent(_startDate7)}&end=${encodeURIComponent(end7)}`;
        } else {
          url += `&date=${encodeURIComponent(_targetDate)}`;
        }
        toast('Generating Predictive Machine Learning Excel Workbook (.xlsx)…', 'success', 2500);
        const link = document.createElement('a');
        link.href = url;
        link.setAttribute('download', '');
        document.body.appendChild(link);
        link.click();
        link.remove();
      });
    }

    // Manager dashboard card button
    const mgrOpenPredBtn = $('#mgrOpenPredictiveBtn');
    if (mgrOpenPredBtn) {
      mgrOpenPredBtn.addEventListener('click', () => {
        window.CafeFlow.nav.showView('predictive');
      });
    }

    // Dynamic theme change listener: re-render predictive analytics when dark/light mode toggles
    window.addEventListener('cafeflow:themechange', () => {
      const predModal = $('#predictiveModal');
      const container = $('#predictiveBody');
      if (predModal && !predModal.hidden && container && _activeData) {
        renderPredictiveDashboard(container, _activeData);
      }
    });
  }

  window.CafeFlow.predictive = {
    loadPredictiveView,
    initPredictiveEvents,
    destroyAllPredCharts
  };
})();
