<script setup lang="ts">
import { Search, X } from '@lucide/vue';
import { computed, onMounted, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { jsonRequest } from '@/lib/jsonRequest';

// Interruptor por usuario: a cada usuario elegido se le pone Encendido (lo recibe
// siempre que el flag esté encendido, sin importar el porcentaje ni el rol) o Apagado
// (no lo recibe nunca, aunque su rol o el porcentaje se lo darían). Se eligen con un
// buscador entre los usuarios del sistema que ya consultaron sus flags (el portal los
// anota solos: ApplicationUser). Se guarda su ID; a quien todavía no ha entrado se le
// puede añadir escribiendo su ID o su email. Lo usan "Editar" y "Proponer cambio".
//
// El formulario manda dos textos (un valor por línea): "users" con los encendidos y
// "users_off" con los apagados (EnvironmentFeature::userListsFromForm).
const users = defineModel<string>({ required: true });
const usersOff = defineModel<string>('off', { required: true });

const props = defineProps<{
    appName: string;
    idPrefix: string; // nombres únicos por diálogo
    searchUrl: string; // FeatureFlagController.users de esa celda
    error?: string;
}>();

type UserOption = {
    value: string; // lo que se guarda en la lista (su ID, o el email escrito a mano)
    id: string | null; // null = el portal no lo conoce
    name?: string | null;
    email?: string | null;
    role?: string | null; // nombre legible del rol ("Vendedor")
    last_seen?: string; // "hace 2 horas"
};

type Switch = 'on' | 'off';

const split = (text: string) =>
    text
        .split(/[\s,;]+/)
        .map((value) => value.trim())
        .filter(Boolean);

const onList = computed(() => split(users.value));
const offList = computed(() => split(usersOff.value));

// Todos los elegidos, en el orden en que se eligieron dentro de cada lista.
const selected = computed<{ value: string; state: Switch }[]>(() => [
    ...onList.value.map((value) => ({ value, state: 'on' as Switch })),
    ...offList.value.map((value) => ({ value, state: 'off' as Switch })),
]);

const selectedValues = computed(() => [...onList.value, ...offList.value]);

const join = (values: string[]) => [...new Set(values)].join('\n');

// Pone a un usuario en Encendido o Apagado (y lo quita de la otra lista).
function setState(value: string, state: Switch) {
    const on = onList.value.filter((v) => v !== value);
    const off = offList.value.filter((v) => v !== value);
    users.value = join(state === 'on' ? [...on, value] : on);
    usersOff.value = join(state === 'off' ? [...off, value] : off);
}

// Datos de cada valor elegido, para mostrar "Beto · Vendedor" en vez de "2".
const known = ref<Record<string, UserOption>>({});
const results = ref<UserOption[]>([]);
const query = ref('');
const loading = ref(false);
const failed = ref(false);

let lastRequest = 0;

async function search(withSelected = false) {
    const params = new URLSearchParams();
    if (query.value.trim()) {
        params.set('q', query.value.trim());
    }
    if (withSelected) {
        selectedValues.value.forEach((value) =>
            params.append('selected[]', value),
        );
    }

    const request = ++lastRequest;
    loading.value = true;

    try {
        const { ok, data } = await jsonRequest<{
            results: UserOption[];
            selected: UserOption[];
        }>('GET', `${props.searchUrl}?${params}`);

        if (request !== lastRequest) {
            return; // llegó una búsqueda más nueva
        }

        failed.value = !ok;
        if (ok) {
            results.value = data.results;
            for (const user of [...data.results, ...data.selected]) {
                known.value[user.value] = user;
                if (user.email) {
                    known.value[user.email] = user;
                }
            }
        }
    } catch {
        failed.value = true;
    } finally {
        if (request === lastRequest) {
            loading.value = false;
        }
    }
}

onMounted(() => search(true));

// Buscar al escribir, esperando a que se deje de teclear.
let timer: ReturnType<typeof setTimeout> | undefined;
watch(query, () => {
    clearTimeout(timer);
    timer = setTimeout(() => search(), 250);
});

function add(user: UserOption, state: Switch) {
    known.value[user.value] = user;
    setState(user.value, state);
}

function remove(value: string) {
    users.value = join(onList.value.filter((v) => v !== value));
    usersOff.value = join(offList.value.filter((v) => v !== value));
}

// Encendido, Apagado o null si todavía no está elegido.
function stateOf(user: UserOption): Switch | null {
    return (
        selected.value.find(
            (s) =>
                s.value === user.value ||
                (!!user.email && s.value === user.email),
        )?.state ?? null
    );
}

// Lo escrito, para añadirlo tal cual (alguien que todavía no ha entrado al sistema).
const typed = computed(() => {
    const value = query.value.trim();

    if (
        !value ||
        /[\s,;]/.test(value) ||
        selectedValues.value.includes(value)
    ) {
        return null;
    }

    const matches = results.value.some(
        (user) => user.value === value || user.email === value.toLowerCase(),
    );

    return matches ? null : value;
});

function addTyped(state: Switch = 'on') {
    if (typed.value) {
        setState(
            typed.value.includes('@') ? typed.value.toLowerCase() : typed.value,
            state,
        );
        query.value = '';
    }
}

const onCount = computed(() => onList.value.length);
const offCount = computed(() => offList.value.length);

// "Beto" / "beto@example.com" / "2"
function label(value: string): string {
    const user = known.value[value];

    return user?.name || user?.email || value;
}
</script>

<template>
    <div class="grid gap-2">
        <span class="text-sm font-medium">
            Usuarios concretos
            <span class="font-normal text-muted-foreground">(opcional)</span>
        </span>

        <!-- Elegidos: cada uno con su interruptor -->
        <ul
            v-if="selected.length"
            class="divide-y rounded-md border text-sm"
            :aria-label="`Usuarios concretos de ${appName}`"
        >
            <li
                v-for="s in selected"
                :key="s.value"
                class="flex items-center gap-2 px-3 py-1.5"
            >
                <span
                    class="min-w-0 flex-1 truncate"
                    :title="
                        known[s.value]?.id
                            ? `ID ${known[s.value].id}${known[s.value].email ? ' · ' + known[s.value].email : ''}`
                            : 'Todavía no ha consultado sus flags en este ambiente'
                    "
                >
                    {{ label(s.value) }}
                    <span
                        v-if="known[s.value]?.role"
                        class="text-xs text-muted-foreground"
                        >· {{ known[s.value].role }}</span
                    >
                </span>

                <div
                    class="inline-flex shrink-0 overflow-hidden rounded-md border text-xs"
                    role="radiogroup"
                    :aria-label="`${label(s.value)}: encendido o apagado`"
                >
                    <button
                        type="button"
                        role="radio"
                        :aria-checked="s.state === 'on'"
                        class="px-2 py-1"
                        :class="
                            s.state === 'on'
                                ? 'bg-emerald-600 font-medium text-white'
                                : 'text-muted-foreground hover:bg-muted'
                        "
                        @click="setState(s.value, 'on')"
                    >
                        Encendido
                    </button>
                    <button
                        type="button"
                        role="radio"
                        :aria-checked="s.state === 'off'"
                        class="border-l px-2 py-1"
                        :class="
                            s.state === 'off'
                                ? 'bg-destructive font-medium text-white'
                                : 'text-muted-foreground hover:bg-muted'
                        "
                        @click="setState(s.value, 'off')"
                    >
                        Apagado
                    </button>
                </div>

                <button
                    type="button"
                    class="rounded-full p-0.5 text-muted-foreground hover:bg-muted hover:text-foreground"
                    :aria-label="`Quitar a ${label(s.value)}`"
                    title="Quitar (vuelve a depender de su rol y del porcentaje)"
                    @click="remove(s.value)"
                >
                    <X class="size-4" />
                </button>
            </li>
        </ul>

        <!-- Buscador -->
        <div class="relative">
            <Search
                class="pointer-events-none absolute top-1/2 left-2 size-4 -translate-y-1/2 text-muted-foreground"
            />
            <input
                :id="`${idPrefix}-users`"
                v-model="query"
                type="search"
                autocomplete="off"
                :placeholder="`Buscar en ${appName} por nombre, email o ID`"
                class="h-9 w-full rounded-md border bg-transparent pr-3 pl-8 text-sm shadow-xs focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                @keydown.enter.prevent="addTyped()"
            />
        </div>

        <ul class="max-h-44 overflow-y-auto rounded-md border text-sm">
            <li
                v-for="user in results"
                :key="user.value"
                class="flex items-center gap-2 border-b px-3 py-1.5 last:border-b-0"
            >
                <span class="min-w-0 flex-1">
                    <span class="block truncate">
                        {{ user.name || user.email || `ID ${user.id}` }}
                        <span
                            v-if="user.role"
                            class="text-xs text-muted-foreground"
                            >· {{ user.role }}</span
                        >
                    </span>
                    <span class="block truncate text-xs text-muted-foreground">
                        <template v-if="user.name && user.email"
                            >{{ user.email }} ·
                        </template>
                        ID {{ user.id }} · visto {{ user.last_seen }}
                    </span>
                </span>
                <span
                    v-if="stateOf(user)"
                    class="shrink-0 text-xs text-muted-foreground"
                >
                    {{ stateOf(user) === 'on' ? 'Encendido' : 'Apagado' }}
                </span>
                <template v-else>
                    <button
                        type="button"
                        class="shrink-0 rounded-md border px-2 py-1 text-xs text-emerald-700 hover:bg-emerald-50 dark:text-emerald-400 dark:hover:bg-emerald-950"
                        :aria-label="`Encender para ${user.name || user.email || user.id}`"
                        @click="add(user, 'on')"
                    >
                        Encender
                    </button>
                    <button
                        type="button"
                        class="shrink-0 rounded-md border px-2 py-1 text-xs text-destructive hover:bg-destructive/10"
                        :aria-label="`Apagar para ${user.name || user.email || user.id}`"
                        @click="add(user, 'off')"
                    >
                        Apagar
                    </button>
                </template>
            </li>
            <li v-if="typed" class="flex items-center gap-2 px-3 py-1.5">
                <span class="min-w-0 flex-1">
                    «{{ typed }}»
                    <span class="text-xs text-muted-foreground"
                        >(ID o email de alguien que aún no ha entrado)</span
                    >
                </span>
                <button
                    type="button"
                    class="shrink-0 rounded-md border px-2 py-1 text-xs text-emerald-700 hover:bg-emerald-50 dark:text-emerald-400 dark:hover:bg-emerald-950"
                    @click="addTyped('on')"
                >
                    Encender
                </button>
                <button
                    type="button"
                    class="shrink-0 rounded-md border px-2 py-1 text-xs text-destructive hover:bg-destructive/10"
                    @click="addTyped('off')"
                >
                    Apagar
                </button>
            </li>
            <li
                v-if="!results.length && !typed"
                class="px-3 py-2 text-xs text-muted-foreground"
            >
                <template v-if="loading">Buscando…</template>
                <template v-else-if="failed"
                    >No se pudo cargar la lista de usuarios.</template
                >
                <template v-else-if="query.trim()">Nadie coincide.</template>
                <template v-else
                    >Todavía no ha entrado nadie a {{ appName }} en este
                    ambiente.</template
                >
            </li>
        </ul>

        <p class="text-xs text-muted-foreground">
            Salen los usuarios que ya entraron a {{ appName }} en este ambiente.
            <strong class="font-medium">Encendido:</strong> lo recibe siempre
            que el flag esté encendido, sin importar el porcentaje ni el rol (al
            0 % con usuarios encendidos = solo para ellos).
            <strong class="font-medium">Apagado:</strong> no lo recibe nunca,
            aunque su rol o el porcentaje se lo darían.
            <template v-if="onCount || offCount">
                Ahora: {{ onCount }} encendido(s), {{ offCount }} apagado(s).
            </template>
        </p>
        <InputError :message="error" />
    </div>
</template>
