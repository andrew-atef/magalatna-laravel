<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\DealCategory;

/**
 * Deterministic second layer of defense for deal category classification.
 *
 * Pure PHP: zero I/O, zero AI, zero network. Runs BEFORE any value is
 * persisted to `flyer_items.deal_category`, and guarantees the closed-set
 * DealCategory vocabulary even when Gemini misclassifies.
 *
 * Guardrails enforced here (zero semantic bleed into the deal hubs):
 *   - oil_ghee:  زيت شعر / زيت أطفال / كريم بشرة → personal_care;
 *                تونة/سردين/ماكريل/زيتون/مخلل → groceries;
 *                محرك/موتور/سيارة → other.
 *   - dairy_cheese: كريم (شعر/بشرة/يد/وجه/تفتيح/حلاقة/إزالة)، صابون,
 *                   شامبو، لوشن → personal_care.
 *   - detergents:  شامبو شعر/بلسم/كريم شعر/شاور جل/غسول وجه/معجون أسنان → personal_care.
 *   - electronics: only genuine electronics/appliance/phone/laptop signals
 *                  keep the AI label; small accessories (بطارية ريموت, لمبة)
 *                  are kept as electronics (this layer receives no price, so
 *                  the sub-50 EGP rule cannot be applied here and is
 *                  deliberately NOT a demotion to `other`).
 *
 * Anything the AI leaves missing/`other`/unrecognized is resolved by a
 * keyword-based fallback inference (شاشة/تلفزيون/غسالة/... → electronics,
 * أرز/سكر/تونة/... → groceries,シャンبو/كريم/... → personal_care, ...).
 *
 * @internal
 */
final class DealCategorySanitizer
{
    /** The closed-set vocabulary this service is allowed to return. */
    private const ALLOWED = [
        DealCategory::OilGhee->value,        // oil_ghee
        DealCategory::Detergents->value,     // detergents
        DealCategory::DairyCheese->value,    // dairy_cheese
        DealCategory::Electronics->value,    // electronics
        DealCategory::Groceries->value,      // groceries
        DealCategory::MeatPoultry->value,    // meat_poultry
        DealCategory::BeveragesSnacks->value, // beverages_snacks
        DealCategory::PersonalCare->value,   // personal_care
        DealCategory::SchoolHome->value,     // school_home
        DealCategory::Other->value,          // other
    ];

    /**
     * Sanitize an AI-suggested deal category for a product name.
     *
     * Category-specific negative guardrails override the AI first; when the
     * AI answer is missing, `other`, or unrecognized, a keyword-based
     * fallback infers a category. Always returns a member of the closed set.
     *
     * @param  string  $productName  OCR product name (Arabic, as printed/normalized).
     * @param  ?string  $aiCategory  AI-suggested deal category value, or null.
     * @return string A valid DealCategory value.
     */
    public static function sanitize(string $productName, ?string $aiCategory): string
    {
        $name = (string) preg_replace('/\s+/u', ' ', trim($productName));
        $ai = $aiCategory !== null ? trim((string) $aiCategory) : '';

        if ($ai !== '' && ! in_array($ai, self::ALLOWED, true)) {
            // Unknown AI value: ignore it and fall through to keyword inference.
            $ai = '';
        }

        // ---- Category-specific negative guardrails (AI override) ----
        if ($ai === DealCategory::OilGhee->value) {
            $override = self::guardOilGhee($name);
            if ($override !== null) {
                return $override;
            }
        } elseif ($ai === DealCategory::DairyCheese->value) {
            if (self::matches($name, '/(كريم\s*(شعر|بشرة|يد|وجه|تفتيح|حلاقة|إزالة|اساس)|صابون|شامبو|لوشن)/ui')) {
                return DealCategory::PersonalCare->value;
            }
        } elseif ($ai === DealCategory::Detergents->value) {
            if (self::matches($name, '/(شامبو\s*شعر|بلسم|كريم\s*شعر|شاور\s*جل|غسول\s*وجه|معجون\s*اسنان)/ui')) {
                return DealCategory::PersonalCare->value;
            }
        } elseif ($ai === DealCategory::Electronics->value) {
            $electronics = self::guardElectronics($name);
            if ($electronics !== null) {
                return $electronics;
            }
        }

        // ---- Fallback keyword inference when AI is missing / other ----
        if ($ai === '' || $ai === DealCategory::Other->value) {
            $inferred = self::inferFromKeywords($name);
            if ($inferred !== null) {
                return $inferred;
            }
        }

        return $ai !== '' ? $ai : DealCategory::Other->value;
    }

