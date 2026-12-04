import { router, useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type ReviewPage = {
    snapshot: string;
    total: number;
    blocking: number;
    email_blocking?: number;
    profile_blocking?: number;
    missing_firstname?: number;
    missing_lastname?: number;
    pending_relink: number;
    technical_pending: number;
    filtered_total: number;
    offset: number;
    can_keep_all: boolean;
    items: {
        fingerprint: string;
        type: string;
        status: string;
        missing_fields?: string[];
        accounts: {
            key: string;
            name?: string;
            username?: string;
            email?: string;
        }[];
    }[];
};

export function IdentityBlockerReview({
    projectUuid,
    executionUuid,
    conflict,
    disabled,
}: {
    projectUuid: string;
    executionUuid: string;
    conflict: { id: number; version: number; type: string };
    disabled: boolean;
}) {
    const url = `/projects/${projectUuid}/executions/${executionUuid}/conflicts/${conflict.id}/identity-review`;
    const [page, setPage] = useState<ReviewPage | null>(null);
    const [view, setView] = useState('blocking');
    const [offset, setOffset] = useState(0);
    const [revision, setRevision] = useState(0);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');
    const [showAccounts, setShowAccounts] = useState(true);
    const [key] = useState(() => crypto.randomUUID());
    const form = useForm({
        snapshot: '',
        mode: 'KEEP_ALL',
        allow_technical: false,
        allow_profile: false,
        justification: '',
        confirm: false,
        conflict_version: conflict.version,
    });
    const legacy = conflict.type !== 'IDENTITY_BLOCKERS';

    useEffect(() => {
        if (legacy) return;
        const abort = new AbortController();
        setLoading(true);
        setError('');
        fetch(`${url}?view=${view}&offset=${offset}`, {
            headers: { Accept: 'application/json' },
            signal: abort.signal,
        })
            .then(async (response) => {
                const result = await response.json();
                if (!response.ok)
                    throw new Error(
                        result.message ?? 'No se pudo cargar la revisión.',
                    );
                return result as ReviewPage;
            })
            .then((result) => {
                setPage(result);
                form.setData('snapshot', result.snapshot);
            })
            .catch((reason) => {
                if (reason.name !== 'AbortError') setError(reason.message);
            })
            .finally(() => {
                if (!abort.signal.aborted) setLoading(false);
            });
        return () => abort.abort();
        // The form must not reload a remote page when an answer changes.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [url, view, offset, legacy, revision]);

    if (legacy)
        return (
            <div className="space-y-3 rounded-lg border p-4">
                <p className="font-medium">
                    Revisar cuentas antes de continuar
                </p>
                <p className="text-muted-foreground text-sm">
                    Consulte aquí las cuentas pendientes y el motivo de los
                    bloqueos. Puede conservarlas sin unirlas y aprobar correos
                    técnicos cuando falte un correo válido.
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
                    Abrir revisión de cuentas
                </Button>
            </div>
        );

    return (
        <div className="space-y-4 rounded-lg border p-4">
            <div>
                <h3 className="font-medium">
                    Revisión de datos de las cuentas
                </h3>
                <p className="text-muted-foreground text-sm">
                    Las cuentas pendientes se conservan por separado. Esta
                    acción no fusiona ni excluye usuarios.
                </p>
            </div>
            {page && (
                <p className="text-sm">
                    <strong>{page.blocking} bloqueos</strong> ·{' '}
                    {page.pending_relink.toLocaleString('es-CO')} cuentas
                    pendientes de vinculación ·{' '}
                    {page.total.toLocaleString('es-CO')} incidencias en total.
                </p>
            )}
            {page && (page.profile_blocking ?? 0) > 0 && (
                <div className="rounded-lg border border-amber-400 p-3 text-sm">
                    <p className="font-medium">
                        Nombres incompletos en el origen
                    </p>
                    <p>
                        {page.missing_lastname} cuentas no tienen apellido y{' '}
                        {page.missing_firstname} tampoco tienen nombre. Sólo con
                        su aprobación se usarán «Apellido pendiente» y «Nombre
                        pendiente» en los campos vacíos. Los datos originales se
                        conservan y las cuentas deberán revisarse manualmente.
                    </p>
                </div>
            )}
            <Button
                variant="outline"
                onClick={() => setShowAccounts((value) => !value)}
            >
                {showAccounts ? 'Ocultar cuentas' : 'Mostrar cuentas afectadas'}
            </Button>
            {showAccounts && (
                <>
                    <div
                        className="flex flex-wrap gap-2"
                        aria-label="Filtrar revisión de cuentas"
                    >
                        {[
                            ['blocking', 'Bloqueos'],
                            ['pending', 'Pendientes de vinculación'],
                            ['all', 'Todas'],
                        ].map(([value, label]) => (
                            <Button
                                key={value}
                                variant={view === value ? 'default' : 'outline'}
                                disabled={loading}
                                onClick={() => {
                                    setView(value);
                                    setOffset(0);
                                }}
                            >
                                {label}
                            </Button>
                        ))}
                        <Button
                            variant="outline"
                            disabled={loading}
                            onClick={() => setRevision((value) => value + 1)}
                        >
                            Actualizar cuentas
                        </Button>
                    </div>
                </>
            )}
            {loading && (
                <p role="status" className="text-sm">
                    Consultando las cuentas del destino…
                </p>
            )}
            {error && (
                <p role="alert" className="text-destructive text-sm">
                    {error}
                </p>
            )}
            {page && !loading && (
                <>
                    {showAccounts && (
                        <>
                            <div className="overflow-x-auto">
                                <table className="w-full text-left text-sm">
                                    <thead>
                                        <tr className="border-b">
                                            <th className="p-2">
                                                Cuenta de origen
                                            </th>
                                            <th className="p-2">
                                                Usuario y correo original
                                            </th>
                                            <th className="p-2">
                                                Motivo / acción
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {page.items.map((item) => (
                                            <tr
                                                key={item.fingerprint}
                                                className="border-b align-top"
                                            >
                                                <td className="p-2">
                                                    {item.accounts.map(
                                                        (account) => (
                                                            <div
                                                                key={
                                                                    account.key
                                                                }
                                                            >
                                                                {account.name ||
                                                                    account.key}
                                                                <div className="text-muted-foreground text-xs">
                                                                    {
                                                                        account.key
                                                                    }
                                                                </div>
                                                            </div>
                                                        ),
                                                    )}
                                                </td>
                                                <td className="p-2 break-all">
                                                    {item.accounts.map(
                                                        (account) => (
                                                            <div
                                                                key={
                                                                    account.key
                                                                }
                                                            >
                                                                {
                                                                    account.username
                                                                }
                                                                <div>
                                                                    {account.email ||
                                                                        'Sin correo'}
                                                                </div>
                                                            </div>
                                                        ),
                                                    )}
                                                </td>
                                                <td className="p-2">
                                                    {item.type ===
                                                    'EMAIL_NORMALIZATION_INVALID'
                                                        ? 'Correo inválido: requiere aprobación de un correo técnico no entregable.'
                                                        : item.type ===
                                                            'MISSING_REQUIRED_PROFILE_FIELDS'
                                                          ? `Faltan datos obligatorios: ${(item.missing_fields ?? []).map((field) => (field === 'firstname' ? 'nombre' : 'apellido')).join(', ')}. Se propone una etiqueta técnica pendiente de revisión.`
                                                          : item.status ===
                                                              'pending_relink'
                                                            ? 'Sin identidad verificada: se conserva separada, sin vínculo Google.'
                                                            : item.type}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                                {page.items.length === 0 && (
                                    <p className="py-4 text-sm">
                                        No hay cuentas en este filtro.
                                    </p>
                                )}
                            </div>
                            <div className="flex items-center gap-3 text-sm">
                                <Button
                                    variant="outline"
                                    disabled={offset === 0}
                                    onClick={() =>
                                        setOffset((value) =>
                                            Math.max(0, value - 10),
                                        )
                                    }
                                >
                                    Anterior
                                </Button>
                                <span>
                                    {page.filtered_total === 0 ? 0 : offset + 1}
                                    –
                                    {Math.min(offset + 10, page.filtered_total)}{' '}
                                    de{' '}
                                    {page.filtered_total.toLocaleString(
                                        'es-CO',
                                    )}
                                </span>
                                <Button
                                    variant="outline"
                                    disabled={
                                        offset + 10 >= page.filtered_total
                                    }
                                    onClick={() =>
                                        setOffset((value) => value + 10)
                                    }
                                >
                                    Siguiente
                                </Button>
                            </div>
                        </>
                    )}
                    {((page.email_blocking ?? page.blocking) > 0 ||
                        page.technical_pending > 0) && (
                        <div className="rounded-lg border border-amber-400 p-3 text-sm">
                            <p className="font-medium">
                                Correo técnico pendiente de revisión manual
                            </p>
                            <p>
                                Se conserva una dirección única
                                «pending-…@example.invalid». No recibe mensajes
                                ni permite vincular esa cuenta con Google. El
                                correo original permanece en el inventario y la
                                decisión queda auditada. Después deberá
                                revisarse y, si corresponde, vincularse
                                manualmente.
                            </p>
                        </div>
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
                        <div className="space-y-1">
                            <Label htmlFor={`identity-reason-${conflict.id}`}>
                                Motivo de la decisión
                            </Label>
                            <Input
                                id={`identity-reason-${conflict.id}`}
                                value={form.data.justification}
                                maxLength={500}
                                onChange={(event) =>
                                    form.setData(
                                        'justification',
                                        event.target.value,
                                    )
                                }
                                placeholder="Motivo para conservar las cuentas por separado"
                            />
                        </div>
                        {(page.email_blocking ?? page.blocking) > 0 && (
                            <label className="flex items-start gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    checked={form.data.allow_technical}
                                    onChange={(event) =>
                                        form.setData(
                                            'allow_technical',
                                            event.target.checked,
                                        )
                                    }
                                />
                                Autorizo los correos técnicos no entregables
                                para las cuentas con correo inválido; quedan
                                pendientes de vinculación manual.
                            </label>
                        )}
                        {(page.profile_blocking ?? 0) > 0 && (
                            <label className="flex items-start gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    checked={form.data.allow_profile}
                                    onChange={(event) =>
                                        form.setData(
                                            'allow_profile',
                                            event.target.checked,
                                        )
                                    }
                                />
                                Autorizo «Nombre pendiente» y «Apellido
                                pendiente» únicamente en los campos vacíos,
                                conservando los datos originales para revisión
                                manual.
                            </label>
                        )}
                        <label className="flex items-start gap-2 text-sm">
                            <input
                                type="checkbox"
                                checked={form.data.confirm}
                                onChange={(event) =>
                                    form.setData(
                                        'confirm',
                                        event.target.checked,
                                    )
                                }
                            />
                            Confirmo conservar todas las cuentas de esta
                            revisión, sin fusionarlas ni excluirlas.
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
                        {!page.can_keep_all && (
                            <p
                                role="alert"
                                className="text-destructive text-sm"
                            >
                                Hay bloqueos que requieren decisiones
                                individuales; conservar todas no puede
                                resolverlos automáticamente.
                            </p>
                        )}
                        <Button
                            type="submit"
                            disabled={
                                disabled ||
                                loading ||
                                !!error ||
                                form.processing ||
                                !page.can_keep_all ||
                                !form.data.confirm ||
                                form.data.justification.trim().length < 3 ||
                                ((page.email_blocking ?? page.blocking) > 0 &&
                                    !form.data.allow_technical) ||
                                ((page.profile_blocking ?? 0) > 0 &&
                                    !form.data.allow_profile)
                            }
                        >
                            {form.processing
                                ? 'Registrando decisiones…'
                                : 'Conservar cuentas y continuar'}
                        </Button>
                    </form>
                </>
            )}
        </div>
    );
}
