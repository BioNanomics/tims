# Bulk Item Import Feature - Implementation Plan

## Overview

This document outlines the implementation plan for a bulk import feature that allows users with "inventory manager" role or higher to upload and import item records via CSV or Excel (.xlsx) files. The feature includes column mapping, cell-level validation, and create/update merge logic with conflict resolution.

## 1. Questions & Clarifications Needed

### 1.1 Unique Identifier for Merge Logic
**Question:** Which field(s) should be used to determine if an item already exists?
Use fuzzy matching on name, and make sure that the end user can override the match if it's incorrect.

### 1.2 Relationship Fields in CSV
**Question:** How should related entities (categories, vendors, storage locations) be specified in the CSV?
Do not import related entities via CSV.

### 1.3 Custom Fields in Import
**Question:** Should custom fields be included in the import?

Yes. Column headers matching custom field names (exact match, case-sensitive) will be mapped to custom fields. Validation will be performed based on the field type and requirements defined in the category.

### 1.4 File Size and Row Limits
**Question:** What are the maximum file size and row count limits?

- Maximum file size: 10 MB
- Maximum rows: 10,000 rows
- Files exceeding these limits should show a clear error message
- For larger imports, recommend splitting into multiple files

### 1.5 Batch Processing Strategy
**Question:** Should large imports be processed synchronously or in background jobs?

- Imports ≤ 1,000 rows: Process synchronously with progress indicator
- Imports > 1,000 rows: Use Laravel queue jobs with job status tracking
- For MVP, implement synchronous processing only, add queue support in future iteration

### 1.6 Partial Import Handling
**Question:** If some rows fail validation, should we allow importing only the valid rows?

Yes. After validation, show summary of valid vs invalid rows. Allow user to:
- Fix errors and re-upload
- Proceed with valid rows only (with confirmation)
- Download error report as CSV for offline fixing

### 1.7 Photo Upload Support
**Question:** Should bulk import support item photos?
No.

### 1.8 Audit Trail
**Question:** Should imports be logged for audit purposes?

Yes. Add to the item history table with a new event type `imported`.

### 1.9 Template Download
**Question:** Should we provide a CSV template download?

Yes. Provide a "Download Template" button that generates a CSV with:
- All standard item fields as headers
- Custom fields from selected categories (optional filter)
- Example row with sample data
- Comments/notes explaining each field

### 1.10 Dry Run Mode
**Question:** Should there be a preview-only mode before actual import?

Yes. The multi-step workflow includes a "Review" step showing exactly what will be created/updated before final confirmation. This serves as the dry run.

## 2. Edge Cases & Considerations

### 2.1 File Format Issues

| Edge Case | Handling Strategy |
|-----------|------------------|
| **Empty file** | Detect during parsing, show error: "File contains no data rows" |
| **Headers only** | Same as empty file |
| **Non-UTF-8 encoding** | Attempt auto-detection and conversion, show warning if special characters detected |
| **Malformed CSV** | Use robust CSV parser (league/csv) with error recovery, report specific line numbers |
| **Excel with multiple sheets** | Use first sheet by default, show warning if multiple sheets detected |
| **Excel with formulas** | Extract calculated values only, not formulas |
| **Excel with merged cells** | Unmerge and use top-left cell value |
| **Inconsistent column count** | Pad missing columns with empty values, trim extra columns |
| **Embedded newlines in cells** | Handle correctly with proper CSV parsing (quoted fields) |

### 2.2 Data Validation Issues

| Edge Case | Handling Strategy |
|-----------|------------------|
| **Missing required fields** | Mark row as invalid, show error: "Name is required" |
| **Invalid data types** | Show specific error: "Price must be a number", "Consumable must be true/false" |
| **Negative quantities** | Allow (could be intentional for adjustments), but show warning |
| **Invalid dates** | Show error with expected format: "Date must be YYYY-MM-DD" |
| **Invalid boolean values** | Accept: true/false, yes/no, 1/0, y/n (case-insensitive) |
| **Text in numeric fields** | Show error: "Quantity must be a whole number" |
| **Decimal in integer fields** | Round to nearest integer, show warning |
| **Very large numbers** | Validate against database column limits (INT max: 2,147,483,647) |
| **Special characters** | Allow in text fields, sanitize for XSS prevention |
| **Emoji in text fields** | Allow (database supports UTF-8mb4) |

### 2.4 Duplicate and Conflict Issues

| Edge Case | Handling Strategy |
|-----------|------------------|
| **Duplicate rows in file** | Detect and show warning: "Row 5 and 12 have same SKU", use last occurrence |
| **SKU exists, name different** | Treat as update, show in merge review with both names highlighted |
| **Name exists, no SKU** | Treat as update if name matches exactly (case-insensitive) |
| **Multiple items match** | Show error: "Multiple items found with name 'Widget'", require SKU |
| **Concurrent modifications** | Use database transactions, last write wins, log conflicts |

### 2.5 Performance and Scale Issues

| Edge Case | Handling Strategy |
|-----------|------------------|
| **Very large files (10,000+ rows)** | Show error, recommend splitting file |
| **Memory limits** | Use streaming/chunked parsing, process in batches of 1,000 rows |
| **Session timeout** | Store import state in database, allow resuming |
| **Database timeout** | Use transactions with reasonable batch sizes, implement retry logic |
| **Slow relationship lookups** | Cache category/vendor/storage location lookups during import |

### 2.6 Permission and Security Issues

