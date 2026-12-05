<?php

declare(strict_types=1);

namespace App\Domain\Scripts;

use Opis\JsonSchema\Helper;
use stdClass;

/**
 * A template `params_schema` read the way Opis 2 reads it (compliant mode, draft 2020-12 by default), for
 * {@see SchemaReferenceGuard} and {@see SchemaWorkBudget}.
 *
 * Pointers are internal JSON Pointers (RFC 6901, `~0`/`~1` escapes, not URL-encoded). What mirrors Opis:
 * - the draft of an object is the last valid `$schema` on its path, through every object of the document;
 * - draft-06/07 objects with `$ref` apply only `$ref`; `dependencies` applies only in drafts 06/07,
 *   `dependentSchemas` and `unevaluated*` only from 2019-09, `additionalItems` not in 2020-12;
 * - `#/…` references are decoded exactly like `JsonPointer::parse()`: split on `/`, then `rawurldecode`,
 *   then `~1` → `/` and `~0` → `~` per segment (so `%2F` stays inside a segment and `%7E1` becomes `/`).
 *
 * Where Opis depends on URI resolution, this class over-approximates: a `#…` reference may resolve against the
 * document root or any enclosing `$id`, and `#name` matches every `$anchor`/`$dynamicAnchor` named so (raw or
 * URL-decoded). Unknown drafts get the union of every draft's keywords. An over-approximation can only add
 * subschemas, so it can only make the guard and the budget stricter, never miss work Opis would do.
 *
 * Everything memoized here (nodes, drafts, anchors, `$ref` targets, pattern validity) depends only on the
 * schema, never on the data, so the importer builds one document per template per import and shares it
 * between the guard and every scene's budget walk (decision 65) without hiding any work on the data.
 */
final class SchemaDocument
{
    public const string DEFAULT_DRAFT = '2020-12';

    /** `SchemaParser::DRAFT_REGEX`. */
    private const string DRAFT_REGEX = '~^https?://json-schema\.org/draft(?:/|-)(\d[0-9-]*\d)/schema#?\z~i';

    private const array KNOWN_DRAFTS = ['06', '07', '2019-09', '2020-12'];

    private const array LEGACY_DRAFTS = ['06', '07'];

    /** `JsonPointer::PATTERN` and `JsonPointer::UNESCAPED`. */
    private const string POINTER_PATTERN = '~^(?:(?<level>0|[1-9][0-9]*)(?<shift>(?:\+|-)(?:0|[1-9][0-9]*))?)?(?<pointer>(?:/[^/#]*)*)(?<fragment>#)?\z~';

    private const string POINTER_UNESCAPED = '/~([^01]|$)/';

    private const array UNSUPPORTED_KEYWORDS = ['$dynamicRef', '$recursiveRef'];

    /** @var array<string, SchemaNode|null> */
    private array $nodes = [];

    /** @var array<string, string> */
    private array $drafts = [];

    /** @var array<string, list<string>>|null anchor name → pointers, built once per document */
    private ?array $anchors = null;

    private ?string $treeProblem = null;

    /** @var array<string, list<string>|string> pointer of a `$ref` → its targets, or why it is not supported */
    private array $refTargets = [];

    /** @var array<string, bool> pattern → whether Opis accepts it */
    private array $validPatterns = [];

    /**
     * Documents built so far in this process. Only read by tests, to check the importer builds one document
     * per template per import (decision 65); nothing in the application depends on it.
     */
    private static int $created = 0;

    public function __construct(private readonly object|bool $schema)
    {
        self::$created++;
    }

    public static function createdCount(): int
    {
        return self::$created;
    }

    /**
     * The decoded schema this document reads.
     */
    public function schema(): object|bool
    {
        return $this->schema;
    }

    /**
     * Whether Opis accepts `$pattern` as a regular expression (`Helper::isValidPattern()`), memoized.
     */
    public function isValidPattern(string $pattern): bool
    {
        return $this->validPatterns[$pattern] ??= Helper::isValidPattern($pattern);
    }

    /**
     * pt_BR reason why the document cannot be analysed, found anywhere in it (not only in subschemas, since Opis
     * registers `$id` and `$anchor` on every object of the document), or null.
     */
    public function treeProblem(): ?string
    {
        $this->anchors();

        return $this->treeProblem;
    }

    /**
     * The schema object at `$pointer` as Opis applies it, or null when the value there is not an object.
     */
    public function node(string $pointer): ?SchemaNode
    {
        if (! array_key_exists($pointer, $this->nodes)) {
            $value = $this->valueAt($pointer);
            $this->nodes[$pointer] = $value instanceof stdClass ? $this->buildNode($value, $pointer) : null;
        }

        return $this->nodes[$pointer];
    }

