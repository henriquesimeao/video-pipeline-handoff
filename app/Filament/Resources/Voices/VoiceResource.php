<?php

declare(strict_types=1);

namespace App\Filament\Resources\Voices;

use App\Filament\Resources\Voices\Pages\CreateVoice;
use App\Filament\Resources\Voices\Pages\EditVoice;
use App\Filament\Resources\Voices\Pages\ListVoices;
use App\Filament\Resources\Voices\Schemas\VoiceForm;
use App\Filament\Resources\Voices\Tables\VoicesTable;
use App\Models\Voice;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use UnitEnum;

final class VoiceResource extends Resource
{
    protected static ?string $model = Voice::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMicrophone;

    protected static string|UnitEnum|null $navigationGroup = 'Cadastros';

    protected static ?int $navigationSort = 2;

    protected static ?string $modelLabel = 'voz';

    protected static ?string $pluralModelLabel = 'vozes';

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return VoiceForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return VoicesTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListVoices::route('/'),
            'create' => CreateVoice::route('/create'),
            'edit' => EditVoice::route('/{record}/edit'),
        ];
    }

    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return parent::getRecordRouteBindingEloquentQuery()
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }
}
