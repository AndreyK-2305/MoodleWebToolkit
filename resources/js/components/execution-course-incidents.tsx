import { router } from '@inertiajs/react';
import { TriangleAlert } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';

export type CourseIncidentsSummary = { total_pending_courses: number; incomplete_documents: number };
type Page = CourseIncidentsSummary & { offset: number; limit: number; items: {
    course_key: string; source: string; source_course_id: number; code: string;
    stage: string; error_class: string; safe_to_retry: boolean | null;
    badge_options?: { definition_xml_bytes: number; source_backup_sha256: string };
    quiz_options?: { attempt_count: number; attempts_sha256: string; source_backup_sha256: string };
    scorm_options?: { source_module_id: number; source_backup_sha256: string }[];
}[] };

const reasons: Record<string, [string, string]> = {
    PHP_MEMORY_EXHAUSTED: ['PHP agotó la memoria permitida para el curso.', 'Revise el límite de memoria de los workers y la RAM disponible antes de reintentar.'],
    DISK_SPACE_EXHAUSTED: ['El sistema de archivos se quedó sin espacio.', 'Compruebe el espacio libre y los temporales del destino antes de continuar.'],
    LEGACY_RANDOM_STAMP_CONFLICT: ['Un identificador antiguo de preguntas aleatorias corresponde a varias categorías.', 'La recuperación requiere comprobar las referencias de los cuestionarios. No se omiten preguntas académicas.'],
    LEGACY_RANDOM_SLOT_MISMATCH: ['Las referencias de preguntas aleatorias difieren del banco antiguo.', 'Compruebe la compatibilidad de los slots del cuestionario con la versión del motor.'],
    LEGACY_ACTIVITY_MAPPING_UNRESOLVED: ['No se pudo asociar un registro antiguo con su actividad.', 'Se necesita validar el transporte de los intentos del respaldo antes de reintentar.'],
    LOCAL_ALIAS_PAYLOAD_MISSING: ['Una referencia local apunta a un archivo ausente o no resoluble.', 'Revise la advertencia de archivos ausentes y la política de conservación del respaldo.'],
    ASSIGNMENT_SUBMISSIONS_DIFFER: ['Las entregas restauradas no coinciden con el inventario esperado.', 'Revise la recuperación de grupos y la selección del último intento. Las entregas requieren verificación.'],
    SHARED_FILE_CREATION_FAILED: ['Moodle no pudo crear un archivo compartido durante la restauración.', 'Revise el espacio, los permisos y la protección de bibliotecas compartidas entre workers.'],
    SOURCE_PAYLOAD_MISSING: ['El respaldo referencia archivos cuyo contenido no está incluido.', 'Consulte la lista de archivos ausentes y sus advertencias antes de continuar.'],
    INTERNAL_FILE_PAYLOAD_UNVERIFIED: ['No se pudo verificar el contenido de un archivo interno o su referencia local.', 'Compruebe si apunta a otro archivo del respaldo; una referencia válida debe verificarse contra su destino real.'],
    QUIZ_ATTEMPTS_DIFFER: ['El total de intentos restaurados difiere del inventario esperado.', 'Se requiere contrastar los intentos transportados y las advertencias de Moodle antes de dar el curso por verificado.'],
    MODULE_FILES_DIFFER: ['El total de archivos de actividades difiere del inventario esperado.', 'La revisión debe distinguir archivos originales de archivos generados por Moodle o sus plugins.'],
    QUIZ_TRANSPORT_UNEXPLAINED: ['Los intentos del inventario no se pudieron conciliar con los que contiene el respaldo.', 'No se omiten intentos automáticamente sin una prueba de transporte que conserve los registros disponibles.'],
    QUESTION_BANK_CONTENT_GUARD: ['La verificación del banco de preguntas detectó una diferencia al recorrer su contenido.', 'El proceso se detuvo antes de restaurarlo para proteger las preguntas. Revise la normalización y la lectura del XML.'],
    BACKUP_ACTIVITY_DIRECTORY_MISSING: ['El respaldo no incluye un directorio de actividades.', 'Un curso vacío puede restaurarse si tanto el inventario como el respaldo declaran cero actividades; en otros casos se necesita revisar la copia.'],
    SOURCE_MODULE_REFERENCE_INVALID: ['Una referencia de actividad no tiene una identidad de origen válida.', 'Revise las referencias sin instancia. Sólo pueden omitirse las autorizadas que carecen de actividad y archivos respaldados.'],
    LOCAL_FILE_CREATION_FAILED: ['Moodle no pudo crear un archivo en su almacenamiento interno.', 'Revise el diagnóstico de permisos, espacio y concurrencia. El mensaje por sí solo no acredita falta de almacenamiento.'],
    UNCLASSIFIED_RESTORE_FAILURE: ['El curso quedó pendiente por un fallo de restauración sin clasificación específica.', 'La clase y la etapa se muestran a continuación para orientar la revisión técnica.'],
};

