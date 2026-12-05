<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Domain\Audio\ElevenLabs\ElevenLabsAccount;
use App\Domain\Audio\SceneAudioGenerator;
use App\Domain\Costs\CostMath;
use App\Domain\Costs\QuotaGate;
use App\Domain\Costs\UsdFormat;
use App\Models\CostLedger;
use Carbon\CarbonImmutable;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * «Créditos ElevenLabs» (decisions 57 and 60): the account's credits in the current cycle (reading cached 5 min,
 * "indisponível" when it fails), the extra credits approved for the cycle and the ElevenLabs cost of this month
 * (São Paulo calendar month) from `cost_ledger`.
 */
final class ElevenLabsCreditsWidget extends StatsOverviewWidget
{
    protected ?string $heading = 'Créditos ElevenLabs';

    protected ?string $pollingInterval = null;

    protected static ?int $sort = 2;

    /**
     * @return array<Stat>
     */
    protected function getStats(): array
    {
        $subscription = app(ElevenLabsAccount::class)->trySubscription(ElevenLabsAccount::PANEL_MAX_AGE_SECONDS);
        $quota = $subscription === null ? null : ElevenLabsAccount::quota($subscription);
        $timezone = (string) config('app.display_timezone');

        return [
            Stat::make('Usados no ciclo', $subscription === null
                ? 'indisponível'
                : UsdFormat::credits($subscription->characterCount).' de '.UsdFormat::credits($subscription->characterLimit))
                ->description($subscription === null ? 'Não foi possível ler a conta da ElevenLabs.' : null),
            Stat::make('Renovação', match (true) {
                $subscription === null => 'indisponível',
                $subscription->resetsAt === null => '—',
                default => $subscription->resetsAt->setTimezone($timezone)->format('d/m/Y H:i'),
            })->description('Horário de São Paulo'),
            Stat::make('Extras aprovados no ciclo', $quota === null
                ? '—'
                : UsdFormat::credits(app(QuotaGate::class)->check($quota, 0)->approvedExtra)),
            Stat::make('Custo ElevenLabs no mês', UsdFormat::usd(self::monthCost($timezone), 4))
                ->description('Registrado no cost_ledger'),
        ];
    }

    /**
     * Sum of the ElevenLabs `cost_ledger` rows of the current calendar month in `$timezone`.
     */
    public static function monthCost(string $timezone): string
    {
        $start = CarbonImmutable::now($timezone)->startOfMonth()->utc();
        $end = $start->setTimezone($timezone)->addMonth()->startOfMonth()->utc();

        $sum = CostLedger::query()
            ->where('provider', SceneAudioGenerator::PROVIDER)
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->sum('cost_usd');

        return CostMath::amount(is_string($sum) ? $sum : '0');
    }
}
