. "$PSScriptRoot/Common.ps1"
. "$PSScriptRoot/BenchmarkMode.ps1"
Assert-ConfigurationConfirmed
$policy = Get-ConsolidationBenchmarkPolicy
if ($null -eq $policy) { throw 'BENCHMARK_POLICY_REQUIRED' }
$phase6 = Join-Path $ProjectRoot 'exports/phase6'
$phase7 = Join-Path $ProjectRoot 'exports/phase7'
$verification = Get-Content -LiteralPath (Join-Path $phase6 'batch_verification.json') -Raw -Encoding UTF8 | ConvertFrom-Json
if (-not (Test-ConsolidationBenchmarkDocument $verification 'validation' 'accepted_for_measurement_with_incidents')) {
    throw 'BENCHMARK_VERIFICATION_REQUIRED'
}
$applyPath = Join-Path $phase6 'batch_apply_summary.json'
$acceptancePath = Join-Path $phase6 'benchmark-acceptance.json'
foreach ($binding in @(
    @('batch_apply_summary_sha256', $applyPath),
    @('benchmark_acceptance_sha256', $acceptancePath),
    @('course_map_sha256', (Join-Path $phase6 'course_map.csv')),
    @('verification_csv_sha256', (Join-Path $phase6 'batch_verification.csv'))
)) {
    if ([string]$verification.($binding[0]) -ne (Get-FileHash -LiteralPath $binding[1] -Algorithm SHA256).Hash.ToLowerInvariant()) {
        throw 'BENCHMARK_CLOSURE_EVIDENCE_CHANGED'
    }
}
$apply = Get-Content -LiteralPath $applyPath -Raw -Encoding UTF8 | ConvertFrom-Json
$acceptance = Get-Content -LiteralPath $acceptancePath -Raw -Encoding UTF8 | ConvertFrom-Json
$manifest = Get-Content -LiteralPath (Join-Path $phase6 'batch_manifest.json') -Raw -Encoding UTF8 | ConvertFrom-Json
$phase4 = Get-Content -LiteralPath (Join-Path $ProjectRoot 'exports/phase4/verification.json') -Raw -Encoding UTF8 | ConvertFrom-Json
$phase5 = Get-Content -LiteralPath (Join-Path $ProjectRoot 'exports/phase5/verification.json') -Raw -Encoding UTF8 | ConvertFrom-Json
if ([string]$phase4.validation -ne 'passed' -or [string]$phase5.validation -ne 'passed' -or
    -not [bool]$verification.pilot_preserved -or
    [int]$verification.courses_processed -ne [int]$verification.courses_expected) {
    throw 'BENCHMARK_EXISTING_USERS_PILOT_OR_COVERAGE_CHANGED'
}
New-Item -ItemType Directory -Force -Path $phase7 | Out-Null
$reportPath = Join-Path $phase7 'informe-final-migracion.md'
$summaryPath = Join-Path $phase7 'closure_summary.json'
$evidencePath = Join-Path $phase7 'evidence_manifest.csv'
$relativeFiles = @('phase4/verification.json','phase5/verification.json','phase6/batch_manifest.json',
    'phase6/benchmark-policy.json','phase6/benchmark-worker-status.json','phase6/benchmark-acceptance.json',
    'phase6/batch_apply_summary.json','phase6/course_map.csv','phase6/batch_verification.json','phase6/batch_verification.csv',
    'phase6/benchmark-themes.json')
