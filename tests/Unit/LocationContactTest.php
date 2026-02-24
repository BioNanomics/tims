<?php

namespace Tests\Unit;

use App\Models\Location;
use App\Models\LocationContact;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class LocationContactTest extends TestCase
{
    use RefreshDatabase;

    public function test_validation_requires_name(): void
    {
        $validator = Validator::make([], LocationContact::validationRules());

        $this->assertTrue($validator->fails());
        $this->assertTrue($validator->errors()->has('name'));
    }

    public function test_validation_requires_email_or_phone(): void
    {
        $validator = Validator::make([
            'name' => 'John Doe',
        ], LocationContact::validationRules());

        $this->assertTrue($validator->fails());
        $this->assertTrue($validator->errors()->has('email'));
        $this->assertTrue($validator->errors()->has('phone'));
    }

    public function test_validation_accepts_email_only(): void
    {
        $validator = Validator::make([
            'name' => 'John Doe',
            'email' => 'john@example.com',
        ], LocationContact::validationRules());

        $this->assertFalse($validator->fails());
    }

    public function test_validation_accepts_phone_only(): void
    {
        $validator = Validator::make([
            'name' => 'John Doe',
            'phone' => '555-123-4567',
        ], LocationContact::validationRules());

        $this->assertFalse($validator->fails());
    }

    public function test_validation_accepts_both_email_and_phone(): void
    {
        $validator = Validator::make([
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'phone' => '555-123-4567',
        ], LocationContact::validationRules());

        $this->assertFalse($validator->fails());
    }

    public function test_validation_rejects_invalid_email(): void
    {
        $validator = Validator::make([
            'name' => 'John Doe',
            'email' => 'not-an-email',
        ], LocationContact::validationRules());

        $this->assertTrue($validator->fails());
        $this->assertTrue($validator->errors()->has('email'));
    }

    public function test_validation_rejects_email_without_valid_tld(): void
    {
        $validator = Validator::make([
            'name' => 'John Doe',
            'email' => 'john@example.c',
        ], LocationContact::validationRules());

        $this->assertTrue($validator->fails());
        $this->assertTrue($validator->errors()->has('email'));
    }

    public function test_validation_rejects_phone_with_too_few_digits(): void
    {
        $validator = Validator::make([
            'name' => 'John Doe',
            'phone' => '123-456',
        ], LocationContact::validationRules());

        $this->assertTrue($validator->fails());
        $this->assertTrue($validator->errors()->has('phone'));
    }

    public function test_validation_rejects_phone_with_too_many_digits(): void
    {
        $validator = Validator::make([
            'name' => 'John Doe',
            'phone' => '1234567890123456',
        ], LocationContact::validationRules());

        $this->assertTrue($validator->fails());
        $this->assertTrue($validator->errors()->has('phone'));
    }

    public function test_validation_accepts_various_phone_formats(): void
    {
        $validPhones = [
            '555-123-4567',
            '(555) 123-4567',
            '5551234567',
            '+1-555-123-4567',
            '555.123.4567',
        ];

        foreach ($validPhones as $phone) {
            $validator = Validator::make([
                'name' => 'John Doe',
                'phone' => $phone,
            ], LocationContact::validationRules());

            $this->assertFalse($validator->fails(), "Phone format '{$phone}' should be valid");
        }
    }

    public function test_display_to_trusted_is_cast_to_boolean(): void
    {
        $location = Location::factory()->create();

        $contact = LocationContact::create([
            'location_id' => $location->id,
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'display_to_trusted' => 1,
        ]);

        $this->assertIsBool($contact->display_to_trusted);
        $this->assertTrue($contact->display_to_trusted);
    }

    public function test_location_relationship(): void
    {
        $location = Location::factory()->create();

        $contact = LocationContact::create([
            'location_id' => $location->id,
            'name' => 'John Doe',
            'email' => 'john@example.com',
        ]);

        $this->assertInstanceOf(Location::class, $contact->location);
        $this->assertEquals($location->id, $contact->location->id);
    }
}
