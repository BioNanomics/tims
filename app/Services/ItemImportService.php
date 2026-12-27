<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Item;
use App\Models\ItemHistory;
use App\Models\ItemImportSession;
use App\Models\Location;
use App\Models\User;
use App\Models\Vendor;
use App\Services\UnicodeNormalizer;
use App\Support\FractionParser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use League\Csv\Reader;
use League\Csv\Writer;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Csv;

class ItemImportService
{
    /**
     * Normalize quote characters in a string to straight quotes.
     * Converts curly/smart quotes to straight quotes for consistent comparison.
     */
    protected function normalizeQuotes(string $value): string
    {
        // Replace curly double quotes with straight quotes
        // U+201C (left) and U+201D (right)
        $value = str_replace([chr(0xE2).chr(0x80).chr(0x9C), chr(0xE2).chr(0x80).chr(0x9D)], '"', $value);
        // Replace curly single quotes with straight quotes
        // U+2018 (left) and U+2019 (right)
        $value = str_replace([chr(0xE2).chr(0x80).chr(0x98), chr(0xE2).chr(0x80).chr(0x99)], "'", $value);
        return $value;
    }

    /**
     * Core item fields that can be imported.
     */
    public const IMPORTABLE_FIELDS = [
        'name' => [
            'label' => 'Name',
            'required' => true,
            'type' => 'string',
        ],
        'sku' => [
            'label' => 'SKU',
            'required' => false,
            'type' => 'string',
        ],
        'price' => [
            'label' => 'Price',
            'required' => false,
            'type' => 'decimal',
        ],
        'cost' => [
            'label' => 'Cost',
            'required' => false,
            'type' => 'decimal',
        ],
        'quantity_on_hand' => [
            'label' => 'Quantity',
            'required' => false, // Required for new items, optional for updates (preserves existing value)
            'type' => 'integer',
        ],
        'restock_threshold' => [
            'label' => 'Restock Threshold',
            'required' => false,
            'type' => 'integer',
        ],
        'consumable' => [
            'label' => 'Consumable',
            'required' => false,
            'type' => 'boolean',
        ],
        'notes' => [
            'label' => 'Notes',
            'required' => false,
            'type' => 'text',
        ],
        'storage_location' => [
            'label' => 'Storage Location (Text)',
            'required' => false,
            'type' => 'string',
        ],
        'categories' => [
            'label' => 'Categories',
            'required' => false,
            'type' => 'string',
        ],
        'vendor_name' => [
            'label' => 'Vendor Name',
            'required' => false,
            'type' => 'string',
        ],
        'vendor_item_number' => [
            'label' => 'Vendor Item Number',
            'required' => false,
            'type' => 'string',
        ],
        'vendor_sku' => [
            'label' => 'Vendor SKU',
            'required' => false,
            'type' => 'string',
        ],
        'vendor_product_link' => [
            'label' => 'Vendor Product Link',
            'required' => false,
            'type' => 'string',
        ],
        'vendor_preference' => [
            'label' => 'Vendor Preference',
            'required' => false,
            'type' => 'string',
        ],
    ];

    /**
     * Maximum file size in bytes (5MB).
     */
    public const MAX_FILE_SIZE = 5 * 1024 * 1024;

    /**
     * Maximum number of rows to import.
     */
    public const MAX_ROWS = 10000;

    /**
     * Parse an uploaded file and return headers and sample data.
     *
     * @return array{headers: array, rows: array, total_rows: int}
     * @throws \Exception
     */
    public function parseFile(string $filePath, string $fileName): array
    {
        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

        return match ($extension) {
            'csv' => $this->parseCsv($filePath),
            'xlsx' => $this->parseExcel($filePath),
            default => throw new \Exception("Unsupported file format: {$extension}"),
        };
    }

    /**
     * Parse a CSV file.
     *
     * @return array{headers: array, rows: array, total_rows: int}
     */
    protected function parseCsv(string $filePath): array
    {
        $fullPath = Storage::disk('local')->path($filePath);

        // Detect and convert encoding to UTF-8
        $fileContent = file_get_contents($fullPath);
        $encoding = $this->detectEncoding($fileContent);

        // If not UTF-8, convert to UTF-8
        if ($encoding !== 'UTF-8') {
            $fileContent = mb_convert_encoding($fileContent, 'UTF-8', $encoding);
            // Write the converted content to a temporary file
            $tempPath = sys_get_temp_dir() . '/' . uniqid('csv_utf8_') . '.csv';
            file_put_contents($tempPath, $fileContent);
            $fullPath = $tempPath;
        }

        $csv = Reader::createFromPath($fullPath, 'r');
        $csv->setHeaderOffset(0);

        $headers = $csv->getHeader();
        $records = iterator_to_array($csv->getRecords());

        // Clean up temporary file if created
        if (isset($tempPath) && file_exists($tempPath)) {
            unlink($tempPath);
        }

        $totalRows = count($records);

        if ($totalRows > self::MAX_ROWS) {
            throw new \Exception("File exceeds maximum row limit of " . self::MAX_ROWS);
        }

        // Get all rows for storage and sanitize for JSON encoding
        $rows = array_values($records);
        $rows = $this->sanitizeDataForJson($rows);
        $headers = $this->sanitizeDataForJson($headers);

        return [
            'headers' => $headers,
            'rows' => $rows,
            'total_rows' => $totalRows,
        ];
    }

    /**
     * Parse an Excel (.xlsx) file.
     *
     * @return array{headers: array, rows: array, total_rows: int}
     */
    protected function parseExcel(string $filePath): array
    {
        $fullPath = Storage::disk('local')->path($filePath);

        // Use the XLSX reader only. IOFactory::load() would pick a reader from the file's
        // content (HTML, SpreadsheetML XML, SYLK, ...), exposing far more parser surface
        // than an .xlsx upload needs.
        $reader = IOFactory::createReader(IOFactory::READER_XLSX);
        if (! $reader->canRead($fullPath)) {
            throw new \Exception('The file is not a valid .xlsx spreadsheet.');
        }

        $spreadsheet = $reader->load($fullPath);
        $worksheet = $spreadsheet->getActiveSheet();

        $data = $worksheet->toArray(null, true, true, true);

        if (empty($data)) {
            throw new \Exception("Excel file is empty");
        }

        // First row is headers
        $headers = array_values(array_filter(array_shift($data), fn($v) => $v !== null && $v !== ''));

        if (empty($headers)) {
            throw new \Exception("No headers found in Excel file");
        }

        $totalRows = count($data);

        if ($totalRows > self::MAX_ROWS) {
            throw new \Exception("File exceeds maximum row limit of " . self::MAX_ROWS);
        }

        // Convert rows to associative arrays using headers
        $rows = [];
        foreach ($data as $rowData) {
            $row = [];
            $rowValues = array_values($rowData);
            foreach ($headers as $index => $header) {
                $row[$header] = $rowValues[$index] ?? null;
            }
            // Skip completely empty rows
            if (array_filter($row, fn($v) => $v !== null && $v !== '') !== []) {
                $rows[] = $row;
            }
        }

        // Sanitize data for JSON encoding
        $rows = $this->sanitizeDataForJson($rows);
        $headers = $this->sanitizeDataForJson($headers);

        return [
            'headers' => $headers,
            'rows' => $rows,
            'total_rows' => count($rows),
        ];
    }

    /**
     * Generate a CSV template with headers.
     */
    public function generateTemplate(Location $location): string
    {
        $headers = array_keys(self::IMPORTABLE_FIELDS);

        // Add custom field headers based on location's categories
        $customFieldHeaders = $this->getCustomFieldHeaders($location);
        $allHeaders = array_merge($headers, $customFieldHeaders);

        $csv = Writer::createFromString('');
        $csv->insertOne($allHeaders);

        // Add a sample row
        $sampleRow = [
            'Example Item Name', // name
            'SKU-001', // sku
            '19.99', // price
            '15.00', // cost
            '100', // quantity_on_hand
            '10', // restock_threshold
            'false', // consumable
            'Sample notes', // notes
            'Shelf A1', // storage_location
            'Electronics, Lab Equipment', // categories
            'Acme Corp', // vendor_name
            'ACME-12345', // vendor_item_number
            'SKU-VENDOR-001', // vendor_sku
            'https://vendor.com/product/12345', // vendor_product_link
            'preferred', // vendor_preference
        ];

        // Add empty values for custom fields
        foreach ($customFieldHeaders as $header) {
            $sampleRow[] = '';
        }

        $csv->insertOne($sampleRow);

        return $csv->toString();
    }

