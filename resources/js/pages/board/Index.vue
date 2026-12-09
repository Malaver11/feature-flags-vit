<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ArrowRight, GripVertical, Search, Trash2 } from '@lucide/vue';
import { computed, reactive, ref, watch } from 'vue';
import AuditLogController from '@/actions/App/Http/Controllers/AuditLogController';
import ChangeRequestController from '@/actions/App/Http/Controllers/ChangeRequestController';
import ScheduledChangeController from '@/actions/App/Http/Controllers/ScheduledChangeController';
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
import { index as approvalsIndex } from '@/routes/approvals';
import { index as auditIndex } from '@/routes/audit';
import { index as boardIndex } from '@/routes/board';
import { index as flagsIndex } from '@/routes/flags';

// ---- Tipos de los datos que manda BoardController ----
// roles: no viene en los registros anteriores a la segmentación por rol.
type FlagValue = {
    enabled: boolean;
    percentage: number;
    roles?: string[];
    users?: string[]; // usuarios concretos (no lo traen los registros antiguos)
} | null;
type Card = {
    id: string;
    title: string;
    environment: string;
    user: string; // quién propuso, programó o hizo el cambio
    reason: string | null;
    role_labels: Record<string, string>;
    items: {
        feature: string;
        feature_key: string;
        old_value: FlagValue;
        new_value: FlagValue;
    }[];
    note: string | null; // quién rechazó, cuándo se aplica, qué deshace
    time: string;
    link: 'approvals' | 'flags' | 'audit';
    link_app?: string | null;
    link_feature?: number;
    ref: number; // id de la propuesta, del cambio programado o del registro del historial
    actions: Action[]; // lo que puede hacer quien mira al arrastrarla
    group?: boolean; // programado en grupo: se cancelan todos juntos
    revert?: {
        current: FlagValue;
        target: FlagValue;
        changed_since: boolean;
    } | null;
};
type Action = 'approve' | 'reject' | 'cancel' | 'revert';
type ColumnKey = 'proposed' | 'scheduled' | 'applied' | 'rejected' | 'reverted';
type Column = { cards: Card[]; total: number }; // total: aunque se muestren menos
type Filters = {
    q?: string;
    application?: string;
    environment?: string;
    user?: string;
    days?: string;
};

const props = defineProps<{
    columns: Record<ColumnKey, Column>;
    filters: Filters;
    since: string; // desde qué día se cuenta lo terminado (YYYY-MM-DD)
    options: {
        applications: { key: string; name: string }[];
        users: { id: number; name: string }[];
        environments: { key: string; name: string }[];
    };
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Tablero', href: boardIndex() }],
    },
});

// Orden y aspecto de las columnas (el flujo de un cambio, de izquierda a derecha).
const columnList: {
    key: ColumnKey;
    title: string;
    hint: string;
    dot: string;
}[] = [
    {
        key: 'proposed',
        title: 'Propuesto',
        hint: 'Esperan aprobación',
        dot: 'bg-amber-500',
    },
    {
        key: 'scheduled',
        title: 'Programado',
        hint: 'Se aplicarán solos',
        dot: 'bg-sky-500',
    },
    {
        key: 'applied',
        title: 'Aplicado',
        hint: 'Ya están en el sistema',
        dot: 'bg-emerald-500',
    },
    {
        key: 'rejected',
        title: 'Rechazado',
        hint: 'Propuestas no aprobadas',
        dot: 'bg-red-500',
    },
    {
        key: 'reverted',
        title: 'Revertido',
        hint: 'Cambios deshechos',
        dot: 'bg-slate-400',
    },
];

// Copia local de los filtros, enlazada a los <select>.
const filters = reactive<Filters>({
    q: props.filters.q ?? '',
    application: props.filters.application ?? '',
    environment: props.filters.environment ?? '',
    user: props.filters.user ?? '',
    days: props.filters.days ?? '7',
});

// Cada cambio de un <select> recarga el tablero con GET /board?...
function applyFilters() {
    // Quitamos los filtros vacíos (y los 7 días, que es el valor por defecto).
    const query = Object.fromEntries(
        Object.entries(filters).filter(
            ([key, value]) =>
                value !== '' && !(key === 'days' && value === '7'),
        ),
    );

    router.get(boardIndex.url(), query, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
    });
}

// El buscador recarga el tablero al dejar de escribir (no con cada letra).
let searchTimer: ReturnType<typeof setTimeout> | undefined;
watch(
    () => filters.q,
    () => {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(applyFilters, 300);
    },
);

