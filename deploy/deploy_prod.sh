#!/bin/bash
set -e  # exit if any command fails

#php artisan key:generate

MAINTENANCE_MESSAGE="The API should be back shortly.  ETA < 15 minutes."

# Ensure runtime directories are writable by the web server user (adjust user/group as needed)
# If your web server user isn't www-data, change it below (e.g., nginx, apache)
WEB_USER="www-data"
WEB_GROUP="www-data"
RUN_DB_SEED="${RUN_DB_SEED:-false}"


# Go to the Laravel project directory
cd /home/sysop/prod/or-api || exit 1

echo "=== Fixing permissions for storage and cache ==="
# Best practice: make the web group own these, keep directories traversable,
# and avoid adding execute bits to tracked placeholder files like .gitignore.
sudo chown -R :"$WEB_GROUP" storage bootstrap/cache || true
find storage bootstrap/cache -type d -exec sudo chmod 2775 {} + || true
find storage bootstrap/cache -type f -exec sudo chmod 664 {} + || true
# If your environment prefers web user ownership, uncomment the following line instead:
# sudo chown -R "$WEB_USER":"$WEB_GROUP" storage bootstrap/cache || true

echo "=== Putting app in maintenance mode (fast) ==="
# Quick initial down to stop incoming requests immediately. We'll re-render the maintenance page
# after pulling code and copying the prod .env so the rendered view uses the production env values.
php artisan down --retry=60 || true

echo "=== Pulling latest code ==="
git pull origin proxmox

echo "=== Setting .env file (FROM LOCAL DEV to PROD)  ==="
cp /home/sysop/dev/or-api/deploy/.env.production /home/sysop/prod/or-api/.env


# Re-render maintenance page now that the production .env and latest code are in place.
echo "=== Rendering maintenance page with production environment ==="
# Use file driver for render so a prerendered template is written to storage/framework/down
# Ensure any existing down payload is removed so the render will recreate it.
if [ -f storage/framework/down ]; then
  sudo rm -f storage/framework/down || true
fi

MAINTENANCE_VIEW_PATH="resources/views/maintenance.blade.php"
if [ -f "$MAINTENANCE_VIEW_PATH" ]; then
  # Use the MAINTENANCE_MESSAGE defined earlier (don't hard-code a new message here).
  # Inject it into the environment for this single command so php artisan can read it.
  MAINTENANCE_MESSAGE="$MAINTENANCE_MESSAGE" php artisan down --render="maintenance" --status=503 --retry=60 || true
else
  echo "=== Maintenance view not found; falling back to default maintenance page ==="
  php artisan down --status=503 --retry=60 || true
fi
 
echo "=== Installing dependencies ==="
composer install --no-dev --optimize-autoloader

# Install JS dependencies and build (if applicable)
if [ -f package.json ]; then
  if [ -f package-lock.json ] || [ -f npm-shrinkwrap.json ]; then
    npm ci
  else
    echo "=== package-lock.json not found; using npm install instead of npm ci ==="
    npm install
  fi
  npm run build
fi

echo "=== Clearing caches BEFORE migrations (ensure new config is loaded) ==="
php artisan optimize:clear || true
php artisan config:clear || true
php artisan cache:clear || true
php artisan route:clear || true
php artisan view:clear || true
php artisan event:clear || true

echo "=== Running database migrations ==="
php artisan migrate --force

if [ "$RUN_DB_SEED" = "true" ]; then
  echo "=== Seeding database (roles, etc.) ==="
  php artisan db:seed --force
else
  echo "=== Skipping database seeding (set RUN_DB_SEED=true to enable) ==="
fi

echo "=== Clearing old caches ==="
php artisan cache:clear
php artisan config:clear
php artisan route:clear
php artisan view:clear
php artisan event:clear

echo "=== Rebuilding optimized caches ==="
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache

echo "=== Optimizing autoloader and app ==="
php artisan optimize




echo "=== Bringing app back online ==="
php artisan up

echo "✅ Deployment complete!"


