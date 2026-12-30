<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||isset($_SERVER['REQUEST_METHOD'])) exit(1);
spl_autoload_register(static function($c){
 $p='BSC\\Chat\\';
 if(str_starts_with($c,$p)){
  $f=__DIR__.'/../../src/'.str_replace('\\','/',substr($c,strlen($p))).'.php';
  if(is_file($f)) require_once $f;
 }
});
use BSC\Chat\Application\Data\{ChannelEvent,InboundEvent};
use BSC\Chat\Application\Inbox\IngestBatch;
use BSC\Chat\Infrastructure\Queue\Worker;
use BSC\Chat\Ports\{EventStore,JobQueue};

final class MemoryEvents implements EventStore {
 public array $rows=[];
 public function record(string $channel,string $account,string $provider_id,string $kind,string $payload,string $job_kind):string{
  $key="$channel|$account|$provider_id|$kind";
  if(isset($this->rows[$key]) && $this->rows[$key]!==$payload)throw new RuntimeException('conflict');
  $this->rows[$key]=$payload;
  return $key;
 }
}
final class MemoryQueue implements JobQueue {
 public array $states=[],$attempts=[];
 public function claim(string $id):?string{
  if(($this->states[$id]??'pending')!=='pending')return null;
  $this->states[$id]='claimed';
  $this->attempts[$id]=($this->attempts[$id]??0)+1;
  return 'lease-'.$this->attempts[$id];
 }
 public function begin_transport(string $id,string $token):bool{
  if(($this->states[$id]??'')!=='claimed'||$token!=='lease-'.$this->attempts[$id])return false;
  $this->states[$id]='started';return true;
 }
 public function finish(string $id,string $token,string $outcome):bool{
  if(!in_array($this->states[$id]??'', ['claimed','started'],true)||$token!=='lease-'.$this->attempts[$id])return false;
  $this->states[$id]=$outcome==='retry'?'pending':$outcome;return true;
 }
 public function recover():int{return 0;}
}
function ensure(bool $v,string $label):void{if(!$v)throw new RuntimeException($label);}
function scenario(int $n,int $workers):array{
 $events=new MemoryEvents();
 $ingest=new IngestBatch($events,fn($e)=>$e->text??'');
 $at=new DateTimeImmutable('2026-12-21T12:00:00Z');
 $batch=[];
 for($i=0;$i<$n;$i++){
  $batch[]=new ChannelEvent(new InboundEvent('whatsapp','acct','client'.$i,'event'.$i,'msg'.$i,$at),'message.text','text'.$i,true);
 }
 $t0=hrtime(true);
 $ids=$ingest->handle($batch);
 ensure($ids===$ingest->handle($batch),'duplicate ingestion');
 ensure(count($events->rows)===$n,'unique events');
 $queue=new MemoryQueue();$worker=new Worker($queue);
 $accepted=[];$calls=[];$latencies=[];
 $handler=function($id,$begin)use($queue,&$accepted,&$calls){
  $index=(int)substr($id,1);
  if($index%11===0 && $queue->attempts[$id]===1)throw new RuntimeException('fallo antes de transporte');
  $begin();
  Fiber::suspend(); // proveedor pendiente, permite que otros trabajadores reclamen.
  $calls[$id]=($calls[$id]??0)+1;
  if($index%17===0)throw new RuntimeException('timeout ambiguo');
  if($index%5===0 && $calls[$id]===1)return 'retry'; // rechazo inequívoco por tasa.
  $accepted[$id]=($accepted[$id]??0)+1;
  return 'done';
 };
 $fibers=[];
 for($w=0;$w<$workers;$w++){
  $fibers[]=new Fiber(function()use($n,$workers,$w,$worker,$handler,&$latencies){
   for($i=$w;$i<$n;$i+=$workers){
    $id='j'.$i;$start=hrtime(true);
    $worker->run($id,$handler);
    $latencies[]=(hrtime(true)-$start)/1e6;
   }
  });
 }
 // Un competidor intenta reclamar trabajos ya reservados durante cada pausa.
 foreach($fibers as $f)$f->start();
 $rounds=0;
 while(true){
  $active=false;
  foreach($fibers as $f){
   if($f->isSuspended()){
    $active=true;
    for($i=0;$i<$n;$i++){
     if(in_array($queue->states['j'.$i]??'', ['claimed','started'],true)){
      $worker->run('j'.$i,$handler);
     }
    }
    $f->resume();
   }
  }
  if(!$active)break;
  ensure(++$rounds<10000,'liveness');
 }
 // Reintentos inequívocos se procesan después de la primera pasada.
 for($i=0;$i<$n;$i++){
  $id='j'.$i;
  while(($queue->states[$id]??'')==='pending'){
   $f=new Fiber(fn()=>$worker->run($id,$handler));$f->start();
   while($f->isSuspended())$f->resume();
   ensure($queue->attempts[$id]<=4,'retry limit');
  }
  $expected=$i%17===0?'uncertain':'done';
  ensure(($queue->states[$id]??'')===$expected,'terminal state '.$id);
  ensure(($accepted[$id]??0)===($expected==='done'?1:0),'no duplicate '.$id);
  ensure(($calls[$id]??0)===$queue->attempts[$id]-($i%11===0?1:0),'transport accounting '.$id);
 }
 sort($latencies);
 $pct=fn($p)=>round($latencies[max(0,(int)ceil(count($latencies)*$p)-1)],3);
 return ['clients'=>$n,'workers'=>$workers,'unique_events'=>count($events->rows),'accepted'=>array_sum($accepted),
  'uncertain'=>count(array_filter($queue->states,fn($s)=>$s==='uncertain')),
  'retries'=>array_sum($queue->attempts)-$n,'elapsed_ms'=>round((hrtime(true)-$t0)/1e6,3),
  'first_attempt_p50_ms'=>$pct(.5),'first_attempt_p95_ms'=>$pct(.95),'peak_bytes'=>memory_get_peak_usage(true)];
}
foreach([[30,6],[120,12]] as [$n,$w]){
 echo json_encode(scenario($n,$w),JSON_UNESCAPED_UNICODE)."\n";
}
