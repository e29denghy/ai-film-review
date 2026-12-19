<?php
namespace App\Review;
use App\Models\Version;

class Report {
 public function __construct(private Version $version){}
 private function sections():iterable{
   $version=$this->version;
   yield ['审片记录 · '.$version->film->title.' / '.$version->label,
    "素材时间与会话时间分开。源帧从 0 起算，定位近似，模型不保证看到每帧。片尾总结不自动归帧。\n费用为浏览器事件估算，视频、语音与待机互斥。平台账单为准，后台模型和工具另计。"];
   $runs=$version->runs()->with(['clip','findings','events'])->whereNotNull('sealed_at')->orderBy('review_runs.id')->get();
   foreach(['live','mock'] as $mode){
    $group=$runs->where('mode',$mode);
    $sample=$group->where('valid',true)->where('intervened',false)->where('round','>',0);
    $prefix=$mode==='live'?'LIVE':'MOCK 演练 · 不计入真实样本';
    yield [$prefix,'共 '.$group->count().' 轮，独立有效样本 '.$sample->count().'。无效轮次不计漏检，干预与诊断单列。'];
    foreach($group as $r){
      $title=$prefix." · #$r->id · 第 $r->round 轮 · ".$r->clip->role." / $r->template";
      $body=[
        "模型 $r->model · 指令 $r->revision · SHA-256 $r->prompt_hash",
        '有效性 '.($r->valid?'有效':'技术无效')." · $r->reason · 媒体 ".($r->media_valid?'有效':'未确认')." · 答复 $r->reply",
        '提前开口 '.($r->early?'是':'否').' · 人工干预 '.($r->intervened?'是':'否').' · 指令确认 '.($r->ack?'是':'否'),
        "累计 $r->seconds 秒 · 估计 $r->cost_micro 微美元 · ".($mode==='mock'?'不计费':($r->settled?'已收到关闭用量':'结算未确认')),
        "首答原文\n".$r->first_answer
      ];
      yield [$title,implode("\n",$body)];
    }
   }
 }
 public function render(string $format):string{
   $html=$format==='html';
   $out=$html?'<!doctype html><html lang="zh-CN"><meta charset="utf-8"><title>审片记录</title><style>body{max-width:56rem;margin:3rem auto;padding:1rem;font:16px/1.7 system-ui;color:#1c2933}pre{white-space:pre-wrap;overflow-wrap:anywhere;font:inherit}h2{border-bottom:1px solid #ccc}</style><body>':'';
   foreach($this->sections() as [$heading,$body]){
     if($html)$out.='<h2>'.e($heading).'</h2><pre>'.e($body).'</pre>';
     else {
       $heading=preg_replace('/[\r\n]+/',' ',e($heading));
       $heading=preg_replace_callback('/[[:punct:]]/',fn($m)=>'\\'.$m[0],$heading);
       $out.="## $heading\n\n    ".str_replace(["\r\n","\r","\n"],["\n","\n","\n    "],e($body))."\n\n";
     }
   }
   return $out.($html?'</body></html>':'');
 }
}
