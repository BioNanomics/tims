<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('vendors', function (Blueprint $table) {
            // Rename existing contact fields to customer service fields
            $table->renameColumn('email', 'customer_service_email');
            $table->renameColumn('phone', 'customer_service_phone');
            
            // Drop contact_name as it's now in vendor_contacts
            $table->dropColumn('contact_name');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('vendors', function (Blueprint $table) {
            // Restore original column names
            $table->renameColumn('customer_service_email', 'email');
            $table->renameColumn('customer_service_phone', 'phone');
            
            // Restore contact_name column
            $table->string('contact_name')->nullable()->after('name');
        });
    }
};

