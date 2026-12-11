<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { BrainCircuit, CheckCircle2, KeyRound, LockKeyhole, Save, ShieldAlert, Sparkles } from 'lucide-vue-next';

const props = defineProps({
    groups: Array,
});

const form = useForm({
    settings: Object.fromEntries(
        props.groups.flatMap((group) => group.fields.map((field) => [field.key, field.value ?? '']))
    ),
});

const save = () => form.post('/admin/settings', { preserveScroll: true });

const passwordForm = useForm({
    current_password: '',
    password: '',
    password_confirmation: '',
});

const changePassword = () => passwordForm.patch('/admin/settings/password', {
    preserveScroll: true,
    onSuccess: () => passwordForm.reset(),
});

const sourceLabel = (source) => ({
    admin: 'Admin',
    env: '.env',
    missing: 'Missing',
}[source] ?? source);

const sourceClass = (source) => ({
    admin: 'bg-emerald-100 text-emerald-800',
    env: 'bg-sky-100 text-sky-800',
    missing: 'bg-rose-100 text-rose-800',
}[source] ?? 'bg-zinc-100 text-zinc-700');

const accentClass = (accent) => ({
    violet: 'border-violet-200 bg-violet-50 text-violet-900',
    blue: 'border-blue-200 bg-blue-50 text-blue-900',
    amber: 'border-amber-200 bg-amber-50 text-amber-950',
}[accent] ?? 'border-zinc-200 bg-zinc-50 text-zinc-900');

const selectedOption = (field) => field.options?.find((option) => option.value === form.settings[field.key]);
</script>

