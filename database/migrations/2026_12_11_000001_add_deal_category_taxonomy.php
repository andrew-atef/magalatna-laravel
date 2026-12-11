<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Zero-hallucination deal taxonomy:
 *
 *  - flyer_items.deal_category: strict closed-set DealCategory value,
 *    indexed, plus composite indexes for the evergreen hub queries
 *    (category × price, flyer × category).
 *  - flyers.is_one_day: boolean, true when valid_from..valid_until spans
 *    <= 1 day (computed in GatekeeperFacebookPostJob and backfilled by
 *    magalatna:backfill-categories).
 *
 * SQLite-safe: no DATEDIFF()/FIELD()/REGEXP, no MySQL-only types.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('flyer_items', function (Blueprint $table): void {
            $table->string('deal_category', 50)->nullable()->after('category');

            // Single-column lookup for hub filters (O(log n) on the B-Tree).
            $table->index('deal_category', 'flyer_items_deal_category_idx');
            // Category × price range scans power the /deals/* hub listings.
            $table->index(['deal_category', 'sale_price'], 'flyer_items_deal_category_sale_price_idx');
            // Per-flyer category lookups (admin relation manager / audits).
            $table->index(['flyer_id', 'deal_category'], 'flyer_items_flyer_id_deal_category_idx');
        });

        Schema::table('flyers', function (Blueprint $table): void {
            $table->boolean('is_one_day')->default(false)->after('valid_until');
            $table->index('is_one_day', 'flyers_is_one_day_idx');
        });
    }

    public function down(): void
    {
        Schema::table('flyer_items', function (Blueprint $table): void {
            $table->dropIndex('flyer_items_deal_category_sale_price_idx');
            $table->dropIndex('flyer_items_flyer_id_deal_category_idx');
            $table->dropIndex('flyer_items_deal_category_idx');
            $table->dropColumn('deal_category');
        });

        Schema::table('flyers', function (Blueprint $table): void {
            $table->dropIndex('flyers_is_one_day_idx');
            $table->dropColumn('is_one_day');
        });
    }
};
