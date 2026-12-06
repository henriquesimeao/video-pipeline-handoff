<?php

declare(strict_types=1);

use App\Models\Channel;
use App\Models\Character;
use App\Models\CharacterImage;
use App\Models\ProviderPrice;
use App\Models\Script;
use App\Models\ScriptRevision;
use App\Models\Template;
use App\Models\Voice;
use Illuminate\Database\Eloquent\Model;

dataset('domain models', [
    'voice' => Voice::class,
    'character' => Character::class,
    'character image' => CharacterImage::class,
    'channel' => Channel::class,
    'template' => Template::class,
    'script' => Script::class,
    'script revision' => ScriptRevision::class,
    'provider price' => ProviderPrice::class,
]);

it('creates valid records with a lowercase UUID v7 primary key', function (string $modelClass): void {
    /** @var class-string<Model> $modelClass */
    $record = $modelClass::factory()->create();

    expect($record->getKey())->toBeString()->toBeUuidV7()
        ->and($record->getKeyType())->toBe('string')
        ->and($record->getIncrementing())->toBeFalse()
        ->and($modelClass::query()->whereKey($record->getKey())->exists())->toBeTrue();
})->with('domain models');

it('creates several records of every model from the factories', function (string $modelClass): void {
    /** @var class-string<Model> $modelClass */
    $modelClass::factory()->count(3)->create();

    expect($modelClass::query()->count())->toBeGreaterThanOrEqual(3);
})->with('domain models');
