<?php

namespace App\Http\Requests\Api;

use Illuminate\Contracts\Validation\ValidationRule;

class P2pTransferRequest extends BaseApiRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'qr_data' => ['required_without:verification_token', 'nullable', 'string', 'max:255'],
            'verification_token' => ['required_without:qr_data', 'nullable', 'string', 'max:512'],
            'amount' => ['required', 'numeric', 'min:10', 'max:1000000'],
            'remarks' => ['nullable', 'string', 'max:255'],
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
            'qr_data.required_without' => 'Please scan a valid recipient QR code.',
            'verification_token.required_without' => 'Please verify a recipient QR code first.',
            'amount.required' => 'Please enter a transfer amount.',
            'amount.numeric' => 'Transfer amount must be a valid number.',
            'amount.min' => 'Minimum P2P transfer amount is ₹10.',
            'receiver_code.prohibited' => 'P2P transfer is only allowed via QR code scan.',
            'receiver_id.prohibited' => 'P2P transfer is only allowed via QR code scan.',
        ];
    }
}
