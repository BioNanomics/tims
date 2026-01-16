# JSON Encoding Error Fix - Item Import

## Problem Summary

Users were encountering a critical error during the item import process:

```
Unable to encode attribute [parsed_data] to JSON: Malformed UTF-8 characters, possibly incorrectly encoded
```

This error occurred when uploading CSV or Excel files containing non-UTF-8 characters (e.g., files exported from Windows Excel with Windows-1252 encoding, or files with special characters like accented letters, smart quotes, em dashes, etc.).

The error prevented users from successfully importing item data, blocking a critical inventory management feature.

## Root Cause

1. **CSV Files**: The `League\Csv\Reader` library was reading files without explicit encoding detection/conversion. Files created in Windows Excel often use Windows-1252 encoding instead of UTF-8.

2. **Excel Files**: While PhpOffice\PhpSpreadsheet handles Excel files well, the extracted string data could still contain characters that aren't valid UTF-8.

3. **JSON Encoding**: Laravel's Eloquent model was attempting to JSON-encode the `parsed_data` field for storage in the database. JSON encoding requires valid UTF-8 strings, and malformed UTF-8 causes the encoding to fail.

## Solution Implemented

### 1. Character Encoding Detection and Conversion (CSV Files)

Added automatic encoding detection and conversion in `ItemImportService::parseCsv()`:

- Detects the file encoding using `mb_detect_encoding()` with a prioritized list of common encodings
- Converts non-UTF-8 files to UTF-8 using `mb_convert_encoding()`
- Handles common encodings: Windows-1252, ISO-8859-1, ISO-8859-15, CP1252, MacRoman

### 2. Data Sanitization for JSON Encoding

Added comprehensive sanitization in `ItemImportService::sanitizeDataForJson()`:

- Recursively processes all data (arrays and strings)
- Removes invalid UTF-8 sequences
- Strips control characters that aren't allowed in JSON (except tab, newline, carriage return)
- Ensures all strings are valid UTF-8 before storage

### 3. Helper Methods Added

**`detectEncoding(string $content): string`**
- Detects character encoding of file content
- Returns detected encoding or defaults to Windows-1252 (most common for non-UTF-8 CSV files)

**`sanitizeDataForJson($data): mixed`**
- Recursively sanitizes arrays and strings
- Ensures all data can be safely JSON encoded

**`sanitizeString(string $str): string`**
- Removes invalid UTF-8 sequences
- Strips problematic control characters
- Uses multiple fallback strategies to ensure valid UTF-8

## Files Modified

1. **app/Services/ItemImportService.php**
   - Updated `parseCsv()` method to detect and convert encoding
   - Updated `parseExcel()` method to sanitize data
   - Added `detectEncoding()` helper method
   - Added `sanitizeDataForJson()` helper method
   - Added `sanitizeString()` helper method

2. **tests/Feature/ItemImportTest.php**
   - Added `test_can_parse_file_with_special_characters()` - Tests UTF-8 special characters
   - Added `test_can_parse_file_with_windows_1252_encoding()` - Tests Windows-1252 encoding conversion

## Testing

### New Test Cases

1. **Special Characters Test**: Verifies that files with UTF-8 special characters (accented letters, quotes) are parsed correctly
2. **Windows-1252 Encoding Test**: Verifies that files with Windows-1252 encoding are automatically converted and parsed correctly

### Manual Testing Instructions

Run the item import tests:
```bash
./vendor/bin/sail test --filter=ItemImportTest
```

Specifically test the new encoding tests:
```bash
./vendor/bin/sail test --filter=ItemImportTest::test_can_parse_file_with_special_characters
./vendor/bin/sail test --filter=ItemImportTest::test_can_parse_file_with_windows_1252_encoding
```

### Test Files to Try

Create test CSV files with:
- Accented characters: café, naïve, résumé
- Smart quotes: "quoted text"
- Em dashes: item – description
- Special symbols: €, £, ©, ®

## Expected Behavior After Fix

1. ✅ CSV files with Windows-1252 encoding are automatically converted to UTF-8
2. ✅ Excel files with special characters are properly sanitized
3. ✅ All parsed data can be successfully JSON encoded and stored in the database
4. ✅ Special characters are preserved in the imported data
5. ✅ No "Malformed UTF-8 characters" errors during import

## Backward Compatibility

- ✅ Existing UTF-8 files continue to work without any changes
- ✅ No breaking changes to the import API or workflow
- ✅ All existing tests should continue to pass

## Next Steps

1. Run the full test suite to ensure no regressions
2. Test with real-world CSV files from Windows Excel
3. Test with files containing various special characters
4. Monitor production logs for any encoding-related errors

