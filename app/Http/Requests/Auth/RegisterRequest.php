<?php

namespace App\Http\Requests\Auth;

use App\Services\Notification\PhoneNumberService;
use Illuminate\Foundation\Http\FormRequest;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $phoneService = app(PhoneNumberService::class);

        return [
            'name' => ['required', 'string', 'max:100'],
            'email' => [
                'required',
                'string',
                'email',
                'regex:/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/',
                'max:255',
                'unique:users,email',
            ],
            'phone' => [
                'nullable',
                'string',
                'max:20',
                function (string $attribute, mixed $value, \Closure $fail) use ($phoneService): void {
                    if ($value === null || trim((string) $value) === '') {
                        return;
                    }
                    $normalized = $phoneService->normalize((string) $value);
                    if ($normalized === null) {
                        $fail('Please enter a valid phone number.');

                        return;
                    }
                    if ($phoneService->isTakenByAnotherUser($normalized)) {
                        $fail('This phone number is already used by another account.');
                    }
                },
            ],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'role' => ['nullable', 'string', 'in:customer,store_owner'],

            'store_name' => ['required_if:role,store_owner', 'nullable', 'string', 'max:255'],
            'store_description' => ['nullable', 'string', 'max:1000'],
            'store_address' => ['nullable', 'string', 'max:255'],
            'province' => ['nullable', 'string', 'max:100'],
            'district' => ['nullable', 'string', 'max:100'],
            'commune' => ['nullable', 'string', 'max:100'],
            'google_maps_url' => ['nullable', 'url', 'max:1000'],
        ];
    }
}
