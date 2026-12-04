$ErrorActionPreference = 'Stop'
$release = Split-Path -Parent $PSScriptRoot
. "$release/scripts/BackupVerification.ps1"
$ProjectRoot = Join-Path ([System.IO.Path]::GetTempPath()) ([guid]::NewGuid().ToString())
New-Item -ItemType Directory -Path "$ProjectRoot/config" | Out-Null
[System.IO.File]::WriteAllText("$ProjectRoot/config.yaml", 'synthetic config')
if ((Get-SiteBackupVerificationMode) -ne 'exhaustive') { throw 'Absent policy weakened verification' }
$hash = (Get-FileHash "$ProjectRoot/config.yaml" -Algorithm SHA256).Hash.ToLowerInvariant()
$policy = @{ mode='basic'; config_sha256=$hash }
$policy | ConvertTo-Json | Set-Content "$ProjectRoot/config/site-backup-verification.json"
if ((Get-SiteBackupVerificationMode) -ne 'basic') { throw 'Basic policy ignored' }
$policy.config_sha256 = '0'*64
$policy | ConvertTo-Json | Set-Content "$ProjectRoot/config/site-backup-verification.json"
$rejected=$false
try { Get-SiteBackupVerificationMode | Out-Null } catch { $rejected=$true }
if (-not $rejected) { throw 'Unbound policy accepted' }
foreach ($name in @('BackupVerification.ps1','export-consolidated-site.ps1','consolidation-wizard.ps1')) {
    $tokens=$null;$errors=$null
    [System.Management.Automation.Language.Parser]::ParseFile("$release/scripts/$name",[ref]$tokens,[ref]$errors) | Out-Null
    if ($errors.Count) { throw "PowerShell parse failed: $name $errors" }
}
Write-Host 'BACKUP_VERIFICATION_POLICY_OK strict_default=yes bound_policy=yes parser=ok'
