<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Closed-set deal taxonomy for the evergreen deal hubs
 * (/deals/oil-ghee, /deals/detergents, /deals/dairy-cheese, ...).
 *
 * Every value persisted to `flyer_items.deal_category` MUST be one of these
 * cases. The taxonomy is enforced at three independent layers:
 *
 *   1. Gemini OCR schema — `deal_category` is a required string with
 *      `'enum' => DealCategory::values()` (GeminiVisionService::ocrSchema()).
 *   2. DealCategorySanitizer — deterministic negative regex guardrails run
 *      BEFORE any value is saved (hair oil → personal_care, never oil_ghee;
 *      tuna in oil → groceries, never oil_ghee; ...).
 *   3. SQLite — indexed `deal_category` column so hub queries can never
 *      bleed semantically between categories.
 *
 * NOTE: this vocabulary (`oil_ghee`, `detergents`, `electronics`, ...)
 * differs from the legacy `ProductDataNormalizer::CATEGORY_VALUES`
 * (`oils_ghee`, `cleaning_laundry`, ...) which feeds the old `category`
 * column only. The two columns coexist; never merge the vocabularies.
 */
enum DealCategory: string
{
    case OilGhee = 'oil_ghee';
    case Detergents = 'detergents';
    case DairyCheese = 'dairy_cheese';
    case Electronics = 'electronics';
    case Groceries = 'groceries';
    case MeatPoultry = 'meat_poultry';
    case BeveragesSnacks = 'beverages_snacks';
    case PersonalCare = 'personal_care';
    case SchoolHome = 'school_home';
    case Other = 'other';

    /**
     * @return list<string> All closed-set values, safe for Gemini responseSchema enums.
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    /**
     * @return array<string, string> value => human-readable Arabic label.
     */
    public static function labels(): array
    {
        return array_map(static fn (self $case): string => $case->label(), self::cases());
    }

    public function label(): string
    {
        return match ($this) {
            self::OilGhee => 'الزيوت والسمن والزبدة',
            self::Detergents => 'المنظفات ومساحيق الغسيل والورقيات',
            self::DairyCheese => 'الألبان والجبن ومنتجات الفطار',
            self::Electronics => 'الشاشات والأجهزة الكهربائية والمنزلية',
            self::Groceries => 'البقالة، الأرز، السكر، المكرونة، التونة، الصلصة',
            self::MeatPoultry => 'اللحوم والدواجن والمجمدات',
            self::BeveragesSnacks => 'المشروبات، الشاي، القهوة، العصائر، المقرمشات',
            self::PersonalCare => 'العناية الشخصية، الشامبو، زيت الشعر، الكريمات، الحفاضات',
            self::SchoolHome => 'أدوات مدرسية، مفروشات، أواني طهي',
            self::Other => 'أخرى',
        };
    }
}
