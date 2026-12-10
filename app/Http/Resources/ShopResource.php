<?php

namespace App\Http\Resources;

use App\Models\Shop;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Shop
 */
class ShopResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'code' => $this->code,
            'name' => $this->name,
            'slug' => $this->slug,
            'has_branches' => $this->has_branches,
            'status' => $this->status?->value ?? $this->status,
            'currency_code' => $this->currency_code,
            'timezone' => $this->timezone,
            'owner_user_id' => $this->owner_user_id,
            'settings' => new ShopSettingResource($this->whenLoaded('settings')),
            'owner' => new UserResource($this->whenLoaded('owner')),
            'branches' => BranchResource::collection($this->whenLoaded('branches')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
