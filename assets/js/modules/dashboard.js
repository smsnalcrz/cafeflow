/**
 * CafeFlow POS - Manager Dashboard Module
 * Provides business-owner KPI overview, accounts count, inventory health alerts,
 * and today's sales trends and top seller bar charts.
 */
'use strict';

window.CafeFlow = window.CafeFlow || {};

(() => {
  const { $, money, toIsoDate, formatHour } = window.CafeFlow.utils;
  const api = window.CafeFlow.api;

  let _mgrLineChart = null;
  let _mgrBarChart = null;

  async function loadManagerDashboard() {
    try {
      const todayIso = toIsoDate(new Date());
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

      // Dashboard Line Chart: Hourly Sales Trend
      const lineCanvasEl = $('#mgrLineChart');
      const lineEmptyEl  = $('#mgrLineChartEmpty');
      if (lineCanvasEl && reports.destroyChart && reports.buildHourlyDataset && reports.renderLineChart) {
        _mgrLineChart = reports.destroyChart(_mgrLineChart);
        const byHour = repData.by_hour || [];
        if (byHour.length > 0) {
          lineCanvasEl.hidden = false;
          if (lineEmptyEl) lineEmptyEl.hidden = true;
          const ds = reports.buildHourlyDataset(byHour);
          const activeHours = byHour.map(function(x) { return x.hour; });
          const firstActive = Math.min.apply(null, activeHours);
          const lastActive  = Math.max.apply(null, activeHours);
          const sliceStart  = Math.min(6, firstActive);
          const sliceEnd    = Math.max(lastActive + 1, 12);
          const labels  = Array.from({ length: sliceEnd - sliceStart }, function(_, i) { return formatHour(i + sliceStart); });
          const totals  = ds.totals.slice(sliceStart, sliceEnd);
          const orders  = ds.orders.slice(sliceStart, sliceEnd);
          _mgrLineChart = reports.renderLineChart(lineCanvasEl, { labels: labels, totals: totals, orders: orders });
        } else {
          lineCanvasEl.hidden = true;
          if (lineEmptyEl) lineEmptyEl.hidden = false;
        }
      }

      // Dashboard Bar Chart: Top Sellers
      const barCanvasEl = $('#mgrBarChart');
      const barEmptyEl  = $('#mgrBarChartEmpty');
      if (barCanvasEl && reports.destroyChart && reports.renderBarChart) {
        _mgrBarChart = reports.destroyChart(_mgrBarChart);
        const topItems = repData.top_items || [];
        if (topItems.length > 0) {
          barCanvasEl.hidden = false;
          if (barEmptyEl) barEmptyEl.hidden = true;
          const barWrap = barCanvasEl.closest('.mgr-chart-wrap');
          if (barWrap) barWrap.style.height = Math.max(180, topItems.length * 36) + 'px';
          _mgrBarChart = reports.renderBarChart(barCanvasEl, {
            labels: topItems.map(function(t) { return t.name; }),
            qtys:   topItems.map(function(t) { return t.qty; })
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
