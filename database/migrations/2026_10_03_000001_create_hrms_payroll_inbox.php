<?php

declare(strict_types=1);

use App\Enums\AccountSubtype;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Accounts a payroll run posts to that the starter chart did not have. */
    private const ACCOUNTS = [
        '1250' => ['Advances to Employees', AccountSubtype::OtherCurrentAsset],
        '2231' => ['SSS Payable', AccountSubtype::OtherCurrentLiability],
        '2232' => ['PhilHealth Payable', AccountSubtype::OtherCurrentLiability],
        '2233' => ['Pag-IBIG Payable', AccountSubtype::OtherCurrentLiability],
        '2240' => ['Salaries Payable', AccountSubtype::OtherCurrentLiability],
        '2250' => ['Other Payroll Deductions Payable', AccountSubtype::OtherCurrentLiability],
    ];

    /**
     * The HRMS review inbox: payroll runs pushed by Charlie HRMS wait here
     * until an accountant imports them, and Charlie's department codes are
     * mapped to this company's departments.
     */
    public function up(): void
    {
        Schema::create('hrms_payroll_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('run_id', 64);
            $table->unsignedInteger('version')->default(1);
            $table->string('reference')->nullable();
            $table->date('pay_date');
            $table->date('period_start')->nullable();
            $table->date('period_end')->nullable();
            $table->string('schedule', 40)->nullable();
            $table->unsignedInteger('employee_count')->default(0);
            $table->json('amounts');
            $table->json('breakdown');
            $table->json('by_department')->nullable();
            $table->string('status', 20)->default('pending');
            $table->foreignId('journal_entry_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('imported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('imported_at')->nullable();
            $table->json('payment')->nullable();
            $table->string('payment_status', 20)->nullable();
            $table->foreignId('payment_journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'run_id', 'version']);
            $table->index(['company_id', 'status']);
        });

        Schema::create('hrms_department_maps', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 60);
            $table->string('name')->nullable();
            $table->foreignId('department_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'code']);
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
        Schema::dropIfExists('hrms_department_maps');
        Schema::dropIfExists('hrms_payroll_runs');
    }
};
