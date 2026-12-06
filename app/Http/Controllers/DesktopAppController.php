<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * The ksamods desktop app's page: what it does, and its newest release's downloads, from its
 * GitHub releases. Asked of GitHub at most once an hour; without an answer, the page links there.
 */
class DesktopAppController extends Controller
{
    public const REPOSITORY = 'ksamods-gg/ksamods-desktop';

    public function __invoke(): Response
    {
        return Inertia::render('DesktopApp', [
            'release' => Cache::flexible('desktop-app:latest-release', [3600, 86400], fn () => $this->latest()),
            'releasesUrl' => 'https://github.com/'.self::REPOSITORY.'/releases/latest',
        ]);
    }

    /**
     * The newest release, its downloads sorted into Windows, Linux and macOS.
     *
     * @return array{version: string, date: string|null, notes_url: string, downloads: list<array{system: string, label: string, name: string, url: string, size: int}>}|null
     */
    private function latest(): ?array
    {
        try {
            $release = Http::acceptJson()->timeout(10)
                ->get('https://api.github.com/repos/'.self::REPOSITORY.'/releases/latest')
                ->throw()->json();
        } catch (Throwable $error) {
            report($error);

            return null;
        }

        $downloads = [];

        foreach ($release['assets'] ?? [] as $asset) {
            $name = (string) $asset['name'];
            [$system, $label] = match (true) {
                str_ends_with($name, '-setup.exe') => ['windows', 'Installer (.exe)'],
                str_ends_with($name, '.msi') => ['windows', 'Installer (.msi)'],
                str_ends_with($name, '.AppImage') => ['linux', 'AppImage'],
                str_ends_with($name, '.deb') => ['linux', 'Debian and Ubuntu (.deb)'],
                str_ends_with($name, '.tar.gz') => ['linux', 'Archive (.tar.gz)'],
                str_ends_with($name, '.dmg') => ['macos', 'Apple Silicon (.dmg)'],
                default => [null, null],
            };

            if ($system !== null) {
                $downloads[] = ['system' => $system, 'label' => $label, 'name' => $name, 'url' => (string) $asset['browser_download_url'], 'size' => (int) $asset['size']];
            }
        }

        return [
            'version' => ltrim((string) ($release['tag_name'] ?? ''), 'v'),
            'date' => $release['published_at'] ?? null,
            'notes_url' => (string) ($release['html_url'] ?? 'https://github.com/'.self::REPOSITORY.'/releases/latest'),
            'downloads' => $downloads,
        ];
    }
}
