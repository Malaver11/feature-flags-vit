<script setup lang="ts">
import { Head, Link, router, useForm, usePage, usePoll } from '@inertiajs/vue3';
import {
    Archive,
    ArchiveRestore,
    FolderPlus,
    FolderTree,
    ArrowRightLeft,
    BellRing,
    CalendarClock,
    CalendarX2,
    CornerDownRight,
    Hourglass,
    ListChecks,
    Lock,
    Pencil,
    Power,
    PowerOff,
    Send,
    Trash2,
    UserCheck,
    UserX,
    UserLock,
    Users,
    X,
} from '@lucide/vue';
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import ChangeRequestController from '@/actions/App/Http/Controllers/ChangeRequestController';
import FeatureFlagController from '@/actions/App/Http/Controllers/FeatureFlagController';
import FlagMapController from '@/actions/App/Http/Controllers/FlagMapController';
import ScheduledChangeController from '@/actions/App/Http/Controllers/ScheduledChangeController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import RoleScope from '@/components/RoleScope.vue';
import type { RoleMode } from '@/components/RoleScope.vue';
import ScheduleFields from '@/components/ScheduleFields.vue';
import UserList from '@/components/UserList.vue';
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
import { jsonRequest } from '@/lib/jsonRequest';
import { index as applicationsIndex } from '@/routes/applications';
import { index as approvalsIndex } from '@/routes/approvals';
import { index as flagsIndex } from '@/routes/flags';
import { show as promoteShow } from '@/routes/promote';

// ---- Tipos: describen la forma de los datos que manda el controlador ----
type EnvironmentData = { id: number; key: string; name: string };
// Fase 4: información de la reserva de una celda
type LockInfo = {
    by: string;
    mine: boolean;
    until: string;
    seconds_left: number;
} | null;
// Cambio programado pendiente de una celda
type Scheduled = {
    id: number;
    enabled: boolean;
    percentage: number | null; // null = el que tenga
    run_at: string; // ISO, se muestra en la hora del navegador
    notice_hours: number | null; // null = sin aviso a los usuarios
    paired: boolean; // parte de un horario ("de 9:00 a 13:00")
    group_size: number; // celdas programadas a la vez (todo un ambiente, todos los ambientes)
    by: string;
    reason: string;
    result: string | null; // p. ej. "Ana está editando este flag. Se reintentará."
};
type FlagState = {
    enabled: boolean;
    percentage: number;
    roles: string[]; // roles de la tienda; [] = todos
    users: string[]; // usuarios concretos (ID o email) que lo reciben siempre
    user_labels: string[]; // los mismos, legibles: "Beto (Vendedor)"
    users_off: string[]; // usuarios concretos a los que se les apaga (mandan sobre todo)
    users_off_labels: string[]; // los mismos, legibles
    can_edit: boolean; // Fase 2: lo calcula la Policy en PHP
    can_propose: boolean; // sin permiso de editar, puede proponer (Developer en producción)
    pending_proposals: number; // propuestas esperando aprobación
    version: number; // Fase 4
    lock: LockInfo; // Fase 4
    scheduled: Scheduled[];
};
type Flag = {
    id: number;
    key: string;
    name: string;
    description: string | null;
    description_edited_by: string | null; // null = la informó el sistema
    parent: string | null; // submódulos: key del módulo que lo contiene
    last_used: string | null; // última consulta del código (null = sin datos)
    unused: boolean; // más de 30 días sin que el código lo consulte
    can_edit_description: boolean;
    can_manage: boolean; // caducidad y archivar (Admin y Developer)
    // Editor del mapa
    name_edited_by: string | null; // renombrado a mano (null = nombre del sistema)
    parent_edited_by: string | null; // movido a mano (null = donde lo pone el sistema)
    system_name: string | null; // el que informa el sistema
    system_parent: string | null; // donde lo pone el sistema
    group: boolean; // grupo creado en el portal (no está en el código)
    can_organize: boolean;
    expires_on: string | null; // "2026-12-01"
    expired: boolean; // ya llegó la fecha
    states: Record<string, FlagState>; // ej. states['production']
};
// Flag archivado: fuera de la tabla, solo para restaurarlo o eliminarlo.
type ArchivedFlag = {
    id: number;
    key: string;
    name: string;
    description: string | null;
    archived: string; // "hace 2 días"
    archived_by: string | null;
    last_used: string | null;
    in_use: boolean; // el código lo consultó hace poco
    default: boolean | null; // lo que usará el sistema si se elimina (null = no lo declaró)
    states: Record<
        string,
        {
            enabled: boolean;
            percentage: number;
            roles: string[];
            users: string[];
            users_off: string[];
        }
    >;
    can_restore: boolean;
    can_delete: boolean;
};

// Props que llegan desde FeatureFlagController@index (Inertia::render)
const props = defineProps<{
    environments: EnvironmentData[];
    applications: { key: string; name: string }[]; // solo las aprobadas
    application: { key: string; name: string } | null; // la que se muestra
    flags: Flag[];
    archived: ArchivedFlag[];
    role: { value: string; label: string };
    clientRoles: { value: string; label: string }[];
    // Por ambiente: cuándo lo consultó un sistema de la aplicación (null = nunca).
    readers: Record<string, { last: string; recent: boolean } | null>;
    canOrganize: boolean; // editor del mapa: renombrar, mover, crear grupos
}>();

// ---------------- Selector de proyecto y módulo ----------------

// Clases de los <select> nativos (las mismas que en Historial).
const selectClass =
    'h-9 w-full min-w-0 rounded-md border bg-transparent px-2 text-sm shadow-xs dark:bg-input/30';

// Módulo = lo que detecta el sistema en sus URL o páginas ("modulo-productos"),
// o cualquier flag que tenga submódulos dentro. El resto son flags sueltos.
const MODULE_PREFIX = 'modulo-';
const NONE = ''; // todavía sin elegir: no se muestra la tabla
const ALL = '__todos';
const LOOSE = '__sueltos';
const ONLY = '__solo'; // submódulo: solo la fila del módulo, sin lo de dentro

const childrenOf = computed(() => {
    const map: Record<string, Flag[]> = {};
    for (const flag of props.flags) {
        if (flag.parent && props.flags.some((f) => f.key === flag.parent)) {
            (map[flag.parent] ??= []).push(flag);
        }
    }

    return map;
});

// Los de arriba: sin padre, o con un padre que ya no está en la lista (archivado).
const topLevel = computed(() =>
    props.flags.filter((flag) => !flag.parent || !byKey.value[flag.parent]),
);
const byKey = computed(() =>
    Object.fromEntries(props.flags.map((flag) => [flag.key, flag])),
);

// Todo lo que cuelga de un flag, en orden: cada hijo seguido de lo suyo
// (carpeta › controller › función).
function withDescendants(flag: Flag, seen = new Set<string>()): Flag[] {
    if (seen.has(flag.key)) {
        return [];
    }
    seen.add(flag.key);

    return [
        flag,
        ...(childrenOf.value[flag.key] ?? []).flatMap((child) =>
            withDescendants(child, seen),
        ),
    ];
}

// Sus padres, del más cercano al de arriba del todo.
function ancestorsOf(flag: Flag): Flag[] {
    const list: Flag[] = [];
    const seen = new Set([flag.key]);
    let parent = flag.parent ? byKey.value[flag.parent] : undefined;
    while (parent && !seen.has(parent.key)) {
        list.push(parent);
        seen.add(parent.key);
        parent = parent.parent ? byKey.value[parent.parent] : undefined;
    }

    return list;
}

const isModule = (flag: Flag) =>
    flag.key.startsWith(MODULE_PREFIX) || !!childrenOf.value[flag.key];

const modules = computed(() => topLevel.value.filter(isModule));
const looseFlags = computed(() =>
    topLevel.value.filter((flag) => !isModule(flag)),
);

// Lo elegido va en la URL (?module=...&sub=...) para no perderlo al recargar.
const page = usePage();
const query = new URL(page.url, 'http://x').searchParams;
const selectedModule = ref(query.get('module') ?? NONE);
const selectedSub = ref(query.get('sub') ?? NONE);

// El módulo concreto elegido (no "Todos" ni "Flags sueltos") y sus submódulos.
const currentModule = computed(() =>
    modules.value.find((m) => m.key === selectedModule.value),
);
const submodules = computed(() =>
    currentModule.value
        ? (childrenOf.value[currentModule.value.key] ?? [])
        : [],
);
// La tercera parte del selector solo se llena si el módulo tiene submódulos.
const needsSub = computed(() => submodules.value.length > 0);

// ¿Está lleno todo el selector? Hasta entonces no se muestra la tabla.
const ready = computed(
    () =>
        !!props.application &&
        selectedModule.value !== NONE &&
        (!needsSub.value || selectedSub.value !== NONE),
);

// Si el módulo elegido ya no existe (otra aplicación, se archivó...), hay que elegir otro.
watch(
    () => props.flags,
    () => {
        const module = selectedModule.value;
        const valid =
            module === NONE ||
            module === ALL ||
            (module === LOOSE && looseFlags.value.length > 0) ||
            modules.value.some((m) => m.key === module);

        if (!valid) {
            selectedModule.value = NONE;
        }

        const sub = selectedSub.value;
        const subValid =
            sub === NONE ||
            (needsSub.value &&
                (sub === ALL ||
                    sub === ONLY ||
                    submodules.value.some((f) => f.key === sub)));

        if (!subValid) {
            selectedSub.value = NONE;
        }
    },
    { immediate: true },
);

// Otro módulo: hay que volver a elegir el submódulo.
watch(selectedModule, () => (selectedSub.value = NONE));

watch([selectedModule, selectedSub], ([module, sub]) => {
    const url = new URL(window.location.href);
    for (const [name, value] of [
        ['module', module],
        ['sub', sub],
    ]) {
        if (value === NONE) {
            url.searchParams.delete(name);
        } else {
            url.searchParams.set(name, value);
        }
    }
    window.history.replaceState(window.history.state, '', url);
});

// Otro proyecto: se carga de cero y hay que volver a elegir el módulo.
function selectApplication(key: string) {
    router.get(
        flagsIndex({ query: key ? { app: key } : {} }).url,
        {},
        { preserveScroll: true },
    );
}

// Lo que muestra la tabla, en orden: cada módulo seguido de sus submódulos.
const visibleFlags = computed<Flag[]>(() => {
    const withChildren = (list: Flag[]) =>
        list.flatMap((flag) => withDescendants(flag));

    if (!ready.value) {
        return [];
    }

    if (selectedModule.value === LOOSE) {
        return looseFlags.value;
    }

    const module = currentModule.value;
    if (module) {
        if (!needsSub.value || selectedSub.value === ONLY) {
            return [module];
        }

        if (selectedSub.value === ALL) {
            return withChildren([module]);
        }

        return withChildren(
            submodules.value.filter((f) => f.key === selectedSub.value),
        );
    }

    return [...withChildren(modules.value), ...looseFlags.value];
});

// Submódulo que sale debajo de su módulo (sangrado). Elegido solo, va sin sangría.
const visibleKeys = computed(
    () => new Set(visibleFlags.value.map((flag) => flag.key)),
);
// Cuántos de sus padres están en la tabla: 1 = submódulo, 2 = función de un controller.
const nestDepth = (flag: Flag) =>
    ancestorsOf(flag).filter((parent) => visibleKeys.value.has(parent.key))
        .length;
const isNested = (flag: Flag) => nestDepth(flag) > 0;

// Submódulo cuyo módulo está apagado en ese ambiente: el sistema lo recibe apagado.
// Vale para cualquier nivel: una función dentro de una carpeta apagada también.
function blockedByParent(flag: Flag, env: EnvironmentData): Flag | null {
    return (
        ancestorsOf(flag).find((parent) => !parent.states[env.key]?.enabled) ??
        null
    );
}

// ¿Algún sistema de la aplicación lee este ambiente (en las últimas 24 h)?
// Si no, un cambio aquí no lo nota nadie: se avisa en la cabecera y en Editar/Proponer.
const isRead = (env: EnvironmentData) =>
    props.readers[env.key]?.recent ?? false;

// Migas de pan (breadcrumbs) que muestra el layout arriba.
defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Feature Flags', href: flagsIndex() }],
    },
});

// ---------------- Resumen: qué está encendido y qué no ----------------

// Botón "Encendidos y apagados": todos los flags del proyecto de un vistazo, en un
// ambiente, sin elegir módulo. Cuenta lo que recibe de verdad el sistema: un
// submódulo encendido dentro de un módulo apagado le llega apagado.
const overviewOpen = ref(false);
const overviewEnv = ref(props.environments[0]?.key ?? '');
const overviewFilter = ref<'all' | 'on' | 'off'>('all');
const overviewSearch = ref('');

type OverviewTone = 'on' | 'partial' | 'off' | 'blocked';
type OverviewRow = {
    flag: Flag;
    depth: number;
    on: boolean;
    tone: OverviewTone;
    label: string;
};

