<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The HRMS inbox for company loans: a row per loan released and per
     * repayment recorded outside payroll, waiting for an accountant to
     * import it against a bank or cash account.
     */
    public function up(): void
    {
        Schema::create('hrms_loan_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);                 // released | payment
            $table->string('loan_id', 64);
            $table->string('event_key', 80);            // "released" or "payment:{payment_id}"
            $table->string('reference')->nullable();
            $table->string('loan_type_code', 60)->nullable();
            $table->string('loan_type_name')->nullable();
            $table->string('employee_code', 60)->nullable();
            $table->string('employee_name')->nullable();
            $table->string('department_code', 60)->nullable();
            $table->string('department_name')->nullable();
            $table->date('event_date');
            $table->bigInteger('amount');
            $table->string('method', 40)->nullable();
            $table->string('bank_reference')->nullable();
            $table->json('details')->nullable();
            $table->string('status', 20)->default('pending');
            $table->foreignId('journal_entry_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('imported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('imported_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'loan_id', 'event_key']);
            $table->index(['company_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hrms_loan_events');
    }
};
