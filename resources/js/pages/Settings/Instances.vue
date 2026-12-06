<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import SettingsLayout from '@/layouts/SettingsLayout.vue';
import { formatBytes, formatDate } from '@/lib/format';
import { t } from '@/lib/i18n';
import { destroy, share, unshare } from '@/routes/settings/instances';

defineProps<{
    instances: {
        id: number;
        name: string;
        updated_at: string | null;
        mods: number;
        enabled: number;
        loader: string | null;
        size: number;
        // Its public page while it is shared; null otherwise.
        shared_url: string | null;
    }[];
}>();

const page = usePage();

function remove(id: number, name: string): void {
    if (
        confirm(
            t(
                'Delete :name from your account? The app keeps its own copy on your computer.',
                { name },
            ),
        )
    ) {
        router.delete(destroy(id).url, { preserveScroll: true });
    }
}

const muted = 'text-[#706f6c] dark:text-[#A1A09A]';
const heading =
    'mb-4 border-b border-[#19140014] pb-2 text-xl font-semibold tracking-tight dark:border-[#3E3E3A]/60';
const plainButton =
    'shrink-0 rounded-md border border-[#19140035] px-3 py-1.5 text-sm hover:border-[#1915014a] dark:border-[#3E3E3A] dark:hover:border-[#62605b]';
const button =
    'shrink-0 rounded-md border border-[#19140035] px-3 py-1.5 text-sm text-[#f53003] hover:border-[#1915014a] dark:border-[#3E3E3A] dark:text-[#FF4433] dark:hover:border-[#62605b]';
</script>

<template>
    <Head :title="$t('Desktop instances')" />

    <SettingsLayout>
        <section>
            <h1 :class="heading">{{ $t('Desktop instances') }}</h1>
            <p :class="['mb-4 text-sm', muted]">
                {{
                    $t(
                        'The instances the desktop app keeps on your account, so you can set them up on another computer: their mods and versions, profiles, loader and game settings. Deleting one here removes it from your account, not from your computer.',
                    )
                }}
            </p>

            <p
                v-if="page.flash.status"
                role="status"
                class="mb-4 rounded-md bg-accent-wash p-3 text-sm text-accent"
            >
                {{ page.flash.status }}
            </p>

            <ul
                v-if="instances.length"
                class="divide-y divide-[#19140014] rounded-lg bg-white shadow-[inset_0px_0px_0px_1px_rgba(26,26,0,0.16)] dark:divide-[#3E3E3A]/60 dark:bg-[#161615] dark:shadow-[inset_0px_0px_0px_1px_#fffaed2d]"
            >
                <li
                    v-for="instance in instances"
                    :key="instance.id"
                    class="flex flex-wrap items-center justify-between gap-3 px-4 py-3.5"
                >
                    <div class="min-w-0">
                        <p class="truncate text-sm font-medium">
                            {{ instance.name }}
                        </p>
                        <p :class="['text-xs', muted]">
                            {{
                                instance.mods === 1
                                    ? $t('1 mod')
                                    : $t(':count mods', {
                                          count: instance.mods,
                                      })
                            }}<template v-if="instance.enabled < instance.mods">
                                ({{
                                    $t(':count on', {
                                        count: instance.enabled,
                                    })
                                }})</template
                            ><template v-if="instance.loader">
                                · {{ instance.loader }}</template
                            >
                            · {{ formatBytes(instance.size) }}
                            <template v-if="instance.updated_at">
                                ·
                                {{
                                    $t('Updated :date', {
                                        date: formatDate(instance.updated_at),
                                    })
                                }}</template
                            >
                        </p>
                    </div>
                    <div class="flex shrink-0 items-center gap-2">
                        <Link
                            :href="
                                instance.shared_url
                                    ? unshare(instance.id)
                                    : share(instance.id)
                            "
                            as="button"
                            preserve-scroll
                            :class="plainButton"
                        >
                            {{
                                instance.shared_url
                                    ? $t('Stop sharing')
                                    : $t('Share')
                            }}
                        </Link>
                        <button
                            type="button"
                            :class="button"
                            @click="remove(instance.id, instance.name)"
                        >
                            {{ $t('Delete') }}
                        </button>
                    </div>
                    <!-- Anyone with this link sees its mods and loader, never its settings. -->
                    <p v-if="instance.shared_url" class="w-full text-xs">
                        <span :class="muted">{{ $t('Shared at') }}</span>
                        <a
                            :href="instance.shared_url"
                            class="ml-1 break-all underline underline-offset-4"
                            >{{ instance.shared_url }}</a
                        >
                    </p>
                </li>
            </ul>
            <p
                v-else
                :class="[
                    'rounded-lg border border-dashed border-[#19140035] p-6 text-sm dark:border-[#3E3E3A]',
                    muted,
                ]"
            >
                {{
                    $t(
                        'None yet. In the desktop app, sign in and keep an instance on your account to see it here.',
                    )
                }}
            </p>
        </section>
    </SettingsLayout>
</template>
