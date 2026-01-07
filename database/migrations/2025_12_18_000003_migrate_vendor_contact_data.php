<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Use database-agnostic timestamp
        $now = now()->format('Y-m-d H:i:s');

        // Migrate vendor table contacts to vendor_contacts
        // Only migrate if at least email or phone is present (required fields)
        DB::statement("
            INSERT INTO vendor_contacts (location_id, vendor_id, contact_name, contact_email, contact_phone, created_at, updated_at)
            SELECT
                COALESCE(v.location_id, 1) as location_id,
                v.id as vendor_id,
                COALESCE(v.contact_name, 'Primary Contact') as contact_name,
                v.email as contact_email,
                v.phone as contact_phone,
                '{$now}',
                '{$now}'
            FROM vendors v
            WHERE v.email IS NOT NULL OR v.phone IS NOT NULL
        ");

        // Migrate vendor_relationships contacts to vendor_contacts (if different from vendor table)
        // Only migrate if at least email or phone is present (required fields)
        DB::statement("
            INSERT INTO vendor_contacts (location_id, vendor_id, contact_name, contact_email, contact_phone, created_at, updated_at)
            SELECT
                vr.location_id,
                vr.vendor_id,
                COALESCE(vr.contact_name, 'Primary Contact') as contact_name,
                vr.contact_email,
                vr.contact_phone,
                '{$now}',
                '{$now}'
            FROM vendor_relationships vr
            WHERE (vr.contact_email IS NOT NULL OR vr.contact_phone IS NOT NULL)
            AND NOT EXISTS (
                SELECT 1 FROM vendor_contacts vc
                WHERE vc.location_id = vr.location_id
                AND vc.vendor_id = vr.vendor_id
                AND vc.contact_name = COALESCE(vr.contact_name, 'Primary Contact')
            )
        ");

        // Migrate vendor_relationships notes to location_vendor_notes
        DB::statement("
            INSERT INTO location_vendor_notes (location_id, vendor_id, notes, created_at, updated_at)
            SELECT
                vr.location_id,
                vr.vendor_id,
                vr.notes,
                '{$now}',
                '{$now}'
            FROM vendor_relationships vr
            WHERE vr.notes IS NOT NULL
        ");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Clear migrated data
        DB::table('vendor_contacts')->truncate();
        DB::table('location_vendor_notes')->truncate();
    }
};

