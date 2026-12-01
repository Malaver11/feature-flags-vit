<script setup lang="ts">
import type { HTMLAttributes } from 'vue';

defineOptions({
    inheritAttrs: false,
});

type Props = {
    className?: HTMLAttributes['class'];
};

defineProps<Props>();

// Logo de VIT (public/images/vit-logo.png, fondo transparente) usado como máscara:
// toma el color del texto (text-*), así se ve bien en claro, en oscuro y sobre la
// barra lateral. Se le da la altura (h-*) y el ancho sale solo.
const mask = "url('/images/vit-logo.png') center / contain no-repeat";
</script>

<template>
    <span
        role="img"
        aria-label="VIT"
        class="inline-block aspect-[654/234] shrink-0 bg-current"
        :class="className"
        :style="{ mask, WebkitMask: mask }"
        v-bind="$attrs"
    />
</template>
