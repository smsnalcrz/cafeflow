/**
 * CafeFlow POS — Predictive Machine Learning Analytics Module
 * ----------------------------------------------------------------
 * Renders normalized analytics_v2 demand forecasts across Daily, 7-Day, Month,
 * Year, and Custom (<= 365 days) horizons with Revenue/Orders metric switching,
 * Trend vs Residual variance charts, empirical ± daily RMSE uncertainty bands,
 * quantified sequential factor decomposition, and projection-only category scoping.
 *
 * RBAC: Strictly restricted to Store Managers.
 */
'use strict';

window.CafeFlow = window.CafeFlow || {};

(() => {
  const { $, $$, money, h, toast, emptyState, pad2, toIsoDate, parseIsoDate, addDays, addMonths } = window.CafeFlow.utils;
  const currentUser = (window.CafeFlow.config && window.CafeFlow.config.currentUser) || window.currentUser || window.CafeFlowUser || { role: 'barista' };
  const api = window.CafeFlow.api;
  const analytics = window.CafeFlow.analytics;

  /* ------------------------------------------------------------------ *
   *  Manila Helpers & Horizon State
   * ------------------------------------------------------------------ */
  function manilaTodayIso() {
    try {
      return new Intl.DateTimeFormat('en-CA', {
        timeZone: 'Asia/Manila',
        year: 'numeric',
        month: '2-digit',
        day: '2-digit'
      }).format(new Date());
    } catch (_) {
      return toIsoDate(new Date());
    }
  }

  function manilaParts() {
    const iso = manilaTodayIso();
    const dt = parseIsoDate(iso) || new Date();
    const tom = toIsoDate(addDays(dt, 1));
    const nm = addMonths(dt.getFullYear(), dt.getMonth(), 1);
    return {
      iso,
      year: dt.getFullYear(),
      thisMonthYm: `${dt.getFullYear()}-${pad2(dt.getMonth() + 1)}`,
      current7StartIso: toIsoDate(addDays(dt, -3)),
      tomorrowIso: tom,
      nextMonthYm: `${nm.year}-${pad2(nm.month + 1)}`
    };
  }

  const initM = manilaParts();
  let _predPeriod = 'daily'; // 'daily' | '7days' | 'month' | 'year' | 'custom'
  let _targetDate = initM.tomorrowIso;
  let _startDate7 = initM.tomorrowIso;
  let _targetMonth = initM.nextMonthYm;
  let _targetYear = initM.year;
  let _customStart = initM.tomorrowIso;
  let _customEnd = toIsoDate(addDays(parseIsoDate(initM.tomorrowIso), 13));
  let _availablePredYears = [initM.year];

  let _activeData = null;
  let _predReqSeq = 0;
  let _exportInFlight = false;
  let _eventsInit = false;
  const _chartReg = analytics ? analytics.createChartRegistry() : null;

  let _predMetric = 'revenue';     // 'revenue' | 'orders'
  let _chartMode = 'trend';        // 'trend' | 'residual'
  let _chartView = 'combined';     // 'combined' | 'actual' | 'expected'
  let _forcedExpectedForFuture = false;
  let _projCategory = 'all';       // 'all' | 'drinks' | 'snacks'

  let _showDetailedProducts = false;
  let _showDetailedMaterials = false;
  let _showDetailedHours = false;
  let _showMethodDetails = false;
  let _prodFilterQuery = '';
  let _matFilterQuery = '';

  function destroyAllPredCharts() {
    if (_chartReg) _chartReg.destroyAll();
  }

  function syncYearPickerOptions() {
    const yPicker = $('#predYearPicker');
    if (!yPicker) return;
    const curY = manilaParts().year;
    const minY = Math.min(curY, ..._availablePredYears.map(Number));
    const endY = Math.max(curY + 3, 2035);
    const firstOptY = yPicker.options.length > 0 ? parseInt(yPicker.options[0].value, 10) : null;
    if (yPicker.children.length === 0 || firstOptY !== minY) {
      yPicker.textContent = '';
      for (let y = minY; y <= endY; y++) {
        yPicker.append(h('option', { value: String(y), text: `Year ${y} (Full Forecast)` }));
      }
    }
    if (_targetYear < minY) _targetYear = minY;
    yPicker.value = String(_targetYear);
  }

  function formatSignedPct(val) {
    if (val === null || val === undefined || Number.isNaN(Number(val))) return 'Unavailable';
    const num = Number(val);
    return (num > 0 ? `+${num}` : `${num}`) + '%';
  }

  function formatSignedValue(val, isMoney) {
    if (val === null || val === undefined || Number.isNaN(Number(val))) return 'Unavailable';
    const num = Number(val);
    const absText = isMoney ? money(Math.abs(num)) : Math.abs(Math.round(num)).toLocaleString();
    if (num > 0) return `+${absText}`;
    if (num < 0) return `-${absText}`;
    return absText;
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

  function syncToolbarPickers() {
    const map = [
      ['#predDailyPickerGroup', _predPeriod !== 'daily'],
      ['#pred7DayPickerGroup', _predPeriod !== '7days'],
      ['#predMonthPickerGroup', _predPeriod !== 'month'],
      ['#predYearPickerGroup', _predPeriod !== 'year'],
      ['#predCustomPickerGroup', _predPeriod !== 'custom']
    ];
    map.forEach(([sel, hid]) => {
      const el = $(sel);
      if (el) el.hidden = hid;
    });

    const prevBtn = $('#predPrevPeriodBtn');
    const nextBtn = $('#predNextPeriodBtn');
    if (prevBtn) prevBtn.disabled = _predPeriod === 'custom';
    if (nextBtn) nextBtn.disabled = _predPeriod === 'custom';

    const dP = $('#predDatePicker'); if (dP) dP.value = _targetDate;
    const s7 = $('#pred7DayPicker'); if (s7) s7.value = _startDate7;
    const mP = $('#predMonthPicker'); if (mP) mP.value = _targetMonth;
    const cS = $('#predCustomStart'); if (cS) cS.value = _customStart;
    const cE = $('#predCustomEnd'); if (cE) cE.value = _customEnd;
    syncYearPickerOptions();

    $$('#predPeriodSeg button').forEach(btn => btn.classList.toggle('on', btn.dataset.predPeriod === _predPeriod));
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

    syncToolbarPickers();
    container.textContent = '';
    container.append(h('div', { style: 'padding: 40px; text-align: center; color: var(--muted); font-size: 14px;', text: 'Generating machine learning forecast from calibrated historical transactions...' }));

    let apiUrl = `api/predictive_api.php?mode=${encodeURIComponent(_predPeriod)}`;
    if (_predPeriod === 'daily') apiUrl += `&date=${encodeURIComponent(_targetDate)}`;
    else if (_predPeriod === '7days') apiUrl += `&start_date=${encodeURIComponent(_startDate7)}`;
    else if (_predPeriod === 'month') apiUrl += `&month=${encodeURIComponent(_targetMonth)}`;
    else if (_predPeriod === 'year') apiUrl += `&year=${encodeURIComponent(_targetYear)}`;
    else if (_predPeriod === 'custom') apiUrl += `&start_date=${encodeURIComponent(_customStart)}&end_date=${encodeURIComponent(_customEnd)}`;

    const reqId = ++_predReqSeq;
    const recalcBtn = $('#predRecalculateBtn');
    if (recalcBtn) recalcBtn.disabled = true;

    try {
      const data = await api(apiUrl);
      if (reqId !== _predReqSeq) return;
      if (!data || !data.success) throw new Error((data && data.error) || 'Failed to compute forecast.');
      _activeData = data;
      renderPredictiveDashboard(container, data);
    } catch (err) {
      if (reqId !== _predReqSeq) return;
      container.textContent = '';
      container.append(emptyState({
        icon: '',
        title: 'Predictive Model Error',
        desc: err.message || 'Unable to generate sales forecast.',
        compact: true
      }));
    } finally {
      if (reqId === _predReqSeq && recalcBtn) recalcBtn.disabled = false;
    }
  }

  /* ------------------------------------------------------------------ *
   *  Main Dashboard Renderer
   * ------------------------------------------------------------------ */
  function renderPredictiveDashboard(container, data) {
    container.textContent = '';
    destroyAllPredCharts();

    const evalM = data.model_evaluation || {};
    if (Array.isArray(evalM.available_years) && evalM.available_years.length) {
      _availablePredYears = evalM.available_years;
      syncYearPickerOptions();
    }

    const v2 = data.analytics_v2 || {};
    const cov = v2.coverage || {};
    const period = data.period || {};
    const sf = data.sales_forecast || {};

    const statusEl = $('#predStatusPeriod');
    if (statusEl) statusEl.textContent = period.label || 'Forecast Loaded';

    const cutoffDate = cov.observation_cutoff || evalM.observation_cutoff || manilaTodayIso();
    const todayManila = cov.today_manila || manilaTodayIso();
    const basisReadable = cov.forecast_basis === 'retrospective_in_sample'
      ? 'Retrospective In-Sample (Within Calibration Window)'
      : (cov.forecast_basis === 'mixed_retrospective_and_out_of_sample'
        ? 'Mixed (In-Sample History + Out-of-Sample Forecast)'
        : 'Out-of-Sample Prospective Forecast');

    // 1. Calibration & Cutoff Status Banner
    container.append(h('div', { class: 'pred-alert-banner' },
      h('div', { class: 'pred-alert-icon', text: '◆' }),
      h('div', { class: 'pred-alert-body' },
        h('div', { class: 'pred-alert-header' },
          h('span', { class: 'pred-alert-title', text: period.label || 'Forecast Overview' }),
          h('span', { class: 'pred-tag-pill baseline', text: `${String((v2.period && v2.period.granularity) || 'daily').toUpperCase()} RESOLUTION` })
        ),
        h('p', {
          class: 'pred-alert-desc',
          text: `${basisReadable} · Live auto-cutoff tracks Asia/Manila date (${cutoffDate}) · Calibrated on ${cov.training_days || evalM.training_days || 0} operating days${cutoffDate !== todayManila ? ` (Today Manila: ${todayManila})` : ''}.`
        })
      )
    ));

    // Metric Toggle + Main KPI Strip
    const metricToggle = h('div', { class: 'seg pred-chart-view-seg', role: 'group', 'aria-label': 'Forecast metric' },
      h('button', { type: 'button', class: _predMetric === 'revenue' ? 'on' : '', text: 'Revenue ₱', onclick: () => { _predMetric = 'revenue'; renderPredictiveDashboard(container, data); } }),
      h('button', { type: 'button', class: _predMetric === 'orders' ? 'on' : '', text: 'Orders', onclick: () => { _predMetric = 'orders'; renderPredictiveDashboard(container, data); } })
    );
    container.append(renderSectionHeader(
      'Forecast Summary & Comparable Performance',
      'Full-horizon expectation kept strictly distinct from matched observed-duration variance.',
      metricToggle
    ));

    renderKpiGrid(container, v2, sf);

    // 2. Primary Chart Section (Trend with Cutoff/Band vs Zero-Centered Residuals)
    renderChartSection(container, v2, sf);

    // 3. Quantified Factor Decomposition & Insights
    renderQuantifiedDriversSection(container, v2);

    // 4. Peak Demand Intelligence
    renderPeakDemandSection(container, data.peak_demand || {});

    // 5. Projections-Only Category Scoped Product & Ingredient Tables
    renderProjectionScopeSection(container, v2, data);

    // 6. Model Reliability & Evaluation Diagnostics
    renderModelAuditSection(container, evalM, v2);
  }

  /* ------------------------------------------------------------------ *
   *  Section 1: Comparable KPI Grid
   * ------------------------------------------------------------------ */
  function renderKpiGrid(container, v2, sf) {
    const kpis = v2.kpis || {};
    const isRev = _predMetric === 'revenue';

    const expTotal = isRev ? (kpis.expected_revenue ?? sf.expected_sales ?? 0) : (kpis.expected_orders ?? sf.expected_orders ?? 0);
    const actTotal = isRev ? (kpis.actual_revenue ?? sf.actual_sales) : (kpis.actual_orders ?? sf.actual_orders);
    const expComp = isRev ? (kpis.expected_comparable_revenue ?? sf.expected_to_date) : kpis.expected_comparable_orders;
    const varAmt = isRev ? (kpis.variance_amount ?? sf.variance_amount) : kpis.orders_variance_amount;
    const varPct = isRev ? (kpis.variance_pct ?? sf.variance_pct) : kpis.orders_variance_pct;

    const fmtVal = (v) => v === null || v === undefined ? 'N/A (Unobserved)' : (isRev ? money(v) : Number(v).toLocaleString());
    const hasVar = varAmt !== null && varAmt !== undefined;
    const varClass = hasVar ? (varAmt >= 0 ? 'pos' : 'neg') : 'neutral';

    container.append(h('div', { class: 'pred-kpi-grid' },
      h('div', { class: 'pred-kpi-card hero' },
        h('span', { class: 'pred-kpi-label', text: isRev ? 'Expected Full-Period Revenue' : 'Expected Full-Period Orders' }),
        h('span', { class: 'pred-kpi-val', text: fmtVal(expTotal) }),
        h('span', { class: 'pred-kpi-sub', text: `Full-catalog baseline AOV: ${kpis.expected_aov ? money(kpis.expected_aov) : 'N/A'}` })
      ),
      h('div', { class: 'pred-kpi-card' },
        h('span', { class: 'pred-kpi-label', text: isRev ? 'Observed Actual Revenue' : 'Observed Actual Orders' }),
        h('span', { class: 'pred-kpi-val', style: actTotal === null || actTotal === undefined ? 'color: var(--muted);' : 'color: var(--green);', text: fmtVal(actTotal) }),
        h('span', { class: 'pred-kpi-sub', text: actTotal === null || actTotal === undefined ? 'Future/unobserved horizon (null)' : 'Recorded completed POS transactions' })
      ),
      h('div', { class: 'pred-kpi-card' },
        h('span', { class: 'pred-kpi-label', text: isRev ? 'Matched Expected (Observed Span)' : 'Matched Expected Orders' }),
        h('span', { class: 'pred-kpi-val', text: fmtVal(expComp) }),
        h('span', { class: 'pred-kpi-sub', text: expComp === null || expComp === undefined ? (kpis.variance_unavailable_reason || 'No matched completed intervals') : 'Summed strictly over comparable observed buckets' })
      ),
      h('div', { class: `pred-kpi-card pred-var-${varClass}` },
        h('span', { class: 'pred-kpi-label', text: 'Comparable Variance (Actual - Matched)' }),
        h('span', { class: 'pred-kpi-val', text: hasVar ? `${formatSignedValue(varAmt, isRev)} (${formatSignedPct(varPct)})` : 'Unavailable' }),
        h('span', { class: 'pred-kpi-sub', text: hasVar ? (varAmt >= 0 ? 'Observed tracking above matched expectation' : 'Observed tracking below matched expectation') : (kpis.variance_unavailable_reason || 'Cannot subtract partial/unmatched period') })
      )
    ));
  }

  /* ------------------------------------------------------------------ *
   *  Section 2: Trend (Chart D) & Residuals (Chart E)
   * ------------------------------------------------------------------ */
  function renderChartSection(container, v2) {
    const series = Array.isArray(v2.series) ? v2.series : [];
    const cov = v2.coverage || {};
    const band = (v2.model && v2.model.band) || {};
    const isRev = _predMetric === 'revenue';

    const hasAnyActuals = series.some(p => {
      const act = isRev ? p.actual_revenue : p.actual_orders;
      return act !== null && act !== undefined;
    });

    if (!hasAnyActuals) {
      _chartMode = 'trend';
      _chartView = 'expected';
      _forcedExpectedForFuture = true;
    } else if (_forcedExpectedForFuture) {
      _chartView = 'combined';
      _forcedExpectedForFuture = false;
    }

    const card = h('div', { class: 'pred-chart-card' });

    const modeSeg = h('div', { class: 'seg pred-chart-view-seg', role: 'group', 'aria-label': 'Chart mode' },
      h('button', { type: 'button', class: _chartMode === 'trend' ? 'on' : '', text: 'Trend Line', onclick: () => { _chartMode = 'trend'; drawChart(); } }),
      h('button', {
        type: 'button',
        class: _chartMode === 'residual' ? 'on' : '',
        disabled: !hasAnyActuals,
        title: !hasAnyActuals ? 'Residuals require observed actual sales' : 'View Actual minus Expected variance bars',
        text: 'Residuals',
        onclick: () => { if (!hasAnyActuals) return; _chartMode = 'residual'; drawChart(); }
      })
    );

    const viewSeg = h('div', { class: 'seg pred-chart-view-seg', id: 'predViewToggleSeg', role: 'group', 'aria-label': 'Series visibility' },
      ['combined', 'actual', 'expected'].map(vm => {
        const dis = !hasAnyActuals && vm !== 'expected';
        return h('button', {
          type: 'button',
          class: _chartView === vm ? 'on' : '',
          disabled: dis,
          title: dis ? 'Available once actual sales are recorded for this period' : '',
          dataset: { view: vm },
          text: vm === 'combined' ? 'Combined' : (vm === 'actual' ? 'Actual' : 'Expected'),
          onclick: () => {
            if (dis) return;
            _chartView = vm;
            _forcedExpectedForFuture = false;
            drawChart();
          }
        });
      })
    );

    const controlsRow = h('div', { class: 'pred-chart-controls-row' }, modeSeg, viewSeg);
    const subtitleEl = h('span', { class: 'chart-panel-subtitle' });
    const head = h('div', { class: 'chart-panel-head pred-section-head' },
      h('div', { class: 'chart-panel-title-wrap' },
        h('span', { class: 'chart-panel-title', text: 'Expected vs Actual Trajectory & Variance' }),
        subtitleEl
      ),
      controlsRow
    );

    const bandNoteEl = h('p', { class: 'pred-band-note' });
    const chartBody = h('div', { class: 'pred-chart-body' });
    card.append(head, bandNoteEl, chartBody);
    container.append(card);

    function drawChart() {
      if (_chartReg) _chartReg.destroy('predMain');
      chartBody.textContent = '';

      viewSeg.hidden = (_chartMode !== 'trend');
      modeSeg.querySelectorAll('button').forEach((b, i) => b.classList.toggle('on', (i === 0 ? 'trend' : 'residual') === _chartMode));
      viewSeg.querySelectorAll('button').forEach(b => b.classList.toggle('on', b.dataset.view === _chartView));

      if (!series.length) {
        chartBody.append(emptyState({ icon: '', title: 'No Forecast Series', desc: 'No points available for this horizon.', compact: true }));
        return;
      }

      if (_chartMode === 'residual') {
        const hasRes = series.some(p => {
          const act = isRev ? p.actual_revenue : p.actual_orders;
          const exp = isRev ? p.expected_comparable_revenue : p.expected_comparable_orders;
          return act !== null && act !== undefined && exp !== null && exp !== undefined;
        });
        subtitleEl.textContent = 'Actual minus matched comparable Expected, centered symmetrically around 0.';
        bandNoteEl.textContent = hasRes
          ? 'Green bars indicate actual exceeded matched expectation; red bars indicate shortfall. Future, partial, and unobserved points are omitted.'
          : (v2.kpis && v2.kpis.variance_unavailable_reason) || 'No comparable observed intervals inside this horizon to plot residuals.';

        if (!hasRes) {
          chartBody.append(emptyState({ icon: '', title: 'No Comparable Residuals', desc: bandNoteEl.textContent, compact: true }));
          return;
        }
        const canvas = h('canvas', { 'aria-label': 'Forecast residuals bar chart' });
        chartBody.append(canvas);
        requestAnimationFrame(() => {
          if (!document.body.contains(canvas)) return;
          const ch = analytics && analytics.renderForecastResidualChart(canvas, {
            series,
            metric: _predMetric,
            theme: analytics.getThemeTokens($('#predictiveModal'))
          });
          if (_chartReg && ch) _chartReg.set('predMain', ch);
        });
      } else {
        const showBandText = isRev && band.available
          ? `Shaded band: Typical forecast error range (± daily RMSE = ±${money((v2.model && v2.model.evaluation && v2.model.evaluation.rmse) || 0)}/day; empirical holdout error, not a statistical confidence interval).`
          : (isRev ? (band.reason || 'Error band omitted for this resolution.') : 'Error band omitted on Order-count view (RMSE is calibrated in PHP/day revenue only).');

        subtitleEl.textContent = !hasAnyActuals
          ? 'Dashed caramel = Expected forecast trajectory (future / unobserved period — no actual sales recorded yet).'
          : 'Solid green = Actual observed; dashed caramel = Expected; spanGaps disabled for honest future/unobserved gaps.';
        bandNoteEl.textContent = showBandText + (cov.cutoff_marker_key ? ` · Cutoff marker at ${cov.observation_cutoff}.` : '');

        const canvas = h('canvas', { 'aria-label': 'Expected vs Actual forecast line chart' });
        chartBody.append(canvas);
        requestAnimationFrame(() => {
          if (!document.body.contains(canvas)) return;
          const ch = analytics && analytics.renderForecastTrendChart(canvas, {
            series,
            metric: _predMetric,
            viewMode: _chartView,
            band,
            cutoffKey: cov.cutoff_marker_key,
            cutoffLabel: `Cutoff ${cov.observation_cutoff || ''}`,
            theme: analytics.getThemeTokens($('#predictiveModal'))
          });
          if (_chartReg && ch) _chartReg.set('predMain', ch);
        });
      }
    }

    drawChart();
  }

  /* ------------------------------------------------------------------ *
   *  Section 3: Quantified Factor Trace & Verified Insights
   * ------------------------------------------------------------------ */
  function renderQuantifiedDriversSection(container, v2) {
    const model = v2.model || {};
    const factors = model.factors || {};
    const breakdown = Array.isArray(model.factor_breakdown) ? model.factor_breakdown : [];
    const orderConv = factors.order_conversion || {};

    const sec = h('section', { class: 'pred-explain-section' },
      renderSectionHeader(
        'Quantified Forecast Drivers & Reconciliation',
        `Exact sequential model contributions summing cleanly to ${money(factors.reconciled_expected_sales_php || 0)} (reconciliation delta: ${money(factors.reconciliation_delta_php || 0)}).`
      )
    );

    if (breakdown.length) {
      const table = h('table', { class: 'table pred-breakdown-table' },
        h('thead', {}, h('tr', {},
          h('th', { text: 'Model Step' }),
          h('th', { class: 'num', text: 'Applied Multiplier / Offset' }),
          h('th', { class: 'num', text: 'PHP Contribution' }),
          h('th', { class: 'num', text: 'Running Total' }),
          h('th', { text: 'Basis' })
        )),
        h('tbody', {},
          breakdown.map(row => {
            const cVal = Number(row.contribution_php || 0);
            const sign = row.step === 'baseline' ? '' : (cVal > 0 ? '+' : (cVal < 0 ? '-' : ''));
            const multStr = row.applied_factor === null || row.applied_factor === undefined
              ? 'Aggregated'
              : (row.step === 'trend' ? `${row.applied_factor}d offset` : `${Number(row.applied_factor).toFixed(row.step === 'baseline' || row.step === 'floor_rounding' ? 2 : 4)}×`);
            return h('tr', {},
              h('td', { style: 'font-weight: 700;', text: row.label }),
              h('td', { class: 'num', text: multStr }),
              h('td', {
                class: 'num',
                style: row.step === 'baseline' ? 'font-weight:700;' : (cVal >= 0 ? 'color: var(--green); font-weight:700;' : 'color: var(--red); font-weight:700;'),
                text: `${sign}${money(Math.abs(cVal))}`
              }),
              h('td', { class: 'num', style: 'font-weight: 700;', text: money(row.running_total_php || 0) }),
              h('td', { style: 'color: var(--muted); font-size: 12px;', text: row.note || '' })
            );
          })
        )
      );
      sec.append(h('div', { class: 'pred-table-card', style: 'margin-bottom: 14px;' },
        h('div', { class: 'pred-table-scroll' }, table),
        h('div', {
          class: 'pred-table-note',
          text: `Order Conversion Basis: ${orderConv.expected_orders || 0} projected orders · Calibrated grand AOV ${money(orderConv.grand_aov_php || 0)} · Horizon implied AOV ${orderConv.horizon_implied_aov_php ? money(orderConv.horizon_implied_aov_php) : 'N/A'}. ${orderConv.note || ''}`
        })
      ));
    }

    const insightHost = h('div');
    if (analytics && Array.isArray(v2.insights)) {
      analytics.renderInsightsGrid(insightHost, v2.insights);
    }
    sec.append(insightHost);
    container.append(sec);
  }

  /* ------------------------------------------------------------------ *
   *  Section 4: Peak Demand Intelligence
   * ------------------------------------------------------------------ */
  function renderPeakDemandSection(container, peak) {
    const pHour = peak.peak_hour || {};
    const pDay = peak.peak_day || {};
    const pMonth = peak.peak_month || {};
    const ranking = Array.isArray(pHour.ranking) ? pHour.ranking : [];

    const sec = h('section', { class: 'pred-peak-section' },
      renderSectionHeader('Peak Demand Intelligence', 'Hourly rush windows, peak calendar day, and peak calendar month within scope.')
    );

    const grid = h('div', { class: 'pred-peak-grid' });

    const hourToggle = h('button', {
      type: 'button',
      class: `btn ghost small pred-detail-btn${_showDetailedHours ? ' active' : ''}`,
      text: _showDetailedHours ? 'Hide Top Hours' : 'Top 5 Hours',
      onclick: () => {
        _showDetailedHours = !_showDetailedHours;
        const det = hourCard.querySelector('.pred-breakdown-details');
        if (det) det.hidden = !_showDetailedHours;
        hourToggle.textContent = _showDetailedHours ? 'Hide Top Hours' : 'Top 5 Hours';
        hourToggle.classList.toggle('active', _showDetailedHours);
      }
    });

    const hourCard = h('div', { class: 'pred-peak-card' },
      h('div', { class: 'pred-peak-head' },
        h('span', { class: 'pred-peak-title', text: 'Peak Rush Hour' }),
        h('span', { class: 'pred-peak-badge', text: `${pHour.expected_orders || 0} orders` })
      ),
      h('span', { class: 'pred-peak-highlight', text: pHour.label || 'N/A' }),
      h('div', { class: 'pred-peak-meta' },
        h('span', { text: `Projected Sales: ${money(pHour.expected_sales || 0)}` }),
        ranking.length ? hourToggle : null
      ),
      ranking.length ? h('div', { class: 'pred-breakdown-details', hidden: !_showDetailedHours },
        h('table', { class: 'pred-breakdown-table' },
          h('thead', {}, h('tr', {}, h('th', { text: 'Window' }), h('th', { class: 'num', text: 'Orders' }), h('th', { class: 'num', text: 'Sales' }))),
          h('tbody', {}, ranking.map(r => h('tr', {}, h('td', { text: r.window }), h('td', { class: 'num', text: String(r.orders) }), h('td', { class: 'num', text: money(r.sales) }))))
        )
      ) : null
    );
    grid.append(hourCard);

    if (pDay) {
      const hasDayAct = pDay.actual_sales !== null && pDay.actual_sales !== undefined;
      grid.append(h('div', { class: 'pred-peak-card' },
        h('div', { class: 'pred-peak-head' },
          h('span', { class: 'pred-peak-title', text: _predPeriod === 'daily' ? 'Selected Day' : 'Peak Forecast Day' }),
          h('span', { class: 'pred-peak-badge', text: pDay.day_name || 'Day' })
        ),
        h('span', { class: 'pred-peak-highlight', text: pDay.label || 'N/A' }),
        h('div', { class: 'pred-peak-meta pred-peak-meta-stack' },
          h('span', { text: `Expected: ${money(pDay.expected_sales || 0)}` }),
          hasDayAct ? h('span', { class: 'pred-peak-actual', text: `Actual: ${money(pDay.actual_sales)}` }) : null
        )
      ));
    }

    if (pMonth) {
      const hasMAct = pMonth.actual_sales !== null && pMonth.actual_sales !== undefined;
      grid.append(h('div', { class: 'pred-peak-card' },
        h('div', { class: 'pred-peak-head' },
          h('span', { class: 'pred-peak-title', text: _predPeriod === 'month' ? 'Selected Month' : 'Peak Month' }),
          h('span', { class: 'pred-peak-badge', text: pMonth.month || 'Month' })
        ),
        h('span', { class: 'pred-peak-highlight', text: pMonth.month_name || 'N/A' }),
        h('div', { class: 'pred-peak-meta pred-peak-meta-stack' },
          h('span', { text: `Expected: ${money(pMonth.expected_sales || 0)}` }),
          hasMAct ? h('span', { class: 'pred-peak-actual', text: `Actual: ${money(pMonth.actual_sales)}` }) : null
        )
      ));
    }

    sec.append(grid);
    container.append(sec);
  }

  /* ------------------------------------------------------------------ *
   *  Section 5: Category-Scoped Product & Ingredient Projections
   * ------------------------------------------------------------------ */
  function renderProjectionScopeSection(container, v2, data) {
    const allProds = (data.products_sold && data.products_sold.items) || [];
    const allMats = (data.materials_consumed && data.materials_consumed.items) || [];
    const fullTotalUnits = (data.products_sold && data.products_sold.total_expected_units) || 0;

    const host = h('section', { class: 'pred-projections-scope-wrap' });
    const catSeg = h('div', { class: 'seg pred-chart-view-seg', role: 'group', 'aria-label': 'Projection category filter' },
      ['all', 'drinks', 'snacks'].map(cat => h('button', {
        type: 'button',
        class: _projCategory === cat ? 'on' : '',
        text: cat === 'all' ? 'All Categories' : (cat === 'drinks' ? 'Drinks Only' : 'Snacks Only'),
        onclick: () => { _projCategory = cat; renderScopedTables(); }
      }))
    );

    const scopeNote = h('p', { class: 'pred-scope-banner-note' });
    const tablesHost = h('div');
    host.append(
      renderSectionHeader('Product & Ingredient Projections', 'Filter projection display without altering full-catalog calibration or total sales forecast.', catSeg),
      scopeNote,
      tablesHost
    );
    container.append(host);

    function renderScopedTables() {
      catSeg.querySelectorAll('button').forEach((b, idx) => {
        const key = ['all', 'drinks', 'snacks'][idx];
        b.classList.toggle('on', key === _projCategory);
      });

      const scopedProds = _projCategory === 'all'
        ? allProds
        : allProds.filter(p => (p.macro_category || 'snacks') === _projCategory);
      const scopedExpUnits = scopedProds.reduce((a, b) => a + Number(b.expected_units || 0), 0);
      const hasActProds = scopedProds.some(p => p.actual_units !== null && p.actual_units !== undefined);
      const scopedActUnits = hasActProds ? scopedProds.reduce((a, b) => a + Number(b.actual_units || 0), 0) : null;

      const scopedMats = _projCategory === 'all'
        ? allMats
        : allMats
            .map(m => {
              const catAmt = m.expected_by_category ? Number(m.expected_by_category[_projCategory] || 0) : 0;
              if (catAmt <= 0) return null;
              return { ...m, overall_expected_amount: m.expected_amount, expected_amount: catAmt };
            })
            .filter(Boolean);

      scopeNote.textContent = _projCategory === 'all'
        ? `Showing full-menu projections (${fullTotalUnits.toLocaleString()} expected product units) and shared ingredient requirements.`
        : `Projection filter active (${_projCategory.toUpperCase()} ONLY): showing ${scopedExpUnits.toLocaleString()} of ${fullTotalUnits.toLocaleString()} projected units. Total Revenue Forecast (${money((v2.kpis && v2.kpis.expected_revenue) || 0)}) and overall stockout days remain full-menu because ingredients are shared.`;

      tablesHost.textContent = '';
      renderProductsCard(tablesHost, scopedProds, scopedExpUnits, scopedActUnits);
      renderMaterialsCard(tablesHost, scopedMats);
    }

    renderScopedTables();
  }

  function renderProductsCard(host, items, totExpectedUnits, totActualUnits) {
    const card = h('div', { class: 'pred-table-card' });
    const detailBtn = h('button', {
      type: 'button',
      class: `btn ghost small pred-detail-btn${_showDetailedProducts ? ' active' : ''}`,
      text: _showDetailedProducts ? 'Simple View' : 'Detailed View',
      onclick: () => { _showDetailedProducts = !_showDetailedProducts; paint(); }
    });
    const searchInput = h('input', {
      id: 'predProdSearch',
      type: 'text',
      class: 'pred-search-input',
      placeholder: 'Search product or category...',
      value: _prodFilterQuery,
      oninput: e => { _prodFilterQuery = e.target.value.toLowerCase().trim(); paint(); }
    });

    card.append(
      h('div', { class: 'pred-table-toolbar' },
        h('div', { class: 'chart-panel-title-wrap' },
          h('span', { class: 'chart-panel-title', text: 'Product Demand Forecast' }),
          h('span', { class: 'chart-panel-subtitle', text: 'Allocated whole units after full-catalog rounding.' })
        ),
        h('div', { class: 'pred-toolbar-controls' }, searchInput, detailBtn)
      ),
      h('div', { class: 'pred-mats-summary-bar' },
        h('div', { class: 'pred-mats-kpi' },
          h('span', { class: 'pred-mats-kpi-label', text: 'Scoped Expected Units' }),
          h('span', { class: 'pred-mats-kpi-val', text: Number(totExpectedUnits).toLocaleString() })
        ),
        h('div', { class: 'pred-mats-kpi' },
          h('span', { class: 'pred-mats-kpi-label', text: 'Scoped Actual Units' }),
          h('span', { class: 'pred-mats-kpi-val', style: totActualUnits !== null ? 'color: var(--green);' : 'color: var(--muted);', text: totActualUnits !== null ? Number(totActualUnits).toLocaleString() : 'N/A' })
        )
      )
    );

    const wrap = h('div', { id: 'predProductsTableWrap', class: 'pred-table-scroll' });
    card.append(wrap);
    host.append(card);

    function paint() {
      detailBtn.textContent = _showDetailedProducts ? 'Simple View' : 'Detailed View';
      detailBtn.classList.toggle('active', _showDetailedProducts);
      wrap.textContent = '';

      const filtered = items.filter(it => !_prodFilterQuery || (it.name || '').toLowerCase().includes(_prodFilterQuery) || (it.category || '').toLowerCase().includes(_prodFilterQuery));
      if (!filtered.length) {
        wrap.append(h('div', { style: 'padding: 20px; text-align: center; color: var(--muted);', text: 'No products match active category/search filter.' }));
        return;
      }

      const headers = _showDetailedProducts
        ? ['Rank', 'Product', 'Category', 'Unit Price', 'Expected Units', 'Est. Product Revenue', 'Actual Units']
        : ['Rank', 'Product', 'Expected Units', 'Actual Units'];

      const rows = filtered.map(p => {
        const actTxt = p.actual_units !== null && p.actual_units !== undefined ? Number(p.actual_units).toLocaleString() : '—';
        if (_showDetailedProducts) {
          return h('tr', {},
            h('td', { style: 'font-weight: 800; color: var(--caramel);', text: `#${p.rank}` }),
            h('td', { style: 'font-weight: 700;', text: p.name }),
            h('td', { style: 'color: var(--muted); font-size: 12px;', text: p.category }),
            h('td', { class: 'num', text: money(p.unit_price) }),
            h('td', { class: 'num', style: 'font-weight: 800;', text: Number(p.expected_units || 0).toLocaleString() }),
            h('td', { class: 'num', style: 'font-weight: 700; color: var(--caramel);', text: money(p.expected_revenue) }),
            h('td', { class: 'num', text: actTxt })
          );
        }
        return h('tr', {},
          h('td', { style: 'font-weight: 800; color: var(--caramel);', text: `#${p.rank}` }),
          h('td', {}, h('div', { style: 'font-weight: 700;', text: p.name }), h('div', { class: 'pred-sub-cell', text: p.category })),
          h('td', { class: 'num', style: 'font-weight: 800;', text: Number(p.expected_units || 0).toLocaleString() }),
          h('td', { class: 'num', text: actTxt })
        );
      });

      wrap.append(h('table', { class: `table${_showDetailedProducts ? '' : ' pred-table-compact'}`, style: 'margin: 0;' },
        h('thead', {}, h('tr', {}, headers.map((txt, i) => h('th', { class: i >= (_showDetailedProducts ? 3 : 2) ? 'num' : '', text: txt })))),
        h('tbody', {}, ...rows)
      ));
    }

    paint();
  }

  function renderMaterialsCard(host, items) {
    const card = h('div', { class: 'pred-table-card' });
    const detailBtn = h('button', {
      type: 'button',
      class: `btn ghost small pred-detail-btn${_showDetailedMaterials ? ' active' : ''}`,
      text: _showDetailedMaterials ? 'Simple View' : 'Detailed View',
      onclick: () => { _showDetailedMaterials = !_showDetailedMaterials; paint(); }
    });
    const searchInput = h('input', {
      id: 'predMatSearch',
      type: 'text',
      class: 'pred-search-input',
      placeholder: 'Search ingredient or supply...',
      value: _matFilterQuery,
      oninput: e => { _matFilterQuery = e.target.value.toLowerCase().trim(); paint(); }
    });

    card.append(
      h('div', { class: 'pred-table-toolbar' },
        h('div', { class: 'chart-panel-title-wrap' },
          h('span', { class: 'chart-panel-title', text: 'Ingredient & Packaging Requirements' }),
          h('span', { class: 'chart-panel-subtitle', text: 'Recipe-driven burn across 12oz/16oz/22oz cup mixes; Days of Stock reflects shared total store inventory.' })
        ),
        h('div', { class: 'pred-toolbar-controls' }, searchInput, detailBtn)
      )
    );

    const wrap = h('div', { id: 'predMaterialsTableWrap', class: 'pred-table-scroll' });
    card.append(wrap);
    host.append(card);

    function paint() {
      detailBtn.textContent = _showDetailedMaterials ? 'Simple View' : 'Detailed View';
      detailBtn.classList.toggle('active', _showDetailedMaterials);
      wrap.textContent = '';

      const filtered = items.filter(it => !_matFilterQuery || (it.name || '').toLowerCase().includes(_matFilterQuery));
      if (!filtered.length) {
        wrap.append(h('div', { style: 'padding: 20px; text-align: center; color: var(--muted);', text: 'No ingredients match active category/search filter.' }));
        return;
      }

      const headers = _showDetailedMaterials
        ? ['Ingredient / Supply', 'Scoped Usage', 'Full-Menu Usage', 'Actual Used', 'Current Stock', 'Full Daily Burn', 'Est. Days Left', 'Status']
        : ['Ingredient / Supply', 'Scoped Usage', 'Current Stock', 'Est. Days Left', 'Status'];

      const rows = filtered.map(m => {
        const burnRate = Number(m.daily_burn_rate || 0);
        const daysTxt = burnRate > 0 ? (Number(m.days_until_stockout) >= 90 ? '> 90d' : `${Number(m.days_until_stockout).toFixed(1)}d`) : 'N/A';
        const fullExp = Number(m.overall_expected_amount ?? m.expected_amount ?? 0);
        const actTxt = m.actual_amount !== null && m.actual_amount !== undefined ? `${Number(m.actual_amount).toLocaleString()} ${m.unit_measure}` : '—';

        if (_showDetailedMaterials) {
          return h('tr', {},
            h('td', { style: 'font-weight: 700;', text: m.name }),
            h('td', { class: 'num', style: 'font-weight: 800;', text: `${Number(m.expected_amount).toLocaleString()} ${m.unit_measure}` }),
            h('td', { class: 'num', text: `${fullExp.toLocaleString()} ${m.unit_measure}` }),
            h('td', { class: 'num', text: actTxt }),
            h('td', { class: 'num', text: `${Number(m.current_stock).toLocaleString()} ${m.unit_measure}` }),
            h('td', { class: 'num', text: `${burnRate.toFixed(1)} / day` }),
            h('td', { class: 'num', text: daysTxt }),
            h('td', {}, h('span', { class: `stock-badge ${m.status_class || 'healthy'}`, text: m.status || 'Healthy' }))
          );
        }
        return h('tr', {},
          h('td', { style: 'font-weight: 700;', text: m.name }),
          h('td', { class: 'num', style: 'font-weight: 800;', text: `${Number(m.expected_amount).toLocaleString()} ${m.unit_measure}` }),
          h('td', { class: 'num', text: `${Number(m.current_stock).toLocaleString()} ${m.unit_measure}` }),
          h('td', { class: 'num', text: daysTxt }),
          h('td', {}, h('span', { class: `stock-badge ${m.status_class || 'healthy'}`, text: m.status || 'Healthy' }))
        );
      });

      wrap.append(h('table', { class: `table${_showDetailedMaterials ? '' : ' pred-table-compact'}`, style: 'margin: 0;' },
        h('thead', {}, h('tr', {}, headers.map((txt, i) => h('th', { class: i > 0 && i < headers.length - 1 ? 'num' : '', text: txt })))),
        h('tbody', {}, ...rows)
      ));
    }

    paint();
  }

  /* ------------------------------------------------------------------ *
   *  Section 6: Model Evaluation & Diagnostics
   * ------------------------------------------------------------------ */
  function renderModelAuditSection(container, evalData, v2) {
    const algoName = evalData.algorithm || 'Multi-Seasonal Decomposition & Linear Trend Regression';
    const hasAcc = evalData.accuracy_pct !== null && evalData.accuracy_pct !== undefined;
    const hasWape = evalData.wape_pct !== null && evalData.wape_pct !== undefined;
    const hasMae = evalData.mae !== null && evalData.mae !== undefined;
    const hasRmse = evalData.rmse !== null && evalData.rmse !== undefined;
    const cov = (v2 && v2.coverage) || {};
    const band = (v2 && v2.model && v2.model.band) || {};
    const grandMean = evalData.grand_daily_mean !== undefined && evalData.grand_daily_mean !== null
      ? money(evalData.grand_daily_mean)
      : 'Unavailable';
    const paydayLift = evalData.payday_lift_pct !== undefined && evalData.payday_lift_pct !== null
      ? formatSignedPct(Number(evalData.payday_lift_pct).toFixed(1))
      : 'N/A';
    const weekendSurge = evalData.weekend_surge_pct !== undefined && evalData.weekend_surge_pct !== null
      ? formatSignedPct(Number(evalData.weekend_surge_pct).toFixed(1))
      : 'N/A';
    const trainDays = Number(cov.training_days || evalData.training_days || 0);
    const cutoffStr = cov.observation_cutoff || evalData.observation_cutoff || 'latest';
    const spanStr = (cov.first_tx_date && cov.latest_tx_date)
      ? `${cov.first_tx_date} to ${cov.latest_tx_date}`
      : `Up to ${cutoffStr}`;
    const fullYearTxt = cov.has_full_year_history
      ? 'Full annual seasonal cycle active'
      : 'Partial-year history (<360d seasonal guard)';

    const sec = h('div', { class: 'pred-explain-section', style: 'margin-bottom: 24px;' });
    let detailsPanel;
    const toggleBtn = h('button', {
      type: 'button',
      class: `btn ghost small pred-detail-btn${_showMethodDetails ? ' active' : ''}`,
      text: _showMethodDetails ? 'Hide Technical Details' : 'Show Technical Details',
      onclick: () => {
        _showMethodDetails = !_showMethodDetails;
        if (detailsPanel) detailsPanel.hidden = !_showMethodDetails;
        toggleBtn.textContent = _showMethodDetails ? 'Hide Technical Details' : 'Show Technical Details';
        toggleBtn.classList.toggle('active', _showMethodDetails);
      }
    });

    sec.append(
      renderSectionHeader('Model Evaluation & Calibration Diagnostics', algoName, toggleBtn),
      h('div', { class: 'pred-mats-summary-bar' },
        h('div', { class: 'pred-mats-kpi' },
          h('span', { class: 'pred-mats-kpi-label', text: 'Holdout Score (100 - WAPE)' }),
          h('span', { class: 'pred-mats-kpi-val', style: 'color: var(--caramel);', text: hasAcc ? `${evalData.accuracy_pct}%` : 'Unavailable' })
        ),
        h('div', { class: 'pred-mats-kpi' },
          h('span', { class: 'pred-mats-kpi-label', text: 'WAPE' }),
          h('span', { class: 'pred-mats-kpi-val', text: hasWape ? `${evalData.wape_pct}%` : 'Unavailable' })
        ),
        h('div', { class: 'pred-mats-kpi' },
          h('span', { class: 'pred-mats-kpi-label', text: 'Daily MAE' }),
          h('span', { class: 'pred-mats-kpi-val', text: hasMae ? money(evalData.mae) : 'Unavailable' })
        ),
        h('div', { class: 'pred-mats-kpi' },
          h('span', { class: 'pred-mats-kpi-label', text: 'Daily RMSE (Error Band)' }),
          h('span', { class: 'pred-mats-kpi-val', text: hasRmse ? money(evalData.rmse) : 'Unavailable' })
        )
      )
    );

    detailsPanel = h('div', { class: 'pred-method-details', hidden: !_showMethodDetails },
      h('div', { class: 'pred-explain-grid' },
        h('div', { class: 'pred-explain-card' },
          h('strong', { class: 'pred-explain-title', text: '1. Forecasting Pipeline' }),
          h('p', {
            class: 'pred-explain-desc',
            text: 'Completed POS days undergo IQR winsorization, then combine Grand Daily Mean, a 60-day clamped linear trend slope, Day-of-Week, Month-of-Year, Quincena Payday, and Operating-Day Ratio before ₱100 floor rounding.'
          }),
          h('span', { class: 'pred-factor-metric', text: `Grand Daily Mean: ${grandMean}` })
        ),
        h('div', { class: 'pred-explain-card' },
          h('strong', { class: 'pred-explain-title', text: '2. Calibrated Drivers & Span' }),
          h('p', {
            class: 'pred-explain-desc',
            text: `Calibrated on ${trainDays.toLocaleString()} operating days (${spanStr}, cutoff ${cutoffStr}). ${fullYearTxt}.`
          }),
          h('span', { class: 'pred-factor-metric', text: `Payday Lift: ${paydayLift} · Weekend Surge: ${weekendSurge}` })
        ),
        h('div', { class: 'pred-explain-card' },
          h('strong', { class: 'pred-explain-title', text: '3. Holdout Validation & Scope' }),
          h('p', {
            class: 'pred-explain-desc',
            text: `Accuracy and error metrics come from trailing holdout backtesting in PHP/day. Shaded ± daily RMSE is empirical backtest dispersion (not a 95% confidence interval); category filter scopes products & materials only.`
          }),
          h('span', { class: 'pred-factor-metric', text: band.available ? 'Band: ± Daily RMSE active' : (band.reason || 'Band omitted on this granularity') })
        )
      )
    );
    sec.append(detailsPanel);
    container.append(sec);
  }

  /* ------------------------------------------------------------------ *
   *  Event Listeners & Modal Lifecycle Cleanup
   * ------------------------------------------------------------------ */
  function initPredictiveEvents() {
    if (currentUser.role !== 'manager' || _eventsInit) return;
    _eventsInit = true;

    $$('#predPeriodSeg button').forEach(btn => {
      btn.addEventListener('click', () => {
        _predPeriod = btn.dataset.predPeriod;
        loadPredictiveView();
      });
    });

    const prevBtn = $('#predPrevPeriodBtn');
    if (prevBtn) prevBtn.addEventListener('click', () => {
      if (_predPeriod === 'custom') return;
      if (_predPeriod === 'daily') _targetDate = toIsoDate(addDays(parseIsoDate(_targetDate), -1));
      else if (_predPeriod === '7days') _startDate7 = toIsoDate(addDays(parseIsoDate(_startDate7), -7));
      else if (_predPeriod === 'month') {
        const [y, m] = _targetMonth.split('-').map(Number);
        const p = addMonths(y, m - 1, -1);
        _targetMonth = `${p.year}-${pad2(p.month + 1)}`;
      } else if (_predPeriod === 'year') {
        _targetYear = Math.max(2020, _targetYear - 1);
      }
      loadPredictiveView();
    });

    const nextBtn = $('#predNextPeriodBtn');
    if (nextBtn) nextBtn.addEventListener('click', () => {
      if (_predPeriod === 'custom') return;
      if (_predPeriod === 'daily') _targetDate = toIsoDate(addDays(parseIsoDate(_targetDate), 1));
      else if (_predPeriod === '7days') _startDate7 = toIsoDate(addDays(parseIsoDate(_startDate7), 7));
      else if (_predPeriod === 'month') {
        const [y, m] = _targetMonth.split('-').map(Number);
        const p = addMonths(y, m - 1, 1);
        _targetMonth = `${p.year}-${pad2(p.month + 1)}`;
      } else if (_predPeriod === 'year') {
        _targetYear = Math.min(2035, _targetYear + 1);
      }
      loadPredictiveView();
    });

    const jumpToday = $('#predJumpTodayBtn');
    if (jumpToday) jumpToday.addEventListener('click', () => { _targetDate = manilaParts().iso; loadPredictiveView(); });
    const jumpTom = $('#predJumpTomorrowBtn');
    if (jumpTom) jumpTom.addEventListener('click', () => { _targetDate = manilaParts().tomorrowIso; loadPredictiveView(); });
    const jumpCur7 = $('#predJumpCurrent7Btn');
    if (jumpCur7) jumpCur7.addEventListener('click', () => { _startDate7 = manilaParts().current7StartIso; loadPredictiveView(); });
    const jumpN7 = $('#predJumpNext7Btn');
    if (jumpN7) jumpN7.addEventListener('click', () => { _startDate7 = manilaParts().tomorrowIso; loadPredictiveView(); });
    const jumpThisM = $('#predJumpThisMonthBtn');
    if (jumpThisM) jumpThisM.addEventListener('click', () => { _targetMonth = manilaParts().thisMonthYm; loadPredictiveView(); });
    const jumpNM = $('#predJumpNextMonthBtn');
    if (jumpNM) jumpNM.addEventListener('click', () => { _targetMonth = manilaParts().nextMonthYm; loadPredictiveView(); });
    const jumpThisY = $('#predJumpThisYearBtn');
    if (jumpThisY) jumpThisY.addEventListener('click', () => { _targetYear = manilaParts().year; loadPredictiveView(); });
    const jumpNY = $('#predJumpNextYearBtn');
    if (jumpNY) jumpNY.addEventListener('click', () => { _targetYear = manilaParts().year + 1; loadPredictiveView(); });

    const dP = $('#predDatePicker');
    if (dP) dP.addEventListener('change', () => { if (/^\d{4}-\d{2}-\d{2}$/.test(dP.value || '')) { _targetDate = dP.value; loadPredictiveView(); } });
    const s7 = $('#pred7DayPicker');
    if (s7) s7.addEventListener('change', () => { if (/^\d{4}-\d{2}-\d{2}$/.test(s7.value || '')) { _startDate7 = s7.value; loadPredictiveView(); } });
    const mP = $('#predMonthPicker');
    if (mP) mP.addEventListener('change', () => { if (/^\d{4}-\d{2}$/.test(mP.value || '')) { _targetMonth = mP.value; loadPredictiveView(); } });
    const yP = $('#predYearPicker');
    if (yP) yP.addEventListener('change', () => {
      const yr = parseInt(yP.value, 10);
      if (Number.isInteger(yr) && yr >= 2020 && yr <= 2035) { _targetYear = yr; loadPredictiveView(); }
    });

    const applyCustomBtn = $('#predApplyCustomBtn');
    if (applyCustomBtn) applyCustomBtn.addEventListener('click', () => {
      const sv = ($('#predCustomStart') && $('#predCustomStart').value) || '';
      const ev = ($('#predCustomEnd') && $('#predCustomEnd').value) || '';
      if (!/^\d{4}-\d{2}-\d{2}$/.test(sv) || !/^\d{4}-\d{2}-\d{2}$/.test(ev)) {
        toast('Please enter valid From and To dates.', 'error', 3500);
        return;
      }
      if (ev < sv) {
        toast('End date cannot precede start date.', 'error', 3500);
        return;
      }
      const spanDays = Math.round((parseIsoDate(ev) - parseIsoDate(sv)) / 86400000) + 1;
      if (spanDays > 365) {
        toast('Custom forecast horizon cannot exceed 365 inclusive days.', 'error', 3500);
        return;
      }
      _customStart = sv;
      _customEnd = ev;
      _predPeriod = 'custom';
      loadPredictiveView();
    });

    const recalcBtn = $('#predRecalculateBtn');
    if (recalcBtn) recalcBtn.addEventListener('click', () => {
      toast('Recalculating forecast model from latest transaction data...', 'info', 2000);
      loadPredictiveView();
    });

    const printPredBtn = $('#printPredictiveBtn');
    if (printPredBtn) printPredBtn.addEventListener('click', () => {
      delete document.body.dataset.printTarget;
      window.print();
    });

    const predExportBtn = $('#predExportExcelBtn');
    if (predExportBtn) predExportBtn.addEventListener('click', async () => {
      if (_exportInFlight) return;
      _exportInFlight = true;
      predExportBtn.disabled = true;
      const origLabel = predExportBtn.textContent;
      predExportBtn.textContent = 'Exporting (.xlsx)…';

      let url = `api/export_excel.php?type=predictive&mode=${encodeURIComponent(_predPeriod)}&category=${encodeURIComponent(_projCategory)}`;
      if (_predPeriod === 'year') {
        url += `&start=${encodeURIComponent(_targetYear)}-01-01&end=${encodeURIComponent(_targetYear)}-12-31&year=${encodeURIComponent(_targetYear)}`;
      } else if (_predPeriod === 'month') {
        const [y, m] = _targetMonth.split('-').map(Number);
        const lastD = new Date(y, m, 0).getDate();
        url += `&start=${encodeURIComponent(_targetMonth)}-01&end=${encodeURIComponent(_targetMonth)}-${pad2(lastD)}&month=${encodeURIComponent(_targetMonth)}`;
      } else if (_predPeriod === '7days') {
        const end7 = toIsoDate(addDays(parseIsoDate(_startDate7), 6));
        url += `&start=${encodeURIComponent(_startDate7)}&end=${encodeURIComponent(end7)}&start_date=${encodeURIComponent(_startDate7)}`;
      } else if (_predPeriod === 'custom') {
        url += `&start=${encodeURIComponent(_customStart)}&end=${encodeURIComponent(_customEnd)}&start_date=${encodeURIComponent(_customStart)}&end_date=${encodeURIComponent(_customEnd)}`;
      } else {
        url += `&date=${encodeURIComponent(_targetDate)}`;
      }

      toast('Generating Predictive Machine Learning Excel Workbook (.xlsx)…', 'success', 2000);
      try {
        const res = await fetch(url, { cache: 'no-store', credentials: 'same-origin' });
        if (res.status === 401) {
          window.location.href = 'login.php?timeout=1';
          return;
        }
        const ctype = String(res.headers.get('content-type') || '').toLowerCase();
        if (!res.ok || ctype.includes('application/json')) {
          let errMsg = `Predictive export failed (HTTP ${res.status}).`;
          try {
            const payload = await res.json();
            if (payload && payload.error) errMsg = payload.error;
          } catch (_) {}
          toast(errMsg, 'error', 4500);
          return;
        }
        const blob = await res.blob();
        if (!blob || blob.size === 0) {
          toast('Export returned an empty file. Please try again.', 'error', 4000);
          return;
        }
        let filename = `DK_Cafe_Predictive_${_predPeriod}.xlsx`;
        const disp = res.headers.get('content-disposition') || '';
        const fnMatch = disp.match(/filename\*?=(?:UTF-8'')?["']?([^"';]+)["']?/i);
        if (fnMatch && fnMatch[1]) filename = decodeURIComponent(fnMatch[1].trim());
        const blobUrl = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = blobUrl;
        link.download = filename;
        document.body.appendChild(link);
        link.click();
        link.remove();
        setTimeout(() => URL.revokeObjectURL(blobUrl), 15000);
      } catch (_) {
        toast('Could not download Predictive Excel file. Please check your connection.', 'error', 4500);
      } finally {
        _exportInFlight = false;
        predExportBtn.disabled = false;
        predExportBtn.textContent = origLabel || 'Export Forecast (.xlsx)';
      }
    });

    const mgrOpenPredBtn = $('#mgrOpenPredictiveBtn');
    if (mgrOpenPredBtn) mgrOpenPredBtn.addEventListener('click', () => window.CafeFlow.nav.showView('predictive'));

    const predModal = $('#predictiveModal');
    if (predModal && typeof MutationObserver !== 'undefined') {
      const obs = new MutationObserver(() => {
        if (predModal.hidden) destroyAllPredCharts();
      });
      obs.observe(predModal, { attributes: true, attributeFilter: ['hidden'] });
    }

    window.addEventListener('cafeflow:themechange', () => {
      const modal = $('#predictiveModal');
      const container = $('#predictiveBody');
      if (modal && !modal.hidden && container && _activeData) {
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
