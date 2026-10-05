<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * API tokens made from Settings belong to an integration account (a user
     * that can call the API but never sign in), and record when they were
     * last used.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('is_integration')->default(false);
        });
        Schema::table('oauth_access_tokens', function (Blueprint $table): void {
            $table->timestamp('last_used_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('oauth_access_tokens', function (Blueprint $table): void {
            $table->dropColumn('last_used_at');
        });
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('is_integration');
        });
    }
};
