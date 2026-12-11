<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Observers\FlyerObserver;
use App\Services\CloudflareCacheService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

final class PurgeCloudflareCacheJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 30, 60];

    public int $timeout = 60;

    /**
     * @param  list<string>  $urls
     */
    public function __construct(public readonly array $urls) {}

    public function handle(CloudflareCacheService $cache): void
    {
        try {
            $urls = $this->normalize($this->urls);

            // Automatically include ALL curated deal hubs in every purge
            // payload: category assignments flow into these hub pages, so
            // they MUST be purged whenever ANY flyer is published, updated,
            // archived, or deleted (alongside flyer/retailer/homepage URLs).
            // An empty input list stays a no-op (nothing to purge).
            if ($urls !== []) {
                $urls = array_merge($urls, FlyerObserver::curatedHubUrls());
                $urls = $this->normalize($urls);
            }

            if ($urls === []) {
                Log::info('PurgeCloudflareCacheJob: No URLs to purge.');

                return;
            }

            $allChunksOk = true;
            // Cloudflare hard limit: max 30 URLs per purge API call.
            foreach (array_chunk($urls, 30) as $chunkIndex => $chunk) {
                $purged = $cache->purgeUrls($chunk);

                if (! $purged) {
                    $allChunksOk = false;
                    Log::warning('PurgeCloudflareCacheJob: Cloudflare purge chunk rejected.', [
                        'chunk' => $chunkIndex,
                        'chunk_size' => count($chunk),
                        'urls' => $chunk,
                    ]);
                }
            }

            Log::info('PurgeCloudflareCacheJob: Completed.', [
                'urls_count' => count($urls),
                'chunks' => (int) ceil(count($urls) / 30),
                'all_chunks_ok' => $allChunksOk,
            ]);
        } catch (Throwable $e) {
            Log::error('PurgeCloudflareCacheJob: Unexpected failure.', [
                'urls' => $this->urls,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            throw $e;
        }
    }

    /**
     * @param  list<string>  $urls
     * @return list<string>
     */
    private function normalize(array $urls): array
    {
        $out = [];
        foreach ($urls as $u) {
            $t = trim((string) $u);
            if ($t !== '') {
                $out[] = $t;
            }
        }

        return array_values(array_unique($out));
    }

    public function failed(Throwable $exception): void
    {
        Log::error('PurgeCloudflareCacheJob: Permanently failed.', [
            'urls' => $this->urls,
            'error' => $exception->getMessage(),
        ]);
    }
}