function clearFilters() {
    Object.assign(filters, {
        q: '',
        application: '',
        environment: '',
        user: '',
        days: '7',
    });
    applyFilters();
}

// Usuarios concretos: los nombra si son pocos ("usuarios 7, ana@…"), si no, cuántos.
function usersText(users: string[] | undefined): string {
    if (!users?.length) {
        return '';
    }

    return users.length <= 3
        ? ` · usuarios ${users.join(', ')}`
        : ` · +${users.length} usuarios`;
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
        return 'OFF' + usersText(value.users);
    }

    const roles = (value.roles ?? [])
        .map((role) => roleLabels[role] ?? role)
        .join(', ');

    return (
        `ON · ${value.percentage}%` +
        (roles ? ` · solo ${roles}` : '') +
        usersText(value.users)
    );
}

// A dónde lleva cada tarjeta: ahí es donde se aprueba, se cancela o se deshace.
function cardLink(card: Card): string {
    if (card.link === 'approvals') {
        return approvalsIndex.url();
    }

    if (card.link === 'flags') {
        return flagsIndex.url(
            card.link_app ? { query: { app: card.link_app } } : undefined,
        );
    }

    return auditIndex.url(
        card.link_feature
            ? { query: { feature: card.link_feature } }
            : undefined,
    );
}

// "Ver todas": las columnas de lo terminado muestran solo las 10 más recientes.
// El Historial recibe los mismos filtros del tablero; Aprobaciones no tiene filtros.
function moreLink(key: ColumnKey): string {
    if (key !== 'applied' && key !== 'reverted') {
        return approvalsIndex.url();
    }

    const query = Object.fromEntries(
        Object.entries({
            application: props.filters.application,
            environment: props.filters.environment,
            user: props.filters.user,
            result: 'applied',
            from: props.since,
        }).filter(([, value]) => value),
    );

    return auditIndex.url({ query });
}

// ---- Arrastrar tarjetas: un atajo de las acciones de Aprobaciones, Feature Flags e Historial ----
// A qué columna lleva cada acción. 'cancel' se suelta en la zona de abajo.
const actionTarget: Record<Action, ColumnKey | 'cancel'> = {
    approve: 'applied',
    reject: 'rejected',
    revert: 'reverted',
    cancel: 'cancel',
};

const dragging = ref<{ card: Card; from: ColumnKey } | null>(null);
const over = ref<ColumnKey | 'cancel' | null>(null);

// La acción que haría soltar la tarjeta que se arrastra en ese sitio, o null si ahí no se puede.
function dropAction(target: ColumnKey | 'cancel'): Action | null {
    return (
        dragging.value?.card.actions.find(
            (action) => actionTarget[action] === target,
        ) ?? null
    );
}

function startDrag(event: DragEvent, card: Card, from: ColumnKey) {
    if (!card.actions.length) {
        event.preventDefault();

        return;
    }

    event.dataTransfer?.setData('text/plain', card.id);
    if (event.dataTransfer) {
        event.dataTransfer.effectAllowed = 'move';
    }
    dragging.value = { card, from };
}

function endDrag() {
    dragging.value = null;
    over.value = null;
}

function dragOver(event: DragEvent, target: ColumnKey | 'cancel') {
    if (dropAction(target)) {
        event.preventDefault(); // permite soltar
        over.value = target;
    }
}

function drop(target: ColumnKey | 'cancel') {
    const action = dropAction(target);
    if (dragging.value && action) {
        openAction(dragging.value.card, dragging.value.from, action);
    }
    endDrag();
}

// Qué dice la tarjeta al pasar el ratón: a dónde se puede llevar.
const actionHints: Record<Action, string> = {
    approve: 'a Aplicado para aprobarla',
    reject: 'a Rechazado para rechazarla',
    revert: 'a Revertido para volver atrás',
    cancel: 'abajo para cancelarla',
};

function dragHint(card: Card): string {
    return 'Arrástrala ' + card.actions.map((a) => actionHints[a]).join(', o ');
}

// ---- El diálogo que confirma la acción (con motivo cuando hace falta) ----
const pending = ref<{ card: Card; from: ColumnKey; action: Action } | null>(
    null,
);
const actionForm = useForm({ note: '', reason: '' });

function openAction(card: Card, from: ColumnKey, action: Action) {
    actionForm.reset();
    actionForm.clearErrors();
    pending.value = { card, from, action };
}

