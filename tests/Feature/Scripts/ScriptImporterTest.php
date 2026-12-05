<?php

declare(strict_types=1);

use App\Domain\Scripts\ImportIssue;
use App\Domain\Scripts\ScriptChecksum;
use App\Enums\ScriptFormat;
use App\Models\Channel;
use App\Models\Script;
use App\Models\ScriptRevision;
use App\Models\Template;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ScriptFixtures;

/**
 * Sorts object keys in reverse order, recursively, keeping list order.
 */
function reverseKeys(mixed $value): mixed
{
    if (! is_array($value)) {
        return $value;
    }

    if (! array_is_list($value)) {
        krsort($value);
    }

    return array_map(reverseKeys(...), $value);
}

beforeEach(function (): void {
    $this->channel = ScriptFixtures::exampleChannel();
});

it('imports the contract example', function (): void {
    $json = ScriptFixtures::exampleJson();

    $result = importScript($json);

    expect($result->ok)->toBeTrue()
        ->and($result->errors)->toBe([])
        ->and(issueCodes($result, 'warnings'))->toBe(['duration_mismatch']);

    $script = Script::query()->sole();
    expect($result->script?->is($script))->toBeTrue()
        ->and($script->id)->toBeUuidV7()
        ->and($script->channel_id)->toBe(ScriptFixtures::EXAMPLE_CHANNEL_ID)
        ->and($script->title)->toBe('Why elevators almost never fall')
        ->and($script->format)->toBe(ScriptFormat::Long)
        ->and($script->current_revision)->toBe(1);

    $revision = ScriptRevision::query()->sole();
    expect($result->revision?->is($revision))->toBeTrue()
        ->and($revision->script_id)->toBe($script->id)
        ->and($revision->revision)->toBe(1)
        ->and($revision->schema_version)->toBe('1.0.0')
        ->and($revision->payload)->toBeJsonEquivalentTo(ScriptFixtures::example())
        ->and($revision->checksum)->toBe(ScriptChecksum::forJson($json))
        ->and($revision->checksum)->toMatch('/^[0-9a-f]{64}$/')
        ->and($revision->imported_at?->isToday())->toBeTrue()
        ->and($revision->warnings)->toHaveCount(1)
        ->and($revision->warnings[0]['code'] ?? null)->toBe('duration_mismatch');
});

it('imports a script without warnings and stores null warnings', function (): void {
    $json = (string) file_get_contents(base_path('tests/Fixtures/scripts/minimal-short.v1.json'));

    $result = importScript($json);

    expect($result->ok)->toBeTrue()
        ->and($result->warnings)->toBe([])
        ->and($result->script?->format)->toBe(ScriptFormat::Short)
        ->and($result->revision?->fresh()?->warnings)->toBeNull()
        ->and($result->revision?->schema_version)->toBe('1.2.3');
});

it('accepts x- extensions at the root and keeps them in the payload', function (): void {
    $result = importScript(ScriptFixtures::mutated(fn (array $script): array => [...$script, 'x-skill' => ['version' => '2.1']]));

    expect($result->ok)->toBeTrue()
        ->and($result->revision?->fresh()?->payload['x-skill'] ?? null)->toBe(['version' => '2.1']);
});

it('validates and stores empty JSON objects as objects', function (): void {
    Template::factory()->create([
        'key' => 'title_card',
        'params_schema' => json_decode('{"type": "object", "properties": {}, "additionalProperties": false}'),
    ]);

    $result = importScript(ScriptFixtures::mutated(function (array $script): array {
        $script['scenes'][4]['visual'] = ['type' => 'template', 'template' => 'title_card', 'params' => new stdClass];

        return $script;
    }));

    expect($result->errors)->toBe([])
        ->and($result->ok)->toBeTrue();

    $stored = json_decode((string) $result->revision?->fresh()?->getRawOriginal('payload'));
    expect($stored->scenes[4]->visual->params)->toBeInstanceOf(stdClass::class);
});