function overviewState(
    flag: Flag,
    env: EnvironmentData,
): Pick<OverviewRow, 'on' | 'tone' | 'label'> {
    const state = flag.states[env.key];

    if (!state?.enabled) {
        return { on: false, tone: 'off', label: 'Apagado' };
    }

    const parent = blockedByParent(flag, env);
    if (parent) {
        return {
            on: false,
            tone: 'blocked',
            label: `Apagado por su módulo (${parent.name})`,
        };
    }

    // Encendido, pero no para todos: porcentaje, roles o usuarios concretos.
    const limits: string[] = [];
    if (state.percentage < 100) {
        limits.push(`al ${state.percentage} %`);
    }
    const scope = roleScope(state.roles);
    if (scope.roles_mode === 'only') {
        limits.push(`solo para ${roleLabels(scope.roles)}`);
    } else if (scope.roles_mode === 'except') {
        limits.push(`menos para ${roleLabels(scope.roles)}`);
    }
    if (state.users.length) {
        limits.push(`+ ${state.users.length} usuario(s)`);
    }
    if (state.users_off.length) {
        limits.push(`menos para ${state.users_off.length} usuario(s)`);
    }

    return limits.length
        ? { on: true, tone: 'partial', label: `Encendido ${limits.join(', ')}` }
        : { on: true, tone: 'on', label: 'Encendido' };
}

const overviewEnvironment = computed(() =>
    props.environments.find((env) => env.key === overviewEnv.value),
);

// Todos, en el orden de la tabla: cada módulo con sus submódulos y luego los sueltos.
const overviewAll = computed<OverviewRow[]>(() => {
    const env = overviewEnvironment.value;
    if (!env) {
        return [];
    }

    return [
        ...modules.value.flatMap((m) => withDescendants(m)),
        ...looseFlags.value,
    ].map((flag) => ({
        flag,
        depth: ancestorsOf(flag).length,
        ...overviewState(flag, env),
    }));
});

const overviewCounts = computed(() => {
    const on = overviewAll.value.filter((row) => row.on).length;

    return { on, off: overviewAll.value.length - on };
});

const overviewRows = computed(() => {
    const term = overviewSearch.value.trim().toLowerCase();

    return overviewAll.value.filter(
        (row) =>
            (overviewFilter.value === 'all' ||
                (overviewFilter.value === 'on') === row.on) &&
            (!term ||
                row.flag.name.toLowerCase().includes(term) ||
                row.flag.key.toLowerCase().includes(term)),
    );
});

const overviewToneClass: Record<OverviewTone, string> = {
    on: 'bg-green-50 text-green-700 dark:bg-green-950/40 dark:text-green-300',
    partial:
        'bg-amber-50 text-amber-800 dark:bg-amber-950/40 dark:text-amber-300',
    off: 'bg-muted text-muted-foreground',
    blocked: 'bg-red-50 text-red-700 dark:bg-red-950/40 dark:text-red-300',
};

// "Ir": deja el selector en ese flag para editarlo en la tabla.
async function overviewGo(flag: Flag) {
    // [el flag, su padre, ..., el módulo de arriba]
    const chain = [flag, ...ancestorsOf(flag)];
    const top = chain[chain.length - 1];
    // El submódulo que va en el selector: el hijo directo del módulo (una función
    // de un controller se ve dentro de su controller).
    const sub = chain.length > 1 ? chain[chain.length - 2] : undefined;

    selectedModule.value = sub ? top.key : isModule(flag) ? flag.key : LOOSE;
    overviewOpen.value = false;

    // Cambiar de módulo borra el submódulo elegido: se pone después.
    await nextTick();
    if (sub) {
        selectedSub.value = sub.key;
    } else if (needsSub.value) {
        selectedSub.value = ALL;
    }
}

// ---------------- Reloj para las cuentas regresivas (Fase 4) ----------------

// "now" cambia cada segundo; todo lo que dependa de él se recalcula solo.
const now = ref(Date.now());
let timer: ReturnType<typeof setInterval> | undefined;
onMounted(() => (timer = setInterval(() => (now.value = Date.now()), 1000)));
onUnmounted(() => clearInterval(timer));

// Momento en que llegaron los props: seconds_left se cuenta desde aquí.
const propsReceivedAt = ref(Date.now());
watch(
    () => props.flags,
    () => (propsReceivedAt.value = Date.now()),
);

// Cada 10 s pedimos al servidor solo "flags" para ver reservas de otros.
usePoll(10000, { only: ['flags'] });

// Segundos -> "m:ss"
function formatSeconds(total: number): string {
    const s = Math.max(0, Math.floor(total));

    return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
}

// Segundos que le quedan a la reserva de otra persona sobre una celda.
function lockSecondsLeft(lock: LockInfo): number {
    if (!lock) {
        return 0;
    }

    return lock.seconds_left - (now.value - propsReceivedAt.value) / 1000;
}

// ¿Otra persona tiene reservada esta celda ahora mismo?
function lockedByOther(state: FlagState | undefined): boolean {
    return !!state?.lock && !state.lock.mine && lockSecondsLeft(state.lock) > 0;
}

// ["admin", "seller"] -> "Admin, Vendedor"
function roleLabels(roles: string[]): string {
    return roles
        .map(
            (value) =>
                props.clientRoles.find((r) => r.value === value)?.label ??
                value,
        )
        .join(', ');
}

// Roles de la aplicación que NO reciben el flag (lista vacía = lo reciben todos).
function offRoles(roles: string[]): string[] {
    return roles.length
        ? props.clientRoles
              .map((r) => r.value)
              .filter((value) => !roles.includes(value))
        : [];
}

// Lo guardado (roles que SÍ lo reciben) pasado al formulario de RoleScope.vue:
// si está limitado, se muestra como "Apagar para" los demás roles.
function roleScope(roles: string[]): { roles_mode: RoleMode; roles: string[] } {
    if (!roles.length) {
        return { roles_mode: 'all', roles: [] };
    }

    const off = offRoles(roles);

    return off.length
        ? { roles_mode: 'except', roles: off }
        : { roles_mode: 'only', roles: [...roles] };
}

// ---------------- Diálogo de edición ----------------

// Qué celda (flag + ambiente) se está editando; null = diálogo cerrado.
const editing = ref<{ flag: Flag; env: EnvironmentData } | null>(null);
// Celda cuya reserva estamos pidiendo (para mostrar "Abriendo…")
const opening = ref<string | null>(null);
// Momento (en ms) en que vence NUESTRA reserva
const myLockExpiresAt = ref(0);
const myLockSecondsLeft = computed(
    () => (myLockExpiresAt.value - now.value) / 1000,
);

/**
 * useForm de Inertia: guarda los campos del formulario y además nos da
 * form.errors (errores de validación de Laravel) y form.processing (enviando).
 */
const form = useForm({
    enabled: false,
    percentage: 0,
    roles_mode: 'all' as RoleMode, // ver RoleScope.vue
    roles: [] as string[],
    users: '', // ver UserList.vue: encendido para estos usuarios
    users_off: '', // y apagado para estos
    reason: '', // Fase 3: motivo obligatorio
    version: 0, // Fase 4: versión que vimos al abrir
});

// v-model:open del diálogo: abierto si hay algo en "editing".
const dialogOpen = computed({
    get: () => editing.value !== null,
    set: (open: boolean) => {
        if (!open) {
            void closeEditor();
        }
    },
});

// Rutas de reservar/liberar (las genera Wayfinder desde routes/web.php)
// Los flags se identifican por aplicación + key (la key se repite entre aplicaciones).
const flagRoute = (flag: Flag, env: EnvironmentData) => ({
    application: props.application!.key,
    feature: flag.key,
    environment: env.key,
});
const lockUrl = (flag: Flag, env: EnvironmentData) =>
    FeatureFlagController.lock.url(flagRoute(flag, env));
const unlockUrl = (flag: Flag, env: EnvironmentData) =>
    FeatureFlagController.unlock.url(flagRoute(flag, env));
// Buscador de usuarios concretos (UserList.vue)
const usersUrl = (flag: Flag, env: EnvironmentData) =>
    FeatureFlagController.users.url(flagRoute(flag, env));

type LockResponse = {
    message?: string;
    lock: LockInfo;
    state?: {
        enabled: boolean;
        percentage: number;
        roles: string[];
        users: string[];
        users_off: string[];
        version: number;
    };
};

/**
 * Fase 4: al pulsar "Editar" primero pedimos la reserva al servidor.
 * Solo si la conseguimos se abre el diálogo.
 */
async function openEditor(flag: Flag, env: EnvironmentData) {
    opening.value = `${flag.key}|${env.key}`;

    try {
        const { ok, status, data } = await jsonRequest<LockResponse>(
            'POST',
            lockUrl(flag, env),
        );

        if (status === 409 && data.lock) {
            // Otro usuario tiene el "asiento": decimos quién y cuánto falta.
            toast.error(
                `${data.message} Faltan ${formatSeconds(data.lock.seconds_left)} para que se libere.`,
            );

            return;
        }

        if (!ok || !data.state || !data.lock) {
            toast.error('No se pudo reservar el flag.');

            return;
        }

        // Reserva conseguida: cargamos el formulario con los datos FRESCOS
        // que devolvió el servidor (no con los de la tabla, que podrían ser viejos).
        myLockExpiresAt.value = Date.now() + data.lock.seconds_left * 1000;
        form.defaults({
            enabled: data.state.enabled,
            percentage: data.state.percentage,
            ...roleScope(data.state.roles),
            users: data.state.users.join('\n'),
            users_off: data.state.users_off.join('\n'),
            reason: '',
            version: data.state.version,
        });
        form.reset();
        form.clearErrors();
        editing.value = { flag, env };
    } finally {
        opening.value = null;
    }
}

/**
 * Cerrar o cancelar: liberamos la reserva para que otros puedan editar.
 * (Si el usuario cierra la pestaña sin cancelar, la reserva vence sola en 5 min.)
 */
async function closeEditor() {
    const current = editing.value;
    editing.value = null;

    if (current) {
        await jsonRequest('DELETE', unlockUrl(current.flag, current.env));
    }
}

function save() {
    if (!editing.value) {
        return;
    }

    const { flag, env } = editing.value;

    // Wayfinder genera FeatureFlagController.update.url(...) a partir de la
    // ruta de Laravel, así no escribimos URLs "a mano".
    form.patch(FeatureFlagController.update.url(flagRoute(flag, env)), {
        preserveScroll: true, // no saltar al inicio de la página
        // Al guardar, el servidor ya liberó la reserva: solo cerramos.
        onSuccess: () => (editing.value = null),
    });
}

// ---------------- Descripción: qué hace el flag o módulo ----------------

// Id del flag cuya descripción se está escribiendo (una a la vez).
const describing = ref<number | null>(null);
const descriptionForm = useForm({ description: '' });

function startDescribing(flag: Flag) {
    describing.value = flag.id;
    descriptionForm.description = flag.description ?? '';
    descriptionForm.clearErrors();
}

function saveDescription(flag: Flag) {
    descriptionForm.patch(
        FeatureFlagController.updateDescription.url({
            application: props.application!.key,
            feature: flag.key,
        }),
        {
            preserveScroll: true,
            onSuccess: () => (describing.value = null),
        },
    );
}

// ---------------- Usuarios concretos ----------------

// ["2", "beto@example.com"] -> "+2 usuarios"
const usersLabel = (users: string[]) =>
    users.length === 1 ? '+1 usuario' : `+${users.length} usuarios`;

// ---------------- Ciclo de vida: caducidad, archivar, eliminar ----------------

const featureRoute = (flag: { key: string }) => ({
    application: props.application!.key,
    feature: flag.key,
});

// ---------------- Editor del mapa: acomodar y crear grupos ----------------
// Lo que detecta el sistema se puede renombrar y mover a otro módulo. Lo acomodado a
// mano se mantiene aunque el sistema vuelva a informar sus módulos.

// "Ventas › Facturas": el camino de módulos hasta el flag, para elegir dónde ponerlo.
const pathOf = (flag: Flag) =>
    [...ancestorsOf(flag).reverse(), flag].map((f) => f.name).join(' › ');

// Dónde se puede poner: cualquiera menos él mismo y lo que tiene dentro.
function placesFor(flag: Flag | null) {
    const inside = flag
        ? new Set(withDescendants(flag).map((f) => f.key))
        : new Set<string>();

    return props.flags
        .filter((f) => !inside.has(f.key))
        .map((f) => ({ key: f.key, label: pathOf(f) }))
        .sort((a, b) => a.label.localeCompare(b.label, 'es'));
}

const organizing = ref<Flag | null>(null);
const mapForm = useForm({
    name: '',
    parent: '',
    parent_from_system: false,
});

function openOrganize(flag: Flag) {
    mapForm.defaults({
        name: flag.name_edited_by || flag.group ? flag.name : '',
        parent: flag.parent ?? '',
        parent_from_system: false,
    });
    mapForm.reset();
    mapForm.clearErrors();
    organizing.value = flag;
}

const organizeOpen = computed({
    get: () => organizing.value !== null,
    set: (open: boolean) => {
        if (!open) {
            organizing.value = null;
        }
    },
});

const organizePlaces = computed(() => placesFor(organizing.value));
const systemParentName = computed(() => {
    const key = organizing.value?.system_parent;

    return key ? (byKey.value[key]?.name ?? key) : null;
});

function saveOrganize() {
    if (!organizing.value) {
        return;
    }

    mapForm
        .transform((data) => ({
            name: data.name.trim() || null,
            parent: data.parent || null,
            parent_from_system: data.parent_from_system,
        }))
        .patch(FlagMapController.update.url(featureRoute(organizing.value)), {
            preserveScroll: true,
            onSuccess: () => (organizing.value = null),
        });
}

const groupOpen = ref(false);
const groupForm = useForm({ name: '', parent: '' });
const groupPlaces = computed(() => placesFor(null));

function openGroup() {
    groupForm.reset();
    groupForm.clearErrors();
    groupOpen.value = true;
}

function saveGroup() {
    groupForm
        .transform((data) => ({
            name: data.name.trim(),
            parent: data.parent || null,
        }))
        .post(
            FlagMapController.storeGroup.url({
                application: props.application!.key,
            }),
            {
                preserveScroll: true,
                onSuccess: () => (groupOpen.value = false),
            },
        );
}

