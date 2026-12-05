<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_webhook_events', function (Blueprint $table) {
            $table->timestamp('dismissed_at')->nullable();
            $table->text('dismissal_note')->nullable();
            // Plain strings, not nullableMorphs(): the morph key type the host sets for its payables need not be its users' key type.
            $table->string('dismissed_by_type')->nullable();
            $table->string('dismissed_by_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payment_webhook_events', function (Blueprint $table) {
            $table->dropColumn(['dismissed_at', 'dismissal_note', 'dismissed_by_type', 'dismissed_by_id']);
        });
    }
};
