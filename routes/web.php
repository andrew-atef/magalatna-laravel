<?php

declare(strict_types=1);

use App\Enums\FlyerStatus;
use App\Http\Controllers\DealHubController;
use App\Http\Controllers\FlyerController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\LlmsTxtController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\RetailerController;
use App\Models\Flyer;
use App\Models\FlyerItem;
use App\Models\Retailer;
use App\Support\CairoTime;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Route;

Route::get('/', HomeController::class)->name('home');

// Static legal/informational pages — MUST be before catch-all retailer route
Route::get('/about-us', [PageController::class, 'about'])->name('pages.about');
Route::get('/privacy-policy', [PageController::class, 'privacy'])->name('pages.privacy');
Route::get('/terms-of-use', [PageController::class, 'terms'])->name('pages.terms');
Route::get('/contact-us', [PageController::class, 'contact'])->name('pages.contact');
// GSC 404 remediation is DYNAMIC: FlyerSlugRecoveryService (inside
// FlyerController::show) resolves ANY deleted/merged/unpublished legacy
// flyer slug to its surviving flyer or the retailer hub — for all past and
// future cases, zero hardcoded URLs. /flyer + /flyers legacy prefixes below
// remain essential (they predate the /offers scheme entirely).
Route::get('/offers/{slug}', [FlyerController::class, 'show'])->name('flyers.show');

// Redirect old URLs for SEO preservation
Route::get('/flyer/{slug}', fn (string $slug) => redirect()->route('flyers.show', $slug, 301));
Route::get('/flyers/{slug}', fn (string $slug) => redirect()->route('flyers.show', $slug, 301));

// Legacy retailer aliases -> canonical slugs (301 to preserve link equity)
Route::permanentRedirect('/bim', '/bimmisr');
Route::permanentRedirect('/carrefour', '/carrefouregypt');

Route::get('/llms.txt', [LlmsTxtController::class, 'index'])->name('llms.txt');

