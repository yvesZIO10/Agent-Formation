param(
    [ValidatePattern('^[A-Za-z0-9_|]+$')]
    [string]$Filter = 'LibraryTest|CoursesTest|CatalogueTest|LearningPathsTest|CourseFilesTest|VideoCourseProposalTest|WorkspaceIsolationTest|TutorialReplayTest|SourceCaptionsTest'
)

$ErrorActionPreference = 'Stop'
$web = (Resolve-Path (Join-Path $PSScriptRoot '../../../web')).Path
$testDb = 'demobox-charge-phpunit-' + [guid]::NewGuid().ToString('N').Substring(0,8)
$init = Join-Path $web 'docker/mysql-init.sh'
$files = @(
    'src/Agent/Application/MediaPlayback.php',
    'src/Agent/Application/TutorialReplays.php',
    'src/Learning/Application/Catalogue.php',
    'src/Learning/Application/Courses.php',
    'src/Learning/Application/Library.php',
    'src/Learning/Application/PathEnrollments.php',
    'src/Presentation/RequestHandlers/Api/Workspaces/LibraryRequestHandler.php',
    'tests/Integration/MySql/CoursesTest.php',
    'tests/Integration/MySql/LibraryTest.php'
)
$mounts = foreach ($path in $files) {
    '--mount'
    'type=bind,source=' + (Join-Path $web $path) + ',target=/var/www/html/' + $path + ',readonly'
}
$env:MEDIA_S3_SECRET_KEY = docker exec demobox-charge-storage-1 printenv MEDIA_S3_SECRET_KEY
if ($LASTEXITCODE -ne 0 -or -not $env:MEDIA_S3_SECRET_KEY) { throw 'Démarrez le stockage de recette.' }
$env:MYSQL_PASSWORD = [guid]::NewGuid().ToString('N')
$env:MYSQL_ROOT_PASSWORD = [guid]::NewGuid().ToString('N')
$env:DB_PASSWORD = $env:MYSQL_PASSWORD
$env:MEDIA_WORKER_TOKEN = [guid]::NewGuid().ToString('N')

$dbArgs = @(
    'run', '-d', '--rm', '--name', $testDb, '--network', 'demobox-charge_default', '--memory', '700m', '--cpus', '2',
    '--tmpfs', '/var/lib/mysql:rw,size=1150m', '--mount', "type=bind,source=$init,target=/docker-entrypoint-initdb.d/test-db.sh,readonly",
    '-e', 'MYSQL_ROOT_PASSWORD', '-e', 'MYSQL_PASSWORD', '-e', 'MYSQL_DATABASE=recette', '-e', 'MYSQL_USER=recette',
    'mysql:8.4.10', '--log-bin-trust-function-creators=1', '--innodb-buffer-pool-size=64M'
)
docker @dbArgs | Out-Null
if ($LASTEXITCODE -ne 0) { throw 'Impossible de créer la base PHPUnit.' }

try {
    for ($i=0; $i -lt 40; $i++) {
        docker exec $testDb mysqladmin ping -h 127.0.0.1 --protocol=tcp --silent 2>$null
        if ($LASTEXITCODE -eq 0) {break}
        Start-Sleep -Seconds 2
    }
    if ($LASTEXITCODE -ne 0) { throw 'La base PHPUnit ne répond pas.' }

    $testArgs = @(
        'run', '--rm', '--network', 'demobox-charge_default'
    ) + $mounts + @(
        '-e', "DB_HOST=$testDb", '-e', 'DB_NAME=recette_test', '-e', 'DB_USER=recette', '-e', 'DB_PASSWORD', '-e', 'DB_DRIVER=mysql',
        '-e', 'MEDIA_WORKER_TOKEN', '-e', 'MEDIA_S3_ENDPOINT=http://storage:8333', '-e', 'MEDIA_S3_PUBLIC_ENDPOINT=http://storage:8333',
        '-e', "MEDIA_S3_BUCKET=charge-phpunit-$testDb", '-e', 'MEDIA_S3_ACCESS_KEY=demobox-load', '-e', 'MEDIA_S3_SECRET_KEY',
        'web-test:latest', 'vendor/bin/phpunit', '--colors=never', '--filter', $Filter
    )
    docker @testArgs
    if ($LASTEXITCODE -ne 0) { throw 'La suite de régression a échoué.' }
} finally {
    docker stop $testDb | Out-Null
}
