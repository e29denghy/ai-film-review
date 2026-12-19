<?php

namespace App\Review;

use App\Models\Version;

class Report
{
    public function __construct(private Version $version) {}

    private function sections(): iterable
    {
        $version = $this->version;
        yield ['审片记录 · '.$version->film->title.' / '.$version->label,
            "素材时间与会话时间分开。源帧从 0 起算，定位近似，模型不保证看到每帧。片尾总结不自动归帧。\n费用为浏览器事件估算，视频、语音与待机互斥。平台账单为准，后台模型和工具另计。"];
        yield ['原片信息', '时长 '.($version->source_us === null ? '未知' : $version->source_us.' μs').' · 帧率 '.($version->fps_num ? $version->fps_num.'/'.$version->fps_den : '未知').' · 区间左闭右开'];
        $runs = $version->runs()->with(['clip', 'findings.paired.run.clip.version', 'events'])->whereNotNull('sealed_at')->orderBy('review_runs.id')->get();
        foreach (['live', 'mock'] as $mode) {
            $group = $runs->where('mode', $mode);
            $sample = $group->where('valid', true)->where('intervened', false)
                ->filter(fn ($r) => Experiment::comparison($r->clip, $r) !== null);
            $prefix = $mode === 'live' ? 'LIVE' : 'MOCK 演练 · 不计入真实样本';
            yield [$prefix, '共 '.$group->count().' 轮，独立有效样本 '.$sample->count().'。无效轮次不计漏检，干预、诊断与自定义素材单列。'];
            foreach ($sample->groupBy(fn ($r) => $r->round.'-'.Experiment::comparison($r->clip, $r)) as $subset) {
                $n = $subset->first()->round;
                yield ["$prefix · 第 $n 轮样本 ".$subset->count().' · #'.$subset->pluck('id')->implode('、#'), '逐轮复核，仅描述本次样本，不外推至其他影片。'];
            }
            foreach ($group as $r) {
                // Detect secrets across fragment boundaries before adding timestamps.
                // A quote may be only a suffix of a path or credential.
                $raw = $r->events->where('type', EventLog::OUTPUT)->implode('delta', '');
                $private = $this->redact($raw) !== $raw;
                $title = $prefix." · #$r->id · 第 $r->round 轮 · ".$r->clip->role." / $r->template";
                if ($r->round && Experiment::comparison($r->clip, $r) === null) {
                    $title .= ' · 自定义素材，不计入预设样本';
                }
                $body = [
                    "模型 $r->model · 指令 $r->revision · SHA-256 $r->prompt_hash",
                    '有效性 '.($r->valid ? '有效' : '技术无效')." · $r->reason · 媒体 ".($r->media_valid ? '有效' : '未确认')." · 答复 $r->reply",
                    '提前开口 '.($r->early ? '是' : '否').' · 人工干预 '.($r->intervened ? '是' : '否').' · 指令确认 '.($r->ack ? '是' : '否'),
                    "累计 $r->seconds 秒 · 估计 $r->cost_micro 微美元 · ".($mode === 'mock' ? '不计费' : ($r->settled ? '已人工核账 '.$r->billed_micro.' 微美元' : '结算未确认')),
                    '画面配置 '.json_encode($r->sampling, JSON_UNESCAPED_UNICODE).' · 素材时长 '.$r->clip->duration_us.' μs · 映射 '.($r->clip->mapping ?? '无'),
                    '发送增长采样 '.$r->events->where('type', 'sent')->count().' 次'.' · 模型观察（人工核实） '.($r->observation ?? '待核实').' · 关闭原因 '.($r->close_reason ?? '未知'),
                    '视频轨道估计 '.$r->video_ms.' ms · 纯语音 '.($r->seconds * 1000 - $r->video_ms - $r->standby_seconds * 1000).' ms · 待机 '.$r->standby_seconds.' s',
                    '费率（微美元/分钟） '.json_encode($r->rates).' · 预留 '.$r->reserved_micro.' 微美元 · '.($r->status === 'reconciled' ? '已人工核账' : '本地估算'),
                    "首答原文\n".($private ? '[转写含敏感内容，已隐藏]' : $r->first_answer),
                    '预登记假设 '.($version->hypotheses ?? '未登记'),
                ];
                if ($r->round === 6) {
                    $body[] = '本轮假设 '.str($r->instructions)->afterLast(Experiment::PROMPTS['P4']."\n");
                }
                $after = false;
                foreach ($r->events as $e) {
                    if ($e->type === 'ended') {
                        $after = true;
                    }
                    if ($e->type === 'marker') {
                        $body[] = '人工标记 · 素材 '.$e->media_us.' μs';
                    }
                    if ($e->type === 'session.delegation.created') {
                        $body[] = '异常 · 收到委派，未调用外部工具';
                    }
                    if ($e->type === EventLog::OUTPUT) {
                        $phase = $r->answer_through !== null && $e->seq > $r->answer_through
                            ? '收尾补充，不计首答' : ($after ? '片后' : '片中');
                        $body[] = $phase." · 会话 {$e->start_ms}–{$e->end_ms} ms · ".($private ? '[已隐藏]' : $e->delta);
                    }
                }
                foreach ($r->findings as $f) {
                    $body[] = "\n复核 #{$f->id} · {$f->kind} · {$f->question}";
                    $body[] = '引用 '.($private ? '[已隐藏]' : ($f->quote ?? '无'));
                    $body[] = '候选素材 '.($f->media_us === null ? '无' : $f->media_us.' μs').' · 人工原片区间 '.($f->source_in_us === null ? '未确认' : "[{$f->source_in_us}, {$f->source_out_us}) μs");
                    $body[] = '首答判断 '.($r->valid ? $f->score : '技术无效，不计分').' · 影响 '.$f->severity.' · 人工意见 '.($f->verdict ?? '待复核');
                    $body[] = '证据 '.$f->evidence."\n备注与建议 ".$f->notes;
                    if ($p = $f->paired) {
                        $body[] = '配对镜头 '.$f->shot.' · '.$p->run->clip->version->label." #{$p->id} · ".($p->verdict ?? '待复核').' · '.$p->evidence;
                        $body[] = '对照原片区间 '.($p->source_in_us === null ? '未确认' : "[{$p->source_in_us}, {$p->source_out_us}) μs");
                    }
                }
                yield [$title, implode("\n", $body)];
            }
        }
    }

