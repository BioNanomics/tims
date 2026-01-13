# Debug Upload Error - Live Debugging Guide

## Changes Applied

✅ **Frontend rebuilt** with enhanced error logging
✅ **Backend** has improved error handling
✅ **Console logging** added to track the upload flow

---

## Step-by-Step Debugging

### 1. Clear Browser Cache

**Important:** Clear your browser cache to load the new JavaScript:

- **Chrome/Edge:** Press `Ctrl+Shift+Delete` (or `Cmd+Shift+Delete` on Mac)
  - Select "Cached images and files"
  - Click "Clear data"
  
- **Or do a hard refresh:**
  - `Ctrl+Shift+R` (Windows/Linux)
  - `Cmd+Shift+R` (Mac)

### 2. Open Browser DevTools

1. Press `F12` or right-click → "Inspect"
2. Go to the **Console** tab
3. Clear any existing messages (trash icon)

### 3. Try Upload Again

1. Navigate to: **Location → Items → Import Items**
2. Try uploading the `test-import.csv` file
3. **Watch the Console tab** - you should now see detailed logs:

```
Starting file upload... { fileName: "test-import.csv", fileSize: 182, fileType: "text/csv" }
```

### 4. What to Look For

The console will now show you **exactly** where the error occurs:

#### If upload fails:
```
Upload/Parse error: {
  error: {...},
  response: {...},
  responseData: {...},
  status: 500,
  message: "..."
}
```

#### If upload succeeds but parse fails:
```
Upload successful, response: {...}
Starting file parse... { sessionId: 123 }
Upload/Parse error: {...}
```

---

## What to Report Back

Please copy and paste the **entire console output** including:

1. The "Starting file upload..." message
2. Any error messages
3. The full error object

**Example of what I need to see:**

```javascript
Starting file upload... {fileName: "test.csv", fileSize: 182, fileType: "text/csv"}
Upload/Parse error: {
  error: Error: Request failed with status code 500
  response: {
    status: 500,
    data: {
      message: "SQLSTATE[HY000]: General error..."
    }
  }
}
```

---

## Also Check Network Tab

1. In DevTools, go to **Network** tab
2. Try the upload again
3. Look for the request to `import/upload`
4. Click on it
5. Check the **Response** tab

**Screenshot or copy:**
- Request URL
- Status Code
- Response body

---

## Check Laravel Logs

In a terminal, run:

```bash
tail -f storage/logs/laravel.log
```

Keep this running, then try the upload. You should see detailed error logs if something fails.

---

## Quick Test Commands

```bash
# 1. Verify PHP limits
php -i | grep upload_max_filesize

# 2. Check if app is running
curl -I http://localhost:8000

# 3. Test file permissions
ls -la storage/app/private/imports

# 4. Watch logs live
tail -f storage/logs/laravel.log
```

---

## Expected Console Output (Success)

If everything works, you should see:

```
Starting file upload... {fileName: "test-import.csv", fileSize: 182, ...}
Upload successful, response: {session: {...}, message: "File uploaded successfully"}
Starting file parse... {sessionId: 1}
Parse successful, response: {session: {...}, headers: [...], sample_rows: [...]}
```

---

## Expected Console Output (Error)

If there's an error, you'll see detailed information:

```
Upload/Parse error: {
  error: Error: ...
  response: {
    status: 500,
    data: {
      message: "Specific error message here"
    }
  }
}
```

**This is what I need to see!**

---

## Next Steps

1. ✅ Clear browser cache / hard refresh
2. ✅ Open DevTools Console
3. ✅ Try upload
4. ✅ Copy the console output
5. ✅ Share it with me

The enhanced logging will tell us **exactly** what's failing!