// "2026-12-01" -> "1 dic 2026". Se arma con año, mes y día: new Date("2026-12-01")
// sería medianoche UTC y en América saldría el día anterior.
const dateFormat = new Intl.DateTimeFormat('es', { dateStyle: 'medium' });
function formatDate(date: string): string {
    const [y, m, d] = date.split('-').map(Number);

    return dateFormat.format(new Date(y, m - 1, d));
}

// Fecha de caducidad: un diálogo pequeño con la fecha (vacía = sin fecha).
const expiring = ref<Flag | null>(null);
const expiryForm = useForm({ expires_on: '' });

function openExpiry(flag: Flag) {
    expiryForm.defaults({ expires_on: flag.expires_on ?? '' });
    expiryForm.reset();
    expiryForm.clearErrors();
    expiring.value = flag;
}

const expiryOpen = computed({
    get: () => expiring.value !== null,
    set: (open: boolean) => {
        if (!open) {
            expiring.value = null;
        }
    },
});

function saveExpiry(remove = false) {
    if (!expiring.value) {
        return;
    }

    if (remove) {
        expiryForm.expires_on = '';
    }

    expiryForm
        .transform((data) => ({ expires_on: data.expires_on || null }))
        .patch(
            FeatureFlagController.updateExpiry.url(
                featureRoute(expiring.value),
            ),
            {
                preserveScroll: true,
                onSuccess: () => (expiring.value = null),
            },
        );
}

// Archivar: confirmación con lo que pasa (los sistemas siguen recibiendo su valor).
const archiving = ref<Flag | null>(null);
// Sin campos: el tipo solo declara el error "archive" que puede devolver el servidor.
const archiveForm = useForm({} as { archive?: string });

const archiveOpen = computed({
    get: () => archiving.value !== null,
    set: (open: boolean) => {
        if (!open) {
            archiving.value = null;
        }
    },
});

function openArchive(flag: Flag) {
    archiveForm.clearErrors();
    archiving.value = flag;
}

function saveArchive() {
    if (!archiving.value) {
        return;
    }

    archiveForm.post(
        FeatureFlagController.archive.url(featureRoute(archiving.value)),
        {
            preserveScroll: true,
            onSuccess: () => (archiving.value = null),
        },
    );
}

// Archivados: sección plegable debajo de la tabla.
const showArchived = ref(false);

function restore(flag: ArchivedFlag) {
    router.post(
        FeatureFlagController.restore.url(featureRoute(flag)),
        {},
        { preserveScroll: true },
    );
}

// Eliminar (solo Admin): hay que escribir la key del flag.
const deleting = ref<ArchivedFlag | null>(null);
const deleteForm = useForm({ confirmation: '' });

const deleteOpen = computed({
    get: () => deleting.value !== null,
    set: (open: boolean) => {
        if (!open) {
            deleting.value = null;
        }
    },
});

function openDelete(flag: ArchivedFlag) {
    deleteForm.reset();
    deleteForm.clearErrors();
    deleting.value = flag;
}

function saveDelete() {
    if (!deleting.value) {
        return;
    }

    deleteForm.delete(
        FeatureFlagController.destroy.url(featureRoute(deleting.value)),
        {
            preserveScroll: true,
            onSuccess: () => (deleting.value = null),
        },
    );
}

// Resumen de un estado para la lista de archivados: "ON · 100%" / "OFF".
function stateLabel(
    state:
        | {
              enabled: boolean;
              percentage: number;
              users: string[];
              users_off?: string[];
          }
        | undefined,
): string {
    if (!state?.enabled) {
        return 'OFF';
    }

    const off = state.users_off?.length ?? 0;

    return (
        `ON · ${state.percentage}%` +
        (state.users.length ? ` · ${usersLabel(state.users)}` : '') +
        (off ? ` · apagado para ${off} usuario(s)` : '')
    );
}

// ---------------- Apagar / encender todo un ambiente ----------------

// ---------------- Proponer un cambio (aprobación en producción) ----------------

const proposing = ref<{ flag: Flag; env: EnvironmentData } | null>(null);
const proposeForm = useForm({
    enabled: false,
    percentage: 0,
    roles_mode: 'all' as RoleMode,
    roles: [] as string[],
    users: '',
    users_off: '',
    reason: '',
});

function openPropose(flag: Flag, env: EnvironmentData) {
    const state = flag.states[env.key];
    proposeForm.defaults({
        enabled: state.enabled,
        percentage: state.percentage,
        ...roleScope(state.roles),
        users: state.users.join('\n'),
        users_off: state.users_off.join('\n'),
        reason: '',
    });
    proposeForm.reset();
    proposeForm.clearErrors();
    proposing.value = { flag, env };
}

const proposeOpen = computed({
    get: () => proposing.value !== null,
    set: (open: boolean) => {
        if (!open) {
            proposing.value = null;
        }
    },
});

function savePropose() {
    if (!proposing.value) {
        return;
    }

    const { flag, env } = proposing.value;

    proposeForm.post(
        ChangeRequestController.store.url({
            application: props.application!.key,
            feature: flag.key,
            environment: env.key,
        }),
        {
            preserveScroll: true,
            onSuccess: () => (proposing.value = null),
        },
    );
}

// ---------------- Cambios programados ----------------

const dateTimeFormat = new Intl.DateTimeFormat('es', {
    dateStyle: 'medium',
    timeStyle: 'short',
});

const formatRunAt = (iso: string) => dateTimeFormat.format(new Date(iso));

function scheduledLabel(change: Scheduled): string {
    if (!change.enabled) {
        return 'Se apaga';
    }

    return change.percentage
        ? `Se enciende al ${change.percentage}%`
        : 'Se enciende';
}

// Campos de programar comunes a los tres diálogos (ver ScheduleFields).
const scheduleDefaults = () => ({
    run_at: '', // valor del <input type="datetime-local">, en la hora del navegador; se envía en ISO
    until: '', // fin del horario (opcional): ahí se hace lo contrario
    notify: true, // avisar antes a los usuarios del sistema
    notice_hours: 24,
});

// Lo que se envía al servidor: fechas con zona horaria (el servidor está en UTC).
function scheduleData(data: {
    run_at: string;
    until: string;
    notify: boolean;
    notice_hours: number;
}) {
    return {
        run_at: data.run_at ? new Date(data.run_at).toISOString() : '',
        until: data.until ? new Date(data.until).toISOString() : null,
        notice_hours: data.notify ? data.notice_hours : null,
    };
}

const scheduling = ref<{ flag: Flag; env: EnvironmentData } | null>(null);
const scheduleForm = useForm({
    enabled: true,
    percentage: '' as number | '',
    ...scheduleDefaults(),
    reason: '',
});

function openSchedule(flag: Flag, env: EnvironmentData) {
    scheduleForm.reset();
    scheduleForm.clearErrors();
    // Por defecto, lo contrario de lo que tiene ahora.
    scheduleForm.enabled = !flag.states[env.key]?.enabled;
    // El aviso tiene sentido al apagar; al encender se puede marcar a mano.
    scheduleForm.notify = !scheduleForm.enabled;
    scheduling.value = { flag, env };
}

const scheduleOpen = computed({
    get: () => scheduling.value !== null,
    set: (open: boolean) => {
        if (!open) {
            scheduling.value = null;
        }
    },
});

function saveSchedule() {
    if (!scheduling.value) {
        return;
    }

    const { flag, env } = scheduling.value;

    scheduleForm
        .transform((data) => ({
            enabled: data.enabled,
            percentage:
                data.enabled && data.percentage !== '' ? data.percentage : null,
            ...scheduleData(data),
            reason: data.reason,
        }))
        .post(
            ScheduledChangeController.store.url({
                application: props.application!.key,
                feature: flag.key,
                environment: env.key,
            }),
            {
                preserveScroll: true,
                onSuccess: () => (scheduling.value = null),
            },
        );
}

function cancelScheduled(change: Scheduled, flag: Flag, env: EnvironmentData) {
    const what = `el cambio programado de "${flag.name}" en ${env.name} (${formatRunAt(change.run_at)})`;
    let group = false;

    // Programado junto con otros: se puede cancelar todo el grupo o solo este.
    if (change.group_size > 1) {
        group = confirm(
            `Este cambio se programó junto con otros (${change.group_size} flags o ambientes). ` +
                '¿Cancelar todo el grupo?\n\nAceptar: todo el grupo · Cancelar: elegir solo este.',
        );
    }

    if (!group && !confirm(`¿Cancelar ${what}?`)) {
        return;
    }

    router.delete(ScheduledChangeController.destroy.url(change.id), {
        data: { group },
        preserveScroll: true,
    });
}

// Ambiente y acción del diálogo; null = cerrado.
const bulk = ref<{ env: EnvironmentData; enabled: boolean } | null>(null);
const bulkForm = useForm({
    enabled: false,
    features: [] as string[],
    reason: '',
    ...scheduleDefaults(),
});
// Ahora o a una fecha y hora.
const bulkScheduled = ref(false);
// En producción se pide escribir su nombre para confirmar.
const bulkConfirmation = ref('');

// El rol puede cambiar el ambiente si puede cambiar sus celdas (lo decide la Policy).
const canEditEnvironment = (env: EnvironmentData) =>
    visibleFlags.value.some((flag) => flag.states[env.key]?.can_edit);

// Flags que cambiarían: los encendidos al apagar, los apagados al encender.
const bulkCandidates = computed(() => {
    if (!bulk.value) {
        return [];
    }

    const { env, enabled } = bulk.value;

    // Solo los que se ven: con un módulo elegido, "todos" son los de ese módulo.
    return visibleFlags.value.filter(
        (flag) =>
            flag.states[env.key] && flag.states[env.key].enabled !== enabled,
    );
});

const bulkNeedsConfirmation = computed(
    () => bulk.value?.env.key === 'production',
);

function openBulk(env: EnvironmentData, enabled: boolean) {
    bulk.value = { env, enabled };
    bulkConfirmation.value = '';
    bulkScheduled.value = false;
    bulkForm.defaults({
        ...scheduleDefaults(),
        notify: !enabled,
        enabled,
        // Todos marcados menos los que otra persona está editando.
        features: bulkCandidates.value
            .filter((flag) => !lockedByOther(flag.states[env.key]))
            .map((flag) => flag.key),
        reason: '',
    });
    bulkForm.reset();
    bulkForm.clearErrors();
}

const bulkOpen = computed({
    get: () => bulk.value !== null,
    set: (open: boolean) => {
        if (!open) {
            bulk.value = null;
        }
    },
});

function saveBulk() {
    if (!bulk.value) {
        return;
    }

    const route = {
        application: props.application!.key,
        environment: bulk.value.env.key,
    };

    bulkForm
        .transform((data) => ({
            enabled: data.enabled,
            features: data.features,
            reason: data.reason,
            ...(bulkScheduled.value ? scheduleData(data) : {}),
        }))
        .post(
            bulkScheduled.value
                ? ScheduledChangeController.storeBulk.url(route)
                : FeatureFlagController.bulkUpdate.url(route),
            {
                preserveScroll: true,
                onSuccess: () => (bulk.value = null),
            },
        );
}

// ---------------- Un flag en todos los ambientes a la vez ----------------

// Flag y acción del diálogo; null = cerrado.
const everywhere = ref<{ flag: Flag; enabled: boolean } | null>(null);
const everywhereForm = useForm({
    enabled: false,
    environments: [] as string[],
    reason: '',
    ...scheduleDefaults(),
});
const everywhereScheduled = ref(false);
const everywhereConfirmation = ref('');

const canEditSomeEnvironment = (flag: Flag) =>
    props.environments.some((env) => flag.states[env.key]?.can_edit);

// Por qué un ambiente no se puede marcar (null = sí se puede).
function everywhereBlocked(flag: Flag, env: EnvironmentData): string | null {
    const state = flag.states[env.key];

    if (!state?.can_edit) {
        return 'Tu rol no puede cambiar este ambiente.';
    }

    if (lockedByOther(state)) {
        return `Lo está editando ${state.lock?.by}.`;
    }

    return null;
}

// Ambientes donde el flag cambiaría (los demás ya están así).
const everywhereCandidates = computed(() => {
    if (!everywhere.value) {
        return [];
    }

    const { flag, enabled } = everywhere.value;

    return props.environments.filter(
        (env) =>
            flag.states[env.key] && flag.states[env.key].enabled !== enabled,
    );
});

// Ambientes donde ya está como se pide.
const everywhereUnchanged = computed(() =>
    props.environments.filter(
        (env) => !everywhereCandidates.value.includes(env),
    ),
);

// Si entra producción, se pide escribir su nombre para confirmar.
const everywhereProduction = computed(() =>
    props.environments.find(
        (env) =>
            env.key === 'production' &&
            everywhereForm.environments.includes(env.key),
    ),
);

function openEverywhere(flag: Flag, enabled: boolean) {
    everywhere.value = { flag, enabled };
    everywhereConfirmation.value = '';
    everywhereScheduled.value = false;
    everywhereForm.defaults({
        ...scheduleDefaults(),
        notify: !enabled,
        enabled,
        environments: everywhereCandidates.value
            .filter((env) => everywhereBlocked(flag, env) === null)
            .map((env) => env.key),
        reason: '',
    });
    everywhereForm.reset();
    everywhereForm.clearErrors();
}

const everywhereOpen = computed({
    get: () => everywhere.value !== null,
    set: (open: boolean) => {
        if (!open) {
            everywhere.value = null;
        }
    },
});

