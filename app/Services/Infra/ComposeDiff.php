<?php

// ComposeDiff.php — Compares two stack YAML files service by service, without exposing their values.
//
// exports: ComposeDiff | ComposeDiff::compare(string $current, string $next): array
// used_by: app/Services/Infra/InfrastructureProvisioner.php
//         tests/Unit/ComposeDiffTest.php
// rules:   The YAML contains passwords: return names only, never a line or a value.
//          Reads the two-space layout written by ComposeTemplate; symfony/yaml is a dev dependency, not in production.
//          A formatting difference counts as a change: better to announce one restart too many than to hide one.
// agent:   claude-fable-5-2 | anthropic | 2026-12-16 | s_20261216_preview | Preview before «Aggiorna stack»

namespace App\Services\Infra;

class ComposeDiff
{
    /**
     * @return array{services: list<array{key: string, status: string, parts: list<string>}>, shared: list<string>}
     */
    public function compare(string $current, string $next): array
    {
        $before = $this->sections($current);
        $after = $this->sections($next);

        $services = [];
        $old = $this->children($before['services'] ?? [], 2);
        $new = $this->children($after['services'] ?? [], 2);

        foreach (array_keys($old + $new) as $key) {
            $parts = isset($old[$key], $new[$key]) ? $this->changedKeys($old[$key], $new[$key], 4) : [];

            $services[] = [
                'key' => (string) $key,
                'status' => match (true) {
                    ! isset($old[$key]) => 'added',
                    ! isset($new[$key]) => 'removed',
                    $old[$key] !== $new[$key] => 'changed',
                    default => 'unchanged',
                },
                'parts' => $parts,
            ];
        }

        unset($before['services'], $after['services']);

        return [
            'services' => $services,
            'shared' => array_values(array_filter(
                array_map('strval', array_keys($before + $after)),
                fn (string $key): bool => ($before[$key] ?? null) !== ($after[$key] ?? null),
            )),
        ];
    }

    /**
     * @param  list<string>  $old
     * @param  list<string>  $new
     * @return list<string>
     */
    private function changedKeys(array $old, array $new, int $indent): array
    {
        $before = $this->children($old, $indent);
        $after = $this->children($new, $indent);

        return array_values(array_filter(
            array_map('strval', array_keys($before + $after)),
            fn (string $key): bool => ($before[$key] ?? null) !== ($after[$key] ?? null),
        ));
    }

    /**
     * @return array<string, list<string>>
     */
    private function sections(string $yaml): array
    {
        $lines = array_filter(
            array_map('rtrim', preg_split("/\r\n|\n|\r/", $yaml) ?: []),
            fn (string $line): bool => $line !== '',
        );

        return $this->children(array_values($lines), 0);
    }

    /**
     * Split the lines into blocks: each block starts at a key written exactly at the given indentation.
     *
     * @param  list<string>  $lines
     * @return array<string, list<string>>
     */
    private function children(array $lines, int $indent): array
    {
        $blocks = [];
        $key = null;

        foreach ($lines as $line) {
            if (preg_match('/^ {'.$indent.'}([A-Za-z0-9_.-]+):(.*)$/', $line, $matches) === 1) {
                $key = $matches[1];
                $blocks[$key] = [trim($matches[2])];
            } elseif ($key !== null && preg_match('/^ {0,'.$indent.'}#/', $line) !== 1) {
                $blocks[$key][] = $line;
            }
        }

        return $blocks;
    }
}
