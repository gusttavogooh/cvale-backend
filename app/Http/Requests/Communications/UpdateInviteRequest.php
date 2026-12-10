<?php

namespace App\Http\Requests\Communications;

use Illuminate\Validation\Rule;

class UpdateInviteRequest extends CommunicationRequest
{
    public function rules(): array
    {
        return ['action' => ['required', Rule::in(['resend', 'revoke'])]];
    }
}
