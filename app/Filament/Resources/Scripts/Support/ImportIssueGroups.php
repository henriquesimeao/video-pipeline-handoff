<?php

declare(strict_types=1);

namespace App\Filament\Resources\Scripts\Support;

use App\Domain\Scripts\ImportIssue;

/**
 * Groups import issues (errors or stored warnings) for display: general issues first, then one group per scene
 * (in scene order), then one group per short.
 *
 * - General: `path` null or `''`, any path outside `scenes[i]` / `shorts[i]`, and `invalid_template_schema`
 *   (shown once per template: the fix is in the Templates panel, not in the script).
 * - Scene / short: by `scene_id` / `short_id`; an item without id is labelled by its position.
 *
 * @phpstan-type Issue array{code: string, message: string, path: ?string, scene_id: ?string, short_id: ?string}
 * @phpstan-type IssueGroup array{key: string, label: string, issues: list<Issue>}
 */
final class ImportIssueGroups
{
    public const string GENERAL_LABEL = 'Gerais';

    /** Codes always shown among the general issues, even when they carry a scene id. */
    private const array GENERAL_CODES = ['invalid_template_schema'];

    /**
     * @param  iterable<ImportIssue|array<string, mixed>>  $issues
     * @return list<IssueGroup>
     */
    public static function group(iterable $issues): array
    {
        $general = [];
        $seenGeneral = [];
        /** @var array<string, array{order: int, label: string, issues: list<Issue>}> $scenes */
        $scenes = [];
        /** @var array<string, array{order: int, label: string, issues: list<Issue>}> $shorts */
        $shorts = [];

        foreach ($issues as $rawIssue) {
            $issue = self::normalize($rawIssue);
            $path = $issue['path'];

            if (in_array($issue['code'], self::GENERAL_CODES, true)) {
                $fingerprint = $issue['code']."\0".$issue['message'];
                if (! isset($seenGeneral[$fingerprint])) {
                    $seenGeneral[$fingerprint] = true;
                    $general[] = $issue;
                }

                continue;
            }

            if ($path !== null && preg_match('#^/scenes/(\d+)(?:/|$)#', $path, $matches) === 1) {
                self::add($scenes, (int) $matches[1], $issue['scene_id'], 'Cena', 'scene_id', $issue);

                continue;
            }

            if ($path !== null && preg_match('#^/shorts/(\d+)(?:/|$)#', $path, $matches) === 1) {
                self::add($shorts, (int) $matches[1], $issue['short_id'], 'Short', 'short_id', $issue);

                continue;
            }

            $general[] = $issue;
        }

        $groups = $general === [] ? [] : [['key' => 'general', 'label' => self::GENERAL_LABEL, 'issues' => $general]];

        foreach (['scene' => $scenes, 'short' => $shorts] as $kind => $items) {
            uasort($items, static fn (array $a, array $b): int => $a['order'] <=> $b['order']);

            foreach ($items as $key => $item) {
                $groups[] = ['key' => "{$kind}:{$key}", 'label' => $item['label'], 'issues' => $item['issues']];
            }
        }

        return $groups;
    }

    /**
     * Where an issue is, for a flat list: "Cena s004", "Short sh01" or "Gerais".
     *
     * @param  ImportIssue|array<string, mixed>  $issue
     */
    public static function locationOf(ImportIssue|array $issue): string
    {
        return self::group([$issue])[0]['label'] ?? self::GENERAL_LABEL;
    }

    /**
     * @param  array<string, array{order: int, label: string, issues: list<Issue>}>  $items
     * @param  Issue  $issue
     */
    private static function add(array &$items, int $index, ?string $id, string $noun, string $idField, array $issue): void
    {
        $key = $id ?? '#'.$index;

        $items[$key] ??= [
            'order' => $index,
            'label' => $id !== null ? "{$noun} {$id}" : sprintf('%s nº %d (sem %s)', $noun, $index + 1, $idField),
            'issues' => [],
        ];

        $items[$key]['order'] = min($items[$key]['order'], $index);
        $items[$key]['issues'][] = $issue;
    }

    /**
     * @param  ImportIssue|array<string, mixed>  $issue
     * @return Issue
     */
    private static function normalize(ImportIssue|array $issue): array
    {
        $issue = $issue instanceof ImportIssue ? $issue->toArray() : $issue;

        $string = static fn (string $key): ?string => isset($issue[$key]) && is_scalar($issue[$key]) && (string) $issue[$key] !== ''
            ? (string) $issue[$key]
            : null;

        return [
            'code' => $string('code') ?? '',
            'message' => $string('message') ?? '',
            'path' => $string('path'),
            'scene_id' => $string('scene_id'),
            'short_id' => $string('short_id'),
        ];
    }
}
