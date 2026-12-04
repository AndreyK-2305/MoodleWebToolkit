# Consolidador 8.3.5-linux

8.3.5 añade un cierre de medición con contenido incompleto **desactivado por defecto**. Requiere una política explícita `exports/phase6/benchmark-policy.json` ligada al hash de configuración, manifiesto, destino, URL y ejecución autorizados. Permite conservar las incidencias académicas y llegar hasta la copia del sitio parcial para medir su almacenamiento. Los checkpoints académicos auténticos no se falsifican ni se modifican: las excepciones usan comprobantes separados y los informes indican `academic_integrity_certified=false`.

El modo reutiliza checkpoints sellados y los fallos ya intentados desde el límite temporal autorizado; sólo vuelve a procesar los pendientes. Cada fallo posterior queda documentado. La verificación del ZIP, los hashes de la copia y la restauración del modo de mantenimiento siguen siendo obligatorios. El manifiesto y la guía de restauración de la copia advierten del contenido incompleto. El tamaño medido corresponde al contenido realmente presente, y no acredita el espacio necesario para una consolidación académica íntegra.

Sin esa política, el flujo y los bloqueos de aceptación académica de 8.3.4 permanecen activos. También se escribe el estado final de los workers después de su salida, incluso si el planificador se detuvo con cursos pendientes.

8.3.4 conserva la corrección CLI de intentos legacy y amplía su prueba de transporte para actividades homónimas o referencias antiguas ausentes del MBZ. Las referencias de preguntas aleatorias modernas se prueban contra sus slots, conservando el XML completo del cuestionario y los controles anteriores para contratos sin esa evidencia. El inventario efectivo de entregas usa la misma selección de último intento por usuario o grupo que el restore de Moodle, sin eliminar filas históricas del respaldo.

Un stamp técnico random repetido entre categorías solo puede normalizarse si sus referencias activas tienen una prueba completa de slots modernos; las referencias directas y los contratos antiguos sin esa prueba continúan bloqueados. La evidencia registra las categorías y el hash del stamp. Las preguntas académicas, los cuestionarios y sus intentos se conservan.

Los archivos físicos ausentes, incluidos aliases locales sin contenido ni un destino resoluble, se omiten con advertencias auditables. Los aliases disponibles y sus cadenas se conservan. Los grupos ausentes que aún tienen entregas se recuperan como grupos provisionales sin integrantes; su nombre, origen y entregas requieren revisión manual. La restauración verifica sus registros y los adjuntos disponibles antes del checkpoint y conserva un comprobante sellado.

Los aliases locales válidos se verifican contra el contenido real de su destino, sin exigir que su marcador vacío tenga un archivo físico propio. Los cursos con cero actividades en el inventario y en el respaldo no requieren un directorio `activities`. Las referencias SCORM con instancia cero y sin datos transportados sólo pueden omitirse mediante una autorización específica ligada al SHA-256 del respaldo; se conservan las demás actividades y se informa la omisión.

El filtro de bancos grandes omite únicamente el formato entre entradas retiradas, para impedir que los espacios se acumulen en un nodo de texto que exceda los límites del lector XML. Conserva la huella de todas las preguntas académicas y el XML de los cuestionarios. En cursos aplicados por motores anteriores, la recuperación de un grupo ausente y su borrador inicial vacío usa las API de Moodle y un comprobante adicional, sin modificar el checkpoint original ni repetir la restauración. Si hay contenido, adjuntos o intentos distintos del borrador inicial, esa reparación acotada se bloquea.

La versión también protege las bibliotecas HVP compartidas durante restauraciones concurrentes. Conserva la memoria configurable y las decisiones auditadas de cuentas de 8.3.3, además de la corrección del contexto de Docker de 8.3.2. No modifica las distribuciones publicadas anteriores. La aceptación institucional completa se registra fuera de este árbol inmutable, al terminar el ensayo.

Esta distribucion conserva las optimizaciones de almacenamiento de 8.3.0 y agrega validacion de compatibilidad y lectura de metadatos grandes con memoria acotada. La aceptacion de la restauracion institucional completa se registra en el informe externo del ensayo.

- Completion Progress queda como extension activa. El codigo de Progress Bar se conserva fuera del Moodle activo y sus XML originales se archivan en moodledata para revision manual. Las reglas antiguas no se convierten automaticamente.
- Los requisitos de modulos y formatos se limitan a los cursos efectivamente exportados solo cuando sus inventarios completos pasan SHA-256 y coherencia interna.
- Los plugins nuevos tienen commits y arboles fijados, con evidencia de instalacion, upgrade y carga de API en un Moodle 5.2.1 aislado. La evidencia especifica sus limites.
- questions.xml grande usa XMLReader y un indice SQLite temporal. Conserva las mismas comprobaciones de referencias activas, semantica y cardinalidad del normalizador anterior. Verifica el contenido no random antes de publicar la extraccion.
- files.xml se recorre por registros en el preflight, las proyecciones, la verificacion de payloads y la materializacion de aliases. Los XML de ZIP se extraen mediante streams.
- Los identificadores masivos se conservan en JSONL con SHA-256 dentro de moodledata; se revalidan al reanudar y cerrar.
- FILES.sha256 usa rutas canonicas con ./, compatibles con la distincion existente entre motor y configuracion generada del agente.

Los MBZ sellados y los objetos de S3 permanecen intactos. Las transformaciones corresponden exclusivamente a extracciones de trabajo verificadas.

## Documentacion de la base

# Consolidador 8.0.0-linux-rc6

**Distribución técnica candidata para revalidación E2E limpia.** V8 parte de RC24 y
mantiene íntegros sus contratos. RC6 consolida las correcciones validadas durante
el benchmark E2E completo ejecutado sobre RC5 parcheada; consulte [CAMBIOS-8.0.0-RC1.md](CAMBIOS-8.0.0-RC1.md),
[CAMBIOS-8.0.0-RC2.md](CAMBIOS-8.0.0-RC2.md),
[CAMBIOS-8.0.0-RC4.md](CAMBIOS-8.0.0-RC4.md),
[CAMBIOS-8.0.0-RC5.md](CAMBIOS-8.0.0-RC5.md),
[CAMBIOS-8.0.0-RC6.md](CAMBIOS-8.0.0-RC6.md),
[PRUEBA-V8-RC5.md](PRUEBA-V8-RC5.md),
[AUDITORIA-8.0.0-RC5.md](AUDITORIA-8.0.0-RC5.md),
[CAMBIOS-8.0.0.md](CAMBIOS-8.0.0.md) y [PLAN-V8.0.0.md](PLAN-V8.0.0.md).

