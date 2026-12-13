<?php

namespace Tests\Unit;

use App\Services\HackClubCdnService;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class HackClubCdnServiceTest extends TestCase
{
    public function test_it_uploads_the_file_using_bearer_auth_and_returns_the_cdn_url(): void
    {
        config()->set('services.hackclub_cdn.api_key', 'test-api-key');
        Http::fake([
            'https://cdn.hackclub.com/api/v4/upload' => Http::response([
                'id' => 'upload-id',
                'url' => 'https://cdn.hackclub.com/upload-id/avatar.png',
            ], 201),
        ]);

        $url = app(HackClubCdnService::class)->upload(
            UploadedFile::fake()->createWithContent('avatar.png', 'fake image bytes')
        );

        $this->assertSame('https://cdn.hackclub.com/upload-id/avatar.png', $url);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://cdn.hackclub.com/api/v4/upload'
            && $request->hasHeader('Authorization', 'Bearer test-api-key')
            && str_contains($request->body(), 'name="file"; filename="avatar.png"'));
    }

    public function test_it_rejects_uploads_when_the_cdn_key_is_not_configured(): void
    {
        config()->set('services.hackclub_cdn.api_key', null);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Hack Club CDN API key is not configured.');

        app(HackClubCdnService::class)->upload(
            UploadedFile::fake()->createWithContent('avatar.png', 'fake image bytes')
        );
    }

    public function test_it_rejects_urls_not_hosted_by_the_cdn(): void
    {
        config()->set('services.hackclub_cdn.api_key', 'test-api-key');
        Http::fake([
            'https://cdn.hackclub.com/api/v4/upload' => Http::response([
                'url' => 'https://example.com/avatar.png',
            ], 201),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Hack Club CDN returned an invalid avatar URL.');

        app(HackClubCdnService::class)->upload(
            UploadedFile::fake()->createWithContent('avatar.png', 'fake image bytes')
        );
    }
}
