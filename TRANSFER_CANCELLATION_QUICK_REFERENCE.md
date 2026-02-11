# Transfer Cancellation Fix - Quick Reference

## 🚀 Quick Start (3 Steps)

### 1️⃣ Diagnose
```bash
php artisan transfers:diagnose-cancelled-inventory
```

### 2️⃣ Preview Fix (Dry Run)
```bash
php artisan transfers:fix-cancelled-inventory --dry-run
```

### 3️⃣ Apply Fix (Live)
```bash
php artisan transfers:fix-cancelled-inventory
```

---

## 📋 Common Commands

### Check Last 7 Days
```bash
php artisan transfers:diagnose-cancelled-inventory --days=7
```

### Check Specific Item
```bash
php artisan transfers:diagnose-cancelled-inventory --item-id=42
```

### Fix with Specific User
```bash
php artisan transfers:fix-cancelled-inventory --user-id=5
```

---

## 🎯 What Each Command Does

| Command | Purpose | Safe? |
|---------|---------|-------|
| `diagnose-cancelled-inventory` | Find problems | ✅ Read-only |
| `fix-cancelled-inventory --dry-run` | Preview fixes | ✅ No changes |
| `fix-cancelled-inventory` | Apply fixes | ⚠️ Modifies data (with confirmation) |

---

## 🔍 Understanding the Output

### Discrepancy Found
```
❌ DISCREPANCY FOUND!
   Actual Available: 5
   Expected Available: 15
   Difference: -10
```
**Meaning**: Item should have 10 more units available (they're stuck in a cancelled transfer)

### No Issues
```
✅ No inventory discrepancies found!
```
**Meaning**: All cancelled transfers properly released their inventory

---

## 🛡️ Safety Features

- ✅ **Dry run mode** - Preview before applying
- ✅ **Confirmation prompt** - Must confirm before changes
- ✅ **Database transactions** - Rolls back on error
- ✅ **Audit trail** - Logs all corrections in ItemHistory
- ✅ **User attribution** - Tracks who ran the fix

---

## 📍 Running in Laravel Forge

### Option 1: SSH
```bash
cd /home/forge/your-site-name
php artisan transfers:diagnose-cancelled-inventory
```

### Option 2: Forge Commands Tab
1. Go to site → Commands
2. Paste command
3. Click "Run Command"

### Option 3: Forge Scheduler (for monitoring)
1. Go to site → Scheduler
2. Add: `php artisan transfers:diagnose-cancelled-inventory`
3. Set frequency: Weekly
4. Get email alerts if issues found

---

## ⚠️ Important Notes

1. **Always run diagnostic first** to see what's wrong
2. **Always run dry-run** before live mode
3. **Review the output** before confirming changes
4. **Verify after fixing** by running diagnostic again

---

## 🆘 Troubleshooting

| Issue | Solution |
|-------|----------|
| "No cancelled transfers found" | Increase `--days=60` |
| "User ID not found" | Use `--user-id=1` (admin) |
| Command not found | Run `php artisan list` to verify |

---

## 📖 Full Documentation

See `TRANSFER_CANCELLATION_FIX_GUIDE.md` for complete details.

