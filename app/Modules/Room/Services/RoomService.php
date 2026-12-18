<?php

namespace App\Modules\Room\Services;

use App\Modules\Media\Models\Media;
use App\Modules\Room\Models\Room;
use App\Modules\Room\Models\RoomType;
use App\Modules\Room\Repositories\Contracts\RoomRepositoryInterface;
use App\Modules\Shared\Enums\RoomStatus;
use App\Services\HackClubCdnService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class RoomService
{
    public function __construct(
        private readonly RoomRepositoryInterface $rooms,
        private readonly ?HackClubCdnService $cdn = null,
    ) {}

    /**
     * @return LengthAwarePaginator<Room>
     */
    public function paginateRooms(int $perPage = 10, ?RoomStatus $status = null): LengthAwarePaginator
    {
        return Room::query()
            ->with(['roomType', 'media'])
            ->when($status, fn ($q) => $q->where('status', $status))
            ->orderBy('number')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * @return Collection<int, RoomType>
     */
    public function listRoomTypes(): Collection
    {
        return RoomType::query()->withCount('rooms')->orderBy('name')->get();
    }

    public function updateRoomStatus(int $roomId, RoomStatus $status): Room
    {
        return $this->rooms->updateStatus($roomId, $status);
    }

    /**
     * Upload one or more room images to Hack Club CDN and attach them to the room.
     *
     * @param  array<int, UploadedFile>  $files
     */
    public function uploadImages(int $roomId, array $files, bool $setFirstAsPrimary = false): Room
    {
        $room = $this->rooms->findByIdOrFail($roomId);
        $cdn = $this->cdn ?? app(HackClubCdnService::class);

        $uploads = [];
        foreach ($files as $file) {
            $uploads[] = [
                'file' => $file,
                'url' => $cdn->upload($file),
            ];
        }

        DB::transaction(function () use ($room, $uploads, $setFirstAsPrimary): void {
            $nextSortOrder = (int) ($room->media()->max('sort_order') ?? 0);
            $hasPrimary = $room->media()->where('is_primary', true)->exists();

            if ($setFirstAsPrimary) {
                $room->media()->update(['is_primary' => false]);
                $hasPrimary = false;
            }

            foreach ($uploads as $index => $upload) {
                /** @var UploadedFile $file */
                $file = $upload['file'];
                $cdnUrl = $upload['url'];
                $urlPath = parse_url($cdnUrl, PHP_URL_PATH);

                $room->media()->create([
                    'disk' => 'hackclub_cdn',
                    'collection_name' => 'images',
                    'original_name' => $file->getClientOriginalName(),
                    'file_name' => is_string($urlPath) ? basename($urlPath) : $file->getClientOriginalName(),
                    'mime_type' => $file->getMimeType(),
                    'extension' => $file->getClientOriginalExtension(),
                    'size' => $file->getSize() ?: 0,
                    'path' => $cdnUrl,
                    'url' => $cdnUrl,
                    'sort_order' => ++$nextSortOrder,
                    'is_primary' => ! $hasPrimary && $index === 0,
                    'status' => 'active',
                ]);
            }
        });

        return $room->fresh(['roomType', 'media']);
    }

    /**
     * Remove a single image belonging to the given room.
     */
    public function deleteImage(int $roomId, int $mediaId): Room
    {
        $room = $this->rooms->findByIdOrFail($roomId);
        /** @var Media $media */
        $media = $room->media()->findOrFail($mediaId);

        DB::transaction(function () use ($room, $media): void {
            $wasPrimary = (bool) $media->is_primary;
            $media->delete();

            if ($wasPrimary) {
                $room->media()->first()?->update(['is_primary' => true]);
            }
        });

        return $room->fresh(['roomType', 'media']);
    }

    /**
     * Mark one of the room's images as the primary image.
     */
    public function setPrimaryImage(int $roomId, int $mediaId): Room
    {
        $room = $this->rooms->findByIdOrFail($roomId);
        /** @var Media $media */
        $media = $room->media()->findOrFail($mediaId);

        DB::transaction(function () use ($room, $media): void {
            $room->media()->update(['is_primary' => false]);
            $media->update(['is_primary' => true]);
        });

        return $room->fresh(['roomType', 'media']);
    }
}
