<?php

namespace App\Support;

use Illuminate\Support\Collection;

/**
 * The mod list's search, filters and sorting, on the server so the list pages there. A mod's
 * name counts most, then its authors, then its summary; without an exact match a near one counts
 * for less, so "rocet" still finds rockets.
 */
class ModSearch
{
    public const SORTS = ['relevance', 'downloads', 'rating', 'updated', 'name'];

    public const NO_LOADER = 'none';

    /**
     * @param  Collection<int, covariant array<string, mixed>>  $mods  Mod summaries with their rating.
     * @param  array{query: string, sort: string, gameRevision: int|null, loaders: list<string>, tags: list<string>, types: list<string>}  $filters
     * @return Collection<int, array<string, mixed>>
     */
    public static function results(Collection $mods, array $filters): Collection
    {
        $query = mb_strtolower(trim($filters['query']));
        $scored = $mods
            ->map(fn (array $mod) => [$mod, $query === '' ? 0.0 : self::relevance($query, $mod)])
            ->filter(fn (array $pair) => self::matches($pair[0], $filters) && ($query === '' || $pair[1] > 0));

        $downloads = fn (array $a, array $b) => $b[0]['downloads'] <=> $a[0]['downloads'];

        return $scored->sort(match ($filters['sort']) {
            'name' => fn (array $a, array $b) => strnatcasecmp((string) $a[0]['name'], (string) $b[0]['name']),
            'updated' => fn (array $a, array $b) => strcmp((string) ($b[0]['updated_at'] ?? ''), (string) ($a[0]['updated_at'] ?? '')),
            'rating' => fn (array $a, array $b) => ($b[0]['rating']['average'] ?? 0) <=> ($a[0]['rating']['average'] ?? 0)
                ?: ($b[0]['rating']['count'] ?? 0) <=> ($a[0]['rating']['count'] ?? 0)
                ?: $downloads($a, $b),
            'relevance' => fn (array $a, array $b) => $query !== '' ? ($b[1] <=> $a[1] ?: $downloads($a, $b)) : $downloads($a, $b),
            default => $downloads,
        })->map(fn (array $pair) => $pair[0])->values();
    }

    /**
     * @param  array<string, mixed>  $mod
     * @param  array{gameRevision: int|null, loaders: list<string>, tags: list<string>, types: list<string>}  $filters
     */
    private static function matches(array $mod, array $filters): bool
    {
        return ($filters['gameRevision'] === null || $mod['game_min_revision'] === null || $mod['game_min_revision'] <= $filters['gameRevision'])
            && ($filters['loaders'] === [] || in_array($mod['loader'] ?? self::NO_LOADER, $filters['loaders'], true))
            && array_all($filters['tags'], fn (string $tag) => in_array($tag, $mod['tags'], true))
            && ($filters['types'] === [] || in_array($mod['type'], $filters['types'], true));
    }

    /**
     * @param  array<string, mixed>  $mod
     */
    public static function relevance(string $query, array $mod): float
    {
        $name = mb_strtolower((string) $mod['name']);
        $authors = (array) $mod['authors'];
        $abstract = (string) ($mod['abstract'] ?? '');
        $exact = (str_starts_with($name, $query) ? 4 : (str_contains($name, $query) ? 3 : 0))
            + (array_any($authors, fn (string $author) => str_contains(mb_strtolower($author), $query)) ? 2 : 0)
            + (str_contains(mb_strtolower($abstract), $query) ? 1 : 0);

        if ($exact > 0) {
            return $exact;
        }

        return self::fuzzyScore($query, (string) $mod['name']) * 2.5
            + self::fuzzyScore($query, implode(' ', $authors)) * 1.5
            + self::fuzzyScore($query, $abstract.' '.implode(' ', (array) $mod['tags'])) * 0.75;
    }

    /**
     * How well every word of the query is found in the text, from 0 (some word is missing) to 1
     * (every word starts a word of the text). A word found only with typing slips scores less.
     */
    public static function fuzzyScore(string $query, string $text): float
    {
        $wanted = self::words($query);
        $have = self::words($text);

        if ($wanted === []) {
            return 0;
        }

        $total = 0.0;

        foreach ($wanted as $word) {
            $best = 0.0;
            $length = mb_strlen($word);
            // None for short words, where one slip is a different word, then one, then two.
            $slips = $length < 4 ? 0 : ($length < 8 ? 1 : 2);

            foreach ($have as $candidate) {
                if (str_starts_with($candidate, $word)) {
                    $best = 1.0;

                    break;
                }

                if ($slips > 0) {
                    // Against the candidate's start too, a letter shorter or longer, so a slip in
                    // a prefix still counts: "rocet" for "rockets".
                    $distance = min(
                        self::editDistance($word, $candidate, $slips),
                        ...array_map(fn (int $extra) => self::editDistance($word, mb_substr($candidate, 0, max(0, $length + $extra)), $slips), [-1, 0, 1]),
                    );

                    if ($distance <= $slips) {
                        $best = max($best, 0.6 - $distance * 0.1);
                    }
                }
            }

            if ($best === 0.0) {
                return 0;
            }

            $total += $best;
        }

        return $total / count($wanted);
    }

    /**
     * Optimal string alignment distance, stopping early once it passes $max.
     */
    public static function editDistance(string $a, string $b, int $max): int
    {
        $a = mb_str_split($a);
        $b = mb_str_split($b);

        if (abs(count($a) - count($b)) > $max) {
            return $max + 1;
        }

        $previous = range(0, count($b));
        $beforePrevious = [];

        for ($i = 1; $i <= count($a); $i++) {
            $current = [$i];
            $rowMin = $i;

            for ($j = 1; $j <= count($b); $j++) {
                $cost = $a[$i - 1] === $b[$j - 1] ? 0 : 1;
                $value = min($previous[$j] + 1, $current[$j - 1] + 1, $previous[$j - 1] + $cost);

                if ($i > 1 && $j > 1 && $a[$i - 1] === $b[$j - 2] && $a[$i - 2] === $b[$j - 1]) {
                    $value = min($value, $beforePrevious[$j - 2] + 1);
                }

                $current[$j] = $value;
                $rowMin = min($rowMin, $value);
            }

            if ($rowMin > $max) {
                return $max + 1;
            }

            $beforePrevious = $previous;
            $previous = $current;
        }

        return $previous[count($b)];
    }

    /**
     * @return list<string>
     */
    private static function words(string $text): array
    {
        return array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text)) ?: [], fn (string $word) => $word !== ''));
    }
}