| Edge Case | Handling Strategy |
|-----------|------------------|
| **Permission revoked mid-import** | Check permissions before final execution, abort if lost |
| **Malicious file content** | Validate MIME type, scan for malware if possible, sanitize all data |
| **SQL injection attempts** | Use parameterized queries (Eloquent ORM handles this) |
| **XSS attempts** | Sanitize all text fields before storage and display |
| **File upload attacks** | Validate file type, size, store in non-executable directory |
| **Rate limiting** | Limit to 5 imports per user per hour |

### 2.7 Custom Field Issues

| Edge Case | Handling Strategy |
|-----------|------------------|
| **Custom field not in category** | Show warning: "Field 'Serial Number' not defined in selected categories" |
| **Required custom field missing** | Mark row as invalid if item has category requiring the field |
| **Invalid select option** | Show error: "Value 'XYZ' not in allowed options for field 'Condition'" |
| **Type mismatch** | Validate based on field type (text, number, date, boolean, select) |
| **Multiple categories with conflicting fields** | Merge field definitions, validate against all |

## 3. Technical Architecture

### 3.1 Backend Components

#### 3.1.1 Database Schema

**New Table: `item_import_sessions`**
```sql
CREATE TABLE item_import_sessions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    location_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    file_path VARCHAR(255) NOT NULL,
    file_name VARCHAR(255) NOT NULL,
    file_size INT UNSIGNED NOT NULL,
    status ENUM('uploaded', 'parsed', 'mapped', 'validated', 'completed', 'failed') DEFAULT 'uploaded',
    column_mappings JSON NULL,
    validation_results JSON NULL,
    merge_decisions JSON NULL,
    total_rows INT UNSIGNED DEFAULT 0,
    valid_rows INT UNSIGNED DEFAULT 0,
    invalid_rows INT UNSIGNED DEFAULT 0,
    created_count INT UNSIGNED DEFAULT 0,
    updated_count INT UNSIGNED DEFAULT 0,
    failed_count INT UNSIGNED DEFAULT 0,
    error_log JSON NULL,
    completed_at TIMESTAMP NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (location_id) REFERENCES locations(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_location_user (location_id, user_id),
    INDEX idx_status (status)
);
```

**New Table: `item_import_logs`**
```sql
CREATE TABLE item_import_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    import_session_id BIGINT UNSIGNED NOT NULL,
    location_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    file_name VARCHAR(255) NOT NULL,
    rows_processed INT UNSIGNED NOT NULL,
    rows_created INT UNSIGNED NOT NULL,
    rows_updated INT UNSIGNED NOT NULL,
    rows_failed INT UNSIGNED NOT NULL,
    summary JSON NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (import_session_id) REFERENCES item_import_sessions(id) ON DELETE CASCADE,
    FOREIGN KEY (location_id) REFERENCES locations(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_location (location_id),
    INDEX idx_user (user_id)
);
```

#### 3.1.2 Models

**ItemImportSession Model**
- Eloquent model for `item_import_sessions` table
- Relationships: belongsTo User, belongsTo Location
- Casts: column_mappings, validation_results, merge_decisions, error_log as arrays
- Methods:
  - `markAsParsed()` - Update status to 'parsed'
  - `markAsValidated()` - Update status to 'validated'
  - `markAsCompleted()` - Update status to 'completed'
  - `markAsFailed()` - Update status to 'failed'
  - `storeValidationResults($results)` - Store validation errors
  - `storeMergeDecisions($decisions)` - Store user's merge choices

**ItemImportLog Model**
- Eloquent model for `item_import_logs` table
- Relationships: belongsTo User, belongsTo Location, belongsTo ItemImportSession
- Casts: summary as array
- Static method: `log($session, $summary)` - Create log entry

#### 3.1.3 Controller: ItemImportController

**Location:** `app/Http/Controllers/ItemImportController.php`

**Methods:**

1. **index(Location $location)** - Show import page
   - Authorization: `Gate::authorize('manageInventory', $location)`
   - Returns: Inertia view with active import sessions

2. **uploadFile(Request $request, Location $location)** - Handle file upload
   - Validation: file required, mimes:csv,xlsx, max:10240 (10MB)
   - Store file in storage/app/imports/{location_id}/
   - Create ItemImportSession record
   - Return: session ID and file info

3. **parseFile(Location $location, ItemImportSession $session)** - Parse uploaded file
   - Read file and extract headers
   - Extract first 5 rows as sample data
   - Detect column mappings (auto-suggest)
   - Update session status to 'parsed'
   - Return: headers, sample data, suggested mappings

4. **saveMapping(Request $request, Location $location, ItemImportSession $session)** - Save column mappings
   - Validation: mappings array, required fields mapped
   - Store mappings in session
   - Update session status to 'mapped'
   - Return: success

5. **validateData(Location $location, ItemImportSession $session)** - Validate all rows
   - Parse entire file
   - Validate each row using ItemImportService
   - Store validation results in session
   - Update session status to 'validated'
   - Return: validation summary and errors

6. **previewImport(Location $location, ItemImportSession $session)** - Preview create/update operations
   - Identify which items will be created vs updated
   - For updates, show existing vs incoming values
   - Detect conflicts
   - Return: preview data with merge suggestions

7. **executeImport(Request $request, Location $location, ItemImportSession $session)** - Execute the import
   - Validation: merge_decisions required for updates
   - Process each valid row
   - Create/update items with relationships
   - Create item history entries
   - Create import log
   - Update session status to 'completed'
   - Return: import summary

8. **downloadTemplate(Location $location)** - Download CSV template
   - Generate CSV with all item fields
   - Include custom fields from location's categories (optional filter)
   - Add example row
   - Return: CSV file download

