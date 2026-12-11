<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\DealCategory;
use App\Enums\FlyerStatus;
use App\Models\Brand;
use App\Models\Flyer;
use App\Models\FlyerItem;
use App\Models\Retailer;
use App\Support\ArabicDateHelper;
use App\Support\CairoTime;
use App\Support\DealHubBuyingGuideService;
use App\Support\R2Url;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * High-authority evergreen deal hubs:
 *
 *   /deals/oil-ghee        -> DealCategory::OilGhee
 *   /deals/detergents      -> DealCategory::Detergents
 *   /deals/dairy-cheese    -> DealCategory::DairyCheese
 *   /deals/electronics     -> DealCategory::Electronics
 *   /deals/under-100-egp   -> sale_price > 0 AND sale_price < 100 (diversified, max 6 per retailer)
 *   /one-day-offers        -> active is_one_day flyers + expired 1-day archive (last 3 days)
 *   /best-discounts        -> top 150 by discount_percent, diversified (max 5 per retailer, take 40)
 *
 * Zero-N+1: every item query eager-loads flyer.retailer + brand.
 * SQLite-safe: no DATEDIFF()/FIELD()/REGEXP, no unit_price in SQL.
 */
final class DealHubController extends Controller
{
    public function show(Request $request, string $slug): View|Response
    {
        $hub = self::hubConfig($slug);
        if ($hub === null) {
            abort(404);
        }

        $cairoToday = Carbon::today('Africa/Cairo')->toDateString();
        $year = Carbon::now('Africa/Cairo')->year;
        $baseUrl = rtrim((string) config('app.url'), '/');
        $canonical = $baseUrl.route('deals.show', ['slug' => $slug], false);
        $homeUrl = $baseUrl.'/';

        // ── Active items for this hub (zero N+1, SQLite-safe) ──
        $items = self::hubItems($hub['slug'], $cairoToday);

        $stores = $items->pluck('flyer.retailer')->unique('id')->values();
        $storeCards = $items->groupBy(fn ($item): int|string => $item->flyer->retailer_id)
            ->map(fn (Collection $group): ?FlyerItem => $group->sortByDesc('discount_percent')->first())
            ->filter()
            ->values()
            ->take(5);

        $count = $items->count();
        $storesCount = $stores->count();
        $maxDiscount = (int) ($items->max('discount_percent') ?? 0);
        $discountPhrase = $maxDiscount > 0 ? (string) $maxDiscount : 'متنوعة';

        // titleTemplate and metaDescTemplate must NOT include the site suffix (" | مجلاتنا")
        // — the layout (app.blade.php) appends it automatically.
        $title = str_replace(['{year}', '{max_discount}'], [(string) $year, $discountPhrase], $hub['titleTemplate']);
        $metaDesc = str_replace(['{year}', '{max_discount}'], [(string) $year, $discountPhrase], $hub['metaDescTemplate']);

        $topItem = $items->sortByDesc('discount_percent')->first();
        $todayAr = ArabicDateHelper::formatArabicDate(Carbon::today('Africa/Cairo'));

        // Use hub['categoryNameAr'] directly (clean, no trailing "اليوم" — avoids "اليوم اليوم" repetition).
        // NEVER use DealCategory::labels()[$hub['slug']] — $hub['slug'] has hyphens (oil-ghee),
        // while DealCategory::labels() uses underscores (oil_ghee).
        $categoryNameAr = $hub['categoryNameAr'];

        // Dynamic BLUF box (2 sentences, exact formula).
        $bluf = "تجمع هذه الصفحة أحدث عروض {$categoryNameAr} السارية اليوم في مصر بتاريخ {$todayAr}، بإجمالي {$count} منتجاً مخفضاً عبر {$storesCount} سلاسل تجارية، بخصومات تصل إلى {$maxDiscount}%.";

        // Dynamic FAQs.
        $topStoreName = $topItem?->flyer->retailer?->hub_name ?? 'المتاجر المشاركة';
        $topProductName = $topItem?->product_name ?? '—';
        $topPrice = $topItem ? number_format((float) $topItem->sale_price, 2) : '—';
        $topDiscount = $topItem ? (int) $topItem->discount_percent : 0;
        $storeList = $stores->map(fn (Retailer $r): string => $r->hub_name)->filter()->implode('، ');

        $faqItems = [
            [
                'q' => "ما هي السلاسل التي تقدم عروضاً على {$categoryNameAr} اليوم؟",
                'a' => $storeList !== '' ? "تقدم عروض {$categoryNameAr} اليوم كل من: {$storeList}، وتُحدَّد قائمة السلاسل يومياً حسب المجلات المنشورة والسارية." : "لا توجد سلاسل نشطة تقدم عروضاً على {$categoryNameAr} اليوم؛ عُد لاحقاً أو تصفح العروض العامة على الرئيسية.",
            ],
            [
                'q' => "ما هي أعلى نسبة خصم متاحة اليوم في {$categoryNameAr}؟",
                'a' => $topItem !== null
                    ? "أعلى خصم اليوم في {$categoryNameAr} هو على “{$topProductName}” بسعر {$topPrice} ج.م بخصم {$topDiscount}% من متجر {$topStoreName}."
                    : "لا توجد خصومات مسجلة اليوم على {$categoryNameAr} بعد؛ تُحدَّث الصفحة عند نزول كل مجلة جديدة.",
            ],
            [
                'q' => "هل هذه الأسعار متاحة في جميع الفروع أم أونلاين فقط؟",
                'a' => "تسري الأسعار الواردة في مجلات العروض على فروع السلسلة في الجمهورية حتى نفاذ الكمية المحددة لكل فرع، وفقًا لشروط كل متجر؛ بعض العروض قد تكون مخصصة لفروع معينة أو للطلب عبر التطبيق فقط.",
            ],
        ];

        // Latest timestamp for schema dateModified + sitemap lastmod.
        $latestTimestamp = $items->isNotEmpty()
            ? $items->max(fn (FlyerItem $i): string => max((string) ($i->updated_at ?? ''), (string) ($i->flyer->updated_at ?? '')))
            : now('Africa/Cairo')->toDateString();

        // Recently expired items (last 14 days) for the empty-state banner.
        $recentlyExpired = collect();
        if ($count === 0) {
            $q = FlyerItem::with(['flyer.retailer', 'brand'])
                ->where('sale_price', '>', 0)
                ->whereHas('flyer', function ($q) use ($cairoToday, $hub): void {
                    $q->whereIn('status', [FlyerStatus::Published, FlyerStatus::Expired])
                        ->where('valid_until', '<', $cairoToday)
                        ->where('valid_until', '>=', Carbon::today('Africa/Cairo')->subDays(14)->toDateString())
                        ->whereHas('retailer', fn ($r) => $r->where('is_active', true));
                });
            if ($hub['slug'] !== 'under-100-egp') {
                $q->where('deal_category', $hub['categoryValue']);
            }
            $recentlyExpired = $q->orderByDesc('valid_until')->limit(12)->get();
        }

        // One-day archive (last 3 days) for /one-day-offers.
        $oneDayExpired = collect();
        if ($hub['slug'] === 'one-day-offers') {
            $oneDayExpired = Flyer::with(['retailer', 'coverPage'])
                ->withCount('pages')
                ->where('status', FlyerStatus::Expired)
                ->where('is_one_day', true)
                ->where('valid_until', '>=', Carbon::today('Africa/Cairo')->subDays(3)->toDateString())
                ->where('valid_until', '<', $cairoToday)
                ->whereHas('retailer', fn ($r) => $r->where('is_active', true))
                ->latest('valid_until')
                ->limit(6)
                ->get();
        }

        // RFC 8259 single-pass JSON-LD @graph.
        $schemaGraph = self::schemaGraph(
            hub: $hub,
            canonical: $canonical,
            homeUrl: $homeUrl,
            items: $items,
            stores: $stores,
            faqItems: $faqItems,
            latestTimestamp: $latestTimestamp,
            count: $count,
        );

        $hasItems = $count > 0;
        $robots = $hasItems
            ? 'index, follow, max-image-preview:large, max-snippet:-1, max-video-preview:-1'
            : 'noindex, follow';

        $viewData = array_merge($hub, [
            'title' => $title,
            'metaDescription' => $metaDesc,
            'canonical' => $canonical,
            'homeUrl' => $homeUrl,
            'baseUrl' => $baseUrl,
            'items' => $items,
            'stores' => $stores,
            'storeCards' => $storeCards,
            'count' => $count,
            'storesCount' => $storesCount,
            'maxDiscount' => $maxDiscount,
            'bluf' => $bluf,
            'topItem' => $topItem,
            'topStoreName' => $topStoreName,
            'topProductName' => $topProductName,
            'topPrice' => $topPrice,
            'topDiscount' => $topDiscount,
            'storeList' => $storeList,
            'faqItems' => $faqItems,
            'schemaGraph' => $schemaGraph,
            'robots' => $robots,
            'hasItems' => $hasItems,
            'recentlyExpired' => $recentlyExpired,
            'oneDayExpired' => $oneDayExpired,
            'latestTimestamp' => $latestTimestamp,
            'year' => $year,
        ]);

        $wantsMarkdown = $request->header('Accept') === 'text/markdown'
            || str_contains((string) $request->header('Accept'), 'text/markdown')
            || $request->query('_fmt') === 'md'
            || $request->query('format') === 'md';

        if ($wantsMarkdown) {
            return response()
                ->view('deals.show-markdown', $viewData)
                ->header('Content-Type', 'text/markdown; charset=UTF-8')
                ->header('Vary', 'Accept')
                ->header('X-Robots-Tag', 'noindex, follow')
                ->header('Link', "<{$canonical}>; rel=\"canonical\"")
                ->header('X-Content-Type-Options', 'nosniff');
        }

        $response = response()
            ->view('deals.show', $viewData)
            ->header('Vary', 'Accept')
            ->header('Cache-Control', 'public, max-age=1800, s-maxage=86400');

        if (! $hasItems) {
            $response->header('X-Robots-Tag', 'noindex, follow');
            $response->header('Cache-Control', 'no-store');
        }

        return $response;
    }

