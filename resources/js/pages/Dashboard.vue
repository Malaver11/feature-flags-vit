<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    AlertTriangle,
    Archive,
    CalendarX2,
    CheckCircle2,
    Clock,
    DatabaseBackup,
    PowerOff,
    TriangleAlert,
    UserLock,
    WifiOff,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import { Badge } from '@/components/ui/badge';
import { dashboard } from '@/routes';
import { index as applicationsIndex } from '@/routes/applications';
import { index as auditIndex } from '@/routes/audit';
import { index as backupsIndex } from '@/routes/backups';
import { index as errorsIndex } from '@/routes/errors';
import { index as flagsIndex } from '@/routes/flags';

// ---- Tipos: la forma de los datos que manda DashboardController ----
type EnvironmentData = { key: string; name: string };
type Alerts = {
    pending: {
        key: string;
        name: string;
        since: string | null;
        can_approve: boolean;
    }[];
    silent: { key: string; name: string; last_seen: string | null }[];
    modules_off: {
        application_key: string;
        application: string;
        name: string;
        key: string;
        since: string | null;
    }[];
    unused: {
        application_key: string;
        application: string;
        flags: { key: string; name: string; last_used: string | null }[];
    }[];
    // Flags temporales cuya fecha de caducidad ya llegó.
    expired: {
        application_key: string;
        application: string;
        key: string;
        name: string;
        expires_on: string; // "1 dic 2026"
        ago: string; // "hoy", "hace 3 días"
    }[];
    backup: { last: string | null } | null; // solo Admin: copia vieja o ninguna
    // Admin y Developer: errores abiertos con actividad en las últimas 24 h.
    errors: {
        count: number;
        portal: number;
        api: number;
        manual: number;
        latest: string;
    } | null;
    silent_after_hours: number;
    unused_after_days: number;
};
type AppSummary = {
    key: string;
    name: string;
    status: 'pending' | 'approved';
    last_seen: string | null;
    flags: number;
    environments: { key: string; on: number; total: number }[];
    // Consultas al portal (su tráfico), sumando ambientes.
    requests: {
        period: number;
        today: number;
        per_day: { label: string; total: number }[];
    };
};
type Activity = {
    recent: {
        id: number;
        user: string;
        feature: string;
        application: string;
        environment: string;
        result: 'applied' | 'denied';
        from: boolean | null;
        to: boolean | null;
        reason: string | null;
        when: string;
    }[];
    editing: {
        by: string | null;
        feature: string;
        application: string;
        environment: string;
    }[];
    denied_week: number;
    applied_period: number;
    per_day: { date: string; label: string; total: number }[];
    chart_days: number;
};

const props = defineProps<{
    environments: EnvironmentData[];
    alerts: Alerts;
    applications: AppSummary[];
    activity: Activity;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Dashboard', href: dashboard() }],
    },
});

const alertCount = computed(
    () =>
        props.alerts.pending.length +
        props.alerts.silent.length +
        props.alerts.modules_off.length +
        props.alerts.unused.length +
        props.alerts.expired.length +
        (props.alerts.errors ? 1 : 0) +
        (props.alerts.backup ? 1 : 0),
);

const connected = computed(
    () => props.applications.filter((app) => app.status === 'approved').length,
);

const envName = (key: string) =>
    props.environments.find((env) => env.key === key)?.name ?? key;

// ---------------- Gráfico: cambios por día ----------------

// Tope del eje: un número "redondo" por encima del máximo (mínimo 4).
const chartMax = computed(() => {
    const max = Math.max(...props.activity.per_day.map((d) => d.total), 0);

    if (max <= 4) {
        return 4;
    }

    const step = 10 ** Math.floor(Math.log10(max));

    return Math.ceil(max / step) * step;
});

// Columna bajo el puntero (o con el foco del teclado).
const hovered = ref<number | null>(null);
const hoveredDay = computed(() =>
    hovered.value === null ? null : props.activity.per_day[hovered.value],
);

const showTable = ref(false);

// 1234 -> "1234", 12900 -> "12.9 mil"
const formatNumber = (value: number) =>
    new Intl.NumberFormat('es', { notation: 'compact' }).format(value);

// Alto de cada columna del minigráfico; los días sin consultas, una línea mínima.
function sparkHeight(total: number, days: { total: number }[]): number {
    const max = Math.max(...days.map((d) => d.total), 1);

    return total === 0 ? 4 : Math.max(10, (total / max) * 100);
}

