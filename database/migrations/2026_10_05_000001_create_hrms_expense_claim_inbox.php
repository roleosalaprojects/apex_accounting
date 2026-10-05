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
     * The HRMS inbox for expense claims: claims approved in Charlie HRMS wait
     * here until an accountant imports them, and Charlie's claim categories
     * are mapped to this company's expense accounts.
     */
    public function up(): void
    {
        Schema::create('hrms_expense_claims', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('claim_id', 64);
            $table->unsignedInteger('version')->default(1);
            $table->string('reference')->nullable();
            $table->date('claim_date')->nullable();
            $table->date('approved_on');
            $table->string('employee_code', 60);
            $table->string('employee_name')->nullable();
            $table->string('department_code', 60)->nullable();
            $table->string('department_name')->nullable();
            $table->bigInteger('total');
            $table->json('lines');
            $table->string('status', 20)->default('pending');
            $table->foreignId('journal_entry_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('imported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('imported_at')->nullable();
            $table->json('payment')->nullable();
            $table->string('payment_status', 20)->nullable();
            $table->foreignId('payment_journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'claim_id']);
            $table->index(['company_id', 'status']);
        });

        Schema::create('hrms_category_maps', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 60);
            $table->string('name')->nullable();
            $table->foreignId('account_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'code']);
        });

        $subtype = AccountSubtype::OtherCurrentLiability;
        foreach (DB::table('companies')->pluck('id') as $companyId) {
            if (DB::table('accounts')->where('company_id', $companyId)->where('code', '2260')->exists()) {
                continue;
            }
            DB::table('accounts')->insert([
                'company_id' => $companyId, 'code' => '2260', 'name' => 'Employee Reimbursements Payable',
                'type' => $subtype->type()->value, 'subtype' => $subtype->value,
                'normal_balance' => $subtype->normalBalance()->value,
                'is_system' => false, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('hrms_category_maps');
        Schema::dropIfExists('hrms_expense_claims');
    }
};
