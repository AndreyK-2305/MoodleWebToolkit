# Disabled unless an operator explicitly binds this measurement exception to this exact batch.
function Get-ConsolidationBenchmarkPolicy {
    $policyPath = Join-Path $ProjectRoot 'exports/phase6/benchmark-policy.json'
    if (-not (Test-Path -LiteralPath $policyPath -PathType Leaf)) { return $null }
    $policy = Get-Content -LiteralPath $policyPath -Raw -Encoding UTF8 | ConvertFrom-Json
    $manifestPath = Join-Path $ProjectRoot 'exports/phase6/batch_manifest.json'
    if ([string]$policy.schema_version -ne '1.0' -or
        [string]$policy.purpose -ne 'measurement_with_incomplete_content' -or
        $policy.allow_incomplete_content -isnot [bool] -or -not $policy.allow_incomplete_content -or
        $policy.allow_all_course_failures -isnot [bool] -or -not $policy.allow_all_course_failures -or
        $policy.academic_integrity_certified -isnot [bool] -or $policy.academic_integrity_certified -or
        [string]$policy.config_sha256 -ne (Get-FileHash -LiteralPath (Join-Path $ProjectRoot 'config.yaml') -Algorithm SHA256).Hash.ToLowerInvariant() -or
        [string]$policy.manifest_sha256 -ne (Get-FileHash -LiteralPath $manifestPath -Algorithm SHA256).Hash.ToLowerInvariant() -or
        [string]$policy.target_id -ne [string](Get-TargetSite).id -or
        [string]::IsNullOrWhiteSpace([string]$policy.operator) -or
        [string]$policy.execution_uuid -notmatch '^[a-f0-9-]{36}$') {
        throw 'BENCHMARK_POLICY_NOT_EXPLICIT_OR_SCOPE_CHANGED'
    }
    return [pscustomobject]@{ Policy = $policy; Sha256 = (Get-FileHash -LiteralPath $policyPath -Algorithm SHA256).Hash.ToLowerInvariant() }
}

function Test-ConsolidationBenchmarkDocument($Document, [string]$StatusField, [string]$Status) {
    $policy = Get-ConsolidationBenchmarkPolicy
    return ($null -ne $policy -and $null -ne $Document -and
        [string]$Document.$StatusField -eq $Status -and
        [string]$Document.config_sha256 -eq [string]$policy.Policy.config_sha256 -and
        [string]$Document.benchmark_policy_sha256 -eq $policy.Sha256 -and
        $Document.academic_integrity_certified -is [bool] -and -not $Document.academic_integrity_certified)
}

function Invoke-ConsolidationBenchmarkAccept {
    param([switch]$Verify, [switch]$Seed)
    $policy = Get-ConsolidationBenchmarkPolicy
    if ($null -eq $policy) { throw 'BENCHMARK_POLICY_REQUIRED' }
    $phase6 = Join-Path $ProjectRoot 'exports/phase6'
    if (-not $Verify -and -not $Seed) {
        $workersPath = Join-Path $ProjectRoot 'reports/fase-6-workers-status.json'
        $snapshot = Get-Content -LiteralPath $workersPath -Raw -Encoding UTF8 | ConvertFrom-Json
        if (@($snapshot.active).Count -ne 0 -or [int]$snapshot.pending -ne 0 -or
            ([int]$snapshot.completed + [int]$snapshot.failed) -ne [int]$snapshot.total) {
            throw 'BENCHMARK_ATTEMPT_NOT_FINISHED'
        }
        Copy-Item -LiteralPath $workersPath -Destination (Join-Path $phase6 'benchmark-worker-status.json') -Force
    }
    $target = Get-TargetSite
    Grant-ContainerExportWrite -Service ([string]$target.service) -ContainerPath '/exports/phase6'
    $previous = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        & docker compose exec -T -u www-data ([string]$target.service) php /opt/consolidator/phase6-benchmark.php `
            "--configsha=$($policy.Policy.config_sha256)" "--targetid=$($target.id)" `
            "--expectlab=$(if ($MigrationConfig.Mode -eq 'lab') {1} else {0})" "--verify=$(if ($Verify) {1} else {0})" "--seed=$(if ($Seed) {1} else {0})"
        $result = $LASTEXITCODE
    } finally { $ErrorActionPreference = $previous }
    Restore-AssistantExportOwnership -Service ([string]$target.service) -ContainerPath '/exports/phase6'
    if ($result -ne 0) { throw 'BENCHMARK_ACCEPTANCE_FAILED' }
    if (-not $Verify -and -not $Seed) {
        $accepted = Get-Content -LiteralPath (Join-Path $phase6 'batch_apply_summary.json') -Raw -Encoding UTF8 | ConvertFrom-Json
        $snapshot.completed = [int]$snapshot.total
        $snapshot.completed_with_warnings = [int]$accepted.courses_with_warnings
        $snapshot.failed = 0
        $snapshot.percent = 100
        $snapshot | Add-Member -NotePropertyName academic_exceptions_accepted -NotePropertyValue ([int]$accepted.courses_incomplete) -Force
        $snapshot | Add-Member -NotePropertyName academic_integrity_certified -NotePropertyValue $false -Force
        $snapshot | Add-Member -NotePropertyName benchmark -NotePropertyValue $true -Force
        $snapshot | Add-Member -NotePropertyName updated_at_utc -NotePropertyValue ([DateTimeOffset]::UtcNow.ToString('o')) -Force
        $statusPath = Join-Path $ProjectRoot 'reports/fase-6-workers-status.json'
        $snapshot | ConvertTo-Json -Depth 8 | Set-Content -LiteralPath "$statusPath.benchmark.partial" -Encoding UTF8
        Move-Item -LiteralPath "$statusPath.benchmark.partial" -Destination $statusPath -Force
    }
}

function Invoke-ConsolidationBenchmarkThemes {
    $policy = Get-ConsolidationBenchmarkPolicy
    $outcome = 'completed'; $details = $null
    try {
        & "$PSScriptRoot/v8-course-themes.ps1" -Scope All
        if ($LASTEXITCODE -ne 0) { $outcome = 'accepted_with_incidents'; $details = "Theme command exited $LASTEXITCODE" }
    }
    catch { $outcome = 'accepted_with_incidents'; $details = $_.Exception.Message }
    [ordered]@{ schema_version='1.0'; config_sha256=$policy.Policy.config_sha256;
        benchmark_policy_sha256=$policy.Sha256; academic_integrity_certified=$false;
        status=$outcome; generated_at_utc=[DateTimeOffset]::UtcNow.ToString('o'); details=$details } |
        ConvertTo-Json -Depth 5 | Set-Content -LiteralPath (Join-Path $ProjectRoot 'exports/phase6/benchmark-themes.json') -Encoding UTF8
}
