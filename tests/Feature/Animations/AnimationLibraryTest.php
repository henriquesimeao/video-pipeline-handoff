<?php

declare(strict_types=1);

use App\Domain\Animations\AnimationFileException;
use App\Domain\Animations\AnimationInUseException;
use App\Domain\Animations\AnimationLibrary;
use App\Domain\Animations\AnimationReferences;
use App\Enums\AnimationFormat;
use App\Enums\VideoStatus;
use App\Models\Animation;
use App\Models\Channel;
use App\Models\Video;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AnimationFakes;

beforeEach(function (): void {
    Storage::fake('local');
});

/**
 * A video in `$status` whose script revision has a `lottie` scene using `$key`, on a new channel; the script is titled
 * `$title`.
 */
function lottieVideo(string $key, VideoStatus $status = VideoStatus::Review, string $title = 'Why elevators almost never fall'): Video
{
    return AnimationFakes::video($key, $status, $title);
}

/**
 * The channel a video's script belongs to.
 */
function videoChannel(Video $video): Channel
{
    return AnimationFakes::channelOf($video);
}

describe('creating', function (): void {
    it('stores the file under animations/<id> and reads its properties from it', function (): void {
        $json = AnimationFakes::json(['fr' => 24, 'op' => 48, 'w' => 640, 'h' => 360]);

        $animation = app(AnimationLibrary::class)->create(
            ['key' => 'gears', 'name' => 'Gears', 'loopable' => true, 'license' => 'Lottie Simple License', 'tags' => ['gear', 'machine']],
            AnimationFakes::file($json),
        );

        $animation->refresh();

        expect($animation->getKey())->toBeUuidV7()
            ->and($animation->disk)->toBe('local')
            ->and($animation->path)->toMatch("#^animations/{$animation->getKey()}-[0-9a-z]{8}\\.json$#")
            ->and($animation->format)->toBe(AnimationFormat::Json)
            ->and($animation->frames)->toBe(48)
            ->and($animation->fps)->toBe('24.000')
            ->and($animation->width)->toBe(640)
            ->and($animation->height)->toBe(360)
            ->and($animation->sha256)->toBe(hash('sha256', $json))
            ->and($animation->size_bytes)->toBe(strlen($json))
            ->and($animation->loopable)->toBeTrue()
            ->and($animation->license)->toBe('Lottie Simple License')
            ->and($animation->tags)->toBe(['gear', 'machine'])
            ->and($animation->channel_id)->toBeNull()
            ->and(Storage::disk('local')->get($animation->path))->toBe($json)
            ->and($animation->durationSeconds())->toBe(2.0);
    });

    it('stores a dotLottie as .lottie', function (): void {
        $path = AnimationFakes::dotLottie(['op' => 90]);

        $animation = app(AnimationLibrary::class)->create(['key' => 'pulley', 'name' => 'Pulley'], $path);

        expect($animation->path)->toMatch("#^animations/{$animation->getKey()}-[0-9a-z]{8}\\.lottie$#")
            ->and($animation->format)->toBe(AnimationFormat::Lottie)
            ->and($animation->frames)->toBe(90)
            ->and($animation->loopable)->toBeFalse()
            ->and(Storage::disk('local')->get($animation->path))->toBe((string) file_get_contents($path));
    });

    it('stores nothing when the file is not an acceptable animation', function (): void {
        expect(fn () => app(AnimationLibrary::class)->create(['key' => 'bad', 'name' => 'Bad'], AnimationFakes::file('{"fr": 30}')))
            ->toThrow(AnimationFileException::class);

        expect(Animation::withTrashed()->count())->toBe(0)
            ->and(Storage::disk('local')->allFiles('animations'))->toBe([]);
    });

    it('removes the file again when the row cannot be saved', function (): void {
        Animation::factory()->create(['key' => 'gears']);

        expect(fn () => app(AnimationLibrary::class)->create(['key' => 'gears', 'name' => 'Again'], AnimationFakes::file(AnimationFakes::json())))
            ->toThrow(UniqueConstraintViolationException::class);

        expect(Storage::disk('local')->allFiles('animations'))->toBe([]);
    });

    it('keeps a key unique among globals and per channel, deleted ones included', function (): void {
        $channel = Channel::factory()->create();
        $other = Channel::factory()->create();
        $global = Animation::factory()->create(['key' => 'gears']);
        Animation::factory()->for($channel)->create(['key' => 'gears']);
        Animation::factory()->for($other)->create(['key' => 'gears']);

        expect(fn () => Animation::factory()->create(['key' => 'gears']))->toThrow(UniqueConstraintViolationException::class)
            ->and(fn () => Animation::factory()->for($channel)->create(['key' => 'gears']))->toThrow(UniqueConstraintViolationException::class);

        $global->delete();

        expect(fn () => Animation::factory()->create(['key' => 'gears']))->toThrow(UniqueConstraintViolationException::class);
    });
});

