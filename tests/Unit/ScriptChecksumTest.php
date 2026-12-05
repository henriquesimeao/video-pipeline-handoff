<?php

declare(strict_types=1);

use App\Domain\Scripts\ScriptChecksum;

it('ignores whitespace and object key order', function (): void {
    $compact = '{"b":1,"a":{"y":[1,2],"x":"é/ü"}}';
    $pretty = "{\n  \"a\": { \"x\": \"\\u00e9\\/\\u00fc\", \"y\": [ 1, 2 ] },\n  \"b\": 1\n}";

    expect(ScriptChecksum::forJson($pretty))->toBe(ScriptChecksum::forJson($compact))
        ->and(ScriptChecksum::forJson($compact))->toBe(hash('sha256', '{"a":{"x":"é/ü","y":[1,2]},"b":1}'));
});

it('builds the canonical JSON with sorted keys, unescaped unicode and slashes, and zero fractions', function (): void {
    expect(ScriptChecksum::canonicalJson('{"z": 1.0, "a": {"d": [3, {"c": 1, "b": 2}], "url": "https://x.y/é"}}'))
        ->toBe('{"a":{"d":[3,{"b":2,"c":1}],"url":"https://x.y/é"},"z":1.0}');
});

it('keeps list order significant', function (): void {
    expect(ScriptChecksum::forJson('[1,2]'))->not->toBe(ScriptChecksum::forJson('[2,1]'));
});

it('keeps empty objects and empty lists apart', function (): void {
    expect(ScriptChecksum::canonicalJson('{"params": {}, "tags": []}'))->toBe('{"params":{},"tags":[]}')
        ->and(ScriptChecksum::forJson('{"params":{}}'))->not->toBe(ScriptChecksum::forJson('{"params":[]}'));
});

it('keeps integers and floats apart', function (): void {
    expect(ScriptChecksum::forJson('{"n":1}'))->not->toBe(ScriptChecksum::forJson('{"n":1.0}'));
});

it('gives the same checksum for a decoded payload and its JSON text', function (): void {
    $payload = ['title' => 'Olá', 'scenes' => [['scene_id' => 's001']], 'params' => new stdClass];

    expect(ScriptChecksum::forPayload($payload))
        ->toBe(ScriptChecksum::forJson('{"scenes":[{"scene_id":"s001"}],"params":{},"title":"Olá"}'));
});

it('rejects invalid JSON', function (): void {
    expect(fn () => ScriptChecksum::forJson('{nope'))->toThrow(JsonException::class);
});
