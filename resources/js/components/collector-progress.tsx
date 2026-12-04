export type CollectorProgressReport = {
    stage: string | null;
    completed_courses: number | null;
    total_courses: number | null;
    failed_courses: number | null;
    created_courses?: number | null;
    reused_courses?: number | null;
    resumed_courses?: number | null;
    pending_courses?: number | null;
    active_workers?: number | null;
    estimated_remaining_seconds?: number | null;
    package_ready: boolean;
    workers?: {
        worker: number;
        position: number;
        course_id: number;
        course_elapsed_seconds?: number;
        stage_elapsed_seconds?: number;
        stage?: string;
    }[];
};

function duration(seconds: number): string {
    if (seconds < 60) return `${Math.ceil(seconds)} s`;
    const minutes = Math.ceil(seconds / 60);
    if (minutes < 60) return `${minutes} min`;
    const hours = Math.floor(minutes / 60);
    return `${hours} h ${minutes % 60} min`;
}

export function CollectorProgress({
    report,
    active,
}: {
    report: CollectorProgressReport | null;
    active: boolean;
}) {
    if (!report) {
        return (
            <p className="text-muted-foreground text-sm">
                Esperando el primer reporte de progreso del Recolector…
            </p>
        );
    }

    const eta = report.estimated_remaining_seconds;
    const backingUp = ['course-backups', 'courses'].includes(
        report.stage ?? '',
    );
    const coursesPending =
        report.total_courses == null ||
        report.completed_courses == null ||
        report.completed_courses < report.total_courses;

    return (
        <div className="space-y-3">
            <dl className="grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-4">
                <div>
                    <dt className="text-muted-foreground">Cursos exportados</dt>
                    <dd className="font-semibold">
                        {report.completed_courses ?? '—'} de{' '}
                        {report.total_courses ?? '—'}
                    </dd>
                </div>
                {active && backingUp && coursesPending && (
                    <div>
                        <dt className="text-muted-foreground">
                            Tiempo restante estimado
                        </dt>
                        <dd className="font-semibold">
                            {eta != null && Number.isFinite(eta) && eta >= 0
                                ? duration(eta)
                                : 'Calculando con los primeros cursos…'}
                        </dd>
                    </div>
                )}
                {active && report.active_workers != null && (
                    <div>
                        <dt className="text-muted-foreground">
                            Cursos en proceso
                        </dt>
                        <dd className="font-semibold">
                            {report.active_workers}
                        </dd>
                    </div>
                )}
                {active && report.pending_courses != null && (
                    <div>
                        <dt className="text-muted-foreground">En espera</dt>
                        <dd className="font-semibold">
                            {report.pending_courses}
                        </dd>
                    </div>
                )}
            </dl>
            {report.reused_courses != null && (
                <p className="text-muted-foreground text-sm">
                    Reutilizados: {report.reused_courses}
                    {report.created_courses != null &&
                        ` · Nuevos: ${report.created_courses}`}
                </p>
            )}
            {active && (report.workers ?? []).length > 0 && (
                <ul className="space-y-1 text-sm">
                    {report.workers?.map((worker) => (
                        <li key={worker.worker}>
                            Curso {worker.position} de{' '}
                            {report.total_courses ?? '—'}
                            {' · '}ID {worker.course_id}
                            {worker.course_elapsed_seconds != null &&
                                ` · ${duration(worker.course_elapsed_seconds)} en este curso`}
                        </li>
                    ))}
                </ul>
            )}
            {Boolean(report.failed_courses) && (
                <p className="text-destructive text-sm">
                    Cursos con error: {report.failed_courses}
                </p>
            )}
            {report.package_ready && <p className="text-sm">Paquete listo.</p>}
        </div>
    );
}