# Consolidador Moodle UFPS — Linux

Versión `8.0.0-linux-rc6`, consolidada sobre RC5 con las correcciones validadas
durante una ejecución E2E completa, para consolidar entre 2 y 32 paquetes de
origen sellados en un Moodle 5.2.1 nuevo sobre Linux/Ubuntu. La línea V8 sigue
siendo candidata técnica hasta reproducir ese resultado desde el paquete RC6 limpio.

Esta distribución contiene únicamente la herramienta de consolidación. No
contiene utilidades ni documentación para producir los paquetes de origen.

Conserva el contrato de entrada del Recolector 7.4.1 y todos los controles
acumulados hasta RC24. Las secciones históricas siguientes describen la base
heredada; no cambian el origen declarado de esta distribución.

## Revisión opcional de candidatos de identidad

Después de la conciliación determinística, V8 compara únicamente identidades
canónicas distintas. Una cuenta ya reunida en el mismo `canonical_id` no vuelve
a aparecer en `exports/identity_candidates.csv`.

- `S` omite la revisión fuzzy y permite continuar; no bloquea ni cambia
  canonicales.
- `P` crea `exports/identity_candidate_review.csv`. Complete cada fila con
  `MERGE`, `KEEP_SEPARATE` o `IGNORE` y los campos de auditoría; después use
  `I` en el asistente o ejecute `./APLICAR-REVISION-IDENTIDADES.sh`. La
  importación ocurre dentro de `assistant-runtime`; Ubuntu no necesita
  PowerShell instalado en el host.
- Un `MERGE` se guarda en `config/fuzzy_identity_resolutions.csv`. Fase 3 lo
  consume oficialmente y regenera canonicales, `source_user_map`, roles,
  aliases/auditorías; los hashes obligan a regenerar también el plan de Fase 4.
- Dos `google_sub` distintos nunca se fusionan automáticamente. El operador
  selecciona `oauth_policy=canonical_account` o `none`; los identificadores
  alternos permanecen como evidencia y no se convierten en vínculos ficticios.

El matching usa bloques deterministas y actualmente es monohilo. Para la misma
entrada y `identity_match_algorithm_version=v8-blocked-2` produce el mismo CSV.

## Themes en V8

El código de un theme es un plugin y se resuelve con el mismo catálogo, lock,
staging y pins. El perfil contiene su configuración; no reemplaza el plugin.
El theme global se elige explícitamente entre el inventario real del destino
(themes core/instalados y themes externos validados). `boost` no cuenta como
seleccionado solo por ser el valor predeterminado.

En modo interactivo el asistente muestra los themes disponibles. En modo no
interactivo defina en `config/theme-policy.json`:

```json
{
  "global_theme_selection": "boost",
  "selection_source": "config"
}
```

La selección debe coincidir con la configuración administrada y queda sellada
contra el inventario del destino, `plugin-lock`, catálogo y política. Durante
la preparación se aplica de forma auditada mediante `GESTIONAR-CONFIG.sh` y se
verifican en el Moodle efectivo tanto `theme` como `allowcoursethemes`; guardar
la selección en el plan no se considera suficiente. Los
themes explícitos de curso se preservan o reaplican después del restore. Un
theme no transportable registra `NOT_TRANSPORTABLE`, aplica
`FALLBACK_TO_GLOBAL` y emite `WARNING_COURSE_THEME_NOT_APPLIED` sin perder ni
bloquear el curso. Themes de usuario y categoría se inventarían únicamente.

Para conservar toda la metadata visual se recomienda Recolector 7.4.2 o
posterior con capability `theme_inventory=1.0`. En ese contrato, el inventario
global y cada inventario de curso deben coincidir; una contradicción bloquea
como `SOURCE_THEME_INVENTORY_MISMATCH`.

Los paquetes válidos de Recolector 7.4.1 siguen siendo importables. Se marcan
`legacy_not_available` y requieren la decisión previa de recolectar otra vez,
continuar con aceptación explícita o abortar. Al continuar no se inventan
asignaciones ni perfiles y se emite
`WARNING_LEGACY_THEME_METADATA_UNAVAILABLE`. `theme_inventory_complete` sigue
siendo falso; readiness acepta únicamente la combinación legacy expresamente
aprobada. Los ámbitos opcionales `not_supported` no bloquean.

## Mejoras y correcciones de 7.3.0

- Empaqueta `scripts/` con permiso de recorrido `0755` y sus archivos de
  lectura con `0644`; el lanzador normaliza esos permisos al preparar o
  reanudar para que `www-data` pueda leer `/opt/consolidator`.
- Recupera automáticamente la propiedad de `exports/phase5` y
  `exports/phase6` después de una interrupción, sin borrar planes ni
  checkpoints aprobados.
- Devuelve al anfitrión la propiedad de `apply_preflight.json` antes de leerlo
  y concede nuevamente escritura al contenedor solo al aplicar el lote.
- Acepta la reasignación técnica de archivos cuyo origen declara
  `source_user_id=0`, pero conserva la comparación estricta de entregas y
  archivos realmente asociados a usuarios.
- Conserva el runtime completo de fase 6: matrículas, roles efectivos, rol
  seguro `personalizado`, normalización de la extracción y comparación
  académica del lote.
- Verifica explícitamente que `www-data` pueda abrir `target-plugins.php` antes
  de inventariar los plugins del destino.

## Mejoras de rendimiento de 7.3.0

- Restaura cursos con un pool dinámico de procesos PHP. `--workers=auto` usa
  `min(CPU lógicas disponibles, 4)`; `--workers=1..4` fija la concurrencia.