    /**
     * /one-day-offers — active 1-day flyers + top 25 items + 3-day expired archive.
     */
    public function oneDay(Request $request): View|Response
    {
        $cairoToday = Carbon::today('Africa/Cairo')->toDateString();
        $year = Carbon::now('Africa/Cairo')->year;
        $baseUrl = rtrim((string) config('app.url'), '/');
        $canonical = $baseUrl.'/one-day-offers';
        $homeUrl = $baseUrl.'/';

        $hub = [
            'slug' => 'one-day-offers',
            'categoryValue' => null,
            'categoryNameAr' => 'عروض اليوم الواحد',
            'titleTemplate' => "عروض اليوم الواحد اليوم في مصر | كارفور وكازيون",
            'h1' => 'عروض اليوم الواحد اليوم في مصر (تخفيضات الـ 24 ساعة)',
            'metaDescTemplate' => 'عروض اليوم الواحد في مصر اليوم من كارفور وكازيون والسلاسل المشاركة — تخفيضات الـ 24 ساعة محدثة يومياً.',
            'guideKey' => 'one-day-offers',
        ];

        // Active 1-day flyers (published, valid_until >= today, is_one_day = true).
        $activeOneDayFlyers = Flyer::with(['retailer', 'coverPage'])
            ->withCount('pages')
            ->where('status', FlyerStatus::Published)
            ->where('is_one_day', true)
            ->where('valid_until', '>=', $cairoToday)
            ->whereHas('retailer', fn ($r) => $r->where('is_active', true))
            ->latest('valid_from')
            ->get();

        // Top 25 priced items inside active 1-day flyers.
        $activeFlyerIds = $activeOneDayFlyers->pluck('id');
        $items = collect();
        if ($activeFlyerIds->isNotEmpty()) {
            $items = FlyerItem::with(['flyer.retailer', 'flyer.coverPage', 'flyerPage', 'brand'])
                ->where('sale_price', '>', 0)
                ->whereIn('flyer_id', $activeFlyerIds)
                ->orderByDesc('discount_percent')
                ->limit(25)
                ->get();
        }

        $stores = $items->pluck('flyer.retailer')->unique('id')->values();
        $count = $items->count();
        $maxDiscount = (int) ($items->max('discount_percent') ?? 0);
        $todayAr = ArabicDateHelper::formatArabicDate(Carbon::today('Africa/Cairo'));
        $categoryNameAr = 'عروض اليوم الواحد';

        $bluf = "تجمع هذه الصفحة أحدث عروض اليوم الواحد السارية في مصر بتاريخ {$todayAr}، بإجمالي {$count} منتجاً مخفضاً عبر " . $stores->count() . " سلسلة تجارية، بخصومات تصل إلى {$maxDiscount}%.";

        $topItem = $items->sortByDesc('discount_percent')->first();
        $topStoreName = $topItem?->flyer->retailer?->hub_name ?? 'المتاجر المشاركة';
        $topProductName = $topItem?->product_name ?? '—';
        $topPrice = $topItem ? number_format((float) $topItem->sale_price, 2) : '—';
        $topDiscount = $topItem ? (int) $topItem->discount_percent : 0;
        $storeList = $stores->map(fn (Retailer $r): string => $r->hub_name)->filter()->implode('، ');

        $faqItems = [
            [
                'q' => 'ما هي السلاسل التي تقدم عروض اليوم الواحد اليوم؟',
                'a' => $storeList !== '' ? "تقدم عروض اليوم الواحد اليوم كل من: {$storeList}، وتختلف مواعيد النزول حسب كل سلسلة بين يومياً وأيام محددة من الأسبوع." : "لا توجد عروض يوم واحد سارية اليوم؛ تُحدَّث الصفحة عند نزول كل مجلة جديدة.",
            ],
            [
                'q' => 'ما هي أعلى نسبة خصم متاحة اليوم في عروض اليوم الواحد؟',
                'a' => $topItem !== null
                    ? "أعلى خصم اليوم هو على “{$topProductName}” بسعر {$topPrice} ج.م بخصم {$topDiscount}% من متجر {$topStoreName}."
                    : 'لا توجد خصومات مسجلة اليوم على عروض اليوم الواحد بعد.',
            ],
            [
                'q' => 'كم تستمر صلاحية عرض اليوم الواحد؟',
                'a' => 'عرض اليوم الواحد ساري فقط ليوم واحد (24 ساعة) أو حتى نفاذ الكمية، أيهما أقرب، ثم ينتهي السعر ويعود السعر العادي.',
            ],
        ];

        $latestTimestamp = $items->isNotEmpty()
            ? $items->max(fn (FlyerItem $i): string => max((string) ($i->updated_at ?? ''), (string) ($i->flyer->updated_at ?? '')))
            : now('Africa/Cairo')->toDateString();

        $schemaGraph = self::schemaGraph(
            hub: $hub,
            canonical: $canonical,
            homeUrl: $homeUrl,
            items: $items,
            stores: $stores,
            faqItems: $faqItems,
            latestTimestamp: $latestTimestamp,
            count: $count,
        );

        $hasItems = $count > 0;
        $robots = $hasItems
            ? 'index, follow, max-image-preview:large, max-snippet:-1, max-video-preview:-1'
            : 'noindex, follow';

        // Recently expired 1-day flyers (last 3 days) archive section.
        $oneDayExpired = Flyer::with(['retailer', 'coverPage'])
            ->withCount('pages')
            ->where('status', FlyerStatus::Expired)
            ->where('is_one_day', true)
            ->where('valid_until', '>=', Carbon::today('Africa/Cairo')->subDays(3)->toDateString())
            ->where('valid_until', '<', $cairoToday)
            ->whereHas('retailer', fn ($r) => $r->where('is_active', true))
            ->latest('valid_until')
            ->limit(6)
            ->get();

        $viewData = array_merge($hub, [
            'title' => $hub['titleTemplate'],
            'metaDescription' => $hub['metaDescTemplate'],
            'canonical' => $canonical,
            'homeUrl' => $homeUrl,
            'baseUrl' => $baseUrl,
            'items' => $items,
            'stores' => $stores,
            'storeCards' => collect(),
            'count' => $count,
            'storesCount' => $stores->count(),
            'maxDiscount' => $maxDiscount,
            'bluf' => $bluf,
            'topItem' => $topItem,
            'topStoreName' => $topStoreName,
            'topProductName' => $topProductName,
            'topPrice' => $topPrice,
            'topDiscount' => $topDiscount,
            'storeList' => $storeList,
            'faqItems' => $faqItems,
            'schemaGraph' => $schemaGraph,
            'robots' => $robots,
            'hasItems' => $hasItems,
            'recentlyExpired' => collect(),
            'oneDayExpired' => $oneDayExpired,
            'latestTimestamp' => $latestTimestamp,
            'year' => $year,
            'isOneDayHub' => true,
        ]);

        $wantsMarkdown = $request->header('Accept') === 'text/markdown'
            || str_contains((string) $request->header('Accept'), 'text/markdown')
            || $request->query('_fmt') === 'md'
            || $request->query('format') === 'md';

        if ($wantsMarkdown) {
            return response()
                ->view('deals.show-markdown', $viewData)
                ->header('Content-Type', 'text/markdown; charset=UTF-8')
                ->header('Vary', 'Accept')
                ->header('X-Robots-Tag', 'noindex, follow')
                ->header('Link', "<{$canonical}>; rel=\"canonical\"")
                ->header('X-Content-Type-Options', 'nosniff');
        }

        $response = response()
            ->view('deals.show', $viewData)
            ->header('Vary', 'Accept')
            ->header('Cache-Control', 'public, max-age=1800, s-maxage=86400');

        if (! $hasItems) {
            $response->header('X-Robots-Tag', 'noindex, follow');
            $response->header('Cache-Control', 'no-store');
        }

        return $response;
    }

