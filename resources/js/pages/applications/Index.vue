<script setup lang="ts">
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import {
    Check,
    Circle,
    Copy,
    Download,
    KeyRound,
    Plus,
    Trash2,
    Unplug,
} from '@lucide/vue';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import ApplicationController from '@/actions/App/Http/Controllers/ApplicationController';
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
import { jsonRequest, xsrfToken } from '@/lib/jsonRequest';
import { index as applicationsIndex } from '@/routes/applications';

// ---- Tipos de los datos que manda ApplicationController@index ----
type Application = {
    key: string;
    name: string;
    status: 'pending' | 'approved';
    roles: string[]; // nombres legibles: ['Admin', 'Vendedor']
    declared_flags: number; // flags que la aplicación ha informado
    features_count: number; // flags que ya existen en el portal
    approved_by: string | null;
    approved_at: string | null;
    last_seen_at: string | null; // "hace 2 minutos"
    can_approve: boolean; // lo calcula la Policy (solo Admin)
    can_delete: boolean;
    tokens: AppToken[]; // uno por ambiente
};

// El token de un ambiente: con el de desarrollo no se leen los flags de producción.
type AppToken = {
    environment: string; // 'development'
    name: string; // 'Desarrollo'
    exists: boolean;
    last_used_at: string | null; // "hace 2 minutos"
    can_issue: boolean; // Developer: desarrollo y pruebas, si aún no hay; Admin: todos
};

// Token recién generado: llega una sola vez como dato "flash".
type NewToken = {
    name: string;
    key: string;
    environment: string;
    environment_name: string;
    token: string;
    hint: string; // líneas para el .env que explican su ambiente
};

const props = defineProps<{
    applications: Application[];
    canCreate: boolean; // Admin o Developer
    environments: { key: string; name: string }[]; // los que puede elegir al crear
    portalUrl: string;
    // Solo para el Admin: las eliminadas y hasta cuándo salen en los filtros.
    deleted: {
        days: number;
        applications: {
            name: string;
            deleted_at: string;
            visible_until: string;
            visible: boolean;
        }[];
    } | null;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Aplicaciones', href: applicationsIndex() }],
    },
});

// ---------------- Nueva aplicación ----------------

const creating = ref(false);
const form = useForm({ name: '', key: '', environment: 'development' });

function openCreate() {
    form.reset();
    form.clearErrors();
    creating.value = true;
}

function create() {
    form.post(ApplicationController.store.url(), {
        preserveScroll: true,
        onSuccess: () => (creating.value = false),
    });
}

// ---------------- Aplicaciones eliminadas en los filtros (Admin) ----------------

const deletedForm = useForm({
    deleted_visible_days: props.deleted?.days ?? 90,
});

function saveDeletedDays() {
    deletedForm.patch(ApplicationController.updateSettings.url(), {
        preserveScroll: true,
    });
}

// ---------------- Token (se muestra una sola vez) ----------------

const page = usePage();
const newToken = ref<NewToken | null>(null);

// Cuando el servidor manda un token nuevo, abrimos el diálogo.
watch(
    () => (page.flash as { newToken?: NewToken }).newToken,
    (token) => {
        if (token) {
            newToken.value = token;
        }
    },
    { immediate: true },
);

const tokenOpen = computed({
    get: () => newToken.value !== null,
    set: (open: boolean) => {
        if (!open) {
            closeToken();
        }
    },
});

// ---- Seguimiento de la conexión: el diálogo no se cierra hasta completarla ----
// Cada pocos segundos pregunta al portal si el sistema ya usó el token y qué envió.
type Connection = {
    connected: boolean;
    last_used_at: string | null;
    modules: number;
    roles: string[];
    approved: boolean;
};

const connection = ref<Connection | null>(null);
const downloaded = ref(false);
const noRoles = ref(false); // el sistema no tiene roles: ese paso no hace falta
let polling: ReturnType<typeof setInterval> | undefined;

async function checkConnection() {
    const token = newToken.value;
    if (!token) {
        return;
    }

    const result = await jsonRequest<Connection>(
        'GET',
        ApplicationController.connection.url(token.key, {
            query: { environment: token.environment },
        }),
    );

    // Puede que mientras tanto se cerrara o llegara otro token.
    if (result.ok && newToken.value === token) {
        connection.value = result.data;
    }
}

function stopPolling() {
    clearInterval(polling);
    polling = undefined;
}

