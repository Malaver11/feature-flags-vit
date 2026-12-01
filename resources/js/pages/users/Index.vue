<script setup lang="ts">
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { Copy, Mail, Plus, Power, PowerOff, Trash2 } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import UserController from '@/actions/App/Http/Controllers/UserController';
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
import { index as usersIndex } from '@/routes/users';

// ---- Tipos de los datos que manda UserController@index ----
type User = {
    id: number;
    name: string;
    email: string;
    role: string;
    pending: boolean; // todavía no eligió su contraseña
    deactivated: boolean;
    two_factor: boolean;
    created_at: string | null;
    can_update: boolean; // false en tu propia fila
};

type RoleOption = { value: string; label: string };

// Enlace para elegir contraseña: llega una sola vez como dato "flash".
type InviteLink = { name: string; url: string };

const props = defineProps<{
    users: User[];
    roles: RoleOption[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Usuarios', href: usersIndex() }],
    },
});

const roleLabel = (value: string) =>
    props.roles.find((role) => role.value === value)?.label ?? value;

// ---------------- Nuevo usuario ----------------

const creating = ref(false);
const form = useForm({ name: '', email: '', role: 'viewer' });

function openCreate() {
    form.reset();
    form.clearErrors();
    creating.value = true;
}

function create() {
    form.post(UserController.store.url(), {
        preserveScroll: true,
        onSuccess: () => (creating.value = false),
    });
}

// ---------------- Enlace de invitación ----------------

const page = usePage();
const inviteLink = ref<InviteLink | null>(null);

watch(
    () => (page.flash as { inviteLink?: InviteLink }).inviteLink,
    (link) => {
        if (link) {
            inviteLink.value = link;
        }
    },
    { immediate: true },
);

const inviteOpen = computed({
    get: () => inviteLink.value !== null,
    set: (open: boolean) => {
        if (!open) {
            inviteLink.value = null;
        }
    },
});

async function copy(text: string) {
    try {
        await navigator.clipboard.writeText(text);
        toast.success('Copiado.');
    } catch {
        toast.error('No se pudo copiar: selecciónalo y cópialo a mano.');
    }
}

// ---------------- Acciones ----------------

function changeRole(user: User, role: string) {
    if (role === user.role) {
        return;
    }

    if (
        !confirm(
            `¿Cambiar a "${user.name}" de ${roleLabel(user.role)} a ${roleLabel(role)}?`,
        )
    ) {
        // Devuelve el <select> al rol que tenía.
        router.reload({ only: ['users'] });

        return;
    }

    router.patch(
        UserController.update.url(user.id),
        { role },
        { preserveScroll: true },
    );
}

function resendInvite(user: User) {
    router.post(UserController.resendInvite.url(user.id), undefined, {
        preserveScroll: true,
    });
}

function deactivate(user: User) {
    if (
        confirm(
            `¿Desactivar a "${user.name}"? Se cierra su sesión y no podrá entrar hasta que lo actives de nuevo. Su historial se conserva.`,
        )
    ) {
        router.post(UserController.deactivate.url(user.id), undefined, {
            preserveScroll: true,
        });
    }
}

function activate(user: User) {
    router.post(UserController.activate.url(user.id), undefined, {
        preserveScroll: true,
    });
}

function destroy(user: User) {
    if (
        confirm(
            `¿Eliminar a "${user.name}"? No se puede deshacer. Si tiene cambios en el historial no se elimina: habrá que desactivarlo.`,
        )
    ) {
        router.delete(UserController.destroy.url(user.id), {
            preserveScroll: true,
        });
    }
}

// Igual que los <select> nativos del Historial.
const selectClass =
    'h-9 w-full min-w-0 rounded-md border bg-transparent px-2 text-sm shadow-xs dark:bg-input/30';
</script>

