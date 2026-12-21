<!-- Predictive Machine Learning Analytics Full-Page Modal (Manager Only) -->
<div class="modal" id="predictiveModal" hidden>
  <div class="modal-card predictive-modal-card">
    <div class="modal-head report-modal-head">
      <div class="report-head-left">
        <div class="modal-title-wrap">
          <h2>Predictive Analytics</h2>
          <p class="modal-subtitle">Demand Forecasting, Factor Decomposition &amp; Recipe Ingredient Projections</p>
        </div>
        <div class="seg" id="predPeriodSeg" role="group" aria-label="Prediction period">
          <button type="button" class="on" data-pred-period="daily">Daily</button>
          <button type="button" data-pred-period="7days">7 Days</button>
          <button type="button" data-pred-period="month">Month</button>
          <button type="button" data-pred-period="year">Year</button>
          <button type="button" data-pred-period="custom">Custom</button>
        </div>
      </div>
      <div class="modal-actions">
        <button type="button" class="btn ghost small" id="printPredictiveBtn" title="Print Predictive Analytics">Print</button>
        <button type="button" class="btn small primary" id="predExportExcelBtn" title="Export Forecast &amp; Demand Models to Excel (.xlsx)">Export Forecast (.xlsx)</button>
        <button type="button" class="btn small ghost" id="predRecalculateBtn" title="Recalculate forecast from latest transactions">Recalculate</button>
        <button type="button" class="close-btn" data-close="predictiveModal" aria-label="Close">✕</button>
      </div>
    </div>

    <!-- Horizon Date Navigation Toolbar -->
    <div class="report-toolbar" id="predToolbar">
      <div class="toolbar-nav">
        <button type="button" class="btn-step" id="predPrevPeriodBtn" title="Previous period" aria-label="Previous period">&#8249;</button>

        <div class="picker-group" id="predDailyPickerGroup">
          <label for="predDatePicker" class="picker-label">Target Date:</label>
          <input type="date" id="predDatePicker" class="date-input" min="2020-01-01" max="2035-12-31">
          <span class="pill-range" id="predDailyBadge">Next Day Forecast</span>
          <button type="button" class="btn ghost small" id="predJumpTodayBtn">Today</button>
          <button type="button" class="btn ghost small" id="predJumpTomorrowBtn">Tomorrow</button>
        </div>

        <div class="picker-group" id="pred7DayPickerGroup" hidden>
          <label for="pred7DayPicker" class="picker-label">Start Date:</label>
          <input type="date" id="pred7DayPicker" class="date-input" min="2020-01-01" max="2035-12-31">
          <span class="pill-range" id="pred7DayBadge">7-Day Horizon</span>
          <button type="button" class="btn ghost small" id="predJumpCurrent7Btn">Current 7 Days</button>
          <button type="button" class="btn ghost small" id="predJumpNext7Btn">Upcoming 7 Days</button>
        </div>

        <div class="picker-group" id="predMonthPickerGroup" hidden>
          <label for="predMonthPicker" class="picker-label">Target Month:</label>
          <input type="month" id="predMonthPicker" class="date-input" min="2020-01" max="2035-12">
          <span class="pill-range" id="predMonthBadge">Monthly Cycle</span>
          <button type="button" class="btn ghost small" id="predJumpThisMonthBtn">This Month</button>
          <button type="button" class="btn ghost small" id="predJumpNextMonthBtn">Next Month</button>
        </div>

        <div class="picker-group" id="predYearPickerGroup" hidden>
          <label for="predYearPicker" class="picker-label">Target Year:</label>
          <select id="predYearPicker" class="year-select"></select>
          <span class="pill-range" id="predYearBadge">Annual Horizon</span>
          <button type="button" class="btn ghost small" id="predJumpThisYearBtn">This Year</button>
          <button type="button" class="btn ghost small" id="predJumpNextYearBtn">Next Year</button>
        </div>

        <div class="picker-group" id="predCustomPickerGroup" hidden>
          <label for="predCustomStart" class="picker-label">From:</label>
          <input type="date" id="predCustomStart" class="date-input" min="2020-01-01" max="2035-12-31">
          <label for="predCustomEnd" class="picker-label">To:</label>
          <input type="date" id="predCustomEnd" class="date-input" min="2020-01-01" max="2035-12-31">
          <button type="button" class="btn primary small" id="predApplyCustomBtn">Apply</button>
          <span class="pill-range" id="predCustomBadge">Max 365 Days</span>
        </div>

        <button type="button" class="btn-step" id="predNextPeriodBtn" title="Next period" aria-label="Next period">&#8250;</button>
      </div>

      <div class="toolbar-status">
        <span class="status-period" id="predStatusPeriod">Loading predictive model...</span>
        <span class="status-tz">Asia/Manila (PHP ₱)</span>
      </div>
    </div>

    <!-- Scrollable Dashboard Content -->
    <div class="modal-body" id="predictiveBody"></div>
  </div>
</div>
