<?php

declare(strict_types=1);

use App\Rules\JsonObject;

/**
 * Messages {@see JsonObject} reports for a value.
 *
 * @return list<string>
 */
function jsonObjectFailures(string $value): array
{
    $failures = [];
    (new JsonObject)->validate('campo', $value, function (string $message) use (&$failures): void {
        $failures[] = $message;
    });

    return $failures;
}

it('flags a number out of range deep inside lists of objects', function (string $json): void {
    expect(jsonObjectFailures($json))->toBe(['Número fora do intervalo suportado.']);
})->with([
    'object in a list in an object in a list' => '{"a": [{"b": [1, {"c": 1e400}]}]}',
    'negative, in a list of lists' => '{"a": [[0.5], [[-1e400]]]}',
]);

it('accepts the text "1e400" and finite numbers', function (): void {
    expect(jsonObjectFailures('{"a": "1e400", "b": [{"c": 1e300, "d": "-1e400"}]}'))->toBe([]);
});