- Ordena los cursos por peso estimado y asigna el siguiente pendiente al worker
  que quede libre. El orden no reduce el trabajo total, pero evita una cola
  residual dominada por un curso grande.
- Cada `.mbz` se extrae una sola vez, directamente en el directorio temporal
  que consume `restore_controller`.
- Normaliza `users.xml` y `roles.xml` dentro de esa extracción. Ya no crea una
  copia `raw`, un segundo árbol extraído ni un `.mbz` normalizado intermedio.
- Confía en el SHA-256 sellado por el Recolector y aceptado por el contrato de
  importación. En fase 6 comprueba referencia y tamaño, sin volver a recorrer
  hasta ocho veces cada archivo grande.
- Genera un trabajo liviano por curso con solo el plan, los usuarios, roles,
  matrículas y convergencias necesarios. Cada worker evita recargar los planes
  e inventarios de todos los demás cursos.
- La verificación exhaustiva de contenido se realiza inmediatamente después de
  restaurar cada curso y queda en un checkpoint atómico. La verificación final
  reutiliza esa evidencia y no reconstruye por segunda vez todo el inventario.
- Elimina la consulta N+1 usada para obtener el nombre de cada actividad; ahora
  consulta en lote por tipo de módulo.
- Monta `scripts/` una sola vez en `/opt/consolidator:ro`; las etapas ya no
  ejecutan `docker compose cp` para cada script PHP.
- Reduce cambios recursivos de propietario durante la fase paralela y escribe
  JSON/CSV críticos mediante archivo temporal y renombrado atómico.
- La copia integral final usa `pigz` y streaming para la base de datos, código
  y `moodledata`; no conserva un SQL plano temporal y reutiliza los hashes ya
  calculados para construir `checksums.sha256`.
- El retraso automático entre etapas es `0` por defecto. Puede restaurarse con
  `CONSOLIDATION_AUTO_DELAY_SECONDS` cuando se requiera una pausa operativa.

## Reanudación de la fase paralela

Cada curso terminado conserva un checkpoint independiente. Si el asistente o
uno de sus workers se detiene de forma forzada, repita el mismo comando:

```bash
./INICIAR-SEGUNDO-PLANO.sh
```

El preflight valida los checkpoints, elimina de forma segura el directorio de
restauración temporal registrado por un curso interrumpido y, si quedó un curso
contenedor incompleto, lo retira antes de reintentarlo. No es necesario borrar
artefactos manualmente. Los cursos con checkpoint válido se reutilizan.

## Cambios heredados de 7.2.1-rc6

- Corrige la planificación masiva de fase 6: interpreta `siteadmin_required`
  mediante una utilidad propia y validada, sin llamar a la función inexistente
  `p5_bool()`. El plan conserva los administradores aprobados y rechaza valores
  booleanos ambiguos en lugar de degradarlos silenciosamente.
- Trata únicamente `assignfeedback_editpdf/combined`, `pages` y `partial`
  como derivados regenerables al comparar Moodle 4.5 con 5.x. Los conteos y
  las relaciones aplican el mismo filtro; `stamps`, `submission_files` y las
  demás áreas continúan verificándose estrictamente, tanto en el piloto como
  en el lote masivo.
- Conserva y reanuda un curso piloto ya restaurado pero aún sin marcador si la
  finalización se interrumpió por esta diferencia de compatibilidad; no crea
  una copia adicional del curso.
- Fusiona automáticamente cuentas entre instancias por el correo normalizado
  cuando el Recolector confirma el vínculo del mismo emisor OAuth. La llave es
  `emisor + correo`; un correo nunca se inventa ni se guarda como `google_sub`.
- Conserva `siteadmin` como privilegio de sitio, sin generar una revisión
  imposible de aprobar en `identity_resolutions.csv`, y nunca retira
  administradores que ya existan en el destino.
- Normaliza estudiantes como `student`, docentes como `editingteacher`,
  administradores como `manager` y cualquier rol no estándar como
  `personalizado`, con un perfil seguro de solo lectura en cursos.
- Propaga las decisiones de identidad y roles a los planes, restauraciones y
  verificaciones posteriores, incluida la convergencia de matrículas de cuentas
  fusionadas por correo OAuth.
- Conserva el nombre de los cursos cuando es único. Si dos cursos comparten el
  mismo nombre, usa `[Instancia de origen] Nombre original` y audita el nombre
  objetivo en `exports/phase6/course_plan.csv`.
- Administra temporalmente los permisos de `exports/phase3` a `exports/phase6`
  entre el contenedor Moodle (`www-data`) y el operador, evitando los fallos de
  escritura y lectura observados desde las fases intermedias en adelante.
- Corrige la preparación de `exports/oauth2`: el comando enviado a `sh -lc`
  viaja como un único argumento y ya no se divide después de `&&`.
- Corrige los permisos de la fase 2: Moodle genera su inventario como
  `www-data` y, antes de crear los informes de compatibilidad, la herramienta
  devuelve `exports/phase2` al UID/GID del operador.
- Fija el proyecto Compose `moodle-consolidation-production` en todas las rutas
  Bash y PowerShell. Una variable `COMPOSE_PROJECT_NAME` heredada de otro
  despliegue ya no puede mezclar el destino con una instancia de origen.
- Solicita por separado el correo remitente autorizado por el proveedor SMTP;
  ya no se deduce del correo del administrador ni requiere editar `.env`.
- Al finalizar `CONFIGURAR.sh`, permite ejecutar inmediatamente Preparar destino
  o muestra `./PREPARAR-DESTINO.sh` como siguiente comando.
- El gestor comprueba directamente la misma referencia de imagen que construye
  Compose, aunque todavía no exista un contenedor asociado.
- Exige `identidades.json` 1.2 del Recolector y rechaza el campo obsoleto
  `google_sub_candidate`.
- Distingue un `google_sub` comprobado de un correo almacenado realmente por
  Moodle en `auth_oauth2_linked_login.username`.
- Usa el correo OAuth confirmado como llave secundaria para cualquier dominio;
  los dominios institucionales siguen declarados para trazabilidad de política.
