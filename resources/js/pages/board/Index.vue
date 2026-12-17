<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import {
    ArrowRight,
    GripVertical,
    Pencil,
    Plus,
    Search,
    Trash2,
} from '@lucide/vue';
import { computed, reactive, ref, watch } from 'vue';
import AuditLogController from '@/actions/App/Http/Controllers/AuditLogController';
import BoardMoveController from '@/actions/App/Http/Controllers/BoardMoveController';
import ChangeRequestController from '@/actions/App/Http/Controllers/ChangeRequestController';
import ScheduledChangeController from '@/actions/App/Http/Controllers/ScheduledChangeController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import RoleScope from '@/components/RoleScope.vue';
import type { RoleMode } from '@/components/RoleScope.vue';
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
    users_off?: string[]; // usuarios concretos a los que se les apaga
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
    group?: boolean; // programado en grupo: se cancelan y se cambian todos juntos
    single?: boolean; // propuesta de un solo flag: se puede cambiar el valor al editarla
    schedule?: {
        run_at: string; // ISO
        enabled: boolean;
        percentage: number | null;
    };
    revert?: {
        current: FlagValue;
        target: FlagValue;
        changed_since: boolean;
    } | null;
};
// edit no se arrastra: es el botón "Editar" de la tarjeta.
type Action =
    | 'approve'
    | 'reject'
    | 'schedule'
    | 'cancel'
    | 'edit'
    | 'resubmit'
    | 'run'
    | 'revert'
    | 'redo'
    | 'propose_back'
    | 'schedule_back';
