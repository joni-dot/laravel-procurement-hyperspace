<script setup lang="ts">
import { NativeSelect } from '@/components/ui/native-select';
import type { PersonOption } from '@/types/ppr';

defineProps<{
    id: string;
    name: string;
    people: PersonOption[] | undefined;
}>();
</script>

<!-- Not disabled while the people load: a dialog puts focus in its first field it can reach, and a disabled one
     would send it to the next. Until they load, the only choice is the placeholder, so nothing can be sent. -->
<template>
    <NativeSelect
        :id="id"
        :name="name"
        required
        :aria-busy="people === undefined"
    >
        <option value="" disabled selected>
            {{ people === undefined ? $t('Loading…') : $t('Choose a person') }}
        </option>
        <option v-for="person in people" :key="person.id" :value="person.id">
            {{
                $t(':name (:email)', { name: person.name, email: person.email })
            }}
        </option>
    </NativeSelect>
</template>
