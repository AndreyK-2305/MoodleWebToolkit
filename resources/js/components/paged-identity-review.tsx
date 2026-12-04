import { router, useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { confidenceLabel } from '@/lib/identity-review';

type CandidatePage = {
    total: number;
    offset: number;
    review_sha256: string;
    candidates: {
        group: string;
        type: string;
        confidence: string;
        a: { source: string; name: string; email: string };
        b: { source: string; name: string; email: string };
    }[];
};

export function PagedIdentityReview({
    projectUuid,
    executionUuid,
    conflict,
    disabled,
}: {
    projectUuid: string;
    executionUuid: string;
    conflict: {
        id: number;
        version: number;
        intervention: {
            bulk_review_available?: boolean;
            candidate_total?: number | null;
        } | null;
    };
    disabled: boolean;
}) {
    const url = `/projects/${projectUuid}/executions/${executionUuid}/conflicts/${conflict.id}/identity-review`;
    const [page, setPage] = useState<CandidatePage | null>(null);
    const [offset, setOffset] = useState(0);
    const [revision, setRevision] = useState(0);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');
    const [showAccounts, setShowAccounts] = useState(false);
    const [key] = useState(() => crypto.randomUUID());
    const form = useForm({
        mode: 'IGNORE_ALL',
        review_sha256: '',
        justification: '',
        confirm: false,
        conflict_version: conflict.version,
    });
    const available = conflict.intervention?.bulk_review_available === true;
    useEffect(() => {
        if (!available) return;
        const abort = new AbortController();
        setLoading(true);
        setError('');
        fetch(`${url}?offset=${offset}`, {
            headers: { Accept: 'application/json' },
            signal: abort.signal,
        })
            .then(async (response) => {
                const result = await response.json();
                if (!response.ok)
                    throw new Error(
                        result.message ??
                            'No se pudieron cargar las coincidencias.',
                    );
                return result as CandidatePage;
            })
            .then((result) => {
                setPage(result);
                form.setData('review_sha256', result.review_sha256);
            })
            .catch((reason) => {
                if (reason.name !== 'AbortError') setError(reason.message);
            })
            .finally(() => {
                if (!abort.signal.aborted) setLoading(false);
            });
        return () => abort.abort();
        // An answer change must not fetch the remote page again.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [url, offset, revision, available]);

    if (!available)
        return (
            <div className="space-y-3 rounded-lg border p-4">
                <p className="font-medium">
                    Revisión completa de posibles coincidencias
                </p>
                <p className="text-sm">
                    Hay {conflict.intervention?.candidate_total ?? 'varias'}{' '}
                    coincidencias. Puede consultarlas en páginas y conservar
                    todas las cuentas sin añadir fusiones ni excluir usuarios.
                </p>
                <Button
                    disabled={disabled}
                    onClick={() =>
                        router.post(
                            url,
                            { conflict_version: conflict.version },
                            { preserveScroll: true },
                        )
                    }
                >
                    Abrir revisión completa
                </Button>
            </div>
        );

    return (
        <div className="space-y-4 rounded-lg border p-4">
            <h3 className="font-medium">Posibles coincidencias de identidad</h3>
            <p className="text-sm">
                <strong>
                    {page?.total.toLocaleString('es-CO') ??
                        conflict.intervention?.candidate_total}{' '}
                    coincidencias
                </strong>
                . Conservar mantiene la conciliación ya validada, sin añadir
                fusiones ni excluir cuentas. La decisión se aplica a todas las
                páginas y queda auditada.
            </p>
            <div className="flex flex-wrap gap-2">
                <Button
                    variant="outline"
                    onClick={() => setShowAccounts((value) => !value)}
                >
                    {showAccounts
                        ? 'Ocultar coincidencias'
                        : 'Mostrar coincidencias'}
                </Button>
                <Button
                    variant="outline"
                    disabled={loading}
                    onClick={() => setRevision((value) => value + 1)}
                >
                    Actualizar revisión
                </Button>
            </div>
            {loading && <p role="status">Consultando coincidencias…</p>}
            {error && (
                <p role="alert" className="text-destructive text-sm">
                    {error}
                </p>
            )}
            {showAccounts && page && !loading && (
                <>
                    <div className="overflow-x-auto">
                        <table className="w-full text-left text-sm">
                            <thead>
                                <tr>
                                    <th className="p-2">Cuenta 1</th>
                                    <th className="p-2">Cuenta 2</th>
                                    <th className="p-2">Coincidencia</th>
                                </tr>
                            </thead>
                            <tbody>
                                {page.candidates.map((candidate) => (
                                    <tr
                                        key={candidate.group}
                                        className="border-t align-top"
                                    >
                                        {[candidate.a, candidate.b].map(
                                            (account, index) => (
                                                <td
                                                    key={index}
                                                    className="p-2 break-all"
                                                >
                                                    <p>{account.name}</p>
                                                    <p>{account.email}</p>
                                                    <p className="text-muted-foreground text-xs">
                                                        {account.source}
                                                    </p>
                                                </td>
                                            ),
                                        )}
                                        <td className="p-2">
                                            <p>
                                                {confidenceLabel(
                                                    candidate.confidence,
                                                )}
                                            </p>
                                            <p className="text-muted-foreground text-xs">
                                                {candidate.group}
                                            </p>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    <div className="flex items-center gap-3 text-sm">
                        <Button
                            variant="outline"
                            disabled={offset === 0}
                            onClick={() =>
                                setOffset((value) => Math.max(0, value - 20))
                            }
                        >
                            Anterior
                        </Button>
                        <span>
                            {offset + 1}–{Math.min(offset + 20, page.total)} de{' '}
                            {page.total.toLocaleString('es-CO')}
                        </span>
                        <Button
                            variant="outline"
                            disabled={offset + 20 >= page.total}
                            onClick={() => setOffset((value) => value + 20)}
                        >
                            Siguiente
                        </Button>
                    </div>
                </>
            )}
            <form
                className="space-y-3 border-t pt-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    form.post(
                        `/projects/${projectUuid}/executions/${executionUuid}/conflicts/${conflict.id}/answers`,
                        {
                            headers: { 'Idempotency-Key': key },
                            preserveScroll: true,
                        },
                    );
                }}
            >
                <Label htmlFor={`fuzzy-reason-${conflict.id}`}>
                    Motivo para conservar todas las cuentas
                </Label>
                <Input
                    id={`fuzzy-reason-${conflict.id}`}
                    value={form.data.justification}
                    maxLength={500}
                    onChange={(event) =>
                        form.setData('justification', event.target.value)
                    }
                />
                <label className="flex items-start gap-2 text-sm">
                    <input
                        type="checkbox"
                        checked={form.data.confirm}
                        onChange={(event) =>
                            form.setData('confirm', event.target.checked)
                        }
                    />
                    Confirmo conservar todas estas coincidencias sin nuevas
                    fusiones ni exclusiones, incluidas las páginas que no están
                    abiertas.
                </label>
                {Object.values(form.errors).map((message, index) => (
                    <p
                        key={index}
                        role="alert"
                        className="text-destructive text-sm"
                    >
                        {message}
                    </p>
                ))}
                <Button
                    disabled={
                        disabled ||
                        loading ||
                        !!error ||
                        !page ||
                        form.processing ||
                        !form.data.confirm ||
                        form.data.justification.trim().length < 3
                    }
                    type="submit"
                >
                    {form.processing
                        ? 'Registrando revisión…'
                        : 'Conservar todas sin unir y continuar'}
                </Button>
            </form>
        </div>
    );
}
