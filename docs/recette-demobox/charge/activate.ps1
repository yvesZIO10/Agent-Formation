param(
    [ValidatePattern('^(demobox-charge-app|web-app):[a-z0-9][a-z0-9_.-]*$')]
    [string]$Image = 'demobox-charge-app:qualified'
)

$ErrorActionPreference = 'Stop'
$composeFile = Join-Path $PSScriptRoot 'compose.yml'

function Read-DemoboxChargeSetting {
    param([string]$Container, [string]$Key)
    $value = docker exec $Container printenv $Key
    if ($LASTEXITCODE -ne 0 -or -not $value) {
        throw "Configuration de recette indisponible pour $Key."
    }
    $value
}

$env:CHARGE_DB_PASSWORD = Read-DemoboxChargeSetting demobox-charge-db-1 MYSQL_PASSWORD
$env:CHARGE_DB_ROOT_PASSWORD = Read-DemoboxChargeSetting demobox-charge-db-1 MYSQL_ROOT_PASSWORD
$env:CHARGE_JWT_TOKEN = Read-DemoboxChargeSetting demobox-charge-app-1 JWT_TOKEN
$env:CHARGE_AUDIT_KEYS = Read-DemoboxChargeSetting demobox-charge-app-1 AUDIT_LOG_HMAC_KEYS
$env:CHARGE_KEK_KEYS = Read-DemoboxChargeSetting demobox-charge-app-1 OPTION_KEK_KEYRING
$env:CHARGE_ADMIN_PASSWORD = Read-DemoboxChargeSetting demobox-charge-app-1 ADMIN_PASSWORD
$env:CHARGE_S3_SECRET = Read-DemoboxChargeSetting demobox-charge-storage-1 MEDIA_S3_SECRET_KEY
$env:CHARGE_WORKER_TOKEN = Read-DemoboxChargeSetting demobox-charge-app-1 MEDIA_WORKER_TOKEN
$env:CHARGE_BROWSER_SECRET = docker exec demobox-charge-app-1 printenv DEMO_BROWSER_SECRET
if (-not $env:CHARGE_BROWSER_SECRET) { $env:CHARGE_BROWSER_SECRET = [guid]::NewGuid().ToString('N') }
$env:CHARGE_RELAY_SECRET = docker exec demobox-charge-app-1 printenv WEBINAR_RELAY_SECRET
if (-not $env:CHARGE_RELAY_SECRET) { $env:CHARGE_RELAY_SECRET = [guid]::NewGuid().ToString('N') }
$key = docker exec demobox-charge-app-1 sh -c 'if [ -n "$APP_ENCRYPTION_KEY" ]; then printf "%s\n" "$APP_ENCRYPTION_KEY"; else sed -n "s/^APP_ENCRYPTION_KEY=//p" .env; fi'
if ($LASTEXITCODE -ne 0 -or $key -notmatch '^base64:[a-zA-Z0-9+/=]+$') { throw 'Clé vidéo de recette absente.' }
$env:CHARGE_APP_KEY = $key
$env:CHARGE_APP_IMAGE = $Image

docker image inspect --format '{{.Id}}' $Image
if ($LASTEXITCODE -ne 0) { throw 'Image de recette absente.' }
docker compose -f $composeFile up -d --no-deps --force-recreate --wait --wait-timeout 90 app
if ($LASTEXITCODE -ne 0) { throw 'Application de recette ne répond pas.' }