    /**
     * Get custom field headers from location's categories.
     */
    public function getCustomFieldHeaders(Location $location): array
    {
        $headers = [];

        $categories = Category::where('location_id', $location->id)
            ->whereNotNull('custom_fields')
            ->get();

        foreach ($categories as $category) {
            $customFields = $category->custom_fields ?? [];
            foreach ($customFields as $field) {
                $headerName = 'custom:' . $field['name'];
                if (!in_array($headerName, $headers)) {
                    $headers[] = $headerName;
                }
            }
        }

        return $headers;
    }

    /**
     * Get the list of importable fields with their metadata.
     */
    public function getImportableFields(Location $location): array
    {
        $fields = self::IMPORTABLE_FIELDS;

        // Add custom fields from categories
        $customFieldHeaders = $this->getCustomFieldHeaders($location);
        foreach ($customFieldHeaders as $header) {
            $fieldName = str_replace('custom:', '', $header);
            $fields[$header] = [
                'label' => $fieldName . ' (Custom)',
                'required' => false,
                'type' => 'custom',
            ];
        }

        return $fields;
    }

    /**
     * Get sample data for preview (first 5 rows).
     */
    public function getSampleRows(array $rows, int $limit = 5): array
    {
        return array_slice($rows, 0, $limit);
    }

    /**
     * Auto-detect column mappings based on header names.
     *
     * @param array $fileHeaders Headers from the uploaded file
     * @param Location $location The location for custom field lookup
     * @return array Mapping of file header => database field (or null if no match)
     */
    public function autoDetectMappings(array $fileHeaders, Location $location): array
    {
        $importableFields = $this->getImportableFields($location);
        $mappings = [];

        // Build a lookup of normalized field names to actual field keys
        $fieldLookup = [];
        foreach ($importableFields as $fieldKey => $fieldMeta) {
            // Add variations for matching
            $normalized = $this->normalizeHeader($fieldKey);
            $fieldLookup[$normalized] = $fieldKey;

            // Also add the label as a lookup option
            $labelNormalized = $this->normalizeHeader($fieldMeta['label']);
            $fieldLookup[$labelNormalized] = $fieldKey;
        }

        // Add common aliases
        $aliases = [
            'qty' => 'quantity_on_hand',
            'quantity' => 'quantity_on_hand',
            'stock' => 'quantity_on_hand',
            'item_name' => 'name',
            'item name' => 'name',
            'product' => 'name',
            'product_name' => 'name',
            'product name' => 'name',
            'description' => 'notes',
            'desc' => 'notes',
            'unit_price' => 'price',
            'unit price' => 'price',
            'purchase_cost' => 'cost',
            'purchase cost' => 'cost',
            'unit_cost' => 'cost',
            'unit cost' => 'cost',
            'reorder_point' => 'restock_threshold',
            'reorder point' => 'restock_threshold',
            'min_stock' => 'restock_threshold',
            'minimum' => 'restock_threshold',
            'location' => 'storage_location',
            'bin' => 'storage_location',
            'shelf' => 'storage_location',
            'is_consumable' => 'consumable',
            'category' => 'categories',
            'item_categories' => 'categories',
            'item categories' => 'categories',
            'vendor' => 'vendor_name',
            'supplier' => 'vendor_name',
            'supplier_name' => 'vendor_name',
            'supplier name' => 'vendor_name',
            'vendor_part_number' => 'vendor_item_number',
            'vendor part number' => 'vendor_item_number',
            'vendor_part_no' => 'vendor_item_number',
            'supplier_item_number' => 'vendor_item_number',
            'supplier item number' => 'vendor_item_number',
            'vendor_part_sku' => 'vendor_sku',
            'vendor part sku' => 'vendor_sku',
            'supplier_sku' => 'vendor_sku',
            'supplier sku' => 'vendor_sku',
            'vendor_url' => 'vendor_product_link',
            'vendor url' => 'vendor_product_link',
            'product_url' => 'vendor_product_link',
            'product url' => 'vendor_product_link',
            'vendor_link' => 'vendor_product_link',
            'vendor link' => 'vendor_product_link',
            'supplier_link' => 'vendor_product_link',
            'supplier link' => 'vendor_product_link',
            'preference' => 'vendor_preference',
            'vendor_status' => 'vendor_preference',
            'vendor status' => 'vendor_preference',
        ];

        foreach ($aliases as $alias => $fieldKey) {
            $fieldLookup[$this->normalizeHeader($alias)] = $fieldKey;
        }

        // Match each file header to a database field
        foreach ($fileHeaders as $header) {
            $normalized = $this->normalizeHeader($header);

            if (isset($fieldLookup[$normalized])) {
                $mappings[$header] = $fieldLookup[$normalized];
            } else {
                // Check for custom field prefix - only map if it exists in importable fields
                if (str_starts_with(strtolower($header), 'custom:') && isset($importableFields[$header])) {
                    $mappings[$header] = $header;
                } else {
                    $mappings[$header] = null; // No match found
                }
            }
        }

        return $mappings;
    }

    /**
     * Normalize a header string for comparison.
     */
    protected function normalizeHeader(string $header): string
    {
        // Convert to lowercase, replace separators with spaces, trim
        $normalized = strtolower(trim($header));
        $normalized = preg_replace('/[_\-]+/', ' ', $normalized);
        $normalized = preg_replace('/\s+/', ' ', $normalized);

        return $normalized;
    }

    /**
     * Validate column mappings.
     *
     * @param array $mappings User-provided mappings (file_header => database_field)
     * @param Location $location The location for field validation
     * @return array{valid: bool, errors: array}
     */
    public function validateMappings(array $mappings, Location $location): array
    {
        $errors = [];
        $importableFields = $this->getImportableFields($location);

        // Remove null/empty mappings - filter out null, empty string, and whitespace-only values
        $mappedFields = array_filter($mappings, function ($value) {
            return $value !== null && $value !== '' && trim($value) !== '';
        });

        // Check required fields are mapped
        foreach ($importableFields as $fieldKey => $fieldMeta) {
            if ($fieldMeta['required'] && !in_array($fieldKey, $mappedFields)) {
                $errors[] = "Required field '{$fieldMeta['label']}' is not mapped to any column.";
            }
        }

        // Check for invalid field mappings - only validate non-empty mappings
        foreach ($mappings as $fileHeader => $dbField) {
            // Skip null, empty string, or whitespace-only values
            if ($dbField === null || $dbField === '' || trim($dbField) === '') {
                continue;
            }

            if (!isset($importableFields[$dbField])) {
                $errors[] = "Invalid database field '{$dbField}' for column '{$fileHeader}'.";
            }
        }

        // Check for duplicate mappings (same db field mapped twice)
        $fieldCounts = array_count_values($mappedFields);
        foreach ($fieldCounts as $field => $count) {
            if ($count > 1) {
                $fieldLabel = $importableFields[$field]['label'] ?? $field;
                $errors[] = "Field '{$fieldLabel}' is mapped to multiple columns.";
            }
        }

        return [
            'valid' => empty($errors),
            'errors' => $errors,
        ];
    }

    /**
     * Get suggested mappings with confidence scores.
     *
     * @param array $fileHeaders Headers from the uploaded file
     * @param Location $location The location for custom field lookup
     * @return array Array of suggestions with confidence scores
     */
    public function getSuggestedMappings(array $fileHeaders, Location $location): array
    {
        $autoMappings = $this->autoDetectMappings($fileHeaders, $location);
        $importableFields = $this->getImportableFields($location);
        $suggestions = [];

        foreach ($fileHeaders as $header) {
            $mappedField = $autoMappings[$header] ?? null;

            $suggestions[$header] = [
                'suggested_field' => $mappedField,
                'confidence' => $mappedField !== null ? 'high' : 'none',
                'available_fields' => $importableFields,
            ];
        }

        return $suggestions;
    }

    // ========== Data Validation Methods ==========

