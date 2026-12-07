<?php

declare(strict_types=1);

namespace App\Support\Mcp;

/**
 * A unified diff of a settings file before and after Brewless's change, so
 * the person sees exactly what is written before it is.
 */
final class ConfigDiff
{
    private const int CONTEXT = 3;

    /**
     * @return list<string> the lines of the diff; empty when nothing changes
     */
    public static function unified(string $before, string $after, string $path): array
    {
        if ($before === $after) {
            return [];
        }

        $old = $before === '' ? [] : explode("\n", rtrim($before, "\n"));
        $new = $after === '' ? [] : explode("\n", rtrim($after, "\n"));
        $operations = self::operations($old, $new);

        $lines = ['--- '.($before === '' ? '/dev/null' : $path), '+++ '.$path];

        foreach (self::hunks($operations) as $hunk) {
            $lines = [...$lines, ...$hunk];
        }

        return $lines;
    }

    /**
     * The edit script: each line kept (' '), removed ('-') or added ('+'), by the longest common subsequence.
     *
     * @param  list<string>  $old
     * @param  list<string>  $new
     * @return list<array{0: string, 1: string}>
     */
    private static function operations(array $old, array $new): array
    {
        // A settings file can be long and the change small: what is the same at both ends is kept as it is.
        $prefix = 0;

        while ($prefix < count($old) && $prefix < count($new) && $old[$prefix] === $new[$prefix]) {
            $prefix++;
        }

        $suffix = 0;

        while ($suffix < count($old) - $prefix && $suffix < count($new) - $prefix && $old[count($old) - 1 - $suffix] === $new[count($new) - 1 - $suffix]) {
            $suffix++;
        }

        $kept = static fn (array $lines): array => array_map(static fn (string $line): array => [' ', $line], $lines);

        return [
            ...$kept(array_slice($old, 0, $prefix)),
            ...self::middle(array_slice($old, $prefix, count($old) - $prefix - $suffix), array_slice($new, $prefix, count($new) - $prefix - $suffix)),
            ...$kept(array_slice($old, count($old) - $suffix)),
        ];
    }

    /**
     * @param  list<string>  $old
     * @param  list<string>  $new
     * @return list<array{0: string, 1: string}>
     */
    private static function middle(array $old, array $new): array
    {
        $rows = count($old);
        $columns = count($new);
        $lengths = array_fill(0, $rows + 1, array_fill(0, $columns + 1, 0));

        for ($i = $rows - 1; $i >= 0; $i--) {
            for ($j = $columns - 1; $j >= 0; $j--) {
                $lengths[$i][$j] = $old[$i] === $new[$j] ? $lengths[$i + 1][$j + 1] + 1 : max($lengths[$i + 1][$j], $lengths[$i][$j + 1]);
            }
        }

        $operations = [];
        $i = 0;
        $j = 0;

        while ($i < $rows || $j < $columns) {
            if ($i < $rows && $j < $columns && $old[$i] === $new[$j]) {
                $operations[] = [' ', $old[$i]];
                $i++;
                $j++;
            } elseif ($j < $columns && ($i >= $rows || $lengths[$i][$j + 1] >= $lengths[$i + 1][$j])) {
                $operations[] = ['+', $new[$j]];
                $j++;
            } else {
                $operations[] = ['-', $old[$i]];
                $i++;
            }
        }

        return $operations;
    }

    /**
     * The changes with three lines around them, as @@ hunks.
     *
     * @param  list<array{0: string, 1: string}>  $operations
     * @return list<list<string>>
     */
    private static function hunks(array $operations): array
    {
        $changed = array_keys(array_filter($operations, static fn (array $operation): bool => $operation[0] !== ' '));
        $ranges = [];

        foreach ($changed as $index) {
            $start = max(0, $index - self::CONTEXT);
            $end = min(count($operations) - 1, $index + self::CONTEXT);

            if ($ranges !== [] && $start <= $ranges[count($ranges) - 1][1] + 1) {
                $ranges[count($ranges) - 1][1] = $end;
            } else {
                $ranges[] = [$start, $end];
            }
        }

        $hunks = [];

        foreach ($ranges as [$start, $end]) {
            $oldStart = 1 + count(array_filter(array_slice($operations, 0, $start), static fn (array $operation): bool => $operation[0] !== '+'));
            $newStart = 1 + count(array_filter(array_slice($operations, 0, $start), static fn (array $operation): bool => $operation[0] !== '-'));
            $slice = array_slice($operations, $start, $end - $start + 1);
            $oldCount = count(array_filter($slice, static fn (array $operation): bool => $operation[0] !== '+'));
            $newCount = count(array_filter($slice, static fn (array $operation): bool => $operation[0] !== '-'));

            $hunk = ['@@ -'.($oldCount === 0 ? $oldStart - 1 : $oldStart).','.$oldCount.' +'.($newCount === 0 ? $newStart - 1 : $newStart).','.$newCount.' @@'];

            foreach ($slice as [$kind, $line]) {
                $hunk[] = $kind.$line;
            }

            $hunks[] = $hunk;
        }

        return $hunks;
    }
}
