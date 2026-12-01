<script setup lang="ts">
import { Plus, Search, X } from '@lucide/vue';
import { computed, onMounted, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { jsonRequest } from '@/lib/jsonRequest';

// Usuarios concretos (beta testers) que reciben el flag en este ambiente, elegidos con
// un buscador entre los usuarios del sistema que ya consultaron sus flags (el portal
// los anota solos: ApplicationUser). Se guarda su ID; a quien todavía no ha entrado se
// le puede añadir escribiendo su ID o su email. Lo reciben siempre que el flag esté
// encendido, sin importar el porcentaje ni el rol. Lo usan "Editar" y "Proponer cambio".
//
// El formulario sigue mandando un texto (un valor por línea): así el servidor lo trata
// igual que antes (EnvironmentFeature::usersFromForm).
const users = defineModel<string>({ required: true });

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

const selected = computed<string[]>(() =>
    users.value
        .split(/[\s,;]+/)
        .map((value) => value.trim())
        .filter(Boolean),
);

function setSelected(values: string[]) {
    users.value = [...new Set(values)].join('\n');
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
        selected.value.forEach((value) => params.append('selected[]', value));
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

function add(user: UserOption) {
    known.value[user.value] = user;
    setSelected([...selected.value, user.value]);
}

function remove(value: string) {
    setSelected(selected.value.filter((v) => v !== value));
}

const isSelected = (user: UserOption) =>
    selected.value.includes(user.value) ||
    (!!user.email && selected.value.includes(user.email));

// Lo escrito, para añadirlo tal cual (alguien que todavía no ha entrado al sistema).
const typed = computed(() => {
    const value = query.value.trim();

    if (!value || /[\s,;]/.test(value) || selected.value.includes(value)) {
        return null;
    }

    const matches = results.value.some(
        (user) => user.value === value || user.email === value.toLowerCase(),
    );

    return matches ? null : value;
});

function addTyped() {
    if (typed.value) {
        setSelected([
            ...selected.value,
            typed.value.includes('@') ? typed.value.toLowerCase() : typed.value,
        ]);
        query.value = '';
    }
}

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

        <!-- Elegidos -->
        <div v-if="selected.length" class="flex flex-wrap gap-1">
            <span
                v-for="value in selected"
                :key="value"
                class="inline-flex items-center gap-1 rounded-full border bg-muted px-2 py-0.5 text-xs"
                :title="
                    known[value]?.id
                        ? `ID ${known[value].id}${known[value].email ? ' · ' + known[value].email : ''}`
                        : 'Todavía no ha consultado sus flags en este ambiente'
                "
            >
                {{ label(value) }}
                <span v-if="known[value]?.role" class="text-muted-foreground">
                    · {{ known[value].role }}</span
                >
                <button
                    type="button"
                    class="rounded-full hover:bg-background"
                    :aria-label="`Quitar a ${label(value)}`"
                    @click="remove(value)"
                >
                    <X class="size-3" />
                </button>
            </span>
        </div>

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
                @keydown.enter.prevent="addTyped"
            />
        </div>

        <ul class="max-h-44 overflow-y-auto rounded-md border text-sm">
            <li
                v-for="user in results"
                :key="user.value"
                class="border-b last:border-b-0"
            >
                <button
                    type="button"
                    class="flex w-full items-center gap-2 px-3 py-1.5 text-left hover:bg-muted disabled:cursor-default disabled:opacity-50 disabled:hover:bg-transparent"
                    :disabled="isSelected(user)"
                    @click="add(user)"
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
                        <span
                            class="block truncate text-xs text-muted-foreground"
                        >
                            <template v-if="user.name && user.email"
                                >{{ user.email }} ·
                            </template>
                            ID {{ user.id }} · visto {{ user.last_seen }}
                        </span>
                    </span>
                    <span
                        v-if="isSelected(user)"
                        class="text-xs text-muted-foreground"
                        >Elegido</span
                    >
                    <Plus v-else class="size-4 shrink-0 text-primary" />
                </button>
            </li>
            <li v-if="typed">
                <button
                    type="button"
                    class="flex w-full items-center gap-2 px-3 py-1.5 text-left hover:bg-muted"
                    @click="addTyped"
                >
                    <Plus class="size-4 shrink-0 text-primary" />
                    Añadir «{{ typed }}» tal cual
                    <span class="text-xs text-muted-foreground"
                        >(ID o email de alguien que aún no ha entrado)</span
                    >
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
            Los elegidos lo reciben siempre que esté encendido, sin importar el
            porcentaje ni el rol. Al 0 % con usuarios = solo para ellos.
        </p>
        <InputError :message="error" />
    </div>
</template>