    /**
     * Validate all rows of data against the column mappings.
     *
     * @param array $rows Parsed data rows
     * @param array $mappings Column mappings (file_header => db_field)
     * @param Location $location The location for context
     * @return array{valid_rows: array, invalid_rows: array, summary: array}
     */
    public function validateData(array $rows, array $mappings, Location $location): array
    {
        $validRows = [];
        $invalidRows = [];
        $existingSkus = $this->getExistingSkus($location);

        // Load existing items for conditional validation
        $existingItems = $this->loadExistingItems($location);

        // Track SKUs within import file for duplicate detection
        $importSkus = [];

        foreach ($rows as $rowIndex => $row) {
            $mappedRow = $this->mapRowToFields($row, $mappings);
            $errors = $this->validateRow($mappedRow, $rowIndex, $existingSkus, $importSkus, $location, $existingItems);

            if (empty($errors)) {
                $validRows[] = [
                    'row_index' => $rowIndex,
                    'original' => $row,
                    'mapped' => $mappedRow,
                ];
            } else {
                $invalidRows[] = [
                    'row_index' => $rowIndex,
                    'original' => $row,
                    'mapped' => $mappedRow,
                    'errors' => $errors,
                ];
            }

            // Track SKU for duplicate detection within file
            if (!empty($mappedRow['sku'])) {
                $importSkus[strtolower(trim($mappedRow['sku']))] = $rowIndex;
            }
        }

        return [
            'valid_rows' => $validRows,
            'invalid_rows' => $invalidRows,
            'summary' => [
                'total' => count($rows),
                'valid' => count($validRows),
                'invalid' => count($invalidRows),
            ],
        ];
    }

    /**
     * Map a row of data to database field names using the mappings.
     */
    protected function mapRowToFields(array $row, array $mappings): array
    {
        $mapped = [];

        foreach ($mappings as $fileHeader => $dbField) {
            if ($dbField !== null && isset($row[$fileHeader])) {
                $value = $row[$fileHeader];
                // Trim string values
                if (is_string($value)) {
                    $value = trim($value);
                }
                $mapped[$dbField] = $value;
            }
        }

        return $mapped;
    }

    /**
     * Validate a single row of mapped data.
     *
     * @return array List of error messages for this row
     */
    protected function validateRow(
        array $mappedRow,
        int $rowIndex,
        array $existingSkus,
        array $importSkus,
        Location $location,
        array $existingItems
    ): array {
        $errors = [];

        // Required field validation (with conditional quantity requirement)
        $errors = array_merge($errors, $this->validateRequiredFields($mappedRow, $existingItems));

        // Type validation
        $errors = array_merge($errors, $this->validateFieldTypes($mappedRow));

        // Constraint validation
        $errors = array_merge($errors, $this->validateConstraints($mappedRow, $existingSkus, $importSkus, $rowIndex));

        // Custom field validation
        $errors = array_merge($errors, $this->validateCustomFields($mappedRow, $location));

        // Category validation
        $errors = array_merge($errors, $this->validateCategories($mappedRow, $location));

        // Vendor validation
        $errors = array_merge($errors, $this->validateVendor($mappedRow, $location));

        return $errors;
    }

    /**
     * Validate required fields are present and non-empty.
     *
     * Note: quantity_on_hand is conditionally required:
     * - Required for new items (no existing match found)
     * - Optional for updates (existing item found) - preserves existing quantity if not provided
     */
    protected function validateRequiredFields(array $mappedRow, array $existingItems): array
    {
        $errors = [];

        // Name is always required
        if (empty($mappedRow['name'])) {
            $errors[] = ['field' => 'name', 'message' => 'Name is required.'];
        }

        // Quantity is conditionally required based on whether this is a new item or update
        $isUpdate = $this->findExistingItem($mappedRow, $existingItems) !== null;

        if (!$isUpdate) {
            // For new items, quantity is required
            if (!isset($mappedRow['quantity_on_hand']) || $mappedRow['quantity_on_hand'] === '') {
                $errors[] = ['field' => 'quantity_on_hand', 'message' => 'Quantity is required for new items.'];
            }
        }
        // For updates, quantity is optional - if not provided, existing quantity will be preserved

        return $errors;
    }

    /**
     * Validate field types match expected types.
     */
    protected function validateFieldTypes(array $mappedRow): array
    {
        $errors = [];

        // Quantity must be a non-negative integer
        if (isset($mappedRow['quantity_on_hand']) && $mappedRow['quantity_on_hand'] !== '') {
            $qty = $mappedRow['quantity_on_hand'];
            if (!is_numeric($qty) || (int) $qty < 0 || (int) $qty != $qty) {
                $errors[] = ['field' => 'quantity_on_hand', 'message' => 'Quantity must be a non-negative integer.'];
            }
        }

        // Price must be a non-negative number
        if (!empty($mappedRow['price'])) {
            $price = $mappedRow['price'];
            // Handle currency symbols and commas
            $cleanPrice = preg_replace('/[^0-9.\-]/', '', $price);
            if (!is_numeric($cleanPrice) || (float) $cleanPrice < 0) {
                $errors[] = ['field' => 'price', 'message' => 'Price must be a non-negative number.'];
            }
        }

        // Cost must be a non-negative number
        if (!empty($mappedRow['cost'])) {
            $cost = $mappedRow['cost'];
            // Handle currency symbols and commas
            $cleanCost = preg_replace('/[^0-9.\-]/', '', $cost);
            if (!is_numeric($cleanCost) || (float) $cleanCost < 0) {
                $errors[] = ['field' => 'cost', 'message' => 'Cost must be a non-negative number.'];
            }
        }

        // Restock threshold must be a non-negative integer
        if (!empty($mappedRow['restock_threshold'])) {
            $threshold = $mappedRow['restock_threshold'];
            if (!is_numeric($threshold) || (int) $threshold < 0 || (int) $threshold != $threshold) {
                $errors[] = ['field' => 'restock_threshold', 'message' => 'Restock threshold must be a non-negative integer.'];
            }
        }

        // Consumable must be boolean-like
        if (isset($mappedRow['consumable']) && $mappedRow['consumable'] !== '') {
            $consumable = strtolower(trim($mappedRow['consumable']));
            $validValues = ['true', 'false', '1', '0', 'yes', 'no', 'y', 'n'];
            if (!in_array($consumable, $validValues)) {
                $errors[] = ['field' => 'consumable', 'message' => 'Consumable must be true/false, yes/no, or 1/0.'];
            }
        }

        // Name length check
        if (!empty($mappedRow['name']) && strlen($mappedRow['name']) > 255) {
            $errors[] = ['field' => 'name', 'message' => 'Name must be 255 characters or less.'];
        }

        // SKU length check
        if (!empty($mappedRow['sku']) && strlen($mappedRow['sku']) > 255) {
            $errors[] = ['field' => 'sku', 'message' => 'SKU must be 255 characters or less.'];
        }

        return $errors;
    }

    /**
     * Validate constraints like duplicate SKUs within the import file.
     * Note: Duplicate SKUs within a location are now allowed, so we only
     * check for duplicates within the same import file.
     */
    protected function validateConstraints(
        array $mappedRow,
        array $existingSkus,
        array $importSkus,
        int $rowIndex
    ): array {
        $errors = [];

        // Check for duplicate SKU within the import file only
        if (!empty($mappedRow['sku'])) {
            $skuLower = strtolower(trim($mappedRow['sku']));

            // Check if SKU already appeared earlier in import file
            if (isset($importSkus[$skuLower]) && $importSkus[$skuLower] !== $rowIndex) {
                $errors[] = [
                    'field' => 'sku',
                    'message' => "Duplicate SKU '{$mappedRow['sku']}' found in import file (row " . ($importSkus[$skuLower] + 2) . ").",
                ];
            }
        }

        return $errors;
    }

    /**
     * Get existing SKUs for a location.
     */
    protected function getExistingSkus(Location $location): array
    {
        return Item::where('location_id', $location->id)
            ->whereNotNull('sku')
            ->pluck('sku')
            ->map(fn($sku) => strtolower($sku))
            ->toArray();
    }