- Incorpora una etapa obligatoria para configurar manualmente Google OAuth2 en
  el panel administrativo del Moodle destino.
- Valida el proveedor, obtiene su `issuerid` y crea los vínculos nativos usando
  exactamente el identificador externo comprobado: `sub` o correo OAuth.
- Bloquea las fases posteriores si existen identificadores OAuth duplicados,
  enlaces a otro usuario, mapeos incompatibles o vínculos no verificados.
- La importación confía en el contrato del paquete sellado. Conserva las
  defensas de ZIP, rutas, manifiesto y estructura, pero no recalcula todos los
  SHA-256 internos ni vuelve a auditar cada `.mbz` recibido.
- Elimina los topes artificiales de bytes por curso, entrada ZIP y paquete.
  Siguen aplicando la capacidad real de disco, filesystem, Docker y Moodle.
- Puede continuar automáticamente en segundo plano después de cada etapa
  aprobada, con un retraso configurable.
- Puede enviar correos al completar una etapa, al fallar o cuando se requiere
  intervención manual. Un fallo SMTP se registra, pero no altera el resultado
  de la consolidación.
- Registra el bloqueo de paquetes antes de la primera escritura en el destino.
- La publicación exige OAuth2 verificado y la copia integral de fase 8 sellada.
- Incorpora `GESTIONAR-CONFIG.sh` como utilidad autónoma, distribuida e
  integrada con el mismo despliegue, pero fuera de las 16 etapas de migración.
- Los ajustes posteriores de `config.php` se declaran en JSON, se compilan de
  forma determinista, se versionan y se montan desde el host en solo lectura.
- La aplicación reinicia únicamente Moodle y cron, comprueba el healthcheck,
  purga cachés y revierte automáticamente a la versión anterior si falla.
- `config.php` y su copia de ajustes quedan `root:www-data` con modo `0640`; el
  proceso web puede leerlas, pero no modificarlas.

## Requisitos

- Linux/Ubuntu de 64 bits.
- Docker Engine operativo.
- Docker Compose v2 (`docker compose`).
- `flock` de `util-linux` para impedir ejecuciones simultáneas.
- Usuario autorizado para utilizar Docker.
- Espacio suficiente para los ZIP, Moodle, MariaDB, temporales de una extracción
  por worker y la copia integral final. La fase 6 ya no duplica cada `.mbz`.
- Salida a Internet durante la construcción inicial de las imágenes.
- Dominio final y acceso administrativo al proyecto Google Cloud que proveerá
  el inicio de sesión institucional.
- SMTP accesible desde el servidor, solo si se activarán notificaciones.
- Un directorio persistente y protegido en el host para
  `MOODLE_MANAGED_CONFIG_DIR`; no debe ubicarse dentro de un volumen Docker.

La advertencia de menos de 20 GiB en el preflight es informativa. No representa
un límite de la herramienta. Dimensione el servidor para el volumen completo,
incluidas copias temporales y crecimiento de la base de datos.

## Estructura

```text
copias/                      Paquetes ZIP sellados de entrada
config/                      Políticas y resoluciones manuales auditables
config-manager/              Motor y plantilla del gestor de config.php
docker/                      Moodle destino y runtime del asistente
scripts/                     Motor de las 16 etapas
exports/                     Resultados, checkpoints y copia integral
reports/                     Estado, logs e instrucciones de intervención
moodle-consolidation.sh      Comando principal
GESTIONAR-CONFIG.sh          Utilidad autónoma de mantenimiento posterior
```

## Preparación

Desde la raíz del paquete:

```bash
chmod +x ./*.sh
./moodle-consolidation.sh verificar
./CONFIGURAR.sh
```

`CONFIGURAR.sh` crea `.env` con permisos `600`, solicita la URL pública,
genera las claves de base de datos y ofrece configurar las notificaciones por
correo, incluido el remitente autorizado por el proveedor SMTP. También solicita
la ruta persistente de la configuración administrada. El archivo no se
sobrescribe si ya existe. Al finalizar pregunta si debe ejecutar de inmediato
Preparar destino; si se responde que no, continúe después con:

```bash
./PREPARAR-DESTINO.sh
```

`PREPARAR-DESTINO.sh` construye las imágenes e inicializa automáticamente la
primera versión declarativa antes de arrancar Moodle. Si `target_code` se
elimina y después se prepara o inicia nuevamente el destino, `config.php` se
regenera desde `.env` y vuelve a incluir la última versión conservada en el
host.

Cuando la URL es HTTPS, Moodle escucha localmente en `127.0.0.1:8090` y espera
un proxy TLS institucional. Ese loopback no se usa como URL pública.

## Paquetes de entrada

Coloque todos los ZIP de una misma ejecución en `copias/`. Cada paquete debe:

- ser legible y declarar `package_status=sealed`;
- acompañarse del archivo `nombre.zip.sha256` generado por el Recolector 7.4.1, con el digest SHA-256 y el nombre exacto del ZIP;
- conservar el contrato `moodle-consolidation-source` versión `1.0`;
- tener un `source_id` válido, único y diferente del destino;
- incluir manifiesto, lista de hashes, identidades, inventario, plugins y los
  tres artefactos declarados por curso;
- usar `identity_scope=all` en modo producción.

La etapa 1 vuelve a importar desde `copias/` a un directorio nuevo. En el modo
normal (`config/assistant.json`, `package_policy.strict_integrity=false`), toma
el hash exterior del `.zip.sha256` sin recalcular el ZIP completo. Comprueba el
productor, `source_id`, manifiesto, rutas, correspondencia con
`checksums.sha256`, hashes de los metadatos extraídos y sus relaciones internas.
No recalcula el hash de cada `.mbz`. La extracción muestra las etapas y el archivo
actual, con avances periódicos para archivos grandes.

Para volver a calcular el SHA-256 completo de cada ZIP antes de importarlo,
establezca `"strict_integrity": true` en `package_policy`. El modo normal
presupone que los ZIP y sus sellos provienen de una entrega confiable del
Recolector. El sello es un hash, no una firma: ninguno de los modos autentica a
quien produjo un par ZIP/sello reemplazado de forma coordinada.

