<script setup lang="ts">
import type { HTMLAttributes } from "vue"
import { useVModel } from "@vueuse/core"
import { computed, useAttrs } from "vue"
import { cn } from "@/lib/utils"

const props = defineProps<{
  defaultValue?: string | number
  modelValue?: string | number
  class?: HTMLAttributes["class"]
}>()

const emits = defineEmits<{
  (e: "update:modelValue", payload: string | number): void
}>()

const modelValue = useVModel(props, "modelValue", emits, {
  passive: true,
  defaultValue: props.defaultValue,
})

// Browsers draw an empty date field with a pattern such as dd/mm/yyyy, or in Safari today's date, in the
// same colour as a real date. Muted, it reads as empty, so missing dates stand out. Safari's today's date still
// looks like a date, so the date parts are hidden until the field is focused for typing (Chrome and Safari draw
// them in ::-webkit-datetime-edit; Firefox has no such part and shows its muted pattern).
const DATE_TYPES = ["date", "datetime-local", "month", "time", "week"]
const attrs = useAttrs()
const isEmptyDate = computed(() =>
  DATE_TYPES.includes(String(attrs.type)) && (modelValue.value == null || modelValue.value === ""),
)
</script>

<template>
  <input
    v-model="modelValue"
    data-slot="input"
    :class="cn(
      'file:text-foreground placeholder:text-muted-foreground selection:bg-primary selection:text-primary-foreground dark:bg-input/30 border-input h-9 w-full min-w-0 rounded-md border bg-transparent px-3 py-1 text-base shadow-xs transition-[color,box-shadow] outline-none file:inline-flex file:h-7 file:border-0 file:bg-transparent file:text-sm file:font-medium disabled:pointer-events-none disabled:cursor-not-allowed disabled:opacity-50 md:text-sm',
      'focus-visible:border-ring focus-visible:ring-ring/50 focus-visible:ring-[3px]',
      'aria-invalid:ring-destructive/20 dark:aria-invalid:ring-destructive/40 aria-invalid:border-destructive',
      isEmptyDate && 'text-muted-foreground [&:not(:focus)::-webkit-datetime-edit]:opacity-0',
      props.class,
    )"
  >
</template>