    /**
     * Validate custom fields based on category definitions.
     * Only validates required fields for categories that will be assigned to the item.
     */
    protected function validateCustomFields(array $mappedRow, Location $location): array
    {
        $errors = [];

        // Determine which categories will be assigned to this item
        $categoryIds = [];
        if (isset($mappedRow['categories']) && trim($mappedRow['categories']) !== '') {
            $result = $this->parseCategoryNames($mappedRow['categories'], $location);
            $categoryIds = $result['category_ids'];
        }

        // Get custom field definitions only for the categories that will be assigned
        // If no categories are assigned, use empty array (no required field validation)
        $customFieldDefs = !empty($categoryIds)
            ? $this->getCustomFieldDefinitionsForCategories($categoryIds, $location)
            : [];

        foreach ($mappedRow as $field => $value) {
            if (!str_starts_with($field, 'custom:')) {
                continue;
            }

            $fieldName = str_replace('custom:', '', $field);
            $definition = $customFieldDefs[$fieldName] ?? null;

            // Trim string values to handle whitespace-only inputs
            if (is_string($value)) {
                $value = trim($value);
            }

            if ($definition === null) {
                // Custom field doesn't exist in assigned categories
                // Still validate type if a value is provided and we can find the definition globally
                if ($value !== '' && $value !== null) {
                    $globalDefs = $this->getCustomFieldDefinitions($location);
                    $globalDef = $globalDefs[$fieldName] ?? null;
                    if ($globalDef !== null) {
                        $typeError = $this->validateCustomFieldType($fieldName, $value, $globalDef);
                        if ($typeError) {
                            $errors[] = ['field' => "custom:{$fieldName}", 'message' => $typeError];
                        }
                    }
                }
                continue;
            }

            // Skip empty values for non-required fields
            // This allows optional fields to be left blank in CSV imports
            if (($value === '' || $value === null) && !($definition['required'] ?? false)) {
                continue;
            }

            // Required check - only for fields in assigned categories
            if (($definition['required'] ?? false) && ($value === '' || $value === null)) {
                $errors[] = ['field' => "custom:{$fieldName}", 'message' => "Custom field '{$fieldName}' is required."];
                continue;
            }

            // Type-specific validation
            $typeError = $this->validateCustomFieldType($fieldName, $value, $definition);
            if ($typeError) {
                $errors[] = ['field' => "custom:{$fieldName}", 'message' => $typeError];
            }
        }

        return $errors;
    }

    /**
     * Validate categories field - parse and check that all category names exist.
     */
    protected function validateCategories(array $mappedRow, Location $location): array
    {
        $errors = [];

        // Check if categories field is present and not empty
        if (!isset($mappedRow['categories']) || trim($mappedRow['categories']) === '') {
            return $errors; // Empty is valid - no categories assigned
        }

        $categoriesString = trim($mappedRow['categories']);

        // Parse and validate category names
        $result = $this->parseCategoryNames($categoriesString, $location);

        // Add any errors found during parsing
        foreach ($result['errors'] as $error) {
            $errors[] = ['field' => 'categories', 'message' => $error];
        }

        return $errors;
    }

    /**
     * Validate vendor fields - check vendor exists and validate dependencies.
     */
    protected function validateVendor(array $mappedRow, Location $location): array
    {
        $errors = [];

        // Check if any vendor fields are present
        $hasVendorName = isset($mappedRow['vendor_name']) && trim($mappedRow['vendor_name']) !== '';
        $hasVendorItemNumber = isset($mappedRow['vendor_item_number']) && trim($mappedRow['vendor_item_number']) !== '';
        $hasVendorSku = isset($mappedRow['vendor_sku']) && trim($mappedRow['vendor_sku']) !== '';
        $hasVendorProductLink = isset($mappedRow['vendor_product_link']) && trim($mappedRow['vendor_product_link']) !== '';
        $hasVendorPreference = isset($mappedRow['vendor_preference']) && trim($mappedRow['vendor_preference']) !== '';

        $hasAnyVendorField = $hasVendorItemNumber || $hasVendorSku || $hasVendorProductLink || $hasVendorPreference;

        // If any vendor field is provided, vendor_name is required
        if ($hasAnyVendorField && !$hasVendorName) {
            $errors[] = [
                'field' => 'vendor_name',
                'message' => 'Vendor Name is required when vendor fields are provided.',
            ];
            return $errors; // Return early since we can't validate vendor without a name
        }

        // If no vendor fields are present, validation passes
        if (!$hasVendorName) {
            return $errors;
        }

        // Validate vendor exists in location (case-insensitive)
        $vendorName = trim($mappedRow['vendor_name']);
        $vendor = Vendor::forLocation($location->id)
            ->whereRaw('LOWER(name) = ?', [strtolower($vendorName)])
            ->first();

        if (!$vendor) {
            $errors[] = [
                'field' => 'vendor_name',
                'message' => "Vendor '{$vendorName}' not found in this location. Please create the vendor first or use an existing vendor name.",
            ];
            return $errors; // Return early since vendor doesn't exist
        }

        // Validate vendor_preference if provided
        if ($hasVendorPreference) {
            $preference = strtolower(trim($mappedRow['vendor_preference']));
            if (!in_array($preference, ['preferred', 'discouraged', ''])) {
                $errors[] = [
                    'field' => 'vendor_preference',
                    'message' => "Vendor Preference must be either 'preferred' or 'discouraged'.",
                ];
            }
        }

        return $errors;
    }

    /**
     * Get all custom field definitions for a location.
     */
    protected function getCustomFieldDefinitions(Location $location): array
    {
        $definitions = [];

        $categories = Category::where('location_id', $location->id)
            ->whereNotNull('custom_fields')
            ->get();

        foreach ($categories as $category) {
            foreach ($category->custom_fields ?? [] as $field) {
                // Use first definition found if duplicate names exist
                if (!isset($definitions[$field['name']])) {
                    $definitions[$field['name']] = $field;
                }
            }
        }

        return $definitions;
    }

    /**
     * Get custom field definitions for specific categories.
     * If a field appears in multiple categories, marks it as required if ANY category requires it.
     *
     * @param array $categoryIds Array of category IDs
     * @param Location $location The location (for validation)
     * @return array Custom field definitions indexed by field name
     */
    protected function getCustomFieldDefinitionsForCategories(array $categoryIds, Location $location): array
    {
        $definitions = [];

        if (empty($categoryIds)) {
            return $definitions;
        }

        $categories = Category::whereIn('id', $categoryIds)
            ->where('location_id', $location->id)
            ->whereNotNull('custom_fields')
            ->get();

        foreach ($categories as $category) {
            foreach ($category->custom_fields ?? [] as $field) {
                $fieldName = $field['name'];

                if (!isset($definitions[$fieldName])) {
                    // First occurrence of this field
                    $definitions[$fieldName] = $field;
                } else {
                    // Field already exists - merge definitions
                    // Mark as required if ANY category requires it
                    if (($field['required'] ?? false)) {
                        $definitions[$fieldName]['required'] = true;
                    }
                    // Keep other properties from first definition
                    // (type, options, etc. should be consistent across categories)
                }
            }
        }

        return $definitions;
    }

