<?php

declare(strict_types=1);

namespace App\Domain\Scripts;

/**
 * The subschemas of one schema object, as Opis applies them (compliant mode, the object's draft).
 *
 * Every pointer is an internal JSON Pointer (RFC 6901, not URL-encoded) into the schema document, built by
 * {@see SchemaDocument}. Only subschemas that are objects or booleans are listed: any other value makes Opis
 * reject the schema when it parses that keyword.
 */
final readonly class SchemaNode
{
    /**
     * @param  bool  $hasRef  the object has a `$ref` keyword (its targets come from {@see SchemaDocument::refTargets()})
     * @param  list<string>  $sameValue  `allOf`, `anyOf`, `oneOf`, `not`, `if`/`then`/`else`: applied to the same value
     * @param  array<int|string, list<string>>  $dependent  property → schemas applied to the same object when it has the property
     *                                                      (`dependentSchemas`; `dependencies` before draft 2019-09)
     * @param  array<int|string, string>  $properties  property name → schema
     * @param  array<int|string, string>  $patternProperties  regular expression → schema
     * @param  list<string>  $prefixItems  `prefixItems` (draft 2020-12): schema of each leading item
     * @param  list<string>  $tupleItems  `items` as a list (drafts before 2020-12): schema of each leading item
     * @param  int  $itemsStart  first index `items` (as a schema) applies to
     * @param  int  $additionalItemsStart  first index `additionalItems` applies to
     * @param  list<string>  $unapplied  `$defs`, `definitions`, `contentSchema`: never applied by their position,
     *                                   only reachable through `$ref`
     * @param  bool  $uniqueItems  `uniqueItems: true` (Opis compares every pair of items)
     * @param  int  $enumSize  entries of `enum` (Opis compares the value with each entry of its type)
     * @param  bool  $hasConst  the object has `const`
     * @param  int  $requiredCount  names in `required`
     * @param  int  $dependentRequiredCount  names listed in `dependentRequired` (and in the list form of
     *                                       `dependencies` before draft 2019-09)
     */
    public function __construct(
        public bool $hasRef,
        public mixed $ref,
        public ?string $unsupportedKeyword,
        public array $sameValue,
        public array $dependent,
        public array $properties,
        public array $patternProperties,
        public ?string $additionalProperties,
        public ?string $propertyNames,
        public ?string $unevaluatedProperties,
        public array $prefixItems,
        public array $tupleItems,
        public ?string $items,
        public int $itemsStart,
        public ?string $additionalItems,
        public int $additionalItemsStart,
        public ?string $contains,
        public ?string $unevaluatedItems,
        public array $unapplied,
        public bool $uniqueItems = false,
        public int $enumSize = 0,
        public bool $hasConst = false,
        public int $requiredCount = 0,
        public int $dependentRequiredCount = 0,
    ) {}

    /**
     * Pointers of the subschemas applied to the same value, except the `$ref` targets.
     *
     * @return list<string>
     */
    public function sameValueSubschemas(): array
    {
        $pointers = $this->sameValue;
        foreach ($this->dependent as $targets) {
            array_push($pointers, ...$targets);
        }

        return $pointers;
    }

    /**
     * Pointers of the subschemas applied to parts of the value (properties, property names, items), plus the
     * ones only reachable through `$ref`.
     *
     * @return list<string>
     */
    public function otherSubschemas(): array
    {
        return [
            ...array_values($this->properties),
            ...array_values($this->patternProperties),
            ...$this->prefixItems,
            ...$this->tupleItems,
            ...array_values(array_filter([
                $this->additionalProperties,
                $this->propertyNames,
                $this->unevaluatedProperties,
                $this->items,
                $this->additionalItems,
                $this->contains,
                $this->unevaluatedItems,
            ], is_string(...))),
            ...$this->unapplied,
        ];
    }
}
