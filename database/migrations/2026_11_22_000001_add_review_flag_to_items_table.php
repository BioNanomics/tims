<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->boolean('needs_review')->default(false)->after('quantity_split_by_location');
            $table->text('review_note')->nullable()->after('needs_review');
            $table->foreignId('review_flagged_by')->nullable()->after('review_note')->constrained('users')->nullOnDelete();
            $table->timestamp('review_flagged_at')->nullable()->after('review_flagged_by');
            $table->index(['location_id', 'needs_review']);
        });
    }

    public function down(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->dropIndex(['location_id', 'needs_review']);
            $table->dropConstrainedForeignId('review_flagged_by');
            $table->dropColumn(['needs_review', 'review_note', 'review_flagged_at']);
        });
    }
};