    /**
     * Validate a custom field value against its type definition.
     */
    protected function validateCustomFieldType(string $fieldName, $value, array $definition): ?string
    {
        $type = $definition['type'] ?? 'text';

        switch ($type) {
            case 'number':
                // Support both decimal and fractional formats (e.g., "1.25" or "1-1/4")
                if (!FractionParser::isValid($value)) {
                    return "Custom field '{$fieldName}' must be a number (decimals like '1.25' or fractions like '3/4' or '1-1/4').";
                }
                break;

            case 'boolean':
                $boolValues = ['true', 'false', '1', '0', 'yes', 'no', 'y', 'n'];
                if (!in_array(strtolower(trim($value)), $boolValues)) {
                    return "Custom field '{$fieldName}' must be true/false.";
                }
                break;

            case 'date':
                if (!$this->isValidDate($value)) {
                    return "Custom field '{$fieldName}' must be a valid date.";
                }
                break;

            case 'select':
                $options = $definition['options'] ?? [];
                if (!empty($options)) {
                    // Normalize the input value to handle Unicode edge cases and quote characters
                    $normalizedValue = UnicodeNormalizer::normalize($value);
                    $normalizedValue = $this->normalizeQuotes($normalizedValue);

                    // Normalize all options to handle Unicode edge cases and quote characters
                    $normalizedOptions = array_map([UnicodeNormalizer::class, 'normalize'], $options);
                    $normalizedOptions = array_map([$this, 'normalizeQuotes'], $normalizedOptions);

                    // Case-insensitive comparison for better UX
                    $valueLower = strtolower($normalizedValue);
                    $optionsLower = array_map('strtolower', $normalizedOptions);

                    // Debug logging
                    \Log::debug("Select field validation", [
                        'field' => $fieldName,
                        'original_value' => $value,
                        'normalized_value' => $normalizedValue,
                        'value_lower' => $valueLower,
                        'original_options' => $options,
                        'normalized_options' => $normalizedOptions,
                        'options_lower' => $optionsLower,
                        'match' => in_array($valueLower, $optionsLower),
                    ]);

                    if (!in_array($valueLower, $optionsLower)) {
                        // Show normalized options in error message for clarity
                        return "Custom field '{$fieldName}' must be one of: " . implode(', ', $normalizedOptions);
                    }
                }
                break;

            case 'multiselect':
                $options = $definition['options'] ?? [];
                if (!empty($options)) {
                    // Value could be comma-separated
                    $values = array_map('trim', explode(',', $value));

                    // Normalize all options to handle Unicode edge cases and quote characters
                    $normalizedOptions = array_map([UnicodeNormalizer::class, 'normalize'], $options);
                    $normalizedOptions = array_map([$this, 'normalizeQuotes'], $normalizedOptions);
                    $optionsLower = array_map('strtolower', $normalizedOptions);

                    foreach ($values as $v) {
                        $normalizedV = UnicodeNormalizer::normalize($v);
                        $normalizedV = $this->normalizeQuotes($normalizedV);
                        if (!in_array(strtolower($normalizedV), $optionsLower)) {
                            return "Custom field '{$fieldName}' contains invalid option: {$v}. Valid options: " . implode(', ', $normalizedOptions);
                        }
                    }
                }
                break;
        }

        return null;
    }

    /**
     * Check if a value is a valid date.
     */
    protected function isValidDate(string $value): bool
    {
        // Try common date formats
        $formats = ['Y-m-d', 'm/d/Y', 'd/m/Y', 'Y/m/d', 'm-d-Y', 'd-m-Y'];

        foreach ($formats as $format) {
            $date = \DateTime::createFromFormat($format, $value);
            if ($date && $date->format($format) === $value) {
                return true;
            }
        }

        // Try strtotime as fallback
        return strtotime($value) !== false;
    }

    /**
     * Convert a boolean-like value to actual boolean.
     */
    public function parseBooleanValue($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        $falseValues = ['false', '0', 'no', 'n', ''];
        return !in_array(strtolower(trim((string) $value)), $falseValues);
    }

    /**
     * Clean and parse a price value.
     */
    public function parsePriceValue($value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        // Remove currency symbols and commas
        $clean = preg_replace('/[^0-9.\-]/', '', $value);

        return is_numeric($clean) ? (float) $clean : null;
    }

    /**
     * Generate a CSV error report for failed rows.
     *
     * @param array $invalidRows Array of invalid row data with errors
     * @param array $mappings Column mappings used
     * @return string CSV content
     */
    public function generateErrorReport(array $invalidRows, array $mappings): string
    {
        if (empty($invalidRows)) {
            return '';
        }

        // Get the original headers from first row
        $firstRow = $invalidRows[0]['original'] ?? [];
        $originalHeaders = array_keys($firstRow);

        // Build CSV
        $csv = Writer::createFromString('');

        // Headers: Row Number, [original columns], Field, Errors
        $headers = array_merge(['Row Number'], $originalHeaders, ['Field', 'Errors']);
        $csv->insertOne($headers);

        // Add each invalid row
        foreach ($invalidRows as $rowData) {
            $rowNumber = ($rowData['row_index'] ?? 0) + 1; // 1-based for user display
            $original = $rowData['original'] ?? [];
            $errors = $rowData['errors'] ?? [];

            $row = [$rowNumber];
            foreach ($originalHeaders as $header) {
                $row[] = $original[$header] ?? '';
            }

            // Format errors - handle both string and structured error formats
            $formattedErrors = [];
            $errorFields = [];
            foreach ($errors as $error) {
                if (is_array($error)) {
                    $errorFields[] = $error['field'] ?? '-';
                    $formattedErrors[] = $error['message'] ?? '';
                } else {
                    $errorFields[] = '-';
                    $formattedErrors[] = $error;
                }
            }
            $row[] = implode('; ', array_unique($errorFields));
            $row[] = implode('; ', $formattedErrors);

            $csv->insertOne($row);
        }

        return $csv->toString();
    }

    // ========== Merge Detection Methods ==========

    /**
     * Generate import preview with merge detection.
     *
     * @param array $validRows Valid rows from validation
     * @param Location $location The location for merge detection
     * @return array{creates: array, updates: array, summary: array}
     */
    public function generateImportPreview(array $validRows, Location $location): array
    {
        $creates = [];
        $updates = [];

        // Load existing items for matching
        $existingItems = $this->loadExistingItems($location);

        foreach ($validRows as $rowData) {
            $mappedRow = $rowData['mapped'];
            $match = $this->findExistingItem($mappedRow, $existingItems);

            if ($match !== null) {
                $updates[] = [
                    'row_index' => $rowData['row_index'],
                    'original' => $rowData['original'],
                    'mapped' => $mappedRow,
                    'existing_item' => $match['item'],
                    'match_type' => $match['type'],
                    'match_confidence' => $match['confidence'],
                    'changes' => $this->calculateChanges($mappedRow, $match['item']),
                ];
            } else {
                $creates[] = [
                    'row_index' => $rowData['row_index'],
                    'original' => $rowData['original'],
                    'mapped' => $mappedRow,
                ];
            }
        }

        return [
            'creates' => $creates,
            'updates' => $updates,
            'summary' => [
                'total' => count($validRows),
                'creates' => count($creates),
                'updates' => count($updates),
            ],
        ];
    }

    /**
     * Load existing items for a location into a searchable structure.
     */
    protected function loadExistingItems(Location $location): array
    {
        // Eager load categories to prevent N+1 queries and relationship issues
        $items = Item::where('location_id', $location->id)
            ->with('categories')
            ->get();

        $indexed = [
            'by_sku' => [],
            'by_name' => [],
            'items' => [],
        ];

        foreach ($items as $item) {
            $indexed['items'][$item->id] = $item;

            // Index by SKU (exact match, case-insensitive)
            if (!empty($item->sku)) {
                $skuKey = strtolower(trim($item->sku));
                $indexed['by_sku'][$skuKey] = $item->id;
            }

            // Index by name (normalized for fuzzy matching)
            $nameKey = $this->normalizeForMatching($item->name);
            if (!isset($indexed['by_name'][$nameKey])) {
                $indexed['by_name'][$nameKey] = [];
            }
            $indexed['by_name'][$nameKey][] = $item->id;
        }

        return $indexed;
    }

    /**
     * Find an existing item that matches the import row.
     *
     * @param array $mappedRow The mapped row data
     * @param array $existingItems Indexed existing items
     * @return array|null Match info with item, type, and confidence
     */
    public function findExistingItem(array $mappedRow, array $existingItems): ?array
    {
        // Priority 1: Exact SKU match (highest confidence)
        if (!empty($mappedRow['sku'])) {
            $skuKey = strtolower(trim($mappedRow['sku']));
            if (isset($existingItems['by_sku'][$skuKey])) {
                $itemId = $existingItems['by_sku'][$skuKey];
                return [
                    'item' => $existingItems['items'][$itemId],
                    'type' => 'sku',
                    'confidence' => 1.0,
                ];
            }
        }

        // Priority 2: Fuzzy name match
        if (!empty($mappedRow['name'])) {
            $match = $this->fuzzyMatchByName($mappedRow['name'], $existingItems);
            if ($match !== null) {
                return $match;
            }
        }

        return null;
    }

