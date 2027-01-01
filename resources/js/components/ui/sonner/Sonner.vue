<script lang="ts" setup>
import type { ToasterProps } from "vue-sonner"
import { CircleCheckIcon, InfoIcon, Loader2Icon, OctagonXIcon, TriangleAlertIcon, XIcon } from "@lucide/vue"
import { computed } from "vue"
import { Toaster as Sonner } from "vue-sonner"
import { trans } from "@/lib/i18n"
import { cn } from "@/lib/utils"

import 'vue-sonner/style.css';

// At the top, over the page header (over the page itself once it is scrolled, as the header scrolls away): in
// the bottom corner messages covered the buttons people click next, such as "Post comment". On a phone they fit
// between the menu button and the notification bell.
const props = withDefaults(defineProps<ToasterProps>(), {
  position: "top-center",
  // Below each other, newest first: a newer "saved" would otherwise lie on top of an error still being read.
  expand: true,
  offset: () => ({ top: "0.25rem" }),
  mobileOffset: () => ({ top: "0.25rem", left: "4rem", right: "4rem" }),
})

// The close button sits at the end of the text, 24px square, instead of half outside the top corner.
//
// Messages below the newest reach into the page, so only their close button takes the mouse: a button of the page
// under one still gets its click. Over a dialog every message takes it: a press on one closed the dialog, or
// saved it half filled in, by a button nobody could see.
const toastOptions = computed(() => ({
  closeButtonAriaLabel: trans("Close message"),
  classes: {
    // "!": the library turns animations off for people who want less motion, and this one moves nothing.
    toast: "data-[front=false]:pointer-events-none data-[front=true]:data-[swipe-out=false]:animate-message-moves-up! behind-dialog:data-[visible=true]:animate-none! behind-dialog:data-[visible=true]:pointer-events-auto",
    closeButton:
      "[[data-visible=true]_&]:pointer-events-auto static! order-last ml-auto size-6! shrink-0 transform-none! border-0! bg-transparent! text-inherit! [&_svg]:pointer-events-none",
  },
  ...props.toastOptions,
}))
</script>

<template>
  <Sonner
    :class="cn('toaster group font-sans!', props.class)"
    :style="{
      '--normal-bg': 'var(--popover)',
      '--normal-text': 'var(--popover-foreground)',
      '--normal-border': 'var(--border)',
      '--border-radius': 'var(--radius)',
    }"
    v-bind="props"
    :toast-options="toastOptions"
  >
    <template #success-icon>
      <CircleCheckIcon class="size-4" />
    </template>
    <template #info-icon>
      <InfoIcon class="size-4" />
    </template>
    <template #warning-icon>
      <TriangleAlertIcon class="size-4" />
    </template>
    <template #error-icon>
      <OctagonXIcon class="size-4" />
    </template>
    <template #loading-icon>
      <div>
        <Loader2Icon class="size-4 animate-spin" />
      </div>
    </template>
    <template #close-icon>
      <XIcon class="size-4" />
    </template>
  </Sonner>
</template>
