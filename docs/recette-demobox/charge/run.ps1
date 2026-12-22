param(
    [ValidateSet('smoke', 'mixed', 'library', 'streams', 'enrollment', 'rate')]
    [string]$Profile = 'smoke',
    [ValidateRange(5, 600)]
    [int]$Seconds = 30,
    [ValidateRange(0, 11)]
    [int]$Cohort = 0,
    [ValidateSet(0, 16, 24, 48, 96)]
    [int]$Sessions = 0,
    [switch]$DoubleClick
)

$ErrorActionPreference = 'Stop'
$env:CHARGE_PROFILE = $Profile
$env:CHARGE_SECONDS = "$Seconds"
$env:CHARGE_COHORT = "$Cohort"
$env:CHARGE_SESSIONS = "$Sessions"
$env:CHARGE_DOUBLE_CLICK = if ($DoubleClick) { '1' } else { '0' }

# Manifest and short-lived test sessions transit only through the pipe.
$manifest = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'fixtures.php') -Raw -Encoding utf8 |
    docker exec -i demobox-charge-app-1 php -d display_errors=stderr -d log_errors=1 -d error_log=/dev/stderr
if ($LASTEXITCODE -ne 0) {
    throw 'Échec de la préparation des données de recette.'
}
$manifest = $manifest | Where-Object { $_.StartsWith('{"workspace":') }
if (-not $manifest) {
    throw 'Données de recette absentes.'
}
$manifest | docker exec -i -e CHARGE_PROFILE -e CHARGE_SECONDS -e CHARGE_COHORT -e CHARGE_SESSIONS -e CHARGE_DOUBLE_CLICK demobox-charge-sender-1 node /recette/scenarios.mjs
if ($LASTEXITCODE -ne 0) {
    throw 'Des requêtes ou des contrôles du scénario ont échoué.'
}