describe('replacing the file', function (): void {
    it('re-reads the properties, writes a new path and removes the old file after the commit', function (): void {
        $library = app(AnimationLibrary::class);
        $animation = $library->create(['key' => 'gears', 'name' => 'Gears'], AnimationFakes::file(AnimationFakes::json()));
        $old = $animation->path;
        $json = AnimationFakes::json(['fr' => 60, 'op' => 120, 'w' => 100, 'h' => 100]);

        $library->replaceFile($animation, AnimationFakes::file($json));
        $animation->refresh();

        expect($animation->path)->not->toBe($old)
            ->and($animation->path)->toMatch("#^animations/{$animation->getKey()}-[0-9a-z]{8}\\.json$#")
            ->and($animation->frames)->toBe(120)
            ->and($animation->fps)->toBe('60.000')
            ->and($animation->width)->toBe(100)
            ->and($animation->sha256)->toBe(hash('sha256', $json))
            ->and(Storage::disk('local')->get($animation->path))->toBe($json)
            ->and(Storage::disk('local')->exists($old))->toBeFalse()
            ->and(Storage::disk('local')->allFiles('animations'))->toBe([$animation->path]);
    });

    it('moves to the new extension and removes the old file', function (): void {
        $library = app(AnimationLibrary::class);
        $animation = $library->create(['key' => 'gears', 'name' => 'Gears'], AnimationFakes::file(AnimationFakes::json()));
        $old = $animation->path;

        $library->replaceFile($animation, AnimationFakes::dotLottie(['op' => 30]));
        $animation->refresh();

        expect($animation->format)->toBe(AnimationFormat::Lottie)
            ->and($animation->path)->toEndWith('.lottie')
            ->and($animation->frames)->toBe(30)
            ->and(Storage::disk('local')->exists($old))->toBeFalse()
            ->and(Storage::disk('local')->allFiles('animations'))->toBe([$animation->path]);
    });

    it('keeps the old animation when the new file is refused', function (): void {
        $library = app(AnimationLibrary::class);
        $animation = $library->create(['key' => 'gears', 'name' => 'Gears'], AnimationFakes::file(AnimationFakes::json()));
        $sha = $animation->sha256;

        expect(fn () => $library->replaceFile($animation, AnimationFakes::file(AnimationFakes::json(['layers' => [['x' => 'time']]]))))
            ->toThrow(AnimationFileException::class);

        expect($animation->refresh()->sha256)->toBe($sha)
            ->and(Storage::disk('local')->get($animation->path))->toBe(AnimationFakes::json());
    });

    it('keeps the old file and row when the row cannot be saved, and removes the new file', function (): void {
        $library = app(AnimationLibrary::class);
        $animation = $library->create(['key' => 'gears', 'name' => 'Gears'], AnimationFakes::file(AnimationFakes::json()));
        $path = $animation->path;
        $sha = $animation->sha256;
        Animation::factory()->create(['key' => 'taken']);

        // The new file is written first; the row then fails on the unique key.
        expect(fn () => $library->update($animation, ['key' => 'taken'], AnimationFakes::file(AnimationFakes::json(['op' => 99]))))
            ->toThrow(UniqueConstraintViolationException::class);

        $fresh = Animation::query()->findOrFail($animation->getKey());

        expect($fresh->path)->toBe($path)
            ->and($fresh->key)->toBe('gears')
            ->and($fresh->sha256)->toBe($sha)
            ->and($fresh->frames)->toBe(60)
            ->and($animation->path)->toBe($path)
            ->and($animation->key)->toBe('gears')
            ->and(Storage::disk('local')->allFiles('animations'))->toBe([$path])
            ->and(Storage::disk('local')->get($path))->toBe(AnimationFakes::json());
    });

    it('updates the metadata and the file in one step', function (): void {
        $library = app(AnimationLibrary::class);
        $animation = $library->create(['key' => 'gears', 'name' => 'Gears'], AnimationFakes::file(AnimationFakes::json()));

        $library->update($animation, ['name' => 'Better gears', 'loopable' => true], AnimationFakes::file(AnimationFakes::json(['op' => 90])));
        $animation->refresh();

        expect($animation->name)->toBe('Better gears')
            ->and($animation->loopable)->toBeTrue()
            ->and($animation->frames)->toBe(90);
    });

    it('refuses to replace the file while an unpublished video uses the animation', function (VideoStatus $status): void {
        $library = app(AnimationLibrary::class);
        $animation = $library->create(['key' => 'gears', 'name' => 'Gears'], AnimationFakes::file(AnimationFakes::json()));
        lottieVideo('gears', $status, title: 'The brake story');

        expect(fn () => $library->replaceFile($animation, AnimationFakes::file(AnimationFakes::json(['op' => 99]))))
            ->toThrow(AnimationInUseException::class, 'trocar o arquivo');

        expect($animation->refresh()->frames)->toBe(60)
            ->and(Storage::disk('local')->allFiles('animations'))->toBe([$animation->path]);
    })->with([
        'in review' => VideoStatus::Review,
        'approved' => VideoStatus::Approved,
        'failed' => VideoStatus::Failed,
    ]);

    it('replaces the file once the videos using it are published', function (): void {
        $library = app(AnimationLibrary::class);
        $animation = $library->create(['key' => 'gears', 'name' => 'Gears'], AnimationFakes::file(AnimationFakes::json()));
        lottieVideo('gears', VideoStatus::Published);

        $library->replaceFile($animation, AnimationFakes::file(AnimationFakes::json(['op' => 99])));

        expect($animation->refresh()->frames)->toBe(99);
    });
});

