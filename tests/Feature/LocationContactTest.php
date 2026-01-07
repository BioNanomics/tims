<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\LocationContact;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LocationContactTest extends TestCase
{
    use RefreshDatabase;

    // ========== CREATE CONTACT TESTS ==========

    public function test_owner_can_create_location_contact(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->post(route('locations.contacts.store', $location), [
            'name' => 'John Doe',
            'role' => 'Manager',
            'email' => 'john@example.com',
            'phone' => '555-123-4567',
            'notes' => 'Primary contact',
            'display_to_trusted' => true,
        ]);

        $response->assertRedirect();

        $this->assertDatabaseHas('location_contacts', [
            'location_id' => $location->id,
            'name' => 'John Doe',
            'role' => 'Manager',
            'email' => 'john@example.com',
            'phone' => '555-123-4567',
            'notes' => 'Primary contact',
            'display_to_trusted' => true,
        ]);
    }

    public function test_admin_can_create_location_contact(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->post(route('locations.contacts.store', $location), [
            'name' => 'Jane Smith',
            'email' => 'jane@example.com',
            'display_to_trusted' => false,
        ]);

        $response->assertRedirect();

        $this->assertDatabaseHas('location_contacts', [
            'location_id' => $location->id,
            'name' => 'Jane Smith',
            'email' => 'jane@example.com',
            'display_to_trusted' => false,
        ]);
    }

    public function test_member_cannot_create_location_contact(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $response = $this->actingAs($user)->post(route('locations.contacts.store', $location), [
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'display_to_trusted' => false,
        ]);

        $response->assertForbidden();

        $this->assertDatabaseMissing('location_contacts', [
            'location_id' => $location->id,
            'name' => 'John Doe',
        ]);
    }

    public function test_non_member_cannot_create_location_contact(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();

        $response = $this->actingAs($user)->post(route('locations.contacts.store', $location), [
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'display_to_trusted' => false,
        ]);

        $response->assertForbidden();
    }

    public function test_system_admin_can_create_location_contact(): void
    {
        $user = User::factory()->create(['is_admin' => true]);
        $location = Location::factory()->create();

        $response = $this->actingAs($user)->post(route('locations.contacts.store', $location), [
            'name' => 'Admin Contact',
            'email' => 'admin@example.com',
            'display_to_trusted' => true,
        ]);

        $response->assertRedirect();

        $this->assertDatabaseHas('location_contacts', [
            'location_id' => $location->id,
            'name' => 'Admin Contact',
        ]);
    }

    // ========== VALIDATION TESTS ==========

    public function test_contact_name_is_required(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->post(route('locations.contacts.store', $location), [
            'email' => 'john@example.com',
            'display_to_trusted' => false,
        ]);

        $response->assertSessionHasErrors('name');
    }

    public function test_contact_requires_email_or_phone(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->post(route('locations.contacts.store', $location), [
            'name' => 'John Doe',
            'display_to_trusted' => false,
        ]);

        $response->assertSessionHasErrors(['email', 'phone']);
    }

    public function test_contact_can_have_only_email(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->post(route('locations.contacts.store', $location), [
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'display_to_trusted' => false,
        ]);

        $response->assertRedirect();

        $this->assertDatabaseHas('location_contacts', [
            'location_id' => $location->id,
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'phone' => null,
        ]);
    }

    public function test_contact_can_have_only_phone(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->post(route('locations.contacts.store', $location), [
            'name' => 'John Doe',
            'phone' => '555-123-4567',
            'display_to_trusted' => false,
        ]);

        $response->assertRedirect();

        $this->assertDatabaseHas('location_contacts', [
            'location_id' => $location->id,
            'name' => 'John Doe',
            'email' => null,
            'phone' => '555-123-4567',
        ]);
    }

    public function test_contact_email_must_be_valid(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->post(route('locations.contacts.store', $location), [
            'name' => 'John Doe',
            'email' => 'invalid-email',
            'display_to_trusted' => false,
        ]);

        $response->assertSessionHasErrors('email');
    }

    // ========== UPDATE CONTACT TESTS ==========

    public function test_owner_can_update_location_contact(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $contact = LocationContact::create([
            'location_id' => $location->id,
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'display_to_trusted' => false,
        ]);

        $response = $this->actingAs($user)->put(route('locations.contacts.update', [$location, $contact]), [
            'name' => 'John Smith',
            'role' => 'Director',
            'email' => 'johnsmith@example.com',
            'phone' => '555-111-2222',
            'notes' => 'Updated notes',
            'display_to_trusted' => true,
        ]);

        $response->assertRedirect();

        $this->assertDatabaseHas('location_contacts', [
            'id' => $contact->id,
            'name' => 'John Smith',
            'role' => 'Director',
            'email' => 'johnsmith@example.com',
            'phone' => '555-111-2222',
            'notes' => 'Updated notes',
            'display_to_trusted' => true,
        ]);
    }

    public function test_admin_can_update_location_contact(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $contact = LocationContact::create([
            'location_id' => $location->id,
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'display_to_trusted' => false,
        ]);

        $response = $this->actingAs($user)->put(route('locations.contacts.update', [$location, $contact]), [
            'name' => 'Updated Name',
            'email' => 'updated@example.com',
            'display_to_trusted' => true,
        ]);

        $response->assertRedirect();

        $this->assertDatabaseHas('location_contacts', [
            'id' => $contact->id,
            'name' => 'Updated Name',
        ]);
    }

    public function test_member_cannot_update_location_contact(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $contact = LocationContact::create([
            'location_id' => $location->id,
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'display_to_trusted' => false,
        ]);

        $response = $this->actingAs($user)->put(route('locations.contacts.update', [$location, $contact]), [
            'name' => 'Updated Name',
            'email' => 'updated@example.com',
            'display_to_trusted' => true,
        ]);

        $response->assertForbidden();

        $this->assertDatabaseHas('location_contacts', [
            'id' => $contact->id,
            'name' => 'John Doe', // Unchanged
        ]);
    }

    public function test_can_toggle_display_to_trusted(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $contact = LocationContact::create([
            'location_id' => $location->id,
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'display_to_trusted' => false,
        ]);

        $response = $this->actingAs($user)->put(route('locations.contacts.update', [$location, $contact]), [
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'display_to_trusted' => true,
        ]);

        $response->assertRedirect();

        $this->assertDatabaseHas('location_contacts', [
            'id' => $contact->id,
            'display_to_trusted' => true,
        ]);
    }

    // ========== DELETE CONTACT TESTS ==========

    public function test_owner_can_delete_location_contact(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $contact = LocationContact::create([
            'location_id' => $location->id,
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'display_to_trusted' => false,
        ]);

        $response = $this->actingAs($user)->delete(route('locations.contacts.destroy', [$location, $contact]));

        $response->assertRedirect();

        $this->assertDatabaseMissing('location_contacts', [
            'id' => $contact->id,
        ]);
    }

    public function test_admin_can_delete_location_contact(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $contact = LocationContact::create([
            'location_id' => $location->id,
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'display_to_trusted' => false,
        ]);

        $response = $this->actingAs($user)->delete(route('locations.contacts.destroy', [$location, $contact]));

        $response->assertRedirect();

        $this->assertDatabaseMissing('location_contacts', [
            'id' => $contact->id,
        ]);
    }

    public function test_member_cannot_delete_location_contact(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $contact = LocationContact::create([
            'location_id' => $location->id,
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'display_to_trusted' => false,
        ]);

        $response = $this->actingAs($user)->delete(route('locations.contacts.destroy', [$location, $contact]));

        $response->assertForbidden();

        $this->assertDatabaseHas('location_contacts', [
            'id' => $contact->id,
        ]);
    }

    public function test_cannot_update_contact_from_different_location(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();
        $location1->addUser($user, 'admin');
        $location2->addUser($user, 'admin');

        $contact = LocationContact::create([
            'location_id' => $location2->id, // Contact belongs to location2
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'display_to_trusted' => false,
        ]);

        // Try to update through location1's route
        $response = $this->actingAs($user)->put(route('locations.contacts.update', [$location1, $contact]), [
            'name' => 'Updated Name',
            'email' => 'updated@example.com',
            'display_to_trusted' => true,
        ]);

        $response->assertNotFound();

        $this->assertDatabaseHas('location_contacts', [
            'id' => $contact->id,
            'name' => 'John Doe', // Unchanged
        ]);
    }

    public function test_cannot_delete_contact_from_different_location(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();
        $location1->addUser($user, 'admin');
        $location2->addUser($user, 'admin');

        $contact = LocationContact::create([
            'location_id' => $location2->id, // Contact belongs to location2
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'display_to_trusted' => false,
        ]);

        // Try to delete through location1's route
        $response = $this->actingAs($user)->delete(route('locations.contacts.destroy', [$location1, $contact]));

        $response->assertNotFound();

        $this->assertDatabaseHas('location_contacts', [
            'id' => $contact->id,
        ]);
    }
}
