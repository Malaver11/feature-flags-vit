<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ArrowRight, Lock, Send } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import PromotionController from '@/actions/App/Http/Controllers/PromotionController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { index as flagsIndex } from '@/routes/flags';
import { show as promoteShow } from '@/routes/promote';

// ---- Tipos de los datos que manda PromotionController@show ----
type FlagValue = {
    enabled: boolean;
    percentage: number;
    roles: string[];
    users?: string[]; // usuarios concretos
    users_off?: string[]; // usuarios concretos a los que se les apaga
};
type Row = {
    key: string;
    name: string;
    source: FlagValue;
    target: FlagValue;
    locked_by: string | null; // alguien lo está editando en el destino
};
type EnvironmentData = { id: number; key: string; name: string };

const props = defineProps<{
    applications: { key: string; name: string }[];
    application: { key: string; name: string } | null;
    environments: EnvironmentData[];
    from: string | null;
    to: string | null;
    rows: Row[];
    roleLabels: Record<string, string>;
    // apply = se copia al momento · propose = se crea una propuesta · none = solo ver
    mode: 'apply' | 'propose' | 'none';
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Feature Flags', href: flagsIndex() },
            { title: 'Pasar entre ambientes', href: promoteShow() },
        ],
    },
});

const envName = (key: string | null) =>
    props.environments.find((env) => env.key === key)?.name ?? '';

// Cambiar de aplicación o de ambientes vuelve a pedir la comparación.
const selection = ref({
    app: props.application?.key ?? '',
    from: props.from ?? '',
    to: props.to ?? '',
});

watch(
    selection,
    (value) => {
        router.get(promoteShow.url(), value, {
            preserveScroll: true,
            replace: true,
        });
    },
    { deep: true },
);

// Solo lo que es distinto en el destino.
const same = (a: FlagValue, b: FlagValue) =>
    a.enabled === b.enabled &&
    a.percentage === b.percentage &&
    [...a.roles].sort().join() === [...b.roles].sort().join();

const differences = computed(() =>
    props.rows.filter((row) => !same(row.source, row.target)),
);
const equalCount = computed(() => props.rows.length - differences.value.length);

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

function formatValue(value: FlagValue): string {
    if (!value.enabled) {
        return 'OFF' + usersText(value.users) + usersOffText(value.users_off);
    }

    const roles = value.roles
        .map((role) => props.roleLabels[role] ?? role)
        .join(', ');

    return (
        `ON · ${value.percentage}%` +
        (roles ? ` · solo ${roles}` : '') +
        usersText(value.users) +
        usersOffText(value.users_off)
    );
}

const form = useForm({
    features: differences.value
        .filter((row) => !row.locked_by)
        .map((row) => row.key),
    reason: '',
});

// En producción se pide escribir su nombre para confirmar (como en los cambios masivos).
const confirmation = ref('');
const needsConfirmation = computed(
    () => props.to === 'production' && props.mode === 'apply',
);

function submit() {
    if (!props.application || !props.from || !props.to) {
        return;
    }

    form.post(
        PromotionController.store.url({
            application: props.application.key,
            from: props.from,
            to: props.to,
        }),
        {
            preserveScroll: true,
            onSuccess: () => {
                // Lo copiado ya no es una diferencia: se marca lo que quede.
                form.features = differences.value
                    .filter((row) => !row.locked_by)
                    .map((row) => row.key);
                form.reset('reason');
                confirmation.value = '';
            },
        },
    );
}

const selectClass =
    'h-9 w-full min-w-0 rounded-md border bg-transparent px-2 text-sm shadow-xs dark:bg-input/30';
</script>

