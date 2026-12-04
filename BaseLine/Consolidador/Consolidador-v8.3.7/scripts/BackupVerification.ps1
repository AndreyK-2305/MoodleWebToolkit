function Get-SiteBackupVerificationMode {
    $path = Join-Path $ProjectRoot 'config/site-backup-verification.json'
    if (-not (Test-Path -LiteralPath $path -PathType Leaf)) { return 'exhaustive' }
    $policy = Get-Content -LiteralPath $path -Raw -Encoding UTF8 | ConvertFrom-Json
    $configHash = (Get-FileHash -LiteralPath (Join-Path $ProjectRoot 'config.yaml') -Algorithm SHA256).Hash.ToLowerInvariant()
    if ([string]$policy.config_sha256 -cne $configHash -or [string]$policy.mode -notin @('basic','exhaustive')) {
        throw 'BACKUP_VERIFICATION_POLICY_INVALID'
    }
    return [string]$policy.mode
}

function Test-SiteBackupStructure {
    param([string]$Path, $Manifest)
    $archive = [System.IO.Compression.ZipFile]::OpenRead($Path)
    try {
        $expected = @(@($Manifest.files | ForEach-Object { [string]$_.file }) + @('manifest.json','checksums.sha256') | Sort-Object)
        $actual = @($archive.Entries | ForEach-Object { [string]$_.FullName } | Sort-Object)
        if (($actual -join '|') -cne ($expected -join '|')) { return $false }
        foreach ($entry in $Manifest.files) {
            if ($null -eq $archive.GetEntry([string]$entry.file) -or
                $archive.GetEntry([string]$entry.file).Length -ne [int64]$entry.bytes) { return $false }
        }
        return $true
    } finally { $archive.Dispose() }
}
