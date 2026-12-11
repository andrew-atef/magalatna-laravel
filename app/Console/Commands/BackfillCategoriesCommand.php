<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\DealCategory;
use App\Models\Flyer;
use App\Models\FlyerItem;
use App\Services\DealCategorySanitizer;
use App\Services\GeminiVisionService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * One-time backfill for the zero-hallucination deal taxonomy:
 *
 *   1. flyers.is_one_day   = valid_from..valid_until spans <= 1 day
 *      (Carbon::diffInDays() — never DATEDIFF(); SQLite-safe).
 *   2. flyer_items.deal_category for every row where it is still NULL.
 *      Products are classified in batches of 40 per Gemini TEXT call
 *      (id + product_name only → {id, deal_category} JSON), every returned
 *      item is passed through DealCategorySanitizer::sanitize() as a
 *      deterministic second layer, then written back in small DB chunks
 *      (chunk(50)) to stay inside the 840MB RAM budget.
 *
 * Use --sleep=2 to respect Gemini rate limits between batches.
 */
final class BackfillCategoriesCommand extends Command
{
    protected $signature = 'magalatna:backfill-categories
        {--sleep=2 : Seconds to sleep between Gemini batches (rate-limit respect).}';

    protected $description = 'Backfill flyer_items.deal_category (NULL rows) via Gemini text classification + deterministic sanitizer, and backfill flyers.is_one_day.';

    /** Items loaded per DB chunk — keeps memory flat on the 840MB box. */
    private const DB_CHUNK = 50;

    /** Products sent to Gemini in a single text call. */
    private const GEMINI_BATCH = 40;

    public function handle(): int
    {
        $sleep = max(0, (int) $this->option('sleep'));

        $this->backfillFlyersIsOneDay();
        $this->backfillFlyerItemsDealCategory($sleep);

        $this->info('magalatna:backfill-categories finished.');

        return Command::SUCCESS;
    }

    /**
     * Backfill flyers.is_one_day = (valid_from..valid_until <= 1 day).
     */
    private function backfillFlyersIsOneDay(): void
    {
        $updated = 0;

        Flyer::query()->orderBy('id')->chunk(500, function ($flyers) use (&$updated): void {
            foreach ($flyers as $flyer) {
                try {
                    $from = Carbon::parse($flyer->valid_from)->startOfDay();
                    $until = Carbon::parse($flyer->valid_until)->startOfDay();
                } catch (\Throwable $e) {
                    Log::warning('Skipping flyer with unparsable dates in backfill.', [
                        'flyer_id' => $flyer->id,
                        'error' => $e->getMessage(),
                    ]);

                    continue;
                }

                $isOneDay = (int) ($from->diffInDays($until) <= 1);

                if ((int) ($flyer->is_one_day ?? false) !== $isOneDay) {
                    $flyer->is_one_day = $isOneDay;
                    $flyer->saveQuietly();
                    $updated++;
                }
            }
        });

        $this->info(sprintf('flyers.is_one_day backfilled: %d updated.', $updated));
    }

    /**
     * Backfill flyer_items.deal_category where NULL.
     */
    private function backfillFlyerItemsDealCategory(int $sleep): void
    {
        $gemini = app(GeminiVisionService::class);
        $scanned = 0;
        $updated = 0;

        FlyerItem::query()->whereNull('deal_category')->orderBy('id')->chunkById(self::DB_CHUNK, function ($items) use ($gemini, $sleep, &$scanned, &$updated): void {
            $rows = $items->all();
            $scanned += count($rows);

            $namesById = [];
            foreach ($rows as $item) {
                $namesById[(int) $item->id] = (string) $item->product_name;
            }

            foreach (array_chunk($rows, self::GEMINI_BATCH) as $batch) {
                $payload = array_map(
                    static fn (FlyerItem $item): array => [
                        'id' => (int) $item->id,
                        'product_name' => (string) $item->product_name,
                    ],
                    $batch,
                );

                $classified = $this->classifyBatch($gemini, $payload);

                $updates = [];
                foreach ($classified as $candidate) {
                    $id = (int) ($candidate['id'] ?? 0);
                    if ($id === 0 || ! array_key_exists($id, $namesById)) {
                        continue;
                    }

                    $aiCategory = is_string($candidate['deal_category'] ?? null) && trim((string) $candidate['deal_category']) !== ''
                        ? trim((string) $candidate['deal_category'])
                        : null;

                    $updates[$id] = DealCategorySanitizer::sanitize($namesById[$id], $aiCategory);
                }

                if ($updates !== []) {
                    DB::transaction(function () use ($updates, &$updated): void {
                        foreach ($updates as $id => $dealCategory) {
                            FlyerItem::where('id', $id)->update(['deal_category' => $dealCategory]);
                            $updated++;
                        }
                    });
                }

                if ($sleep > 0) {
                    sleep($sleep);
                }
            }
        });

        $this->info(sprintf('flyer_items.deal_category backfilled: %d scanned, %d updated.', $scanned, $updated));
    }

