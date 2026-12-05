<?php

declare(strict_types=1);

use App\Domain\Scripts\JsonSchemaValidator;
use App\Domain\Scripts\ScriptChecksum;
use App\Models\Script;
use App\Models\ScriptRevision;

/**
 * T02 review L2: the factory payload is a complete, contract-valid script with the canonical checksum.
 */
function contractSchema(): object
{
    $path = config('pipeline.contracts.script.1');

    return json_decode((string) file_get_contents(is_string($path) ? $path : ''));
}

it('creates a contract-valid payload with the canonical checksum', function (string $format): void {
    $revision = ScriptRevision::factory()
        ->for(Script::factory()->create(['format' => $format]))
        ->create()
        ->refresh();

    $payload = json_decode((string) json_encode($revision->payload));

    expect(app(JsonSchemaValidator::class)->validate($payload, contractSchema()))->toBe([])
        ->and($revision->checksum)->toBe(ScriptChecksum::forPayload($revision->payload))
        ->and($revision->payload['channel_id'])->toBe($revision->script->channel_id)
        ->and($revision->payload['title'])->toBe($revision->script->title)
        ->and($revision->payload['format'])->toBe($format)
        ->and($revision->payload)->not->toHaveKey('script_id');
})->with(['long', 'short']);

it('adds script_id from revision 2 on', function (): void {
    $script = Script::factory()->create(['current_revision' => 2]);
    $revision = ScriptRevision::factory()->for($script)->create(['revision' => 2])->refresh();

    $payload = json_decode((string) json_encode($revision->payload));

    expect(app(JsonSchemaValidator::class)->validate($payload, contractSchema()))->toBe([])
        ->and($revision->payload['script_id'])->toBe($script->id)
        ->and($revision->payload['revision'])->toBe(2);
});
