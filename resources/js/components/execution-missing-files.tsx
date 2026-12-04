import { FileWarning } from 'lucide-react';
import { useState } from 'react';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
    Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle,
} from '@/components/ui/dialog';

export type MissingFilesSummary = {
    total_references: number;
    affected_courses: number;
    omitted_references: number;
    pending_references: number;
    incomplete_documents: number;
};

type Page = MissingFilesSummary & {
    offset: number;
    limit: number;
    items: {
        course_key: string;
        source: string;
        source_course_id: number;
        file_id?: number;
        filename?: string;
        component?: string;
        filearea?: string;
        source_module_id?: number;
        module_type?: string;
        approved?: boolean;
        state: 'OMITTED' | 'PENDING';
    }[];
};

export function ExecutionMissingFiles({ summary, url, kind = 'files' }: { summary: MissingFilesSummary; url: string; kind?: 'files' | 'modules' }) {
    const [open, setOpen] = useState(false);
    const [page, setPage] = useState<Page | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState<string | null>(null);

    async function load(offset: number) {
        setLoading(true);
        setError(null);
        try {
            const response = await fetch(`${url}?kind=${kind}&offset=${offset}`, { headers: { Accept: 'application/json' } });
            if (!response.headers.get('content-type')?.includes('application/json')) {
                throw new Error('La sesión o la conexión no permiten consultar la evidencia. Actualice la página e inténtelo de nuevo.');
            }
            const body = await response.json();
            if (!response.ok) throw new Error(body.message ?? 'No se pudo consultar la evidencia.');
            setPage(body as Page);
        } catch (failure) {
            setError(failure instanceof Error ? failure.message : 'No se pudo consultar la evidencia.');
        } finally {
            setLoading(false);
        }
    }

    return (
        <Alert>
            <FileWarning />
            <AlertTitle>{kind === 'modules' ? 'Referencias de actividades sin datos' : 'Archivos ausentes en los respaldos'}</AlertTitle>
            <AlertDescription className="space-y-2">
                <p>
                    {summary.total_references} referencias en {summary.affected_courses} curso(s).
                    {' '}{summary.omitted_references} omitidas al restaurar; {summary.pending_references} pendientes.
                    Las omisiones se conservan como advertencias para revisión y permiten continuar.
                </p>
                <p>{kind === 'modules' ? 'Estas referencias SCORM tienen instancia 0 y carecen de actividad y archivos respaldados. Omitirlas requiere autorización; las demás actividades y los respaldos se conservan.' : 'Los respaldos originales y el detalle de cada archivo se conservan.'}</p>
                <Button variant="outline" onClick={() => { setOpen(true); void load(0); }}>
                    {kind === 'modules' ? 'Ver referencias de actividades' : 'Ver archivos ausentes'}
                </Button>
                <Dialog open={open} onOpenChange={setOpen}>
                    <DialogContent className="max-h-[85vh] max-w-4xl overflow-y-auto sm:max-w-4xl">
                        <DialogHeader>
                            <DialogTitle>{kind === 'modules' ? 'Referencias de actividades y omisiones autorizadas' : 'Archivos ausentes y omisiones'}</DialogTitle>
                            <DialogDescription>
                                Se muestra cada referencia por curso. «Omitido» acredita una restauración
                                con checkpoint; «Pendiente» todavía requiere procesar ese curso.
                            </DialogDescription>
                        </DialogHeader>
                        {error && <p role="alert">{error}</p>}
                        {loading && <p role="status">Consultando la evidencia…</p>}
                        {page && (
                            <div className="space-y-3">
                                <p className="text-muted-foreground text-sm">
                                    {page.total_references} referencias · {page.omitted_references} omitidas · {page.pending_references} pendientes
                                </p>
                                {page.incomplete_documents > 0 && <p>Hay evidencia en actualización. Vuelva a consultar para completar la lista.</p>}
                                <ul className="space-y-2">
                                    {page.items.map((item) => (
                                        <li key={`${item.course_key}:${kind === 'modules' ? item.source_module_id : item.file_id}`} className="space-y-1 rounded-md border p-3 text-sm">
                                            <p className="font-medium break-all">{kind === 'modules' ? 'SCORM · referencia de módulo ' + item.source_module_id : item.filename}</p>
                                            <p>{item.source} · curso {item.source_course_id} · {item.state === 'OMITTED' ? 'Omitido con advertencia' : 'Pendiente de restauración'}</p>
                                            {kind === 'modules' ? <p>{item.approved ? 'Omisión autorizada; requiere revisión manual posterior.' : 'Pendiente de autorización; no se omitirá automáticamente.'}</p>
                                                : <p className="text-muted-foreground break-all">{item.component} / {item.filearea} · archivo {item.file_id}</p>}
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        )}
                        <DialogFooter className="gap-2">
                            <Button variant="outline" disabled={loading || !page || page.offset === 0}
                                onClick={() => void load(Math.max(0, (page?.offset ?? 0) - 20))}>Anterior</Button>
                            <Button variant="outline" disabled={loading || !page || page.offset + page.limit >= page.total_references}
                                onClick={() => void load((page?.offset ?? 0) + 20)}>Siguiente</Button>
                            <Button variant="outline" disabled={loading} onClick={() => void load(page?.offset ?? 0)}>Actualizar</Button>
                            <Button onClick={() => setOpen(false)}>Cerrar</Button>
                        </DialogFooter>
                    </DialogContent>
                </Dialog>
            </AlertDescription>
        </Alert>
    );
}