9. **downloadErrors(Location $location, ItemImportSession $session)** - Download error report
   - Generate CSV with validation errors
   - Include row number, field, value, error message
   - Return: CSV file download

10. **destroy(Location $location, ItemImportSession $session)** - Cancel/delete import session
    - Delete uploaded file
    - Delete session record
    - Return: success

#### 3.1.4 Service: ItemImportService

**Location:** `app/Services/ItemImportService.php`

**Methods:**

1. **parseCSV(string $filePath): array** - Parse CSV file
   - Use league/csv library
   - Handle encoding detection and conversion
   - Return: array of rows with headers as keys

2. **parseExcel(string $filePath): array** - Parse Excel file
   - Use PhpSpreadsheet library
   - Read first sheet only
   - Convert to array format
   - Return: array of rows with headers as keys

3. **detectColumnMappings(array $headers): array** - Auto-detect column mappings
   - Match headers to item fields (case-insensitive, fuzzy matching)
   - Mapping rules:
     - "name", "item name", "product name" → name
     - "sku", "item number", "part number" → sku
     - "price", "cost", "unit price" → price
     - "quantity", "qty", "stock", "on hand" → quantity_on_hand
     - "restock", "min quantity", "threshold" → restock_threshold
     - "consumable", "is consumable" → consumable
     - "notes", "description", "comments" → notes
     - "storage", "location", "bin" → storage_location
     - "categories", "category" → categories
     - "vendors", "vendor", "supplier" → vendors
   - Return: array of suggested mappings

4. **validateRow(array $row, array $mappings, Location $location): array** - Validate single row
   - Extract values based on mappings
   - Validate required fields (name)
   - Validate data types (price: numeric, quantity: integer, consumable: boolean)
   - Validate constraints (price >= 0, quantity >= 0)
   - Validate relationships (categories, vendors, storage locations exist)
   - Validate custom fields based on category definitions
   - Return: array of errors (empty if valid)

5. **findExistingItem(array $data, Location $location): ?Item** - Find existing item
   - If SKU provided and not empty, search by SKU
   - Otherwise, search by name (case-insensitive exact match)
   - Return: Item model or null

6. **createItem(array $data, Location $location, array $mappings): Item** - Create new item
   - Create item record
   - Attach categories
   - Attach vendors
   - Attach storage locations
   - Create item history entry
   - Return: created Item

7. **updateItem(Item $item, array $data, array $mergeDecisions): Item** - Update existing item
   - Apply merge decisions (keep existing, use incoming, or custom value)
   - Update item record
   - Sync categories
   - Sync vendors
   - Sync storage locations
   - Create item history entry
   - Return: updated Item

8. **resolveRelationships(array $data, Location $location): array** - Resolve relationship names to IDs
   - Parse comma-separated category names, find or create
   - Parse comma-separated vendor names, find (error if not found)
   - Parse storage location paths, find or create
   - Return: array with category_ids, vendor_ids, storage_location_ids

9. **validateCustomFields(array $customFieldValues, array $categoryIds): array** - Validate custom fields
   - Get custom field definitions from categories
   - Validate each field based on type and requirements
   - Return: array of errors

#### 3.1.5 Required PHP Packages

Add to `composer.json`:
```json
{
    "require": {
        "league/csv": "^9.0",
        "phpoffice/phpspreadsheet": "^1.29"
    }
}
```

### 3.2 Frontend Components

#### 3.2.1 Page Components

**1. Import/Index.vue** - Main import page with stepper
- Location: `resources/js/Pages/Locations/Items/Import/Index.vue`
- Props: location, activeSession (if resuming)
- Features:
  - Multi-step wizard (Upload → Map → Validate → Review → Complete)
  - Progress indicator
  - Step navigation
  - Session state management

**2. Import/Upload.vue** - File upload step
- Features:
  - Drag-and-drop file upload
  - File type validation (CSV, XLSX only)
  - File size display
  - Upload progress bar
  - "Download Template" button
  - File preview (name, size, type, row count estimate)

**3. Import/MapColumns.vue** - Column mapping step
- Features:
  - Table showing detected columns with sample data
  - Dropdown for each column to select target field
  - "Skip this column" option
  - Auto-suggested mappings (highlighted)
  - Required field indicators
  - Validation: ensure required fields are mapped
  - "Save Mapping" button

**4. Import/ValidateData.vue** - Data validation step
- Features:
  - Summary card (total rows, valid, invalid)
  - Filterable error table (by error type, column)
  - Error details: row number, column, value, error message
  - "Download Error Report" button
  - Option to proceed with valid rows only
  - "Re-upload File" button to fix errors offline

**5. Import/ReviewMerges.vue** - Merge conflict resolution step
- Features:
  - Two tabs: "New Items" and "Updates"
  - New Items tab: List of items to be created
  - Updates tab: Side-by-side comparison table
    - Columns: Field, Existing Value, Incoming Value, Action
    - Action dropdown: Keep Existing, Use Incoming
  - "Apply All Incoming" button for bulk decision
  - Summary: X new items, Y updates
  - Highlight which existing item will be updated (by SKU or name)

**6. Import/Complete.vue** - Import results summary
- Features:
  - Success message
  - Summary cards: Created, Updated, Failed
  - Error details if any failures
  - "View Imported Items" link (filtered to show recent imports)
  - "Start New Import" button
  - Import log details (timestamp, user, file name)

#### 3.2.2 Reusable Components

