<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Update existing owner roles to admin
        DB::table('location_user')
            ->where('role', 'owner')
            ->update(['role' => 'admin']);

        // Update existing co_owner roles to admin
        DB::table('location_user')
            ->where('role', 'co_owner')
            ->update(['role' => 'admin']);

        // Modify the enum to remove owner and co_owner
        // Note: This requires recreating the column in MySQL/MariaDB
        Schema::table('location_user', function (Blueprint $table) {
            $table->enum('role', ['admin', 'inventory_manager', 'member'])
                ->default('member')
                ->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Restore the original enum with owner and co_owner
        Schema::table('location_user', function (Blueprint $table) {
            $table->enum('role', ['owner', 'co_owner', 'admin', 'inventory_manager', 'member'])
                ->default('member')
                ->change();
        });

        // Note: We cannot reliably restore which users were owners vs co_owners
        // All admins will remain as admins in the rollback
    }
};

