<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { ArrowRight } from '@lucide/vue';
import { reactive } from 'vue';
import Heading from '@/components/Heading.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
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
};
type ColumnKey = 'proposed' | 'scheduled' | 'applied' | 'rejected' | 'reverted';
type Column = { cards: Card[]; total: number }; // total: aunque se muestren menos
type Filters = {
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

function clearFilters() {
    Object.assign(filters, {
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

// Clases comunes para los <select> nativos.
const selectClass =
    'h-9 w-full min-w-0 rounded-md border bg-transparent px-2 text-sm shadow-xs dark:bg-input/30';
</script>

<template>
    <Head title="Tablero" />

    <div class="flex min-w-0 flex-col gap-6 p-4">
        <Heading
            title="Tablero"
            description="Por dónde va cada cambio de los flags y quién lo hizo. Para aprobar, cancelar o volver atrás, abre la tarjeta."
        />

        <!-- Filtros -->
        <form
            class="grid gap-3 rounded-xl border p-4 sm:grid-cols-2 lg:grid-cols-5"
            @submit.prevent="applyFilters"
        >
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
                class="flex w-72 shrink-0 flex-col gap-3 rounded-xl bg-muted/40 p-3"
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
                    class="grid gap-2 rounded-lg border bg-background p-3 text-sm shadow-xs transition hover:border-primary/50"
                >
                    <div class="flex items-start justify-between gap-2">
                        <span class="font-medium">{{ card.title }}</span>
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
    </div>
</template>
