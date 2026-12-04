$ErrorActionPreference = 'Stop'
$ProjectRoot = Join-Path ([System.IO.Path]::GetTempPath()) ('mwt-benchmark-mode-' + [guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path (Join-Path $ProjectRoot 'exports/phase6') -Force | Out-Null
. "$PSScriptRoot/../scripts/BenchmarkMode.ps1"
function Get-TargetSite { return [pscustomobject]@{ id='target'; url='https://test.example.invalid' } }
function Assert-BenchmarkTest($Condition,[string]$Message) { if (-not $Condition) { throw $Message } }
try {
    Assert-BenchmarkTest ($null -eq (Get-ConsolidationBenchmarkPolicy)) 'Policy absence must keep the normal path strict'
    $configPath = Join-Path $ProjectRoot 'config.yaml'
    $manifestPath = Join-Path $ProjectRoot 'exports/phase6/batch_manifest.json'
    Set-Content -LiteralPath $configPath -Value 'fixture configuration'
    Set-Content -LiteralPath $manifestPath -Value '{}'
    $policy = [ordered]@{ schema_version='1.0'; purpose='measurement_with_incomplete_content';
        allow_incomplete_content=$true; allow_all_course_failures=$true; academic_integrity_certified=$false;
        config_sha256=(Get-FileHash $configPath -Algorithm SHA256).Hash.ToLowerInvariant();
        manifest_sha256=(Get-FileHash $manifestPath -Algorithm SHA256).Hash.ToLowerInvariant();
        target_id='target'; operator='Administrator'; execution_uuid='83e510f9-4690-4d8c-8cbf-d3caf60ddd86' }
    $path = Join-Path $ProjectRoot 'exports/phase6/benchmark-policy.json'
    $policy | ConvertTo-Json | Set-Content -LiteralPath $path -Encoding UTF8
    $accepted = Get-ConsolidationBenchmarkPolicy
    $document = [pscustomobject]@{ config_sha256=$policy.config_sha256; benchmark_policy_sha256=$accepted.Sha256;
        academic_integrity_certified=$false; validation='accepted_for_measurement_with_incidents' }
    Assert-BenchmarkTest (Test-ConsolidationBenchmarkDocument $document 'validation' 'accepted_for_measurement_with_incidents') 'Explicitly bound measurement document rejected'
    $document.benchmark_policy_sha256 = 'wrong'
    Assert-BenchmarkTest (-not (Test-ConsolidationBenchmarkDocument $document 'validation' 'accepted_for_measurement_with_incidents')) 'Foreign policy accepted'
    $policy.allow_incomplete_content = 'true'
    $policy | ConvertTo-Json | Set-Content -LiteralPath $path -Encoding UTF8
    $rejected = $false
    try { Get-ConsolidationBenchmarkPolicy | Out-Null } catch { $rejected = $true }
    Assert-BenchmarkTest $rejected 'String truthiness must not authorize incomplete content'
    Write-Output 'BENCHMARK_MODE_PS_OK explicit_boolean=required policy_binding=checked normal_path=strict'
} finally {
    $resolved = [System.IO.Path]::GetFullPath($ProjectRoot)
    $temporary = [System.IO.Path]::GetFullPath([System.IO.Path]::GetTempPath())
    if (-not $resolved.StartsWith($temporary,[System.StringComparison]::OrdinalIgnoreCase) -or (Split-Path $resolved -Leaf) -notlike 'mwt-benchmark-mode-*') { throw 'Unsafe fixture cleanup path' }
    Remove-Item -LiteralPath $resolved -Recurse -Force
}
