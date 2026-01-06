# Troubleshooting Playwright Tests

## Problem: All tests fail with "element(s) not found"

### Root Cause
The Vite dev server has stale/outdated dependencies, causing 504 errors when trying to load JavaScript modules.

### Symptoms
- Tests fail immediately with "element(s) not found"
- Browser console shows: `504 (Outdated Optimize Dep)`
- Browser console shows: `Failed to fetch dynamically imported module`
- Login works but navigation to other pages fails
- Page loads but React components don't render

### Solution

#### Quick Fix (Try this first)

1. **Clear Vite cache:**
   ```bash
   rm -rf node_modules/.vite
   ```

2. **Stop Vite** (press `Ctrl+C` in the terminal where it's running)

3. **Restart Vite:**
   ```bash
   npm run dev
   ```
   
   Or with Sail:
   ```bash
   ./vendor/bin/sail npm run dev
   ```

4. **Wait for Vite to be ready** - you should see:
   ```
   VITE v5.x.x  ready in XXX ms
   ➜  Local:   http://localhost:5174/
   ```

5. **Verify Vite is working:**
   - Open http://localhost:8080 in your browser
   - Login as `team1-owner@tims.local` / `password`
   - Navigate to Trust Relationships
   - You should see the page load without errors in the console

6. **Run the tests:**
   ```bash
   npx playwright test tests/playwright/trust-balance-adjustment-approval.spec.ts
   ```

#### If Quick Fix Doesn't Work

1. **Complete Vite restart:**
   ```bash
   # Stop Vite (Ctrl+C)
   rm -rf node_modules/.vite
   npm run dev
   ```

2. **Check for port conflicts:**
   ```bash
   lsof -i :5174
   ```
   If something else is using port 5174, kill it or change Vite's port.

3. **Reinstall dependencies:**
   ```bash
   npm install
   rm -rf node_modules/.vite
   npm run dev
   ```

---

## Problem: Tests fail with "No trust relationships found"

### Root Cause
The database is not seeded with test data.

### Solution

Reset and seed the database:

**With Sail:**
```bash
./vendor/bin/sail artisan migrate:fresh --seed
```

**Without Sail:**
```bash
php artisan migrate:fresh --seed
```

---

## Problem: Application not responding

### Check if services are running:

1. **Check Laravel:**
   ```bash
   curl http://localhost:8080
   ```
   Should return HTML. If not, start the application:
   ```bash
   ./vendor/bin/sail up -d
   ```

2. **Check Vite:**
   ```bash
   curl http://localhost:5174
   ```
   Should return a response. If not, start Vite:
   ```bash
   npm run dev
   ```

---

## Problem: Database seeding fails with "Duplicate entry"

### Root Cause
The database already has data.

### Solution
Use `migrate:fresh` instead of `db:seed`:

```bash
./vendor/bin/sail artisan migrate:fresh --seed
```

This will drop all tables, recreate them, and seed fresh data.

---

## Automated Fix Script

Use the automated script to fix common issues:

```bash
chmod +x fix-vite-and-test.sh
./fix-vite-and-test.sh
```

This script will:
1. Clear Vite cache
2. Guide you through restarting Vite
3. Check if services are running
4. Optionally reset and seed the database
5. Run the tests

---

## Still Having Issues?

### Enable Debug Mode

Run tests with debug output:

```bash
DEBUG=pw:api npx playwright test tests/playwright/trust-balance-adjustment-approval.spec.ts --headed
```

This will:
- Show the browser window
- Display detailed API calls
- Help identify where the test is failing

### Check Browser Console

Run a single test in headed mode and check the browser console:

```bash
npx playwright test tests/playwright/trust-balance-adjustment-approval.spec.ts --headed --workers=1
```

Look for:
- 504 errors (Vite issue)
- 500 errors (Laravel issue)
- 404 errors (routing issue)
- JavaScript errors (code issue)

---

## Common Error Messages

| Error Message | Cause | Solution |
|--------------|-------|----------|
| `504 (Outdated Optimize Dep)` | Stale Vite cache | Clear cache and restart Vite |
| `Failed to fetch dynamically imported module` | Vite not running or stale | Restart Vite |
| `No trust relationships found` | Database not seeded | Run `migrate:fresh --seed` |
| `element(s) not found` | Page not loading (usually Vite) | Fix Vite first |
| `Duplicate entry` | Database already has data | Use `migrate:fresh --seed` |

