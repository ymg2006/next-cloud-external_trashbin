param(
    [Parameter(Mandatory = $true)]
    [ValidatePattern('^exttrash-[a-f0-9]{10}$')]
    [string] $Project
)

$ErrorActionPreference = 'Stop'
$composeFile = Join-Path $PSScriptRoot 'compose.yaml'
$env:NC_PORT = '1'
$env:APP_SOURCE_PATH = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path.Replace('\', '/')
& podman compose --project-name $Project --file $composeFile down --volumes --remove-orphans
if ($LASTEXITCODE -ne 0) { throw "Could not remove disposable project $Project" }
