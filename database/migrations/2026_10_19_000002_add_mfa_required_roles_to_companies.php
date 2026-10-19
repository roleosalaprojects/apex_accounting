<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Which roles in a company must sign in with an authenticator app. */
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table): void {
            $table->json('mfa_required_roles')->nullable()->after('require_approval');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table): void {
            $table->dropColumn('mfa_required_roles');
        });
    }
};
