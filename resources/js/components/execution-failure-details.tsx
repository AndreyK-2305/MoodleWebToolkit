import { router } from '@inertiajs/react';
import { CircleAlert, RefreshCw } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';

export type ExecutionFailure = {
    code: string;
    title: string;
    message: string;
    recommendation: string;
    stage: string | null;
    exit_code: number | null;
    operation_uuid: string | null;
    occurred_at: string | null;
    technical_detail: string;
};

export function ExecutionFailureDetails({
    failure,
    refreshUrl,
}: {
    failure: ExecutionFailure | null | undefined;
    refreshUrl?: string;
}) {
    const [open, setOpen] = useState(false);
    const [refreshing, setRefreshing] = useState(false);
    if (!failure) return null;

    return (
        <>
            <Button variant="outline" onClick={() => setOpen(true)}>
                <CircleAlert /> Ver motivo del fallo
            </Button>
            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="max-h-[85vh] overflow-y-auto sm:max-w-xl">
                    <DialogHeader>
                        <DialogTitle>{failure.title}</DialogTitle>
                        <DialogDescription>{failure.message}</DialogDescription>
                    </DialogHeader>
                    <dl className="text-muted-foreground space-y-1 text-sm">
                        {failure.stage && (
                            <div>
                                <dt className="inline font-medium">Etapa: </dt>
                                <dd className="inline">{failure.stage}</dd>
                            </div>
                        )}
                        {failure.occurred_at && (
                            <div>
                                <dt className="inline font-medium">
                                    Ocurrió:{' '}
                                </dt>
                                <dd className="inline">
                                    {new Date(
                                        failure.occurred_at,
                                    ).toLocaleString()}
                                </dd>
                            </div>
                        )}
                    </dl>
                    {refreshUrl && (
                        <Button
                            variant="outline"
                            disabled={refreshing}
                            onClick={() => {
                                setRefreshing(true);
                                router.post(
                                    refreshUrl,
                                    {},
                                    {
                                        preserveScroll: true,
                                        onFinish: () => setRefreshing(false),
                                    },
                                );
                            }}
                        >
                            <RefreshCw
                                className={refreshing ? 'animate-spin' : ''}
                            />
                            Actualizar diagnóstico del servidor
                        </Button>
                    )}
                    <div className="space-y-2 rounded-md border p-4">
                        <h3 className="font-medium">
                            Qué hacer antes de reintentar
                        </h3>
                        <p className="text-sm">{failure.recommendation}</p>
                    </div>
                    <details className="text-sm">
                        <summary className="cursor-pointer font-medium">
                            Detalle técnico
                        </summary>
                        <div className="mt-3 space-y-2">
                            <p>
                                Código: {failure.code}
                                {failure.exit_code !== null &&
                                    ` · Salida: ${failure.exit_code}`}
                            </p>
                            {failure.operation_uuid && (
                                <p className="break-all">
                                    Operación: {failure.operation_uuid}
                                </p>
                            )}
                            <pre className="bg-muted rounded-md p-3 text-xs break-words whitespace-pre-wrap">
                                {failure.technical_detail ||
                                    'El intento no dejó un mensaje técnico adicional.'}
                            </pre>
                        </div>
                    </details>
                </DialogContent>
            </Dialog>
        </>
    );
}
