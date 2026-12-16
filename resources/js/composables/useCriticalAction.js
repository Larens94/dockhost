// useCriticalAction.js — Ask for the critical password, then send an Inertia form with it.
//
// exports: criticalRequest | askCriticalPassword | sendCriticalAction | closeCriticalAction
// used_by: resources/js/Components/CriticalActionDialog.vue
//         resources/js/Pages/Domains/Show.vue
//         resources/js/Pages/Infrastructures/Show.vue
// rules:   The password lives only in the request being sent: clear the form transform right after sending.
//          A wrong password keeps the dialog open; any other outcome closes it.
// agent:   claude-fable-5-2 | anthropic | 2026-12-16 | s_20261216_critical | One dialog for every guarded action

import { shallowRef } from 'vue';

export const criticalRequest = shallowRef(null);

/**
 * @param {{ message: string, form: object, send: (options: object) => void, options?: object, onCancel?: () => void, preview?: object }} request
 */
export function askCriticalPassword(request) {
    criticalRequest.value = request;
}

export function closeCriticalAction() {
    const request = criticalRequest.value;

    if (!request || request.form.processing) {
        return;
    }

    criticalRequest.value = null;
    request.onCancel?.();
}

export function sendCriticalAction(password, onRejected) {
    const request = criticalRequest.value;

    if (!request || request.form.processing) {
        return;
    }

    const { form, send, options = {} } = request;

    form.transform((data) => ({ ...data, critical_password: password }));

    send({
        ...options,
        onSuccess: (page) => {
            criticalRequest.value = null;
            options.onSuccess?.(page);
        },
        onError: (errors) => {
            if (errors.critical_password) {
                onRejected(errors.critical_password);

                return;
            }

            criticalRequest.value = null;
            options.onError?.(errors);
        },
    });

    form.transform((data) => data);
}
