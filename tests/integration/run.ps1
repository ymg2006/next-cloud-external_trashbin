# Requires PowerShell 7 and Podman Compose. Only acts on a fresh isolated project.
param(
    [ValidateSet('35.0.4-apache','34-apache')]
    [string] $Tag = '35.0.4-apache',
    [switch] $Keep
)
$ErrorActionPreference = 'Stop'
$project = 'exttrash-' + [Guid]::NewGuid().ToString('N').Substring(0, 10)
$composeFile = Join-Path $PSScriptRoot 'compose.yaml'
$env:APP_SOURCE_PATH = (Resolve-Path "$PSScriptRoot/../..").Path.Replace('\','/')
$env:NC_TAG = $Tag
$listener = [Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback, 0)
$listener.Start()
$env:NC_PORT = [string]$listener.LocalEndpoint.Port
$listener.Stop()
$base = "http://127.0.0.1:$env:NC_PORT"
$auth = 'Basic ' + [Convert]::ToBase64String([Text.Encoding]::ASCII.GetBytes('admin:disposable-admin-password'))
$files = 'files/admin/External'
$trash = 'trashbin/admin/trash'

function Invoke-Compose {
    & podman compose --project-name $project --file $composeFile @args
    if ($LASTEXITCODE) { throw 'Compose failed' }
}
function Invoke-Fixture {
    & podman exec --user www-data "$project-nextcloud-1" @args
    if ($LASTEXITCODE) { throw "Container command failed: $args" }
}
function Get-FixtureValue([string] $Sql) {
    $value = & podman exec "$project-db-1" mariadb -N -unextcloud -pdisposable-db-password nextcloud -e $Sql
    if ($LASTEXITCODE) { throw 'Fixture query failed' }
    return $value
}
function Invoke-Dav([string]$Method, [string]$Path, [string]$Destination = '', [int[]]$Expected = @(200,201,204,207)) {
    $headers = @{ Authorization = $auth }
    if ($Method -eq 'PROPFIND') { $headers.Depth = '1' }
    if ($Destination) { $headers.Destination = "$base/remote.php/dav/$Destination" }
    $body = if ($Method -eq 'PUT') { 'disposable-payload' }
    $response = Invoke-WebRequest "$base/remote.php/dav/$Path" -CustomMethod $Method -Headers $headers -Body $body -SkipHttpErrorCheck -TimeoutSec 60
    if ($response.StatusCode -notin $Expected) { throw "$Method $Path returned $($response.StatusCode) $($response.Content)" }
    if ($Method -eq 'PROPFIND') { return ([xml]$response.Content).multistatus.response.href }
    if ($Method -eq 'GET' -and $response.Content -ne 'disposable-payload') { throw 'Unexpected download content' }
}
function Get-TrashPath([string]$Name) {
    $matchesFound = @(Invoke-Dav PROPFIND $trash | Where-Object { $_ -like "*/$Name.d*" })
    if ($matchesFound.Count -ne 1) { throw "DAV listing missing or ambiguous for $Name" }
    return ($matchesFound[0] -replace '^/remote.php/dav/','').TrimEnd('/')
}
function Move-FixtureToTrash([string]$Name) {
    if ($Name -like '*.txt') { Invoke-Dav PUT "$files/$Name" }
    Invoke-Dav DELETE "$files/$Name"
    $path = Get-TrashPath $Name
    $row = Get-FixtureValue "SELECT recycle_path FROM oc_external_trash_items WHERE original_path='$Name'"
    if (!$row -or $row -notlike ".recycle/*/$Name") { throw "Missing trash record for $Name" }
    Invoke-Fixture test -e "/external/$row"
    return $path
}
function Assert-Clean {
    if ((Get-FixtureValue 'SELECT count(*) FROM oc_external_trash_items') -ne '0') { throw 'Stale trash rows' }
    if ((Get-FixtureValue "SELECT count(*) FROM oc_filecache WHERE path REGEXP '^\\.recycle/[0-9]+/.+'") -ne '0') { throw 'Stale file cache' }
    if (Invoke-Fixture find /external/.recycle -mindepth 2 -print -quit) { throw 'Physical payload remains' }
    if (@(Invoke-Dav PROPFIND $trash).Count -ne 1) { throw 'Deleted files still populated' }
    $keys = & podman exec "$project-redis-1" redis-cli --scan --pattern '*files/*'
    if ($LASTEXITCODE -or $keys) { throw "Unexpected Redis file locks: $keys" }
}

try {
    Write-Output "Starting $project on $base"
    Invoke-Compose up -d
    $deadline = (Get-Date).AddMinutes(6)
    do {
        Start-Sleep 3
        try { $status = Invoke-RestMethod "$base/status.php" -TimeoutSec 5 } catch { $status = $null }
        if ((Get-Date) -gt $deadline) { throw 'Nextcloud setup timed out' }
    } until ($status.installed -and !$status.maintenance)
    Write-Output "Nextcloud $($status.version)"
    & podman exec "$project-nextcloud-1" chown www-data:www-data /external
    if ($LASTEXITCODE) { throw 'Could not prepare external volume' }
    Invoke-Fixture php occ app:enable files_external
    Invoke-Fixture php occ app:enable external_trashbin
    Invoke-Fixture php occ files_external:create /External local null::null --config datadir=/external
    if ((Invoke-Fixture php occ config:system:get memcache.locking) -notmatch 'Redis') { throw 'Redis locking missing' }

    $item = Move-FixtureToTrash 'file.txt'
    Invoke-Dav GET $item
    # Inspect the real provider before request shutdown can hide leaked locks.
    $probe = @'
define('OC_CONSOLE', true);
require 'lib/base.php';
$user = \OCP\Server::get(\OCP\IUserManager::class)->get('admin');
\OCP\Server::get(\OCP\IUserSession::class)->setUser($user);
$root = \OCP\Server::get(\OCP\Files\IRootFolder::class)->getUserFolder('admin');
$backend = \OCP\Server::get(\OCA\External_Trashbin\Trash\ExternalTrashBackend::class);
$provider = \OCP\Server::get(\OCP\Lock\ILockingProvider::class);
$locks = new ReflectionProperty(\OC\Lock\AbstractLockingProvider::class, 'acquiredLocks');
$item = $backend->listTrashRoot($user)[0];
$node = $root->get('External/' . $item->getInternalPath());
$empty = ['shared' => [], 'exclusive' => []];
if ($locks->getValue($provider) != $empty) { throw new Exception('Lookup leaked a lock'); }
$node->lock(\OCP\Lock\ILockingProvider::LOCK_SHARED);
try {
    $before = $locks->getValue($provider);
    try {
        $backend->removeItem($item);
        throw new Exception('Conflicting purge succeeded');
    } catch (\OCP\Files\GenericFileException $e) {
        if (!str_contains($e->getMessage(), 'locked')) { throw $e; }
    }
    if ($locks->getValue($provider) != $before) { throw new Exception('Reader lock changed'); }
} finally {
    $node->unlock(\OCP\Lock\ILockingProvider::LOCK_SHARED);
}
if ($locks->getValue($provider) != $empty) { throw new Exception('Lock leak'); }
'@
    Invoke-Fixture php -r $probe
    'PASS contention and lock ownership'
    Invoke-Dav DELETE $item
    Assert-Clean
    'PASS file purge and download'

    Invoke-Dav MKCOL "$files/folder"
    Invoke-Dav MKCOL "$files/folder/nested"
    Invoke-Dav PUT "$files/folder/nested/payload.txt"
    $item = Move-FixtureToTrash 'folder'
    Invoke-Dav DELETE $item
    Assert-Clean
    'PASS non-empty folder purge'

    $item = Move-FixtureToTrash 'restore.txt'
    Invoke-Dav MOVE $item 'trashbin/admin/restore/restore.txt'
    Invoke-Dav GET "$files/restore.txt"
    Assert-Clean
    'PASS restore'

    $item = Move-FixtureToTrash 'retry.txt'
    Invoke-Fixture chmod 000 /external
    try { Invoke-Dav DELETE $item -Expected @(403,404,423,500,503) }
    finally { Invoke-Fixture chmod 755 /external }
    $row = Get-FixtureValue 'SELECT recycle_path FROM oc_external_trash_items'
    if (!$row) { throw 'Outage lost metadata' }
    Invoke-Fixture test -f "/external/$row"
    $endpoint = "$base/remote.php/dav/$item"
    $codes = 1..2 | ForEach-Object -Parallel {
        (Invoke-WebRequest $using:endpoint -Method Delete -Headers @{Authorization=$using:auth} -SkipHttpErrorCheck -TimeoutSec 60).StatusCode
    }
    if (204 -notin $codes -or ($codes | Where-Object { $_ -notin @(204,404) })) { throw "Race failed: $codes" }
    Assert-Clean
    "PASS unavailable storage and concurrent purge ($codes)"

    Invoke-Dav PUT 'files/admin/internal.txt'
    Invoke-Dav DELETE 'files/admin/internal.txt'
    $null = Get-TrashPath 'internal.txt'
    if ((Get-FixtureValue 'SELECT count(*) FROM oc_external_trash_items') -ne '0') { throw 'Intercepted internal trash' }
    $null = Move-FixtureToTrash 'bulk1.txt'
    $null = Move-FixtureToTrash 'bulk2.txt'
    Invoke-Dav DELETE $trash
    Assert-Clean
    'PASS internal trash and Empty deleted files'

    $null = Move-FixtureToTrash 'expiry.txt'
    Invoke-Fixture php occ config:system:set trashbin_retention_obligation --value='0, 0'
    $job = Get-FixtureValue "SELECT id FROM oc_jobs WHERE class LIKE '%ExpireExternalTrash'"
    if (!$job) { throw 'Expiry job not registered' }
    Start-Sleep 2
    Invoke-Fixture php occ background-job:execute --force-execute $job
    Assert-Clean
    'PASS background retention'
} finally {
    if ($Keep) { Write-Output "Cleanup with ./tests/integration/stop.ps1 -Project $project" }
    else { Invoke-Compose down --volumes }
    Remove-Item Env:APP_SOURCE_PATH,Env:NC_PORT,Env:NC_TAG -ErrorAction SilentlyContinue
}
