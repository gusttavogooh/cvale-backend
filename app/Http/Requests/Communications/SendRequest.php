<?php

namespace App\Http\Requests\Communications;

use App\Services\Communications\Brevo;
use Illuminate\Validation\Rule;

class SendRequest extends CommunicationRequest
{
    public function rules(): array
    {
        return [
            'channel' => ['required', Rule::in(Brevo::CHANNELS)],
            'recipient' => [
                'bail', 'required', 'string', 'max:255',
                ...($this->input('channel') === 'email' ? ['email:rfc'] : $this->phoneRules()),
            ],
            'subject' => ['nullable', 'string', 'max:500'],
            'text' => ['required', 'string', 'max:100000'],
            'html' => ['nullable', 'string', 'max:200000'],
            'templateId' => ['nullable', 'string', 'max:100'],
            'templateName' => ['nullable', 'string', 'max:255'],
        ];
    }
}
