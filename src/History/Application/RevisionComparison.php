<?php

declare(strict_types=1);

namespace Cms89\Cms\History\Application;

use Cms89\Cms\Content\Contracts\DocumentFormat;
use Cms89\Cms\Content\Contracts\SeoMetadata;
use Cms89\Cms\Content\Contracts\SidebarPreference;
use Cms89\Cms\Shared\JsonValue;

final readonly class RevisionComparison
{
    public function __construct(private DocumentFormat $documents)
    {
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    public function summary(array $before, array $after): string
    {
        $before = $this->summaryValues($before);
        $after = $this->summaryValues($after);
        $labels = [
            'title' => 'Title', 'document' => 'Content', 'excerpt' => 'Excerpt', 'slug' => 'Slug',
            'featuredImage' => 'Featured image', 'taxonomyIds' => 'Topics', 'reading' => 'Reading options',
            'seo' => 'SEO', 'sidebar' => 'Sidebar', 'showTitle' => 'Title visibility', 'showDate' => 'Date visibility',
        ];
        $changes = [];
        foreach ($labels as $key => $label) {
            $changed = 'seo' === $key
                ? !SeoMetadata::matches($before['seo'] ?? [], $after['seo'] ?? [])
                : !JsonValue::equals($before[$key] ?? null, $after[$key] ?? null);
            if ($changed) {
                $changes[] = $label;
            }
        }

        return [] === $changes ? 'No content edits' : implode(', ', array_slice($changes, 0, 2)).(count($changes) > 2 ? ' +'.(count($changes) - 2) : '');
    }

    /**
     * Compare the same effective settings shown in the field comparison for older saves.
     *
     * @param array<string, mixed> $snapshot
     *
     * @return array<string, mixed>
     */
    private function summaryValues(array $snapshot): array
    {
        $snapshot['sidebar'] = SidebarPreference::areas($snapshot['sidebar'] ?? []);
        $snapshot['reading'] = [
            'seriesId' => $snapshot['reading']['seriesId'] ?? null,
            'showToc' => $snapshot['reading']['showToc'] ?? false,
        ];
        $snapshot['showTitle'] ??= true;
        $snapshot['showDate'] ??= true;

        return $snapshot;
    }

    /**
     * @param array<string, mixed>                 $before
     * @param array<string, mixed>                 $after
     * @param array<string, array<string, string>> $valueLabels
     *
     * @return list<array{label: string, before: string, after: string, changed: bool, parts?: list<array{kind: string, text: string}>}>
     */
    public function highlighted(array $before, array $after, array $valueLabels): array
    {
        [$fields, $separator] = $this->project($before, $after, $valueLabels);
        foreach ($fields as $index => $field) {
            if ($field['changed']) {
                $fields[$index]['parts'] = TextChanges::between(
                    $field['before'], $field['after'], 'Content' === $field['label'] ? $separator : null,
                );
            }
        }

        return $fields;
    }

    /**
     * @param list<array{label: string, before: string, after: string, changed: bool, parts?: list<array{kind: string, text: string}>}> $fields
     *
     * @return list<array{label: string, before: string, after: string, changed: bool, parts?: list<array{kind: string, text: string}>}>
     */
    public function reversed(array $fields): array
    {
        foreach ($fields as $index => $field) {
            $fields[$index]['before'] = $field['after'];
            $fields[$index]['after'] = $field['before'];
            if (isset($field['parts'])) {
                $fields[$index]['parts'] = TextChanges::reversed($field['parts']);
            }
        }

        return $fields;
    }

    /**
     * @param array<string, mixed>                 $before
     * @param array<string, mixed>                 $after
     * @param array<string, array<string, string>> $valueLabels
     *
     * @return list<array{label: string, before: string, after: string, changed: bool}>
     */
    public function compare(array $before, array $after, array $valueLabels = []): array
    {
        return $this->project($before, $after, $valueLabels)[0];
    }

    /**
     * @param array<string, mixed>                 $before
     * @param array<string, mixed>                 $after
     * @param array<string, array<string, string>> $valueLabels
     *
     * @return array{list<array{label: string, before: string, after: string, changed: bool}>, ?string}
     */
    private function project(array $before, array $after, array $valueLabels): array
    {
        $separator = null;
        if (array_key_exists('sidebar', $before) || array_key_exists('sidebar', $after)) {
            $before['sidebar'] ??= [];
            $after['sidebar'] ??= [];
        }
        if (SeoMetadata::matches($before['seo'] ?? [], $after['seo'] ?? [])) {
            $after['seo'] = $before['seo'] ?? [];
        }
        // A restore can introduce just one of several identically named entries.
        // Show its slug even when the other side has no assignment.
        $ids = array_unique([...($before['taxonomyIds'] ?? []), ...($after['taxonomyIds'] ?? [])]);
        $labels = [];
        foreach ($ids as $id) {
            $labels[$id] = $valueLabels['taxonomyIds'][$id] ?? 'Unavailable topic ('.substr($id, 0, 8).')';
            if (isset($valueLabels['taxonomySlugs'][$id])) {
                $labels[$id] .= ' ('.$valueLabels['taxonomySlugs'][$id].')';
            }
        }
        if (count(array_unique($labels)) !== count($labels)) {
            foreach ($labels as $id => $label) {
                $labels[$id] = $label.' ('.$id.')';
            }
        }
        $valueLabels['taxonomyIds'] = $labels;
        [$oldLayout, $newLayout] = $this->layouts($before['document'], $after['document']);
        $left = $this->fields($before, $valueLabels, $oldLayout);
        $right = $this->fields($after, $valueLabels, $newLayout);
        // Compare block boundaries even when an unrelated text edit changes the flattened content.
        if ($before['document'] !== $after['document']) {
            $oldBlocks = $this->textBlocks($before['document']);
            $newBlocks = $this->textBlocks($after['document']);
            if ($oldBlocks !== $newBlocks && ($left['Content'] === $right['Content']
                || $this->hasMultilineBlock($oldBlocks) || $this->hasMultilineBlock($newBlocks))) {
                // Keep source indentation intact. A stable boundary lets unchanged blocks
                // align even when an insertion shifts every subsequent block.
                $boundary = '── Block ──';
                $lines = array_flip(explode("\n", implode("\n", [...$oldBlocks, ...$newBlocks])));
                while (isset($lines[$boundary])) {
                    $boundary .= '─';
                }
                $separator = "\n".$boundary."\n";
                $left['Content'] = implode($separator, $oldBlocks);
                $right['Content'] = implode($separator, $newBlocks);
            }
        }
        $oldSeries = $before['reading']['seriesId'] ?? null;
        $newSeries = $after['reading']['seriesId'] ?? null;
        if ($oldSeries !== $newSeries && ($left['Series'] ?? null) === ($right['Series'] ?? null)) {
            // Different series may share a title, including the literal title "None".
            if (null !== $oldSeries) {
                $left['Series'] .= ' ('.$oldSeries.')';
            }
            if (null !== $newSeries) {
                $right['Series'] .= ' ('.$newSeries.')';
            }
        }
        $rows = [];
        foreach (array_unique([...array_keys($left), ...array_keys($right)]) as $label) {
            $rows[] = [
                'label' => $label, 'before' => $left[$label] ?? '', 'after' => $right[$label] ?? '',
                'changed' => match ($label) {
                    'Categories and tags' => ($before['taxonomyIds'] ?? []) !== ($after['taxonomyIds'] ?? []),
                    'SEO and sharing' => !SeoMetadata::matches($before['seo'] ?? [], $after['seo'] ?? []),
                    default => ($left[$label] ?? '') !== ($right[$label] ?? ''),
                },
            ];
        }

        return [$rows, $separator];
    }

    /**
     * @param array<string, mixed>                 $snapshot
     * @param array<string, array<string, string>> $valueLabels
     *
     * @return array<string, string>
     */
    private function fields(array $snapshot, array $valueLabels, string $layout): array
    {
        $fields = [
            'Title' => $snapshot['title'] ?? '',
            'Slug' => $snapshot['slug'] ?? '',
            'Content' => $this->documents->plainText($snapshot['document']),
            'Block layout and formatting' => $layout,
            'Show title' => ($snapshot['showTitle'] ?? true) ? 'Yes' : 'No',
            'Show publication date' => ($snapshot['showDate'] ?? true) ? 'Yes' : 'No',
        ];
        if (array_key_exists('excerpt', $snapshot)) {
            $seriesId = $snapshot['reading']['seriesId'] ?? null;
            $fields['Series'] = null === $seriesId ? 'None' : ($valueLabels['series'][$seriesId] ?? 'Unavailable series ('.substr($seriesId, 0, 8).')');
            if (null !== $seriesId && isset($valueLabels['seriesSlugs'][$seriesId])) {
                $fields['Series'] .= ' ('.$valueLabels['seriesSlugs'][$seriesId].')';
            }
            $fields['Show table of contents'] = ($snapshot['reading']['showToc'] ?? false) ? 'Yes' : 'No';
            $fields['Excerpt'] = $snapshot['excerpt'];
            $fields['Featured image'] = null === ($snapshot['featuredImage'] ?? null) ? 'None' : $this->describe($snapshot['featuredImage']);
            $fields['Categories and tags'] = implode("\n", array_map(
                static fn (string $id): string => $valueLabels['taxonomyIds'][$id] ?? 'Unavailable topic ('.substr($id, 0, 8).')',
                $snapshot['taxonomyIds'] ?? [],
            ));
        }
        if (array_key_exists('sidebar', $snapshot)) {
            $lines = [];
            foreach (SidebarPreference::areas($snapshot['sidebar']) as $area => $choice) {
                $lines[] = $this->label($area).' ('.$choice['theme'].'): '.('none' === $choice['mode']
                    ? 'No sidebar' : 'Reusable variation ('.$choice['variationId'].')');
            }
            $fields['Page sidebar'] = [] === $lines ? 'Site default' : implode("\n", $lines);
        }
        $fields['SEO and sharing'] = $this->describe($snapshot['seo'] ?? []);

        return $fields;
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return list<string>
     */
    private function textBlocks(array $document): array
    {
        $blocks = [];
        $visit = function (array $node) use (&$visit, &$blocks): void {
            // Attribute-backed leaves use the same captions, titles and fallbacks
            // as the ordinary plain-text view, including inside nested containers.
            if (in_array($node['type'], ['image', 'gallery', 'file', 'video', 'button', 'linkCard', 'embed'], true)) {
                $blocks[] = $this->documents->plainText(['version' => 1, 'type' => 'doc', 'content' => [$node]]);

                return;
            }
            $text = '';
            foreach ($node['content'] ?? [] as $child) {
                if ('text' === $child['type']) {
                    $text .= $child['text'];
                } elseif ('hardBreak' === $child['type']) {
                    $text .= "\n";
                } else {
                    $visit($child);
                }
            }
            if ('' !== $text || in_array($node['type'], ['paragraph', 'heading', 'codeBlock', 'mermaid', 'accordionSummary'], true)) {
                $blocks[] = $text;
            }
        };
        $visit($document);

        return $blocks;
    }

    /** @param list<string> $blocks */
    private function hasMultilineBlock(array $blocks): bool
    {
        return array_any($blocks, static fn (string $text): bool => str_contains($text, "\n"));
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     *
     * @return array{string, string}
     */
    private function layouts(array $before, array $after): array
    {
        [$left, $oldBlocks, $oldRuns] = $this->layout($before);
        if ($before === $after) {
            $layout = implode("\n", $left);

            return [$layout, $layout];
        }
        [$right, $newBlocks, $newRuns] = $this->layout($after);
        if ($oldRuns && $newRuns && $oldBlocks !== $newBlocks) {
            // Project both sets of marks onto the same retained text. A replacement
            // inside a mark can change length, but extending a link over surviving
            // text must still be visible, even when another paragraph also changed.
            $parts = TextChanges::inlineChanges($oldBlocks, $newBlocks);
            $oldCoverage = $this->coverage($oldRuns, $parts, 'added');
            $newCoverage = $this->coverage($newRuns, $parts, 'removed');
            $newByLine = array_column($newRuns, null, 'line');
            foreach ($oldRuns as $run) {
                $line = $run['line'];
                $peer = $newByLine[$line] ?? null;
                if (null === $peer || $run['block'] !== $peer['block'] || $run['span'] !== $peer['span']
                    || $run['style'] !== $peer['style'] || $left[$line] === $right[$line]
                    || ($oldCoverage[$line] ?? []) !== ($newCoverage[$line] ?? [])) {
                    continue;
                }
                // A replaced token has no retained word coverage. If a mark
                // cuts through it, keep the exact range instead of assuming
                // the whole replacement inherited the same formatting.
                if (($run['partial'] || $peer['partial']) && $run['text'] !== $peer['text']
                    || ($run['partial'] && $peer['partial'] && !isset($oldCoverage[$line]))) {
                    continue;
                }
                $label = $run['text'] === $peer['text'] ? '“'.str_replace("\n", '↵', $run['text']).'”' : 'span '.$run['span'];
                $left[$line] = $run['prefix'].$label.'): '.$run['style'];
                $right[$line] = $peer['prefix'].$label.'): '.$peer['style'];
            }
        }

        return [implode("\n", $left), implode("\n", $right)];
    }

    /**
     * Intersect ordered mark ranges with aligned grapheme runs in one pass.
     * Byte offsets are relative to the shared part, never to the edited text.
     *
     * @param array<int, array{line: int, text: string, ...}> $runs
     * @param list<array{kind: string, text: string}>         $parts
     *
     * @return array<int, array<int, array{int, int}>>
     */
    private function coverage(array $runs, array $parts, string $skip): array
    {
        $starts = array_keys($runs);
        $cursor = $offset = 0;
        $coverage = [];
        foreach ($parts as $index => $part) {
            if ($skip === $part['kind']) {
                continue;
            }
            $end = $offset + strlen($part['text']);
            while (isset($starts[$cursor]) && $starts[$cursor] < $end) {
                $start = $starts[$cursor];
                $run = $runs[$start];
                $stop = $start + strlen($run['text']);
                if ('same' === $part['kind']) {
                    $coverage[$run['line']][$index] = [max(0, $start - $offset), min($end, $stop) - $offset];
                }
                if ($stop > $end) {
                    break;
                }
                ++$cursor;
            }
            $offset = $end;
        }

        return $coverage;
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return array{list<string>, list<string>, array<int, array{block: int, span: int, partial: bool, line: int, text: string, style: string, prefix: string}>}
     */
    private function layout(array $document): array
    {
        $lines = $blocks = $runs = [];
        $bytes = 0;
        $visit = function (array $node, int $depth = 0) use (&$visit, &$lines, &$blocks, &$runs, &$bytes): void {
            if ('doc' !== $node['type']) {
                $description = $this->label($node['type']);
                if ('dynamicBlock' === $node['type']) {
                    $description = $this->label($node['attrs']['name'] ?? 'Live content');
                }
                if ([] !== ($node['attrs'] ?? [])) {
                    $description .= "\n".$this->describe($node['attrs']);
                }
                $lines[] = str_repeat('  ', $depth).$description;
            }
            $blockLine = count($lines);
            $block = '';
            $offset = 0;
            $span = 0;
            $lineNumber = 1;
            $children = $node['content'] ?? [];
            foreach ($children as $index => $child) {
                if ('text' !== $child['type']) {
                    $visit($child, $depth + 1);
                    if ('hardBreak' === $child['type']) {
                        // Literal newlines collapse in HTML. Record which line ends in a real break.
                        $lines[array_key_last($lines)] .= ' (line '.$lineNumber++.')';
                        ++$offset;
                        $block .= "\n";
                    }
                    continue;
                }
                $lineNumber += substr_count($child['text'], "\n");
                $start = $offset + 1;
                $offset += grapheme_strlen($child['text']);
                if ([] !== ($child['marks'] ?? [])) {
                    $position = sprintf('block characters %d-%d', $start, $offset);
                    $style = implode(', ', array_map(
                        fn (array $mark): string => $this->label($mark['type']).([] !== ($mark['attrs'] ?? []) ? ' ('.$this->describe($mark['attrs']).')' : ''),
                        $child['marks'],
                    ));
                    $prefix = str_repeat('  ', $depth + 1).'Text styling (';
                    $runs[$bytes + strlen($block)] = [
                        'block' => $blockLine, 'span' => ++$span, 'line' => count($lines),
                        'partial' => $this->insideWord($children[$index - 1]['text'] ?? '', $child['text'])
                            || $this->insideWord($child['text'], $children[$index + 1]['text'] ?? ''),
                        'text' => $child['text'], 'style' => $style, 'prefix' => $prefix,
                    ];
                    // A different word can occupy exactly the same styled range.
                    $position .= ', “'.str_replace("\n", '↵', $child['text']).'”';
                    $lines[] = $prefix.$position.'): '.$style;
                }
                $block .= $child['text'];
            }
            if ($span > 0) {
                $blocks[] = $block."\n";
                $bytes += strlen($block) + 1;
            }
        };
        $visit($document);

        return [$lines, $blocks, $runs];
    }

    private function insideWord(string $left, string $right): bool
    {
        return 1 === preg_match('/[\p{L}\p{N}\p{M}_]\z/u', $left)
            && 1 === preg_match('/\A[\p{L}\p{N}\p{M}_]/u', $right);
    }

    /** @param array<array-key, mixed> $values */
    private function describe(array $values): string
    {
        // Database JSON objects can arrive in a different key order. Preserve list positions.
        if (!array_is_list($values)) {
            ksort($values);
        }
        $parts = [];
        foreach ($values as $key => $value) {
            $label = is_string($key) ? $this->label($key).': ' : '';
            $text = match (true) {
                is_bool($value) => $value ? 'Yes' : 'No',
                is_array($value) => $this->describe($value),
                null === $value => 'None',
                // Indent continuation lines so literal field names cannot mimic sibling settings.
                default => str_replace("\n", "\n    ", (string) $value),
            };
            if ('' !== $text) {
                $parts[] = $label.$text;
            }
        }

        return implode("\n", $parts);
    }

    private function label(string $value): string
    {
        return ucfirst(str_replace(['.', '_'], ' ', preg_replace('/([a-z])([A-Z])/', '$1 $2', $value)));
    }
}
