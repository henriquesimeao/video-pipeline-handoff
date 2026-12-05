<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Validator;

it('returns validation messages in Portuguese', function (): void {
    $validator = Validator::make([], ['name' => ['required']]);

    expect(app()->getLocale())->toBe('pt_BR')
        ->and($validator->fails())->toBeTrue()
        ->and($validator->errors()->first('name'))->toBe('O campo nome é obrigatório.');
});
