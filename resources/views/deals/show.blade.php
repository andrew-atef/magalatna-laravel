@php
    use App\Support\ArabicDateHelper;
    use App\Support\DealHubBuyingGuideService;
    use App\Support\R2Url;
    $siteName = config('app.name', 'مجلاتنا');
    $baseUrl = $baseUrl ?? rtrim((string) config('app.url'), '/');
    $homeUrl = $homeUrl ?? $baseUrl.'/';
    $canonical = $canonical ?? $baseUrl.request()->getPathInfo();
    $isOneDayHub = $isOneDayHub ?? false;
    $isBestDiscountsHub = $isBestDiscountsHub ?? false;
    $isEmpty = ! $hasItems;
    $categoryKey = $slug ?? request()->segment(2);
    // Use $categoryNameAr (clean, no trailing "اليوم") for all display — avoids "اليوم اليوم" repetition
    $categoryLabel = $categoryNameAr ?? 'عروض';
    $todayAr = ArabicDateHelper::formatArabicDate(\Carbon\Carbon::today('Africa/Cairo'));
    $r2DiskUrl = R2Url::base();
    $maxImagePreview = $hasItems
        ? 'index, follow, max-image-preview:large, max-snippet:-1, max-video-preview:-1'
        : 'noindex, follow';
@endphp

<x-layouts.app
    :meta-title="$title"
    :meta-description="$metaDescription"
    :og-title="$title"
    :og-description="$metaDescription"
    :robots="$robots"
    :canonical="$canonical"
