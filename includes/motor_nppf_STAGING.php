<?php
/**
 * TOTALXPEDIENT · MOTOR NPPF / REGLAS CANÓNICAS · v1.2.1 STAGING · 11-dic-2026
 * Ubicación STAGING: /plataforma/includes/motor_nppf_STAGING.php
 * Copia de prueba. No debe sobrescribir el motor de producción.
 *
 * ÚNICA FUENTE para fechas y clasificación de NPPF en Index y Ranking.
 * Se puede incluir desde dos contextos:
 *  1. index_STAGING.php: require_once normal; ejecuta el motor de tarjetas NPPF.
 *  2. ranking_nppf_STAGING.php: define('TX_NPPF_SOLO_REGLAS', true) antes del
 *     require_once; solamente declara las funciones canónicas, SIN consultas,
 *     SIN efectos secundarios sobre $conexion, el HC o los indicadores Index.
 *
 * Fecha operativa: AYER, zona America/Merida (no fecha de importación NPPF).
 * Ciclo 01: instalado día 01 -> corte M1 último día del mes de instalación;
 *           fin precio de lista 05 del mes siguiente.
 * Ciclo 28: instalado día 28 al último día -> corte M1 día 27 mes siguiente;
 *           fin precio de lista corte + 5 días calendario.
 * Ordinario (02-27): corte M1 día (instalación - 1) del mes siguiente;
 *                    fin precio lista = corte M1 + 5 días calendario.
 * Clasificación M1 usa fecha HOY (America/Merida) vs FIN PRECIO LISTA:
 * PREVENTIVO si hoy < fin; M1 en fin o después. La fecha operativa AYER
 * sigue usándose SOLO para navegación / selección de cosechas.
 * Solo M1 puede ser PREVENTIVO; M2/M3/M4 representan primera factura
 * todavía impagada. Reversos se incluyen conforme a la fuente.
 * Días vs vencimiento = HOY - fin precio lista; cálculo canónico reutilizable.
 * Porcentajes = cuentas NPPF confirmadas / instalaciones de su cohorte;
 * PREVENTIVO excluido del porcentaje confirmado. HC continúa siendo su motor
 * de certificación jerárquica, sin modificaciones ni escrituras a tablas.
 */

