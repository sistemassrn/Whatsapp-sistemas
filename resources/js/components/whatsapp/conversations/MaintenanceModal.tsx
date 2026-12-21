import { X } from 'lucide-react';
import { type FormEvent, useEffect, useRef, useState } from 'react';
import { useCloseOnOutsidePointer } from './hooks/useCloseOnOutsidePointer';
import { useEscapeClose } from './hooks/useEscapeClose';
import type { MaintenanceInfo } from './types';

export function MaintenanceModal({
    maintenance,
    isRunning,
    isBusy,
    statusError,
    cancelling,
    syncing,
    disconnecting,
    loggingOut,
    onClose,
    onSync,
    onCancel,
    onDisconnect,
    onLogout,
}: {
    maintenance: MaintenanceInfo;
    isRunning: boolean;
    isBusy: boolean;
    statusError: boolean;
    cancelling: boolean;
    syncing: boolean;
    disconnecting: boolean;
    loggingOut: boolean;
    onClose: () => void;
    onSync: (event: FormEvent<HTMLFormElement>) => void;
    onCancel: () => void;
    onDisconnect: (event: FormEvent<HTMLFormElement>) => void;
    onLogout: (event: FormEvent<HTMLFormElement>) => void;
}) {
    const modalRef = useRef<HTMLDivElement>(null);
    const [now, setNow] = useState(Date.now());

    useEffect(() => {
        if (!isBusy) {
            return;
        }

        const timer = window.setInterval(() => setNow(Date.now()), 1000);

        return () => window.clearInterval(timer);
    }, [isBusy]);

    useCloseOnOutsidePointer(modalRef, true, onClose);
    useEscapeClose(onClose);
    const elapsedSeconds = maintenance.started_at
        ? Math.max(
              0,
              Math.floor(
                  (now - new Date(maintenance.started_at).getTime()) / 1000,
              ),
          )
        : null;
    const durationSeconds =
        maintenance.duration_seconds ?? (isBusy ? elapsedSeconds : null);

    return (
        <div
            className="fixed inset-0 z-40 flex items-center justify-center bg-black/45 p-4"
            role="presentation"
        >
            <section
                ref={modalRef}
                className="app-surface w-full max-w-lg rounded-3xl border p-5 shadow-2xl shadow-black/30"
                role="dialog"
                aria-modal="true"
                aria-labelledby="maintenance-title"
            >
                <header className="flex items-start justify-between gap-4">
                    <div>
                        <h2
                            id="maintenance-title"
                            className="text-lg font-semibold"
                        >
                            Sincronización
                        </h2>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        className="app-button-secondary grid size-9 place-items-center rounded-full transition"
                        aria-label="Cerrar sincronización"
                    >
                        <X className="size-4" />
                    </button>
                </header>

                <div className="mt-5 space-y-2 rounded-2xl border border-(--app-border) bg-(--app-surface-soft) p-4 text-sm leading-6">
                    <p
                        className={
                            isRunning
                                ? 'font-medium text-green-600 dark:text-green-300'
                                : 'font-medium'
                        }
                    >
                        {statusError && isBusy
                            ? 'No se puede confirmar si la sincronización sigue activa.'
                            : maintenanceStatusDescription(maintenance)}
                    </p>
                    <p>{maintenance.scheduler}</p>
                    <p>Tipo: {maintenanceReasonLabel(maintenance.reason)}</p>
                    {maintenance.phase ? (
                        <p>Etapa: {maintenance.phase}</p>
                    ) : null}
                    {maintenance.heartbeat_at ? (
                        <p className="app-muted">
                            Último avance:{' '}
                            {formatMaintenanceDateTime(
                                maintenance.heartbeat_at,
                            )}
                        </p>
                    ) : null}
                    {/* <p>{maintenance.requested_at ? `Solicitado el ${formatMaintenanceDateTime(maintenance.requested_at)}` : 'Todavía no hay fecha de solicitud registrada.'}</p> */}
                    <p>
                        {maintenance.started_at
                            ? `Comenzó el ${formatMaintenanceDateTime(maintenance.started_at)}`
                            : 'Todavía no hay fecha de inicio registrada.'}
                    </p>
                    <p>
                        {maintenance.finished_at
                            ? `Finalizó el ${formatMaintenanceDateTime(maintenance.finished_at)}`
                            : 'Todavía no hay fecha de finalización registrada.'}
                    </p>
                    <p>
                        {durationSeconds !== null
                            ? `Duración: ${formatDuration(durationSeconds)}`
                            : isBusy
                              ? 'Duración pendiente.'
                              : 'Duración no disponible.'}
                    </p>
                    {/* <p className="app-muted">La recuperación de mutimedia cubre las últimas {maintenance.retry_media_window_hours} h y respeta un cooldown de {maintenance.retry_media_cooldown_hours} h por mensaje.</p> */}
                </div>

                {statusError ? (
                    <p className="mt-3 text-sm text-(--app-danger)">
                        No se pudo confirmar el estado actual. Se reintentará
                        automáticamente.
                    </p>
                ) : null}

                {maintenance.error ? (
                    <div className="mt-4 rounded-2xl border border-red-500/30 bg-red-500/10 p-4 text-sm text-red-700 dark:text-red-200">
                        <p className="font-semibold">Último error</p>
                        <p className="mt-1 max-h-28 overflow-auto leading-5 whitespace-pre-wrap">
                            {maintenance.error}
                        </p>
                    </div>
                ) : null}

                {isBusy &&
                maintenance.run_id &&
                maintenance.status !== 'cancelling' ? (
                    <button
                        type="button"
                        onClick={onCancel}
                        disabled={cancelling}
                        className="app-button-secondary mt-4 w-full rounded-xl border px-4 py-2 text-sm font-semibold disabled:opacity-60"
                    >
                        {cancelling
                            ? 'Solicitando cancelación...'
                            : 'Cancelar sincronización'}
                    </button>
                ) : null}
                {isBusy && !maintenance.run_id ? (
                    <p className="app-muted mt-3 text-xs">
                        Esta sincronización empezó antes de la actualización. Si
                        dejó de ejecutarse, se marcará como fallida
                        automáticamente.
                    </p>
                ) : null}

                <div className="mt-5 grid gap-2 sm:grid-cols-3">
                    <form onSubmit={onSync}>
                        <button
                            type="submit"
                            disabled={syncing || isBusy}
                            className="app-button-primary w-full rounded-xl px-4 py-3 text-sm font-semibold transition disabled:cursor-not-allowed disabled:opacity-60"
                        >
                            {maintenance.status === 'queued'
                                ? 'Esperando...'
                                : maintenance.status === 'cancelling'
                                  ? 'Cancelando...'
                                  : isRunning
                                    ? 'Sincronizando...'
                                    : 'Sincronizar'}
                        </button>
                    </form>
                    <form onSubmit={onDisconnect}>
                        <button
                            type="submit"
                            disabled={disconnecting}
                            className="app-button w-full rounded-xl border px-4 py-3 text-sm font-semibold transition disabled:cursor-not-allowed disabled:opacity-60"
                        >
                            Cambiar cuenta
                        </button>
                    </form>
                    <form onSubmit={onLogout}>
                        <button
                            type="submit"
                            disabled={loggingOut}
                            className="app-button-danger w-full rounded-xl border px-4 py-3 text-sm font-semibold transition disabled:cursor-not-allowed disabled:opacity-60"
                        >
                            Cerrar sesión
                        </button>
                    </form>
                </div>
            </section>
        </div>
    );
}

