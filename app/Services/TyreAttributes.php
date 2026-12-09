<?php
declare(strict_types=1);
namespace App\Services;

/** Public tyre characteristics only. Missing or contradictory data stays unknown. */
final class TyreAttributes {
    public static function brand(string $value): string {
        $value=trim(preg_replace('/\s+/', ' ', $value));
        // Only explicitly approved aliases are combined in the portal.
        $aliases = [
            'BFGOODRICH'=>'BFGoodrich','BF GOODRICH'=>'BFGoodrich','B F GOODRICH'=>'BFGoodrich','B.F.GOODRICH'=>'BFGoodrich',
            'YOKOHAMA'=>'Yokohama','YOKOHAMA TYRE CO'=>'Yokohama',
            'I-LINK'=>'iLink','ILINK'=>'iLink','ROADX'=>'RoadX','ROAD-X'=>'RoadX',
            'POWER TRAC'=>'Powertrac','POWERTRAC'=>'Powertrac',
            'THREE A'=>'Three-A','THREE-A'=>'Three-A','3A'=>'Three-A', 'MAXXIS'=>'Maxxis'
        ];
        if (preg_match('/^B\.?\s*F\.?\s*GOODRICH$/i', $value)) return 'BFGoodrich';
        if (isset($aliases[strtoupper($value)])) return $aliases[strtoupper($value)];
        return $value;
    }
    public static function grade($value): string {
        $v=strtoupper(trim((string)$value));
        return preg_match('/\A[A-G]\z/D',$v)?$v:'';
    }
    public static function publicFields(array $r): array {
        $desc=strtoupper((string)($r['TyreDesc']??''));
        $cls=strtoupper(trim((string)($r['LTCClass']??'')));
        $eu=strtoupper(trim((string)($r['Class']??'')));
        $rf=strtoupper(trim((string)($r['RunFlat']??'')));
        $seasons=[];
        if (preg_match('/\b(?:ALL[ -]?SEASONS?|4[ -]?SEASONS?|ALL[ -]?WEATHER)\b/',$desc)) $seasons[]='All Season';
        if (preg_match('/\bWINTER\b/',$desc)||$cls==='WINTER') $seasons[]='Winter';
        if (preg_match('/\bSUMMER\b/',$desc)) $seasons[]='Summer';
        $season=count($seasons)===1?$seasons[0]:'Unknown';
        $negative=preg_match('/\b(?:NON[ -]?RUN[ -]?FLAT|NOT[ -]+RUN[ -]?FLAT)\b/',$desc) || in_array($rf,['N','NO','FALSE','0'],true);
        $clean=preg_replace('/\b(?:NON[ -]?RUN[ -]?FLAT|NOT[ -]+RUN[ -]?FLAT)\b/','',$desc);
        $positive=preg_match('/\b(?:RUN[ -]?FLAT|RFT|ROF)\b/',$clean)||in_array($rf,['Y','YES','TRUE','1'],true)||in_array($cls,['RUNFLAT','RUN FLAT'],true);
        $features=[];
        if ($positive&&!$negative) $features[]='Run Flat';
        if ($negative&&!$positive) $features[]='Not Run Flat';
        $xl=preg_match('/\b(?:XL|EXTRA[ -]LOAD|REINFORCED)\b/',$desc);
        $sl=preg_match('/\bSTANDARD[ -]LOAD\b/',$desc);
        if ($xl&&!$sl) $features[]='XL';
        if ($sl&&!$xl) $features[]='Standard Load';
        // Do not infer 3PMSF from season, nor EV from vehicle approval.
        if (preg_match('/\b3PMSF\b/',$desc) && !preg_match('/\b(?:NO|NOT|NON)[ -]+3PMSF\b/',$desc)) $features[]='3PMSF';
        $vehicle='Unknown';
        if (preg_match('/\b(?:SUV|4X4)\b/',$desc)||in_array($cls,['SUV','4X4'],true)) $vehicle='4x4';
        elseif (preg_match('/\bVAN\b/',$desc)||$cls==='VAN') $vehicle='Van';
        elseif (in_array($eu,['C2','C3'],true)||$cls==='COMMERCIAL') $vehicle='Commercial';
        elseif ($eu==='C1'||$cls==='CAR'||preg_match('/\bCAR\b/',$desc)) $vehicle='Car';
        // Exact, recognised stored approval values only. Unrecognised text is not projected.
        $oe=strtoupper(trim((string)($r['OEFitment']??'')));
        $oeMap=['BMW'=>['BMW'],'AUDI'=>['Audi'],'MERCEDES'=>['Mercedes-Benz'],'MERCEDES-BENZ'=>['Mercedes-Benz'],'PORSCHE'=>['Porsche'],'VOLVO'=>['Volvo'],'LAND ROVER'=>['Land Rover'],'LANDROVER'=>['Land Rover'],'BMW MERCEDES'=>['BMW','Mercedes-Benz'],'BMW MINI'=>['BMW','Mini'],'TESLA'=>['Tesla'],'JAGUAR'=>['Jaguar'],'JLR'=>['JLR'],'MASERATI'=>['Maserati'],'ALFA ROMEO'=>['Alfa Romeo'],'BENTLEY'=>['Bentley'],'POLESTAR'=>['Polestar'],'LAMBORGHINI'=>['Lamborghini'],'LOTUS'=>['Lotus'],'HYUNDAI'=>['Hyundai'],'FERRARI'=>['Ferrari'],'ASTON MARTIN'=>['Aston Martin'],'VW'=>['Volkswagen'],'VW ELECTRIC'=>['Volkswagen'],'MCLAREN'=>['McLaren'],'RENAULT'=>['Renault'],'GENESIS'=>['Genesis'],'FORD'=>['Ford'],'MINI'=>['Mini'],'ROLLS ROYCE'=>['Rolls-Royce'],'MO'=>['Mercedes-Benz'],'MO1'=>['Mercedes-Benz'],'AO'=>['Audi'],'N0'=>['Porsche'],'T0'=>['Tesla'],'*'=>['BMW'],'★'=>['BMW']];
        return ['Manufacturer'=>self::brand((string)($r['Manufacturer']??'')),'Season'=>$season,'VehicleClass'=>$vehicle,'Features'=>$features,'OEApprovals'=>$oeMap[$oe]??[],'RollingRes'=>self::grade($r['RollingRes']??''),'WetGrip'=>self::grade($r['WetGrip']??'')];
    }
}