No existe un máximo artificial de bytes por curso o por paquete. Permanece un
máximo configurable de cantidad de entradas ZIP (`100000`) como defensa de
estructura; no limita el tamaño de los anexos.

Después de la primera intención de escritura, no añada, quite ni reemplace ZIP.
La herramienta lo impedirá mediante `reports/destination-write.lock.json`.

## Ejecución interactiva

```bash
./INICIAR-CONSOLIDACION.sh
./INICIAR-CONSOLIDACION.sh --workers=2
```

En cada etapa están disponibles:

```text
continuar | reintentar | abrir | salir
```

`salir` conserva los checkpoints. El mismo comando reanuda desde la primera
etapa que no esté aprobada.

## Ejecución en segundo plano

```bash
./INICIAR-SEGUNDO-PLANO.sh
./INICIAR-SEGUNDO-PLANO.sh --workers=4
```

Si se omite el parámetro, `--workers=auto` es el valor efectivo. Use un valor
explícito para limitar presión sobre MariaDB, I/O o memoria. El estado agregado
de los workers queda en `reports/fase-6-workers-status.json` y cada proceso
conserva su log bajo `reports/fase-6-workers/`.

El lanzador usa una unidad de usuario de `systemd` cuando está disponible y
recurre a `nohup` en los demás casos. En modo automático:

- una etapa solo habilita la siguiente si su prueba de éxito queda aprobada;
- el retraso se toma de `CONSOLIDATION_AUTO_DELAY_SECONDS` (0 segundos por
  defecto, entre 0 y 3600);
- un fallo aislado de un curso queda `WAITING_MANUAL` y los demás workers
  continúan; solo un fallo sistémico emite `STOP_ASSIGNING`;
- la etapa OAuth2 se detiene con estado `waiting_manual` cuando falta
  configuración;
- después de corregir la causa, vuelva a ejecutar
  `./INICIAR-SEGUNDO-PLANO.sh`; los checkpoints aprobados se reutilizan.

Supervisión:

```bash
./ESTADO.sh
./moodle-consolidation.sh logs
./DETENER.sh
```

`DETENER.sh` intenta detener también el proceso en segundo plano y conserva
volúmenes, ZIP, resultados y checkpoints.

## Notificaciones por correo

`CONFIGURAR.sh` solicita por separado el destinatario, el remitente autorizado
por el proveedor y el servidor SMTP, con TLS/STARTTLS opcional. El remitente no
se toma del correo administrativo del Moodle. Se notifican:

- inicio o reanudación del asistente;
- terminación correcta de cada etapa;
- fallo o conflicto bloqueante;
- necesidad de configuración manual OAuth2;
- cierre completo de la consolidación.

Las credenciales SMTP, si se usan, se codifican en base64 dentro del `.env`
protegido con permisos `600`. Base64 no es cifrado: el archivo debe permanecer
restringido y fuera de respaldos o repositorios no autorizados. Las credenciales
no se incluyen en los reportes ni en la copia integral.

## Gestor autónomo de config.php

La utilidad se entrega en el mismo ZIP para conservar compatibilidad con la
imagen y `compose.yaml`, pero no es una etapa del consolidador. Continúa siendo
utilizable durante toda la vida del Moodle publicado:

```bash
./GESTIONAR-CONFIG.sh ver
./GESTIONAR-CONFIG.sh editar
./GESTIONAR-CONFIG.sh aplicar --motivo "Ajustar sesiones institucionales"
./GESTIONAR-CONFIG.sh historial
./GESTIONAR-CONFIG.sh restaurar 20260805T160000Z-0123456789ab
./GESTIONAR-CONFIG.sh verificar
```

`editar` abre `pending.json` con `$EDITOR`. El documento admite propiedades
`$CFG` con valores y estructuras JSON. Las variables de conexión, rutas,
URL y proxy administradas por `.env` están reservadas y no pueden sobrescribirse
desde este mecanismo.

`aplicar` exige un motivo, crea una versión completa en `history/`, conmuta el
enlace `active` atómicamente y, si el sitio está levantado, reinicia únicamente
`moodle-target` y `moodle-cron`. Si Moodle no recupera salud o no puede purgar
sus cachés, reactiva la versión anterior y envía el correo correspondiente.

El archivo `audit.jsonl` conserva fecha, operador, motivo, nombres de ajustes y
hashes, pero no sus valores. Los correos tampoco incluyen valores. El origen se
monta en `/run/moodle-config` como solo lectura; al iniciar, el contenedor
verifica el manifiesto y copia la versión activa con permisos no escribibles por
`www-data`.

El directorio indicado por `MOODLE_MANAGED_CONFIG_DIR` no depende de
`target_code`, `target_data` ni `db_data`. Debe incluirse en el respaldo seguro
del servidor. La copia integral de fase 8 incorpora únicamente
`managed-config-manifest.json` para identificar su versión y hashes; no incluye
los valores declarados ni secretos.

## Configuración manual de Google OAuth2

La etapa 3 crea instrucciones en
`reports/oauth2-configuracion-manual.txt` y pausa cuando el servicio aún no está
listo. El administrador debe:

1. Registrar en Google Cloud la URI exacta mostrada por la herramienta:
   `https://dominio-final/admin/oauth2callback.php`.
2. Abrir en Moodle `Administración del sitio > Servidor > Servicios OAuth 2`.
3. Crear o editar el servicio Google institucional, introducir `Client ID` y
   `Client secret`, habilitarlo y mostrarlo en la página de acceso.
4. Habilitar el método en `Plugins > Autenticación > Gestionar autenticación`.
5. Reanudar el consolidador.

La herramienta no solicita, lee ni guarda esas credenciales. Si existe más de
un servicio Google, escriba el ID elegido en `config/oauth2.json`; nunca escriba
secretos allí.

Cuando se aplican usuarios, la herramienta utiliza el `issuerid` del destino y
el mismo tipo de identificador comprobado en los orígenes. `google_sub` solo se
usa cuando `google_sub_verified=true`; si Moodle usa un correo, se conserva como
`oauth_email` y nunca se escribe en `google_sub`. La fase 7 de usuarios verifica
cada enlace antes de permitir cursos o matrículas.