    /**
     * Fuzzy match by name using normalized comparison.
     */
    protected function fuzzyMatchByName(string $name, array $existingItems): ?array
    {
        $normalizedName = $this->normalizeForMatching($name);

        // Exact normalized match (high confidence)
        if (isset($existingItems['by_name'][$normalizedName])) {
            $itemId = $existingItems['by_name'][$normalizedName][0];
            return [
                'item' => $existingItems['items'][$itemId],
                'type' => 'name_exact',
                'confidence' => 0.95,
            ];
        }

        // Fuzzy matching using similar_text / levenshtein
        $bestMatch = null;
        $bestScore = 0;
        $threshold = 0.8; // 80% similarity threshold

        foreach ($existingItems['by_name'] as $existingName => $itemIds) {
            $similarity = $this->calculateNameSimilarity($normalizedName, $existingName);

            if ($similarity >= $threshold && $similarity > $bestScore) {
                $bestScore = $similarity;
                $itemId = $itemIds[0];
                $bestMatch = [
                    'item' => $existingItems['items'][$itemId],
                    'type' => 'name_fuzzy',
                    'confidence' => $similarity,
                ];
            }
        }

        return $bestMatch;
    }

    /**
     * Normalize a string for matching.
     */
    protected function normalizeForMatching(string $value): string
    {
        // Lowercase, remove extra whitespace, remove special chars
        $normalized = strtolower(trim($value));
        $normalized = preg_replace('/[^\w\s]/', '', $normalized);
        $normalized = preg_replace('/\s+/', ' ', $normalized);

        return $normalized;
    }

    /**
     * Calculate similarity between two names.
     */
    protected function calculateNameSimilarity(string $name1, string $name2): float
    {
        // Use a combination of algorithms for better accuracy
        similar_text($name1, $name2, $percent);
        $similarTextScore = $percent / 100;

        // Levenshtein distance (normalized)
        $maxLen = max(strlen($name1), strlen($name2));
        if ($maxLen === 0) {
            return 1.0;
        }

        $levenshtein = levenshtein($name1, $name2);
        $levenshteinScore = 1 - ($levenshtein / $maxLen);

        // Weighted average (similar_text is often better for partial matches)
        return ($similarTextScore * 0.6) + ($levenshteinScore * 0.4);
    }

    /**
     * Calculate what fields would change if updating an existing item.
     */
    protected function calculateChanges(array $mappedRow, Item $existingItem): array
    {
        $changes = [];

        $comparableFields = [
            'name' => 'Name',
            'sku' => 'SKU',
            'price' => 'Price',
            'cost' => 'Cost',
            'quantity_on_hand' => 'Quantity',
            'restock_threshold' => 'Restock Threshold',
            'consumable' => 'Consumable',
            'notes' => 'Notes',
            'storage_location' => 'Storage Location',
        ];

        foreach ($comparableFields as $field => $label) {
            if (!isset($mappedRow[$field]) || $mappedRow[$field] === '') {
                continue;
            }

            $newValue = $mappedRow[$field];
            $oldValue = $existingItem->{$field};

            // Type-specific comparison
            if ($field === 'price' || $field === 'cost') {
                $newValue = $this->parsePriceValue($newValue);
                $oldValue = $oldValue !== null ? (float) $oldValue : null;
            } elseif ($field === 'quantity_on_hand' || $field === 'restock_threshold') {
                $newValue = (int) $newValue;
                $oldValue = $oldValue !== null ? (int) $oldValue : null;
            } elseif ($field === 'consumable') {
                $newValue = $this->parseBooleanValue($newValue);
            }

            // Skip if values are equivalent
            if ($this->valuesAreEqual($newValue, $oldValue)) {
                continue;
            }

            $changes[] = [
                'field' => $field,
                'label' => $label,
                'old_value' => $oldValue,
                'new_value' => $newValue,
            ];
        }

        // Check custom fields
        $customChanges = $this->calculateCustomFieldChanges($mappedRow, $existingItem);
        $changes = array_merge($changes, $customChanges);

        // Check categories
        if (isset($mappedRow['categories'])) {
            $categoryChanges = $this->calculateCategoryChanges($mappedRow, $existingItem);
            $changes = array_merge($changes, $categoryChanges);
        }

        return $changes;
    }

    /**
     * Calculate changes for custom fields.
     */
    protected function calculateCustomFieldChanges(array $mappedRow, Item $existingItem): array
    {
        $changes = [];
        $existingCustomFields = $existingItem->custom_field_values ?? [];

        foreach ($mappedRow as $field => $value) {
            if (!str_starts_with($field, 'custom:') || $value === '') {
                continue;
            }

            $fieldName = str_replace('custom:', '', $field);
            $oldValue = $existingCustomFields[$fieldName] ?? null;

            if (!$this->valuesAreEqual($value, $oldValue)) {
                // Convert array values to strings for display (multiselect fields)
                $oldValueDisplay = $this->formatValueForDisplay($oldValue);
                $newValueDisplay = $this->formatValueForDisplay($value);

                $changes[] = [
                    'field' => $field,
                    'label' => $fieldName . ' (Custom)',
                    'old_value' => $oldValueDisplay,
                    'new_value' => $newValueDisplay,
                ];
            }
        }

        return $changes;
    }

    /**
     * Format a value for display in change previews.
     * Converts arrays to comma-separated strings, handles nulls, etc.
     */
    protected function formatValueForDisplay($value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        if (is_array($value)) {
            // Sort array values for consistent display
            $sorted = $value;
            sort($sorted);
            return implode(', ', $sorted);
        }

        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }

