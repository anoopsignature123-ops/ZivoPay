<?php

namespace App\Http\Resources\Api;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class P2pTransferResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $authUserId = $request->user()?->id;
        $direction = $authUserId !== null && (int) $this->sender_id === (int) $authUserId ? 'sent' : 'received';

        return [
            'id' => $this->id,
            'trx_id' => $this->trx_id,
            'direction' => $direction,
            'amount' => (float) $this->amount,
            'amount_formatted' => '₹'.number_format((float) $this->amount, 2),
            'from_wallet' => $this->from_wallet === 'deposit_wallet' ? 'fund_wallet' : $this->from_wallet,
            'remarks' => $this->remarks,
            'sender' => $this->whenLoaded('sender', fn (): array => [
                'id' => $this->sender->id,
                'name' => $this->sender->name,
                'referral_code' => $this->sender->referral_code,
                'image_url' => $this->sender->image ? asset('storage/'.$this->sender->image) : null,
            ]),
            'receiver' => $this->whenLoaded('receiver', fn (): array => [
                'id' => $this->receiver->id,
                'name' => $this->receiver->name,
                'referral_code' => $this->receiver->referral_code,
                'image_url' => $this->receiver->image ? asset('storage/'.$this->receiver->image) : null,
            ]),
            'created_at' => $this->created_at?->toIso8601String(),
            'date_formatted' => $this->created_at?->format('d M Y, h:i A'),
        ];
    }
}
