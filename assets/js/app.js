/**
 * CafeFlow POS - Application Main Entry Point
 * Initializes state, boots modules, starts live clock, attaches global listeners,
 * and launches role-specific views (POS for Barista, Dashboard for Manager).
 */
'use strict';

window.CafeFlow = window.CafeFlow || {};

(() => {
  const { $, $$, tickClock } = window.CafeFlow.utils;
  const { currentUser, POLL_MS } = window.CafeFlow.config;
  const { showView, initNavEvents } = window.CafeFlow.nav;
  const { loadMenu, renderMenu, renderCategoryBar, initMenuEvents } = window.CafeFlow.menu;
  const { renderCart, initCartEvents } = window.CafeFlow.cart;
  const { initReceiptEvents } = window.CafeFlow.receipt || {};
  const { pollQueue, initQueueEvents } = window.CafeFlow.queue;
  const { initProductEvents } = window.CafeFlow.products;
  const { initInventoryEvents } = window.CafeFlow.inventory;
  const { initReportEvents } = window.CafeFlow.reports;
  const { initAccountEvents } = window.CafeFlow.accounts;
  const { loadManagerDashboard, initDashboardEvents } = window.CafeFlow.dashboard;
  const { initPredictiveEvents } = window.CafeFlow.predictive || {};
  const { initWasteEvents } = window.CafeFlow.waste || {};

  function initApp() {
    // Set Chart.js default typeface to match dashboard UI font
    if (window.Chart && window.Chart.defaults && window.Chart.defaults.font) {
      window.Chart.defaults.font.family = "'Inter', system-ui, -apple-system, sans-serif";
    }

    // 0. Initialize theme (dark / light mode)
    if (window.CafeFlow.theme && window.CafeFlow.theme.initTheme) {
      window.CafeFlow.theme.initTheme();
    }

    // 1. Initialize event listeners across modules
    initNavEvents();
    initMenuEvents();
    initCartEvents();
    if (initReceiptEvents) initReceiptEvents();
    initQueueEvents();
    initProductEvents();
    initInventoryEvents();
    initReportEvents();
    initAccountEvents();
    initDashboardEvents();
    if (initPredictiveEvents) initPredictiveEvents();
    if (initWasteEvents) initWasteEvents();
    if (window.CafeFlow.security2fa && window.CafeFlow.security2fa.initSecurityEvents) {
      window.CafeFlow.security2fa.initSecurityEvents();
    }
    if (window.CafeFlow.audit && window.CafeFlow.audit.initAuditEvents) {
      window.CafeFlow.audit.initAuditEvents();
    }

    // 1.1 Client Session Heartbeat (60s timer + visibilitychange ping)
    const pingHeartbeat = () => {
      if (document.visibilityState === 'visible' && currentUser && currentUser.user_id && currentUser.csrf_token) {
        fetch('api/heartbeat.php', {
          method: 'POST',
          cache: 'no-store',
          headers: {
            'Content-Type': 'application/json',
            'X-CSRF-Token': currentUser.csrf_token
          },
          body: JSON.stringify({ csrf_token: currentUser.csrf_token })
        }).then(res => {
          if (res.status === 401) {
            window.location.href = 'login.php?timeout=1';
          }
        }).catch(() => {});
      }
    };
    setInterval(pingHeartbeat, 60000);
    document.addEventListener('visibilitychange', pingHeartbeat);

    // 2. Global Brand Logo click behavior
    const brandEl = $('.brand');
    if (brandEl) {
      brandEl.addEventListener('click', () => {
        if (currentUser.role === 'manager') {
          showView('dashboard');
        } else {
          showView('pos');
          window.CafeFlow.state.activeCategory = 'all';
          window.CafeFlow.state.searchQuery = '';
          const ps = $('#productSearch');
          if (ps) ps.value = '';
          const sc = $('#searchClearBtn');
          if (sc) sc.hidden = true;
          renderCategoryBar();
          renderMenu();
        }
      });
    }

    // Modal close triggers
    $$('[data-close]').forEach(b => b.addEventListener('click', () => {
      showView(currentUser.role === 'manager' ? 'dashboard' : 'pos');
    }));

    // Password Show/Hide Toggle Buttons (single global handler across all sheets/modals)
    const eyeSvg = '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>';
    const eyeOffSvg = '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>';
    $$('.btn-toggle-pass').forEach(btn => {
      btn.addEventListener('click', () => {
        const targetId = btn.getAttribute('data-target');
        const input = document.getElementById(targetId);
        if (!input) return;
        const showing = (input.type === 'password');
        input.type = showing ? 'text' : 'password';
        btn.innerHTML = showing ? eyeOffSvg : eyeSvg;
        btn.setAttribute('aria-label', showing ? 'Hide password' : 'Show password');
        btn.title = showing ? 'Hide password' : 'Show password';
      });
    });

    // 3. Start live clock
    tickClock();
    setInterval(tickClock, 15000);

    // 4. Role-based startup
    if (currentUser.role === 'manager') {
      const urlParams = new URLSearchParams(window.location.search);
      const reqView = urlParams.get('view');
      if (reqView === 'inventory' || reqView === 'report' || reqView === 'accounts' || reqView === 'predictive' || reqView === 'waste' || reqView === 'audit') {
        loadManagerDashboard();
        showView(reqView);
      } else {
        showView('dashboard');
      }
    } else {
      renderCart();
      loadMenu();
      pollQueue();
      setInterval(pollQueue, POLL_MS);

      const urlParams = new URLSearchParams(window.location.search);
      const reqView = urlParams.get('view');
      if (reqView && ['pos', 'products', 'inventory', 'report', 'waste'].includes(reqView)) {
        showView(reqView);
      }
    }
  }

  // Boot when DOM is ready
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initApp);
  } else {
    initApp();
  }
})();
