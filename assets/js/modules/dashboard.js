/**
 * CafeFlow POS - Manager Dashboard Module
 * Provides business-owner KPI overview, accounts count, inventory health alerts,
 * and today's sales trends and top seller bar charts.
 */
'use strict';

window.CafeFlow = window.CafeFlow || {};

(() => {
  const { $, money, toIsoDate } = window.CafeFlow.utils;
  const api = window.CafeFlow.api;

  let _mgrLineChart = null;
  let _mgrBarChart = null;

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

  async function loadManagerDashboard() {
    try {
      const todayIso = manilaTodayIso();
      // Fetch accounts, inventory, and today's sales+waste summary in parallel
      const [accData, invData, repData] = await Promise.all([
        api('accounts_api.php'),
        api('inventory_api.php'),
        api('report.php?range=date&date=' + encodeURIComponent(todayIso))
      ]);

      const userCountEl = $('#mgrCardUserCount');
      if (userCountEl) {
        userCountEl.textContent = (accData.overview && accData.overview.total ? accData.overview.total : 0) + ' accounts';
      }

      const supplyCountEl = $('#mgrCardSupplyCount');
      if (supplyCountEl) {
        const totalItems = (invData.items || []).length;
        const lowCount = (invData.items || []).filter(function(i) { return i.low; }).length;
        supplyCountEl.textContent = totalItems + ' items' + (lowCount > 0 ? ' (' + lowCount + ' low)' : '');
      }

      const salesTodayEl = $('#mgrCardSalesToday');
      if (salesTodayEl) {
        const totalSales = (repData.summary && repData.summary.total) || 0;
        salesTodayEl.textContent = money(totalSales);
      }

      // 4. Load today's waste & income loss metrics
      const wasteTodayEl = $('#mgrCardWasteToday');
      if (wasteTodayEl && repData.waste_summary) {
        const loss = repData.waste_summary.total_income_loss_php || 0;
        const events = repData.waste_summary.events_count || 0;
        const orders = repData.waste_summary.cancelled_orders || 0;
        let detail = '0 waste';
        if (orders > 0 && events > 0) detail = `${orders} cancelled · ${events} events`;
        else if (orders > 0) detail = `${orders} cancelled`;
        else if (events > 0) detail = `${events} manual event${events === 1 ? '' : 's'}`;
        wasteTodayEl.textContent = money(loss) + ' loss (' + detail + ')';
      }

      // Update dashboard chart subtitle
      const periodLabel = $('#mgrChartsPeriodLabel');
      if (periodLabel) periodLabel.textContent = repData.label || todayIso;

      const reports = window.CafeFlow.reports || {};
      const analytics = window.CafeFlow.analytics || null;
      const themeTokens = analytics && analytics.getThemeTokens
        ? analytics.getThemeTokens(document.documentElement)
        : null;

      // Dashboard Line Chart: Hourly Sales Trend
      const lineCanvasEl = $('#mgrLineChart');
      const lineEmptyEl  = $('#mgrLineChartEmpty');
      if (lineCanvasEl) {
        if (reports.destroyChart) _mgrLineChart = reports.destroyChart(_mgrLineChart);
        else if (_mgrLineChart && typeof _mgrLineChart.destroy === 'function') { try { _mgrLineChart.destroy(); } catch (_) {} _mgrLineChart = null; }

        const v2Series = (repData.analytics_v2 && Array.isArray(repData.analytics_v2.series)) ? repData.analytics_v2.series : [];
        const byHour = repData.by_hour || [];
        if (byHour.length > 0 && analytics && analytics.renderSalesTrendChart && v2Series.length > 0) {
          lineCanvasEl.hidden = false;
          if (lineEmptyEl) lineEmptyEl.hidden = true;
          _mgrLineChart = analytics.renderSalesTrendChart(lineCanvasEl, {
            series: v2Series,
            metric: 'revenue',
            granularity: 'hourly',
            showMovingAvg: false,
            theme: themeTokens
          });
        } else {
          lineCanvasEl.hidden = true;
          if (lineEmptyEl) lineEmptyEl.hidden = false;
        }
      }

      // Dashboard Bar Chart: Top Sellers
      const barCanvasEl = $('#mgrBarChart');
      const barEmptyEl  = $('#mgrBarChartEmpty');
      if (barCanvasEl) {
        if (reports.destroyChart) _mgrBarChart = reports.destroyChart(_mgrBarChart);
        else if (_mgrBarChart && typeof _mgrBarChart.destroy === 'function') { try { _mgrBarChart.destroy(); } catch (_) {} _mgrBarChart = null; }

        const v2Products = (repData.analytics_v2 && Array.isArray(repData.analytics_v2.products))
          ? repData.analytics_v2.products
          : (repData.top_items || []).map(function(t) {
              return {
                name: t.name,
                units: t.qty,
                revenue: t.allocated_revenue !== undefined ? t.allocated_revenue : (t.revenue || 0),
                gross_revenue: t.revenue || 0,
                distinct_orders: t.distinct_orders || 0
              };
            });
        const totalUnits = v2Products.reduce(function(acc, p) { return acc + Number(p.units || 0); }, 0);
        const topList = v2Products.slice(0, 8).map(function(p) {
          return Object.assign({}, p, {
            share_units_pct: totalUnits > 0 ? (Number(p.units || 0) / totalUnits) * 100 : 0
          });
        });

        if (topList.length > 0 && analytics && analytics.renderTopProductsHorizontalChart) {
          barCanvasEl.hidden = false;
          if (barEmptyEl) barEmptyEl.hidden = true;
          const barWrap = barCanvasEl.closest('.mgr-chart-wrap');
          if (barWrap) barWrap.style.height = Math.max(200, topList.length * 38 + 42) + 'px';
          _mgrBarChart = analytics.renderTopProductsHorizontalChart(barCanvasEl, {
            products: topList,
            limit: topList.length,
            theme: themeTokens
          });
        } else {
          barCanvasEl.hidden = true;
          if (barEmptyEl) barEmptyEl.hidden = false;
        }
      }
    } catch (_) {
      const salesTodayEl = $('#mgrCardSalesToday');
      if (salesTodayEl && salesTodayEl.textContent === 'Loading...') salesTodayEl.textContent = 'Unavailable';
      const wasteTodayEl = $('#mgrCardWasteToday');
      if (wasteTodayEl && wasteTodayEl.textContent === 'Loading...') wasteTodayEl.textContent = 'Unavailable';
    }
  }

  function initDashboardEvents() {
    const mgrOpenInventoryBtn = $('#mgrOpenInventoryBtn');
    if (mgrOpenInventoryBtn) {
      mgrOpenInventoryBtn.addEventListener('click', () => {
        if (window.CafeFlow.nav && window.CafeFlow.nav.showView) {
          window.CafeFlow.nav.showView('inventory');
        }
      });
    }

    const mgrOpenReportBtn = $('#mgrOpenReportBtn');
    if (mgrOpenReportBtn) {
      mgrOpenReportBtn.addEventListener('click', () => {
        if (window.CafeFlow.nav && window.CafeFlow.nav.showView) {
          window.CafeFlow.nav.showView('report');
        }
      });
    }

    const mgrOpenAccountsBtn = $('#mgrOpenAccountsBtn');
    if (mgrOpenAccountsBtn) {
      mgrOpenAccountsBtn.addEventListener('click', () => {
        if (window.CafeFlow.nav && window.CafeFlow.nav.showView) {
          window.CafeFlow.nav.showView('accounts');
        }
      });
    }

    const mgrOpenWasteBtn = $('#mgrOpenWasteBtn');
    if (mgrOpenWasteBtn) {
      mgrOpenWasteBtn.addEventListener('click', () => {
        if (window.CafeFlow.nav && window.CafeFlow.nav.showView) {
          window.CafeFlow.nav.showView('waste');
        }
      });
    }

    window.addEventListener('cafeflow:themechange', () => {
      const mgrDashboard = $('#managerDashboard');
      if (mgrDashboard && !mgrDashboard.hidden) {
        loadManagerDashboard();
      }
    });
  }

  window.CafeFlow.dashboard = {
    loadManagerDashboard,
    initDashboardEvents
  };
})();
