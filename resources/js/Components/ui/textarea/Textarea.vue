<script setup lang="ts">
import type { HTMLAttributes } from "vue"
import { useVModel } from "@vueuse/core"
import { cn } from "@/lib/utils"

const props = defineProps<{
  class?: HTMLAttributes["class"]
  defaultValue?: string | number
  modelValue?: string | number
}>()

const emits = defineEmits<{
  (e: "update:modelValue", payload: string | number): void
}>()

const modelValue = useVModel(props, "modelValue", emits, {
  passive: true,
  defaultValue: props.defaultValue,
})

/**
 * `v-model` waits while a keyboard is composing a word — and an Android keyboard composes EVERY
 * word until the space after it. So a phone's "Hello" was an empty box to the screen around it:
 * no Send button (the client, 23 Dec 2026). The text as it stands, on every input event.
 */
function onInput(event: Event): void {
  modelValue.value = (event.target as HTMLTextAreaElement).value
}
</script>

<template>
  <textarea
    v-model="modelValue"
    data-slot="textarea"
    @input="onInput"
    :class="cn('border-input placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-ring aria-invalid:ring-destructive aria-invalid:border-destructive dark:bg-input/30 flex field-sizing-content min-h-16 w-full rounded-md border bg-transparent px-3 py-2 text-base shadow-flat transition-[color,box-shadow] outline-none focus-visible:ring-3 disabled:cursor-not-allowed disabled:opacity-50 md:text-sm', props.class)"
  />
</template>
