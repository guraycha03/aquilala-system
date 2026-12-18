<?php

namespace App\Services;

use App\Helpers\SeasonHelper;

/**
 * Typed accessor for config/crop_library.php — the single source of truth for
 * crops, agronomy and varieties. Every consumer (planting form, Crop
 * Directory, quotation dropdown, yield estimator, AI knowledge) goes through
 * this service so the library stays the only place crop facts are written.
 */
class CropLibraryService
{
    /** Variety prepended to every crop's list when no certified variety is chosen. */
    public const GENERAL_VARIETY = 'Local / General variety';

    /** Stable key for the general variety (stored on farmer_crops.variety_key). */
    public const GENERAL_VARIETY_KEY = 'general';

    /**
     * Every library crop, in file order.
     *
     * @return array<int, array<string, mixed>>
     */
    public function all(): array
    {
        return config('crop_library.crops', []);
    }

    /**
     * @return array<string, mixed>
     */
    public function meta(): array
    {
        return config('crop_library.meta', []);
    }

    /** Human-readable source line ("Sorsogon, Bicol Region ..."). */
    public function source(): string
    {
        return (string) ($this->meta()['source'] ?? 'Sorsogon, Philippines');
    }

    /**
     * Attribution for a crop's numbers: the entry's own `source` override, or
     * the category-level source from meta.sources_by_category. This is what the
     * New Crop Batch hints cite so an estimate never reads as an opinion.
     */
    public function sourceFor(?string $cropName): string
    {
        $entry = $this->forName($cropName);

        return $entry === null ? $this->source() : $this->sourceForEntry($entry);
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    public function sourceForEntry(array $entry): string
    {
        if (empty($entry['source']) === false) {
            return (string) $entry['source'];
        }

        $category = $this->categorySource($entry);

        return is_array($category) === true ? (string) ($category['text'] ?? $this->source()) : (string) $category;
    }

    /**
     * Official page to open for a crop's citation (opens in a new tab in the
     * New Crop Batch hints). Falls back to meta.source_url, then the entry's
     * own `source_url`, then the category link.
     */
    public function sourceUrlFor(?string $cropName): string
    {
        $entry = $this->forName($cropName);

        return $entry === null ? $this->defaultSourceUrl() : $this->sourceUrlForEntry($entry);
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    public function sourceUrlForEntry(array $entry): string
    {
        if (empty($entry['source_url']) === false) {
            return (string) $entry['source_url'];
        }

        $category = $this->categorySource($entry);
        if (is_array($category) === true && empty($category['url']) === false) {
            return (string) $category['url'];
        }

        return $this->defaultSourceUrl();
    }

    /** meta.sources_by_category[category] as stored (string or {text, url}). */
    private function categorySource(array $entry): mixed
    {
        $byCategory = (array) ($this->meta()['sources_by_category'] ?? []);
        $category = (string) ($entry['category'] ?? '');

        return $byCategory[$category] ?? $this->source();
    }

    public function defaultSourceUrl(): string
    {
        return (string) ($this->meta()['source_url'] ?? 'https://buplant.da.gov.ph/production-guide/');
    }

    /**
     * Normalise a crop name for matching: lowercase, punctuation and spaces
     * removed, so "Gabi / Taro", "gabi taro" and "TARO" (an alias) all land on
     * the same entry.
     */
    public function key(string $name): string
    {
        return preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower(trim($name)))
            ?? mb_strtolower(trim($name));
    }

    /**
     * Library crops keyed by normalised name (name + aliases both point at the
     * entry's primary key).
     *
     * @return array<string, array<string, mixed>>
     */
    public function keyed(): array
    {
        $byKey = [];
        foreach ($this->all() as $entry) {
            if (empty($entry['name']) === true) {
                continue;
            }
            $key = $this->key($entry['name']);
            $byKey[$key] = $entry;

            foreach ((array) ($entry['aliases'] ?? []) as $alias) {
                $aliasKey = $this->key((string) $alias);
                if ($aliasKey !== '') {
                    $byKey[$aliasKey] = $entry;
                }
            }
        }

        return $byKey;
    }

    /**
     * Look a crop up by name or alias, case- and punctuation-insensitively.
     *
     * @return array<string, mixed>|null
     */
    public function forName(?string $name): ?array
    {
        if ($name === null || trim($name) === '') {
            return null;
        }

        return $this->keyed()[$this->key($name)] ?? null;
    }

    /**
     * Every crop name in the library, in file order.
     *
     * @return array<int, string>
     */
    public function names(): array
    {
        return array_values(array_filter(array_map(
            fn ($entry) => (string) ($entry['name'] ?? ''),
            $this->all()
        )));
    }

    /**
     * Every crop the system offers, in one list.
     *
     * The Sorsogon library is the source of truth, plus the crop types the
     * association has decision formulas of its own, so a crop the
     * association works with is never missing from a dropdown. Group labels
     * ("Vegetables", "Fruits") are not crops and are left out.
     *
     * Every crop picker in the application reads this, so the set is written
     * once and nowhere else.
     *
     * @return array<int, string>
     */
    public function offeredNames(): array
    {
        $names = $this->names();

        $formulaTypes = collect(app(CropService::class)->formulaCrops())
            ->pluck('name')
            ->map(fn ($name) => trim((string) $name))
            ->filter()
            ->unique(fn ($name) => mb_strtolower($name))
            ->values()
            ->all();

        // The words the library knows a crop by: its name and its aliases.
        $words = [];
        foreach ($this->all() as $entry) {
            $name = mb_strtolower(trim((string) ($entry['name'] ?? '')));
            if ($name !== '') {
                $words[] = $name;
            }
            foreach ((array) ($entry['aliases'] ?? []) as $alias) {
                $alias = mb_strtolower(trim((string) $alias));
                if ($alias !== '') {
                    $words[] = $alias;
                }
            }
        }

        $extra = array_values(array_filter($formulaTypes, function (string $name) use ($words) {
            $lower = mb_strtolower($name);

            foreach ($words as $word) {
                if ($lower === $word) {
                    return false;
                }
                // "Pechay (bok Choy)" is the library's "Pechay" written the
                // old way - the same crop, so it is not a second choice.
                // "Sweet Corn" is not: it is a crop of its own.
                if (preg_match('/^' . preg_quote($word, '/') . '\b(?:\s*\([^)]*\))?$/u', $lower) === 1) {
                    return false;
                }
            }

            return true;
        }));

        return array_values(array_merge($names, $extra));
    }

    /**
     * Variety options for a crop. The universal "Local / General variety"
     * default always comes first, so the Add Crop form can preselect it.
     * Unknown crops get only the default.
     *
     * @return array<int, array<string, mixed>>
     */
    public function varietiesFor(?string $cropName): array
    {
        $options = [[
            'key' => self::GENERAL_VARIETY_KEY,
            'name' => self::GENERAL_VARIETY,
            'note' => 'No certified or improved variety — local planting material.',
            'maturity_days' => null,
            'yield_kg_ha' => null,
        ]];

        $entry = $this->forName($cropName);
        if ($entry === null) {
            return $options;
        }

        foreach ((array) ($entry['varieties'] ?? []) as $variety) {
            if (empty($variety['name']) === true) {
                continue;
            }
            $options[] = [
                'key' => (string) ($variety['key'] ?? $this->key($variety['name'])),
                'name' => (string) $variety['name'],
                'note' => $variety['note'] ?? null,
                'maturity_days' => isset($variety['maturity_days']) === true ? (int) $variety['maturity_days'] : null,
                'yield_kg_ha' => isset($variety['yield_kg_ha']) === true ? (float) $variety['yield_kg_ha'] : null,
            ];
        }

        return $options;
    }

    /**
     * Display names allowed as the `variety` field for a crop (for validation).
     *
     * @return array<int, string>
     */
    public function varietyNamesFor(?string $cropName): array
    {
        return array_column($this->varietiesFor($cropName), 'name');
    }

    /**
     * One variety option by its key, or null when the crop/key is unknown.
     *
     * @return array<string, mixed>|null
     */
    public function varietyByKey(?string $cropName, ?string $varietyKey): ?array
    {
        if ($varietyKey === null || $varietyKey === '') {
            return null;
        }

        foreach ($this->varietiesFor($cropName) as $option) {
            if ($option['key'] === $varietyKey) {
                return $option;
            }
        }

        return null;
    }

    /**
     * Crop Directory rows: the old hardcoded catalog shape (name, category,
     * image, featured, planting_method, days_to_harvest, best_season, soil_type,
     * water_needs, description) plus the agronomy and varieties the page now
     * renders.
     *
     * @return array<int, array<string, mixed>>
     */
    public function directoryCrops(): array
    {
        $rows = [];

        foreach ($this->all() as $entry) {
            $varietyDetails = [];
            foreach ((array) ($entry['varieties'] ?? []) as $variety) {
                if (is_array($variety) === false) {
                    $variety = ['name' => (string) $variety];
                }

                $varietyDetails[] = array_filter([
                    'name' => $variety['name'] ?? null,
                    'note' => $variety['note'] ?? null,
                    'appearance' => $variety['appearance'] ?? null,
                    'maturity_days' => isset($variety['maturity_days']) === true ? (int) $variety['maturity_days'] : null,
                    'yield_kg_ha' => isset($variety['yield_kg_ha']) === true ? (int) $variety['yield_kg_ha'] : null,
                ], static fn ($value) => $value !== null && $value !== '');
            }

            $varieties = array_column($varietyDetails, 'name');

            $varietyText = implode(' ', array_map(
                static fn (array $variety) => trim(($variety['note'] ?? '') . ' ' . ($variety['appearance'] ?? '')),
                $varietyDetails
            ));

            $sources = [];
            foreach ((array) ($entry['sources'] ?? []) as $source) {
                if (is_string($source) === true) {
                    $sources[] = ['label' => $source];

                    continue;
                }

                $sources[] = array_filter([
                    'label' => $source['label'] ?? $source['text'] ?? null,
                    'url' => $source['url'] ?? null,
                    'file' => $source['file'] ?? null,
                    'org' => $source['org'] ?? null,
                    'year' => $source['year'] ?? null,
                ], static fn ($value) => $value !== null && $value !== '');
            }

            $searchParts = array_merge(
                [(string) $entry['name']],
                (array) ($entry['aliases'] ?? []),
                [$entry['description'] ?? ''],
                [$entry['scientific_name'] ?? ''],
                $varieties,
                [$varietyText]
            );

            $rows[] = [
                'name' => $entry['name'],
                'category' => $entry['group'] ?? 'vegetable',
                'image' => $entry['image'] ?? null,
                'featured' => (bool) ($entry['featured'] ?? false),
                'planting_method' => $entry['growing']['method'] ?? null,
                'days_to_harvest' => $entry['harvest']['days'] ?? (empty($entry['maturity_days']) === false ? $entry['maturity_days'].' days' : null),
                'best_season' => $this->seasonLabel((array) ($entry['seasons'] ?? [])),
                'planting_window' => $entry['planting_window'] ?? null,
                'soil_type' => $entry['growing']['soil'] ?? null,
                'water_needs' => $entry['growing']['water'] ?? null,
                'spacing' => $entry['growing']['spacing'] ?? null,
                'description' => $entry['description'] ?? null,
                'scientific_name' => $entry['scientific_name'] ?? null,
                'varieties' => $varieties,
                'search' => mb_strtolower(implode(' ', array_filter($searchParts))),
            ];
        }

        return $rows;
    }

    /**
     * Small agronomy block for the New Crop Batch modal info panel.
     *
     * @return array<string, mixed>|null
     */
    public function infoFor(?string $cropName): ?array
    {
        $entry = $this->forName($cropName);
        if ($entry === null) {
            return null;
        }

        return [
            'name' => $entry['name'],
            'days_to_harvest' => $entry['harvest']['days'] ?? null,
            'harvest_note' => $entry['harvest']['note'] ?? null,
            'maturity_days' => isset($entry['maturity_days']) === true ? (int) $entry['maturity_days'] : null,
            'planting_window' => $entry['planting_window'] ?? null,
            'spacing' => $entry['growing']['spacing'] ?? null,
            'method' => $entry['growing']['method'] ?? null,
            'soil' => $entry['growing']['soil'] ?? null,
            'water' => $entry['growing']['water'] ?? null,
            'yield_per_ha' => isset($entry['default_yield_per_ha']) === true ? (float) $entry['default_yield_per_ha'] : null,
            'yield_unit' => $entry['yield_unit'] ?? config('crop_library.defaults.yield_unit', 'kg'),
            'best_season' => $this->seasonLabel((array) ($entry['seasons'] ?? [])),
            'source' => $this->sourceForEntry($entry),
            'source_url' => $this->sourceUrlForEntry($entry),
        ];
    }

    /** "Wet & Dry" / "Wet season (Jun–Nov)" / "Dry season (Dec–May)". */
    public function seasonLabel(array $seasons): string
    {
        $seasons = array_values(array_intersect(['wet', 'dry'], $seasons));

        return match (true) {
            count($seasons) === 2 => 'Wet & Dry',
            $seasons === ['wet'] => 'Wet season (' . SeasonHelper::rangeLabel('wet', true) . ')',
            $seasons === ['dry'] => 'Dry season (' . SeasonHelper::rangeLabel('dry', true) . ')',
            default => 'Year-round',
        };
    }
}
