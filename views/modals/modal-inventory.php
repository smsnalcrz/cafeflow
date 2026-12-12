  <!-- ===== Inventory modal ===== -->
  <div class="modal" id="inventoryModal" hidden>
    <div class="modal-card">
      <div class="modal-head">
        <h2>Raw Supplies Inventory</h2>
        <div class="modal-search-wrap">
          <input type="search" id="inventorySearch" class="search-input" maxlength="100" placeholder="Search supplies by name, unit (g, ml, pcs), or status (low, ok)..." autocomplete="off">
          <button type="button" class="search-clear" id="inventorySearchClearBtn" hidden title="Clear search">✕</button>
        </div>
        <div class="modal-actions">
          <button type="button" class="btn small" id="invLogWasteBtn" title="Log spilled, damaged, or expired stock" style="background: var(--red-light, #fce8e6); color: var(--red, #c5221f); border: 1px solid rgba(197, 34, 31, 0.25);">+ Log Waste</button>
          <button type="button" class="btn primary" id="addNewSupplyBtn">+ Add Supply</button>
          <a href="api/export_excel.php?type=inventory" class="btn small" id="exportInventoryExcelBtn" title="Export inventory & recipe audit to Excel (.xlsx)" style="background: var(--amber); color: #fff; text-decoration: none; display: inline-flex; align-items: center; gap: 4px; padding: 7px 12px; font-weight: 600; border-radius: var(--radius-sm); font-size: 13px;">Export Excel</a>
          <button type="button" class="btn ghost" data-close>✕ Close</button>
        </div>
      </div>
      <div class="modal-body">
        <div style="overflow-x: auto; width: 100%;">
        <table class="table">
          <thead>
            <tr>
              <th>Supply Item</th>
              <th class="num">In stock</th>
              <th class="num">Alert at</th>
              <th>Status</th>
              <th class="act"></th>
            </tr>
          </thead>
          <tbody id="invBody"></tbody>
        </table>
        </div>
      </div>
    </div>

    <!-- Add / edit / restock sheet -->
    <div class="sheet" id="itemSheet" hidden>
      <form class="sheet-card" id="itemForm" autocomplete="off" novalidate>
        <h3 id="sheetTitle"></h3>
        <label data-f="name">Name <input id="fName" maxlength="100" placeholder="e.g. Coffee Beans"></label>
        <label data-f="unit">Unit
          <select id="fUnit">
            <option value="g">g (grams)</option>
            <option value="kg">kg (kilograms)</option>
            <option value="ml">ml (milliliters)</option>
            <option value="L">L (liters)</option>
            <option value="pcs">pcs (pieces)</option>
            <option value="shots">shots</option>
            <option value="sack">sack</option>
            <option value="packs">packs</option>
            <option value="bottles">bottles</option>
            <option value="cans">cans</option>
            <option value="cups">cups</option>
            <option value="boxes">boxes</option>
          </select>
        </label>
        <label data-f="stock"><span id="fStockLabel">Stock</span> <input type="number" id="fStock" min="0" max="9999999" step="0.01" inputmode="decimal" placeholder="0" required></label>
        <label data-f="threshold">Restock alert at <input type="number" id="fThreshold" min="0" max="9999999" step="0.01" inputmode="decimal" placeholder="0" required></label>
        <p class="form-error" id="sheetError" hidden></p>
        <div class="sheet-actions">
          <button type="button" class="btn ghost" id="sheetCancel">Cancel</button>
          <button type="submit" class="btn primary">Save</button>
        </div>
      </form>
    </div>
  </div>
