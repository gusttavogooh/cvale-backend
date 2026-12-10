<?php

namespace App\Http\Requests\Communications;

use App\Models\User;
use App\Services\Communications\Brevo;
use Illuminate\Validation\Rule;

class CreateInviteRequest extends CommunicationRequest
{
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email:rfc', 'max:255'],
            'phone' => ['bail', 'nullable', 'required_unless:channel,email', ...$this->phoneRules()],
            'role' => ['required', Rule::in(User::VALID_ROLES)],
            'tenant' => ['required', 'string', 'max:255'],
            'channel' => ['required', Rule::in(Brevo::CHANNELS)],
            'templateId' => ['nullable', 'string', 'max:100'],
            'variables' => ['sometimes', 'array', 'max:100'],
            'variables.*' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