**1. FileUploadZone.vue** - Drag-and-drop file upload component
- Props: accept (file types), maxSize, disabled
- Emits: file-selected, error
- Features: Drag-and-drop, click to browse, file validation

**2. ColumnMappingRow.vue** - Single column mapping row
- Props: column (header name), sampleData (array), availableFields, selectedField
- Emits: update:selectedField
- Features: Dropdown with field options, sample data preview

**3. ValidationErrorRow.vue** - Single validation error row
- Props: error (row, column, value, message)
- Features: Formatted display with row number, field name, error message

**4. MergeComparisonRow.vue** - Single merge comparison row
- Props: field, existingValue, incomingValue, decision
- Emits: update:decision
- Features: Side-by-side comparison, action dropdown

**5. ImportProgressBar.vue** - Progress indicator for import execution
- Props: current, total, status
- Features: Animated progress bar, percentage display, status message

#### 3.2.3 TypeScript Interfaces

**Location:** `resources/js/types/import.ts`

```typescript
export interface ImportSession {
    id: number;
    location_id: number;
    user_id: number;
    file_name: string;
    file_size: number;
    status: 'uploaded' | 'parsed' | 'mapped' | 'validated' | 'completed' | 'failed';
    column_mappings: ColumnMapping[] | null;
    validation_results: ValidationResults | null;
    total_rows: number;
    valid_rows: number;
    invalid_rows: number;
    created_at: string;
    updated_at: string;
}

export interface ColumnMapping {
    sourceColumn: string;
    targetField: string | null; // null means skip
    sampleData: string[];
}

export interface ValidationResults {
    errors: ValidationError[];
    summary: {
        total: number;
        valid: number;
        invalid: number;
    };
}

export interface ValidationError {
    row: number;
    column: string;
    value: any;
    message: string;
    type: 'error' | 'warning';
}

export interface ImportPreview {
    newItems: PreviewItem[];
    updates: UpdatePreview[];
}

export interface PreviewItem {
    rowNumber: number;
    data: Record<string, any>;
}

export interface UpdatePreview {
    rowNumber: number;
    existingItem: {
        id: number;
        name: string;
        sku: string | null;
    };
    fields: FieldComparison[];
}

export interface FieldComparison {
    field: string;
    label: string;
    existingValue: any;
    incomingValue: any;
    decision: 'keep_existing' | 'use_incoming';
}

export interface ImportSummary {
    created: number;
    updated: number;
    failed: number;
    errors: ValidationError[];
}
```

### 3.3 Routes

**Location:** `routes/web.php`

Add to the authenticated routes group:

```php
// Item import routes
Route::get('/locations/{location}/items/import', [ItemImportController::class, 'index'])
    ->name('locations.items.import.index');
Route::post('/locations/{location}/items/import/upload', [ItemImportController::class, 'uploadFile'])
    ->name('locations.items.import.upload');
Route::get('/locations/{location}/items/import/{session}/parse', [ItemImportController::class, 'parseFile'])
    ->name('locations.items.import.parse');
Route::post('/locations/{location}/items/import/{session}/mapping', [ItemImportController::class, 'saveMapping'])
    ->name('locations.items.import.mapping');
Route::get('/locations/{location}/items/import/{session}/validate', [ItemImportController::class, 'validateData'])
    ->name('locations.items.import.validate');
Route::get('/locations/{location}/items/import/{session}/preview', [ItemImportController::class, 'previewImport'])
    ->name('locations.items.import.preview');
Route::post('/locations/{location}/items/import/{session}/execute', [ItemImportController::class, 'executeImport'])
    ->name('locations.items.import.execute');
Route::get('/locations/{location}/items/import/template', [ItemImportController::class, 'downloadTemplate'])
    ->name('locations.items.import.template');
Route::get('/locations/{location}/items/import/{session}/errors', [ItemImportController::class, 'downloadErrors'])
    ->name('locations.items.import.errors');
Route::delete('/locations/{location}/items/import/{session}', [ItemImportController::class, 'destroy'])
    ->name('locations.items.import.destroy');
```

### 3.4 Data Flow Diagram

```
┌─────────────┐
│   User      │
└──────┬──────┘
       │
       │ 1. Upload File
       ▼
┌─────────────────────────────────────┐
│  ItemImportController::uploadFile   │
│  - Validate file                    │
│  - Store in storage/imports/        │
│  - Create ImportSession             │
└──────┬──────────────────────────────┘
       │
       │ 2. Parse File
       ▼
┌─────────────────────────────────────┐
│  ItemImportController::parseFile    │
│  - ItemImportService::parseCSV()    │
│  - Extract headers & sample data    │
│  - Auto-detect mappings             │
└──────┬──────────────────────────────┘
       │
       │ 3. User Maps Columns
       ▼
┌─────────────────────────────────────┐
│  ItemImportController::saveMapping  │
│  - Validate mappings                │
│  - Store in session                 │
└──────┬──────────────────────────────┘
       │
       │ 4. Validate Data
       ▼
┌─────────────────────────────────────┐
│  ItemImportController::validateData │
│  - Parse all rows                   │
│  - ItemImportService::validateRow() │
│  - Store validation results         │
└──────┬──────────────────────────────┘
       │
       │ 5. Preview Import
       ▼
┌─────────────────────────────────────┐
│  ItemImportController::preview      │
│  - ItemImportService::findExisting()│
│  - Identify creates vs updates      │
│  - Generate comparison data         │
└──────┬──────────────────────────────┘
       │
       │ 6. User Reviews & Confirms
       ▼
┌─────────────────────────────────────┐
│  ItemImportController::execute      │
│  - Process each valid row           │
│  - ItemImportService::createItem()  │
│  - ItemImportService::updateItem()  │
│  - Create ItemHistory entries       │
│  - Create ImportLog                 │
└──────┬──────────────────────────────┘
       │
       │ 7. Show Results
       ▼
┌─────────────┐
│  Complete   │
│   Summary   │
└─────────────┘
```