`config/identity-policy.json` declara los dominios institucionales autorizados.
La distribución UFPS incluye `ufps.edu.co`. Si la institución cambia de dominio,
actualice ese archivo antes de iniciar la etapa 4 de conciliación.

La comprobación automática no sustituye un intercambio OIDC real con Google.
Antes de publicar un destino institucional, deben iniciar sesión cuentas
representativas de estudiante, docente y gestor para comprobar el intercambio
OIDC real y la política aplicada en Google Cloud.

## Las 16 etapas

1. Importar paquetes y validar su contrato sellado.
2. Comprobar Moodle y compatibilidad de plugins.
3. Configurar y validar manualmente Google OAuth2.
4. Conciliar identidades, roles y matrículas.
5. Simular usuarios canónicos.
6. Aplicar usuarios y linked logins Google.
7. Verificar usuarios y linked logins.
8. Preparar y simular el curso piloto.
9. Restaurar el piloto.
10. Verificar el piloto.
11. Simular el lote consolidado.
12. Crear el manifiesto ligero del lote, validar referencias, permisos,
    políticas y checkpoints, y publicar `BATCH_READY` sin abrir profundamente
    todos los MBZ.
13. Aplicar el lote mediante workers; cada worker prepara, inspecciona,
    restaura y verifica un curso con una única extracción.
14. Verificar la consolidación mediante la evidencia incremental sellada.
15. Consolidar evidencias y cerrar.
16. Generar y sellar la copia integral del sitio.

Las validaciones de planes, transformaciones XML, restauraciones y estado del
destino se conservan porque pertenecen al consolidador. Se elimina la
reauditoría exhaustiva y la duplicación del material de entrada ya sellado.

## Fase 12 ligera y contrato de degradaciones en V8 RC2

Fase 12 crea un manifiesto ligero, valida referencias, sellos disponibles,
políticas, espacio, permisos, workers y checkpoints. Termina con
`BATCH_READY`, `MBZ_DEEP_OPEN_COUNT=0` y `PHASE12_READY`. No ejecuta un
precheck profundo sobre todos los cursos ni genera globalmente los planes de
degradación. La elección foreground/background ocurre en ese punto, antes del
trabajo largo.

Cuando un worker toma un curso, abre su MBZ, prepara el job, clasifica usuarios,
hace el precheck físico, crea o reutiliza el plan sellado de ese curso, ejecuta
el restore nativo de Moodle y verifica el resultado. Cada plan depende del hash
canónico de las resoluciones del curso (`course_resolution_sha256`) y de la
política de su origen. Una resolución local reconstruye únicamente el curso
afectado.

`config/source-integrity-policies.csv` declara `known_degraded`,
`expected_complete` o `unknown`. Un payload físico ausente en
`known_degraded` puede omitirse de forma puntual y auditable. En
`expected_complete` o `unknown`, queda `WAITING_MANUAL` salvo una resolución
exacta en `config/phase6-degradation-resolutions.csv` con curso, `file_id`,
operador, evidencia y motivo.

Una diferencia estructural transformable de foros, asignaciones,
cuestionarios, question bank o IDs produce `STRUCTURAL_OBSERVATION`,
`blocking=false` y `action=delegate_to_moodle_native_restore`. Las random
questions se observan, no se reescribe su XML en el camino activo. Moodle 5.2
realiza la transformación y la verificación posterior decide el resultado. Los
detalles y casos reproducibles están en `CAMBIOS-8.0.0-RC2.md` y
`PRUEBA-V8-RC2.md`.

## Conflictos y plugins

Los conflictos de identidad se resuelven únicamente en:

```text
config/identity_resolutions.csv
```

Cuando el Recolector confirma en dos orígenes el mismo emisor y linked username
OAuth con forma de correo, la fusión es automática aunque el dominio sea
personal. `corrected_google_sub` queda vacío: el correo se reutiliza como llave
OAuth y nunca se convierte en un subject ficticio. Solo las ambigüedades reales
(por ejemplo, dos cuentas iguales dentro de un mismo origen o evidencias
incompatibles) requieren una resolución activa con responsable, fecha,
justificación y referencia de evidencia.

La intervención de plugins empieza **después de validar HTTPS, proxy y OAuth2**
y antes de conciliar identidades. Se guardan las necesidades de los orígenes
y un inventario inicial inmutable. Instale manualmente versiones compatibles
con Moodle 5.2.1 o sustitutos en el Moodle destino; puede usar la instalación
administrada de Moodle o agregar código al volumen persistente y ejecutar el
upgrade CLI. Al reiniciar el contenedor se preserva el código instalado.

El asistente queda en `WAITING_USER_ACTION` con `[R]` para revalidar o `[S]`
para salir y reanudar después. Tras revalidar espera
`/run/moodle-startup-ready`, consulta si existe un upgrade pendiente y, solo
cuando se requiere, ejecuta `admin/cli/upgrade.php` bajo
`/run/moodle-upgrade.lock`. Después comprueba versiones, dependencias,
componentes, árboles SHA-256 y los pins de plugins empaquetados. Presenta los inventarios antes/después y
solo ofrece `[Y]` para aceptar, `[N]` para pausar y `[R]` para actualizar si
la validación técnica pasó. El nombre o la cantidad de plugins nuevos no
constituyen prueba automática de equivalencia; el operador confirma la
compatibilidad funcional. Un plugin usado e instalado pero deshabilitado se
habilita solo después de verificar su pin. Un componente retirado del core,
como `mod_chat`, deja de bloquear cuando el replacement del mismo componente
está pinneado, actualizado y habilitado; queda registrado como
`REMOVED_CORE_COMPONENT_RESOLVED`.

