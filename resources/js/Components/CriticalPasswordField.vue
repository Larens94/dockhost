<!-- CriticalPasswordField.vue — Password input for actions guarded by the «critical» middleware.

  exports: defineProps | v-model
  used_by: resources/js/Components/CriticalActionDialog.vue
           resources/js/Components/DeleteSpaceModal.vue
           resources/js/Pages/Infrastructures/Show.vue
  rules:   Never prefill or store the value. The server field name is critical_password.
  agent:   claude-fable-5-2 | anthropic | 2026-12-16 | s_20261216_critical | Shared field for dialog and delete modals
-->

<script setup>
import { usePanelTranslations } from '../composables/usePanelTranslations';

const { t } = usePanelTranslations();

const model = defineModel({ type: String, default: '' });

defineProps({
    id: {
        type: String,
        required: true,
    },
    error: {
        type: String,
        default: '',
    },
});
</script>

<template>
    <div>
        <label class="block text-sm font-medium" :for="id">{{ t('critical.label') }}</label>
        <input
            :id="id"
            v-model="model"
            type="password"
            autocomplete="off"
            data-1p-ignore
            data-lpignore="true"
            class="mt-1.5 w-full rounded-lg border border-neutral-200 px-3 py-2 text-sm outline-none focus:border-zinc-400 focus:ring-2 focus:ring-zinc-900/10"
        />
        <p class="mt-1 text-xs text-zinc-500">{{ t('critical.help') }}</p>
        <p v-if="error" class="mt-1 text-sm text-red-600" role="alert">{{ error }}</p>
    </div>
</template>
