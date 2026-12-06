<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import ModIcon from '@/components/ModIcon.vue';
import PageMeta from '@/components/PageMeta.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import {
    DESKTOP_RELEASES_URL,
    desktopLink,
    desktopSupported,
} from '@/lib/desktop';
import { formatDate } from '@/lib/format';
import { t } from '@/lib/i18n';
import { show as modShow } from '@/routes/mods';
import { create as packCreate } from '@/routes/packs';

const props = defineProps<{
    instance: {
        name: string;
        owner: string | null;
        updated_at: string | null;
        loader: string | null;
        loader_version: string | null;
        mods: {
            id: string;
            version: string;
            enabled: boolean;
            listed: boolean;
            name: string;
            icon: string | null;
            // The newest stable release, when it is not the one the instance has.
            newer: string | null;
        }[];
    };
    owns: boolean;
    slug: string;
}>();

const page = usePage();
// The desktop app sets up the instance from its link, from its next release on.
const desktop = desktopSupported(page.props.userAgent)
    ? desktopLink('instance', props.slug)
    : null;
const on = computed(() => props.instance.mods.filter((mod) => mod.enabled));

const muted = 'text-[#706f6c] dark:text-[#A1A09A]';
const card =
    'rounded-lg bg-white p-5 shadow-[inset_0px_0px_0px_1px_rgba(26,26,0,0.16)] dark:bg-[#161615] dark:shadow-[inset_0px_0px_0px_1px_#fffaed2d]';
const primaryButton =
    'rounded-md bg-[#1b1b18] px-5 py-2.5 text-center text-sm font-medium text-white hover:bg-black dark:bg-[#EDEDEC] dark:text-[#0a0a0a] dark:hover:bg-white';
</script>

<template>
    <PageMeta
        :title="instance.name"
        :description="
            t(
                ':count Kitten Space Agency mods, set up in the ksamods desktop app.',
                {
                    count: on.length,
                },
            )
        "
    />

    <AppLayout>
        <div
            class="flex flex-col gap-5 sm:flex-row sm:items-start sm:justify-between"
        >
            <div class="min-w-0">
                <p :class="['text-sm', muted]">{{ $t('Shared instance') }}</p>
                <h1 class="text-2xl font-semibold tracking-tight">
                    {{ instance.name }}
                </h1>
                <p :class="['mt-1 text-sm', muted]">
                    <template v-if="instance.owner"
                        >{{ $t('by :name', { name: instance.owner }) }} ·
                    </template>
                    {{
                        on.length === 1
                            ? $t('1 mod on')
                            : $t(':count mods on', { count: on.length })
                    }}<template v-if="instance.loader">
                        · {{ instance.loader }}
                        <template v-if="instance.loader_version">{{
                            instance.loader_version
                        }}</template></template
                    ><template v-if="instance.updated_at">
                        ·
                        {{
                            $t('Updated :date', {
                                date: formatDate(instance.updated_at),
                            })
                        }}</template
                    >
                </p>
            </div>

            <div class="flex shrink-0 flex-col gap-2 sm:items-end">
                <a v-if="desktop" :href="desktop" :class="primaryButton">{{
                    $t('Open in the ksamods app')
                }}</a>
                <a
                    :href="DESKTOP_RELEASES_URL"
                    target="_blank"
                    rel="noopener noreferrer"
                    :class="['text-xs underline underline-offset-4', muted]"
                    >{{ $t('Get the ksamods app') }}</a
                >
                <!-- The owner can publish the instance's mods as a pack. A plain link: it may go on to GitHub. -->
                <a
                    v-if="owns"
                    :href="packCreate({ query: { instance: slug } }).url"
                    class="text-sm underline underline-offset-4"
                    >{{ $t('Make a pack from this') }}</a
                >
            </div>
        </div>

        <section :class="[card, 'mt-6']">
            <h2 class="mb-3 font-semibold">{{ $t('Mods') }}</h2>
            <ul
                v-if="instance.mods.length"
                class="divide-y divide-[#19140014] dark:divide-[#3E3E3A]/60"
            >
                <li
                    v-for="mod in instance.mods"
                    :key="mod.id"
                    :class="[
                        'flex items-center gap-3 py-3 first:pt-0 last:pb-0',
                        !mod.enabled && 'opacity-60',
                    ]"
                >
                    <ModIcon
                        :name="mod.name"
                        :src="mod.icon"
                        class="size-9 shrink-0 rounded-lg"
                    />
                    <div class="min-w-0 flex-1">
                        <p class="flex flex-wrap items-baseline gap-x-2">
                            <Link
                                v-if="mod.listed"
                                :href="modShow(mod.id)"
                                class="font-medium hover:underline"
                                >{{ mod.name }}</Link
                            >
                            <span v-else class="font-medium">{{
                                mod.name
                            }}</span>
                            <span
                                class="rounded bg-[#f4f3ef] px-1.5 py-0.5 font-mono text-xs tabular-nums dark:bg-[#232321]"
                                >{{ mod.version }}</span
                            >
                            <span
                                v-if="!mod.enabled"
                                :class="['text-xs', muted]"
                                >{{ $t('off') }}</span
                            >
                        </p>
                        <p v-if="mod.newer" :class="['text-xs', muted]">
                            {{ $t(':version is out', { version: mod.newer }) }}
                        </p>
                        <p v-else-if="!mod.listed" :class="['text-xs', muted]">
                            {{ $t('Not in the content index') }}
                        </p>
                    </div>
                </li>
            </ul>
            <p v-else :class="['text-sm', muted]">
                {{ $t('This instance has no mods.') }}
            </p>
        </section>
    </AppLayout>
</template>