it('imports params that match the channel template overriding the global one (decision 34)', function (): void {
    Template::factory()->for($this->channel)->create([
        'key' => 'timeline',
        'params_schema' => [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['decade'],
            'properties' => ['decade' => ['type' => 'integer']],
        ],
    ]);

    $result = importScript(ScriptFixtures::mutated(function (array $script): array {
        $script['scenes'][1]['visual']['params'] = ['decade' => 1850];

        return $script;
    }));

    expect($result->errors)->toBe([])
        ->and($result->ok)->toBeTrue();
});

it('falls back to the global template when the channel one is soft-deleted', function (): void {
    Template::factory()->for($this->channel)->create([
        'key' => 'timeline',
        'params_schema' => ['type' => 'object', 'required' => ['decade']],
    ])->delete();

    $result = importScript(ScriptFixtures::exampleJson());

    expect($result->errors)->toBe([])
        ->and($result->ok)->toBeTrue();
});

it('strips a UTF-8 byte order mark before parsing', function (): void {
    $result = importScript("\u{FEFF}".ScriptFixtures::exampleJson());

    expect($result->errors)->toBe([])
        ->and($result->ok)->toBeTrue()
        ->and($result->revision?->checksum)->toBe(ScriptChecksum::forJson(ScriptFixtures::exampleJson()));
});

