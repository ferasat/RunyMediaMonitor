<?php

namespace App\Jobs;

use App\Models\Content;
use App\Models\DownloadRequest;
use App\Services\ContentDelivery;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class DeliverContentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;          // attempts are tracked on the content row (max 3, retried on next check)

    public int $timeout = 1850;

    public function __construct(public Content $content, public ?int $downloadRequestId = null)
    {
        $this->onQueue($content->source?->isManual() ? 'manual' : 'downloads');
    }

    public function handle(ContentDelivery $delivery): void
    {
        try {
            if ($this->downloadRequestId) {
                $delivery->fulfill(DownloadRequest::findOrFail($this->downloadRequestId));
            } else {
                $delivery->deliver($this->content->fresh());
            }
        } finally {
            if ($this->content->source?->type === 'instagram' && ! app()->runningUnitTests()) {
                sleep(max(0, (int) config('rmm.instagram_pause_seconds')));
            }
        }
    }
}
