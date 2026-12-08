<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import {
    CheckCheck,
    CheckCircle2,
    ChevronDown,
    ChevronRight,
    FileDown,
    MessageSquareWarning,
    Printer,
    RotateCcw,
    ServerCrash,
    Unplug,
} from '@lucide/vue';
import { computed, reactive, ref } from 'vue';
import ErrorReportController from '@/actions/App/Http/Controllers/ErrorReportController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { index as errorsIndex } from '@/routes/errors';

// ---- Datos que manda ErrorReportController@index ----
type Report = {
    id: number;
    source: 'portal' | 'api' | 'manual';
    source_label: string;
    status_code: number | null;
    message: string;
    application: string | null;
    environment: string | null;
    occurrences: number;
    first_seen_at: string;
    last_seen_at: string;
    last_seen_ago: string;
    resolved_at: string | null;
    resolved_by: string | null;
    method: string | null;
    url: string | null;
    user: string | null;
    ip_address: string | null;
    exception: string | null;
    file: string | null;
    line: number | null;
    trace: string | null;
    description: string | null; // reportes manuales: qué pasó
    can_resolve: boolean;
};
type Paginated<T> = {
    data: T[];
    current_page: number;
    last_page: number;
    total: number;
    prev_page_url: string | null;
    next_page_url: string | null;
};
type Filters = {
    state?: string;
    source?: string;
    application?: string;
    environment?: string;
    from?: string;
    to?: string;
    search?: string;
};

const props = defineProps<{
    reports: Paginated<Report>;
    filters: Filters;
    totals: { open: number; last_day: number };
    options: {
        applications: { key: string; name: string }[];
        environments: { key: string; name: string }[];
    };
    keepDays: number;
    seesAll: boolean; // false = solo ve los problemas que reportó
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Reporte', href: errorsIndex() }],
    },
});

// Copia local de los filtros, enlazada a los <select> e <input>.
const filters = reactive<Required<Filters>>({
    state: props.filters.state ?? 'open',
    source: props.filters.source ?? '',
    application: props.filters.application ?? '',
    environment: props.filters.environment ?? '',
    from: props.filters.from ?? '',
    to: props.filters.to ?? '',
    search: props.filters.search ?? '',
});

// Los filtros aplicados, sin los vacíos: para la URL, exportar e imprimir.
const query = computed(() =>
    Object.fromEntries(
        Object.entries(filters).filter(
            ([key, value]) =>
                value !== '' && !(key === 'state' && value === 'open'),
        ),
    ),
);

function applyFilters() {
    router.get(errorsIndex.url(), query.value, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
    });
}

function clearFilters() {
    Object.assign(filters, {
        state: 'open',
        source: '',
        application: '',
        environment: '',
        from: '',
        to: '',
        search: '',
    });
    applyFilters();
}

const exportUrl = computed(() =>
    ErrorReportController.export.url({ query: query.value }),
);
const printUrl = computed(() =>
    ErrorReportController.print.url({ query: query.value }),
);

// Filas desplegadas para ver el detalle (archivo, traza...).
const open = ref<Set<number>>(new Set());
function toggle(id: number) {
    const next = new Set(open.value);
    if (next.has(id)) {
        next.delete(id);
    } else {
        next.add(id);
    }
    open.value = next;
}

function resolve(report: Report) {
    router.post(
        ErrorReportController.resolve.url(report.id),
        {},
        { preserveScroll: true },
    );
}

function reopen(report: Report) {
    router.post(
        ErrorReportController.reopen.url(report.id),
        {},
        { preserveScroll: true },
    );
}

function resolveAll() {
    if (
        confirm(
            'Se marcarán como resueltos todos los errores abiertos que cumplen los filtros. ¿Seguir?',
        )
    ) {
        router.post(
            ErrorReportController.resolveAll.url({ query: query.value }),
            {},
            { preserveScroll: true },
        );
    }
}

