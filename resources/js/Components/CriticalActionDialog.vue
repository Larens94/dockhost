<!-- CriticalActionDialog.vue — Dialog that asks the critical password before a guarded action.

  exports: none
  used_by: resources/js/Layouts/AppLayout.vue
  rules:   Opened only through askCriticalPassword(). The password is cleared whenever the dialog opens or closes.
  agent:   claude-fable-5-2 | anthropic | 2026-12-16 | s_20261216_critical | Password dialog for destructive actions
           claude-fable-5-2 | anthropic | 2026-12-16 | s_20261216_preview | Optional stack preview
-->

<script setup>
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { closeCriticalAction, criticalRequest, sendCriticalAction } from '../composables/useCriticalAction';
import { usePanelTranslations } from '../composables/usePanelTranslations';
import CriticalPasswordField from './CriticalPasswordField.vue';
import StackPreview from './StackPreview.vue';

const { t } = usePanelTranslations();

const password = ref('');
const error = ref('');

watch(criticalRequest, async (request) => {
    password.value = '';
    error.value = '';

    if (request) {
        await nextTick();
        document.getElementById('critical-password')?.focus();
    }
});

const submit = () => {
    error.value = '';
    sendCriticalAction(password.value, (message) => {
        password.value = '';
        error.value = message;
    });
};

const onKeydown = (event) => {
    if (event.key === 'Escape') {
        closeCriticalAction();
    }
};

onMounted(() => document.addEventListener('keydown', onKeydown));

onBeforeUnmount(() => {
    document.removeEventListener('keydown', onKeydown);
    criticalRequest.value = null;
});
</script>

<template>
    <div
        v-if="criticalRequest"
        class="fixed inset-0 z-50 flex items-center justify-center bg-zinc-900/40 p-4"
        role="presentation"
        @click.self="closeCriticalAction"
    >
        <div
            class="max-h-full w-full max-w-lg overflow-y-auto rounded-xl border border-neutral-200 bg-white p-6 shadow-lg"
            role="dialog"
            aria-modal="true"
            aria-labelledby="critical-action-title"
        >
            <h3 id="critical-action-title" class="text-base font-semibold text-red-800">{{ t('critical.title') }}</h3>
            <p class="mt-2 text-sm break-words text-zinc-600 [overflow-wrap:anywhere]">{{ criticalRequest.message }}</p>
            <StackPreview v-if="criticalRequest.preview" class="mt-4" :preview="criticalRequest.preview" />
            <form class="mt-5 space-y-4" @submit.prevent="submit">
                <CriticalPasswordField id="critical-password" v-model="password" :error="error" />
                <div class="flex justify-end gap-2">
                    <button
                        type="button"
                        class="rounded-lg border border-neutral-200 bg-white px-3.5 py-2 text-sm font-medium hover:bg-zinc-50 disabled:opacity-50"
                        :disabled="criticalRequest.form.processing"
                        @click="closeCriticalAction"
                    >
                        {{ t('common.cancel') }}
                    </button>
                    <button
                        type="submit"
                        class="rounded-lg bg-red-700 px-3.5 py-2 text-sm font-medium text-white hover:bg-red-800 disabled:opacity-50"
                        :disabled="criticalRequest.form.processing || password === ''"
                    >
                        {{ t('critical.submit') }}
                    </button>
                </div>
            </form>
        </div>
    </div>
</template>
