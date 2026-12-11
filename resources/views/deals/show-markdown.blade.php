@php
    use App\Support\ArabicDateHelper;
    $baseUrl = $baseUrl ?? rtrim((string) config('app.url'), '/');
    $homeUrl = $homeUrl ?? $baseUrl.'/';
    $canonical = $canonical ?? $baseUrl.request()->getPathInfo();
    $categoryLabel = $categoryNameAr ?? 'عروض';
    $todayAr = ArabicDateHelper::formatArabicDate(\Carbon\Carbon::today('Africa/Cairo'));
@endphp

# {{ $title }}

{{ $metaDescription }}

## نظرة سريعة

{{ $bluf }}

- المنتجات المخفضة: {{ \App\Support\ArabicDateHelper::pluralizeCount($count, 'منتج', 'منتجان', 'منتجات', 'منتج') }}
- السلاسل المشاركة: {{ \App\Support\ArabicDateHelper::pluralizeCount($storesCount, 'سلسلة', 'سلسلتان', 'سلاسل', 'سلسلة') }}
- أعلى خصم: @if($maxDiscount > 0) {{ $maxDiscount }}% @else غير متاح @endif
- تاريخ التحديث: {{ $todayAr }}
- الرابط الأساسي: <{{ $canonical }}}

## أفضل عرض في كل متجر الآن

@if ($hasItems)
@foreach ($storeCards as $card)
### {{ $card->product_name }}
- المتجر: {{ $card->flyer->retailer->hub_name }}
- السعر: {{ number_format((float) $card->sale_price, 2) }} ج.م @if($card->old_price) (بدلاً من {{ number_format((float) $card->old_price, 2) }} ج.م) @endif
- الخصم: @if($card->discount_percent) -{{ (int) $card->discount_percent }}% @else — @endif
- الرابط: <{{ $baseUrl.route('flyers.show', ['slug' => $card->flyer->slug], false) }}#item-{{ $card->id }}>

@endforeach
@else
لا توجد عروض سارية لـ {{ $categoryLabel }} اليوم.
@endif

## جدول العروض

@if ($hasItems)
| اسم السلعة | المتجر | سعر العرض | السعر القديم | نسبة الخصم | سارٍ حتى | المجلة |
|---|---|---|---|---|---|---|
@foreach ($items as $item)
| {{ $item->product_name }} | {{ $item->flyer->retailer->hub_name }} | {{ number_format((float) $item->sale_price, 2) }} ج.م | @if($item->old_price) {{ number_format((float) $item->old_price, 2) }} ج.م @else — @endif | @if($item->discount_percent) -{{ (int) $item->discount_percent }}% @else — @endif | {{ \Carbon\Carbon::parse($item->flyer->valid_until, 'Africa/Cairo')->format('d/m/Y') }} | [المجلة]({{ $baseUrl.route('flyers.show', ['slug' => $item->flyer->slug], false) }}#item-{{ $item->id }}) |
@endforeach
@else
لا توجد منتجات مدرجة في الجدول اليوم.
@endif

## دليل شراء {{ $categoryLabel }}

{{ DealHubBuyingGuideService::guide($categoryKey) }}

## الأسئلة الشائعة

@foreach ($faqItems as $faq)
### {{ $faq['q'] }}

{{ $faq['a'] }}

@endforeach

@if ($isOneDayHub && $oneDayExpired->isNotEmpty())
## أرشيف آخر 3 أيام من عروض اليوم الواحد

@foreach ($oneDayExpired as $flyer)
### {{ $flyer->title }}
- المتجر: {{ $flyer->retailer->hub_name }}
- حتى: {{ \Carbon\Carbon::parse($flyer->valid_until, 'Africa/Cairo')->format('d/m/Y') }}
- الرابط: <{{ $baseUrl.route('flyers.show', ['slug' => $flyer->slug], false) }}>

@endforeach
@endif

<link rel="canonical" href="{{ $canonical }}">
