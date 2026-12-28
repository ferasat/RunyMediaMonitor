<?php

namespace Database\Factories;

use App\Models\BaleMember;
use App\Models\Content;
use App\Models\DownloadRequest;
use App\Models\Source;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DownloadRequest>
 */
class DownloadRequestFactory extends Factory
{
    public function definition(): array
    {
        return [
            'bale_member_id' => BaleMember::factory()->approved(),
            'content_id' => function () {
                $source = Source::manualFor('youtube');

                return Content::create([
                    'source_id' => $source->id,
                    'external_id' => fake()->unique()->regexify('[A-Za-z0-9_-]{11}'),
                    'canonical_url' => 'https://www.youtube.com/watch?v=QM5vh0ZKvZo',
                    'status' => 'pending',
                ])->id;
            },
            'chat_id' => fn (array $attrs) => BaleMember::find($attrs['bale_member_id'])?->chat_id ?? '1',
            'via' => 'bale',
            'requested_url' => 'https://youtu.be/QM5vh0ZKvZo',
            'status' => DownloadRequest::STATUS_PENDING,
            'reused_cache' => false,
        ];
    }
}