    /**
     * /best-discounts — top 150 by discount_percent DESC, diversified so no
     * single retailer dominates (max 5 per retailer, then take 40).
     */
    public function bestDiscounts(Request $request): View|Response
    {
        $cairoToday = Carbon::today('Africa/Cairo')->toDateString();
        $year = Carbon::now('Africa/Cairo')->year;
        $baseUrl = rtrim((string) config('app.url'), '/');
        $canonical = $baseUrl.'/best-discounts';
        $homeUrl = $baseUrl.'/';

        $hub = [
            'slug' => 'best-discounts',
            'categoryValue' => null,
            'categoryNameAr' => 'أقوى التخفيضات',
            'titleTemplate' => "أقوى تخفيضات السوبرماركت في مصر اليوم (خصم حتى 50%)",
            'h1' => 'أقوى تخفيضات وخصومات السوبرماركت في مصر اليوم',
            'metaDescTemplate' => 'أقوى تخفيضات وخصومات السوبرмаркет في مصر اليوم، خصم يصل إلى 50% على عشرات السلع من كازيون وكارفور وبيم وفتحة الله. قارن ووفّر قبل الشراء.',
            'guideKey' => 'best-discounts',
        ];

        // Top 150 active items by discount_percent DESC.
        $top150 = FlyerItem::with(['flyer.retailer', 'flyer.coverPage', 'flyerPage', 'brand'])
            ->where('sale_price', '>', 0)
            ->whereNotNull('discount_percent')
            ->where('discount_percent', '>', 0)
            ->whereHas('flyer', function ($q) use ($cairoToday): void {
                $q->where('status', FlyerStatus::Published)
                    ->where('valid_until', '>=', $cairoToday)
                    ->whereHas('retailer', fn ($r) => $r->where('is_active', true));
            })
            ->orderByDesc('discount_percent')
            ->limit(150)
            ->get();

        // Diversify: group by retailer, take max 5 per retailer, sort desc, take 40.
        $items = $top150
            ->groupBy(fn (FlyerItem $i): int|string => $i->flyer->retailer_id)
            ->flatMap(fn (Collection $group): Collection => $group->take(5))
            ->sortByDesc('discount_percent')
            ->take(40)
            ->values();

        $stores = $items->pluck('flyer.retailer')->unique('id')->values();
        $count = $items->count();
        $maxDiscount = (int) ($items->max('discount_percent') ?? 0);
        $todayAr = ArabicDateHelper::formatArabicDate(Carbon::today('Africa/Cairo'));
        $categoryNameAr = 'أقوى التخفيضات';

        $bluf = "تجمع هذه الصفحة أقوى تخفيضات وخصومات السوبرماركت في مصر بتاريخ {$todayAr}، بإجمالي {$count} منتجاً مخفضاً عبر " . $stores->count() . " سلسلة تجارية، بخصومات تصل إلى {$maxDiscount}%.";

        $topItem = $items->sortByDesc('discount_percent')->first();
        $topStoreName = $topItem?->flyer->retailer?->hub_name ?? 'المتاجر المشاركة';
        $topProductName = $topItem?->product_name ?? '—';
        $topPrice = $topItem ? number_format((float) $topItem->sale_price, 2) : '—';
        $topDiscount = $topItem ? (int) $topItem->discount_percent : 0;
        $storeList = $stores->map(fn (Retailer $r): string => $r->hub_name)->filter()->implode('، ');

        $faqItems = [
            [
                'q' => 'ما هي أقوى تخفيضات السوبرماركت في مصر اليوم؟',
                'a' => $storeList !== '' ? "أقوى التخفيضات اليوم متوفرة لدى: {$storeList}، مع خصومات تبدأ من خفيفة وتصل إلى نسب كبيرة على السلع المختارة." : "لا توجد تخفيضات نشطة اليوم؛ تُحدَّد القائمة عند نزول المجلات الجديدة.",
            ],
            [
                'q' => 'ما هي أعلى نسبة خصم متاحة اليوم؟',
                'a' => $topItem !== null
                    ? "أعلى خصم اليوم على “{$topProductName}” بسعر {$topPrice} ج.م بخصم {$topDiscount}% من متجر {$topStoreName}."
                    : 'لا توجد خصومات مسجلة اليوم على أقوى التخفيضات.',
            ],
            [
                'q' => 'كيف أتأكد من أن الخصم حقيقي وليس وهمياً؟',
                'a' => 'قارن سعر العرض بسعر السلعة الدارج في نفس المتجر خلال الأسبوع الماضي، وتحقق من تاريخ الصلاحية قبل شراء الكميات الكبيرة بناءً على نسبة الخصم المعلنة فقط.',
            ],
        ];

        $latestTimestamp = $items->isNotEmpty()
            ? $items->max(fn (FlyerItem $i): string => max((string) ($i->updated_at ?? ''), (string) ($i->flyer->updated_at ?? '')))
            : now('Africa/Cairo')->toDateString();

        $schemaGraph = self::schemaGraph(
            hub: $hub,
            canonical: $canonical,
            homeUrl: $homeUrl,
            items: $items,
            stores: $stores,
            faqItems: $faqItems,
            latestTimestamp: $latestTimestamp,
            count: $count,
        );

        $hasItems = $count > 0;
        $robots = $hasItems
            ? 'index, follow, max-image-preview:large, max-snippet:-1, max-video-preview:-1'
            : 'noindex, follow';

        $viewData = array_merge($hub, [
            'title' => $hub['titleTemplate'],
            'metaDescription' => $hub['metaDescTemplate'],
            'canonical' => $canonical,
            'homeUrl' => $homeUrl,
            'baseUrl' => $baseUrl,
            'items' => $items,
            'stores' => $stores,
            'storeCards' => collect(),
            'count' => $count,
            'storesCount' => $stores->count(),
            'maxDiscount' => $maxDiscount,
            'bluf' => $bluf,
            'topItem' => $topItem,
            'topStoreName' => $topStoreName,
            'topProductName' => $topProductName,
            'topPrice' => $topPrice,
            'topDiscount' => $topDiscount,
            'storeList' => $storeList,
            'faqItems' => $faqItems,
            'schemaGraph' => $schemaGraph,
            'robots' => $robots,
            'hasItems' => $hasItems,
            'recentlyExpired' => collect(),
            'oneDayExpired' => collect(),
            'latestTimestamp' => $latestTimestamp,
            'year' => $year,
            'isBestDiscountsHub' => true,
        ]);

        $wantsMarkdown = $request->header('Accept') === 'text/markdown'
            || str_contains((string) $request->header('Accept'), 'text/markdown')
            || $request->query('_fmt') === 'md'
            || $request->query('format') === 'md';

        if ($wantsMarkdown) {
            return response()
                ->view('deals.show-markdown', $viewData)
                ->header('Content-Type', 'text/markdown; charset=UTF-8')
                ->header('Vary', 'Accept')
                ->header('X-Robots-Tag', 'noindex, follow')
                ->header('Link', "<{$canonical}>; rel=\"canonical\"")
                ->header('X-Content-Type-Options', 'nosniff');
        }

        $response = response()
            ->view('deals.show', $viewData)
            ->header('Vary', 'Accept')
            ->header('Cache-Control', 'public, max-age=1800, s-maxage=86400');

        if (! $hasItems) {
            $response->header('X-Robots-Tag', 'noindex, follow');
            $response->header('Cache-Control', 'no-store');
        }

        return $response;
    }