export function ExecutionCourseIncidents({ summary, url, decisionUrl }: { summary: CourseIncidentsSummary; url: string; decisionUrl?: string }) {
    const [open, setOpen] = useState(false);
    const [page, setPage] = useState<Page | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [savingDecision, setSavingDecision] = useState(false);
    function choose(item: Page['items'][number], decision: 'preserve_badges' | 'omit_badges' | 'omit_incomplete_quiz_attempts' | 'omit_empty_scorm', moduleId?: number) {
        const evidence = decision === 'omit_incomplete_quiz_attempts' ? item.quiz_options
            : decision === 'omit_empty_scorm' ? item.scorm_options?.find(module => module.source_module_id === moduleId) : item.badge_options;
        if (!decisionUrl || !evidence || savingDecision) return;
        setSavingDecision(true);
        router.post(decisionUrl, {
            course_key: item.course_key,
            source_backup_sha256: evidence.source_backup_sha256,
            ...(decision === 'omit_incomplete_quiz_attempts' ? { attempts_sha256: item.quiz_options?.attempts_sha256 } : {}),
            ...(decision === 'omit_empty_scorm' ? { source_module_id: moduleId } : {}),
            decision,
        }, { preserveScroll: true, onFinish: () => setSavingDecision(false), onSuccess: () => setOpen(false) });
    }
    async function load(offset: number) {
        setLoading(true); setError(null);
        try {
            const response = await fetch(url + '?kind=incidents&offset=' + offset, { headers: { Accept: 'application/json' } });
            if (!response.headers.get('content-type')?.includes('application/json')) throw new Error('Actualice la página para volver a consultar los motivos.');
            const body = await response.json();
            if (!response.ok) throw new Error(body.message ?? 'No se pudieron consultar los motivos.');
            setPage(body as Page);
        } catch (failure) { setError(failure instanceof Error ? failure.message : 'No se pudieron consultar los motivos.'); }
        finally { setLoading(false); }
    }
    return <>
        <Button variant="outline" onClick={() => { setOpen(true); void load(0); }}><TriangleAlert /> Ver motivos de los cursos pendientes ({summary.total_pending_courses})</Button>
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogContent className="max-h-[85vh] max-w-4xl overflow-y-auto sm:max-w-4xl">
                <DialogHeader>
                    <DialogTitle>Motivos de los cursos pendientes</DialogTitle>
                    <DialogDescription>Esta consulta no reintenta cursos ni modifica el destino. Corrija el motivo antes de continuar la ejecución.</DialogDescription>
                </DialogHeader>
                {error && <p role="alert">{error}</p>}
                {loading && <p role="status">Consultando los motivos…</p>}
                {page && <div className="space-y-3">
                    <p>{page.total_pending_courses} cursos pendientes</p>
                    {page.incomplete_documents > 0 && <p>Hay evidencia en actualización. Vuelva a consultar para completar la lista.</p>}
                    <ul className="space-y-3">{page.items.map(item => {
                        const [reason, action] = reasons[item.code] ?? reasons.UNCLASSIFIED_RESTORE_FAILURE;
                        return <li key={item.course_key} className="space-y-2 rounded-md border p-3 text-sm">
                            <p className="font-medium">{item.source || 'Origen sin identificar'}{item.source_course_id > 0 ? ' · curso ' + item.source_course_id : ''}</p>
                            {item.badge_options ? <>
                                <p>El XML de definiciones de insignias ocupa {(item.badge_options.definition_xml_bytes / 1024 ** 3).toLocaleString('es', { maximumFractionDigits: 2 })} GiB.</p>
                                <p>Conservarlas puede alargar la restauración. Si las omites, las actividades y entregas siguen en el plan y la decisión queda registrada.</p>
                                {decisionUrl && <div className="flex flex-wrap gap-2">
                                    <Button variant="outline" disabled={savingDecision} onClick={() => choose(item, 'preserve_badges')}>Conservar insignias</Button>
                                    <Button variant="outline" disabled={savingDecision} onClick={() => choose(item, 'omit_badges')}>Omitir solo insignias</Button>
                                </div>}
                            </> : !item.quiz_options && !item.scorm_options?.length && <><p>{reason}</p><p>{action}</p></>}
                            {item.quiz_options && <>
                                <p>Intentos de cuestionario sin el bloque de preguntas requerido por Moodle: {item.quiz_options.attempt_count}.</p>
                                <p>Puedes continuar con una advertencia. Esos intentos quedarán sin restaurar y el detalle se conservará para revisión.</p>
                                {decisionUrl && <Button variant="outline" disabled={savingDecision}
                                    onClick={() => choose(item, 'omit_incomplete_quiz_attempts')}>Continuar sin esos intentos</Button>}
                            </>}
                            {item.scorm_options?.map(module => <div key={module.source_module_id} className="space-y-2">
                                <p>La referencia SCORM {module.source_module_id} no tiene actividad ni archivos en el respaldo.</p>
                                {decisionUrl && <Button variant="outline" disabled={savingDecision}
                                    onClick={() => choose(item, 'omit_empty_scorm', module.source_module_id)}>Omitir referencia SCORM {module.source_module_id}</Button>}
                            </div>)}
                            <p className="text-muted-foreground break-all">{item.course_key} · {item.code}{item.stage ? ' · etapa ' + item.stage : ''}{item.error_class ? ' · ' + item.error_class : ''}</p>
                            <p>{item.safe_to_retry === true ? 'El motor admite recuperación controlada desde el estado conservado.' : 'La recuperación del estado de este curso debe validarse al continuar.'}</p>
                        </li>;
                    })}</ul>
                </div>}
                <DialogFooter className="gap-2">
                    <Button variant="outline" disabled={loading || !page || page.offset === 0} onClick={() => void load(Math.max(0, (page?.offset ?? 0) - 20))}>Anterior</Button>
                    <Button variant="outline" disabled={loading || !page || page.offset + page.limit >= page.total_pending_courses} onClick={() => void load((page?.offset ?? 0) + 20)}>Siguiente</Button>
                    <Button variant="outline" disabled={loading} onClick={() => void load(page?.offset ?? 0)}>Actualizar</Button>
                    <Button onClick={() => setOpen(false)}>Cerrar</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </>;
}
