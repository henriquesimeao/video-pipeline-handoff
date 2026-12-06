<?php

declare(strict_types=1);

namespace App\Filament\Resources\Animations;

use App\Filament\Resources\Animations\Pages\CreateAnimation;
use App\Filament\Resources\Animations\Pages\EditAnimation;
use App\Filament\Resources\Animations\Pages\ListAnimations;
use App\Filament\Resources\Animations\Pages\ViewAnimation;
use App\Filament\Resources\Animations\Schemas\AnimationForm;
use App\Filament\Resources\Animations\Schemas\AnimationInfolist;
use App\Filament\Resources\Animations\Tables\AnimationsTable;
use App\Models\Animation;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use UnitEnum;

/**
 * The animation library (decision 107): Lottie JSON and dotLottie files used by the `lottie` template. Force delete
 * is not offered: a deleted animation keeps its key reserved (decision 39) and its file.
 */
final class AnimationResource extends Resource
{
    protected static ?string $model = Animation::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFilm;

    protected static string|UnitEnum|null $navigationGroup = 'Cadastros';

    protected static ?int $navigationSort = 5;

    protected static ?string $modelLabel = 'animação';

    protected static ?string $pluralModelLabel = 'animações';

    protected static ?string $navigationLabel = 'Animações';

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return AnimationForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return AnimationInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return AnimationsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAnimations::route('/'),
            'create' => CreateAnimation::route('/create'),
            'view' => ViewAnimation::route('/{record}'),
            'edit' => EditAnimation::route('/{record}/edit'),
        ];
    }

    public static function canForceDelete(Model $record): bool
    {
        return false;
    }

    public static function canForceDeleteAny(): bool
    {
        return false;
    }

    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return parent::getRecordRouteBindingEloquentQuery()
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }
}