    /**
     * oil_ghee negative guardrail. Returns the override category, or null
     * when the product is genuinely cooking oil / ghee / butter.
     */
    private static function guardOilGhee(string $name): ?string
    {
        // Negative lookbehind keeps "زيت زيتون" (olive OIL) in oil_ghee while
        // bare table olives ("زيتون أخضر", no "زيت " prefix) fall to groceries.
        if (! self::matches($name, '/(شعر|فاتيكا|دابر|املا|أملا|بشرة|اطفال|أطفال|جونسون|تدليك|مساج|تونة|تونه|سردين|ماكريل|محرك|موتور|سيارة|(?<!زيت\s)زيتون\s*(أسود|أخضر)?|مخلل)/ui')) {
            return null;
        }

        // Canned fish / table olives / pickles are food groceries — never cooking oil.
        if (self::matches($name, '/(تونة|تونه|سردين|ماكريل|زيتون\s*(أسود|أخضر)?|مخلل)/ui')) {
            return DealCategory::Groceries->value;
        }

        // Hair oil, baby oil, skin creams, massage — personal care, never oil_ghee.
        if (self::matches($name, '/(شعر|فاتيكا|دابر|املا|أملا|بشرة|اطفال|أطفال|جونسون|تدليك|مساج)/ui')) {
            return DealCategory::PersonalCare->value;
        }

        // Motor oil / car products — not food at all.
        return DealCategory::Other->value;
    }

    /**
     * electronics negative guardrail. Returns null (keep the AI label) for
     * genuine electronics / appliances / small accessories, or `other` when
     * the name carries no electronics signal at all.
     */
    private static function guardElectronics(string $name): ?string
    {
        if (self::matches($name, '/(شاشة|تلفزيون|تليفزيون|ثلاجة|ثلاجه|غسالة|غساله|بوتاجاز|ميكروويف|قلاية|خلاط|مكنسة|مروحة|مكواة|مجفف|ماكينة\s*حلاقة|مكواة\s*شعر|سخان|هاتف|جوال|لاب توب|لابتوب|كمبيوتر|تكييف|فريزر|ديب فريزر|فرن|محمصة)/ui')) {
            return null; // genuine electronics — keep AI label
        }

        // Small electronics accessories stay electronics. The sub-50 EGP
        // rule cannot be applied here (sanitize() receives no price), so a
        // remote battery or lamp is never demoted to `other` by this layer.
        if (self::matches($name, '/(بطارية\s*ريموت|ريموت\s*(بطارية|تليفزيون|تلفزيون)|لمبة|لمبات|لمبة\s*ليد)/ui')) {
            return null; // keep electronics
        }

        return DealCategory::Other->value;
    }

    /**
     * Keyword-based fallback inference (order encodes conflict resolution:
     * personal_care before oils_ghee so زيت شعر never slips into oil_ghee).
     */
    private static function inferFromKeywords(string $name): ?string
    {
        if (self::matches($name, '/(زيت\s*شعر|زيت\s*أطفال|شامبو|بلسم|كريم\s*(شعر|بشرة|يد|وجه)|صابون|لوشن|معجون\s*أسنان|حفاضات|مزيل\s*عرق)/ui')) {
            return DealCategory::PersonalCare->value;
        }

        if (self::matches($name, '/(شاشة|تلفزيون|تليفزيون|ثلاجة|ثلاجه|غسالة|غساله|بوتاجاز|ميكروويف|قلاية|خلاط|مكنسة|مروحة|مكواة|مجفف|ماكينة\s*حلاقة|مكواة\s*شعر|سخان|هاتف|جوال|لاب توب|لابتوب|كمبيوتر|تكييف|فريزر|ديب فريزر)/ui')) {
            return DealCategory::Electronics->value;
        }

        if (self::matches($name, '/(حليب|لبن|جبن|جبنة|زبادي|رايب|قشطة|جبنتي)/ui')) {
            return DealCategory::DairyCheese->value;
        }

        if (self::matches($name, '/(مسحوق|منظفات|منظف|سائل\s*أطباق|كلور|مناديل|ورقيات|توليت|فيري|بريليون)/ui')) {
            return DealCategory::Detergents->value;
        }

        if (self::matches($name, '/(أرز|ارز|رز|سكر|دقيق|مكرونة|مكرونه|صلصه|صلصة|تونة|تونه|سردين|ماكريل|عدس|فول|ملح|(?<!زيت\s)زيتون\s*(أسود|أخضر)?|مخلل)/ui')) {
            return DealCategory::Groceries->value;
        }

        // Cooking oils / ghee / butter / margarine:
        // Any product containing (زيت | سمن | زبدة | مارجرين) that did not match
        // personal_care (زيت شعر/أطفال) or groceries (تونة/سردين بالزيت) above is oil_ghee.
        if (self::matches($name, '/(زيت|سمن|زبدة|مارجرين)/ui')) {
            return DealCategory::OilGhee->value;
        }

        if (self::matches($name, '/(شاي|قهوة|نسكافيه|عصير|مياه|مياة|بيبسي|كوكاكولا|سفن|ميرندا|بسكويت|شوكولاته|شيبس|رقائق|مربي)/ui')) {
            return DealCategory::BeveragesSnacks->value;
        }

        if (self::matches($name, '/(لحم|لحوم|دجاج|فراخ|بانيه|كفتة|كبدة|سمك|جمبري|مجمدات)/ui')) {
            return DealCategory::MeatPoultry->value;
        }

        if (self::matches($name, '/(مفروش|ملاءة|مفرش|كراسة|لوح|قلم|دفتر|حقيبة\s*مدرسية|أواني|طنجرة|مقلا|سكين|طقم\s*طهي)/ui')) {
            return DealCategory::SchoolHome->value;
        }

        return null;
    }

    private static function matches(string $haystack, string $pattern): bool
    {
        return preg_match($pattern, $haystack) === 1;
    }
}
