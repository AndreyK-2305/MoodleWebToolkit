$ErrorActionPreference = 'Stop'
. "$PSScriptRoot/../scripts/PluginLegacyPolicy.ps1"
function Assert-LegacyPolicy([bool]$Condition, [string]$Message) {
    if (-not $Condition) { throw "LEGACY_POLICY_FAILED: $Message" }
}
$path = "$PSScriptRoot/../config/plugin-legacy-policy.json"
$source = [pscustomobject]@{ source_id = 'sistemas'; inventory = [pscustomobject]@{
    plugins = @(
        [pscustomobject]@{ component = 'block_progress'; version_disk = 2016081800 },
        [pscustomobject]@{ component = 'auth_googleoauth2'; version_disk = $null },
        [pscustomobject]@{ component = 'theme_eguru'; version_disk = 2023011900 },
        [pscustomobject]@{ component = 'qtype_unknown'; version_disk = 2026010100 }
    )
} }
$rows = @(Get-PluginLegacyResolutions @($source) $path $true)
Assert-LegacyPolicy ($rows.Count -eq 3) 'only implemented contracts selected'
Assert-LegacyPolicy (($rows | Where-Object source_requirement -eq block_progress).manual_review_required) 'original block requires manual review'
$source.inventory.plugins[1].version_disk = 2019020501
$source.inventory.plugins[0].version_disk = 2026010100
$rows = @(Get-PluginLegacyResolutions @($source) $path $false)
Assert-LegacyPolicy ($rows.Count -eq 0) 'active old auth, unknown block and prohibited visual fallback stay unresolved'
Write-Host 'PLUGIN_LEGACY_POLICY_TESTS_OK'
