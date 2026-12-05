<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Renderer;
use App\Enums\VideoKind;
use App\Enums\VideoStatus;
use Database\Factories\VideoFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A video produced from a script revision: the long video, or a Short identified by `short_key` (e.g. `sh01`).
 * A revision may be produced more than once. `renderer` is resolved when production starts.
 *
 * @property VideoKind $kind
 * @property VideoStatus $status
 * @property Renderer $renderer
 */
#[Fillable([
    'script_revision_id',
    'kind',
    'short_key',
    'renderer',
    'status',
    'duration_ms',
    'youtube_video_id',
    'published_at',
])]
final class Video extends Model
{
    /** @use HasFactory<VideoFactory> */
    use HasFactory, HasUuids;

    /**
     * @return BelongsTo<ScriptRevision, $this>
     */
    public function scriptRevision(): BelongsTo
    {
        return $this->belongsTo(ScriptRevision::class);
    }

    /**
     * @return HasMany<PipelineStep, $this>
     */
    public function steps(): HasMany
    {
        return $this->hasMany(PipelineStep::class);
    }

    /**
     * @return HasMany<Asset, $this>
     */
    public function assets(): HasMany
    {
        return $this->hasMany(Asset::class);
    }

    /**
     * @return HasMany<CostLedger, $this>
     */
    public function costLedger(): HasMany
    {
        return $this->hasMany(CostLedger::class);
    }

    /**
     * @return HasMany<BudgetApproval, $this>
     */
    public function budgetApprovals(): HasMany
    {
        return $this->hasMany(BudgetApproval::class);
    }

    /**
     * Most recent budget approval (greatest `approved_at`; ties broken by the time-ordered id). Its limit is the
     * video's budget (decision 59).
     *
     * @return HasOne<BudgetApproval, $this>
     */
    public function latestBudgetApproval(): HasOne
    {
        return $this->hasOne(BudgetApproval::class)->ofMany(['approved_at' => 'max', 'id' => 'max']);
    }

    /**
     * Channel that owns the video (through the revision's script), including a soft-deleted one: history and
     * budgets keep working after the channel is removed from the catalog.
     */
    public function resolveChannel(): Channel
    {
        $channelId = Script::query()
            ->join('script_revisions', 'script_revisions.script_id', '=', 'scripts.id')
            ->where('script_revisions.id', $this->script_revision_id)
            ->value('scripts.channel_id');

        return Channel::withTrashed()->findOrFail($channelId);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => VideoKind::class,
            'renderer' => Renderer::class,
            'status' => VideoStatus::class,
            'duration_ms' => 'integer',
            'seo' => 'array',
            'published_at' => 'datetime',
        ];
    }
}