<template>
    <Head title="Provider Settings" />
    <AppLayout>
        <template #title>Provider Settings</template>

        <div class="space-y-5">
            <section class="overflow-hidden rounded-2xl border border-slate-800 bg-gradient-to-br from-slate-950 via-indigo-950 to-violet-950 text-white shadow-xl shadow-indigo-950/10">
                <div class="flex flex-col gap-6 p-6 lg:flex-row lg:items-center lg:justify-between">
                    <div>
                        <div class="mb-3 inline-flex items-center gap-2 rounded-full border border-violet-300/30 bg-violet-300/10 px-3 py-1 text-xs font-semibold text-violet-100">
                            <Sparkles class="size-4" />
                            AI and search intelligence
                        </div>
                        <h2 class="text-xl font-bold tracking-tight">Provider settings</h2>
                        <p class="mt-2 max-w-3xl text-sm leading-6 text-slate-300">
                            Select the default AI model and securely manage the services used by content, audit, competitor, and search workflows.
                        </p>
                    </div>
                    <button class="inline-flex min-h-11 items-center justify-center gap-2 rounded-lg bg-white px-5 text-sm font-bold text-slate-950 shadow-sm transition hover:bg-violet-50 focus-visible:ring-white disabled:cursor-not-allowed disabled:opacity-50" type="button" :disabled="form.processing" @click="save">
                        <Save class="size-4" />
                        Save settings
                    </button>
                </div>
                <div class="grid border-t border-white/10 bg-black/10 sm:grid-cols-3">
                    <div class="flex items-center gap-3 px-6 py-4 text-sm text-slate-200">
                        <KeyRound class="size-4 text-cyan-300" /> Encrypted secrets
                    </div>
                    <div class="flex items-center gap-3 border-white/10 px-6 py-4 text-sm text-slate-200 sm:border-l">
                        <BrainCircuit class="size-4 text-violet-300" /> Model-level control
                    </div>
                    <div class="flex items-center gap-3 border-white/10 px-6 py-4 text-sm text-slate-200 sm:border-l">
                        <CheckCircle2 class="size-4 text-emerald-300" /> Environment fallback
                    </div>
                </div>
            </section>

            <section class="overflow-hidden rounded-2xl border border-emerald-200 bg-white shadow-sm">
                <div class="flex items-center gap-3 border-b border-emerald-200 bg-emerald-50 px-5 py-4 text-emerald-950">
                    <div class="grid size-10 shrink-0 place-items-center rounded-xl bg-emerald-700 text-white">
                        <LockKeyhole class="size-5" />
                    </div>
                    <div>
                        <h2 class="text-sm font-bold">Admin security</h2>
                        <p class="mt-0.5 text-xs text-emerald-800">Change the password for your own administrator account.</p>
                    </div>
                </div>
                <form class="grid gap-4 p-5 lg:grid-cols-3" @submit.prevent="changePassword">
                    <div>
                        <label for="current_password">Current password</label>
                        <input id="current_password" v-model="passwordForm.current_password" type="password" autocomplete="current-password" />
                        <p v-if="passwordForm.errors.current_password" class="mt-2 text-xs text-rose-700">{{ passwordForm.errors.current_password }}</p>
                    </div>
                    <div>
                        <label for="new_password">New password</label>
                        <input id="new_password" v-model="passwordForm.password" type="password" autocomplete="new-password" />
                        <p class="mt-1 text-xs text-zinc-500">Use at least 12 characters with uppercase, lowercase, a number, and a symbol.</p>
                        <p v-if="passwordForm.errors.password" class="mt-2 text-xs text-rose-700">{{ passwordForm.errors.password }}</p>
                    </div>
                    <div>
                        <label for="password_confirmation">Confirm new password</label>
                        <input id="password_confirmation" v-model="passwordForm.password_confirmation" type="password" autocomplete="new-password" />
                        <button class="btn btn-primary mt-4 w-full" type="submit" :disabled="passwordForm.processing">
                            <LockKeyhole class="size-4" />
                            {{ passwordForm.processing ? 'Changing password…' : 'Change password' }}
                        </button>
                    </div>
                </form>
            </section>

            <section v-for="group in props.groups" :key="group.label" class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                <div class="flex flex-col gap-3 border-b border-slate-200 px-5 py-4 sm:flex-row sm:items-center sm:justify-between" :class="accentClass(group.accent)">
                    <div>
                        <h2 class="text-sm font-bold">{{ group.label }}</h2>
                        <p class="mt-0.5 text-xs opacity-75">{{ group.description }}</p>
                    </div>
                </div>
                <div class="grid gap-4 p-5 lg:grid-cols-2">
                    <div v-for="field in group.fields" :key="field.key" class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm transition hover:border-slate-300 hover:shadow-md">
                        <div class="mb-3 flex items-start justify-between gap-3">
                            <div>
                                <label :for="field.key">{{ field.label }}</label>
                                <p class="mt-1 text-xs text-zinc-500">{{ field.secret ? 'Leave blank to keep the existing secret.' : field.placeholder }}</p>
                            </div>
                            <span class="badge shrink-0" :class="sourceClass(field.source)">
                                {{ sourceLabel(field.source) }}
                            </span>
                        </div>
                        <select
                            v-if="field.type === 'select'"
                            :id="field.key"
                            v-model="form.settings[field.key]"
                        >
                            <option v-for="option in field.options" :key="option.value" :value="option.value">
                                {{ option.label }}{{ option.recommended ? ' — Recommended' : '' }}
                            </option>
                        </select>
                        <input
                            v-else
                            :id="field.key"
                            v-model="form.settings[field.key]"
                            :type="field.secret ? 'password' : 'text'"
                            :placeholder="field.configured && field.secret ? 'Configured' : field.placeholder"
                        />
                        <div v-if="selectedOption(field)" class="mt-3 rounded-lg border border-slate-200 bg-slate-50 p-3">
                            <div class="flex flex-wrap items-center gap-2">
                                <span v-if="selectedOption(field).tier" class="rounded-full bg-indigo-100 px-2 py-0.5 text-[11px] font-bold text-indigo-800">
                                    {{ selectedOption(field).tier }}
                                </span>
                                <span v-if="selectedOption(field).recommended" class="rounded-full bg-emerald-100 px-2 py-0.5 text-[11px] font-bold text-emerald-800">
                                    Recommended
                                </span>
                                <span v-if="selectedOption(field).deprecated" class="rounded-full bg-rose-100 px-2 py-0.5 text-[11px] font-bold text-rose-800">
                                    Replace before launch
                                </span>
                            </div>
                            <p class="mt-2 text-xs leading-5 text-slate-600">{{ selectedOption(field).description }}</p>
                        </div>
                        <div class="mt-3 flex items-center gap-2 text-xs font-semibold" :class="field.configured ? 'text-emerald-700' : 'text-rose-700'">
                            <CheckCircle2 v-if="field.configured" class="size-4" />
                            <ShieldAlert v-else class="size-4" />
                            {{ field.configured ? 'Configured' : 'Not configured' }}
                        </div>
                        <p v-if="form.errors[`settings.${field.key}`]" class="mt-2 text-xs text-rose-700">
                            {{ form.errors[`settings.${field.key}`] }}
                        </p>
                    </div>
                </div>
            </section>
        </div>
    </AppLayout>
</template>
