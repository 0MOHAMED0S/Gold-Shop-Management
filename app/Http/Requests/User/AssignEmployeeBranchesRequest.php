<?php

namespace App\Http\Requests\User;

use Illuminate\Foundation\Http\FormRequest;

class AssignEmployeeBranchesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'branches' => ['required', 'array'],
            'branches.*.branch_id' => ['required', 'integer'],
            'branches.*.is_default' => ['sometimes', 'boolean'],
            'branches.*.is_active' => ['sometimes', 'boolean'],
        ];
    }
}
