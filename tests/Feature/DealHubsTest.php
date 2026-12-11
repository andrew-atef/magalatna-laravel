<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\DealCategory;
use App\Enums\FlyerStatus;
use App\Models\Flyer;
use App\Models\FlyerItem;
use App\Models\Retailer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\CreatesFixtures;
use Tests\TestCase;

final class DealHubsTest extends TestCase
{
    use CreatesFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://magalatna.com']);
    }

    private function createActiveFlyerWithItem(array $itemAttributes = [], array $flyerAttributes = []): array
    {
        $flyer = $this->createPublishedFlyer($flyerAttributes, [
            'valid_from' => now('Africa/Cairo')->subDay()->toDateString(),
            'valid_until' => now('Africa/Cairo')->addDays(7)->toDateString(),
            'status' => FlyerStatus::Published,
        ]);

        $item = $flyer->items()->create(array_merge([
            'product_name' => 'زيت عافية 1.5 لتر',
            'slug' => 'oil-'.uniqid(),
            'sale_price' => 90.50,
            'old_price' => 120.00,
            'discount_percent' => 24.58,
            'deal_category' => DealCategory::OilGhee->value,
        ], $itemAttributes));

        return ['flyer' => $flyer, 'item' => $item];
    }

    public function test_oil_ghee_hub_renders_active_items_and_full_schema(): void
    {
        $this->createActiveFlyerWithItem([
            'product_name' => 'زيت كريستال عباد الشمس 1.5 لتر',
            'deal_category' => DealCategory::OilGhee->value,
        ]);

        // A detergents item must NOT leak into the oil_ghee hub.
        $this->createActiveFlyerWithItem([
            'product_name' => 'مسحوق اريال 5 كجم',
            'deal_category' => DealCategory::Detergents->value,
            'sale_price' => 45.0,
        ], ['slug' => 'kazyon-detergents-flyer']);

        $response = $this->get('/deals/oil-ghee');

        $response->assertOk();
        $response->assertSee('عروض الزيوت والسمن اليوم في السوبرماركت بمصر');
        $response->assertSee('أحدث عروض الزيوت والسمن والزبدة في مصر اليوم');
        $response->assertSee('زيت كريستال عباد الشمس 1.5 لتر');
        // Detergents item must not appear in oil_ghee hub.
        $response->assertDontSee('مسحوق اريال 5 كجم');
        // BLUF box present.
        $response->assertSee('تجمع هذه الصفحة أحدث عروض');
        // Canonical + robots index.
        $response->assertSee('rel="canonical"', escape: false);
        $response->assertSee('https://magalatna.com/deals/oil-ghee', escape: false);
        $response->assertSee('index, follow', escape: false);

        // RFC 8259 JSON-LD @graph.
        $content = (string) $response->getContent();
        preg_match('/<script type="application\/ld\+json">(.*?)<\/script>/su', $content, $matches);
        $this->assertNotEmpty($matches, 'No JSON-LD block found');
        $decoded = json_decode($matches[1], true);
        $this->assertIsArray($decoded);
        $this->assertArrayHasKey('@graph', $decoded);
        $graphTypes = array_map(fn ($node) => $node['@type'] ?? null, $decoded['@graph']);
        $this->assertContains('CollectionPage', $graphTypes);
        $this->assertContains('BreadcrumbList', $graphTypes);
        $this->assertContains('ItemList', $graphTypes);
        $this->assertContains('FAQPage', $graphTypes);
        // Store filter pills render.
        $response->assertSee('الكل');
        // Table columns present.
        $response->assertSee('اسم السلعة');
        $response->assertSee('المتجر');
        $response->assertSee('سعر العرض');
        $response->assertSee('نسبة الخصم');
        $response->assertSee('المجلة');
        // Buying guide present.
        $response->assertSee('دليل شراء');
        // FAQs present.
        $response->assertSee('الأسئلة الشائعة عن');
    }

    public function test_category_hub_does_not_leak_across_categories(): void
    {
        $this->createActiveFlyerWithItem([
            'product_name' => 'سمن بلدي 500 جرام',
            'deal_category' => DealCategory::OilGhee->value,
        ], ['slug' => 'kazyon-oil-flyer']);

        $this->createActiveFlyerWithItem([
            'product_name' => 'جبنة رومي بيضاء',
            'deal_category' => DealCategory::DairyCheese->value,
            'sale_price' => 60.0,
        ], ['slug' => 'kazyon-dairy-flyer', 'retailer_attributes' => ['slug' => 'kazyon-dairy-retailer']]);

        $oilResponse = $this->get('/deals/oil-ghee');
        $oilResponse->assertOk();
        $oilResponse->assertSee('سمن بلدي 500 جرام');
        $oilResponse->assertDontSee('جبنة رومي بيضاء');

        $dairyResponse = $this->get('/deals/dairy-cheese');
        $dairyResponse->assertOk();
        $dairyResponse->assertSee('جبنة رومي بيضاء');
        $dairyResponse->assertDontSee('سمن بلدي 500 جرام');
    }

    public function test_under_100_egp_hub_filters_by_price(): void
    {
        $flyer = $this->createPublishedFlyer([
            'slug' => 'kazyon-under100',
        ]);
        $flyer->items()->create([
            'product_name' => 'أرز مصري 5 كجم',
            'slug' => 'rice-'.uniqid(),
            'sale_price' => 85.0,
            'old_price' => 100.0,
            'discount_percent' => 15.0,
            'deal_category' => DealCategory::Groceries->value,
        ]);
        $flyer->items()->create([
            'product_name' => 'تلفزيون 55 بوصة',
            'slug' => 'tv-'.uniqid(),
            'sale_price' => 5500.0,
            'discount_percent' => 10.0,
            'deal_category' => DealCategory::Electronics->value,
        ]);

        $response = $this->get('/deals/under-100-egp');
        $response->assertOk();
        $response->assertSee('عروض السوبرماركت بأقل من 100 جنيه');
        $response->assertSee('أرز مصري 5 كجم');
        $response->assertDontSee('تلفزيون 55 بوصة');
    }

    public function test_one_day_offers_hub_renders_active_one_day_flyers(): void
    {
        $flyer = $this->createPublishedFlyer([], [
            'slug' => 'kazyon-oneday',
            'is_one_day' => true,
            'valid_from' => now('Africa/Cairo')->toDateString(),
            'valid_until' => now('Africa/Cairo')->toDateString(),
        ]);
        $flyer->items()->create([
            'product_name' => 'بيض بلدي كرتونة',
            'slug' => 'eggs-'.uniqid(),
            'sale_price' => 95.0,
            'discount_percent' => 5.0,
            'deal_category' => DealCategory::Groceries->value,
        ]);

        $response = $this->get('/one-day-offers');
        $response->assertOk();
        $response->assertSee('عروض اليوم الواحد اليوم في مصر');
        $response->assertSee('بيض بلدي كرتونة');
    }

    public function test_best_discounts_hub_renders_diversified_items(): void
    {
        // Two different retailers, each with a high-discount item.
        $retailerB = Retailer::query()->create([
            'name' => 'كارفور مصر',
            'slug' => 'carrefour-test-'.uniqid(),
            'is_active' => true,
        ]);
        $flyerB = Flyer::query()->create([
            'retailer_id' => $retailerB->id,
            'title' => 'عروض كارفور الأسبوعية',
            'valid_from' => now('Africa/Cairo')->subDay()->toDateString(),
            'valid_until' => now('Africa/Cairo')->addDays(7)->toDateString(),
            'status' => FlyerStatus::Published,
            'total_pages' => 1,
        ]);
        $flyerB->items()->create([
            'product_name' => 'لحم مفروم 1 كجم',
            'slug' => 'meat-'.uniqid(),
            'sale_price' => 110.0,
            'old_price' => 150.0,
            'discount_percent' => 40.0,
            'deal_category' => DealCategory::MeatPoultry->value,
        ]);

        $this->createActiveFlyerWithItem([
            'product_name' => 'زيت عباد الشمس 2 لتر',
            'sale_price' => 70.0,
            'old_price' => 100.0,
            'discount_percent' => 30.0,
            'deal_category' => DealCategory::OilGhee->value,
        ]);

        $response = $this->get('/best-discounts');
        $response->assertOk();
        $response->assertSee('أقوى تخفيضات وخصومات السوبرماركت في مصر اليوم');
        $response->assertSee('لحم مفروم 1 كجم');
        $response->assertSee('زيت عباد الشمس 2 لتر');
        // Both stores appear.
        $response->assertSee('كازيون مصر');
        $response->assertSee('كارفور مصر');
    }

    public function test_empty_category_hub_renders_noindex_and_empty_state(): void
    {
        // No active items for electronics at all.
        $response = $this->get('/deals/electronics');
        $response->assertOk();
        $response->assertSee('لا توجد عروض سارية');
        $response->assertSee('الرئيسية');
        // Soft-404 protection: noindex, follow.
        $content = (string) $response->getContent();
        $this->assertStringContainsString('noindex, follow', $content);
    }

    public function test_sitemap_includes_deal_hubs(): void
    {
        $this->createActiveFlyerWithItem([
            'deal_category' => DealCategory::OilGhee->value,
        ]);

        Cache::forget('sitemap_xml_content');
        $response = $this->get('/sitemap.xml');
        $response->assertOk();
        $content = (string) $response->getContent();
        $this->assertStringContainsString('/deals/oil-ghee', $content);
        $this->assertStringContainsString('/deals/detergents', $content);
        $this->assertStringContainsString('/deals/dairy-cheese', $content);
        $this->assertStringContainsString('/deals/electronics', $content);
        $this->assertStringContainsString('/deals/under-100-egp', $content);
        $this->assertStringContainsString('/one-day-offers', $content);
        $this->assertStringContainsString('/best-discounts', $content);
        $this->assertStringContainsString('changefreq>daily', $content);
        $this->assertStringContainsString('priority>0.9', $content);
    }
}