<template>
    <Head title="Pasar entre ambientes" />

    <div class="flex flex-col gap-6 p-4">
        <Heading
            title="Pasar entre ambientes"
            description="Compara dos ambientes y copia al destino los flags que marques: encendido, porcentaje y roles."
        />

        <div
            class="grid gap-4 rounded-xl border p-4 sm:grid-cols-[1fr_1fr_auto_1fr] sm:items-end"
        >
            <div class="grid gap-1">
                <Label for="p-app">Aplicación</Label>
                <select id="p-app" v-model="selection.app" :class="selectClass">
                    <option
                        v-for="app in applications"
                        :key="app.key"
                        :value="app.key"
                    >
                        {{ app.name }}
                    </option>
                </select>
            </div>
            <div class="grid gap-1">
                <Label for="p-from">Desde</Label>
                <select
                    id="p-from"
                    v-model="selection.from"
                    :class="selectClass"
                >
                    <option
                        v-for="env in environments"
                        :key="env.key"
                        :value="env.key"
                    >
                        {{ env.name }}
                    </option>
                </select>
            </div>
            <ArrowRight
                class="hidden size-4 self-center text-muted-foreground sm:mt-5 sm:block"
            />
            <div class="grid gap-1">
                <Label for="p-to">Hacia</Label>
                <select id="p-to" v-model="selection.to" :class="selectClass">
                    <option
                        v-for="env in environments"
                        :key="env.key"
                        :value="env.key"
                    >
                        {{ env.name }}
                    </option>
                </select>
            </div>
        </div>

        <p
            v-if="!application"
            class="rounded-xl border p-6 text-center text-sm text-muted-foreground"
        >
            Todavía no hay aplicaciones aprobadas.
        </p>
        <p
            v-else-if="from === to"
            class="rounded-xl border p-6 text-center text-sm text-muted-foreground"
        >
            Elige dos ambientes distintos.
        </p>

        <template v-else>
            <p
                v-if="mode === 'propose'"
                class="rounded-md bg-violet-50 p-3 text-sm text-violet-900 dark:bg-violet-950/40 dark:text-violet-200"
            >
                Tu rol no cambia {{ envName(to) }} directamente: se creará una
                <strong>propuesta</strong> que aprueba un Release Manager o
                Admin en Aprobaciones.
            </p>
            <p
                v-else-if="mode === 'none'"
                class="flex items-center gap-2 rounded-md bg-muted p-3 text-sm"
            >
                <Lock class="size-4" /> Tu rol no puede cambiar
                {{ envName(to) }}: solo puedes ver las diferencias.
            </p>

            <p
                v-if="differences.length === 0"
                class="rounded-xl border p-6 text-center text-sm text-muted-foreground"
            >
                {{ envName(from) }} y {{ envName(to) }} están igual en
                {{ application.name }}.
            </p>

            <form v-else class="grid gap-4" @submit.prevent="submit">
                <div class="overflow-x-auto rounded-xl border">
                    <table class="w-full text-sm">
                        <thead class="bg-muted/50 text-left">
                            <tr>
                                <th class="w-8 p-3"></th>
                                <th class="p-3 font-medium">Flag</th>
                                <th class="p-3 font-medium">
                                    {{ envName(from) }}
                                </th>
                                <th class="p-3 font-medium">
                                    {{ envName(to) }} ahora
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="row in differences"
                                :key="row.key"
                                class="border-t align-top"
                                :class="{ 'opacity-60': row.locked_by }"
                            >
                                <td class="p-3">
                                    <input
                                        v-if="mode !== 'none'"
                                        v-model="form.features"
                                        type="checkbox"
                                        :value="row.key"
                                        :disabled="!!row.locked_by"
                                        :aria-label="`Copiar ${row.name}`"
                                        class="size-4 accent-primary"
                                    />
                                </td>
                                <td class="p-3">
                                    {{ row.name }}
                                    <code
                                        class="block text-xs text-muted-foreground"
                                        >{{ row.key }}</code
                                    >
                                    <span
                                        v-if="row.locked_by"
                                        class="text-xs text-amber-600"
                                    >
                                        Lo está editando {{ row.locked_by }}
                                    </span>
                                </td>
                                <td class="p-3 font-medium whitespace-nowrap">
                                    {{ formatValue(row.source) }}
                                </td>
                                <td
                                    class="p-3 whitespace-nowrap text-muted-foreground"
                                >
                                    {{ formatValue(row.target) }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p v-if="equalCount" class="text-xs text-muted-foreground">
                    {{ equalCount }} flag(s) ya están igual y no se muestran.
                </p>
                <InputError :message="form.errors.features" />

                <template v-if="mode !== 'none'">
                    <div class="grid max-w-xl gap-2">
                        <Label for="p-reason">Motivo</Label>
                        <textarea
                            id="p-reason"
                            v-model="form.reason"
                            rows="2"
                            placeholder="Ej.: Probado en staging, pasa a producción"
                            class="rounded-md border bg-transparent px-3 py-2 text-sm shadow-xs focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                        />
                        <p class="text-xs text-muted-foreground">
                            En el historial queda "Copiado de
                            {{ envName(from) }}: …".
                        </p>
                        <InputError :message="form.errors.reason" />
                    </div>

                    <div v-if="needsConfirmation" class="grid max-w-xl gap-2">
                        <Label for="p-confirm">
                            Es {{ envName(to) }}: escribe
                            <strong>{{ envName(to) }}</strong> para confirmar
                        </Label>
                        <Input
                            id="p-confirm"
                            v-model="confirmation"
                            autocomplete="off"
                        />
                    </div>

                    <div class="flex gap-2">
                        <Button
                            type="submit"
                            :disabled="
                                form.processing ||
                                form.features.length === 0 ||
                                (needsConfirmation &&
                                    confirmation.trim() !== envName(to))
                            "
                        >
                            <template v-if="mode === 'propose'">
                                <Send /> Proponer {{ form.features.length }}
                            </template>
                            <template v-else>
                                Copiar {{ form.features.length }} a
                                {{ envName(to) }}
                            </template>
                        </Button>
                        <Button variant="ghost" as-child>
                            <Link
                                :href="
                                    flagsIndex({
                                        query: { app: application.key },
                                    })
                                "
                                >Volver a Feature Flags</Link
                            >
                        </Button>
                    </div>
                </template>
            </form>
        </template>
    </div>
</template>