    /**
     * Pointers a `$ref` at `$pointer` may resolve to (only objects and booleans: Opis fails on anything else),
     * or a pt_BR reason when it is not an internal reference.
     *
     * @return list<string>|string
     */
    public function refTargets(string $pointer, mixed $ref): array|string
    {
        return $this->refTargets[$pointer] ??= $this->resolveRef($pointer, $ref);
    }

    /**
     * @return list<string>|string
     */
    private function resolveRef(string $pointer, mixed $ref): array|string
    {
        if (! is_string($ref) || ! str_starts_with($ref, '#')) {
            return sprintf(
                'a referência %s não é suportada; use apenas referências internas (#, #/… ou #âncora)',
                is_string($ref) ? "«{$ref}»" : '$ref não textual',
            );
        }

        $fragment = substr($ref, 1);
        $roots = $this->resourceRoots($pointer);

        if ($fragment === '') {
            $candidates = $roots;
        } elseif (($segments = self::opisPointerSegments($fragment)) !== null) {
            $suffix = implode('', array_map(static fn (string $segment): string => self::child('', $segment), $segments));
            $candidates = array_map(static fn (string $root): string => $root.$suffix, $roots);
        } else {
            $anchors = $this->anchors();
            $candidates = [...$anchors[$fragment] ?? [], ...$anchors[rawurldecode($fragment)] ?? []];
        }

        return array_values(array_unique(array_filter($candidates, $this->isSchemaAt(...))));
    }

    /**
     * Whether the value at `$pointer` exists and is a schema (object or boolean).
     */
    public function isSchemaAt(string $pointer): bool
    {
        [$exists, $value] = $this->lookup($pointer);

        return $exists && ($value instanceof stdClass || is_bool($value));
    }

    /**
     * Value at a pointer; null when it does not exist.
     */
    public function valueAt(string $pointer): mixed
    {
        return $this->lookup($pointer)[1];
    }

    /**
     * Draft Opis uses for the object at `$pointer`: the last valid `$schema` among the objects on its path.
     */
    public function draftAt(string $pointer): string
    {
        if (isset($this->drafts[$pointer])) {
            return $this->drafts[$pointer];
        }

        $draft = self::DEFAULT_DRAFT;
        $value = $this->schema;
        $draft = self::declaredDraft($value) ?? $draft;

        foreach (self::segments($pointer) as $segment) {
            $value = self::step($value, $segment)[1];
            $draft = self::declaredDraft($value) ?? $draft;
        }

        return $this->drafts[$pointer] = $draft;
    }

    /**
     * Segments of a `#…` fragment exactly as Opis' `JsonPointer::parse()` decodes them, or null when Opis does
     * not treat the fragment as an absolute JSON Pointer (then the reference is looked up as an anchor).
     *
     * @return list<string>|null
     */
    public static function opisPointerSegments(string $fragment): ?array
    {
        if ($fragment === '' || preg_match(self::POINTER_PATTERN, $fragment, $matches) !== 1) {
            return null;
        }

        $pointer = $matches['pointer'];

        if (($pointer !== '' && preg_match(self::POINTER_UNESCAPED, $pointer) === 1)
            || $matches['level'] !== ''
            || ($matches['fragment'] ?? '') === '#') {
            return null;
        }

        // Opis: "/" is the root (no segment), not the property "".
        $rest = substr($pointer, 1);
        if ($rest === '') {
            return [];
        }

        return array_map(
            static fn (string $segment): string => str_replace('~0', '~', str_replace('~1', '/', rawurldecode($segment))),
            explode('/', $rest),
        );
    }

    public static function child(string $pointer, string $segment): string
    {
        return $pointer.'/'.str_replace(['~', '/'], ['~0', '~1'], $segment);
    }

    /**
     * @return list<string>
     */
    public static function segments(string $pointer): array
    {
        if ($pointer === '') {
            return [];
        }

        return array_map(
            static fn (string $segment): string => str_replace(['~1', '~0'], ['/', '~'], $segment),
            explode('/', substr($pointer, 1)),
        );
    }