type DragAction = Exclude<Action, 'edit'>;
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
    // "+ Nuevo" en Propuesto y Programado: dónde puede crear quien mira.
    create: {
        applications: { key: string; name: string }[];
        propose: boolean;
        schedule: boolean;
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

// ---- Mover tarjetas: un atajo de las acciones de Aprobaciones, Feature Flags e Historial ----
// A qué columna lleva cada acción (Kanban: lo terminado no se mueve; sacarlo de
// Aplicado o Revertido crea un cambio nuevo en la columna de destino).
// 'cancel' se suelta en la zona de abajo, o en Rechazado si es un cambio programado.
const actionTarget: Record<DragAction, ColumnKey | 'cancel'> = {
    approve: 'applied',
    reject: 'rejected',
    schedule: 'scheduled',
    cancel: 'cancel',
    resubmit: 'proposed',
    run: 'applied',
    revert: 'reverted',
    redo: 'applied',
    propose_back: 'proposed',
    schedule_back: 'scheduled',
};

const dragging = ref<{ card: Card; from: ColumnKey } | null>(null);
const over = ref<ColumnKey | 'cancel' | null>(null);

function dragActions(card: Card): DragAction[] {
    return card.actions.filter(
        (action): action is DragAction => action !== 'edit',
    );
}

// La acción que haría soltar la tarjeta que se arrastra en ese sitio, o null si ahí no se puede.
function dropAction(target: ColumnKey | 'cancel'): DragAction | null {
    if (!dragging.value) {
        return null;
    }

    const actions = dragActions(dragging.value.card);
    const found = actions.find((action) => actionTarget[action] === target);

    if (found) {
        return found;
    }

    // Un cambio programado que se suelta en Rechazado: no se aplicará (se cancela).
    if (
        target === 'rejected' &&
        dragging.value.from === 'scheduled' &&
        actions.includes('cancel')
    ) {
        return 'cancel';
    }

    return null;
}

function startDrag(event: DragEvent, card: Card, from: ColumnKey) {
    if (!dragActions(card).length) {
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
const actionHints: Record<DragAction, string> = {
    approve: 'a Aplicado para aprobarla',
    reject: 'a Rechazado para rechazarla',
    schedule: 'a Programado para aprobarla para una fecha',
    resubmit: 'a Propuesto para proponerla otra vez',
    run: 'a Aplicado para aplicarlo ya',
    revert: 'a Revertido para volver atrás',
    redo: 'a Aplicado para rehacer el cambio',
    propose_back: 'a Propuesto para pedir que se vuelva atrás',
    schedule_back: 'a Programado para volver atrás en una fecha',
    cancel: 'abajo para cancelarla',
};

function dragHint(card: Card): string {
    return (
        'Arrástrala ' +
        dragActions(card)
            .map((action) => actionHints[action])
            .join(', o ')
    );
}

// ---- Fechas: el <input type="datetime-local"> va en la hora del navegador; se envía en ISO ----
function localInputValue(date: Date): string {
    const pad = (n: number) => String(n).padStart(2, '0');

    return (
        `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}` +
        `T${pad(date.getHours())}:${pad(date.getMinutes())}`
    );
}

const toIso = (value: string) => (value ? new Date(value).toISOString() : '');

const minRunAt = computed(() => localInputValue(new Date()));

// ---- El diálogo que confirma la acción (con motivo o fecha cuando hace falta) ----
const pending = ref<{
    card: Card;
    from: ColumnKey;
    action: DragAction;
} | null>(null);
const actionForm = useForm({ note: '', reason: '', run_at: '' });

function openAction(card: Card, from: ColumnKey, action: DragAction) {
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

type Field = 'note' | 'reason' | 'run_at';

const actionTexts: Record<
    DragAction,
    { title: string; button: string; fields: Field[]; danger?: boolean }
> = {
    approve: {
        title: 'Aprobar y aplicar',
        button: 'Aprobar',
        fields: ['note'],
    },
    reject: {
        title: 'Rechazar la propuesta',
        button: 'Rechazar',
        fields: ['note'],
        danger: true,
    },
    schedule: {
        title: 'Aprobar para una fecha',
        button: 'Aprobar y programar',
        fields: ['run_at', 'note'],
    },
    resubmit: {
        title: 'Proponer otra vez',
        button: 'Proponer',
        fields: ['reason'],
    },
    run: { title: 'Aplicar ya', button: 'Aplicar ya', fields: [] },
    revert: {
        title: 'Volver atrás',
        button: 'Volver atrás',
        fields: ['reason'],
        danger: true,
    },
    redo: { title: 'Rehacer el cambio', button: 'Rehacer', fields: ['reason'] },
    propose_back: {
        title: 'Proponer volver atrás',
        button: 'Proponer',
        fields: ['reason'],
    },
    schedule_back: {
        title: 'Volver atrás en una fecha',
        button: 'Programar',
        fields: ['run_at', 'reason'],
    },
    cancel: {
        title: 'Cancelar',
        button: 'Sí, cancelar',
        fields: [],
        danger: true,
    },
};

// Lo que pide el campo "Motivo" según la acción.
const reasonPlaceholders: Partial<Record<DragAction, string>> = {
    resubmit: 'Qué cambió desde que se rechazó',
    revert: 'Por qué se vuelve atrás',
    redo: 'Por qué se vuelve a aplicar',
    propose_back: 'Por qué hay que volver atrás',
    schedule_back: 'Por qué se vuelve atrás',
};

// Acciones que dejan el flag como estaba antes o después de un cambio del historial.
const historyActions: DragAction[] = [
    'revert',
    'redo',
    'propose_back',
    'schedule_back',
];

// Cada endpoint da su error en un campo distinto (approve, run, enabled…): el primero que haya
// y que no tenga su propio sitio en el formulario.
const actionError = computed(() => {
    const errors = actionForm.errors as Record<string, string | undefined>;

    return (
        errors.note ??
        errors.reason ??
        Object.entries(errors).find(([key]) => key !== 'run_at')?.[1]
    );
});

function submitAction() {
    if (!pending.value) {
        return;
    }

    const { card, from, action } = pending.value;
    const options = {
        preserveScroll: true,
        onSuccess: () => (pending.value = null),
    };
    const group = card.group ? { query: { group: 1 } } : undefined;

    if (action === 'approve') {
        actionForm
            .transform((data) => ({ note: data.note || null }))
            .post(ChangeRequestController.approve.url(card.ref), options);
    } else if (action === 'reject') {
        actionForm
            .transform((data) => ({ note: data.note }))
            .post(ChangeRequestController.reject.url(card.ref), options);
    } else if (action === 'schedule') {
        actionForm
            .transform((data) => ({
                run_at: toIso(data.run_at),
                note: data.note || null,
            }))
            .post(BoardMoveController.scheduleProposal.url(card.ref), options);
    } else if (action === 'resubmit') {
        actionForm
            .transform((data) => ({ reason: data.reason }))
            .post(BoardMoveController.resubmit.url(card.ref), options);
    } else if (action === 'run') {
        actionForm
            .transform(() => ({}))
            .post(
                BoardMoveController.runScheduled.url(card.ref, group),
                options,
            );
    } else if (action === 'revert') {
        actionForm
            .transform((data) => ({ reason: data.reason }))
            .post(AuditLogController.revert.url(card.ref), options);
    } else if (action === 'redo') {
        actionForm
            .transform((data) => ({ reason: data.reason }))
            .post(BoardMoveController.redo.url(card.ref), options);
    } else if (action === 'propose_back') {
        actionForm
            .transform((data) => ({ reason: data.reason }))
            .post(
                BoardMoveController.proposeFromHistory.url(card.ref),
                options,
            );
    } else if (action === 'schedule_back') {
        actionForm
            .transform((data) => ({
                run_at: toIso(data.run_at),
                reason: data.reason,
            }))
            .post(
                BoardMoveController.scheduleFromHistory.url(card.ref),
                options,
            );
    } else if (from === 'proposed') {
        actionForm.delete(
            ChangeRequestController.cancel.url(card.ref),
            options,
        );
    } else {
        actionForm.delete(
            ScheduledChangeController.destroy.url(card.ref, group),
            options,
        );
    }
}

// ---- Editar una propuesta pendiente o un cambio programado (botón "Editar") ----
const editing = ref<{ card: Card; from: ColumnKey } | null>(null);
const editForm = useForm({
    enabled: true,
    percentage: 100 as number | '',
    roles_mode: 'all' as RoleMode,
    roles: [] as string[],
    users: '',
    users_off: '',
    run_at: '',
    reason: '',
});

const editOpen = computed({
    get: () => editing.value !== null,
    set: (open: boolean) => {
        if (!open) {
            editing.value = null;
        }
    },
});

// Los roles del sistema conectado, para RoleScope.
function roleOptions(labels: Record<string, string>) {
    return Object.entries(labels).map(([value, label]) => ({ value, label }));
}

function openEdit(card: Card, from: ColumnKey) {
    editForm.clearErrors();
    editForm.reason = card.reason ?? '';
    editForm.users = '';
    editForm.users_off = '';
    editForm.roles = [];
    editForm.roles_mode = 'all';
    editForm.run_at = '';

    if (from === 'scheduled' && card.schedule) {
        editForm.enabled = card.schedule.enabled;
        editForm.percentage = card.schedule.percentage ?? '';
        editForm.run_at = localInputValue(new Date(card.schedule.run_at));
    } else {
        const value = card.items[0]?.new_value;
        editForm.enabled = value?.enabled ?? true;
        editForm.percentage = value?.percentage ?? 100;
        editForm.roles = [...(value?.roles ?? [])];
        editForm.roles_mode = editForm.roles.length ? 'only' : 'all';
        editForm.users = (value?.users ?? []).join('\n');
        editForm.users_off = (value?.users_off ?? []).join('\n');
    }

    editing.value = { card, from };
}

function submitEdit() {
    if (!editing.value) {
        return;
    }

    const { card, from } = editing.value;
    const options = {
        preserveScroll: true,
        onSuccess: () => (editing.value = null),
    };

    if (from === 'scheduled') {
        editForm
            .transform((data) => ({
                run_at: toIso(data.run_at),
                enabled: data.enabled,
                percentage:
                    data.enabled && data.percentage !== ''
                        ? data.percentage
                        : null,
                reason: data.reason,
            }))
            .patch(
                BoardMoveController.updateScheduled.url(
                    card.ref,
                    card.group ? { query: { group: 1 } } : undefined,
                ),
                options,
            );

        return;
    }

    editForm
        .transform((data) =>
            card.single
                ? {
                      enabled: data.enabled,
                      percentage: data.percentage === '' ? 0 : data.percentage,
                      roles: data.roles,
                      roles_mode: data.roles_mode,
                      users: data.users,
                      users_off: data.users_off,
                      reason: data.reason,
                  }
                : { reason: data.reason },
        )
        .patch(BoardMoveController.updateProposal.url(card.ref), options);
}

const editError = computed(() => {
    const errors = editForm.errors as Record<string, string | undefined>;

    return Object.entries(errors).find(
        ([key]) => !['reason', 'run_at', 'roles', 'users'].includes(key),
    )?.[1];
});

// ---- "+ Nuevo": crear una propuesta o un cambio programado desde el tablero ----
type Catalog = {
    roles: Record<string, string>;
    environments: {
        key: string;
        name: string;
        propose: boolean;
        schedule: boolean;
    }[];
    features: CatalogFeature[];
};
type CatalogFeature = {
    key: string;
    name: string;
    parent: string | null; // módulo que lo contiene, como en Feature Flags
    states: Record<string, FlagValue>;
};

const creating = ref<'propose' | 'schedule' | null>(null);
const catalog = ref<Catalog | null>(null);
const catalogError = ref('');
const loadingCatalog = ref(false);
const createForm = useForm({
    application: '',
    feature: '',
    environment: '',
    enabled: true,
    percentage: 100 as number | '',
    roles_mode: 'all' as RoleMode,
    roles: [] as string[],
    users: '',
    users_off: '',
    run_at: '',
    reason: '',
});

const createOpen = computed({
    get: () => creating.value !== null,
    set: (open: boolean) => {
        if (!open) {
            creating.value = null;
        }
    },
});

function openCreate(mode: 'propose' | 'schedule') {
    createForm.reset();
    createForm.clearErrors();
    catalog.value = null;
    catalogError.value = '';

    // Si el tablero ya está filtrado por una aplicación, se empieza por ella.
    const filtered = props.filters.application;
    if (
        filtered &&
        props.create.applications.some((app) => app.key === filtered)
    ) {
        createForm.application = filtered;
    } else if (props.create.applications.length === 1) {
        createForm.application = props.create.applications[0].key;
    }

    creating.value = mode;
    loadCatalog();
}

async function loadCatalog() {
    catalog.value = null;
    catalogError.value = '';
    createForm.feature = '';
    createForm.environment = '';
    pick.module = '';
    pick.sub = '';
    pick.fn = '';

    if (!createForm.application) {
        return;
    }

    loadingCatalog.value = true;
    const result = await jsonRequest<Catalog>(
        'GET',
        BoardMoveController.catalog.url({
            query: { application: createForm.application },
        }),
    );
    loadingCatalog.value = false;

    if (!result.ok) {
        catalogError.value =
            'No se pudieron cargar los flags de la aplicación.';

        return;
    }

    catalog.value = result.data;

    // Si solo hay un ambiente posible, ya queda elegido.
    if (createEnvironments.value.length === 1) {
        createForm.environment = createEnvironments.value[0].key;
    }
}

// Ambientes donde quien mira puede proponer (o programar) según su rol.
const createEnvironments = computed(
    () =>
        catalog.value?.environments.filter((environment) =>
            creating.value === 'schedule'
                ? environment.schedule
                : environment.propose,
        ) ?? [],
);

// Cómo está ahora el flag elegido en el ambiente elegido.
const createCurrent = computed<FlagValue>(() => {
    const feature = catalog.value?.features.find(
        (item) => item.key === createForm.feature,
    );

    return feature && createForm.environment
        ? (feature.states[createForm.environment] ?? null)
        : null;
});

// Al elegir flag y ambiente se parte de lo que tiene, pero al revés (encender si está apagado).
watch(createCurrent, (current) => {
    if (!current) {
        return;
    }

    createForm.enabled = !current.enabled;
    createForm.roles = [...(current.roles ?? [])];
    createForm.roles_mode = createForm.roles.length ? 'only' : 'all';
    createForm.users = (current.users ?? []).join('\n');
    createForm.users_off = (current.users_off ?? []).join('\n');

    if (creating.value === 'schedule') {
        createForm.percentage = '';
    } else {
        createForm.percentage =
            current.percentage > 0 || current.enabled
                ? current.percentage
                : 100;
    }
});

// ---- Elegir el flag como en Feature Flags: módulo › submódulo › función ----
// Los módulos son los de arriba que tienen algo dentro (o key "modulo-…"); el resto, sueltos.
// En cada nivel "" = el de arriba entero (por ejemplo, el módulo y no uno de sus submódulos).
const pick = reactive({ module: '', sub: '', fn: '' });

const catalogByKey = computed<Record<string, CatalogFeature>>(() =>
    Object.fromEntries(
        (catalog.value?.features ?? []).map((flag) => [flag.key, flag]),
    ),
);

const catalogChildren = computed(() => {
    const map: Record<string, CatalogFeature[]> = {};
    for (const flag of catalog.value?.features ?? []) {
        if (flag.parent && catalogByKey.value[flag.parent]) {
            (map[flag.parent] ??= []).push(flag);
        }
    }

    return map;
});

const catalogTop = computed(() =>
    (catalog.value?.features ?? []).filter(
        (flag) => !flag.parent || !catalogByKey.value[flag.parent],
    ),
);
const isCatalogModule = (flag: CatalogFeature) =>
    flag.key.startsWith('modulo-') || !!catalogChildren.value[flag.key];
const catalogModules = computed(() => catalogTop.value.filter(isCatalogModule));
const catalogLoose = computed(() =>
    catalogTop.value.filter((flag) => !isCatalogModule(flag)),
);

// Todo lo que cuelga de un flag (sin él), con su nivel para sangrarlo: controller › función.
function descendantsOf(
    key: string,
    depth = 0,
    seen = new Set<string>(),
): { flag: CatalogFeature; depth: number }[] {
    if (seen.has(key)) {
        return [];
    }
    seen.add(key);

    return (catalogChildren.value[key] ?? []).flatMap((child) => [
        { flag: child, depth },
        ...descendantsOf(child.key, depth + 1, seen),
    ]);
}

const pickSubs = computed(() =>
    pick.module ? (catalogChildren.value[pick.module] ?? []) : [],
);
const pickFns = computed(() => (pick.sub ? descendantsOf(pick.sub) : []));

watch(
    () => pick.module,
    () => {
        pick.sub = '';
        pick.fn = '';
    },
);
watch(
    () => pick.sub,
    () => (pick.fn = ''),
);
watch(
    () => [pick.module, pick.sub, pick.fn],
    () => (createForm.feature = pick.fn || pick.sub || pick.module),
);

// Si el módulo (o un submódulo de arriba) está apagado en ese ambiente, el sistema
// recibe apagado todo lo de dentro: se avisa, como en Feature Flags.
const createBlockedBy = computed(() => {
    let parentKey = catalogByKey.value[createForm.feature]?.parent;
    const seen = new Set<string>();
    while (parentKey && !seen.has(parentKey)) {
        seen.add(parentKey);
        const parent = catalogByKey.value[parentKey];
        if (!parent) {
            return null;
        }
        if (!parent.states[createForm.environment]?.enabled) {
            return parent;
        }
        parentKey = parent.parent;
    }

    return null;
});

const createReady = computed(() =>
    Boolean(createForm.feature && createForm.environment),
);

function submitCreate() {
    if (!creating.value || !createReady.value) {
        return;
    }

    const route = {
        application: createForm.application,
        feature: createForm.feature,
        environment: createForm.environment,
    };
    const options = {
        preserveScroll: true,
        onSuccess: () => (creating.value = null),
    };

    if (creating.value === 'schedule') {
        createForm
            .transform((data) => ({
                enabled: data.enabled,
                percentage:
                    data.enabled && data.percentage !== ''
                        ? data.percentage
                        : null,
                run_at: toIso(data.run_at),
                until: null,
                notice_hours: null,
                reason: data.reason,
            }))
            .post(ScheduledChangeController.store.url(route), options);

        return;
    }

    createForm
        .transform((data) => ({
            enabled: data.enabled,
            percentage: data.percentage === '' ? 0 : data.percentage,
            roles: data.roles,
            roles_mode: data.roles_mode,
            users: data.users,
            users_off: data.users_off,
            reason: data.reason,
        }))
        .post(ChangeRequestController.store.url(route), options);
}

const createError = computed(() => {
    const errors = createForm.errors as Record<string, string | undefined>;

    return Object.entries(errors).find(
        ([key]) => !['reason', 'run_at', 'roles', 'users'].includes(key),
    )?.[1];
});

// Clases comunes para los <select> nativos.
const selectClass =
    'h-9 w-full min-w-0 rounded-md border bg-transparent px-2 text-sm shadow-xs dark:bg-input/30';
</script>

<template>
    <Head title="Tablero" />

    <div class="flex min-w-0 flex-col gap-6 p-4">
        <Heading
            title="Tablero"
            description="Por dónde va cada cambio de los flags y quién lo hizo. Crea propuestas o cambios programados con «+ Nuevo», corrígelos con «Editar» y arrastra las tarjetas a otra columna para moverlas (lo que tu rol permita), o ábrelas para verlas en su página."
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
                    <div class="flex items-center gap-1">
                        <Button
                            v-if="
                                create.applications.length &&
                                ((column.key === 'proposed' &&
                                    create.propose) ||
                                    (column.key === 'scheduled' &&
                                        create.schedule))
                            "
                            type="button"
                            size="sm"
                            variant="ghost"
                            class="h-7 px-2"
                            :title="
                                column.key === 'proposed'
                                    ? 'Nueva propuesta'
                                    : 'Nuevo cambio programado'
                            "
                            @click="
                                openCreate(
                                    column.key === 'proposed'
                                        ? 'propose'
                                        : 'schedule',
                                )
                            "
                        >
                            <Plus class="size-3.5" />
                            Nuevo
                        </Button>
                        <Badge variant="secondary">
                            {{ columns[column.key].total }}
                        </Badge>
                    </div>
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
                    :draggable="dragActions(card).length > 0"
                    :title="
                        dragActions(card).length ? dragHint(card) : undefined
                    "
                    class="grid gap-2 rounded-lg border bg-card p-3 text-sm shadow-xs transition hover:border-primary/50"
                    :class="{
                        'cursor-grab active:cursor-grabbing':
                            dragActions(card).length,
                        'opacity-40': dragging?.card.id === card.id,
                    }"
                    @dragstart="startDrag($event, card, column.key)"
                    @dragend="endDrag"
                >
                    <div class="flex items-start justify-between gap-2">
                        <span class="flex items-start gap-1 font-medium">
                            <GripVertical
                                v-if="dragActions(card).length"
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
                        <span class="flex items-center gap-2">
                            <button
                                v-if="card.actions.includes('edit')"
                                type="button"
                                class="inline-flex items-center gap-1 rounded px-1 text-foreground hover:bg-muted"
                                @click.prevent.stop="openEdit(card, column.key)"
                            >
                                <Pencil class="size-3" />
                                Editar
                            </button>
                            {{ card.time }}
                        </span>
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
                    <template v-else-if="pending.action === 'schedule'">
                        Se aprueba ahora y los cambios se aplican solos en
                        <strong>{{ pending.card.environment }}</strong> a la
                        hora que elijas.
                    </template>
                    <template v-else-if="pending.action === 'resubmit'">
                        Se crea una propuesta nueva con los mismos cambios; la
                        rechazada queda como estaba en el historial.
                    </template>
                    <template v-else-if="pending.action === 'run'">
                        Se aplica{{
                            pending.card.group ? 'n todos los del grupo' : ''
                        }}
                        ahora en
                        <strong>{{ pending.card.environment }}</strong>, sin
                        esperar a la hora programada.
                    </template>
                    <template v-else-if="pending.action === 'revert'">
                        El flag vuelve a como estaba antes de este cambio en
                        <strong>{{ pending.card.environment }}</strong>.
                    </template>
                    <template v-else-if="pending.action === 'redo'">
                        El flag vuelve a quedar como lo dejó el cambio que se
                        deshizo, en
                        <strong>{{ pending.card.environment }}</strong>.
                    </template>
                    <template v-else-if="pending.action === 'propose_back'">
                        Se crea una propuesta para dejar el flag como estaba; la
                        aprueba quien pueda cambiar
                        <strong>{{ pending.card.environment }}</strong>.
                    </template>
                    <template v-else-if="pending.action === 'schedule_back'">
                        El flag vuelve a como estaba a la hora que elijas, en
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
                                    historyActions.includes(pending.action) &&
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
                        historyActions.includes(pending.action) &&
                        pending.card.revert?.changed_since
                    "
                    class="rounded-md bg-amber-50 p-2 text-xs text-amber-800 dark:bg-amber-950/40 dark:text-amber-300"
                >
                    Hubo cambios después de este: también se pierden.
                </p>

                <div
                    v-if="actionTexts[pending.action].fields.includes('run_at')"
                    class="grid gap-2"
                >
                    <Label for="b-run-at">Fecha y hora</Label>
                    <Input
                        id="b-run-at"
                        v-model="actionForm.run_at"
                        type="datetime-local"
                        :min="minRunAt"
                        required
                    />
                    <InputError :message="actionForm.errors.run_at" />
                </div>
                <div
                    v-if="actionTexts[pending.action].fields.includes('note')"
                    class="grid gap-2"
                >
                    <Label for="b-note">
                        {{
                            pending.action === 'reject'
                                ? 'Motivo del rechazo'
                                : 'Nota para quien la propuso (opcional)'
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
                    v-if="actionTexts[pending.action].fields.includes('reason')"
                    class="grid gap-2"
                >
                    <Label for="b-reason">Motivo</Label>
                    <Input
                        id="b-reason"
                        v-model="actionForm.reason"
                        required
                        :placeholder="reasonPlaceholders[pending.action]"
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
                            actionTexts[pending.action].danger
                                ? 'destructive'
                                : 'default'
                        "
                        :disabled="actionForm.processing"
                    >
                        {{ actionTexts[pending.action].button }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>

    <!-- Editar: propuesta pendiente (valor y motivo) o cambio programado (fecha, valor y motivo) -->
    <Dialog v-model:open="editOpen">
        <DialogContent v-if="editing" class="max-h-[90vh] overflow-y-auto">
            <DialogHeader>
                <DialogTitle>Editar: {{ editing.card.title }}</DialogTitle>
                <DialogDescription>
                    <template v-if="editing.from === 'scheduled'">
                        Cambia cuándo y cómo se aplica en
                        <strong>{{ editing.card.environment }}</strong>{{
                            editing.card.group
                                ? ' (todos los cambios del grupo)'
                                : ''
                        }}.
                    </template>
                    <template v-else-if="editing.card.single">
                        La propuesta sigue pendiente con el valor nuevo; quien
                        aprueba verá lo que cambiaste.
                    </template>
                    <template v-else>
                        Es una propuesta de varios flags: aquí solo se cambia el
                        motivo. Para cambiar los valores, retírala y crea otra.
                    </template>
                </DialogDescription>
            </DialogHeader>

            <form class="grid gap-4" @submit.prevent="submitEdit">
                <div v-if="editing.from === 'scheduled'" class="grid gap-2">
                    <Label for="e-run-at">Fecha y hora</Label>
                    <Input
                        id="e-run-at"
                        v-model="editForm.run_at"
                        type="datetime-local"
                        :min="minRunAt"
                        required
                    />
                    <InputError :message="editForm.errors.run_at" />
                </div>

                <template
                    v-if="editing.from === 'scheduled' || editing.card.single"
                >
                    <div class="grid gap-2">
                        <Label for="e-enabled">Acción</Label>
                        <select
                            id="e-enabled"
                            v-model="editForm.enabled"
                            :class="selectClass"
                        >
                            <option :value="true">Encender</option>
                            <option :value="false">Apagar</option>
                        </select>
                    </div>
                    <div v-if="editForm.enabled" class="grid gap-2">
                        <Label for="e-percentage">Porcentaje</Label>
                        <Input
                            id="e-percentage"
                            v-model.number="editForm.percentage"
                            type="number"
                            :min="editing.from === 'scheduled' ? 1 : 0"
                            max="100"
                            :placeholder="
                                editing.from === 'scheduled'
                                    ? 'Vacío = el que tenga'
                                    : undefined
                            "
                        />
                    </div>
                    <template v-if="editing.from === 'proposed'">
                        <RoleScope
                            v-if="roleOptions(editing.card.role_labels).length"
                            v-model:mode="editForm.roles_mode"
                            v-model:roles="editForm.roles"
                            :client-roles="
                                roleOptions(editing.card.role_labels)
                            "
                            :app-name="editing.card.title"
                            id-prefix="board-edit"
                            :error="editForm.errors.roles"
                        />
                        <div class="grid gap-2">
                            <Label for="e-users">
                                Encendido para estos usuarios (opcional)
                            </Label>
                            <textarea
                                id="e-users"
                                v-model="editForm.users"
                                rows="2"
                                class="rounded-md border bg-transparent px-2 py-1 text-sm shadow-xs dark:bg-input/30"
                                placeholder="Uno por línea o separados por comas"
                            />
                            <InputError :message="editForm.errors.users" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="e-users-off">
                                Apagado para estos usuarios (opcional)
                            </Label>
                            <textarea
                                id="e-users-off"
                                v-model="editForm.users_off"
                                rows="2"
                                class="rounded-md border bg-transparent px-2 py-1 text-sm shadow-xs dark:bg-input/30"
                                placeholder="No lo reciben aunque su rol sí. Uno por línea"
                            />
                        </div>
                    </template>
                </template>

                <div class="grid gap-2">
                    <Label for="e-reason">Motivo</Label>
                    <Input id="e-reason" v-model="editForm.reason" required />
                    <InputError :message="editForm.errors.reason" />
                </div>
                <InputError :message="editError" />

                <DialogFooter>
                    <Button
                        type="button"
                        variant="secondary"
                        @click="editing = null"
                    >
                        Cancelar
                    </Button>
                    <Button type="submit" :disabled="editForm.processing">
                        Guardar
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>

    <!-- + Nuevo: propuesta (Propuesto) o cambio programado (Programado) -->
    <Dialog v-model:open="createOpen">
        <DialogContent v-if="creating" class="max-h-[90vh] overflow-y-auto">
            <DialogHeader>
                <DialogTitle>
                    {{
                        creating === 'propose'
                            ? 'Nueva propuesta'
                            : 'Nuevo cambio programado'
                    }}
                </DialogTitle>
                <DialogDescription>
                    <template v-if="creating === 'propose'">
                        Queda en Propuesto hasta que alguien con permiso la
                        apruebe o la rechace.
                    </template>
                    <template v-else>
                        Queda en Programado y se aplica solo a la hora que
                        elijas.
                    </template>
                </DialogDescription>
            </DialogHeader>

            <form class="grid gap-4" @submit.prevent="submitCreate">
                <div class="grid gap-2">
                    <Label for="c-app">Aplicación</Label>
                    <select
                        id="c-app"
                        v-model="createForm.application"
                        :class="selectClass"
                        required
                        @change="loadCatalog"
                    >
                        <option value="" disabled>Elige una</option>
                        <option
                            v-for="a in create.applications"
                            :key="a.key"
                            :value="a.key"
                        >
                            {{ a.name }}
                        </option>
                    </select>
                </div>

                <p v-if="loadingCatalog" class="text-xs text-muted-foreground">
                    Cargando flags…
                </p>
                <InputError :message="catalogError" />

                <template v-if="catalog">
                    <p
                        v-if="!catalog.features.length"
                        class="text-xs text-muted-foreground"
                    >
                        Esta aplicación no tiene flags activos.
                    </p>
                    <p
                        v-else-if="!createEnvironments.length"
                        class="text-xs text-muted-foreground"
                    >
                        Tu rol no puede
                        {{ creating === 'propose' ? 'proponer' : 'programar' }}
                        cambios en ningún ambiente.
                    </p>
                    <template v-else>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <div class="grid gap-2">
                                <Label for="c-module">Módulo</Label>
                                <select
                                    id="c-module"
                                    v-model="pick.module"
                                    :class="selectClass"
                                    required
                                >
                                    <option value="" disabled>
                                        Elige un módulo…
                                    </option>
                                    <optgroup
                                        v-if="catalogModules.length"
                                        label="Módulos"
                                    >
                                        <option
                                            v-for="m in catalogModules"
                                            :key="m.key"
                                            :value="m.key"
                                        >
                                            {{ m.name
                                            }}{{
                                                catalogChildren[m.key]
                                                    ? ` · ${catalogChildren[m.key].length} submódulo(s)`
                                                    : ''
                                            }}
                                        </option>
                                    </optgroup>
                                    <optgroup
                                        v-if="catalogLoose.length"
                                        label="Flags sueltos, fuera de los módulos"
                                    >
                                        <option
                                            v-for="f in catalogLoose"
                                            :key="f.key"
                                            :value="f.key"
                                        >
                                            {{ f.name }}
                                        </option>
                                    </optgroup>
                                </select>
                            </div>
                            <div class="grid gap-2">
                                <Label for="c-sub">Submódulo</Label>
                                <select
                                    id="c-sub"
                                    v-model="pick.sub"
                                    :class="selectClass"
                                    :disabled="!pickSubs.length"
                                >
                                    <option value="">
                                        {{
                                            pickSubs.length
                                                ? 'El módulo entero'
                                                : pick.module
                                                  ? 'No tiene submódulos'
                                                  : 'Primero elige un módulo'
                                        }}
                                    </option>
                                    <option
                                        v-for="f in pickSubs"
                                        :key="f.key"
                                        :value="f.key"
                                    >
                                        {{ f.name
                                        }}{{
                                            catalogChildren[f.key]
                                                ? ` · ${catalogChildren[f.key].length} función(es)`
                                                : ''
                                        }}
                                    </option>
                                </select>
                            </div>
                            <div v-if="pickFns.length" class="grid gap-2">
                                <Label for="c-fn">Función</Label>
                                <select
                                    id="c-fn"
                                    v-model="pick.fn"
                                    :class="selectClass"
                                >
                                    <option value="">
                                        El submódulo entero
                                    </option>
                                    <option
                                        v-for="item in pickFns"
                                        :key="item.flag.key"
                                        :value="item.flag.key"
                                    >
                                        {{ '\u00a0\u00a0'.repeat(item.depth)
                                        }}{{ item.flag.name }}
                                    </option>
                                </select>
                            </div>
                            <div class="grid gap-2">
                                <Label for="c-env">Ambiente</Label>
                                <select
                                    id="c-env"
                                    v-model="createForm.environment"
                                    :class="selectClass"
                                    required
                                >
                                    <option value="" disabled>Elige uno</option>
                                    <option
                                        v-for="e in createEnvironments"
                                        :key="e.key"
                                        :value="e.key"
                                    >
                                        {{ e.name }}
                                    </option>
                                </select>
                            </div>
                        </div>

                        <template v-if="createReady">
                            <p class="rounded-md border p-2 text-xs">
                                Ahora:
                                <strong>{{
                                    formatValue(createCurrent, catalog.roles)
                                }}</strong>
                            </p>
                            <p
                                v-if="createBlockedBy"
                                class="rounded-md bg-amber-50 p-2 text-xs text-amber-800 dark:bg-amber-950/40 dark:text-amber-300"
                            >
                                Su módulo
                                <strong>{{ createBlockedBy.name }}</strong>
                                está apagado en este ambiente: el sistema lo
                                recibe apagado mientras siga así.
                            </p>

                            <div
                                v-if="creating === 'schedule'"
                                class="grid gap-2"
                            >
                                <Label for="c-run-at">Fecha y hora</Label>
                                <Input
                                    id="c-run-at"
                                    v-model="createForm.run_at"
                                    type="datetime-local"
                                    :min="minRunAt"
                                    required
                                />
                                <InputError
                                    :message="createForm.errors.run_at"
                                />
                            </div>

                            <div class="grid gap-3 sm:grid-cols-2">
                                <div class="grid gap-2">
                                    <Label for="c-enabled">Acción</Label>
                                    <select
                                        id="c-enabled"
                                        v-model="createForm.enabled"
                                        :class="selectClass"
                                    >
                                        <option :value="true">Encender</option>
                                        <option :value="false">Apagar</option>
                                    </select>
                                </div>
                                <div
                                    v-if="createForm.enabled"
                                    class="grid gap-2"
                                >
                                    <Label for="c-percentage">Porcentaje</Label>
                                    <Input
                                        id="c-percentage"
                                        v-model.number="createForm.percentage"
                                        type="number"
                                        :min="creating === 'schedule' ? 1 : 0"
                                        max="100"
                                        :placeholder="
                                            creating === 'schedule'
                                                ? 'Vacío = el que tenga'
                                                : undefined
                                        "
                                    />
                                </div>
                            </div>

                            <template v-if="creating === 'propose'">
                                <RoleScope
                                    v-if="roleOptions(catalog.roles).length"
                                    v-model:mode="createForm.roles_mode"
                                    v-model:roles="createForm.roles"
                                    :client-roles="roleOptions(catalog.roles)"
                                    :app-name="
                                        create.applications.find(
                                            (a) =>
                                                a.key ===
                                                createForm.application,
                                        )?.name ?? ''
                                    "
                                    id-prefix="board-create"
                                    :error="createForm.errors.roles"
                                />
                                <div class="grid gap-2">
                                    <Label for="c-users">
                                        Encendido para estos usuarios (opcional)
                                    </Label>
                                    <textarea
                                        id="c-users"
                                        v-model="createForm.users"
                                        rows="2"
                                        class="rounded-md border bg-transparent px-2 py-1 text-sm shadow-xs dark:bg-input/30"
                                        placeholder="Uno por línea o separados por comas"
                                    />
                                    <InputError
                                        :message="createForm.errors.users"
                                    />
                                </div>
                                <div class="grid gap-2">
                                    <Label for="c-users-off">
                                        Apagado para estos usuarios (opcional)
                                    </Label>
                                    <textarea
                                        id="c-users-off"
                                        v-model="createForm.users_off"
                                        rows="2"
                                        class="rounded-md border bg-transparent px-2 py-1 text-sm shadow-xs dark:bg-input/30"
                                        placeholder="No lo reciben aunque su rol sí. Uno por línea"
                                    />
                                </div>
                            </template>

                            <div class="grid gap-2">
                                <Label for="c-reason">Motivo</Label>
                                <Input
                                    id="c-reason"
                                    v-model="createForm.reason"
                                    required
                                    placeholder="Por qué se hace este cambio"
                                />
                                <InputError
                                    :message="createForm.errors.reason"
                                />
                            </div>
                        </template>
                    </template>
                </template>
                <InputError :message="createError" />

                <DialogFooter>
                    <Button
                        type="button"
                        variant="secondary"
                        @click="creating = null"
                    >
                        Cancelar
                    </Button>
                    <Button
                        type="submit"
                        :disabled="!createReady || createForm.processing"
                    >
                        {{ creating === 'propose' ? 'Proponer' : 'Programar' }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
