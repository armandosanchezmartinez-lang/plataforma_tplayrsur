<?php
/**
 * TotalXpedient / TalIA - Importador HC directo v6.1 - PRODUCCION (15-dic-2026)
 * Base: import_hc v5 (31-oct-2026) + read_hcv5.py, plantilla SEM50-2026.
 * DETALLE = alta incremental; correccion explicita solo del ultimo periodo.
 * VACACIONES + INCAPACIDADES = snapshot acumulado, reemplazo transaccional.
 * STATUS de periodos anteriores no se recalcula: hc_standby gobierna jornadas exactas.
 * Dependencias existentes: SimpleXLSX.php, conexion.php, importaciones_log.
 * Alta inicial SEM50 validada en Hostinger; validar reimportacion antes de confirmar correcciones.
 */
use Shuchkin\SimpleXLSX;

// Importador oficial: escrituras solamente tras vista previa y confirmacion.
const HC6_ENABLE_WRITES = true;

function hc6_text($v) {
    if ($v === null) return null;
    if (is_bool($v)) return $v ? 'True' : 'False';
    if (is_float($v) && is_finite($v) && floor($v) === $v) return sprintf('%.0f', $v);
    $s = trim((string)$v);
    return $s === '' ? null : $s;
}
function hc6_upper($s) {
    if (function_exists('mb_strtoupper')) return mb_strtoupper((string)$s, 'UTF-8');
    return strtoupper(strtr((string)$s, ['á'=>'Á','é'=>'É','í'=>'Í','ó'=>'Ó','ú'=>'Ú','ü'=>'Ü','ñ'=>'Ñ','à'=>'À','è'=>'È','ì'=>'Ì','ò'=>'Ò','ù'=>'Ù','â'=>'Â','ê'=>'Ê','î'=>'Î','ô'=>'Ô','û'=>'Û','ä'=>'Ä','ë'=>'Ë','ï'=>'Ï','ö'=>'Ö','ç'=>'Ç']));
}
function hc6_name($v) {
    $s = hc6_text($v); if ($s === null) return null;
    if (class_exists('Normalizer')) $s = Normalizer::normalize($s, Normalizer::FORM_D) ?: $s;
    $s = preg_replace('/\p{Mn}/u', '', $s);
    $s = strtr(hc6_upper($s), ['Á'=>'A','À'=>'A','Â'=>'A','Ä'=>'A','Ã'=>'A','É'=>'E','È'=>'E','Ê'=>'E','Ë'=>'E','Í'=>'I','Ì'=>'I','Î'=>'I','Ï'=>'I','Ó'=>'O','Ò'=>'O','Ô'=>'O','Ö'=>'O','Õ'=>'O','Ú'=>'U','Ù'=>'U','Û'=>'U','Ü'=>'U','Ñ'=>'N','Ç'=>'C','Ý'=>'Y']);
    return trim(preg_replace('/\s+/u', ' ', $s));
}
function hc6_header($v) { return hc6_upper(trim((string)$v)); }
function hc6_headers(array $rows, array $required, $sheet) {
    if (!isset($rows[0])) throw new RuntimeException("Hoja $sheet sin encabezados.");
    $map = [];
    foreach ($rows[0] as $i=>$v) {
        $k = hc6_header($v);
        // Python encontrar_columna devuelve la PRIMERA coincidencia.
        if ($k !== '' && !array_key_exists($k,$map)) $map[$k]=$i;
    }
    foreach ($required as $k) if (!array_key_exists(hc6_header($k),$map)) throw new RuntimeException("Hoja $sheet: falta encabezado $k.");
    return $map;
}
function hc6_get($row,$map,$key) { return $row[$map[hc6_header($key)]] ?? null; }
function hc6_period($filename) {
    if (!preg_match('/SEM\s*(\d{1,2})[-|\s]*(\d{4})(?!\d)/i',$filename,$m)) throw new RuntimeException('El nombre del archivo debe identificar SEM y año, por ejemplo SEM 50-2026.');
    $week=(int)$m[1]; $year=(int)$m[2];
    if ($year<2020 || $year>2100 || $week<1 || $week>53) throw new RuntimeException('Periodo fuera de rango.');
    $start=(new DateTimeImmutable('2000-01-01',new DateTimeZone('America/Merida')))->setISODate($year,$week,1);
    if ((int)$start->format('o')!==$year || (int)$start->format('W')!==$week) throw new RuntimeException('Semana ISO inexistente.');
    return [$year,$week,$start->format('Y-m-d'),$start->modify('+6 days')->format('Y-m-d')];
}
function hc6_date($raw,$alta,$today,&$warnings,$context) {
    $s=hc6_text($raw);
    $empty=['N/A','NA','NULL','NONE','-','--']; if ($alta) $empty[]='VACANTE';
    if ($s===null || in_array(hc6_upper($s),$empty,true)) return null;
    $f=null;
    // SimpleXLSX puede devolver serial de Excel o fecha formateada. Base 1900
    // (la plantilla SEM50 usa 1900); no aplicar correccion alta a STANDBY.
    if (is_numeric($s)) {
        $n=(float)$s;
        if (is_finite($n) && $n>=1 && $n<2958466) {
            $days=(int)floor($n); $ms=(int)round(($n-$days)*86400000);
            if ($n<60) $days++;
            if ($ms>=86400000) $days++;
            $f=(new DateTimeImmutable('1899-12-30',new DateTimeZone('UTC')))->modify('+'.$days.' days')->format('Y-m-d');
        }
    } else {
        $s2=trim(preg_replace('/\s+/u',' ',preg_replace(['#/{2,}#','#-{2,}#'],['/','-'],$s)));
        $y=$m=$d=null;
        if (preg_match('/^(\d{4})[-\/](\d{1,2})[-\/](\d{1,2})(?:[ T]\d{2}:\d{2}:\d{2}(?:\.\d+)?)?$/D',$s2,$v)) {
            // No admitir separadores mixtos; ISO con hora es salida de SimpleXLSX.
            if (preg_match('/^\d{4}(-|\/)\d{1,2}\1\d{1,2}/',$s2)) { $y=(int)$v[1]; $m=(int)$v[2]; $d=(int)$v[3]; }
        } elseif (preg_match('/^(\d{1,2})([-\/])(\d{1,2})\2(\d{4}|\d{2})$/D',$s2,$v)) {
            $d=(int)$v[1]; $m=(int)$v[3]; $y=(int)$v[4];
            if (strlen($v[4])===2) $y+=($y>=69?1900:2000); // umbral de strptime Python
        }
        if ($y!==null && checkdate($m,$d,$y)) $f=sprintf('%04d-%02d-%02d',$y,$m,$d);
    }
    if ($f===null) { $warnings[]="$context: fecha no interpretable ($s)."; return null; }
    if ($alta && $f>$today) {
        [$y,$m,$d]=array_map('intval',explode('-',$f));
        if ($m<=12 && $d<=12 && checkdate($d,$m,$y)) {
            $inv=sprintf('%04d-%02d-%02d',$y,$d,$m);
            if ($inv<=$today) { $warnings[]="$context: posible inversion dia/mes corregida $f → $inv."; return $inv; }
        }
        $warnings[]="$context: fecha futura conservada $f.";
    }
    return $f;
}
function hc6_parse($xlsx,$filename,$today=null) {
    $today=$today??(new DateTimeImmutable('now',new DateTimeZone('America/Merida')))->format('Y-m-d');
    [$year,$week,$start,$end]=hc6_period($filename);
    $sheetNames=$xlsx->sheetNames(); $detail=[]; $standbySheets=[]; $types=[];
    foreach ($sheetNames as $i=>$name) {
        $n=hc6_header($name);
        if ($n==='DETALLE') $detail[]=[$i,$name];
        if (in_array($n,['VACACIONES','INCAPACIDAD','INCAPACIDADES'],true)) {
            $type=$n==='VACACIONES'?'VACACIONES':'INCAPACIDAD';
            $standbySheets[]=[$i,$name,$type]; $types[$type]=true;
        }
    }
    if (count($detail)!==1 || !isset($types['VACACIONES'],$types['INCAPACIDAD'])) throw new RuntimeException('Se requiere una hoja DETALLE y las dos hojas acumuladas VACACIONES e INCAPACIDAD(ES).');
    $events=[]; $warnings=[]; $issues=[]; $hierarchy=[]; $duplicates=0; $rawCounts=['VACACIONES'=>0,'INCAPACIDAD'=>0];
    foreach ($standbySheets as [$i,$sheet,$type]) {
        $rows=$xlsx->rows($i); $role=$type==='VACACIONES'?'AUTORIZA':'GESTOR CH';
        $map=hc6_headers($rows,['No. EMPLEADO','NOMBRE COMPLETO','PUESTO','FECHA DE INICIO','FECHA FINAL',$role,'SOCIEDAD','CECO','AREA'],$sheet);
        foreach (array_slice($rows,1,null,true) as $line=>$r) {
            $talent=hc6_text(hc6_get($r,$map,'No. EMPLEADO')); $name=hc6_text(hc6_get($r,$map,'NOMBRE COMPLETO')); $job=hc6_text(hc6_get($r,$map,'PUESTO'));
            if ($talent===null && $name===null && $job===null) continue;
            $context=$sheet.' fila '.($line+1);
            if ($talent===null || hc6_upper($talent)==='VACANTE') throw new RuntimeException("$context: empleado obligatorio/invalido.");
            $ini=hc6_date(hc6_get($r,$map,'FECHA DE INICIO'),false,$today,$warnings,$context.' inicio');
            $fin=hc6_date(hc6_get($r,$map,'FECHA FINAL'),false,$today,$warnings,$context.' fin');
            if ($ini===null || $fin===null || $fin<$ini) throw new RuntimeException("$context: fechas obligatorias invalidas o invertidas.");
            $resp=hc6_text(hc6_get($r,$map,$role));
            if ($resp===null) throw new RuntimeException("$context: responsable $role obligatorio.");
            $event=['numero_talento_gs'=>$talent,'nombre_colaborador'=>$name,'puesto'=>$job,'tipo_standby'=>$type,'fecha_inicio'=>$ini,'fecha_fin'=>$fin,'responsable_nombre'=>$resp,'responsable_rol'=>$role,'sociedad'=>hc6_text(hc6_get($r,$map,'SOCIEDAD')),'ceco'=>hc6_text(hc6_get($r,$map,'CECO')),'area'=>hc6_text(hc6_get($r,$map,'AREA')),'archivo_origen'=>$filename,'pestana_origen'=>$sheet,'semana_carga'=>$week,'anio_carga'=>$year];
            $key=json_encode([$talent,$type,$ini],JSON_THROW_ON_ERROR); $rawCounts[$type]++;
            if (isset($events[$key])) $duplicates++;
            $events[$key]=$event; // última fila, igual que Python
        }
    }
    $events=array_values($events);
    usort($events,static function($a,$b){return [$a['tipo_standby'],(string)$a['numero_talento_gs'],$a['fecha_inicio'],$a['fecha_fin']] <=> [$b['tipo_standby'],(string)$b['numero_talento_gs'],$b['fecha_inicio'],$b['fecha_fin']];});
    $dbKeys=[];
    foreach ($events as $e) {
        $key=json_encode([hc6_upper($e['numero_talento_gs']),$e['tipo_standby'],$e['fecha_inicio']],JSON_THROW_ON_ERROR);
        if (isset($dbKeys[$key])) throw new RuntimeException('Identidad STANDBY ambigua: dos eventos difieren solo en mayusculas/minusculas.');
        $dbKeys[$key]=true;
    }
    $byTalent=[]; $byName=[]; $countsSB=['VACACIONES'=>0,'INCAPACIDAD'=>0];
    foreach ($events as $e) {
        $byTalent[$e['numero_talento_gs']][]=$e;
        $nk=hc6_name($e['nombre_colaborador']); if ($nk!==null) $byName[$nk][]=$e;
        $countsSB[$e['tipo_standby']]++;
    }
    $fields=['NUMERO SF'=>'numero_sf','NUMERO BASE DE COMISIONES'=>'numero_base_comisiones','NUMERO TALENTO GS'=>'numero_talento_gs','ID POSICIONES'=>'id_posicion','NOMBRE DEL COLABORADOR'=>'nombre_colaborador','POSICIÓN (PUESTO)'=>'posicion','FECHA DE ALTA'=>'fecha_alta','DISTRITO'=>'distrito','LR'=>'lr','POSICION LR'=>'posicion_lr','NOMBRE LINEA DE REPORTE'=>'nombre_linea_reporte','PUESTO LR'=>'puesto_lr'];
    [$di,$ds]=$detail[0]; $rows=$xlsx->rows($di); $map=hc6_headers($rows,array_keys($fields),$ds);
    $hc=[]; $positions=[]; $statusCounts=['ACTIVO'=>0,'STANDBY'=>0,'VACANTE'=>0]; $districts=[];
    foreach (array_slice($rows,1,null,true) as $line=>$r) {
        $d=[]; $has=false; $context=$ds.' fila '.($line+1);
        foreach ($fields as $header=>$field) {
            $raw=hc6_get($r,$map,$header);
            $val=$field==='fecha_alta'?hc6_date($raw,true,$today,$warnings,$context.' FECHA DE ALTA'):hc6_text($raw);
            $d[$field]=$val; if ($val!==null) $has=true;
        }
        if (!$has) continue;
        $name=hc6_name($d['nombre_colaborador']); $talent=$d['numero_talento_gs'];
        if (strpos($name??'','VACANTE')!==false || strpos(hc6_name($talent)??'','VACANTE')!==false) $status='VACANTE';
        else {
            $status=null;
            // v5 suma coincidencias por talento Y por nombre, no es fallback exclusivo.
            $matches=array_merge($byTalent[$talent??'']??[],$byName[$name??'']??[]);
            foreach ($matches as $e) if ($e['fecha_inicio']<=$end && $e['fecha_fin']>=$start) { $status='STANDBY'; break; }
            if ($status===null && $name!==null) $status='ACTIVO';
        }
        if ($status===null) throw new RuntimeException("$context: no se pudo derivar STATUS.");
        if ($d['id_posicion']===null || $d['distrito']===null || $d['posicion']===null) throw new RuntimeException("$context: plaza/distrito/puesto obligatorio.");
        $pk=hc6_name($d['distrito']).'|'.$d['id_posicion'];
        if (isset($positions[$pk])) throw new RuntimeException("$context: plaza duplicada $pk (fila previa {$positions[$pk]}).");
        $positions[$pk]=$line+1;
        $d['status']=$status; $d['archivo_origen_excel']=$filename; $d['pestana_origen']=$ds; $d['semana']=$week; $d['anio']=$year;
        $hc[]=$d; $statusCounts[$status]++;
        $district=$d['distrito']; if (!isset($districts[$district])) $districts[$district]=['ACTIVO'=>0,'STANDBY'=>0,'VACANTE'=>0];
        $districts[$district][$status]++;
    }
    if (!$hc) throw new RuntimeException('DETALLE no tiene registros.');
    foreach ($hc as $d) {
        $job=hc6_name($d['posicion']);
        if (strpos($job,'COACH')!==0 && !in_array($job,['LIDER VENTAS','VENDEDOR','VENDEDOR NEGOCIOS','VENDEDOR NEGOCIO','PROMOVENDEDOR PUNTO DE VENTA'],true)) continue;
        $pk=hc6_name($d['distrito']).'|'.($d['posicion_lr']??'');
        if (!isset($positions[$pk])) $hierarchy[]=['distrito'=>$d['distrito'],'colaborador'=>$d['nombre_colaborador'],'puesto'=>$d['posicion'],'plaza'=>$d['id_posicion'],'posicion_lr'=>$d['posicion_lr']??'VACIO'];
    }
    ksort($districts);
    return ['year'=>$year,'week'=>$week,'start'=>$start,'end'=>$end,'filename'=>$filename,'hc'=>$hc,'standby'=>$events,'status'=>$statusCounts,'districts'=>$districts,'standby_counts'=>$countsSB,'raw_counts'=>$rawCounts,'duplicates'=>$duplicates,'warnings'=>$warnings,'issues'=>$issues,'hierarchy'=>$hierarchy];
}

