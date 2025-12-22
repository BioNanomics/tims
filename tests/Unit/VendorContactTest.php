<?php

namespace Tests\Unit;

use App\Models\Location;
use App\Models\Vendor;
use App\Models\VendorContact;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class VendorContactTest extends TestCase
{
    use RefreshDatabase;

    public function test_validation_rules_require_contact_name(): void
    {
        $rules = VendorContact::validationRules();
        
        $validator = Validator::make([], $rules);
        
        $this->assertTrue($validator->fails());
        $this->assertTrue($validator->errors()->has('contact_name'));
    }

    public function test_validation_rules_require_email_or_phone(): void
    {
        $rules = VendorContact::validationRules();
        
        // Test with neither email nor phone
        $validator = Validator::make([
            'contact_name' => 'John Doe',
        ], $rules);
        
        $this->assertTrue($validator->fails());
        $this->assertTrue($validator->errors()->has('contact_email'));
        $this->assertTrue($validator->errors()->has('contact_phone'));
    }

    public function test_validation_accepts_email_only(): void
    {
        $rules = VendorContact::validationRules();
        
        $validator = Validator::make([
            'contact_name' => 'John Doe',
            'contact_email' => 'john@example.com',
        ], $rules);
        
        $this->assertFalse($validator->fails());
    }

    public function test_validation_accepts_phone_only(): void
    {
        $rules = VendorContact::validationRules();
        
        $validator = Validator::make([
            'contact_name' => 'John Doe',
            'contact_phone' => '555-123-4567',
        ], $rules);
        
        $this->assertFalse($validator->fails());
    }

    public function test_validation_accepts_both_email_and_phone(): void
    {
        $rules = VendorContact::validationRules();
        
        $validator = Validator::make([
            'contact_name' => 'John Doe',
            'contact_email' => 'john@example.com',
            'contact_phone' => '555-123-4567',
        ], $rules);
        
        $this->assertFalse($validator->fails());
    }

    public function test_validation_rejects_invalid_email(): void
    {
        $rules = VendorContact::validationRules();
        
        $validator = Validator::make([
            'contact_name' => 'John Doe',
            'contact_email' => 'not-an-email',
        ], $rules);
        
        $this->assertTrue($validator->fails());
        $this->assertTrue($validator->errors()->has('contact_email'));
    }

    public function test_validation_rejects_phone_with_too_few_digits(): void
    {
        $rules = VendorContact::validationRules();
        
        $validator = Validator::make([
            'contact_name' => 'John Doe',
            'contact_phone' => '123-456', // Only 6 digits
        ], $rules);
        
        $this->assertTrue($validator->fails());
        $this->assertTrue($validator->errors()->has('contact_phone'));
    }

    public function test_validation_accepts_various_phone_formats(): void
    {
        $rules = VendorContact::validationRules();
        
        $validPhones = [
            '555-123-4567',
            '(555) 123-4567',
            '5551234567',
            '+1-555-123-4567',
            '555.123.4567',
        ];

        foreach ($validPhones as $phone) {
            $validator = Validator::make([
                'contact_name' => 'John Doe',
                'contact_phone' => $phone,
            ], $rules);
            
            $this->assertFalse($validator->fails(), "Phone format '{$phone}' should be valid");
        }
    }

    public function test_location_relationship(): void
    {
        $user = \App\Models\User::factory()->create();
        $location = Location::factory()->create();
        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => false,
            'created_by_user_id' => $user->id,
        ]);

        $contact = VendorContact::create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'contact_name' => 'John Doe',
            'contact_email' => 'john@vendor.com',
        ]);

        $this->assertInstanceOf(Location::class, $contact->location);
        $this->assertEquals($location->id, $contact->location->id);
    }

    public function test_vendor_relationship(): void
    {
        $user = \App\Models\User::factory()->create();
        $location = Location::factory()->create();
        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => false,
            'created_by_user_id' => $user->id,
        ]);

        $contact = VendorContact::create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'contact_name' => 'John Doe',
            'contact_email' => 'john@vendor.com',
        ]);

        $this->assertInstanceOf(Vendor::class, $contact->vendor);
        $this->assertEquals($vendor->id, $contact->vendor->id);
    }
}

