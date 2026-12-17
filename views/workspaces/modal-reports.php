<div id="reportModal" class="modal fullscreen" hidden>
  <div class="modal-card report-modal-card">
    <div class="modal-head report-modal-head">
      <div class="report-head-left">
        <h2>Sales &amp; Analytics</h2>
        <div class="seg" id="rangeSeg" role="tablist" aria-label="Sales report range">
          <button type="button" data-range="today" class="on">Today</button>
          <button type="button" data-range="date">Date</button>
          <button type="button" data-range="7days">7-Day</button>
          <button type="button" data-range="month">Month</button>
          <button type="button" data-range="year" id="yearlyRangeBtn">Yearly</button>
          <button type="button" data-range="custom" id="customRangeBtn">Custom</button>
        </div>
      </div>
      <div class="modal-actions">
        <button type="button" class="btn ghost small" id="toggleCalBtn">Calendar</button>
        <button type="button" class="btn ghost small" id="printReportBtn" title="Print Sales Report">Print</button>
        <button type="button" class="btn primary small" id="exportExcelBtn" title="Export executive multi-sheet workbook to Excel (.xlsx)">Export Excel (.xlsx)</button>
        <button type="button" class="close-btn" data-close="reportModal" aria-label="Close">✕</button>
      </div>
    </div>

    <!-- Date / Period Navigation & Composable Filters Toolbar -->
    <div class="report-toolbar" id="reportToolbar">
      <div class="toolbar-nav">
        <button type="button" class="btn-step" id="prevPeriodBtn" title="Previous period" aria-label="Previous period">&#8249;</button>

        <div id="todayPickerGroup" class="picker-group">
          <span class="pill-badge" id="todayBadgeLabel">Today</span>
        </div>

        <div id="datePickerGroup" class="picker-group" hidden>
          <label for="reportDatePicker" class="picker-label">Date:</label>
          <input type="date" id="reportDatePicker" class="date-input" />
          <button type="button" class="btn ghost small" id="jumpTodayBtn">Today</button>
        </div>

        <div id="sevenDayPickerGroup" class="picker-group" hidden>
          <label for="report7DayPicker" class="picker-label">Start:</label>
          <input type="date" id="report7DayPicker" class="date-input" />
          <span class="pill-range" id="report7DayBadge"></span>
          <button type="button" class="btn ghost small" id="jumpLast7Btn">Last 7d</button>
        </div>

        <div id="monthPickerGroup" class="picker-group" hidden>
          <label for="reportMonthPicker" class="picker-label">Month:</label>
          <input type="month" id="reportMonthPicker" class="date-input" />
          <button type="button" class="btn ghost small" id="jumpThisMonthBtn">This Month</button>
        </div>

        <div id="yearPickerGroup" class="picker-group" hidden>
          <label for="reportYearPicker" class="picker-label">Year:</label>
          <select id="reportYearPicker" class="date-input" style="min-width: 90px;"></select>
          <button type="button" class="btn ghost small" id="jumpThisYearBtn">This Year</button>
        </div>

        <div id="customPickerGroup" class="picker-group" hidden>
          <label for="reportCustomStart" class="picker-label">From:</label>
          <input type="date" id="reportCustomStart" class="date-input" />
          <label for="reportCustomEnd" class="picker-label">To:</label>
          <input type="date" id="reportCustomEnd" class="date-input" />
          <button type="button" class="btn primary small" id="applyCustomRangeBtn">Apply</button>
        </div>

        <button type="button" class="btn-step" id="nextPeriodBtn" title="Next period" aria-label="Next period">&#8250;</button>
      </div>

      <div class="report-filter-bar" role="group" aria-label="Analytics Filters">
        <div class="filter-cluster">
          <span class="picker-label">Payment:</span>
          <div class="seg compact" id="reportPayFilterSeg" role="group" aria-label="Payment method filter">
            <button type="button" data-pay="all" class="on">All</button>
            <button type="button" data-pay="cash">Cash</button>
            <button type="button" data-pay="gcash">GCash</button>
          </div>
        </div>
        <div class="filter-cluster">
          <span class="picker-label">Category:</span>
          <div class="seg compact" id="reportCatFilterSeg" role="group" aria-label="Category filter">
            <button type="button" data-cat="all" class="on">All</button>
            <button type="button" data-cat="drinks">Drinks</button>
            <button type="button" data-cat="snacks">Snacks</button>
          </div>
        </div>
        <button type="button" class="btn ghost small report-reset-filters-btn" id="resetReportFiltersBtn" hidden title="Reset payment and category filters to All">Reset Filters</button>
      </div>

      <div class="toolbar-status">
        <span class="status-period" id="reportStatusPeriod">Loading…</span>
        <span class="status-tz">Asia/Manila (PHP ₱)</span>
      </div>
    </div>

    <!-- Collapsible Interactive Calendar Drawer -->
    <div id="reportCalDrawer" class="cal-drawer" hidden>
      <div class="cal-card">
        <div class="cal-head">
          <button type="button" class="cal-nav-btn" id="calPrevMonth" aria-label="Previous month">&#8249;</button>
          <div class="cal-month-year">
            <select id="calMonthSelect" class="cal-select" aria-label="Select month"></select>
            <select id="calYearSelect" class="cal-select" aria-label="Select year"></select>
          </div>
          <button type="button" class="cal-nav-btn" id="calNextMonth" aria-label="Next month">&#8250;</button>
          <button type="button" class="cal-close-btn" id="calCloseBtn" title="Hide calendar">Hide</button>
        </div>

        <div class="cal-weekdays">
          <span>Sun</span><span>Mon</span><span>Tue</span><span>Wed</span><span>Thu</span><span>Fri</span><span>Sat</span>
        </div>

        <div class="cal-days-grid" id="calDaysGrid"></div>

        <div class="cal-footer">
          <div class="cal-presets">
            <button type="button" class="cal-pill" data-cal-action="today">Today</button>
            <button type="button" class="cal-pill" data-cal-action="yesterday">Yesterday</button>
            <button type="button" class="cal-pill" data-cal-action="last7">Last 7 Days</button>
            <button type="button" class="cal-pill" data-cal-action="thisMonth">This Month</button>
            <button type="button" class="cal-pill" data-cal-action="lastMonth">Last Month</button>
          </div>
          <span class="cal-mode-tip" id="calModeTip">Click any date to load report</span>
        </div>
      </div>
    </div>

    <div id="reportBody" class="modal-body report-body"></div>
  </div>
</div>
