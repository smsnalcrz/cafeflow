/**
 * CafeFlow POS - POS Cart & Checkout Module
 * Handles line items, quantities, 20% Senior/PWD & custom discounts,
 * cash tender calculator, GCash payment modal, and order checkout dispatch.
 */
'use strict';

window.CafeFlow = window.CafeFlow || {};

(() => {
  const { $, $$, money, h, toast, emptyState } = window.CafeFlow.utils;
  const { MAX_QTY } = window.CafeFlow.config;
  const api = window.CafeFlow.api;
  const state = window.CafeFlow.state;

  const MAX_CART_LINES = 50;
  const lineCents = l => Math.round(l.price * 100) * l.qty;
  let pendingCheckoutAttempt = null;

  function buildCheckoutFingerprint(method, items, amountPaid, calc, extra) {
    return JSON.stringify({
      payment_method: method,
      items: items.map(i => ({
        product_id: i.product_id,
        quantity: i.quantity,
        size_code: i.size_code || null,
        size_label: i.size_label || null,
        size_oz: i.size_oz || null
      })),
      amount_paid: amountPaid !== null && amountPaid !== undefined ? Number(amountPaid) : null,
      discount_type: calc.discType,
      discount_id_no: calc.discType === 'senior_pwd' ? calc.seniorId : null,
      discount_rate: calc.discType === 'custom_percent' ? Number(calc.discRate) : 0,
      reference_number: extra.reference_number || null
    });
  }

  function addToCart(p, oz = null, sizeLabel = null, customPrice = null) {
    if (oz && Array.isArray(p.sizes)) {
      const sObj = p.sizes.find(s => (s.oz === oz || s.code === (oz + 'oz')) && (!sizeLabel || s.label === sizeLabel));
      if (sObj && (sObj.stock_state === 'out' || sObj.available === false)) {
        toast(`${p.name} (${sObj.label || sizeLabel || ''} · ${oz}oz) is currently out of stock.`, 'warn');
        return;
      }
    } else if (p.stock_state === 'out') {
      toast(`${p.name} is currently out of stock.`, 'warn');
      return;
    }

    const sCode = oz ? oz + 'oz' : null;
    const key = oz ? `${p.product_id}:${oz}:${sizeLabel || ''}` : `${p.product_id}:nosize`;
    const price = customPrice !== null ? Number(customPrice) : Number(p.price);

    const line = state.cart.get(key);
    if (line) {
      if (line.qty >= MAX_QTY) {
        toast(`Maximum quantity (${MAX_QTY}) reached for ${p.name}.`, 'warn', 2500);
        return;
      }
      line.qty = Math.min(line.qty + 1, MAX_QTY);
    } else {
      if (state.cart.size >= MAX_CART_LINES) {
        toast(`Cart limit reached (max ${MAX_CART_LINES} distinct items per transaction).`, 'error', 3500);
        return;
      }
      state.cart.set(key, {
        id: p.product_id,
        key,
        name: p.name,
        price,
        qty: 1,
        oz: oz || null,
        sizeLabel: sizeLabel || null,
        sizeCode: sCode
      });
    }

    renderCart();
    const list = $('#cartLines');
    if (list) list.scrollTop = list.scrollHeight;
  }

  function changeQty(key, delta) {
    const line = state.cart.get(key);
    if (!line) return;

    if (delta > 0) {
      const prod = state.menu.find(m => m.product_id === line.id);
      if (prod) {
        if (line.oz && Array.isArray(prod.sizes)) {
          const sObj = prod.sizes.find(s => s.oz === line.oz || s.code === (line.oz + 'oz'));
          if (sObj && (sObj.stock_state === 'out' || sObj.available === false)) {
            toast(`${line.name} (${sObj.label || line.sizeLabel || ''} · ${line.oz}oz) is currently out of stock.`, 'warn');
            return;
          }
        } else if (prod.stock_state === 'out') {
          toast(`${line.name} is currently out of stock.`, 'warn');
          return;
        }
      }
    }

    line.qty = Math.min(line.qty + delta, MAX_QTY);
    if (line.qty <= 0) state.cart.delete(key);
    renderCart();
  }

  function syncMobOrderBar() {
    const mobBar = $('#mobileOrderBar');
    if (!mobBar) return;
    const lines = Array.from(state.cart.values());
    const count = lines.reduce((sum, l) => sum + l.qty, 0);

    if (count > 0 && state.currentView === 'pos') {
      const calc = getCartCalculations();
      mobBar.hidden = false;
      document.body.classList.add('has-mob-dock');
      const badge = $('#mobOrderBadge');
      if (badge) badge.textContent = String(count);
      const mobTotal = $('#mobOrderTotal');
      if (mobTotal) mobTotal.textContent = money(calc.payable);
      const mobCash = $('#mobPayCashBtn');
      const mobGcash = $('#mobPayGcashBtn');
      if (mobCash) mobCash.disabled = Boolean(state.submitting);
      if (mobGcash) mobGcash.disabled = Boolean(state.submitting);
    } else {
      mobBar.hidden = true;
      document.body.classList.remove('has-mob-dock');
    }
  }

  function renderCart() {
    const lines = Array.from(state.cart.values());
    const list = $('#cartLines');
    if (!list) return;
    list.textContent = '';

    if (!lines.length) {
      list.append(emptyState({
        icon: '',
        title: 'Order is Empty',
        desc: 'Tap any beverage or pastry from the menu to begin.',
        tip: '20% Senior & PWD discount available below.',
        compact: true
      }));
    }

    for (const l of lines) {
      let pillText = '';
      if (l.sizeLabel) {
        if (l.oz && !l.sizeLabel.toLowerCase().includes(String(l.oz))) {
          pillText = `${l.sizeLabel} · ${l.oz}oz`;
        } else {
          pillText = l.sizeLabel;
        }
      } else if (l.oz) {
        pillText = `${l.oz}oz`;
      }

      const sizePill = pillText
        ? h('span', { class: 'line-size-pill', text: pillText })
        : null;

      list.append(h('div', { class: 'line' },
        h('span', { class: 'line-name' }, document.createTextNode(l.name), sizePill),
        h('span', { class: 'stepper' },
          h('button', { type: 'button', 'aria-label': 'One less ' + l.name, text: '−', onclick: () => changeQty(l.key, -1) }),
          h('b', { text: String(l.qty) }),
          h('button', { type: 'button', disabled: l.qty >= MAX_QTY, 'aria-label': 'One more ' + l.name, text: '+', onclick: () => changeQty(l.key, 1) })),
        h('span', { class: 'line-total', text: money(lineCents(l) / 100) })));
    }

    const count = lines.reduce((sum, l) => sum + l.qty, 0);
    const calc = getCartCalculations();

    const summaryBox = $('#cartDiscountSummary');
    if (summaryBox) {
      if (calc.discType !== 'none') {
        summaryBox.hidden = false;
        const subDisplay = $('#cartSubtotalDisplay');
        if (subDisplay) subDisplay.textContent = money(calc.gross);
        const discDisplay = $('#cartDiscountDisplay');
        if (discDisplay) discDisplay.textContent = '-' + money(calc.discount);
      } else {
        summaryBox.hidden = true;
      }
    }

    const totalEl = $('#cartTotal');
    if (totalEl) totalEl.textContent = money(calc.payable);
    const countEl = $('#cartCount');
    if (countEl) countEl.textContent = count + (count === 1 ? ' item' : ' items');

    const locked = lines.length === 0 || state.submitting;
    const clearBtn = $('#clearCart');
    if (clearBtn) clearBtn.disabled = locked;

    $$('.pay').forEach(b => { b.disabled = locked; });

    if (window.CafeFlow.menu && window.CafeFlow.menu.syncCardBadges) {
      window.CafeFlow.menu.syncCardBadges();
    }
    syncMobOrderBar();
  }

  function getCartCalculations() {
    const lines = Array.from(state.cart.values());
    const grossCents = lines.reduce((sum, l) => sum + lineCents(l), 0);
    const gross = grossCents / 100;

    const discType = $('#cartDiscountType') ? $('#cartDiscountType').value : 'none';
    let discount = 0;
    let tax = 0;
    let payable = gross;

    let discRateVal = 0;
    let discRateRaw = '';
    if (discType === 'senior_pwd') {
      discount = Math.round((gross * 0.20) * 100) / 100;
      tax = 0.00;
      payable = Math.round((gross - discount) * 100) / 100;
    } else if (discType === 'custom_percent') {
      discRateRaw = String($('#cartDiscountRate')?.value || '').trim();
      const rateValid = /^\d+(?:\.\d{1,2})?$/.test(discRateRaw);
      const rawRate = rateValid ? Number(discRateRaw) : NaN;
      discRateVal = (Number.isFinite(rawRate) && rawRate >= 1 && rawRate <= 50) ? rawRate : 0;
      discount = Math.round((gross * (discRateVal / 100)) * 100) / 100;
      tax = 0.00;
      payable = Math.max(0, Math.round((gross - discount) * 100) / 100);
    } else {
      discount = 0.00;
      tax = 0.00;
      payable = gross;
    }

    return {
      gross,
      discount,
      tax,
      payable,
      discType,
      seniorId: $('#cartSeniorIdNo')?.value?.trim() || '',
      discRate: discRateVal,
      discRateRaw
    };
  }

  function validateCartDiscount(calc) {
    if (calc.discType === 'senior_pwd') {
      if (!calc.seniorId || calc.seniorId.length < 3 || calc.seniorId.length > 100) {
        toast('Senior Citizen / PWD ID or Booklet Number must be 3 to 100 characters.', 'error', 3500);
        $('#cartSeniorIdNo')?.focus();
        return false;
      }
    } else if (calc.discType === 'custom_percent') {
      if (!/^\d+(?:\.\d{1,2})?$/.test(calc.discRateRaw) || calc.discRate < 1 || calc.discRate > 50) {
        toast('Promotional discount percentage must be between 1% and 50% (up to 2 decimal places).', 'error', 3500);
        $('#cartDiscountRate')?.focus();
        return false;
      }
    }
    return true;
  }

  function setSheetErr(el, msg) {
    if (!el) return;
    if (msg) {
      el.textContent = msg;
      el.style.display = 'block';
    } else {
      el.textContent = '';
      el.style.display = 'none';
    }
  }

  function validateCashInputStr(raw, total) {
    const clean = String(raw ?? '').trim();
    if (!clean) return { ok: false, val: 0, msg: 'Please enter the cash amount tendered.' };
    if (!/^\d+(?:\.\d{1,2})?$/.test(clean)) {
      return { ok: false, val: 0, msg: 'Enter a valid non-negative cash amount (up to 2 decimal places).' };
    }
    const val = Number(clean);
    if (!Number.isFinite(val) || val > 9999999.99) {
      return { ok: false, val: 0, msg: 'Cash amount must not exceed ₱9,999,999.99.' };
    }
    if (val + 1e-6 < total) {
      return { ok: false, val, msg: `Insufficient tender: short by ${money(Math.max(0, total - val))}.` };
    }
    return { ok: true, val, msg: '' };
  }

  function resetDiscountControls() {
    const discEl = $('#cartDiscountType');
    if (discEl) discEl.value = 'none';
    const sWrap = $('#seniorIdWrap') || $('#cartSeniorIdRow');
    const cWrap = $('#customPercentWrap') || $('#cartCustomRateRow');
    if (sWrap) sWrap.hidden = true;
    if (cWrap) cWrap.hidden = true;
    const seniorNo = $('#cartSeniorIdNo');
    if (seniorNo) seniorNo.value = '';
    const customRate = $('#cartDiscountRate');
    if (customRate) customRate.value = '10';
  }

  function openPayModal() {
    if (state.cart.size === 0 || state.submitting) return;
    const calc = getCartCalculations();
    if (!validateCartDiscount(calc)) return;
    const total = calc.payable;

    const dueEl = $('#payDueAmount');
    if (dueEl) dueEl.textContent = money(total);
    const errEl = $('#payModalError');
    setSheetErr(errEl, '');
    const input = $('#payTenderedInput');
    if (input) {
      input.value = total.toFixed(2);
      updatePayChange(input.value, total);
    }

    // Build quick amounts
    const quickBox = $('#quickAmounts');
    if (quickBox) {
      quickBox.textContent = '';
      const presets = [total];
      [50, 100, 200, 500, 1000].forEach(p => {
        if (p >= total && !presets.includes(p)) presets.push(p);
      });
      presets.sort((a, b) => a - b);

      presets.forEach(p => {
        quickBox.append(h('button', {
          type: 'button',
          class: 'quick-amt-btn' + (Math.abs(p - total) < 0.01 ? ' active' : ''),
          text: p === total ? 'Exact (' + money(p) + ')' : money(p),
          onclick: (e) => {
            if (input) {
              input.value = p.toFixed(2);
              updatePayChange(input.value, total);
            }
            $$('.quick-amt-btn', quickBox).forEach(b => b.classList.remove('active'));
            e.currentTarget.classList.add('active');
          }
        }));
      });

      if (input) {
        input.oninput = () => {
          updatePayChange(input.value, total);
          const v = Number(String(input.value || '').trim());
          $$('.quick-amt-btn', quickBox).forEach(b => {
            const btnVal = parseFloat(b.textContent.replace(/[^0-9.]/g, '')) || 0;
            b.classList.toggle('active', Number.isFinite(v) && Math.abs(btnVal - v) < 0.01);
          });
        };
      }
    }

    const pm = $('#payModal');
    if (pm) pm.hidden = false;
    if (input) {
      input.focus();
      input.select();
    }
  }

  function updatePayChange(tenderedRaw, total) {
    const check = validateCashInputStr(tenderedRaw, total);
    const numVal = Number(String(tenderedRaw ?? '').trim());
    const change = (Number.isFinite(numVal) && numVal > total) ? (numVal - total) : 0;
    const changeEl = $('#payChangeAmount');
    if (changeEl) changeEl.textContent = money(change);
    const errEl = $('#payModalError');
    setSheetErr(errEl, check.ok ? '' : check.msg);
    const confirmBtn = $('#confirmCashPayBtn');
    if (confirmBtn) confirmBtn.disabled = !check.ok || state.submitting;
  }

  function closePayModal() {
    const pm = $('#payModal');
    if (pm) pm.hidden = true;
    setSheetErr($('#payModalError'), '');
  }

  function validateGcashRefInput(raw) {
    const val = String(raw ?? '').trim();
    if (!val) return { ok: false, val: '', msg: 'Please enter the 10-digit GCash Reference Number.' };
    if (!/^[0-9]{10}$/.test(val)) {
      return { ok: false, val, msg: 'GCash Reference Number must be exactly 10 numeric digits.' };
    }
    return { ok: true, val, msg: '' };
  }

  function syncGcashModalState() {
    const refInp = $('#gcashRefInput');
    const confirmBtn = $('#confirmGcashBtn');
    const errEl = $('#gcashModalError');
    const res = validateGcashRefInput(refInp ? refInp.value : '');
    if (refInp && refInp.value !== '' && !res.ok) {
      setSheetErr(errEl, res.msg);
    } else {
      setSheetErr(errEl, '');
    }
    if (confirmBtn) confirmBtn.disabled = !res.ok || state.submitting;
    return res;
  }

  function openGcashModal() {
    const calc = getCartCalculations();
    if (state.cart.size === 0 || state.submitting) return;
    if (!validateCartDiscount(calc)) return;
    const dueEl = $('#gcashDueAmount');
    if (dueEl) dueEl.textContent = money(calc.payable);
    const refInp = $('#gcashRefInput');
    if (refInp) {
      refInp.value = '';
      setSheetErr($('#gcashModalError'), '');
      const confirmBtn = $('#confirmGcashBtn');
      if (confirmBtn) confirmBtn.disabled = true;
      const gm = $('#gcashModal');
      if (gm) gm.hidden = false;
      refInp.focus();
    }
  }

  function closeGcashModal() {
    const gm = $('#gcashModal');
    if (gm) gm.hidden = true;
    setSheetErr($('#gcashModalError'), '');
  }

  async function checkout(method, amountPaid = null, extra = {}) {
    if (state.submitting || state.cart.size === 0) return;
    const calc = getCartCalculations();
    if (!validateCartDiscount(calc)) return;

    const items = Array.from(state.cart.values()).map(l => ({
      product_id: l.id,
      quantity: l.qty,
      size_oz: l.oz || null,
      size_label: l.sizeLabel || null,
      size_code: l.sizeCode || null
    }));
    const fingerprint = buildCheckoutFingerprint(method, items, amountPaid, calc, extra);

    if (!extra.idempotency_key && pendingCheckoutAttempt && pendingCheckoutAttempt.ambiguous && pendingCheckoutAttempt.fingerprint !== fingerprint) {
      const warnMsg = 'Previous checkout attempt failed ambiguously and may have already succeeded. Retry the original order, or Clear Order after checking the Barista Queue.';
      if ($('#gcashModal') && !$('#gcashModal').hidden) {
        setSheetErr($('#gcashModalError'), warnMsg);
      } else if ($('#payModal') && !$('#payModal').hidden) {
        setSheetErr($('#payModalError'), warnMsg);
      }
      toast(warnMsg, 'error', 5500);
      if (window.CafeFlow.queue && window.CafeFlow.queue.pollQueue) {
        window.CafeFlow.queue.pollQueue();
      }
      return;
    }

    let idempotencyKey = extra.idempotency_key || '';
    if (!idempotencyKey) {
      if (pendingCheckoutAttempt && pendingCheckoutAttempt.fingerprint === fingerprint) {
        idempotencyKey = pendingCheckoutAttempt.key;
      } else {
        idempotencyKey = 'cf_ord_' + Date.now().toString(36) + '_' + Math.random().toString(36).substring(2, 10);
        pendingCheckoutAttempt = { key: idempotencyKey, fingerprint, ambiguous: false };
      }
    }

    state.submitting = true;
    renderCart();
    const cashConfirmBtn = $('#confirmCashPayBtn');
    const gcashConfirmBtn = $('#confirmGcashBtn');
    const cashOrigText = cashConfirmBtn ? cashConfirmBtn.textContent : '';
    const gcashOrigText = gcashConfirmBtn ? gcashConfirmBtn.textContent : '';
    if (cashConfirmBtn) { cashConfirmBtn.disabled = true; cashConfirmBtn.textContent = 'Processing…'; }
    if (gcashConfirmBtn) { gcashConfirmBtn.disabled = true; gcashConfirmBtn.textContent = 'Processing…'; }

    try {
      const payload = {
        payment_method: method,
        items,
        amount_paid: amountPaid !== null ? Number(amountPaid) : undefined,
        discount_type: calc.discType,
        discount_id_no: calc.discType === 'senior_pwd' ? calc.seniorId : undefined,
        discount_rate: calc.discType === 'custom_percent' ? calc.discRate : undefined,
        idempotency_key: idempotencyKey,
        ...extra
      };

      const res = await api('checkout.php', payload);
      pendingCheckoutAttempt = null;
      state.cart.clear();
      resetDiscountControls();
      closePayModal();
      closeGcashModal();

      const subMsg = `#${res.transaction_id} · ${money(res.total)} · ${method}` +
        (res.change_due && parseFloat(res.change_due) > 0 ? ` · Change: ${money(res.change_due)}` : '');

      toast('Order Sent to Queue', 'success', 2600, subMsg);

      if (method === 'Cash' && window.CafeFlow.receipt && window.CafeFlow.receipt.viewReceipt) {
        window.CafeFlow.receipt.viewReceipt(res.transaction_id);
      }

      if (window.CafeFlow.queue && window.CafeFlow.queue.pollQueue) {
        window.CafeFlow.queue.pollQueue();
      }
      if (window.CafeFlow.menu && window.CafeFlow.menu.loadMenu) {
        window.CafeFlow.menu.loadMenu();
      }
    } catch (e) {
      if (pendingCheckoutAttempt && pendingCheckoutAttempt.key === idempotencyKey) {
        if (e && e.isAmbiguous) {
          pendingCheckoutAttempt.ambiguous = true;
          if (window.CafeFlow.queue && window.CafeFlow.queue.pollQueue) {
            window.CafeFlow.queue.pollQueue();
          }
        } else {
          pendingCheckoutAttempt = null;
        }
      }
      toast(e.message, 'error', 4500);
    } finally {
      state.submitting = false;
      if (cashConfirmBtn) { cashConfirmBtn.textContent = cashOrigText || 'Confirm Cash & Print Order'; }
      if (gcashConfirmBtn) { gcashConfirmBtn.textContent = gcashOrigText || 'Confirm GCash & Submit Order'; }
      if ($('#gcashModal') && !$('#gcashModal').hidden) {
        syncGcashModalState();
      } else if (gcashConfirmBtn) {
        gcashConfirmBtn.disabled = false;
      }
      if ($('#payModal') && !$('#payModal').hidden) {
        const payInp = $('#payTenderedInput');
        updatePayChange(payInp ? payInp.value : '', getCartCalculations().payable);
      } else if (cashConfirmBtn) {
        cashConfirmBtn.disabled = false;
      }
      renderCart();
    }
  }

  function initCartEvents() {
    const clearBtn = $('#clearCart');
    if (clearBtn) {
      clearBtn.addEventListener('click', () => {
        pendingCheckoutAttempt = null;
        state.cart.clear();
        resetDiscountControls();
        renderCart();
      });
    }

    const discSelect = $('#cartDiscountType');
    if (discSelect) {
      discSelect.addEventListener('change', () => {
        const val = discSelect.value;
        const sWrap = $('#seniorIdWrap') || $('#cartSeniorIdRow');
        const cWrap = $('#customPercentWrap') || $('#cartCustomRateRow');
        if (sWrap) sWrap.hidden = (val !== 'senior_pwd');
        if (cWrap) cWrap.hidden = (val !== 'custom_percent');
        renderCart();
      });
    }

    const rateInp = $('#cartDiscountRate');
    if (rateInp) rateInp.addEventListener('input', renderCart);
    const seniorInp = $('#cartSeniorIdNo');
    if (seniorInp) seniorInp.addEventListener('input', renderCart);

    // Payment triggers - Desktop & Mobile
    const payCashBtn = $('.pay.cash') || $('#payCashBtn');
    if (payCashBtn) payCashBtn.addEventListener('click', openPayModal);
    const payGcashBtn = $('.pay.gcash') || $('#payGcashBtn');
    if (payGcashBtn) payGcashBtn.addEventListener('click', openGcashModal);

    const mobGcashBtn = $('#mobPayGcashBtn');
    if (mobGcashBtn) mobGcashBtn.addEventListener('click', openGcashModal);
    const mobCashBtn = $('#mobPayCashBtn');
    if (mobCashBtn) mobCashBtn.addEventListener('click', openPayModal);

    const mobViewBtn = $('#mobOrderViewBtn');
    if (mobViewBtn) {
      mobViewBtn.addEventListener('click', () => {
        const cartEl = $('.cart');
        if (cartEl) cartEl.scrollIntoView({ behavior: 'smooth', block: 'start' });
      });
    }

    // Cash Modal
    const cancelPayBtn = $('#cancelPayBtn');
    if (cancelPayBtn) cancelPayBtn.addEventListener('click', closePayModal);
    const confirmCashBtn = $('#confirmCashPayBtn');
    const submitCashPayment = () => {
      const input = $('#payTenderedInput');
      const calc = getCartCalculations();
      const check = validateCashInputStr(input ? input.value : '', calc.payable);
      if (!check.ok) {
        setSheetErr($('#payModalError'), check.msg);
        input?.focus();
        return;
      }
      checkout('Cash', String(input.value).trim());
    };
    if (confirmCashBtn) confirmCashBtn.addEventListener('click', submitCashPayment);
    const payInput = $('#payTenderedInput');
    if (payInput) {
      payInput.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
          e.preventDefault();
          submitCashPayment();
        }
      });
    }

    // GCash Modal
    const cancelGcashBtn = $('#cancelGcashBtn');
    if (cancelGcashBtn) cancelGcashBtn.addEventListener('click', closeGcashModal);
    const gcashRefInp = $('#gcashRefInput');
    if (gcashRefInp) {
      gcashRefInp.addEventListener('input', () => {
        const cleaned = gcashRefInp.value.replace(/\D/g, '').slice(0, 10);
        if (gcashRefInp.value !== cleaned) gcashRefInp.value = cleaned;
        syncGcashModalState();
      });
      gcashRefInp.addEventListener('paste', (e) => {
        e.preventDefault();
        const text = (e.clipboardData || window.clipboardData)?.getData('text') || '';
        const cleaned = text.replace(/\D/g, '').slice(0, 10);
        gcashRefInp.value = cleaned;
        syncGcashModalState();
      });
      gcashRefInp.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
          e.preventDefault();
          const btn = $('#confirmGcashBtn');
          if (btn && !btn.disabled) btn.click();
        }
      });
    }
    const confirmGcashBtn = $('#confirmGcashBtn');
    if (confirmGcashBtn) {
      confirmGcashBtn.addEventListener('click', () => {
        const res = syncGcashModalState();
        if (!res.ok) {
          setSheetErr($('#gcashModalError'), res.msg);
          toast(res.msg, 'error', 3500);
          gcashRefInp?.focus();
          return;
        }
        const calc = getCartCalculations();
        checkout('GCash', calc.payable, { reference_number: res.val });
      });
    }
  }

  window.CafeFlow.cart = {
    addToCart,
    changeQty,
    renderCart,
    getCartCalculations,
    syncMobOrderBar,
    openPayModal,
    closePayModal,
    openGcashModal,
    closeGcashModal,
    checkout,
    initCartEvents
  };
})();
