<?php

namespace App\Http\Requests\Api;

use Illuminate\Contracts\Validation\ValidationRule;

class VerifyP2pQrRequest extends BaseApiRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'qr_data' => ['required', 'string', 'max:255'],
            'receiver_code' => ['prohibited'],
            'receiver_id' => ['prohibited'],
        ];
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'qr_data.required' => 'Please scan a recipient QR code.',
            'receiver_code.prohibited' => 'P2P verification is only allowed via QR code scan.',
            'receiver_id.prohibited' => 'P2P verification is only allowed via QR code scan.',
        ];
    }
}