    private function redact(string $text): string
    {
        // Free-form notes and pasted transcripts are untrusted even inside code blocks.
        $key = config('review.key');
        if (is_string($key) && $key !== '') {
            $text = str_replace($key, '[已隐藏]', $text);
        }

        // Hide the rest of a sensitive line, including spaces in local paths,
        // quoted JSON values, and SDP fields carrying addresses or candidates.
        return preg_replace([
            '~(?:sk-[\w-]{8,}|Bearer\s+|(?:token|api[_-]?key|authorization|client_secret|sdp|ice[_-]?candidate)["\x27]?\s*[:=])[^\r\n]*~iu',
            '~(?:file://|(?:https?://)?(?:localhost|127\.0\.0\.1|\[::1\])\b|/(?:Users|home|private|tmp|Volumes|workspace|var|mnt)/|[A-Z]:[\\\\/]|\\\\\\\\)[^\r\n]*~iu',
            '~(?:^|\s|["\x27])(?:[vosiuepcbtrzkam]=|candidate:)[^\r\n]*~mi',
        ], ' [已隐藏]', $text) ?? '[已隐藏]';
    }

    public function render(string $format): string
    {
        $html = $format === 'html';
        $out = $html ? '<!doctype html><html lang="zh-CN"><meta charset="utf-8"><title>审片记录</title><style>body{max-width:56rem;margin:3rem auto;padding:1rem;font:16px/1.7 system-ui;color:#1c2933}pre{white-space:pre-wrap;overflow-wrap:anywhere;font:inherit}h2{border-bottom:1px solid #ccc}</style><body>' : '';
        foreach ($this->sections() as [$heading,$body]) {
            $heading = $this->redact($heading);
            $body = $this->redact($body);
            if ($html) {
                $out .= '<h2>'.e($heading).'</h2><pre>'.e($body).'</pre>';
            } else {
                $heading = preg_replace('/[\r\n]+/', ' ', e($heading));
                $heading = preg_replace_callback('/[[:punct:]]/', fn ($m) => '\\'.$m[0], $heading);
                $out .= "## $heading\n\n    ".str_replace(["\r\n", "\r", "\n"], ["\n", "\n", "\n    "], e($body))."\n\n";
            }
        }

        return $out.($html ? '</body></html>' : '');
    }
}