describe('changing the key or the channel of a used animation', function (): void {
    it('refuses a new key or channel while an unpublished video uses it', function (string $change): void {
        $animation = Animation::factory()->create(['key' => 'gears']);
        lottieVideo('gears', VideoStatus::Approved, title: 'The brake story');

        $attributes = $change === 'key' ? ['key' => 'other'] : ['channel_id' => Channel::factory()->create()->getKey()];

        expect(fn () => app(AnimationLibrary::class)->update($animation, $attributes))
            ->toThrow(AnimationInUseException::class, 'mudar a chave ou o canal');

        $fresh = $animation->fresh();

        expect($fresh?->key)->toBe('gears')
            ->and($fresh?->channel_id)->toBeNull()
            ->and($animation->key)->toBe('gears');
    })->with(['key', 'channel']);

    it('refuses the same change made directly on the model', function (): void {
        $animation = Animation::factory()->create(['key' => 'gears']);
        lottieVideo('gears');

        expect(fn () => $animation->update(['key' => 'other']))->toThrow(AnimationInUseException::class);
    });

    it('lets the metadata change while the animation is used', function (): void {
        $animation = Animation::factory()->create(['key' => 'gears', 'name' => 'Old']);
        lottieVideo('gears');

        app(AnimationLibrary::class)->update($animation, ['name' => 'New', 'key' => 'gears', 'license' => 'CC0']);

        expect($animation->fresh()?->name)->toBe('New');
    });

    it('allows the change once no unpublished video uses it', function (): void {
        $animation = Animation::factory()->create(['key' => 'gears']);
        lottieVideo('gears', VideoStatus::Published);

        app(AnimationLibrary::class)->update($animation, ['key' => 'other']);

        expect($animation->fresh()?->key)->toBe('other');
    });
});

describe('resolving a key for a channel (decision 34)', function (): void {
    it('prefers the channel animation over the global one', function (): void {
        $channel = Channel::factory()->create();
        $global = Animation::factory()->create(['key' => 'gears']);
        $own = Animation::factory()->for($channel)->create(['key' => 'gears']);

        expect(Animation::resolveFor($channel, 'gears')?->getKey())->toBe($own->getKey())
            ->and(Animation::resolveFor(Channel::factory()->create(), 'gears')?->getKey())->toBe($global->getKey());
    });

    it('never resolves the animation of another channel, a deleted one or an unknown key', function (): void {
        $channel = Channel::factory()->create();
        Animation::factory()->for(Channel::factory()->create())->create(['key' => 'other_channel']);
        Animation::factory()->create(['key' => 'deleted'])->delete();

        expect(Animation::resolveFor($channel, 'other_channel'))->toBeNull()
            ->and(Animation::resolveFor($channel, 'deleted'))->toBeNull()
            ->and(Animation::resolveFor($channel, 'nothing'))->toBeNull();
    });

    it('falls back to the global one when the channel animation is deleted', function (): void {
        $channel = Channel::factory()->create();
        $global = Animation::factory()->create(['key' => 'gears']);
        Animation::factory()->for($channel)->create(['key' => 'gears'])->delete();

        expect(Animation::resolveFor($channel, 'gears')?->getKey())->toBe($global->getKey());
    });
});

