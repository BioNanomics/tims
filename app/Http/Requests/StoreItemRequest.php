<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class StoreItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('manageInventory', $this->route('location'));
    }

    public function rules(): array
    {
        return UpdateItemRequest::sharedItemRules();
    }
}