## 4. Step-by-Step Implementation Plan

### Phase 1: Setup & Dependencies (2-3 hours)

**Task 1.1:** Install PHP packages
- Run: `composer require league/csv phpoffice/phpspreadsheet`
- Verify installation
- **Complexity:** Low

**Task 1.2:** Create database migrations
- Create migration for `item_import_sessions` table
- Create migration for `item_import_logs` table
- Run migrations
- **Complexity:** Low

**Task 1.3:** Create Eloquent models
- Create `ItemImportSession` model with relationships and casts
- Create `ItemImportLog` model with relationships
- **Complexity:** Low

**Task 1.4:** Add routes
- Add all import routes to `routes/web.php`
- Test route registration with `php artisan route:list`
- **Complexity:** Low

### Phase 2: Backend - File Upload & Parsing (4-5 hours)

**Task 2.1:** Create ItemImportController skeleton
- Create controller file
- Add authorization checks
- Implement `index()` method
- **Complexity:** Low

**Task 2.2:** Implement file upload
- Implement `uploadFile()` method
- Add file validation (type, size)
- Store file in `storage/app/imports/{location_id}/`
- Create ImportSession record
- **Complexity:** Medium

**Task 2.3:** Create ItemImportService
- Create service class
- Implement `parseCSV()` using league/csv
- Implement `parseExcel()` using PhpSpreadsheet
- Handle encoding detection
- **Complexity:** Medium

**Task 2.4:** Implement file parsing
- Implement `parseFile()` controller method
- Extract headers and sample data (first 5 rows)
- Update session status
- **Complexity:** Medium

**Task 2.5:** Write unit tests for parsing
- Test CSV parsing with various formats
- Test Excel parsing
- Test encoding handling
- Test malformed files
- **Complexity:** Medium

### Phase 3: Backend - Column Mapping (3-4 hours)

**Task 3.1:** Implement auto-detection
- Implement `detectColumnMappings()` in service
- Create fuzzy matching logic for common field names
- Handle custom fields detection
- **Complexity:** Medium

**Task 3.2:** Implement mapping validation
- Validate that required fields are mapped
- Validate that target fields are valid
- Check for duplicate mappings
- **Complexity:** Low

**Task 3.3:** Implement saveMapping controller method
- Validate mapping data
- Store in session
- Update session status
- **Complexity:** Low

**Task 3.4:** Write unit tests for mapping
- Test auto-detection with various header names
- Test mapping validation
- Test edge cases (empty mappings, invalid fields)
- **Complexity:** Medium

### Phase 4: Backend - Data Validation (6-8 hours)

**Task 4.1:** Implement basic field validation
- Implement `validateRow()` in service
- Validate required fields (name)
- Validate data types (string, number, boolean, date)
- **Complexity:** Medium

**Task 4.2:** Implement constraint validation
- Validate numeric ranges (price >= 0, quantity >= 0)
- Validate string lengths (max 255 for most fields)
- Validate boolean values (accept multiple formats)
- **Complexity:** Medium

**Task 4.3:** Implement relationship validation
- Implement `resolveRelationships()` in service
- Validate categories exist
- Validate vendors exist
- Validate storage locations exist
- **Complexity:** Medium

**Task 4.4:** Implement custom field validation
- Implement `validateCustomFields()` in service
- Get custom field definitions from categories
- Validate based on field type
- Validate required custom fields
- Validate select options
- **Complexity:** High

**Task 4.5:** Implement validateData controller method
- Parse entire file
- Validate each row
- Collect all errors
- Store validation results in session
- Return summary and errors
- **Complexity:** Medium

**Task 4.6:** Write unit tests for validation
- Test all validation rules
- Test error message formatting
- Test edge cases
- **Complexity:** High

### Phase 5: Backend - Merge Detection (4-5 hours)

**Task 5.1:** Implement findExistingItem
- Search by SKU if present
- Fall back to name search
- Handle case-insensitive matching
- **Complexity:** Medium

**Task 5.2:** Implement previewImport controller method
- Identify new items vs updates
- For updates, compare existing vs incoming values
- Detect conflicts
- Generate comparison data
- **Complexity:** Medium

**Task 5.3:** Write unit tests for merge detection
- Test SKU matching
- Test name matching
- Test conflict detection
- **Complexity:** Medium

### Phase 6: Backend - Import Execution (5-6 hours)

**Task 6.1:** Implement createItem in service
- Create item record
- Attach categories
- Attach vendors with pivot data
- Attach storage locations
- Set custom field values
- **Complexity:** Medium

**Task 6.2:** Implement updateItem in service
- Apply merge decisions
- Update item record
- Sync relationships
- Update custom field values
- **Complexity:** Medium

**Task 6.3:** Implement executeImport controller method
- Process each valid row
- Create or update items
- Create ItemHistory entries
- Handle errors gracefully
- Use database transactions
- **Complexity:** High

**Task 6.4:** Implement import logging
- Create ItemImportLog entry
- Store summary data
- Update session status
- **Complexity:** Low

**Task 6.5:** Write unit tests for import execution
- Test item creation
- Test item updates
- Test relationship handling
- Test error handling
- Test transaction rollback
- **Complexity:** High

