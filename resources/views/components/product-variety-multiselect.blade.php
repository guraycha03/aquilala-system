@props([
    'varietiesByCrop' => [],
    'selectedVarieties' => [],
    'id' => 'crop-varieties',
])

@php($selectedVarieties = is_array($selectedVarieties) ? $selectedVarieties : [])

<div
    class="product-variety-picker"
    id="{{ $id }}"
    data-product-variety-picker
    data-seed-categories="{{ json_encode(\App\Services\ProductVarietyService::CATEGORIES) }}"
    hidden
>
    <p class="product-variety-intro">
        Select specific varieties only when this seed is limited to them. Leave a crop unchecked to allow all its varieties.
    </p>
    <div class="product-variety-groups">
        @foreach($varietiesByCrop as $cropType => $varieties)
            <section class="product-variety-group" data-product-variety-group data-crop="{{ $cropType }}" hidden>
                <h4>{{ $cropType }}</h4>
                @forelse($varieties as $variety)
                    <label class="product-variety-option">
                        <input
                            type="checkbox"
                            name="crop_varieties[{{ $cropType }}][]"
                            value="{{ $variety['key'] }}"
                            @checked(in_array($variety['key'], $selectedVarieties[$cropType] ?? [], true))
                            disabled
                        >
                        <span class="product-variety-check" aria-hidden="true">
                            <svg viewBox="0 0 16 16"><path d="m3 8 3.2 3.2L13 4.5"/></svg>
                        </span>
                        <span class="product-variety-name">{{ $variety['name'] }}</span>
                        @if(!empty($variety['note']))
                            <span class="product-variety-note">{{ $variety['note'] }}</span>
                        @endif
                    </label>
                @empty
                    <p class="product-variety-empty">No specific varieties are listed for this crop.</p>
                @endforelse
            </section>
        @endforeach
    </div>
</div>

<style>
    .product-variety-picker { padding: 14px; border: 1px solid #dbe3dd; border-radius: 10px; background: #fbfcfb; }
    .product-variety-intro { margin: 0 0 10px; color: #64748b; font-size: 12px; line-height: 1.5; }
    .product-variety-groups { display: grid; gap: 12px; }
    .product-variety-group { padding: 10px; border: 1px solid #e2e8f0; border-radius: 8px; background: #fff; }
    .product-variety-group h4 { margin: 0 0 7px; color: #14532d; font-size: 13px; }
    .product-variety-option { display: flex; align-items: flex-start; gap: 8px; padding: 6px; border-radius: 6px; color: #334155; cursor: pointer; }
    .product-variety-option:hover { background: #f5f8f5; }
    .product-variety-option input { position: absolute; width: 1px; height: 1px; opacity: 0; }
    .product-variety-check { display: grid; width: 17px; height: 17px; flex: 0 0 auto; place-items: center; border: 1.5px solid #b8c5bb; border-radius: 4px; background: #fff; }
    .product-variety-check svg { width: 12px; height: 12px; fill: none; stroke: #fff; stroke-width: 2.2; opacity: 0; }
    .product-variety-option input:checked + .product-variety-check { border-color: #166534; background: #166534; }
    .product-variety-option input:checked + .product-variety-check svg { opacity: 1; }
    .product-variety-option input:focus-visible + .product-variety-check { outline: 3px solid rgba(22, 101, 52, .2); }
    .product-variety-name { font-size: 12px; font-weight: 600; }
    .product-variety-note { margin-left: auto; color: #94a3b8; font-size: 11px; }
    .product-variety-empty { margin: 0; color: #64748b; font-size: 12px; }
    [data-theme="dark"] .product-variety-picker,
    [data-theme="dark"] .product-variety-group { background: #111827; border-color: #334155; }
    [data-theme="dark"] .product-variety-name { color: #e2e8f0; }
    @media (max-width: 600px) {
        .product-variety-note { margin-left: 0; }
        .product-variety-option { flex-wrap: wrap; }
    }
</style>

@once
    <script>
        (function () {
            document.querySelectorAll('[data-product-variety-picker]').forEach(function (picker) {
                if (picker.dataset.initialized) return;
                picker.dataset.initialized = 'true';

                const form = picker.closest('form') || document;
                const category = form.querySelector('#category_id');
                const cropInputs = Array.from(form.querySelectorAll('input[name="crop_types[]"]'));
                const seedCategories = JSON.parse(picker.dataset.seedCategories || '[]');
                const groups = Array.from(picker.querySelectorAll('[data-product-variety-group]'));

                function update() {
                    const selectedOption = category && category.options[category.selectedIndex];
                    const parentGroup = selectedOption && selectedOption.closest('optgroup');
                    const isSeed = !!(parentGroup && seedCategories.includes(parentGroup.label));
                    const selectedCrops = new Set(cropInputs.filter(input => input.checked).map(input => input.value));

                    picker.hidden = !isSeed;
                    groups.forEach(function (group) {
                        const selected = isSeed && selectedCrops.has(group.dataset.crop);
                        group.hidden = !selected;
                        group.querySelectorAll('input').forEach(input => {
                            input.disabled = !selected;
                        });
                    });
                }

                if (category) category.addEventListener('change', update);
                cropInputs.forEach(input => input.addEventListener('change', update));
                update();
            });
        })();
    </script>
@endonce
