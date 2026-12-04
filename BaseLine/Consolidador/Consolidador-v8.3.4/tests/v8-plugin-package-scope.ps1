$ErrorActionPreference = 'Stop'
. "$PSScriptRoot/../scripts/PluginIntervention.ps1"

function Assert-Scope($Condition, [string]$Message) {
    if (-not $Condition) { throw "ASSERTION_FAILED: $Message" }
}

$root = Join-Path ([System.IO.Path]::GetTempPath()) ('mwt-plugin-scope-' + [guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $root | Out-Null
$inventory = [ordered]@{
    source_id = 'source'; course_key = 'C1'; write_performed = $false
    inventory = [ordered]@{
        course = @{ format = 'onetopic' }
        counts = @{ activities = 2 }
        modules_by_type = @{ attendance = 2 }
    }
}
$path = Join-Path $root 'course.json'
$inventory | ConvertTo-Json -Depth 10 | Set-Content -LiteralPath $path -Encoding UTF8
$hash = (Get-FileHash -LiteralPath $path -Algorithm SHA256).Hash.ToLowerInvariant()
$manifest = [pscustomobject]@{
    source_id = 'source'; courses_expected = 1
    entries = @([pscustomobject]@{ course_key = 'C1'; inventory_file = 'course.json'; inventory_sha256 = $hash })
}
$scope = Get-VerifiedPackagePluginScope $root $manifest
Assert-Scope $scope.complete 'all course inventories verified'
Assert-Scope (Get-PackagePluginScopeDecision $scope 'mod_attendance').required 'used attendance retained'
Assert-Scope (Get-PackagePluginScopeDecision $scope 'format_onetopic').required 'used course format retained'
Assert-Scope (-not (Get-PackagePluginScopeDecision $scope 'mod_gcanvas').required) 'unused module omitted'
Assert-Scope (-not (Get-PackagePluginScopeDecision $scope 'format_softcourse').required) 'unused format omitted'
Assert-Scope (Get-PackagePluginScopeDecision $scope 'qtype_blocklymoodle').required 'question type usage is not inferred from module counts'
Assert-Scope (Get-PackagePluginScopeDecision $scope 'block_progress').required 'block usage remains strict'

$plugins = @('mod_attendance', 'format_onetopic', 'mod_gcanvas', 'format_softcourse', 'qtype_blocklymoodle') | ForEach-Object {
    [pscustomobject]@{ component = $_; name = $_; source = 'additional'; version_disk = 2024010100 }
}
$source = [pscustomobject]@{
    source_id = 'source'; plugin_scope = $scope
    inventory = [pscustomobject]@{ plugins = @($plugins); used_activity_modules = @('gcanvas') }
}
$needs = @(Get-PluginCompatibilityNeeds @($source) ([pscustomobject]@{ plugins = @(); activity_modules = @() }))
Assert-Scope ($needs.Count -eq 3) 'requirements use complete exported-course scope instead of global plugin inventory'
Assert-Scope ('mod_attendance' -in $needs.component) 'actual module retained despite global usage list'
Assert-Scope ('format_onetopic' -in $needs.component) 'actual format retained in requirements'
Assert-Scope ('qtype_blocklymoodle' -in $needs.component) 'unknown question usage still blocks'

$unknown = Get-VerifiedPackagePluginScope $root ([pscustomobject]@{ source_id = 'source' })
Assert-Scope (-not $unknown.complete) 'legacy contract cannot prove scope'
Assert-Scope (Get-PackagePluginScopeDecision $unknown 'mod_gcanvas').required 'legacy contract keeps all requirements'

$inventory.inventory.modules_by_type = @()
$inventory.inventory.counts.activities = 0
$inventory | ConvertTo-Json -Depth 10 | Set-Content -LiteralPath $path -Encoding UTF8
$manifest.entries[0].inventory_sha256 = (Get-FileHash -LiteralPath $path -Algorithm SHA256).Hash.ToLowerInvariant()
$empty = Get-VerifiedPackagePluginScope $root $manifest
Assert-Scope $empty.complete 'PHP empty array is valid for a course with no activities'

$inventory.inventory.counts.activities = 1
$inventory | ConvertTo-Json -Depth 10 | Set-Content -LiteralPath $path -Encoding UTF8
$manifest.entries[0].inventory_sha256 = (Get-FileHash -LiteralPath $path -Algorithm SHA256).Hash.ToLowerInvariant()
$incomplete = Get-VerifiedPackagePluginScope $root $manifest
Assert-Scope (-not $incomplete.complete) 'inconsistent activity counts do not narrow requirements'

$manifest.entries[0].inventory_sha256 = '0' * 64
$rejected = $false
try { Get-VerifiedPackagePluginScope $root $manifest | Out-Null }
catch { $rejected = $_.Exception.Message -like 'PLUGIN_SCOPE_INTEGRITY_FAILED:*' }
Assert-Scope $rejected 'modified inventory rejected before any requirement is omitted'

$manifest.entries[0].inventory_file = '../outside.json'
$rejected = $false
try { Get-VerifiedPackagePluginScope $root $manifest | Out-Null }
catch { $rejected = $_.Exception.Message -like 'PLUGIN_SCOPE_INTEGRITY_FAILED:*' }
Assert-Scope $rejected 'inventory path cannot escape the package'
Write-Output 'PLUGIN_PACKAGE_SCOPE_TESTS_OK'