### Phase 7: Frontend - Upload UI (3-4 hours)

**Task 7.1:** Create Import/Index.vue
- Set up multi-step wizard layout
- Implement step navigation
- Add progress indicator
- **Complexity:** Medium

**Task 7.2:** Create FileUploadZone component
- Implement drag-and-drop
- Implement click-to-browse
- Add file validation
- Show file preview
- **Complexity:** Medium

**Task 7.3:** Create Import/Upload.vue
- Use FileUploadZone component
- Implement file upload to backend
- Show upload progress
- Add "Download Template" button
- **Complexity:** Medium

**Task 7.4:** Implement template download
- Implement `downloadTemplate()` controller method
- Generate CSV with all fields
- Include example row
- **Complexity:** Low

### Phase 8: Frontend - Column Mapping UI (5-6 hours)

**Task 8.1:** Create ColumnMappingRow component
- Display column header and sample data
- Dropdown for target field selection
- "Skip" option
- **Complexity:** Low

**Task 8.2:** Create Import/MapColumns.vue
- Display all columns with ColumnMappingRow
- Show auto-suggested mappings
- Validate required fields are mapped
- Save mappings to backend
- **Complexity:** Medium

**Task 8.3:** Add TypeScript interfaces
- Create `resources/js/types/import.ts`
- Define all import-related interfaces
- **Complexity:** Low

**Task 8.4:** Test column mapping UI
- Test with various CSV files
- Test auto-detection
- Test validation
- **Complexity:** Low

### Phase 9: Frontend - Validation UI (4-5 hours)

**Task 9.1:** Create ValidationErrorRow component
- Display error details
- Format row number, column, value, message
- **Complexity:** Low

**Task 9.2:** Create Import/ValidateData.vue
- Display validation summary
- Show error table with filtering
- Implement "Download Error Report" button
- Add "Proceed with valid rows" option
- **Complexity:** Medium

**Task 9.3:** Implement error report download
- Implement `downloadErrors()` controller method
- Generate CSV with error details
- **Complexity:** Low

**Task 9.4:** Test validation UI
- Test with files containing errors
- Test filtering
- Test error report download
- **Complexity:** Low

### Phase 10: Frontend - Merge Review UI (6-7 hours)

**Task 10.1:** Create MergeComparisonRow component
- Display field name, existing value, incoming value
- Dropdown for decision (keep/use incoming)
- **Complexity:** Low

**Task 10.2:** Create Import/ReviewMerges.vue
- Implement tabs for new items and updates
- Display new items list
- Display updates with MergeComparisonRow
- Implement "Apply All Incoming" button
- Show summary counts
- **Complexity:** High

**Task 10.3:** Test merge review UI
- Test with files containing updates
- Test decision making
- Test bulk actions
- **Complexity:** Medium

### Phase 11: Frontend - Execution & Results (3-4 hours)

**Task 11.1:** Create ImportProgressBar component
- Animated progress bar
- Status message
- **Complexity:** Low

**Task 11.2:** Implement import execution
- Call executeImport endpoint
- Show progress indicator
- Handle errors
- **Complexity:** Medium

**Task 11.3:** Create Import/Complete.vue
- Display import summary
- Show created/updated/failed counts
- Display error details if any
- Add "View Imported Items" link
- Add "Start New Import" button
- **Complexity:** Medium

**Task 11.4:** Test execution and results
- Test successful import
- Test partial failure
- Test complete failure
- **Complexity:** Medium

### Phase 12: Testing (8-10 hours)

**Task 12.1:** Write feature tests
- Test upload endpoint with auth and permissions
- Test parse endpoint
- Test mapping endpoint
- Test validation endpoint
- Test preview endpoint
- Test execute endpoint
- **Complexity:** High

**Task 12.2:** Write integration tests
- Test full import flow (create only)
- Test full import flow (update only)
- Test full import flow (mixed)
- Test with relationships
- Test with custom fields
- **Complexity:** High

**Task 12.3:** Write E2E tests
- Test complete user journey
- Test error scenarios
- Test permission checks
- **Complexity:** High

**Task 12.4:** Manual testing
- Test with large files (1000+ rows)
- Test with special characters
- Test with various file formats
- Test concurrent imports
- Test session timeout
- **Complexity:** Medium

### Phase 13: Documentation & Polish (2-3 hours)

**Task 13.1:** Add user documentation
- Create help text for each step
- Add tooltips for field mappings
- Document CSV format requirements
- **Complexity:** Low

**Task 13.2:** Add navigation link
- Add "Import Items" link to items index page
- Add permission check
- **Complexity:** Low

**Task 13.3:** Performance optimization
- Implement chunked processing for large files
- Add caching for relationship lookups
- Optimize database queries
- **Complexity:** Medium

**Task 13.4:** Final polish
- Add loading states
- Improve error messages
- Add confirmation dialogs
- Test accessibility
- **Complexity:** Low

## 5. Testing Plan

### 5.1 Unit Tests

**ItemImportService Tests** (`tests/Unit/ItemImportServiceTest.php`)

1. **parseCSV()**
   - Test with valid CSV file
   - Test with UTF-8 encoded file
   - Test with non-UTF-8 encoded file
   - Test with malformed CSV (missing quotes)
   - Test with embedded newlines in cells
   - Test with empty file
   - Test with headers only

2. **parseExcel()**
   - Test with valid XLSX file
   - Test with multiple sheets (should use first)
   - Test with formulas (should extract values)
   - Test with merged cells
   - Test with empty file