    // ── Private helpers ──────────────────────────────────────────────

    /**
     * Hub configuration keyed by slug.
     */
    private static function hubConfig(string $slug): ?array
    {
        $year = Carbon::now('Africa/Cairo')->year;

        return match ($slug) {
            'oil-ghee' => [
                'slug' => 'oil-ghee',
                'categoryValue' => DealCategory::OilGhee->value,
                'categoryNameAr' => DealCategory::OilGhee->label(),
                'titleTemplate' => "عروض الزيوت والسمن اليوم في السوبرماركت بمصر {$year}",
                'h1' => 'أحدث عروض الزيوت والسمن والزبدة في مصر اليوم',
                'metaDescTemplate' => "قارن أسعار وعروض الزيوت والسمن والزبدة اليوم في كازيون وكارفور وفتح الله وخير زمان بخصومات تصل إلى {max_discount}%. جدول محدث يومياً لجميع السوبرماركت في مصر.",
                'guideKey' => DealCategory::OilGhee->value,
            ],
            'detergents' => [
                'slug' => 'detergents',
                'categoryValue' => DealCategory::Detergents->value,
                'categoryNameAr' => DealCategory::Detergents->label(),
                'titleTemplate' => "عروض المنظفات ومساحيق الغسيل اليوم في مصر {$year}",
                'h1' => 'عروض المنظفات ومساحيق الغسيل والصابون في السوبرماركت اليوم',
                'metaDescTemplate' => 'قارن أسعار وعروض المنظفات ومساحيق الغسيل والصابون اليوم في كازيون وكارفور وبيم وفتحة الله بخصومات تصل إلى {max_discount}%. جدول محدث يومياً.',
                'guideKey' => DealCategory::Detergents->value,
            ],
            'dairy-cheese' => [
                'slug' => 'dairy-cheese',
                'categoryValue' => DealCategory::DairyCheese->value,
                'categoryNameAr' => DealCategory::DairyCheese->label(),
                'titleTemplate' => "عروض الجبن والألبان والزبدة اليوم في مصر {$year}",
                'h1' => 'أسعار وعروض الألبان والجبن ومنتجات الفطار اليوم في مصر',
                'metaDescTemplate' => 'قارن أسعار وعروض الألبان والجبن والزبدة اليوم في كازيون وكارفور وفتحة الله بخصومات تصل إلى {max_discount}%. جدول محدث يومياً لجميع السوبرماركت في مصر.',
                'guideKey' => DealCategory::DairyCheese->value,
            ],
            'electronics' => [
                'slug' => 'electronics',
                'categoryValue' => DealCategory::Electronics->value,
                'categoryNameAr' => DealCategory::Electronics->label(),
                'titleTemplate' => "عروض الشاشات والأجهزة الكهربائية اليوم في مصر {$year}",
                'h1' => 'أقوى تخفيضات الشاشات والأجهزة المنزلية اليوم في الهايبر ماركت',
                'metaDescTemplate' => 'قارن أسعار وعروض الشاشات والأجهزة الكهربائية والمنزلية اليوم في كازيون وكارفور ورنين وهايبر وان بخصومات تصل إلى {max_discount}%. جدول محدث يومياً.',
                'guideKey' => DealCategory::Electronics->value,
            ],
            'under-100-egp' => [
                'slug' => 'under-100-egp',
                'categoryValue' => null,
                'categoryNameAr' => 'السلع بأقل من 100 جنيه',
                'titleTemplate' => "عروض السوبرماركت بأقل من 100 جنيه اليوم في مصر {$year}",
                'h1' => 'سلع أساسية ومخفضة بأقل من 100 جنيه في عروض مصر اليوم',
                'metaDescTemplate' => 'سلع أساسية ومخفضة بأقل من 100 جنيه اليوم في كازيون وكارفور وبيم وفتحة الله. قارن الأسعار ووفّر على ميزانيتك الأسبوعية.',
                'guideKey' => 'under-100-egp',
            ],
            default => null,
        };
    }

