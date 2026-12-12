/**
 * CafeFlow POS - Raw Supplies Inventory Module
 * Handles inventory catalog table, low/out-of-stock badges, search filtering,
 * restock actions, add/edit ingredient drawer, and ingredient deletion.
 */
'use strict';

window.CafeFlow = window.CafeFlow || {};

(() => {
  const { $, $$, qtyFmt, h, toast, emptyState } = window.CafeFlow.utils;
  const api = window.CafeFlow.api;
  const state = window.CafeFlow.state;

  let sheet = { mode: null, item: null };

  const MAX_INV_QTY = 9999999;

  const parseNum = text => {
    const s = String(text ?? '').trim().replace(/,/g, '');
    if (!s || !/^-?\d+(?:\.\d{1,2})?$/.test(s)) return null;
    const n = Number(s);
    return Number.isFinite(n) ? n : null;
  };

  function isDiscretePackagingUnit(unit, name = '') {
    const u = String(unit || '').trim().toLowerCase();
    if (['cups', 'boxes', 'bottles', 'cans', 'packs'].includes(u)) return true;
    if (u === 'pcs') {
      return /\b(cup|lid|straw|box|bottle|can|pack)s?\b/i.test(String(name || ''));
    }
    return false;
  }

  async function loadInventory() {
    try {
      const res = await api('inventory_api.php');
      state.inventory = res.items || [];
      renderInventory();
    } catch (e) {
      toast(e.message, 'error', 4000);
    }
  }

  function renderInventory() {
    const body = $('#invBody');
    if (!body) return;
    body.textContent = '';

    const searchInput = $('#inventorySearch');
    const clearBtn = $('#inventorySearchClearBtn');
    if (searchInput && searchInput.value !== state.inventorySearch) {
      searchInput.value = state.inventorySearch;
    }
    if (clearBtn) {
      clearBtn.hidden = !state.inventorySearch.trim();
    }

    if (!state.inventory.length) {
      body.append(h('tr', {},
        h('td', { colspan: '5' },
          emptyState({
            icon: '',
            title: 'No Raw Supplies Registered',
            desc: 'Track ingredients, cups, lids, and packaging to enable automatic recipe deductions.',
            tip: 'Tip: Set restock thresholds to trigger low-stock alerts automatically.',
            actionText: '+ Add First Supply Item',
            onAction: () => openSheet('add')
          })
        )
      ));
      return;
    }

    const q = state.inventorySearch.trim().toLowerCase();
    const filtered = !q ? state.inventory : state.inventory.filter(it => {
      const name = (it.name || '').toLowerCase();
      const unit = (it.unit_measure || '').toLowerCase();
      const st = it.current_stock <= 0 ? 'out' : it.low ? 'low' : 'ok';
      const statusLabel = { out: 'out of stock out', low: 'low stock low alert', ok: 'ok in stock good available' }[st] || '';
      return name.includes(q) || unit.includes(q) || statusLabel.includes(q);
    });

    if (!filtered.length) {
      body.append(h('tr', {},
        h('td', { colspan: '5' },
          emptyState({
            icon: '',
            title: `No supplies match "${state.inventorySearch}"`,
            desc: 'Check your spelling or search by unit (e.g. g, ml, pcs) or status (low, out, ok).',
            actionText: 'Clear Search Filter',
            onAction: () => {
              state.inventorySearch = '';
              if (searchInput) {
                searchInput.value = '';
                searchInput.focus();
              }
              if (clearBtn) clearBtn.hidden = true;
              renderInventory();
            }
          })
        )
      ));
      return;
    }

    for (const it of filtered) {
      const st = it.current_stock <= 0 ? 'out' : it.low ? 'low' : 'ok';
      const label = { out: 'Out', low: 'Low', ok: 'OK' }[st];
      body.append(h('tr', {},
        h('td', { class: 'name', text: it.name }),
        h('td', { class: 'num', text: qtyFmt(it.current_stock) + ' ' + it.unit_measure }),
        h('td', { class: 'num', text: qtyFmt(it.restock_threshold) + ' ' + it.unit_measure }),
        h('td', {}, h('span', { class: 'tag ' + st, text: label })),
        h('td', { class: 'act' },
          h('button', { type: 'button', class: 'btn small primary', text: 'Restock', onclick: () => openSheet('restock', it) }),
          h('button', { type: 'button', class: 'btn small ghost', text: 'Edit', onclick: () => openSheet('edit', it) }),
          h('button', { type: 'button', class: 'btn small ghost btn-delete', text: 'Delete', onclick: () => deleteInventoryItem(it.item_id, it.name) })
        )
      ));
    }
  }

  async function deleteInventoryItem(id, name) {
    const confirmFn = (window.CafeFlow.utils && window.CafeFlow.utils.confirmDialog) || window.confirm;
    const ok = await confirmFn({
      title: 'Delete Inventory Supply',
      subtitle: 'Inventory & Recipe Impact',
      message: `Are you sure you want to delete "${name}" from inventory?`,
      hint: 'Any menu products linked to this supply item via Bill of Materials (BOM) will become unlinked.',
      confirmText: 'Delete Supply',
      cancelText: 'Cancel',
      type: 'danger'
    });
    if (!ok) return;
    try {
      await api('inventory_api.php', { action: 'delete', item_id: id });
      toast(`Deleted "${name}" from inventory`);
      await loadInventory();
      if (window.CafeFlow.events) window.CafeFlow.events.emit('inventory:changed', { action: 'delete', item_id: id });
      if ($('#productModal') && window.CafeFlow.products && window.CafeFlow.products.loadSupplyList) {
        await window.CafeFlow.products.loadSupplyList();
      }
      if ($('#menuGrid') && window.CafeFlow.menu && window.CafeFlow.menu.loadMenu) {
        window.CafeFlow.menu.loadMenu();
      }
      if ($('#queueList') && window.CafeFlow.queue && window.CafeFlow.queue.pollQueue) {
        window.CafeFlow.queue.pollQueue();
      }
    } catch (e) {
      toast(e.message, 'error', 4000);
    }
  }

  function openSheet(mode, item = null) {
    sheet = { mode, item };
    const restock = mode === 'restock';
    const titleEl = $('#sheetTitle');
    if (titleEl) {
      titleEl.textContent = mode === 'add' ? 'Add inventory item'
                          : restock ? 'Restock ' + item.name
                          : 'Edit ' + item.name;
    }

    const visible = { name: !restock, unit: !restock, stock: true, threshold: !restock };
    $$('#itemForm [data-f]').forEach(label => {
      label.hidden = !visible[label.dataset.f];
    });

    const stockLabel = $('#fStockLabel');
    if (stockLabel) {
      stockLabel.textContent = restock ? 'Quantity received' : mode === 'add' ? 'Starting stock' : 'Current stock (after a count)';
    }

    const fName = $('#fName');
    if (fName) fName.value = item ? item.name : '';
    const fUnit = $('#fUnit');
    if (fUnit) {
      Array.from(fUnit.querySelectorAll('option[data-custom-unit="1"]')).forEach(o => o.remove());
      const targetUnit = item ? (item.unit_measure || 'g') : 'g';
      let matchedOpt = Array.from(fUnit.options).find(o => o.value.toLowerCase() === targetUnit.toLowerCase());
      if (!matchedOpt && targetUnit) {
        matchedOpt = document.createElement('option');
        matchedOpt.value = targetUnit;
        matchedOpt.textContent = targetUnit;
        matchedOpt.dataset.customUnit = '1';
        fUnit.appendChild(matchedOpt);
      }
      fUnit.value = matchedOpt ? matchedOpt.value : 'g';
    }
    const fStock = $('#fStock');
    if (fStock) fStock.value = !item || restock ? '' : item.current_stock;
    const fThreshold = $('#fThreshold');
    if (fThreshold) fThreshold.value = item ? item.restock_threshold : '';

    const err = $('#sheetError');
    if (err) err.hidden = true;
    const ish = $('#itemSheet');
    if (ish) ish.hidden = false;

    (restock ? fStock : fName)?.focus();
  }

  function closeSheet() {
    const ish = $('#itemSheet');
    if (ish) ish.hidden = true;
  }

  async function submitSheet(e) {
    e.preventDefault();
    const saveBtn = $('#itemForm button[type="submit"]');
    if (saveBtn && saveBtn.disabled) return;

    const err = $('#sheetError');
    const show = msg => {
      if (err) {
        err.textContent = msg;
        err.hidden = false;
      }
    };
    if (err) err.hidden = true;

    const { mode, item } = sheet;
    const rawStockStr = String($('#fStock')?.value ?? '').trim();
    const stock = parseNum(rawStockStr);
    let payload;

    if (mode === 'restock') {
      if (stock === null || stock <= 0) {
        return show('Enter a valid quantity received greater than 0 (up to 2 decimal places).');
      }
      if (stock > MAX_INV_QTY) {
        return show(`Quantity received cannot exceed ${MAX_INV_QTY.toLocaleString()}.`);
      }
      if (item && isDiscretePackagingUnit(item.unit_measure, item.name) && !Number.isInteger(stock)) {
        return show(`Quantity for packaging unit "${item.unit_measure}" must be a whole number.`);
      }
      payload = { action: 'restock', item_id: item.item_id, amount: stock };
    } else {
      const name = $('#fName')?.value.trim();
      const unit = $('#fUnit')?.value.trim();
      const rawThreshStr = String($('#fThreshold')?.value ?? '').trim();
      const threshold = parseNum(rawThreshStr);
      if (!name || name.length > 100) return show('Name is required (1 to 100 characters).');
      if (!unit) return show('Unit is required (for example g, ml or pcs).');
      if (stock === null || stock < 0) {
        return show('Stock must be a valid number of 0 or more (up to 2 decimal places).');
      }
      if (stock > MAX_INV_QTY) {
        return show(`Stock cannot exceed ${MAX_INV_QTY.toLocaleString()}.`);
      }
      if (isDiscretePackagingUnit(unit, name) && !Number.isInteger(stock)) {
        return show(`Stock for packaging unit "${unit}" must be a whole number.`);
      }
      if (threshold === null || threshold < 0) {
        return show('Restock alert must be a valid number of 0 or more (up to 2 decimal places).');
      }
      if (threshold > MAX_INV_QTY) {
        return show(`Restock alert cannot exceed ${MAX_INV_QTY.toLocaleString()}.`);
      }
      if (isDiscretePackagingUnit(unit, name) && !Number.isInteger(threshold)) {
        return show(`Restock alert for packaging unit "${unit}" must be a whole number.`);
      }
      payload = { action: mode === 'add' ? 'add' : 'update', name, unit, stock, threshold };
      if (mode === 'edit') payload.item_id = item.item_id;
    }

    if (saveBtn) saveBtn.disabled = true;

    try {
      await api('inventory_api.php', payload);
      closeSheet();
      toast('Inventory updated');
      await loadInventory();
      if (window.CafeFlow.events) window.CafeFlow.events.emit('inventory:changed', payload);
      if ($('#menuGrid') && window.CafeFlow.menu && window.CafeFlow.menu.loadMenu) {
        window.CafeFlow.menu.loadMenu();
      }
      if ($('#queueList') && window.CafeFlow.queue && window.CafeFlow.queue.pollQueue) {
        window.CafeFlow.queue.pollQueue();
      }
    } catch (ex) {
      show(ex.message);
    } finally {
      if (saveBtn) saveBtn.disabled = false;
    }
  }

  function initInventoryEvents() {
    const addBtn = $('#addNewSupplyBtn') || $('#addItem');
    if (addBtn) addBtn.addEventListener('click', () => openSheet('add'));

    const closeBtn = $('#sheetCancel') || $('#closeSheet');
    if (closeBtn) closeBtn.addEventListener('click', closeSheet);

    const sheet = $('#itemSheet') || $('#itemSheetBackdrop');
    if (sheet) {
      sheet.addEventListener('click', (e) => {
        if (e.target === sheet) closeSheet();
      });
    }

    const form = $('#itemForm');
    if (form) {
      form.addEventListener('submit', submitSheet);
      form.addEventListener('input', () => {
        const err = $('#sheetError');
        if (err) err.hidden = true;
      });
    }

    const searchInput = $('#inventorySearch');
    const clearBtn = $('#inventorySearchClearBtn');
    if (searchInput && clearBtn) {
      searchInput.addEventListener('input', e => {
        state.inventorySearch = e.target.value.trim().toLowerCase();
        clearBtn.hidden = !state.inventorySearch;
        renderInventory();
      });
      clearBtn.addEventListener('click', () => {
        searchInput.value = '';
        state.inventorySearch = '';
        clearBtn.hidden = true;
        searchInput.focus();
        renderInventory();
      });
    }
  }

  window.CafeFlow.inventory = {
    loadInventory,
    renderInventory,
    openSheet,
    closeSheet,
    deleteInventoryItem,
    submitSheet,
    initInventoryEvents
  };
})();
