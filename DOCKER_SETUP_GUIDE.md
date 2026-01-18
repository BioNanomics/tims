# 🐳 Docker/Sail Setup & Troubleshooting Guide

## Quick Start

### 1. Start Docker Desktop
Make sure Docker Desktop is running on your Mac.

### 2. Start the Environment
```bash
./start-docker.sh
```

This script will:
- ✅ Check if Docker is running
- ✅ Start all containers (Laravel, MariaDB, Redis, Mailpit)
- ✅ Wait for database to be ready
- ✅ Run migrations and seed data
- ✅ Build frontend assets
- ✅ Show you the URLs and test accounts

### 3. Access the Application
- **App**: http://localhost
- **Mailpit** (email testing): http://localhost:8025

---

## Manual Commands

If you prefer to run commands manually:

```bash
# Start containers
./vendor/bin/sail up -d

# Run migrations and seed
./vendor/bin/sail artisan migrate:fresh --seed

# Build frontend
npm run build

# View logs
./vendor/bin/sail logs -f

# Stop containers
./vendor/bin/sail down
```

---

## Common Issues & Solutions

### ❌ "Docker is not running"
**Solution**: Start Docker Desktop application

### ❌ "Port already in use" (80, 3306, 6379, etc.)
**Problem**: Another service is using the port

**Solution 1** - Stop conflicting services:
```bash
# Check what's using port 80
sudo lsof -i :80

# Stop local Apache/nginx if running
sudo apachectl stop
# or
brew services stop nginx
```

**Solution 2** - Change ports in `.env`:
```env
APP_PORT=8080
FORWARD_DB_PORT=33060
FORWARD_REDIS_PORT=63790
```

Then restart:
```bash
./vendor/bin/sail down
./vendor/bin/sail up -d
```

### ❌ "Connection refused" or "Database not found"
**Problem**: Database container not ready or wrong configuration

**Solution**:
```bash
# Stop everything
./vendor/bin/sail down

# Remove volumes (WARNING: deletes all data)
docker volume rm tims_sail-mariadb

# Start fresh
./start-docker.sh
```

### ❌ "SQLSTATE[HY000] [2002] Connection refused"
**Problem**: `.env` still configured for SQLite or wrong host

**Solution**: Verify `.env` has:
```env
DB_CONNECTION=mysql
DB_HOST=mariadb
DB_PORT=3306
DB_DATABASE=tims
DB_USERNAME=sail
DB_PASSWORD=password
```

### ❌ Frontend not updating
**Problem**: Assets not rebuilt

**Solution**:
```bash
# Rebuild assets
npm run build

# Or run dev mode (with hot reload)
npm run dev
```

### ❌ "Vite manifest not found"
**Problem**: Frontend assets not built

**Solution**:
```bash
npm install
npm run build
```

---

## Testing in Docker

### Run All Tests
```bash
./vendor/bin/sail artisan test
```

### Run Specific Test
```bash
./vendor/bin/sail artisan test --filter=LocationTransactionHistoryTest
```

### Run Tests with Coverage
```bash
./vendor/bin/sail artisan test --coverage
```

---

## Useful Sail Commands

```bash
# Access Laravel container shell
./vendor/bin/sail shell

# Access database
./vendor/bin/sail mariadb

# Run artisan commands
./vendor/bin/sail artisan [command]

# Run composer commands
./vendor/bin/sail composer [command]

# Run npm commands
./vendor/bin/sail npm [command]

# View container logs
./vendor/bin/sail logs -f [service]

# Restart containers
./vendor/bin/sail restart

# Stop containers
./vendor/bin/sail down

# Stop and remove volumes
./vendor/bin/sail down -v
```

---

## Development Workflow

### Daily Startup
```bash
./start-docker.sh
```

### Daily Shutdown
```bash
./vendor/bin/sail down
```

### Reset Everything
```bash
./vendor/bin/sail down -v
./start-docker.sh
```

---

## Test Accounts

All passwords are: `password`

- **Global Admin**: admin@tims.local
- **Alpha Inventory Manager**: alpha-invmgr@tims.local
- **Alpha Admin**: alpha-admin@tims.local
- **Alpha Member**: alpha-member@tims.local

---

## Performance Tips

### Speed up on Mac (Apple Silicon)
The `compose.yaml` is already optimized for ARM64 Macs.

### Use Sail Alias
Add to your `~/.zshrc` or `~/.bashrc`:
```bash
alias sail='./vendor/bin/sail'
```

Then you can use:
```bash
sail up -d
sail artisan migrate
sail test
```

---

## Troubleshooting Checklist

- [ ] Docker Desktop is running
- [ ] `.env` has correct database settings (mysql, not sqlite)
- [ ] No port conflicts (80, 3306, 6379, 8025)
- [ ] Containers are running: `docker ps`
- [ ] Database is accessible: `./vendor/bin/sail mariadb`
- [ ] Frontend assets built: `npm run build`
- [ ] Migrations run: `./vendor/bin/sail artisan migrate:status`

