@props([
    'cropTypes' => [],
    'selectedCrops' => [],
    'id' => 'crop-types',
])

@php($selectedCrops = collect($selectedCrops)->filter(fn ($crop) => is_string($crop))->values()->all())

<div class="crop-picker" data-crop-picker>
    <button
        type="button"
        class="crop-picker-trigger"
        id="{{ $id }}"
        aria-expanded="false"
        aria-controls="{{ $id }}-menu"
    >
        <span class="crop-picker-trigger-copy">
            <span class="crop-picker-label">Crops this product is suitable for</span>
            <span class="crop-picker-summary" data-crop-picker-summary>Select applicable crops</span>
        </span>
        <span class="crop-picker-count" data-crop-picker-count>0 selected</span>
        <svg class="crop-picker-chevron" viewBox="0 0 24 24" aria-hidden="true">
            <path d="m6 9 6 6 6-6"/>
        </svg>
    </button>

    <div class="crop-picker-selected" data-crop-picker-selected aria-live="polite"></div>

    <div class="crop-picker-menu" id="{{ $id }}-menu" hidden>
        <div class="crop-picker-tools">
            <input
                type="search"
                class="crop-picker-search"
                placeholder="Search crops..."
                aria-label="Search crop types"
                autocomplete="off"
                spellcheck="false"
                data-crop-picker-search
            >
            <div class="crop-picker-actions">
                <button type="button" class="crop-picker-action" data-crop-picker-select-all>Select all</button>
                <button type="button" class="crop-picker-action crop-picker-action-muted" data-crop-picker-clear>Clear all</button>
            </div>
        </div>

        <div class="crop-picker-bulk">
            <label class="crop-picker-bulk-label" for="{{ $id }}-bulk">Type several crop names — they are checked automatically</label>
            <input
                type="text"
                class="crop-picker-bulk-input"
                id="{{ $id }}-bulk"
                placeholder="e.g. Rice, Corn, Tomato"
                autocomplete="off"
                spellcheck="false"
                aria-describedby="{{ $id }}-bulk-status"
                data-crop-picker-bulk
            >
            <p class="crop-picker-bulk-status" id="{{ $id }}-bulk-status" data-crop-picker-bulk-status aria-live="polite">
                Separate crop names with commas or new lines.
            </p>
        </div>

        <div class="crop-picker-options" role="group" aria-label="Recommended crop types">
            @foreach($cropTypes as $cropType)
                <label class="crop-picker-option" data-crop-picker-option>
                    <input
                        type="checkbox"
                        name="crop_types[]"
                        value="{{ $cropType }}"
                        @checked(in_array($cropType, $selectedCrops, true))
                    >
                    <span class="crop-picker-check" aria-hidden="true">
                        <svg viewBox="0 0 16 16"><path d="m3 8 3.2 3.2L13 4.5"/></svg>
                    </span>
                    <span class="crop-picker-option-name">{{ $cropType }}</span>
                </label>
            @endforeach
            <p class="crop-picker-empty" data-crop-picker-empty hidden>No crops match your search.</p>
        </div>
        <p class="crop-picker-help">Checked crops can use this product in cost quotations.</p>
    </div>
</div>

