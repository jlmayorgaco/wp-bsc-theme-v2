<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || isset($_SERVER['REQUEST_METHOD'])) exit(1);
spl_autoload_register(static function ($c) {
    $p = 'BSC\\Chat\\';
    if (str_starts_with($c, $p)) {
        $f = __DIR__ . '/../../src/' . str_replace('\\', '/', substr($c, strlen($p))) . '.php';
        if (is_file($f)) require_once $f;
    }
});
// Doubles tipados: solo las operaciones explícitamente configuradas están permitidas.
abstract class FakePort {
    public array $calls = [];
    public function __construct(public array $handlers) {}
    public function dispatch(string $method, array $args): mixed {
        $this->calls[] = $method;
        if (!isset($this->handlers[$method])) throw new RuntimeException("Unexpected $method");
        return ($this->handlers[$method])(...$args);
    }
}
function fake(string $interface, array $handlers): object {
    static $classes = [];
    if (!isset($classes[$interface])) {
        $name = 'Double' . count($classes);
        $code = 'class ' . $name . ' extends FakePort implements \\' . $interface . ' {';
        foreach ((new ReflectionClass($interface))->getMethods() as $m) {
            $params = [];
            foreach ($m->getParameters() as $p) {
                $t = $p->getType();
                $type = $t ? ($t->allowsNull() && $t->getName() !== 'mixed' ? '?' : '') . ($t->isBuiltin() ? '' : '\\') . $t->getName() . ' ' : '';
                $params[] = $type . '$' . $p->getName() . ($p->isDefaultValueAvailable() ? ' = ' . var_export($p->getDefaultValue(), true) : '');
            }
            $t = $m->getReturnType();
            $ret = $t ? ': ' . ($t->allowsNull() && $t->getName() !== 'mixed' ? '?' : '') . ($t->isBuiltin() ? '' : '\\') . $t->getName() : '';
            $code .= 'public function ' . $m->getName() . '(' . implode(',', $params) . ')' . $ret . ' {'
                . ($t && $t->getName() === 'void' ? '' : 'return ')
                . '$this->dispatch(' . var_export($m->getName(), true) . ', func_get_args()); }';
        }
        eval($code . '}');
        $classes[$interface] = $name;
    }
    return new $classes[$interface]($handlers);
}
function check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo "OK $label\n";
}
use BSC\Chat\Domain\Sales\{ProductOffer,Money,RedeemableLink,Redemption};
use BSC\Chat\Application\Sales\{QuoteCart,RedeemCart,OnPaid};
use BSC\Chat\Application\AfterSales\PrepareShipment;
use BSC\Chat\Infrastructure\Store\CarrierSandbox;
use BSC\Chat\Ports as P;
$offer = new ProductOffer(1,null,null,'product',true,new Money(10000,'COP'),'Producto','https://example.com/producto');
$stock = 5;
$catalog = fake(P\Catalog::class, ['find'=>function() use (&$offer){return $offer;}]);
$cart = null;
$store = fake(P\CartStore::class, ['current'=>function() use (&$cart){return $cart;}, 'replace'=>function($c) use (&$cart){$cart=$c;}]);
$quote = new QuoteCart($catalog,$store,fn($o,$q)=>$q <= $stock,fn()=>'cart-1');
$cart = $quote->handle('thread-1',1,0,[['product_id'=>1,'quantity'=>2]]);
check($cart->version === 1 && $cart->lines[0]->quantity === 2,'consulta y cotización');
$clock = fake(P\Clock::class,['now'=>fn()=>new DateTimeImmutable('2026-12-21T12:00:00Z')]);
$link = new RedeemableLink('link-1',$cart,new DateTimeImmutable('2026-12-21T13:00:00Z'),'shared',null);
$links = fake(P\RedeemLinks::class,[
    'find'=>function() use (&$link){return $link;},
    'claim'=>function($id,$s) use (&$link){$link=new RedeemableLink($id,$link->cart,$link->expires_at,'claimed',$s);return P\RedeemLinks::WON;},
    'complete'=>function($id,$s) use (&$link){$link=new RedeemableLink($id,$link->cart,$link->expires_at,'applied',$s);},
    'release'=>function() use (&$link){$link=new RedeemableLink($link->id,$link->cart,$link->expires_at,'shared',null);}
]);
$qty=0; $marked=false; $fail=true;
$wc = fake(P\StoreCart::class,[
    'session_key'=>fn()=>'session-test','lines'=>fn()=>[],
    'can_buy'=>function($o,$q) use (&$stock){return $q <= $stock;},
    'snapshot'=>function() use (&$qty){return $qty;},'pending'=>fn()=>null,'begin'=>fn()=>null,
    'restore'=>function($s) use (&$qty){$qty=$s;},
    'add'=>function($o,$q) use (&$qty,&$fail){$qty+=$q;if($fail){$fail=false;throw new RuntimeException('mock failure');}},
    'mark_applied'=>function() use (&$marked){$marked=true;},'applied'=>function() use (&$marked){return $marked;}
]);
$redeem = new RedeemCart($links,$wc,$catalog,$clock);
$preview=$redeem->preview('token');
$offer = new ProductOffer(1,null,null,'product',true,new Money(12000,'COP'),'Producto','https://example.com/producto');
$changed=$redeem->apply('token',$preview->fingerprint,'merge');
check($changed->status===Redemption::REVIEW && $qty===0,'precio cambiado requiere aceptación');
$stock=1;
check($redeem->preview('token')->status===Redemption::BLOCKED,'stock insuficiente');
$stock=5;
check($redeem->apply('token',$changed->fingerprint,'merge')->status===Redemption::FAILED && $qty===0,'fallo restaura carrito');
check($redeem->apply('token',$changed->fingerprint,'merge')->status===Redemption::APPLIED && $qty===2,'reintento aplica una vez');
check($redeem->apply('token',$changed->fingerprint,'merge')->status===Redemption::APPLIED && $qty===2,'doble canje sin duplicación');

