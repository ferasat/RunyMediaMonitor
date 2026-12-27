<?php

namespace App\Services;

use Illuminate\Support\Facades\Process;

/** Thin wrapper around worker/rmm_worker.py (yt-dlp / gallery-dl / instaloader). */
class MediaWorker
{
    public function discover(string $platform, string $url, int $limit): array
    {
        return $this->run(['discover', '--platform', $platform, '--url', $url, '--limit', (string) $limit]);
    }

    /**
     * @param  array{mode?: string, qualities?: list<int>}|null  $youtube
     */
    public function download(string $platform, string $url, string $outDir, ?array $youtube = null): array
    {
        $args = ['download', '--platform', $platform, '--url', $url, '--out', $outDir];
        if ($platform === 'youtube') {
            $youtube ??= app(YouTubeQualitySettings::class)->forSource(null);
            $mode = $youtube['mode'] ?? 'legacy';
            if ($mode === 'audio') {
                $args[] = '--audio-only';
            } elseif ($mode === 'qualities' && ! empty($youtube['qualities'])) {
                $args[] = '--qualities';
                $args[] = implode(',', array_map('intval', $youtube['qualities']));
            } else {
                $args[] = '--max-res';
                $args[] = (string) config('rmm.max_resolution');
            }
        } else {
            $args[] = '--max-res';
            $args[] = (string) config('rmm.max_resolution');
        }

        return $this->run($args);
    }

    public function run(array $args): array
    {
        $cfg = config('rmm.worker');
        $result = Process::timeout($cfg['timeout'])
            ->env(app(PlatformCookieStore::class)->workerEnv())
            ->run([$cfg['python'], $cfg['script'], ...$args]);
        $lines = array_values(array_filter(explode("\n", trim($result->output()))));
        $json = $lines ? json_decode(end($lines), true) : null;
        if (! is_array($json)) {
            throw new WorkerException('WORKER_CRASH', 'worker returned no JSON: '.mb_substr($result->errorOutput(), -400));
        }
        if (! ($json['ok'] ?? false)) {
            throw new WorkerException($json['code'] ?? 'FAILED', $json['error'] ?? 'unknown worker error');
        }

        return $json;
    }
}
