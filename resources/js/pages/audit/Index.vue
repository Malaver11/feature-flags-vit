<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { Undo2 } from '@lucide/vue';
import { computed, reactive, ref, watch } from 'vue';
import AuditLogController from '@/actions/App/Http/Controllers/AuditLogController';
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
import { index as auditIndex } from '@/routes/audit';

// ---- Tipos de los datos que manda AuditLogController@index ----
// roles: no viene en los registros anteriores a la segmentación por rol.
type FlagValue = {
    enabled: boolean;
    percentage: number;
    roles?: string[];
    users?: string[]; // usuarios concretos (no lo traen los registros antiguos)
    users_off?: string[]; // usuarios concretos a los que se les apaga
} | null;
type Log = {
    id: number;
    user: string;
    feature: string;
    feature_key: string;
    application: string;
    role_labels: Record<string, string>; // roles de su aplicación: { seller: 'Vendedor' }
    environment: string;
    result: 'applied' | 'denied';
    old_value: FlagValue;
    new_value: FlagValue;
    reason: string | null;
    ip_address: string;
    created_at: string;
    reverts_id: number | null; // esta entrada deshace la #reverts_id
    current_value: FlagValue; // cómo está ahora (solo si se puede volver atrás)
    can_revert: boolean;
    changed_since: boolean; // hubo cambios después de este
};
// Forma del paginador de Laravel (solo los campos que usamos)
type Paginated<T> = {
    data: T[];
    current_page: number;
    last_page: number;
    total: number;
    prev_page_url: string | null;
    next_page_url: string | null;
};
type Filters = {
    application?: string;
    user?: string;
    feature?: string;
    environment?: string;
    result?: string;
    from?: string;
    to?: string;
};

const props = defineProps<{
    logs: Paginated<Log>;
    filters: Filters;
    options: {
        applications: { key: string; name: string }[];
        users: { id: number; name: string }[];
        features: { id: number; name: string; application: string }[];
        environments: { key: string; name: string }[];
    };
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Historial', href: auditIndex() }],
    },
});

// Copia local de los filtros, enlazada a los <select> e <input>.
const filters = reactive<Filters>({
    application: props.filters.application ?? '',
    user: props.filters.user ?? '',
    feature: props.filters.feature ?? '',
    environment: props.filters.environment ?? '',
    result: props.filters.result ?? '',
    from: props.filters.from ?? '',
    to: props.filters.to ?? '',
});

// Aplica los filtros: hace un GET /audit?user=..&feature=..
function applyFilters() {
    // Quitamos los filtros vacíos para que la URL quede limpia.
    const query = Object.fromEntries(
        Object.entries(filters).filter(([, value]) => value !== ''),
    );

    router.get(auditIndex.url(), query, {
        preserveState: true, // no reinicia el estado de la página
        preserveScroll: true,
        replace: true, // no llena el historial del navegador
    });
}

function clearFilters() {
    Object.assign(filters, {
        application: '',
        user: '',
        feature: '',
        environment: '',
        result: '',
        from: '',
        to: '',
    });
    applyFilters();
}

// Con una aplicación elegida, el selector de flags muestra solo los suyos.
const featureOptions = computed(() =>
    filters.application
        ? props.options.features.filter(
              (f) => f.application === filters.application,
          )
        : props.options.features,
);

// Si el flag elegido no es de la aplicación nueva, se quita.
watch(
    () => filters.application,
    () => {
        if (
            filters.feature &&
            !featureOptions.value.some((f) => String(f.id) === filters.feature)
        ) {
            filters.feature = '';
        }
    },
);

// Usuarios concretos: los nombra si son pocos ("usuarios 7, ana@…"), si no, cuántos.
function usersText(users: string[] | undefined): string {
    if (!users?.length) {
        return '';
    }

    return users.length <= 3
        ? ` · usuarios ${users.join(', ')}`
        : ` · +${users.length} usuarios`;
}

// Usuarios concretos apagados: igual, "apagado para 7, dani@…" o cuántos.
function usersOffText(users: string[] | undefined): string {
    if (!users?.length) {
        return '';
    }

    return users.length <= 3
        ? ` · apagado para ${users.join(', ')}`
        : ` · apagado para ${users.length} usuarios`;
}