it('keeps the checksum of the stored payload equal to the imported one with integral floats (decision 45)', function (): void {
    Template::factory()->create([
        'key' => 'zoom_card',
        'params_schema' => [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => ['zoom' => ['type' => 'number'], 'ratio' => ['type' => 'number']],
        ],
    ]);

    $json = ScriptFixtures::mutated(function (array $script): array {
        $script['scenes'][4]['visual'] = ['type' => 'template', 'template' => 'zoom_card', 'params' => ['zoom' => 1.0, 'ratio' => 0.5]];

        return $script;
    });
    expect($json)->toContain('"zoom":1.0');

    $result = importScript($json);
    expect($result->errors)->toBe([]);

    $revision = ScriptRevision::query()->sole();
    $raw = (string) $revision->getRawOriginal('payload');

    expect(ScriptChecksum::forPayload($revision->payload))->toBe($revision->checksum)
        ->and(ScriptChecksum::forJson($raw))->toBe($revision->checksum)
        ->and($revision->checksum)->toBe(ScriptChecksum::forJson($json));

    // "Baixar JSON" (T05) builds the download from the raw column; re-importing it is the same content.
    $downloaded = (string) json_encode(json_decode($raw), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $again = importScript($downloaded);

    expect(issueCodes($again))->toBe(['duplicate_payload'])
        ->and(Script::query()->count())->toBe(1);
});

describe('revisions (decisions 25 and 36)', function (): void {
    it('imports a new revision and updates the script', function (): void {
        $first = importScript(ScriptFixtures::exampleJson());
        $scriptId = $first->script?->id;

        $second = importScript(ScriptFixtures::mutated(fn (array $script): array => [
            ...$script,
            'script_id' => $scriptId,
            'revision' => 2,
            'title' => 'Why elevators (almost) never fall',
        ]));

        expect($second->ok)->toBeTrue()
            ->and($second->script?->id)->toBe($scriptId)
            ->and($second->revision?->revision)->toBe(2);

        $script = Script::query()->sole();
        expect($script->title)->toBe('Why elevators (almost) never fall')
            ->and($script->current_revision)->toBe(2)
            ->and($script->revisions()->count())->toBe(2)
            ->and($script->latestRevision?->revision)->toBe(2)
            ->and($script->latestRevision?->payload['script_id'] ?? null)->toBe($scriptId);
    });

    it('rejects a revision out of sequence or with an already imported payload', function (): void {
        $scriptId = importScript(ScriptFixtures::exampleJson())->script?->id;
        $revisionTwo = ScriptFixtures::mutated(fn (array $script): array => [...$script, 'script_id' => $scriptId, 'revision' => 2, 'title' => 'Second']);
        expect(importScript($revisionTwo)->ok)->toBeTrue();

        $again = importScript($revisionTwo);
        expect($again->ok)->toBeFalse()
            ->and(issueCodes($again))->toBe(['revision_out_of_sequence', 'duplicate_payload'])
            ->and($again->errors[0]->path)->toBe('/revision')
            ->and($again->errors[0]->message)->toContain('é 3')
            ->and($again->errors[1]->message)->toContain('«Second», revisão 2');

        $skipped = importScript(ScriptFixtures::mutated(fn (array $script): array => [...$script, 'script_id' => $scriptId, 'revision' => 4, 'title' => 'Fourth']));
        expect(issueCodes($skipped))->toBe(['revision_out_of_sequence'])
            ->and($skipped->errors[0]->message)->toBe('Revisão fora de sequência: a próxima revisão deste roteiro é 3 (atual: 2); recebida: 4.');

        expect(Script::query()->sole()->current_revision)->toBe(2)
            ->and(ScriptRevision::query()->count())->toBe(2);
    });

    it('rejects a new revision that changes the format or the channel', function (): void {
        $scriptId = importScript(ScriptFixtures::exampleJson())->script?->id;
        $otherChannel = Channel::factory()->create();

        $result = importScript(ScriptFixtures::mutated(function (array $script) use ($scriptId, $otherChannel): array {
            unset($script['shorts']);

            return [
                ...$script,
                'script_id' => $scriptId,
                'revision' => 2,
                'channel_id' => $otherChannel->id,
                'format' => 'short',
                'target_duration_sec' => 60,
            ];
        }));

        expect(issueCodes($result))->toBe(['script_identity_changed', 'script_identity_changed'])
            ->and(array_map(fn (ImportIssue $issue): ?string => $issue->path, $result->errors))->toBe(['/channel_id', '/format'])
            ->and($result->errors[1]->message)->toContain('formato atual: long');
    });

    it('rejects a revision above 1 without script_id', function (): void {
        $result = importScript(ScriptFixtures::mutated(fn (array $script): array => [...$script, 'revision' => 2]));

        expect(issueCodes($result))->toBe(['revision_without_script'])
            ->and($result->errors[0]->path)->toBe('/revision');
    });

    it('rejects an unknown script_id', function (): void {
        $result = importScript(ScriptFixtures::mutated(fn (array $script): array => [
            ...$script,
            'script_id' => (string) Str::uuid7(),
            'revision' => 2,
        ]));

        expect(issueCodes($result))->toBe(['script_not_found'])
            ->and($result->errors[0]->path)->toBe('/script_id');
    });

    it('rejects script_id with revision 1 when the current revision is 1', function (): void {
        $scriptId = importScript(ScriptFixtures::exampleJson())->script?->id;

        $result = importScript(ScriptFixtures::mutated(fn (array $script): array => [
            ...$script,
            'script_id' => $scriptId,
            'revision' => 1,
            'title' => 'Same revision number again',
        ]));

        expect(issueCodes($result))->toBe(['revision_out_of_sequence'])
            ->and($result->errors[0]->message)->toBe('Revisão fora de sequência: a próxima revisão deste roteiro é 2 (atual: 1); recebida: 1.')
            ->and(ScriptRevision::query()->count())->toBe(1);
    });
});

describe('duplicates and concurrent imports (decision 36)', function (): void {
    it('rejects the same JSON with different whitespace and key order', function (): void {
        expect(importScript(ScriptFixtures::exampleJson())->ok)->toBeTrue();

        $reformatted = json_encode(reverseKeys(ScriptFixtures::example()), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        expect($reformatted)->not->toBe(ScriptFixtures::exampleJson());

        $result = importScript((string) $reformatted);

        expect($result->ok)->toBeFalse()
            ->and(issueCodes($result))->toBe(['duplicate_payload'])
            ->and($result->errors[0]->path)->toBeNull()
            ->and($result->errors[0]->message)->toBe('Este conteúdo já foi importado: «Why elevators almost never fall», revisão 1.')
            ->and(Script::query()->count())->toBe(1)
            ->and(ScriptRevision::query()->count())->toBe(1);
    });

    it('returns duplicate_payload when a concurrent import inserts the same checksum first', function (): void {
        $json = ScriptFixtures::exampleJson();
        $checksum = ScriptChecksum::forJson($json);
        $scriptsBefore = Script::query()->count();

        // Simulates another import committing between the checks and our insert.
        $raced = false;
        ScriptRevision::creating(function (ScriptRevision $revision) use (&$raced, $checksum): void {
            if ($raced) {
                return;
            }
            $raced = true;
            ScriptRevision::factory()->create(['checksum' => $checksum]);
        });

        $result = importScript($json);

        expect($raced)->toBeTrue()
            ->and($result->ok)->toBeFalse()
            ->and(issueCodes($result))->toBe(['duplicate_payload'])
            ->and($result->script)->toBeNull()
            ->and(Script::query()->where('title', 'Why elevators almost never fall')->exists())->toBeFalse()
            ->and(Script::query()->count())->toBe($scriptsBefore);
    });

    it('returns revision_out_of_sequence when a concurrent import inserts the same revision number first', function (): void {
        $script = importScript(ScriptFixtures::exampleJson())->script;

        $raced = false;
        ScriptRevision::creating(function () use (&$raced, $script): void {
            if ($raced) {
                return;
            }
            $raced = true;
            ScriptRevision::factory()->for($script)->create(['revision' => 2]);
        });

        $result = importScript(ScriptFixtures::mutated(fn (array $payload): array => [
            ...$payload,
            'script_id' => $script?->id,
            'revision' => 2,
            'title' => 'Concurrent second revision',
        ]));

        expect($raced)->toBeTrue()
            ->and(issueCodes($result))->toBe(['revision_out_of_sequence'])
            ->and($script?->fresh()?->title)->toBe('Why elevators almost never fall')
            ->and($script?->fresh()?->current_revision)->toBe(1)
            ->and(ScriptRevision::query()->count())->toBe(1);
    });

    it('returns import_conflict for any other unique violation (review L1)', function (): void {
        $existing = Script::factory()->create();
        $scriptsBefore = Script::query()->count();

        // A real violation of another unique index: the new script gets an id that is already taken.
        Script::creating(function (Script $script) use ($existing): void {
            if ($script->title === 'Why elevators almost never fall') {
                $script->id = $existing->id;
            }
        });

        $result = importScript(ScriptFixtures::exampleJson());

        expect($result->ok)->toBeFalse()
            ->and(array_map(fn (ImportIssue $issue): array => [$issue->code, $issue->message, $issue->path], $result->errors))
            ->toBe([['import_conflict', 'Conflito ao gravar a importação; tente novamente.', null]])
            ->and(Script::query()->count())->toBe($scriptsBefore)
            ->and(ScriptRevision::query()->count())->toBe(0);
    });

    it('returns import_conflict when the transaction keeps failing on locks (review L3)', function (string $driverMessage): void {
        $attempts = 0;
        ScriptRevision::creating(function () use (&$attempts, $driverMessage): never {
            $attempts++;

            throw new QueryException('mysql', 'insert into `script_revisions` …', [], new PDOException($driverMessage));
        });

        $result = importScript(ScriptFixtures::exampleJson());

        expect($attempts)->toBeGreaterThanOrEqual(1)
            ->and($result->ok)->toBeFalse()
            ->and(issueCodes($result))->toBe(['import_conflict'])
            ->and(Script::query()->count())->toBe(0)
            ->and(ScriptRevision::query()->count())->toBe(0);
    })->with([
        'deadlock (1213)' => 'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction',
        'lock wait timeout (1205)' => 'SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction',
    ]);

    it('runs the persist transaction with 3 attempts so deadlocks are retried (review L3)', function (): void {
        // The test itself runs inside a RefreshDatabase transaction, where Laravel never retries a nested
        // transaction; so the retry count is checked on the call, and the real transaction still runs.
        $database = app('db');
        DB::shouldReceive('transaction')
            ->once()
            ->withArgs(fn (Closure $callback, int $attempts): bool => $attempts === 3)
            ->andReturnUsing(fn (Closure $callback, int $attempts): mixed => $database->transaction($callback, $attempts));

        expect(importScript(ScriptFixtures::exampleJson())->ok)->toBeTrue()
            ->and(ScriptRevision::query()->count())->toBe(1);
    });

    it('does not hide database errors that are not conflicts', function (): void {
        ScriptRevision::creating(function (): never {
            throw new QueryException('mysql', 'insert into `script_revisions` …', [], new PDOException('SQLSTATE[HY000]: General error: 1366 Incorrect string value'));
        });

        expect(fn () => importScript(ScriptFixtures::exampleJson()))->toThrow(QueryException::class);
    });
});
