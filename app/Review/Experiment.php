<?php

namespace App\Review;

use App\Models\Clip;
use App\Models\ReviewRun;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class Experiment
{
    const DURATIONS = ['A' => 12000000, 'B' => 48000000, 'C' => 24000000, 'D' => 6000000];

    const MATRIX = [['D', '诊断'], ['A', 'P1'], ['B', 'P1'], ['C', 'P1'], ['B', 'P2'], ['B', 'P3'], ['C', 'P4']];

    const COMMON = '用中文独立审片。只依据这次实际看到的画面。说明人物、动作、可见细节、判断依据和把握，分清艺术夸张与制作疑点。没有看清可以直接说，不猜时间码，不刻意找错。请勿调用外部工具。除明确要求边看边说外，等收到播放结束的提示后再统一回答。总结末尾说“评审完毕”。';

    const PROMPTS = [
        '诊断' => '观察这段无声画面。播放结束后用中文按出现顺序描述颜色与形状的变化。没看清请直说。最后说“评审完毕”。',
        'P1' => '请以动作导演的视角，审看人物表演、动作自然度、人体结构、重心、力量传递和镜头衔接。按影响程度列出你独立观察到的问题、对应画面和修改建议，也指出值得保留的处理。',
        'P2' => '只审查两名人物的肩、肘、腕、手掌和手指。分别给出值得保留与值得调整的动作，解释和前后姿势的关系，说明哪些无法判断。',
        'P3' => '请边看边说。每发现一处明显疑点，立即用一句话指出人物、动作和可见依据。无疑点时保持安静，避免连续解说。播放结束后单独汇总，不将片后补充冒充实时发现。',
        'P4' => '以下是作者的假设，可能全错。逐项回答同意、部分同意、不同意或无法判断，给出画面证据、其他解释和是否值得修改。',
    ];

    // P1 A/B/C intentionally differ by role and preset duration. Compare
    // only otherwise matching conditions, excluding arbitrary local clips.
    public static function comparison(Clip $clip, ReviewRun $run): ?string
    {
        if ($run->round === 0 || (! $clip->synthetic && $clip->mapping !== 'preset48')) {
            return null;
        }
        $sampling = $run->sampling;
        ksort($sampling);

        return hash('sha256', json_encode([$run->mode, $run->revision, $run->model, $run->prompt_hash,
            $clip->synthetic, $clip->mapping, $sampling], JSON_THROW_ON_ERROR));
    }

    public static function draft(Request $request, Clip $clip): array
    {
        $data = Input::only($request, [
            'round' => 'required|integer|between:0,6', 'mode' => 'required|in:mock,live',
            'hypotheses' => [Rule::requiredIf($request->integer('round') === 6), 'prohibited_unless:round,6', 'nullable', 'string', 'max:2000'],
            'confirmed' => 'required_if:round,6|prohibited_unless:round,6|accepted_if:round,6',
            'width' => 'required|integer|between:1,1920', 'height' => 'required|integer|between:1,1920',
            'driver' => 'required|in:frame,timer,synthetic',
        ]);
        $round = (int) $data['round'];
        [$role,$template] = self::MATRIX[$round];
        abort_unless($clip->role === $role, 422, '素材与轮次不符');
        $live = $data['mode'] === 'live';
        abort_if($live && (! Budget::enabled() || ($clip->synthetic && $round !== 0)), 403, '实测未开启或素材不符');
        $instructions = ($round === 0 ? '' : self::COMMON."\n").self::PROMPTS[$template];
        if ($round === 6) {
            $instructions .= "\n".$data['hypotheses'];
        }

        return [
            'round' => $round, 'mode' => $data['mode'], 'template' => $template, 'revision' => 'v1',
            'instructions' => $instructions, 'prompt_hash' => hash('sha256', $instructions),
            'model' => $live ? config('review.model') : 'MOCK',
            'rates' => config('review.rates'), 'limit_seconds' => config('review.limit'),
            'sampling' => array_intersect_key($data, array_flip(['width', 'height', 'driver'])) + ['fps_max' => 24, 'playback' => 1],
        ];
    }
}
