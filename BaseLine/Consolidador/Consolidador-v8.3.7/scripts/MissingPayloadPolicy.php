<?php
declare(strict_types=1);

/** Missing bytes cannot be restored: retain an explicit warning and the original evidence. */
function p6_missing_payload_rule(bool $usericon, bool $known, ?array $resolution): array {
    $approved = $resolution !== null;
    return [
        'classification' => $usericon ? 'user_icon_missing_payload_warning'
            : ($known ? 'known_source_degradation'
                : ($approved ? 'unexpected_missing_payload_approved' : 'unexpected_missing_payload_warning')),
        'reason' => $approved ? (string)$resolution['reason']
            : 'El MBZ sellado referencia un archivo físico ausente. Se omite con advertencia y se conserva la evidencia original.',
        'action' => ($usericon || $known || $approved) ? 'omit_known_missing' : 'omit_missing_with_warning',
        'blocking' => false,
    ];
}
