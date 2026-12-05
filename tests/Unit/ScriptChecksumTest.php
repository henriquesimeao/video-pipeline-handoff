<?php

declare(strict_types=1);

use App\Domain\Scripts\ScriptChecksum;

it('ignores whitespace and object key order', function (): void {
    $compact = '{"b":1,"a":{"y":[1,2],"x":"é/ü"}}';
    $pretty = "{\n  \"a\": { \"x\": \"\\u00e9\\/\\u00fc\", \"y\": [ 1, 2 ] },\n  \"b\": 1\n}";

    expect(ScriptChecksum::forJson($pretty))->toBe(ScriptChecksum::forJson($compact))
        ->and(ScriptChecksum::forJson($compact))->toBe(hash('sha256', '{"a":{"x":"é/ü","y":[1,2]},"b":1}'));
});

it('builds the canonical JSON with sorted keys and unescaped unicode and slashes', function (): void {
    expect(ScriptChecksum::canonicalJson('{"z": 1.5, "a": {"d": [3, {"c": 1, "b": 2}], "url": "https://x.y/é"}}'))
        ->toBe('{"a":{"d":[3,{"b":2,"c":1}],"url":"https://x.y/é"},"z":1.5}');
});

it('keeps list order significant', function (): void {
    expect(ScriptChecksum::forJson('[1,2]'))->not->toBe(ScriptChecksum::forJson('[2,1]'));
});

it('keeps empty objects and empty lists apart', function (): void {
    expect(ScriptChecksum::canonicalJson('{"params": {}, "tags": []}'))->toBe('{"params":{},"tags":[]}')
        ->and(ScriptChecksum::forJson('{"params":{}}'))->not->toBe(ScriptChecksum::forJson('{"params":[]}'));
});

it('treats floats with an integral value as integers (decision 45)', function (): void {
    expect(ScriptChecksum::forJson('{"zoom": 1.0}'))->toBe(ScriptChecksum::forJson('{"zoom": 1}'))
        ->and(ScriptChecksum::canonicalJson('{"a": 1.0, "b": -0.0, "c": 2e2, "d": [3.0, 0.5], "e": -1.25}'))
        ->toBe('{"a":1,"b":0,"c":200,"d":[3,0.5],"e":-1.25}');
});

it('keeps non-integral and out-of-range floats as floats', function (): void {
    expect(ScriptChecksum::forJson('{"n":1.5}'))->not->toBe(ScriptChecksum::forJson('{"n":1}'))
        ->and(ScriptChecksum::canonicalJson('{"big": 1e20}'))->toBe('{"big":1.0e+20}');
});

it('gives a stored payload the checksum of the imported text', function (): void {
    $imported = '{"params": {"zoom": 1.0, "ratio": 0.5}}';
    // What the `array` cast writes: json_encode without JSON_PRESERVE_ZERO_FRACTION.
    $stored = json_encode(json_decode($imported, true));

    expect($stored)->toBe('{"params":{"zoom":1,"ratio":0.5}}')
        ->and(ScriptChecksum::forJson((string) $stored))->toBe(ScriptChecksum::forJson($imported))
        ->and(ScriptChecksum::forPayload(json_decode((string) $stored, true)))->toBe(ScriptChecksum::forJson($imported));
});

it('gives the same checksum for a decoded payload and its JSON text', function (): void {
    $payload = ['title' => 'Olá', 'scenes' => [['scene_id' => 's001']], 'params' => new stdClass];

    expect(ScriptChecksum::forPayload($payload))
        ->toBe(ScriptChecksum::forJson('{"scenes":[{"scene_id":"s001"}],"params":{},"title":"Olá"}'));
});

it('rejects invalid JSON', function (): void {
    expect(fn () => ScriptChecksum::forJson('{nope'))->toThrow(JsonException::class);
});