La resolución queda sellada en `exports/phase2/plugin_intervention_resolution.json`.
Si el proceso se pausa, conserva el inventario inicial y evita repetir OAuth.
Una aprobación válida se reutiliza mientras no cambien el código de plugins,
la configuración, las fuentes o el destino. Antes de Fase 3 vuelve a verificar
OAuth y reverse proxy en vivo; antes de aplicar usuarios en Fase 4 también
confirma que permanece el mismo issuer. Para registrar **solo equivalencias
explícitas**, cree `config/plugin_equivalences.csv` con cabecera
`source_requirement,target_components`, por ejemplo:

```csv
source_requirement,target_components
mod_vpl,"mod_vpl2,local_vplrunner"
mod_bigbluebuttonbn,mod_zoom
```

Si se elige `docker/custom-plugins/`, todos los plugins incluidos en la imagen
conservan obligatoriamente sus commits, submódulos recursivos, versiones,
releases y hashes aprobados en `approved-plugins.json`. Los añadidos
manualmente quedan identificados por versión, release y SHA-256 del árbol en
el inventario sellado; una modificación posterior invalida la aprobación.
Además, `target-enable-plugin.php` comprueba en el propio ejecutor el pin
embebido en la imagen y el árbol realmente instalado —incluidos submodules—;
`--pin-verified=1` es solo compatibilidad y no puede omitir esa validación.

Los `shortname` no conflictivos se conservan. Las colisiones se desambiguan con
el identificador del origen. Los nombres completos se conservan cuando son
únicos y, si colisionan, se convierten en `[Instancia] Nombre original`. Ambas
decisiones quedan auditadas en `exports/phase6/course_plan.csv`.

## Cierre y publicación

Después de `CONSOLIDATION_ASSISTANT_OK`:

```bash
./PUBLICAR-SITIO.sh
```

La publicación exige:

- cierre de fase 7 en estado `evidence_consolidated`;
- cero linked logins OAuth2 pendientes;
- copia integral de fase 8 sellada y con SHA-256 correcto;
- nueva validación en vivo del proveedor OAuth2.

Solo entonces se activa el cron normal del Moodle consolidado.

La copia integral queda en:

```text
exports/phase8/paquete-sitio-consolidado.zip
```

Contiene base de datos, código/plugins, `moodledata` y evidencias. Excluye
`config.php`, los valores de configuración administrada y credenciales de
conexión. Incluye el manifiesto no sensible de la versión administrada, pero
sigue conteniendo información institucional sensible y debe protegerse como un
respaldo completo.

## Evidencia de aceptación de 7.3.0

La línea estable fue promovida después de una ejecución integral de laboratorio
con dos paquetes sellados del Recolector:

| Comprobación | Resultado |
|---|---:|
| Fuentes consolidadas | 2 |
| Cursos verificados | 15 |
| Curso piloto | 1 |
| Cursos del lote paralelo | 14 |
| Diferencias académicas y técnicas | 0 |
| Cursos fallidos | 0 |
| Estado de cierre | `evidence_consolidated` |
| Modo de mantenimiento restaurado | Sí |
| Tiempo total observado | 9 min 27 s |
| Copia integral de fase 8 | Generada y sellada |

```text
CONSOLIDATED_SITE_PACKAGE_OK courses=15 batch=14 failed=0 maintenance_restored=1
CONSOLIDATION_ASSISTANT_OK
Cursos verificados: 15 (piloto + 14 del lote). Diferencias: 0.
Estado: evidence_consolidated.
```

SHA-256 de la copia integral producida en esa prueba:

```text
3d4aeb5285e72425f3d057d5a2fd8a98a893f248c8894d67241a92e255c4bb50
```

## Integridad y alcance de la validación

```bash
./moodle-consolidation.sh verificar
```

El comando comprueba `FILES.sha256` y la presencia del motor requerido. Esta
edición fue sometida a comprobaciones estáticas de Bash, PHP, PowerShell, JSON,
YAML, permisos del montaje, referencias de archivos e integridad del ZIP. La
línea 7.3.0 también superó la ejecución integral descrita arriba. Antes de usar
un destino productivo deben validarse en el entorno institucional OAuth2,
SMTP, DNS/TLS, capacidad de almacenamiento y el procedimiento de recuperación.

## Conciliación y revisión desde la plataforma (8.3.3)

`CONSOLIDATION_PHP_MEMORY_LIMIT=2G` configura el límite del proceso CLI que ejecuta `reconcile-identities.php` y, desde 8.3.4, el de `phase6-apply-course.php` en cada worker de restauración. Puede cambiarse a `4G`, `2048M` o un número positivo de bytes en `.env`, según la memoria disponible y el número de workers concurrentes. El asistente transmite la variable y ejecuta `php -d memory_limit=...`; no depende del límite del contenedor del asistente ni modifica por este mecanismo el límite PHP de las peticiones web. Los valores ilimitados, nulos y argumentos adicionales se rechazan. La conciliación registra el límite efectivo en `summary.json`; cada worker lo registra en su salida técnica. No se desactiva la protección de memoria de PHP.

La plataforma presenta cuentas pendientes y bloqueos en páginas, con aprobación y auditoría. Conservar todas mantiene las cuentas de la revisión sin añadir fusiones ni exclusiones. Un correo inválido sólo puede recibir un correo único `pending-…@example.invalid` tras aprobación explícita y si corresponde a una cuenta no fusionada, sin identidad OAuth operativa. Se conserva el correo original y queda pendiente su revisión; nunca se fabrica un identificador de Google.

Los nombres o apellidos vacíos pueden recibir, con aprobación separada, las etiquetas «Nombre pendiente» y «Apellido pendiente». Esta decisión no sustituye nombres reales, no modifica llaves OAuth y se vincula al valor original y a una cuenta canónica de un único origen. Los datos originales permanecen intactos. Las auditorías `target_email_decision_audit.csv` y `target_profile_decision_audit.csv` quedan ligadas por SHA-256 al contrato de la fase 3 y se verifican en la fase 4.

El agente 1.24.0 incluye el mismo conciliador sellado como operación compatible para ejecuciones 8.3.2 que estén detenidas antes de escribir usuarios. Revalida los inventarios, genera resultados aislados y los publica sólo si conserva los recuentos de cuentas e identidades y no quedan bloqueos. Conserva los resultados anteriores y publica `summary.json` al final. No modifica el motor 8.3.2 publicado, los inventarios originales ni objetos de S3. Esta compatibilidad queda identificada en la operación y el resumen; no convierte una prueba interrumpida en una medición limpia.

