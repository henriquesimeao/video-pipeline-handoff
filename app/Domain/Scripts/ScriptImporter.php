<?php

declare(strict_types=1);

namespace App\Domain\Scripts;

use App\Enums\CharacterKind;
use App\Enums\Renderer;
use App\Models\Animation;
use App\Models\Channel;
use App\Models\Character;
use App\Models\Script;
use App\Models\ScriptRevision;
use App\Models\Template;
use Closure;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use JsonException;
use Opis\JsonSchema\Exceptions\SchemaException;
use PDOException;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * Imports an approved script (JSON, contract `docs/contracts/script.schema.v1.json`) as a new script or as a
 * new revision of an existing one.
 *
 * Stages: parse (including the size caps of decision 65) → schema → business rules (errors) → warnings →
 * persist. Each stage collects all of its issues and the import stops after the first stage with errors;
 * nothing is persisted unless there are no errors. Business rules: decisions 25, 26, 34, 35 and 36.
 *
 * Template params (decisions 46, 47, 62 and 65): each template is decoded, guarded and compiled once per
 * import; one work budget covers every scene; while the budget walk and Opis run, `pcre.backtrack_limit` is
 * lowered to 10 000, so a template `pattern` that would backtrack more fails to match: the value is reported
 * invalid (Opis' behaviour for a failed `preg_match`) instead of taking seconds.
 *
 * A `lottie` template scene whose params are valid must also name an animation of the library that resolves for the
 * channel (its own, or a global one): otherwise the import is blocked with `unknown_animation` (decision 107), also
 * when `params.animation` is missing (a channel `lottie` template may not require it). A script whose effective
 * renderer is Remotion and that has `lottie` scenes gets the warning `lottie_scene_needs_hyperframes`.
 */
final class ScriptImporter
{
    use DetectsConcurrencyErrors;

    private const float DURATION_TOLERANCE = 0.2;

    private const string UTF8_BOM = "\u{FEFF}";

    /** Attempts of the persist transaction: deadlocks (1213) and lock wait timeouts (1205) are retried. */
    private const int TRANSACTION_ATTEMPTS = 3;

    private const string CHECKSUM_UNIQUE_INDEX = 'script_revisions_checksum_unique';

    private const string REVISION_UNIQUE_INDEX = 'script_revisions_script_id_revision_unique';

    /**
     * Issue code for each JSON Schema keyword of the contract; any other keyword → `schema_invalid`.
     *
     * @var array<string, string>
     */
    private const array SCHEMA_CODES = [
        'required' => 'schema_required',
        'additionalProperties' => 'schema_additional_properties',
        'pattern' => 'schema_pattern',
        'enum' => 'schema_enum',
        'const' => 'schema_const',
        'type' => 'schema_type',
        'minLength' => 'schema_min_length',
        'maxLength' => 'schema_max_length',
        'minimum' => 'schema_minimum',
        'maximum' => 'schema_maximum',
        'format' => 'schema_format',
        'uniqueItems' => 'schema_unique_items',
        'minItems' => 'schema_min_items',
        'maxItems' => 'schema_max_items',
    ];

    /** Default of `pipeline.template_schema.max_applications`: work units per import (decisions 47, 62 and 65). */
    private const int DEFAULT_MAX_WORK_UNITS = 1_000_000;

    /**
     * Size caps checked right after parsing, before the contract (decision 65): `uniqueItems` without
     * `maxItems` in contract v1 compares every pair, so a huge list would make the contract validation slow.
     * Field label → [JSON path of the list, with `*` for every index of a parent list; maximum items].
     *
     * @var array<string, array{list<string>, int}>
     */
    private const array MAX_ITEMS = [
        'scenes' => [['scenes'], 1000],
        'seo.tags' => [['seo', 'tags'], 100],
        'source_ids' => [['scenes', '*', 'source_ids'], 50],
        'scene_ids' => [['shorts', '*', 'scene_ids'], 200],
    ];

    /** `pcre.backtrack_limit` while template params are validated (walker and Opis, decision 65). */
    private const string TEMPLATE_BACKTRACK_LIMIT = '10000';

    public function __construct(
        private readonly JsonSchemaValidator $validator,
        private readonly SchemaReferenceGuard $referenceGuard,
        private readonly SchemaWorkBudget $workBudget,
    ) {}

    public function import(string $json): ImportResult
    {
        // Some Windows editors save UTF-8 with a byte order mark, which json_decode rejects.
        if (str_starts_with($json, self::UTF8_BOM)) {
            $json = substr($json, strlen(self::UTF8_BOM));
        }

        try {
            $document = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            return ImportResult::failed([
                new ImportIssue('invalid_json', sprintf('JSON inválido: %s.', $exception->getMessage())),
            ]);
        }

        if (! $document instanceof stdClass) {
            return ImportResult::failed([
                new ImportIssue('root_not_object', 'O JSON deve ser um objeto ({ ... }) com os campos do roteiro.'),
            ]);
        }

        /** @var array<string, mixed> $data */
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        $errors = $this->tooManyItems($document, $data);
        if ($errors !== []) {
            return ImportResult::failed($errors);
        }

        // `1e400` decodes to INF, which the checksum cannot encode and the schema cannot compare.
        $errors = $this->nonFiniteNumbers($document, [], $data);
        if ($errors !== []) {
            return ImportResult::failed($errors);
        }

        $schema = $this->contractSchemaFor($data);
        if ($schema instanceof ImportIssue) {
            return ImportResult::failed([$schema]);
        }

        $errors = $this->schemaErrors($document, $schema, $data);
        if ($errors !== []) {
            return ImportResult::failed($errors);
        }

        $channel = Channel::query()->find($data['channel_id']);
        $existingScript = isset($data['script_id']) ? Script::query()->find($data['script_id']) : null;
        $checksum = ScriptChecksum::forJson($json);

        $errors = $this->businessErrors($document, $data, $channel, $existingScript, $checksum);
        if ($errors !== [] || $channel === null) {
            return ImportResult::failed($errors);
        }

        $warnings = $this->warnings($data, $channel);

        try {
            return DB::transaction(
                fn (): ImportResult => $this->persist($document, $data, $channel, $existingScript, $checksum, $warnings),
                self::TRANSACTION_ATTEMPTS,
            );
        } catch (UniqueConstraintViolationException $exception) {
            return ImportResult::failed([$this->conflictIssue($exception, $data, $checksum)]);
        } catch (PDOException $exception) {
            // Deadlock or lock wait timeout on every attempt (nested in an outer transaction, Laravel does not
            // retry and throws a DeadlockException instead).
            if (! $this->causedByConcurrencyError($exception)) {
                throw $exception;
            }

            return ImportResult::failed([$this->importConflict($data)]);
        }
    }

    /**
     * One `too_many_items` error per list over its cap ({@see self::MAX_ITEMS}). Only JSON lists count; any other
     * type is left to the contract.
     *
     * @param  array<string, mixed>  $data
     * @return list<ImportIssue>
     */
    private function tooManyItems(stdClass $document, array $data): array
    {
        $errors = [];

        foreach (self::MAX_ITEMS as $field => [$path, $max]) {
            foreach ($this->listsAt($document, $path, []) as [$listPath, $count]) {
                if ($count > $max) {
                    $errors[] = $this->issue(
                        'too_many_items',
                        sprintf('«%s» tem %d itens; o máximo é %d.', $field, $count, $max),
                        $listPath,
                        $data,
                    );
                }
            }
        }

        return $errors;
    }

    /**
     * Lists found at `$path` (`*` = every index of a list), with their concrete path and item count.
     *
     * @param  list<string>  $path
     * @param  list<string|int>  $prefix
     * @return list<array{list<string|int>, int}>
     */
    private function listsAt(mixed $value, array $path, array $prefix): array
    {
        if ($path === []) {
            return is_array($value) ? [[$prefix, count($value)]] : [];
        }

        $segment = array_shift($path);

        if ($segment === '*') {
            if (! is_array($value)) {
                return [];
            }

            $found = [];
            foreach ($value as $index => $item) {
                array_push($found, ...$this->listsAt($item, $path, [...$prefix, (int) $index]));
            }

            return $found;
        }

        if (! $value instanceof stdClass || ! property_exists($value, $segment)) {
            return [];
        }

        return $this->listsAt($value->{$segment}, $path, [...$prefix, $segment]);
    }

    /**
     * One `invalid_number` error per number outside the float range (decoded as ±INF).
     *
     * @param  list<string|int>  $path
     * @param  array<string, mixed>  $data
     * @return list<ImportIssue>
     */
    private function nonFiniteNumbers(mixed $value, array $path, array $data): array
    {
        if (is_float($value)) {
            if (is_finite($value)) {
                return [];
            }

            $pointer = SchemaViolation::pointerFor($path);

            return [$this->issue('invalid_number', sprintf('Número fora do intervalo suportado em %s.', $pointer), $path, $data)];
        }

        $children = match (true) {
            $value instanceof stdClass => get_object_vars($value),
            is_array($value) => $value,
            default => [],
        };

        $errors = [];
        foreach ($children as $key => $child) {
            array_push($errors, ...$this->nonFiniteNumbers($child, [...$path, is_array($value) ? (int) $key : (string) $key], $data));
        }

        return $errors;
    }

    /**
     * Contract schema for the major of `schema_version`. When the version is missing or malformed the current
     * major is used, so the schema reports the problem with a field-level message.
     *
     * @param  array<string, mixed>  $data
     */
    private function contractSchemaFor(array $data): stdClass|ImportIssue
    {
        $version = $data['schema_version'] ?? null;
        $major = is_string($version) && preg_match('/^(\d+)\.\d+\.\d+$/', $version, $matches) === 1 ? (int) $matches[1] : 1;

        $path = config("pipeline.contracts.script.{$major}");

        if (! is_string($path)) {
            return new ImportIssue(
                'unsupported_schema_version',
                sprintf('Versão de contrato não suportada: %s. Versões aceitas: %s.', (string) $version, $this->supportedVersions()),
                '/schema_version',
            );
        }

        $contents = is_file($path) ? file_get_contents($path) : false;
        $schema = is_string($contents) ? json_decode($contents, false) : null;

        if (! $schema instanceof stdClass) {
            throw new RuntimeException("Script contract v{$major} not found or invalid at {$path}.");
        }

        return $schema;
    }

    private function supportedVersions(): string
    {
        $contracts = config('pipeline.contracts.script');

        return implode(', ', array_map(
            static fn (int|string $major): string => "{$major}.x.y",
            array_keys(is_array($contracts) ? $contracts : []),
        ));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<ImportIssue>
     */
    private function schemaErrors(stdClass $document, object $schema, array $data): array
    {
        $errors = [];

        foreach ($this->validator->validate($document, $schema) as $violation) {
            if ($this->isMaskedConditional($violation, $data)) {
                continue;
            }

            $errors[] = $this->issue(
                self::SCHEMA_CODES[$violation->keyword] ?? 'schema_invalid',
                $this->contractMessage($violation, $data),
                $violation->path,
                $data,
            );
        }

        return $errors;
    }

    /**
     * An `if` whose discriminator (`format` at the root, `type` in a visual) is missing passes vacuously and
     * applies its `then` branch. Those failures are noise next to the "missing field" error, which already
     * rejects the document, so they are not reported.
     *
     * @param  array<string, mixed>  $data
     */
    private function isMaskedConditional(SchemaViolation $violation, array $data): bool
    {
        if (! $violation->conditional) {
            return false;
        }

        $path = $violation->path;

        if ($this->isVisualPath($path)) {
            $visual = data_get($data, ['scenes', $path[1], 'visual']);

            return ! is_array($visual) || ! array_key_exists('type', $visual);
        }

        return ! array_key_exists('format', $data);
    }

    /**
     * Explains the conditional rules of the contract (visual types, `format: short`).
     *
     * @param  array<string, mixed>  $data
     */
    private function contractMessage(SchemaViolation $violation, array $data): string
    {
        if (! $violation->conditional) {
            return $violation->message;
        }

        $path = $violation->path;

        if ($this->isVisualPath($path)) {
            $type = data_get($data, ['scenes', $path[1], 'visual', 'type']);
            $type = is_string($type) ? $type : '?';

            if ($violation->keyword === 'required') {
                return sprintf('Visual do tipo «%s» exige o campo «%s».', $type, (string) end($path));
            }

            return sprintf('Visual do tipo «%s»: %s', $type, $violation->message);
        }

        if ($path === ['shorts'] && $violation->keyword === 'maxItems') {
            return sprintf(
                'Roteiros no formato short não podem ter «shorts» (tem %d).',
                is_array($violation->value) ? count($violation->value) : 0,
            );
        }

        return 'No formato short, '.$violation->message;
    }

    /**
     * @param  list<string|int>  $path
     */
    private function isVisualPath(array $path): bool
    {
        return ($path[0] ?? null) === 'scenes' && is_int($path[1] ?? null) && ($path[2] ?? null) === 'visual';
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<ImportIssue>
     */
    private function businessErrors(
        stdClass $document,
        array $data,
        ?Channel $channel,
        ?Script $existingScript,
        string $checksum,
    ): array {
        $errors = [];
        $channelId = (string) $data['channel_id'];

        if ($channel === null) {
            $errors[] = $this->issue(
                'channel_not_found',
                sprintf('Canal %s não encontrado (inexistente ou excluído). Copie o id na lista de canais do painel.', $channelId),
                ['channel_id'],
                $data,
            );
        } elseif ($channel->language !== $data['language']) {
            $errors[] = $this->issue(
                'language_mismatch',
                sprintf('Idioma do roteiro (%s) diferente do idioma do canal «%s» (%s).', (string) $data['language'], $channel->name, $channel->language),
                ['language'],
                $data,
            );
        }

        $sceneIds = $this->uniqueIds($data, 'scenes', 'scene_id', 'duplicate_scene_id', $errors);
        $sourceIds = $this->uniqueIds($data, 'sources', 'source_id', 'duplicate_source_id', $errors);
        $this->uniqueIds($data, 'shorts', 'short_id', 'duplicate_short_id', $errors);

        foreach ($this->items($data, 'shorts') as $shortIndex => $short) {
            foreach ($this->strings($short['scene_ids'] ?? []) as $position => $sceneId) {
                if (! isset($sceneIds[$sceneId])) {
                    $errors[] = $this->issue(
                        'unknown_scene_in_short',
                        sprintf('O short usa a cena «%s», que não existe em «scenes».', $sceneId),
                        ['shorts', $shortIndex, 'scene_ids', $position],
                        $data,
                    );
                }
            }
        }

        foreach ($this->items($data, 'scenes') as $sceneIndex => $scene) {
            foreach ($this->strings($scene['source_ids'] ?? []) as $position => $sourceId) {
                if (! isset($sourceIds[$sourceId])) {
                    $errors[] = $this->issue(
                        'unknown_source',
                        sprintf('A cena cita a fonte «%s», que não existe em «sources».', $sourceId),
                        ['scenes', $sceneIndex, 'source_ids', $position],
                        $data,
                    );
                }
            }
        }

        if ($channel !== null) {
            array_push($errors, ...$this->templateErrors($document, $data, $channel));
        }

        array_push($errors, ...$this->revisionErrors($data, $existingScript, $checksum));

        return $errors;
    }

    /**
     * Reports repeated ids and returns the set of ids seen.
     *
     * @param  array<string, mixed>  $data
     * @param  list<ImportIssue>  $errors
     * @return array<string, int> id → index of its first occurrence
     */
    private function uniqueIds(array $data, string $list, string $field, string $code, array &$errors): array
    {
        $seen = [];

        foreach ($this->items($data, $list) as $index => $item) {
            $id = $item[$field] ?? null;
            if (! is_string($id)) {
                continue;
            }

            if (isset($seen[$id])) {
                $errors[] = $this->issue(
                    $code,
                    sprintf('%s «%s» repetido (já usado em /%s/%d).', $field, $id, $list, $seen[$id]),
                    [$list, $index, $field],
                    $data,
                );

                continue;
            }

            $seen[$id] = $index;
        }

        return $seen;
    }

    /**
     * Templates resolve for the channel (decision 34) and `visual.params` validate against their schema.
     *
     * One work budget covers every scene of the import (decision 62): when it runs out, the scene where it ran
     * out gets one issue and the params of the remaining scenes are not validated. Each template's schema is
     * decoded, checked by the reference guard and compiled by Opis once per import (decisions 62 and 65); the
     * budget still walks every scene's params.
     *
     * @param  array<string, mixed>  $data
     * @return list<ImportIssue>
     */
    private function templateErrors(stdClass $document, array $data, Channel $channel): array
    {
        $errors = [];
        /** @var array<string, Template|null> $templates */
        $templates = [];
        /** @var array<string, CompiledTemplateSchema|ImportIssue> $schemas template key → schema prepared for this import, or why it is not usable */
        $schemas = [];
        $animations = [];
        $limit = $this->maxWorkUnits();
        $remaining = $limit;
        $exhausted = false;

        foreach ($this->items($data, 'scenes') as $sceneIndex => $scene) {
            $visual = $scene['visual'] ?? null;
            if (! is_array($visual) || ($visual['type'] ?? null) !== 'template' || ! is_string($visual['template'] ?? null)) {
                continue;
            }

            $key = $visual['template'];
            $template = array_key_exists($key, $templates)
                ? $templates[$key]
                : $templates[$key] = Template::resolveFor($channel, $key);

            if ($template === null) {
                $errors[] = $this->issue(
                    'unknown_template',
                    sprintf('Template «%s» não existe para o canal «%s» nem entre os templates globais.', $key, $channel->name),
                    ['scenes', $sceneIndex, 'visual', 'template'],
                    $data,
                );

                continue;
            }

            $paramsPath = ['scenes', $sceneIndex, 'visual', 'params'];
            $compiled = $schemas[$key] ??= $this->compileTemplate($template);

            if ($compiled instanceof ImportIssue) {
                $errors[] = $this->issue($compiled->code, $compiled->message, $paramsPath, $data);

                continue;
            }

            if ($exhausted) {
                continue;
            }

            $params = data_get($document, ['scenes', $sceneIndex, 'visual', 'params']) ?? new stdClass;

            // Without cycles, a schema can still apply itself several times per level of the data (decisions 47, 62).
            $used = $this->withTemplateRegexLimit(fn (): ?int => $this->workBudget->workUsedIn($compiled->document, $params, $remaining));
            if ($used === null) {
                $exhausted = true;
                $errors[] = $this->issue(
                    'invalid_template_params',
                    sprintf(
                        'Os parâmetros de template deste roteiro exigem validação cara demais no total (limite de %s unidades de trabalho por import); simplifique os templates ou os parâmetros.',
                        number_format($limit, 0, ',', '.'),
                    ),
                    $paramsPath,
                    $data,
                );

                continue;
            }

            $remaining -= $used;

            $errorsBefore = count($errors);

            foreach ($this->validateParams($template, $compiled, $params) as $violation) {
                if ($violation instanceof ImportIssue) {
                    $errors[] = $this->issue($violation->code, $violation->message, $paramsPath, $data);

                    continue;
                }

                $errors[] = $this->issue(
                    'invalid_template_params',
                    sprintf('Parâmetros do template «%s»: %s', $key, $violation->message),
                    [...$paramsPath, ...$violation->path],
                    $data,
                );
            }

            if ($key === Animation::TEMPLATE_KEY && count($errors) === $errorsBefore) {
                $animationIssue = $this->unknownAnimation($data, $channel, $sceneIndex, $animations);

                if ($animationIssue !== null) {
                    $errors[] = $animationIssue;
                }
            }
        }

        return $errors;
    }

    /**
     * A `lottie` scene must name an animation of the library that resolves for the channel (decision 107): its own, or
     * a global one. Only called once the scene's params passed the template schema; a channel template that does not
     * require `animation` can still leave it out.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, Animation|null>  $animations  lookups of this import by key
     */
    private function unknownAnimation(array $data, Channel $channel, int $sceneIndex, array &$animations): ?ImportIssue
    {
        $name = data_get($data, ['scenes', $sceneIndex, 'visual', 'params', 'animation']);

        if (! is_string($name) || $name === '') {
            // A channel `lottie` template may not require `animation`: the scene still has nothing to play.
            return $this->issue(
                'unknown_animation',
                'A cena «lottie» não informa a animação (params.animation).',
                ['scenes', $sceneIndex, 'visual', 'params', 'animation'],
                $data,
            );
        }

        $animations[$name] = array_key_exists($name, $animations) ? $animations[$name] : Animation::resolveFor($channel, $name);

        if ($animations[$name] !== null) {
            return null;
        }

        return $this->issue(
            'unknown_animation',
            sprintf('Animação «%s» não existe para o canal «%s» nem entre as globais.', $name, $channel->name),
            ['scenes', $sceneIndex, 'visual', 'params', 'animation'],
            $data,
        );
    }

    /**
     * The template's schema decoded from the stored JSON text (objects, never the array cast, which would turn
     * `{}` into `[]`) and prepared for this import once the reference guard accepted it: one document and one
     * Opis validator, shared by every scene using the template (decision 65). Otherwise the
     * `invalid_template_schema` issue.
     */
    private function compileTemplate(Template $template): CompiledTemplateSchema|ImportIssue
    {
        $raw = $template->getRawOriginal('params_schema');
        $schema = is_string($raw) ? json_decode($raw, false) : null;

        if (! $schema instanceof stdClass && ! is_bool($schema)) {
            return $this->invalidTemplateSchema($template, 'o schema deve ser um objeto JSON');
        }

        $document = new SchemaDocument($schema);

        // Opis recurses forever on `$ref` cycles and dies with an uncatchable out-of-memory error.
        $referenceProblem = $this->referenceGuard->problemIn($document);
        if ($referenceProblem !== null) {
            return $this->invalidTemplateSchema($template, $referenceProblem);
        }

        return new CompiledTemplateSchema($document, $this->validator->newOpisValidator());
    }

    /**
     * Validates params whose work fits the budget against a schema the reference guard accepted.
     *
     * @return list<SchemaViolation|ImportIssue>
     */
    private function validateParams(Template $template, CompiledTemplateSchema $compiled, mixed $params): array
    {
        try {
            return $this->withTemplateRegexLimit(fn (): array => $this->validator->validate($params, $compiled->schema(), $compiled->opis));
        } catch (SchemaException $exception) {
            return [$this->invalidTemplateSchema($template, $exception->getMessage())];
        } catch (Throwable $exception) {
            // Anything else Opis throws on a bad schema (e.g. `Error` on stack overflow) is still the template's fault.
            report($exception);

            return [$this->invalidTemplateSchema($template, 'o schema não pôde ser aplicado')];
        }
    }

    /**
     * Runs `$callback` with `pcre.backtrack_limit` lowered to {@see self::TEMPLATE_BACKTRACK_LIMIT}, restoring
     * the previous value afterwards, also when it throws (decision 65).
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function withTemplateRegexLimit(Closure $callback): mixed
    {
        $previous = ini_set('pcre.backtrack_limit', self::TEMPLATE_BACKTRACK_LIMIT);

        try {
            return $callback();
        } finally {
            if ($previous !== false) {
                ini_set('pcre.backtrack_limit', $previous);
            }
        }
    }

    /**
     * Work units for the template params of one import (`pipeline.template_schema.max_applications`, decision 62).
     */
    private function maxWorkUnits(): int
    {
        $limit = config('pipeline.template_schema.max_applications', self::DEFAULT_MAX_WORK_UNITS);

        return is_numeric($limit) ? max(1, (int) $limit) : self::DEFAULT_MAX_WORK_UNITS;
    }

    private function invalidTemplateSchema(Template $template, string $reason): ImportIssue
    {
        return new ImportIssue(
            'invalid_template_schema',
            sprintf(
                'O params_schema do template «%s» é inválido (%s). Corrija o template no painel.',
                $template->key,
                rtrim($reason, '.'),
            ),
        );
    }

    /**
     * Revision rules (decisions 25 and 36): the database is the source of truth of the revision number.
     *
     * @param  array<string, mixed>  $data
     * @return list<ImportIssue>
     */
    private function revisionErrors(array $data, ?Script $existingScript, string $checksum): array
    {
        $errors = [];
        $revision = (int) ($data['revision'] ?? 1);
        $scriptId = $data['script_id'] ?? null;

        if ($scriptId === null && $revision > 1) {
            $errors[] = $this->issue(
                'revision_without_script',
                sprintf('Revisão %d sem «script_id». A primeira importação usa revision 1; uma nova revisão precisa do script_id do roteiro.', $revision),
                ['revision'],
                $data,
            );
        } elseif ($scriptId !== null && $existingScript === null) {
            $errors[] = $this->issue(
                'script_not_found',
                sprintf('Roteiro %s não encontrado. Para um roteiro novo, remova o «script_id» e use revision 1.', (string) $scriptId),
                ['script_id'],
                $data,
            );
        } elseif ($existingScript !== null) {
            if ($existingScript->channel_id !== $data['channel_id']) {
                $errors[] = $this->issue(
                    'script_identity_changed',
                    sprintf('Uma nova revisão não pode trocar o canal do roteiro (canal atual: %s).', $existingScript->channel_id),
                    ['channel_id'],
                    $data,
                );
            }

            if ($existingScript->format->value !== $data['format']) {
                $errors[] = $this->issue(
                    'script_identity_changed',
                    sprintf('Uma nova revisão não pode trocar o formato do roteiro (formato atual: %s).', $existingScript->format->value),
                    ['format'],
                    $data,
                );
            }

            if ($revision !== $existingScript->current_revision + 1) {
                $errors[] = $this->outOfSequence($data, $existingScript->current_revision, $revision);
            }
        }

        $duplicate = $this->duplicateIssue($data, $checksum);
        if ($duplicate !== null) {
            $errors[] = $duplicate;
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function outOfSequence(array $data, int $currentRevision, int $revision): ImportIssue
    {
        return $this->issue(
            'revision_out_of_sequence',
            sprintf('Revisão fora de sequência: a próxima revisão deste roteiro é %d (atual: %d); recebida: %d.', $currentRevision + 1, $currentRevision, $revision),
            ['revision'],
            $data,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function duplicateIssue(array $data, string $checksum): ?ImportIssue
    {
        $existing = ScriptRevision::query()->with('script')->where('checksum', $checksum)->first();

        if ($existing === null) {
            return null;
        }

        return $this->issue(
            'duplicate_payload',
            sprintf('Este conteúdo já foi importado: «%s», revisão %d.', $existing->script->title, $existing->revision),
            null,
            $data,
        );
    }

    /**
     * Another import committed between the checks and the insert (unique `checksum` or `(script_id, revision)`).
     * Any other unique violation is reported as a generic conflict.
     *
     * @param  array<string, mixed>  $data
     */
    private function conflictIssue(UniqueConstraintViolationException $exception, array $data, string $checksum): ImportIssue
    {
        // errorInfo[2] is the driver message ("Duplicate entry … for key '…'"), without the SQL that lists every column.
        $driverMessage = (string) ($exception->errorInfo[2] ?? $exception->getMessage());

        if (str_contains($driverMessage, self::CHECKSUM_UNIQUE_INDEX)) {
            return $this->duplicateIssue($data, $checksum) ?? $this->issue(
                'duplicate_payload',
                'Este conteúdo já foi importado por outra importação simultânea.',
                null,
                $data,
            );
        }

        if (str_contains($driverMessage, self::REVISION_UNIQUE_INDEX)) {
            $script = Script::query()->find($data['script_id'] ?? null);

            return $this->outOfSequence($data, $script->current_revision ?? 0, (int) ($data['revision'] ?? 1));
        }

        report($exception);

        return $this->importConflict($data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function importConflict(array $data): ImportIssue
    {
        return $this->issue('import_conflict', 'Conflito ao gravar a importação; tente novamente.', null, $data);
    }

    /**
     * `lottie` scenes render only in HyperFrames (decision 107): when the script's effective renderer (its own
     * `renderer`, else the channel default) is Remotion, one warning at the first such scene.
     *
     * @param  array<string, mixed>  $data
     * @return list<ImportIssue>
     */
    private function lottieRendererWarnings(array $data, Channel $channel): array
    {
        $renderer = is_string($data['renderer'] ?? null) ? Renderer::tryFrom($data['renderer']) : null;

        if (($renderer ?? $channel->default_renderer) !== Renderer::Remotion) {
            return [];
        }

        foreach ($this->items($data, 'scenes') as $sceneIndex => $scene) {
            if (data_get($scene, 'visual.type') === 'template' && data_get($scene, 'visual.template') === Animation::TEMPLATE_KEY) {
                return [$this->issue(
                    'lottie_scene_needs_hyperframes',
                    'Cenas «lottie» só renderizam no HyperFrames.',
                    ['scenes', $sceneIndex, 'visual', 'template'],
                    $data,
                )];
            }
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<ImportIssue>
     */
    private function warnings(array $data, Channel $channel): array
    {
        $warnings = [];

        $words = 0;
        foreach ($this->items($data, 'scenes') as $scene) {
            $words += NarrationDuration::words((string) ($scene['narration'] ?? ''));
        }

        $target = (int) $data['target_duration_sec'];
        $exactSeconds = $words * 60 / NarrationDuration::WORDS_PER_MINUTE;

        if ($exactSeconds < $target * (1 - self::DURATION_TOLERANCE) || $exactSeconds > $target * (1 + self::DURATION_TOLERANCE)) {
            $warnings[] = $this->issue(
                'duration_mismatch',
                sprintf(
                    'Duração estimada da narração (%s, %d palavras a %d palavras/min) fora de ±20%% da duração alvo (%s).',
                    NarrationDuration::format(NarrationDuration::estimatedSeconds($words)),
                    $words,
                    NarrationDuration::WORDS_PER_MINUTE,
                    NarrationDuration::format($target),
                ),
                ['target_duration_sec'],
                $data,
            );
        }

        $warnings = array_merge($warnings, $this->lottieRendererWarnings($data, $channel));

        // withTrashed: a soft-deleted character is not "no character"; the owner must restore or replace it.
        $character = $channel->character()->withTrashed()->first();

        if ($character instanceof Character && $character->trashed()) {
            $warnings[] = $this->issue(
                'character_deleted',
                sprintf(
                    'O personagem «%s» do canal foi excluído: cenas de personagem ficarão sem personagem até restaurá-lo ou trocar no canal.',
                    $character->name,
                ),
                null,
                $data,
            );

            return $warnings;
        }

        if ($character instanceof Character && $character->kind === CharacterKind::Reference) {
            return [...$warnings, ...$this->referenceCharacterWarnings($data, $character)];
        }

        $poses = $character instanceof Character ? $this->strings(data_get($character->poses, 'poses', [])) : [];

        foreach ($this->items($data, 'scenes') as $sceneIndex => $scene) {
            if ($character === null) {
                if (data_get($scene, 'visual.type') === 'character') {
                    $warnings[] = $this->issue(
                        'character_scene_without_character',
                        sprintf('Cena com visual «character», mas o canal «%s» não tem personagem.', $channel->name),
                        ['scenes', $sceneIndex, 'visual', 'type'],
                        $data,
                    );
                }

                // The contract: `character` objects are ignored when the channel has no character.
                continue;
            }

            $pose = data_get($scene, 'character.pose');
            if (is_string($pose) && ! in_array($pose, $poses, true)) {
                $warnings[] = $this->issue(
                    'unknown_pose',
                    sprintf(
                        'Pose «%s» não existe no personagem «%s». Poses disponíveis: %s.',
                        $pose,
                        $character->name,
                        $poses === [] ? '(nenhuma)' : implode(', ', $poses),
                    ),
                    ['scenes', $sceneIndex, 'character', 'pose'],
                    $data,
                );
            }
        }

        return $warnings;
    }

    /**
     * Warnings for a `reference` character (decision 100): not ready (no approved sheet and set), and
     * `scenes[].character.pose` / `.emotion` that are not one of its expression codes (case-insensitive).
     *
     * @param  array<string, mixed>  $data
     * @return list<ImportIssue>
     */
    private function referenceCharacterWarnings(array $data, Character $character): array
    {
        $warnings = [];

        if (! $character->isReady()) {
            $warnings[] = $this->issue(
                'character_not_ready',
                sprintf('O personagem %s não tem folha e cenário aprovados.', $character->name),
                null,
                $data,
            );
        }

        $codes = $character->expressionCodes();
        $known = array_map(mb_strtoupper(...), $codes);
        $available = $codes === [] ? '(nenhum)' : implode(', ', $codes);

        foreach ($this->items($data, 'scenes') as $sceneIndex => $scene) {
            foreach (['pose' => ['unknown_pose', 'Pose'], 'emotion' => ['unknown_emotion', 'Emoção']] as $field => [$code, $label]) {
                $value = data_get($scene, "character.{$field}");

                if (! is_string($value) || in_array(mb_strtoupper($value), $known, true)) {
                    continue;
                }

                $warnings[] = $this->issue(
                    $code,
                    sprintf(
                        '%s «%s» não é um código de expressão ou gesto do personagem «%s». Códigos disponíveis: %s.',
                        $label,
                        $value,
                        $character->name,
                        $available,
                    ),
                    ['scenes', $sceneIndex, 'character', $field],
                    $data,
                );
            }
        }

        return $warnings;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<ImportIssue>  $warnings
     */
    private function persist(
        stdClass $document,
        array $data,
        Channel $channel,
        ?Script $existingScript,
        string $checksum,
        array $warnings,
    ): ImportResult {
        $revisionNumber = (int) ($data['revision'] ?? 1);
        $title = (string) $data['title'];

        if ($existingScript === null) {
            $script = Script::query()->create([
                'channel_id' => $channel->getKey(),
                'title' => $title,
                'format' => $data['format'],
                'current_revision' => $revisionNumber,
            ]);
        } else {
            $script = Script::query()->lockForUpdate()->findOrFail($existingScript->getKey());

            if ($script->current_revision + 1 !== $revisionNumber) {
                return ImportResult::failed([$this->outOfSequence($data, $script->current_revision, $revisionNumber)]);
            }

            $script->update(['title' => $title, 'current_revision' => $revisionNumber]);
        }

        $revision = $script->revisions()->create([
            'revision' => $revisionNumber,
            'schema_version' => (string) $data['schema_version'],
            // Objects decoded from the JSON text, so `{}` is stored as `{}` (an array would become `[]`).
            'payload' => $document,
            'checksum' => $checksum,
            'imported_at' => now(),
            'warnings' => $warnings === [] ? null : array_map(static fn (ImportIssue $warning): array => $warning->toArray(), $warnings),
        ]);

        return ImportResult::succeeded($script, $revision, $warnings);
    }

    /**
     * Builds an issue for a location, filling `sceneId` / `shortId` when the path is inside `scenes[i]` / `shorts[i]`.
     *
     * @param  list<string|int>|null  $path
     * @param  array<string, mixed>  $data
     */
    private function issue(string $code, string $message, ?array $path, array $data): ImportIssue
    {
        $sceneId = null;
        $shortId = null;

        if ($path !== null && is_int($path[1] ?? null)) {
            $id = match ($path[0]) {
                'scenes' => data_get($data, ['scenes', $path[1], 'scene_id']),
                'shorts' => data_get($data, ['shorts', $path[1], 'short_id']),
                default => null,
            };

            if (is_string($id) && $path[0] === 'scenes') {
                $sceneId = $id;
            } elseif (is_string($id)) {
                $shortId = $id;
            }
        }

        return new ImportIssue(
            $code,
            $message,
            $path === null ? null : SchemaViolation::pointerFor($path),
            $sceneId,
            $shortId,
        );
    }

    /**
     * Objects of a top-level list (`scenes`, `sources`, `shorts`), keyed by index.
     *
     * @param  array<string, mixed>  $data
     * @return array<int, array<string, mixed>>
     */
    private function items(array $data, string $list): array
    {
        $items = $data[$list] ?? [];

        return is_array($items) ? array_filter($items, is_array(...)) : [];
    }

    /**
     * String entries of a list, keyed by index.
     *
     * @return array<int, string>
     */
    private function strings(mixed $values): array
    {
        return is_array($values) ? array_filter($values, is_string(...)) : [];
    }
}
