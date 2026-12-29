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
use BSC\Chat\Infrastructure\Meta\{ChannelEvidence,Transport};
use BSC\Chat\Application\Operations\ChannelChecklist;
use BSC\Chat\Application\Data\DeliveryResult;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Ports\Clock;
function ok(bool $condition,string $label):void{if(!$condition)throw new RuntimeException($label);echo "OK $label\n";}
$rows=[];$now=1797854400;
// El lector observa las escrituras posteriores.
$ev=new ChannelEvidence(function($k) use (&$rows){return $rows[$k]??null;},function($k,$v) use (&$rows){$rows[$k]=$v;},fn()=>$now,60);
$fp=ChannelEvidence::fingerprint(['token'=>'secret','account'=>'123'],str_repeat('k',32));
$other=ChannelEvidence::fingerprint(['token'=>'changed','account'=>'123'],str_repeat('k',32));
$ev->verified('whatsapp','123',$fp);
$ev->accepted('whatsapp','123',$fp,new DeliveryResult(Delivery::Uncertain));
ok($ev->status('whatsapp','123',$fp)['outbound_at']===null,'intento incierto no acredita');
$clock=new class implements Clock {public function now():DateTimeImmutable{return new DateTimeImmutable('2026-12-21T12:00:00Z');}};
$response=['status'=>200,'body'=>['messaging_product'=>'whatsapp','messages'=>[['id'=>'wamid.test123']]]];
$callback=function($channel,$account,$dest,$token,$version,$result) use ($ev,$fp){
 if($account==='123' && $dest==='456' && $token==='secret' && $version==='v22.0')$ev->accepted($channel,$account,$fp,$result);
};
$t=new Transport('whatsapp','v22.0',['123'=>['destination'=>'456','token'=>'secret']],$clock,function() use (&$response){return $response;},null,$callback);
$response=['status'=>200,'body'=>['message_id'=>'normalized']];
$t->send('123','789','test');
ok($ev->status('whatsapp','123',$fp)['outbound_at']===null,'acuse normalizado no acredita');
$response=['status'=>200,'body'=>['messaging_product'=>'whatsapp','contacts'=>[['input'=>'888']],'messages'=>[['id'=>'wamid.other']]]];
ok($t->send('123','789','test')->delivery===Delivery::Uncertain && $ev->status('whatsapp','123',$fp)['outbound_at']===null,'contacto WA contradictorio queda incierto');
$response=['status'=>200,'body'=>['messaging_product'=>'whatsapp','messages'=>[['id'=>'wamid.review','message_status'=>'held_for_quality_assessment']]]];
$t->send('123','789','test');
ok($ev->status('whatsapp','123',$fp)['outbound_at']===null,'mensaje retenido no acredita');
$response=['status'=>200,'body'=>['messaging_product'=>'whatsapp','messages'=>[['id'=>'wamid.test123']]]];
$t->send('123','789','test');
ok($ev->status('whatsapp','123',$fp)['outbound_at']!==null,'aceptación nativa acredita');
ok($ev->status('whatsapp','123',$other)['outbound_at']===null,'credenciales cambiadas invalidan');
ok(!str_contains(json_encode($rows),'wamid'),'sin identificador persistido');
$values=['whatsapp_account'=>'123','meta_token'=>str_repeat('a',20),'meta_app'=>str_repeat('a',32),'meta_verify'=>'abcdefgh','encryption'=>base64_encode(str_repeat('k',32))];
$accepted=false;
$list=new ChannelChecklist(fn($k)=>$values[$k]??null,fn($k)=>$k,function() use (&$accepted){return ['webhook_verified_at'=>'2026-12-21T12:00:00Z','last_inbound_at'=>'2026-12-21T12:00:00Z','last_outbound_at'=>'2026-12-21T12:00:00Z','outbound_accepted'=>$accepted,'templates'=>['approved'=>1,'expected'=>1]];},fn()=>new DateTimeImmutable('2026-12-21T12:00:01Z'));
ok(!$list->summarize(1,1,['whatsapp'])['channels'][0]['can_activate'],'recepción y cola no habilitan');
$accepted=true;
ok($list->summarize(1,1,['whatsapp'])['channels'][0]['can_activate'],'aceptación y recepción habilitan');

$ig=new Transport('instagram','v22.0',['123'=>['destination'=>'456','token'=>'secret']],$clock,function() use (&$response){return $response;},null,$callback);
$response=['status'=>200,'body'=>['recipient_id'=>'wrong','message_id'=>'mid.123']];
$ig->send('123','789','test');
ok($ev->status('instagram','123',$fp)['outbound_at']===null,'destinatario IG incorrecto no acredita');
$response=['status'=>200,'body'=>['recipient_id'=>'789','message_id'=>'mid.123']];
$ig->send('123','789','test');
ok($ev->status('instagram','123',$fp)['outbound_at']!==null,'aceptación IG acredita');