if (!class_exists('NppfReglasCanonicas', false)) {
final class NppfReglasCanonicas {
    public const VERSION = '1.2.1';
    private const ZONA = 'America/Merida';

    private static function fecha(string $date): DateTimeImmutable {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone(self::ZONA));
        if (!$d || $d->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('Fecha NPPF inválida: '.$date);
        }
        return $d;
    }

    /** Fecha de evaluación NPPF para el día vencido, independiente del snapshot. */
    public static function fechaOperativa(?string $fechaHoy = null): string {
        $hoy = $fechaHoy === null
            ? new DateTimeImmutable('today', new DateTimeZone(self::ZONA))
            : self::fecha($fechaHoy);
        return $hoy->modify('-1 day')->format('Y-m-d');
    }

    /** Fecha civil de evaluación de NPPF, independiente de la fecha operativa de navegación. */
    public static function fechaEvaluacionNppf(?string $fechaHoy = null): string {
        return $fechaHoy === null
            ? (new DateTimeImmutable('today', new DateTimeZone(self::ZONA)))->format('Y-m-d')
            : self::fecha($fechaHoy)->format('Y-m-d');
    }

    /** Desplaza meses preservando el día, sin desbordar febrero ni meses cortos. */
    public static function desplazarMeses(string $date, int $monthsBack): string {
        $d = self::fecha($date);
        $index = (int)$d->format('Y')*12 + (int)$d->format('n') - 1 - $monthsBack;
        $year = intdiv($index, 12);
        $month = (($index % 12) + 12) % 12 + 1;
        if ($year < 1 || $year > 9999) throw new InvalidArgumentException('Mes fuera de rango NPPF.');
        $first = self::fecha(sprintf('%04d-%02d-01', $year, $month));
        $day = min((int)$d->format('j'), (int)$first->format('t'));
        return $first->setDate($year, $month, $day)->format('Y-m-d');
    }

    /** Corte mensual M1 y fin de precio de lista: cinco días calendario después. */
    public static function primeraFactura(string $fechaInstalacion): array {
        $d = self::fecha($fechaInstalacion);
        $day = (int)$d->format('j');
        $next = $d->modify('first day of next month');

        if ($day === 1) {
            $cycle = '01';
            $cut = $d->modify('last day of this month');
        } elseif ($day >= 28) {
            $cycle = '28';
            $cut = $next->setDate((int)$next->format('Y'), (int)$next->format('n'), 27);
        } else {
            $cycle = 'ORDINARIO';
            $cut = $next->setDate((int)$next->format('Y'), (int)$next->format('n'), $day - 1);
        }
        return [
            'ciclo' => $cycle,
            'corte_m1' => $cut->format('Y-m-d'),
            'fin_precio_lista' => $cut->modify('+5 days')->format('Y-m-d'),
        ];
    }

    public static function corteM1(string $fechaInstalacion): string {
        return self::primeraFactura($fechaInstalacion)['corte_m1'];
    }

    public static function finPrecioLista(string $fechaInstalacion): string {
        return self::primeraFactura($fechaInstalacion)['fin_precio_lista'];
    }

    /**
     * Días calendario contra el fin de precio de lista (regla COMERCIAL).
     * Negativo: faltan días para vencer; cero: vence hoy; positivo: vencido.
     * Fecha de evaluación = HOY (America/Merida), no fecha operativa AYER.
     * La fecha de instalación es la única entrada para derivar el vencimiento.
     */
    public static function diasVsFinPrecioLista(string $fechaInstalacion, string $fechaEvaluacion): int {
        $fin = self::fecha(self::finPrecioLista($fechaInstalacion));
        $hoy = self::fecha($fechaEvaluacion);
        return (int)$fin->diff($hoy)->format('%r%a');
    }

    /** Sólo M1 preventiva si HOY es anterior a fin precio lista; al vencer pasa a M1. */
    public static function clasificar(string $fechaInstalacion, string $fechaEvaluacion, string $cohorte): string {
        $cohorte = strtolower(trim($cohorte));
        if (!in_array($cohorte, ['m1', 'm2', 'm3', 'm4'], true)) {
            throw new InvalidArgumentException('Cosecha NPPF desconocida: '.$cohorte);
        }
        self::fecha($fechaEvaluacion);
        if ($cohorte === 'm1' && $fechaEvaluacion < self::finPrecioLista($fechaInstalacion)) {
            return 'PREVENTIVO M1';
        }
        return strtoupper($cohorte);
    }

    public static function esPreventivoM1(string $fechaInstalacion, string $fechaEvaluacion): bool {
        return self::clasificar($fechaInstalacion, $fechaEvaluacion, 'm1') === 'PREVENTIVO M1';
    }

    /** Porcentaje de cuentas confirmadas dividido entre instalaciones, no suma de tasas. */
    public static function tasa(int $nppf, int $instalaciones): ?float {
        return $instalaciones > 0 ? 100.0 * $nppf / $instalaciones : null;
    }
}
}

// Contrato de inclusión: Ranking solo necesita las reglas canónicas y NUNCA
// debe ejecutar las consultas propias del Dashboard. Index no define este modo.
if (defined('TX_NPPF_SOLO_REGLAS') && TX_NPPF_SOLO_REGLAS === true) {
    return;
}

/** TotalXpedient INDEX - bloque ejecutivo NPPF. Solo lectura; v1.2 (2026-12-01).
 * Motor único: define reglas canónicas y calcula tarjetas del Index.
 * Requiere $conexion, $periodo, fechas Dashboard y variables de alcance del INDEX.
 * NO modifica motor_hc ni tablas NPPF. El universo se rotula según su fuente.
 */
