/**
 * CafeFlow POS - Unified Sales Report & Analytics Module
 *
 * Renders one consistent layout across all 6 report ranges (Today, Date, 7-Day, Month,
 * Yearly, and Custom) with composable payment & category filters,
 * Chart.js v4 single-axis trend, horizontal top products, 100% stacked payment mix,
 * data-driven insights, scoped waste & loss summary, and filtered transaction history.
 */
'use strict';

window.CafeFlow = window.CafeFlow || {};

(() => {
  const { $, $$, money, escapeHtml, h, toast, emptyState, pad2, toIsoDate, toIsoMonth, parseIsoDate, addDays, addMonths, formatHour, dayLabel } = window.CafeFlow.utils;
  const currentUser = (window.CafeFlow.config && window.CafeFlow.config.currentUser) || window.currentUser || window.CafeFlowUser || { role: 'barista' };
  const api = window.CafeFlow.api;
  const analytics = window.CafeFlow.analytics;
  const viewReceipt = (txId) => window.CafeFlow.receipt ? window.CafeFlow.receipt.viewReceipt(txId) : null;

  /* ------------------------------------------------------------------ *
   *  Manila Date Helpers & State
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

  function manilaNowParts() {
    const iso = manilaTodayIso();
    const dt = parseIsoDate(iso) || new Date();
    return { iso, year: dt.getFullYear(), month: dt.getMonth(), ym: iso.slice(0, 7) };
  }

  const initParts = manilaNowParts();
  let reportRange = 'today'; // 'today' | 'date' | '7days' | 'month' | 'year' | 'custom'
  let selectedDate = initParts.iso;
  let selected7DayStart = toIsoDate(addDays(parseIsoDate(initParts.iso), -6));
  let selectedMonth = initParts.ym;
  let selectedYear = initParts.year;
  let customStartDate = toIsoDate(addDays(parseIsoDate(initParts.iso), -29));
  let customEndDate = initParts.iso;

  let filterPayment = 'all';   // 'all' | 'cash' | 'gcash'
  let filterCategory = 'all';  // 'all' | 'drinks' | 'snacks'

  let trendMetric = 'revenue'; // 'revenue' | 'orders' | 'aov'
  let trendInterval = 'auto'; // 'auto' | 'weekly'
  let trendShowMovingAvg = true;
  let paymentMixMode = 'share'; // 'share' | 'volume'
  let topLocalCat = 'all';     // 'all' | 'drinks' | 'snacks'
  let topLocalLimit = 5;       // 5 | 10

  let calYear = initParts.year;
  let calMonth = initParts.month;
  let calDrawerOpen = false;

  let _reportReqSeq = 0;
  let _lastReportData = null;
  let _lastScrollPeriodKey = '';
  let _isExporting = false;
  let _reportEventsInitialized = false;
  const _chartReg = analytics ? analytics.createChartRegistry() : null;

  const MONTH_NAMES = [
    'January', 'February', 'March', 'April', 'May', 'June',
    'July', 'August', 'September', 'October', 'November', 'December'
  ];

  function hasActiveDimensionFilters() {
    return filterPayment !== 'all' || filterCategory !== 'all';
  }

  function resetFilters(silent = false) {
    filterPayment = 'all';
    filterCategory = 'all';
    topLocalCat = 'all';
    syncToolbarUI();
    if (!silent) {
      loadReport();
    }
  }

  function getActivePeriodBounds() {
    const todayIso = manilaTodayIso();
    if (reportRange === 'date') {
      return { start: selectedDate || todayIso, end: selectedDate || todayIso };
    }
    if (reportRange === '7days') {
      const s = selected7DayStart || toIsoDate(addDays(parseIsoDate(todayIso), -6));
      return { start: s, end: toIsoDate(addDays(parseIsoDate(s), 6)) };
    }
    if (reportRange === 'month') {
      const ym = selectedMonth || manilaNowParts().ym;
      const [yStr, mStr] = ym.split('-');
      const y = parseInt(yStr, 10) || manilaNowParts().year;
      const m = parseInt(mStr, 10) || (manilaNowParts().month + 1);
      const lastDay = new Date(y, m, 0).getDate();
      return { start: `${y}-${pad2(m)}-01`, end: `${y}-${pad2(m)}-${pad2(lastDay)}` };
    }
    if (reportRange === 'year') {
      const y = selectedYear || manilaNowParts().year;
      return { start: `${y}-01-01`, end: `${y}-12-31` };
    }
    if (reportRange === 'custom') {
      return { start: customStartDate || todayIso, end: customEndDate || todayIso };
    }
    return { start: todayIso, end: todayIso };
  }

  function destroyChart(ref) {
    if (ref && typeof ref.destroy === 'function') {
      try { ref.destroy(); } catch (_) {}
    }
    return null;
  }

  function destroyAllReportCharts() {
    if (_chartReg) _chartReg.destroyAll();
  }

  function buildHourlyDataset(byHour) {
    const totals = new Array(24).fill(0);
    const orders = new Array(24).fill(0);
    (byHour || []).forEach(hr => {
      if (hr.hour >= 0 && hr.hour < 24) {
        totals[hr.hour] = hr.total;
        orders[hr.hour] = hr.orders;
      }
    });
    return { totals, orders };
  }

  /* ------------------------------------------------------------------ *
   *  Toolbar Synchronization & Query URL Construction
   * ------------------------------------------------------------------ */
  function syncToolbarUI() {
    const yearlyBtn = $('#yearlyRangeBtn');
    if (yearlyBtn) yearlyBtn.hidden = false;

    const customBtn = $('#customRangeBtn');
    if (customBtn) customBtn.hidden = false;

    $$('#rangeSeg button').forEach(b => {
      b.classList.toggle('on', b.dataset.range === reportRange);
    });

    $$('#reportPayFilterSeg button').forEach(b => {
      b.classList.toggle('on', b.dataset.pay === filterPayment);
    });
    $$('#reportCatFilterSeg button').forEach(b => {
      b.classList.toggle('on', b.dataset.cat === filterCategory);
    });

    const todayGrp = $('#todayPickerGroup');
    if (todayGrp) todayGrp.hidden = reportRange !== 'today';
    const todayBadge = $('#todayBadgeLabel');
    if (todayBadge) todayBadge.textContent = `Today (${dayLabel(manilaTodayIso())})`;

    const dateGrp = $('#datePickerGroup');
    if (dateGrp) dateGrp.hidden = reportRange !== 'date';
    const sevenDayGrp = $('#sevenDayPickerGroup');
    if (sevenDayGrp) sevenDayGrp.hidden = reportRange !== '7days';
    const monthGrp = $('#monthPickerGroup');
    if (monthGrp) monthGrp.hidden = reportRange !== 'month';
    const yearGrp = $('#yearPickerGroup');
    if (yearGrp) yearGrp.hidden = reportRange !== 'year';
    const customGrp = $('#customPickerGroup');
    if (customGrp) customGrp.hidden = reportRange !== 'custom';

    const prevBtn = $('#prevPeriodBtn');
    const nextBtn = $('#nextPeriodBtn');
    if (prevBtn) prevBtn.disabled = reportRange === 'custom';
    if (nextBtn) nextBtn.disabled = reportRange === 'custom';

    const rDatePicker = $('#reportDatePicker');
    if (rDatePicker) rDatePicker.value = selectedDate;
    const r7DayPicker = $('#report7DayPicker');
    if (r7DayPicker) r7DayPicker.value = selected7DayStart;
    const rMonthPicker = $('#reportMonthPicker');
    if (rMonthPicker) rMonthPicker.value = selectedMonth;
    const rYearPicker = $('#reportYearPicker');
    if (rYearPicker && rYearPicker.value !== String(selectedYear)) {
      rYearPicker.value = String(selectedYear);
    }
    const rCustomStart = $('#reportCustomStart');
    if (rCustomStart && rCustomStart.value !== customStartDate) rCustomStart.value = customStartDate;
    const rCustomEnd = $('#reportCustomEnd');
    if (rCustomEnd && rCustomEnd.value !== customEndDate) rCustomEnd.value = customEndDate;

    const start7 = parseIsoDate(selected7DayStart);
    const end7 = addDays(start7, 6);
    const r7DayBadge = $('#report7DayBadge');
    if (r7DayBadge) r7DayBadge.textContent = `${dayLabel(selected7DayStart)} – ${dayLabel(toIsoDate(end7))}`;

    const calBtn = $('#toggleCalBtn');
    if (calBtn) {
      calBtn.classList.toggle('primary', calDrawerOpen);
      calBtn.classList.toggle('ghost', !calDrawerOpen);
    }
    const calDrawer = $('#reportCalDrawer');
    if (calDrawer) calDrawer.hidden = !calDrawerOpen;

    // Export button always stays enabled and matches the active period + filters
    const exportBtn = $('#exportExcelBtn');
    const filteredActive = hasActiveDimensionFilters();
    if (exportBtn) {
      exportBtn.disabled = _isExporting;
      exportBtn.textContent = _isExporting
        ? 'Exporting (.xlsx)…'
        : (filteredActive ? 'Export Filtered (.xlsx)' : 'Export Excel (.xlsx)');
      exportBtn.title = filteredActive
        ? 'Export active filtered view to Excel (.xlsx)'
        : 'Export executive multi-sheet workbook to Excel (.xlsx)';
    }

    const resetBtn = $('#resetReportFiltersBtn');
    if (resetBtn) {
      resetBtn.hidden = !filteredActive;
    }

    const tips = {
      today: 'Click any date below to inspect past daily reports',
      date: 'Click any date to view single-day report',
      '7days': 'Click any date to start a 7-day window',
      month: 'Navigate or click any date in that month',
      year: 'Inspect full-year revenue and product trends',
      custom: 'Enter start & end dates above and click Apply'
    };
    const tipEl = $('#calModeTip');
    if (tipEl) tipEl.textContent = tips[reportRange] || 'Select report date';
  }

  function getReportUrl() {
    let base = 'report.php?range=today';
    if (reportRange === 'date') base = `report.php?range=date&date=${encodeURIComponent(selectedDate)}`;
    else if (reportRange === '7days') base = `report.php?range=7days&start=${encodeURIComponent(selected7DayStart)}`;
    else if (reportRange === 'month') base = `report.php?range=month&month=${encodeURIComponent(selectedMonth)}`;
    else if (reportRange === 'year') base = `report.php?range=year&year=${encodeURIComponent(selectedYear)}`;
    else if (reportRange === 'custom') {
      base = `report.php?range=custom&start_date=${encodeURIComponent(customStartDate)}&end_date=${encodeURIComponent(customEndDate)}`;
    }
    base += `&payment_method=${encodeURIComponent(filterPayment)}&category=${encodeURIComponent(filterCategory)}`;
    return base;
  }

  async function loadReport() {
    syncToolbarUI();
    renderCalendar();
    const mySeq = ++_reportReqSeq;
    const body = $('#reportBody');
    const periodBounds = getActivePeriodBounds();
    const periodKey = `${reportRange}|${periodBounds.start}|${periodBounds.end}`;
    if (body) {
      if (_lastScrollPeriodKey !== periodKey) {
        body.scrollTop = 0;
        _lastScrollPeriodKey = periodKey;
      }
      body.textContent = '';
      body.append(h('div', { class: 'report-loading-state', text: 'Loading scoped analytics…' }));
    }

    try {
      const data = await api(getReportUrl());
      if (mySeq !== _reportReqSeq) return; // Discard stale response
      _lastReportData = data;
      renderReport(data);
    } catch (e) {
      if (mySeq !== _reportReqSeq) return;
      if (body) {
        body.textContent = '';
        body.append(emptyState({
          icon: '',
          title: 'Could Not Load Sales Report',
          desc: e.message || 'Please check the selected range or filters and try again.',
          compact: true
        }));
      }
      toast(e.message || 'Failed to load sales report', 'error', 4000);
    }
  }

  function stepPeriod(delta) {
    if (reportRange === 'custom') return;
    if (reportRange === 'year') {
      selectedYear += delta;
      calYear = selectedYear;
    } else if (reportRange === 'date') {
      selectedDate = toIsoDate(addDays(parseIsoDate(selectedDate), delta));
      const dt = parseIsoDate(selectedDate);
      calYear = dt.getFullYear();
      calMonth = dt.getMonth();
    } else if (reportRange === '7days') {
      selected7DayStart = toIsoDate(addDays(parseIsoDate(selected7DayStart), delta * 7));
      const dt = parseIsoDate(selected7DayStart);
      calYear = dt.getFullYear();
      calMonth = dt.getMonth();
    } else if (reportRange === 'month') {
      const [y, m] = selectedMonth.split('-').map(Number);
      const res = addMonths(y, m - 1, delta);
      selectedMonth = `${res.year}-${pad2(res.month + 1)}`;
      calYear = res.year;
      calMonth = res.month;
    } else if (reportRange === 'today') {
      reportRange = 'date';
      selectedDate = toIsoDate(addDays(parseIsoDate(manilaTodayIso()), delta));
      const dt = parseIsoDate(selectedDate);
      calYear = dt.getFullYear();
      calMonth = dt.getMonth();
    }
    loadReport();
  }

  /* ------------------------------------------------------------------ *
   *  Visual Calendar Drawer
   * ------------------------------------------------------------------ */
  function populateCalDropdowns() {
    const monthSelect = $('#calMonthSelect');
    const yearSelect = $('#calYearSelect');
    if (!monthSelect || !yearSelect || monthSelect.children.length > 0) return;

    MONTH_NAMES.forEach((name, idx) => {
      monthSelect.append(h('option', { value: String(idx), text: name }));
    });
    const curY = manilaNowParts().year;
    for (let y = curY - 4; y <= curY + 2; y++) {
      yearSelect.append(h('option', { value: String(y), text: String(y) }));
    }

    monthSelect.addEventListener('change', () => {
      calMonth = Number(monthSelect.value);
      renderCalendar();
    });
    yearSelect.addEventListener('change', () => {
      calYear = Number(yearSelect.value);
      renderCalendar();
    });
  }

  function renderCalendar() {
    populateCalDropdowns();
    const ms = $('#calMonthSelect');
    const ys = $('#calYearSelect');
    if (ms) ms.value = String(calMonth);
    if (ys) ys.value = String(calYear);

    const grid = $('#calDaysGrid');
    if (!grid) return;
    grid.textContent = '';

    const todayIso = manilaTodayIso();
    const start7Iso = selected7DayStart;
    const end7Iso = toIsoDate(addDays(parseIsoDate(selected7DayStart), 6));

    const firstDayIndex = new Date(calYear, calMonth, 1).getDay();
    const daysInMonth = new Date(calYear, calMonth + 1, 0).getDate();
    const daysInPrevMonth = new Date(calYear, calMonth, 0).getDate();

    const createCalDayButton = (dayNumber, iso, isOtherMonth) => {
      const btn = h('button', {
        type: 'button',
        class: 'cal-day' + (isOtherMonth ? ' other-month' : ''),
        dataset: { date: iso },
        text: String(dayNumber)
      });

      if (iso === todayIso) btn.classList.add('today');
      if (reportRange === 'date' && iso === selectedDate) btn.classList.add('selected');
      else if (reportRange === 'today' && iso === todayIso) btn.classList.add('selected');
      else if (reportRange === '7days') {
        if (iso === start7Iso) btn.classList.add('selected', 'range-start');
        else if (iso === end7Iso) btn.classList.add('selected', 'range-end');
        else if (iso > start7Iso && iso < end7Iso) btn.classList.add('in-range');
      } else if (reportRange === 'month' && !isOtherMonth && iso.startsWith(selectedMonth)) {
        btn.classList.add('in-range');
      } else if (reportRange === 'custom' && iso >= customStartDate && iso <= customEndDate) {
        if (iso === customStartDate) btn.classList.add('selected', 'range-start');
        else if (iso === customEndDate) btn.classList.add('selected', 'range-end');
        else btn.classList.add('in-range');
      }

      btn.addEventListener('click', () => {
        if (reportRange === 'today') reportRange = 'date';
        if (reportRange === 'date') selectedDate = iso;
        else if (reportRange === '7days') selected7DayStart = iso;
        else if (reportRange === 'month') selectedMonth = iso.slice(0, 7);
        else if (reportRange === 'year') selectedYear = parseInt(iso.slice(0, 4), 10);
        else if (reportRange === 'custom') {
          reportRange = 'date';
          selectedDate = iso;
        }
        loadReport();
      });

      if (reportRange === '7days') {
        btn.addEventListener('mouseenter', () => {
          const endIso = toIsoDate(addDays(parseIsoDate(iso), 6));
          $$('#calDaysGrid .cal-day').forEach(b => b.classList.toggle('range-preview', b.dataset.date >= iso && b.dataset.date <= endIso));
        });
        btn.addEventListener('mouseleave', () => {
          $$('#calDaysGrid .cal-day').forEach(b => b.classList.remove('range-preview'));
        });
      }
      return btn;
    };

    for (let i = firstDayIndex - 1; i >= 0; i--) {
      const dayNum = daysInPrevMonth - i;
      grid.append(createCalDayButton(dayNum, toIsoDate(new Date(calYear, calMonth - 1, dayNum)), true));
    }
    for (let d = 1; d <= daysInMonth; d++) {
      grid.append(createCalDayButton(d, `${calYear}-${pad2(calMonth + 1)}-${pad2(d)}`, false));
    }
    const nextPadding = (7 - ((firstDayIndex + daysInMonth) % 7)) % 7;
    for (let d = 1; d <= nextPadding; d++) {
      grid.append(createCalDayButton(d, toIsoDate(new Date(calYear, calMonth + 1, d)), true));
    }
  }

  /* ------------------------------------------------------------------ *
   *  Section 1: Executive KPI Grid (Preserving .sales-kpi-grid class for tests)
   * ------------------------------------------------------------------ */
  function renderExecutiveKpiGrid(r) {
    const v2 = r.analytics_v2 || {};
    const kpis = v2.kpis || {};
    const cmp = v2.comparison || {};
    const pay = v2.payments || {};
    const cov = v2.coverage || {};
    const s = r.summary || {};

    const revenue = Number(kpis.revenue ?? s.total ?? 0);
    const orders = Number(kpis.orders ?? s.orders ?? 0);
    const units = Number(kpis.units ?? s.items_sold ?? 0);
    const aov = (kpis.aov !== undefined) ? kpis.aov : (orders > 0 ? revenue / orders : null);
    const cash = Number(pay.cash ?? s.cash ?? 0);
    const gcash = Number(pay.gcash ?? s.gcash ?? 0);
    const other = Number(pay.other ?? s.other_payment ?? 0);
    const payTotal = cash + gcash + other;
    const cashPct = payTotal > 0 ? Math.round((cash / payTotal) * 100) : 0;
    const gcashPct = payTotal > 0 ? (other > 0 ? Math.round((gcash / payTotal) * 100) : (100 - cashPct)) : 0;
    const otherPct = payTotal > 0 && other > 0 ? Math.max(0, 100 - cashPct - gcashPct) : 0;

    let cmpText = 'Prior comparison unavailable';
    let cmpClass = 'neutral';
    if (cmp.comparable && cmp.revenue_delta_pct !== null && cmp.revenue_delta_pct !== undefined) {
      const sign = cmp.revenue_delta_pct >= 0 ? '▲ +' : '▼ ';
      cmpClass = cmp.revenue_delta_pct >= 0 ? 'up' : 'down';
      cmpText = `${sign}${cmp.revenue_delta_pct.toFixed(1)}% vs ${cmp.start_date}–${cmp.end_date}${cmp.matched_elapsed ? ' (matched elapsed)' : ''}`;
    } else if (cmp.reason) {
      cmpText = cmp.reason;
    }

    const revBasisLabel = kpis.revenue_basis === 'allocated_transaction_net'
      ? 'Allocated Net (After Discounts)'
      : 'Net Settled (Non-VAT)';

    const obsDays = cov.observed_days ?? (r.data_health ? r.data_health.operating_days : 0);
    const reqDays = cov.requested_days ?? (v2.period ? v2.period.days : 1);

    return h('div', { class: 'sales-kpi-grid' },
      h('div', { class: 'sales-kpi-card hero-gross' },
        h('div', { class: 'sales-kpi-top' },
          h('span', { class: 'sales-kpi-title', text: 'Scoped Sales Revenue' }),
          h('span', { class: 'sales-kpi-badge revenue', text: revBasisLabel })
        ),
        h('div', { class: 'sales-kpi-val', text: money(revenue) }),
        h('div', { class: `sales-kpi-sub kpi-delta-${cmpClass}`, text: cmpText })
      ),
      h('div', { class: 'sales-kpi-card' },
        h('div', { class: 'sales-kpi-top' },
          h('span', { class: 'sales-kpi-title', text: 'Completed Orders' }),
          h('span', { class: 'sales-kpi-badge orders', text: `${obsDays}/${reqDays} Observed Days` })
        ),
        h('div', { class: 'sales-kpi-val', text: orders.toLocaleString() }),
        h('div', { class: 'sales-kpi-sub', text: filterCategory !== 'all' ? 'Distinct receipts with selected category (non-additive)' : `${units.toLocaleString()} total units sold` })
      ),
      h('div', { class: 'sales-kpi-card' },
        h('div', { class: 'sales-kpi-top' },
          h('span', { class: 'sales-kpi-title', text: 'Units Sold' }),
          h('span', { class: 'sales-kpi-badge net', text: 'Item Volume' })
        ),
        h('div', { class: 'sales-kpi-val', text: units.toLocaleString() }),
        h('div', { class: 'sales-kpi-sub', text: Number(kpis.discount ?? s.total_discount ?? 0) > 0 ? `Order discounts in scope: ${money(kpis.discount ?? s.total_discount)}` : 'No order discounts applied' })
      ),
      h('div', { class: 'sales-kpi-card' },
        h('div', { class: 'sales-kpi-top' },
          h('span', { class: 'sales-kpi-title', text: 'Avg Order Value (AOV)' }),
          h('span', { class: 'sales-kpi-badge ticket', text: 'Revenue / Orders' })
        ),
        h('div', { class: 'sales-kpi-val', text: (aov === null || aov === undefined) ? 'N/A' : money(aov) }),
        h('div', { class: 'sales-kpi-sub', text: orders > 0 ? `Weighted ratio across ${orders.toLocaleString()} orders` : 'Unavailable with zero completed orders' })
      ),
      h('div', { class: 'sales-kpi-card pay-split-card' },
        h('div', { class: 'sales-kpi-top' },
          h('span', { class: 'sales-kpi-title', text: 'Payment Mix (Summed)' }),
          h('span', { class: 'sales-kpi-badge split', text: payTotal > 0 ? 'Tender Share' : 'No Payments' })
        ),
        h('div', { class: 'pay-split-bar' },
          payTotal > 0
            ? [
                h('div', { class: 'pay-split-seg cash', style: `width: ${cashPct}%;`, title: `Cash: ${cashPct}%` }),
                h('div', { class: 'pay-split-seg gcash', style: `width: ${gcashPct}%;`, title: `GCash: ${gcashPct}%` }),
                otherPct > 0 ? h('div', { class: 'pay-split-seg other', style: `width: ${otherPct}%;`, title: `Other: ${otherPct}%` }) : null
              ]
            : h('div', { class: 'pay-split-seg empty', style: 'width: 100%;' })
        ),
        h('div', { class: 'pay-split-legend' },
          h('span', { class: 'legend-item' },
            h('span', { class: 'legend-dot cash' }),
            h('span', { text: payTotal > 0 ? `Cash: ${money(cash)} (${cashPct}%)` : 'Cash: ₱0.00' })
          ),
          h('span', { class: 'legend-item' },
            h('span', { class: 'legend-dot gcash' }),
            h('span', { text: payTotal > 0 ? `GCash: ${money(gcash)} (${gcashPct}%)` : 'GCash: ₱0.00' })
          ),
          other > 0 ? h('span', { class: 'legend-item' },
            h('span', { class: 'legend-dot other' }),
            h('span', { text: `Other: ${money(other)} (${otherPct}%)` })
          ) : null
        )
      )
    );
  }

  /* ------------------------------------------------------------------ *
   *  Section 2: Unified Sales Trend Chart (Chart A — Revenue / Orders / AOV)
   * ------------------------------------------------------------------ */
  function rollupSeriesWeekly(dailySeries) {
    if (!Array.isArray(dailySeries) || !dailySeries.length) return [];
    const weeks = [];
    for (let i = 0; i < dailySeries.length; i += 7) {
      const chunk = dailySeries.slice(i, i + 7);
      const first = chunk[0];
      const last = chunk[chunk.length - 1];
      const hasAnyObserved = chunk.some(p => p.status === 'observed' || p.status === 'partial');
      const hasPartial = chunk.some(p => p.status === 'partial');
      const allFuture = chunk.every(p => p.status === 'future');

      let status = 'unobserved';
      if (allFuture) status = 'future';
      else if (hasPartial) status = 'partial';
      else if (hasAnyObserved) status = 'observed';

      if (status === 'future' || status === 'unobserved') {
        weeks.push({
          key: `${first.key}..${last.key}`,
          label: first.label === last.label ? first.label : `${first.label}–${last.label}`,
          revenue: null,
          orders: null,
          units: null,
          aov: null,
          cash: null,
          gcash: null,
          other_payment: null,
          cash_pct: null,
          gcash_pct: null,
          other_pct: null,
          status
        });
        continue;
      }

      let rev = 0; let ord = 0; let units = 0; let cash = 0; let gcash = 0; let other = 0;
      chunk.forEach(p => {
        if (p.status === 'future' || p.status === 'unobserved') return;
        rev += Number(p.revenue || 0);
        ord += Number(p.orders || 0);
        units += Number(p.units || 0);
        cash += Number(p.cash || 0);
        gcash += Number(p.gcash || 0);
        other += Number(p.other_payment || 0);
      });
      const payDen = cash + gcash + other;
      weeks.push({
        key: `${first.key}..${last.key}`,
        label: first.label === last.label ? first.label : `${first.label}–${last.label}`,
        revenue: Number(rev.toFixed(2)),
        orders: ord,
        units,
        aov: ord > 0 ? Number((rev / ord).toFixed(2)) : null,
        cash: Number(cash.toFixed(2)),
        gcash: Number(gcash.toFixed(2)),
        other_payment: Number(other.toFixed(2)),
        cash_pct: payDen > 0 ? Number(((cash / payDen) * 100).toFixed(2)) : null,
        gcash_pct: payDen > 0 ? Number(((gcash / payDen) * 100).toFixed(2)) : null,
        other_pct: payDen > 0 ? Number(((other / payDen) * 100).toFixed(2)) : null,
        status
      });
    }
    return weeks;
  }

  function renderSalesTrendSection(body, r) {
    const v2 = r.analytics_v2 || {};
    const rawSeries = Array.isArray(v2.series) ? v2.series : [];
    const baseGranularity = (v2.period && v2.period.granularity) || 'daily';
    const supportsWeekly = baseGranularity === 'daily' && rawSeries.length >= 14;
    if (!supportsWeekly && trendInterval === 'weekly') {
      trendInterval = 'auto';
    }

    const card = h('section', { class: 'unified-chart-card' });
    const granBadgeEl = h('span', { class: 'scope-chip' });

    const toggleGroup = h('div', { class: 'metric-toggle-group', role: 'group', 'aria-label': 'Sales trend controls' },
      ['revenue', 'orders', 'aov'].map(mKey => {
        const label = mKey === 'revenue' ? 'Revenue ₱' : (mKey === 'orders' ? 'Orders' : 'AOV ₱');
        return h('button', {
          type: 'button',
          class: 'filter-pill' + (trendMetric === mKey ? ' active' : ''),
          dataset: { metric: mKey },
          text: label
        });
      })
    );

    const intervalToggle = supportsWeekly
      ? ['auto', 'weekly'].map(intKey => h('button', {
          type: 'button',
          class: 'filter-pill' + (trendInterval === intKey ? ' active' : ''),
          dataset: { interval: intKey },
          text: intKey === 'auto' ? 'Daily' : 'Weekly'
        }))
      : [];

    const maButton = rawSeries.length >= 7
      ? h('button', {
          type: 'button',
          class: 'filter-pill' + (trendShowMovingAvg ? ' active' : ''),
          dataset: { maToggle: '1' },
          title: 'Toggle 7-period moving average overlay line',
          text: '7-Pt Avg'
        })
      : null;

    const controlsRight = h('div', { class: 'unified-trend-controls' },
      toggleGroup,
      intervalToggle.length ? h('div', { class: 'metric-toggle-group', role: 'group', 'aria-label': 'Trend interval' }, ...intervalToggle) : null,
      maButton
    );

    const head = h('div', { class: 'unified-card-head' },
      h('div', { class: 'unified-card-title-wrap' },
        h('h3', { text: 'Sales Trend' }),
        granBadgeEl
      ),
      controlsRight
    );

    const descEl = h('p', { class: 'chart-accessible-note' });
    const legendStrip = h('div', { class: 'unified-chart-legend' });
    const canvasWrap = h('div', { class: 'unified-chart-canvas-wrap' });
    card.append(head, descEl, legendStrip, canvasWrap);
    body.append(card);

    function drawTrend() {
      if (_chartReg) _chartReg.destroy('salesTrend');
      canvasWrap.textContent = '';
      legendStrip.textContent = '';

      const useWeekly = supportsWeekly && trendInterval === 'weekly';
      const activeSeries = useWeekly ? rollupSeriesWeekly(rawSeries) : rawSeries;
      const granLabel = useWeekly
        ? 'Weekly Line Trend'
        : (baseGranularity === 'hourly' ? 'Hourly Line Trend' : (baseGranularity === 'monthly' ? 'Monthly Line Trend' : 'Daily Line Trend'));

      granBadgeEl.textContent = `${granLabel} · Single Metric Axis`;
      const showMa = Boolean(trendShowMovingAvg && activeSeries.length >= 7);
      if (maButton) {
        maButton.hidden = activeSeries.length < 7;
        maButton.classList.toggle('active', showMa);
      }

      const hasValid = activeSeries.some(p => p.status !== 'future' && p.status !== 'unobserved' && p[trendMetric] !== null && p[trendMetric] !== undefined);
      if (!hasValid) {
        descEl.textContent = 'No completed sales observations recorded in the selected window and filter scope.';
        canvasWrap.append(emptyState({ icon: '', title: 'No Trend Data', desc: 'Try clearing active payment/category filters or selecting another date range.', compact: true }));
        return;
      }

      const metricTitle = trendMetric === 'revenue' ? 'Revenue (PHP)' : (trendMetric === 'orders' ? 'Completed Orders' : 'Average Order Value (PHP)');
      descEl.textContent = `${granLabel} displaying ${metricTitle}. Shaded gaps mark unobserved or future periods (never filled with synthetic zeros).`;

      const hasUnobserved = activeSeries.some(p => p.status === 'unobserved' || p.status === 'future');
      const hasPartial = activeSeries.some(p => p.status === 'partial');
      legendStrip.append(
        h('span', { class: 'legend-pill' }, h('span', { class: `legend-line-swatch metric-${trendMetric}` }), h('span', { text: metricTitle })),
        showMa ? h('span', { class: 'legend-pill' }, h('span', { class: 'legend-dash-swatch ma' }), h('span', { text: '7-Pt Moving Avg' })) : null,
        h('span', { class: 'legend-pill' }, h('span', { class: 'legend-dash-swatch avg' }), h('span', { text: 'Observed Mean' })),
        hasPartial ? h('span', { class: 'legend-pill' }, h('span', { class: 'legend-diamond-swatch' }), h('span', { text: 'In-Progress Period' })) : null,
        hasUnobserved ? h('span', { class: 'legend-pill' }, h('span', { class: 'legend-band-swatch' }), h('span', { text: 'No Store Sales (Gap)' })) : null
      );

      const canvas = h('canvas', { 'aria-label': `Sales trend chart showing ${metricTitle}` });
      canvasWrap.append(canvas);
      requestAnimationFrame(() => {
        if (!document.body.contains(canvas)) return;
        const chart = analytics && analytics.renderSalesTrendChart(canvas, {
          series: activeSeries,
          metric: trendMetric,
          granularity: useWeekly ? 'daily' : baseGranularity,
          showMovingAvg: showMa,
          theme: analytics.getThemeTokens($('#reportModal'))
        });
        if (_chartReg && chart) _chartReg.set('salesTrend', chart);
      });
    }

    toggleGroup.querySelectorAll('button').forEach(btn => {
      btn.addEventListener('click', () => {
        trendMetric = btn.dataset.metric;
        toggleGroup.querySelectorAll('button').forEach(b => b.classList.toggle('active', b.dataset.metric === trendMetric));
        drawTrend();
      });
    });

    intervalToggle.forEach(btn => {
      btn.addEventListener('click', () => {
        trendInterval = btn.dataset.interval;
        intervalToggle.forEach(b => b.classList.toggle('active', b.dataset.interval === trendInterval));
        drawTrend();
      });
    });

    if (maButton) {
      maButton.addEventListener('click', () => {
        trendShowMovingAvg = !trendShowMovingAvg;
        drawTrend();
      });
    }

    drawTrend();
  }

  /* ------------------------------------------------------------------ *
   *  Section 3: Consolidated Top Products (Chart B + .top-sellers-leaderboard)
   * ------------------------------------------------------------------ */
  function renderTopProductsSection(body, r) {
    const v2 = r.analytics_v2 || {};
    const allProducts = Array.isArray(v2.products) ? v2.products : (r.top_items || []).map((t, i) => ({
      rank: i + 1,
      product_id: t.product_id || null,
      name: t.name,
      category: t.category,
      macro_category: t.macro_category,
      units: t.qty,
      revenue: t.allocated_revenue ?? t.revenue ?? 0,
      gross_revenue: t.revenue ?? 0,
      distinct_orders: t.distinct_orders ?? 0
    }));

    // Keep local selector aligned when a global category filter is active
    if (filterCategory !== 'all') {
      topLocalCat = filterCategory;
    }

    const card = h('section', { class: 'top-sellers-card unified-products-card' });
    const catButtons = ['all', 'drinks', 'snacks'].map(cat => {
      const label = cat === 'all' ? 'All' : (cat === 'drinks' ? 'Drinks' : 'Snacks');
      const disabled = filterCategory !== 'all' && filterCategory !== cat;
      return h('button', {
        type: 'button',
        class: 'filter-pill' + (topLocalCat === cat ? ' active' : ''),
        dataset: { cat },
        disabled,
        text: label
      });
    });
    const limitButtons = [5, 10].map(lim => h('button', {
      type: 'button',
      class: 'filter-pill' + (topLocalLimit === lim ? ' active' : ''),
      dataset: { limit: String(lim) },
      text: `Top ${lim}`
    }));

    const head = h('div', { class: 'top-sellers-card-head' },
      h('div', { class: 'top-sellers-title-group' },
        h('h3', { text: 'Top Products Ranking' }),
        h('p', { text: 'Sorted descending by units sold (ties: allocated net revenue, name, ID). Revenue Basis: Allocated Net Revenue after receipt discounts.' })
      ),
      h('div', { class: 'top-sellers-controls' },
        h('div', { class: 'filter-btn-group' }, ...catButtons),
        h('div', { class: 'filter-btn-group' }, ...limitButtons)
      )
    );

    const chartBox = h('div', { class: 'top-sellers-chart-box unified-horiz-box' });
    const summaryPanel = h('div', { class: 'top-sellers-summary-panel' });
    const bodyGrid = h('div', { class: 'top-sellers-body' }, chartBox, summaryPanel);
    const leaderboardContainer = h('div', { class: 'top-sellers-leaderboard-container' });

    card.append(head, bodyGrid, leaderboardContainer);
    body.append(card);

    function updateProductsView() {
      if (_chartReg) _chartReg.destroy('topProducts');

      const scopedList = topLocalCat === 'all'
        ? allProducts
        : allProducts.filter(p => p.macro_category === topLocalCat);

      // Recompute full-denominator shares before Top N truncation
      const totalScopedUnits = scopedList.reduce((acc, p) => acc + Number(p.units || 0), 0);
      const totalScopedRev = scopedList.reduce((acc, p) => acc + Number(p.revenue || 0), 0);
      const sliced = scopedList.slice(0, topLocalLimit).map(p => ({
        ...p,
        share_units_pct: totalScopedUnits > 0 ? (Number(p.units || 0) / totalScopedUnits) * 100 : 0
      }));

      chartBox.textContent = '';
      summaryPanel.textContent = '';
      leaderboardContainer.textContent = '';

      if (!sliced.length) {
        chartBox.style.height = '180px';
        chartBox.append(emptyState({ icon: '', title: 'No Matching Products', desc: 'No items sold under the selected category and filters.', compact: true }));
        summaryPanel.append(h('p', { class: 'muted', text: 'Zero product units recorded in this scope.' }));
        return;
      }

      chartBox.style.height = `${Math.max(220, sliced.length * 38 + 46)}px`;
      const canvas = h('canvas', { 'aria-label': `Top ${sliced.length} products horizontal bar chart` });
      chartBox.append(canvas);
      requestAnimationFrame(() => {
        if (!document.body.contains(canvas)) return;
        const ch = analytics && analytics.renderTopProductsHorizontalChart(canvas, {
          products: sliced,
          limit: topLocalLimit,
          theme: analytics.getThemeTokens($('#reportModal'))
        });
        if (_chartReg && ch) _chartReg.set('topProducts', ch);
      });

      const top3List = scopedList.slice(0, 3);
      const top3Units = top3List.reduce((a, b) => a + Number(b.units || 0), 0);
      const top3Share = totalScopedUnits > 0 ? ((top3Units / totalScopedUnits) * 100).toFixed(1) : '0.0';
      const catTitle = topLocalCat === 'drinks' ? 'Drinks' : (topLocalCat === 'snacks' ? 'Snacks' : 'All Menu');

      const leadersWrap = h('div', { class: 'summary-leaders-list' },
        h('div', { class: 'summary-leaders-head', text: 'Top Performers (Unit Share)' }),
        top3List.map((item, idx) => {
          const itemUnits = Number(item.units || 0);
          const itemShare = totalScopedUnits > 0 ? ((itemUnits / totalScopedUnits) * 100) : 0;
          return h('div', { class: 'summary-leader-row' },
            h('div', { class: 'summary-leader-top' },
              h('span', { class: 'summary-leader-name', text: `#${idx + 1} ${item.name}` }),
              h('span', { class: 'summary-leader-metrics', text: `${itemUnits.toLocaleString()} units (${itemShare.toFixed(1)}%) · ${money(item.revenue || 0)}` })
            ),
            h('div', { class: 'summary-leader-bar-bg' },
              h('div', { class: 'summary-leader-bar-fill', style: `width: ${Math.min(100, Math.max(4, itemShare)).toFixed(1)}%;` })
            )
          );
        })
      );

      summaryPanel.append(
        h('div', { class: 'summary-scope-header' },
          h('div', { class: 'summary-scope-badge' }, h('span', { class: 'scope-dot' }), h('span', { text: `${catTitle} · Top ${sliced.length} of ${scopedList.length}` })),
          h('span', { class: 'summary-role-tag', text: 'Unified View' })
        ),
        h('div', { class: 'summary-stat-chips' },
          h('div', { class: 'summary-chip' }, h('span', { text: '#1 SKU:' }), h('strong', { text: `${sliced[0].name} (${sliced[0].units} units)` })),
          h('div', { class: 'summary-chip' }, h('span', { text: 'Scope Units:' }), h('strong', { text: totalScopedUnits.toLocaleString() })),
          h('div', { class: 'summary-chip' }, h('span', { text: 'Allocated Net:' }), h('strong', { text: money(totalScopedRev) })),
          h('div', { class: 'summary-chip' }, h('span', { text: 'Top-3 Share:' }), h('strong', { text: `${top3Share}% of units` }))
        ),
        h('p', {
          class: 'summary-narrative-text',
          text: `Top ${top3List.length} SKU${top3List.length === 1 ? '' : 's'} generated ${top3Units.toLocaleString()} of ${totalScopedUnits.toLocaleString()} ${catTitle.toLowerCase()} units (${top3Share}%).`
        }),
        leadersWrap
      );

      // Accessible Top Sellers Leaderboard (preserves .top-sellers-leaderboard, rank-gold, rank-silver, rank-bronze)
      const leaderboardWrap = h('div', { class: 'top-sellers-leaderboard' },
        h('h4', { class: 'leaderboard-title', text: `Top ${sliced.length} Products Breakdown` }),
        h('div', { class: 'leaderboard-list' },
          sliced.map((item, idx) => {
            const rank = idx + 1;
            const medalClass = rank === 1 ? 'rank-gold' : (rank === 2 ? 'rank-silver' : (rank === 3 ? 'rank-bronze' : 'rank-std'));
            return h('div', { class: 'leaderboard-row ' + medalClass },
              h('div', { class: 'leaderboard-rank' }, h('span', { text: `#${rank}` })),
              h('div', { class: 'leaderboard-info' },
                h('strong', { class: 'leaderboard-name', text: item.name }),
                h('span', { class: 'leaderboard-cat', text: `${item.category || 'Menu'}${item.distinct_orders ? ` · ${item.distinct_orders} orders` : ''}` })
              ),
              h('div', { class: 'leaderboard-stats' },
                h('span', { class: 'leaderboard-qty', text: `${Number(item.units || 0).toLocaleString()} units` }),
                h('strong', { class: 'leaderboard-rev', text: money(item.revenue || 0) })
              )
            );
          })
        )
      );
      leaderboardContainer.append(leaderboardWrap);
    }

    catButtons.forEach(btn => {
      btn.addEventListener('click', () => {
        if (btn.disabled) return;
        topLocalCat = btn.dataset.cat;
        catButtons.forEach(b => b.classList.toggle('active', b.dataset.cat === topLocalCat));
        updateProductsView();
      });
    });
    limitButtons.forEach(btn => {
      btn.addEventListener('click', () => {
        topLocalLimit = parseInt(btn.dataset.limit, 10) || 5;
        limitButtons.forEach(b => b.classList.toggle('active', parseInt(b.dataset.limit, 10) === topLocalLimit));
        updateProductsView();
      });
    });

    updateProductsView();
  }

  /* ------------------------------------------------------------------ *
   *  Section 4: Payment Mix Split (Aggregate Donut + Stacked Over Time)
   * ------------------------------------------------------------------ */
  function renderPaymentMixSection(body, r) {
    const v2 = r.analytics_v2 || {};
    const series = Array.isArray(v2.series) ? v2.series : [];
    const pay = v2.payments || {};

    const card = h('section', { class: 'unified-chart-card payment-mix-card' });
    const scopeChip = h('span', {
      class: 'scope-chip',
      text: filterPayment === 'all'
        ? (paymentMixMode === 'volume' ? 'Overall Split + Stacked ₱ Volume' : 'Overall Split + 100% Share Over Time')
        : `Single Channel Filter (${filterPayment.toUpperCase()})`
    });

    const modeButtons = filterPayment === 'all'
      ? ['share', 'volume'].map(mKey => h('button', {
          type: 'button',
          class: 'filter-pill' + (paymentMixMode === mKey ? ' active' : ''),
          dataset: { mixMode: mKey },
          text: mKey === 'share' ? 'Share %' : 'Volume ₱'
        }))
      : [];

    const head = h('div', { class: 'unified-card-head' },
      h('div', { class: 'unified-card-title-wrap' },
        h('h3', { text: 'Payment Mix' }),
        scopeChip
      ),
      modeButtons.length ? h('div', { class: 'metric-toggle-group', role: 'group', 'aria-label': 'Payment mix over-time mode' }, ...modeButtons) : null
    );
    card.append(head);

    if (filterPayment !== 'all') {
      const chName = filterPayment === 'cash' ? 'Cash' : 'GCash';
      const chAmt = filterPayment === 'cash' ? (pay.cash || 0) : (pay.gcash || 0);
      card.append(h('div', { class: 'pay-single-banner' },
        h('strong', { text: `Showing ${chName} orders only` }),
        h('p', { text: `Channel comparison charts are collapsed while filtered to a single payment method. Scoped ${chName} total: ${money(chAmt)} across ${Number((v2.kpis && v2.kpis.orders) || 0).toLocaleString()} orders.` })
      ));
      body.append(card);
      return;
    }

    const cashAmt = Number(pay.cash || 0);
    const gcashAmt = Number(pay.gcash || 0);
    const otherAmt = Number(pay.other || 0);
    const paySum = cashAmt + gcashAmt + otherAmt;
    const hasPayBuckets = paySum > 0 && series.some(p => p.status !== 'future' && p.status !== 'unobserved' && (Number(p.cash || 0) + Number(p.gcash || 0) + Number(p.other_payment || 0)) > 0);
    if (!hasPayBuckets) {
      card.append(emptyState({ icon: '', title: 'No Payment Share Data', desc: 'No completed tender amounts recorded in the selected scope.', compact: true }));
      body.append(card);
      return;
    }

    const cashPct = Math.round((cashAmt / paySum) * 100);
    const gcashPct = otherAmt > 0 ? Math.round((gcashAmt / paySum) * 100) : (100 - cashPct);
    const otherPct = otherAmt > 0 ? Math.max(0, 100 - cashPct - gcashPct) : 0;

    const donutCanvas = h('canvas', { 'aria-label': 'Overall Cash vs GCash tender split donut chart' });
    const donutPanel = h('div', { class: 'pay-donut-panel' },
      h('div', { class: 'pay-subpanel-head' },
        h('span', { class: 'pay-subpanel-title', text: 'Overall Tender Split' }),
        h('span', { class: 'pay-subpanel-meta', text: `${Number((v2.kpis && v2.kpis.orders) || 0).toLocaleString()} orders` })
      ),
      h('div', { class: 'pay-donut-canvas-wrap' }, donutCanvas),
      h('div', { class: 'pay-donut-legend-list' },
        h('div', { class: 'pay-donut-stat-row' },
          h('span', { class: 'legend-item' }, h('span', { class: 'legend-dot cash' }), h('span', { text: 'Cash' })),
          h('strong', { text: `${money(cashAmt)} (${cashPct}%)` })
        ),
        h('div', { class: 'pay-donut-stat-row' },
          h('span', { class: 'legend-item' }, h('span', { class: 'legend-dot gcash' }), h('span', { text: 'GCash' })),
          h('strong', { text: `${money(gcashAmt)} (${gcashPct}%)` })
        ),
        otherAmt > 0 ? h('div', { class: 'pay-donut-stat-row' },
          h('span', { class: 'legend-item' }, h('span', { class: 'legend-dot other' }), h('span', { text: 'Other' })),
          h('strong', { text: `${money(otherAmt)} (${otherPct}%)` })
        ) : null
      )
    );

    const barCanvasWrap = h('div', { class: 'unified-chart-canvas-wrap compact' });
    const barPanelTitle = h('span', { class: 'pay-subpanel-title' });
    const barPanel = h('div', { class: 'pay-bar-panel' },
      h('div', { class: 'pay-subpanel-head' },
        barPanelTitle,
        h('span', { class: 'pay-subpanel-meta', text: 'Shaded = unobserved gap' })
      ),
      barCanvasWrap
    );

    const splitGrid = h('div', { class: 'pay-mix-split-grid' }, donutPanel, barPanel);
    card.append(splitGrid);
    body.append(card);

    function drawBarMix() {
      if (_chartReg) _chartReg.destroy('paymentMix');
      barCanvasWrap.textContent = '';
      scopeChip.textContent = paymentMixMode === 'volume'
        ? 'Overall Split + Stacked ₱ Volume'
        : 'Overall Split + 100% Share Over Time';
      barPanelTitle.textContent = paymentMixMode === 'volume'
        ? 'Tender Revenue Over Time (₱)'
        : 'Tender Share Over Time (%)';

      const canvas = h('canvas', { 'aria-label': `Payment mix ${paymentMixMode} stacked bar chart` });
      barCanvasWrap.append(canvas);
      requestAnimationFrame(() => {
        if (!document.body.contains(canvas)) return;
        const chart = analytics && analytics.renderPaymentMixChart(canvas, {
          series,
          payments: pay,
          paymentFilter: filterPayment,
          mode: paymentMixMode,
          theme: analytics.getThemeTokens($('#reportModal'))
        });
        if (_chartReg && chart) _chartReg.set('paymentMix', chart);
      });
    }

    modeButtons.forEach(btn => {
      btn.addEventListener('click', () => {
        paymentMixMode = btn.dataset.mixMode || 'share';
        modeButtons.forEach(b => b.classList.toggle('active', b.dataset.mixMode === paymentMixMode));
        drawBarMix();
      });
    });

    requestAnimationFrame(() => {
      if (!document.body.contains(donutCanvas)) return;
      const donutChart = analytics && analytics.renderPaymentDonutChart(donutCanvas, {
        payments: pay,
        theme: analytics.getThemeTokens($('#reportModal'))
      });
      if (_chartReg && donutChart) _chartReg.set('paymentDonut', donutChart);
    });
    drawBarMix();
  }

  /* ------------------------------------------------------------------ *
   *  Section 5: Data-Driven Insights Grid
   * ------------------------------------------------------------------ */
  function renderInsightsSection(body, r) {
    const v2 = r.analytics_v2 || {};
    const insights = Array.isArray(v2.insights) ? v2.insights : [];
    const wrap = h('section', { class: 'insights-section-wrap' },
      h('div', { class: 'unified-card-head' },
        h('div', { class: 'unified-card-title-wrap' },
          h('h3', { text: 'Verified Analytics Insights' }),
          h('span', { class: 'scope-chip', text: 'Analytical & Operational Facts' })
        )
      )
    );
    const gridHost = h('div');
    if (analytics) analytics.renderInsightsGrid(gridHost, insights);
    wrap.append(gridHost);
    body.append(wrap);
  }

  /* ------------------------------------------------------------------ *
   *  Section 6: Product & Cup-Size Variant Table (All Scopes)
   * ------------------------------------------------------------------ */
  function renderVariantPerformanceSection(body, r) {
    const products = r.product_performance || [];
    if (!products.length) return;

    let prodSortKey = 'revenue';
    let prodSortDir = 'desc';
    const prodList = products.slice();
    const periodTag = r.year || r.label || 'Active Period';

    const prodWrap = h('section', { class: 'product-perf-table-wrap' },
      h('div', { class: 'tx-section-head', style: 'margin-bottom: 8px;' },
        h('h3', { text: `Product & Cup-Size Variant Performance (${periodTag})` }),
        h('span', { class: 'drilldown-summary-badge', text: `${products.length} variants tracked` })
      ),
      h('p', { class: 'tx-sec-sub', text: 'Unit volumes and gross/allocated revenue broken down by temperature and cup size. Click headers to sort.' })
    );

    const makeTh = (key, label, num) => h('th', {
      class: (num ? 'num ' : '') + 'sortable-th' + (prodSortKey === key ? ' active-sort' : ''),
      dataset: { sort: key, label },
      text: `${label}${prodSortKey === key ? (prodSortDir === 'asc' ? ' ▲' : ' ▼') : ''}`
    });

    const thead = h('thead', {}, h('tr', {},
      makeTh('name', 'Product Item', false),
      makeTh('category', 'Category', false),
      h('th', { text: 'Size / Spec' }),
      makeTh('qty', 'Units Sold', true),
      makeTh('revenue', 'Gross Revenue', true),
      makeTh('avg_unit_price', 'Avg Price', true),
      h('th', { class: 'share-bar-cell', text: 'Revenue Share' })
    ));
    const tbody = h('tbody');

    function renderProdRows() {
      prodList.sort((a, b) => {
        const va = a[prodSortKey];
        const vb = b[prodSortKey];
        if (typeof va === 'string') return prodSortDir === 'asc' ? va.localeCompare(vb) : vb.localeCompare(va);
        return prodSortDir === 'asc' ? (va - vb) : (vb - va);
      });
      tbody.textContent = '';
      prodList.forEach(p => {
        const share = Number(p.revenue_share_pct || 0);
        tbody.append(h('tr', {},
          h('td', { style: 'font-weight: 600;', text: p.name }),
          h('td', { text: p.category }),
          h('td', {}, h('span', { class: 'variant-size-pill', text: p.size_label || p.size_code })),
          h('td', { class: 'num', text: Number(p.qty || 0).toLocaleString() }),
          h('td', { class: 'num', text: money(p.revenue) }),
          h('td', { class: 'num', text: money(p.avg_unit_price) }),
          h('td', { class: 'share-bar-cell' },
            h('div', { class: 'share-bar-wrap' },
              h('div', { class: 'share-bar-bg' },
                h('div', { class: 'share-bar-fill', style: `width: ${Math.min(100, share * 5)}%;` })
              ),
              h('span', { class: 'share-pct-label', text: `${share.toFixed(1)}%` })
            )
          )
        ));
      });
    }

    thead.querySelectorAll('th.sortable-th').forEach(th => {
      th.addEventListener('click', () => {
        const key = th.dataset.sort;
        if (prodSortKey === key) prodSortDir = prodSortDir === 'desc' ? 'asc' : 'desc';
        else {
          prodSortKey = key;
          prodSortDir = (key === 'name' || key === 'category') ? 'asc' : 'desc';
        }
        thead.querySelectorAll('th.sortable-th').forEach(cell => {
          const k = cell.dataset.sort;
          cell.classList.toggle('active-sort', k === prodSortKey);
          cell.textContent = cell.dataset.label + (k === prodSortKey ? (prodSortDir === 'asc' ? ' ▲' : ' ▼') : '');
        });
        renderProdRows();
      });
    });

    renderProdRows();
    prodWrap.append(h('div', { class: 'product-perf-scroll-box' }, h('table', { class: 'table' }, thead, tbody)));
    body.append(prodWrap);
  }

  /* ------------------------------------------------------------------ *
   *  Section 7: Period Breakdown Table (Monthly / Daily / Hourly)
   * ------------------------------------------------------------------ */
  function renderPeriodBreakdownSection(body, r) {
    const s = r.summary || {};
    const v2 = r.analytics_v2 || {};
    const gran = (v2.period && v2.period.granularity) || 'daily';

    const wrap = h('section', { class: 'breakdown-section-wrap' });
    let title = 'Sales Breakdown';
    let tableContent = null;

    if (r.monthly_breakdown && r.monthly_breakdown.length > 0 && gran === 'monthly') {
      title = `Monthly Breakdown (${r.monthly_breakdown.length} Months)`;
      tableContent = h('table', { class: 'table' },
        h('thead', {}, h('tr', {},
          h('th', { text: 'Month' }),
          h('th', { class: 'num', text: 'Orders' }),
          h('th', { class: 'num', text: 'Cash' }),
          h('th', { class: 'num', text: 'GCash' }),
          h('th', { class: 'num', text: 'Total' })
        )),
        h('tbody', {},
          r.monthly_breakdown.map(m => h('tr', {},
            h('td', { style: 'font-weight: 600;', text: `${m.month_full} (${m.month})` }),
            h('td', { class: 'num', text: Number(m.orders || 0).toLocaleString() }),
            h('td', { class: 'num', text: money(m.cash || 0) }),
            h('td', { class: 'num', text: money(m.gcash || 0) }),
            h('td', { class: 'num', style: 'font-weight: 600;', text: money(m.total || 0) })
          )),
          h('tr', { class: 'table-total-row' },
            h('td', { text: 'Total' }),
            h('td', { class: 'num', text: Number(s.orders || 0).toLocaleString() }),
            h('td', { class: 'num', text: money(s.cash || 0) }),
            h('td', { class: 'num', text: money(s.gcash || 0) }),
            h('td', { class: 'num', text: money(s.total || 0) })
          )
        )
      );
    } else if (gran === 'monthly' && Array.isArray(v2.series) && v2.series.length > 0) {
      title = `Monthly Breakdown (${v2.series.length} Months)`;
      tableContent = h('table', { class: 'table' },
        h('thead', {}, h('tr', {},
          h('th', { text: 'Month' }),
          h('th', { class: 'num', text: 'Status' }),
          h('th', { class: 'num', text: 'Orders' }),
          h('th', { class: 'num', text: 'Cash' }),
          h('th', { class: 'num', text: 'GCash' }),
          h('th', { class: 'num', text: 'Total' })
        )),
        h('tbody', {},
          v2.series.map(m => h('tr', {},
            h('td', { style: 'font-weight: 600;', text: m.label || m.key }),
            h('td', { class: 'num', text: m.status }),
            h('td', { class: 'num', text: m.orders === null ? '—' : Number(m.orders).toLocaleString() }),
            h('td', { class: 'num', text: m.cash === null ? '—' : money(m.cash) }),
            h('td', { class: 'num', text: m.gcash === null ? '—' : money(m.gcash) }),
            h('td', { class: 'num', style: 'font-weight: 600;', text: m.revenue === null ? '—' : money(m.revenue) })
          ))
        )
      );
    } else if (r.by_day && r.by_day.length > 1) {
      title = `Daily Breakdown (${r.by_day.length} Operating Days)`;
      tableContent = h('table', { class: 'table' },
        h('thead', {}, h('tr', {},
          h('th', { text: 'Day' }),
          h('th', { class: 'num', text: 'Orders' }),
          h('th', { class: 'num', text: 'Cash' }),
          h('th', { class: 'num', text: 'GCash' }),
          h('th', { class: 'num', text: 'Total' })
        )),
        h('tbody', {},
          r.by_day.map(d => h('tr', {},
            h('td', { text: dayLabel(d.day) }),
            h('td', { class: 'num', text: String(d.orders) }),
            h('td', { class: 'num', text: money(d.cash || 0) }),
            h('td', { class: 'num', text: money(d.gcash || 0) }),
            h('td', { class: 'num', text: money(d.total) })
          )),
          h('tr', { class: 'table-total-row' },
            h('td', { text: 'Total' }),
            h('td', { class: 'num', text: String(s.orders || 0) }),
            h('td', { class: 'num', text: money(s.cash || 0) }),
            h('td', { class: 'num', text: money(s.gcash || 0) }),
            h('td', { class: 'num', text: money(s.total || 0) })
          )
        )
      );
    } else if (r.by_hour && r.by_hour.length > 0) {
      title = `Hourly Breakdown (${r.by_hour.length} Active Hours)`;
      tableContent = h('table', { class: 'table' },
        h('thead', {}, h('tr', {},
          h('th', { text: 'Hour' }),
          h('th', { class: 'num', text: 'Orders' }),
          h('th', { class: 'num', text: 'Sales' })
        )),
        h('tbody', {},
          r.by_hour.map(hr => h('tr', {},
            h('td', { text: formatHour(hr.hour) }),
            h('td', { class: 'num', text: String(hr.orders) }),
            h('td', { class: 'num', text: money(hr.total) })
          )),
          h('tr', { class: 'table-total-row' },
            h('td', { text: 'Total' }),
            h('td', { class: 'num', text: String(s.orders || 0) }),
            h('td', { class: 'num', text: money(s.total || 0) })
          )
        )
      );
    } else {
      tableContent = emptyState({ icon: '', title: 'No Breakdown Rows', desc: 'No completed transactions in this filter scope.', compact: true });
    }

    wrap.append(
      h('div', { class: 'breakdown-header-wrap' },
        h('h3', { text: title }),
        h('span', { class: 'breakdown-count-badge' }, h('strong', { text: money(s.total || 0) }))
      ),
      h('div', { class: 'breakdown-table-container' }, tableContent)
    );
    body.append(wrap);
  }

  /* ------------------------------------------------------------------ *
   *  Section 8: Waste & Loss Summary (Store-wide calendar scope)
   * ------------------------------------------------------------------ */
  function renderWasteKpiSection(body, r) {
    const ws = r.waste_summary || {};
    const section = h('section', { class: 'report-waste-section' });
    const headActions = h('div', { style: 'display: flex; gap: 8px; align-items: center;' },
      h('button', {
        type: 'button',
        class: 'btn small primary',
        text: 'Open Waste Reports ↗',
        onclick: () => {
          if (window.CafeFlow.nav && window.CafeFlow.nav.showView) window.CafeFlow.nav.showView('waste');
        }
      })
    );

    section.append(
      h('div', { class: 'report-waste-head' },
        h('div', { class: 'report-waste-title-group' },
          h('h3', { text: 'Order Cancellation & Waste Impact (Store-Wide Period)' }),
          h('p', { class: 'report-waste-subtitle', text: ws.scope_note || 'Financial income loss from cancelled orders and raw ingredient waste for the date range.' })
        ),
        headActions
      ),
      h('div', { class: 'waste-kpi-grid' },
        h('div', { class: 'waste-kpi-card loss-hero' },
          h('span', { class: 'waste-kpi-label', text: 'Estimated Income Loss' }),
          h('span', { class: 'waste-kpi-val', text: money(ws.total_income_loss_php || 0) }),
          h('span', { class: 'waste-kpi-sub', text: `${ws.cancelled_orders || 0} cancelled ticket${(ws.cancelled_orders || 0) === 1 ? '' : 's'}` })
        ),
        h('div', { class: 'waste-kpi-card cost-hero' },
          h('span', { class: 'waste-kpi-label', text: 'Raw Material Cost Loss' }),
          h('span', { class: 'waste-kpi-val', text: money(ws.total_material_cost_php || 0) }),
          h('span', { class: 'waste-kpi-sub', text: 'Estimated ingredients & packaging' })
        ),
        h('div', { class: 'waste-kpi-card' },
          h('span', { class: 'waste-kpi-label', text: 'Waste Events Logged' }),
          h('span', { class: 'waste-kpi-val', text: String(ws.events_count || 0) }),
          h('span', { class: 'waste-kpi-sub', text: `${ws.events_count || 0} logged events` })
        ),
        h('div', { class: 'waste-kpi-card' },
          h('span', { class: 'waste-kpi-label', text: 'Materials Wasted' }),
          h('span', { class: 'waste-kpi-val', style: 'font-size: 18px;', text: `${ws.total_wasted_kg || 0} kg / ${Math.round(ws.total_wasted_pcs || 0)} pcs` }),
          h('span', { class: 'waste-kpi-sub', text: 'Powders, beans & cups' })
        )
      )
    );

    const trendRows = ws.trend || [];
    if (trendRows.length > 0 && typeof Chart !== 'undefined' && analytics) {
      const canvas = h('canvas', { id: 'reportMiniWasteCanvas', 'aria-label': 'Mini waste trend' });
      section.append(h('div', { class: 'waste-chart-card', style: 'margin-top: 14px;' },
        h('div', { class: 'waste-chart-head' },
          h('span', { class: 'waste-chart-title', text: 'Mini Waste Trend' }),
          h('span', { class: 'waste-chart-badge', text: 'DAILY TIMELINE' })
        ),
        h('div', { class: 'waste-chart-wrap', style: 'height: 160px;' }, canvas)
      ));

      requestAnimationFrame(() => {
        if (!document.body.contains(canvas)) return;
        const t = analytics.getThemeTokens($('#reportModal'));
        const ch = new Chart(canvas.getContext('2d'), {
          type: 'bar',
          data: {
            labels: trendRows.map(tr => dayLabel(tr.waste_date)),
            datasets: [{
              label: 'Material Cost (₱)',
              data: trendRows.map(tr => Number(tr.cost_php || 0)),
              backgroundColor: analytics.withAlpha(t.red, 0.78),
              borderColor: t.red,
              borderWidth: 1.5,
              borderRadius: 5,
              maxBarThickness: 40
            }]
          },
          options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: { legend: { display: false } },
            scales: {
              x: { grid: { display: false }, ticks: { color: t.muted, font: { size: 11 } } },
              y: { beginAtZero: true, grid: { color: analytics.withAlpha(t.line, 0.6) }, ticks: { color: t.muted, callback: v => analytics.formatPhpCompact(v) } }
            }
          }
        });
        if (_chartReg) _chartReg.set('miniWaste', ch);
      });
    }

    body.append(section);
  }

  /* ------------------------------------------------------------------ *
   *  Section 9: Scoped Transaction Records & E-Receipt
   * ------------------------------------------------------------------ */
  function renderTransactionRecords(container, txData, r, txBaseUrl) {
    container.textContent = '';
    const records = (txData.transactions || []).slice();
    let hasMore = Boolean(txData.has_more);
    let nextOffset = Number(txData.next_offset || records.length);
    const filteredScopeActive = hasActiveDimensionFilters();
    const isCappedYear = r.range === 'year' && Number(((r.summary && r.summary.orders) || 0)) > records.length;

    const exportBtn = h('button', {
      type: 'button',
      class: 'btn small primary',
      text: filteredScopeActive ? 'Export Filtered (.xlsx)' : 'Export Excel (.xlsx)',
      title: filteredScopeActive ? 'Export active filtered view to Excel (.xlsx)' : 'Export multi-sheet presentation workbook (.xlsx)',
      onclick: () => exportTransactions(r.start_date, r.end_date)
    });

    const resetFilterBtn = filteredScopeActive
      ? h('button', {
          type: 'button',
          class: 'btn small ghost tx-reset-filter-btn',
          text: filterPayment !== 'all' ? 'Show All Cash & GCash' : 'Reset Filters',
          onclick: () => resetFilters(false)
        })
      : null;

    const txHeadingEl = h('h3', { text: `Transaction History (${records.length} order${records.length === 1 ? '' : 's'}${hasMore ? ' loaded' : ''})` });
    container.append(h('div', { class: 'tx-section-head' },
      txHeadingEl,
      h('div', { style: 'display: flex; gap: 8px; flex-wrap: wrap; align-items: center;' }, resetFilterBtn, exportBtn)
    ));

    if (!records.length) {
      container.append(emptyState({
        icon: '',
        title: 'No Matching Transaction Records',
        desc: 'No transactions matched the active date range and payment/category filters.',
        compact: true
      }));
      return;
    }

    let currentQuery = '';
    const filterBadge = h('span', { class: 'tx-filter-meta', text: `${records.length} orders` });
    const searchInput = h('input', {
      type: 'text',
      class: 'tx-search-input',
      placeholder: 'Search receipt #, items, reference, status...',
      autocomplete: 'off',
      'aria-label': 'Search transaction history'
    });
    const clearBtn = h('button', { type: 'button', class: 'tx-search-clear', text: '✕', title: 'Clear search' });
    clearBtn.hidden = true;

    const searchBox = h('div', { class: 'tx-search-box' },
      h('span', { class: 'tx-search-icon', html: '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>' }),
      searchInput,
      clearBtn
    );
    container.append(h('div', { class: 'tx-toolbar' }, searchBox, filterBadge));

    const makeTableHeader = () => h('thead', {}, h('tr', {},
      h('th', { text: 'RECEIPT #' }),
      h('th', { text: 'DATE & TIME' }),
      h('th', { text: 'ITEMS ORDERED' }),
      h('th', { text: 'STATUS' }),
      h('th', { class: 'num', text: 'TOTAL' }),
      h('th', { class: 'act', text: 'RECEIPT' })
    ));

    const canVoidRole = ['manager', 'admin', 'barista'].includes(String((currentUser && currentUser.role) || '').toLowerCase());
    const renderTxRow = (tx) => {
      const statusClass = String(tx.status || 'completed').toLowerCase();
      const dtText = tx.formatted_datetime || `${tx.formatted_date || ''} ${tx.formatted_time || ''}`.trim();
      const canVoid = canVoidRole && statusClass === 'completed' && window.CafeFlow.queue && typeof window.CafeFlow.queue.openCancelOrderModal === 'function';
      return h('tr', {},
        h('td', { class: 'tx-no', text: tx.receipt_no }),
        h('td', { class: 'tx-datetime', text: dtText }),
        h('td', { class: 'tx-items-summary', title: tx.items_summary, text: tx.items_summary || 'No items' }),
        h('td', {}, h('span', { class: 'status-tag ' + statusClass, text: tx.status || 'Completed' })),
        h('td', { class: 'num', style: 'font-weight:700;', text: money(tx.total_amount) }),
        h('td', { class: 'act' },
          h('div', { class: 'tx-actions-group' },
            h('button', { type: 'button', class: 'tx-view-btn', text: 'View Receipt', onclick: () => viewReceipt(tx.transaction_id) }),
            canVoid ? h('button', { type: 'button', class: 'tx-view-btn tx-void-btn', text: 'Void', onclick: () => window.CafeFlow.queue.openCancelOrderModal(tx.transaction_id, 'Completed') }) : null
          )
        )
      );
    };

    const cashTbody = h('tbody');
    const cashTable = h('table', { class: 'tx-table' }, makeTableHeader(), cashTbody);
    const cashEmpty = h('div', { class: 'tx-column-empty' });
    cashEmpty.hidden = true;
    const cashCountEl = h('span', { class: 'tx-split-count', text: '0 Orders' });
    const cashSubtotalEl = h('span', { class: 'tx-split-subtotal', text: '₱0.00' });
    const cashCard = h('div', { class: 'tx-split-card tx-split-cash' },
      h('div', { class: 'tx-split-card-head' },
        h('div', { class: 'tx-split-title-group' }, h('h4', { class: 'tx-split-title', text: 'Cash Transactions' }), h('span', { class: 'pill-pay cash', text: 'CASH' })),
        h('div', { class: 'tx-split-meta' }, cashCountEl, h('span', { class: 'tx-split-divider', text: '·' }), cashSubtotalEl)
      ),
      h('div', { class: 'tx-table-container' }, cashTable, cashEmpty)
    );

    const gcashTbody = h('tbody');
    const gcashTable = h('table', { class: 'tx-table' }, makeTableHeader(), gcashTbody);
    const gcashEmpty = h('div', { class: 'tx-column-empty' });
    gcashEmpty.hidden = true;
    const gcashCountEl = h('span', { class: 'tx-split-count', text: '0 Orders' });
    const gcashSubtotalEl = h('span', { class: 'tx-split-subtotal', text: '₱0.00' });
    const gcashCard = h('div', { class: 'tx-split-card tx-split-gcash' },
      h('div', { class: 'tx-split-card-head' },
        h('div', { class: 'tx-split-title-group' }, h('h4', { class: 'tx-split-title', text: 'GCash Transactions' }), h('span', { class: 'pill-pay gcash', text: 'GCASH' })),
        h('div', { class: 'tx-split-meta' }, gcashCountEl, h('span', { class: 'tx-split-divider', text: '·' }), gcashSubtotalEl)
      ),
      h('div', { class: 'tx-table-container' }, gcashTable, gcashEmpty)
    );

    const dualGrid = h('div', { class: 'tx-dual-grid' + (filterPayment !== 'all' ? ' single-col' : '') }, cashCard, gcashCard);
    container.append(dualGrid);

    function applyFilter(q) {
      const filtered = records.filter(tx => {
        if (!q) return true;
        return [tx.receipt_no, tx.transaction_id, tx.items_summary, tx.payment_method, tx.status, tx.reference_number, tx.formatted_datetime, tx.total_amount]
          .some(v => String(v || '').toLowerCase().includes(q));
      });
      const cashList = [];
      const gcashList = [];
      let cashTot = 0;
      let gcashTot = 0;
      filtered.forEach(tx => {
        const isG = String(tx.payment_method || '').toLowerCase().includes('gcash');
        const amt = String(tx.status || '').toLowerCase() === 'completed' ? Number(tx.total_amount || 0) : 0;
        if (isG) { gcashList.push(tx); gcashTot += amt; }
        else { cashList.push(tx); cashTot += amt; }
      });

      cashCard.hidden = filterPayment === 'gcash';
      gcashCard.hidden = filterPayment === 'cash';

      cashCountEl.textContent = `${cashList.length} Orders`;
      cashSubtotalEl.textContent = money(cashTot);
      cashTbody.textContent = '';
      cashTable.hidden = cashList.length === 0;
      cashEmpty.hidden = cashList.length > 0;
      if (cashList.length) cashList.forEach(tx => cashTbody.append(renderTxRow(tx)));
      else {
        cashEmpty.textContent = '';
        cashEmpty.append(h('p', { text: 'No Cash transactions in current filter' }));
      }

      gcashCountEl.textContent = `${gcashList.length} Orders`;
      gcashSubtotalEl.textContent = money(gcashTot);
      gcashTbody.textContent = '';
      gcashTable.hidden = gcashList.length === 0;
      gcashEmpty.hidden = gcashList.length > 0;
      if (gcashList.length) gcashList.forEach(tx => gcashTbody.append(renderTxRow(tx)));
      else {
        gcashEmpty.textContent = '';
        gcashEmpty.append(h('p', { text: 'No GCash transactions in current filter' }));
      }

      filterBadge.textContent = isCappedYear && !q
        ? `Showing latest ${filtered.length} (${cashList.length} Cash · ${gcashList.length} GCash) of ${Number(r.summary.orders).toLocaleString()} orders`
        : `${filtered.length} of ${records.length} orders (${cashList.length} Cash · ${gcashList.length} GCash)`;
    }

    searchInput.addEventListener('input', e => {
      currentQuery = e.target.value.trim().toLowerCase();
      clearBtn.hidden = !currentQuery;
      applyFilter(currentQuery);
    });
    clearBtn.addEventListener('click', () => {
      searchInput.value = '';
      currentQuery = '';
      clearBtn.hidden = true;
      applyFilter('');
    });
    applyFilter('');

    if (hasMore && txBaseUrl) {
      let loadingMore = false;
      const loadMoreWrap = h('div', { class: 'tx-load-more-wrap' });
      const loadMoreBtn = h('button', {
        type: 'button',
        class: 'btn ghost small',
        text: 'Load Next 250 Older Orders',
        onclick: async () => {
          if (loadingMore || !hasMore) return;
          loadingMore = true;
          loadMoreBtn.disabled = true;
          loadMoreBtn.textContent = 'Loading older orders…';
          try {
            const sep = txBaseUrl.includes('?') ? '&' : '?';
            const nextData = await api(`${txBaseUrl}${sep}offset=${encodeURIComponent(nextOffset)}`);
            const moreRows = Array.isArray(nextData.transactions) ? nextData.transactions : [];
            if (moreRows.length) {
              moreRows.forEach(item => records.push(item));
            }
            hasMore = Boolean(nextData.has_more);
            nextOffset = Number(nextData.next_offset || records.length);
            txHeadingEl.textContent = `Transaction History (${records.length} order${records.length === 1 ? '' : 's'}${hasMore ? ' loaded' : ''})`;
            applyFilter(currentQuery);
            if (!hasMore) {
              loadMoreWrap.remove();
            } else {
              loadMoreBtn.disabled = false;
              loadMoreBtn.textContent = 'Load Next 250 Older Orders';
            }
          } catch (err) {
            toast((err && err.message) || 'Could not load older orders.', 'error', 3500);
            loadMoreBtn.disabled = false;
            loadMoreBtn.textContent = 'Load Next 250 Older Orders';
          } finally {
            loadingMore = false;
          }
        }
      });
      loadMoreWrap.append(loadMoreBtn);
      container.append(loadMoreWrap);
    }
  }

  /* ------------------------------------------------------------------ *
   *  Main Unified Report Renderer
   * ------------------------------------------------------------------ */
  async function renderReport(r) {
    const body = $('#reportBody');
    if (!body) return;
    body.textContent = '';
    destroyAllReportCharts();

    const statusPeriodEl = $('#reportStatusPeriod');
    if (statusPeriodEl) statusPeriodEl.textContent = r.label || '';

    // Hydrate manager Year selector if available_years arrived
    const yrPicker = $('#reportYearPicker');
    if (yrPicker && Array.isArray(r.available_years) && r.available_years.length) {
      yrPicker.textContent = '';
      r.available_years.forEach(yr => yrPicker.append(h('option', { value: String(yr), text: String(yr) })));
      yrPicker.value = String(r.year || selectedYear);
    }

    const v2 = r.analytics_v2 || {};
    const cov = v2.coverage || {};
    const s = r.summary || {};
    const dsLabel = String(cov.dataset_type || (r.data_health ? r.data_health.dataset_type : 'actual')).toUpperCase();
    const payScopeText = filterPayment === 'all' ? 'All Tenders' : (filterPayment === 'cash' ? 'Cash Only' : 'GCash Only');
    const catScopeText = filterCategory === 'all' ? 'All Categories' : (filterCategory === 'drinks' ? 'Drinks Only' : 'Snacks Only');

    const filteredScopeActive = hasActiveDimensionFilters();
    const bannerExportBtn = h('button', {
      type: 'button',
      class: 'btn small primary',
      id: 'bannerExcelBtn',
      text: filteredScopeActive ? 'Export Filtered (.xlsx)' : 'Export Excel (.xlsx)',
      title: filteredScopeActive ? 'Export active filtered view to Excel (.xlsx)' : 'Export multi-sheet workbook (.xlsx)',
      onclick: () => exportTransactions(r.start_date, r.end_date)
    });

    body.append(h('div', { class: 'report-banner' },
      h('div', { class: 'report-banner-left' },
        h('span', { class: 'report-banner-tag', text: `DK CAFE · UNIFIED SALES ANALYTICS (${dsLabel})` }),
        h('h3', { class: 'report-banner-title', text: r.label || 'Sales Report' }),
        h('div', { class: 'report-scope-chips' },
          h('span', { class: 'scope-chip', text: `${r.start_date} to ${r.end_date}` }),
          h('span', { class: 'scope-chip', text: payScopeText }),
          h('span', { class: 'scope-chip', text: catScopeText }),
          h('span', { class: 'scope-chip', text: `${Number(s.real_orders || 0)} Real · ${Number(s.mock_orders || 0)} Mock` })
        )
      ),
      h('div', { class: 'report-banner-actions' }, bannerExportBtn)
    ));

    // Unified Hierarchy Across All 6 Ranges
    body.append(renderExecutiveKpiGrid(r));
    renderSalesTrendSection(body, r);
    renderTopProductsSection(body, r);
    renderPaymentMixSection(body, r);
    renderInsightsSection(body, r);
    renderVariantPerformanceSection(body, r);
    renderPeriodBreakdownSection(body, r);
    renderWasteKpiSection(body, r);

    const txSection = h('section', { class: 'tx-section' });
    body.append(txSection);

    let txUrl = 'api/transactions_api.php';
    const isMultiDay = r.start_date && r.end_date && r.start_date !== r.end_date;
    if (r.range === 'year') {
      txUrl += `?range=year&year=${encodeURIComponent(r.year || selectedYear)}&limit=250`;
    } else if (isMultiDay) {
      txUrl += `?start_date=${encodeURIComponent(r.start_date)}&end_date=${encodeURIComponent(r.end_date)}`;
    } else if (r.start_date) {
      txUrl += `?date=${encodeURIComponent(r.start_date)}`;
    } else {
      txUrl += `?range=${encodeURIComponent(r.range || 'today')}`;
    }
    txUrl += `&payment_method=${encodeURIComponent(filterPayment)}&category=${encodeURIComponent(filterCategory)}`;

    const loadSeqAtStart = _reportReqSeq;
    try {
      const txData = await api(txUrl);
      if (loadSeqAtStart !== _reportReqSeq) return;
      renderTransactionRecords(txSection, txData, r, txUrl);
    } catch (_) {
      if (loadSeqAtStart !== _reportReqSeq) return;
      txSection.textContent = '';
      txSection.append(h('p', { class: 'muted', text: 'Could not load individual transaction records.' }));
    }
  }

  /* ------------------------------------------------------------------ *
   *  Excel Export (Reliable fetch + Blob download with server error reporting)
   * ------------------------------------------------------------------ */
  async function exportTransactions(start, end) {
    if (_isExporting) return;

    const bounds = (!start || !end) ? getActivePeriodBounds() : { start, end };
    const sDate = start || bounds.start;
    const eDate = end || bounds.end;

    let url;
    if (sDate && eDate && sDate !== eDate) {
      url = `api/export_excel.php?start=${encodeURIComponent(sDate)}&end=${encodeURIComponent(eDate)}`;
    } else if (sDate) {
      url = `api/export_excel.php?date=${encodeURIComponent(sDate)}`;
    } else {
      url = 'api/export_excel.php?all=1';
    }
    url += `&payment_method=${encodeURIComponent(filterPayment)}&category=${encodeURIComponent(filterCategory)}`;

    _isExporting = true;
    syncToolbarUI();
    toast('Preparing Excel export (.xlsx)…', 'success', 2000);

    try {
      const res = await fetch(url, { cache: 'no-store', credentials: 'same-origin' });
      if (res.status === 401) {
        window.location.href = 'login.php?timeout=1';
        return;
      }
      const ctype = String(res.headers.get('content-type') || '').toLowerCase();
      if (!res.ok || ctype.includes('application/json')) {
        let errMsg = `Export failed (HTTP ${res.status}).`;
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

      let filename = `DK_Cafe_Sales_Report_${sDate || 'Export'}.xlsx`;
      const disp = res.headers.get('content-disposition') || '';
      const fnMatch = disp.match(/filename\*?=(?:UTF-8'')?["']?([^"';]+)["']?/i);
      if (fnMatch && fnMatch[1]) {
        filename = decodeURIComponent(fnMatch[1].trim());
      }

      const blobUrl = URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = blobUrl;
      link.download = filename;
      document.body.appendChild(link);
      link.click();
      link.remove();
      setTimeout(() => URL.revokeObjectURL(blobUrl), 15000);
    } catch (_) {
      toast('Could not download Excel file. Please check your connection and try again.', 'error', 4500);
    } finally {
      _isExporting = false;
      syncToolbarUI();
    }
  }

  /* ------------------------------------------------------------------ *
   *  Event Listeners & Modal Lifecycle Cleanup
   * ------------------------------------------------------------------ */
  function initReportEvents() {
    if (_reportEventsInitialized) return;
    _reportEventsInitialized = true;

    $$('#rangeSeg button').forEach(b => b.addEventListener('click', () => {
      reportRange = b.dataset.range;
      if (reportRange === 'date') {
        const dt = parseIsoDate(selectedDate);
        calYear = dt.getFullYear(); calMonth = dt.getMonth();
      } else if (reportRange === '7days') {
        const dt = parseIsoDate(selected7DayStart);
        calYear = dt.getFullYear(); calMonth = dt.getMonth();
      } else if (reportRange === 'month') {
        const [y, m] = selectedMonth.split('-').map(Number);
        calYear = y; calMonth = m - 1;
      } else if (reportRange === 'year') {
        calYear = selectedYear;
      }
      loadReport();
    }));

    $$('#reportPayFilterSeg button').forEach(b => b.addEventListener('click', () => {
      filterPayment = b.dataset.pay || 'all';
      loadReport();
    }));

    $$('#reportCatFilterSeg button').forEach(b => b.addEventListener('click', () => {
      filterCategory = b.dataset.cat || 'all';
      topLocalCat = filterCategory;
      loadReport();
    }));

    const resetFiltersBtn = $('#resetReportFiltersBtn');
    if (resetFiltersBtn) {
      resetFiltersBtn.addEventListener('click', () => resetFilters(false));
    }

    const prevBtn = $('#prevPeriodBtn');
    if (prevBtn) prevBtn.addEventListener('click', () => stepPeriod(-1));
    const nextBtn = $('#nextPeriodBtn');
    if (nextBtn) nextBtn.addEventListener('click', () => stepPeriod(1));

    const rDatePicker = $('#reportDatePicker');
    if (rDatePicker) rDatePicker.addEventListener('change', e => {
      if (/^\d{4}-\d{2}-\d{2}$/.test(e.target.value || '')) {
        selectedDate = e.target.value;
        loadReport();
      }
    });

    const r7DayPicker = $('#report7DayPicker');
    if (r7DayPicker) r7DayPicker.addEventListener('change', e => {
      if (/^\d{4}-\d{2}-\d{2}$/.test(e.target.value || '')) {
        selected7DayStart = e.target.value;
        loadReport();
      }
    });

    const rMonthPicker = $('#reportMonthPicker');
    if (rMonthPicker) rMonthPicker.addEventListener('change', e => {
      if (/^\d{4}-\d{2}$/.test(e.target.value || '')) {
        selectedMonth = e.target.value;
        loadReport();
      }
    });

    const rYearPicker = $('#reportYearPicker');
    if (rYearPicker) rYearPicker.addEventListener('change', e => {
      const yr = parseInt(e.target.value, 10);
      if (Number.isInteger(yr) && yr >= 2000 && yr <= 2100) {
        selectedYear = yr;
        loadReport();
      }
    });

    const applyCustomBtn = $('#applyCustomRangeBtn');
    if (applyCustomBtn) applyCustomBtn.addEventListener('click', () => {
      const sVal = ($('#reportCustomStart') && $('#reportCustomStart').value) || '';
      const eVal = ($('#reportCustomEnd') && $('#reportCustomEnd').value) || '';
      if (!/^\d{4}-\d{2}-\d{2}$/.test(sVal) || !/^\d{4}-\d{2}-\d{2}$/.test(eVal)) {
        toast('Please enter valid From and To dates.', 'error', 3500);
        return;
      }
      if (eVal < sVal) {
        toast('End date cannot be earlier than start date.', 'error', 3500);
        return;
      }
      const spanDays = Math.round((parseIsoDate(eVal) - parseIsoDate(sVal)) / 86400000) + 1;
      if (spanDays > 730) {
        toast('Custom sales report range cannot exceed 730 days.', 'error', 3500);
        return;
      }
      customStartDate = sVal;
      customEndDate = eVal;
      reportRange = 'custom';
      loadReport();
    });

    const jTodayBtn = $('#jumpTodayBtn');
    if (jTodayBtn) jTodayBtn.addEventListener('click', () => { selectedDate = manilaTodayIso(); loadReport(); });
    const jLast7Btn = $('#jumpLast7Btn');
    if (jLast7Btn) jLast7Btn.addEventListener('click', () => { selected7DayStart = toIsoDate(addDays(parseIsoDate(manilaTodayIso()), -6)); loadReport(); });
    const jThisMonthBtn = $('#jumpThisMonthBtn');
    if (jThisMonthBtn) jThisMonthBtn.addEventListener('click', () => { selectedMonth = manilaNowParts().ym; loadReport(); });
    const jThisYearBtn = $('#jumpThisYearBtn');
    if (jThisYearBtn) jThisYearBtn.addEventListener('click', () => { selectedYear = manilaNowParts().year; loadReport(); });

    const toggleCalBtn = $('#toggleCalBtn');
    if (toggleCalBtn) toggleCalBtn.addEventListener('click', () => { calDrawerOpen = !calDrawerOpen; syncToolbarUI(); if (calDrawerOpen) renderCalendar(); });
    const calCloseBtn = $('#calCloseBtn');
    if (calCloseBtn) calCloseBtn.addEventListener('click', () => { calDrawerOpen = false; syncToolbarUI(); });
    const calPrev = $('#calPrevMonth');
    if (calPrev) calPrev.addEventListener('click', () => { calMonth--; if (calMonth < 0) { calMonth = 11; calYear--; } renderCalendar(); });
    const calNext = $('#calNextMonth');
    if (calNext) calNext.addEventListener('click', () => { calMonth++; if (calMonth > 11) { calMonth = 0; calYear++; } renderCalendar(); });

    $$('.cal-pill').forEach(btn => btn.addEventListener('click', () => {
      const act = btn.dataset.calAction;
      const todayIso = manilaTodayIso();
      const todayDt = parseIsoDate(todayIso);
      if (act === 'today') { reportRange = 'today'; selectedDate = todayIso; }
      else if (act === 'yesterday') { reportRange = 'date'; selectedDate = toIsoDate(addDays(todayDt, -1)); }
      else if (act === 'last7') { reportRange = '7days'; selected7DayStart = toIsoDate(addDays(todayDt, -6)); }
      else if (act === 'thisMonth') { reportRange = 'month'; selectedMonth = todayIso.slice(0, 7); }
      else if (act === 'lastMonth') {
        reportRange = 'month';
        const prev = addMonths(todayDt.getFullYear(), todayDt.getMonth(), -1);
        selectedMonth = `${prev.year}-${pad2(prev.month + 1)}`;
      }
      loadReport();
    }));

    const exportBtn = $('#exportExcelBtn');
    if (exportBtn) {
      exportBtn.addEventListener('click', () => {
        if (exportBtn.disabled || _isExporting) return;
        const bounds = getActivePeriodBounds();
        if (_lastReportData && _lastReportData.start_date && _lastReportData.end_date) {
          exportTransactions(_lastReportData.start_date, _lastReportData.end_date);
        } else {
          exportTransactions(bounds.start, bounds.end);
        }
      });
    }

    const printReportBtn = $('#printReportBtn');
    if (printReportBtn) {
      printReportBtn.addEventListener('click', () => {
        delete document.body.dataset.printTarget;
        window.print();
      });
    }

    // Destroy charts whenever reportModal becomes hidden
    const repModal = $('#reportModal');
    if (repModal && typeof MutationObserver !== 'undefined') {
      const obs = new MutationObserver(() => {
        if (repModal.hidden) destroyAllReportCharts();
      });
      obs.observe(repModal, { attributes: true, attributeFilter: ['hidden'] });
    }

    // Re-render current cached report cleanly on theme switch
    window.addEventListener('cafeflow:themechange', () => {
      const modal = $('#reportModal');
      if (modal && !modal.hidden && _lastReportData) {
        renderReport(_lastReportData);
      }
    });
  }

  window.loadReport = loadReport;
  window.exportTransactions = exportTransactions;

  window.CafeFlow.reports = {
    loadReport,
    loadReportData: loadReport,
    resetFilters,
    renderReport,
    renderExecutiveKpiGrid,
    renderCalendar,
    exportTransactions,
    destroyChart,
    destroyAllReportCharts,
    buildHourlyDataset,
    initReportEvents
  };
})();
