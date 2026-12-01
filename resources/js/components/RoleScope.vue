<script setup lang="ts">
import InputError from '@/components/InputError.vue';

// A quién llega un flag o módulo según el rol que tiene el usuario en el sistema
// conectado. Lo usan los diálogos "Editar" y "Proponer cambio" de Feature Flags.
//  - all:    todos los roles;
//  - only:   solo los marcados;
//  - except: todos menos los marcados. Sirve para apagar un módulo a los usuarios
//            mientras el equipo sigue trabajando en él (una sola copia del sistema).
// El servidor lo guarda siempre como la lista de roles que SÍ lo reciben
// (Application::rolesFromForm), así que los sistemas conectados no cambian.
// Al cambiar de opción se desmarcan los roles: "solo Admin" no debe pasar a
// "apagar para Admin" sin que nadie lo note.
export type RoleMode = 'all' | 'only' | 'except';

const mode = defineModel<RoleMode>('mode', { required: true });
const roles = defineModel<string[]>('roles', { required: true });

defineProps<{
    clientRoles: { value: string; label: string }[];
    appName: string;
    idPrefix: string; // nombres únicos por diálogo
    error?: string;
}>();

const modes: { value: RoleMode; label: string }[] = [
    { value: 'all', label: 'Todos los roles' },
    { value: 'only', label: 'Solo estos roles' },
    { value: 'except', label: 'Apagar para estos roles' },
];
</script>

<template>
    <fieldset class="grid gap-2">
        <legend class="mb-2 text-sm font-medium">Roles de {{ appName }}</legend>

        <div class="flex flex-wrap gap-x-4 gap-y-2">
            <label
                v-for="m in modes"
                :key="m.value"
                class="flex cursor-pointer items-center gap-2 text-sm"
            >
                <input
                    v-model="mode"
                    type="radio"
                    :name="`${idPrefix}-role-mode`"
                    :value="m.value"
                    class="size-4 accent-primary"
                    @change="roles = []"
                />
                {{ m.label }}
            </label>
        </div>

        <div
            v-if="mode !== 'all'"
            class="flex flex-wrap gap-4 rounded-md border p-3"
        >
            <label
                v-for="r in clientRoles"
                :key="r.value"
                class="flex cursor-pointer items-center gap-2 text-sm"
            >
                <input
                    v-model="roles"
                    type="checkbox"
                    :value="r.value"
                    class="size-4 accent-primary"
                />
                {{ r.label }}
            </label>
        </div>

        <p class="text-xs text-muted-foreground">
            <template v-if="mode === 'all'">
                Lo reciben todos los usuarios.
            </template>
            <template v-else-if="mode === 'only'">
                Solo lo reciben los roles marcados; para los demás está apagado.
            </template>
            <template v-else>
                Los roles marcados dejan de verlo (en {{ appName }} les sale el
                aviso de mantenimiento) y los demás lo siguen usando. Útil para
                trabajar en un módulo sin que lo vean los usuarios.
            </template>
        </p>
        <InputError :message="error" />
    </fieldset>
</template>
