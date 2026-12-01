<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

// Campos para programar un cambio: cuándo, hasta cuándo (horario) y el aviso a los
// usuarios del sistema. Los usan los diálogos de Feature Flags (una celda, todo un
// ambiente y un flag en todos los ambientes).
const runAt = defineModel<string>('runAt', { required: true });
const until = defineModel<string>('until', { required: true });
const notify = defineModel<boolean>('notify', { required: true });
const noticeHours = defineModel<number>('noticeHours', { required: true });

defineProps<{
    enabled: boolean; // la acción: encender (true) o apagar (false)
    errors: Partial<Record<'run_at' | 'until' | 'notice_hours', string>>;
    idPrefix: string; // ids únicos por diálogo
}>();

// "2026-11-02T09:30" en hora local: el mínimo de los selectores.
function localInputValue(date: Date): string {
    const pad = (n: number) => String(n).padStart(2, '0');

    return (
        `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}` +
        `T${pad(date.getHours())}:${pad(date.getMinutes())}`
    );
}

const min = localInputValue(new Date());

// Horas de antelación del aviso.
const noticeOptions = [
    { value: 1, label: '1 hora antes' },
    { value: 4, label: '4 horas antes' },
    { value: 24, label: '1 día antes' },
    { value: 72, label: '3 días antes' },
    { value: 168, label: '1 semana antes' },
];
</script>

<template>
    <div class="grid gap-2">
        <Label :for="`${idPrefix}-when`">Fecha y hora</Label>
        <Input
            :id="`${idPrefix}-when`"
            v-model="runAt"
            type="datetime-local"
            :min="min"
            required
        />
        <p class="text-xs text-muted-foreground">
            En tu hora. Se aplica en el minuto siguiente.
        </p>
        <InputError :message="errors.run_at" />
    </div>

    <div class="grid gap-2">
        <Label :for="`${idPrefix}-until`">Hasta (opcional)</Label>
        <Input
            :id="`${idPrefix}-until`"
            v-model="until"
            type="datetime-local"
            :min="runAt || min"
        />
        <p class="text-xs text-muted-foreground">
            A esa hora se {{ enabled ? 'apaga' : 'vuelve a encender' }} solo.
        </p>
        <InputError :message="errors.until" />
    </div>

    <div class="grid gap-2">
        <Label class="flex items-center gap-2 font-normal">
            <input v-model="notify" type="checkbox" class="size-4" />
            Avisar a los usuarios del sistema
        </Label>
        <template v-if="notify">
            <select
                v-model.number="noticeHours"
                aria-label="Cuándo empieza el aviso"
                class="h-9 w-full rounded-md border bg-transparent px-2 text-sm shadow-xs dark:bg-input/30"
            >
                <option
                    v-for="option in noticeOptions"
                    :key="option.value"
                    :value="option.value"
                >
                    {{ option.label }}
                </option>
            </select>
            <p class="text-xs text-muted-foreground">
                Antes del corte ven un aviso en sus páginas ("no estará
                disponible de … a …"), y durante el corte, "Función no
                disponible" dice cuándo vuelve.
            </p>
        </template>
        <InputError :message="errors.notice_hours" />
    </div>
</template>
