import { UsersRound } from 'lucide-react';
import { useState } from 'react';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
    Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle,
} from '@/components/ui/dialog';

export type ProvisionalGroupsSummary = {
    total_groups: number;
    affected_courses: number;
    created_groups: number;
    pending_groups: number;
    affected_submission_rows: number;
    incomplete_documents: number;
};

type Page = ProvisionalGroupsSummary & {
    offset: number;
    limit: number;
    items: {
        course_key: string;
        source: string;
        source_course_id: number;
        group_id: number;
        target_group_id: number | null;
        name: string;
        submission_rows: number;
        state: 'CREATED' | 'PENDING';
    }[];
};

export function ExecutionProvisionalGroups({ summary, url }: { summary: ProvisionalGroupsSummary; url: string }) {
    const [open, setOpen] = useState(false);
    const [page, setPage] = useState<Page | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState<string | null>(null);

    async function load(offset: number) {
        setLoading(true);
        setError(null);
        try {
            const response = await fetch(url + '?kind=groups&offset=' + offset, { headers: { Accept: 'application/json' } });
            if (!response.headers.get('content-type')?.includes('application/json')) {
                throw new Error('Actualice la página para volver a consultar la evidencia.');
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
            <UsersRound />
            <AlertTitle>Grupos provisionales pendientes de revisión</AlertTitle>
            <AlertDescription className="space-y-2">
                <p>{summary.created_groups} grupos creados y {summary.pending_groups} pendientes de aplicar, en {summary.affected_courses} curso(s).</p>
                <p>Se identificaron {summary.affected_submission_rows} registros de entregas asociados a grupos cuyos datos originales faltan. Los grupos provisionales se crean sin integrantes para conservar esas entregas.</p>
                <p>Después de la consolidación deberá revisar los datos de cada grupo y sus integrantes.</p>
                <Button variant="outline" onClick={() => { setOpen(true); void load(0); }}>Ver grupos provisionales</Button>
                <Dialog open={open} onOpenChange={setOpen}>
                    <DialogContent className="max-h-[85vh] max-w-4xl overflow-y-auto sm:max-w-4xl">
                        <DialogHeader>
                            <DialogTitle>Grupos provisionales y entregas conservadas</DialogTitle>
                            <DialogDescription>«Creado» acredita una restauración con checkpoint y verificación de sus entregas. Los integrantes originales son desconocidos y requieren revisión manual.</DialogDescription>
                        </DialogHeader>
                        {error && <p role="alert">{error}</p>}
                        {loading && <p role="status">Consultando la evidencia…</p>}
                        {page && <div className="space-y-3">
                            <p className="text-muted-foreground text-sm">{page.total_groups} grupos · {page.created_groups} creados · {page.pending_groups} pendientes</p>
                            {page.incomplete_documents > 0 && <p>Hay evidencia en actualización. Vuelva a consultar para completar la lista.</p>}
                            <ul className="space-y-2">
                                {page.items.map((item) => <li key={item.course_key + ':' + item.group_id} className="space-y-1 rounded-md border p-3 text-sm">
                                    <p className="font-medium break-all">{item.name}</p>
                                    <p>{item.source} · curso {item.source_course_id} · {item.state === 'CREATED' ? 'Creado con advertencia' : 'Pendiente de aplicar'}</p>
                                    <p>{item.submission_rows} registros de entregas · integrantes pendientes de revisión</p>
                                    <p className="text-muted-foreground">Grupo de origen {item.group_id}{item.target_group_id !== null ? ' · grupo de destino ' + item.target_group_id : ''}</p>
                                </li>)}
                            </ul>
                        </div>}
                        <DialogFooter className="gap-2">
                            <Button variant="outline" disabled={loading || !page || page.offset === 0} onClick={() => void load(Math.max(0, (page?.offset ?? 0) - 20))}>Anterior</Button>
                            <Button variant="outline" disabled={loading || !page || page.offset + page.limit >= page.total_groups} onClick={() => void load((page?.offset ?? 0) + 20)}>Siguiente</Button>
                            <Button variant="outline" disabled={loading} onClick={() => void load(page?.offset ?? 0)}>Actualizar</Button>
                            <Button onClick={() => setOpen(false)}>Cerrar</Button>
                        </DialogFooter>
                    </DialogContent>
                </Dialog>
            </AlertDescription>
        </Alert>
    );
}