    /**
     * Classify up to 40 products in ONE Gemini text call.
     *
     * @param  list<array{id: int, product_name: string}>  $payload
     * @return list<array{id: int, deal_category: string}>
     */
    private function classifyBatch(GeminiVisionService $gemini, array $payload): array
    {
        $prompt = <<<PROMPT
You classify Egyptian supermarket products into EXACTLY ONE deal category.

STRICT RULES:
- Return ONLY a raw JSON array: [{"id": <int>, "deal_category": "<value>"}, ...] — exactly one object per input id, same order, no markdown fences, no commentary.
- Allowed deal_category values (closed set, pick exactly one): oil_ghee, detergents, dairy_cheese, electronics, groceries, meat_poultry, beverages_snacks, personal_care, school_home, other.
- Cooking oil, ghee, butter, vegetable oil → oil_ghee.
- Detergents, washing powder, dish soap, bleach, paper tissues → detergents.
- Milk, cheese, yoghurt, labneh, cream → dairy_cheese.
- TVs, fridges, washers, cookers, microwaves, fans, heaters, air fryers, blenders, irons, vacuums, phones, laptops → electronics.
- Rice, sugar, flour, pasta, lentils, salt, tuna, tomato paste → groceries.
- Chicken, meat, fish, frozen foods → meat_poultry.
- Juice, tea, coffee, water, biscuits, chocolate, chips → beverages_snacks.
- Shampoo, hair oil, baby oil, skin creams, lotions, diapers → personal_care.
- School supplies, home textiles, cookware → school_home.
- Everything else → other.

CRITICAL: "زيت شعر" (hair oil), "زيت أطفال" (baby oil), and skin creams (كريم بشرة/يد) → personal_care, NEVER oil_ghee or dairy_cheese. "تونة في زيت" (canned tuna in oil) → groceries, NEVER oil_ghee. Motor oil (زيت محرك) → other, never oil_ghee.

Input JSON:
PROMPT;

        $prompt .= "\n".json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        try {
            $text = trim((string) $gemini->generatePlainText($prompt, 0.1));

            // Defensive strip of markdown fences some models emit despite instructions.
            if (str_starts_with($text, '```')) {
                $text = preg_replace('/^```(?:json)?\s*/u', '', $text);
                $text = preg_replace('/\s*```$/u', '', $text);
                $text = trim($text);
            }

            $decoded = json_decode($text, true);
            if (! is_array($decoded)) {
                throw new \RuntimeException('Gemini returned non-array for category batch.');
            }

            $out = [];
            foreach ($decoded as $row) {
                if (! is_array($row) || ! isset($row['id'])) {
                    continue;
                }

                $category = is_string($row['deal_category'] ?? null) && trim((string) $row['deal_category']) !== ''
                    ? trim((string) $row['deal_category'])
                    : DealCategory::Other->value;

                if (! in_array($category, DealCategory::values(), true)) {
                    $category = DealCategory::Other->value;
                }

                $out[] = ['id' => (int) $row['id'], 'deal_category' => $category];
            }

            return $out;
        } catch (\Throwable $e) {
            Log::warning('Gemini category batch failed — falling back to deterministic keyword inference.', [
                'count' => count($payload),
                'error' => $e->getMessage(),
            ]);

            return array_map(
                static fn (array $item): array => [
                    'id' => (int) $item['id'],
                    'deal_category' => DealCategorySanitizer::sanitize((string) $item['product_name'], null),
                ],
                $payload,
            );
        }
    }
}
