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
                data-crop-picker-search
            >
            <button type="button" class="crop-picker-clear" data-crop-picker-clear>Clear all</button>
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
    .crop-picker { width: 100%; }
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
    .crop-picker-selected { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 8px; }
    .crop-picker-chip {
        padding: 4px 9px; border-radius: 999px;
        background: #edf6ee; color: #285535; font-size: 11px; font-weight: 600;
    }
    .crop-picker-menu {
        margin-top: 8px; overflow: hidden;
        border: 1px solid #dbe3dd; border-radius: 11px;
        background: #fff; box-shadow: 0 8px 22px rgba(15, 23, 42, .08);
    }
    .crop-picker-tools {
        display: flex; align-items: center; gap: 8px; padding: 10px;
        border-bottom: 1px solid #edf1ee; background: #fbfcfb;
    }
    .crop-picker-search {
        width: 100%; min-width: 0; padding: 8px 10px;
        border: 1px solid #d7dfda; border-radius: 7px;
        color: #0f172a; font: inherit; font-size: 13px;
    }
    .crop-picker-search:focus { outline: 2px solid rgba(22, 101, 52, .2); border-color: #166534; }
    .crop-picker-clear {
        flex: 0 0 auto; padding: 7px 8px; border: 0;
        background: transparent; color: #64748b; font: inherit;
        font-size: 12px; font-weight: 600; cursor: pointer;
    }
    .crop-picker-clear:hover { color: #166534; }
    .crop-picker-options { max-height: 245px; overflow-y: auto; padding: 5px; }
    .crop-picker-option {
        display: flex; align-items: center; gap: 10px;
        min-height: 39px; padding: 7px 9px; border-radius: 7px;
        color: #334155; font-size: 13px; cursor: pointer;
    }
    .crop-picker-option:hover { background: #f5f8f5; }
    .crop-picker-option input {
        position: absolute; width: 1px; height: 1px; opacity: 0;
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
    .crop-picker-option-name { flex: 1; }
    .crop-picker-empty { margin: 0; padding: 14px 10px; color: #64748b; font-size: 12px; text-align: center; }
    .crop-picker-help { margin: 0; padding: 8px 11px; border-top: 1px solid #edf1ee; color: #7a8a7f; font-size: 11px; }
    @media (max-width: 600px) {
        .crop-picker-count { font-size: 10px; }
        .crop-picker-trigger { gap: 8px; }
    }
</style>

@once
    <script>
        (function () {
            document.querySelectorAll('[data-crop-picker]').forEach(function (picker) {
                if (picker.dataset.initialized) return;
                picker.dataset.initialized = 'true';

                const trigger = picker.querySelector('.crop-picker-trigger');
                const menu = picker.querySelector('.crop-picker-menu');
                const search = picker.querySelector('[data-crop-picker-search]');
                const options = Array.from(picker.querySelectorAll('[data-crop-picker-option]'));
                const summary = picker.querySelector('[data-crop-picker-summary]');
                const count = picker.querySelector('[data-crop-picker-count]');
                const selectedList = picker.querySelector('[data-crop-picker-selected]');
                const empty = picker.querySelector('[data-crop-picker-empty]');

                function checkedOptions() {
                    return options.filter(function (option) {
                        return option.querySelector('input').checked;
                    });
                }

                function updateSummary() {
                    const selected = checkedOptions().map(function (option) {
                        return option.querySelector('.crop-picker-option-name').textContent.trim();
                    });
                    summary.textContent = selected.length
                        ? selected.slice(0, 2).join(', ') + (selected.length > 2 ? ' +' + (selected.length - 2) : '')
                        : 'Select applicable crops';
                    count.textContent = selected.length + (selected.length === 1 ? ' selected' : ' selected');
                    selectedList.replaceChildren();
                    selected.forEach(function (crop) {
                        const chip = document.createElement('span');
                        chip.className = 'crop-picker-chip';
                        chip.textContent = crop;
                        selectedList.appendChild(chip);
                    });
                }

                function filterOptions() {
                    const query = search.value.trim().toLocaleLowerCase();
                    let visible = 0;
                    options.forEach(function (option) {
                        const name = option.querySelector('.crop-picker-option-name').textContent.toLocaleLowerCase();
                        const show = name.includes(query);
                        option.hidden = !show;
                        if (show) visible++;
                    });
                    empty.hidden = visible > 0;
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

                picker.addEventListener('change', updateSummary);
                search.addEventListener('input', filterOptions);
                picker.querySelector('[data-crop-picker-clear]').addEventListener('click', function () {
                    options.forEach(function (option) {
                        option.querySelector('input').checked = false;
                    });
                    search.value = '';
                    filterOptions();
                    updateSummary();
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
