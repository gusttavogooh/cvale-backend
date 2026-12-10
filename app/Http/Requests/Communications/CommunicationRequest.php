<?php

namespace App\Http\Requests\Communications;

use App\Models\User;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use JsonException;

abstract class CommunicationRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && $user->isAccountReady() && $user->can('manage-users');
    }

    public function validationData(): array
    {
        try {
            $body = json_decode($this->getContent(), flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->invalidJson();
        }

        if (! $this->isJson() || ! $body instanceof \stdClass) {
            $this->invalidJson();
        }

        return $this->normalize(json_decode($this->getContent(), true, flags: JSON_THROW_ON_ERROR));
    }

    protected function failedValidation(Validator $validator): never
    {
        throw new HttpResponseException(response()->json([
            'message' => 'Dados de comunicação inválidos.',
            'errors' => $validator->errors(),
        ], 400)->header('Cache-Control', 'private, no-store'));
    }

    protected function phoneRules(): array
    {
        return ['string', 'max:32', 'regex:/\A\+?[0-9()\s.-]+\z/', function (string $attribute, mixed $value, \Closure $fail): void {
            $length = strlen(preg_replace('/\D/', '', $value));
            if ($length < 10 || $length > 13) {
                $fail('Informe um telefone com 10 a 13 dígitos.');
            }
        }];
    }

    private function invalidJson(): never
    {
        throw new HttpResponseException(response()->json([
            'message' => 'Informe um objeto JSON válido.',
        ], 400)->header('Cache-Control', 'private, no-store'));
    }

    private function normalize(array $values): array
    {
        foreach ($values as $key => $value) {
            $values[$key] = is_string($value) ? trim($value) : (is_array($value) ? $this->normalize($value) : $value);
        }

        return $values;
    }
}
