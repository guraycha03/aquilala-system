(function () {
  'use strict';
  var QUOTATION_CONFIG = JSON.parse((document.getElementById('quotationConfig') || {}).textContent || '{}');
  // --- Searchable Crop Selector ---
  const allCropTypes = JSON.parse((document.getElementById('allCropTypesData') || {}).textContent || '[]');
  const cropSeasons = JSON.parse((document.getElementById('cropSeasons') || {}).textContent || '{}');
  const preselectedProduct = JSON.parse((document.getElementById('preselectedProductData') || {}).textContent || 'null');
  const initialSelectedProductOptions = JSON.parse((document.getElementById('selectedProductOptionsData') || {}).textContent || '[]');
  const oldProductSelections = JSON.parse((document.getElementById('oldProductSelections') || {}).textContent || '{}');
  const varietyOptionsByCrop = JSON.parse((document.getElementById('varietyOptionsByCropData') || {}).textContent || '{}');
  const productFirstMode = !!preselectedProduct;
  let selectedProductContexts = initialSelectedProductOptions;

  function idSetFromOldInput(value) {
    try {
      const ids = typeof value === 'string' ? JSON.parse(value || '[]') : value;
      return new Set(Array.isArray(ids)
        ? ids.map(Number).filter(id => Number.isSafeInteger(id) && id > 0)
        : []);
    } catch (error) {
      return new Set();
    }
  }

  function syncSeasonCards() {
    document.querySelectorAll('.season-card').forEach(function (card) {
      const radio = card.querySelector('input[name="season"]');
      card.classList.toggle('is-selected', !!radio && radio.checked);
    });
  }

  function applySeasonForCrop(cropName) {
    const wetRadio = document.querySelector('input[name="season"][value="wet"]');
    const dryRadio = document.querySelector('input[name="season"][value="dry"]');
    if (!wetRadio || !dryRadio) return;

    let allowed = Object.prototype.hasOwnProperty.call(cropSeasons, cropName)
      ? cropSeasons[cropName]
      : ['wet', 'dry'];

    if (productFirstMode && selectedProductContexts.length) {
      const productSeasons = [...new Set(selectedProductContexts.flatMap(product =>
        product.seasons_by_crop && product.seasons_by_crop[cropName]
          ? product.seasons_by_crop[cropName]
          : []
      ))];
      allowed = allowed.filter(season => productSeasons.includes(season));
    }

    wetRadio.disabled = !allowed.includes('wet');
    dryRadio.disabled = !allowed.includes('dry');

    if (allowed.length === 0) {
      wetRadio.checked = false;
      dryRadio.checked = false;
    } else if (allowed.length === 1) {
      if (allowed[0] === 'wet') {
        wetRadio.checked = true;
      } else {
        dryRadio.checked = true;
      }
    } else {
      if (wetRadio.checked && wetRadio.disabled) {
        dryRadio.checked = true;
      }
      if (dryRadio.checked && dryRadio.disabled) {
        wetRadio.checked = true;
      }
      if (!wetRadio.checked && !dryRadio.checked) {
        if (wetRadio.disabled === false && dryRadio.disabled === false) {
          wetRadio.checked = true;
        }
      }
    }

    syncSeasonCards();

    // Dim and block the season(s) this crop is not grown in.
    document.querySelectorAll('.season-card').forEach(function (card) {
      const radio = card.querySelector('input[name="season"]');
      if (!radio) return;
      card.classList.toggle('is-disabled', radio.disabled);
      card.style.opacity = radio.disabled ? '0.45' : '1';
      card.style.pointerEvents = radio.disabled ? 'none' : 'auto';
    });

    refreshWeatherRiskOptions();
  }

  function refreshWeatherRiskOptions() {
  const weatherSelect = document.querySelector('.q-select[data-field="weather_context"]');
  if (!weatherSelect) return;
  const hidden = weatherSelect.querySelector('input[type="hidden"]');
  const btn = weatherSelect.querySelector('.q-select-btn .qsel-title');
  const seasonInput = document.querySelector('input[name="season"]:checked');
  const season = seasonInput ? seasonInput.value : 'wet';
  const items = Array.from(weatherSelect.querySelectorAll('.q-select-item'));
  let selectedAllowed = false;
  items.forEach(function (item) {
    const seasons = (item.dataset.seasons || 'wet,dry').split(',').map(s => s.trim());
    const allowed = seasons.indexOf(season) !== -1;
    item.style.display = allowed ? '' : 'none';
    if (allowed && hidden && hidden.value === item.dataset.value) selectedAllowed = true;
  });
  if (!selectedAllowed && hidden) {
    hidden.value = 'normal';
    const normalItem = items.find(i => i.dataset.value === 'normal');
    if (normalItem && btn) {
      const title = normalItem.querySelector('.qsel-t');
      if (title) btn.textContent = title.textContent.trim();
    }
    items.forEach(i => i.classList.remove('is-active'));
    if (normalItem) normalItem.classList.add('is-active');
  }
}

const cropSearchInput = document.getElementById('crop-search');
  const cropHiddenInput = document.getElementById('crop_type');
  const cropDropdown = document.getElementById('crop-dropdown');
  let cropItems = Array.from(cropDropdown.querySelectorAll('.crop-dropdown-item'));

  function renderCropOptions(crops) {
    const currentCrop = cropHiddenInput.value;
    cropDropdown.textContent = '';
    crops.forEach(crop => {
      const item = document.createElement('div');
      item.className = 'crop-dropdown-item';
      item.dataset.value = crop;
      item.textContent = crop;
      cropDropdown.appendChild(item);
    });
    cropItems = Array.from(cropDropdown.querySelectorAll('.crop-dropdown-item'));

    if (currentCrop && !crops.includes(currentCrop)) {
      cropHiddenInput.value = '';
      cropSearchInput.value = '';
      document.querySelectorAll('input[name="season"]').forEach(radio => {
        radio.checked = false;
      });
      syncSeasonCards();
    }

    cropItems.forEach(item => {
      item.classList.toggle('active', item.dataset.value === cropHiddenInput.value);
    });
  }

  function filterCrops(query) {
    const q = query.toLowerCase();
    let anyVisible = false;
    cropItems.forEach(item => {
      const match = item.dataset.value.toLowerCase().includes(q);
      item.style.display = match ? '' : 'none';
      if (match) anyVisible = true;
    });
    // Product-first requests must stay within the product's crop tags; no
    // free-text crop can be introduced that the server would reject.
    if (!anyVisible && q && (!productFirstMode || selectedProductContexts.length === 0)) {
      let customItem = cropDropdown.querySelector('.crop-custom-option');
      if (!customItem) {
        customItem = document.createElement('div');
        customItem.className = 'crop-dropdown-item crop-custom-option';
        cropDropdown.appendChild(customItem);
      }
      customItem.textContent = 'Use "' + query + '" as crop type';
      customItem.dataset.value = query;
      customItem.style.display = '';
      customItem.onclick = function () {
        selectCrop(query);
      };
    } else {
      const customItem = cropDropdown.querySelector('.crop-custom-option');
      if (customItem) customItem.remove();
    }
  }

  function selectCrop(value) {
    cropHiddenInput.value = value;
    cropSearchInput.value = value;
    cropDropdown.classList.remove('open');
    cropItems.forEach(item => {
      item.classList.toggle('active', item.dataset.value === value);
    });
    applySeasonForCrop(value);
    if (typeof fillQuotationVarieties === 'function') fillQuotationVarieties(value, '', '');
    cropHiddenInput.dispatchEvent(new Event('change'));
  }

  cropSearchInput.addEventListener('focus', function () {
    cropDropdown.classList.add('open');
    filterCrops(cropSearchInput.value);
  });

  cropSearchInput.addEventListener('input', function () {
    cropDropdown.classList.add('open');
    filterCrops(cropSearchInput.value);
    cropHiddenInput.value = '';
  });

  cropDropdown.addEventListener('click', function (e) {
    const item = e.target.closest('.crop-dropdown-item');
    if (item) selectCrop(item.dataset.value);
  });

  document.addEventListener('click', function (e) {
    if (!e.target.closest('.crop-selector-wrap')) {
      cropDropdown.classList.remove('open');
    }
  });

  // --- Variety (shared crop library, consistent with My Crops/harvests) ---
  const cropVarietiesMap = JSON.parse(document.getElementById('cropVarietiesData').textContent || '{}');
  const qVariety = document.getElementById('qVariety');
  const qVarietyKey = document.getElementById('qVarietyKey');
  const Q_GENERAL = QUOTATION_CONFIG.generalVariety;
  const Q_GENERAL_KEY = QUOTATION_CONFIG.generalVarietyKey;
  function varietyOptionsForProducts(cropName) {
    const options = varietyOptionsByCrop[cropName] || [];
    if (!productFirstMode || selectedProductContexts.length === 0) {
      return { options, restricted: false };
    }

    const restrictions = selectedProductContexts
      .filter(product => product.variety_restricted_by_crop
        && product.variety_restricted_by_crop[cropName])
      .map(product => product.varieties_by_crop[cropName] || []);
    if (restrictions.length === 0) {
      return { options, restricted: false };
    }

    const allowedKeys = restrictions.reduce((allowed, keys) =>
      allowed.filter(key => keys.includes(key)), restrictions[0].slice());

    return {
      options: options.filter(option => allowedKeys.includes(option.key)),
      restricted: true,
    };
  }

  function fillQuotationVarieties(cropName, selectedKey, selectedName) {
    if (!qVariety) return;
    const result = varietyOptionsForProducts(cropName);
    const opts = result.options.length
      ? result.options
      : (result.restricted ? [] : (cropVarietiesMap[cropName] || [{key: Q_GENERAL_KEY, name: Q_GENERAL}]));
    qVariety.textContent = '';
    qVariety.required = result.restricted;
    if (result.restricted && opts.length !== 1) {
      const placeholder = document.createElement('option');
      placeholder.value = '';
      placeholder.textContent = opts.length ? 'Choose a compatible variety' : 'No shared varieties for selected seeds';
      placeholder.selected = true;
      qVariety.appendChild(placeholder);
    }
    opts.forEach(function(o){
      const opt = document.createElement('option');
      opt.value = o.name; opt.textContent = o.name; opt.dataset.key = o.key || '';
      if ((selectedKey && o.key === selectedKey) || (!selectedKey && selectedName && o.name === selectedName)) opt.selected = true;
      qVariety.appendChild(opt);
    });
    if (result.restricted && opts.length === 1) {
      qVariety.options[0].selected = true;
    } else if (!result.restricted && !qVariety.value) {
      const general = Array.from(qVariety.options).find(option => option.dataset.key === Q_GENERAL_KEY);
      if (general) general.selected = true;
    }
    syncQVarietyKey();
  }
  function syncQVarietyKey(){ if(!qVariety||!qVarietyKey) return; const opt=qVariety.options[qVariety.selectedIndex]; qVarietyKey.value=opt?(opt.dataset.key||'') : Q_GENERAL_KEY; }
  if (qVariety) qVariety.addEventListener('change', syncQVarietyKey);

  // Apply the season lock for the crop that is already selected from
  // old input (validation failure) or restored state.
  if (cropHiddenInput && cropHiddenInput.value) {
    applySeasonForCrop(cropHiddenInput.value);
    fillQuotationVarieties(cropHiddenInput.value, QUOTATION_CONFIG.oldVarietyKey, QUOTATION_CONFIG.oldVariety);
  } else {
    fillQuotationVarieties('', '', '');
  }
  // Apply weather-risk visibility for the current season right away.
  refreshWeatherRiskOptions();

  // --- Custom select dropdowns (soil type, weather risk) ---
  document.querySelectorAll('.q-select').forEach(function (sel) {
    const hidden = sel.querySelector('input[type="hidden"]');
    const btn = sel.querySelector('.q-select-btn');
    const title = sel.querySelector('.qsel-title');
    const items = Array.from(sel.querySelectorAll('.q-select-item'));

    function sync() {
      items.forEach(function (i) {
        i.classList.toggle('is-active', i.dataset.value === hidden.value);
      });
      const active = items.find(function (i) { return i.dataset.value === hidden.value; });
      title.textContent = active ? active.querySelector('.qsel-t').textContent : 'Selectâ€¦';
    }

    btn.addEventListener('click', function (e) {
      e.stopPropagation();
      const isOpen = sel.classList.contains('open');
      document.querySelectorAll('.q-select.open').forEach(function (o) {
        o.classList.remove('open');
        o.querySelector('.q-select-btn').setAttribute('aria-expanded', 'false');
      });
      if (!isOpen) {
        sel.classList.add('open');
        btn.setAttribute('aria-expanded', 'true');
      }
    });

    items.forEach(function (i) {
      i.addEventListener('click', function () {
        hidden.value = i.dataset.value;
        sel.classList.remove('open');
        btn.setAttribute('aria-expanded', 'false');
        sync();
      });
    });

    sync();
  });

  document.addEventListener('click', function (e) {
    document.querySelectorAll('.q-select.open').forEach(function (o) {
      if (!o.contains(e.target)) {
        o.classList.remove('open');
        o.querySelector('.q-select-btn').setAttribute('aria-expanded', 'false');
      }
    });
  });

  // --- Product Selector ---
  const cropInput = cropHiddenInput;
  const seasonInputs = document.querySelectorAll('input[name="season"]');
  const promptEl = document.getElementById('product-prompt');
  const loadingEl = document.getElementById('product-loading');
  const selectorEl = document.getElementById('product-selector-container');
  const searchInput = document.getElementById('product-search');
  const dropdownEl = document.getElementById('product-dropdown');
  const selectedEl = document.getElementById('selected-products');
  const productFiltersEl = selectorEl.querySelector('.product-filter-row');
  const productSearchWrap = selectorEl.querySelector('.product-selector-wrap');

  let allProducts = initialSelectedProductOptions.slice();
  let selectedIds = idSetFromOldInput(oldProductSelections.selected);
  const deselectedProductIds = idSetFromOldInput(oldProductSelections.deselected);
  if (productFirstMode) {
    const initialIds = new Set(initialSelectedProductOptions.map(product => Number(product.id)));
    selectedIds = new Set([...selectedIds].filter(id => initialIds.has(Number(id))));
  }
  initialSelectedProductOptions.forEach(product => selectedIds.add(Number(product.id)));
  let debounceTimer = null;

  const productsUrl = QUOTATION_CONFIG.productsUrl;
  const csrfToken = QUOTATION_CONFIG.csrfToken;

  function getSelectedSeason() {
    const checked = document.querySelector('input[name="season"]:checked');
    return checked ? checked.value : null;
  }

  function syncSelectedProductContexts() {
    selectedProductContexts = [...selectedIds]
      .map(id => allProducts.find(product => Number(product.id) === Number(id)))
      .filter(Boolean);
  }

  function syncProductCropOptions() {
    if (!productFirstMode) return false;

    syncSelectedProductContexts();
    const crops = selectedProductContexts.length
      ? [...new Set(selectedProductContexts.flatMap(product => product.crops || []))]
      : allCropTypes;
    const previousCrop = cropInput.value.trim();
    const previousSeason = getSelectedSeason();
    const previousVarietyKey = qVarietyKey ? qVarietyKey.value : '';
    renderCropOptions(crops);

    if (cropInput.value.trim()) {
      fillQuotationVarieties(
        cropInput.value.trim(),
        previousVarietyKey,
        qVariety && qVariety.selectedOptions[0] ? qVariety.selectedOptions[0].textContent : ''
      );
      applySeasonForCrop(cropInput.value.trim());
    }

    return previousCrop !== cropInput.value.trim()
      || previousSeason !== getSelectedSeason()
      || previousVarietyKey !== (qVarietyKey ? qVarietyKey.value : '');
  }

  function fetchProducts() {
    const cropType = cropInput.value.trim();
    const season = getSelectedSeason();
    const varietyKey = qVarietyKey ? qVarietyKey.value : 'general';

    if (!cropType || !season) {
      promptEl.style.display = '';
      promptEl.textContent = selectedIds.size
        ? 'Choose a crop and season above to find additional compatible products.'
        : 'Pick your crop and season above to see the available products.';
      loadingEl.style.display = 'none';
      productFiltersEl.style.display = 'none';
      productSearchWrap.style.display = 'none';
      if (productFirstMode) {
        allProducts = allProducts.filter(product => selectedIds.has(Number(product.id)));
        syncSelectedProductContexts();
      } else {
        allProducts = [];
        selectedIds.clear();
      }
      selectorEl.style.display = selectedIds.size ? '' : 'none';
      renderSelected();
      return;
    }

    promptEl.style.display = 'none';
    loadingEl.style.display = '';
    selectorEl.style.display = 'none';

    const varietyParam = varietyKey
      ? `&variety_key=${encodeURIComponent(varietyKey)}`
      : '';
    fetch(`${productsUrl}?crop_type=${encodeURIComponent(cropType)}&season=${season}${varietyParam}`, {
      headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken }
    })
    .then(r => r.json())
    .then(products => {
      allProducts = products;
      const validIds = new Set(allProducts.map(product => Number(product.id)));

      // A selected product must remain compatible with the current crop and season.
      [...selectedIds].forEach(id => {
        if (!validIds.has(Number(id))) selectedIds.delete(id);
      });
      const seasonChanged = syncProductCropOptions();
      if (seasonChanged) {
        fetchProducts();
        return;
      }

      loadingEl.style.display = 'none';
      productFiltersEl.style.display = '';
      productSearchWrap.style.display = '';
      selectorEl.style.display = '';
      populateCategoryOptions();
      renderDropdown('');
      renderSelected();
    })
    .catch(() => {
      loadingEl.textContent = 'Failed to load products.';
      const errSpan = document.createElement('span');
      errSpan.style.color = '#dc2626';
      errSpan.textContent = ' Failed to load products.';
      loadingEl.textContent = '';
      loadingEl.appendChild(errSpan);
    });
  }

  function renderDropdown(query) {
    const q = query.toLowerCase();
    const cat = categorySelect ? categorySelect.value : '';
    const cap = activeBudgetCap();

    let filtered = allProducts.filter(p =>
      (!q || p.name.toLowerCase().includes(q) || (p.brand||'').toLowerCase().includes(q) || (p.sku||'').toLowerCase().includes(q))
      && (!cat || p.category === cat)
      && (!cap || parseFloat(p.price) <= cap)
    );
    if (cap) filtered = filtered.slice().sort((a, b) => parseFloat(a.price) - parseFloat(b.price));

    if (filtered.length === 0) {
      const emptyMsg = cap
        ? 'No products up to ₱' + cap.toLocaleString('en-PH') + ' (your budget’s fit limit)' + (cat ? ' in ' + escapeHtml(cat) : '') + ' for this crop and season.'
        : 'No products found for this crop and season.';
      const emptyDiv = document.createElement('div');
      emptyDiv.className = 'product-dropdown-empty';
      emptyDiv.textContent = emptyMsg;
      dropdownEl.textContent = '';
      dropdownEl.appendChild(emptyDiv);
    } else {
      dropdownEl.textContent = '';
      filtered.map(p => {
        const item = document.createElement('div');
        item.className = 'product-dropdown-item ' + (selectedIds.has(p.id) ? 'selected' : '');
        item.dataset.id = p.id;
        const nameDiv = document.createElement('div');
        nameDiv.style.flex = '1';
        nameDiv.style.minWidth = '0';
        nameDiv.className = 'prod-name';
        nameDiv.textContent = p.name;
        const metaDiv = document.createElement('div');
        metaDiv.className = 'prod-meta';
        metaDiv.textContent = escapeHtml(p.brand || '') + (p.sku ? ' · ' + escapeHtml(p.sku) : '') + (p.category ? ' · ' + escapeHtml(p.category) : '');
        nameDiv.appendChild(metaDiv);
        const priceDiv = document.createElement('div');
        priceDiv.className = 'prod-price';
        priceDiv.textContent = '₱' + parseFloat(p.price).toFixed(2) + ' /' + escapeHtml(p.price_unit || 'ea');
        item.appendChild(nameDiv);
        item.appendChild(priceDiv);
        if (selectedIds.has(p.id)) {
          const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
          svg.setAttribute('viewBox', '0 0 24 24');
          svg.setAttribute('width', '16');
          svg.setAttribute('height', '16');
          svg.setAttribute('stroke', '#4A7A54');
          svg.setAttribute('stroke-width', '2.5');
          svg.setAttribute('fill', 'none');
          const polyline = document.createElementNS('http://www.w3.org/2000/svg', 'polyline');
          polyline.setAttribute('points', '20 6 9 17 4 12');
          svg.appendChild(polyline);
          item.appendChild(svg);
        }
        dropdownEl.appendChild(item);
      });
    }

    dropdownEl.classList.add('open');
  }

  function toggleProduct(id) {
    const product = allProducts.find(p => p.id === id);
    if (!product) return;

    if (selectedIds.has(id)) {
      selectedIds.delete(id);
      deselectedProductIds.add(Number(id));
    } else {
      selectedIds.add(id);
      deselectedProductIds.delete(Number(id));
    }
    const selectionChanged = syncProductCropOptions();
    renderSelected();
    renderDropdown(searchInput.value);
    if (selectionChanged) fetchProducts();
  }

  function renderSelected() {
    if (selectedIds.size === 0) {
      selectedEl.textContent = '';
      updateHiddenInput();
      updateBudgetMeter();
      return;
    }

    selectedEl.textContent = '';
    [...selectedIds].forEach(id => {
      const p = allProducts.find(x => x.id === id);
      if (!p) return;
      const chip = document.createElement('span');
      chip.className = 'selected-product-chip';
      chip.textContent = escapeHtml(p.name);
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.onclick = function () { window._removeProduct(p.id); };
      btn.title = 'Remove';
      const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
      svg.setAttribute('viewBox', '0 0 24 24');
      svg.setAttribute('width', '14');
      svg.setAttribute('height', '14');
      svg.setAttribute('stroke', 'currentColor');
      svg.setAttribute('stroke-width', '2');
      svg.setAttribute('fill', 'none');
      const line1 = document.createElementNS('http://www.w3.org/2000/svg', 'line');
      line1.setAttribute('x1', '18'); line1.setAttribute('y1', '6');
      line1.setAttribute('x2', '6'); line1.setAttribute('y2', '18');
      const line2 = document.createElementNS('http://www.w3.org/2000/svg', 'line');
      line2.setAttribute('x1', '6'); line2.setAttribute('y1', '6');
      line2.setAttribute('x2', '18'); line2.setAttribute('y2', '18');
      svg.appendChild(line1);
      svg.appendChild(line2);
      btn.appendChild(svg);
      chip.appendChild(btn);
      selectedEl.appendChild(chip);
    });

    updateHiddenInput();
    updateBudgetMeter();
  }

  // Live budget total: recalculated the moment a product, the budget, or
  // the fit toggle changes â€” the farmer sees where the picks stand against
  // the budget (and its 2Ã— fit limit) before ever generating. Reads its
  // own elements so it can run whenever renderSelected does.
  function updateBudgetMeter() {
    const meter = document.getElementById('budget-meter');
    if (!meter) return;

    const cap = parseFloat(document.getElementById('budget_cap')?.value);
    const toggle = document.getElementById('budget_strict');
    const strictOn = !!(toggle && toggle.checked && !toggle.disabled && cap > 0);

    if (!(cap > 0)) {
      meter.style.display = 'none';
      meter.className = 'budget-meter';
      return;
    }

    const ceiling = strictOn ? cap * 2 : cap;
    const total = [...selectedIds].reduce((sum, id) => {
      const p = allProducts.find(x => x.id === id);
      return sum + (p ? parseFloat(p.price) : 0);
    }, 0);
    const peso = (n) => 'â‚±' + n.toLocaleString('en-PH', { maximumFractionDigits: 2 });

    let cls, html;
    if (selectedIds.size === 0) {
      cls = strictOn ? 'bm-flex' : '';
      html = strictOn
        ? '<span class="bm-amount">' + peso(0) + '</span> selected â€” leave empty and the system will fit the best suggestions up to <span class="bm-amount">' + peso(ceiling) + '</span> (2Ã— your ' + peso(cap) + ' budget).'
        : 'Budget noted: <span class="bm-amount">' + peso(cap) + '</span>. Leave products empty to auto-include the best input for each job, or pick your own.';
    } else if (strictOn && total > ceiling) {
      cls = 'bm-over';
      html = 'Selected <span class="bm-amount">' + peso(total) + '</span> â€” past your ' + peso(ceiling) + ' fit limit (2Ã— the ' + peso(cap) + ' budget). The quotation will trim what no longer fits.';
    } else if (strictOn && total > cap) {
      cls = 'bm-flex';
      html = 'Selected <span class="bm-amount">' + peso(total) + '</span> â€” over your ' + peso(cap) + ' budget but within the ' + peso(ceiling) + ' flexible limit.';
    } else if (strictOn) {
      cls = 'bm-ok';
      html = 'Selected <span class="bm-amount">' + peso(total) + '</span> of your ' + peso(cap) + ' budget â€” ' + peso(cap - total) + ' still free.';
    } else {
      cls = '';
      html = 'Selected <span class="bm-amount">' + peso(total) + '</span> Â· budget <span class="bm-amount">' + peso(cap) + '</span> (a guide â€” fit mode keeps the plan inside it).';
    }

    meter.className = 'budget-meter ' + cls;
    setMeterContent(meter, html);
    meter.style.display = '';
  }

  function updateHiddenInput() {
    let hidden = document.getElementById('selected_product_ids');
    if (!hidden) {
      hidden = document.createElement('input');
      hidden.type = 'hidden';
      hidden.name = 'selected_product_ids';
      hidden.id = 'selected_product_ids';
      document.getElementById('quotationForm').appendChild(hidden);
    }
    hidden.value = JSON.stringify([...selectedIds]);

    let excluded = document.getElementById('deselected_product_ids');
    if (!excluded) {
      excluded = document.createElement('input');
      excluded.type = 'hidden';
      excluded.name = 'deselected_product_ids';
      excluded.id = 'deselected_product_ids';
      document.getElementById('quotationForm').appendChild(excluded);
    }
    excluded.value = JSON.stringify([...deselectedProductIds]);
  }

  function escapeHtml(str) {
    if (!str) return '';
    return str.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  }

  // Sets meter content safely: handles <span class="bm-amount">X</span> spans
  // as styled amount elements, everything else as plain text. Never runs
  // user-controlled data as HTML.
  function setMeterContent(element, html) {
    element.textContent = '';
    const re = /(<span class="bm-amount">[^<]*<\/span>)|([^<]+)/g;
    let m;
    while ((m = re.exec(html)) !== null) {
      if (m[1]) {
        const span = document.createElement('span');
        span.className = 'bm-amount';
        span.textContent = m[1].slice(24, -7); // strip <span class="bm-amount"> and </span>
        element.appendChild(span);
      } else if (m[2]) {
        element.appendChild(document.createTextNode(m[2]));
      }
    }
  }

  window._removeProduct = function (id) {
    selectedIds.delete(Number(id));
    deselectedProductIds.add(Number(id));
    const selectionChanged = syncProductCropOptions();
    renderSelected();
    renderDropdown(searchInput.value);
    if (selectionChanged) fetchProducts();
  };

  cropInput.addEventListener('change', fetchProducts);
  seasonInputs.forEach(r => r.addEventListener('change', fetchProducts));
  seasonInputs.forEach(r => r.addEventListener('change', refreshWeatherRiskOptions));

  // Season cards: mirror the radio state onto the card styling so the
  // highlight follows the click without a round-trip.
  const seasonCards = Array.from(document.querySelectorAll('.season-card'));
  seasonInputs.forEach(r => r.addEventListener('change', function () {
    seasonCards.forEach(c => c.classList.toggle(
      'is-selected',
      c.querySelector('input[name="season"]').checked
    ));
  }));

  searchInput.addEventListener('focus', () => renderDropdown(searchInput.value));
  searchInput.addEventListener('input', () => {
    clearTimeout(debounceTimer);
    debounceTimer = setTimeout(() => renderDropdown(searchInput.value), 150);
  });

  dropdownEl.addEventListener('click', (e) => {
    const item = e.target.closest('.product-dropdown-item');
    if (item) toggleProduct(parseInt(item.dataset.id));
  });

  document.addEventListener('click', (e) => {
    if (!e.target.closest('.product-selector-wrap')) {
      dropdownEl.classList.remove('open');
    }
  });

  // --- Budget fitting toggle + category filter ---
  const budgetInput = document.getElementById('budget_cap');
  const strictToggle = document.getElementById('budget_strict');
  const strictWrap = strictToggle ? strictToggle.closest('.budget-toggle') : null;
  const categorySelect = document.getElementById('product-category');
  const budgetChip = document.getElementById('budget-filter-chip');
  const budgetChipAmount = document.getElementById('budget-chip-amount');
  const budgetChipBudget = document.getElementById('budget-chip-budget');

  // The hard ceiling the suggestion list is filtered by â€” the stated
  // budget, or twice it while "fit suggestions to my budget" is on
  // (the 2Ã— flexibility the engine fits against too).
  function activeBudgetCap() {
    const cap = parseFloat(budgetInput && budgetInput.value);
    const on = strictToggle && strictToggle.checked && !strictToggle.disabled && cap > 0;
    return on ? cap * 2 : null;
  }

  function populateCategoryOptions() {
    if (!categorySelect) return;
    const current = categorySelect.value;
    const cats = [...new Set(allProducts.map(p => p.category).filter(Boolean))]
      .sort((a, b) => a.localeCompare(b));
    categorySelect.textContent = '';
    const allOpt = document.createElement('option');
    allOpt.value = '';
    allOpt.textContent = 'All categories';
    categorySelect.appendChild(allOpt);
    cats.forEach(c => {
      const opt = document.createElement('option');
      opt.value = escapeHtml(c);
      opt.textContent = escapeHtml(c);
      categorySelect.appendChild(opt);
    });
    categorySelect.value = cats.includes(current) ? current : '';
  }

  function syncBudgetUI() {
    const hasBudget = parseFloat(budgetInput && budgetInput.value) > 0;
    if (strictToggle) {
      if (!hasBudget) {
        strictToggle.checked = false;
        strictToggle.disabled = true;
      } else {
        strictToggle.disabled = false;
      }
    }
    if (strictWrap) {
      strictWrap.classList.toggle('is-disabled', !hasBudget);
      strictWrap.classList.toggle('is-on', hasBudget && strictToggle.checked);
    }
    const active = activeBudgetCap();
    const stated = parseFloat(budgetInput && budgetInput.value);
    if (budgetChip) {
      budgetChip.style.display = active ? '' : 'none';
      if (active && budgetChipAmount) {
        budgetChipAmount.textContent = 'â‚±' + active.toLocaleString('en-PH', { maximumFractionDigits: 2 });
      }
      if (active && budgetChipBudget) {
        budgetChipBudget.textContent = 'â‚±' + stated.toLocaleString('en-PH', { maximumFractionDigits: 2 });
      }
    }
  }

  function refreshSuggestions() {
    syncBudgetUI();
    populateCategoryOptions();
    updateBudgetMeter();
    if (dropdownEl.classList.contains('open')) renderDropdown(searchInput.value);
  }

  if (budgetInput) budgetInput.addEventListener('input', refreshSuggestions);
  if (strictToggle) strictToggle.addEventListener('change', refreshSuggestions);
  if (categorySelect) categorySelect.addEventListener('change', () => renderDropdown(searchInput.value));
  if (qVariety) qVariety.addEventListener('change', function () {
    syncQVarietyKey();
    fetchProducts();
  });
  syncBudgetUI();
  syncProductCropOptions();
  fetchProducts();

  // --- Instructions modal ---
  const helpBtn = document.getElementById('helpBtn');
  const helpModal = document.getElementById('helpModal');
  const helpModalClose = document.getElementById('helpModalClose');

  function openHelpModal() {
    helpModal.classList.add('open');
    helpModal.setAttribute('aria-hidden', 'false');
  }
  function closeHelpModal() {
    helpModal.classList.remove('open');
    helpModal.setAttribute('aria-hidden', 'true');
  }

  if (helpBtn) helpBtn.addEventListener('click', openHelpModal);
  if (helpModalClose) helpModalClose.addEventListener('click', closeHelpModal);
  if (helpModal) {
    helpModal.addEventListener('click', (e) => {
      if (e.target === helpModal) closeHelpModal();
    });
  }
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && helpModal.classList.contains('open')) closeHelpModal();
  });
})();