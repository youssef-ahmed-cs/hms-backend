<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class HackClubCdnService
{
    public function upload(UploadedFile $file): string
    {
        $apiKey = config('services.hackclub_cdn.api_key');

        if (! is_string($apiKey) || $apiKey === '') {
            throw new RuntimeException('Hack Club CDN API key is not configured.');
        }

        $path = $file->getRealPath();
        $contents = is_string($path) ? file_get_contents($path) : false;

        if ($contents === false) {
            throw new RuntimeException('Unable to read the avatar file.');
        }

        try {
            $response = Http::acceptJson()
                ->withToken($apiKey)
                ->timeout(30)
                ->attach('file', $contents, $file->getClientOriginalName())
                ->post(config('services.hackclub_cdn.upload_url'))
                ->throw();
        } catch (ConnectionException|RequestException $exception) {
            throw new RuntimeException('Hack Club CDN avatar upload failed.', previous: $exception);
        }

        $url = $response->json('url');
        $host = is_string($url) ? parse_url($url, PHP_URL_HOST) : null;

        if (
            ! is_string($url)
            || parse_url($url, PHP_URL_SCHEME) !== 'https'
            || $host !== 'cdn.hackclub.com'
        ) {
            throw new RuntimeException('Hack Club CDN returned an invalid avatar URL.');
        }

        return $url;
    }
}