$tx360 = ['ok'=>false,'error'=>null,'cut'=>null,'eval'=>NppfReglasCanonicas::fechaEvaluacionNppf(), 'operational_cut'=>NppfReglasCanonicas::fechaOperativa(),
    'groups'=>['older'=>[],'m1'=>[]], 'cohortGroups'=>[], 'cohortTotals'=>[],'trend'=>[],'packages'=>['older'=>[],'m1'=>[],'prevent'=>[]],'cohortLabels'=>[],
    'universe'=>'','totals'=>[],'m1_month'=>null,'speeds'=>[],
    'clusters'=>['top'=>[],'bottom'=>[],'all'=>[],'byCohort'=>[],'total'=>0,'source'=>null,'error'=>null,'unclassified_ins'=>0]];
if (!function_exists('tx360_norm_account')) {
function tx360_norm_account($raw): string {
    $v = preg_replace('/\D/u','',(string)$raw) ?? '';
    return $v===''?'':(ltrim($v,'0')?:'0');
}
function tx360_norm_district($d): string {
    $s = strtoupper(trim((string)$d));
    $s = str_replace([' / ','/','  '],[' ',' ',' '],$s);
    $s = preg_replace('/\s+/',' ',$s);
    if (in_array($s,['COATZA MINA','COATZACOALCOS MINATITLAN'],true)) return 'COATZA / MINA';
    return $s;
}
function tx360_shift(string $date,int $back): string {
    return NppfReglasCanonicas::desplazarMeses($date,$back);
}
function tx360_m1_cut(string $date): string {return NppfReglasCanonicas::corteM1($date);}
function tx360_rate(array $s): ?float {
    $pct=NppfReglasCanonicas::tasa((int)($s['nppf']??0),(int)($s['ins']??0));
    return $pct===null ? null : round($pct,2);
}
function tx360_months(string $first,string $last): array {
    $out=[];$a=new DateTimeImmutable(substr($first,0,7).'-01');$b=new DateTimeImmutable(substr($last,0,7).'-01');
    while($a<=$b){$out[$a->format('Y-m')]=['ins'=>0,'nppf'=>0,'prevent'=>0];$a=$a->modify('+1 month');}
    return $out;
}
function tx360_metric(): array {return ['ins'=>0,'nppf'=>0,'prevent'=>0];}
function tx360_bucket(array &$items,string $key,string $class): void {
    $items[$key]??=tx360_metric();
    $items[$key]['ins']++;
    if($class==='nppf')$items[$key]['nppf']++;
    if($class==='prevent')$items[$key]['prevent']++;
}
function tx360_sort_asc_rate(array $data, string $field='nppf'): array {
    uasort($data, static function($a,$b) use($field){
        $ra = (($a['ins']??0) > 0) ? (($a[$field]??0) / $a['ins']) : INF;
        $rb = (($b['ins']??0) > 0) ? (($b[$field]??0) / $b['ins']) : INF;
        if ($ra == $rb) return ($a['ins']??0) <=> ($b['ins']??0);
        return $ra <=> $rb;
    });
    return $data;
}
function tx360_reorder_by_keys(array $data, array $keys, string $field='nppf'): array {
    $ordered = [];
    foreach ($keys as $k) if (isset($data[$k])) $ordered[$k] = $data[$k];
    $remaining = array_diff_key($data, $ordered);
    if ($remaining) {
        $remaining = tx360_sort_asc_rate($remaining, $field);
        foreach ($remaining as $k=>$v) $ordered[$k] = $v;
    }
    return $ordered;
}
}
try {
    if (!($conexion instanceof mysqli)) throw new RuntimeException('Conexión de datos no disponible');
    $cutRes=mysqli_query($conexion,"SELECT fecha_corte FROM nppf_cargas WHERE estado='OK' ORDER BY fecha_corte DESC,id DESC LIMIT 1");
    $snapshot=$cutRes ? mysqli_fetch_assoc($cutRes):null;
    if (!$snapshot) throw new RuntimeException('No existe corte NPPF publicado (estado OK)');
    $tx360['cut']=(string)$snapshot['fecha_corte'];
    // Taxonomía OFICIAL de velocidades, sin modificar Motor Comercial de producción.
    require_once __DIR__.'/motor_comercial.php';
    $speedAllowed = MotorComercial::velocidadesMix();
    $speedCanon = [];
    foreach ($speedAllowed as $v) $speedCanon[mb_strtoupper(trim($v),'UTF-8')] = $v;
    $speedMap = []; $speedConflict = [];
    $cr = mysqli_query($conexion, 'SELECT nombre_plan, velocidad_agrupada FROM catalogo_paquetes');
    if (!$cr) throw new RuntimeException('Catálogo de velocidades no disponible');
    while ($p = mysqli_fetch_assoc($cr)) {
        $k=mb_strtoupper(preg_replace('/\s+/u',' ',trim((string)$p['nombre_plan'])),'UTF-8');
        if($k==='')continue;
        $v=mb_strtoupper(preg_replace('/\s+/u',' ',trim((string)($p['velocidad_agrupada']??''))),'UTF-8');
        $label=$speedCanon[$v]??'No clasificada';
        if(isset($speedMap[$k]) && $speedMap[$k]!==$label) $speedConflict[$k]=true;
        $speedMap[$k]=$label;
    }
    foreach($speedConflict as $k=>$_)$speedMap[$k]='No clasificada';
    foreach(['m4','m3','m2','m1'] as $m)$tx360['speeds'][$m]=[];
    // Fuente del clúster: dato del evento de instalación. No inferirlo de distrito,
    // municipio, nombre de paquete ni del catálogo agregado Clusters_BDU.
    $clusterColumn = null;
    $columnsRes = mysqli_query($conexion, "SHOW COLUMNS FROM instalaciones");
    $installCols = [];
    while ($columnsRes && ($col = mysqli_fetch_assoc($columnsRes))) {
        $installCols[strtolower((string)$col['Field'])] = (string)$col['Field'];
    }
    foreach (['cluster','clúster','nombre_cluster','nombre_clúster','cluster_bdu','cluster_hijo','cluster_nombre','nombre_cl','cluster_name'] as $candidate) {
        if (isset($installCols[$candidate])) { $clusterColumn=$installCols[$candidate]; break; }
    }
    $clusterFieldSql = $clusterColumn!==null ? '`'.str_replace('`','',$clusterColumn).'` AS tx_cluster' : "NULL AS tx_cluster";
    $tx360['clusters']['source']=$clusterColumn;
    if ($clusterColumn===null) {
        $tx360['clusters']['error']='No se encontró un campo de clúster en instalaciones; falta identificar la fuente cuenta → clúster.';
    }
    $clusterGroups = [];
    $clusterCohorts = [];
    foreach(['m4','m3','m2','m1'] as $c) {
        $tx360['cohortGroups'][$c]=['district'=>[],'channel'=>[]];
        $tx360['cohortTotals'][$c]=tx360_metric();
        $clusterCohorts[$c]=[];
    }


    // Index puede mostrar un período calendario que aún no llegó a día vencido.
    // Solo el BLOQUE NPPF se limita a la fecha operativa AYER para cosechas; el resto del
    // Dashboard (ventas, HC, penetración, metas, etc.) mantiene sus fechas.
    $refStart=$periodo==='semanal' ? $tx_semana_lunes->format('Y-m-d') : sprintf('%04d-%02d-01',$anio_query,$mes_actual);
    if ($periodo==='semanal') {
        $weekMax=(new DateTimeImmutable($tx360['operational_cut']))->modify('monday this week')->format('Y-m-d');
        if ($refStart>$weekMax) $refStart=$weekMax;
        $refEnd=min((new DateTimeImmutable($refStart))->modify('+6 days')->format('Y-m-d'),$tx360['operational_cut']);
    } else {
        $monthMax=substr($tx360['operational_cut'],0,7).'-01';
        if ($refStart>$monthMax) $refStart=$monthMax;
        // Comparativo mensual: cosechas mensuales completas (igual que Ranking).
        $refEnd=(new DateTimeImmutable($refStart))->format('Y-m-t');
    }
    $tx360['ref_start']=$refStart;
    $tx360['ref_end']=$refEnd;
    $cohorts=['m4'=>[], 'm3'=>[], 'm2'=>[], 'm1'=>[]];
    if($periodo==='mensual'){
        // El comparativo de calidad usa COSECHAS MENSUALES COMPLETAS, incluso si INDEX está MTD.
        foreach([4,3,2,1] as $n){$a=tx360_shift($refStart,$n);$b=date('Y-m-t',strtotime($a));
            for($d=new DateTimeImmutable($a);$d<=new DateTimeImmutable($b);$d=$d->modify('+1 day'))$cohorts['m'.$n][$d->format('Y-m-d')]=true;
        }
    } else {
        // Igual que Ranking: días ISO elegidos, desplazamiento por día calendario exacto.
        $days=$tx_dashboard_dias_iso ?: range(1,7);
        // Si la semana está en curso, los días futuros no generan cosechas.
        $cutWeek=(new DateTimeImmutable($tx360['operational_cut']))->modify('monday this week')->format('Y-m-d');
        if ($refStart===$cutWeek) {
            $maxIso=(int)(new DateTimeImmutable($tx360['operational_cut']))->format('N');
            $days=array_values(array_filter($days,static fn($day)=>(int)$day<=$maxIso));
            if (!$days) $days=range(1,$maxIso);
        }
        for($d=new DateTimeImmutable($refStart);$d<=new DateTimeImmutable($refEnd);$d=$d->modify('+1 day')){
            if(!in_array((int)$d->format('N'),$days,true))continue;
            foreach([4,3,2,1] as $n)$cohorts['m'.$n][tx360_shift($d->format('Y-m-d'),$n)]=true;
        }
    }
    $byDate=[];$labels=[];
    foreach($cohorts as $m=>$dates){$keys=array_keys($dates);sort($keys);
        $labels[$m]=$keys ? date('d/m/Y',strtotime($keys[0])).'–'.date('d/m/Y',strtotime(end($keys))) : 'Sin fechas';
        foreach($keys as $date)$byDate[$date]=$m;
    }
    $tx360['cohortLabels']=$labels;
    $m1First=$cohorts['m1']?min(array_keys($cohorts['m1'])):$refStart;
    $m1Last=$cohorts['m1']?max(array_keys($cohorts['m1'])):$refEnd;
    $tx360['m1_month']=substr($m1First,0,7);
    $start='2026-01-01';
    $end=max(array_keys($byDate));
    $raw=[];
    $s=$conexion->prepare("SELECT cuenta,cuenta_clave,fecha_activacion,tipo,distrito,canal_venta,desc_plan FROM nppf_registros WHERE presente_en_ultimo_corte=1 AND UPPER(TRIM(region))='SUR' AND fecha_activacion BETWEEN ? AND ?");
    if(!$s)throw new RuntimeException('Consulta NPPF no disponible');
    $s->bind_param('ss',$start,$end);$s->execute();$rows=$s->get_result();
    while($r=$rows->fetch_assoc()){
        $account=tx360_norm_account($r['cuenta_clave']?:$r['cuenta']);$act=(string)$r['fecha_activacion'];
        if($account===''||$act==='')continue;
        $raw[$account][$act]=$r; // duplicados de snapshot: una cuenta por fecha
    }$s->close();
    $tx360['groups']=['older'=>['district'=>[],'channel'=>[]],'m1'=>['district'=>[],'channel'=>[]]];
    $tx360['packages']=['older'=>[],'m1'=>[],'prevent'=>[]];
    $tx360['trend']=tx360_months($start,$m1Last);
    $tx360['totals']=['older'=>tx360_metric(),'m1'=>tx360_metric()];
    // Director/Admin: todos los canales, como KPI superior por distrito.
    // Líder/Coach: únicamente cuentas HC certificadas dentro de su línea, como motor del INDEX.
    $isRegion=!$scope_activo && in_array($rol,['admin','director_regional'],true);
    $isDistrict=($scope_activo && $scope_nivel==='director_distrital') || (!$scope_activo && $rol==='director_distrital');
    $districtTarget=tx360_norm_district($scope_activo ? ($distrito_scope??'') : $distrito_usuario);
    $hcMode=!$isRegion && !$isDistrict && !$tx_stg_es_vendedor;
    $sellerMode=!$isRegion && !$isDistrict && $tx_stg_es_vendedor;
    if($hcMode && !$tx_stg_hc_ok) throw new RuntimeException('Motor HC no disponible para certificar las cosechas de esta línea');
    $tx360['universe']=$isRegion?'Todos los canales · Región SUR':($isDistrict?'Todos los canales · Distrito':'Instalaciones certificadas por Motor HC · Línea autorizada');
    $seen=[];
    $consume=function($account,$date,$district,$channel,$plan,$cluster) use (&$tx360,&$clusterGroups,&$clusterCohorts,&$raw,&$seen,&$byDate,$districtTarget,$isRegion,$isDistrict,$end,$speedMap){
        $date=substr((string)$date,0,10);$account=tx360_norm_account($account);
        if($account===''||$date===''||$date>$end)return;
        $unique=$account.'|'.$date;
        if(isset($seen[$unique]))return;$seen[$unique]=true;
        $district=tx360_norm_district($district);
        if(!$isRegion && $isDistrict && $district!==$districtTarget)return;
        $channel=strtoupper(trim((string)$channel));$channel=$channel!==''?$channel:'SIN CANAL';
        $plan=strtoupper(trim((string)$plan));$plan=$plan!==''?$plan:'SIN PAQUETE';
        $r=$raw[$account][$date]??null;
        if(!$r){ // Ranking permite diferencia de fecha de activación máxima de 1 día.
            foreach([-1,1] as $off){$near=(new DateTimeImmutable($date))->modify(($off<0?'-':'+').'1 day')->format('Y-m-d');
                if(isset($raw[$account][$near])){$r=$raw[$account][$near];break;}
            }
        }
        if($r && tx360_norm_district((string)$r['distrito'])!==$district)$r=null;
        $isM1Month=substr($date,0,7)===substr($end,0,7);
        $class=$r ? (($isM1Month && NppfReglasCanonicas::esPreventivoM1((string)$r['fecha_activacion'], $tx360['eval']))?'prevent':'nppf') : '';
        $ym=substr($date,0,7);
        if(isset($tx360['trend'][$ym])){
            $tx360['trend'][$ym]['ins']++;
            if($class==='nppf')$tx360['trend'][$ym]['nppf']++;
            if($class==='prevent')$tx360['trend'][$ym]['prevent']++;
        }
        if(!isset($byDate[$date]))return;
        $cohort=$byDate[$date];$group=$cohort==='m1'?'m1':'older';
        // Preventivo se permite ÚNICAMENTE en M1, no en las otras cosechas.
        if($r)$class=NppfReglasCanonicas::clasificar((string)$r['fecha_activacion'], $tx360['eval'], $cohort)==='PREVENTIVO M1'?'prevent':'nppf';
        $tx360['totals'][$group]['ins']++;
        if($class==='nppf')$tx360['totals'][$group]['nppf']++;
        if($class==='prevent')$tx360['totals'][$group]['prevent']++;
        tx360_bucket($tx360['groups'][$group]['district'],$district,$class);
        tx360_bucket($tx360['groups'][$group]['channel'],$channel,$class);
        tx360_bucket($tx360['cohortGroups'][$cohort]['district'],$district,$class);
        tx360_bucket($tx360['cohortGroups'][$cohort]['channel'],$channel,$class);
        $tx360['cohortTotals'][$cohort]['ins']++;
        if($class==='nppf')$tx360['cohortTotals'][$cohort]['nppf']++;
        if($class==='prevent')$tx360['cohortTotals'][$cohort]['prevent']++;
        if($tx360['clusters']['source'] !== null) {
            $cluster=trim((string)$cluster);
            if ($cluster==='' || $cluster==='-' || strtoupper($cluster)==='NULL') {
                $tx360['clusters']['unclassified_ins']++;
            } else {
                // Clave compuesta: nombres iguales en distritos distintos son entidades separadas.
                $cluster = mb_strtoupper(preg_replace('/\s+/u',' ', $cluster),'UTF-8');
                $clusterKey=$district.'|'.$cluster;
                $clusterCohorts[$cohort][$clusterKey]??=['name'=>$cluster,'district'=>$district,'ins'=>0,'nppf'=>0,'prevent'=>0];
                $clusterCohorts[$cohort][$clusterKey]['ins']++;
                if($class==='nppf')$clusterCohorts[$cohort][$clusterKey]['nppf']++;
                if($class==='prevent')$clusterCohorts[$cohort][$clusterKey]['prevent']++;
                if($group==='older'){
                    $clusterGroups[$clusterKey]??=['name'=>$cluster,'district'=>$district,'ins'=>0,'nppf'=>0];
                    $clusterGroups[$clusterKey]['ins']++;
                    if($class==='nppf')$clusterGroups[$clusterKey]['nppf']++;
                }
            }
        }

        $planKey=mb_strtoupper(preg_replace('/\s+/u',' ',trim($plan)),'UTF-8');
        $speed=$speedMap[$planKey]??'No clasificada';
        tx360_bucket($tx360['speeds'][$cohort],$speed,$class);
        tx360_bucket($tx360['packages'][$group],$plan,$class);
        if($group==='m1') tx360_bucket($tx360['packages']['prevent'],$plan,$class);
        if($class==='nppf')$tx360['caseCounts'][$group][$plan]=($tx360['caseCounts'][$group][$plan]??0)+1;
        if($class==='prevent')$tx360['caseCounts']['prevent'][$plan]=($tx360['caseCounts']['prevent'][$plan]??0)+1;
    };
    if($hcMode){
        // La pertenencia al equipo proviene ÚNICAMENTE de Motor HC (ya filtrado en INDEX).
        // Canal/paquete se leen del evento real de instalaciones, no de etiquetas HC.
        $certified=[];
        foreach(($tx_stg_por_mes??[]) as $events)foreach($events as $e){
            $acct=tx360_norm_account($e['cuenta']??'');$f=substr((string)($e['fecha']??''),0,10);
            if($acct!=='' && $f!=='')$certified[$acct.'|'.$f]=true;
        }
        if(!$certified)throw new RuntimeException('No hay instalaciones HC certificadas en el alcance seleccionado');
        $q=$conexion->prepare("SELECT cuenta,fecha,distrito,origen_prospecto,plan,$clusterFieldSql FROM instalaciones WHERE fecha BETWEEN ? AND ? AND origen_prospecto <> '-'");
        if(!$q)throw new RuntimeException('Consulta HC de instalaciones no disponible');
        $q->bind_param('ss',$start,$end);$q->execute();$rr=$q->get_result();
        while($e=$rr->fetch_assoc()){
            $k=tx360_norm_account($e['cuenta']).'|'.substr((string)$e['fecha'],0,10);
            if(isset($certified[$k]))$consume($e['cuenta'],$e['fecha'],$e['distrito'],$e['origen_prospecto'],$e['plan'],$e['tx_cluster']??null);
        }
        $q->close();
    } else {
        // Se filtra distrito por PHP. El vendedor usa solo sus folios autorizados.
        $foliosNppf=$sellerMode ? array_values(array_unique(array_filter(array_map('strval',$folio_ids)))) : [];
        if($sellerMode && !$foliosNppf)throw new RuntimeException('Vendedor sin folios autorizados para NPPF');
        $extra=$sellerMode?' AND folio_empleado IN ('.implode(',',array_fill(0,count($foliosNppf),'?')).')':'';
        $q=$conexion->prepare("SELECT cuenta,fecha,distrito,origen_prospecto,plan,$clusterFieldSql FROM instalaciones WHERE fecha BETWEEN ? AND ? AND origen_prospecto <> '-' $extra ORDER BY fecha");
        if(!$q)throw new RuntimeException('Consulta de instalaciones no disponible');
        $params=array_merge([$start,$end],$foliosNppf);
        $q->bind_param(str_repeat('s',count($params)),...$params);$q->execute();$rr=$q->get_result();
        while($e=$rr->fetch_assoc())$consume($e['cuenta'],$e['fecha'],$e['distrito'],$e['origen_prospecto'],$e['plan'],$e['tx_cluster']??null);
        $q->close();
    }
    // Las mitades son disjuntas; mejor = menor NPPF; peor = mayor NPPF.
    // Volumen como desempate: priorizar bases mayores sobre 0/1 instalaciones.
    $clusterRows=array_values(array_filter($clusterGroups,static fn($r)=>(int)$r['ins']>0));
    usort($clusterRows,static function($a,$b){
        $ra=$a['nppf']/$a['ins']; $rb=$b['nppf']/$b['ins'];
        return ($ra<=>$rb) ?: (($b['ins']<=>$a['ins']) ?: (strcmp($a['district'].'|'.$a['name'],$b['district'].'|'.$b['name'])));
    });
    $tx360['clusters']['byCohort']=$clusterCohorts;
    $tx360['clusters']['all']=$clusterRows;
    $tx360['clusters']['total']=count($clusterRows);
    $half=(int)ceil(count($clusterRows)/2);
    $tx360['clusters']['top']=array_slice($clusterRows,0,$half);
    $tx360['clusters']['bottom']=array_reverse(array_slice($clusterRows,$half));
    // Orden ejecutivo: M4–M2 de menor a mayor NPPF; M1 hereda el orden de M4–M2.
    $tx360['groups']['older']['district'] = tx360_sort_asc_rate($tx360['groups']['older']['district'], 'nppf');
    $tx360['groups']['older']['channel']  = tx360_sort_asc_rate($tx360['groups']['older']['channel'], 'nppf');
    $tx360['groups']['m1']['district']    = tx360_reorder_by_keys($tx360['groups']['m1']['district'], array_keys($tx360['groups']['older']['district']), 'nppf');
    $tx360['groups']['m1']['channel']     = tx360_reorder_by_keys($tx360['groups']['m1']['channel'], array_keys($tx360['groups']['older']['channel']), 'nppf');
    // Ranking de paquetes por volumen REAL de instalaciones en cosechas M4-M2.
    // Conserva el mismo catálogo y orden en los tres comparativos.
    // Los paquetes sin NPPF también aparecen (0 casos) para evitar sesgo.
    uasort($tx360['packages']['older'], static function(array $a,array $b): int {
        return (($b['ins'] ?? 0) <=> ($a['ins'] ?? 0));
    });
    $tx360['package_rank'] = array_slice(array_keys($tx360['packages']['older']), 0, 8);
    // NO filtrar paquetes sin casos: el denominador muestra la exposición real.
    $tx360['ok']=true;
} catch(Throwable $ex){$tx360['error']=$ex->getMessage();error_log('INDEX NPPF 360: '.$tx360['error']);}
