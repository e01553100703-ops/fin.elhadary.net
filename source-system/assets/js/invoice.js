// Invoice / items helper (used by sale_create.php and purchase_create.php)
(function () {
    'use strict';
    
    document.addEventListener('DOMContentLoaded', function () {
        const itemsBody = document.getElementById('itemsBody');
        if (!itemsBody) return;
        if (window.console && console.debug) {
            console.debug('[invoice.js] Existing table rows on load', itemsBody.children.length);
        }

        const productsData = window.invoiceProducts || [];
        const existingItemsData = window.existingInvoiceItems || [];
        if (window.console && console.debug) {
            console.debug('[invoice.js] Loaded products', productsData.length, 'items', productsData);
            console.debug('[invoice.js] Existing items payload', existingItemsData.length, existingItemsData);
        }

        const amountPaidInput = document.getElementById('amountPaid') || document.getElementById('saleAmountPaid');
        const paymentStatusSelect = document.getElementById('paymentStatus');
        const warehouseSelect = document.getElementById('warehouseId');
        const addItemBtn = document.getElementById('addItemBtn');
        const quickSearchInput = document.getElementById('productQuickSearch');
        const quickAddBtn = document.getElementById('addProductBtn');
        let productSuggestionBox = null;
        let productSuggestionItems = [];
        let productSuggestionIndex = -1;
        const invoiceContext = window.invoiceContext || 'sale';
        const isPurchaseContext = invoiceContext === 'purchase';

        function formatCurrency(value) {
            return (parseFloat(value) || 0).toFixed(2);
        }

        function toNumber(value) {
            if (value === undefined || value === null || value === '') {
                return NaN;
            }
            const parsed = parseFloat(value);
            return Number.isNaN(parsed) ? NaN : parsed;
        }

        function normalizeText(value) {
            return String(value || '').trim().toLowerCase();
        }

        function findProductByQuery(query) {
            const q = normalizeText(query);
            if (!q) return null;
            const list = getQuickSearchProducts().slice();
            const numeric = q.replace(/\s+/g, '');
            const byId = list.find(p => String(p.id) === numeric);
            if (byId) return byId;
            const bySku = list.find(p => normalizeText(p.sku) === q);
            if (bySku) return bySku;
            const byName = list.find(p => normalizeText(p.name) === q);
            if (byName) return byName;
            return list.find(p => normalizeText(p.name).includes(q) || normalizeText(p.sku).includes(q)) || null;
        }

        function resolveUnitPrice(item) {
            const fromUnitPrice = toNumber(item.unit_price);
            if (!Number.isNaN(fromUnitPrice)) {
                return fromUnitPrice;
            }
            const fromUnitCost = toNumber(item.unit_cost);
            if (!Number.isNaN(fromUnitCost)) {
                return fromUnitCost;
            }
            return NaN;
        }

        function resolveQuantity(item) {
            const parsed = toNumber(item.quantity);
            if (!Number.isNaN(parsed) && parsed > 0) {
                return parsed;
            }
            return 1;
        }

        function resolveLineTotal(item, quantity, unitPrice) {
            const fromLineTotal = toNumber(item.line_total);
            if (!Number.isNaN(fromLineTotal)) {
                return fromLineTotal;
            }
            return quantity * unitPrice;
        }

        function recalcTotals() {
            let total = 0;
            itemsBody.querySelectorAll('tr').forEach(row => {
                const lineField = row.querySelector('.line-total');
                total += parseFloat(lineField.value || 0);
            });

            const paid = parseFloat(amountPaidInput ? amountPaidInput.value : 0) || 0;
            const due = Math.max(0, total - paid);

            const totalAmountEl = document.getElementById('totalAmount');
            const paidAmountEl = document.getElementById('paidAmount') || document.getElementById('totalPaid');
            const dueAmountEl = document.getElementById('dueAmount');

            if (totalAmountEl) totalAmountEl.textContent = formatCurrency(total);
            if (paidAmountEl) paidAmountEl.textContent = formatCurrency(paid);
            if (dueAmountEl) dueAmountEl.textContent = formatCurrency(due);

            if (paymentStatusSelect) {
                if (paid <= 0) paymentStatusSelect.value = 'pending';
                else if (paid < total) paymentStatusSelect.value = 'partial';
                else paymentStatusSelect.value = 'paid';
            }
        }

        function getFilteredProducts() {
            if (!warehouseSelect || window.invoiceAllowAllProducts) return productsData; // sales page or explicit override
            const selectedWarehouse = parseInt(warehouseSelect.value || '0', 10);
            return selectedWarehouse > 0 ? productsData.filter(p => p.warehouse_id === selectedWarehouse) : [];
        }

        function getQuickSearchProducts() {
            if (!warehouseSelect || window.invoiceAllowAllProducts) return productsData;
            const selectedWarehouse = parseInt(warehouseSelect.value || '0', 10);
            if (selectedWarehouse <= 0) return productsData;
            return productsData.filter(p => p.warehouse_id === selectedWarehouse);
        }

        function createProductOptions(selectedId, itemData) {
            const selectedNumeric = typeof selectedId === 'string' ? parseInt(selectedId, 10) : selectedId || 0;
            const options = ['<option value="">اختر المنتج</option>'];
            let list = getFilteredProducts().slice();
            if (selectedNumeric) {
                const selectedProduct = productsData.find(p => p.id === selectedNumeric);
                if (selectedProduct && !list.some(p => p.id === selectedNumeric)) {
                    list.push(selectedProduct);
                } else if (!selectedProduct && itemData) {
                    list.push({
                        id: selectedNumeric,
                        name: itemData.product_name || `منتج #${selectedNumeric}`,
                        sku: itemData.product_sku || '',
                        warehouse_id: itemData.warehouse_id || 0,
                        unit_price: (() => {
                            const fromUnitPrice = toNumber(itemData.unit_price);
                            if (!Number.isNaN(fromUnitPrice)) {
                                return fromUnitPrice;
                            }
                            const fromUnitCost = toNumber(itemData.unit_cost);
                            return !Number.isNaN(fromUnitCost) ? fromUnitCost : 0;
                        })(),
                        category_name: itemData.category_name || ''
                    });
                }
            }
            list.forEach(p => {
                const sku = p.sku ? ` (${p.sku})` : '';
                const selected = selectedNumeric && selectedNumeric === p.id ? 'selected' : '';
                const cat = p.category_name || '';
                options.push(`<option value="${p.id}" data-price="${p.unit_price || 0}" data-name="${p.name}" data-category="${cat}" ${selected}>${p.name}${sku}</option>`);
            });
            return options.join('');
        }

        function refreshAllProductSelectors() {
            const productSelects = itemsBody.querySelectorAll('.item-product');
            productSelects.forEach(select => {
                const currentVal = select.value;
                select.innerHTML = createProductOptions(currentVal);
                // Try to re-select the previous value if it still exists in the new list
                select.value = currentVal;
            });
        }

        function addRow(item = {}) {
            const tr = document.createElement('tr');
            const quantity = resolveQuantity(item);
            let resolvedUnitPrice = resolveUnitPrice(item);
            const hasStoredPrice = !Number.isNaN(resolvedUnitPrice);
            if (!hasStoredPrice) {
                resolvedUnitPrice = 0;
            }
            const lineTotal = resolveLineTotal(item, quantity, resolvedUnitPrice);
            const initialSerials = Array.isArray(item.serials) ? item.serials.filter(Boolean) : [];
            const serialBadge = initialSerials.length ? initialSerials.length : '';

            const productCell = isPurchaseContext ? `
                <div class="item-product-cell">
                    <select class="item-product" name="product_id[]" required>
                        ${createProductOptions(item.product_id, item)}
                    </select>
                    <button type="button" class="serial-btn" title="إدخال السيريلات">سيريال</button>
                    <span class="serial-count-badge"${initialSerials.length ? '' : ' hidden'}>${serialBadge}</span>
                    <input type="hidden" class="item-serials" name="serial_payload[]" value="[]">
                </div>
            ` : `
                <select class="item-product" name="product_id[]" required>
                    ${createProductOptions(item.product_id, item)}
                </select>
            `;

            tr.innerHTML = `
                <td>
                    ${productCell}
                </td>
                <td><input type="text" class="item-category" value="${item.category_name || '—'}" disabled></td>
                <td><input type="number" class="item-quantity" name="quantity[]" value="${quantity}" step="0.01" min="0.01" required></td>
                <td><input type="number" class="item-price" name="unit_cost[]" value="${formatCurrency(resolvedUnitPrice)}" step="0.0001" min="0" required></td>
                <td><input type="number" class="line-total" name="line_total[]" value="${formatCurrency(lineTotal)}" step="0.01" min="0"></td>
                <td><button type="button" class="action-btn action-delete remove-row">حذف</button></td>
            `;
            itemsBody.appendChild(tr);

            const selectEl = tr.querySelector('.item-product');
            if (selectEl) {
                if (item.product_id) {
                    selectEl.value = String(item.product_id);
                }
                const selectedOption = selectEl.options[selectEl.selectedIndex];
                if (selectedOption) {
                    const storedPrice = resolveUnitPrice(item);
                    const category = selectedOption.dataset.category || item.category_name || '—';
                    const optionPrice = toNumber(selectedOption.dataset.price);
                    const price = !Number.isNaN(storedPrice)
                        ? storedPrice
                        : (!Number.isNaN(optionPrice) ? optionPrice : 0);
                    const catEl = tr.querySelector('.item-category');
                    if (catEl) catEl.value = category;
                    const priceEl = tr.querySelector('.item-price');
                    if (priceEl) priceEl.value = formatCurrency(price);
                    updateRowTotalFromPrice(tr);
                }
            }
            if (isPurchaseContext) {
                const serialHidden = tr.querySelector('.item-serials');
                if (serialHidden) {
                    try {
                        serialHidden.value = JSON.stringify(initialSerials);
                    } catch (err) {
                        serialHidden.value = '[]';
                    }
                }
            }
            // Attach hidden barcode field if provided
            if (item.barcode_code) {
                const hidden = document.createElement('input');
                hidden.type = 'hidden';
                hidden.name = 'item_barcode[]';
                hidden.value = item.barcode_code;
                tr.appendChild(hidden);
            } else {
                const hidden = document.createElement('input');
                hidden.type = 'hidden';
                hidden.name = 'item_barcode[]';
                hidden.value = '';
                tr.appendChild(hidden);
            }
        }

        function addOrIncrementProduct(product) {
            if (!product) return;
            if (warehouseSelect) {
                const currentWh = parseInt(warehouseSelect.value || '0', 10);
                const prodWh = parseInt(product.warehouse_id || 0, 10);
                if (currentWh && prodWh && currentWh !== prodWh) {
                    alert('المنتج غير مرتبط بالمخزن المحدد.');
                    return;
                }
                if (!currentWh && prodWh) {
                    warehouseSelect.value = String(prodWh);
                    warehouseSelect.dispatchEvent(new Event('change'));
                }
                if (isPurchaseContext && !warehouseSelect.value) {
                    alert('يرجى اختيار المخزن المستلم أولاً قبل إضافة بنود.');
                    return;
                }
            }
            const rows = itemsBody.querySelectorAll('tr');
            for (const row of rows) {
                const select = row.querySelector('select.item-product');
                if (select && parseInt(select.value || '0', 10) === product.id) {
                    const qtyEl = row.querySelector('.item-quantity');
                    qtyEl.value = (parseFloat(qtyEl.value || '0') + 1).toFixed(2);
                    qtyEl.dispatchEvent(new Event('input', { bubbles: true }));
                    return;
                }
            }
            addRow({ product_id: product.id, quantity: 1, unit_cost: product.unit_price || 0, category_name: product.category_name || '' });
            recalcTotals();
        }

        function handleQuickAdd() {
            if (!quickSearchInput) return;
            const query = quickSearchInput.value;
            if (!query || !query.trim()) return;
            const product = findProductByQuery(query);
            if (!product) {
                alert('لم يتم العثور على المنتج.');
                return;
            }
            clearProductSuggestions();
            addOrIncrementProduct(product);
            quickSearchInput.value = '';
            quickSearchInput.focus();
        }

        function ensureProductSuggestionBox() {
            if (!quickSearchInput) return null;
            if (productSuggestionBox) return productSuggestionBox;
            productSuggestionBox = document.getElementById('productSuggestions');
            if (productSuggestionBox) return productSuggestionBox;
            const parent = quickSearchInput.parentElement;
            if (!parent) return null;
            productSuggestionBox = document.createElement('div');
            productSuggestionBox.id = 'productSuggestions';
            productSuggestionBox.className = 'autocomplete-suggestions';
            parent.appendChild(productSuggestionBox);
            return productSuggestionBox;
        }

        function clearProductSuggestions() {
            if (!productSuggestionBox) return;
            productSuggestionItems = [];
            productSuggestionIndex = -1;
            productSuggestionBox.innerHTML = '';
            productSuggestionBox.classList.remove('is-visible');
        }

        function renderProductSuggestions(list) {
            const box = ensureProductSuggestionBox();
            if (!box) return;
            productSuggestionItems = list;
            productSuggestionIndex = -1;
            box.innerHTML = '';
            if (!list.length) {
                const empty = document.createElement('div');
                empty.className = 'autocomplete-item is-empty';
                empty.textContent = 'لا توجد نتائج مطابقة';
                box.appendChild(empty);
                box.classList.add('is-visible');
                return;
            }
            list.forEach((product, idx) => {
                const div = document.createElement('div');
                div.className = 'autocomplete-item';
                div.setAttribute('data-index', String(idx));
                const sku = product.sku ? ` — ${product.sku}` : '';
                div.innerHTML = `<span class="autocomplete-name">${product.name}</span><span class="autocomplete-meta">${sku}</span>`;
                div.addEventListener('mousedown', function (event) {
                    event.preventDefault();
                    quickSearchInput.value = product.name;
                    clearProductSuggestions();
                    quickSearchInput.focus();
                });
                box.appendChild(div);
            });
            box.classList.add('is-visible');
        }

        function getProductSuggestions(query) {
            const q = normalizeText(query);
            if (!q) return [];
            return getQuickSearchProducts()
                .filter(p => normalizeText(p.name).includes(q) || normalizeText(p.sku).includes(q))
                .slice(0, 8);
        }

        itemsBody.addEventListener('change', function(e) {
            if (e.target.classList.contains('item-product')) {
                const row = e.target.closest('tr');
                const selectedOption = e.target.options[e.target.selectedIndex];
                const price = selectedOption.dataset.price || 0;
                const category = selectedOption.dataset.category || '—';
                row.querySelector('.item-price').value = formatCurrency(price);
                const catEl = row.querySelector('.item-category');
                if (catEl) catEl.value = category;
                if (isPurchaseContext) {
                    const serialHidden = row.querySelector('.item-serials');
                    const badge = row.querySelector('.serial-count-badge');
                    if (serialHidden) {
                        serialHidden.value = '[]';
                    }
                    if (badge) {
                        badge.hidden = true;
                    }
                }
                updateRowTotalFromPrice(row);
            }
        });

        itemsBody.addEventListener('input', function(e) {
            if (e.target.classList.contains('item-quantity') || e.target.classList.contains('item-price')) {
                updateRowTotalFromPrice(e.target.closest('tr'));
            } else if (e.target.classList.contains('line-total')) {
                const row = e.target.closest('tr');
                const qty = parseFloat(row.querySelector('.item-quantity').value) || 1;
                const total = parseFloat(row.querySelector('.line-total').value) || 0;
                const newPrice = qty > 0 ? total / qty : 0;
                row.querySelector('.item-price').value = formatCurrency(newPrice);
                recalcTotals();
            }
        });

        itemsBody.addEventListener('click', function(e) {
            const target = e.target;
            if (target.classList.contains('remove-row')) {
                target.closest('tr').remove();
                recalcTotals();
            } else if (isPurchaseContext && target.classList.contains('serial-btn')) {
                e.preventDefault();
                const row = target.closest('tr');
                openSerialModal(row);
            }
        });

        function updateRowTotalFromPrice(row) {
            if (!row) return;
            const qty = parseFloat(row.querySelector('.item-quantity').value) || 0;
            const price = parseFloat(row.querySelector('.item-price').value) || 0;
            row.querySelector('.line-total').value = formatCurrency(qty * price);
            recalcTotals();
        }

        if (addItemBtn) {
            addItemBtn.addEventListener('click', () => {
                if (isPurchaseContext && warehouseSelect && !warehouseSelect.value) {
                    alert('يرجى اختيار المخزن المستلم أولاً قبل إضافة بنود.');
                    return;
                }
                addRow();
            });
        }

        if (quickAddBtn) {
            quickAddBtn.addEventListener('click', handleQuickAdd);
        }

        if (quickSearchInput) {
            ensureProductSuggestionBox();
            quickSearchInput.addEventListener('input', () => {
                const q = quickSearchInput.value.trim();
                if (!q) {
                    clearProductSuggestions();
                    return;
                }
                renderProductSuggestions(getProductSuggestions(q));
            });
            quickSearchInput.addEventListener('focus', () => {
                const q = quickSearchInput.value.trim();
                if (q) {
                    renderProductSuggestions(getProductSuggestions(q));
                }
            });
            quickSearchInput.addEventListener('keydown', (e) => {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    handleQuickAdd();
                } else if (e.key === 'Escape') {
                    clearProductSuggestions();
                }
            });
            document.addEventListener('click', (event) => {
                if (!productSuggestionBox) return;
                if (productSuggestionBox.contains(event.target) || event.target === quickSearchInput) {
                    return;
                }
                clearProductSuggestions();
            });
        }

        if (amountPaidInput) {
            amountPaidInput.addEventListener('input', recalcTotals);
        }

        if (warehouseSelect) {
            warehouseSelect.addEventListener('change', function() {
                refreshAllProductSelectors();
            });
        }

        // --- Barcode/Scanner support (optional) ---
        (function(){
            const toggleBtn = document.getElementById('toggleScanBtn');
            if (!toggleBtn) return;

            function findProductByScan(code){
                if (!code) return null;
                let txt = String(code).trim().replace(/\s+/g,'');
                let list = productsData;
                let m = txt.match(/^PRD:(\d+)$/i); if (m){
                    const id = parseInt(m[1],10); return list.find(p=>p.id===id)||null;
                }
                m = txt.match(/^SKU:(.+)$/i); if (m){
                    const sku = m[1].trim().toLowerCase(); return list.find(p => (p.sku||'').toLowerCase()===sku) || null;
                }
                if (/^\d+$/.test(txt)){
                    const id = parseInt(txt,10); const byId = list.find(p=>p.id===id); if (byId) return byId;
                    if (txt.length===13){ const c12 = txt.slice(0,12); const p12 = list.find(p => (p.sku||'').replace(/\D/g,'')===c12); if (p12) return p12; }
                    else if (txt.length===8){ const c7 = txt.slice(0,7); const p7 = list.find(p => (p.sku||'').replace(/\D/g,'')===c7); if (p7) return p7; }
                    const noLead = txt.replace(/^0+/, ''); const pz = list.find(p => String(p.sku||'').replace(/^0+/, '')===noLead); if (pz) return pz;
                }
                const lower = txt.toLowerCase(); return list.find(p => (p.sku||'').toLowerCase()===lower) || null;
            }

            let active=false, hidden=null, idleTimer=null, focusInterval=null, docKeydown=null;
            function isEditing(el){ if (!el) return false; const t=el.tagName; return t==='INPUT'||t==='TEXTAREA'||t==='SELECT'||el.isContentEditable; }
            async function finalizeHidden(){
                if (!hidden) return;
                const val = hidden.value.trim();
                if (!val) return;
                hidden.value = '';
                let prod = findProductByScan(val);
                if (prod) {
                    addOrIncrementProduct(prod);
                } else {
                    try {
                        const base = (window.APP_BASE_URL || '');
                        const r = await fetch(base + '/barcode_lookup.php?code=' + encodeURIComponent(val), { credentials: 'same-origin' });
                        if (r.ok) {
                            const j = await r.json();
                            if (j && j.ok && j.product) {
                                const p = j.product;
                                // Inject into UI with barcode code captured
                                addRow({ product_id: p.id, quantity: 1, unit_cost: p.unit_price || 0, category_name: p.category_name || '', barcode_code: val });
                                recalcTotals();
                            }
                        }
                    } catch (e) {
                        // ignore fetch errors
                    }
                }
                try { hidden.focus(); } catch (e) {}
            }
            function onHiddenKeydown(e){ if (e.key==='Enter' || e.key==='Tab'){ e.preventDefault(); finalizeHidden(); try{ hidden&&hidden.focus(); }catch(err){} } }
            function onHiddenInput(){ if (idleTimer) clearTimeout(idleTimer); idleTimer=setTimeout(finalizeHidden,150); }
            function onHiddenBlur(){ setTimeout(function(){ try{ hidden&&hidden.focus(); }catch(e){} }, 0); }

            function startScan(){ if (active) return; active=true; toggleBtn.textContent='إيقاف القراءة'; toggleBtn.classList.add('primary-btn');
                hidden=document.createElement('input'); hidden.type='text'; hidden.id='hiddenScan'; hidden.autocomplete='off'; hidden.autocapitalize='off'; hidden.spellcheck=false; hidden.setAttribute('aria-hidden','true');
                hidden.style.position='fixed'; hidden.style.opacity='0'; hidden.style.pointerEvents='none'; hidden.style.width='1px'; hidden.style.height='1px'; hidden.style.left='-10000px'; hidden.style.top='-10000px'; document.body.appendChild(hidden);
                hidden.addEventListener('keydown', onHiddenKeydown); hidden.addEventListener('input', onHiddenInput); hidden.addEventListener('blur', onHiddenBlur);
                docKeydown=function(e){ const a=document.activeElement; if (!isEditing(a) && e.key==='Tab'){ e.preventDefault(); finalizeHidden(); try{ hidden.focus(); }catch(err){} } };
                document.addEventListener('keydown', docKeydown, true);
                focusInterval=setInterval(function(){ const a=document.activeElement; if (!isEditing(a)) { try{ hidden.focus(); }catch(e){} } }, 200);
                try{ hidden.focus(); }catch(e){}
            }
            function stopScan(){ if (!active) return; active=false; toggleBtn.textContent='بدء قراءة الباركود'; toggleBtn.classList.remove('primary-btn');
                if (idleTimer){ clearTimeout(idleTimer); idleTimer=null; } if (focusInterval){ clearInterval(focusInterval); focusInterval=null; } if (docKeydown){ document.removeEventListener('keydown', docKeydown, true); docKeydown=null; }
                if (hidden){ hidden.removeEventListener('keydown', onHiddenKeydown); hidden.removeEventListener('input', onHiddenInput); hidden.removeEventListener('blur', onHiddenBlur); if (hidden.parentNode) hidden.parentNode.removeChild(hidden); hidden=null; }
            }
            toggleBtn.addEventListener('click', function(){ if (active) stopScan(); else startScan(); });
        })();

        // Serial modal handling (purchase context only)
        let serialModal, serialTextarea, serialModalTitle, serialModalNote, serialModalSave, serialModalCancel, serialModalRow;
        function ensureSerialModal() {
            if (!isPurchaseContext) return null;
            if (serialModal) return serialModal;
            const backdrop = document.createElement('div');
            backdrop.className = 'serial-modal-backdrop';
            backdrop.innerHTML = `
                <div class="serial-modal">
                    <h3 id="serialModalTitle">إدخال السيريلات</h3>
                    <p id="serialModalNote" class="helper-text"></p>
                    <textarea id="serialTextarea" placeholder="أدخل كل سيريل أو باركود في سطر مستقل"></textarea>
                    <div class="serial-modal-footer">
                        <button type="button" class="secondary-btn" id="serialModalCancel">إلغاء</button>
                        <button type="button" class="primary-btn" id="serialModalSave">حفظ</button>
                    </div>
                </div>
            `;
            document.body.appendChild(backdrop);
            serialModal = backdrop;
            serialTextarea = backdrop.querySelector('#serialTextarea');
            serialModalTitle = backdrop.querySelector('#serialModalTitle');
            serialModalNote = backdrop.querySelector('#serialModalNote');
            serialModalSave = backdrop.querySelector('#serialModalSave');
            serialModalCancel = backdrop.querySelector('#serialModalCancel');

            function closeModal() {
                serialModal.classList.remove('is-visible');
                serialModalRow = null;
                if (serialTextarea) serialTextarea.value = '';
            }

            serialModalCancel.addEventListener('click', closeModal);
            backdrop.addEventListener('click', function(event) {
                if (event.target === backdrop) {
                    closeModal();
                }
            });
            serialModalSave.addEventListener('click', function() {
                if (!serialModalRow) {
                    closeModal();
                    return;
                }
                const qtyInput = serialModalRow.querySelector('.item-quantity');
                const quantityValue = parseFloat(qtyInput ? qtyInput.value : '0') || 0;
                const raw = serialTextarea.value.split(/\r?\n/).map(v => v.trim()).filter(Boolean);
                const uniqueSerials = Array.from(new Set(raw));
                if (quantityValue > 0 && uniqueSerials.length > quantityValue) {
                    if (!confirm('عدد السيريلات أكبر من الكمية. هل تريد المتابعة؟')) {
                        return;
                    }
                }
                const hidden = serialModalRow.querySelector('.item-serials');
                if (hidden) {
                    hidden.value = JSON.stringify(uniqueSerials);
                }
                const badge = serialModalRow.querySelector('.serial-count-badge');
                if (badge) {
                    if (uniqueSerials.length) {
                        badge.textContent = uniqueSerials.length;
                        badge.hidden = false;
                    } else {
                        badge.hidden = true;
                    }
                }
                closeModal();
            });

            return serialModal;
        }

        function openSerialModal(row) {
            ensureSerialModal();
            serialModalRow = row;
            const select = row.querySelector('.item-product');
            const productName = select ? select.options[select.selectedIndex].textContent.trim() : 'المورد';
            const qtyInput = row.querySelector('.item-quantity');
            const quantityValue = parseFloat(qtyInput ? qtyInput.value : '0') || 0;
            const hidden = row.querySelector('.item-serials');
            let existingSerials = [];
            if (hidden && hidden.value) {
                try {
                    const parsed = JSON.parse(hidden.value);
                    if (Array.isArray(parsed)) existingSerials = parsed;
                } catch (err) {
                    existingSerials = [];
                }
            }
            if (serialModalTitle) {
                serialModalTitle.textContent = 'سيريالات المنتج: ' + productName;
            }
            if (serialModalNote) {
                serialModalNote.textContent = quantityValue > 0 ? ('الكمية الحالية: ' + quantityValue + '. يمكن إدخال سيريال لكل قطعة (سطر لكل سيريال).') : 'أدخل السيريال أو الباركود لكل قطعة في سطر مستقل.';
            }
            if (serialTextarea) {
                serialTextarea.value = existingSerials.join('\n');
                serialTextarea.focus();
                serialTextarea.setSelectionRange(serialTextarea.value.length, serialTextarea.value.length);
            }
            if (serialModal) {
                serialModal.classList.add('is-visible');
            }
        }

        // Initial load
        if (itemsBody.children.length === 0) {
            if (existingItemsData.length > 0) {
                existingItemsData.forEach(item => addRow(item));
            } else if (productsData.length > 0) {
                addRow();
            }
        } else {
            itemsBody.querySelectorAll('tr').forEach(row => updateRowTotalFromPrice(row));
        }
        recalcTotals();
    });
})();