>
    @push('schema')
        @php
            $hubOrgId = $homeUrl.'#organization';
            $hubWebsiteId = $homeUrl.'#website';

            $hubOrganization = [
                '@type' => 'Organization',
                '@id' => $hubOrgId,
                'name' => $siteName,
                'url' => $homeUrl,
                'logo' => [
                    '@type' => 'ImageObject',
                    'url' => $homeUrl.'logo.webp',
                    'width' => 140,
                    'height' => 36,
                ],
                'areaServed' => 'EG',
                'knowsAbout' => [$categoryLabel, 'عروض سوبرماركت مصر', 'تخفيضات'],
            ];
            $layoutSocialLinks = array_values(array_filter((array) config('app.social_links', [])));
            if ($layoutSocialLinks !== []) {
                $hubOrganization['sameAs'] = $layoutSocialLinks;
            }

            $hubWebsite = [
                '@type' => 'WebSite',
                '@id' => $hubWebsiteId,
                'name' => $siteName,
                'url' => $homeUrl,
                'publisher' => ['@id' => $hubOrgId],
                'potentialAction' => [
                    '@type' => 'SearchAction',
                    'target' => [
                        '@type' => 'EntryPoint',
                        'urlTemplate' => $homeUrl.'?q={search_term_string}',
                    ],
                    'query-input' => 'required name=search_term_string',
                ],
            ];
            if ($layoutSocialLinks !== []) {
                $hubWebsite['sameAs'] = $layoutSocialLinks;
            }

            $hubUnified = [
                '@context' => 'https://schema.org',
                '@graph' => array_merge([$hubOrganization, $hubWebsite], (array) $schemaGraph),
            ];
        @endphp
        <script type="application/ld+json">{!! json_encode($hubUnified, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) !!}</script>
    @endpush

    <!-- Dynamic BLUF Box (Section 1) -->
    <section class="mb-8 rounded-2xl border border-[#023b55]/15 bg-[#023b55]/5 p-6 sm:p-8 shadow-sm">
        <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
            <div>
                <h2 class="text-lg font-black text-[#023b55]">نظرة سريعة على {{ $categoryLabel }} اليوم</h2>
                <p class="mt-1.5 text-sm text-slate-600 leading-relaxed">{{ $bluf }}</p>
                <div class="mt-4 flex flex-wrap gap-2 text-xs font-bold">
                    <span class="inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 border border-[#039652]/20 bg-[#039652]/10 text-[#027a42]">
                        <span>{{ \App\Support\ArabicDateHelper::pluralizeCount($count, 'منتج', 'منتجان', 'منتجات', 'منتج') }} مخفض</span>
                    </span>
                    <span class="inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 border border-slate-200 bg-white text-[#023b55]">
                        <span>{{ \App\Support\ArabicDateHelper::pluralizeCount($storesCount, 'سلسلة', 'سلسلتان', 'سلاسل', 'سلسلة') }}</span>
                    </span>
                    @if ($maxDiscount > 0)
                        <span class="inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 border border-[#039652]/20 bg-[#039652]/10 text-[#027a42]">
                            <span>خصم حتى {{ $maxDiscount }}%</span>
                        </span>
                    @endif
                </div>
            </div>
            <div class="text-right">
                <span class="inline-block rounded-full px-3 py-1.5 text-xs font-black text-[#023b55] border border-[#023b55]/20">
                    محدث اليوم: {{ $todayAr }}
                </span>
            </div>
        </div>
    </section>

    @if ($hasItems)
        <!-- Section 2: “أفضل عرض في كل متجر الآن” Cards (3–5) -->
        <section id="store-cards" class="mb-10 scroll-mt-20">
            <div class="mb-4 flex items-center justify-between">
                <h2 class="text-lg font-black text-[#023b55]">أفضل عرض في كل متجر الآن</h2>
                <p class="text-xs text-slate-500">أعلى خصم متاح من كل سلسلة، اضغط للانتقال إلى السلعة داخل مجلة المتجر.</p>
            </div>
            <div class="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-5">
                @foreach ($storeCards as $card)
                    @php
                        $cardRetailer = $card->flyer->retailer;
                        $cardUrl = $baseUrl.route('flyers.show', ['slug' => $card->flyer->slug], false).'#item-'.$card->id;
                        $cardDiscount = $card->discount_percent ? (int) $card->discount_percent : 0;
                    @endphp
                    <a href="{{ $cardUrl }}" class="group flex flex-col rounded-2xl border border-slate-200 bg-white p-4 shadow-sm transition hover:border-[#039652]/50 hover:shadow-md" aria-label="{{ $card->product_name }} - {{ $cardRetailer->hub_name }}">
                        <div class="flex items-center justify-between gap-1.5 mb-2">
                            <span class="inline-flex items-center gap-1 rounded-full bg-[#023b55]/10 px-2 py-0.5 text-[10px] font-black text-[#023b55]">
                                {{ $cardRetailer->hub_name }}
                            </span>
                            @if ($cardDiscount > 0)
                                <span class="rounded-full bg-[#039652]/10 px-1.5 py-0.5 text-[10px] font-black text-[#027a42]">-{{ $cardDiscount }}%</span>
                            @endif
                        </div>
                        <div class="line-clamp-2 text-sm font-bold text-[#023b55] group-hover:text-[#039652] mb-2">{{ $card->product_name }}</div>
                        <div class="mt-auto pt-2 border-t border-slate-100">
                            @if ($card->old_price)
                                <div class="text-[11px] text-slate-500 line-through">{{ number_format((float) $card->old_price, 2) }} ج.م</div>
                            @endif
                            <div class="text-base font-black text-[#039652]">{{ number_format((float) $card->sale_price, 2) }} ج.م</div>
                        </div>
                    </a>
                @endforeach
            </div>
        </section>
    @endif

    <!-- Section 3: Interactive Deals Table with Client-Side Store Filter Pills -->
    <section id="deals-table" class="mb-12 scroll-mt-20">
        <div class="mb-4 flex items-center justify-between">
            <h2 class="text-lg font-black text-[#023b55]">جدول عروض {{$categoryLabel}} اليوم</h2>
            <span class="text-xs font-semibold text-slate-500">
                {{ \App\Support\ArabicDateHelper::pluralizeCount($count, 'منتج', 'منتجان', 'منتجات', 'منتج') }}
            </span>
        </div>

        <!-- Filter pills: كل | المتاجر الموجودة -->
        <div class="overflow-x-auto pb-2 mb-6 scrollbar-none" id="store-pills">
            <button type="button" data-store="all" class="shrink-0 inline-flex items-center gap-1.5 rounded-full px-4 py-2 text-xs font-bold bg-[#039652] text-white shadow-sm border-none transition">الكل</button>
            @foreach ($stores as $store)
                <button type="button" data-store="{{ $store->id }}" class="shrink-0 inline-flex items-center gap-2 rounded-full border px-3.5 py-1.5 text-xs font-bold transition border-slate-200 bg-white text-[#023b55] hover:border-[#039652]/30 hover:bg-slate-50" id="pill-{{ $store->id }}">
                    @if ($store->logo_path)
                        <img src="{{ R2Url::asset($store->logo_path) }}" alt="{{ $store->name }}" width="16" height="16" class="h-4 w-4 rounded-full object-contain border border-slate-200 bg-white">
                    @else
                        <span class="flex h-4 w-4 items-center justify-center rounded-full bg-[#023b55] text-[10px] font-black text-white">{{ mb_substr($store->name, 0, 1) }}</span>
                    @endif
                    <span>{{ $store->hub_name }}</span>
                </button>
            @endforeach
        </div>

        @if ($hasItems)
            <div class="rounded-xl border border-slate-200 bg-white shadow-sm overflow-hidden">
                <table class="w-full text-right text-sm" id="deals-table-body">
                    <thead class="border-b border-[#023b55]/10 bg-[#023b55]/5 text-[#023b55]">
                        <tr>
                            <th scope="col" class="p-3 font-bold">اسم السلعة</th>
                            <th scope="col" class="p-3 font-bold">المتجر</th>
                            <th scope="col" class="p-3 font-bold">سعر العرض</th>
                            <th scope="col" class="p-3 font-bold">السعر القديم</th>
                            <th scope="col" class="p-3 font-bold">نسبة الخصم</th>
                            <th scope="col" class="p-3 font-bold">سارٍ حتى</th>
                            <th scope="col" class="p-3 font-bold">المجلة</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($items as $item)
                            @php
                                $itemRetailer = $item->flyer->retailer;
                                $itemUrl = $baseUrl.route('flyers.show', ['slug' => $item->flyer->slug], false).'#item-'.$item->id;
                                $itemValidUntil = \Carbon\Carbon::parse($item->flyer->valid_until, 'Africa/Cairo')->format('d/m/Y');
                                $itemDiscount = $item->discount_percent ? (int) $item->discount_percent : 0;
                                $itemRowClass = 'data-store-'.$itemRetailer->id;
                            @endphp
                            <tr class="{{ $itemRowClass }} hover:bg-[#039652]/3 group" id="item-{{ $item->id }}">
                                <td class="p-3 font-medium text-slate-700">
                                    <a href="{{ $itemUrl }}" class="font-bold text-[#023b55] hover:text-[#039652] line-clamp-1 block">{{ $item->product_name }}</a>
                                </td>
                                <td class="p-3 text-slate-600">
                                    <a href="{{ $baseUrl.route('retailers.show', ['retailer' => $itemRetailer->slug], false) }}" class="font-medium text-[#023b55] hover:underline">{{ $itemRetailer->hub_name }}</a>
                                </td>
                                <td class="p-3 font-black text-[#039652]">{{ number_format((float) $item->sale_price, 2) }} ج.م</td>
                                <td class="p-3 text-slate-500 line-through">
                                    @if ($item->old_price)
                                        {{ number_format((float) $item->old_price, 2) }} ج.م
                                    @else
                                        —
                                    @endif
                                </td>
                                <td class="p-3">
                                    @if ($itemDiscount > 0)
                                        <span class="rounded-full bg-[#039652]/10 px-1.5 py-0.5 text-[11px] font-bold text-[#027a42]">-{{ $itemDiscount }}%</span>
                                    @else
                                        <span class="text-[11px] text-slate-400">—</span>
                                    @endif
                                </td>
                                <td class="p-3 text-slate-600">{{ $itemValidUntil }}</td>
                                <td class="p-3">
                                    <a href="{{ $itemUrl }}" class="text-xs font-bold text-[#039652] hover:underline">المجلة →</a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <!-- Vanilla JS store filter (zero external libraries) -->
            <script>
            (function () {
                var pills = document.querySelectorAll('#store-pills button');
                var rows = document.querySelectorAll('#deals-table-body tbody tr');
                pills.forEach(function (pill) {
                    pill.addEventListener('click', function () {
                        var target = pill.getAttribute('data-store');
                        pills.forEach(function (p) {
                            p.classList.remove('bg-[#039652]', 'text-white', 'shadow-sm');
                            p.classList.add('border-slate-200', 'bg-white', 'text-[#023b55]');
                        });
                        pill.classList.remove('border-slate-200', 'bg-white', 'text-[#023b55]');
                        pill.classList.add('bg-[#039652]', 'text-white', 'shadow-sm');
                        rows.forEach(function (row) {
                            if (target === 'all') {
                                row.style.display = '';
                            } else {
                                row.style.display = row.classList.contains('data-store-' + target) ? '' : 'none';
                            }
                        });
                    });
                });
            })();
            </script>
        @else
            <!-- Empty state -->
            <div class="rounded-2xl border border-dashed border-slate-300 bg-white p-10 sm:p-16 text-center shadow-sm">
                <div class="mx-auto flex h-14 w-14 items-center justify-center rounded-2xl bg-slate-100 text-slate-400 mb-4">
                    <svg class="h-7 w-7" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                </div>
                <h3 class="text-base font-black text-[#023b55]">لا توجد عروض سارية لـ {{ $categoryLabel }} اليوم</h3>
                <p class="mt-2 text-sm text-slate-500 max-w-md mx-auto">تُحدَّد العروض يومياً عند نزول المجلات الجديدة. عيّن الصفحة للمتابعة أو تصفح المتاجر أدناه.</p>
                <div class="mt-6 flex flex-wrap justify-center gap-3">
                    @foreach ($stores as $store)
                        <a href="{{ $baseUrl.route('retailers.show', ['retailer' => $store->slug], false) }}" class="rounded-full border border-slate-200 bg-white px-4 py-2 text-xs font-bold text-[#023b55] hover:border-[#039652]/30 hover:bg-[#039652]/10 hover:text-[#039652] transition">
                            {{ $store->hub_name }}
                        </a>
                    @endforeach
                    <a href="{{ $homeUrl }}" class="mt-4 inline-flex rounded-xl bg-[#023b55] px-5 py-2 text-xs font-black text-white hover:bg-[#039652] transition">العودة للرئيسية</a>
                </div>
            </div>
        @endif
    </section>

    @if ($hasItems && $recentlyExpired->isNotEmpty())
        <!-- Recently expired items labeled clearly -->
        <section class="mb-10 rounded-2xl border border-[#ef4444]/15 bg-[#ef4444]/5 p-6 shadow-sm">
            <h3 class="text-sm font-black text-[#ef4444]">عروض منتهية حديثاً (آخر 14 يوماً)</h3>
            <p class="mt-1 text-xs text-slate-500">هذه الأسعار انتهت صلاحيتها وتُعرض للأرشيف والمقارنة فقط.</p>
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-4 mt-4">
                @foreach ($recentlyExpired as $expired)
                    @php
                        $expRetailer = $expired->flyer->retailer;
                    @endphp
                    <div class="rounded-xl border border-slate-200 bg-white p-3 text-xs opacity-90">
                        <div class="text-[10px] font-bold text-[#ef4444] mb-1">منتهي</div>
                        <div class="line-clamp-1 font-medium text-slate-700">{{ $expired->product_name }}</div>
                        <div class="mt-1 text-slate-500">{{ $expRetailer?->hub_name }}</div>
                        <div class="text-[10px] text-slate-400">حتى {{ \Carbon\Carbon::parse($expired->flyer->valid_until, 'Africa/Cairo')->format('d/m/Y') }}</div>
                    </div>
                @endforeach
            </div>
        </section>
    @endif

    <!-- Section 4: Dedicated Evergreen Buying Guide (Section 4) -->
    <section id="buying-guide" class="mb-10 rounded-2xl border border-[#023b55]/10 bg-white p-6 sm:p-8 shadow-sm">
        <h2 class="text-lg font-black text-[#023b55] mb-3">دليل شراء {{ $categoryLabel }}</h2>
        <p class="text-sm text-slate-600 leading-relaxed max-w-2xl">{{ DealHubBuyingGuideService::guide($guideKey) }}</p>
    </section>

    <!-- Section 5: 3 Hybrid Dynamic + Static FAQs -->
    <section id="faqs" class="mb-12 rounded-2xl border border-[#023b55]/10 bg-white p-6 sm:p-8 shadow-sm">
        <h2 class="text-lg font-black text-[#023b55] mb-4">الأسئلة الشائعة عن {{ $categoryLabel }}</h2>
        <div class="space-y-4">
            @foreach ($faqItems as $faq)
                <div>
                    <h3 class="text-sm font-black text-[#023b55]">{{ $faq['q'] }}</h3>
                    <p class="mt-1 max-w-3xl text-xs leading-relaxed text-slate-600">{{ $faq['a'] }}</p>
                </div>
            @endforeach
        </div>
    </section>

    @if ($isOneDayHub && $oneDayExpired->isNotEmpty())
        <!-- One-day expired archive (last 3 days) -->
        <section id="one-day-archive" class="mb-12 rounded-2xl border border-[#ef4444]/15 bg-[#ef4444]/5 p-6 shadow-sm">
            <h2 class="text-lg font-black text-[#023b55] mb-3">أرشيف آخر 3 أيام من عروض اليوم الواحد</h2>
            <p class="mt-1 text-xs text-slate-500">مجلات اليوم الواحد التي انتهت صلاحيتها خلال آخر 3 أيام.</p>
            <div class="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-4 mt-4">
                @foreach ($oneDayExpired as $flyer)
                    @php
                        $coverPage = $flyer->coverPage;
                        $coverUrl = R2Url::cardThumb($coverPage);
                    @endphp
                    <article class="group flex flex-col overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm transition hover:shadow-md">
                        <a href="{{ $baseUrl.route('flyers.show', ['slug' => $flyer->slug], false) }}" class="relative aspect-[3/4] overflow-hidden bg-slate-100">
                            <img src="{{ $coverUrl }}" alt="{{ $flyer->title }}" width="300" height="400" loading="lazy" class="h-full w-full object-cover transition group-hover:scale-105">
                            <span class="absolute right-2 top-2 rounded-lg bg-[#ef4444] px-2 py-1 text-[10px] font-bold text-white">منتهي</span>
                        </a>
                        <div class="flex flex-1 flex-col p-3">
                            <div class="text-[10px] font-bold text-[#023b55] mb-1">{{ $flyer->retailer->hub_name }}</div>
                            <h3 class="line-clamp-2 text-sm font-bold text-[#023b55] group-hover:text-[#039652]"><a href="{{ $baseUrl.route('flyers.show', ['slug' => $flyer->slug], false) }}">{{ $flyer->title }}</a></h3>
                            <div class="mt-auto pt-2 text-[10px] text-slate-500">
                                حتى {{ \Carbon\Carbon::parse($flyer->valid_until, 'Africa/Cairo')->format('d/m/Y') }}
                            </div>
                        </div>
                    </article>
                @endforeach
            </div>
        </section>
    @endif
</x-layouts.app>

{{-- JS cache-buster note: the table filter above is pure Vanilla JS with zero external libraries. --}}