function maintenanceStatusDescription(maintenance: MaintenanceInfo): string {
    if (maintenance.status === 'queued') {
        return maintenance.requested_at
            ? `La sincronización fue solicitada el ${formatMaintenanceDateTime(maintenance.requested_at)} y está esperando ejecución.`
            : 'La sincronización fue solicitada y está esperando ejecución.';
    }

    if (maintenance.status === 'running') {
        return maintenance.started_at
            ? `La sincronización empezó el ${formatMaintenanceDateTime(maintenance.started_at)} y sigue en curso.`
            : 'La sincronización está en curso.';
    }

    if (maintenance.status === 'cancelling') {
        return 'Cancelación solicitada. Se detendrá al terminar el paso actual.';
    }

    if (maintenance.status === 'cancelled') {
        return 'La última sincronización fue cancelada.';
    }

    if (maintenance.status === 'success') {
        return 'La última sincronización finalizó correctamente.';
    }

    if (maintenance.status === 'failed') {
        return maintenance.error
            ? 'La última sincronización falló o fue interrumpida.'
            : 'La última sincronización falló.';
    }

    return 'Todavía no hay sincronizaciones registradas.';
}

function maintenanceReasonLabel(reason: string | null): string {
    if (reason === 'manual') {
        return 'Manual';
    }

    if (reason === 'scheduled') {
        return 'Programado';
    }

    if (reason === 'openwa_recovered') {
        return 'Recuperación OpenWA';
    }

    return 'Sin registro';
}

function formatDuration(seconds: number): string {
    if (seconds < 60) {
        return `${seconds} s`;
    }

    const minutes = Math.floor(seconds / 60);
    const remainingSeconds = seconds % 60;

    if (remainingSeconds === 0) {
        return `${minutes} min`;
    }

    return `${minutes} min ${remainingSeconds} s`;
}

function formatMaintenanceDateTime(value: string): string {
    const date = new Date(value);

    if (Number.isNaN(date.getTime())) {
        return value;
    }

    const formattedDate = formatDate(value, {
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
    });

    const formattedTime = formatTime(value, true);

    return `${formattedDate}, a las ${formattedTime}`;
}

function formatDate(
    value: string,
    options: Intl.DateTimeFormatOptions,
): string {
    const date = new Date(value);

    if (Number.isNaN(date.getTime())) {
        return value;
    }

    return date.toLocaleDateString('es-AR', options);
}

function formatTime(value: string, includeSeconds = false): string {
    if (!value) {
        return '';
    }

    const date = new Date(value);

    if (Number.isNaN(date.getTime())) {
        return value;
    }

    return date.toLocaleTimeString('es-AR', {
        hour: 'numeric',
        minute: '2-digit',
        second: includeSeconds ? '2-digit' : undefined,
        hour12: true,
    });
}