function changeLabel(from: boolean | null, to: boolean | null): string {
    const text = (value: boolean | null) =>
        value === null ? '—' : value ? 'ON' : 'OFF';

    return `${text(from)} → ${text(to)}`;
}
</script>

<template>
    <Head title="Dashboard" />

    <div class="flex flex-col gap-6 p-4">
        <!-- Cifras -->
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <div class="rounded-xl border p-4">
                <p class="text-sm text-muted-foreground">
                    Cambios en {{ activity.chart_days }} días
                </p>
                <p class="mt-1 text-3xl font-semibold">
                    {{ activity.applied_period }}
                </p>
            </div>
            <div class="rounded-xl border p-4">
                <p class="text-sm text-muted-foreground">
                    Intentos rechazados esta semana
                </p>
                <p class="mt-1 text-3xl font-semibold">
                    {{ activity.denied_week }}
                </p>
            </div>
            <div class="rounded-xl border p-4">
                <p class="text-sm text-muted-foreground">
                    Aplicaciones conectadas
                </p>
                <p class="mt-1 text-3xl font-semibold">
                    {{ connected }}
                    <span class="text-base font-normal text-muted-foreground"
                        >de {{ applications.length }}</span
                    >
                </p>
            </div>
            <div class="rounded-xl border p-4">
                <p class="text-sm text-muted-foreground">
                    Flags en edición ahora
                </p>
                <p class="mt-1 text-3xl font-semibold">
                    {{ activity.editing.length }}
                </p>
            </div>
        </div>

        <!-- Alertas -->
        <section class="rounded-xl border p-4">
            <h2 class="flex items-center gap-2 font-semibold">
                Alertas
                <Badge v-if="alertCount" variant="destructive">{{
                    alertCount
                }}</Badge>
            </h2>

            <p
                v-if="alertCount === 0"
                class="mt-3 flex items-center gap-2 text-sm text-muted-foreground"
            >
                <CheckCircle2 class="size-4 text-emerald-600" />
                Todo en orden: no hay errores recientes ni aplicaciones
                pendientes, todas se conectan, no hay módulos apagados en
                producción ni flags sin uso.
            </p>

            <ul v-else class="mt-3 grid gap-2 text-sm">
                <li
                    v-if="alerts.errors"
                    class="flex flex-wrap items-center gap-2 rounded-md border border-red-300 bg-red-50 px-3 py-2 dark:border-red-900 dark:bg-red-950/40"
                >
                    <TriangleAlert class="size-4 shrink-0 text-red-600" />
                    <span>
                        <strong>{{ alerts.errors.count }}</strong>
                        {{
                            alerts.errors.count === 1
                                ? 'error abierto'
                                : 'errores abiertos'
                        }}
                        en las últimas 24 h ({{ alerts.errors.portal }} del
                        portal, {{ alerts.errors.api }} de sistemas conectados,
                        {{ alerts.errors.manual }} reportados por usuarios). El
                        último:
                        <span class="italic">{{ alerts.errors.latest }}</span>
                    </span>
                    <Link
                        :href="errorsIndex()"
                        class="ml-auto font-medium text-primary hover:underline"
                    >
                        Ver errores
                    </Link>
                </li>

                <li
                    v-if="alerts.backup"
                    class="flex flex-wrap items-center gap-2 rounded-md border border-red-300 bg-red-50 px-3 py-2 dark:border-red-900 dark:bg-red-950/40"
                >
                    <DatabaseBackup class="size-4 shrink-0 text-red-600" />
                    <span>
                        <template v-if="alerts.backup.last">
                            La última copia de seguridad del portal es de
                            {{ alerts.backup.last }}.</template
                        >
                        <template v-else>
                            No hay ninguna copia de seguridad del
                            portal.</template
                        >
                        Hazla en
                        <Link
                            :href="backupsIndex()"
                            class="font-medium underline underline-offset-4"
                            >Copias de seguridad</Link
                        >, donde también puedes cambiar a qué hora se hace la
                        diaria (solo se hace si el portal está encendido).
                    </span>
                </li>

                <li
                    v-for="app in alerts.pending"
                    :key="`p-${app.key}`"
                    class="flex flex-wrap items-center gap-2 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 dark:border-amber-900 dark:bg-amber-950/40"
                >
                    <Clock class="size-4 shrink-0 text-amber-600" />
                    <span>
                        <strong>{{ app.name }}</strong> está pendiente de
                        aprobación<span v-if="app.since">
                            (desde {{ app.since }})</span
                        >: mientras tanto usa sus valores por defecto.
                    </span>
                    <Link
                        :href="applicationsIndex()"
                        class="ml-auto font-medium text-primary hover:underline"
                    >
                        {{ app.can_approve ? 'Aprobar' : 'Ver' }}
                    </Link>
                </li>

                <li
                    v-for="app in alerts.silent"
                    :key="`s-${app.key}`"
                    class="flex flex-wrap items-center gap-2 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 dark:border-amber-900 dark:bg-amber-950/40"
                >
                    <WifiOff class="size-4 shrink-0 text-amber-600" />
                    <span>
                        <strong>{{ app.name }}</strong>
                        <template v-if="app.last_seen">
                            no se conecta desde {{ app.last_seen }}.</template
                        >
                        <template v-else> nunca se ha conectado.</template>
                        Puede estar caído o sin tráfico.
                    </span>
                    <Link
                        :href="applicationsIndex()"
                        class="ml-auto font-medium text-primary hover:underline"
                    >
                        Ver
                    </Link>
                </li>

                <li
                    v-for="module in alerts.modules_off"
                    :key="`m-${module.application_key}-${module.key}`"
                    class="flex flex-wrap items-center gap-2 rounded-md border border-red-300 bg-red-50 px-3 py-2 dark:border-red-900 dark:bg-red-950/40"
                >
                    <PowerOff class="size-4 shrink-0 text-red-600" />
                    <span>
                        <strong>{{ module.name }}</strong> de
                        {{ module.application }} está apagado en producción<span
                            v-if="module.since"
                        >
                            ({{ module.since }})</span
                        >: sus usuarios ven "Función no disponible".
                    </span>
                    <Link
                        :href="
                            flagsIndex({
                                query: { app: module.application_key },
                            })
                        "
                        class="ml-auto font-medium text-primary hover:underline"
                    >
                        Ver flags
                    </Link>
                </li>

                <li
                    v-for="group in alerts.unused"
                    :key="`u-${group.application_key}`"
                    class="flex flex-wrap items-center gap-2 rounded-md border px-3 py-2"
                >
                    <Archive class="size-4 shrink-0 text-muted-foreground" />
                    <span>
                        {{ group.flags.length }}
                        {{ group.flags.length === 1 ? 'flag' : 'flags' }} de
                        <strong>{{ group.application }}</strong> sin uso en más
                        de {{ alerts.unused_after_days }} días:
                        <span class="font-mono text-xs">{{
                            group.flags.map((flag) => flag.key).join(', ')
                        }}</span>. Si ya no se usan, se pueden quitar del código
                        y archivarlos.
                    </span>
                    <Link
                        :href="
                            flagsIndex({
                                query: { app: group.application_key },
                            })
                        "
                        class="ml-auto font-medium text-primary hover:underline"
                    >
                        Ver flags
                    </Link>
                </li>

                <li
                    v-for="flag in alerts.expired"
                    :key="`e-${flag.application_key}-${flag.key}`"
                    class="flex flex-wrap items-center gap-2 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 dark:border-amber-900 dark:bg-amber-950/40"
                >
                    <CalendarX2 class="size-4 shrink-0 text-amber-600" />
                    <span>
                        <strong>{{ flag.name }}</strong> de
                        {{ flag.application }} caducó {{ flag.ago }} ({{
                            flag.expires_on
                        }}). Era temporal: quítalo del código y archívalo, o
                        cambia la fecha.
                    </span>
                    <Link
                        :href="
                            flagsIndex({
                                query: { app: flag.application_key },
                            })
                        "
                        class="ml-auto font-medium text-primary hover:underline"
                    >
                        Ver flags
                    </Link>
                </li>
            </ul>
            <p
                v-if="alerts.silent.length"
                class="mt-2 text-xs text-muted-foreground"
            >
                "No se conecta": más de {{ alerts.silent_after_hours }} horas
                sin consultar el portal.
            </p>
        </section>

        <!-- Resumen por aplicación -->
        <section>
            <h2 class="mb-3 font-semibold">Aplicaciones</h2>
            <p
                v-if="applications.length === 0"
                class="text-sm text-muted-foreground"
            >
                Aún no hay aplicaciones conectadas.
            </p>
            <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                <div
                    v-for="app in applications"
                    :key="app.key"
                    class="flex flex-col gap-3 rounded-xl border p-4"
                >
                    <div class="flex items-start justify-between gap-2">
                        <div>
                            <p class="font-semibold">{{ app.name }}</p>
                            <p class="text-xs text-muted-foreground">
                                {{ app.flags }} flag(s) ·
                                <template v-if="app.last_seen"
                                    >última conexión
                                    {{ app.last_seen }}</template
                                >
                                <template v-else
                                    >nunca se ha conectado</template
                                >
                            </p>
                        </div>
                        <Badge
                            :variant="
                                app.status === 'approved'
                                    ? 'secondary'
                                    : 'outline'
                            "
                        >
                            {{
                                app.status === 'approved'
                                    ? 'Aprobada'
                                    : 'Pendiente'
                            }}
                        </Badge>
                    </div>

                    <div v-if="app.flags" class="grid gap-2">
                        <div
                            v-for="env in app.environments"
                            :key="env.key"
                            class="grid gap-1"
                        >
                            <div class="flex justify-between text-xs">
                                <span>{{ envName(env.key) }}</span>
                                <span class="text-muted-foreground"
                                    >{{ env.on }} de
                                    {{ env.total }} encendidos</span
                                >
                            </div>
                            <!-- Medidor: relleno y pista del mismo color -->
                            <div
                                class="h-1.5 overflow-hidden rounded-full bg-chart-1/15 dark:bg-chart-1/20"
                                role="img"
                                :aria-label="`${env.on} de ${env.total} encendidos en ${envName(env.key)}`"
                            >
                                <div
                                    class="h-full rounded-full bg-chart-1"
                                    :style="{
                                        width: `${env.total ? (env.on / env.total) * 100 : 0}%`,
                                    }"
                                />
                            </div>
                        </div>
                    </div>
                    <p v-else class="text-xs text-muted-foreground">
                        Todavía no informó flags ni módulos.
                    </p>

                    <!-- Tráfico: consultas al portal por día -->
                    <div v-if="app.status === 'approved'" class="grid gap-1">
                        <div class="flex justify-between text-xs">
                            <span>Consultas al portal</span>
                            <span class="text-muted-foreground"
                                >{{ formatNumber(app.requests.period) }} en
                                {{ activity.chart_days }} días · hoy
                                {{ formatNumber(app.requests.today) }}</span
                            >
                        </div>
                        <div
                            class="flex h-8 items-end gap-px"
                            role="img"
                            :aria-label="`${app.requests.period} consultas en ${activity.chart_days} días`"
                        >
                            <span
                                v-for="(day, i) in app.requests.per_day"
                                :key="i"
                                class="flex-1 rounded-t-sm bg-chart-1"
                                :class="
                                    i === app.requests.per_day.length - 1
                                        ? ''
                                        : 'opacity-50'
                                "
                                :style="{
                                    height: `${sparkHeight(day.total, app.requests.per_day)}%`,
                                }"
                                :title="`${day.label}: ${day.total} consulta(s)`"
                            />
                        </div>
                    </div>

                    <Link
                        v-if="app.status === 'approved'"
                        :href="flagsIndex({ query: { app: app.key } })"
                        class="mt-auto text-sm font-medium text-primary hover:underline"
                    >
                        Ver sus flags
                    </Link>
                </div>
            </div>
        </section>

        <!-- Actividad -->
        <div class="grid gap-4 lg:grid-cols-2">
            <section class="rounded-xl border p-4">
                <div class="flex items-start justify-between gap-2">
                    <div>
                        <h2 class="font-semibold">Cambios por día</h2>
                        <p class="text-xs text-muted-foreground">
                            Cambios aplicados en los últimos
                            {{ activity.chart_days }} días
                        </p>
                    </div>
                    <button
                        type="button"
                        class="text-xs text-primary hover:underline"
                        @click="showTable = !showTable"
                    >
                        {{ showTable ? 'Ver gráfico' : 'Ver como tabla' }}
                    </button>
                </div>

                <!-- Tooltip: el día bajo el puntero -->
                <p class="mt-3 h-5 text-sm" aria-live="polite">
                    <template v-if="hoveredDay">
                        <strong>{{ hoveredDay.total }}</strong>
                        <span class="text-muted-foreground">
                            cambio(s) el {{ hoveredDay.label }}</span
                        >
                    </template>
                </p>

                <div v-if="!showTable" class="mt-1 flex gap-2">
                    <!-- Eje Y: solo 0 y el tope -->
                    <div
                        class="flex h-64 flex-col justify-between text-right text-xs text-muted-foreground"
                    >
                        <span>{{ chartMax }}</span>
                        <span>0</span>
                    </div>
                    <div class="flex-1">
                        <div
                            class="relative flex h-64 items-end gap-[2px] border-b border-border"
                            @mouseleave="hovered = null"
                        >
                            <!-- Línea guía del tope -->
                            <div
                                class="pointer-events-none absolute inset-x-0 top-0 border-t border-border/60"
                            />
                            <button
                                v-for="(day, i) in activity.per_day"
                                :key="day.date"
                                type="button"
                                class="flex h-full flex-1 items-end justify-center focus-visible:outline-none"
                                :aria-label="`${day.label}: ${day.total} cambio(s)`"
                                @mouseenter="hovered = i"
                                @focus="hovered = i"
                                @blur="hovered = null"
                            >
                                <span
                                    class="block w-full max-w-6 rounded-t bg-chart-1 transition-opacity"
                                    :class="
                                        hovered !== null && hovered !== i
                                            ? 'opacity-40'
                                            : ''
                                    "
                                    :style="{
                                        height: `${(day.total / chartMax) * 100}%`,
                                    }"
                                />
                            </button>
                        </div>
                        <!-- Eje X: primer, medio y último día -->
                        <div
                            class="mt-1 flex justify-between text-xs text-muted-foreground"
                        >
                            <span>{{ activity.per_day[0]?.label }}</span>
                            <span>{{
                                activity.per_day[
                                    Math.floor(activity.per_day.length / 2)
                                ]?.label
                            }}</span>
                            <span>{{ activity.per_day.at(-1)?.label }}</span>
                        </div>
                    </div>
                </div>

                <div v-else class="mt-1 max-h-48 overflow-y-auto">
                    <table class="w-full text-sm">
                        <thead class="text-left text-xs text-muted-foreground">
                            <tr>
                                <th class="py-1 font-medium">Día</th>
                                <th class="py-1 text-right font-medium">
                                    Cambios
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="day in [...activity.per_day].reverse()"
                                :key="day.date"
                                class="border-t"
                            >
                                <td class="py-1">{{ day.label }}</td>
                                <td class="py-1 text-right">{{ day.total }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="rounded-xl border p-4">
                <div class="flex items-center justify-between">
                    <h2 class="font-semibold">Actividad reciente</h2>
                    <Link
                        :href="auditIndex()"
                        class="text-xs text-primary hover:underline"
                    >
                        Ver historial
                    </Link>
                </div>

                <div
                    v-if="activity.editing.length"
                    class="mt-3 grid gap-1 rounded-md bg-muted/50 p-2 text-xs"
                >
                    <p
                        v-for="(edit, i) in activity.editing"
                        :key="i"
                        class="flex items-center gap-1"
                    >
                        <UserLock class="size-3 shrink-0" />
                        <span>
                            <strong>{{ edit.by }}</strong> está editando
                            {{ edit.feature }} ({{ edit.application }}) en
                            {{ edit.environment }}
                        </span>
                    </p>
                </div>

                <p
                    v-if="activity.recent.length === 0"
                    class="mt-3 text-sm text-muted-foreground"
                >
                    Todavía no hay cambios.
                </p>
                <ul v-else class="mt-3 grid gap-2 text-sm">
                    <li
                        v-for="log in activity.recent"
                        :key="log.id"
                        class="grid gap-0.5 border-b pb-2 last:border-b-0"
                    >
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-medium">{{ log.feature }}</span>
                            <span class="text-xs text-muted-foreground"
                                >{{ log.application }} ·
                                {{ log.environment }}</span
                            >
                            <Badge
                                v-if="log.result === 'denied'"
                                variant="destructive"
                                class="gap-1"
                            >
                                <AlertTriangle class="size-3" /> Rechazado
                            </Badge>
                            <span v-else class="text-xs">{{
                                changeLabel(log.from, log.to)
                            }}</span>
                        </div>
                        <p class="text-xs text-muted-foreground">
                            {{ log.user }} · {{ log.when
                            }}<template v-if="log.reason">
                                · "{{ log.reason }}"</template
                            >
                        </p>
                    </li>
                </ul>
            </section>
        </div>
    </div>
</template>