3. **detectColumnMappings()**
   - Test with exact matches (name → name)
   - Test with fuzzy matches (item name → name)
   - Test with custom fields
   - Test with no matches
   - Test with ambiguous matches

4. **validateRow()**
   - Test with valid data
   - Test with missing required field (name)
   - Test with invalid data types
   - Test with negative numbers
   - Test with invalid boolean values
   - Test with invalid dates
   - Test with non-existent relationships
   - Test with invalid custom field values

5. **findExistingItem()**
   - Test SKU match
   - Test name match (case-insensitive)
   - Test no match
   - Test multiple matches (should return first)

6. **createItem()**
   - Test basic item creation
   - Test with categories
   - Test with vendors
   - Test with storage locations
   - Test with custom fields

7. **updateItem()**
   - Test basic update
   - Test with merge decisions
   - Test relationship sync
   - Test custom field updates

8. **resolveRelationships()**
   - Test category name resolution
   - Test vendor name resolution
   - Test storage location path resolution
   - Test non-existent entities
   - Test comma-separated lists

9. **validateCustomFields()**
   - Test text field validation
   - Test number field validation
   - Test date field validation
   - Test boolean field validation
   - Test select field validation
   - Test multiselect field validation
   - Test required field validation

### 5.2 Feature Tests

**ItemImportController Tests** (`tests/Feature/ItemImportTest.php`)

1. **index()**
   - Test authorized user can access
   - Test unauthorized user cannot access
   - Test member role cannot access (inventory_manager+ only)

2. **uploadFile()**
   - Test valid CSV upload
   - Test valid XLSX upload
   - Test invalid file type (PDF, etc.)
   - Test file too large (> 10MB)
   - Test missing file
   - Test creates ImportSession record
   - Test stores file in correct location

3. **parseFile()**
   - Test returns headers and sample data
   - Test returns suggested mappings
   - Test updates session status
   - Test with non-existent session

4. **saveMapping()**
   - Test saves valid mappings
   - Test rejects mappings without required fields
   - Test rejects invalid target fields
   - Test updates session status

5. **validateData()**
   - Test validates all rows
   - Test returns validation errors
   - Test stores results in session
   - Test updates session status

6. **previewImport()**
   - Test identifies new items
   - Test identifies updates
   - Test generates comparison data
   - Test with no existing items
   - Test with all existing items

7. **executeImport()**
   - Test creates new items
   - Test updates existing items
   - Test creates ItemHistory entries
   - Test creates ImportLog entry
   - Test updates session status
   - Test handles errors gracefully
   - Test transaction rollback on error

8. **downloadTemplate()**
   - Test generates CSV file
   - Test includes all standard fields
   - Test includes custom fields (if requested)
   - Test includes example row

9. **downloadErrors()**
   - Test generates error report CSV
   - Test includes all error details
   - Test with no errors (empty file)

10. **destroy()**
    - Test deletes session
    - Test deletes uploaded file
    - Test requires authorization

### 5.3 Integration Tests

**Full Import Flow Tests** (`tests/Feature/ItemImportIntegrationTest.php`)

1. **test_can_import_new_items()**
   - Upload CSV with new items
   - Map columns
   - Validate data
   - Execute import
   - Verify items created in database
   - Verify relationships attached
   - Verify custom fields stored

2. **test_can_update_existing_items()**
   - Create existing items
   - Upload CSV with matching SKUs
   - Map columns
   - Validate data
   - Review and approve updates
   - Execute import
   - Verify items updated in database
   - Verify ItemHistory entries created

3. **test_can_import_mixed_create_and_update()**
   - Create some existing items
   - Upload CSV with mix of new and existing
   - Complete full flow
   - Verify correct creates and updates

4. **test_handles_validation_errors()**
   - Upload CSV with invalid data
   - Verify validation errors returned
   - Proceed with valid rows only
   - Verify only valid rows imported

5. **test_handles_relationship_creation()**
   - Upload CSV with new category names
   - Verify categories created automatically
   - Verify items linked to categories

6. **test_handles_custom_fields()**
   - Create category with custom fields
   - Upload CSV with custom field values
   - Verify custom fields validated
   - Verify custom fields stored correctly

7. **test_permission_checks()**
   - Test inventory_manager can import
   - Test admin can import
   - Test member cannot import
   - Test user from different location cannot import

### 5.4 E2E Tests (Playwright)

**Import Flow Tests** (`tests/playwright/import.spec.ts`)

1. **test_complete_import_flow()**
   - Navigate to import page
   - Upload CSV file
   - Verify file preview shown
   - Proceed to mapping step
   - Verify auto-suggested mappings
   - Adjust mappings if needed
   - Save mappings
   - Proceed to validation step
   - Verify validation summary
   - Proceed to review step
   - Verify new items and updates shown
   - Execute import
   - Verify success message
   - Verify items appear in item list

2. **test_validation_error_handling()**
   - Upload CSV with errors
   - Verify errors shown in validation step
   - Download error report
   - Verify error report contains correct data
   - Cancel import
   - Fix errors offline
   - Re-upload corrected file
   - Complete import successfully

3. **test_merge_conflict_resolution()**
   - Create existing item
   - Upload CSV with update
   - Navigate to review step
   - Verify side-by-side comparison shown
   - Change merge decision
   - Execute import
   - Verify item updated with chosen values

4. **test_template_download()**
   - Navigate to import page
   - Click "Download Template"
   - Verify CSV file downloaded
   - Verify template contains all fields

5. **test_permission_denied()**
   - Login as member role
   - Attempt to access import page
   - Verify 403 error or redirect

### 5.5 Manual Test Scenarios

