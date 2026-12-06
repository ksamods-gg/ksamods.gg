<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import PageMeta from '@/components/PageMeta.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { isMobileDevice } from '@/lib/device';
import { formatBytes, formatDate } from '@/lib/format';
import { t } from '@/lib/i18n';

type Download = {
    system: 'windows' | 'linux' | 'macos';
    label: string;
    name: string;
    url: string;
    size: number;
};

const props = defineProps<{
    // The newest release from GitHub; null when GitHub could not be asked.
    release: {
        version: string;
        date: string | null;
        notes_url: string;
        downloads: Download[];
    } | null;
    releasesUrl: string;
}>();

const page = usePage();
const userAgent = page.props.userAgent;
const mobile = isMobileDevice(userAgent);
// The visitor's system, from the browser's user agent, so its download comes first.
const system = /Windows/.test(userAgent)
    ? 'windows'
    : /Macintosh|Mac OS X/.test(userAgent)
      ? 'macos'
      : /Linux/.test(userAgent)
        ? 'linux'
        : null;

const systems = computed(() => [
    { id: 'windows', name: 'Windows' },
    { id: 'linux', name: 'Linux' },
    { id: 'macos', name: t('macOS (Apple Silicon, best effort)') },
]);
const recommended = computed(
    () =>
        props.release?.downloads.find(
            (download) => download.system === system,
        ) ?? null,
);

const features = computed(() => [
    {
        title: t('Install mods with what they need'),
        text: t(
            'Every mod in the community content index. Dependencies come along, and conflicts or a game build that is too old are caught before anything changes.',
        ),
    },
    {
        title: t('Instances'),
        text: t(
            'Each instance has its own mods, saves, vehicles and settings, so a modded career never touches the game you play without mods. Switch mod profiles in one step.',
        ),
    },
    {
        title: t('Updates and backups'),
        text: t(
            'Update one mod or all of them after reading what is new, pin the ones you want to keep, and get your saves back if an update goes wrong.',
        ),
    },
    {
        title: t('Vehicles, saves and packs'),
        text: t(
            'Install shared vehicles and saves with the mods they need, preview vehicles in 3D, and make an instance from a pack.',
        ),
    },
    {
        title: t('When the game will not start'),
        text: t(
            'The right mod loader is set up for each instance, and if a launch fails, the app points at the mod most likely to blame.',
        ),
    },
    {
        title: t('Your ksamods.gg account'),
        text: t(
            'Rate and follow mods, see your notifications, keep an instance on your account for another computer, share it, and publish its mods as a pack.',
        ),
    },
]);

const muted = 'text-[#706f6c] dark:text-[#A1A09A]';
const card =
    'rounded-lg bg-white p-5 shadow-[inset_0px_0px_0px_1px_rgba(26,26,0,0.16)] dark:bg-[#161615] dark:shadow-[inset_0px_0px_0px_1px_#fffaed2d]';
const primaryButton =
    'inline-flex rounded-md bg-[#1b1b18] px-5 py-2.5 text-sm font-medium text-white hover:bg-black dark:bg-[#EDEDEC] dark:text-[#0a0a0a] dark:hover:bg-white';
</script>

<template>
    <PageMeta
        :title="$t('ksamods desktop app')"
        :description="
            $t(
                'A desktop mod manager for Kitten Space Agency: install mods with their dependencies into separate instances, keep them up to date, and start the game with the right mod loader.',
            )
        "
    />

    <AppLayout>
        <section class="max-w-3xl">
            <h1
                class="text-3xl font-semibold tracking-tight text-balance sm:text-4xl"
            >
                {{ $t('The ksamods desktop app') }}
            </h1>
            <p :class="['mt-3 text-lg text-pretty', muted]">
                {{
                    $t(
                        'A mod manager for Kitten Space Agency. It installs mods from the community content index into separate instances, keeps them up to date, and starts the game with the right mod loader.',
                    )
                }}
            </p>

            <div class="mt-6 flex flex-wrap items-center gap-3">
                <a
                    v-if="recommended && !mobile"
                    :href="recommended.url"
                    :class="primaryButton"
                >
                    {{
                        $t('Download v:version for :system', {
                            version: release!.version,
                            system:
                                systems.find(
                                    (s) => s.id === recommended!.system,
                                )?.name ?? '',
                        })
                    }}
                </a>
                <a
                    v-else
                    :href="releasesUrl"
                    target="_blank"
                    rel="noopener noreferrer"
                    :class="primaryButton"
                    >{{ $t('Download from GitHub') }}</a
                >
                <span v-if="release" :class="['text-sm', muted]">
                    {{ $t('Version :version', { version: release.version }) }}
                    <template v-if="release.date"
                        >· {{ formatDate(release.date) }}</template
                    >
                    ·
                    <a
                        :href="release.notes_url"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="underline underline-offset-4"
                        >{{ $t('What is new') }}</a
                    >
                </span>
            </div>
            <p v-if="mobile" :class="['mt-3 text-sm', muted]">
                {{
                    $t(
                        'The app runs on Windows, Linux and macOS. Open this page on your computer to get it.',
                    )
                }}
            </p>
        </section>

        <section class="mt-12 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            <div v-for="feature in features" :key="feature.title" :class="card">
                <h2 class="font-semibold">{{ feature.title }}</h2>
                <p :class="['mt-1 text-sm', muted]">{{ feature.text }}</p>
            </div>
        </section>

        <section v-if="release?.downloads.length" class="mt-12">
            <h2 class="text-xl font-semibold tracking-tight">
                {{ $t('Every download') }}
            </h2>
            <div class="mt-4 grid gap-4 md:grid-cols-3">
                <div v-for="os in systems" :key="os.id" :class="card">
                    <h3 class="font-semibold">{{ os.name }}</h3>
                    <ul class="mt-2 flex flex-col gap-1.5 text-sm">
                        <li
                            v-for="download in release.downloads.filter(
                                (d) => d.system === os.id,
                            )"
                            :key="download.name"
                        >
                            <a
                                :href="download.url"
                                class="underline underline-offset-4"
                                >{{ download.label }}</a
                            >
                            <span :class="['text-xs', muted]">
                                · {{ formatBytes(download.size) }}</span
                            >
                        </li>
                    </ul>
                </div>
            </div>
            <p :class="['mt-4 text-sm', muted]">
                {{
                    $t(
                        'The installers are not code-signed yet, so your system warns the first time. On Windows, choose More info, then Run anyway. On macOS, choose Open Anyway in System Settings, Privacy & Security. The app updates itself after that.',
                    )
                }}
            </p>
        </section>

        <p :class="['mt-12 text-sm', muted]">
            {{ $t('The app’s code is on GitHub:') }}
            <a
                href="https://github.com/ksamods-gg/ksamods-desktop"
                target="_blank"
                rel="noopener noreferrer"
                class="underline underline-offset-4"
                >ksamods-gg/ksamods-desktop</a
            >.
        </p>
    </AppLayout>
</template>
