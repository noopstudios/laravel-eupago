<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Null: a Multibanco reference without a deadline. */
    public function up(): void
    {
        Schema::table('payment_attempts', function (Blueprint $table) {
            $table->timestamp('expires_at')->nullable()->change();
        });
    }

    /** The column needs a date again: a distant one, within MySQL's timestamp range. */
    public function down(): void
    {
        DB::table('payment_attempts')->whereNull('expires_at')->update(['expires_at' => '2037-12-31 23:59:59']);

        Schema::table('payment_attempts', function (Blueprint $table) {
            $table->timestamp('expires_at')->nullable(false)->change();
        });
    }
};
