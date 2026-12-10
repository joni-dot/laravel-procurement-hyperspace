<script setup lang="ts">
import type { HTMLAttributes } from "vue"
import HorizontalScroll from "@/components/HorizontalScroll.vue"
import { cn } from "@/lib/utils"

// Attributes such as aria-label belong to the table itself, not to its scrolling wrapper.
defineOptions({ inheritAttrs: false })

const props = defineProps<{
  class?: HTMLAttributes["class"]
  /** Classes for the box around the table, such as its border. */
  containerClass?: HTMLAttributes["class"]
}>()
</script>

<template>
  <!-- Shows when the table is wider than its box, and lets the keyboard scroll it. -->
  <HorizontalScroll
    data-slot="table-container"
    :class="cn('w-full', props.containerClass)"
    :label="$attrs['aria-label'] as string | undefined"
  >
    <table data-slot="table" v-bind="$attrs" :class="cn('w-full caption-bottom text-sm', props.class)">
      <slot />
    </table>
  </HorizontalScroll>
</template>