Las revisiones grandes de posibles coincidencias se consultan en páginas de 20 grupos. «Conservar todas sin unir y continuar» requiere un motivo, aprobación explícita de todas las páginas y la huella vigente del CSV. La decisión global escribe `IGNORE` para todos los grupos; no añade fusiones. El validador nativo comprueba el CSV antes de continuar y el agente conserva las correcciones técnicas aprobadas anteriormente. La edición individual de fusiones sigue disponible para revisiones completas de hasta 200 grupos. La revisión paginada grande permite consultar y conservar todas; no ofrece todavía edición individual de fusiones por página.

El catálogo predeterminado conserva los 33 componentes observados en la prueba real, incluidos los 17 validados en noviembre de 2026. Los commits y árboles están fijados; el bloque antiguo `block_progress` continúa fuera del código activo, con su evidencia conservada para revisión, y `block_completion_progress` es el componente instalado.

### Dependencias de restauración y recuperación del piloto

Las fases 5 y 6 registran la carga de las dependencias oficiales de backup cuando un hook de restauración solicita `backup_nested_element`. Esto admite el elemento auxiliar del tema Degrade sin modificar su código ni sustituir el plugin. Si falla la limpieza del piloto, el estado conserva el inventario anterior al intento y vincula el curso residual a la recuperación nativa; el mensaje distingue una limpieza completa de una pendiente.

El agente 1.25.0 mantiene una compatibilidad explícita para el árbol inmutable 8.3.2. Instala el mismo bootstrap en la configuración CLI del contenedor exacto del perfil, conservando cualquier `auto_prepend_file` ajeno. Antes de corregir la referencia al inventario del piloto exige el diagnóstico exacto, el hash vigente del plan, el ID y la categoría esperados, los tiempos del intento y ausencia de actividades, matrículas y calificaciones de personas. Archiva el estado original y un recibo. El ayudante no borra cursos: el asistente original revalida y realiza su recuperación mediante las API de Moodle. Ante otra causa o datos modificados no realiza esta corrección. No cambia los archivos sellados, las cuentas verificadas ni S3.

### Códigos coincidentes y varias instancias de matrícula

Cuando dos cursos generan el mismo código operativo tras normalizar espacios y mayúsculas, el plan asigna a ambos un código estable con su alias y el ID del curso en el origen. Por ejemplo, `SIS-calculo-integral-308` y `SIS-calculo-integral-318`. El CSV registra `collision_source_id` y conserva los nombres originales. El resultado no depende del orden de los cursos. Si ese código explícito también está ocupado por otro curso, requiere revisión manual; nunca se sobrescribe un curso existente.

Varias instancias del mismo método de matrícula son válidas. El plan y la verificación conservan la multiplicidad de cada usuario, método y estado. Sólo una convergencia de identidades previamente aprobada puede reducir filas entre cuentas distintas y exige matrículas equivalentes, incluida su multiplicidad. No se eliminan inscripciones por compartir el método `self`.

El agente 1.26.0 permite actualizar desde el árbol 8.3.2 declarado en `UPGRADE.json` cuando la ejecución está pausada en `11-plan-lote` y aún no existe manifiesto ni escrituras del lote. La interfaz transfiere la distribución completa y verifica su árbol; la operación remota obtiene el mismo bloqueo del asistente, archiva los archivos anteriores y cambia el manifiesto al final. Conserva `.env`, configuración, plugins instalados, exports y Moodle. Un diario permite recuperar el motor anterior tras una interrupción. El binding original no cambia: la plataforma registra por separado la versión nueva verificada antes de permitir continuar.


### Archivos físicos ausentes: advertir y continuar (8.3.4)

Si `files.xml` referencia un payload ausente del MBZ, la fase 6 conserva su identificación y hash como advertencia y omite únicamente esa referencia en el XML derivado que consume la restauración. El MBZ y los inventarios originales no cambian. Se aplica también cuando la integridad del origen figura como `unknown`: no se afirma que el origen ya se conocía corrupto. Las autorizaciones específicas previas se conservan con su motivo.

Los archivos presentes se mantienen. Los metadatos inválidos, archivos ilegibles y otros defectos que impiden una restauración verificable siguen produciendo errores. Los planes ya aplicados por el analizador 2.3 conservan sus hashes; los cursos pendientes se analizan con la versión 2.4. La plataforma presenta las referencias ausentes y distingue una omisión aplicada de una pendiente. Las advertencias quedan en la evidencia del curso y del cierre, sin convertirse por sí solas en una intervención bloqueante.


### Bibliotecas HVP compartidas

Las bibliotecas `mod_hvp/libraries` se escriben en el contexto de sistema y son compartidas por distintos cursos. La ejecución PHP de una restauración que contiene `hvp` obtiene un bloqueo de Moodle común a esas restauraciones, con espera máxima de una hora. La preparación de los respaldos puede continuar en paralelo y los cursos sin `hvp` no toman ese bloqueo. Se mantiene hasta terminar la verificación o la recuperación del curso y se libera en ambas salidas. El checkpoint registra los segundos de espera, que deben distinguirse del trabajo de restauración al analizar tiempos. Los errores conservan su código y detalle técnico acotado en el diagnóstico.
# Compatibilidad de checkpoints al actualizar desde 8.3.3

El precheck por curso conserva el plan 2.3 que ya tenga un checkpoint aplicado válido: verifica su huella, manifiesto, respaldo y dependencias sin reescribirlo con el analizador 2.4. Sólo se recalculan los planes pendientes. Las advertencias de un curso reutilizado se siguen notificando.

Un curso pendiente que quedó restaurado sin checkpoint bajo una política anterior se recupera mediante la limpieza nativa de su residual identificado y una nueva restauración desde el mismo MBZ. Los cursos con checkpoint aplicado no se restauran otra vez. El estado de cada nuevo intento registra la versión de la política de normalización.

