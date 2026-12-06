<?php

declare(strict_types=1);

namespace App\Filament\Resources\Animations\Tables;

use App\Enums\AnimationFormat;
use App\Filament\Actions\DeleteAnimationAction;
use App\Filament\Support\TrashedLabel;
use App\Models\Animation;
use App\Models\Channel;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Animation list (decision 107): name, key (click to copy: the skill writes it in `visual.params.animation`), scope,
 * length, size, loop and licence. Soft delete and restore only: the file stays on disk.
 */
final class AnimationsTable
{
    public const string GLOBAL_SCOPE = 'global';

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('channel'))
            ->columns([
                TextColumn::make('name')
                    ->label('Nome')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('key')
                    ->label('Chave')
                    ->fontFamily('mono')
                    ->copyable()
                    ->copyMessage('Chave copiada')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('scope')
                    ->label('Escopo')
                    ->badge()
                    ->state(fn (Animation $record): string => TrashedLabel::for($record->channel, 'name') ?? 'Global')
                    ->color(fn (Animation $record): string => $record->channel_id === null ? 'gray' : 'info'),
                TextColumn::make('duration')
                    ->label('Duração')
                    ->state(fn (Animation $record): string => self::durationLabel($record)),
                TextColumn::make('size_bytes')
                    ->label('Arquivo')
                    ->formatStateUsing(fn (int $state, Animation $record): string => $record->format->label().' · '.self::sizeLabel($state)),
                TextColumn::make('loopable')
                    ->label('Repete')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Sim' : 'Não')
                    ->color(fn (bool $state): string => $state ? 'success' : 'gray'),
                TextColumn::make('license')
                    ->label('Licença')
                    ->placeholder('—')
                    ->toggleable(),
            ])
            ->defaultSort('key')
            ->filters([
                SelectFilter::make('scope')
                    ->label('Escopo')
                    ->options(fn (): array => [
                        self::GLOBAL_SCOPE => 'Global',
                        ...Channel::query()->orderBy('name')->pluck('name', 'id')->all(),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        null, '' => $query,
                        self::GLOBAL_SCOPE => $query->whereNull('channel_id'),
                        default => $query->where('channel_id', $data['value']),
                    }),
                SelectFilter::make('format')
                    ->label('Formato')
                    ->options(self::formatOptions()),
                TrashedFilter::make(),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                DeleteAnimationAction::make(),
                RestoreAction::make(),
            ]);
    }

    /**
     * "2,00 s (60 quadros a 30 qps)".
     */
    public static function durationLabel(Animation $animation): string
    {
        return sprintf(
            '%s s (%d quadros a %s qps)',
            number_format($animation->durationSeconds(), 2, ',', '.'),
            $animation->frames,
            rtrim(rtrim(number_format($animation->fpsValue(), 3, ',', ''), '0'), ','),
        );
    }

    public static function sizeLabel(int $bytes): string
    {
        return $bytes >= 1_048_576
            ? number_format($bytes / 1_048_576, 1, ',', '.').' MB'
            : number_format(max(1, $bytes) / 1024, 1, ',', '.').' KB';
    }

    /**
     * @return array<string, string>
     */
    private static function formatOptions(): array
    {
        $options = [];

        foreach (AnimationFormat::cases() as $format) {
            $options[$format->value] = $format->label();
        }

        return $options;
    }
}
