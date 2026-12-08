<?php

namespace App\Http\Requests\Pharmacy;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission('users.manage') === true && ! $this->user()->branch_access_restricted
            && $this->user()->hasPermission('branches.assign_users')
            && ($this->boolean('branch_access_restricted') || $this->user()->hasPermission('branches.assign_all'));
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:160'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'password' => ['required', 'string', 'min:8', 'max:255'],
            'is_active' => ['required', 'boolean'],
            'role_ids' => ['required', 'array', 'min:1'],
            'role_ids.*' => ['integer', Rule::exists('roles', 'id')],
            'branch_access_restricted' => ['sometimes', 'boolean', Rule::when(! config('branch_access.assignment_enabled'), Rule::in([0, '0', false]))],
            'branch_ids' => ['required_if:branch_access_restricted,1', 'array', 'min:1'],
            'branch_ids.*' => ['required', 'ulid', 'distinct', Rule::exists('branches', 'id')->where('is_active', true)],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['is_active' => $this->boolean('is_active')]);
    }
}
