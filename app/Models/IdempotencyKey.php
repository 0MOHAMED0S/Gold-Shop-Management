<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

class IdempotencyKey extends Model
{
    use BelongsToShop;

    protected $fillable = [
        'shop_id',
        'operation_type',
        'idempotency_key',
        'request_hash',
        'status',
        'resource_type',
        'resource_id',
        'response_status',
        'response_body',
    ];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'resource_id' => 'integer',
            'response_status' => 'integer',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function decodedResponseBody(): array
    {
        $decoded = json_decode($this->response_body, true);

        return is_array($decoded) ? $decoded : [];
    }
}
