import { Gauge } from 'lucide-react';
import { useId } from 'react';
import type { ReactNode } from 'react';
import { Badge } from '@/components/ui/badge';

export function CollectorPerformanceRecommendations() {
    const headingId = useId();

    return (
        <section
            aria-labelledby={headingId}
            className="space-y-3 rounded-lg border p-4"
        >
            <div className="flex flex-wrap items-center gap-2">
                <Gauge className="size-4" aria-hidden="true" />
                <h3 id={headingId} className="font-medium">
                    Antes de recolectar: rendimiento y capacidad
                </h3>
                <Badge variant="secondary">Guía para el administrador</Badge>
            </div>
            <p className="text-muted-foreground text-sm">
                Solicita al administrador revisar estos puntos en cada servidor
                de origen. Son recomendaciones: el preflight comprueba la
                preparación registrada, pero no mide automáticamente estos
                ajustes. Los valores de referencia deben adaptarse a la memoria,
                los datos y la carga de cada servidor.
            </p>
            <div className="space-y-2">
                <Recommendation
                    title="PHP: memoria y duración de las copias"
                    summary="Referencia para orígenes grandes: revisar memory_limit = 1024M por proceso."
                >
                    <p>
                        La extracción de identidades y las copias de cursos
                        pueden superar 512 MiB. En las pruebas, aumentar a 1024M
                        permitió completar la lectura de identidades que había
                        fallado con 512M. Es una referencia inicial; los cursos
                        más exigentes pueden necesitar más memoria.
                    </p>
                    <p>
                        Revisa <code>memory_limit</code> en el PHP CLI que
                        ejecuta el recolector. Si usa Docker, revisa el PHP y el
                        límite de memoria del contenedor. Comprueba también que{' '}
                        <code>max_execution_time</code>
                        permita terminar las copias largas; el valor habitual de
                        CLI es 0.
                    </p>
                    <p>
                        Los parámetros <code>upload_max_filesize</code> y{' '}
                        <code>post_max_size</code>
                        corresponden a subidas web. Esta recolección se ejecuta
                        mediante PHP CLI; su capacidad depende de la memoria y
                        del acceso a disco y base de datos.
                    </p>
                    <Reference href="https://www.php.net/manual/en/ini.core.php#ini.memory-limit">
                        Memoria de PHP
                    </Reference>
                    {' · '}
                    <Reference href="https://www.php.net/manual/en/features.commandline.differences.php">
                        Configuración de PHP CLI
                    </Reference>
                </Recommendation>
                <Recommendation
                    title="PostgreSQL: índices y estadísticas"
                    summary="Revisar los índices del Moodle de origen y los planes de las consultas lentas."
                >
                    <p>
                        Si la base fue restaurada o migrada, confirma que
                        conserve los índices del esquema de Moodle. Revisa
                        especialmente las consultas de archivos, usuarios y
                        matrículas que aparezcan como lentas durante los
                        respaldos. El administrador debe elegir los índices a
                        partir de la consulta concreta, los índices existentes y
                        el prefijo real de las tablas.
                    </p>
                    <p>
                        Usa <code>EXPLAIN</code> para revisar el plan. Para
                        medir una consulta SELECT,{' '}
                        <code>EXPLAIN (ANALYZE, BUFFERS)</code> la ejecuta y
                        muestra su coste real. Mantén las estadísticas
                        actualizadas con el mantenimiento de{' '}
                        <code>ANALYZE</code>, especialmente después de restaurar
                        muchos datos.
                    </p>
                    <p>
                        Si hace falta crear un índice con la base en uso, evalúa
                        <code> CREATE INDEX CONCURRENTLY</code> y planifica su
                        consumo de CPU y disco antes de la recolección.
                        Dimensiona también la memoria de PostgreSQL dejando
                        capacidad para los procesos PHP y el sistema.
                    </p>
                    <Reference href="https://www.postgresql.org/docs/16/sql-createindex.html">
                        Índices en PostgreSQL
                    </Reference>
                    {' · '}
                    <Reference href="https://www.postgresql.org/docs/16/sql-analyze.html">
                        Estadísticas y ANALYZE
                    </Reference>
                    {' · '}
                    <Reference href="https://www.postgresql.org/docs/16/sql-explain.html">
                        EXPLAIN
                    </Reference>
                </Recommendation>
                <Recommendation
                    title="MariaDB: paquetes SQL y memoria de InnoDB"
                    summary="Revisar max_allowed_packet e innodb_buffer_pool_size."
                >
                    <p>
                        Para datos grandes, revisa{' '}
                        <code>max_allowed_packet</code> en el servidor y en el
                        cliente que use la herramienta. En las pruebas de
                        Sistemas se configuraron <strong>256M</strong>. Este
                        parámetro limita el tamaño de los paquetes de
                        comunicación SQL; no representa una velocidad de
                        transferencia ni el tamaño permitido del ZIP final.
                    </p>
                    <p>
                        Ajusta <code>innodb_buffer_pool_size</code> para que
                        MariaDB pueda mantener datos e índices frecuentes en
                        memoria. Como referencia, en una instancia de{' '}
                        <strong>32 GiB</strong> compartida con el recolector se
                        usaron <strong>16 GiB</strong> para InnoDB. Dimensiona
                        el valor según la RAM disponible, reservando memoria
                        para PHP, el sistema y los demás servicios.
                    </p>
                    <p>
                        Si hay desconexiones durante consultas grandes, revisa
                        los mensajes de MariaDB y sus tiempos de espera. Guarda
                        los ajustes en la configuración del servicio o
                        contenedor para que se conserven al reiniciar, y
                        verifica su valor efectivo antes de recolectar.
                    </p>
                    <Reference href="https://mariadb.com/docs/server/server-management/variables-and-modes/server-system-variables#max_allowed_packet">
                        Paquetes SQL
                    </Reference>
                    {' · '}
                    <Reference href="https://mariadb.com/docs/server/server-usage/storage-engines/innodb/innodb-buffer-pool">
                        Memoria de InnoDB
                    </Reference>
                </Recommendation>
                <Recommendation
                    title="Almacenamiento: copias, ZIP y temporales"
                    summary="Reservar espacio adicional para generar y sellar el paquete completo."
                >
                    <p>
                        Calcula el espacio libre para las copias de cursos
                        pendientes (.mbz), el ZIP final, los temporales de
                        Moodle y un margen de trabajo, además de los datos que
                        ya están ocupando el volumen. Las copias reutilizables
                        que ya existen forman parte del espacio ocupado; se
                        conservan entre intentos compatibles.
                    </p>
                    <p>
                        Revisa las copias anteriores y la papelera de Moodle (
                        <code>moodledata/trashdir</code>) con su política de
                        limpieza. Confirma que las tareas de mantenimiento estén
                        funcionando y conserva los respaldos que permitan
                        reanudar. Al ampliar EBS, comprueba que la partición y
                        el sistema de archivos también reflejen el nuevo tamaño.
                    </p>
                    <Reference href="https://docs.aws.amazon.com/ebs/latest/userguide/recognize-expanded-volume-linux.html">
                        Ampliar el sistema de archivos en EC2
                    </Reference>
                </Recommendation>
                <Recommendation
                    title="Volumen y workers: equilibrar la carga"
                    summary="Revisar IOPS, transferencia del volumen y memoria disponible antes de aumentar el paralelismo."
                >
                    <p>
                        Comprueba las IOPS y el rendimiento en MiB/s del volumen
                        de trabajo, junto con el límite de EBS de la instancia.
                        En gp3 la capacidad, las IOPS y la transferencia se
                        dimensionan por separado. Observa la latencia y la cola
                        de disco para identificar una saturación.
                    </p>
                    <p>
                        Empieza con 1–2 workers según las CPU del origen y
                        evalúa subir hasta 4 si CPU, memoria, base de datos y
                        disco mantienen capacidad disponible. Reserva RAM para
                        los procesos PHP simultáneos, la base de datos y el
                        sistema. Programa la recolección en horas de menor uso
                        del Moodle.
                    </p>
                    <Reference href="https://docs.aws.amazon.com/ebs/latest/userguide/general-purpose.html">
                        Rendimiento de volúmenes EBS
                    </Reference>
                </Recommendation>
            </div>
        </section>
    );
}

function Recommendation({
    title,
    summary,
    children,
}: {
    title: string;
    summary: string;
    children: ReactNode;
}) {
    return (
        <details className="rounded-md border p-3">
            <summary className="cursor-pointer text-sm">
                <span className="font-medium">{title}</span>
                <span className="text-muted-foreground mt-1 block">
                    {summary}
                </span>
            </summary>
            <div className="mt-3 space-y-3 border-t pt-3 text-sm">
                {children}
            </div>
        </details>
    );
}

function Reference({ href, children }: { href: string; children: ReactNode }) {
    return (
        <a
            href={href}
            target="_blank"
            rel="noreferrer"
            className="text-primary underline underline-offset-4"
        >
            {children}
        </a>
    );
}
