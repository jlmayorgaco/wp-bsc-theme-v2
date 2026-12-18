<?php
declare(strict_types=1);

// Ejemplo independiente con datos ficticios. No carga WordPress, no abre archivos ni usa la red.
if (PHP_SAPI !== 'cli') { exit; }
date_default_timezone_set('America/Bogota');
mt_srand(72804, MT_RAND_MT19937);
function verify(bool $ok, string $case): void {
    if (!$ok) { throw new RuntimeException($case); }
}
function percentile(array $sample, float $p): ?int {
    if (!$sample) { return null; }
    sort($sample, SORT_NUMERIC);
    return $sample[(int)ceil(count($sample) * $p) - 1];
}
function dayCell(int $at): array {
    return [(int)date('N', $at) - 1, intdiv((int)date('G', $at), 6)];
}
function matrix(): array { return array_fill(0, 7, [0,0,0,0]); }
function totalCells(array $grid): int { return array_sum(array_map('array_sum', $grid)); }

// Cada fila de pauta ya está consolidada por campaña, con un solo destino en este ejemplo.
// Canal, campaña o fuente desconocida, chats, inversión COP, pago probable %, producto principal.
$sources = [
    ['WA','Rutina en 3 pasos', 165, 760000, 24, 0],
    ['IG','Piel luminosa',     205, 710000, 10, 1],
    ['IG','Doble limpieza',    112, 490000, 20, 2],
    ['WA','Taller en pareja',   82, 390000, 21, 3],
    ['WA',null,                158, null,   17, 4],
    ['IG',null,                118, null,   12, 1],
];
$products = [
    ['Kit de rutina', 175000], ['Sérum hidratante', 87000],
    ['Aceite limpiador', 99900], ['Taller · cupo', 120000],
    ['Protector solar', 62000],
];
$topics = ['Precio', 'Envío', 'Disponibilidad', 'Cómo elegir', 'Modo de uso'];
$chats = $events = $comments = [];
$start = strtotime('2026-11-02 00:00:00');
foreach ($sources as $id => [$channel,$label,$count,$spend,$prob,$primary]) {
    for ($i=0; $i<$count; $i++) {
        $key = "$id-$i";
        $bucket = [0,1,1,1,2,2,2,2,2,3,3,3,3,3,3][mt_rand(0,14)];
        $at = $start + mt_rand(0,27)*86400 + $bucket*21600 + mt_rand(0,21599);
        $item = mt_rand(1,100)<=68 ? $primary : mt_rand(0,4);
        $removed = mt_rand(1,100) <= ($item===2 ? 23 : 6);
        $escalated = mt_rand(1,100) <= ($channel==='WA' ? 28 : 37);
        $wait = $escalated && mt_rand(1,100)>8 ? mt_rand(22, $channel==='WA'?1050:1900) : null;
        $bot = mt_rand(1,100)>12 ? mt_rand(2,16) : null;
        $useful = $bot ?? $wait;
        $link = $useful!==null && !$removed && mt_rand(1,100)<=50;
        $created = $link && mt_rand(1,100)<=74;
        $paid = $created && mt_rand(1,100) <= 2*$prob + (in_array(date('N',$at),['5','6'],true)?17:0);
        $chats[$key] = compact('id','channel','at','item','removed','escalated','wait','bot','useful','link','created');
        if ($channel==='IG' && mt_rand(0,99)<35) {
            // Ejemplos de comentarios públicos distintos, independientes de la identidad de los chats.
            $comments[] = [mt_rand(0,4), mt_rand(1,100)>13 ? mt_rand(60,3800) : null];
        }
        if (!$paid) { continue; }
        $paidAt = $at + mt_rand(2400, 32400);
        $amount = $products[$item][1];
        $payment = ['paid', $key, 'P'.$key, $paidAt, $amount];
        $events[] = $payment;
        if ($i%3===0) { $events[] = $payment; } // Entrega repetida.
        if ($i%13===0) {
            $refund = ['refund', $key, 'R'.$key, $paidAt+86400, intdiv($amount,2)];
            $events[] = $refund;
            $events[] = $refund;
        }
    }
}

