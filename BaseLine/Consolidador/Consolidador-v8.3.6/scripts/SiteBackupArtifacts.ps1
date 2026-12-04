function Assert-SiteBackupArtifacts {
    param(
        [Parameter(Mandatory)][string]$Directory,
        [Parameter(Mandatory)][hashtable]$StreamedEntries,
        [Parameter(Mandatory)][string[]]$Required
    )
    foreach ($name in $Required) {
        if ($StreamedEntries.ContainsKey($name)) {
            $entry = $StreamedEntries[$name]
            if ([int64]$entry.bytes -lt 1 -or [string]$entry.sha256 -notmatch '^[a-f0-9]{64}$') {
                throw "BACKUP_STREAM_RECEIPT_INVALID: $name"
            }
            continue
        }
        $path = Join-Path $Directory $name
        if (-not (Test-Path -LiteralPath $path -PathType Leaf) -or
            (Get-Item -LiteralPath $path).Length -lt 1) {
            throw "El artefacto $name quedó ausente o vacío."
        }
    }
}