    /**
     * Build the active item collection for a category hub.
     *
     * @return Collection<int, FlyerItem>
     */
    private static function hubItems(string $slug, string $cairoToday): Collection
    {
        $query = FlyerItem::with(['flyer.retailer', 'flyer.coverPage', 'flyerPage', 'brand'])
            ->where('sale_price', '>', 0)
            ->whereHas('flyer', function ($q) use ($cairoToday): void {
                $q->where('status', FlyerStatus::Published)
                    ->where('valid_until', '>=', $cairoToday)
                    ->whereHas('retailer', fn ($r) => $r->where('is_active', true));
            });

        if ($slug !== 'under-100-egp') {
            $query->where('deal_category', self::hubConfig($slug)['categoryValue']);
        }

        if ($slug === 'under-100-egp') {
            $query->where('sale_price', '<', 100);
            $items = $query->orderByDesc('discount_percent')->get();

            // Max 6 items per retailer so no single store monopolizes the list.
            return $items->groupBy(fn (FlyerItem $i): int|string => $i->flyer->retailer_id)
                ->flatMap(fn (Collection $group): Collection => $group->take(6))
                ->values()
                ->sortByDesc('discount_percent');
        }

        return $query->orderByDesc('discount_percent')->get();
    }

    /**
     * Build the RFC 8259 single-pass JSON-LD @graph.
     *
     * @param  array<string, mixed>  $hub
     * @param  Collection<int, FlyerItem>  $items
     * @param  Collection<int, Retailer>  $stores
     * @param  list<array{ q: string, a: string }>  $faqItems
     * @return array<string, mixed>
     */
    private static function schemaGraph(
        array $hub,
        string $canonical,
        string $homeUrl,
        Collection $items,
        Collection $stores,
        array $faqItems,
        string $latestTimestamp,
        int $count,
    ): array {
        $categoryNameAr = $hub['categoryNameAr'] ?? 'عروض';
        $hubTitle = $hub['titleTemplate'] ?? $categoryNameAr;

        $graph = [];

        // CollectionPage.
        $graph[] = [
            '@type' => 'CollectionPage',
            '@id' => $canonical.'#collectionpage',
            'url' => $canonical,
            'name' => $hubTitle,
            'dateModified' => CairoTime::toIso8601($latestTimestamp),
            'inLanguage' => 'ar-EG',
            'isPartOf' => ['@id' => $homeUrl.'#website'],
        ];

        // BreadcrumbList — uses "item" (NOT "url") per schema.org spec.
        $graph[] = [
            '@type' => 'BreadcrumbList',
            'itemListElement' => [
                [
                    '@type' => 'ListItem',
                    'position' => 1,
                    'name' => 'الرئيسية',
                    'item' => $homeUrl,
                ],
                [
                    '@type' => 'ListItem',
                    'position' => 2,
                    'name' => $categoryNameAr,
                    'item' => $canonical,
                ],
            ],
        ];

        // ItemList (top 30 items).
        $topItems = $items->take(30);
        $graph[] = [
            '@type' => 'ItemList',
            '@id' => $canonical.'#itemlist',
            'name' => "أفضل عروض {$categoryNameAr} اليوم",
            'numberOfItems' => $topItems->count(),
            'itemListElement' => $topItems->map(fn (FlyerItem $item, int $idx): array => self::buildListItem($item, $idx + 1, $canonical))->all(),
        ];

        // FAQPage.
        $graph[] = [
            '@type' => 'FAQPage',
            'mainEntity' => array_values(array_map(fn (array $f): array => [
                '@type' => 'Question',
                'name' => $f['q'],
                'acceptedAnswer' => ['@type' => 'Answer', 'text' => $f['a']],
            ], $faqItems)),
        ];

        return $graph;
    }

