<?php

declare(strict_types=1);

use App\Domain\Captions\CaptionTimeline;
use App\Domain\Captions\Cue;
use App\Domain\Captions\CueBuilder;
use App\Domain\Captions\SceneAlignmentFile;
use App\Domain\Captions\SrtWriter;
use App\Domain\Captions\VttWriter;
use App\Domain\Captions\Word;
use App\Domain\Captions\WordsJsonWriter;
use App\Domain\Channels\ChannelAudioStyle;
use Tests\Support\AlignmentFixtures;

/**
 * @return list<Cue>
 */
function writerCues(): array
{
    return [
        new Cue('s001', 0, 1_500, ['Hello there.']),
        new Cue('s002', 1_600, 3_723_456, ['Line one', 'line two']),
    ];
}

it('writes SRT', function (): void {
    expect(SrtWriter::write(writerCues()))->toBe(
        "1\n00:00:00,000 --> 00:00:01,500\nHello there.\n\n"
        ."2\n00:00:01,600 --> 01:02:03,456\nLine one\nline two\n",
    );
});

it('writes WebVTT and escapes its special characters', function (): void {
    expect(VttWriter::write(writerCues()))->toBe(
        "WEBVTT\n\n"
        ."00:00:00.000 --> 00:00:01.500\nHello there.\n\n"
        ."00:00:01.600 --> 01:02:03.456\nLine one\nline two\n",
    )->and(VttWriter::write([new Cue('s001', 0, 900, ['A & B <c> -->'])]))->toBe(
        "WEBVTT\n\n00:00:00.000 --> 00:00:00.900\nA &amp; B &lt;c&gt; --&gt;\n",
    )->and(SrtWriter::write([new Cue('s001', 0, 900, ['A & B'])]))->toBe("1\n00:00:00,000 --> 00:00:00,900\nA & B\n");
});

it('handles special characters: SRT replaces only the timing arrow, WebVTT escapes', function (): void {
    $cues = [new Cue('s001', 0, 900, ['A --> B & <i>C</i>', 'Ação “sim” 👋🏽 -->-->'])];

    expect(SrtWriter::write($cues))->toBe(
        "1\n00:00:00,000 --> 00:00:00,900\nA → B & <i>C</i>\nAção “sim” 👋🏽 →→\n",
    )->and(VttWriter::write($cues))->toBe(
        "WEBVTT\n\n00:00:00.000 --> 00:00:00.900\nA --&gt; B &amp; &lt;i&gt;C&lt;/i&gt;\nAção “sim” 👋🏽 --&gt;--&gt;\n",
    );
});

it('writes empty files when there is no cue', function (): void {
    expect(SrtWriter::write([]))->toBe('')
        ->and(VttWriter::write([]))->toBe("WEBVTT\n");
});

it('writes words.json', function (): void {
    $words = [new Word('s001', 'Ever', 0, 180), new Word('s002', 'não/sim', 200, 400, estimated: true)];

    expect(WordsJsonWriter::write($words, 'pt-BR'))->toBe(
        '{"version":1,"language":"pt-BR","words":['
        .'{"scene_id":"s001","text":"Ever","start_ms":0,"end_ms":180},'
        .'{"scene_id":"s002","text":"não/sim","start_ms":200,"end_ms":400}]}',
    );
});

it('turns a small fixture into exact SRT and VTT', function (): void {
    $scenes = array_map(
        static fn (array $file): SceneAlignmentFile => SceneAlignmentFile::fromJson(AlignmentFixtures::json($file)),
        AlignmentFixtures::exampleScenes(),
    );
    $style = new ChannelAudioStyle;
    $cues = CueBuilder::build(CaptionTimeline::build($scenes, $style), CaptionTimeline::totalDurationMs($scenes, $style));

    expect(SrtWriter::write($cues))->toBe(AlignmentFixtures::EXAMPLE_SRT)
        ->and(VttWriter::write($cues))->toBe(AlignmentFixtures::EXAMPLE_VTT);
});
