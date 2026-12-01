<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { DatabaseBackup, Download } from '@lucide/vue';
import { computed, ref } from 'vue';
import BackupController from '@/actions/App/Http/Controllers/BackupController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { index as backupsIndex } from '@/routes/backups';

// ---- Tipos de los datos que manda BackupController@index ----
type Backup = { name: string; size: number; created_at: string };
type Settings = {
    at: string; // "09:00", en la zona de abajo
    timezone: string;
    keep_days: number;
    next_run: string; // ISO, en UTC
};

const props = defineProps<{
    backups: Backup[];
    settings: Settings;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Copias de seguridad', href: backupsIndex() }],
    },
});

// La hora se elige en la del navegador y se guarda con su zona horaria.
const timezone = Intl.DateTimeFormat().resolvedOptions().timeZone;

const time = (iso: string) =>
    new Date(iso).toLocaleTimeString('es', {
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
    });

const dateTime = (iso: string) =>
    new Date(iso).toLocaleString('es', {
        weekday: 'short',
        day: 'numeric',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
    });

const kb = (bytes: number) => `${(bytes / 1024).toFixed(1)} KB`;

// ---------------- Copia diaria ----------------

// Si se guardó en otra zona (o es la de por defecto, UTC), se muestra pasada a la del navegador.
const form = useForm({
    at:
        props.settings.timezone === timezone
            ? props.settings.at
            : time(props.settings.next_run),
    timezone,
    keep_days: props.settings.keep_days,
});

function save() {
    form.patch(BackupController.update.url(), { preserveScroll: true });
}

// ---------------- Hacer una copia ahora ----------------

const running = ref(false);

function backupNow() {
    router.post(BackupController.store.url(), undefined, {
        preserveScroll: true,
        onStart: () => (running.value = true),
        onFinish: () => (running.value = false),
    });
}

const latest = computed(() => props.backups[0] ?? null);
</script>

<template>
    <Head title="Copias de seguridad" />

    <div class="flex flex-col gap-6 p-4">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                title="Copias de seguridad"
                description="Copia comprimida de toda la base del portal, por si hay que volver atrás. Se hace una cada día."
            />
            <Button :disabled="running" @click="backupNow">
                <DatabaseBackup />
                {{ running ? 'Haciendo la copia…' : 'Hacer copia ahora' }}
            </Button>
        </div>

        <form
            class="grid max-w-xl gap-4 rounded-xl border p-4"
            @submit.prevent="save"
        >
            <div>
                <h2 class="font-medium">Copia diaria</h2>
                <p class="text-sm text-muted-foreground">
                    Próxima copia:
                    <strong>{{ dateTime(settings.next_run) }}</strong
                    >.
                    <template v-if="latest">
                        La última es del {{ dateTime(latest.created_at) }}.
                    </template>
                    <template v-else>Todavía no hay ninguna.</template>
                </p>
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <div class="grid gap-2">
                    <Label for="backup-at">Hora</Label>
                    <Input
                        id="backup-at"
                        v-model="form.at"
                        type="time"
                        required
                    />
                    <p class="text-xs text-muted-foreground">
                        En tu hora ({{ timezone }}).
                    </p>
                    <InputError :message="form.errors.at" />
                    <InputError :message="form.errors.timezone" />
                </div>
                <div class="grid gap-2">
                    <Label for="backup-keep-days"
                        >Guardar las copias de los últimos</Label
                    >
                    <div class="flex items-center gap-2">
                        <Input
                            id="backup-keep-days"
                            v-model.number="form.keep_days"
                            type="number"
                            min="1"
                            max="365"
                            class="w-24"
                            required
                        />
                        <span class="text-sm">días</span>
                    </div>
                    <p class="text-xs text-muted-foreground">
                        Las más antiguas se borran solas al hacer una nueva.
                    </p>
                    <InputError :message="form.errors.keep_days" />
                </div>
            </div>

            <p
                class="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm dark:border-amber-900 dark:bg-amber-950/40"
            >
                La copia solo se hace si el portal está encendido a esa hora (en
                local, con <code>composer run dev</code> abierto). Elige una
                hora en la que suela estarlo.
            </p>

            <div>
                <Button type="submit" :disabled="form.processing">
                    Guardar
                </Button>
            </div>
        </form>

        <div class="overflow-x-auto rounded-xl border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-left">
                    <tr>
                        <th class="p-3 font-medium">Fecha</th>
                        <th class="p-3 font-medium">Archivo</th>
                        <th class="p-3 font-medium">Tamaño</th>
                        <th class="p-3"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="backups.length === 0">
                        <td colspan="4" class="p-3 text-muted-foreground">
                            No hay ninguna copia.
                        </td>
                    </tr>
                    <tr
                        v-for="backup in backups"
                        :key="backup.name"
                        class="border-t"
                    >
                        <td class="p-3">{{ dateTime(backup.created_at) }}</td>
                        <td class="p-3 font-mono text-xs text-muted-foreground">
                            {{ backup.name }}
                        </td>
                        <td class="p-3 text-muted-foreground">
                            {{ kb(backup.size) }}
                        </td>
                        <td class="p-3 text-right">
                            <Button size="sm" variant="ghost" as-child>
                                <a
                                    :href="
                                        BackupController.download.url(
                                            backup.name,
                                        )
                                    "
                                >
                                    <Download /> Descargar
                                </a>
                            </Button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