// Muestra {enabled, percentage, roles} como texto corto.
function formatValue(
    value: FlagValue,
    roleLabels: Record<string, string>,
): string {
    if (!value) {
        return '—';
    }

    if (!value.enabled) {
        return 'OFF' + usersText(value.users) + usersOffText(value.users_off);
    }

    const roles = (value.roles ?? [])
        .map((role) => roleLabels[role] ?? role)
        .join(', ');

    return (
        `ON · ${value.percentage}%` +
        (roles ? ` · solo ${roles}` : '') +
        usersText(value.users) +
        usersOffText(value.users_off)
    );
}

// ---------------- Volver atrás ----------------

const reverting = ref<Log | null>(null);
const revertForm = useForm({ reason: '' });

function openRevert(log: Log) {
    revertForm.reset();
    revertForm.clearErrors();
    reverting.value = log;
}

const revertOpen = computed({
    get: () => reverting.value !== null,
    set: (open: boolean) => {
        if (!open) {
            reverting.value = null;
        }
    },
});

function revert() {
    if (!reverting.value) {
        return;
    }

    revertForm.post(AuditLogController.revert.url(reverting.value.id), {
        preserveScroll: true,
        onSuccess: () => (reverting.value = null),
    });
}

// Clases comunes para los <select> nativos.
// w-full + min-w-0: el select se ajusta a su columna en vez de desbordarla.
const selectClass =
    'h-9 w-full min-w-0 rounded-md border bg-transparent px-2 text-sm shadow-xs dark:bg-input/30';
</script>

