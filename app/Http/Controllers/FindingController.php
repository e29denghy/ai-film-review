<?php

namespace App\Http\Controllers;

use App\Models\Finding;
use App\Models\ReviewRun;
use App\Review\EventLog;
use App\Review\Input;
use Illuminate\Http\Request;

class FindingController
{
    public function store(Request $request, ReviewRun $run)
    {
        return $this->save($request, $run, null);
    }

    public function update(Request $request, Finding $finding)
    {
        return $this->save($request, $finding->run, $finding);
    }

    private function save(Request $request, ReviewRun $run, ?Finding $finding)
    {
        abort_unless($run->sealed_at, 409, '请先封存首答');
        $version = $run->clip->version;
        $data = Input::only($request, [
            'event_id' => 'nullable|string|max:128',
            'question' => 'nullable|string|max:2000',
            'media_us' => 'nullable|integer|min:0|max:'.($run->clip->duration_us - 1),
            'source_in_us' => 'nullable|required_with:source_out_us|integer|min:0|max:86400000000',
            'source_out_us' => 'nullable|required_with:source_in_us|integer|gt:source_in_us|max:'.($version->source_us ?? 86400000000),
            'score' => 'required|in:主动指出,相关描述,未提及,证据不足',
            'kind' => 'required|in:假设,额外发现,误报',
            'verdict' => 'nullable|in:确认需改,保留风格,无法判断',
            'severity' => 'required|in:低,中,高',
            'evidence' => 'nullable|string|max:3000', 'notes' => 'nullable|string|max:3000',
            'paired_id' => 'nullable|integer|min:1', 'shot' => 'nullable|required_with:paired_id|string|max:150',
        ]);
        $data['quote'] = null;
        if (isset($data['event_id'])) {
            $event = $run->events()->where('type', EventLog::OUTPUT)->where('event_id', $data['event_id'])->first();
            abort_unless($event && ($run->answer_through === null || $event->seq <= $run->answer_through),
                422, '引用须来自本轮首答或片中提醒');
            $data['quote'] = $event->delta;
        }
        if (isset($data['paired_id'])) {
            $other = $this->candidates($run)->whereKey($data['paired_id'])->first();
            abort_unless($other, 422, '请配对同作品其他版本、同模式同条件的复核项');
        }
        if (! $finding) {
            return $run->findings()->create($data);
        }
        if (! $request->has('event_id')) {
            unset($data['quote']);
        }
        $finding->update($data);

        return $finding->withoutRelations();
    }

    private function candidates(ReviewRun $run)
    {
        $version = $run->clip->version;

        $clip = $run->clip;

        return Finding::whereHas('run', fn ($q) => $q->where('mode', $run->mode)->where('round', $run->round)
            ->where('prompt_hash', $run->prompt_hash)->where('revision', $run->revision)->where('model', $run->model)
            ->where('sampling->width', $run->sampling['width'])->where('sampling->height', $run->sampling['height'])
            ->where('sampling->driver', $run->sampling['driver'])->where('sampling->fps_max', $run->sampling['fps_max'])
            ->where('sampling->playback', $run->sampling['playback'])->whereNotNull('sealed_at')
            ->whereHas('clip', fn ($c) => $c->where('role', $clip->role)->where('synthetic', $clip->synthetic)
                ->where('mapping', $clip->mapping)->where('duration_us', $clip->duration_us)
                ->whereHas('version', fn ($v) => $v->where('film_id', $version->film_id)->whereKeyNot($version->id))));
    }

    public function pairs(ReviewRun $run)
    {
        abort_unless($run->sealed_at, 409);

        return $this->candidates($run)->with('run.clip.version')->get()->map(fn ($f) => [
            'id' => $f->id, 'version' => $f->run->clip->version->label, 'clip_id' => $f->run->clip_id,
            'media_us' => $f->media_us, 'source_in_us' => $f->source_in_us, 'source_out_us' => $f->source_out_us,
            'question' => $f->question, 'evidence' => $f->evidence, 'verdict' => $f->verdict, 'notes' => $f->notes,
            'quote' => $f->quote, 'score' => $f->score, 'valid' => $f->run->valid,
        ]);
    }
}