    private function buildNode(stdClass $value, string $pointer): SchemaNode
    {
        $draft = $this->draftAt($pointer);
        $known = in_array($draft, self::KNOWN_DRAFTS, true);
        $legacy = in_array($draft, self::LEGACY_DRAFTS, true);
        $hasRef = property_exists($value, '$ref');

        $unsupported = null;
        foreach (self::UNSUPPORTED_KEYWORDS as $keyword) {
            if (property_exists($value, $keyword)) {
                $unsupported = $keyword;

                break;
            }
        }

        $unapplied = [
            ...array_values($this->mapOf($value, $pointer, '$defs')),
            ...array_values($this->mapOf($value, $pointer, 'definitions')),
            ...array_filter([$this->single($value, $pointer, 'contentSchema')], is_string(...)),
        ];

        // SchemaParser::parseSchemaObject(): before 2019-09, keywords next to `$ref` are ignored.
        if ($legacy && $hasRef) {
            return new SchemaNode(true, $value->{'$ref'}, $unsupported, [], [], [], [], null, null, null, [], [], null, 0, null, 0, null, null, $unapplied);
        }

        $sameValue = [
            ...$this->listOf($value, $pointer, 'allOf'),
            ...$this->listOf($value, $pointer, 'anyOf'),
            ...$this->listOf($value, $pointer, 'oneOf'),
            ...array_filter([$this->single($value, $pointer, 'not')], is_string(...)),
        ];

        // IfThenElseKeywordParser: `then`/`else` only apply together with `if`.
        if (property_exists($value, 'if')) {
            array_push($sameValue, ...array_filter([
                $this->single($value, $pointer, 'if'),
                $this->single($value, $pointer, 'then'),
                $this->single($value, $pointer, 'else'),
            ], is_string(...)));
        }

        /** @var array<int|string, list<string>> $dependent */
        $dependent = [];
        $dependentKeywords = array_merge($legacy ? [] : ['dependentSchemas'], $legacy || ! $known ? ['dependencies'] : []);
        foreach ($dependentKeywords as $keyword) {
            foreach ($this->mapOf($value, $pointer, $keyword) as $name => $target) {
                $dependent[$name][] = $target;
            }
        }

        $items = $value->items ?? null;
        $prefixItems = $draft === '2020-12' || ! $known ? $this->listOf($value, $pointer, 'prefixItems') : [];
        $itemsStart = $draft === '2020-12' && is_array($value->prefixItems ?? null) ? count($value->prefixItems) : 0;

        return new SchemaNode(
            hasRef: $hasRef,
            ref: $hasRef ? $value->{'$ref'} : null,
            unsupportedKeyword: $unsupported,
            sameValue: $sameValue,
            dependent: $dependent,
            properties: $this->mapOf($value, $pointer, 'properties'),
            patternProperties: $this->mapOf($value, $pointer, 'patternProperties'),
            additionalProperties: $this->single($value, $pointer, 'additionalProperties'),
            propertyNames: $this->single($value, $pointer, 'propertyNames'),
            unevaluatedProperties: $legacy ? null : $this->single($value, $pointer, 'unevaluatedProperties'),
            prefixItems: $prefixItems,
            tupleItems: is_array($items) ? $this->listOf($value, $pointer, 'items') : [],
            items: is_array($items) ? null : $this->single($value, $pointer, 'items'),
            itemsStart: $itemsStart,
            additionalItems: $draft !== '2020-12' && is_array($items) ? $this->single($value, $pointer, 'additionalItems') : null,
            additionalItemsStart: is_array($items) ? count($items) : 0,
            contains: $this->single($value, $pointer, 'contains'),
            unevaluatedItems: $legacy ? null : $this->single($value, $pointer, 'unevaluatedItems'),
            unapplied: $unapplied,
            uniqueItems: ($value->uniqueItems ?? null) === true,
            enumSize: is_array($value->enum ?? null) ? count($value->enum) : 0,
            hasConst: property_exists($value, 'const'),
            requiredCount: is_array($value->required ?? null) ? count($value->required) : 0,
            dependentRequiredCount: $this->dependentRequiredCount($value, $legacy, $known),
            objectKeyCount: $this->objectKeyCount($value, $legacy, $known),
        );
    }

    /**
     * Keys of `properties`, `dependentSchemas` and `dependentRequired` (from draft 2019-09) and `dependencies`
     * (drafts 06/07): Opis loops over each of these maps whenever the object is applied to an object value.
     */
    private function objectKeyCount(stdClass $value, bool $legacy, bool $known): int
    {
        $keywords = array_merge(
            ['properties'],
            $legacy ? [] : ['dependentSchemas', 'dependentRequired'],
            $legacy || ! $known ? ['dependencies'] : [],
        );
        $count = 0;

        foreach ($keywords as $keyword) {
            $map = $value->{$keyword} ?? null;
            $count += $map instanceof stdClass ? count(get_object_vars($map)) : 0;
        }

        return $count;
    }

    /**
     * Names listed in `dependentRequired` (from draft 2019-09) and in the list entries of `dependencies`
     * (drafts 06/07), with the same draft rules as `dependentSchemas`/`dependencies`.
     */
    private function dependentRequiredCount(stdClass $value, bool $legacy, bool $known): int
    {
        $keywords = array_merge($legacy ? [] : ['dependentRequired'], $legacy || ! $known ? ['dependencies'] : []);
        $count = 0;

        foreach ($keywords as $keyword) {
            $map = $value->{$keyword} ?? null;
            if (! $map instanceof stdClass) {
                continue;
            }

            foreach (get_object_vars($map) as $names) {
                $count += is_array($names) ? count($names) : 0;
            }
        }

        return $count;
    }