<template>
    <Head title="Historial" />

    <div class="flex flex-col gap-6 p-4">
        <Heading
            title="Historial de auditoría"
            description="Todos los cambios e intentos rechazados. Este historial es de solo lectura."
        />

        <!-- Filtros -->
        <form
            class="grid gap-3 rounded-xl border p-4 sm:grid-cols-2 lg:grid-cols-4"
            @submit.prevent="applyFilters"
        >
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
                <Label for="f-user">Usuario</Label>
                <select id="f-user" v-model="filters.user" :class="selectClass">
                    <option value="">Todos</option>
                    <option
                        v-for="u in options.users"
                        :key="u.id"
                        :value="String(u.id)"
                    >
                        {{ u.name }}
                    </option>
                </select>
            </div>
            <div class="grid gap-1">
                <Label for="f-feature">Flag</Label>
                <select
                    id="f-feature"
                    v-model="filters.feature"
                    :class="selectClass"
                >
                    <option value="">Todos</option>
                    <option
                        v-for="f in featureOptions"
                        :key="f.id"
                        :value="String(f.id)"
                    >
                        {{ f.name }}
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
                <Label for="f-result">Resultado</Label>
                <select
                    id="f-result"
                    v-model="filters.result"
                    :class="selectClass"
                >
                    <option value="">Todos</option>
                    <option value="applied">Aplicados</option>
                    <option value="denied">Rechazados</option>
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
            <!-- Botones en su propia fila, ocupando todo el ancho del grid -->
            <div class="flex justify-end gap-2 sm:col-span-full">
                <Button type="submit">Filtrar</Button>
                <Button type="button" variant="ghost" @click="clearFilters">
                    Limpiar
                </Button>
            </div>
        </form>

        <!-- Tabla de resultados -->
        <div class="overflow-x-auto rounded-xl border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-left">
                    <tr>
                        <th class="p-3 font-medium">Fecha</th>
                        <th class="p-3 font-medium">Usuario</th>
                        <th class="p-3 font-medium">Flag</th>
                        <th class="p-3 font-medium">Ambiente</th>
                        <th class="p-3 font-medium">Resultado</th>
                        <th class="p-3 font-medium">Antes → Después</th>
                        <th class="p-3 font-medium">Motivo</th>
                        <th class="p-3 font-medium">IP</th>
                        <th class="p-3"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="logs.data.length === 0">
                        <td
                            colspan="9"
                            class="p-6 text-center text-muted-foreground"
                        >
                            No hay registros con estos filtros.
                        </td>
                    </tr>
                    <tr
                        v-for="log in logs.data"
                        :key="log.id"
                        class="border-t align-top"
                        :class="{
                            'bg-red-50 dark:bg-red-950/30':
                                log.result === 'denied',
                        }"
                    >
                        <td class="p-3 whitespace-nowrap">
                            {{ log.created_at }}
                            <div class="text-xs text-muted-foreground">
                                #{{ log.id }}
                            </div>
                        </td>
                        <td class="p-3">{{ log.user }}</td>
                        <td class="p-3">
                            {{ log.feature }}
                            <div class="text-xs text-muted-foreground">
                                {{ log.application }}
                            </div>
                            <div>
                                <code class="text-xs text-muted-foreground">{{
                                    log.feature_key
                                }}</code>
                            </div>
                        </td>
                        <td class="p-3">{{ log.environment }}</td>
                        <td class="p-3">
                            <Badge
                                :variant="
                                    log.result === 'denied'
                                        ? 'destructive'
                                        : 'default'
                                "
                            >
                                {{
                                    log.result === 'denied'
                                        ? 'Rechazado'
                                        : 'Aplicado'
                                }}
                            </Badge>
                        </td>
                        <td class="p-3 whitespace-nowrap">
                            {{ formatValue(log.old_value, log.role_labels) }} →
                            {{ formatValue(log.new_value, log.role_labels) }}
                        </td>
                        <td class="max-w-xs p-3">
                            {{ log.reason ?? '—' }}
                        </td>
                        <td class="p-3 font-mono text-xs">
                            {{ log.ip_address }}
                        </td>
                        <td class="p-3">
                            <Button
                                v-if="log.can_revert"
                                size="sm"
                                variant="ghost"
                                class="whitespace-nowrap"
                                title="Dejar el flag como estaba antes de este cambio"
                                @click="openRevert(log)"
                            >
                                <Undo2 /> Volver atrás
                            </Button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- Paginación -->
        <div class="flex items-center justify-between text-sm">
            <span class="text-muted-foreground">
                {{ logs.total }} registros · página {{ logs.current_page }} de
                {{ logs.last_page }}
            </span>
            <div class="flex gap-2">
                <Button
                    v-if="logs.prev_page_url"
                    variant="outline"
                    size="sm"
                    as-child
                >
                    <Link :href="logs.prev_page_url" preserve-scroll
                        >Anterior</Link
                    >
                </Button>
                <Button
                    v-if="logs.next_page_url"
                    variant="outline"
                    size="sm"
                    as-child
                >
                    <Link :href="logs.next_page_url" preserve-scroll
                        >Siguiente</Link
                    >
                </Button>
            </div>
        </div>
    </div>

    <Dialog v-model:open="revertOpen">
        <DialogContent v-if="reverting">
            <DialogHeader>
                <DialogTitle
                    >Volver atrás el cambio #{{ reverting.id }}</DialogTitle
                >
                <DialogDescription>
                    <strong>{{ reverting.feature }}</strong> ({{
                        reverting.application
                    }}) en <strong>{{ reverting.environment }}</strong> vuelve a
                    como estaba antes de ese cambio.
                </DialogDescription>
            </DialogHeader>

            <form class="grid gap-4" @submit.prevent="revert">
                <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-sm">
                    <dt class="text-muted-foreground">Ahora</dt>
                    <dd>
                        {{
                            formatValue(
                                reverting.current_value,
                                reverting.role_labels,
                            )
                        }}
                    </dd>
                    <dt class="text-muted-foreground">Quedará</dt>
                    <dd class="font-medium">
                        {{
                            formatValue(
                                reverting.old_value,
                                reverting.role_labels,
                            )
                        }}
                    </dd>
                </dl>

                <p
                    v-if="reverting.changed_since"
                    class="rounded-md bg-amber-50 p-2 text-xs text-amber-800 dark:bg-amber-950/40 dark:text-amber-300"
                >
                    Hubo cambios después de este: también se pierden.
                </p>

                <div class="grid gap-2">
                    <Label for="revert-reason">Motivo</Label>
                    <Input
                        id="revert-reason"
                        v-model="revertForm.reason"
                        placeholder="Por qué se vuelve atrás"
                        required
                    />
                    <InputError :message="revertForm.errors.reason" />
                </div>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="secondary"
                        @click="reverting = null"
                    >
                        Cancelar
                    </Button>
                    <Button type="submit" :disabled="revertForm.processing">
                        <Undo2 /> Volver atrás
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
