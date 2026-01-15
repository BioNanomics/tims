# Troubleshooting Import Errors - Quick Guide

## 🚨 When You See "Server Error" During Import

### Step 1: Check the Laravel Logs

The error details are now logged. Open your terminal and run:

```bash
# View the last 50 lines of the log
tail -50 storage/logs/laravel.log

# Or search for import-related errors
grep "Import preview generation failed" storage/logs/laravel.log -A 20
```

### Step 2: Understand the Error Message

Look for entries like this:

```
[2026-01-15 10:30:45] production.ERROR: Import preview generation failed 
{
    "location_id": 1,
    "session_id": 123,
    "error": "Actual error message here",
    "trace": "Full stack trace..."
}
```

The `"error"` field tells you exactly what went wrong.

---

## 🔍 Common Import Errors and Solutions

### Error: "Call to a member function on null"

**Cause**: Trying to access a relationship that doesn't exist

**Solution**: 
- Check that all referenced categories exist
- Verify custom field definitions are correct
- Ensure items have proper relationships

### Error: "Undefined array key"

**Cause**: Missing required field in CSV or mapping

**Solution**:
- Verify all required fields are mapped
- Check CSV has all necessary columns
- Review validation results before preview

### Error: "SQLSTATE[23000]: Integrity constraint violation"

**Cause**: Database constraint violation (duplicate SKU, missing foreign key, etc.)

**Solution**:
- Check for duplicate SKUs in your CSV
- Verify all categories exist before import
- Ensure location IDs are valid

### Error: "Maximum execution time exceeded"

**Cause**: Import file too large or complex

**Solution**:
- Split large imports into smaller batches
- Increase PHP `max_execution_time` in php.ini
- Check for infinite loops in custom field validation

---

## 📋 Pre-Import Checklist

Before importing, verify:

- [ ] CSV file is properly formatted (UTF-8 encoding)
- [ ] All referenced categories exist in the location
- [ ] Custom field options match exactly (case-insensitive, but check for typos)
- [ ] SKUs are unique within the import file
- [ ] Required fields (Name, Quantity) are present
- [ ] Numeric fields contain valid numbers
- [ ] Boolean fields use valid values (yes/no, true/false, 1/0)

---

## 🛠️ Debug Mode

### Enable Detailed Error Messages

If you need more debugging information, you can temporarily enable debug mode:

1. Edit `.env` file:
   ```
   APP_DEBUG=true
   ```

2. Try the import again

3. **IMPORTANT**: Disable debug mode after troubleshooting:
   ```
   APP_DEBUG=false
   ```

**⚠️ Warning**: Never leave debug mode enabled in production!

---

## 📊 Validation vs Preview Errors

### Validation Errors (Expected)
- Show up in the "Validate" step
- Display specific row and field errors
- Prevent moving to preview step
- **Solution**: Fix the CSV and re-upload

### Preview Errors (Unexpected)
- Show up in the "Preview" step
- Usually indicate a system issue
- Now logged with full details
- **Solution**: Check logs and report if needed

---

## 🔄 Import Process Flow

```
1. Upload CSV
   ↓
2. Parse File (detect columns)
   ↓
3. Map Columns (match to fields)
   ↓
4. Validate Data (check for errors)
   ↓
5. Preview Import (show creates/updates) ← You are here
   ↓
6. Execute Import (create/update items)
```

If you get an error at step 5 (Preview), the logs will now tell you why.

---

## 💾 Log File Locations

- **Development**: `storage/logs/laravel.log`
- **Production**: Same location
- **Rotation**: Logs rotate daily (laravel-YYYY-MM-DD.log)

### View Specific Date's Logs
```bash
cat storage/logs/laravel-2026-01-15.log | grep ERROR
```

---

## 🧪 Test Your Import

### Small Test First
1. Create a CSV with just 1-2 rows
2. Import it successfully
3. Then try your full import

### Verify Data
After import:
1. Check item counts match expected
2. Verify custom fields are populated
3. Confirm categories are assigned
4. Check multiselect fields show as checkboxes

---

## 📞 Getting Help

If you're still stuck:

1. **Gather Information**:
   - Copy the error from `storage/logs/laravel.log`
   - Note which step failed (Upload/Map/Validate/Preview/Execute)
   - Save a sample of your CSV (first 5 rows)

2. **Check Documentation**:
   - `IMPORT_PREVIEW_ERROR_FIX.md` - Recent fixes
   - `IMPORT_FIXES_SUMMARY.md` - All import improvements
   - `MULTISELECT_IMPORT_FIX.md` - Multiselect issues
   - `UNICODE_FIX_SUMMARY.md` - Unicode/special character issues

3. **Report the Issue**:
   - Include the log entry
   - Describe what you were trying to import
   - Mention if it worked before

---

## ✅ Quick Fixes

### Clear Import Session
If stuck in a bad state:
```bash
# The system auto-cleans old sessions, but you can also:
# Just start a new import - old incomplete sessions are cleaned up automatically
```

### Reset File Upload
If file upload seems stuck:
1. Cancel the import
2. Refresh the page
3. Start a new import

### Browser Cache
If UI seems broken:
1. Hard refresh: Ctrl+Shift+R (Windows) or Cmd+Shift+R (Mac)
2. Clear browser cache
3. Try in incognito/private mode

---

**Remember**: With the new error handling, you'll now see actual error messages instead of generic "server error"!

