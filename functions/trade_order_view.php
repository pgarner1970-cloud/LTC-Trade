<?php
function oh($v): string {return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function om($p): string {return '£'.number_format((int)$p/100,2);}
function od($date): string {if(!$date)return 'Not recorded';$d=DateTimeImmutable::createFromFormat('!Y-m-d',(string)$date);return $d&&$d->format('Y-m-d')===$date?$d->format('d M Y'):'Not recorded';}
function order_url(array $query=[]): string {return 'index.php'.($query?'?'.http_build_query($query):'');}
function order_csrf(): void {echo '<input type="hidden" name="csrf" value="'.oh(trade_csrf_token()).'">';}
function order_page_start(string $title): void {global $pdo;?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title><?=oh($title)?> – LTC Tyres</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link href="css/trade-orders.css?v=20261209-t13" rel="stylesheet"></head><body><?php include __DIR__.'/menu.php';?><main class="orders-main"><?php }
function order_page_end(): void {echo '</main></body></html>';}
function order_progress(string $status): void {$keys=array_keys(TradeOrders::STAGES);$pos=array_search($status,$keys,true);if($pos===false){echo '<p>Status not recorded</p>';return;}?>
<div class="order-progress" aria-label="Order status: <?=oh(TradeOrders::STAGES[$status])?>"><?php foreach(TradeOrders::STAGES as $key=>$label):$i=array_search($key,$keys,true);?><span class="<?=$i===$pos?'current':($i<$pos?'passed':'')?>" <?=$i===$pos?'aria-current="step"':''?>><?=oh($label)?></span><?php endforeach;?></div><?php }