// ---- Reportar un problema (cualquier usuario) ----
const reporting = ref(false);
const reportForm = useForm({
    title: '',
    description: '',
    application: '',
    environment: '',
    url: '',
});

function openReport() {
    reportForm.reset();
    reportForm.clearErrors();
    reporting.value = true;
}

function sendReport() {
    reportForm
        .transform((data) => ({
            ...data,
            application: data.application || null,
            environment: data.environment || null,
            url: data.url || null,
        }))
        .post(ErrorReportController.store.url(), {
            preserveScroll: true,
            onSuccess: () => (reporting.value = false),
        });
}

const canResolveAll = computed(
    () =>
        props.seesAll &&
        filters.state !== 'resolved' &&
        props.reports.data.some((r) => !r.resolved_at && r.can_resolve),
);

// Clases comunes para los <select> nativos (las mismas que en Historial).
const selectClass =
    'h-9 w-full min-w-0 rounded-md border bg-transparent px-2 text-sm shadow-xs dark:bg-input/30';
</script>

<template>
    <Head title="Reporte de errores" />

    <div class="flex flex-col gap-6 p-4">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                title="Reporte de errores"
                :description="
                    seesAll
                        ? `Fallos del propio portal, llamadas de los sistemas conectados que el portal rechazó y problemas que reportan los usuarios. Los automáticos iguales se agrupan y se cuentan. Se guardan ${keepDays} días desde la última vez que pasaron.`
                        : 'Reporta aquí cualquier problema del portal. Lo revisan el Admin y los Developer; abajo ves los que reportaste y si ya están resueltos.'
                "
            />
            <div class="flex flex-wrap gap-2">
                <Button size="sm" @click="openReport">
                    <MessageSquareWarning /> Reportar un problema
                </Button>
                <Button variant="outline" size="sm" as-child>
                    <a :href="exportUrl"><FileDown /> Exportar CSV</a>
                </Button>
                <Button variant="outline" size="sm" as-child>
                    <a :href="printUrl" target="_blank" rel="noopener"
                        ><Printer /> Imprimir / PDF</a
                    >
                </Button>
            </div>
        </div>

        <!-- Resumen -->
        <div class="grid gap-3 sm:grid-cols-2">
            <div class="rounded-xl border p-4">
                <div class="text-sm text-muted-foreground">Abiertos</div>
                <div class="text-2xl font-semibold">{{ totals.open }}</div>
            </div>
            <div class="rounded-xl border p-4">
                <div class="text-sm text-muted-foreground">
                    Abiertos con actividad en las últimas 24 h
                </div>
                <div
                    class="text-2xl font-semibold"
                    :class="{
                        'text-red-600 dark:text-red-400': totals.last_day > 0,
                    }"
                >
                    {{ totals.last_day }}
                </div>
            </div>
        </div>

        <!-- Filtros -->
        <form
            class="grid gap-3 rounded-xl border p-4 sm:grid-cols-2 lg:grid-cols-4"
            @submit.prevent="applyFilters"
        >
            <div class="grid gap-1">
                <Label for="f-state">Estado</Label>
                <select
                    id="f-state"
                    v-model="filters.state"
                    :class="selectClass"
                >
                    <option value="open">Abiertos</option>
                    <option value="resolved">Resueltos</option>
                    <option value="all">Todos</option>
                </select>
            </div>
            <div v-if="seesAll" class="grid gap-1">
                <Label for="f-source">Tipo</Label>
                <select
                    id="f-source"
                    v-model="filters.source"
                    :class="selectClass"
                >
                    <option value="">Todos</option>
                    <option value="portal">Fallos del portal</option>
                    <option value="api">Sistemas conectados</option>
                    <option value="manual">Reportados por usuarios</option>
                </select>
            </div>
            <div class="grid gap-1">
                <Label for="f-app">Aplicación</Label>
                <select
                    id="f-app"
                    v-model="filters.application"
                    :class="selectClass"
                >
                    <option value="">Todas</option>
                    <option
                        v-for="a in options.applications"
                        :key="a.key"
                        :value="a.key"
                    >
                        {{ a.name }}
                    </option>
                </select>
            </div>
            <div class="grid gap-1">
                <Label for="f-env">Ambiente</Label>
                <select
                    id="f-env"
                    v-model="filters.environment"
                    :class="selectClass"
                >
                    <option value="">Todos</option>
                    <option
                        v-for="e in options.environments"
                        :key="e.key"
                        :value="e.key"
                    >
                        {{ e.name }}
                    </option>
                </select>
            </div>
            <div class="grid gap-1">
                <Label for="f-from">Desde</Label>
                <Input id="f-from" v-model="filters.from" type="date" />
            </div>
            <div class="grid gap-1">
                <Label for="f-to">Hasta</Label>
                <Input id="f-to" v-model="filters.to" type="date" />
            </div>
            <div class="grid gap-1 sm:col-span-2">
                <Label for="f-search">Buscar</Label>
                <Input
                    id="f-search"
                    v-model="filters.search"
                    type="search"
                    placeholder="Texto del mensaje, dirección o tipo de error"
                />
            </div>
            <div class="flex justify-end gap-2 sm:col-span-full">
                <Button type="submit">Filtrar</Button>
                <Button type="button" variant="ghost" @click="clearFilters">
                    Limpiar
                </Button>
            </div>
        </form>

        <div v-if="canResolveAll" class="flex justify-end">
            <Button variant="outline" size="sm" @click="resolveAll">
                <CheckCheck /> Marcar todos los abiertos como resueltos
            </Button>
        </div>

        <!-- Lista -->
        <div class="overflow-x-auto rounded-xl border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-left">
                    <tr>
                        <th class="w-8 p-3"></th>
                        <th class="p-3 font-medium">Tipo</th>
                        <th class="p-3 font-medium">Error</th>
                        <th class="p-3 font-medium">Aplicación</th>
                        <th class="p-3 text-right font-medium">Veces</th>
                        <th class="p-3 font-medium">Última vez</th>
                        <th class="p-3"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="reports.data.length === 0">
                        <td
                            colspan="7"
                            class="p-6 text-center text-muted-foreground"
                        >
                            <CheckCircle2
                                class="mx-auto mb-2 size-5 text-emerald-600"
                            />
                            No hay errores con estos filtros.
                        </td>
                    </tr>
                    <template v-for="report in reports.data" :key="report.id">
                        <tr
                            class="cursor-pointer border-t align-top hover:bg-muted/30"
                            :class="{ 'opacity-60': report.resolved_at }"
                            @click="toggle(report.id)"
                        >
                            <td class="p-3 text-muted-foreground">
                                <ChevronDown
                                    v-if="open.has(report.id)"
                                    class="size-4"
                                />
                                <ChevronRight v-else class="size-4" />
                            </td>
                            <td class="p-3 whitespace-nowrap">
                                <Badge
                                    :variant="
                                        report.source === 'portal'
                                            ? 'destructive'
                                            : report.source === 'manual'
                                              ? 'outline'
                                              : 'secondary'
                                    "
                                    class="gap-1"
                                >
                                    <ServerCrash
                                        v-if="report.source === 'portal'"
                                        class="size-3"
                                    />
                                    <MessageSquareWarning
                                        v-else-if="report.source === 'manual'"
                                        class="size-3"
                                    />
                                    <Unplug v-else class="size-3" />
                                    {{ report.source_label }}
                                </Badge>
                                <div
                                    v-if="report.status_code"
                                    class="mt-1 font-mono text-xs text-muted-foreground"
                                >
                                    {{ report.status_code }}
                                </div>
                            </td>
                            <td class="max-w-md p-3">
                                <div class="font-medium break-words">
                                    {{ report.message }}
                                </div>
                                <div
                                    v-if="report.url"
                                    class="truncate font-mono text-xs text-muted-foreground"
                                    :title="report.url"
                                >
                                    {{ report.method }} {{ report.url }}
                                </div>
                            </td>
                            <td class="p-3">
                                {{ report.application ?? '—' }}
                                <div
                                    v-if="report.environment"
                                    class="text-xs text-muted-foreground"
                                >
                                    {{ report.environment }}
                                </div>
                            </td>
                            <td class="p-3 text-right font-semibold">
                                {{ report.occurrences }}
                            </td>
                            <td class="p-3 whitespace-nowrap">
                                {{ report.last_seen_ago }}
                                <div class="text-xs text-muted-foreground">
                                    {{ report.last_seen_at }}
                                </div>
                            </td>
                            <td class="p-3 text-right" @click.stop>
                                <template v-if="report.resolved_at">
                                    <div
                                        class="text-xs whitespace-nowrap text-emerald-700 dark:text-emerald-400"
                                    >
                                        Resuelto · {{ report.resolved_by }}
                                    </div>
                                    <Button
                                        v-if="report.can_resolve"
                                        size="sm"
                                        variant="ghost"
                                        @click="reopen(report)"
                                    >
                                        <RotateCcw /> Reabrir
                                    </Button>
                                </template>
                                <Button
                                    v-else-if="report.can_resolve"
                                    size="sm"
                                    variant="outline"
                                    class="whitespace-nowrap"
                                    @click="resolve(report)"
                                >
                                    <CheckCircle2 /> Resuelto
                                </Button>
                            </td>
                        </tr>
                        <!-- Detalle -->
                        <tr v-if="open.has(report.id)" class="bg-muted/20">
                            <td></td>
                            <td colspan="6" class="p-3">
                                <p
                                    v-if="report.description"
                                    class="mb-3 text-sm whitespace-pre-wrap"
                                >
                                    {{ report.description }}
                                </p>
                                <dl
                                    class="grid gap-x-6 gap-y-1 text-xs sm:grid-cols-[auto_1fr]"
                                >
                                    <dt class="text-muted-foreground">
                                        Primera vez
                                    </dt>
                                    <dd>{{ report.first_seen_at }}</dd>
                                    <template v-if="report.exception">
                                        <dt class="text-muted-foreground">
                                            Tipo de error
                                        </dt>
                                        <dd class="font-mono">
                                            {{ report.exception }}
                                        </dd>
                                    </template>
                                    <template v-if="report.file">
                                        <dt class="text-muted-foreground">
                                            Archivo
                                        </dt>
                                        <dd class="font-mono">
                                            {{ report.file }}:{{ report.line }}
                                        </dd>
                                    </template>
                                    <template v-if="report.user">
                                        <dt class="text-muted-foreground">
                                            {{
                                                report.source === 'manual'
                                                    ? 'Reportado por'
                                                    : 'Usuario'
                                            }}
                                        </dt>
                                        <dd>{{ report.user }}</dd>
                                    </template>
                                    <template v-if="report.ip_address">
                                        <dt class="text-muted-foreground">
                                            IP
                                        </dt>
                                        <dd class="font-mono">
                                            {{ report.ip_address }}
                                        </dd>
                                    </template>
                                    <template v-if="report.resolved_at">
                                        <dt class="text-muted-foreground">
                                            Resuelto
                                        </dt>
                                        <dd>
                                            {{ report.resolved_at }} por
                                            {{ report.resolved_by ?? '—' }}
                                        </dd>
                                    </template>
                                </dl>
                                <p
                                    v-if="report.source === 'api'"
                                    class="mt-2 text-xs text-muted-foreground"
                                >
                                    Lo rechazó la API del portal: revisa el
                                    token y FLAGS_ENVIRONMENT en el .env del
                                    sistema, o ejecuta
                                    <code>php artisan flags:check</code> en él.
                                </p>
                                <details v-if="report.trace" class="mt-2">
                                    <summary
                                        class="cursor-pointer text-xs text-muted-foreground"
                                    >
                                        Traza
                                    </summary>
                                    <pre
                                        class="mt-1 max-h-64 overflow-auto rounded-md bg-muted p-2 text-xs whitespace-pre-wrap"
                                        >{{ report.trace }}</pre>
                                </details>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>

        <!-- Paginación -->
        <div class="flex items-center justify-between text-sm">
            <span class="text-muted-foreground">
                {{ reports.total }} errores · página
                {{ reports.current_page }} de {{ reports.last_page }}
            </span>
            <div class="flex gap-2">
                <Button
                    v-if="reports.prev_page_url"
                    variant="outline"
                    size="sm"
                    as-child
                >
                    <Link :href="reports.prev_page_url" preserve-scroll
                        >Anterior</Link
                    >
                </Button>
                <Button
                    v-if="reports.next_page_url"
                    variant="outline"
                    size="sm"
                    as-child
                >
                    <Link :href="reports.next_page_url" preserve-scroll
                        >Siguiente</Link
                    >
                </Button>
            </div>
        </div>
    </div>

    <!-- Reportar un problema -->
    <Dialog v-model:open="reporting">
        <DialogContent class="sm:max-w-lg">
            <DialogHeader>
                <DialogTitle>Reportar un problema</DialogTitle>
                <DialogDescription>
                    Cuenta qué pasó para que el Admin o un Developer lo revise.
                    Cuanto más concreto, antes se arregla.
                </DialogDescription>
            </DialogHeader>
            <form
                id="report-form"
                class="grid gap-4"
                @submit.prevent="sendReport"
            >
                <div class="grid gap-1">
                    <Label for="r-title">Título</Label>
                    <Input
                        id="r-title"
                        v-model="reportForm.title"
                        maxlength="200"
                        placeholder="Ej.: No puedo encender un flag en Pruebas"
                        required
                    />
                    <InputError :message="reportForm.errors.title" />
                </div>
                <div class="grid gap-1">
                    <Label for="r-description">Qué pasó</Label>
                    <textarea
                        id="r-description"
                        v-model="reportForm.description"
                        rows="5"
                        maxlength="5000"
                        required
                        placeholder="Qué hacías, qué esperabas y qué pasó (mensaje que salió, botón que pulsaste...)."
                        class="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 dark:bg-input/30"
                    />
                    <InputError :message="reportForm.errors.description" />
                </div>
                <div class="grid gap-3 sm:grid-cols-2">
                    <div class="grid gap-1">
                        <Label for="r-app">Aplicación (opcional)</Label>
                        <select
                            id="r-app"
                            v-model="reportForm.application"
                            :class="selectClass"
                        >
                            <option value="">Ninguna / el portal</option>
                            <option
                                v-for="a in options.applications"
                                :key="a.key"
                                :value="a.key"
                            >
                                {{ a.name }}
                            </option>
                        </select>
                        <InputError :message="reportForm.errors.application" />
                    </div>
                    <div class="grid gap-1">
                        <Label for="r-env">Ambiente (opcional)</Label>
                        <select
                            id="r-env"
                            v-model="reportForm.environment"
                            :class="selectClass"
                        >
                            <option value="">No aplica</option>
                            <option
                                v-for="e in options.environments"
                                :key="e.key"
                                :value="e.key"
                            >
                                {{ e.name }}
                            </option>
                        </select>
                        <InputError :message="reportForm.errors.environment" />
                    </div>
                </div>
                <div class="grid gap-1">
                    <Label for="r-url">Dónde pasó (opcional)</Label>
                    <Input
                        id="r-url"
                        v-model="reportForm.url"
                        maxlength="500"
                        placeholder="Pantalla o dirección, ej.: Feature Flags › Tienda"
                    />
                    <InputError :message="reportForm.errors.url" />
                </div>
            </form>
            <DialogFooter>
                <Button
                    type="button"
                    variant="ghost"
                    @click="reporting = false"
                >
                    Cancelar
                </Button>
                <Button
                    type="submit"
                    form="report-form"
                    :disabled="reportForm.processing"
                >
                    Enviar reporte
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
