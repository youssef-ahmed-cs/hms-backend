<?php

namespace App\Modules\Room\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Room\Http\Requests\StoreRoomRequest;
use App\Modules\Room\Http\Requests\UpdateRoomRequest;
use App\Modules\Room\Http\Requests\UpdateRoomStatusRequest;
use App\Modules\Room\Http\Requests\UploadRoomImagesRequest;
use App\Modules\Room\Http\Resources\RoomImageResource;
use App\Modules\Room\Http\Resources\RoomResource;
use App\Modules\Room\Http\Resources\RoomTypeResource;
use App\Modules\Room\Repositories\Contracts\RoomRepositoryInterface;
use App\Modules\Room\Services\RoomService;
use App\Modules\Shared\Enums\RoomStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class RoomController extends Controller
{
    public function __construct(
        private readonly RoomService $roomService,
        private readonly RoomRepositoryInterface $rooms,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $status = $request->query('status')
            ? RoomStatus::from($request->query('status'))
            : null;

        $perPage = (int) $request->integer('per_page', 10);
        $perPage = max(1, min(100, $perPage));

        return RoomResource::collection($this->roomService->paginateRooms($perPage, $status));
    }

    public function roomTypes(): AnonymousResourceCollection
    {
        return RoomTypeResource::collection($this->roomService->listRoomTypes());
    }

    public function store(StoreRoomRequest $request): RoomResource
    {
        $room = $this->rooms->create($request->validated());
        return new RoomResource($room->load(['roomType', 'media']));
    }

    public function show(int $room): RoomResource
    {
        return new RoomResource($this->rooms->findByIdOrFail($room));
    }

    public function update(UpdateRoomRequest $request, int $room): RoomResource
    {
        $updated = $this->rooms->update($room, $request->validated());
        return new RoomResource($updated);
    }

    public function updateStatus(UpdateRoomStatusRequest $request, int $room): RoomResource
    {
        $updated = $this->roomService->updateRoomStatus(
            $room,
            RoomStatus::from($request->validated('status')),
        );

        return new RoomResource($updated);
    }

    public function destroy(int $room): JsonResponse
    {
        $this->rooms->delete($room);
        return response()->json(['message' => 'Room deleted successfully']);
    }

    public function images(int $room): AnonymousResourceCollection
    {
        $roomModel = $this->rooms->findByIdOrFail($room);

        return RoomImageResource::collection($roomModel->media);
    }

    public function uploadImages(UploadRoomImagesRequest $request, int $room): JsonResponse
    {
        try {
            $updated = $this->roomService->uploadImages(
                $room,
                $request->uploadedImages(),
                $request->boolean('is_primary', false),
            );
        } catch (RuntimeException $exception) {
            Log::error('Room image upload failed.', [
                'room_id' => $room,
                'exception' => $exception,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Unable to upload room images right now.',
            ], 502);
        }

        return response()->json([
            'success' => true,
            'message' => 'Room images uploaded successfully.',
            'data' => new RoomResource($updated),
        ], 201);
    }

    public function setPrimaryImage(int $room, int $media): JsonResponse
    {
        $updated = $this->roomService->setPrimaryImage($room, $media);

        return response()->json([
            'success' => true,
            'message' => 'Primary room image updated successfully.',
            'data' => new RoomResource($updated),
        ]);
    }

    public function deleteImage(int $room, int $media): JsonResponse
    {
        $updated = $this->roomService->deleteImage($room, $media);

        return response()->json([
            'success' => true,
            'message' => 'Room image deleted successfully.',
            'data' => new RoomResource($updated),
        ]);
    }
}
