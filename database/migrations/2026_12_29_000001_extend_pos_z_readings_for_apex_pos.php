<?php

declare(strict_types=1);

use App\Enums\AccountSubtype;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Accounts a store's day posts to beyond the old Z-reading lines; existing
     * companies get them here, new ones from SetupNewCompany.
     *
     * @var array<int, array{0: string, 1: AccountSubtype}> keyed by code (PHP keeps numeric keys as ints)
     */
    private const ACCOUNTS = [
        '1210' => ['POS Credit Customers', AccountSubtype::OtherCurrentAsset],
        '2270' => ['Gift Certificates Outstanding', AccountSubtype::OtherCurrentLiability],
        '4400' => ['Sales Discounts', AccountSubtype::Income],
        '6960' => ['POS Rounding & Variance', AccountSubtype::OtherExpense],
        '6970' => ['Cash Short & Over', AccountSubtype::OtherExpense],
    ];

    /**
     * The Z-reading payload agreed with the Apex POS backend on 2026-12-29:
     * the drawer count, credit collections and advance repayments, a bounded
     * adjustment and an opaque meta block, plus a guard so one reference can
     * only be in the inbox once (dismissed rows step aside: active_reference
     * is null for them). Per-company POS accounts replace the fixed codes.
     */
    public function up(): void
    {
        Schema::table('pos_z_readings', function (Blueprint $table): void {
            $table->bigInteger('adjustment')->default(0)->after('discounts');
            $table->json('collections')->nullable()->after('tenders');
            $table->json('advance_repayments')->nullable()->after('collections');
            $table->bigInteger('cash_counted')->nullable()->after('advance_repayments');
            $table->bigInteger('cash_expected')->nullable()->after('cash_counted');
            $table->bigInteger('cash_variance')->nullable()->after('cash_expected');
            $table->string('confirmed_by', 120)->nullable()->after('cash_variance');
            $table->json('meta')->nullable()->after('confirmed_by');
            $table->string('active_reference')->nullable()->after('reference');
        });

        // One live row per reference: the earliest non-dismissed one keeps it.
        $seen = [];
        DB::table('pos_z_readings')->whereNotNull('reference')->where('status', '!=', 'dismissed')
            ->orderBy('id')->get(['id', 'company_id', 'reference'])
            ->each(function (object $row) use (&$seen): void {
                $key = $row->company_id.'|'.$row->reference;
                if (isset($seen[$key])) {
                    return;
                }
                $seen[$key] = true;
                DB::table('pos_z_readings')->where('id', $row->id)->update(['active_reference' => $row->reference]);
            });

        Schema::table('pos_z_readings', function (Blueprint $table): void {
            $table->unique(['company_id', 'active_reference']);
        });

        Schema::table('companies', function (Blueprint $table): void {
            // Largest unexplained POS difference accepted, in centavos (₱50).
            $table->bigInteger('pos_variance_limit')->default(5000);
        });

        Schema::create('pos_account_maps', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('key', 40);
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'key']);
        });

        foreach (DB::table('companies')->pluck('id') as $companyId) {
            foreach (self::ACCOUNTS as $code => [$name, $subtype]) {
                if (DB::table('accounts')->where('company_id', $companyId)->where('code', $code)->exists()) {
                    continue;
                }
                DB::table('accounts')->insert([
                    'company_id' => $companyId, 'code' => $code, 'name' => $name,
                    'type' => $subtype->type()->value, 'subtype' => $subtype->value,
                    'normal_balance' => $subtype->normalBalance()->value,
                    'is_system' => false, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_account_maps');

        Schema::table('companies', function (Blueprint $table): void {
            $table->dropColumn('pos_variance_limit');
        });

        Schema::table('pos_z_readings', function (Blueprint $table): void {
            $table->dropUnique(['company_id', 'active_reference']);
        });

        Schema::table('pos_z_readings', function (Blueprint $table): void {
            $table->dropColumn(['adjustment', 'collections', 'advance_repayments', 'cash_counted', 'cash_expected',
                'cash_variance', 'confirmed_by', 'meta', 'active_reference']);
        });
    }
};
