$ErrorActionPreference = 'Stop'
$composeFile = Join-Path $PSScriptRoot 'compose.yml'
$existing = docker ps -aq --filter 'label=com.docker.compose.project=demobox-charge'
if ($LASTEXITCODE -ne 0) { throw 'Docker est indisponible.' }
if ($existing) {
    throw 'Le banc existe déjà. Reprendre ses conteneurs avec docker compose start pour conserver les clés de recette.'
}
$existingVolume = docker volume ls -q --filter 'label=com.docker.compose.project=demobox-charge'
if ($LASTEXITCODE -ne 0 -or $existingVolume) {
    throw 'Le stockage du banc existe déjà. Reprendre le banc existant ou retirer ses seuls volumes jetables avant une nouvelle campagne.'
}
function New-DemoboxChargeSecret {
    [Convert]::ToHexString([System.Security.Cryptography.RandomNumberGenerator]::GetBytes(32)).ToLowerInvariant()
}
function New-DemoboxChargeKeyring {
    '{"1":"' + [Convert]::ToBase64String([System.Security.Cryptography.RandomNumberGenerator]::GetBytes(32)) + '"}'
}
$env:CHARGE_DB_PASSWORD = New-DemoboxChargeSecret
$env:CHARGE_DB_ROOT_PASSWORD = New-DemoboxChargeSecret
$env:CHARGE_JWT_TOKEN = New-DemoboxChargeSecret
$env:CHARGE_APP_KEY = 'base64:' + [Convert]::ToBase64String([System.Security.Cryptography.RandomNumberGenerator]::GetBytes(32))
$env:CHARGE_AUDIT_KEYS = New-DemoboxChargeKeyring
$env:CHARGE_KEK_KEYS = New-DemoboxChargeKeyring
$env:CHARGE_ADMIN_PASSWORD = New-DemoboxChargeSecret
$env:CHARGE_S3_SECRET = New-DemoboxChargeSecret
$env:CHARGE_WORKER_TOKEN = New-DemoboxChargeSecret
$env:CHARGE_BROWSER_SECRET = New-DemoboxChargeSecret
$env:CHARGE_RELAY_SECRET = New-DemoboxChargeSecret
docker compose -f $composeFile up -d --wait --wait-timeout 180
if ($LASTEXITCODE) { throw 'Démarrage du banc' }