// Comparar contenido funcional, no el nombre del archivo ni los IDs de BD.
function hc61_hc_fields() { return ['numero_sf','numero_base_comisiones','numero_talento_gs','id_posicion','nombre_colaborador','posicion','fecha_alta','distrito','lr','posicion_lr','nombre_linea_reporte','puesto_lr','status']; }
function hc61_sb_fields() { return ['numero_talento_gs','nombre_colaborador','puesto','tipo_standby','fecha_inicio','fecha_fin','responsable_nombre','responsable_rol','sociedad','ceco','area']; }
function hc61_index($rows,$kind) {
    $index=[];
    foreach($rows as $r) {
        $parts=$kind==='hc'?[hc6_name($r['distrito']),hc6_text($r['id_posicion'])]:[hc6_text($r['numero_talento_gs']),hc6_text($r['tipo_standby']),hc6_text($r['fecha_inicio'])];
        $key=json_encode($parts,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        if (isset($index[$key])) throw new RuntimeException('Identidad duplicada en datos existentes: '.$key.'. Requiere revision manual.');
        $values=[];
        foreach($kind==='hc'?hc61_hc_fields():hc61_sb_fields() as $f) $values[$f]=hc6_text($r[$f]??null);
        $index[$key]=$values;
    }
    ksort($index,SORT_STRING); return $index;
}
function hc61_diff($old,$new,$kind) {
    $a=hc61_index($old,$kind); $b=hc61_index($new,$kind);
    $out=['added'=>0,'removed'=>0,'changed'=>0,'same'=>0,'details'=>[]];
    foreach(array_unique(array_merge(array_keys($a),array_keys($b))) as $key) {
        $before=$a[$key]??null; $after=$b[$key]??null;
        if ($before===$after) { $out['same']++; continue; }
        $type=$before===null?'added':($after===null?'removed':'changed'); $out[$type]++;
        $r=$after??$before; $changes=[];
        if ($type==='changed') foreach($after as $f=>$v) if($before[$f]!==$v) $changes[]=['campo'=>$f,'antes'=>$before[$f],'despues'=>$v];
        if ($type!=='changed') $changes[]=['campo'=>'registro','antes'=>$before===null?null:json_encode($before,JSON_UNESCAPED_UNICODE),'despues'=>$after===null?null:json_encode($after,JSON_UNESCAPED_UNICODE)];
        $out['details'][]=['type'=>$type,'key'=>$key,'name'=>$r[$kind==='hc'?'nombre_colaborador':'nombre_colaborador'],'changes'=>$changes];
    }
    return $out;
}
function hc61_has_diff($d) { return ($d['added']+$d['removed']+$d['changed'])>0; }
function hc61_mode($period,$last,$lastSB,$hcDiff,$sbDiff,$oldCount) {
    if ($last>$period || $lastSB>$period) throw new RuntimeException('Periodo historico o STANDBY posterior. No se puede reemplazar con un archivo antiguo.');
    if ($oldCount>0 && $last===$period) return hc61_has_diff($hcDiff)||hc61_has_diff($sbDiff)?'correction':'noop';
    if ($last===$period) throw new RuntimeException('Estado de HC inconsistente. Volver a validar.');
    if ($lastSB===$period) throw new RuntimeException('STANDBY ya corresponde a este periodo, pero HC no. Requiere conciliacion manual.');
    return 'new';
}

// Las funciones anteriores pueden probarse desde CLI sin iniciar sesion ni DB.
if (PHP_SAPI==='cli') return;
set_time_limit(0); ini_set('memory_limit','512M');
header('Cache-Control: no-store, private');
session_start();
// Roles autorizados: admin y director_regional (mismos que en STAGING).
if (empty($_SESSION['usuario']) || !in_array($_SESSION['rol']??'', ['admin','director_regional'],true)) {
    http_response_code(403); exit('Acceso restringido al importador de HC.');
}
$root=$_SERVER['DOCUMENT_ROOT'].'/plataforma';
require_once $root.'/includes/SimpleXLSX.php';
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
require $root.'/includes/conexion.php';
if (empty($_SESSION['hc6_csrf'])) $_SESSION['hc6_csrf']=bin2hex(random_bytes(32));
$csrf=$_SESSION['hc6_csrf']; $sessionKey='hc61_pending_productivo';
if (isset($_SESSION[$sessionKey]) && ($_SESSION[$sessionKey]['expires']??0)<time()) unset($_SESSION[$sessionKey]);
$mensaje=''; $tipo=''; $preview=null;
function hc6_escape($v) { return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function hc6_query_one($db,$sql) { return $db->query($sql)->fetch_assoc() ?: []; }
function hc6_db_check($db,$p) {
    // Sin una transaccion real no es seguro limpiar hc_standby.
    $res=$db->query("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('hc','hc_standby','importaciones_log')");
    $engines=[]; while($r=$res->fetch_assoc()) $engines[$r['TABLE_NAME']]=strtoupper($r['ENGINE']??'');
    foreach(['hc','hc_standby','importaciones_log'] as $t) if (($engines[$t]??'')!=='INNODB') throw new RuntimeException("Tabla $t no verificada como InnoDB. No se puede garantizar rollback.");
    $period=$p['year']*100+$p['week'];
    $last=hc6_query_one($db,'SELECT anio, semana FROM hc WHERE anio IS NOT NULL AND semana IS NOT NULL ORDER BY anio DESC, semana DESC LIMIT 1');
    $lastSB=hc6_query_one($db,'SELECT anio_carga, semana_carga FROM hc_standby WHERE anio_carga IS NOT NULL AND semana_carga IS NOT NULL ORDER BY anio_carga DESC, semana_carga DESC LIMIT 1');
    $lastPeriod=$last?(int)$last['anio']*100+(int)$last['semana']:0;
    $lastSBPeriod=$lastSB?(int)$lastSB['anio_carga']*100+(int)$lastSB['semana_carga']:0;
    if ($lastPeriod>$period || $lastSBPeriod>$period) throw new RuntimeException('Periodo historico o STANDBY posterior. No se puede reemplazar con un archivo antiguo.');
    $year=(int)$p['year']; $week=(int)$p['week'];
    $oldHC=$db->query("SELECT * FROM hc WHERE anio=$year AND semana=$week ORDER BY id")->fetch_all(MYSQLI_ASSOC);
    $oldSB=$db->query('SELECT * FROM hc_standby ORDER BY id')->fetch_all(MYSQLI_ASSOC);
    $hcDiff=hc61_diff($oldHC,$p['hc'],'hc'); $sbDiff=hc61_diff($oldSB,$p['standby'],'sb');
    $mode=hc61_mode($period,$lastPeriod,$lastSBPeriod,$hcDiff,$sbDiff,count($oldHC));
    // Si HC coincide pero el periodo STANDBY es anterior, no ocultar desincronizacion.
    if ($mode==='noop' && $lastSBPeriod!==$period && count($oldSB)>0) $mode='correction';
    return ['last'=>$last,'lastSB'=>$lastSB,'standby_old'=>count($oldSB),'hc_old'=>count($oldHC),'mode'=>$mode,'hc_diff'=>$hcDiff,'sb_diff'=>$sbDiff,'state_hash'=>hash('sha256',serialize([$oldHC,$oldSB]))];
}
function hc6_insert_rows($db,$table,$rows,$columns,$types) {
    // table y columns son constantes internas; valores via prepared statements.
    if (!$rows) return 0;
    $stmt=$db->prepare('INSERT INTO '.$table.' ('.implode(',',$columns).') VALUES ('.implode(',',array_fill(0,count($columns),'?')).')');
    $n=0;
    foreach($rows as $d) {
        $vals=[]; foreach($columns as $c) $vals[]=$d[$c];
        $stmt->bind_param($types,...$vals); $stmt->execute();
        if ($stmt->affected_rows!==1) throw new RuntimeException("Insercion inesperada en $table.");
        $n++;
    }
    $stmt->close(); return $n;
}
function hc6_commit($db,$p,$user) {
    if (!HC6_ENABLE_WRITES) throw new RuntimeException('STAGING: escrituras deshabilitadas.');
    $schema=hc6_query_one($db,'SELECT DATABASE() AS db')['db']??'';
    if ($schema==='') throw new RuntimeException('No se detecto base de datos.');
    $lock='tx_hc_import_'.substr(hash('sha256',$schema),0,32); $locked=false; $tx=false;
    try {
        $s=$db->prepare('SELECT GET_LOCK(?, 10)'); $s->bind_param('s',$lock); $s->execute(); $s->bind_result($ok); $s->fetch(); $s->close();
        if ((int)$ok!==1) throw new RuntimeException('Hay otra importacion en curso o no se pudo tomar el bloqueo.');
        $locked=true;
        $db->begin_transaction(); $tx=true;
        $state=hc6_db_check($db,$p); // revalidar despues de vista previa
        if ($state!==$p['db_preview']) throw new RuntimeException('La BD cambio desde la vista previa. Valida el archivo nuevamente.');
        $hcCols=['numero_sf','numero_base_comisiones','numero_talento_gs','id_posicion','nombre_colaborador','posicion','fecha_alta','distrito','lr','posicion_lr','nombre_linea_reporte','puesto_lr','status','archivo_origen_excel','pestana_origen','semana','anio'];
        $sbCols=['numero_talento_gs','nombre_colaborador','puesto','tipo_standby','fecha_inicio','fecha_fin','responsable_nombre','responsable_rol','sociedad','ceco','area','archivo_origen','pestana_origen','semana_carga','anio_carga'];
        $mode=$state['mode'];
        if ($mode==='noop') { $db->commit(); $tx=false; return [0,0,0,0]; }
        $deletedHC=0; $n=0; $sb=0; $deleted=0;
        if ($mode==='new' || hc61_has_diff($state['hc_diff'])) {
            if ($mode==='correction') {
                $d=$db->prepare('DELETE FROM hc WHERE anio=? AND semana=?'); $y=$p['year']; $w=$p['week']; $d->bind_param('ii',$y,$w); $d->execute(); $deletedHC=$d->affected_rows; $d->close();
                if ($deletedHC!==$state['hc_old']) throw new RuntimeException('Conteo HC previo cambio; cancelado.');
            }
            $n=hc6_insert_rows($db,'hc',$p['hc'],$hcCols,str_repeat('s',15).'ii');
        }
        if ($mode==='new' || hc61_has_diff($state['sb_diff']) || ($state['lastSB'] && ((int)$state['lastSB']['anio_carga']*100+(int)$state['lastSB']['semana_carga'])!==$p['year']*100+$p['week'])) {
            $db->query('DELETE FROM hc_standby'); $deleted=$db->affected_rows;
            if ($deleted!==$state['standby_old']) throw new RuntimeException('Conteo STANDBY previo cambio; cancelado.');
            $sb=hc6_insert_rows($db,'hc_standby',$p['standby'],$sbCols,str_repeat('s',13).'ii');
        }
        $log=$db->prepare('INSERT INTO importaciones_log (tipo,archivo,registros_importados,usuario) VALUES (?,?,?,?)');
        $kind='hc'; $file=$p['filename']; $log->bind_param('ssis',$kind,$file,$n,$user); $log->execute(); $log->close();
        $db->commit(); $tx=false;
        return [$n,$sb,$deleted,$deletedHC];
    } catch(Throwable $e) {
        if ($tx) $db->rollback();
        throw $e;
    } finally {
        if ($locked) { try { $s=$db->prepare('SELECT RELEASE_LOCK(?)'); $s->bind_param('s',$lock); $s->execute(); $s->close(); } catch(Throwable $ignored) { error_log('HC v6: no se pudo liberar bloqueo.'); } }
    }
}
if ($_SERVER['REQUEST_METHOD']==='POST') {
    try {
        if (!hash_equals($csrf,(string)($_POST['csrf']??''))) throw new RuntimeException('Sesion o token invalido.');
        $action=$_POST['action']??'';
        if ($action==='preview') {
            unset($_SESSION[$sessionKey]);
            $file=$_FILES['archivo']??null;
            if (!$file || $file['error']!==UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) throw new RuntimeException('No se recibio el archivo correctamente.');
            $name=basename(str_replace('\\','/',$file['name']));
            if (strtolower(pathinfo($name,PATHINFO_EXTENSION))!=='xlsx' || $file['size']>20*1024*1024 || strlen($name)>255) throw new RuntimeException('Selecciona un .xlsx de CH de hasta 20 MB.');
            hc6_period($name);
            // El temporal de PHP se elimina al terminar la peticion; no guardar HC en uploads publicos.
            $book=SimpleXLSX::parse($file['tmp_name']);
            if (!$book) throw new RuntimeException('No se pudo leer Excel: '.SimpleXLSX::parseError());
            $book->setDateTimeFormat('Y-m-d');
            $p=hc6_parse($book,$name); unset($book);
            // Mostrar resultado de transformacion aun si el periodo ya fue importado
            // o el entorno no cumple las precondiciones de escritura.
            $p['db_preview']=null; $p['db_blocker']=null;
            try { $p['db_preview']=hc6_db_check($conexion,$p); }
            catch(Throwable $e) { $p['db_blocker']=$e->getMessage(); }
            if ($p['db_preview'] && count($p['standby'])<$p['db_preview']['standby_old']) $p['issues'][]='El acumulado STANDBY trae menos eventos que la BD. Confirmar que CH realmente retiro eventos.';
            if (!$p['standby']) $p['issues'][]='El snapshot acumulado esta vacio: la sincronizacion eliminaria todos los eventos existentes.';
            if ($p['db_preview'] && $p['db_preview']['last'] && (int)$p['db_preview']['last']['anio']!==$p['year']) $p['issues'][]='Cambio de año: verificar que el acumulado de CH contiene los eventos historicos que deben seguir vigentes.';
            if (HC6_ENABLE_WRITES && !$p['db_blocker'] && $p['db_preview']['mode']!=='noop') {
                $p['token']=bin2hex(random_bytes(32));
                $_SESSION[$sessionKey]=['data'=>$p,'expires'=>time()+900,'user'=>$_SESSION['usuario']];
            }
            $preview=$p;
        } elseif ($action==='commit') {
            if (!HC6_ENABLE_WRITES) throw new RuntimeException('STAGING: escrituras deshabilitadas.');
            $pending=$_SESSION[$sessionKey]??null;
            if (!$pending || $pending['user']!==$_SESSION['usuario'] || $pending['expires']<time() || !hash_equals($pending['data']['token'],(string)($_POST['token']??''))) throw new RuntimeException('Vista previa vencida o invalida. Vuelve a validar el archivo.');
            $p=$pending['data'];
            if (($p['issues'] || $p['warnings'] || $p['hierarchy']) && ($_POST['accept_issues']??'')!=='1') throw new RuntimeException('Debes revisar y aceptar las advertencias antes de importar.');
            if ($p['db_preview']['mode']==='correction' && ($_POST['confirm_correction']??'')!=='1') throw new RuntimeException('Autoriza expresamente la correccion de esta semana.');
            unset($_SESSION[$sessionKey]); // un solo uso; volver a validar si falla
            [$n,$sb,$deleted,$deletedHC]=hc6_commit($conexion,$p,(string)$_SESSION['usuario']);
            $mensaje="Importacion exitosa: SEM{$p['week']}-{$p['year']}. HC: $n insertados; $deletedHC previos reemplazados exclusivamente en esa semana. STANDBY: $sb insertados; $deleted previos reemplazados."; $tipo='exito';
        } elseif ($action==='cancel') { unset($_SESSION[$sessionKey]); $mensaje='Vista previa cancelada. No se modifico la base de datos.'; $tipo='exito'; }
        else throw new RuntimeException('Accion no reconocida.');
    } catch(Throwable $e) { $mensaje='Operacion cancelada: '.$e->getMessage(); $tipo='error'; }
}
?>
<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Importar HC semanal | v6.1</title>
<style>
*{box-sizing:border-box}body{font-family:'Segoe UI',Arial,sans-serif;background:#f0f2f5;color:#1a1a2e;margin:0;padding:28px 12px}.card{max-width:820px;margin:auto;background:white;padding:28px;border-radius:12px;box-shadow:0 4px 20px #0001}h2,h3{margin:0 0 10px}p{line-height:1.5}.sub,small{color:#666}.tag{font-size:12px;color:#92400e;background:#fef3c7;padding:4px 8px;border-radius:4px}.upload{display:block;border:2px dashed #d97706;padding:22px;border-radius:8px;margin:18px 0}.upload input{display:block;margin-top:12px;max-width:100%}button{width:100%;border:0;padding:12px;background:#d97706;color:white;font-weight:600;border-radius:8px;cursor:pointer;margin:8px 0}button:disabled{opacity:.6;cursor:wait}.secondary{background:#64748b}.error,.exito,.warn{padding:12px;border-radius:8px;margin:14px 0;overflow-wrap:anywhere}.error{background:#fee2e2;color:#991b1b}.exito{background:#dcfce7;color:#166534}.warn{background:#fff7ed;color:#9a3412}.metrics{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:10px;margin:15px 0}.metric{background:#f4f5f7;padding:13px;border-radius:8px}.metric b{display:block;font-size:25px;margin:5px 0}table{border-collapse:collapse;width:100%;font-size:14px}th,td{padding:9px;border-bottom:1px solid #ddd;text-align:right}th:first-child,td:first-child{text-align:left}ul{padding-left:20px}li{margin:6px 0}a{color:#b45309}.scroll{overflow-x:auto}.diff td{text-align:left;max-width:260px;overflow-wrap:anywhere;vertical-align:top}#observaciones td,#observaciones th{text-align:left}details{margin:12px 0}summary{cursor:pointer}
</style></head><body><main class="card">
<span class="tag">v6.1 · Productivo</span><h2>Importar HC + Standby semanal</h2><p class="sub">Carga directa del Excel de Capital Humano. Periodos nuevos o correccion autorizada de la ultima semana. Las semanas anteriores se protegen.</p>
<?php if($mensaje!==''): ?><div class="<?=hc6_escape($tipo)?>"><?=hc6_escape($mensaje)?></div><?php endif; ?>
<?php if(!$preview): ?>
<form method="post" enctype="multipart/form-data"><input type="hidden" name="csrf" value="<?=hc6_escape($csrf)?>"><input type="hidden" name="action" value="preview"><label class="upload">Selecciona la plantilla semanal de CH (.xlsx)<input type="file" name="archivo" accept=".xlsx" required></label><button>Validar archivo (sin escribir en BD)</button></form>
<?php else: ?>
<h3>Vista previa: SEM<?=hc6_escape($preview['week'])?>-<?=hc6_escape($preview['year'])?></h3><p><?=hc6_escape($preview['filename'])?><br><small><?=hc6_escape($preview['start'])?> a <?=hc6_escape($preview['end'])?> · Sin escrituras en BD</small></p>
<div class="metrics"><?php foreach(['HC archivo'=>count($preview['hc']),'ACTIVO'=>$preview['status']['ACTIVO'],'STANDBY'=>$preview['status']['STANDBY'],'VACANTE'=>$preview['status']['VACANTE'],'Vacaciones'=>$preview['standby_counts']['VACACIONES'],'Incapacidades'=>$preview['standby_counts']['INCAPACIDAD']] as $label=>$value): ?><div class="metric"><?=hc6_escape($label)?><b><?=hc6_escape($value)?></b></div><?php endforeach; ?></div>
<div class="scroll"><table><thead><tr><th>Distrito</th><th>Activo</th><th>Standby</th><th>Vacante</th><th>Total</th></tr></thead><tbody><?php foreach($preview['districts'] as $district=>$counts): ?><tr><td><?=hc6_escape($district)?></td><td><?=$counts['ACTIVO']?></td><td><?=$counts['STANDBY']?></td><td><?=$counts['VACANTE']?></td><td><?=array_sum($counts)?></td></tr><?php endforeach;?></tbody></table></div>
<p>Duplicados STANDBY depurados: <?=hc6_escape($preview['duplicates'])?>. Snapshot: <?=count($preview['standby'])?> eventos en archivo, <?=hc6_escape($preview['db_preview']['standby_old']??'No verificado')?> previos en BD.</p>
<?php if($preview['hierarchy']): ?><h3>Observaciones para Capital Humano</h3><div class="scroll"><table id="observaciones"><thead><tr><th>Distrito</th><th>Colaborador</th><th>Posición LR inexistente</th></tr></thead><tbody><?php foreach($preview['hierarchy'] as $r):?><tr><td><?=hc6_escape($r['distrito'])?></td><td><?=hc6_escape($r['colaborador'])?></td><td><?=hc6_escape($r['posicion_lr'])?></td></tr><?php endforeach;?></tbody></table></div><button type="button" class="secondary" id="copyObs">Copiar observaciones para CH</button><p><small>No se modifican las referencias automáticamente.</small></p><?php endif; ?>
<?php if($state=$preview['db_preview']): ?>
<h3>Resultado frente a MySQL</h3><p><strong><?=hc6_escape(['new'=>'Semana nueva','noop'=>'Mismo contenido: sin cambios ni escrituras','correction'=>'Última semana: corrección requiere autorización'][$state['mode']])?></strong></p>
<div class="scroll"><table><thead><tr><th>Tabla</th><th>Altas</th><th>Bajas</th><th>Modificados</th><th>Iguales</th></tr></thead><tbody><?php foreach(['HC'=>'hc_diff','STANDBY'=>'sb_diff'] as $label=>$k):?><tr><td><?=$label?></td><?php foreach(['added','removed','changed','same'] as $f):?><td><?=$state[$k][$f]?></td><?php endforeach;?></tr><?php endforeach;?></tbody></table></div>
<?php foreach(['HC'=>'hc_diff','STANDBY'=>'sb_diff'] as $label=>$k): if (!$state[$k]['details'] || ($label==='HC' && $state['mode']==='new')) continue; ?><details><summary>Diferencias <?=$label?> (<?=count($state[$k]['details'])?> registros)</summary><div class="scroll"><table class="diff"><thead><tr><th>Identidad / colaborador</th><th>Movimiento / campo</th><th>Antes</th><th>Después</th></tr></thead><tbody><?php foreach($state[$k]['details'] as $d): foreach($d['changes'] as $c):?><tr><td><?=hc6_escape($d['key'].' / '.$d['name'])?></td><td><?=hc6_escape(['added'=>'Alta','removed'=>'Baja','changed'=>'Cambio'][$d['type']].' / '.$c['campo'])?></td><td><?=hc6_escape($c['antes']??'—')?></td><td><?=hc6_escape($c['despues']??'—')?></td></tr><?php endforeach; endforeach;?></tbody></table></div></details><?php endforeach;?>
<?php if($state['mode']==='correction'):?><p class="warn">Solo se permite corregir SEM<?=hc6_escape($preview['week'])?>-<?=hc6_escape($preview['year'])?>. Si cambia HC, se reemplaza esa semana completa (los IDs de fila pueden cambiar); revisar altas, bajas y cambios antes de confirmar. Si solo cambia STANDBY, HC queda intacto.</p><?php endif;?>
<?php endif;?>
<?php if($preview['issues'] || $preview['warnings']): ?><div class="warn"><strong>Revisar advertencias (<?=count($preview['issues'])+count($preview['warnings'])?>)</strong><ul><?php foreach(array_merge($preview['issues'],$preview['warnings']) as $w):?><li><?=hc6_escape($w)?></li><?php endforeach;?></ul>Las referencias jerarquicas no se corrigen automaticamente.</div><?php endif; ?>
<?php if($preview['db_blocker']): ?><div class="error">Precondicion BD: <?=hc6_escape($preview['db_blocker'])?></div><?php endif; ?>
<?php if(!HC6_ENABLE_WRITES): ?><div class="warn"><strong>Modo de validacion STAGING:</strong> escrituras deshabilitadas. El archivo se analiza sin modificar MySQL.</div><?php endif; ?>
<?php if(HC6_ENABLE_WRITES && !$preview['db_blocker'] && $preview['db_preview']['mode']!=='noop'): ?>
<form method="post"><input type="hidden" name="csrf" value="<?=hc6_escape($csrf)?>"><input type="hidden" name="action" value="commit"><input type="hidden" name="token" value="<?=hc6_escape($preview['token'])?>"><?php if($preview['issues'] || $preview['warnings'] || $preview['hierarchy']):?><label><input type="checkbox" name="accept_issues" value="1" required> Revise las advertencias y autorizo continuar con los datos de CH sin correccion automatica.</label><?php endif;?><?php if($preview['db_preview']['mode']==='correction'):?><p><label><input type="checkbox" name="confirm_correction" value="1" required> Autorizo corregir exclusivamente esta última semana con el archivo de CH.</label></p><?php endif;?><button>Confirmar importación</button></form>
<form method="post"><input type="hidden" name="csrf" value="<?=hc6_escape($csrf)?>"><input type="hidden" name="action" value="cancel"><button class="secondary">Cancelar</button></form>
<p><small>Vista previa de un solo uso, valida durante 15 minutos.</small></p>
<?php else: ?><a href="<?=hc6_escape(basename($_SERVER['SCRIPT_NAME']))?>">Validar otro archivo</a><?php endif; ?>
<?php endif; ?><p><a href="../dashboard.php">Volver al Dashboard</a></p></main><script>document.querySelectorAll('form').forEach(f=>f.addEventListener('submit',()=>{const b=f.querySelector('button');if(b){b.disabled=true;b.textContent='Procesando...';}}));const copyObs=document.getElementById('copyObs');if(copyObs)copyObs.addEventListener('click',async()=>{const txt=Array.from(document.querySelectorAll('#observaciones tr')).map(r=>Array.from(r.cells).map(c=>c.textContent).join('\t')).join('\n');try{await navigator.clipboard.writeText(txt);copyObs.textContent='Observaciones copiadas';}catch(e){const a=document.createElement('textarea');a.value=txt;document.body.appendChild(a);a.select();copyObs.textContent='Copia manualmente el texto seleccionado';}});</script></body></html>
