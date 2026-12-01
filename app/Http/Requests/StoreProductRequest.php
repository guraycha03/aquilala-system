<?php

namespace App\Http\Requests;

use App\Models\Product;
use App\Support\ProductFields;
use Illuminate\Foundation\Http\FormRequest;

class StoreProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // Rules live in ProductFields so the spreadsheet importer validates
        // against exactly the same definition as this form.
        return array_merge(ProductFields::rules(null, Product::MAX_IMAGES), [
            'crop_types' => ['nullable', 'array', 'max:50'],
            'crop_types.*' => ['string', 'max:255'],
        ]);
    }

    public function withValidator($validator)
    {
        $validator->after(function ($validator) {
            // Validate min rate <= max rate for fertilizer
            $min = $this->input('fertilizer_rate_min');
            $max = $this->input('fertilizer_rate_max');
            if ($min !== null && $max !== null && $min > $max) {
                $validator->errors()->add('fertilizer_rate_max', 'The maximum application rate must be greater than or equal to the minimum rate.');
            }

            $cropLibrary = app(\App\Services\CropLibraryService::class);
            foreach ((array) $this->input('crop_types', []) as $index => $cropType) {
                if ($cropLibrary->forName($cropType) === null) {
                    $validator->errors()->add("crop_types.$index", 'Select a crop type from the available list.');
                }
            }
        });
    }

    public function messages(): array
    {
        return ProductFields::messages();
    }

    public function attributes(): array
    {
        return ProductFields::attributes();
    }
}
