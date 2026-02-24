<?php

namespace Tests\Unit;

use App\Models\Item;
use App\Models\Location;
use App\Models\LocationVendorNote;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorContact;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class VendorTest extends TestCase
{
    use RefreshDatabase;

    // ========== Global Approval Workflow ==========

    public function test_has_pending_global_approval_returns_true_when_pending(): void
    {
        $vendor = Vendor::factory()->pendingApproval()->create();

        $this->assertTrue($vendor->hasPendingGlobalApproval());
    }

    public function test_has_pending_global_approval_returns_false_when_not_pending(): void
    {
        $vendor = Vendor::factory()->create(['global_approval_status' => null]);

        $this->assertFalse($vendor->hasPendingGlobalApproval());
    }

    public function test_was_global_approval_rejected_returns_true_when_rejected(): void
    {
        $vendor = Vendor::factory()->create(['global_approval_status' => 'rejected']);

        $this->assertTrue($vendor->wasGlobalApprovalRejected());
    }

    public function test_was_global_approval_rejected_returns_false_when_not_rejected(): void
    {
        $vendor = Vendor::factory()->create(['global_approval_status' => 'pending']);

        $this->assertFalse($vendor->wasGlobalApprovalRejected());
    }

    public function test_was_global_approval_approved_returns_true_when_approved(): void
    {
        $vendor = Vendor::factory()->global()->create();

        $this->assertTrue($vendor->wasGlobalApprovalApproved());
    }

    public function test_was_global_approval_approved_returns_false_when_not_approved(): void
    {
        $vendor = Vendor::factory()->create(['global_approval_status' => null]);

        $this->assertFalse($vendor->wasGlobalApprovalApproved());
    }

    public function test_approve_global_status_sets_vendor_as_global(): void
    {
        $vendor = Vendor::factory()->pendingApproval()->create();
        $reviewer = User::factory()->create();

        $vendor->approveGlobalStatus($reviewer, 'Looks good');
        $vendor->refresh();

        $this->assertTrue($vendor->is_global);
        $this->assertNull($vendor->location_id);
        $this->assertEquals('approved', $vendor->global_approval_status);
        $this->assertEquals($reviewer->id, $vendor->global_approval_reviewed_by);
        $this->assertNotNull($vendor->global_approval_reviewed_at);
        $this->assertEquals('Looks good', $vendor->global_approval_notes);
    }

    public function test_approve_global_status_without_notes(): void
    {
        $vendor = Vendor::factory()->pendingApproval()->create();
        $reviewer = User::factory()->create();

        $vendor->approveGlobalStatus($reviewer);
        $vendor->refresh();

        $this->assertTrue($vendor->is_global);
        $this->assertNull($vendor->global_approval_notes);
    }

    public function test_reject_global_status_keeps_vendor_as_local(): void
    {
        $location = Location::factory()->create();
        $vendor = Vendor::factory()->pendingApproval()->create(['location_id' => $location->id]);
        $reviewer = User::factory()->create();

        $vendor->rejectGlobalStatus($reviewer, 'Not suitable');
        $vendor->refresh();

        $this->assertFalse($vendor->is_global);
        $this->assertEquals($location->id, $vendor->location_id);
        $this->assertEquals('rejected', $vendor->global_approval_status);
        $this->assertEquals($reviewer->id, $vendor->global_approval_reviewed_by);
        $this->assertNotNull($vendor->global_approval_reviewed_at);
        $this->assertEquals('Not suitable', $vendor->global_approval_notes);
    }

    public function test_reject_global_status_without_notes(): void
    {
        $vendor = Vendor::factory()->pendingApproval()->create();
        $reviewer = User::factory()->create();

        $vendor->rejectGlobalStatus($reviewer);
        $vendor->refresh();

        $this->assertEquals('rejected', $vendor->global_approval_status);
        $this->assertNull($vendor->global_approval_notes);
    }

    // ========== Scopes ==========

    public function test_scope_global_filters_to_global_vendors(): void
    {
        $globalVendor = Vendor::factory()->global()->create();
        $localVendor = Vendor::factory()->create();

        $results = Vendor::global()->get();

        $this->assertTrue($results->contains($globalVendor));
        $this->assertFalse($results->contains($localVendor));
    }

    public function test_scope_for_location_includes_global_and_location_vendors(): void
    {
        $location = Location::factory()->create();
        $otherLocation = Location::factory()->create();

        $globalVendor = Vendor::factory()->global()->create();
        $locationVendor = Vendor::factory()->create(['location_id' => $location->id]);
        $otherLocationVendor = Vendor::factory()->create(['location_id' => $otherLocation->id]);

        $results = Vendor::forLocation($location->id)->get();

        $this->assertTrue($results->contains($globalVendor));
        $this->assertTrue($results->contains($locationVendor));
        $this->assertFalse($results->contains($otherLocationVendor));
    }

    public function test_scope_pending_global_approval_filters_correctly(): void
    {
        $pendingVendor = Vendor::factory()->pendingApproval()->create();
        $approvedVendor = Vendor::factory()->global()->create();
        $localVendor = Vendor::factory()->create();

        $results = Vendor::pendingGlobalApproval()->get();

        $this->assertTrue($results->contains($pendingVendor));
        $this->assertFalse($results->contains($approvedVendor));
        $this->assertFalse($results->contains($localVendor));
    }

    // ========== Type Checks ==========

    public function test_is_global_returns_true_for_global_vendor(): void
    {
        $vendor = Vendor::factory()->global()->create();

        $this->assertTrue($vendor->isGlobal());
    }

    public function test_is_global_returns_false_for_local_vendor(): void
    {
        $vendor = Vendor::factory()->create();

        $this->assertFalse($vendor->isGlobal());
    }

    public function test_is_local_returns_true_for_local_vendor(): void
    {
        $location = Location::factory()->create();
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $this->assertTrue($vendor->isLocal());
    }

    public function test_is_local_returns_false_for_global_vendor(): void
    {
        $vendor = Vendor::factory()->global()->create();

        $this->assertFalse($vendor->isLocal());
    }

    // ========== Location-Scoped Data ==========

    public function test_note_for_location_returns_matching_note(): void
    {
        $location = Location::factory()->create();
        $vendor = Vendor::factory()->global()->create();

        $note = LocationVendorNote::create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'notes' => 'Test note',
        ]);

        $result = $vendor->noteForLocation($location->id);

        $this->assertInstanceOf(LocationVendorNote::class, $result);
        $this->assertEquals($note->id, $result->id);
        $this->assertEquals('Test note', $result->notes);
    }

    public function test_note_for_location_returns_null_when_no_note(): void
    {
        $location = Location::factory()->create();
        $vendor = Vendor::factory()->global()->create();

        $result = $vendor->noteForLocation($location->id);

        $this->assertNull($result);
    }

    public function test_contacts_for_location_returns_matching_contacts(): void
    {
        $location = Location::factory()->create();
        $otherLocation = Location::factory()->create();
        $vendor = Vendor::factory()->global()->create();

        VendorContact::create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'contact_name' => 'John',
            'contact_email' => 'john@example.com',
        ]);

        VendorContact::create([
            'location_id' => $otherLocation->id,
            'vendor_id' => $vendor->id,
            'contact_name' => 'Jane',
            'contact_email' => 'jane@example.com',
        ]);

        $results = $vendor->contactsForLocation($location->id);

        $this->assertCount(1, $results);
        $this->assertEquals('John', $results->first()->contact_name);
    }

    // ========== Validation Rules ==========

    public function test_validation_requires_name(): void
    {
        $rules = Vendor::validationRules();

        $validator = Validator::make([], $rules);

        $this->assertTrue($validator->fails());
        $this->assertTrue($validator->errors()->has('name'));
    }

    public function test_validation_accepts_valid_vendor(): void
    {
        $rules = Vendor::validationRules();

        $validator = Validator::make([
            'name' => 'Test Vendor',
            'website' => 'https://example.com',
            'customer_service_email' => 'support@example.com',
            'customer_service_phone' => '555-123-4567',
        ], $rules);

        $this->assertFalse($validator->fails());
    }

    public function test_validation_rejects_invalid_email(): void
    {
        $rules = Vendor::validationRules();

        $validator = Validator::make([
            'name' => 'Test Vendor',
            'customer_service_email' => 'not-an-email',
        ], $rules);

        $this->assertTrue($validator->fails());
        $this->assertTrue($validator->errors()->has('customer_service_email'));
    }

    public function test_validation_rejects_email_without_valid_tld(): void
    {
        $rules = Vendor::validationRules();

        $validator = Validator::make([
            'name' => 'Test Vendor',
            'sales_email' => 'user@domain.x',
        ], $rules);

        $this->assertTrue($validator->fails());
        $this->assertTrue($validator->errors()->has('sales_email'));
    }

    public function test_validation_rejects_phone_with_too_few_digits(): void
    {
        $rules = Vendor::validationRules();

        $validator = Validator::make([
            'name' => 'Test Vendor',
            'customer_service_phone' => '123-456',
        ], $rules);

        $this->assertTrue($validator->fails());
        $this->assertTrue($validator->errors()->has('customer_service_phone'));
    }

    public function test_validation_rejects_phone_with_too_many_digits(): void
    {
        $rules = Vendor::validationRules();

        $validator = Validator::make([
            'name' => 'Test Vendor',
            'sales_phone' => '1234567890123456',
        ], $rules);

        $this->assertTrue($validator->fails());
        $this->assertTrue($validator->errors()->has('sales_phone'));
    }

    public function test_validation_accepts_various_phone_formats(): void
    {
        $rules = Vendor::validationRules();

        $validPhones = [
            '555-123-4567',
            '(555) 123-4567',
            '5551234567',
            '+1-555-123-4567',
            '555.123.4567',
        ];

        foreach ($validPhones as $phone) {
            $validator = Validator::make([
                'name' => 'Test Vendor',
                'customer_service_phone' => $phone,
            ], $rules);

            $this->assertFalse($validator->fails(), "Phone format '{$phone}' should be valid");
        }
    }

    public function test_validation_rejects_invalid_url_product_pattern(): void
    {
        $rules = Vendor::validationRules();

        $validator = Validator::make([
            'name' => 'Test Vendor',
            'url_product_pattern' => '[invalid(regex',
        ], $rules);

        $this->assertTrue($validator->fails());
        $this->assertTrue($validator->errors()->has('url_product_pattern'));
    }

    public function test_validation_accepts_valid_url_product_pattern(): void
    {
        $rules = Vendor::validationRules();

        $validator = Validator::make([
            'name' => 'Test Vendor',
            'url_product_pattern' => '/product/(\d+)',
        ], $rules);

        $this->assertFalse($validator->fails());
    }

    // ========== Relationships ==========

    public function test_location_relationship(): void
    {
        $location = Location::factory()->create();
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $this->assertInstanceOf(Location::class, $vendor->location);
        $this->assertEquals($location->id, $vendor->location->id);
    }

    public function test_created_by_relationship(): void
    {
        $user = User::factory()->create();
        $vendor = Vendor::factory()->create(['created_by_user_id' => $user->id]);

        $this->assertInstanceOf(User::class, $vendor->createdBy);
        $this->assertEquals($user->id, $vendor->createdBy->id);
    }

    public function test_location_notes_relationship(): void
    {
        $location = Location::factory()->create();
        $vendor = Vendor::factory()->global()->create();

        LocationVendorNote::create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'notes' => 'Note 1',
        ]);

        $this->assertCount(1, $vendor->locationNotes);
        $this->assertEquals('Note 1', $vendor->locationNotes->first()->notes);
    }

    public function test_contacts_relationship(): void
    {
        $location = Location::factory()->create();
        $vendor = Vendor::factory()->global()->create();

        VendorContact::create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'contact_name' => 'John',
            'contact_email' => 'john@example.com',
        ]);

        $this->assertCount(1, $vendor->contacts);
        $this->assertEquals('John', $vendor->contacts->first()->contact_name);
    }

    public function test_items_relationship(): void
    {
        $location = Location::factory()->create();
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $item = $location->items()->create(['name' => 'Test Item']);

        $vendor->items()->attach($item->id, [
            'item_number' => 'ITM-001',
            'vendor_sku' => 'SKU-123',
            'product_link' => 'https://example.com/product/1',
            'preference' => 1,
        ]);

        $vendor->refresh();

        $this->assertCount(1, $vendor->items);
        $this->assertEquals('ITM-001', $vendor->items->first()->pivot->item_number);
        $this->assertEquals('SKU-123', $vendor->items->first()->pivot->vendor_sku);
    }

    public function test_global_approval_reviewed_by_relationship(): void
    {
        $reviewer = User::factory()->create();
        $vendor = Vendor::factory()->pendingApproval()->create();

        $vendor->approveGlobalStatus($reviewer);
        $vendor->refresh();

        $this->assertInstanceOf(User::class, $vendor->globalApprovalReviewedBy);
        $this->assertEquals($reviewer->id, $vendor->globalApprovalReviewedBy->id);
    }
}
