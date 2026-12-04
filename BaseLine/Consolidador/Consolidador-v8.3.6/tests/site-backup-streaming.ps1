# Isolated Linux container only: real UID 1000 and www-data writers, tiny synthetic streams.
$ErrorActionPreference = 'Stop'
$release = Split-Path -Parent $PSScriptRoot
. "$release/scripts/SiteBackupArtifacts.ps1"
$tokens = $null; $parseErrors = $null
$ast = [System.Management.Automation.Language.Parser]::ParseFile("$release/scripts/Common.ps1", [ref]$tokens, [ref]$parseErrors)
foreach ($name in @('Assert-ExportContainerPath','Get-AssistantOwnership','Grant-ContainerExportWrite')) {
    $definition = $ast.FindAll({ param($node) $node -is [System.Management.Automation.Language.FunctionDefinitionAst] }, $true) |
        Where-Object Name -eq $name | Select-Object -First 1
    Invoke-Expression $definition.Extent.Text
}
function Invoke-Compose { param([string[]]$Arguments) & bash -ec $Arguments[-1]; if ($LASTEXITCODE -ne 0) { throw 'Fixture permissions command failed' } }
function Invoke-AsUid {
    param([int]$Uid,[string[]]$Arguments)
    $runner = 'import os,sys;uid=int(sys.argv[1]);os.setgid(uid);os.setuid(uid);os.execvp(sys.argv[2],sys.argv[2:])'
    & python3 -c $runner $Uid @Arguments
}
$directory = '/exports/phase8'
New-Item -ItemType Directory -Force -Path $directory | Out-Null
& chmod 755 /exports
& chown 33:33 $directory
& chmod 750 $directory
$attempt = @'
from pathlib import Path
try:
    Path('/exports/phase8/probe').write_text('probe')
except PermissionError:
    raise SystemExit(17)
'@
Invoke-AsUid -Uid 1000 -Arguments @('python3','-c',$attempt)
if ($LASTEXITCODE -ne 17) { throw 'Fixture did not reproduce the original mixed-owner failure' }
$env:ASSISTANT_UID='1000'; $env:ASSISTANT_GID='1000'
Grant-ContainerExportWrite -Service 'isolated-fixture' -ContainerPath $directory
$package = "$directory/site.zip.partial"; $streams = @{}
foreach ($name in @('database.sql.gz','moodle-code.tar.gz','moodledata.tar.gz')) {
    $command = ConvertTo-Json -InputObject @('python3','-c','import gzip,sys;sys.stdout.buffer.write(gzip.compress(b"synthetic backup"*10000))') -Compress
    $raw = Invoke-AsUid -Uid 1000 -Arguments @('python3',"$release/scripts/stream-zip.py",'add-command',$package,'--name',$name,'--command-json',$command)
    if ($LASTEXITCODE -ne 0) { throw "UID 1000 could not stream $name" }
    $streams[$name] = $raw | ConvertFrom-Json
    if (Test-Path -LiteralPath "$directory/$name") { throw 'An intermediate archive was materialized' }
}
Invoke-AsUid -Uid 33 -Arguments @('python3','-c','from pathlib import Path;Path("/exports/phase8/site-backup-metadata.json").write_text("{}")')
if ($LASTEXITCODE -ne 0) { throw 'www-data could not write the small site metadata' }
Assert-SiteBackupArtifacts -Directory $directory -StreamedEntries $streams -Required @('database.sql.gz','moodle-code.tar.gz','moodledata.tar.gz','site-backup-metadata.json')
$rejected = $false
try { Assert-SiteBackupArtifacts -Directory $directory -StreamedEntries $streams -Required @('missing-metadata.json') } catch { $rejected = $true }
if (-not $rejected) { throw 'Missing small metadata was accepted' }
$rejected = $false; $bad=@{'database.sql.gz'=[pscustomobject]@{bytes=0;sha256=('a'*64)}}
try { Assert-SiteBackupArtifacts -Directory $directory -StreamedEntries $bad -Required @('database.sql.gz') } catch { $rejected = $true }
if (-not $rejected) { throw 'Empty stream receipt was accepted' }
Invoke-AsUid -Uid 1000 -Arguments @('python3','-c','import json;from pathlib import Path;Path("/exports/phase8/manifest.json").write_text(json.dumps({"files":json.loads(__import__("sys").argv[1])}))', (ConvertTo-Json -InputObject @($streams.Values) -Compress))
if ($LASTEXITCODE -ne 0) { throw 'Assistant metadata write failed' }
$small = ConvertTo-Json -InputObject @("$directory/manifest.json","$directory/site-backup-metadata.json") -Compress
Invoke-AsUid -Uid 1000 -Arguments @('python3',"$release/scripts/stream-zip.py",'finish',$package,'--files-json',$small)
if ($LASTEXITCODE -ne 0) { throw 'Actual streamed ZIP verification failed' }
& chown -R 1000:1000 $directory
& chmod -R 'u=rwX,go=' $directory
Invoke-AsUid -Uid 1000 -Arguments @('python3','-c','import zipfile;z=zipfile.ZipFile("/exports/phase8/site.zip.partial");assert z.testzip() is None;assert len(z.namelist())==5')
if ($LASTEXITCODE -ne 0) { throw 'Assistant cannot verify the sealed private archive' }
$deniedRead = @'
from pathlib import Path
try:
    Path('/exports/phase8/site.zip.partial').open('rb')
except PermissionError:
    raise SystemExit(17)
'@
Invoke-AsUid -Uid 33 -Arguments @('python3','-c',$deniedRead)
if ($LASTEXITCODE -ne 17) { throw 'Final archive permissions were not private' }
Write-Host 'SITE_BACKUP_STREAMING_OK mixed_uid=verified no_intermediates=yes missing_metadata=blocked archive_integrity=verified final_permissions=private'
