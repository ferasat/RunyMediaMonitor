<?php

namespace Database\Factories;

use App\Models\ContentFile;
use App\Models\DownloadGrant;
use App\Models\DownloadRequest;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<DownloadGrant>
 */
class DownloadGrantFactory extends Factory
{
    public function definition(): array
    {
        return [
            'download_request_id' => DownloadRequest::factory(),
            'content_file_id' => function (array $attrs) {
                $request = DownloadRequest::find($attrs['download_request_id']);

                return ContentFile::create([
                    'content_id' => $request->content_id,
                    'token' => Str::random(32),
                    'path' => 'test/file.mp4',
                    'name' => 'file.mp4',
                    'kind' => 'video',
                    'size' => 1000,
                    'expires_at' => now()->addDays(7),
                ])->id;
            },
            'token' => Str::random(32),
            'expires_at' => now()->addDays(7),
        ];
    }
}