watch(newToken, (token) => {
    stopPolling();
    connection.value = null;
    downloaded.value = false;
    noRoles.value = false;

    if (token) {
        checkConnection();
        polling = setInterval(checkConnection, 4000);
    }
});

onBeforeUnmount(stopPolling);

const connectionSteps = computed(() => {
    const status = connection.value;

    return [
        {
            done: downloaded.value || Boolean(status?.connected),
            label: 'Descargar los archivos de conexión',
            detail: 'Con el botón de abajo.',
        },
        {
            done: Boolean(status?.connected),
            label: 'El sistema se conecta con este token',
            detail: status?.connected
                ? `Se conectó ${status.last_used_at ?? ''}.`
                : 'Esperando a que el sistema se conecte (instalador, flags:status o php flags.php)…',
        },
        {
            done: Boolean(status?.connected && status.modules > 0),
            label: 'El portal recibe sus módulos',
            detail: status?.modules
                ? `${status.modules} módulo(s) o flag(s) recibidos.`
                : 'Todavía no ha enviado ninguno.',
        },
        {
            done: Boolean(status?.roles.length) || noRoles.value,
            label: 'El portal recibe sus roles',
            detail: status?.roles.length
                ? status.roles.slice(0, 8).join(', ') +
                  (status.roles.length > 8 ? '…' : '')
                : noRoles.value
                  ? 'Marcado: este sistema no tiene roles.'
                  : 'Todavía no han llegado (el instalador los lee en su último paso).',
            optional: true,
        },
    ];
});

const connectionComplete = computed(() =>
    connectionSteps.value.every((step) => step.done),
);

// Cerrar antes de terminar: el token no se vuelve a mostrar, así que se pregunta.
function closeToken() {
    if (
        !connectionComplete.value &&
        !confirm(
            'La conexión todavía no está completa. Si cierras, el token no se vuelve a mostrar ' +
                '(tendrías que generar otro). ¿Cerrar de todos modos?',
        )
    ) {
        return;
    }

    newToken.value = null;
}

// En qué está hecho el sistema que se conecta: cambia el zip y los pasos.
type SystemType = 'laravel' | 'php';

const systemTypes: { value: SystemType; label: string }[] = [
    { value: 'laravel', label: 'Laravel' },
    { value: 'php', label: 'PHP sin framework' },
];

const systemType = ref<SystemType>('laravel');

// Cómo se agrupan los módulos: se escribe en el archivo que se descarga.
type ModulesBy = 'url' | 'pages' | 'controller' | 'carpeta';

const modulesByOptions: Record<
    SystemType,
    { value: ModulesBy; label: string; hint: string }[]
> = {
    laravel: [
        {
            value: 'url',
            label: 'Por URL',
            hint: '/productos/* es un módulo.',
        },
        {
            value: 'controller',
            label: 'Por controller',
            hint: 'Cada controller es un módulo y sus funciones, submódulos.',
        },
        {
            value: 'carpeta',
            label: 'Por carpeta',
            hint: 'La carpeta del controller es el módulo; el controller, el submódulo.',
        },
    ],
    php: [
        {
            value: 'pages',
            label: 'Por páginas',
            hint: 'Cada página .php es un módulo.',
        },
        {
            value: 'controller',
            label: 'Por controller',
            hint: 'Cada controller es un módulo y sus funciones, submódulos.',
        },
        {
            value: 'carpeta',
            label: 'Por carpeta',
            hint: 'La carpeta del controller es el módulo; el controller, el submódulo.',
        },
    ],
};

const modulesBy = ref<ModulesBy>('url');

// Carpeta del sistema en su máquina (opcional, solo Laravel): va en instalar.json del zip
// y el instalador va directo a ella. Vacía o mal escrita = la busca él solo.
const systemPath = ref('');

watch(systemType, (type) => {
    modulesBy.value = modulesByOptions[type][0].value;
});

const modulesByHint = computed(
    () =>
        modulesByOptions[systemType.value].find(
            (option) => option.value === modulesBy.value,
        )?.hint ?? '',
);

const phpRequireLine = "require_once __DIR__ . '/flags.php';";
const phpPrependCommand =
    'php -d auto_prepend_file=$PWD/flags.php -S localhost:8080';

const installCommand = 'php /ruta/del/zip/instalar.php';

