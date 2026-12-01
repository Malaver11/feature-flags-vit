<script setup lang="ts">
import type { UrlMethodPair } from '@inertiajs/core';
import { router } from '@inertiajs/vue3';
import { usePasskeyVerify } from '@laravel/passkeys/vue';
import { KeyRound } from '@lucide/vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Separator } from '@/components/ui/separator';
import { Spinner } from '@/components/ui/spinner';

type Props = {
    routes?: {
        options: UrlMethodPair;
        submit: UrlMethodPair;
    };
    label?: string;
    loadingLabel?: string;
    separator?: string;
    // Debajo del formulario normal, como opción secundaria (login).
    secondary?: boolean;
};

const props = defineProps<Props>();

const { verify, isLoading, error, isSupported } = usePasskeyVerify({
    ...(props.routes
        ? {
              routes: {
                  options: props.routes.options.url,
                  submit: props.routes.submit.url,
              },
          }
        : {}),
    onSuccess: (response) => {
        router.visit(response.redirect ?? '/dashboard');
    },
});
</script>

<template>
    <div v-if="isSupported && props.secondary" class="grid gap-2">
        <div class="relative">
            <div class="absolute inset-0 flex items-center">
                <Separator class="w-full" />
            </div>
            <div class="relative flex justify-center text-xs">
                <span class="bg-background px-2 text-muted-foreground">
                    {{ props.separator ?? 'o' }}
                </span>
            </div>
        </div>
        <Button
            type="button"
            variant="ghost"
            size="sm"
            class="mx-auto text-muted-foreground"
            @click="verify"
            :disabled="isLoading"
        >
            <Spinner v-if="isLoading" />
            <KeyRound v-else class="h-4 w-4" />
            {{
                isLoading
                    ? (props.loadingLabel ?? 'Verificando...')
                    : (props.label ?? 'Entrar con una llave de acceso')
            }}
        </Button>
        <div v-if="error" class="text-center">
            <InputError :message="error" />
        </div>
    </div>

    <div v-else-if="isSupported">
        <div class="grid gap-2">
            <Button
                type="button"
                variant="outline"
                class="w-full"
                @click="verify"
                :disabled="isLoading"
            >
                <Spinner v-if="isLoading" />
                <KeyRound v-else class="h-4 w-4" />
                {{
                    isLoading
                        ? (props.loadingLabel ?? 'Verificando...')
                        : (props.label ?? 'Entrar con una llave de acceso')
                }}
            </Button>

            <div v-if="error" class="text-center">
                <InputError :message="error" />
            </div>
        </div>

        <div class="relative my-6">
            <div class="absolute inset-0 flex items-center">
                <Separator class="w-full" />
            </div>
            <div class="relative flex justify-center text-xs uppercase">
                <span class="bg-background px-2 text-muted-foreground">
                    {{ props.separator ?? 'o continúa con tu correo' }}
                </span>
            </div>
        </div>
    </div>
</template>