// خريطة الموقع لمحركات البحث — cached 6h, invalidated via observers (FlyerObserver::saved/deleted)
// Memory-guarded: max 300 flyers, column-selected, cover page only (no full pages hydration).
// Expired flyers are NEVER listed: their pages render noindex,follow and a
// sitemap entry would trigger "Submitted URL marked noindex" in Search Console.
Route::get('/sitemap.xml', function () {
    $xml = Cache::remember('sitemap_xml_content', 21600, function () {
        // Canonical host from config — CLI/queue/admin hosts must never poison
        // the cached <loc> values.
        $baseUrl = rtrim((string) config('app.url'), '/');

        $retailers = Retailer::where('is_active', true)
            // Retailer-hub <lastmod> comes from the Retailer::effective_lastmod
            // accessor (max of the retailer row and its latest PUBLISHED
            // flyer's updated_at) — it MOVES when a new flyer publishes or
            // when the hub row itself is edited, never frozen.
            ->get();

        $activeFlyers = Flyer::where('status', FlyerStatus::Published)
            // Published but past valid_until renders noindex — exclude as well.
            // Direct >= comparison keeps the valid_until B-Tree index usable.
            ->where('valid_until', '>=', Carbon::today('Africa/Cairo')->toDateString())
            // Inactive retailers must never leak into the sitemap: their hub
            // pages 404 and a listed flyer would point through a dead hub.
            ->whereHas('retailer', static fn ($q) => $q->where('is_active', true))
            ->select(['id', 'slug', 'retailer_id', 'title', 'updated_at'])
            ->with([
                'retailer' => static fn ($q) => $q->select(['id', 'name', 'slug', 'logo_path']),
                'pages' => static fn ($q) => $q->select(['id', 'flyer_id', 'image_path', 'page_number'])
                    ->where('page_number', 1)
                    ->orderBy('page_number')
                    ->limit(1),
            ])
            ->latest('updated_at')
            ->limit(300)
            ->get();

        // Homepage <lastmod> = latest published flyer's updated_at — NEVER now():
        // a now() lastmod on an unchanged homepage forces pointless recrawls.
        $homepageLastmod = CairoTime::toIso8601(
            (string) ($activeFlyers->first()?->getRawOriginal('updated_at') ?? now('Africa/Cairo')->format('Y-m-d H:i:s')),
        );

        $cairoToday = Carbon::today('Africa/Cairo')->toDateString();

        // Evergreen deal hub lastmods: the latest active item/flyer touch
        // per hub so search engines recrawl when taxonomy or prices change.
        $hubLastmod = static function (array $filters) use ($cairoToday): string {
            $query = FlyerItem::query()
                ->where('sale_price', '>', 0)
                ->whereHas('flyer', function ($q) use ($cairoToday): void {
                    $q->where('status', FlyerStatus::Published)
                        ->where('valid_until', '>=', $cairoToday)
                        ->whereHas('retailer', fn ($r) => $r->where('is_active', true));
                });
            foreach ($filters as $column => $value) {
                if ($column === 'sale_price_range') {
                    $query->whereBetween('sale_price', $value);
                } else {
                    $query->where($column, $value);
                }
            }
            $ts = $query->max('flyer_items.updated_at');
            if ($ts === null) {
                return now('Africa/Cairo')->subDay()->toDateString();
            }
            return CairoTime::toIso8601($ts);
        };

        $dealHubs = [
            [
                'path' => '/deals/oil-ghee',
                'lastmod' => $hubLastmod(['deal_category' => 'oil_ghee']),
            ],
            [
                'path' => '/deals/detergents',
                'lastmod' => $hubLastmod(['deal_category' => 'detergents']),
            ],
            [
                'path' => '/deals/dairy-cheese',
                'lastmod' => $hubLastmod(['deal_category' => 'dairy_cheese']),
            ],
            [
                'path' => '/deals/electronics',
                'lastmod' => $hubLastmod(['deal_category' => 'electronics']),
            ],
            [
                'path' => '/deals/under-100-egp',
                'lastmod' => $hubLastmod(['sale_price_range' => [0.01, 99.99]]),
            ],
            [
                'path' => '/one-day-offers',
                'lastmod' => $hubLastmod([]),
            ],
            [
                'path' => '/best-discounts',
                'lastmod' => $hubLastmod([]),
            ],
        ];

        return view('sitemap', [
            'baseUrl' => $baseUrl,
            'homepageLastmod' => $homepageLastmod,
            'retailers' => $retailers,
            'activeFlyers' => $activeFlyers,
            // Back-compat for older view variable name
            'flyers' => $activeFlyers,
            'dealHubs' => $dealHubs,
        ])->render();
    });

    return Response::make($xml, 200, ['Content-Type' => 'text/xml; charset=utf-8']);
})->name('sitemap');

// PWA Manifest & OneSignal Service Worker (static files, must precede catch-all)
Route::get('/manifest.webmanifest', function () {
    $manifest = file_get_contents(storage_path('app/manifest/manifest.webmanifest'));
    return response($manifest, 200, [
        'Content-Type' => 'application/manifest+json; charset=utf-8',
        'Cache-Control' => 'public, max-age=31536000, immutable',
        'X-Debug-Route' => 'hit',
    ]);
})->name('pwa.manifest');

Route::get('/OneSignalSDKWorker.js', function () {
    return response()->file(public_path('OneSignalSDKWorker.js'), [
        'Content-Type' => 'application/javascript',
        'Cache-Control' => 'public, max-age=31536000, immutable',
    ]);
})->name('onesignal.worker');

// High-authority evergreen deal hubs — MUST be declared BEFORE the
// /{retailer:slug} catch-all so /one-day-offers and /best-discounts (single
// segment) are never swallowed as retailer slugs.
Route::get('/deals/{slug}', [DealHubController::class, 'show'])->name('deals.show');
Route::get('/one-day-offers', [DealHubController::class, 'oneDay'])->name('deals.one-day');
Route::get('/best-discounts', [DealHubController::class, 'bestDiscounts'])->name('deals.best-discounts');

// Retailer Hub — SEO-optimized dedicated pages /{retailer:slug}
// MUST be last to avoid conflict with /offers/{slug}, /admin, /sitemap.xml, /about-us etc.
Route::get('/{retailer:slug}', [RetailerController::class, 'show'])
    ->where('retailer', '^(?!offers$|flyer$|flyers$|admin$|api$|storage$|up$|livewire$|build$|assets$|favicon\.ico$|sitemap\.xml$|llms\.txt$|about-us$|privacy-policy$|terms-of-use$|contact-us$|manifest\.webmanifest$|OneSignalSDKWorker\.js$).*')
    ->name('retailers.show');