    private function single(stdClass $value, string $pointer, string $keyword): ?string
    {
        if (! property_exists($value, $keyword)) {
            return null;
        }

        $subschema = $value->{$keyword};

        return $subschema instanceof stdClass || is_bool($subschema) ? self::child($pointer, $keyword) : null;
    }

    /**
     * @return list<string>
     */
    private function listOf(stdClass $value, string $pointer, string $keyword): array
    {
        $list = $value->{$keyword} ?? null;
        if (! is_array($list)) {
            return [];
        }

        $pointers = [];
        foreach ($list as $index => $subschema) {
            if ($subschema instanceof stdClass || is_bool($subschema)) {
                $pointers[] = self::child(self::child($pointer, $keyword), (string) $index);
            }
        }

        return $pointers;
    }

    /**
     * @return array<int|string, string> key → pointer of its subschema
     */
    private function mapOf(stdClass $value, string $pointer, string $keyword): array
    {
        $map = $value->{$keyword} ?? null;
        if (! $map instanceof stdClass) {
            return [];
        }

        $pointers = [];
        foreach (get_object_vars($map) as $name => $subschema) {
            if ($subschema instanceof stdClass || is_bool($subschema)) {
                $pointers[$name] = self::child(self::child($pointer, $keyword), (string) $name);
            }
        }

        return $pointers;
    }

    /**
     * Every object on the path to `$pointer` (itself included) that declares `$id`, nearest first, then the
     * document root: the places a `#…` reference written there could be relative to.
     *
     * @return list<string>
     */
    private function resourceRoots(string $pointer): array
    {
        $roots = [];
        $current = '';
        $value = $this->schema;

        foreach (self::segments($pointer) as $segment) {
            $value = self::step($value, $segment)[1];
            $current = self::child($current, $segment);

            if ($value instanceof stdClass && property_exists($value, '$id')) {
                array_unshift($roots, $current);
            }
        }

        $roots[] = '';

        return $roots;
    }

    /**
     * Anchor name → pointers of the objects declaring it, for the whole document. Also records in
     * {@see self::$treeProblem} an `$id` with a fragment: Opis registers it as a URI that a `#…` reference
     * (even a JSON Pointer one) can hit, which this analysis does not model.
     *
     * @return array<string, list<string>>
     */
    private function anchors(): array
    {
        if ($this->anchors !== null) {
            return $this->anchors;
        }

        $this->anchors = [];
        /** @var list<array{mixed, string}> $pending */
        $pending = [[$this->schema, '']];

        while ($pending !== []) {
            [$value, $pointer] = array_pop($pending);

            if ($value instanceof stdClass) {
                foreach (['$anchor', '$dynamicAnchor'] as $keyword) {
                    if (is_string($value->{$keyword} ?? null)) {
                        $this->anchors[$value->{$keyword}][] = $pointer;
                    }
                }

                $id = $value->{'$id'} ?? null;
                if ($this->treeProblem === null && is_string($id) && str_contains($id, '#') && substr($id, strpos($id, '#') + 1) !== '') {
                    $this->treeProblem = sprintf('«$id» com fragmento («%s») não é suportado em params_schema; use «$anchor» para nomear um subschema', $id);
                }

                foreach (get_object_vars($value) as $key => $child) {
                    $pending[] = [$child, self::child($pointer, (string) $key)];
                }
            } elseif (is_array($value)) {
                foreach ($value as $index => $child) {
                    $pending[] = [$child, self::child($pointer, (string) $index)];
                }
            }
        }

        return $this->anchors;
    }

    /**
     * @return array{bool, mixed} whether the pointer exists, and its value
     */
    private function lookup(string $pointer): array
    {
        $value = $this->schema;

        foreach (self::segments($pointer) as $segment) {
            [$exists, $value] = self::step($value, $segment);
            if (! $exists) {
                return [false, null];
            }
        }

        return [true, $value];
    }

    /**
     * One step of `JsonPointer::getData()`: a property of an object, or an index of a list.
     *
     * @return array{bool, mixed}
     */
    private static function step(mixed $value, string $segment): array
    {
        if ($value instanceof stdClass && property_exists($value, $segment)) {
            return [true, $value->{$segment}];
        }

        if (is_array($value) && preg_match('/^(0|[1-9][0-9]*)$/', $segment) === 1 && array_key_exists((int) $segment, $value)) {
            return [true, $value[(int) $segment]];
        }

        return [false, null];
    }

    private static function declaredDraft(mixed $value): ?string
    {
        if ($value instanceof stdClass && is_string($value->{'$schema'} ?? null)
            && preg_match(self::DRAFT_REGEX, $value->{'$schema'}, $matches) === 1) {
            return $matches[1];
        }

        return null;
    }
}
