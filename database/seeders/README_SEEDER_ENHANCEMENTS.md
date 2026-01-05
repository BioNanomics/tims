# Database Seeder Enhancements

This document summarizes the comprehensive enhancements made to the database seeders to provide extensive test data coverage.

## New Seeders Created

### 1. ItemCheckoutSeeder
**Purpose**: Seeds item checkout data for testing checkout/return workflows

**Data Created**:
- **3 Active Checkouts**: Items currently checked out with expected return dates
  - Drill bits (due in 4 days)
  - Screws (due in 6 days)  
  - Aluminum plate (no expected return date)

- **2 Overdue Checkouts**: Items past their expected return date
  - Zip ties (5 days overdue)
  - Aluminum plate (2 days overdue)

- **4 Returned Checkouts**: Historical checkout records
  - Drill bits (returned on time)
  - Screws (returned late)
  - Zip ties (no expected return, returned)
  - Aluminum plate (returned early)

### 2. VendorDataSeeder
**Purpose**: Seeds vendor contacts and location-specific vendor notes

**Data Created**:
- **8 Vendor Contacts**: Location-specific contacts for vendors
  - REV Robotics: Sales Rep (Central Supply), Technical Support (Team Alpha)
  - AndyMark: Account Manager (Central Supply), Sales Rep (Team Beta)
  - West Coast Products: Sales Manager (Central Supply), Customer Service (Team Alpha)
  - VEX Robotics: Regional Sales Manager (Central Supply)
  - McMaster-Carr: General Support (Central Supply)

- **8 Location Vendor Notes**: Location-specific notes about vendors
  - Central Supply: Notes for REV, AndyMark, WCP, McMaster
  - Team Alpha: Notes for REV, AndyMark
  - Team Beta: Notes for AndyMark, VEX

### 3. AccessRequestSeeder
**Purpose**: Seeds access request data for testing user onboarding workflow

**Data Created**:
- **2 Pending Requests**: Awaiting approval
  - New student requesting Team Alpha access
  - New warehouse manager requesting Central Supply access

- **2 Approved Requests**: Historical approved requests
  - Mentor approved to Team Beta (user added to location)
  - Parent volunteer approved to Team Alpha (user added to location)

- **2 Rejected Requests**: Historical rejected requests
  - Suspicious request to Team Alpha
  - Duplicate request to Team Beta

## Enhanced Existing Seeders

### 4. TransferSeeder (Enhanced)
**New Transfer Scenarios Added**:

- **Transfer 4: Active Loan Transfer**
  - RoboRIO loaned from Central Supply to Team Alpha
  - Expected return in 14 days
  - Status: completed

- **Transfer 5: Overdue Loan Transfer**
  - Aluminum extrusion loaned to Team Beta
  - 5 days overdue
  - Status: completed

- **Transfer 6: Rejected Transfer**
  - Request for 10 NEO motors rejected
  - Reason: Insufficient stock and budget concerns
  - Status: rejected

- **Transfer 7: Transfer with Charge Applied**
  - Button head screws transferred to Team Beta
  - Charge: $60.00 applied to trust relationship
  - Status: completed

- **Transfer 8: Partial Approval**
  - Requested 6 swerve modules, approved only 3
  - Demonstrates partial approval workflow
  - Status: approved

### 5. LocationSeeder (Enhanced)
**Storage Location Mode Configuration**:
- **Central Supply**: `storage_location_mode='hierarchy'`
- **Team Alpha**: `storage_location_mode='both'`
- **Team Beta**: `storage_location_mode='freeform'`

### 6. ItemSeeder (Enhanced)
**Low Stock Items Added**:

- **1/2" Flanged Ball Bearings** (Central Supply)
  - Quantity: 2, Threshold: 5
  - Status: LOW STOCK

- **Heavy Duty Cable Ties 12"** (Central Supply)
  - Quantity: 1, Threshold: 3
  - Status: CRITICAL LOW STOCK

- **1/4" Push-to-Connect Fittings** (Team Alpha)
  - Quantity: 0, Threshold: 2
  - Status: OUT OF STOCK

- **Swerve Drive Module** (Central Supply)
  - Added to support transfer scenarios
  - Quantity: 12, Threshold: 4

## Test Coverage Summary

### ✅ Fully Covered Scenarios
- User roles and permissions
- Location configurations (different storage modes)
- Categories with custom fields
- Vendors (global and location-specific)
- Storage locations (hierarchical and freeform)
- Items with various configurations
- Trust relationships (approved and pending)
- Transfers (pending, approved, completed, rejected, loans, charges, partial approvals)
- **Item checkouts (active, overdue, returned)**
- **Vendor contacts (location-specific)**
- **Location vendor notes**
- **Access requests (pending, approved, rejected)**
- **Low stock items**

### 📊 Data Statistics
- **Users**: 10 (admin, location owners, members)
- **Locations**: 3 (with different storage modes)
- **Items**: 30+ (including low stock items)
- **Transfers**: 8 (covering all major scenarios)
- **Checkouts**: 9 (active, overdue, returned)
- **Vendor Contacts**: 8
- **Location Vendor Notes**: 8
- **Access Requests**: 6 (pending, approved, rejected)

## Usage

Run all seeders:
```bash
php artisan migrate:fresh --seed
```

Or run specific seeders:
```bash
php artisan db:seed --class=ItemCheckoutSeeder
php artisan db:seed --class=VendorDataSeeder
php artisan db:seed --class=AccessRequestSeeder
```

