<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class UpdateItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('manageInventory', $this->route('location'));
    }

    public function rules(): array
    {
        return array_merge(self::sharedItemRules(), [
            // Set when the user confirms an item's stock is already in single units while giving
            // it a vendor pack size (ItemController::validatePackSizeKeepsUnits).
            'pack_size_units_confirmed' => 'nullable|boolean',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function sharedItemRules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'sku' => 'nullable|string|max:255',
            'price' => 'nullable|numeric|min:0',
            'cost' => 'nullable|numeric|min:0',
            'quantity_on_hand' => 'required|integer|min:0',
            'restock_threshold' => 'nullable|integer|min:0',
            'consumable' => 'required|boolean',
            'notes' => 'nullable|string',
            'storage_location' => 'nullable|string|max:255',
            'storage_location_ids' => 'nullable|array',
            'storage_location_ids.*' => 'exists:storage_locations,id',
            'quantity_split_by_location' => 'nullable|boolean',
            'storage_location_quantities' => 'nullable|array',
            'storage_location_quantities.*' => 'integer|min:0',
            'storage_location_thresholds' => 'nullable|array',
            'storage_location_thresholds.*' => 'nullable|integer|min:0',
            'custom_field_values' => 'nullable|array',
            'category_ids' => 'nullable|array',
            'category_ids.*' => 'exists:categories,id',
            'vendors' => 'nullable|array',
            'vendors.*.vendor_id' => 'required|exists:vendors,id',
            'vendors.*.item_number' => 'nullable|string|max:255',
            'vendors.*.vendor_sku' => 'nullable|string|max:255',
            'vendors.*.pack_size' => 'nullable|integer|min:1|max:100000',
            'vendors.*.product_link' => 'nullable|url',
            'vendors.*.preference' => 'nullable|in:preferred,discouraged',
        ];
    }
}