<template>
    <Head title="Usuarios" />

    <div class="flex flex-col gap-6 p-4">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                title="Usuarios"
                description="Quién entra al portal y con qué rol. No hay registro público: los usuarios los crea un Admin."
            />
            <Button @click="openCreate"> <Plus /> Nuevo usuario </Button>
        </div>

        <div class="overflow-x-auto rounded-xl border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-left">
                    <tr>
                        <th class="p-3 font-medium">Usuario</th>
                        <th class="p-3 font-medium">Rol</th>
                        <th class="p-3 font-medium">Estado</th>
                        <th class="p-3 font-medium">Doble factor</th>
                        <th class="p-3 font-medium">Alta</th>
                        <th class="p-3"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="user in users"
                        :key="user.id"
                        class="border-t align-top"
                        :class="{ 'opacity-60': user.deactivated }"
                    >
                        <td class="p-3">
                            <div class="font-medium">{{ user.name }}</div>
                            <div class="text-xs text-muted-foreground">
                                {{ user.email }}
                            </div>
                        </td>
                        <td class="p-3">
                            <select
                                v-if="user.can_update"
                                :value="user.role"
                                :class="selectClass"
                                :aria-label="`Rol de ${user.name}`"
                                @change="
                                    changeRole(
                                        user,
                                        ($event.target as HTMLSelectElement)
                                            .value,
                                    )
                                "
                            >
                                <option
                                    v-for="role in roles"
                                    :key="role.value"
                                    :value="role.value"
                                >
                                    {{ role.label }}
                                </option>
                            </select>
                            <template v-else>
                                {{ roleLabel(user.role) }}
                                <span class="text-xs text-muted-foreground"
                                    >(tú)</span
                                >
                            </template>
                        </td>
                        <td class="p-3">
                            <Badge v-if="user.deactivated" variant="outline">
                                Desactivado
                            </Badge>
                            <Badge v-else-if="user.pending" variant="secondary">
                                Sin contraseña aún
                            </Badge>
                            <Badge v-else>Activo</Badge>
                        </td>
                        <td class="p-3 text-muted-foreground">
                            {{ user.two_factor ? 'Sí' : 'No' }}
                        </td>
                        <td class="p-3 text-muted-foreground">
                            {{ user.created_at }}
                        </td>
                        <td class="p-3">
                            <div
                                v-if="user.can_update"
                                class="flex flex-wrap justify-end gap-2"
                            >
                                <Button
                                    v-if="!user.deactivated"
                                    size="sm"
                                    variant="ghost"
                                    @click="resendInvite(user)"
                                >
                                    <Mail />
                                    {{
                                        user.pending
                                            ? 'Reenviar enlace'
                                            : 'Enlace de contraseña'
                                    }}
                                </Button>
                                <Button
                                    v-if="user.deactivated"
                                    size="sm"
                                    variant="outline"
                                    @click="activate(user)"
                                >
                                    <Power /> Activar
                                </Button>
                                <Button
                                    v-else
                                    size="sm"
                                    variant="outline"
                                    @click="deactivate(user)"
                                >
                                    <PowerOff /> Desactivar
                                </Button>
                                <Button
                                    size="sm"
                                    variant="ghost"
                                    class="text-destructive"
                                    @click="destroy(user)"
                                >
                                    <Trash2 /> Eliminar
                                </Button>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <Dialog v-model:open="creating">
        <DialogContent>
            <DialogHeader>
                <DialogTitle>Nuevo usuario</DialogTitle>
                <DialogDescription>
                    Le llega un correo con un enlace para elegir su contraseña.
                </DialogDescription>
            </DialogHeader>

            <form class="grid gap-4" @submit.prevent="create">
                <div class="grid gap-2">
                    <Label for="user-name">Nombre</Label>
                    <Input
                        id="user-name"
                        v-model="form.name"
                        placeholder="Nombre y apellido"
                        required
                    />
                    <InputError :message="form.errors.name" />
                </div>
                <div class="grid gap-2">
                    <Label for="user-email">Email</Label>
                    <Input
                        id="user-email"
                        v-model="form.email"
                        type="email"
                        placeholder="nombre@empresa.com"
                        required
                    />
                    <InputError :message="form.errors.email" />
                </div>
                <div class="grid gap-2">
                    <Label for="user-role">Rol</Label>
                    <select
                        id="user-role"
                        v-model="form.role"
                        :class="selectClass"
                    >
                        <option
                            v-for="role in roles"
                            :key="role.value"
                            :value="role.value"
                        >
                            {{ role.label }}
                        </option>
                    </select>
                    <InputError :message="form.errors.role" />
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
                        Crear y enviar enlace
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>

    <Dialog v-model:open="inviteOpen">
        <DialogContent>
            <DialogHeader>
                <DialogTitle>Enlace para {{ inviteLink?.name }}</DialogTitle>
                <DialogDescription>
                    Ya se envió por correo. Si no le llega, pásaselo tú: sirve
                    una vez y caduca en 60 minutos. Solo se muestra ahora.
                </DialogDescription>
            </DialogHeader>
            <div class="flex gap-2">
                <Input :model-value="inviteLink?.url" readonly />
                <Button
                    variant="outline"
                    size="icon"
                    aria-label="Copiar enlace"
                    @click="copy(inviteLink?.url ?? '')"
                >
                    <Copy />
                </Button>
            </div>
            <DialogFooter>
                <Button @click="inviteOpen = false">Listo</Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
