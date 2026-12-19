<?php

namespace App\Http\Controllers;

use App\Models\ReviewRun;
use App\Models\User;
use App\Review\Budget;
use App\Review\Input;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class LiveController
{
    private const ENDPOINT = 'https://api.openai.com/v1/live/sessions';

    private function offer(string $sdp): bool
    {
        if (! str_starts_with($sdp, "v=0\r\n") || str_contains($sdp, "\0") || strlen($sdp) > 65536 || ! preg_match('/^a=candidate:\S+ /m', $sdp)) {
            return false;
        }
        $parts = preg_split('/(?=^m=)/m', $sdp);
        if (count($parts) !== 4) {
            return false;
        }
        $found = [];
        foreach (array_slice($parts, 1) as $part) {
            if (! preg_match('/^m=(audio|video|application) [1-9]\d{0,4} ([^\r\n]+)/', $part, $m)) {
                return false;
            }
            $found[] = $m[1];
            if ($m[1] === 'application' && ! str_contains($m[2], 'webrtc-datachannel')) {
                return false;
            }
            if ($m[1] === 'audio' && ! preg_match('/^a=sendrecv\r?$/m', $part)) {
                return false;
            }
            if ($m[1] === 'video' && (! preg_match('/^a=sendonly\r?$/m', $part)
             || ! preg_match('/^a=rtpmap:(\d+) H264\/90000\r?$/mi', $part, $codec)
             || ! in_array($codec[1], explode(' ', $m[2]), true))) {
                return false;
            }
        }

        return count(array_unique($found)) === 3;
    }

    public function connect(Request $request, ReviewRun $run)
    {
        $data = Input::only($request, ['sdp' => 'required|string|max:65536', 'request_id' => 'required|uuid', 'authorized' => 'required|accepted', 'estimate' => 'required|integer|min:1']);
        abort_unless(Budget::enabled() && $run->mode === 'live' && $run->model === config('review.model'), 403, '实测已关闭或配置无效');
        abort_unless($this->offer($data['sdp']), 422, '缺少有效音频、H.264 或数据通道');
        $owner = $request->user()->id;
        // SQLite IMMEDIATE serializes the read + reservation. Never hold a write
        // transaction across an HTTP request and never repeat an ambiguous POST.
        DB::transaction(function () use ($owner, $run, $data) {
            $run->refresh();
            abort_unless($run->status === 'draft' && ! $run->sealed_at && $run->created_at->gt(now()->subMinutes(5)), 409, '本轮授权已消耗或过期');
            $wallet = Budget::snapshot(User::findOrFail($owner));
            abort_if($wallet['pending'] || ReviewRun::where('request_id', $data['request_id'])->exists(), 409, '已有活动会话或重复请求');
            abort_if($run->rates !== config('review.rates') || $run->limit_seconds !== $wallet['limit'] || $data['estimate'] !== $wallet['estimate'], 409, '估价变化，请重新确认');
            abort_if($wallet['budget'] < $wallet['spent'] + $wallet['estimate'], 402, '本地预算不足');
            $run->update(['active_owner' => $owner, 'reserved_micro' => $wallet['estimate'], 'request_id' => $data['request_id'], 'status' => 'connecting']);
        });
        try {
            $response = Http::withToken(config('review.key'))->asJson()->acceptJson()->withoutRedirecting()
                ->connectTimeout(5)->timeout(15)->post(self::ENDPOINT, [
                    'session' => ['model' => $run->model, 'instructions' => $run->instructions, 'store' => false,
                        'client' => ['data_channel' => ['allowed_client_events' => ['session.instructions.append', 'session.close']]]],
                    'transport' => ['type' => 'webrtc', 'sdp' => $data['sdp']],
                ]);
        } catch (\Throwable) {
            return $this->failed($run);
        }
        $id = $response->json('session.id');
        $sdp = $response->json('transport.sdp');
        if ($response->status() !== 201 || ! is_string($id) || ! preg_match('/^[\w.-]{1,160}$/D', $id) || ! is_string($sdp) || ! str_starts_with($sdp, 'v=0') || strlen($sdp) > 131072) {
            return $this->failed($run, $response->status());
        }
        DB::transaction(function () use ($run, $id) {
            $run->refresh();
            if ($run->active_owner) {
                // A late 201 must not reopen a run sealed during negotiation.
                $run->update(['status' => $run->sealed_at ? 'unknown' : 'connected', 'session_id' => $id]);
            }
        });

        return response()->json(['sdp' => $sdp])->header('Cache-Control', 'no-store');
    }

    private function failed(ReviewRun $run, int $status = 0)
    {
        $known = in_array($status, [400, 401, 403, 404, 422, 429], true);
        DB::transaction(function () use ($run, $known, $status) {
            $run->refresh();
            if (! $run->active_owner) {
                return;
            }
            $run->update(['status' => $known ? 'rejected' : 'unknown',
                'reason' => $run->reason ?? ($known ? 'http_'.$status : 'uncertain'),
                'reserved_micro' => $known ? 0 : $run->reserved_micro,
                'active_owner' => $known ? null : $run->active_owner, 'sealed_at' => $run->sealed_at ?? now()]);
        });

        return response()->json(['message' => $known ? "实测请求被拒绝（{$status}），未自动重试。" : '连接状态不明，保留预留，请核对平台。'], 502)->header('Cache-Control', 'no-store');
    }

    public function observation(Request $request, ReviewRun $run)
    {
        abort_unless($run->sealed_at && $run->mode === 'live', 409);
        $run->update(Input::only($request, ['observation' => 'required|in:matched,missed,uncertain']));

        return response()->noContent();
    }
}