        return (string) $value;
    }

    /**
     * Calculate changes for categories.
     */
    protected function calculateCategoryChanges(array $mappedRow, Item $existingItem): array
    {
        $changes = [];

        if (!isset($mappedRow['categories'])) {
            return $changes;
        }

        try {
            // Get current category names
            // Check if categories are already loaded, otherwise load them
            if (!$existingItem->relationLoaded('categories')) {
                $existingItem->load('categories');
            }
            $oldCategoryNames = $existingItem->categories->pluck('name')->sort()->values()->toArray();

            // Parse new category names
            $newCategoryNames = [];
            if (trim($mappedRow['categories']) !== '') {
                $result = $this->parseCategoryNames($mappedRow['categories'], $existingItem->location);
                if (!empty($result['category_ids'])) {
                    $newCategories = Category::whereIn('id', $result['category_ids'])->pluck('name')->sort()->values()->toArray();
                    $newCategoryNames = $newCategories;
                }
            }

            // Compare old and new
            $added = array_diff($newCategoryNames, $oldCategoryNames);
            $removed = array_diff($oldCategoryNames, $newCategoryNames);

            if (!empty($added) || !empty($removed)) {
                $changeParts = [];
                if (!empty($removed)) {
                    $changeParts[] = 'Removed: ' . implode(', ', $removed);
                }
                if (!empty($added)) {
                    $changeParts[] = 'Added: ' . implode(', ', $added);
                }

                $changes[] = [
                    'field' => 'categories',
                    'label' => 'Categories',
                    'old_value' => implode(', ', $oldCategoryNames) ?: '—',
                    'new_value' => implode(', ', $newCategoryNames) ?: '—',
                    'change_summary' => implode('; ', $changeParts),
                ];
            }
        } catch (\Exception $e) {
            \Log::error('Failed to calculate category changes during import preview', [
                'item_id' => $existingItem->id,
                'error' => $e->getMessage(),
            ]);
            // Don't fail the entire preview, just skip category changes
        }

        return $changes;
    }

    /**
     * Check if two values are equal (handling type differences).
     */
    protected function valuesAreEqual($val1, $val2): bool
    {
        // Handle null comparisons
        if ($val1 === null && $val2 === null) {
            return true;
        }
        if ($val1 === null || $val2 === null) {
            return false;
        }

        // Handle array comparisons (for multiselect fields)
        if (is_array($val1) && is_array($val2)) {
            // Sort both arrays for comparison (order doesn't matter for multiselect)
            $sorted1 = $val1;
            $sorted2 = $val2;
            sort($sorted1);
            sort($sorted2);
            return $sorted1 === $sorted2;
        }

        // If one is array and other isn't, they're not equal
        if (is_array($val1) || is_array($val2)) {
            return false;
        }

        // String comparison for most cases
        return (string) $val1 === (string) $val2;
    }

    // ========== Import Execution Methods ==========

    /**
     * Execute the import with user merge decisions.
     *
     * @param array $validRows Valid rows from validation
     * @param array $mergeDecisions User decisions for updates (row_index => 'update'|'skip'|'create_new')
     * @param Location $location The location for the import
     * @param User $user The user performing the import
     * @return array{created: int, updated: int, skipped: int, failed: int, errors: array}
     */
    public function executeImport(
        array $validRows,
        array $mergeDecisions,
        Location $location,
        User $user
    ): array {
        $results = [
            'created' => 0,
            'updated' => 0,
            'skipped' => 0,
            'failed' => 0,
            'errors' => [],
        ];

        // Load existing items for matching
        $existingItems = $this->loadExistingItems($location);

        // One combined low-stock alert for the whole import instead of one per item.
        Item::batchLowStockAlerts($location, 'bulk import', function () use ($validRows, $mergeDecisions, $location, $user, $existingItems, &$results) {
            foreach ($validRows as $rowData) {
                $rowIndex = $rowData['row_index'];
                $mappedRow = $rowData['mapped'];

                try {
                    // Find if this row matches an existing item
                    $match = $this->findExistingItem($mappedRow, $existingItems);

                    if ($match !== null) {
                        // Handle update/merge scenario
                        $decision = $mergeDecisions[$rowIndex] ?? 'update'; // Default to update

                        if ($decision === 'skip') {
                            $results['skipped']++;
                            continue;
                        }

                        if ($decision === 'create_new') {
                            // Force create as new item (ignore match)
                            $item = $this->createItem($mappedRow, $location, $user);
                            $results['created']++;
                        } else {
                            // Update existing item
                            $item = $this->updateItem($match['item'], $mappedRow, $user);
                            $results['updated']++;
                        }
                    } else {
                        // Create new item
                        $item = $this->createItem($mappedRow, $location, $user);
                        $results['created']++;
                    }
                } catch (\Exception $e) {
                    $results['failed']++;
                    $results['errors'][] = [
                        'row_index' => $rowIndex,
                        'error' => $e->getMessage(),
                    ];
                }
            }
        }, $user);

        return $results;
    }

    /**
     * Create a new item from import data.
     */
    public function createItem(array $mappedRow, Location $location, User $user): Item
    {
        // Prepare item data
        $itemData = $this->prepareItemData($mappedRow, $location);

        // Create the item
        $item = Item::create($itemData);

        // Sync categories if provided
        if (isset($mappedRow['categories']) && trim($mappedRow['categories']) !== '') {
            $result = $this->parseCategoryNames($mappedRow['categories'], $location);
            if (!empty($result['category_ids'])) {
                $item->categories()->sync($result['category_ids']);
            }
        }

        // Sync vendor if provided
        $this->syncVendorAssociation($item, $mappedRow, $location);

        $item->queueLowStockCheck();

        // Log the import
        ItemHistory::log(
            $item,
            'imported',
            $user,
            $item->quantity_on_hand,
            'Created via bulk import',
            [
                'action' => 'create',
                'import_data' => $mappedRow,
            ]
        );

        return $item;
    }

    /**
     * Update an existing item from import data.
     */
    public function updateItem(Item $item, array $mappedRow, User $user): Item
    {
        // One transaction per row: if the quantity change fails (e.g. a split item with only
        // robot locations), none of the row's other changes are saved either, matching it
        // being reported as failed.
        return DB::transaction(function () use ($item, $mappedRow, $user) {
            // Calculate what changed for history
            $changes = $this->calculateChanges($mappedRow, $item);
            $oldQuantity = $item->quantity_on_hand;

            // Prepare update data
            $updateData = $this->prepareItemData($mappedRow, $item->location, true);

            // For an item split by storage location, the imported quantity is applied as a change
            // so it's allocated across the item's spare locations (keeping quantity_on_hand equal
            // to the sum of its per-location quantities).
            $splitQuantityChange = null;
            if ($item->quantity_split_by_location && array_key_exists('quantity_on_hand', $updateData)) {
                $splitQuantityChange = (int) $updateData['quantity_on_hand'] - $oldQuantity;
                unset($updateData['quantity_on_hand']);
            }

            // Update the item
            $item->update($updateData);
            $thresholdOrTotalChanged = $item->wasChanged('quantity_on_hand') || $item->wasChanged('restock_threshold');

            if ($splitQuantityChange !== null && $splitQuantityChange !== 0) {
                // Queues the low-stock check itself.
                $item->adjustQuantity($splitQuantityChange, 'Bulk import');
            } elseif ($thresholdOrTotalChanged) {
                $item->queueLowStockCheck();
            }

            // Sync categories if provided
            if (isset($mappedRow['categories'])) {
                if (trim($mappedRow['categories']) !== '') {
                    $result = $this->parseCategoryNames($mappedRow['categories'], $item->location);
                    if (!empty($result['category_ids'])) {
                        $item->categories()->sync($result['category_ids']);
                    }
                } else {
                    // Empty categories field means remove all categories
                    $item->categories()->sync([]);
                }
            }

            // Sync vendor if provided
            $this->syncVendorAssociation($item, $mappedRow, $item->location);

            // Calculate quantity change
            $quantityChange = null;
            if (isset($mappedRow['quantity_on_hand'])) {
                $newQuantity = (int) $mappedRow['quantity_on_hand'];
                $quantityChange = $newQuantity - $oldQuantity;
            }

            // Log the import/update
            ItemHistory::log(
                $item,
                'imported',
                $user,
                $quantityChange,
                'Updated via bulk import',
                [
                    'action' => 'update',
                    'changes' => $changes,
                    'import_data' => $mappedRow,
                ]
            );

            return $item->fresh();
        });
    }

    /**
     * Prepare item data from mapped row for create/update.
     */
    protected function prepareItemData(array $mappedRow, Location $location, bool $isUpdate = false): array
    {
        $data = [];

        if (!$isUpdate) {
            $data['location_id'] = $location->id;
        }

        // Standard fields
        $fieldMappings = [
            'name' => 'name',
            'sku' => 'sku',
            'notes' => 'notes',
            'storage_location' => 'storage_location',
        ];

        foreach ($fieldMappings as $importField => $dbField) {
            if (isset($mappedRow[$importField]) && $mappedRow[$importField] !== '') {
                // Sanitize string values to prevent XSS attacks
                $data[$dbField] = $this->sanitizeStringValue($mappedRow[$importField]);
            }
        }

        // Numeric fields
        if (isset($mappedRow['quantity_on_hand']) && $mappedRow['quantity_on_hand'] !== '') {
            $data['quantity_on_hand'] = (int) $mappedRow['quantity_on_hand'];
        }

        if (isset($mappedRow['price']) && $mappedRow['price'] !== '') {
            $data['price'] = $this->parsePriceValue($mappedRow['price']);
        }

        if (isset($mappedRow['cost']) && $mappedRow['cost'] !== '') {
            $data['cost'] = $this->parsePriceValue($mappedRow['cost']);
        }

        if (isset($mappedRow['restock_threshold']) && $mappedRow['restock_threshold'] !== '') {
            $data['restock_threshold'] = (int) $mappedRow['restock_threshold'];
        }

        // Boolean field
        if (isset($mappedRow['consumable']) && $mappedRow['consumable'] !== '') {
            $data['consumable'] = $this->parseBooleanValue($mappedRow['consumable']);
        }

        // Custom fields
        $customFields = [];
        $customFieldDefs = $this->getCustomFieldDefinitions($location);

        foreach ($mappedRow as $field => $value) {
            if (str_starts_with($field, 'custom:') && $value !== '') {
                $fieldName = str_replace('custom:', '', $field);
                $definition = $customFieldDefs[$fieldName] ?? null;

                if (!$definition) {
                    // Sanitize and store as-is if no definition found
                    $customFields[$fieldName] = is_string($value) ? $this->sanitizeStringValue($value) : $value;
                    continue;
                }

                $type = $definition['type'] ?? 'text';

                // Parse fractional values for number-type fields
                if ($type === 'number') {
                    $parsedValue = FractionParser::parse($value);
                    $customFields[$fieldName] = $parsedValue !== null ? $parsedValue : $value;
                } elseif ($type === 'select') {
                    // Normalize select value to match original option case
                    $customFields[$fieldName] = $this->normalizeSelectValue($value, $definition['options'] ?? []);
                } elseif ($type === 'multiselect') {
                    // Normalize multiselect values to match original option cases
                    // Store as array to match how the UI handles multiselect fields
                    $values = array_map('trim', explode(',', $value));
                    $normalized = array_map(fn($v) => $this->normalizeSelectValue($v, $definition['options'] ?? []), $values);
                    $customFields[$fieldName] = $normalized; // Store as array, not comma-separated string
                } else {
                    // Sanitize string values to prevent XSS attacks
                    $customFields[$fieldName] = is_string($value) ? $this->sanitizeStringValue($value) : $value;
                }
            }
        }

        if (!empty($customFields)) {
            // Merge with existing custom fields if updating
            if ($isUpdate) {
                // Note: For update, we'll need to handle this in updateItem
                $data['custom_field_values'] = $customFields;
            } else {
                $data['custom_field_values'] = $customFields;
            }
        }

        return $data;
    }

    /**
     * Normalize a select field value to match the original option case.
     * Performs case-insensitive matching with Unicode normalization and returns the correctly-cased option.
     *
     * @param string $value The input value from CSV
     * @param array $options The valid options from field definition
     * @return string The normalized value matching the original option case
     */
    protected function normalizeSelectValue(string $value, array $options): string
    {
        // Normalize the input value to handle Unicode edge cases
        $normalizedValue = UnicodeNormalizer::normalize($value);

        // Find the matching option (case-insensitive with Unicode normalization)
        foreach ($options as $option) {
            $normalizedOption = UnicodeNormalizer::normalize($option);
            if (strcasecmp($normalizedValue, $normalizedOption) === 0) {
                return $normalizedOption; // Return the correctly-cased, normalized option
            }
        }

        // If no match found, return the normalized value (shouldn't happen if validation passed)
        return $normalizedValue;
    }

    /**
     * Sanitize a string value to prevent XSS attacks.
     * Strips HTML tags and potentially dangerous content from imported data.
     *
     * @param string $value The value to sanitize
     * @return string The sanitized value
     */
    protected function sanitizeStringValue(string $value): string
    {
        // Strip HTML tags to prevent XSS
        $sanitized = strip_tags($value);

        // Trim whitespace
        $sanitized = trim($sanitized);

        return $sanitized;
    }

    /**
     * Parse comma-delimited category names and return category IDs.
     * Validates that each category exists in the location.
     *
     * @param string $categoriesString Comma-delimited category names
     * @param Location $location The location to search for categories
     * @return array{category_ids: array, errors: array} Array of category IDs and any errors
     */
    protected function parseCategoryNames(string $categoriesString, Location $location): array
    {
        $categoryIds = [];
        $errors = [];

        // Parse comma-separated values
        $categoryNames = array_map('trim', explode(',', $categoriesString));

        // Remove empty values
        $categoryNames = array_filter($categoryNames, fn($name) => $name !== '');

        if (empty($categoryNames)) {
            return ['category_ids' => [], 'errors' => []];
        }

        // Load all categories for this location (case-insensitive lookup)
        $locationCategories = Category::where('location_id', $location->id)->get();

        // Build a case-insensitive lookup map
        $categoryLookup = [];
        foreach ($locationCategories as $category) {
            $normalizedName = strtolower(trim($category->name));
            $categoryLookup[$normalizedName] = $category->id;
        }

        // Match each category name
        foreach ($categoryNames as $categoryName) {
            $normalizedName = strtolower(trim($categoryName));

            if (isset($categoryLookup[$normalizedName])) {
                $categoryIds[] = $categoryLookup[$normalizedName];
            } else {
                $errors[] = "Category '{$categoryName}' does not exist in this location.";
            }
        }

        return [
            'category_ids' => array_unique($categoryIds),
            'errors' => $errors,
        ];
    }

    /**
     * Sync vendor association for an item from import data.
     * Creates or updates the vendor association in the item_vendor pivot table.
     *
     * @param Item $item The item to associate with a vendor
     * @param array $mappedRow The mapped row data
     * @param Location $location The location for vendor lookup
     */
    protected function syncVendorAssociation(Item $item, array $mappedRow, Location $location): void
    {
        // Check if vendor_name is provided
        if (!isset($mappedRow['vendor_name']) || trim($mappedRow['vendor_name']) === '') {
            return; // No vendor to associate
        }

        // Find the vendor (case-insensitive)
        $vendorName = trim($mappedRow['vendor_name']);
        $vendor = Vendor::forLocation($location->id)
            ->whereRaw('LOWER(name) = ?', [strtolower($vendorName)])
            ->first();

        if (!$vendor) {
            // Vendor not found - this should have been caught by validation
            // but we'll handle it gracefully here
            return;
        }

        // Prepare pivot data
        $pivotData = [
            'item_number' => isset($mappedRow['vendor_item_number']) && trim($mappedRow['vendor_item_number']) !== ''
                ? trim($mappedRow['vendor_item_number'])
                : null,
            'vendor_sku' => isset($mappedRow['vendor_sku']) && trim($mappedRow['vendor_sku']) !== ''
                ? trim($mappedRow['vendor_sku'])
                : null,
            'product_link' => isset($mappedRow['vendor_product_link']) && trim($mappedRow['vendor_product_link']) !== ''
                ? trim($mappedRow['vendor_product_link'])
                : null,
            'preference' => isset($mappedRow['vendor_preference']) && trim($mappedRow['vendor_preference']) !== ''
                ? strtolower(trim($mappedRow['vendor_preference']))
                : null,
        ];

        // Sync the vendor association (this will create or update)
        // We only support one vendor per import row, so we sync with just this vendor
        $item->vendors()->sync([$vendor->id => $pivotData]);
    }

    /**
     * Detect the character encoding of a string.
     * Tries to detect common encodings used in CSV files.
     *
     * @param string $content The content to detect encoding for
     * @return string The detected encoding (defaults to UTF-8)
     */
    protected function detectEncoding(string $content): string
    {
        // List of encodings to check, in order of preference
        // Note: Mac OS Roman encoding is not included as modern Mac applications
        // use UTF-8 by default, and "MacRoman" is not a valid encoding name in PHP's
        // mbstring extension (the correct name would be "macintosh", but it's rarely needed)
        $encodings = [
            'UTF-8',
            'Windows-1252',  // Common in Windows Excel exports
            'ISO-8859-1',    // Latin-1
            'ISO-8859-15',   // Latin-9 (includes Euro symbol)
            'CP1252',        // Windows Western European
        ];

        // Try to detect encoding
        $detected = mb_detect_encoding($content, $encodings, true);

        if ($detected === false) {
            // If detection fails, assume Windows-1252 as it's the most common for CSV files
            // that aren't UTF-8 (especially from Excel)
            return 'Windows-1252';
        }

        return $detected;
    }

    /**
     * Sanitize data to ensure it can be safely JSON encoded.
     * Handles malformed UTF-8 characters and ensures all strings are valid UTF-8.
     *
     * @param mixed $data The data to sanitize (can be array, string, or other types)
     * @return mixed The sanitized data
     */
    protected function sanitizeDataForJson($data)
    {
        if (is_array($data)) {
            // Recursively sanitize array elements
            $sanitized = [];
            foreach ($data as $key => $value) {
                $sanitizedKey = $this->sanitizeString($key);
                $sanitized[$sanitizedKey] = $this->sanitizeDataForJson($value);
            }
            return $sanitized;
        } elseif (is_string($data)) {
            return $this->sanitizeString($data);
        } else {
            // For non-string, non-array types (null, bool, int, float), return as-is
            return $data;
        }
    }

    /**
     * Sanitize a string to ensure it's valid UTF-8 and can be JSON encoded.
     *
     * @param string $str The string to sanitize
     * @return string The sanitized string
     */
    protected function sanitizeString($str): string
    {
        if (!is_string($str)) {
            return (string) $str;
        }

        // Step 1: Remove any invalid UTF-8 sequences
        // mb_convert_encoding with UTF-8 to UTF-8 will strip invalid sequences
        $str = mb_convert_encoding($str, 'UTF-8', 'UTF-8');

        // Step 2: Remove control characters except tab, newline, and carriage return
        // JSON doesn't allow unescaped control characters (0x00-0x1F) except \t, \n, \r
        $str = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $str);

        // Step 3: Ensure the string is valid UTF-8 after all transformations
        if (!mb_check_encoding($str, 'UTF-8')) {
            // If still not valid UTF-8, use iconv with transliteration as last resort
            $str = iconv('UTF-8', 'UTF-8//IGNORE', $str);
        }

        return $str;
    }
}

