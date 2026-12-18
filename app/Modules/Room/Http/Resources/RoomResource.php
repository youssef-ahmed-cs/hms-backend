<?php

namespace App\Modules\Room\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RoomResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'floor' => $this->floor,
            'status' => $this->status->value,
            'notes' => $this->notes,
            'room_type' => new RoomTypeResource($this->whenLoaded('roomType')),
            'primary_image' => $this->whenLoaded('media', function () {
                $primary = $this->media->firstWhere('is_primary', true) ?? $this->media->first();

                return $primary?->url ?? $primary?->full_url;
            }),
            'images' => $this->whenLoaded('media', fn () => RoomImageResource::collection($this->media)),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
