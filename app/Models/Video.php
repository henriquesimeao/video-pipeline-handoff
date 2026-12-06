<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Audio\ElevenLabs\TtsResult;
use App\Domain\Render\RenderProduction;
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
 * `test_mode` (decision 93): a test video, produced when the ElevenLabs plan cannot generate `pcm_44100`. Its
 * narration is PCM 24 kHz ({@see audioSampleRate()}), it has a track only when the plan allows music, its costs are
 * recorded as usual, and it can never be uploaded ({@see canUpload()}).
 *
 * `thumbnail_asset_id` (decision 99): the thumbnail option the owner chose among the three of the video (a `thumbnail`
 * asset with `meta.kind` `option`); null until one is chosen. Set with `forceFill` by the thumbnail service only.
 *
 * @property VideoKind $kind
 * @property VideoStatus $status
 * @property Renderer $renderer
 * @property bool $test_mode
 * @property string|null $thumbnail_asset_id
 */
#[Fillable([
    'script_revision_id',
    'kind',
    'short_key',
    'renderer',
    'test_mode',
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
     * The chosen thumbnail option (decision 99).
     *
     * @return BelongsTo<Asset, $this>
     */
    public function thumbnail(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'thumbnail_asset_id');
    }

    /**
     * Whether the video may be sent to YouTube (Phase 5): never for a test video (decision 93), nor for a long video
     * without a chosen thumbnail (decision 99; a Short has no thumbnail step, decision 101), nor while its final
     * render is out of date with its scenes or narration ({@see RenderProduction::finalIsStale()}, T14f H1).
     */
    public function canUpload(): bool
    {
        return $this->test_mode !== true
            && ($this->kind !== VideoKind::Long || $this->getAttribute('thumbnail_asset_id') !== null)
            && ! app(RenderProduction::class)->finalIsStale($this);
    }

    /**
     * PCM rate of the video's narration: 24 kHz for a test video, else the production 44.1 kHz (decisions 53, 93).
     */
    public function audioSampleRate(): int
    {
        return $this->test_mode === true ? TtsResult::TEST_SAMPLE_RATE : TtsResult::SAMPLE_RATE;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => VideoKind::class,
            'renderer' => Renderer::class,
            'test_mode' => 'boolean',
            'status' => VideoStatus::class,
            'duration_ms' => 'integer',
            'seo' => 'array',
            'published_at' => 'datetime',
        ];
    }
}
