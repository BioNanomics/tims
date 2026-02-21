# Database Runbook

## Architecture

TIMS uses **MariaDB 11** as its primary datastore. In local development, it runs via Docker (Laravel Sail). In production, it runs as a managed or standalone MariaDB instance.

MariaDB backs **everything** — not just application data, but also sessions, queue jobs, failed jobs, and cache (unless Redis is configured for cache). If MariaDB goes down, the entire application is unavailable.

| Subsystem | Table(s) | Config |
|-----------|----------|--------|
| App data | ~25 tables | `DB_CONNECTION=mariadb` |
| Sessions | `sessions` | `SESSION_DRIVER=database` |
| Queue | `jobs`, `job_batches`, `failed_jobs` | `QUEUE_CONNECTION=database` |
| Cache | `cache`, `cache_locks` | `CACHE_STORE=database` (or `redis`) |
| Migrations | `migrations` | — |

---

## Local Development Setup

### Docker Compose (Sail)

The `compose.yaml` defines a MariaDB 11 container:

```bash
# Start everything
./vendor/bin/sail up -d

# MariaDB is forwarded to localhost on $FORWARD_DB_PORT (default: 3306)
# Connect: mysql -h 127.0.0.1 -P 3307 -u sail -p

# A testing database is automatically created by Sail's init script
```

### Key `.env` variables for local

```env
DB_CONNECTION=mariadb
DB_HOST=mariadb          # Docker service name (not localhost)
DB_PORT=3306             # Internal Docker port
DB_DATABASE=tims
DB_USERNAME=sail
DB_PASSWORD=password
FORWARD_DB_PORT=3307     # External port on host machine
```

### Running migrations

```bash
./vendor/bin/sail artisan migrate              # Run pending migrations
./vendor/bin/sail artisan migrate:fresh --seed  # Nuke and rebuild with seed data
```

### Test database

PHPUnit uses SQLite in-memory (`DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`) — configured in `phpunit.xml`. Tests never touch MariaDB.

---

## Production Setup

### Required environment variables

```env
DB_CONNECTION=mariadb
DB_HOST=your-db-host
DB_PORT=3306
DB_DATABASE=tims
DB_USERNAME=tims_user
DB_PASSWORD=<strong-password>
```

### Initial setup

```bash
# 1. Run all migrations
php artisan migrate --force

# 2. (Optional) Seed with demo data
php artisan db:seed

# 3. Verify
php artisan db:health --detailed
```

### Recommended MariaDB server settings

```ini
[mysqld]
# Connection stability
wait_timeout = 28800           # 8 hours (default)
interactive_timeout = 28800
connect_timeout = 10
max_connections = 100

# Packet size (large imports can fail without this)
max_allowed_packet = 64M

# InnoDB
innodb_buffer_pool_size = 256M  # Adjust based on available RAM
innodb_log_file_size = 64M
```

---

## "MySQL Server Has Gone Away"

This is the most common production database issue. MariaDB closes idle connections after `wait_timeout` seconds. When Laravel tries to reuse a stale connection, it gets this error.

### Symptoms

- Intermittent 500 errors, especially after periods of low traffic
- Log shows: `SQLSTATE[HY000] [2006] MySQL server has gone away`
- Often happens on the first request after idle period

### Built-in Protections

TIMS has two layers of auto-reconnect (though their activation should be verified):

1. **`EnsureDatabaseConnection` middleware** — pings DB before each request, auto-reconnects on failure. Defined at `app/Http/Middleware/EnsureDatabaseConnection.php` but **not registered in global middleware** by default. To enable:

   ```php
   // bootstrap/app.php — add to web middleware
   $middleware->web(append: [
       \App\Http\Middleware\EnsureDatabaseConnection::class,
   ]);
   ```

2. **`DatabaseServiceProvider`** — hooks into `DB::beforeExecuting()` to check connection before every query. Defined at `app/Providers/DatabaseServiceProvider.php` but **not listed in `bootstrap/providers.php`**. To enable:

   ```php
   // bootstrap/providers.php
   return [
       App\Providers\AppServiceProvider::class,
       App\Providers\DatabaseServiceProvider::class,
   ];
   ```