describe('deleting an animation used by an unpublished video', function (): void {
    it('refuses while an unpublished video uses its key', function (VideoStatus $status): void {
        $animation = Animation::factory()->create(['key' => 'gears']);
        lottieVideo('gears', $status, title: 'The brake story');

        expect(fn () => $animation->delete())->toThrow(AnimationInUseException::class, '«The brake story»');

        expect($animation->fresh()?->trashed())->toBeFalse();
    })->with([
        'draft' => VideoStatus::Draft,
        'producing' => VideoStatus::Producing,
        'paused for budget' => VideoStatus::PausedBudget,
        'in review' => VideoStatus::Review,
        'approved' => VideoStatus::Approved,
        'failed' => VideoStatus::Failed,
    ]);

    it('names the animation and the videos in the message', function (): void {
        $animation = Animation::factory()->create(['key' => 'gears']);
        lottieVideo('gears', title: 'First');
        lottieVideo('gears', VideoStatus::Producing, title: 'Second');
        lottieVideo('gears', VideoStatus::Draft, title: 'First');

        try {
            $animation->delete();
            $this->fail('The animation was deleted.');
        } catch (AnimationInUseException $exception) {
            expect($exception->getMessage())->toBe('A animação «gears» é usada por vídeos que ainda não foram publicados («First», «Second»): espere esses vídeos serem publicados antes de excluí-la.')
                ->and($exception->action)->toBe(AnimationInUseException::DELETE);
        }
    });

    it('names five videos and counts the rest', function (): void {
        $animation = Animation::factory()->create(['key' => 'gears']);
        foreach (['A', 'B', 'C', 'D', 'E', 'F', 'G'] as $title) {
            lottieVideo('gears', title: $title);
        }

        expect(fn () => $animation->delete())
            ->toThrow(AnimationInUseException::class, '(«A», «B», «C», «D», «E» e mais 2)');
    });

    it('allows deleting when the videos are published or use other animations', function (): void {
        $animation = Animation::factory()->create(['key' => 'gears']);
        lottieVideo('gears', VideoStatus::Published);
        lottieVideo('pulley', VideoStatus::Review);

        $animation->delete();

        expect($animation->fresh()?->trashed())->toBeTrue();
    });

    it('allows deleting an animation no video mentions', function (): void {
        $animation = Animation::factory()->create(['key' => 'gears']);
        Video::factory()->create(['status' => VideoStatus::Producing]);

        $animation->delete();

        expect(Animation::query()->count())->toBe(0)
            ->and(Animation::withTrashed()->count())->toBe(1);
    });

    it('lets a channel animation block only the videos of its own channel', function (): void {
        $video = lottieVideo('gears', VideoStatus::Review);
        $elsewhere = Animation::factory()->for(Channel::factory()->create())->create(['key' => 'gears']);
        $own = Animation::factory()->for(videoChannel($video))->create(['key' => 'gears']);

        $elsewhere->delete();

        expect($elsewhere->fresh()?->trashed())->toBeTrue()
            ->and(fn () => $own->delete())->toThrow(AnimationInUseException::class);
    });

    it('does not let a global animation be blocked by a channel that has its own with the same key', function (): void {
        $global = Animation::factory()->create(['key' => 'gears']);
        $video = lottieVideo('gears', VideoStatus::Review);

        expect(app(AnimationReferences::class)->blockingVideos($global))->toBe(['titles' => ['Why elevators almost never fall'], 'more' => 0]);

        Animation::factory()->for(videoChannel($video))->create(['key' => 'gears']);

        expect(app(AnimationReferences::class)->blockingVideos($global))->toBe(['titles' => [], 'more' => 0]);

        $global->delete();

        expect($global->fresh()?->trashed())->toBeTrue();
    });

    it('lists at most five titles and counts the others', function (): void {
        $animation = Animation::factory()->create(['key' => 'gears']);
        foreach (['A', 'B', 'C', 'D', 'E', 'F'] as $title) {
            lottieVideo('gears', title: $title);
        }

        expect(app(AnimationReferences::class)->blockingVideos($animation))->toBe(['titles' => ['A', 'B', 'C', 'D', 'E'], 'more' => 1])
            ->and(app(AnimationReferences::class)->blockingVideos($animation, 3))->toBe(['titles' => ['A', 'B', 'C'], 'more' => 3]);
    });

    it('refuses force deleting too', function (): void {
        $animation = Animation::factory()->create(['key' => 'gears']);
        lottieVideo('gears');

        expect(fn () => $animation->forceDelete())->toThrow(AnimationInUseException::class);
    });
});
