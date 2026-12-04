<?php

namespace Database\Seeders;

use App\Domain\Tools\ToolDistributionVerifier;
use App\Enums\ToolCompatibilityStatus;
use App\Models\Tool;
use App\Models\ToolCapability;
use App\Models\ToolCompatibility;
use App\Models\ToolDistribution;
use App\Models\ToolVersion;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ToolCatalogSeeder extends Seeder
{
    /** @var list<array<string, mixed>> */
    private const CATALOG = [
        [
            'tool' => ['key' => 'moodle-recolector', 'name' => 'Recolector Moodle', 'description' => 'Exportación de solo lectura para Moodle 4.5.x.'],
            'version' => '7.4.2-linux',
            'source_path' => 'BaseLine/Recolector/Recolector-v7.4.2',
            'tree_sha256' => '4daaa16d278991f098b7f9c85361f7800193c4825e1f8cb6cb2c4b2870103c2e',
            'manifest_sha256' => '55cc3bf9bbe8964bd3459f703e8a09c1a97e7d4f8867df3465cbfdd95ff00672',
            'file_count' => 29,
            'mutable_paths' => [],
            'compatibility' => ['moodle.source.export' => [ToolCompatibilityStatus::LABORATORY, 'recolector_742.enabled', 'Requiere integración y pruebas de la Iteración 3.']],
            'capabilities' => [
                ['source.export.background', 'SUPPORTED', 'DOC', 'README.md', 'El modo background depende de systemd y permisos del host.'],
                ['themes.inventory', 'SUPPORTED', 'CODE', 'scripts/source-export.php', 'Produce inventario de themes con perfiles redactados.'],
                ['checkpoints.resume', 'SUPPORTED', 'CODE', 'scripts', 'Mantiene checkpoints propios del recolector.'],
                ['execution.cancel', 'UNKNOWN', 'DOC', 'README.md', 'No se observó una cancelación granular confirmada.'],
            ],
        ],
        [
            'tool' => ['key' => 'moodle-consolidador', 'name' => 'Consolidador Moodle', 'description' => 'Consolidación académica Moodle 5.2.1 sobre Linux.'],
            'version' => '8.3.0-linux',
            'source_path' => 'BaseLine/Consolidador/Consolidador-v8.3.0',
            'tree_sha256' => '34f9ee49b655a558e52523c532913df165031905df6f001e36bdc9d3e6272da9',
            'manifest_sha256' => 'e5fdc0145aae2d167103856a6d330dd49d4a65f24b51ad401b640251f93dbbaf',
            'file_count' => 279,
            'mutable_paths' => ['config/phase5-pilot-package.json', 'config/phase6-batch.json'],
            'deployment_exclusions' => [
                'config.yaml',
                'config/assistant.json',
                'config/oauth2.json',
                'config/identity-policy.json',
                'config/theme-policy.json',
                'config/source-integrity-policies.csv',
                'config/phase5-pilot-package.json',
                'config/phase6-batch.json',
                'config/phase6-degradation-resolutions.csv',
                'config/phase6-role-resolutions.csv',
                'config/identity_resolutions.csv',
                'config/fuzzy_identity_resolutions.csv',
                'config/plugin-compatibility-catalog.json',
                'FILES.sha256',
            ],
            'compatibility' => ['moodle.consolidation.v8' => [ToolCompatibilityStatus::BLOCKED, 'consolidador_800.enabled', 'Distribución histórica bloqueada: el manifiesto sin prefijo canónico rechaza la configuración generada. Use 8.3.2.']],
            'capabilities' => [
                ['themes.global_selection', 'SUPPORTED', 'DOC', 'README.md', 'Selecciona theme global explícitamente y conserva tema por curso cuando es transportable.'],
                ['plugins.catalog_lock', 'SUPPORTED', 'DOC', 'README.md', 'Resuelve plugins desde catálogo, lock, staging y pins.'],
                ['course.worker.manual_wait', 'SUPPORTED', 'CODE', 'course-worker-states', 'WAITING_MANUAL pertenece al worker y no necesariamente detiene la operación global.'],
                ['runtime.cancel', 'UNKNOWN', 'DOC', 'DETENER.sh', 'El script detiene el runtime completo; no equivale a cancelar un curso.'],
                ['categories.map', 'SUPPORTED', 'CODE', 'scripts/v8-category-map.php', 'Mapa de categorías destino declarado antes de escribir; sin mapa conserva la jerarquía 8.0.0.'],
                ['themes.global_profile', 'SUPPORTED', 'CODE', 'scripts/v8-theme-profile.php', 'Copia SCSS, colores y presets del theme global desde un origen elegido; logos e imágenes no viajan.'],
            ],
        ],
        [
            'tool' => ['key' => 'moodle-consolidador', 'name' => 'Consolidador Moodle', 'description' => 'Consolidación académica Moodle 5.2.1 sobre Linux.'],
            'version' => '8.3.1-linux',
            'source_path' => 'BaseLine/Consolidador/Consolidador-v8.3.1',
            'tree_sha256' => '94ec4133056486e2122b439715dde7b2e886bedebd868337afae55799693192f',
            'manifest_sha256' => 'd94cc9f8b6ed9bb6e6c440cf4494de27e639fb2ab1be03b8677cb730957c785e',
            'file_count' => 300,
            'mutable_paths' => ['config/phase5-pilot-package.json', 'config/phase6-batch.json'],
            'deployment_exclusions' => [
                'config.yaml',
                'config/assistant.json',
                'config/oauth2.json',
                'config/identity-policy.json',
                'config/theme-policy.json',
                'config/source-integrity-policies.csv',
                'config/phase5-pilot-package.json',
                'config/phase6-batch.json',
                'config/phase6-degradation-resolutions.csv',
                'config/phase6-role-resolutions.csv',
                'config/identity_resolutions.csv',
                'config/fuzzy_identity_resolutions.csv',
                'config/plugin-compatibility-catalog.json',
                'FILES.sha256',
            ],
            'compatibility' => ['moodle.consolidation.v8' => [ToolCompatibilityStatus::BLOCKED, 'consolidador_800.enabled', 'Distribución histórica bloqueada: el contexto de Docker excluye el verificador de plugins. Use 8.3.2.']],
            'capabilities' => [
                ['themes.global_selection', 'SUPPORTED', 'DOC', 'README.md', 'Selecciona theme global explícitamente y conserva tema por curso cuando es transportable.'],
                ['plugins.catalog_lock', 'SUPPORTED', 'DOC', 'README.md', 'Resuelve plugins desde catálogo, lock, staging y pins.'],
                ['course.worker.manual_wait', 'SUPPORTED', 'CODE', 'course-worker-states', 'WAITING_MANUAL pertenece al worker y no necesariamente detiene la operación global.'],
                ['runtime.cancel', 'UNKNOWN', 'DOC', 'DETENER.sh', 'El script detiene el runtime completo; no equivale a cancelar un curso.'],
                ['categories.map', 'SUPPORTED', 'CODE', 'scripts/v8-category-map.php', 'Mapa de categorías destino declarado antes de escribir; sin mapa conserva la jerarquía 8.0.0.'],
                ['themes.global_profile', 'SUPPORTED', 'CODE', 'scripts/v8-theme-profile.php', 'Copia SCSS, colores y presets del theme global desde un origen elegido; logos e imágenes no viajan.'],
            ],
        ],
        [
            'tool' => ['key' => 'moodle-consolidador', 'name' => 'Consolidador Moodle', 'description' => 'Consolidación académica Moodle 5.2.1 sobre Linux.'],
            'version' => '8.3.2-linux',
            'source_path' => 'BaseLine/Consolidador/Consolidador-v8.3.2',
            'tree_sha256' => '8c9f064fe03e28e3f855121f23de01cd0f3a1f93241dcff73865f91a5bb38628',
            'manifest_sha256' => 'af67897e7fb614d08d6e3983444ee9ca7d723437fc38043d33967883285342a8',
            'file_count' => 300,
            'mutable_paths' => ['config/phase5-pilot-package.json', 'config/phase6-batch.json'],
            'deployment_exclusions' => [
                'config.yaml',
                'config/assistant.json',
                'config/oauth2.json',
                'config/identity-policy.json',
                'config/theme-policy.json',
                'config/source-integrity-policies.csv',
                'config/phase5-pilot-package.json',
                'config/phase6-batch.json',
                'config/phase6-degradation-resolutions.csv',
                'config/phase6-role-resolutions.csv',
                'config/identity_resolutions.csv',
                'config/fuzzy_identity_resolutions.csv',
                'config/plugin-compatibility-catalog.json',
                'FILES.sha256',
            ],
            'compatibility' => ['moodle.consolidation.v8' => [ToolCompatibilityStatus::LABORATORY, 'consolidador_800.enabled', 'Consolidación remota en laboratorio (Etapa E): el destino lo prepara su administrador.']],
            'capabilities' => [
                ['themes.global_selection', 'SUPPORTED', 'DOC', 'README.md', 'Selecciona theme global explícitamente y conserva tema por curso cuando es transportable.'],
                ['plugins.catalog_lock', 'SUPPORTED', 'DOC', 'README.md', 'Resuelve plugins desde catálogo, lock, staging y pins.'],
                ['course.worker.manual_wait', 'SUPPORTED', 'CODE', 'course-worker-states', 'WAITING_MANUAL pertenece al worker y no necesariamente detiene la operación global.'],
                ['runtime.cancel', 'UNKNOWN', 'DOC', 'DETENER.sh', 'El script detiene el runtime completo; no equivale a cancelar un curso.'],
                ['categories.map', 'SUPPORTED', 'CODE', 'scripts/v8-category-map.php', 'Mapa de categorías destino declarado antes de escribir; sin mapa conserva la jerarquía 8.0.0.'],
                ['themes.global_profile', 'SUPPORTED', 'CODE', 'scripts/v8-theme-profile.php', 'Copia SCSS, colores y presets del theme global desde un origen elegido; logos e imágenes no viajan.'],
            ],
        ],
        [
            'tool' => ['key' => 'moodle-consolidador', 'name' => 'Consolidador Moodle', 'description' => 'Consolidación académica Moodle 5.2.1 sobre Linux.'],
            'version' => '8.3.3-linux',
            'source_path' => 'BaseLine/Consolidador/Consolidador-v8.3.3',
            'tree_sha256' => '5747682c52947ff3c9835437bedf1354f59b679c92f89642c75daf6be9d2b10d',
            'manifest_sha256' => 'bafa944042f24241a7d76869ea0529d4a2df3bfe85722f7135674a7f70eb14e2',
            'file_count' => 308,
            'mutable_paths' => ['config/phase5-pilot-package.json', 'config/phase6-batch.json'],
            'deployment_exclusions' => [
                'config.yaml',
                'config/assistant.json',
                'config/oauth2.json',
                'config/identity-policy.json',
                'config/theme-policy.json',
                'config/source-integrity-policies.csv',
                'config/phase5-pilot-package.json',
                'config/phase6-batch.json',
                'config/phase6-degradation-resolutions.csv',
                'config/phase6-role-resolutions.csv',
                'config/identity_resolutions.csv',
                'config/fuzzy_identity_resolutions.csv',
                'config/plugin-compatibility-catalog.json',
                'FILES.sha256',
            ],
            'compatibility' => ['moodle.consolidation.v8' => [ToolCompatibilityStatus::LABORATORY, 'consolidador_800.enabled', 'Consolidación remota en laboratorio (Etapa E): el destino lo prepara su administrador.']],
            'capabilities' => [
                ['themes.global_selection', 'SUPPORTED', 'DOC', 'README.md', 'Selecciona theme global explícitamente y conserva tema por curso cuando es transportable.'],
                ['plugins.catalog_lock', 'SUPPORTED', 'DOC', 'README.md', 'Resuelve plugins desde catálogo, lock, staging y pins.'],
                ['course.worker.manual_wait', 'SUPPORTED', 'CODE', 'course-worker-states', 'WAITING_MANUAL pertenece al worker y no necesariamente detiene la operación global.'],
                ['runtime.cancel', 'UNKNOWN', 'DOC', 'DETENER.sh', 'El script detiene el runtime completo; no equivale a cancelar un curso.'],
                ['categories.map', 'SUPPORTED', 'CODE', 'scripts/v8-category-map.php', 'Mapa de categorías destino declarado antes de escribir; sin mapa conserva la jerarquía 8.0.0.'],
                ['themes.global_profile', 'SUPPORTED', 'CODE', 'scripts/v8-theme-profile.php', 'Copia SCSS, colores y presets del theme global desde un origen elegido; logos e imágenes no viajan.'],
            ],
        ],
        [
            'tool' => ['key' => 'moodle-consolidador', 'name' => 'Consolidador Moodle', 'description' => 'Consolidación académica Moodle 5.2.1 sobre Linux.'],
            'version' => '8.3.4-linux',
            'source_path' => 'BaseLine/Consolidador/Consolidador-v8.3.4',
            'tree_sha256' => '4a967ac00a9fe7b03ff7889cd07e88577f8a3a500033bc6a91a365efcaf4727a',
            'manifest_sha256' => '8aa1acd9ebeb22cebd1e9bf17d35b4775c358c1482ce0bf70ed5921b7b8ab1e9',
            'file_count' => 328,
            'mutable_paths' => ['config/phase5-pilot-package.json', 'config/phase6-batch.json'],
            'deployment_exclusions' => [
                'config.yaml',
                'config/assistant.json',
                'config/oauth2.json',
                'config/identity-policy.json',
                'config/theme-policy.json',
                'config/source-integrity-policies.csv',
                'config/phase5-pilot-package.json',
                'config/phase6-batch.json',
                'config/phase6-degradation-resolutions.csv',
                'config/phase6-role-resolutions.csv',
                'config/identity_resolutions.csv',
                'config/fuzzy_identity_resolutions.csv',
                'config/plugin-compatibility-catalog.json',
                'FILES.sha256',
            ],
            'compatibility' => ['moodle.consolidation.v8' => [ToolCompatibilityStatus::LABORATORY, 'consolidador_800.enabled', 'Consolidación remota en laboratorio (Etapa E): el destino lo prepara su administrador.']],
            'capabilities' => [
                ['themes.global_selection', 'SUPPORTED', 'DOC', 'README.md', 'Selecciona theme global explícitamente y conserva tema por curso cuando es transportable.'],
                ['plugins.catalog_lock', 'SUPPORTED', 'DOC', 'README.md', 'Resuelve plugins desde catálogo, lock, staging y pins.'],
                ['course.worker.manual_wait', 'SUPPORTED', 'CODE', 'course-worker-states', 'WAITING_MANUAL pertenece al worker y no necesariamente detiene la operación global.'],
                ['runtime.cancel', 'UNKNOWN', 'DOC', 'DETENER.sh', 'El script detiene el runtime completo; no equivale a cancelar un curso.'],
                ['categories.map', 'SUPPORTED', 'CODE', 'scripts/v8-category-map.php', 'Mapa de categorías destino declarado antes de escribir; sin mapa conserva la jerarquía 8.0.0.'],
                ['themes.global_profile', 'SUPPORTED', 'CODE', 'scripts/v8-theme-profile.php', 'Copia SCSS, colores y presets del theme global desde un origen elegido; logos e imágenes no viajan.'],
            ],
        ],
        [
            'tool' => ['key' => 'moodle-consolidador', 'name' => 'Consolidador Moodle', 'description' => 'Consolidación académica Moodle 5.2.1 sobre Linux.'],
            'version' => '8.3.5-linux',
            'source_path' => 'BaseLine/Consolidador/Consolidador-v8.3.5',
            'tree_sha256' => 'd8cabb8227f0e7126a00e4cacc1caf89a51e7f96e5c2936fb840c65125de3c38',
            'manifest_sha256' => '06f20802838f0eff9f3fd8a13112d1d9390a1ff13ec85ce459226d7cc2e5c86a',
            'file_count' => 334,
            'mutable_paths' => ['config/phase5-pilot-package.json', 'config/phase6-batch.json'],
            'deployment_exclusions' => [
                'config.yaml',
                'config/assistant.json',
                'config/oauth2.json',
                'config/identity-policy.json',
                'config/theme-policy.json',
                'config/source-integrity-policies.csv',
                'config/phase5-pilot-package.json',
                'config/phase6-batch.json',
                'config/phase6-degradation-resolutions.csv',
                'config/phase6-role-resolutions.csv',
                'config/identity_resolutions.csv',
                'config/fuzzy_identity_resolutions.csv',
                'config/plugin-compatibility-catalog.json',
                'FILES.sha256',
            ],
            'compatibility' => ['moodle.consolidation.v8' => [ToolCompatibilityStatus::LABORATORY, 'consolidador_800.enabled', 'Consolidación remota en laboratorio (Etapa E): el destino lo prepara su administrador.']],
            'capabilities' => [
                ['themes.global_selection', 'SUPPORTED', 'DOC', 'README.md', 'Selecciona theme global explícitamente y conserva tema por curso cuando es transportable.'],
                ['plugins.catalog_lock', 'SUPPORTED', 'DOC', 'README.md', 'Resuelve plugins desde catálogo, lock, staging y pins.'],
                ['course.worker.manual_wait', 'SUPPORTED', 'CODE', 'course-worker-states', 'WAITING_MANUAL pertenece al worker y no necesariamente detiene la operación global.'],
                ['runtime.cancel', 'UNKNOWN', 'DOC', 'DETENER.sh', 'El script detiene el runtime completo; no equivale a cancelar un curso.'],
                ['categories.map', 'SUPPORTED', 'CODE', 'scripts/v8-category-map.php', 'Mapa de categorías destino declarado antes de escribir; sin mapa conserva la jerarquía 8.0.0.'],
                ['themes.global_profile', 'SUPPORTED', 'CODE', 'scripts/v8-theme-profile.php', 'Copia SCSS, colores y presets del theme global desde un origen elegido; logos e imágenes no viajan.'],
            ],
        ],
        [
            'tool' => ['key' => 'moodle-consolidador', 'name' => 'Consolidador Moodle', 'description' => 'Consolidación académica Moodle 5.2.1 sobre Linux.'],
            'version' => '8.3.6-linux',
            'source_path' => 'BaseLine/Consolidador/Consolidador-v8.3.6',
            'tree_sha256' => '56dfc0e4d0a6869d557ef53fc88c5f96378950a2eeaa491945e4316bdd5c0bf3',
            'manifest_sha256' => 'ff12f82b27786e481aa58ab1f919e78efab6b5c84034e6cfcbc347d2411364a2',
            'file_count' => 336,
            'mutable_paths' => ['config/phase5-pilot-package.json', 'config/phase6-batch.json'],
            'deployment_exclusions' => [
                'config.yaml',
                'config/assistant.json',
                'config/oauth2.json',
                'config/identity-policy.json',
                'config/theme-policy.json',
                'config/source-integrity-policies.csv',
                'config/phase5-pilot-package.json',
                'config/phase6-batch.json',
                'config/phase6-degradation-resolutions.csv',
                'config/phase6-role-resolutions.csv',
                'config/identity_resolutions.csv',
                'config/fuzzy_identity_resolutions.csv',
                'config/plugin-compatibility-catalog.json',
                'FILES.sha256',
            ],
            'compatibility' => ['moodle.consolidation.v8' => [ToolCompatibilityStatus::LABORATORY, 'consolidador_800.enabled', 'Consolidación remota en laboratorio (Etapa E): el destino lo prepara su administrador.']],
            'capabilities' => [
                ['themes.global_selection', 'SUPPORTED', 'DOC', 'README.md', 'Selecciona theme global explícitamente y conserva tema por curso cuando es transportable.'],
                ['plugins.catalog_lock', 'SUPPORTED', 'DOC', 'README.md', 'Resuelve plugins desde catálogo, lock, staging y pins.'],
                ['course.worker.manual_wait', 'SUPPORTED', 'CODE', 'course-worker-states', 'WAITING_MANUAL pertenece al worker y no necesariamente detiene la operación global.'],
                ['runtime.cancel', 'UNKNOWN', 'DOC', 'DETENER.sh', 'El script detiene el runtime completo; no equivale a cancelar un curso.'],
                ['categories.map', 'SUPPORTED', 'CODE', 'scripts/v8-category-map.php', 'Mapa de categorías destino declarado antes de escribir; sin mapa conserva la jerarquía 8.0.0.'],
                ['themes.global_profile', 'SUPPORTED', 'CODE', 'scripts/v8-theme-profile.php', 'Copia SCSS, colores y presets del theme global desde un origen elegido; logos e imágenes no viajan.'],
            ],
        ],
        [
            'tool' => ['key' => 'moodle-consolidador', 'name' => 'Consolidador Moodle', 'description' => 'Consolidación académica Moodle 5.2.1 sobre Linux.'],
            'version' => '8.3.7-linux',
            'source_path' => 'BaseLine/Consolidador/Consolidador-v8.3.7',
            'tree_sha256' => 'c040a15dc92b273abbfc2181763975b98df9ac091290ab5eb0766735456f2171',
            'manifest_sha256' => '82e4a682e51619b5e6e8788e310b532120d1b29df53ae2d7227c98381e9732ee',
            'file_count' => 339,
            'mutable_paths' => ['config/phase5-pilot-package.json', 'config/phase6-batch.json'],
            'deployment_exclusions' => [
                'config.yaml',
                'config/assistant.json',
                'config/oauth2.json',
                'config/identity-policy.json',
                'config/theme-policy.json',
                'config/source-integrity-policies.csv',
                'config/phase5-pilot-package.json',
                'config/phase6-batch.json',
                'config/phase6-degradation-resolutions.csv',
                'config/phase6-role-resolutions.csv',
                'config/identity_resolutions.csv',
                'config/fuzzy_identity_resolutions.csv',
                'config/plugin-compatibility-catalog.json',
                'FILES.sha256',
            ],
            'compatibility' => ['moodle.consolidation.v8' => [ToolCompatibilityStatus::LABORATORY, 'consolidador_800.enabled', 'Consolidación remota en laboratorio (Etapa E): el destino lo prepara su administrador.']],
            'capabilities' => [
                ['themes.global_selection', 'SUPPORTED', 'DOC', 'README.md', 'Selecciona theme global explícitamente y conserva tema por curso cuando es transportable.'],
                ['plugins.catalog_lock', 'SUPPORTED', 'DOC', 'README.md', 'Resuelve plugins desde catálogo, lock, staging y pins.'],
                ['course.worker.manual_wait', 'SUPPORTED', 'CODE', 'course-worker-states', 'WAITING_MANUAL pertenece al worker y no necesariamente detiene la operación global.'],
                ['runtime.cancel', 'UNKNOWN', 'DOC', 'DETENER.sh', 'El script detiene el runtime completo; no equivale a cancelar un curso.'],
                ['categories.map', 'SUPPORTED', 'CODE', 'scripts/v8-category-map.php', 'Mapa de categorías destino declarado antes de escribir; sin mapa conserva la jerarquía 8.0.0.'],
                ['themes.global_profile', 'SUPPORTED', 'CODE', 'scripts/v8-theme-profile.php', 'Copia SCSS, colores y presets del theme global desde un origen elegido; logos e imágenes no viajan.'],
            ],
        ],
        [
            'tool' => ['key' => 'moodle-consolidador', 'name' => 'Consolidador Moodle', 'description' => 'Consolidación académica Moodle 5.2.1 sobre Linux.'],
            'version' => '8.3.8-linux',
            'source_path' => 'BaseLine/Consolidador/Consolidador-v8.3.8',
            'tree_sha256' => '6f19f033b304c158efd4058854a7e821d561dcfbd2b40832edc72d423ffbef21',
            'manifest_sha256' => '490665b5da33f1c1b6165124ca625226a4634bea0745facf834bf1850f2a32c4',
            'file_count' => 349,
            'mutable_paths' => ['config/phase5-pilot-package.json', 'config/phase6-batch.json'],
            'deployment_exclusions' => [
                'config.yaml',
                'config/assistant.json',
                'config/oauth2.json',
                'config/identity-policy.json',
                'config/theme-policy.json',
                'config/source-integrity-policies.csv',
                'config/phase5-pilot-package.json',
                'config/phase6-batch.json',
                'config/phase6-degradation-resolutions.csv',
                'config/phase6-role-resolutions.csv',
                'config/identity_resolutions.csv',
                'config/fuzzy_identity_resolutions.csv',
                'config/plugin-compatibility-catalog.json',
                'FILES.sha256',
            ],
            'compatibility' => ['moodle.consolidation.v8' => [ToolCompatibilityStatus::LABORATORY, 'consolidador_800.enabled', 'Consolidación remota en laboratorio (Etapa E): el destino lo prepara su administrador.']],
            'capabilities' => [
                ['themes.global_selection', 'SUPPORTED', 'DOC', 'README.md', 'Selecciona theme global explícitamente y conserva tema por curso cuando es transportable.'],
                ['plugins.catalog_lock', 'SUPPORTED', 'DOC', 'README.md', 'Resuelve plugins desde catálogo, lock, staging y pins.'],
                ['course.worker.manual_wait', 'SUPPORTED', 'CODE', 'course-worker-states', 'WAITING_MANUAL pertenece al worker y no necesariamente detiene la operación global.'],
                ['runtime.cancel', 'UNKNOWN', 'DOC', 'DETENER.sh', 'El script detiene el runtime completo; no equivale a cancelar un curso.'],
                ['categories.map', 'SUPPORTED', 'CODE', 'scripts/v8-category-map.php', 'Mapa de categorías destino declarado antes de escribir; sin mapa conserva la jerarquía 8.0.0.'],
                ['themes.global_profile', 'SUPPORTED', 'CODE', 'scripts/v8-theme-profile.php', 'Copia SCSS, colores y presets del theme global desde un origen elegido; logos e imágenes no viajan.'],
            ],
        ],
        [
            'tool' => ['key' => 'moodle-integrador-incremental', 'name' => 'Integrador Incremental Moodle', 'description' => 'Integrador histórico retenido por compatibilidad.'],
            'version' => '1.1.5-linux',
            'source_path' => 'BaseLine/Integrador/Integrador-Incremental-Moodle-v1.1.5-linux',
            'tree_sha256' => '0e1f3c40167a66c272774ccb366438593f492f47e96c80e93e72c5555ae7f6b3',
            'manifest_sha256' => '17b1d119abac93a82fc5e0612cd9d03b15d48f82a10dbf842ad5ae7fd61af4b7',
            'file_count' => 22,
            'mutable_paths' => [],
            'compatibility' => ['moodle.incremental.integration.v1' => [ToolCompatibilityStatus::INCOMPATIBLE, 'integrador_115.enabled', 'Requiere Consolidador 7.3.0 y Recolector 7.4.1; no acepta el flujo 7.4.2 → V8 RC12.']],
            'capabilities' => [
                ['flow.collector_742_to_consolidator_800', 'UNSUPPORTED', 'DOC', 'README.md', 'Las versiones requeridas por el Integrador son anteriores a las distribuciones definitivas.'],
            ],
        ],
    ];

    public function run(): void
    {
        $verifier = app(ToolDistributionVerifier::class);

        DB::transaction(function () use ($verifier): void {
            foreach (self::CATALOG as $entry) {
                $tool = Tool::query()->updateOrCreate(
                    ['key' => $entry['tool']['key']],
                    ['name' => $entry['tool']['name'], 'description' => $entry['tool']['description']],
                );

                /** @var ToolVersion $version */
                $version = $tool->versions()->firstOrNew(['version' => $entry['version']]);
                // A new version starts disabled. Re-seeding keeps the operator's choice for the same tree,
                // and only a different tree under the same version closes it again.
                $enabled = $version->exists && $version->enabled && hash_equals((string) $version->tree_sha256, $entry['tree_sha256']);
                $version->forceFill(['archive_name' => null, 'archive_sha256' => null, 'tree_sha256' => $entry['tree_sha256'], 'enabled' => $enabled])->save();

                $distribution = ToolDistribution::query()->updateOrCreate(
                    ['key' => $tool->key.'-'.$version->version.'-tree'],
                    [
                        'tool_version_id' => $version->getKey(),
                        'kind' => 'TREE',
                        'source_path' => $entry['source_path'],
                        'manifest_name' => 'FILES.sha256',
                        'manifest_sha256' => $entry['manifest_sha256'],
                        'distribution_sha256' => $entry['tree_sha256'],
                        'file_count' => $entry['file_count'],
                        'verification_state' => 'UNVERIFIED',
                        'verified_at' => null,
                        'mutable_paths' => $entry['mutable_paths'],
                        'deployment_exclusions' => $entry['deployment_exclusions'] ?? [],
                        'evidence' => null,
                    ],
                );

                try {
                    $verified = $verifier->verify($distribution);
                } catch (\Throwable $exception) {
                    throw new RuntimeException("No se registró {$tool->key} {$version->version}: la distribución falló la verificación.", previous: $exception);
                }

                $distribution->forceFill([
                    'verification_state' => 'VERIFIED',
                    'verified_at' => $verified->verifiedAt,
                    'evidence' => $verified->evidence(),
                ])->save();

                foreach ($entry['capabilities'] as [$key, $support, $level, $path, $details]) {
                    ToolCapability::query()->updateOrCreate(
                        ['tool_version_id' => $version->getKey(), 'key' => $key],
                        ['support_state' => $support, 'evidence_level' => $level, 'source_path' => $path, 'details' => $details],
                    );
                }

                foreach ($entry['compatibility'] as $workflow => [$status, $featureFlag, $reason]) {
                    ToolCompatibility::query()->updateOrCreate(
                        ['tool_version_id' => $version->getKey(), 'workflow_key' => $workflow],
                        ['status' => $status, 'feature_flag' => $featureFlag, 'reason' => $reason, 'requirements' => ['distribution_sha256' => $entry['tree_sha256']]],
                    );
                }
            }
        });
    }
}