const envSnippet = computed(() =>
    newToken.value
        ? `FLAGS_URL=${props.portalUrl}\nFLAGS_TOKEN=${newToken.value.token}\nFLAGS_MODULES_BY=${modulesBy.value}\n${newToken.value.hint}`
        : '',
);

async function copy(text: string) {
    try {
        await navigator.clipboard.writeText(text);
        toast.success('Copiado.');
    } catch {
        toast.error('No se pudo copiar: selecciónalo y cópialo a mano.');
    }
}

// Zip con el paquete, INSTALAR.md y flags.env (con el token). El token lo
// mandamos nosotros: el portal no lo guarda, solo comprueba que es el correcto.
const downloading = ref(false);

async function downloadPackage() {
    if (!newToken.value) {
        return;
    }

    downloading.value = true;

    try {
        const response = await fetch(
            ApplicationController.package.url(newToken.value.key),
            {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': xsrfToken(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
                body: JSON.stringify({
                    token: newToken.value.token,
                    type: systemType.value,
                    by: modulesBy.value,
                    path:
                        systemType.value === 'laravel'
                            ? systemPath.value.trim()
                            : '',
                }),
            },
        );

        if (!response.ok) {
            toast.error(await downloadError(response));

            return;
        }

        // Descarga el archivo sin salir de la página. El enlace va en la página y
        // la URL se libera un poco después: si no, Firefox a veces corta la descarga.
        const url = URL.createObjectURL(await response.blob());
        const link = document.createElement('a');
        link.href = url;
        link.download = `conexion-${newToken.value.key}.zip`;
        document.body.appendChild(link);
        link.click();
        link.remove();
        downloaded.value = true;
        setTimeout(() => URL.revokeObjectURL(url), 10_000);
    } catch {
        toast.error(
            'No se pudo descargar: no hay conexión con el portal. Comprueba que sigue en marcha.',
        );
    } finally {
        downloading.value = false;
    }
}

// Explica por qué no se pudo descargar, con el motivo que da el portal.
async function downloadError(response: Response): Promise<string> {
    const data = await response.json().catch(() => null);
    const detail: string | undefined =
        data?.errors?.token?.[0] ?? data?.message ?? undefined;

    switch (response.status) {
        case 419:
            return 'La sesión caducó: recarga la página y genera el token otra vez.';
        case 403:
            return 'Tu rol no puede descargar los archivos de conexión (hace falta Admin o Developer).';
        case 422:
            return detail ?? 'El token no corresponde a esta aplicación.';
        default:
            return `No se pudo generar la descarga (error ${response.status}${detail ? `: ${detail}` : ''}). El detalle está en storage/logs/laravel.log del portal.`;
    }
}

// ---------------- Acciones del Admin ----------------

function approve(app: Application) {
    router.post(ApplicationController.approve.url(app.key), undefined, {
        preserveScroll: true,
    });
}

function revoke(app: Application) {
    if (
        confirm(
            `¿Desconectar "${app.name}"? Dejará de recibir flags y usará sus valores por defecto hasta que la vuelvas a aprobar.`,
        )
    ) {
        router.post(ApplicationController.revoke.url(app.key), undefined, {
            preserveScroll: true,
        });
    }
}

// Borrar no se puede deshacer: se pide escribir el nombre para confirmar.
function destroy(app: Application) {
    const typed = prompt(
        `Vas a eliminar "${app.name}": dejará de recibir flags y su token dejará de funcionar. ` +
            'Si tiene historial, este se conserva.\n\nEscribe el nombre de la aplicación para confirmar:',
    );

    if (typed === null) {
        return;
    }

    if (typed.trim() !== app.name) {
        toast.error('El nombre no coincide: no se eliminó nada.');

        return;
    }

    router.delete(ApplicationController.destroy.url(app.key), {
        preserveScroll: true,
    });
}

// Genera el token de un ambiente. Si ya había uno, el anterior deja de funcionar.
function issueToken(app: Application, token: AppToken) {
    if (
        token.exists &&
        !confirm(
            `¿Generar un token nuevo de ${token.name} para "${app.name}"? El actual deja de funcionar al momento: habrá que cambiarlo en el .env de ese ambiente. Los de los otros ambientes no cambian.`,
        )
    ) {
        return;
    }

    router.post(
        ApplicationController.issueToken.url(app.key),
        { environment: token.environment },
        { preserveScroll: true },
    );
}
</script>