1. **Large File Performance**
   - Upload CSV with 5,000 rows
   - Measure parsing time
   - Measure validation time
   - Measure import execution time
   - Verify no timeout errors
   - Verify memory usage acceptable

2. **Special Characters and Encoding**
   - Upload CSV with emoji in item names
   - Upload CSV with accented characters (é, ñ, ü)
   - Upload CSV with Asian characters (中文, 日本語)
   - Verify all characters preserved correctly

3. **All Field Types**
   - Upload CSV with all possible field types
   - Verify text fields accept long strings
   - Verify numeric fields accept decimals
   - Verify boolean fields accept various formats
   - Verify date fields accept various formats

4. **Relationship Handling**
   - Upload CSV with multiple categories per item
   - Upload CSV with multiple vendors per item
   - Upload CSV with hierarchical storage locations
   - Verify all relationships created correctly

5. **Custom Fields**
   - Create category with all custom field types
   - Upload CSV with custom field values
   - Verify text custom fields
   - Verify number custom fields
   - Verify date custom fields
   - Verify boolean custom fields
   - Verify select custom fields
   - Verify multiselect custom fields

6. **Concurrent Imports**
   - Start import in one browser tab
   - Start another import in different tab
   - Verify both complete successfully
   - Verify no data corruption

7. **Session Timeout**
   - Start import
   - Wait for session to timeout (or manually expire)
   - Attempt to continue import
   - Verify appropriate error message
   - Verify can restart import

8. **Permission Revoked Mid-Import**
   - Start import as inventory_manager
   - Have admin change role to member mid-import
   - Attempt to execute import
   - Verify permission denied error

## 6. Success Criteria

The bulk import feature will be considered complete and successful when:

1. **Functional Requirements Met:**
   - ✅ Users with inventory_manager role or higher can access import feature
   - ✅ CSV and Excel (.xlsx) files can be uploaded and parsed
   - ✅ Column mapping UI allows manual mapping with auto-suggestions
   - ✅ Cell-level validation shows detailed errors
   - ✅ Create vs update logic works correctly based on SKU/name
   - ✅ Merge conflict resolution UI shows side-by-side comparison
   - ✅ Import execution creates/updates items with all relationships
   - ✅ Import results summary shows created/updated/failed counts

2. **Quality Requirements Met:**
   - ✅ All unit tests pass (>90% code coverage for service layer)
   - ✅ All feature tests pass
   - ✅ All integration tests pass
   - ✅ All E2E tests pass
   - ✅ No security vulnerabilities (XSS, SQL injection, file upload attacks)
   - ✅ Performance acceptable (1000 rows in < 30 seconds)

3. **User Experience Requirements Met:**
   - ✅ Clear error messages with actionable suggestions
   - ✅ Progress indicators for long operations
   - ✅ Ability to download template and error reports
   - ✅ Intuitive multi-step wizard interface
   - ✅ Responsive design works on tablet and desktop

4. **Documentation Requirements Met:**
   - ✅ User documentation for import process
   - ✅ CSV format requirements documented
   - ✅ Code comments for complex logic
   - ✅ API documentation for import endpoints

## 7. Future Enhancements (Out of Scope for MVP)

1. **Background Job Processing**
   - Queue large imports (> 1,000 rows)
   - Email notification when import completes
   - Job progress tracking

2. **Advanced Features**
   - Schedule recurring imports
   - Import from URL (Google Sheets, etc.)
   - Photo upload via URLs in CSV
   - Undo import functionality
   - Import history with ability to re-run

3. **Performance Optimizations**
   - Streaming file parsing for very large files
   - Parallel processing of rows
   - Caching of relationship lookups

4. **Enhanced Validation**
   - Duplicate detection within file
   - Cross-field validation rules
   - Business rule validation (e.g., price must be > cost)

5. **Export Features**
   - Export items to CSV/Excel
   - Export with filters applied
   - Export templates with current data

## 8. Estimated Timeline

Based on the implementation plan above:

- **Phase 1-6 (Backend):** 24-31 hours
- **Phase 7-11 (Frontend):** 21-26 hours
- **Phase 12 (Testing):** 8-10 hours
- **Phase 13 (Documentation & Polish):** 2-3 hours

**Total Estimated Time:** 55-70 hours (approximately 7-9 working days for one developer)

**Recommended Approach:**
- Sprint 1 (Week 1): Phases 1-4 (Backend foundation)
- Sprint 2 (Week 2): Phases 5-8 (Backend completion + Frontend start)
- Sprint 3 (Week 3): Phases 9-13 (Frontend completion + Testing + Polish)

## 9. Dependencies and Prerequisites

1. **PHP Packages:**
   - league/csv (^9.0)
   - phpoffice/phpspreadsheet (^1.29)

2. **Existing System Components:**
   - Item model and CRUD operations
   - Category, Vendor, StorageLocation models
   - LocationPolicy with manageInventory permission
   - Inertia.js + Vue 3 + TypeScript frontend stack

3. **Infrastructure:**
   - Storage disk with sufficient space for uploaded files
   - Database with sufficient space for import sessions and logs
   - PHP memory_limit >= 256M for large file processing
   - PHP max_execution_time >= 300 seconds for large imports

4. **Team Skills:**
   - Laravel backend development
   - Vue 3 + TypeScript frontend development
   - CSV/Excel file format knowledge
   - Database transaction handling
   - E2E testing with Playwright

---

**Document Version:** 1.0
**Last Updated:** 2025-12-22
**Author:** AI Assistant
**Status:** Draft - Awaiting Review