    /**
     * Build a single ItemList ListItem with embedded Product + Offer.
     *
     * @param  FlyerItem  $item
     * @return array<string, mixed>
     */
    private static function buildListItem(FlyerItem $item, int $position, string $canonical): array
    {
        $flyer = $item->flyer;
        $retailer = $flyer->retailer;
        $retailerName = $retailer?->hub_name ?? ($retailer?->name ?? 'المتجر');
        $retailerUrl = $retailer !== null
            ? rtrim((string) config('app.url'), '/').route('retailers.show', ['retailer' => $retailer->slug], false)
            : $canonical;

        $salePrice = (float) $item->sale_price;
        $oldPrice = (float) ($item->old_price ?? 0);
        $salePriceFormatted = number_format($salePrice, 2, '.', '');
        $oldPriceFormatted = $oldPrice > 0 ? number_format($oldPrice, 2, '.', '') : null;
        $validUntilDate = $flyer->valid_until ?? now('Africa/Cairo')->toDateString();

        // Resolve product image: flyerPage > coverPage > fallback
        $imageUrl = null;
        if ($item->flyerPage && $item->flyerPage->image_path) {
            $imageUrl = R2Url::url($item->flyerPage->image_path);
        } elseif ($flyer->coverPage && $flyer->coverPage->image_path) {
            $imageUrl = R2Url::url($flyer->coverPage->image_path);
        } else {
            $imageUrl = $homeUrl = rtrim((string) config('app.url'), '/').'/logo.webp';
        }
        // Ensure absolute HTTPS URL
        if (str_starts_with($imageUrl, '/')) {
            $imageUrl = rtrim((string) config('app.url'), '/').$imageUrl;
        }

        $validFrom = CairoTime::toIso8601($flyer->valid_from);
        $priceValidUntil = CairoTime::toIso8601($validUntilDate);
        $salePriceFormatted = number_format($salePrice, 2, '.', '');
        $validUntilAr = \Carbon\Carbon::parse($validUntilDate, 'Africa/Cairo')->locale('ar')->isoFormat('D MMMM YYYY');

        // Product description for GSC Merchant Listings
        $productDescription = "{$item->product_name} متوفر في عروض {$retailerName} بمصر بسعر {$salePriceFormatted} ج.م ساري حتى {$validUntilAr}.";

        $offer = [
            '@type' => 'Offer',
            'price' => $salePriceFormatted,
            'priceCurrency' => 'EGP',
            'priceValidUntil' => $priceValidUntil,
            'availability' => 'https://schema.org/InStock',
            'seller' => [
                '@type' => 'Organization',
                'name' => $retailerName,
                'url' => $retailerUrl,
            ],
            'itemCondition' => 'https://schema.org/NewCondition',
            'validFrom' => $validFrom,
            'hasMerchantReturnPolicy' => [
                '@type' => 'MerchantReturnPolicy',
                'applicableCountry' => 'EG',
                'returnPolicyCategory' => 'https://schema.org/MerchantReturnFiniteReturnWindow',
                'merchantReturnDays' => 14,
                'returnMethod' => 'https://schema.org/ReturnInStore',
                'returnFees' => 'https://schema.org/FreeReturn',
            ],
            'shippingDetails' => [
                '@type' => 'OfferShippingDetails',
                'shippingDestination' => [
                    '@type' => 'DefinedRegion',
                    'addressCountry' => 'EG',
                ],
                'deliveryTime' => [
                    '@type' => 'ShippingDeliveryTime',
                    'handlingTime' => [
                        '@type' => 'QuantitativeValue',
                        'minValue' => 0,
                        'maxValue' => 1,
                        'unitCode' => 'DAY',
                    ],
                    'transitTime' => [
                        '@type' => 'QuantitativeValue',
                        'minValue' => 0,
                        'maxValue' => 2,
                        'unitCode' => 'DAY',
                    ],
                ],
                'shippingRate' => [
                    '@type' => 'MonetaryAmount',
                    'value' => '0',
                    'currency' => 'EGP',
                ],
            ],
        ];

        // UnitPriceSpecification with strikethrough (old) price when on sale.
        if ($oldPrice > $salePrice) {
            $offer['priceSpecification'] = [
                '@type' => 'UnitPriceSpecification',
                'priceType' => 'https://schema.org/StrikethroughPrice',
                'price' => number_format($oldPrice, 2, '.', ''),
                'priceCurrency' => 'EGP',
                'priceValidUntil' => $priceValidUntil,
            ];
        }

        $product = [
            '@type' => 'Product',
            '@id' => $canonical.'#item-'.$item->id,
            'name' => $item->product_name,
            'description' => $productDescription,
            'image' => [$imageUrl],
            'url' => rtrim((string) config('app.url'), '/').route('flyers.show', ['slug' => $flyer->slug], false).'#item-'.$item->id,
            'offers' => $offer,
        ];

        if ($item->brand instanceof Brand && trim((string) $item->brand->name) !== '') {
            $product['brand'] = ['@type' => 'Brand', 'name' => $item->brand->name];
        }

        return [
            '@type' => 'ListItem',
            'position' => $position,
            'item' => $product,
        ];
    }
}
