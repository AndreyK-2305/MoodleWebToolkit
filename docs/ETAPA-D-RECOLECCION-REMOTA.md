# Etapa D — Recolección remota como Ejecución

Base: `main` en `3c7d40c`. Continúa la [Etapa C](ETAPA-C-RECOLECTOR-EC2.md): la exportación,
la publicación en S3 y el `SourcePackage` ya funcionaban como servicios sueltos. Esta etapa
los conecta con el flujo normal de un proyecto COLLECT: wizard, preflight, confirmación,
Ejecución con pasos, progreso y eventos, y revisión.

## Cortes

| Corte | Alcance                                                                                              | Estado          |
| ----- | ---------------------------------------------------------------------------------------------------- | --------------- |
| D1    | Modo `REMOTE` de COLLECT: configuración, preflight, Ejecución hasta `REVIEW`, cancelación e interfaz | Fusionado (#22) |
| D2    | Confirmación final (`REVIEW` → `COMPLETED`) de un paquete remoto y nuevo intento desde la Ejecución  | Fusionado (#23) |
| D3a   | Limpieza del disco en el servidor de origen al terminar                                              | Fusionado (#25) |
| D3b   | Perfiles de origen institucionales: detección, comprobación ampliada y guía                          | Fusionado (#26) |
| D3c   | Varios orígenes por proyecto: una exportación y un paquete por origen                                | Este PR         |

## D1: modo `REMOTE`

### Configuración (`collector-remote.v1`)

`PUT /projects/{project}/collector/remote-configuration` guarda solo identificadores:
`server_uuid` (un servidor `SOURCE` del mismo proyecto), `source_profile`, `workers` (1–4) y
`package_name`. Queda como revisión inmutable en `collector_configuration_revisions`, igual
que el modo `LABORATORY`; cualquier cambio exige un nuevo preflight y confirmación.

### Preflight

Se evalúa con la evidencia que la plataforma ya tiene, sin llamar al servidor, para que
confirmar e iniciar sean rápidos y deterministas:

| Check                     | Requiere                                                                       |
| ------------------------- | ------------------------------------------------------------------------------ |
| `collector.configuration` | Proyecto COLLECT, agente remoto habilitado y revisión vigente                  |
| `remote.connection`       | Conexión principal `VALID` (última prueba de conexión y agente)                |
| `collector.distribution`  | Árbol desplegado igual a la distribución verificada y versión autorizada       |
| `remote.source`           | Perfil del servidor comprobado (`CheckRemoteSource`)                           |
| `remote.bucket`           | Bucket de paquetes configurado                                                 |
| `collector.remote_source` | Advertencia aceptada: el Recolector carga el Moodle de origen mientras exporta |

### Ejecución

El binding fija la distribución con el adaptador `collector-742-remote` y el provider
`remote-agent`. La cuota local es fija (16 MiB): la exportación ocupa disco en el origen, no
en la plataforma.

| Paso           | Qué ocurre                                                                                      |
| -------------- | ----------------------------------------------------------------------------------------------- |
| `collection`   | `RemoteCollectorExport` lanza `collector.742`; el progreso es cursos completados sobre el total |
| `verification` | `RemoteSourcePackagePublisher` publica y verifica en S3; se registra el `SourcePackage`         |
| `finalization` | Confirmación final con informes de cierre (D2)                                                  |

`ReconcileRemoteAgentOperation` observa la operación y avanza la Ejecución en la misma pasada
(`RemoteCollectionWorkflow::advance`). El scheduler sigue despachándola mientras la Ejecución
esté activa, incluso después de que la exportación o la subida terminen, así que perder un
worker nunca pierde la ejecución. Un candado consultivo por Ejecución evita que dos pasadas la
avancen a la vez.

Reglas que conserva:

- Una salida 0 sin reporte final no es éxito ni fallo: la Ejecución espera con backoff y se
  marca para revisión manual tras 8 intentos.
- Una salida distinta de cero, un reporte final sin paquete o una subida fallida cierran la
  Ejecución como `FAILED`, conservando la evidencia.
- La cancelación se envía al agente; la Ejecución queda `CANCELLING` hasta que todas sus
  operaciones terminan.
- `REVIEW` exige un `SourcePackage` `VALID` verificado desde S3 por la plataforma.

### Interfaz

- Proyecto: el formulario "Recolección desde el servidor de origen" elige servidor, perfil,
  workers y nombre, y muestra si la conexión, el Recolector y el perfil están listos.
- Ejecución: muestra el servidor, el perfil, la etapa y los cursos exportados, y en `REVIEW`
  el paquete con sus hashes.

## D2: cierre de la recolección remota

### Confirmación final (`REVIEW` → `COMPLETED`)

Usa la misma finalización incremental que el laboratorio (logs, eventos, cuatro informes,
verificación y promoción). Para el modo remoto:

- Antes de cada paso se vuelve a comprobar: exportación y publicación terminadas con éxito,
  `SourcePackage` `VALID` y el objeto en S3 con el mismo tamaño y SHA-256 que se revisó. Si el
  objeto cambió, la Ejecución no se cierra.
- Se espera un solo artefacto previo (la referencia S3) más los cuatro informes de cierre.
- El informe de cierre registra la ubicación del paquete (`region`, `bucket`, `key`) con
  `retention: ADMINISTRATOR`: **el paquete queda publicado en el bucket a disposición del
  administrador; la herramienta no lo borra ni lo expira.** La política de retención la
  decide el administrador del bucket.

### Descarga del paquete

`GET …/artifacts/{artifact}/download` de un artefacto S3 por referencia redirige a un enlace
firmado de 15 minutos, solo para administradores, después de verificar el objeto otra vez.
La descarga queda en `artifact_downloads` y en auditoría (`delivery: S3_PRESIGNED`).

### Nuevo intento

`RetryCollectorExecution` sirve a los dos modos: desde el último intento `FAILED` o
`CANCELLED`, con el preflight vigente, crea una Ejecución nueva con linaje
(`retried_from_execution_id`) y conserva la anterior con su evidencia. La migración
`allow_remote_collector_retry_lineage` amplía el guardia de PostgreSQL al adaptador remoto.

### Interfaz

- Botones "Desplegar Recolector 7.4.2" y "Comprobar perfil de origen" en el formulario de
  recolección remota (`POST …/servers/{server}/collector/deploy` y `…/sources/check`).
- En modo remoto, el wizard ya no muestra escenarios simulados: el paso 3 remite a la
  tarjeta de recolección remota y los textos de instancias y preflight dejan de decir
  "simulado" cuando hay acceso remoto.

## D3a: limpieza del disco en el origen

El agente 1.4.0 añade `cleanup <operación>`. Sobre una operación terminada (con `exit.json` y sin proceso vivo) borra solo lo pesado: el ZIP, el árbol de trabajo `.moodle-collector-work-<paquete>` y `tmp/` del Recolector, y `audit/` de la publicación. Conserva `launch.json`, `exit.json`, los logs, el sidecar SHA-256 y el `status.json`, y deja `cleanup.json` con los bytes liberados. Valida todas las rutas antes de tocar nada: un enlace en cualquiera de ellas aborta sin borrar. No cruza sistemas de archivos y es idempotente.

La plataforma (`RemoteSourceCleanup`) lo pide una vez verificado el paquete en S3 (`REVIEW` o `COMPLETED`). Los intentos `FAILED` o `CANCELLED` conservan el trabajo para reanudar; no disparan limpieza automática. Si el servidor no responde al limpiar un paquete verificado, reintenta con backoff (1 min a 1 h) sin bloquear la revisión, y lo marca para revisión tras 8 intentos. La Ejecución muestra el espacio liberado o el trabajo conservado.

### Recomendaciones antes de recolectar

El preflight de un proyecto de recolección real muestra una guía desplegable para el administrador antes de ejecutar las comprobaciones. Incluye memoria y duración de PHP CLI, índices y estadísticas de PostgreSQL, paquetes SQL y buffer pool de MariaDB, capacidad para MBZ/ZIP/temporales y equilibrio entre workers y rendimiento de EBS. Se muestra tanto con un preflight pendiente como con resultados existentes.

Los valores usados en las pruebas (PHP `1024M`, MariaDB `max_allowed_packet=256M` y un buffer pool de `16G` en una instancia de `32 GiB`) se presentan como referencias que deben dimensionarse para cada origen. La guía enlaza documentación oficial y explica que los límites de subida web no aceleran la recolección por CLI. Es informativa: no ejecuta ajustes, no afirma haber medido esos parámetros y no cambia las comprobaciones, advertencias aceptables ni la confirmación del preflight.

### Motivos de fallo en la plataforma (agente 1.19.0)

La página de ejecución ofrece **Ver motivo del fallo** junto al reintento de recolección o consolidación. El detalle muestra la etapa, la causa registrada, una acción sugerida y un apartado técnico desplegable. Las credenciales se ocultan antes de presentar o persistir el diagnóstico.

El agente conserva un fragmento acotado del final de los registros de cada operación fallida, incluso cuando la plataforma estuvo desconectada y no alcanzó a leer todo el historial. En recolección captura además los errores fatales de PHP aunque Moodle desactive su presentación, sin modificar la configuración permanente de PHP ni la distribución del Recolector. Los intentos anteriores muestran la evidencia que ya habían registrado; no se inventa una causa cuando falta información.

### Recuperación de cursos completados (agente 1.18.0)

Después de un fallo, **Reanudar recolección** crea otro intento con sus propios registros y reutiliza el trabajo conservado. El backend selecciona únicamente un intento anterior del mismo proyecto, servidor, perfil, paquete y distribución verificada. El agente vuelve a comprobar la identidad y que el proceso anterior terminó. La referencia de recuperación es un UUID; no se aceptan rutas del cliente.

El agente transfiere la carpeta de trabajo con un único cambio de nombre en el mismo sistema de archivos, sin duplicar los MBZ. Mantiene un bloqueo durante la ejecución y conserva los registros y la salida del intento anterior. El Recolector 7.4.2 valida su manifiesto y checkpoints: los cursos completos compatibles se cuentan como reutilizados; las copias incompletas se regeneran. La pantalla distingue cursos reutilizados de nuevos. Si falla antes de transferir el trabajo, el siguiente intento también puede localizarlo en los antecesores del mismo proyecto.

Los intentos que una versión anterior ya limpió no pueden recuperar esas copias. En ellos se muestra **Reintentar recolección** y se avisa que es necesario generarlas otra vez. La recuperación de cursos no omite la validación del paquete ni corrige por sí sola errores de almacenamiento o de Moodle.

El instalador transfiere el agente comprimido en partes acotadas y comprueba el SHA-256 del archivo completo antes de instalarlo. Las pruebas del agente ejercitan un fallo controlado, recuperación sin recrear el MBZ válido, regeneración de una copia incompleta, rechazo de otro paquete y exclusión de intentos simultáneos.

Para que el agente quepa en una sola llamada de instalación, ahora viaja comprimido (gzip + base64, unos 14 KB). El SHA-256 se sigue verificando sobre el archivo descomprimido.

## D3b: perfiles de origen institucionales

- Agente 1.5.0, `source-list`: lista los perfiles de `/etc/mwt-agent/sources` por nombre, con su validez, runtime y usuario, **sin rutas**. Los perfiles con permisos abiertos o claves desconocidas aparecen como inválidos, con un código cerrado.
- `source-check` también informa la versión de Moodle, que lee de `version.php` tras cargar solo la configuración (`ABORT_AFTER_CONFIG`, sin conectar a la base). Informa además el espacio libre en `moodledata` y en el directorio del agente. Un perfil queda listo solo si Moodle se detecta y `moodledata` es escribible.
- Interfaz: «Detectar perfiles del servidor» y los detalles del perfil elegido (Moodle, PHP, espacio libre o el motivo de invalidez).
- `remote-agent/mwt-source-profile` y [la guía](GUIA-PERFIL-ORIGEN.md) para que el administrador del servidor cree el perfil como root. La plataforma sigue sin escribir perfiles.

## D3c: varios orígenes por proyecto

- Un proyecto COLLECT admite hasta 8 servidores de origen. La configuración `collector-remote.v2` guarda una lista de orígenes (servidor, perfil, nombre de paquete) y los workers por origen. Las revisiones v1, de un solo origen, se siguen leyendo como una lista de uno.
- El preflight conserva sus identificadores de comprobación. Cada uno agrega todos los orígenes y nombra en el detalle los que faltan.
- La Ejecución comprueba **todos** los orígenes antes de lanzar ninguno. Después lanza una exportación por origen en paralelo, y el progreso real suma los cursos de todos cuando cada origen ya informó su total.
- Pasa a `VERIFYING` cuando todas las exportaciones tienen paquete y publica uno por origen. **Los paquetes se registran solo cuando todas las subidas terminaron bien**, así un fallo parcial nunca deja un `SourcePackage` que bloquee el nuevo intento.
- Si un origen falla, se registra `collector.source_failed`, se cancelan los demás y la Ejecución se cierra como `FAILED` cuando todos terminan.
- La revisión, la confirmación final, el informe de cierre y la limpieza del disco trabajan con un paquete por origen. La huella de revisión con un solo paquete es idéntica a la anterior.
- El hash de revisión de configuración se calcula ahora sobre una forma canónica en todos los niveles: `jsonb` reordena las claves de los objetos anidados.

## Límites

- La versión 7.4.2 del catálogo debe estar autorizada (`enabled` y flag `recolector_742`),
  como en cualquier ejecución real.
- Faltan pruebas de D3 en las EC2 reales (2 orígenes y 1 destino ya creados).
