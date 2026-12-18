<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Room\Models\Room;
use App\Modules\Room\Models\RoomType;
use App\Modules\Shared\Enums\RoomStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RoomImagesTest extends TestCase
{
    use RefreshDatabase;

    private Room $room;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.hackclub_cdn.api_key', 'test-cdn-key');

        $admin = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($admin);

        $type = RoomType::query()->create([
            'name' => 'Deluxe Suite',
            'base_rate' => 250.00,
            'capacity' => 2,
        ]);

        $this->room = Room::query()->create([
            'room_type_id' => $type->id,
            'number' => '201',
            'floor' => 2,
            'status' => RoomStatus::Available,
        ]);
    }

    public function test_admin_can_upload_multiple_room_images_to_hackclub_cdn(): void
    {
        Http::fake([
            'https://cdn.hackclub.com/api/v4/upload' => Http::sequence()
                ->push(['url' => 'https://cdn.hackclub.com/img-1/room-front.png'], 201)
                ->push(['url' => 'https://cdn.hackclub.com/img-2/room-bath.png'], 201),
        ]);

        $response = $this->postJson("/api/v1/rooms/{$this->room->id}/images", [
            'images' => [
                UploadedFile::fake()->image('room-front.png'),
                UploadedFile::fake()->image('room-bath.png'),
            ],
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.primary_image', 'https://cdn.hackclub.com/img-1/room-front.png')
            ->assertJsonCount(2, 'data.images')
            ->assertJsonPath('data.images.0.url', 'https://cdn.hackclub.com/img-1/room-front.png')
            ->assertJsonPath('data.images.0.is_primary', true)
            ->assertJsonPath('data.images.1.url', 'https://cdn.hackclub.com/img-2/room-bath.png')
            ->assertJsonPath('data.images.1.is_primary', false);

        $this->assertDatabaseHas('media', [
            'mediable_type' => Room::class,
            'mediable_id' => $this->room->id,
            'disk' => 'hackclub_cdn',
            'collection_name' => 'images',
            'url' => 'https://cdn.hackclub.com/img-1/room-front.png',
            'is_primary' => true,
        ]);
    }

    public function test_can_append_single_image_and_switch_primary_or_delete(): void
    {
        Http::fake([
            'https://cdn.hackclub.com/api/v4/upload' => Http::sequence()
                ->push(['url' => 'https://cdn.hackclub.com/img-1/one.png'], 201)
                ->push(['url' => 'https://cdn.hackclub.com/img-2/two.png'], 201),
        ]);

        $this->postJson("/api/v1/rooms/{$this->room->id}/images", [
            'image' => UploadedFile::fake()->image('one.png'),
        ])->assertCreated();

        $secondUpload = $this->postJson("/api/v1/rooms/{$this->room->id}/images", [
            'image' => UploadedFile::fake()->image('two.png'),
        ])->assertCreated();

        $secondUpload->assertJsonCount(2, 'data.images');

        $images = Media::query()->where('mediable_id', $this->room->id)->orderBy('sort_order')->get();
        $firstId = $images[0]->id;
        $secondId = $images[1]->id;

        $this->patchJson("/api/v1/rooms/{$this->room->id}/images/{$secondId}/primary")
            ->assertOk()
            ->assertJsonPath('data.primary_image', 'https://cdn.hackclub.com/img-2/two.png');

        $this->deleteJson("/api/v1/rooms/{$this->room->id}/images/{$secondId}")
            ->assertOk()
            ->assertJsonCount(1, 'data.images')
            ->assertJsonPath('data.primary_image', 'https://cdn.hackclub.com/img-1/one.png');

        $this->assertDatabaseMissing('media', ['id' => $secondId]);
        $this->assertDatabaseHas('media', ['id' => $firstId, 'is_primary' => true]);
    }

    public function test_non_manager_cannot_upload_room_images(): void
    {
        $receptionist = User::factory()->create(['role' => 'receptionist']);
        Sanctum::actingAs($receptionist);

        $this->postJson("/api/v1/rooms/{$this->room->id}/images", [
            'image' => UploadedFile::fake()->image('room.png'),
        ])->assertForbidden();
    }

    public function test_cdn_failure_returns_502_and_persists_no_records(): void
    {
        Http::fake([
            'https://cdn.hackclub.com/api/v4/upload' => Http::response(['error' => 'upstream down'], 500),
        ]);

        $this->postJson("/api/v1/rooms/{$this->room->id}/images", [
            'image' => UploadedFile::fake()->image('room.png'),
        ])->assertStatus(502)
            ->assertJsonPath('success', false);

        $this->assertSame(0, Media::query()->where('mediable_id', $this->room->id)->count());
    }
}