### Manual fix if it happens

```bash
# 1. Check if MariaDB is actually running
systemctl status mariadb    # or: docker ps | grep mariadb

# 2. Check current timeout settings
php artisan db:health --detailed
# Look for wait_timeout — if it's very low (e.g., 600), increase it

# 3. Restart the queue worker (it holds long-lived connections)
php artisan queue:restart

# 4. Clear the cache (if using database cache driver)
php artisan cache:clear
```

### Prevention

- Keep `wait_timeout` at 28800 (8 hours) or higher
- Enable the `DatabaseServiceProvider` for automatic reconnection
- Use Redis for cache (`CACHE_STORE=redis`) to reduce DB connection load
- Run `php artisan queue:restart` after deployments

---

## Health Check

### Quick check

```bash
php artisan db:health
```

Outputs: connection status, host, database name, timeout settings, thread stats.

### Detailed check

```bash
php artisan db:health --detailed
```

Additionally shows: `max_allowed_packet`, `innodb_buffer_pool_size`, `max_execution_time`.

### What to look for

| Metric | Healthy | Investigate |
|--------|---------|-------------|
| `wait_timeout` | ≥ 28800 | < 28800 — connections will drop |
| `Threads_connected` | < 50% of `max_connections` | > 80% — connection pool exhaustion |
| `max_allowed_packet` | ≥ 16M | < 16M — large imports may fail |

---

## Slow Query Debugging

In production, queries taking >1 second are automatically logged by `DatabaseServiceProvider`:

```bash
grep "Slow database query" storage/logs/laravel.log
```

Each log entry includes the full SQL, bindings, execution time, and connection name.

### Common slow queries

| Query pattern | Cause | Fix |
|---------------|-------|-----|
| Items with many joins | Eager loading vendors + categories + storage locations + checkouts | Add `select()` to limit columns, or cache |
| Transfer list | Aggregating transfer items across locations | Add database indexes or paginate |
| Dashboard aggregates | COUNT/SUM across large tables | Cache results with short TTL |

### Manual query analysis

```bash
php artisan tinker
>>> DB::enableQueryLog();
>>> // ... trigger the slow operation ...
>>> dd(DB::getQueryLog());
```

Or use `EXPLAIN` directly:

```sql
EXPLAIN SELECT * FROM items WHERE location_id = 1 AND ...;
```

---

## Backup & Restore

### Backup

```bash
# Full dump
mysqldump -h $DB_HOST -u $DB_USERNAME -p$DB_PASSWORD $DB_DATABASE > backup_$(date +%Y%m%d).sql

# Compressed
mysqldump -h $DB_HOST -u $DB_USERNAME -p$DB_PASSWORD $DB_DATABASE | gzip > backup_$(date +%Y%m%d).sql.gz
```

### Restore

```bash
# From SQL file
mysql -h $DB_HOST -u $DB_USERNAME -p$DB_PASSWORD $DB_DATABASE < backup.sql

# From compressed
gunzip < backup.sql.gz | mysql -h $DB_HOST -u $DB_USERNAME -p$DB_PASSWORD $DB_DATABASE
```

### Docker/Sail backup

```bash
# Backup from Docker container
./vendor/bin/sail exec mariadb mysqldump -u sail -ppassword tims > backup.sql

# Restore into Docker container
./vendor/bin/sail exec -T mariadb mysql -u sail -ppassword tims < backup.sql
```

---

## Migration Reference

The project has 90+ migrations spanning from the initial schema (Nov 2025) through ongoing feature work. Key migration patterns:

```bash
# Check migration status
php artisan migrate:status

# Run pending migrations
php artisan migrate --force    # --force required in production

# Rollback last batch
php artisan migrate:rollback

# Full reset (DESTROYS ALL DATA)
php artisan migrate:fresh --seed
```

**Never run `migrate:fresh` in production.** Use `migrate:rollback` to undo specific batches if needed.