<template>
    <Head title="Aplicaciones" />

    <div class="flex flex-col gap-6 p-4">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                title="Aplicaciones"
                description="Sistemas conectados al portal. Cada uno usa su propio token y recibe sus flags cuando un Admin lo aprueba."
            />
            <Button v-if="canCreate" @click="openCreate">
                <Plus /> Nueva aplicación
            </Button>
        </div>

        <div class="overflow-x-auto rounded-xl border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-left">
                    <tr>
                        <th class="p-3 font-medium">Aplicación</th>
                        <th class="p-3 font-medium">Estado</th>
                        <th class="p-3 font-medium">Flags</th>
                        <th class="p-3 font-medium">Roles</th>
                        <th class="p-3 font-medium">Tokens</th>
                        <th class="p-3 font-medium">Última conexión</th>
                        <th class="p-3"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="app in applications"
                        :key="app.key"
                        class="border-t align-top"
                    >
                        <td class="p-3">
                            <div class="font-medium">{{ app.name }}</div>
                            <code class="text-xs text-muted-foreground">{{
                                app.key
                            }}</code>
                        </td>
                        <td class="p-3">
                            <Badge
                                :variant="
                                    app.status === 'approved'
                                        ? 'default'
                                        : 'secondary'
                                "
                            >
                                {{
                                    app.status === 'approved'
                                        ? 'Aprobada'
                                        : 'Pendiente'
                                }}
                            </Badge>
                            <p
                                v-if="app.approved_by"
                                class="mt-1 text-xs text-muted-foreground"
                            >
                                por {{ app.approved_by }} ·
                                {{ app.approved_at }}
                            </p>
                        </td>
                        <td class="p-3">
                            <template v-if="app.status === 'approved'">
                                {{ app.features_count }}
                            </template>
                            <span v-else class="text-muted-foreground">
                                {{ app.declared_flags }} detectados
                            </span>
                        </td>
                        <td class="p-3">
                            {{ app.roles.join(', ') || '—' }}
                        </td>
                        <td class="p-3">
                            <ul class="grid gap-1">
                                <li
                                    v-for="token in app.tokens"
                                    :key="token.environment"
                                    class="flex flex-wrap items-center gap-2"
                                >
                                    <span class="w-20 shrink-0">{{
                                        token.name
                                    }}</span>
                                    <span
                                        class="text-xs text-muted-foreground"
                                        >{{
                                            !token.exists
                                                ? 'sin token'
                                                : token.last_used_at
                                                  ? `usado ${token.last_used_at}`
                                                  : 'sin usar'
                                        }}</span
                                    >
                                    <Button
                                        v-if="token.can_issue"
                                        size="sm"
                                        variant="ghost"
                                        class="h-6 px-2 text-xs"
                                        @click="issueToken(app, token)"
                                    >
                                        <KeyRound />
                                        {{ token.exists ? 'Nuevo' : 'Generar' }}
                                    </Button>
                                </li>
                            </ul>
                        </td>
                        <td class="p-3 text-muted-foreground">
                            {{ app.last_seen_at ?? 'Nunca' }}
                        </td>
                        <td class="p-3">
                            <div class="flex flex-wrap justify-end gap-2">
                                <template v-if="app.can_approve">
                                    <Button
                                        v-if="app.status === 'pending'"
                                        size="sm"
                                        @click="approve(app)"
                                    >
                                        <Check /> Aprobar
                                    </Button>
                                    <Button
                                        v-else
                                        size="sm"
                                        variant="outline"
                                        @click="revoke(app)"
                                    >
                                        <Unplug /> Desconectar
                                    </Button>
                                </template>
                                <Button
                                    v-if="app.can_delete"
                                    size="sm"
                                    variant="ghost"
                                    class="text-destructive"
                                    @click="destroy(app)"
                                >
                                    <Trash2 /> Eliminar
                                </Button>
                            </div>
                        </td>
                    </tr>
                    <tr v-if="applications.length === 0">
                        <td
                            colspan="7"
                            class="p-8 text-center text-muted-foreground"
                        >
                            Todavía no hay aplicaciones.
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <section v-if="deleted" class="rounded-xl border p-4">
            <Heading
                variant="small"
                title="Aplicaciones eliminadas en los filtros"
                description="Una aplicación eliminada sigue en los filtros del Tablero, el Historial y Problemas durante estos días. Después deja de ofrecerse, pero su historial se conserva siempre."
            />
            <form
                class="mt-3 flex flex-wrap items-end gap-3"
                @submit.prevent="saveDeletedDays"
            >
                <div class="grid gap-1">
                    <Label for="deleted-visible-days">Días</Label>
                    <Input
                        id="deleted-visible-days"
                        v-model.number="deletedForm.deleted_visible_days"
                        type="number"
                        min="0"
                        max="3650"
                        class="w-28"
                    />
                </div>
                <Button
                    type="submit"
                    variant="outline"
                    :disabled="deletedForm.processing"
                >
                    Guardar
                </Button>
                <p class="text-xs text-muted-foreground">
                    0 = no mostrarlas nunca.
                </p>
            </form>
            <InputError
                class="mt-1"
                :message="deletedForm.errors.deleted_visible_days"
            />
            <ul
                v-if="deleted.applications.length"
                class="mt-3 space-y-1 text-sm"
            >
                <li
                    v-for="app in deleted.applications"
                    :key="app.name + app.deleted_at"
                >
                    <strong>{{ app.name }}</strong>
                    <span class="text-muted-foreground">
                        · eliminada el {{ app.deleted_at }} ·
                        {{
                            app.visible
                                ? `se ve en los filtros hasta el ${app.visible_until}`
                                : 'ya no sale en los filtros'
                        }}
                    </span>
                </li>
            </ul>
            <p v-else class="mt-3 text-sm text-muted-foreground">
                No hay aplicaciones eliminadas.
            </p>
        </section>

        <section class="rounded-xl border p-4">
            <Heading
                variant="small"
                title="Cómo se conecta un sistema"
                description="Funciona con cualquier proyecto Laravel 9 a 13 (PHP 8.0.2+), sin cambiar su código."
            />
            <ol class="mt-3 list-decimal space-y-1 pl-5 text-sm">
                <li>
                    Un Admin o Developer pulsa <strong>Nueva aplicación</strong>
                    y copia el token (solo se muestra una vez). Cada token es de
                    <strong>un ambiente</strong>: con el de Desarrollo no se
                    leen los flags de Producción.
                </li>
                <li>
                    En el sistema se instala el paquete
                    <code>flags-portal/client</code> y se ponen
                    <code>FLAGS_URL</code> y <code>FLAGS_TOKEN</code> en su
                    <code>.env</code>.
                </li>
                <li>
                    El sistema aparece aquí como <strong>Pendiente</strong>, con
                    los flags que va usando su código.
                </li>
                <li>
                    Un Admin pulsa <strong>Aprobar</strong> y desde ese momento
                    recibe sus flags.
                </li>
                <li>
                    Para instalarlo en otro servidor (Pruebas, Producción) se
                    genera el token de ese ambiente en la columna
                    <strong>Tokens</strong>. El de Producción solo lo genera un
                    Admin.
                </li>
            </ol>
        </section>
    </div>

    <!-- Nueva aplicación -->
    <Dialog v-model:open="creating">
        <DialogContent>
            <DialogHeader>
                <DialogTitle>Nueva aplicación</DialogTitle>
                <DialogDescription>
                    Se crea pendiente: recibirá sus flags cuando un Admin la
                    apruebe.
                </DialogDescription>
            </DialogHeader>

            <form class="grid gap-4" @submit.prevent="create">
                <div class="grid gap-2">
                    <Label for="app-name">Nombre</Label>
                    <Input
                        id="app-name"
                        v-model="form.name"
                        placeholder="Almacén"
                        required
                    />
                    <InputError :message="form.errors.name" />
                </div>
                <div class="grid gap-2">
                    <Label for="app-key">Key (opcional)</Label>
                    <Input
                        id="app-key"
                        v-model="form.key"
                        placeholder="Se genera del nombre: almacen"
                    />
                    <p class="text-xs text-muted-foreground">
                        Identificador único: minúsculas, números y guiones.
                    </p>
                    <InputError :message="form.errors.key" />
                </div>
                <div class="grid gap-2">
                    <Label>Primer token, para el ambiente</Label>
                    <div class="flex flex-wrap gap-2">
                        <Button
                            v-for="environment in environments"
                            :key="environment.key"
                            type="button"
                            size="sm"
                            :variant="
                                form.environment === environment.key
                                    ? 'default'
                                    : 'outline'
                            "
                            @click="form.environment = environment.key"
                        >
                            {{ environment.name }}
                        </Button>
                    </div>
                    <p class="text-xs text-muted-foreground">
                        Lo normal es empezar por Desarrollo. Los tokens de los
                        otros ambientes se generan después, en la lista.
                    </p>
                    <InputError :message="form.errors.environment" />
                </div>
                <DialogFooter>
                    <Button
                        type="button"
                        variant="secondary"
                        @click="creating = false"
                    >
                        Cancelar
                    </Button>
                    <Button type="submit" :disabled="form.processing">
                        Crear y generar token
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>

    <!-- Token recién generado -->
    <Dialog v-model:open="tokenOpen">
        <DialogContent
            v-if="newToken"
            class="max-h-[90vh] overflow-y-auto sm:max-w-2xl"
            :show-close-button="false"
            @interact-outside.prevent
            @escape-key-down.prevent
        >
            <DialogHeader>
                <DialogTitle>
                    Token de {{ newToken.name }} ·
                    {{ newToken.environment_name }}
                </DialogTitle>
                <DialogDescription>
                    Cópialo ahora: no se vuelve a mostrar. Solo sirve para leer
                    los flags de
                    <strong>{{ newToken.environment_name }}</strong> ({{
                        newToken.environment
                    }}): en otro ambiente el portal lo rechaza.
                </DialogDescription>
            </DialogHeader>

            <div class="grid gap-4 text-sm">
                <!-- Pasos de la conexión: se marcan solos; el diálogo sigue abierto hasta el final -->
                <ol class="grid gap-2 rounded-md border p-3">
                    <li
                        v-for="(step, i) in connectionSteps"
                        :key="i"
                        class="flex items-start gap-2"
                    >
                        <Check
                            v-if="step.done"
                            class="mt-0.5 size-4 shrink-0 text-emerald-600"
                        />
                        <Circle
                            v-else
                            class="mt-0.5 size-4 shrink-0 text-muted-foreground"
                        />
                        <div class="grid gap-0.5">
                            <span :class="{ 'font-medium': !step.done }">
                                {{ i + 1 }}. {{ step.label }}
                            </span>
                            <span class="text-xs text-muted-foreground">
                                {{ step.detail }}
                            </span>
                            <label
                                v-if="
                                    step.optional &&
                                    !connection?.roles.length &&
                                    connection?.connected
                                "
                                class="flex items-center gap-2 text-xs"
                            >
                                <input v-model="noRoles" type="checkbox" />
                                Este sistema no tiene roles
                            </label>
                        </div>
                    </li>
                </ol>

                <div class="flex flex-wrap items-center gap-2">
                    <span class="text-muted-foreground"
                        >¿En qué está hecho el sistema?</span
                    >
                    <Button
                        v-for="type in systemTypes"
                        :key="type.value"
                        size="sm"
                        :variant="
                            systemType === type.value ? 'default' : 'outline'
                        "
                        @click="systemType = type.value"
                    >
                        {{ type.label }}
                    </Button>
                </div>

                <div class="grid gap-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="text-muted-foreground"
                            >¿Cómo agrupar los módulos?</span
                        >
                        <Button
                            v-for="option in modulesByOptions[systemType]"
                            :key="option.value"
                            size="sm"
                            :variant="
                                modulesBy === option.value
                                    ? 'default'
                                    : 'outline'
                            "
                            @click="modulesBy = option.value"
                        >
                            {{ option.label }}
                        </Button>
                    </div>
                    <p class="text-xs text-muted-foreground">
                        {{ modulesByHint }} Se puede cambiar después en el
                        archivo.
                    </p>
                </div>

                <div v-if="systemType === 'laravel'" class="grid gap-1">
                    <Label for="system-path">
                        Carpeta del sistema
                        <span class="font-normal text-muted-foreground"
                            >(opcional)</span
                        >
                    </Label>
                    <Input
                        id="system-path"
                        v-model="systemPath"
                        maxlength="500"
                        placeholder="/var/www/tienda  o  C:\xampp\htdocs\tienda"
                    />
                    <p class="text-xs text-muted-foreground">
                        Donde está el sistema (la carpeta con
                        <code>artisan</code>) en la máquina donde se va a
                        instalar. El instalador irá directo a ella; si la dejas
                        vacía o no existe, busca el sistema solo. Siempre pide
                        confirmación antes de cambiar nada.
                    </p>
                </div>

                <div
                    class="flex flex-wrap items-center justify-between gap-3 rounded-md border p-3"
                >
                    <p class="text-muted-foreground">
                        <template v-if="systemType === 'laravel'">
                            Todo lo necesario en un zip: el paquete, las
                            instrucciones y el .env con el token.
                        </template>
                        <template v-else>
                            Un zip con <code>flags.php</code> (ya lleva la
                            dirección del portal y el token) y las
                            instrucciones.
                        </template>
                    </p>
                    <Button :disabled="downloading" @click="downloadPackage">
                        <Download />
                        {{
                            downloading
                                ? 'Preparando…'
                                : 'Descargar archivos de conexión'
                        }}
                    </Button>
                </div>

                <template v-if="systemType === 'php'">
                    <div class="grid gap-2">
                        <p class="font-medium">
                            1. Copiar <code>flags.php</code> en la raíz del
                            sistema
                        </p>
                    </div>

                    <div class="grid gap-2">
                        <div class="flex items-center justify-between">
                            <p class="font-medium">
                                2. Si tiene un archivo que gestiona la conexión
                                (<code>conexion.php</code>,
                                <code>db.php</code>…), agregar al principio:
                            </p>
                            <Button
                                size="sm"
                                variant="outline"
                                @click="copy(phpRequireLine)"
                            >
                                <Copy /> Copiar
                            </Button>
                        </div>
                        <pre
                            class="overflow-x-auto rounded-md bg-muted p-3 text-xs"
                        ><code>{{ phpRequireLine }}</code></pre>
                    </div>

                    <div class="grid gap-2">
                        <div class="flex items-center justify-between">
                            <p class="font-medium">
                                Si no tiene un archivo así (cada página abre su
                                conexión), arrancarlo con:
                            </p>
                            <Button
                                size="sm"
                                variant="outline"
                                @click="copy(phpPrependCommand)"
                            >
                                <Copy /> Copiar
                            </Button>
                        </div>
                        <pre
                            class="overflow-x-auto rounded-md bg-muted p-3 text-xs"
                        ><code>{{ phpPrependCommand }}</code></pre>
                        <p class="text-xs text-muted-foreground">
                            Desde la raíz del sistema. Con Apache o PHP-FPM es
                            una línea en <code>.htaccess</code> o
                            <code>.user.ini</code>: viene en
                            <code>INSTALAR.md</code>.
                        </p>
                    </div>

                    <p class="text-muted-foreground">
                        3. Recomendado: comprobar con
                        <code>php flags.php</code>. Dice si la conexión funciona
                        y el portal recibe todos sus módulos sin esperar a que
                        alguien entre al sistema. La aplicación queda pendiente
                        hasta que un Admin la apruebe aquí.
                    </p>

                    <div class="grid gap-2">
                        <div class="flex items-center justify-between">
                            <p class="font-medium">
                                4. Si arriba no se marca el paso de los roles
                            </p>
                            <Button
                                size="sm"
                                variant="outline"
                                @click="copy('php flags.php roles')"
                            >
                                <Copy /> Copiar
                            </Button>
                        </div>
                        <pre
                            class="overflow-x-auto rounded-md bg-muted p-3 text-xs"
                        ><code>php flags.php roles</code></pre>
                        <p class="text-xs text-muted-foreground">
                            Busca los roles en el código del sistema
                            (comparaciones con el rol y archivos
                            <code>.sql</code> de la tabla de roles), pregunta y
                            los envía. También se pueden escribir:
                            <code>php flags.php roles Admin 2=Cajero</code>.
                        </p>
                    </div>

                    <div class="grid gap-2">
                        <div class="flex items-center justify-between">
                            <p class="font-medium">Token</p>
                            <Button
                                size="sm"
                                variant="outline"
                                @click="copy(newToken.token)"
                            >
                                <Copy /> Copiar
                            </Button>
                        </div>
                        <pre
                            class="overflow-x-auto rounded-md bg-muted p-3 text-xs break-all whitespace-pre-wrap"
                        ><code>{{ newToken.token }}</code></pre>
                    </div>
                </template>

                <template v-else>
                    <div
                        class="grid gap-2 rounded-md border border-primary/40 p-3"
                    >
                        <p class="font-medium">
                            Lo más fácil: doble clic (hace todos los pasos,
                            roles incluidos)
                        </p>
                        <ol
                            class="list-decimal space-y-1 pl-5 text-sm text-muted-foreground"
                        >
                            <li>
                                Descomprime el zip. Si escribiste la
                                <strong class="text-foreground"
                                    >Carpeta del sistema</strong
                                >, en cualquier sitio; si no,
                                <strong class="text-foreground"
                                    >dentro de la carpeta del sistema</strong
                                >
                                (la que tiene <code>artisan</code>).
                            </li>
                            <li>
                                Dale doble clic a
                                <code>instalar.bat</code> (Windows) o
                                <code>instalar.sh</code> (Linux).
                            </li>
                        </ol>
                        <p class="text-xs text-muted-foreground">
                            Se abre una ventana que encuentra el sistema, te
                            pregunta si es el correcto (pulsa Enter) y lo
                            conecta; aquí los pasos se marcan solos. Si no lo
                            encuentra, pide que arrastres ahí la carpeta del
                            sistema.
                        </p>
                    </div>

                    <div class="grid gap-2">
                        <div class="flex items-center justify-between">
                            <p class="font-medium">O desde una terminal</p>
                            <Button
                                size="sm"
                                variant="outline"
                                @click="copy(installCommand)"
                            >
                                <Copy /> Copiar
                            </Button>
                        </div>
                        <pre
                            class="overflow-x-auto rounded-md bg-muted p-3 text-xs"
                        ><code>{{ installCommand }}</code></pre>
                        <p class="text-xs text-muted-foreground">
                            Desde la raíz del sistema (donde está
                            <code>artisan</code>), con la ruta donde
                            descomprimiste el zip. Útil en un servidor por SSH.
                            O a mano:
                        </p>
                    </div>

                    <div class="grid gap-2">
                        <p class="font-medium">
                            1. Instalar el paquete en el sistema
                        </p>
                        <pre
                            class="overflow-x-auto rounded-md bg-muted p-3 text-xs"
                        ><code>mkdir -p packages