$payment = ['gateway'=>'wompi','status'=>'failed','paid'=>false,'approved_id'=>'','transaction_id'=>'','currency'=>'COP','total_cents'=>24000,'paid_cents'=>24000,'stock_review'=>false,'payment_review'=>false,'number'=>'42','cart_id'=>'cart-1','cart_version'=>1,'thread_id'=>'thread-1'];
$verified='';
$ledger=fake(P\PaidLedger::class,[
 'order'=>function() use (&$payment){return $payment;},
 'row'=>function() use (&$verified){return ['cart_id'=>'cart-1','cart_version'=>1,'thread_id'=>'thread-1','team_id'=>1,'verified'=>$verified,'review'=>false];},
 'verify'=>function($id,$key) use (&$verified){if($verified===$key)return P\PaidLedger::SAME;if($verified!=='')return P\PaidLedger::OTHER;$verified=$key;return P\PaidLedger::WON;},
 'review'=>fn()=>null
]);
$threads=fake(P\ConversationStore::class,['get'=>fn()=>null]);
$work=fake(P\UnitOfWork::class,['run'=>fn($op)=>$op(),'run_or_join'=>fn($op)=>$op()]);
$copy=fake(P\ReplyComposer::class,['render'=>fn()=>"@@ confirmed\nPago confirmado\n@@ suggestion\nAviso"]);
$orders=fake(P\OrderStore::class,[]);
$paid=new OnPaid($ledger,$orders,$threads,$work,$copy,fn()=>throw new RuntimeException('No envío'),fn()=>true,fn()=>'uuid');
check($paid->handle(42)===OnPaid::UNPAID && $verified==='','pago rechazado no acredita');
$payment['status']='processing';$payment['paid']=true;$payment['approved_id']=$payment['transaction_id']='tx-1';
check($paid->handle(42)===OnPaid::VERIFIED,'aprobación tardía verificada');
check($paid->handle(42)===OnPaid::DUPLICATE,'webhook duplicado sin segundo efecto');
$payment['approved_id']=$payment['transaction_id']='tx-2';
check($paid->handle(42)===OnPaid::REVIEW,'segunda aprobación requiere revisión');

