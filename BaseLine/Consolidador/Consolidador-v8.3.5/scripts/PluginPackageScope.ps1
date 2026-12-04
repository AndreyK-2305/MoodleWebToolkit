# Limits module/format requirements only when every exported course inventory is
# present, hash verified and internally complete. Older contracts stay strict.
function Get-VerifiedPackagePluginScope {
    param([string]$PackageRoot, $Manifest)

    $unknown = [pscustomobject]@{ complete = $false; schema_version = '1.0' }
    $entries = @($Manifest.entries)
    if ($null -eq $Manifest.entries -or $entries.Count -eq 0 -or
            [int]$Manifest.courses_expected -ne $entries.Count) {
        return $unknown
    }
    $root = [System.IO.Path]::GetFullPath($PackageRoot).TrimEnd(
        [System.IO.Path]::DirectorySeparatorChar) + [System.IO.Path]::DirectorySeparatorChar
    $formats = @{}
    $modules = @{}
    $keys = @{}
    $hashes = [System.Collections.Generic.List[string]]::new()
    foreach ($entry in $entries) {
        $key = [string]$entry.course_key
        if ([string]::IsNullOrWhiteSpace($key) -or $keys.ContainsKey($key) -or
                [string]::IsNullOrWhiteSpace([string]$entry.inventory_file) -or
                [string]$entry.inventory_sha256 -notmatch '^[a-f0-9]{64}$') {
            return $unknown
        }
        $path = [System.IO.Path]::GetFullPath((Join-Path $PackageRoot $entry.inventory_file))
        if (-not $path.StartsWith($root, [StringComparison]::Ordinal) -or
                -not (Test-Path -LiteralPath $path -PathType Leaf) -or
                (Get-Item -LiteralPath $path).LinkType) {
            throw 'PLUGIN_SCOPE_INTEGRITY_FAILED: ruta de inventario inválida.'
        }
        $hash = (Get-FileHash -LiteralPath $path -Algorithm SHA256).Hash.ToLowerInvariant()
        if ($hash -cne [string]$entry.inventory_sha256) {
            throw "PLUGIN_SCOPE_INTEGRITY_FAILED: inventario alterado: $key"
        }
        $document = Get-Content -LiteralPath $path -Raw -Encoding UTF8 | ConvertFrom-Json
        if ([string]$document.source_id -cne [string]$Manifest.source_id -or
                [string]$document.course_key -cne $key -or [bool]$document.write_performed) {
            throw "PLUGIN_SCOPE_INTEGRITY_FAILED: inventario no vinculado: $key"
        }
        $inventory = $document.inventory
        $format = [string]$inventory.course.format
        if ($format -notmatch '^[a-z][a-z0-9_]*$' -or
                $null -eq $inventory.modules_by_type -or
                $null -eq $inventory.counts.activities) {
            return $unknown
        }
        $sum = 0L
        if ($inventory.modules_by_type -is [array]) {
            if ($inventory.modules_by_type.Count -ne 0) { return $unknown }
        } else {
            foreach ($property in $inventory.modules_by_type.PSObject.Properties) {
                if ($property.Name -notmatch '^[a-z][a-z0-9_]*$' -or
                        [string]$property.Value -notmatch '^\d+$') {
                    return $unknown
                }
                $count = [long]$property.Value
                $sum += $count
                if ($count -gt 0) { $modules['mod_' + $property.Name] = $true }
            }
        }
        if ($sum -ne [long]$inventory.counts.activities) { return $unknown }
        $formats['format_' + $format] = $true
        $keys[$key] = $true
        $hashes.Add($key + ':' + $hash)
    }
    $bytes = [System.Text.Encoding]::UTF8.GetBytes((@($hashes | Sort-Object) -join "`n"))
    return [pscustomobject]@{
        complete = $true
        schema_version = '1.0'
        basis = 'all_manifest_course_inventories_verified'
        courses_checked = $keys.Count
        inventories_sha256 = [Convert]::ToHexString(
            [System.Security.Cryptography.SHA256]::HashData($bytes)).ToLowerInvariant()
        activity_components = @($modules.Keys | Sort-Object)
        format_components = @($formats.Keys | Sort-Object)
    }
}

function Get-PackagePluginScopeDecision {
    param($Scope, [string]$Component)

    if ($null -eq $Scope -or -not [bool]$Scope.complete) {
        return [pscustomobject]@{ required = $true; reason = 'scope_not_proven' }
    }
    if ($Component.StartsWith('mod_', [StringComparison]::Ordinal) -and
            $Component -notin @($Scope.activity_components)) {
        return [pscustomobject]@{ required = $false; reason = 'no_exported_course_uses_activity_module' }
    }
    if ($Component.StartsWith('format_', [StringComparison]::Ordinal) -and
            $Component -notin @($Scope.format_components)) {
        return [pscustomobject]@{ required = $false; reason = 'no_exported_course_uses_course_format' }
    }
    return [pscustomobject]@{ required = $true; reason = 'required_or_usage_not_available_for_type' }
}
