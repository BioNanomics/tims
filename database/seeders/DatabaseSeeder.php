<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Item;
use App\Models\Location;
use App\Models\Transfer;
use App\Models\TransferItem;
use App\Models\TrustAccount;
use App\Models\TrustRelationship;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            UserSeeder::class,
            LocationSeeder::class,
            CategorySeeder::class,
            VendorSeeder::class,
            StorageLocationSeeder::class,
            ItemSeeder::class,
            TrustSeeder::class,
            TransferSeeder::class,
            VendorDataSeeder::class,      // Vendor contacts and notes
            ItemCheckoutSeeder::class,     // Item checkouts
            AccessRequestSeeder::class,    // Access requests
        ]);
    }
}