$relativeFiles += @(Get-ChildItem -LiteralPath (Join-Path $phase6 'benchmark-exceptions') -File | ForEach-Object { 'phase6/benchmark-exceptions/' + $_.Name })
$evidence = @($relativeFiles | ForEach-Object {
    $path = Join-Path $ProjectRoot ('exports/' + $_)
    if (Test-Path -LiteralPath $path -PathType Leaf) {
        [pscustomobject]@{ path=$_; bytes=(Get-Item -LiteralPath $path).Length; sha256=(Get-FileHash -LiteralPath $path -Algorithm SHA256).Hash.ToLowerInvariant() }
    }
})
$evidence | Export-Csv -LiteralPath $evidencePath -NoTypeInformation -Encoding UTF8
$lines = @('# Cierre de la pasada de medición con incidencias','',
    'El operador autorizó continuar y generar la copia de seguridad aunque exista contenido académico incompleto.',
    'La integridad académica completa no está certificada. Los checkpoints válidos y los respaldos originales se conservaron.',
    'El pico de almacenamiento y el tamaño de la copia corresponden al contenido que realmente existe en esta pasada parcial.','',
    "Cursos procesados: $($verification.courses_processed).",
    "Cursos con checkpoint verificado: $($verification.courses_verified).",
    "Cursos incompletos aceptados para medición: $($verification.courses_incomplete).",
    "Cursos sin contenido restaurado: $($verification.courses_omitted).",'',
    '| Origen | Curso original | Curso destino | Resultado |', '| --- | ---: | ---: | --- |')
foreach ($course in $acceptance.courses) {
    if ([string]$course.benchmark_acceptance -ne 'verified_checkpoint') {
        $lines += "| $($course.source) | $($course.source_course_id) | $($course.target_course_id) | $($course.benchmark_acceptance) |"
    }
}
[System.IO.File]::WriteAllLines($reportPath, $lines, [System.Text.UTF8Encoding]::new($false))
$summary = [ordered]@{ schema_version='1.0'; phase='7-benchmark-measurement-closure';
    generated_at_utc=[DateTimeOffset]::UtcNow.ToString('o'); config_sha256=$policy.Policy.config_sha256;
    target_id=$policy.Policy.target_id; batch_id=$manifest.batch_id; benchmark=$true; academic_integrity_certified=$false;
    benchmark_policy_sha256=$policy.Sha256; benchmark_acceptance_sha256=$verification.benchmark_acceptance_sha256;
    phase6_validation=$verification.validation; closure_status='benchmark_measurement_closed';
    courses_processed=[int]$verification.courses_processed; courses_verified=[int]$verification.courses_verified;
    total_courses_verified=([int]$verification.courses_verified + 1); pilot_courses_verified=1; pilot_preserved=$true;
    incomplete_courses=[int]$verification.courses_incomplete; omitted_courses=[int]$verification.courses_omitted;
    failed_courses=[int]$verification.courses_incomplete; effective_enrolments=[int]$apply.effective_enrolments;
    effective_roles=[int]$apply.effective_roles; enrolment_role_counts_scope='verified_courses_only';
    source_backup_bytes=[int64]$manifest.source_backup_bytes; evidence_files_indexed=$evidence.Count;
    evidence_manifest_sha256=(Get-FileHash -LiteralPath $evidencePath -Algorithm SHA256).Hash.ToLowerInvariant();
    report_sha256=(Get-FileHash -LiteralPath $reportPath -Algorithm SHA256).Hash.ToLowerInvariant();
    moodle_write_performed=$false; backup_rehash_performed=$false }
$summary | ConvertTo-Json -Depth 8 | Set-Content -LiteralPath $summaryPath -Encoding UTF8
$archivePath = Join-Path $phase7 'fase-7-cierre-migracion.zip'
Compress-Archive -LiteralPath @($summaryPath,$evidencePath,$reportPath) -DestinationPath $archivePath -Force
$archiveSha = (Get-FileHash -LiteralPath $archivePath -Algorithm SHA256).Hash.ToLowerInvariant()
"$archiveSha  fase-7-cierre-migracion.zip" | Set-Content -LiteralPath (Join-Path $phase7 'fase-7-cierre-migracion.sha256.txt') -Encoding ASCII
Write-Host "BENCHMARK_CLOSURE_READY processed=$($verification.courses_processed) incomplete=$($verification.courses_incomplete) academic_integrity_certified=0" -ForegroundColor Yellow
