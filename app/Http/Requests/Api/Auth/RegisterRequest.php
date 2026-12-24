<?php

namespace App\Http\Requests\Api\Auth;

use App\Http\Requests\ApiFormRequest;
use App\Support\ApiResponse;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rules\Password;

class RegisterRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return (bool) config('auth.registration_enabled');
    }

    protected function failedAuthorization(): void
    {
        throw new HttpResponseException(ApiResponse::error('Registration is closed.', [], 403));
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::min(8)],
        ];
    }
}