<style>
    .crop-picker { width: 100%; overflow-anchor: none; }
    .crop-picker-trigger {
        width: 100%; min-height: 52px; padding: 9px 13px;
        display: flex; align-items: center; gap: 12px;
        border: 1px solid #cbd5e1; border-radius: 10px;
        background: #fff; color: #0f172a; text-align: left;
        font: inherit; cursor: pointer; transition: border-color .15s, box-shadow .15s;
    }
    .crop-picker-trigger:hover,
    .crop-picker.is-open .crop-picker-trigger {
        border-color: #166534; box-shadow: 0 0 0 3px rgba(22, 101, 52, .08);
    }
    .crop-picker-trigger-copy { display: flex; flex: 1; min-width: 0; flex-direction: column; gap: 2px; }
    .crop-picker-label { color: #64748b; font-size: 11px; font-weight: 600; }
    .crop-picker-summary { overflow: hidden; color: #0f172a; font-size: 14px; font-weight: 600; text-overflow: ellipsis; white-space: nowrap; }
    .crop-picker-count {
        flex: 0 0 auto; padding: 4px 8px; border-radius: 999px;
        background: #f1f5f2; color: #47634d; font-size: 11px; font-weight: 700;
    }
    .crop-picker-chevron { width: 18px; height: 18px; flex: 0 0 auto; fill: none; stroke: #64748b; stroke-width: 2; transition: transform .15s; }
    .crop-picker.is-open .crop-picker-chevron { transform: rotate(180deg); }
    .crop-picker-selected {
        display: flex; flex-wrap: nowrap; gap: 6px; max-width: 100%;
        margin-top: 8px; padding-bottom: 2px; overflow-x: auto;
        scrollbar-width: thin;
    }
    .crop-picker-selected:empty { display: none; }
    .crop-picker-chip {
        flex: 0 0 auto; padding: 4px 9px; border-radius: 999px;
        background: #edf6ee; color: #285535; font-size: 11px; font-weight: 600;
    }
    .crop-picker-menu {
        margin-top: 8px; overflow: hidden;
        border: 1px solid #dbe3dd; border-radius: 11px;
        background: #fff; box-shadow: 0 8px 22px rgba(15, 23, 42, .08);
    }
    .crop-picker-tools {
        display: flex; align-items: center; flex-wrap: wrap; gap: 8px; padding: 10px;
        border-bottom: 1px solid #edf1ee; background: #fbfcfb;
    }
    .crop-picker-search {
        flex: 1 1 180px; width: auto; min-width: 0; padding: 8px 10px;
        border: 1px solid #d7dfda; border-radius: 7px;
        color: #0f172a; font: inherit; font-size: 13px;
    }
    .crop-picker-search:focus,
    .crop-picker-bulk-input:focus { outline: 2px solid rgba(22, 101, 52, .2); border-color: #166534; }
    .crop-picker-actions { display: flex; flex: 0 0 auto; gap: 6px; }
    .crop-picker-action {
        padding: 7px 9px; border: 1px solid #d7dfda; border-radius: 7px;
        background: #fff; color: #166534; font: inherit;
        font-size: 12px; font-weight: 700; cursor: pointer;
    }
    .crop-picker-action:hover { border-color: #166534; background: #f3f8f3; }
    .crop-picker-action-muted { border-color: transparent; color: #64748b; }
    .crop-picker-action-muted:hover { background: #f1f5f2; }
    .crop-picker-bulk {
        padding: 10px; border-bottom: 1px solid #edf1ee;
        background: #f8faf8;
    }
    .crop-picker-bulk-label {
        display: block; margin: 0 0 6px; color: #47634d;
        font-size: 11px; font-weight: 700; line-height: 1.4;
    }
    .crop-picker-bulk-input {
        display: block; width: 100%; box-sizing: border-box; padding: 8px 10px;
        border: 1px solid #d7dfda; border-radius: 7px; background: #fff;
        color: #0f172a; font: inherit; font-size: 13px;
    }
    .crop-picker-bulk-status {
        min-height: 15px; margin: 6px 0 0; color: #7a8a7f;
        font-size: 11px; line-height: 1.4;
    }
    .crop-picker-bulk-status.is-ok { color: #166534; }
    .crop-picker-bulk-status.is-warn { color: #b45309; }
    .crop-picker-options { max-height: 245px; overflow-y: auto; padding: 5px; }
    .crop-picker-option {
        position: relative;
        display: flex; align-items: center; gap: 10px;
        min-height: 39px; padding: 7px 9px; border-radius: 7px;
        color: #334155; font-size: 13px; cursor: pointer;
    }
    .crop-picker-option[hidden] { display: none; }
    .crop-picker-option:hover { background: #f5f8f5; }
    .crop-picker-option input {
        position: absolute; inset-inline-start: 9px; top: 50%;
        width: 1px; height: 1px; opacity: 0; transform: translateY(-50%);
    }
    .crop-picker-check {
        display: grid; width: 17px; height: 17px; flex: 0 0 auto;
        place-items: center; border: 1.5px solid #b8c5bb; border-radius: 4px;
        background: #fff;
    }
    .crop-picker-check svg { width: 12px; height: 12px; fill: none; stroke: #fff; stroke-width: 2.2; opacity: 0; }
    .crop-picker-option input:checked + .crop-picker-check { border-color: #166534; background: #166534; }
    .crop-picker-option input:checked + .crop-picker-check svg { opacity: 1; }
    .crop-picker-option input:focus-visible + .crop-picker-check { outline: 3px solid rgba(22, 101, 52, .2); }
    .crop-picker-option-name { flex: 1; min-width: 0; overflow-wrap: anywhere; }
    .crop-picker-empty { margin: 0; padding: 14px 10px; color: #64748b; font-size: 12px; text-align: center; }
    .crop-picker-help { margin: 0; padding: 8px 11px; border-top: 1px solid #edf1ee; color: #7a8a7f; font-size: 11px; }

    @media (max-width: 640px) {
        .crop-picker-trigger { align-items: flex-start; gap: 8px; padding: 10px 12px; flex-wrap: wrap; }
        .crop-picker-trigger-copy { flex: 1 1 100%; }
        .crop-picker-summary { white-space: normal; overflow: visible; text-overflow: clip; line-height: 1.35; }
        .crop-picker-count { margin-left: 0; font-size: 10px; }
        .crop-picker-chevron { margin-left: auto; margin-top: 2px; }
        .crop-picker-tools { align-items: stretch; }
        .crop-picker-search { flex: 1 1 100%; }
        .crop-picker-actions { width: 100%; }
        .crop-picker-action { flex: 1 1 0; text-align: center; }
        .crop-picker-bulk { padding: 9px; }
        .crop-picker-options { max-height: min(52vh, 270px); }
        .crop-picker-option { min-height: 44px; padding: 9px; }
        .crop-picker-help { padding: 8px 10px; }
    }

    @media (max-width: 420px) {
        .crop-picker-label { display: none; }
        .crop-picker-summary { font-size: 13px; }
        .crop-picker-chip { padding: 4px 8px; font-size: 10.5px; }
    }
</style>

@once
    <script>
        (function () {
            function normalizeKey(value) {
                return String(value || '')
                    .normalize('NFKD')
                    .replace(/[\u0300-\u036f]/g, '')
                    .toLowerCase()
                    .replace(/[^a-z0-9]+/g, '');
            }

            function splitBulk(value) {
                return String(value || '')
                    .split(/[\n,;|]+/)
                    .map(function (raw) {
                        return { raw: raw.trim(), key: normalizeKey(raw) };
                    })
                    .filter(function (token) {
                        return token.key !== '';
                    });
            }

            document.querySelectorAll('[data-crop-picker]').forEach(function (picker) {
                if (picker.dataset.initialized) return;
                picker.dataset.initialized = 'true';

                const trigger = picker.querySelector('.crop-picker-trigger');
                const menu = picker.querySelector('.crop-picker-menu');
                const search = picker.querySelector('[data-crop-picker-search]');
                const bulk = picker.querySelector('[data-crop-picker-bulk]');
                const bulkStatus = picker.querySelector('[data-crop-picker-bulk-status]');
                const selectAll = picker.querySelector('[data-crop-picker-select-all]');
                const options = Array.from(picker.querySelectorAll('[data-crop-picker-option]'));
                const summary = picker.querySelector('[data-crop-picker-summary]');
                const count = picker.querySelector('[data-crop-picker-count]');
                const selectedList = picker.querySelector('[data-crop-picker-selected]');
                const empty = picker.querySelector('[data-crop-picker-empty]');
                let scrollSnapshot = null;

                function optionInput(option) {
                    return option.querySelector('input[type="checkbox"]');
                }

                function optionName(option) {
                    return option.querySelector('.crop-picker-option-name').textContent.trim();
                }

                function optionKey(option) {
                    return normalizeKey(optionName(option));
                }

                function optionKeys(option) {
                    const name = optionName(option);
                    const keys = [normalizeKey(name)];

                    // "Gabi / Taro" should be selectable by either name.
                    name.split('/').forEach(function (part) {
                        const key = normalizeKey(part);
                        if (key) keys.push(key);
                    });

                    return Array.from(new Set(keys));
                }

                function checkedOptions() {
                    return options.filter(function (option) {
                        return optionInput(option).checked;
                    });
                }

                function updateSummary() {
                    const selected = checkedOptions().map(optionName);
                    summary.textContent = selected.length
                        ? selected.slice(0, 2).join(', ') + (selected.length > 2 ? ' +' + (selected.length - 2) : '')
                        : 'Select applicable crops';
                    count.textContent = selected.length + ' selected';
                    selectedList.replaceChildren();
                    selected.forEach(function (crop) {
                        const chip = document.createElement('span');
                        chip.className = 'crop-picker-chip';
                        chip.textContent = crop;
                        selectedList.appendChild(chip);
                    });
                }

                function filterOptions() {
                    const terms = search.value.split(/\s+/).map(normalizeKey).filter(Boolean);
                    let visible = 0;
                    options.forEach(function (option) {
                        const name = optionKey(option);
                        const show = terms.every(function (term) {
                            return name.includes(term);
                        });
                        option.hidden = !show;
                        if (show) visible++;
                    });
                    empty.hidden = visible > 0;
                }

                function setBulkStatus(message, state) {
                    if (!bulkStatus) return;
                    bulkStatus.textContent = message;
                    bulkStatus.classList.toggle('is-ok', state === 'ok');
                    bulkStatus.classList.toggle('is-warn', state === 'warn');
                }

                function restoreScroll(snapshot) {
                    if (!snapshot) return;
                    requestAnimationFrame(function () {
                        if (Math.abs(window.scrollY - snapshot.y) > 2 || Math.abs(window.scrollX - snapshot.x) > 2) {
                            window.scrollTo(snapshot.x, snapshot.y);
                        }
                    });
                }

                function applyBulkSelections() {
                    if (!bulk) return;
                    const tokens = splitBulk(bulk.value);
                    if (!tokens.length) {
                        setBulkStatus('Separate crop names with commas or new lines.', '');
                        return;
                    }

                    const pagePosition = { x: window.scrollX, y: window.scrollY };
                    const wanted = new Set(tokens.map(function (token) {
                        return token.key;
                    }));
                    const matched = new Set();

                    options.forEach(function (option) {
                        const key = optionKeys(option).find(function (candidate) {
                            return wanted.has(candidate);
                        });
                        if (key) {
                            optionInput(option).checked = true;
                            matched.add(key);
                        }
                    });

                    const unmatched = [];
                    tokens.forEach(function (token) {
                        if (matched.has(token.key) || unmatched.some(function (item) {
                            return item.key === token.key;
                        })) return;
                        unmatched.push(token);
                    });

                    updateSummary();
                    restoreScroll(pagePosition);

                    if (unmatched.length) {
                        setBulkStatus(
                            'Selected ' + matched.size + ' crop' + (matched.size === 1 ? '' : 's') +
                            '. Not found: ' + unmatched.map(function (token) {
                                return token.raw;
                            }).join(', '),
                            'warn'
                        );
                    } else {
                        setBulkStatus(
                            'Selected ' + matched.size + ' crop' + (matched.size === 1 ? '' : 's') + ' from your list.',
                            'ok'
                        );
                    }
                }

                function close() {
                    menu.hidden = true;
                    picker.classList.remove('is-open');
                    trigger.setAttribute('aria-expanded', 'false');
                }

                trigger.addEventListener('click', function () {
                    const open = menu.hidden;
                    menu.hidden = !open;
                    picker.classList.toggle('is-open', open);
                    trigger.setAttribute('aria-expanded', String(open));
                    if (open) search.focus();
                });

                picker.addEventListener('pointerdown', function (event) {
                    if (event.target.closest('.crop-picker-option')) {
                        scrollSnapshot = { x: window.scrollX, y: window.scrollY };
                    }
                }, true);

                picker.addEventListener('focusin', function (event) {
                    if (!scrollSnapshot && event.target.matches('input[type="checkbox"]')) {
                        scrollSnapshot = { x: window.scrollX, y: window.scrollY };
                    }
                });

                picker.addEventListener('change', function (event) {
                    if (!event.target.matches('input[type="checkbox"]')) return;
                    updateSummary();
                    restoreScroll(scrollSnapshot);
                    scrollSnapshot = null;
                });

                search.addEventListener('input', filterOptions);

                [search, bulk].forEach(function (input) {
                    if (!input) return;
                    input.addEventListener('keydown', function (event) {
                        if (event.key !== 'Enter') return;
                        event.preventDefault();
                        if (input === bulk) {
                            applyBulkSelections();
                        } else {
                            filterOptions();
                        }
                    });
                });

                if (bulk) bulk.addEventListener('input', applyBulkSelections);

                if (selectAll) selectAll.addEventListener('click', function () {
                    const pagePosition = { x: window.scrollX, y: window.scrollY };
                    options.forEach(function (option) {
                        if (!option.hidden) optionInput(option).checked = true;
                    });
                    updateSummary();
                    restoreScroll(pagePosition);
                });

                picker.querySelector('[data-crop-picker-clear]').addEventListener('click', function () {
                    const pagePosition = { x: window.scrollX, y: window.scrollY };
                    options.forEach(function (option) {
                        optionInput(option).checked = false;
                    });
                    search.value = '';
                    if (bulk) bulk.value = '';
                    filterOptions();
                    setBulkStatus('Separate crop names with commas or new lines.', '');
                    updateSummary();
                    restoreScroll(pagePosition);
                });

                document.addEventListener('click', function (event) {
                    if (!picker.contains(event.target)) close();
                });

                picker.addEventListener('keydown', function (event) {
                    if (event.key === 'Escape' && !menu.hidden) {
                        close();
                        trigger.focus();
                    }
                });

                filterOptions();
                updateSummary();
            });
        })();
    </script>
@endonce
