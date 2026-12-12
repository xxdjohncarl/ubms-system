<?php

namespace App\Http\Requests\Finance;

use Illuminate\Foundation\Http\FormRequest;

class ExpenseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission('finance.manage') ?? false;
    }

    public function rules(): array
    {
        return [
            'category' => ['required', 'string', 'max:80'],
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2', 'max:999999999999.99'],
            'incurred_on' => ['required', 'date_format:Y-m-d'],
            'supplier_name' => ['nullable', 'string', 'max:255'],
            'expense_number' => ['prohibited'],
            'status' => ['prohibited'],
            'recorded_by' => ['prohibited'],
        ];
    }
}
