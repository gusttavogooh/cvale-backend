<?php

namespace App\Http\Requests\Communications;

use App\Services\Communications\Brevo;
use Illuminate\Validation\Rule;

class SaveTemplateRequest extends CommunicationRequest
{
    public function rules(): array
    {
        return [
            'template' => ['required', 'array'],
            'template.id' => ['nullable', 'string', 'max:100', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._:-]*\z/'],
            'template.name' => ['required', 'string', 'max:255'],
            'template.description' => ['present', 'nullable', 'string', 'max:10000'],
            'template.channel' => ['required', Rule::in(Brevo::CHANNELS)],
            'template.category' => ['required', Rule::in(['auth', 'signup', 'invite', 'billing', 'alerts', 'transactional', 'marketing'])],
            'template.subject' => ['nullable', 'string', 'max:500'],
            'template.preheader' => ['nullable', 'string', 'max:500'],
            'template.body' => ['required', 'string', 'max:100000'],
            'template.variables' => ['present', 'array', 'list', 'max:100'],
            'template.variables.*' => ['required', 'string', 'distinct', 'max:100', 'regex:/\A[A-Za-z_][A-Za-z0-9_]*\z/'],
            'template.status' => ['required', Rule::in(['active', 'draft', 'archived'])],
        ];
    }
}
