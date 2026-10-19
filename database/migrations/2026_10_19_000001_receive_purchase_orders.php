<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Goods arrive against a purchase order on a numbered receiving report
     * (RR series), in parts; each line remembers how much has arrived, and
     * the bill then starts from what was received.
     */
    public function up(): void
    {
        Schema::table('purchase_order_lines', function (Blueprint $table): void {
            $table->decimal('received_qty', 15, 4)->default(0)->after('qty');
        });
        // Until now goods were billed as they arrived, so what was billed had been received.
        DB::table('purchase_order_lines')->update(['received_qty' => DB::raw('billed_qty')]);

        Schema::create('goods_receipts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('purchase_order_id')->constrained()->cascadeOnDelete();
            $table->string('number')->nullable();
            $table->date('receipt_date');
            $table->string('vendor_reference')->nullable();
            $table->string('received_by')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'number']);
            $table->index(['company_id', 'receipt_date']);
        });
        Schema::create('goods_receipt_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('goods_receipt_id')->constrained()->cascadeOnDelete();
            $table->foreignId('purchase_order_line_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->nullable()->constrained()->nullOnDelete();
            $table->string('description');
            $table->decimal('qty', 15, 4);
            $table->timestamps();
        });

        foreach (DB::table('companies')->pluck('id') as $companyId) {
            if (! DB::table('document_sequences')->where('company_id', $companyId)->where('key', 'receipt')->exists()) {
                DB::table('document_sequences')->insert([
                    'company_id' => $companyId, 'key' => 'receipt', 'prefix' => 'RR', 'next_number' => 1, 'padding' => 6,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('goods_receipt_lines');
        Schema::dropIfExists('goods_receipts');
        Schema::table('purchase_order_lines', function (Blueprint $table): void {
            $table->dropColumn('received_qty');
        });
    }
};
