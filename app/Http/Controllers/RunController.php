<?php

namespace App\Http\Controllers;

use App\Models\Clip;
use App\Models\ReviewRun;
use App\Review\EventLog;
use App\Review\Experiment;
use App\Review\Input;
use App\Review\Seal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RunController
{
    public function draft(Request $request, Clip $clip)
    {
        $data = Experiment::draft($request, $clip);
        $run = $clip->runs()->create($data);

        return $run->only('id', 'mode', 'status', 'prompt_hash', 'template', 'limit_seconds');
    }

    public function start(ReviewRun $run)
    {
        abort_unless(ReviewRun::whereKey($run)->where('mode', 'mock')->where('status', 'draft')->update(['status' => 'playing']), 409);

        return response()->noContent();
    }

    public function events(Request $request, ReviewRun $run)
    {
        $batch = Input::only($request, ['events' => 'required|array|list|min:1|max:100', 'events.*' => 'array'])['events'];
        DB::transaction(fn () => EventLog::append($run->refresh(), $batch));

        return response()->noContent();
    }

    public function finish(Request $request, ReviewRun $run)
    {
        $data = Input::only($request, ['reason' => 'required|in:complete,stop,pause,stall,leave,error,limit,no_video,timeout,disconnect']);
        DB::transaction(function () use ($run, $data) {
            $run->refresh();
            $pending = $run->status === 'connecting';
            abort_if($pending && $data['reason'] === 'complete', 409);
            Seal::finish($run, $data['reason']);
            if ($pending) {
                $run->update(['status' => 'cancelling']);
            }
        });

        return $this->show($run);
    }

    public function show(ReviewRun $run)
    {
        $run->load(['events', 'findings']);

        return ['run' => $run->withoutRelations()->toArray() + ['events' => $run->events, 'findings' => $run->findings],
            'hypotheses' => $run->sealed_at ? $run->clip->version->hypotheses : null,
            'questions' => $run->sealed_at && $run->round === 6 ? str($run->instructions)->afterLast(Experiment::PROMPTS['P4']."\n")->toString() : null];
    }
}
