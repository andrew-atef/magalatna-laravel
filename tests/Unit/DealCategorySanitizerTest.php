<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Enums\DealCategory;
use App\Services\DealCategorySanitizer;
use Tests\TestCase;

final class DealCategorySanitizerTest extends TestCase
{
    public function test_closed_set_never_leaks(): void
    {
        $cases = [
            ['زيت شعر فاتيكا 100 مل', 'oil_ghee', DealCategory::PersonalCare],
            ['زيت أطفال جونسون 300 مل', 'oil_ghee', DealCategory::PersonalCare],
            ['كريم بشرة تفتيح 50 مل', 'oil_ghee', DealCategory::PersonalCare],
            ['تونة في زيت راكز 140 جرام', 'oil_ghee', DealCategory::Groceries],
            ['سردين في زيت', 'oil_ghee', DealCategory::Groceries],
            ['زيتون أخضر محشي', 'oil_ghee', DealCategory::Groceries],
            ['مخلل خيار', 'oil_ghee', DealCategory::Groceries],
            ['زيت محرك 5W30 ليكوي مولي', 'oil_ghee', DealCategory::Other],
            ['موتور سيارة تويوتا', 'oil_ghee', DealCategory::Other],
            ['زيت عباد الشمس 1.5 لتر', 'oil_ghee', DealCategory::OilGhee],
            ['سمن بلدي 500 جرام', 'oil_ghee', DealCategory::OilGhee],

            ['كريم بشرة', 'dairy_cheese', DealCategory::PersonalCare],
            ['لوشن أطفال', 'dairy_cheese', DealCategory::PersonalCare],
            ['صابون غار', 'dairy_cheese', DealCategory::PersonalCare],
            // The spec's dairy_cheese guardrail does not list معجون, so it is
            // NOT overridden — the AI label stands (defense-in-depth, not a
            // rewrite of the spec's enumerated patterns).
            ['معجون أسنان كولجيت', 'dairy_cheese', DealCategory::DairyCheese],
            ['جبنة رومي', 'dairy_cheese', DealCategory::DairyCheese],
            ['حليب جهينة لتر', 'dairy_cheese', DealCategory::DairyCheese],

            ['شامبو شعر', 'detergents', DealCategory::PersonalCare],
            ['بلسم ترطيب', 'detergents', DealCategory::PersonalCare],
            ['كريم شعر', 'detergents', DealCategory::PersonalCare],
            ['شاور جل', 'detergents', DealCategory::PersonalCare],
            ['غسول وجه', 'detergents', DealCategory::PersonalCare],
            ['معجون اسنان', 'detergents', DealCategory::PersonalCare],
            ['مسحوق غسيل 5 كجم', 'detergents', DealCategory::Detergents],
            ['مناديل تواليت', 'detergents', DealCategory::Detergents],

            ['شاشة سامسونج 55 بوصة 4K', 'electronics', DealCategory::Electronics],
            ['تلفزيون एल جي 65 بوصة', 'electronics', DealCategory::Electronics],
            ['ثلاجة نوفروست 14 قدم', 'electronics', DealCategory::Electronics],
            ['غسالة ملابس 8 كجم فوق أوتوماتيك', 'electronics', DealCategory::Electronics],
            ['بوتاجاز 5 شعلات', 'electronics', DealCategory::Electronics],
            ['ميكروويف 20 لتر', 'electronics', DealCategory::Electronics],
            ['قلاية هوائية 4.5 لتر', 'electronics', DealCategory::Electronics],
            ['خلاط فيليبس', 'electronics', DealCategory::Electronics],
            ['مكنسة كهربائية', 'electronics', DealCategory::Electronics],
            ['مروحة سقف', 'electronics', DealCategory::Electronics],
            ['سخان مياه', 'electronics', DealCategory::Electronics],
            ['مكواة بخار', 'electronics', DealCategory::Electronics],
            ['هاتف أيفون 15', 'electronics', DealCategory::Electronics],
            ['لاب توب ديل i7', 'electronics', DealCategory::Electronics],
            ['مجفف شعر', 'electronics', DealCategory::Electronics],
            ['ماكينة حلاقة', 'electronics', DealCategory::Electronics],
            ['بطارية ريموت AAA', 'electronics', DealCategory::Electronics],
            ['لمبة ليد 9 وات', 'electronics', DealCategory::Electronics],
            ['مروحة only', null, DealCategory::Electronics], // fallback: no AI at all
            ['غسالة اطباق', 'other', DealCategory::Electronics], // fallback: AI said other

            ['أرز مصري 5 كجم', null, DealCategory::Groceries],
            ['سكر ابيض 1 كجم', null, DealCategory::Groceries],
            ['مكرونة معكرونة', null, DealCategory::Groceries],
            ['صلصة طماطم', null, DealCategory::Groceries],
            ['تونة في زيت', null, DealCategory::Groceries],
            ['زيت زيتون Extra Virgin', null, DealCategory::OilGhee], // olive oil is cooking oil

            ['حليب طازج', null, DealCategory::DairyCheese],
            ['جبن همبور', null, DealCategory::DairyCheese],

            ['مسحوق اريال', null, DealCategory::Detergents],
            ['سائل أطباق فيري', null, DealCategory::Detergents],

            ['شاي طبقه', null, DealCategory::BeveragesSnacks],
            ['نسكافيه', null, DealCategory::BeveragesSnacks],
            ['عصير مانجو', null, DealCategory::BeveragesSnacks],

            ['دجاج بلدي', null, DealCategory::MeatPoultry],
            ['لحم بتلو', null, DealCategory::MeatPoultry],
            ['جمبري كبير', null, DealCategory::MeatPoultry],

            ['كراسة رسم', null, DealCategory::SchoolHome],
            ['ملاءة سرير', null, DealCategory::SchoolHome],
            ['طقم طهي جرانيت', null, DealCategory::SchoolHome],

            ['منتج مجهول تمامًا', null, DealCategory::Other],
            ['شيء غريب', 'invalid_value', DealCategory::Other], // unknown AI → fallback → other
            // Degenerate empty-name case is covered by
            // test_degenerate_input_keeps_the_ai_label_or_falls_back_to_other.
        ];

        foreach ($cases as [$name, $ai, $expected]) {
            $actual = DealCategorySanitizer::sanitize($name, $ai);
            $this->assertSame(
                $expected->value,
                $actual,
                "sanitize({$name}, {$ai}) should be {$expected->value}",
            );
            $this->assertContains($actual, DealCategory::values());
        }
    }

    public function test_personal_care_outranks_oils_ghee_on_shared_zit_token(): void
    {
        // "زيت" alone is ambiguous; with "شعر" it MUST be personal care.
        $this->assertSame(
            DealCategory::PersonalCare->value,
            DealCategorySanitizer::sanitize('زيت شعر عافية 250 مل', null),
        );

        // Genuine cooking oil with no personal-care token stays oil_ghee
        // (زيت نباتي is vegetable cooking oil).
        $this->assertSame(
            DealCategory::OilGhee->value,
            DealCategorySanitizer::sanitize('زيت نباتي pure 1 لتر', null),
        );
    }

    public function test_degenerate_input_keeps_the_ai_label_or_falls_back_to_other(): void
    {
        // Empty name carries no signal: a recognizable AI label is kept;
        // a null AI with no keyword match falls back to other.
        $this->assertSame(DealCategory::OilGhee->value, DealCategorySanitizer::sanitize('', 'oil_ghee'));
        $this->assertSame(DealCategory::Other->value, DealCategorySanitizer::sanitize('', null));
        $this->assertSame(DealCategory::Other->value, DealCategorySanitizer::sanitize('   ', null));
    }
}
