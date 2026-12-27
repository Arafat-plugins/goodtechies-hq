<script setup lang="ts">
import { Camera, FileText, Images, Paperclip } from '@lucide/vue';
import { computed, onMounted, ref } from 'vue';
import { Button } from '@/Components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/Components/ui/dropdown-menu';
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from '@/Components/ui/tooltip';

/**
 * The composer's paperclip.
 *
 * On Android it asks Photos, Camera or Files first (decision 13-14): Android offers the gallery
 * only to a page that asks for pictures and nothing else, so one input for every type showed
 * Camera and Files and no photos. Everywhere else it opens the one picker — a computer has no
 * gallery, and an iPhone already asks this question itself.
 */
const props = defineProps<{
    disabled?: boolean;
    /** A voice note is in hand, so nothing can be attached. */
    blocked?: boolean;
    /** With the word "Attach" beside the clip from `sm`. */
    labelled?: boolean;
}>();

const emit = defineEmits<{ pick: [source: 'photos' | 'camera' | 'files'] }>();

const asks = ref(false);

onMounted(() => {
    asks.value = /Android/i.test(navigator.userAgent);
});

const label = computed(() =>
    props.blocked ? 'Attach a file (unavailable: discard the voice message first)' : 'Attach a file',
);
const size = computed(() => (props.labelled ? 'sm' : 'icon-sm'));
const look = computed(() =>
    props.labelled
        ? 'h-8 shrink-0 gap-1.5 rounded-full px-2 text-muted-foreground hover:text-foreground sm:h-9 sm:px-2.5'
        : 'shrink-0 rounded-full text-muted-foreground hover:text-foreground',
);
</script>

<template>
    <DropdownMenu v-if="asks">
        <DropdownMenuTrigger as-child>
            <Button
                type="button"
                variant="ghost"
                :size="size"
                :class="look"
                :disabled="disabled || blocked"
                :aria-label="label"
                data-composer-attach
            >
                <Paperclip aria-hidden="true" />
                <span v-if="labelled" class="hidden sm:inline" aria-hidden="true">Attach</span>
            </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="start" side="top" class="w-44">
            <DropdownMenuItem class="min-h-11" @select="emit('pick', 'photos')">
                <Images aria-hidden="true" />
                Photos
            </DropdownMenuItem>
            <DropdownMenuItem class="min-h-11" @select="emit('pick', 'camera')">
                <Camera aria-hidden="true" />
                Camera
            </DropdownMenuItem>
            <DropdownMenuItem class="min-h-11" @select="emit('pick', 'files')">
                <FileText aria-hidden="true" />
                Files
            </DropdownMenuItem>
        </DropdownMenuContent>
    </DropdownMenu>

    <TooltipProvider v-else :delay-duration="150">
        <Tooltip>
            <TooltipTrigger as-child>
                <Button
                    type="button"
                    variant="ghost"
                    :size="size"
                    :class="look"
                    :disabled="disabled || blocked"
                    :aria-label="label"
                    data-composer-attach
                    @click="emit('pick', 'files')"
                >
                    <Paperclip aria-hidden="true" />
                    <span v-if="labelled" class="hidden sm:inline" aria-hidden="true">Attach</span>
                </Button>
            </TooltipTrigger>
            <TooltipContent>{{ blocked ? 'Discard the voice message first' : 'Attach a file' }}</TooltipContent>
        </Tooltip>
    </TooltipProvider>
</template>
