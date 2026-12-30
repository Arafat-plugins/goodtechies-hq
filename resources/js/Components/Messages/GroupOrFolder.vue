<script setup lang="ts">
import { Folder, UsersRound } from '@lucide/vue';
import { Button } from '@/Components/ui/button';

/** What *New group or folder* is making (13-19). */
const making = defineModel<'group' | 'folder'>({ required: true });
</script>

<template>
    <div class="grid shrink-0 grid-cols-2 gap-1 rounded-lg bg-muted p-1" role="group" aria-label="What to make">
        <Button type="button" size="sm" :variant="making === 'group' ? 'outline' : 'ghost'" :aria-pressed="making === 'group'" @click="making = 'group'">
            <UsersRound aria-hidden="true" />
            Group
        </Button>
        <Button type="button" size="sm" :variant="making === 'folder' ? 'outline' : 'ghost'" :aria-pressed="making === 'folder'" @click="making = 'folder'">
            <Folder aria-hidden="true" />
            Folder
        </Button>
    </div>
</template>