const pendingOpen = computed({
    get: () => pending.value !== null,
    set: (open: boolean) => {
        if (!open) {
            pending.value = null;
        }
    },
});

const actionTexts: Record<
    Action,
    { title: string; button: string; field?: 'note' | 'reason' }
> = {
    approve: { title: 'Aprobar y aplicar', button: 'Aprobar', field: 'note' },
    reject: {
        title: 'Rechazar la propuesta',
        button: 'Rechazar',
        field: 'note',
    },
    revert: { title: 'Volver atrás', button: 'Volver atrás', field: 'reason' },
    cancel: { title: 'Cancelar', button: 'Sí, cancelar' },
};

// Errores de cada endpoint: approve los da en "approve", reject en "note", revert en "reason".
const actionError = computed(
    () =>
        actionForm.errors.note ??
        actionForm.errors.reason ??
        (actionForm.errors as Record<string, string | undefined>).approve,
);

function submitAction() {
    if (!pending.value) {
        return;
    }

    const { card, from, action } = pending.value;
    const options = {
        preserveScroll: true,
        onSuccess: () => (pending.value = null),
    };

    if (action === 'approve') {
        actionForm
            .transform((data) => ({ note: data.note || null }))
            .post(ChangeRequestController.approve.url(card.ref), options);
    } else if (action === 'reject') {
        actionForm
            .transform((data) => ({ note: data.note }))
            .post(ChangeRequestController.reject.url(card.ref), options);
    } else if (action === 'revert') {
        actionForm
            .transform((data) => ({ reason: data.reason }))
            .post(AuditLogController.revert.url(card.ref), options);
    } else if (from === 'proposed') {
        actionForm.delete(
            ChangeRequestController.cancel.url(card.ref),
            options,
        );
    } else {
        actionForm.delete(
            ScheduledChangeController.destroy.url(
                card.ref,
                card.group ? { query: { group: 1 } } : undefined,
            ),
            options,
        );
    }
}

// Clases comunes para los <select> nativos.
const selectClass =
    'h-9 w-full min-w-0 rounded-md border bg-transparent px-2 text-sm shadow-xs dark:bg-input/30';
</script>

