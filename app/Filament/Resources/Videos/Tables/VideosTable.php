<?php

declare(strict_types=1);

namespace App\Filament\Resources\Videos\Tables;

use App\Enums\Renderer;
use App\Enums\VideoKind;
use App\Enums\VideoStatus;
use App\Filament\Resources\Videos\Support\VideoFigures;
use App\Filament\Support\TrashedLabel;
use App\Models\Channel;
use App\Models\Video;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Only a view action and no bulk actions: videos are never edited or deleted from the panel.
 */
final class VideosTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->with(['scriptRevision' => fn ($revision) => $revision->select(['id', 'script_id', 'revision']), 'scriptRevision.script'])
                ->withSum('costLedger as real_cost_usd', 'cost_usd')
                ->withSum('steps as estimated_cost_usd', 'estimated_cost_usd'))
            ->columns([
                TextColumn::make('script_title')
                    ->label('Roteiro')
                    ->state(fn (Video $record): ?string => VideoFigures::scriptTitle($record))
                    ->description(fn (Video $record): string => sprintf('revisão %d', $record->scriptRevision->revision ?? 0)),
                TextColumn::make('kind')
                    ->label('Tipo')
                    ->badge()
                    ->formatStateUsing(fn (VideoKind $state): string => $state->label()),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (VideoStatus $state): string => $state->label())
                    ->color(fn (VideoStatus $state): string => self::statusColor($state)),
                TextColumn::make('test_badge')
                    ->label('Teste')
                    ->badge()
                    ->color('warning')
                    ->state(fn (Video $record): ?string => self::testBadge($record))
                    ->tooltip(fn (Video $record): ?string => self::testBadge($record) === null ? null : self::TEST_TOOLTIP),
                TextColumn::make('renderer')
                    ->label('Renderizador')
                    ->formatStateUsing(fn (Renderer $state): string => $state->label()),
                TextColumn::make('duration_ms')
                    ->label('Duração')
                    ->formatStateUsing(fn (?int $state): ?string => VideoFigures::duration($state))
                    ->placeholder('—'),
                TextColumn::make('real_cost_usd')
                    ->label('Custo real × estimado')
                    ->state(fn (Video $record): string => VideoFigures::usd($record->getAttribute('real_cost_usd'))
                        .' / '.VideoFigures::usd($record->getAttribute('estimated_cost_usd'))),
                TextColumn::make('created_at')
                    ->label('Criado em')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('status')
                    ->label('Status')
                    ->options(collect(VideoStatus::cases())
                        ->mapWithKeys(fn (VideoStatus $status): array => [$status->value => $status->label()])
                        ->all()),
                SelectFilter::make('channel')
                    ->label('Canal')
                    ->options(fn (): array => Channel::withTrashed()
                        ->orderBy('name')
                        ->get()
                        ->mapWithKeys(fn (Channel $channel): array => [$channel->getKey() => (string) TrashedLabel::for($channel, 'name')])
                        ->all())
                    ->query(fn (Builder $query, array $data): Builder => blank($data['value'] ?? null)
                        ? $query
                        : $query->whereHas('scriptRevision.script', fn (Builder $script): Builder => $script->where('channel_id', $data['value']))),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    /** Tooltip of the «Teste» badge (decision 93). */
    public const string TEST_TOOLTIP = 'Vídeo de teste: narração em 24 kHz; não pode ser enviado ao YouTube.';

    /**
     * «Teste» for a test video (decision 93), null otherwise.
     */
    public static function testBadge(Video $video): ?string
    {
        return $video->test_mode ? 'Teste' : null;
    }

    public static function statusColor(VideoStatus $status): string
    {
        return match ($status) {
            VideoStatus::Producing => 'info',
            VideoStatus::PausedBudget => 'warning',
            VideoStatus::Failed => 'danger',
            VideoStatus::Approved, VideoStatus::Published => 'success',
            VideoStatus::Draft, VideoStatus::Review => 'gray',
        };
    }
}
