# Explicit exceptions with implemented preservation/fallback contracts. This is
# not a general permission to substitute arbitrary modules or question types.
function Get-PluginLegacyResolutions {
    param($Sources, [string]$PolicyPath, [bool]$AllowVisualFallback)
    $policy = Get-Content -LiteralPath $PolicyPath -Raw -Encoding UTF8 | ConvertFrom-Json
    if ([string]$policy.schema_version -cne '1.0') { throw 'PLUGIN_LEGACY_POLICY_INVALID' }
    $contracts = @{
        block_progress = @('preserve_legacy_block_for_manual_review', 'block_completion_progress')
        auth_googleoauth2 = @('orphan_legacy_auth_uses_canonical_core_oauth2', 'auth_oauth2')
        theme_eguru = @('unsupported_visual_theme_uses_audited_fallback', 'theme_boost')
    }
    foreach ($property in $policy.rules.PSObject.Properties) {
        $contract = $contracts[$property.Name]
        if ($null -eq $contract -or [string]$property.Value.action -cne $contract[0] -or
                [string]$property.Value.target_component -cne $contract[1]) {
            throw 'PLUGIN_LEGACY_POLICY_INVALID: regla sin contrato implementado.'
        }
    }
    $rows = @()
    foreach ($source in @($Sources)) {
        foreach ($plugin in @($source.inventory.plugins)) {
            $component = [string]$plugin.component
            $rule = $policy.rules.$component
            if ($null -eq $rule) { continue }
            if ($component -eq 'auth_googleoauth2' -and
                    -not [string]::IsNullOrWhiteSpace([string]$plugin.version_disk)) { continue }
            if ($component -eq 'theme_eguru' -and -not $AllowVisualFallback) { continue }
            if ($component -eq 'block_progress' -and
                    [long]$plugin.version_disk -ne 2016081800) { continue }
            $rows += [ordered]@{
                source_id = [string]$source.source_id
                source_requirement = $component
                target_component = [string]$rule.target_component
                action = [string]$rule.action
                manual_review_required = $component -eq 'block_progress'
                review_artifact = $rule.review_artifact
            }
        }
    }
    return $rows
}