// En el ejemplo hay una orden como máximo por episodio. Solo entran pagos verificados.
// La clave de reembolso es independiente. El orden de entrega no importa.
function ledger(array $events, array $chats): array {
    $seen = $paid = $refund = [];
    foreach ($events as $event) {
        [$type,$key,$external,$time,$amount] = $event;
        verify(in_array($type,['paid','refund'],true) && $amount>0 && isset($chats[$key]), 'Evento inválido');
        if (isset($seen[$external])) {
            verify($seen[$external]===$event, 'Conflicto de ID externo');
            continue;
        }
        $seen[$external] = $event;
        if ($type==='paid') {
            verify(!isset($paid[$key]) && $chats[$key]['created'] && $time>=$chats[$key]['at'], 'Revisar orden');
            $paid[$key] = ['at'=>$time, 'gross'=>$amount, 'net'=>$amount];
        } else {
            $refund[$key] = ($refund[$key] ?? 0) + $amount;
        }
    }
    foreach ($refund as $key=>$amount) {
        verify(isset($paid[$key]) && $paid[$key]['gross']>=$amount, 'Revisar reembolso');
        $paid[$key]['net'] -= $amount;
    }
    ksort($paid);
    return $paid;
}
$paid = ledger($events,$chats);
verify($paid===ledger(array_reverse($events),$chats),'Fuera de orden');
verify($paid===ledger(array_merge($events,$events),$chats),'Duplicados');
verify(count($chats)===840 && count($paid)>0, 'Volumen de ejemplo');
$report = [];
foreach (['ALL','WA','IG'] as $filter) {
    $subset = array_filter($chats, fn($r)=>$filter==='ALL'||$filter===$r['channel']);
    $table = $replies = $human = $bot = $items = [];
    $starts = $payments = matrix();
    $requested = $unanswered = $links = $orders = 0;
    foreach ($sources as $id=>[$channel,$campaign,$count,$spend]) {
        if ($filter!=='ALL' && $filter!==$channel) {continue;}
        $table[$id] = ['campaign'=>$campaign,'ch'=>$channel,'spend'=>$spend,'chats'=>0,'paid'=>0,'net'=>0];
    }
    foreach ($products as $i=>[$name]) {
        $items[$i]=['name'=>$name,'asked'=>0,'out'=>0,'paid'=>0,'net'=>0];
    }
    foreach ($subset as $key=>$row) {
        $id=$row['id']; $p=$row['item'];
        ++$table[$id]['chats'];
        ++$items[$p]['asked'];
        $items[$p]['out'] += (int)$row['removed'];
        [$d,$h] = dayCell($row['at']);
        ++$starts[$d][$h];
        if ($row['useful']!==null) { $replies[]=$row['useful']; } else { ++$unanswered; }
        if ($row['bot']!==null) { $bot[]=$row['bot']; }
        if ($row['escalated']) { ++$requested; }
        if ($row['wait']!==null) { $human[]=$row['wait']; }
        $links += (int)$row['link']; $orders += (int)$row['created'];
        if (!isset($paid[$key])) {continue;}
        $sale=$paid[$key];
        [$d,$h]=dayCell($sale['at']);
        ++$payments[$d][$h];
        ++$table[$id]['paid']; $table[$id]['net']+=$sale['net'];
        ++$items[$p]['paid']; $items[$p]['net']+=$sale['net'];
    }
    $tables = array_values($table);
    $adRows=array_filter($table,fn($r)=>$r['campaign']!==null);
    $adNet=array_sum(array_column($adRows,'net'));
    $cost=array_sum(array_column($adRows,'spend'));
    $total=array_sum(array_column($tables,'net'));
    $n=totalCells($payments);
    $chatsCount=count($subset);
    $timings=[];
    foreach (['Primera respuesta útil'=>$replies,'Bot'=>$bot,'Asesora tras traspaso'=>$human] as $title=>$sample) {
        $timings[]=[$title,count($sample),percentile($sample,.5),percentile($sample,.9)];
    }
    verify($chatsCount===totalCells($starts) && $chatsCount>= $links && $links >= $orders && $orders >= $n, 'Embudo');
    verify(array_sum(array_column($tables,'paid'))===$n && $n===array_sum(array_column($items,'paid')), 'Pedidos únicos');
    verify($total===array_sum(array_column($items,'net')) && $adNet<=$total,'Importes');
    $pending = $requested-count($human);
    $report[$filter]=compact('chatsCount','n','total','adNet','cost','tables','items','timings','requested','pending','unanswered','links','orders','starts','payments');
}
foreach (['total','cost','n','adNet','chatsCount','links','orders','requested','pending','unanswered'] as $name) {
    verify($report['WA'][$name]+$report['IG'][$name]===$report['ALL'][$name],$name);
}
$report['comments']=[];
foreach ($topics as $i=>$name) {
    $group=array_filter($comments,fn($c)=>$c[0]===$i);
    $times=array_filter(array_column($group,1),fn($t)=>$t!==null);
    $report['comments'][]=[$name,count($group),count($group)-count($times),percentile($times,.5)];
}
if (in_array('--csv',$argv,true)) {
    fputcsv(STDOUT,['demo','canal','campana','chats','pagados','neto_cop','gasto_cop','roas'], ';', '"', '');
    foreach ($report['ALL']['tables'] as $r) {
        fputcsv(STDOUT,[1,$r['ch'],$r['campaign']??'Sin atribuir',$r['chats'],$r['paid'],$r['net'],$r['spend'],
            $r['spend'] ? number_format($r['net']/$r['spend'],2,',','') : ''], ';', '"', '');
    }
} else {
    echo json_encode($report,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR), PHP_EOL;
}
