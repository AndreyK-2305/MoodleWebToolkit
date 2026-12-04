function Get-ConsolidationPhpMemoryLimit {
    param([string]$Value = $env:CONSOLIDATION_PHP_MEMORY_LIMIT)
    if ([string]::IsNullOrWhiteSpace($Value)) { return '2G' }
    $Value = $Value.Trim().ToUpperInvariant()
    if ($Value -cnotmatch '^[1-9][0-9]{0,12}[KMG]?$') {
        throw 'CONSOLIDATION_PHP_MEMORY_LIMIT debe ser un límite positivo de PHP, por ejemplo 2G o 4G.'
    }
    return $Value
}