function saveEverywhere() {
    if (!everywhere.value) {
        return;
    }

    const route = {
        application: props.application!.key,
        feature: everywhere.value.flag.key,
    };

    everywhereForm
        .transform((data) => ({
            enabled: data.enabled,
            environments: data.environments,
            reason: data.reason,
            ...(everywhereScheduled.value ? scheduleData(data) : {}),
        }))
        .post(
            everywhereScheduled.value
                ? ScheduledChangeController.storeEverywhere.url(route)
                : FeatureFlagController.updateEverywhere.url(route),
            {
                preserveScroll: true,
                onSuccess: () => (everywhere.value = null),
            },
        );
}

// ---------------- Editar en grupo (una fila o una columna) ----------------
// Mismo encendido, porcentaje y roles en varias celdas a la vez, como si se editaran
// una a una (FeatureFlagController::updateMany). La lista de usuarios concretos de
// cada celda no se toca.

// Fila = un flag en varios ambientes; columna = varios flags en un ambiente.
const many = ref<
    | { kind: 'row'; flag: Flag }
    | { kind: 'column'; env: EnvironmentData }
    | null
>(null);
const manyForm = useForm({
    features: [] as string[],
    environments: [] as string[],
    enabled: true,
    percentage: 100,
    roles_mode: 'all' as RoleMode,
    roles: [] as string[],
    reason: '',
});
const manyConfirmation = ref('');

// Por qué un flag no se puede marcar en la columna (null = sí se puede).
function manyFlagBlocked(flag: Flag, env: EnvironmentData): string | null {
    const state = flag.states[env.key];

    if (!state?.can_edit) {
        return 'Tu rol no puede cambiarlo.';
    }

    if (lockedByOther(state)) {
        return `Lo está editando ${state.lock?.by}.`;
    }

    return null;
}

function openManyRow(flag: Flag) {
    const editable = props.environments.filter(
        (env) => everywhereBlocked(flag, env) === null,
    );
    // Se parte del valor del primer ambiente que se puede cambiar (normalmente Desarrollo).
    const base = editable.length ? flag.states[editable[0].key] : undefined;

    many.value = { kind: 'row', flag };
    manyConfirmation.value = '';
    manyForm.defaults({
        features: [flag.key],
        environments: editable.map((env) => env.key),
        enabled: base?.enabled ?? true,
        percentage: base?.percentage ?? 100,
        ...roleScope(base?.roles ?? []),
        reason: '',
    });
    manyForm.reset();
    manyForm.clearErrors();
}

function openManyColumn(env: EnvironmentData) {
    many.value = { kind: 'column', env };
    manyConfirmation.value = '';
    manyForm.defaults({
        features: visibleFlags.value
            .filter((flag) => manyFlagBlocked(flag, env) === null)
            .map((flag) => flag.key),
        environments: [env.key],
        enabled: true,
        percentage: 100,
        roles_mode: 'all',
        roles: [],
        reason: '',
    });
    manyForm.reset();
    manyForm.clearErrors();
}

// "Todos" en la columna: marca los flags que se pueden cambiar.
function selectAllMany(env: EnvironmentData) {
    manyForm.features = visibleFlags.value
        .filter((flag) => manyFlagBlocked(flag, env) === null)
        .map((flag) => flag.key);
}

const manyOpen = computed({
    get: () => many.value !== null,
    set: (open: boolean) => {
        if (!open) {
            many.value = null;
        }
    },
});

// Si entra producción, se pide escribir su nombre para confirmar.
const manyProduction = computed(() =>
    props.environments.find(
        (env) =>
            env.key === 'production' && manyForm.environments.includes(env.key),
    ),
);

// Ambientes marcados que ningún sistema lee (el cambio no se notaría).
const manyUnread = computed(() =>
    props.environments.filter(
        (env) => manyForm.environments.includes(env.key) && !isRead(env),
    ),
);

function saveMany() {
    manyForm.post(
        FeatureFlagController.updateMany.url({
            application: props.application!.key,
        }),
        {
            preserveScroll: true,
            onSuccess: () => (many.value = null),
        },
    );
}
</script>