$facts=['kind'=>'ship','status'=>'processing','case_open'=>false,'address_blocked'=>false,'paid'=>false,'payment_review'=>false,'stock_review'=>false,'method'=>'wompi','cod_state'=>'','address_ok'=>true,'code'=>'','link'=>'','shipment'=>[]];
$row=null;$notes=0;
$ship=fake(P\ShipmentLedger::class,[
 'ship_facts'=>function() use (&$facts){return $facts;},'owner'=>fn()=>null,
 'ship_request'=>function() use (&$row){if($row!==null)return P\ShipmentLedger::EXISTS;$row=['state'=>'requested','key'=>''];return P\ShipmentLedger::CREATED;},
 'ship_row'=>function() use (&$row){return $row;},
 'note'=>function() use (&$notes){++$notes;},
 'ship_advance'=>function($id,$state,$key) use (&$row){if($row['key']!=='' && $row['key']!==$key)return P\ShipmentLedger::DIFFERENT;if($row['state']===$state)return P\ShipmentLedger::EXISTS;if(array_search($row['state'],P\ShipmentLedger::FLOW,true)>array_search($state,P\ShipmentLedger::FLOW,true))return P\ShipmentLedger::STALE;$row=['state'=>$state,'key'=>$key];return P\ShipmentLedger::ADVANCED;}
]);
$carrier=new CarrierSandbox();
$prep=new PrepareShipment($ship,$carrier,fn()=>true,fn()=>false);
check($prep->prepare(42)===PrepareShipment::NOT_READY,'despacho espera pago');
$facts['paid']=true;
check($prep->prepare(42)===PrepareShipment::REQUESTED && $prep->prepare(42)===PrepareShipment::DUPLICATE && $notes===1,'solicitud manual única');
$facts['code']='ABC123456';$facts['link']='https://www.servientrega.com/';
check($prep->reconcile(42)===PrepareShipment::ADVANCED && $prep->reconcile(42)===PrepareShipment::UNCHANGED,'guía conciliada una vez');
check($prep->observe(42,'servientrega','ABC123456','delivered')===PrepareShipment::ADVANCED,'entrega del transportista');
check($prep->observe(42,'servientrega','ABC123456','in_transit')===PrepareShipment::STALE,'evento atrasado');

$shipment=['order_id'=>42,'city_code'=>'11001','recipient_name'=>'Cliente Prueba','phone'=>'3001234567','address'=>'Calle 1','declared_value'=>24000,'weight_grams'=>500,'pieces'=>1,'cod_amount'=>0];
$carrier->inject('issue','timeout_applied');
check($carrier->issue('test-key-42',$shipment)['status']===P\CarrierGateway::UNCERTAIN,'emisión incierta');
$r=$carrier->reconcile('test-key-42');
check($r['status']===P\CarrierGateway::ISSUED && $carrier->issue('test-key-42',$shipment)['guide']===$r['guide'],'conciliación sin segunda guía');

$tables=['movements'=>[],'signals'=>[]];
$analytics=fake(P\AnalyticsStore::class,[
 'put'=>function($table,$fact) use (&$tables){
    $key=$fact['evidence_key'] ?? $fact['event_key'] ?? null;
    if(!$key) throw new RuntimeException('missing fact key');
    if(isset($tables[$table][$key]) && $tables[$table][$key]!==$fact) throw new RuntimeException('Conflicting analytics fact.');
    $tables[$table][$key]=$fact;
 },
 'read'=>function($table) use (&$tables){return array_values($tables[$table]);}
]);
$at='2026-12-20 12:00:00.000000';
$fact=['order_id'=>42,'source'=>'wompi','currency'=>'COP','total_minor'=>24000,'approved_minor'=>24000,'paid'=>true,'proof'=>'tx-1','paid_at'=>$at,
 'lines'=>[['item_id'=>10,'product_id'=>1,'variation_id'=>0,'qty'=>2,'net_minor'=>24000]],
 'refunds'=>[['refund_id'=>3,'amount_minor'=>12000,'at'=>$at,'lines'=>[['parent_item_id'=>10,'product_id'=>1,'variation_id'=>0,'qty'=>-1,'net_minor'=>-12000]]]]];
$reconcile=new BSC\Chat\Application\Analytics\ReconcilePayments($analytics,fn($f,$u,$page)=>$page===1?[$fact]:[],fn($f,$u,$page)=>$page===1?[$fact]:[]);
$reconcile->reconcile_order($fact);
$reconcile->reconcile_order($fact);
$reconcile->reconcile('2026-12-19 00:00:00.000000','2026-12-21 00:00:00.000000','2026-12-21 00:00:00.000000');
$m=array_values($tables['movements']);
check(count($m)===2 && array_sum(array_column($m,'amount_minor'))===12000,'compra y devolución únicas tras conciliación');
check(count($tables['signals'])===2,'líneas de compra y devolución únicas');


$missing=$fact;$missing['order_id']=43;$missing['proof']='';$missing['refunds']=[];
$report=$reconcile->reconcile_order($missing,false);
check(count($report['unverified'])===1 && $report['written']['movements']===0,'pago sin prueba visible como pérdida');
$mismatch=$fact;$mismatch['approved_minor']=1;$mismatch['refunds']=[];
$report=$reconcile->reconcile_order($mismatch,false);
check(count($report['conflicts'])===1,'monto discrepante visible');
