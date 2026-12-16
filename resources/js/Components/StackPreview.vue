<!-- StackPreview.vue — Lists what a stack update restarts, adds or removes.

  exports: none
  used_by: resources/js/Components/CriticalActionDialog.vue
  rules:   Names only, never values of the stack. A failed preview must be visible, not silent.
  agent:   claude-fable-5-2 | anthropic | 2026-12-16 | s_20261216_preview | Preview before «Aggiorna stack»
-->

<script setup>
import { computed } from 'vue';
import { usePanelTranslations } from '../composables/usePanelTranslations';

const props = defineProps({
    preview: {
        type: Object,
        required: true,
    },
});

const { t } = usePanelTranslations();

// Rules: these run once and exit, so «keeps running» would be false for them.
const oneShots = ['mysql-grants', 'sftp-users-init'];
const databases = ['mariadb', 'postgres', 'redis'];
const groups = computed(() =>
    [
        { status: 'changed', label: t('stack_preview.restarts'), badge: 'bg-amber-100 text-amber-900' },
        { status: 'added', label: t('stack_preview.added'), badge: 'bg-sky-100 text-sky-900' },
        { status: 'removed', label: t('stack_preview.removed'), badge: 'bg-red-100 text-red-900' },
        { status: 'unchanged', label: t('stack_preview.unchanged'), badge: 'bg-emerald-100 text-emerald-900' },
    ]
        .map((group) => ({
            ...group,
            services: (props.preview.services || []).filter(
                (service) =>
                    service.status === group.status &&
                    !(service.status === 'unchanged' && oneShots.includes(service.key)),
            ),
        }))
        .filter((group) => group.services.length > 0),
);
const nothingChanges = computed(() => groups.value.every((group) => group.status === 'unchanged'));
const databaseRestarts = computed(() =>
    (props.preview.services || []).some(
        (service) => databases.includes(service.key) && ['changed', 'removed'].includes(service.status),
    ),
);
</script>

<template>
    <div
        v-if="preview.error"
        class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm break-words text-red-800 [overflow-wrap:anywhere]"
    >
        <p class="font-medium">{{ t('stack_preview.failed') }}</p>
        <p class="mt-1">{{ preview.error }}</p>
    </div>
    <div v-else class="rounded-lg border border-neutral-200 bg-zinc-50 p-3 text-sm">
        <p class="font-medium text-zinc-900">{{ t('stack_preview.title') }}</p>
        <p v-if="nothingChanges" class="mt-1 text-zinc-600">{{ t('stack_preview.nothing') }}</p>
        <dl class="mt-2 space-y-2">
            <div v-for="group in groups" :key="group.status" class="flex flex-wrap items-baseline gap-1.5">
                <dt class="w-32 shrink-0 text-zinc-600">{{ group.label }}</dt>
                <dd class="flex min-w-0 flex-1 flex-wrap gap-1.5">
                    <span
                        v-for="service in group.services"
                        :key="service.key"
                        class="rounded px-1.5 py-0.5 font-mono text-xs"
                        :class="group.badge"
                        >{{ service.key }}<template v-if="service.parts.length"> ({{ service.parts.join(', ') }})</template></span
                    >
                </dd>
            </div>
        </dl>
        <p v-if="databaseRestarts" class="mt-3 font-medium text-red-700">{{ t('stack_preview.database_warning') }}</p>
        <p v-if="preview.shared?.length" class="mt-3 text-red-700">
            {{ t('stack_preview.shared', { parts: preview.shared.join(', ') }) }}
        </p>
        <p v-if="preview.orphans?.length" class="mt-3 break-words text-amber-800 [overflow-wrap:anywhere]">
            {{ t('stack_preview.orphans', { names: preview.orphans.join(', ') }) }}
        </p>
    </div>
</template>