<template>
    <Head title="Feature Flags" />

    <div class="flex flex-col gap-6 p-4">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                title="Feature Flags"
                description="Estado de cada flag por ambiente. Pulsa Editar para reservarlo 5 minutos y cambiarlo (se pedirá un motivo)."
            />
            <div class="flex flex-wrap items-center gap-2">
                <Button
                    v-if="application && flags.length"
                    variant="outline"
                    size="sm"
                    @click="overviewOpen = true"
                >
                    <ListChecks /> Encendidos y apagados
                </Button>
                <Button
                    v-if="application && canOrganize"
                    variant="outline"
                    size="sm"
                    title="Un módulo que no está en el código, para juntar cosas (por ejemplo Ventas)"
                    @click="openGroup"
                >
                    <FolderPlus /> Nuevo grupo
                </Button>
                <Button v-if="application" variant="outline" size="sm" as-child>
                    <Link
                        :href="promoteShow({ query: { app: application.key } })"
                    >
                        <ArrowRightLeft /> Pasar entre ambientes
                    </Link>
                </Button>
                <!-- Fase 2: mostramos el rol del usuario actual -->
                <Badge variant="outline" class="text-sm">
                    Tu rol: {{ role.label }}
                </Badge>
            </div>
        </div>

        <!-- Selector: proyecto (aplicación aprobada) y, dentro, módulo -->
        <div
            v-if="applications.length"
            class="grid gap-3 rounded-xl border p-4 sm:grid-cols-2 lg:grid-cols-3"
        >
            <div class="grid gap-1">
                <Label for="f-app">Proyecto</Label>
                <select
                    id="f-app"
                    :value="application?.key ?? ''"
                    :class="selectClass"
                    @change="
                        selectApplication(
                            ($event.target as HTMLSelectElement).value,
                        )
                    "
                >
                    <option value="" disabled>Elige un proyecto…</option>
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
                <Label for="f-module">Módulo</Label>
                <select
                    id="f-module"
                    v-model="selectedModule"
                    :class="selectClass"
                    :disabled="!application || !flags.length"
                >
                    <option :value="NONE" disabled>
                        {{
                            application
                                ? 'Elige un módulo…'
                                : 'Primero elige un proyecto'
                        }}
                    </option>
                    <option :value="ALL">
                        Todos los módulos ({{ flags.length }})
                    </option>
                    <optgroup v-if="modules.length" label="Módulos">
                        <option
                            v-for="m in modules"
                            :key="m.key"
                            :value="m.key"
                        >
                            {{ m.name
                            }}{{
                                childrenOf[m.key]
                                    ? ` · ${childrenOf[m.key].length} submódulo(s)`
                                    : ''
                            }}
                        </option>
                    </optgroup>
                    <option v-if="looseFlags.length" :value="LOOSE">
                        Flags sueltos, fuera de los módulos ({{
                            looseFlags.length
                        }})
                    </option>
                </select>
            </div>
            <div class="grid gap-1">
                <Label for="f-sub">Submódulo</Label>
                <select
                    id="f-sub"
                    v-model="selectedSub"
                    :class="selectClass"
                    :disabled="!needsSub"
                >
                    <option :value="NONE" :disabled="needsSub">
                        {{
                            needsSub
                                ? 'Elige un submódulo…'
                                : currentModule
                                  ? 'Este módulo no tiene submódulos'
                                  : selectedModule === NONE
                                    ? 'Primero elige un módulo'
                                    : 'No aplica'
                        }}
                    </option>
                    <template v-if="needsSub">
                        <option :value="ALL">
                            El módulo y todos sus submódulos ({{
                                submodules.length
                            }})
                        </option>
                        <option :value="ONLY">Solo el módulo</option>
                        <optgroup label="Submódulos">
                            <option
                                v-for="f in submodules"
                                :key="f.key"
                                :value="f.key"
                            >
                                {{ f.name
                                }}{{
                                    childrenOf[f.key]
                                        ? ` · ${childrenOf[f.key].length} función(es)`
                                        : ''
                                }}
                            </option>
                        </optgroup>
                    </template>
                </select>
            </div>
            <p
                class="text-xs text-muted-foreground sm:col-span-2 lg:col-span-3"
            >
                Los submódulos salen debajo de su módulo (y las funciones,
                debajo de su controller). Si el módulo está apagado, el sistema
                recibe apagado todo lo que hay dentro.
            </p>
        </div>

        <div
            v-if="!applications.length"
            class="rounded-xl border p-8 text-center text-sm text-muted-foreground"
        >
            Todavía no hay aplicaciones aprobadas. Revisa
            <Link :href="applicationsIndex()" class="underline"
                >Aplicaciones</Link
            >.
        </div>

        <!-- Hasta llenar el selector no se muestra nada -->
        <div
            v-else-if="!ready"
            class="rounded-xl border border-dashed p-8 text-center text-sm text-muted-foreground"
        >
            <template v-if="!application">
                Elige un <strong>proyecto</strong> para empezar.
            </template>
            <template v-else-if="!flags.length">
                {{ application.name }} todavía no tiene flags ni módulos.
            </template>
            <template v-else-if="selectedModule === NONE">
                Elige un <strong>módulo</strong> de {{ application.name }}, o
                «Todos los módulos» para verlos todos.
            </template>
            <template v-else>
                Elige un <strong>submódulo</strong> de
                {{ currentModule?.name }}, o «El módulo y todos sus submódulos».
            </template>
        </div>

        <div v-else class="overflow-x-auto rounded-xl border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-left">
                    <tr>
                        <th class="p-3 font-medium">Flag</th>
                        <th
                            v-for="env in environments"
                            :key="env.id"
                            class="p-3 font-medium"
                        >
                            {{ env.name }}
                            <div
                                class="mt-0.5 flex items-center gap-1 text-xs font-normal whitespace-nowrap"
                                :class="
                                    isRead(env)
                                        ? 'text-green-700 dark:text-green-400'
                                        : 'text-muted-foreground'
                                "
                                :title="
                                    isRead(env)
                                        ? `${application?.name} consulta ${env.name}: los cambios aquí se notan en el sistema.`
                                        : `Ningún sistema de ${application?.name} consulta ${env.name}: los cambios aquí no se notan hasta que uno se conecte con el token de este ambiente.`
                                "
                            >
                                <span
                                    class="size-1.5 rounded-full"
                                    :class="
                                        isRead(env)
                                            ? 'bg-green-600'
                                            : 'bg-muted-foreground/50'
                                    "
                                />
                                <template v-if="isRead(env)"
                                    >Lo lee el sistema ·
                                    {{ readers[env.key]?.last }}</template
                                >
                                <template v-else-if="readers[env.key]"
                                    >Sin lectura desde
                                    {{ readers[env.key]?.last }}</template
                                >
                                <template v-else
                                    >Ningún sistema lo lee</template
                                >
                            </div>
                            <div
                                v-if="canEditEnvironment(env)"
                                class="mt-1 flex items-center gap-1 text-xs font-normal whitespace-nowrap"
                            >
                                <span class="text-muted-foreground"
                                    >Todos:</span
                                >
                                <button
                                    type="button"
                                    class="inline-flex items-center gap-1 rounded border px-1.5 py-0.5 hover:bg-muted"
                                    :title="`Apagar todos los flags en ${env.name}`"
                                    @click="openBulk(env, false)"
                                >
                                    <PowerOff class="size-3" /> Apagar
                                </button>
                                <button
                                    type="button"
                                    class="inline-flex items-center gap-1 rounded border px-1.5 py-0.5 hover:bg-muted"
                                    :title="`Encender todos los flags en ${env.name}`"
                                    @click="openBulk(env, true)"
                                >
                                    <Power class="size-3" /> Encender
                                </button>
                                <button
                                    type="button"
                                    class="inline-flex items-center gap-1 rounded border px-1.5 py-0.5 hover:bg-muted"
                                    :title="`Editar varios flags de ${env.name} a la vez`"
                                    @click="openManyColumn(env)"
                                >
                                    <Pencil class="size-3" /> Editar
                                </button>
                            </div>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="!visibleFlags.length" class="border-t">
                        <td
                            :colspan="environments.length + 1"
                            class="p-6 text-center text-muted-foreground"
                        >
                            No hay flags en esta selección.
                        </td>
                    </tr>
                    <tr
                        v-for="flag in visibleFlags"
                        :key="flag.id"
                        class="border-t align-top"
                        :class="{
                            'bg-muted/20': isNested(flag),
                        }"
                    >
                        <!-- Columna con la info del flag -->
                        <td
                            class="p-3"
                            :class="{
                                'pl-8': nestDepth(flag) === 1,
                                'pl-14': nestDepth(flag) >= 2,
                            }"
                        >
                            <div class="flex items-center gap-1 font-medium">
                                <CornerDownRight
                                    v-if="isNested(flag)"
                                    class="size-3.5 shrink-0 text-muted-foreground"
                                />
                                {{ flag.name }}
                            </div>
                            <code class="text-xs text-muted-foreground">{{
                                flag.key
                            }}</code>
                            <p
                                v-if="
                                    flag.group ||
                                    flag.name_edited_by ||
                                    flag.parent_edited_by
                                "
                                class="mt-0.5 flex items-center gap-1 text-xs text-muted-foreground italic"
                            >
                                <FolderTree class="size-3 shrink-0" />
                                <template v-if="flag.group"
                                    >Grupo creado en el portal</template
                                >
                                <template v-else
                                    >Acomodado a mano por
                                    {{
                                        flag.name_edited_by ??
                                        flag.parent_edited_by
                                    }}</template
                                >
                            </p>
                            <form
                                v-if="describing === flag.id"
                                class="mt-2 grid max-w-xs gap-2"
                                @submit.prevent="saveDescription(flag)"
                            >
                                <textarea
                                    v-model="descriptionForm.description"
                                    rows="3"
                                    maxlength="1000"
                                    placeholder="Qué hace, por ejemplo: alta, edición y baja de productos."
                                    class="w-full rounded-md border border-input bg-transparent px-2 py-1 text-xs shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                                />
                                <InputError
                                    :message="
                                        descriptionForm.errors.description
                                    "
                                />
                                <p class="text-xs text-muted-foreground">
                                    Vacía, vuelve a usarse la del sistema.
                                </p>
                                <div class="flex gap-2">
                                    <Button
                                        type="submit"
                                        size="sm"
                                        :disabled="descriptionForm.processing"
                                    >
                                        Guardar
                                    </Button>
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        @click="describing = null"
                                    >
                                        Cancelar
                                    </Button>
                                </div>
                            </form>
                            <template v-else>
                                <p
                                    v-if="flag.description"
                                    class="mt-1 max-w-xs text-xs text-muted-foreground"
                                >
                                    {{ flag.description }}
                                    <span
                                        v-if="flag.description_edited_by"
                                        class="italic"
                                    >
                                        — {{ flag.description_edited_by }}</span
                                    >
                                </p>
                                <p
                                    v-else
                                    class="mt-1 max-w-xs text-xs text-muted-foreground italic"
                                >
                                    Sin descripción.
                                </p>
                                <button
                                    v-if="flag.can_edit_description"
                                    type="button"
                                    class="mt-1 inline-flex items-center gap-1 text-xs text-primary hover:underline"
                                    @click="startDescribing(flag)"
                                >
                                    <Pencil class="size-3" />
                                    {{
                                        flag.description
                                            ? 'Editar descripción'
                                            : 'Escribir qué hace'
                                    }}
                                </button>
                            </template>

                            <p
                                class="mt-1 text-xs"
                                :class="
                                    flag.unused
                                        ? 'font-medium text-amber-600'
                                        : 'text-muted-foreground'
                                "
                            >
                                <template v-if="flag.last_used"
                                    >Último uso en el código:
                                    {{ flag.last_used }}</template
                                >
                                <template v-else
                                    >Sin uso registrado todavía</template
                                ><template v-if="flag.unused">
                                    · sin uso, ¿se puede archivar?</template
                                >
                            </p>

                            <!-- Caducidad (flags temporales) -->
                            <p
                                v-if="flag.expires_on"
                                class="mt-1 flex items-center gap-1 text-xs"
                                :class="
                                    flag.expired
                                        ? 'font-medium text-red-600 dark:text-red-400'
                                        : 'text-muted-foreground'
                                "
                            >
                                <CalendarX2 class="size-3" />
                                <template v-if="flag.expired"
                                    >Caducado el
                                    {{ formatDate(flag.expires_on) }} · ¿se
                                    puede quitar?</template
                                >
                                <template v-else
                                    >Caduca el
                                    {{ formatDate(flag.expires_on) }}</template
                                >
                            </p>

                            <div
                                v-if="flag.can_manage"
                                class="mt-1 flex flex-wrap gap-x-3 gap-y-1 text-xs"
                            >
                                <button
                                    type="button"
                                    class="inline-flex items-center gap-1 text-primary hover:underline"
                                    @click="openExpiry(flag)"
                                >
                                    <CalendarX2 class="size-3" />
                                    {{
                                        flag.expires_on
                                            ? 'Cambiar caducidad'
                                            : 'Poner caducidad'
                                    }}
                                </button>
                                <button
                                    type="button"
                                    class="inline-flex items-center gap-1 text-primary hover:underline"
                                    @click="openArchive(flag)"
                                >
                                    <Archive class="size-3" /> Archivar
                                </button>
                                <button
                                    v-if="flag.can_organize"
                                    type="button"
                                    class="inline-flex items-center gap-1 text-primary hover:underline"
                                    title="Cambiar el nombre o ponerlo dentro de otro módulo"
                                    @click="openOrganize(flag)"
                                >
                                    <FolderTree class="size-3" /> Acomodar
                                </button>
                            </div>

                            <!-- Este flag en todos los ambientes a la vez -->
                            <div
                                v-if="canEditSomeEnvironment(flag)"
                                class="mt-2 flex items-center gap-1 text-xs whitespace-nowrap"
                            >
                                <span class="text-muted-foreground"
                                    >En todos los ambientes:</span
                                >
                                <button
                                    type="button"
                                    class="inline-flex items-center gap-1 rounded border px-1.5 py-0.5 hover:bg-muted"
                                    title="Apagar este flag en todos los ambientes"
                                    @click="openEverywhere(flag, false)"
                                >
                                    <PowerOff class="size-3" /> Apagar
                                </button>
                                <button
                                    type="button"
                                    class="inline-flex items-center gap-1 rounded border px-1.5 py-0.5 hover:bg-muted"
                                    title="Encender este flag en todos los ambientes"
                                    @click="openEverywhere(flag, true)"
                                >
                                    <Power class="size-3" /> Encender
                                </button>
                                <button
                                    type="button"
                                    class="inline-flex items-center gap-1 rounded border px-1.5 py-0.5 hover:bg-muted"
                                    title="Editar este flag en varios ambientes a la vez"
                                    @click="openManyRow(flag)"
                                >
                                    <Pencil class="size-3" /> Editar
                                </button>
                            </div>
                        </td>

                        <!-- Una celda por ambiente -->
                        <td
                            v-for="env in environments"
                            :key="env.id"
                            class="p-3"
                        >
                            <div class="flex flex-col gap-2">
                                <!-- Estado guardado actualmente -->
                                <div class="flex items-center gap-2">
                                    <Badge
                                        :variant="
                                            flag.states[env.key]?.enabled
                                                ? 'default'
                                                : 'secondary'
                                        "
                                        class="w-fit"
                                    >
                                        {{
                                            flag.states[env.key]?.enabled
                                                ? `ON · ${flag.states[env.key].percentage}%`
                                                : 'OFF'
                                        }}
                                    </Badge>
                                </div>

                                <p
                                    v-if="
                                        flag.states[env.key]?.enabled &&
                                        blockedByParent(flag, env)
                                    "
                                    class="flex items-center gap-1 text-xs text-amber-600 dark:text-amber-400"
                                >
                                    <Lock class="size-3" />
                                    Apagado por su módulo ({{
                                        blockedByParent(flag, env)!.name
                                    }})
                                </p>

                                <p
                                    v-if="
                                        flag.states[env.key]?.enabled &&
                                        offRoles(flag.states[env.key].roles)
                                            .length
                                    "
                                    class="flex items-center gap-1 text-xs text-amber-600 dark:text-amber-400"
                                >
                                    <Users class="size-3" />
                                    Apagado para
                                    {{
                                        roleLabels(
                                            offRoles(
                                                flag.states[env.key].roles,
                                            ),
                                        )
                                    }}
                                </p>

                                <!-- Usuarios concretos: lo reciben siempre que esté encendido -->
                                <p
                                    v-if="flag.states[env.key]?.users.length"
                                    class="flex items-center gap-1 text-xs"
                                    :class="
                                        flag.states[env.key].enabled
                                            ? 'text-emerald-700 dark:text-emerald-400'
                                            : 'text-muted-foreground'
                                    "
                                    :title="
                                        flag.states[env.key].user_labels.join(
                                            ', ',
                                        )
                                    "
                                >
                                    <UserCheck class="size-3 shrink-0" />
                                    <!-- Pocos: con nombre; muchos: cuántos (el resto, al pasar el ratón) -->
                                    {{
                                        flag.states[env.key].users.length <= 2
                                            ? flag.states[
                                                  env.key
                                              ].user_labels.join(', ')
                                            : usersLabel(
                                                  flag.states[env.key].users,
                                              )
                                    }}
                                </p>

                                <!-- Usuarios concretos apagados: no lo reciben aunque su rol sí -->
                                <p
                                    v-if="
                                        flag.states[env.key]?.users_off.length
                                    "
                                    class="flex items-center gap-1 text-xs"
                                    :class="
                                        flag.states[env.key].enabled
                                            ? 'text-amber-600 dark:text-amber-400'
                                            : 'text-muted-foreground'
                                    "
                                    :title="
                                        'Apagado para ' +
                                        flag.states[
                                            env.key
                                        ].users_off_labels.join(', ')
                                    "
                                >
                                    <UserX class="size-3 shrink-0" />
                                    Apagado para
                                    {{
                                        flag.states[env.key].users_off.length <=
                                        2
                                            ? flag.states[
                                                  env.key
                                              ].users_off_labels.join(', ')
                                            : `${flag.states[env.key].users_off.length} usuarios`
                                    }}
                                </p>

                                <!-- Fase 4: alguien más lo tiene reservado -->
                                <p
                                    v-if="lockedByOther(flag.states[env.key])"
                                    class="flex items-center gap-1 text-xs text-amber-600 dark:text-amber-400"
                                >
                                    <UserLock class="size-3" />
                                    {{ flag.states[env.key].lock?.by }} ·
                                    {{
                                        formatSeconds(
                                            lockSecondsLeft(
                                                flag.states[env.key].lock,
                                            ),
                                        )
                                    }}
                                </p>

                                <!-- Cambios programados pendientes -->
                                <div
                                    v-for="change in flag.states[env.key]
                                        ?.scheduled ?? []"
                                    :key="change.id"
                                    class="flex items-start gap-1 text-xs text-sky-700 dark:text-sky-400"
                                    :title="`${change.by}: ${change.reason}`"
                                >
                                    <CalendarClock
                                        class="mt-0.5 size-3 shrink-0"
                                    />
                                    <span>
                                        {{ scheduledLabel(change) }}
                                        {{ formatRunAt(change.run_at) }}
                                        <BellRing
                                            v-if="change.notice_hours"
                                            class="inline size-3"
                                            :aria-label="`Con aviso a los usuarios ${change.notice_hours} h antes`"
                                        />
                                        <span
                                            v-if="change.result"
                                            class="block text-amber-600 dark:text-amber-400"
                                            >{{ change.result }}</span
                                        >
                                    </span>
                                    <button
                                        v-if="flag.states[env.key].can_edit"
                                        type="button"
                                        class="rounded hover:bg-muted"
                                        title="Cancelar este cambio programado"
                                        @click="
                                            cancelScheduled(change, flag, env)
                                        "
                                    >
                                        <X class="size-3" />
                                    </button>
                                </div>

                                <div
                                    v-if="flag.states[env.key]?.can_edit"
                                    class="flex flex-wrap gap-1"
                                >
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        class="w-fit"
                                        :disabled="
                                            opening === `${flag.key}|${env.key}`
                                        "
                                        @click="openEditor(flag, env)"
                                    >
                                        <Pencil class="size-3" />
                                        {{
                                            opening === `${flag.key}|${env.key}`
                                                ? 'Abriendo…'
                                                : 'Editar'
                                        }}
                                    </Button>
                                    <Button
                                        size="sm"
                                        variant="ghost"
                                        class="w-fit"
                                        title="Encender o apagar a una fecha y hora"
                                        @click="openSchedule(flag, env)"
                                    >
                                        <CalendarClock class="size-3" />
                                        Programar
                                    </Button>
                                </div>
                                <!-- Punto 6: el Developer en producción propone -->
                                <Button
                                    v-else-if="
                                        flag.states[env.key]?.can_propose
                                    "
                                    size="sm"
                                    variant="outline"
                                    class="w-fit"
                                    title="Lo aplica un Release Manager o Admin cuando lo aprueba"
                                    @click="openPropose(flag, env)"
                                >
                                    <Send class="size-3" /> Proponer cambio
                                </Button>
                                <!-- Fase 2: sin permiso, solo lectura -->
                                <p
                                    v-else
                                    class="flex items-center gap-1 text-xs text-muted-foreground"
                                >
                                    <Lock class="size-3" /> Solo lectura
                                </p>

                                <Link
                                    v-if="
                                        flag.states[env.key]?.pending_proposals
                                    "
                                    :href="approvalsIndex()"
                                    class="flex items-center gap-1 text-xs text-violet-700 hover:underline dark:text-violet-400"
                                >
                                    <Hourglass class="size-3" />
                                    {{
                                        flag.states[env.key]
                                            .pending_proposals === 1
                                            ? '1 propuesta pendiente'
                                            : `${flag.states[env.key].pending_proposals} propuestas pendientes`
                                    }}
                                </Link>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- Flags archivados: los sistemas siguen recibiendo su valor -->
        <section v-if="ready && archived.length" class="grid gap-3">
            <button
                type="button"
                class="flex w-fit items-center gap-2 text-sm font-medium hover:underline"
                @click="showArchived = !showArchived"
            >
                <Archive class="size-4" />
                Archivados ({{ archived.length }})
                <span class="font-normal text-muted-foreground">{{
                    showArchived ? '· ocultar' : '· ver'
                }}</span>
            </button>

            <div v-if="showArchived" class="overflow-x-auto rounded-xl border">
                <p
                    class="border-b bg-muted/50 p-3 text-xs text-muted-foreground"
                >
                    No se pueden cambiar y los sistemas siguen recibiendo el
                    valor que tenían. Restaurados vuelven a la tabla tal cual.
                </p>
                <table class="w-full text-sm">
                    <tbody>
                        <tr
                            v-for="flag in archived"
                            :key="flag.id"
                            class="border-t align-top first:border-t-0"
                        >
                            <td class="p-3">
                                <div class="font-medium">{{ flag.name }}</div>
                                <code class="text-xs text-muted-foreground">{{
                                    flag.key
                                }}</code>
                                <p class="mt-1 text-xs text-muted-foreground">
                                    Archivado {{ flag.archived }}
                                    <template v-if="flag.archived_by"
                                        >por {{ flag.archived_by }}</template
                                    >
                                    ·
                                    <template v-if="flag.last_used"
                                        >último uso en el código:
                                        {{ flag.last_used }}</template
                                    >
                                    <template v-else
                                        >sin uso registrado</template
                                    >
                                </p>
                            </td>
                            <td
                                v-for="env in environments"
                                :key="env.id"
                                class="p-3 whitespace-nowrap"
                            >
                                <span class="text-xs text-muted-foreground"
                                    >{{ env.name }}:</span
                                >
                                <Badge
                                    :variant="
                                        flag.states[env.key]?.enabled
                                            ? 'default'
                                            : 'secondary'
                                    "
                                    class="ml-1"
                                >
                                    {{ stateLabel(flag.states[env.key]) }}
                                </Badge>
                            </td>
                            <td class="p-3">
                                <div class="flex flex-wrap justify-end gap-1">
                                    <Button
                                        v-if="flag.can_restore"
                                        size="sm"
                                        variant="outline"
                                        @click="restore(flag)"
                                    >
                                        <ArchiveRestore class="size-3" />
                                        Restaurar
                                    </Button>
                                    <Button
                                        v-if="flag.can_delete"
                                        size="sm"
                                        variant="ghost"
                                        class="text-red-600 hover:text-red-700 dark:text-red-400"
                                        @click="openDelete(flag)"
                                    >
                                        <Trash2 class="size-3" /> Eliminar
                                    </Button>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <!-- Diálogo de edición: se abre solo si conseguimos la reserva -->
    <Dialog v-model:open="dialogOpen">
        <DialogContent v-if="editing">
            <DialogHeader>
                <DialogTitle>{{ editing.flag.name }}</DialogTitle>
                <DialogDescription>
                    Ambiente: <strong>{{ editing.env.name }}</strong> ·
                    <code>{{ editing.flag.key }}</code>
                </DialogDescription>
            </DialogHeader>

            <p
                v-if="!isRead(editing.env)"
                class="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:bg-amber-950/40 dark:text-amber-300"
            >
                Ningún sistema de {{ application?.name }} está leyendo
                <strong>{{ editing.env.name }}</strong>: este cambio se guarda,
                pero no se notará hasta que un sistema se conecte con el token
                de este ambiente.
            </p>

            <!-- Fase 4: cuenta regresiva de nuestra reserva -->
            <p
                class="rounded-md px-3 py-2 text-sm"
                :class="
                    myLockSecondsLeft > 0
                        ? 'bg-muted'
                        : 'bg-red-50 text-red-700 dark:bg-red-950/40 dark:text-red-300'
                "
            >
                <template v-if="myLockSecondsLeft > 0">
                    Reservado para ti: quedan
                    <strong>{{ formatSeconds(myLockSecondsLeft) }}</strong>
                </template>
                <template v-else>
                    Tu reserva venció. Cierra y vuelve a abrir el flag.
                </template>
            </p>

            <form class="grid gap-4" @submit.prevent="save">
                <!-- Interruptor encendido/apagado -->
                <label class="flex cursor-pointer items-center gap-2 text-sm">
                    <input
                        v-model="form.enabled"
                        type="checkbox"
                        class="size-4 accent-primary"
                    />
                    Encendido
                </label>
                <InputError :message="form.errors.enabled" />

                <!-- Porcentaje de rollout -->
                <div class="grid gap-2">
                    <Label for="percentage">Porcentaje de usuarios</Label>
                    <div class="flex items-center gap-2">
                        <Input
                            id="percentage"
                            v-model.number="form.percentage"
                            type="number"
                            min="0"
                            max="100"
                            class="w-24"
                        />
                        <span class="text-muted-foreground">%</span>
                    </div>
                    <InputError :message="form.errors.percentage" />
                </div>

                <!-- Roles del sistema que reciben el flag -->
                <RoleScope
                    v-if="clientRoles.length"
                    v-model:mode="form.roles_mode"
                    v-model:roles="form.roles"
                    :client-roles="clientRoles"
                    :app-name="application?.name ?? ''"
                    id-prefix="edit"
                    :error="form.errors.roles"
                />

                <UserList
                    v-model="form.users"
                    v-model:off="form.users_off"
                    :app-name="application?.name ?? ''"
                    id-prefix="edit"
                    :search-url="usersUrl(editing.flag, editing.env)"
                    :error="form.errors.users"
                />

                <!-- Fase 3: motivo obligatorio (queda en la auditoría) -->
                <div class="grid gap-2">
                    <Label for="reason">Motivo del cambio</Label>
                    <textarea
                        id="reason"
                        v-model="form.reason"
                        rows="3"
                        placeholder="Ej.: Activamos al 25% para validar con usuarios reales"
                        class="rounded-md border bg-transparent px-3 py-2 text-sm shadow-xs focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    />
                    <InputError :message="form.errors.reason" />
                </div>

                <!-- Fase 4: conflicto de versión o reserva vencida -->
                <InputError :message="form.errors.version" />

                <DialogFooter>
                    <Button
                        type="button"
                        variant="secondary"
                        @click="closeEditor"
                    >
                        Cancelar
                    </Button>
                    <Button
                        type="submit"
                        :disabled="form.processing || myLockSecondsLeft <= 0"
                    >
                        {{ form.processing ? 'Guardando…' : 'Guardar' }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>

    <!-- Apagar / encender todos los flags de un ambiente -->
    <Dialog v-model:open="bulkOpen">
        <DialogContent v-if="bulk" class="sm:max-w-lg">
            <DialogHeader>
                <DialogTitle>
                    {{ bulk.enabled ? 'Encender' : 'Apagar' }} flags en
                    {{ bulk.env.name }}
                </DialogTitle>
                <DialogDescription>
                    <template v-if="bulk.enabled">
                        Los marcados se encienden. Los que estaban al 0 % pasan
                        al 100 %; el resto conserva su porcentaje y sus roles.
                    </template>
                    <template v-else>
                        Los marcados se apagan. Si son módulos, sus pantallas
                        mostrarán "Función no disponible" en
                        {{ application?.name }}.
                    </template>
                </DialogDescription>
            </DialogHeader>

            <p
                v-if="bulkCandidates.length === 0"
                class="text-sm text-muted-foreground"
            >
                Todos los flags ya están
                {{ bulk.enabled ? 'encendidos' : 'apagados' }} en
                {{ bulk.env.name }}.
            </p>

            <form v-else class="grid gap-4" @submit.prevent="saveBulk">
                <div class="flex gap-2" role="radiogroup" aria-label="Cuándo">
                    <Button
                        type="button"
                        size="sm"
                        :variant="bulkScheduled ? 'outline' : 'default'"
                        @click="bulkScheduled = false"
                    >
                        Ahora
                    </Button>
                    <Button
                        type="button"
                        size="sm"
                        :variant="bulkScheduled ? 'default' : 'outline'"
                        @click="bulkScheduled = true"
                    >
                        <CalendarClock class="size-3" /> Programar
                    </Button>
                </div>
                <fieldset class="grid gap-2">
                    <div class="flex items-center justify-between">
                        <legend class="text-sm font-medium">
                            {{ bulkForm.features.length }} de
                            {{ bulkCandidates.length }} marcados
                        </legend>
                        <div class="flex gap-2 text-xs">
                            <button
                                type="button"
                                class="text-primary hover:underline"
                                @click="
                                    bulkForm.features = bulkCandidates
                                        .filter(
                                            (f) =>
                                                !lockedByOther(
                                                    f.states[bulk!.env.key],
                                                ),
                                        )
                                        .map((f) => f.key)
                                "
                            >
                                Todos
                            </button>
                            <button
                                type="button"
                                class="text-primary hover:underline"
                                @click="bulkForm.features = []"
                            >
                                Ninguno
                            </button>
                        </div>
                    </div>
                    <div
                        class="grid max-h-64 gap-1 overflow-y-auto rounded-md border p-2"
                    >
                        <label
                            v-for="flag in bulkCandidates"
                            :key="flag.id"
                            class="flex items-start gap-2 rounded px-1 py-1 text-sm"
                            :class="
                                lockedByOther(flag.states[bulk.env.key])
                                    ? 'opacity-60'
                                    : 'cursor-pointer hover:bg-muted/50'
                            "
                        >
                            <input
                                v-model="bulkForm.features"
                                type="checkbox"
                                :value="flag.key"
                                :disabled="
                                    lockedByOther(flag.states[bulk.env.key])
                                "
                                class="mt-0.5 size-4 accent-primary"
                            />
                            <span>
                                {{ flag.name }}
                                <code class="text-xs text-muted-foreground">{{
                                    flag.key
                                }}</code>
                                <span
                                    v-if="
                                        lockedByOther(flag.states[bulk.env.key])
                                    "
                                    class="block text-xs text-muted-foreground"
                                >
                                    Lo está editando
                                    {{ flag.states[bulk.env.key].lock?.by }}: no
                                    se cambia.
                                </span>
                            </span>
                        </label>
                    </div>
                    <InputError :message="bulkForm.errors.features" />
                </fieldset>

                <template v-if="bulkScheduled">
                    <ScheduleFields
                        v-model:run-at="bulkForm.run_at"
                        v-model:until="bulkForm.until"
                        v-model:notify="bulkForm.notify"
                        v-model:notice-hours="bulkForm.notice_hours"
                        :enabled="bulkForm.enabled"
                        :errors="bulkForm.errors"
                        id-prefix="bulk"
                    />
                </template>

                <div class="grid gap-2">
                    <Label for="bulk-reason">Motivo del cambio</Label>
                    <textarea
                        id="bulk-reason"
                        v-model="bulkForm.reason"
                        rows="2"
                        placeholder="Ej.: Mantenimiento programado de la base de datos"
                        class="rounded-md border bg-transparent px-3 py-2 text-sm shadow-xs focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    />
                    <p class="text-xs text-muted-foreground">
                        Queda en el historial de cada flag.
                    </p>
                    <InputError :message="bulkForm.errors.reason" />
                </div>

                <div v-if="bulkNeedsConfirmation" class="grid gap-2">
                    <Label for="bulk-confirm">
                        Es {{ bulk.env.name }}: escribe
                        <strong>{{ bulk.env.name }}</strong> para confirmar
                    </Label>
                    <Input
                        id="bulk-confirm"
                        v-model="bulkConfirmation"
                        autocomplete="off"
                    />
                </div>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="secondary"
                        @click="bulk = null"
                    >
                        Cancelar
                    </Button>
                    <Button
                        type="submit"
                        :variant="bulk.enabled ? 'default' : 'destructive'"
                        :disabled="
                            bulkForm.processing ||
                            bulkForm.features.length === 0 ||
                            (bulkNeedsConfirmation &&
                                bulkConfirmation.trim() !== bulk.env.name)
                        "
                    >
                        {{
                            bulkForm.processing
                                ? 'Guardando…'
                                : `${bulkScheduled ? 'Programar: ' : ''}${bulk.enabled ? 'Encender' : 'Apagar'} ${bulkForm.features.length}`
                        }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>

    <!-- Un flag en todos los ambientes a la vez -->
    <Dialog v-model:open="everywhereOpen">
        <DialogContent v-if="everywhere" class="sm:max-w-lg">
            <DialogHeader>
                <DialogTitle>
                    {{ everywhere.enabled ? 'Encender' : 'Apagar' }}
                    "{{ everywhere.flag.name }}" en todos los ambientes
                </DialogTitle>
                <DialogDescription>
                    <template v-if="everywhere.enabled">
                        Se enciende en los ambientes marcados. Si estaba al 0 %
                        pasa al 100 %; si no, conserva su porcentaje y sus
                        roles.
                    </template>
                    <template v-else>
                        Se apaga en los ambientes marcados. Si es un módulo, sus
                        pantallas mostrarán "Función no disponible".
                    </template>
                </DialogDescription>
            </DialogHeader>

            <p
                v-if="everywhereCandidates.length === 0"
                class="text-sm text-muted-foreground"
            >
                Ya está {{ everywhere.enabled ? 'encendido' : 'apagado' }} en
                todos los ambientes.
            </p>

            <form v-else class="grid gap-4" @submit.prevent="saveEverywhere">
                <div class="flex gap-2" role="radiogroup" aria-label="Cuándo">
                    <Button
                        type="button"
                        size="sm"
                        :variant="everywhereScheduled ? 'outline' : 'default'"
                        @click="everywhereScheduled = false"
                    >
                        Ahora
                    </Button>
                    <Button
                        type="button"
                        size="sm"
                        :variant="everywhereScheduled ? 'default' : 'outline'"
                        @click="everywhereScheduled = true"
                    >
                        <CalendarClock class="size-3" /> Programar
                    </Button>
                </div>
                <fieldset class="grid gap-2">
                    <legend class="mb-1 text-sm font-medium">Ambientes</legend>
                    <label
                        v-for="env in everywhereCandidates"
                        :key="env.id"
                        class="flex items-start gap-2 rounded px-1 py-1 text-sm"
                        :class="
                            everywhereBlocked(everywhere.flag, env)
                                ? 'opacity-60'
                                : 'cursor-pointer hover:bg-muted/50'
                        "
                    >
                        <input
                            v-model="everywhereForm.environments"
                            type="checkbox"
                            :value="env.key"
                            :disabled="
                                everywhereBlocked(everywhere.flag, env) !== null
                            "
                            class="mt-0.5 size-4 accent-primary"
                        />
                        <span>
                            {{ env.name }}
                            <span
                                v-if="everywhereBlocked(everywhere.flag, env)"
                                class="block text-xs text-muted-foreground"
                            >
                                {{ everywhereBlocked(everywhere.flag, env) }}
                            </span>
                        </span>
                    </label>
                    <p
                        v-if="everywhereUnchanged.length"
                        class="text-xs text-muted-foreground"
                    >
                        Ya
                        {{ everywhere.enabled ? 'encendido' : 'apagado' }} en:
                        {{
                            everywhereUnchanged
                                .map((env) => env.name)
                                .join(', ')
                        }}.
                    </p>
                    <InputError :message="everywhereForm.errors.environments" />
                </fieldset>

                <template v-if="everywhereScheduled">
                    <ScheduleFields
                        v-model:run-at="everywhereForm.run_at"
                        v-model:until="everywhereForm.until"
                        v-model:notify="everywhereForm.notify"
                        v-model:notice-hours="everywhereForm.notice_hours"
                        :enabled="everywhereForm.enabled"
                        :errors="everywhereForm.errors"
                        id-prefix="everywhere"
                    />
                </template>

                <div class="grid gap-2">
                    <Label for="everywhere-reason">Motivo del cambio</Label>
                    <textarea
                        id="everywhere-reason"
                        v-model="everywhereForm.reason"
                        rows="2"
                        placeholder="Ej.: Falla en el módulo de pedidos, se apaga mientras se corrige"
                        class="rounded-md border bg-transparent px-3 py-2 text-sm shadow-xs focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    />
                    <p class="text-xs text-muted-foreground">
                        Queda en el historial de cada ambiente.
                    </p>
                    <InputError :message="everywhereForm.errors.reason" />
                </div>

                <div v-if="everywhereProduction" class="grid gap-2">
                    <Label for="everywhere-confirm">
                        Incluye {{ everywhereProduction.name }}: escribe
                        <strong>{{ everywhereProduction.name }}</strong> para
                        confirmar
                    </Label>
                    <Input
                        id="everywhere-confirm"
                        v-model="everywhereConfirmation"
                        autocomplete="off"
                    />
                </div>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="secondary"
                        @click="everywhere = null"
                    >
                        Cancelar
                    </Button>
                    <Button
                        type="submit"
                        :variant="
                            everywhere.enabled ? 'default' : 'destructive'
                        "
                        :disabled="
                            everywhereForm.processing ||
                            everywhereForm.environments.length === 0 ||
                            (everywhereProduction !== undefined &&
                                everywhereConfirmation.trim() !==
                                    everywhereProduction.name)
                        "
                    >
                        {{
                            everywhereForm.processing
                                ? 'Guardando…'
                                : `${everywhereScheduled ? 'Programar: ' : ''}${everywhere.enabled ? 'Encender' : 'Apagar'} en ${everywhereForm.environments.length}`
                        }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>

    <!-- Programar: encender o apagar a una fecha y hora -->
    <Dialog v-model:open="scheduleOpen">
        <DialogContent v-if="scheduling">
            <DialogHeader>
                <DialogTitle
                    >Programar · {{ scheduling.flag.name }}</DialogTitle
                >
                <DialogDescription>
                    Ambiente: <strong>{{ scheduling.env.name }}</strong> · ahora
                    está
                    {{
                        scheduling.flag.states[scheduling.env.key]?.enabled
                            ? `ON · ${scheduling.flag.states[scheduling.env.key].percentage}%`
                            : 'OFF'
                    }}. Se aplica a tu nombre y con tu permiso.
                </DialogDescription>
            </DialogHeader>

            <form class="grid gap-4" @submit.prevent="saveSchedule">
                <div class="grid gap-2">
                    <Label>Acción</Label>
                    <div class="flex gap-2">
                        <Button
                            type="button"
                            size="sm"
                            :variant="
                                scheduleForm.enabled ? 'default' : 'outline'
                            "
                            @click="scheduleForm.enabled = true"
                        >
                            <Power class="size-3" /> Encender
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            :variant="
                                scheduleForm.enabled ? 'outline' : 'default'
                            "
                            @click="scheduleForm.enabled = false"
                        >
                            <PowerOff class="size-3" /> Apagar
                        </Button>
                    </div>
                    <InputError :message="scheduleForm.errors.enabled" />
                </div>

                <div v-if="scheduleForm.enabled" class="grid gap-2">
                    <Label for="schedule-percentage"
                        >Porcentaje (opcional)</Label
                    >
                    <Input
                        id="schedule-percentage"
                        v-model="scheduleForm.percentage"
                        type="number"
                        min="1"
                        max="100"
                        placeholder="El que tenga (100 % si está al 0)"
                    />
                    <InputError :message="scheduleForm.errors.percentage" />
                </div>

                <ScheduleFields
                    v-model:run-at="scheduleForm.run_at"
                    v-model:until="scheduleForm.until"
                    v-model:notify="scheduleForm.notify"
                    v-model:notice-hours="scheduleForm.notice_hours"
                    :enabled="scheduleForm.enabled"
                    :errors="scheduleForm.errors"
                    id-prefix="schedule"
                />

                <div class="grid gap-2">
                    <Label for="schedule-reason">Motivo</Label>
                    <Input
                        id="schedule-reason"
                        v-model="scheduleForm.reason"
                        placeholder="Por ejemplo: fin de la campaña"
                        required
                    />
                    <InputError :message="scheduleForm.errors.reason" />
                </div>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="secondary"
                        @click="scheduling = null"
                    >
                        Cancelar
                    </Button>
                    <Button type="submit" :disabled="scheduleForm.processing">
                        <CalendarClock /> Programar
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>

    <!-- Punto 6: proponer un cambio que aprobará un Release Manager o Admin -->
    <Dialog v-model:open="proposeOpen">
        <DialogContent v-if="proposing">
            <DialogHeader>
                <DialogTitle>Proponer · {{ proposing.flag.name }}</DialogTitle>
                <DialogDescription>
                    Ambiente: <strong>{{ proposing.env.name }}</strong>. No se
                    aplica hasta que lo apruebe un Release Manager o Admin, en
                    Aprobaciones.
                </DialogDescription>
            </DialogHeader>

            <p
                v-if="!isRead(proposing.env)"
                class="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:bg-amber-950/40 dark:text-amber-300"
            >
                Ningún sistema de {{ application?.name }} está leyendo
                <strong>{{ proposing.env.name }}</strong>: aunque se apruebe, no
                se notará hasta que un sistema se conecte con el token de este
                ambiente.
            </p>

            <form class="grid gap-4" @submit.prevent="savePropose">
                <label class="flex cursor-pointer items-center gap-2 text-sm">
                    <input
                        v-model="proposeForm.enabled"
                        type="checkbox"
                        class="size-4 accent-primary"
                    />
                    Encendido
                </label>
                <InputError :message="proposeForm.errors.enabled" />

                <div class="grid gap-2">
                    <Label for="propose-percentage"
                        >Porcentaje de usuarios</Label
                    >
                    <div class="flex items-center gap-2">
                        <Input
                            id="propose-percentage"
                            v-model.number="proposeForm.percentage"
                            type="number"
                            min="0"
                            max="100"
                            class="w-24"
                        />
                        <span class="text-muted-foreground">%</span>
                    </div>
                    <InputError :message="proposeForm.errors.percentage" />
                </div>

                <RoleScope
                    v-if="clientRoles.length"
                    v-model:mode="proposeForm.roles_mode"
                    v-model:roles="proposeForm.roles"
                    :client-roles="clientRoles"
                    :app-name="application?.name ?? ''"
                    id-prefix="propose"
                    :error="proposeForm.errors.roles"
                />

                <UserList
                    v-model="proposeForm.users"
                    v-model:off="proposeForm.users_off"
                    :app-name="application?.name ?? ''"
                    id-prefix="propose"
                    :search-url="usersUrl(proposing.flag, proposing.env)"
                    :error="proposeForm.errors.users"
                />

                <div class="grid gap-2">
                    <Label for="propose-reason">Motivo</Label>
                    <textarea
                        id="propose-reason"
                        v-model="proposeForm.reason"
                        rows="3"
                        placeholder="Ej.: En staging va bien, subimos al 50 %"
                        class="rounded-md border bg-transparent px-3 py-2 text-sm shadow-xs focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    />
                    <InputError :message="proposeForm.errors.reason" />
                </div>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="secondary"
                        @click="proposing = null"
                    >
                        Cancelar
                    </Button>
                    <Button type="submit" :disabled="proposeForm.processing">
                        <Send /> Enviar propuesta
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>

    <!-- Fecha de caducidad -->
    <!-- Resumen: qué está encendido y qué no, en un ambiente -->
    <Dialog v-model:open="overviewOpen">
        <DialogContent class="flex max-h-[85vh] flex-col sm:max-w-2xl">
            <DialogHeader>
                <DialogTitle>
                    Encendidos y apagados · {{ application?.name }}
                </DialogTitle>
                <DialogDescription>
                    Lo que recibe el sistema en cada ambiente. Un submódulo
                    dentro de un módulo apagado le llega apagado.
                </DialogDescription>
            </DialogHeader>

            <div class="flex flex-wrap items-center gap-2">
                <Button
                    v-for="env in environments"
                    :key="env.key"
                    size="sm"
                    :variant="overviewEnv === env.key ? 'default' : 'outline'"
                    @click="overviewEnv = env.key"
                >
                    {{ env.name }}
                </Button>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <Button
                    size="sm"
                    :variant="overviewFilter === 'all' ? 'secondary' : 'ghost'"
                    @click="overviewFilter = 'all'"
                >
                    Todos ({{ overviewAll.length }})
                </Button>
                <Button
                    size="sm"
                    :variant="overviewFilter === 'on' ? 'secondary' : 'ghost'"
                    @click="overviewFilter = 'on'"
                >
                    <Power class="text-green-600" /> Encendidos ({{
                        overviewCounts.on
                    }})
                </Button>
                <Button
                    size="sm"
                    :variant="overviewFilter === 'off' ? 'secondary' : 'ghost'"
                    @click="overviewFilter = 'off'"
                >
                    <PowerOff /> Apagados ({{ overviewCounts.off }})
                </Button>
                <Input
                    v-model="overviewSearch"
                    placeholder="Buscar…"
                    class="h-8 w-full sm:ml-auto sm:w-48"
                />
            </div>

            <div class="min-h-0 flex-1 overflow-y-auto rounded-md border">
                <p
                    v-if="!overviewRows.length"
                    class="p-6 text-center text-sm text-muted-foreground"
                >
                    No hay flags que coincidan.
                </p>
                <ul v-else class="divide-y text-sm">
                    <li
                        v-for="row in overviewRows"
                        :key="row.flag.key"
                        class="flex items-center gap-3 px-3 py-2"
                    >
                        <CornerDownRight
                            v-if="row.depth"
                            class="size-4 shrink-0 text-muted-foreground"
                            :class="row.depth > 1 ? 'ml-8' : 'ml-2'"
                        />
                        <div class="min-w-0 flex-1">
                            <div class="truncate font-medium">
                                {{ row.flag.name }}
                            </div>
                            <div
                                class="truncate font-mono text-xs text-muted-foreground"
                            >
                                {{ row.flag.key }}
                            </div>
                        </div>
                        <span
                            class="shrink-0 rounded-md px-2 py-0.5 text-xs font-medium"
                            :class="overviewToneClass[row.tone]"
                        >
                            {{ row.label }}
                        </span>
                        <Button
                            size="sm"
                            variant="ghost"
                            title="Verlo en la tabla para cambiarlo"
                            @click="overviewGo(row.flag)"
                        >
                            Ir
                        </Button>
                    </li>
                </ul>
            </div>
        </DialogContent>
    </Dialog>

    <Dialog v-model:open="expiryOpen">
        <DialogContent v-if="expiring" class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>Caducidad · {{ expiring.name }}</DialogTitle>
                <DialogDescription>
                    Para los flags temporales ("quitar antes de diciembre").
                    Cuando llegue la fecha no se apaga nada: el Dashboard y esta
                    página avisan para que alguien lo quite o lo archive.
                </DialogDescription>
            </DialogHeader>

            <form class="grid gap-4" @submit.prevent="saveExpiry()">
                <div class="grid gap-2">
                    <Label for="expires-on">Caduca el</Label>
                    <Input
                        id="expires-on"
                        v-model="expiryForm.expires_on"
                        type="date"
                        class="w-48"
                    />
                    <InputError :message="expiryForm.errors.expires_on" />
                </div>

                <DialogFooter class="gap-2">
                    <Button
                        v-if="expiring.expires_on"
                        type="button"
                        variant="ghost"
                        class="sm:mr-auto"
                        :disabled="expiryForm.processing"
                        @click="saveExpiry(true)"
                    >
                        Quitar la fecha
                    </Button>
                    <Button
                        type="button"
                        variant="secondary"
                        @click="expiring = null"
                    >
                        Cancelar
                    </Button>
                    <Button
                        type="submit"
                        :disabled="
                            expiryForm.processing || !expiryForm.expires_on
                        "
                    >
                        Guardar
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>

    <!-- Editor del mapa: acomodar un flag o módulo -->
    <Dialog v-model:open="organizeOpen">
        <DialogContent v-if="organizing" class="sm:max-w-lg">
            <DialogHeader>
                <DialogTitle>Acomodar · {{ organizing.name }}</DialogTitle>
                <DialogDescription>
                    Solo cambia cómo se ve el mapa en el portal: los sistemas
                    reciben lo mismo. Lo que acomodes aquí se mantiene aunque el
                    sistema vuelva a informar sus módulos.
                </DialogDescription>
            </DialogHeader>

            <form class="grid gap-4" @submit.prevent="saveOrganize">
                <div class="grid gap-2">
                    <Label for="map-name">Nombre</Label>
                    <Input
                        id="map-name"
                        v-model="mapForm.name"
                        maxlength="255"
                        :placeholder="organizing.system_name ?? organizing.name"
                    />
                    <p
                        v-if="!organizing.group"
                        class="text-xs text-muted-foreground"
                    >
                        Vacío = el que informa el sistema ({{
                            organizing.system_name ?? organizing.key
                        }}).
                    </p>
                    <InputError :message="mapForm.errors.name" />
                </div>

                <div class="grid gap-2">
                    <Label for="map-parent">Dentro de</Label>
                    <select
                        id="map-parent"
                        v-model="mapForm.parent"
                        :class="selectClass"
                        :disabled="mapForm.parent_from_system"
                    >
                        <option value="">
                            Arriba del todo (ningún módulo)
                        </option>
                        <option
                            v-for="place in organizePlaces"
                            :key="place.key"
                            :value="place.key"
                        >
                            {{ place.label }}
                        </option>
                    </select>
                    <label
                        v-if="organizing.parent_edited_by"
                        class="flex items-center gap-2 text-xs"
                    >
                        <input
                            v-model="mapForm.parent_from_system"
                            type="checkbox"
                        />
                        Volver a donde lo pone el sistema ({{
                            systemParentName ?? 'arriba del todo'
                        }})
                    </label>
                    <p class="text-xs text-muted-foreground">
                        Si el módulo de destino (o el de origen) está apagado o
                        limitado en algún ambiente, no se puede mover: cambiaría
                        lo que ven los usuarios.
                    </p>
                    <InputError :message="mapForm.errors.parent" />
                </div>

                <DialogFooter class="gap-2">
                    <Button
                        type="button"
                        variant="secondary"
                        @click="organizing = null"
                    >
                        Cancelar
                    </Button>
                    <Button type="submit" :disabled="mapForm.processing">
                        Guardar
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>

    <!-- Editor del mapa: grupo nuevo -->
    <Dialog v-model:open="groupOpen">
        <DialogContent v-if="application" class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>Nuevo grupo · {{ application.name }}</DialogTitle>
                <DialogDescription>
                    Un módulo que no está en el código, para juntar cosas (por
                    ejemplo Ventas). Se crea encendido en todos los ambientes;
                    después, con "Acomodar", pon dentro lo que quieras.
                </DialogDescription>
            </DialogHeader>

            <form class="grid gap-4" @submit.prevent="saveGroup">
                <div class="grid gap-2">
                    <Label for="group-name">Nombre</Label>
                    <Input
                        id="group-name"
                        v-model="groupForm.name"
                        maxlength="100"
                        placeholder="Ventas"
                    />
                    <InputError :message="groupForm.errors.name" />
                </div>
                <div class="grid gap-2">
                    <Label for="group-parent">Dentro de</Label>
                    <select
                        id="group-parent"
                        v-model="groupForm.parent"
                        :class="selectClass"
                    >
                        <option value="">
                            Arriba del todo (ningún módulo)
                        </option>
                        <option
                            v-for="place in groupPlaces"
                            :key="place.key"
                            :value="place.key"
                        >
                            {{ place.label }}
                        </option>
                    </select>
                    <InputError :message="groupForm.errors.parent" />
                </div>

                <DialogFooter class="gap-2">
                    <Button
                        type="button"
                        variant="secondary"
                        @click="groupOpen = false"
                    >
                        Cancelar
                    </Button>
                    <Button
                        type="submit"
                        :disabled="
                            groupForm.processing || !groupForm.name.trim()
                        "
                    >
                        Crear grupo
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>

    <!-- Archivar -->
    <Dialog v-model:open="archiveOpen">
        <DialogContent v-if="archiving" class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>Archivar · {{ archiving.name }}</DialogTitle>
                <DialogDescription>
                    Sale de la tabla y ya no se puede cambiar, pero
                    <strong
                        >los sistemas siguen recibiendo el valor que tiene
                        ahora</strong
                    >: para sus usuarios no cambia nada. Se puede restaurar
                    cuando quieras desde "Archivados".
                </DialogDescription>
            </DialogHeader>

            <ul class="grid gap-1 text-sm">
                <li
                    v-for="env in environments"
                    :key="env.id"
                    class="flex items-center gap-2"
                >
                    <span class="w-24 text-muted-foreground">{{
                        env.name
                    }}</span>
                    <Badge
                        :variant="
                            archiving.states[env.key]?.enabled
                                ? 'default'
                                : 'secondary'
                        "
                    >
                        {{ stateLabel(archiving.states[env.key]) }}
                    </Badge>
                </li>
            </ul>

            <p class="text-xs text-muted-foreground">
                Úsalo para los flags que ya no se tocan (el código ya no los
                consulta o quedaron fijos). No se archiva con cambios
                programados o propuestas pendientes.
            </p>
            <InputError :message="archiveForm.errors.archive" />

            <DialogFooter>
                <Button
                    type="button"
                    variant="secondary"
                    @click="archiving = null"
                >
                    Cancelar
                </Button>
                <Button
                    type="button"
                    :disabled="archiveForm.processing"
                    @click="saveArchive"
                >
                    <Archive /> Archivar
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>

    <!-- Eliminar (solo Admin, solo archivados) -->
    <Dialog v-model:open="deleteOpen">
        <DialogContent v-if="deleting" class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>Eliminar · {{ deleting.name }}</DialogTitle>
                <DialogDescription>
                    Los sistemas dejan de recibirlo y usan su valor por defecto:
                    <strong>{{
                        deleting.default === true ? 'encendido' : 'apagado'
                    }}</strong><template v-if="deleting.default === null">
                        (no lo declaró)</template
                    >. No vuelve aunque el código lo siga declarando. El
                    historial se conserva.
                </DialogDescription>
            </DialogHeader>

            <p
                v-if="deleting.in_use"
                class="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:bg-amber-950/40 dark:text-amber-300"
            >
                El código lo consultó {{ deleting.last_used }}: todavía se usa.
                Si lo eliminas, en esas pantallas pasará a
                {{ deleting.default === true ? 'encendido' : 'apagado' }}.
            </p>

            <form class="grid gap-4" @submit.prevent="saveDelete">
                <div class="grid gap-2">
                    <Label for="delete-confirmation">
                        Escribe <code>{{ deleting.key }}</code> para confirmar
                    </Label>
                    <Input
                        id="delete-confirmation"
                        v-model="deleteForm.confirmation"
                        autocomplete="off"
                    />
                    <InputError :message="deleteForm.errors.confirmation" />
                </div>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="secondary"
                        @click="deleting = null"
                    >
                        Cancelar
                    </Button>
                    <Button
                        type="submit"
                        variant="destructive"
                        :disabled="
                            deleteForm.processing ||
                            deleteForm.confirmation !== deleting.key
                        "
                    >
                        <Trash2 /> Eliminar
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>

    <!-- Editar en grupo: una fila (un flag en varios ambientes) o una columna (varios flags en un ambiente) -->
    <Dialog v-model:open="manyOpen">
        <DialogContent v-if="many" class="max-h-[90vh] overflow-y-auto">
            <DialogHeader>
                <DialogTitle>
                    <template v-if="many.kind === 'row'"
                        >Editar · {{ many.flag.name }}</template
                    >
                    <template v-else
                        >Editar varios flags · {{ many.env.name }}</template
                    >
                </DialogTitle>
                <DialogDescription>
                    Se guarda lo mismo en todas las celdas marcadas, como si las
                    editaras una a una. La lista de usuarios concretos de cada
                    celda no cambia.
                </DialogDescription>
            </DialogHeader>

            <form class="grid gap-4" @submit.prevent="saveMany">
                <!-- Fila: en qué ambientes -->
                <fieldset v-if="many.kind === 'row'" class="grid gap-1">
                    <legend class="mb-1 text-sm font-medium">
                        En estos ambientes
                    </legend>
                    <label
                        v-for="env in environments"
                        :key="env.id"
                        class="flex items-start gap-2 rounded px-1 py-1 text-sm"
                        :class="
                            everywhereBlocked(many.flag, env)
                                ? 'opacity-60'
                                : 'cursor-pointer hover:bg-muted/50'
                        "
                    >
                        <input
                            v-model="manyForm.environments"
                            type="checkbox"
                            :value="env.key"
                            :disabled="
                                everywhereBlocked(many.flag, env) !== null
                            "
                            class="mt-0.5 size-4 accent-primary"
                        />
                        <span>
                            {{ env.name }}
                            <span class="block text-xs text-muted-foreground">
                                {{
                                    everywhereBlocked(many.flag, env) ??
                                    (many.flag.states[env.key]?.enabled
                                        ? `Ahora: ON · ${many.flag.states[env.key].percentage}%`
                                        : 'Ahora: OFF')
                                }}
                            </span>
                        </span>
                    </label>
                    <InputError :message="manyForm.errors.environments" />
                </fieldset>

                <!-- Columna: qué flags -->
                <fieldset v-else class="grid gap-1">
                    <legend
                        class="mb-1 flex w-full items-center gap-2 text-sm font-medium"
                    >
                        Estos flags
                        <button
                            type="button"
                            class="text-xs font-normal text-primary hover:underline"
                            @click="selectAllMany(many.env)"
                        >
                            Todos
                        </button>
                        <button
                            type="button"
                            class="text-xs font-normal text-primary hover:underline"
                            @click="manyForm.features = []"
                        >
                            Ninguno
                        </button>
                    </legend>
                    <div class="max-h-52 overflow-y-auto rounded-md border p-1">
                        <label
                            v-for="flag in visibleFlags"
                            :key="flag.id"
                            class="flex items-start gap-2 rounded px-1 py-1 text-sm"
                            :class="
                                manyFlagBlocked(flag, many.env)
                                    ? 'opacity-60'
                                    : 'cursor-pointer hover:bg-muted/50'
                            "
                        >
                            <input
                                v-model="manyForm.features"
                                type="checkbox"
                                :value="flag.key"
                                :disabled="
                                    manyFlagBlocked(flag, many.env) !== null
                                "
                                class="mt-0.5 size-4 accent-primary"
                            />
                            <span>
                                {{ flag.name }}
                                <span
                                    class="block text-xs text-muted-foreground"
                                >
                                    {{
                                        manyFlagBlocked(flag, many.env) ??
                                        (flag.states[many.env.key]?.enabled
                                            ? `Ahora: ON · ${flag.states[many.env.key].percentage}%`
                                            : 'Ahora: OFF')
                                    }}
                                </span>
                            </span>
                        </label>
                    </div>
                    <InputError :message="manyForm.errors.features" />
                </fieldset>

                <label class="flex cursor-pointer items-center gap-2 text-sm">
                    <input
                        v-model="manyForm.enabled"
                        type="checkbox"
                        class="size-4 accent-primary"
                    />
                    Encendido
                </label>
                <InputError :message="manyForm.errors.enabled" />

                <div class="grid gap-2">
                    <Label for="many-percentage">Porcentaje de usuarios</Label>
                    <div class="flex items-center gap-2">
                        <Input
                            id="many-percentage"
                            v-model.number="manyForm.percentage"
                            type="number"
                            min="0"
                            max="100"
                            class="w-24"
                        />
                        <span class="text-muted-foreground">%</span>
                    </div>
                    <InputError :message="manyForm.errors.percentage" />
                </div>

                <RoleScope
                    v-if="clientRoles.length"
                    v-model:mode="manyForm.roles_mode"
                    v-model:roles="manyForm.roles"
                    :client-roles="clientRoles"
                    :app-name="application?.name ?? ''"
                    id-prefix="many"
                    :error="manyForm.errors.roles"
                />

                <p
                    v-if="manyUnread.length"
                    class="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:bg-amber-950/40 dark:text-amber-300"
                >
                    Ningún sistema de {{ application?.name }} está leyendo
                    <strong>{{
                        manyUnread.map((env) => env.name).join(', ')
                    }}</strong>: ahí el cambio se guarda, pero no se notará.
                </p>

                <div class="grid gap-2">
                    <Label for="many-reason">Motivo del cambio</Label>
                    <textarea
                        id="many-reason"
                        v-model="manyForm.reason"
                        rows="2"
                        placeholder="Ej.: Solo los programadores mientras se termina"
                        class="rounded-md border bg-transparent px-3 py-2 text-sm shadow-xs focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    />
                    <p class="text-xs text-muted-foreground">
                        Queda en el historial de cada celda.
                    </p>
                    <InputError :message="manyForm.errors.reason" />
                </div>

                <div v-if="manyProduction" class="grid gap-2">
                    <Label for="many-confirm">
                        Incluye {{ manyProduction.name }}: escribe
                        <strong>{{ manyProduction.name }}</strong> para
                        confirmar
                    </Label>
                    <Input
                        id="many-confirm"
                        v-model="manyConfirmation"
                        autocomplete="off"
                    />
                </div>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="secondary"
                        @click="many = null"
                    >
                        Cancelar
                    </Button>
                    <Button
                        type="submit"
                        :disabled="
                            manyForm.processing ||
                            manyForm.features.length === 0 ||
                            manyForm.environments.length === 0 ||
                            (manyProduction !== undefined &&
                                manyConfirmation.trim() !== manyProduction.name)
                        "
                    >
                        {{ manyForm.processing ? 'Guardando…' : 'Guardar' }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