<template>
    <Head title="Tablero" />

    <div class="flex min-w-0 flex-col gap-6 p-4">
        <Heading
            title="Tablero"
            description="Por dónde va cada cambio de los flags y quién lo hizo. Arrastra una tarjeta para aprobarla, rechazarla, cancelarla o volver atrás (si tu rol puede), o ábrela para verla en su página."
        />

        <!-- Filtros -->
        <form
            class="grid gap-3 rounded-xl border p-4 sm:grid-cols-2 lg:grid-cols-6"
            @submit.prevent="applyFilters"
        >
            <div class="grid gap-1 sm:col-span-2 lg:col-span-6">
                <Label for="b-q">Buscar</Label>
                <div class="relative">
                    <Search
                        class="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground"
                    />
                    <Input
                        id="b-q"
                        v-model="filters.q"
                        type="search"
                        class="pl-8"
                        placeholder="Flag, motivo, persona, aplicación o número (#12)"
                    />
                </div>
            </div>
            <div class="grid gap-1">
                <Label for="b-app">Aplicación</Label>
                <select
                    id="b-app"
                    v-model="filters.application"
                    :class="selectClass"
                    @change="applyFilters"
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
                <Label for="b-env">Ambiente</Label>
                <select
                    id="b-env"
                    v-model="filters.environment"
                    :class="selectClass"
                    @change="applyFilters"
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
                <Label for="b-user">Persona</Label>
                <select
                    id="b-user"
                    v-model="filters.user"
                    :class="selectClass"
                    @change="applyFilters"
                >
                    <option value="">Todas</option>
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
                <Label for="b-days">Terminados en los últimos</Label>
                <select
                    id="b-days"
                    v-model="filters.days"
                    :class="selectClass"
                    @change="applyFilters"
                >
                    <option value="7">7 días</option>
                    <option value="30">30 días</option>
                    <option value="90">90 días</option>
                </select>
            </div>
            <div class="flex items-end">
                <Button
                    type="button"
                    variant="ghost"
                    class="w-full"
                    @click="clearFilters"
                >
                    Limpiar filtros
                </Button>
            </div>
        </form>

        <!-- Columnas: en pantallas chicas se desplazan de lado -->
        <div class="flex gap-4 overflow-x-auto pb-2">
            <section
                v-for="column in columnList"
                :key="column.key"
                class="flex w-72 shrink-0 flex-col gap-3 rounded-xl bg-muted/40 p-3 transition"
                :class="
                    dragging && dragging.from !== column.key
                        ? dropAction(column.key)
                            ? over === column.key
                                ? 'bg-primary/10 ring-2 ring-primary'
                                : 'ring-2 ring-primary/40 ring-dashed'
                            : 'opacity-50'
                        : ''
                "
                @dragover="dragOver($event, column.key)"
                @dragleave="over === column.key && (over = null)"
                @drop.prevent="drop(column.key)"
            >
                <header class="flex items-center justify-between gap-2">
                    <div>
                        <h2 class="flex items-center gap-2 font-medium">
                            <span
                                class="size-2 rounded-full"
                                :class="column.dot"
                            />
                            {{ column.title }}
                        </h2>
                        <p class="text-xs text-muted-foreground">
                            {{ column.hint }}
                        </p>
                    </div>
                    <Badge variant="secondary">
                        {{ columns[column.key].total }}
                    </Badge>
                </header>

                <p
                    v-if="columns[column.key].cards.length === 0"
                    class="rounded-lg border border-dashed p-4 text-center text-xs text-muted-foreground"
                >
                    Nada por aquí.
                </p>

                <Link
                    v-for="card in columns[column.key].cards"
                    :key="card.id"
                    :href="cardLink(card)"
                    :draggable="card.actions.length > 0"
                    :title="card.actions.length ? dragHint(card) : undefined"
                    class="grid gap-2 rounded-lg border bg-background p-3 text-sm shadow-xs transition hover:border-primary/50"
                    :class="{
                        'cursor-grab active:cursor-grabbing':
                            card.actions.length,
                        'opacity-40': dragging?.card.id === card.id,
                    }"
                    @dragstart="startDrag($event, card, column.key)"
                    @dragend="endDrag"
                >
                    <div class="flex items-start justify-between gap-2">
                        <span class="flex items-start gap-1 font-medium">
                            <GripVertical
                                v-if="card.actions.length"
                                class="mt-0.5 size-3.5 shrink-0 text-muted-foreground"
                            />
                            {{ card.title }}
                        </span>
                        <Badge variant="outline" class="shrink-0">
                            {{ card.environment }}
                        </Badge>
                    </div>

                    <ul class="grid gap-1 text-xs">
                        <li v-for="item in card.items" :key="item.feature_key">
                            <span class="font-medium">{{ item.feature }}</span>
                            <span
                                class="flex flex-wrap items-center gap-1 text-muted-foreground"
                            >
                                {{
                                    formatValue(
                                        item.old_value,
                                        card.role_labels,
                                    )
                                }}
                                <ArrowRight class="size-3" />
                                <span class="text-foreground">{{
                                    formatValue(
                                        item.new_value,
                                        card.role_labels,
                                    )
                                }}</span>
                            </span>
                        </li>
                    </ul>

                    <p
                        v-if="card.reason"
                        class="line-clamp-2 text-xs text-muted-foreground"
                    >
                        {{ card.reason }}
                    </p>
                    <p v-if="card.note" class="text-xs">{{ card.note }}</p>

                    <div
                        class="flex items-center justify-between gap-2 border-t pt-2 text-xs text-muted-foreground"
                    >
                        <span class="font-medium text-foreground">{{
                            card.user
                        }}</span>
                        <span>{{ card.time }}</span>
                    </div>
                </Link>

                <Link
                    v-if="
                        columns[column.key].total >
                        columns[column.key].cards.length
                    "
                    :href="moreLink(column.key)"
                    class="text-center text-xs text-muted-foreground underline-offset-4 hover:underline"
                >
                    Ver las {{ columns[column.key].total }} en
                    {{
                        column.key === 'rejected'
                            ? 'Aprobaciones'
                            : 'el Historial'
                    }}
                </Link>
            </section>
        </div>

        <!-- Zona para cancelar: solo aparece al arrastrar algo que se puede cancelar -->
        <div
            v-if="dragging && dropAction('cancel')"
            class="fixed inset-x-4 bottom-4 z-50 flex items-center justify-center gap-2 rounded-xl border-2 border-dashed p-5 text-sm font-medium shadow-lg transition"
            :class="
                over === 'cancel'
                    ? 'border-red-500 bg-red-50 text-red-700 dark:bg-red-950/60 dark:text-red-300'
                    : 'border-red-300 bg-background text-red-600'
            "
            @dragover="dragOver($event, 'cancel')"
            @dragleave="over === 'cancel' && (over = null)"
            @drop.prevent="drop('cancel')"
        >
            <Trash2 class="size-4" />
            Suelta aquí para
            {{
                dragging.from === 'proposed'
                    ? 'retirar la propuesta'
                    : 'cancelar el cambio programado'
            }}
        </div>
    </div>

    <Dialog v-model:open="pendingOpen">
        <DialogContent v-if="pending">
            <DialogHeader>
                <DialogTitle>
                    {{ actionTexts[pending.action].title }}:
                    {{ pending.card.title }}
                </DialogTitle>
                <DialogDescription>
                    <template v-if="pending.action === 'approve'">
                        Los cambios se aplican ya en
                        <strong>{{ pending.card.environment }}</strong>, igual
                        que al aprobar en Aprobaciones.
                    </template>
                    <template v-else-if="pending.action === 'reject'">
                        No se aplica nada; quien la propuso recibe el motivo.
                    </template>
                    <template v-else-if="pending.action === 'revert'">
                        El flag vuelve a como estaba antes de este cambio en
                        <strong>{{ pending.card.environment }}</strong>.
                    </template>
                    <template v-else-if="pending.from === 'proposed'">
                        La propuesta se retira sin aplicar nada.
                    </template>
                    <template v-else>
                        No se aplicará{{
                            pending.card.group
                                ? ' ninguno de los cambios de este grupo'
                                : ''
                        }}.
                    </template>
                </DialogDescription>
            </DialogHeader>

            <form class="grid gap-4" @submit.prevent="submitAction">
                <ul class="grid gap-1 rounded-md border p-3 text-xs">
                    <li
                        v-for="item in pending.card.items"
                        :key="item.feature_key"
                    >
                        <span class="font-medium">{{ item.feature }}</span>
                        <span
                            class="flex flex-wrap items-center gap-1 text-muted-foreground"
                        >
                            <template
                                v-if="
                                    pending.action === 'revert' &&
                                    pending.card.revert
                                "
                            >
                                Ahora
                                {{
                                    formatValue(
                                        pending.card.revert.current,
                                        pending.card.role_labels,
                                    )
                                }}
                                <ArrowRight class="size-3" />
                                <span class="text-foreground">{{
                                    formatValue(
                                        pending.card.revert.target,
                                        pending.card.role_labels,
                                    )
                                }}</span>
                            </template>
                            <template v-else>
                                {{
                                    formatValue(
                                        item.old_value,
                                        pending.card.role_labels,
                                    )
                                }}
                                <ArrowRight class="size-3" />
                                <span class="text-foreground">{{
                                    formatValue(
                                        item.new_value,
                                        pending.card.role_labels,
                                    )
                                }}</span>
                            </template>
                        </span>
                    </li>
                </ul>

                <p
                    v-if="
                        pending.action === 'revert' &&
                        pending.card.revert?.changed_since
                    "
                    class="rounded-md bg-amber-50 p-2 text-xs text-amber-800 dark:bg-amber-950/40 dark:text-amber-300"
                >
                    Hubo cambios después de este: también se pierden.
                </p>

                <div
                    v-if="actionTexts[pending.action].field === 'note'"
                    class="grid gap-2"
                >
                    <Label for="b-note">
                        {{
                            pending.action === 'reject'
                                ? 'Motivo del rechazo'
                                : 'Nota (opcional)'
                        }}
                    </Label>
                    <Input
                        id="b-note"
                        v-model="actionForm.note"
                        :required="pending.action === 'reject'"
                        :placeholder="
                            pending.action === 'reject'
                                ? 'Por qué no se aprueba'
                                : 'Algo que deba saber quien la propuso'
                        "
                    />
                </div>
                <div
                    v-else-if="actionTexts[pending.action].field === 'reason'"
                    class="grid gap-2"
                >
                    <Label for="b-reason">Motivo</Label>
                    <Input
                        id="b-reason"
                        v-model="actionForm.reason"
                        required
                        placeholder="Por qué se vuelve atrás"
                    />
                </div>
                <InputError :message="actionError" />

                <DialogFooter>
                    <Button
                        type="button"
                        variant="secondary"
                        @click="pending = null"
                    >
                        No, dejarla
                    </Button>
                    <Button
                        type="submit"
                        :variant="
                            pending.action === 'approve'
                                ? 'default'
                                : 'destructive'
                        "
                        :disabled="actionForm.processing"
                    >
                        {{ actionTexts[pending.action].button }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
