<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Artisan;

Route::get('/check-migrations', function () {
    $results = [];
    
    // Check trust_relationships table
    $results['trust_relationships'] = [
        'exists' => Schema::hasTable('trust_relationships'),
        'columns' => Schema::hasTable('trust_relationships') ? Schema::getColumnListing('trust_relationships') : [],
        'has_balance' => Schema::hasColumn('trust_relationships', 'balance'),
        'has_requester_charge_setting' => Schema::hasColumn('trust_relationships', 'requester_charge_setting'),
        'has_requested_charge_setting' => Schema::hasColumn('trust_relationships', 'requested_charge_setting'),
        'has_notes' => Schema::hasColumn('trust_relationships', 'notes'),
        'has_emergency_override' => Schema::hasColumn('trust_relationships', 'emergency_override'),
    ];
    
    // Check trust_relationship_transactions table
    $results['trust_relationship_transactions'] = [
        'exists' => Schema::hasTable('trust_relationship_transactions'),
        'columns' => Schema::hasTable('trust_relationship_transactions') ? Schema::getColumnListing('trust_relationship_transactions') : [],
    ];
    
    // Check locations table
    $results['locations'] = [
        'exists' => Schema::hasTable('locations'),
        'has_allow_negative_trust_balance' => Schema::hasColumn('locations', 'allow_negative_trust_balance'),
    ];
    
    // Check transfers table
    $results['transfers'] = [
        'exists' => Schema::hasTable('transfers'),
        'has_trust_relationship_transaction_id' => Schema::hasColumn('transfers', 'trust_relationship_transaction_id'),
        'has_charge_applied' => Schema::hasColumn('transfers', 'charge_applied'),
        'has_charge_amount' => Schema::hasColumn('transfers', 'charge_amount'),
    ];
    
    // Check migrations
    $results['migrations'] = DB::table('migrations')
        ->where('migration', 'like', '%2025_12_18%')
        ->orderBy('id')
        ->get()
        ->pluck('migration')
        ->toArray();
    
    return response()->json($results, 200, [], JSON_PRETTY_PRINT);
});

Route::get('/run-migrations', function () {
    $output = [];

    Artisan::call('migrate', ['--force' => true]);
    $output['migrate_output'] = Artisan::output();
    $output['migrate_exit_code'] = Artisan::lastExitCode();

    // Re-check the schema
    $output['verification'] = [
        'trust_relationships_has_balance' => Schema::hasColumn('trust_relationships', 'balance'),
        'trust_relationship_transactions_exists' => Schema::hasTable('trust_relationship_transactions'),
        'locations_has_allow_negative' => Schema::hasColumn('locations', 'allow_negative_trust_balance'),
        'transfers_has_tr_transaction_id' => Schema::hasColumn('transfers', 'trust_relationship_transaction_id'),
    ];

    return response()->json($output, 200, [], JSON_PRETTY_PRINT);
});