cp -r /ruta/del/zip/flags-client packages/
composer config repositories.flags-client path packages/flags-client
composer require flags-portal/client:@dev</code></pre>
                        <p class="text-xs text-muted-foreground">
                            Desde la raíz del proyecto. La carpeta tiene que
                            quedar en <code>packages/flags-client</code>, no en
                            la raíz.
                        </p>
                    </div>

                    <div class="grid gap-2">
                        <div class="flex items-center justify-between">
                            <p class="font-medium">2. Añadir a su .env</p>
                            <Button
                                size="sm"
                                variant="outline"
                                @click="copy(envSnippet)"
                            >
                                <Copy /> Copiar
                            </Button>
                        </div>
                        <pre
                            class="overflow-x-auto rounded-md bg-muted p-3 text-xs break-all whitespace-pre-wrap"
                        ><code>{{ envSnippet }}</code></pre>
                    </div>

                    <p class="text-muted-foreground">
                        3. Comprobar con <code>php artisan flags:status</code>.
                        La aplicación queda pendiente hasta que un Admin la
                        apruebe aquí.
                    </p>

                    <div class="grid gap-2">
                        <div class="flex items-center justify-between">
                            <p class="font-medium">
                                4. Si arriba no se marca el paso de los roles
                            </p>
                            <Button
                                size="sm"
                                variant="outline"
                                @click="copy('php artisan flags:roles')"
                            >
                                <Copy /> Copiar
                            </Button>
                        </div>
                        <pre
                            class="overflow-x-auto rounded-md bg-muted p-3 text-xs"
                        ><code>php artisan flags:roles</code></pre>
                        <p class="text-xs text-muted-foreground">
                            Si <code>flags:status</code> dice "Roles: no se
                            encontró": busca en la base de datos la columna con
                            el rol, deja elegirla y envía los roles. También se
                            pueden escribir:
                            <code>php artisan flags:roles Admin Cajero</code>.
                        </p>
                    </div>
                </template>
            </div>

            <DialogFooter class="items-center gap-2">
                <p
                    v-if="!connectionComplete"
                    class="mr-auto text-xs text-muted-foreground"
                >
                    Esta ventana sigue abierta hasta que se completen los pasos.
                </p>
                <Button
                    v-if="!connectionComplete"
                    variant="ghost"
                    @click="closeToken"
                >
                    Terminar más tarde
                </Button>
                <Button :disabled="!connectionComplete" @click="closeToken">
                    Listo
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
