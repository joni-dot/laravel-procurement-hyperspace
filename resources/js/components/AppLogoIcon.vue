<script setup lang="ts">
import type { HTMLAttributes } from 'vue';

defineOptions({
    inheritAttrs: false,
});

type Props = {
    className?: HTMLAttributes['class'];
};

defineProps<Props>();
</script>

<template>
    <!--
        The product's mark, a placeholder until there is a real logo: "PH" cut out of a rounded square. The square
        takes the text colour and the letters show what is behind, so it works on light and dark backgrounds.
        The browser tab icons in public/ (favicon.svg, favicon.ico, apple-touch-icon.png) draw the same shapes.
    -->
    <svg
        xmlns="http://www.w3.org/2000/svg"
        viewBox="0 0 32 32"
        aria-hidden="true"
        focusable="false"
        :class="className"
        v-bind="$attrs"
    >
        <path
            fill="currentColor"
            fill-rule="evenodd"
            d="M7 0h18a7 7 0 0 1 7 7v18a7 7 0 0 1-7 7H7a7 7 0 0 1-7-7V7a7 7 0 0 1 7-7ZM5.5 9v14h3v-6h3a4 4 0 0 0 0-8Zm3 3h3a1 1 0 0 1 0 2h-3Zm9-3v14h3v-5.5h3V23h3V9h-3v5.5h-3V9Z"
        />
    </svg>
</template>
