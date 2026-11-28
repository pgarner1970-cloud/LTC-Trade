<?php
require_once __DIR__ . '/trade_guard.php';
trade_require();
require_once __DIR__ . '/trade_tokens.php';
require_once __DIR__ . '/db.php';
$stmt=$pdo->prepare("SELECT b.EAN,b.Supplier,b.TyreDesc,b.UnitSellPrice,b.Quantity,COALESCE(t.Manufacturer,'') AS Manufacturer FROM tblbasket b LEFT JOIN tbltyredata t ON b.EAN=t.EAN AND b.Supplier=t.Supplier WHERE b.basket_id=? ORDER BY b.EAN");
$stmt->execute([session_id()]);
trade_prune_tokens('basket',2000);
$data=[];
while ($row=$stmt->fetch(PDO::FETCH_ASSOC)) {
    $id=trade_issue_token('basket',['ean'=>(string)$row['EAN'],'source'=>(string)$row['Supplier']],7200);
    $data[]=['LineId'=>$id,'EAN'=>(string)$row['EAN'],'TyreDesc'=>(string)$row['TyreDesc'],'UnitSellPrice'=>(string)$row['UnitSellPrice'],'Quantity'=>(int)$row['Quantity'],'Manufacturer'=>(string)$row['Manufacturer']];
}
trade_json($data);
