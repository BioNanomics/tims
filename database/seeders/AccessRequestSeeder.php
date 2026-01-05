<?php

namespace Database\Seeders;

use App\Models\AccessRequest;
use App\Models\Location;
use App\Models\User;
use Illuminate\Database\Seeder;

class AccessRequestSeeder extends Seeder
{
    /**
     * Seed access requests for testing.
     */
    public function run(): void
    {
        $supplier = Location::where('name', 'Central Supply')->first();
        $teamAlpha = Location::where('name', 'Team Alpha')->first();
        $teamBeta = Location::where('name', 'Team Beta')->first();

        $admin = User::where('email', 'admin@tims.local')->first();
        $team1Owner = User::where('email', 'team1-owner@tims.local')->first();
        $team2Owner = User::where('email', 'team2-owner@tims.local')->first();
        $supplierOwner = User::where('email', 'supplier-owner@tims.local')->first();

        // Create some additional users who will request access
        $newUser1 = User::create([
            'name' => 'John Doe',
            'email' => 'john.doe@example.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);

        $newUser2 = User::create([
            'name' => 'Jane Smith',
            'email' => 'jane.smith@example.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);

        $newUser3 = User::create([
            'name' => 'Bob Johnson',
            'email' => 'bob.johnson@example.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);

        // ========================================
        // Pending Access Requests
        // ========================================

        // Pending request 1 - New user requesting access to Team Alpha
        AccessRequest::create([
            'user_id' => $newUser1->id,
            'location_id' => $teamAlpha->id,
            'status' => 'pending',
            'message' => 'Hi! I\'m a new student on the robotics team and would like access to our inventory system.',
            'created_at' => now()->subDays(2),
        ]);

        // Pending request 2 - New user requesting access to Central Supply
        AccessRequest::create([
            'user_id' => $newUser2->id,
            'location_id' => $supplier->id,
            'status' => 'pending',
            'message' => 'I\'m the new warehouse manager. Please grant me access to the Central Supply inventory.',
            'created_at' => now()->subHours(6),
        ]);

        // ========================================
        // Approved Access Requests (Historical)
        // ========================================

        // Approved request 1 - Team member was approved to Team Beta
        AccessRequest::create([
            'user_id' => $newUser3->id,
            'location_id' => $teamBeta->id,
            'status' => 'approved',
            'message' => 'I\'m joining Team Beta as a mentor. Need access to help manage inventory.',
            'responded_by' => $team2Owner->id,
            'responded_at' => now()->subDays(5),
            'created_at' => now()->subDays(7),
        ]);
        // Actually add the user to the location
        $teamBeta->addUser($newUser3, 'member');

        // Approved request 2 - Another historical approval
        $historicalUser = User::create([
            'name' => 'Alice Williams',
            'email' => 'alice.williams@example.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);

        AccessRequest::create([
            'user_id' => $historicalUser->id,
            'location_id' => $teamAlpha->id,
            'status' => 'approved',
            'message' => 'Parent volunteer - would like to help track parts for the team.',
            'responded_by' => $team1Owner->id,
            'responded_at' => now()->subDays(15),
            'created_at' => now()->subDays(18),
        ]);
        $teamAlpha->addUser($historicalUser, 'member');

        // ========================================
        // Rejected Access Requests (Historical)
        // ========================================

        // Rejected request 1 - Someone from wrong team
        $rejectedUser = User::create([
            'name' => 'Charlie Brown',
            'email' => 'charlie.brown@example.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);

        AccessRequest::create([
            'user_id' => $rejectedUser->id,
            'location_id' => $teamAlpha->id,
            'status' => 'rejected',
            'message' => 'I want to see what parts you have.',
            'responded_by' => $team1Owner->id,
            'responded_at' => now()->subDays(10),
            'created_at' => now()->subDays(12),
        ]);

        // Rejected request 2 - Duplicate request
        AccessRequest::create([
            'user_id' => $newUser1->id,
            'location_id' => $teamBeta->id,
            'status' => 'rejected',
            'message' => 'Need access to Team Beta inventory.',
            'responded_by' => $team2Owner->id,
            'responded_at' => now()->subDays(20),
            'created_at' => now()->subDays(22),
        ]);
    }
}

