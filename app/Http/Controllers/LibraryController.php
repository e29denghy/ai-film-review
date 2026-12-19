<?php

namespace App\Http\Controllers;

use App\Models\Film;
use App\Models\Version;
use App\Review\Budget;
use App\Review\Experiment;
use App\Review\Input;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class LibraryController
{
    public function index(Request $request)
    {
        $films = $request->user()->films()->with(['versions.clips.runs' => fn ($q) => $q->select(
            'id', 'clip_id', 'round', 'mode', 'status', 'valid', 'sealed_at', 'reserved_micro',
            'model', 'prompt_hash', 'sampling', 'revision'
        )])->get();

        foreach (data_get($films, '*.versions.*.clips.*') as $clip) {
            foreach ($clip->runs as $run) {
                $run->setAttribute('comparison', $run->round <= 3 ? Experiment::comparison($clip, $run) : null);
                $run->makeHidden(['model', 'prompt_hash', 'sampling', 'revision']);
            }
        }

        return ['films' => $films, 'budget' => Budget::snapshot($request->user()), 'matrix' => Experiment::MATRIX];
    }

    public function film(Request $request)
    {
        return $request->user()->films()->create(Input::only($request, ['title' => Input::label()]));
    }

    public function version(Request $request, Film $film)
    {
        $data = Input::only($request, [
            'label' => [...Input::label(), Rule::unique('versions')->where('film_id', $film->id)],
            'source_us' => 'nullable|integer|min:1|max:86400000000',
            'fps_num' => 'nullable|required_with:fps_den|integer|between:1,1000000',
            'fps_den' => 'nullable|required_with:fps_num|integer|between:1,1000000',
            'hypotheses' => 'nullable|string|max:2000',
        ]);

        return $film->versions()->create($data);
    }

    public function clip(Request $request, Version $version)
    {
        $data = Input::only($request, [
            'role' => 'required|in:A,B,C,D', 'duration_us' => 'required|integer|between:1,86400000000',
            'mapping' => 'nullable|in:preset48', 'digest' => 'nullable|string|size:64|regex:/^[a-f0-9]{64}$/',
            'synthetic' => 'required|boolean',
        ]);
        $role = $data['role'];
        abort_if($role === 'D' && (! $data['synthetic'] || isset($data['mapping'])), 422);
        if (isset($data['mapping'])) {
            abort_unless($version->fps_num === 48 && $version->fps_den === 1 && (! $version->source_us || $version->source_us >= 31000000), 422, '预设要求 48 fps，原片至少 31 秒');
        }
        if ($data['synthetic']) {
            abort_unless(Experiment::DURATIONS[$role] == $data['duration_us'], 422, '预设时长不符');
        }

        if (isset($data['mapping'])) {
            abort_if(abs(Experiment::DURATIONS[$role] - $data['duration_us']) > 50000, 422, '素材超出预设时长容差');
        }

        // Re-selection uses the existing ID locally. A new upload of metadata
        // cannot prove identity without a digest, even at the same duration.
        return $data['synthetic'] || isset($data['digest'])
            ? $version->clips()->firstOrCreate($data)
            : $version->clips()->create($data);
    }

    public function delete(Film $film)
    {
        DB::transaction(function () use ($film) {
            abort_if($film->versions()->whereHas('clips.runs', fn ($q) => $q->whereNotNull('active_owner'))->exists(), 409, '请先核对未结算的会话');
            $film->delete();
        });

        return response()->noContent();
    }
}
