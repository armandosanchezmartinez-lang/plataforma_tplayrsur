<?php
/** TotalXpedient / TalIA - Suspendidas v0.3.0 · MODELO HÍBRIDO (2026-12-18)
 * PHP 8.1+, mysqli, MariaDB 12.3.4 / InnoDB (modelo híbrido pendiente de prueba), HTTPS, extractor_suspendidas.js same directory (inline module).
 * National cache extraction in browser; differential account details, complete compact portfolio staging.
 * Fail closed until an authorized session user is configured; exact shared database is pinned.
 */
declare(strict_types=1);
const SUSP_USUARIOS_AUTORIZADOS = '65077184, 65077866'; // OBLIGATORIO: usuario exacto de sesión de TotalXpedient, no contraseña.
const SUSP_BASE_AUTORIZADA = 'u873376862_sistema_login'; // Base compartida autorizada; no cambiar automáticamente.
const SUSP_BATCH = 2000;
const SUSP_MAX = 1500000;
const SUSP_FIELDS = ['cuenta','fecha_activacion','fecha_pronostico','semana_pronostico','atraso','saldo_serv','estatus_cta','plaza','distrito','cluster','ciclo','desc_plan','region','tipo'];
const SUSP_DIST = ['CANCUN','COATZA / MINA','MERIDA','TUXTLA','VILLAHERMOSA'];
class SuspInput extends RuntimeException {}
function susp_fail(string $s): never {throw new SuspInput($s);}
function susp_require(bool $ok,string $s): void {if(!$ok)susp_fail($s);}
function susp_json($v): string {return json_encode($v,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_LINE_TERMINATORS|JSON_THROW_ON_ERROR);}
function susp_hash($v): string {return hash('sha256',susp_json($v));}
function susp_int($v,int $min,int $max,string $n): int {susp_require(is_int($v)&&$v>=$min&&$v<=$max,"Valor inválido: $n");return $v;}
function susp_text($v,int $max,string $n): string {susp_require(is_string($v)&&preg_match('/\A.{1,'.$max.'}\z/us',$v)===1&&trim($v)!==''&&!str_contains($v,"\0"),"Texto inválido: $n");return $v;}
function susp_hex($v): string {susp_require(is_string($v)&&preg_match('/^[a-f0-9]{64}$/D',$v)===1,'SHA-256 inválido.');return $v;}
function susp_date(string $v): string {susp_require(preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$v,$m)===1&&checkdate((int)$m[2],(int)$m[3],(int)$m[1]),'Fecha inválida.');return $v;}
function susp_filename($f): array {
 $f=susp_text($f,255,'archivo');
 susp_require(preg_match('/^Indicador Cuentas Suspendidas (\d{2})-(\d{2})-(20\d{2})(?:\s*\(\d+\))*\.xlsb$/iuD',$f,$m)===1,'Nombre inválido: Indicador Cuentas Suspendidas DD-MM-AAAA.xlsb');
 return [$f,susp_date("$m[3]-$m[2]-$m[1]")];
}
function susp_ym($v): int {$v=susp_int($v,200001,210012,'ANOMES');susp_require($v%100>=1&&$v%100<=12,'Mes inválido.');return $v;}
function susp_portfolio($r,string $cut): array {
 susp_require(is_array($r)&&array_is_list($r)&&count($r)===8,'Fila de cartera inválida.');
 [$ym,$day,$region,$district,$cluster,$accounts,$bad,$pct]=$r;
 $ym=susp_ym($ym);$day=susp_int($day,1,31,'día comparable');
 $cutYm=(int)str_replace('-','',substr($cut,0,7));
 susp_require($ym<=$cutYm&&($ym!==$cutYm||$day<=(int)substr($cut,8,2)),'Cartera posterior al corte.');
 $region=susp_text($region,100,'región');$district=susp_text($district,120,'distrito');$cluster=susp_text($cluster,180,'clúster');
 $accounts=susp_int($accounts,0,100000000,'cartera');$bad=susp_int($bad,0,$accounts,'suspendidas');
 susp_require(is_string($pct)&&preg_match('/^(?:0\.\d{12}|1\.0{12})$/D',$pct)===1,'Porcentaje fuente inválido.');
 susp_require(abs((float)$pct-($accounts?$bad/$accounts:0))<1e-8,'Porcentaje fuente no concilia.');
 return [$ym,$day,$region,$district,$cluster,$accounts,$bad,$pct];
}
function susp_detail($r): array {
 susp_require(is_array($r)&&array_is_list($r)&&count($r)===14,'Detalle: se requieren 14 campos.');
 $limits=[0=>64,6=>40,7=>120,8=>120,9=>180,10=>40,11=>255,12=>100,13=>80];
 foreach($limits as $i=>$max)susp_text($r[$i],$max,SUSP_FIELDS[$i]);
 foreach([1,2] as $i){susp_require(is_string($r[$i]),'Fecha no textual.');susp_date($r[$i]);}
 // Numeric fields are canonical strings for byte-identical SHA-256 in PHP and JS.
 susp_require(is_string($r[3])&&preg_match('/^(?:[1-9]|[1-4][0-9]|5[0-3])$/D',$r[3])===1,'Semana inválida.');
 susp_require(is_string($r[4])&&preg_match('/^(?:0|[1-9][0-9]{0,5}|-[1-9][0-9]{0,5})$/D',$r[4])===1,'Atraso inválido.');
 susp_require(is_string($r[5])&&preg_match('/^-?(?:0|[1-9][0-9]{0,13})\.\d{10}$/D',$r[5])===1,'Saldo inválido.');
 susp_require(in_array($r[13],['MENOR A 60 DÍAS','MAYOR A 60 DÍAS'],true),'Segmento TIPO no reconocido.');
 return $r;
}
function susp_business(array $r): string {unset($r[4]);return susp_hash(array_values($r));}
function susp_manifest($r): array {
 susp_require(is_array($r)&&array_is_list($r)&&count($r)===3,'Manifiesto inválido.');
 susp_require(is_string($r[0])&&trim($r[0])===$r[0],'Cuenta con espacios externos.');
 return [susp_text($r[0],64,'cuenta'),susp_int($r[1],-999999,999999,'atraso'),susp_hex($r[2])];
}
function susp_out(array $p,int $http=200): never {http_response_code($http);header('Content-Type: application/json; charset=utf-8');echo susp_json($p);exit;}
function susp_query(mysqli $db,string $sql): mysqli_result|bool {
 // Diagnóstico: registrar únicamente tipo de operación, tabla y línea; nunca valores de cuentas.
 $caller=debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS,1)[0];
 $op='SQL';
 if(preg_match('/^\s*(INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+`?([a-z_0-9]+)/i',$sql,$m))$op=strtoupper($m[1]).' '.$m[2];
 $GLOBALS['susp_diagnostic_step']=$op.' (línea '.(int)($caller['line']??0).')';
 return $db->query($sql);
}
function susp_one(mysqli $db,string $sql): array {return $db->query($sql)->fetch_assoc()?:[];}
function susp_rows(mysqli $db,string $sql): array {return $db->query($sql)->fetch_all(MYSQLI_ASSOC);}
function susp_count(mysqli $db,string $sql): int {return (int)(susp_one($db,$sql)['n']??0);}
function susp_stmt(mysqli $db,string $sql,array $args=[]): mysqli_stmt {
 $s=$db->prepare($sql);if($args)$s->bind_param(str_repeat('s',count($args)),...$args);$s->execute();return $s;
}
function susp_bound_one(mysqli $db,string $sql,array $args=[]): array {$s=susp_stmt($db,$sql,$args);$r=$s->get_result()->fetch_assoc()?:[];$s->close();return $r;}
function susp_run(mysqli $db,string $sql,array $args=[]): void {$s=susp_stmt($db,$sql,$args);$s->close();}
function susp_bulk(mysqli $db,string $table,array $cols,array $rows): void {
 if(!$rows)return;
 $group='('.implode(',',array_fill(0,count($cols),'?')).')';$args=[];
 foreach($rows as $row)foreach($row as $v)$args[]=$v;
 susp_run($db,"INSERT INTO `$table` (`".implode('`,`',$cols).'`) VALUES '.implode(',',array_fill(0,count($rows),$group)),$args);
}
function susp_load(mysqli $db,int $id): array {$r=susp_one($db,"SELECT * FROM suspendidas_cargas WHERE id=$id FOR UPDATE");susp_require((bool)$r,'Carga inexistente.');return $r;}
function susp_latest(mysqli $db): array {return susp_one($db,"SELECT id,fecha_corte,filas_pronostico FROM suspendidas_cargas WHERE estado='OK' ORDER BY fecha_corte DESC,id DESC LIMIT 1");}
function susp_guard_cut(mysqli $db,string $cut): void {$last=susp_latest($db);susp_require(!$last||$cut>$last['fecha_corte'],'Corte igual o anterior al último publicado. Una corrección del mismo día exige revisión administrativa; no se sobrescribe automáticamente.');}
function susp_offsets(mysqli $db,int $id): array {
 $a=['30'=>0,'60'=>0,'MANIFEST'=>0];
 foreach(susp_rows($db,"SELECT flujo,SUM(filas) AS n FROM suspendidas_carga_lotes WHERE carga_id=$id GROUP BY flujo") as $r)$a[$r['flujo']]=(int)$r['n'];return $a;
}
function susp_keyjoin(string $a,string $b): string {return "$a.anomes=$b.anomes AND $a.dia_comparable=$b.dia_comparable AND $a.region=$b.region AND $a.distrito=$b.distrito AND $a.cluster=$b.cluster";}
function susp_pairs(int $id): string {return ' FROM suspendidas_carga_cartera a JOIN suspendidas_carga_cartera b ON b.carga_id=a.carga_id AND b.umbral=60 AND '.susp_keyjoin('a','b')." WHERE a.carga_id=$id AND a.umbral=30";}
function susp_missing_sql(int $id): string {return " FROM suspendidas_carga_manifest m LEFT JOIN suspendidas_registros r ON r.cuenta=m.cuenta LEFT JOIN suspendidas_carga_detalle d ON d.carga_id=m.carga_id AND d.cuenta=m.cuenta WHERE m.carga_id=$id AND (r.cuenta IS NULL OR r.hash_negocio<>m.hash_negocio) AND d.cuenta IS NULL";}
function susp_counts(mysqli $db,array $load): void {
 $id=(int)$load['id'];$off=susp_offsets($db,$id);
 foreach(['30'=>'filas_30','60'=>'filas_60','MANIFEST'=>'filas_pronostico'] as $f=>$k)susp_require($off[$f]===(int)$load[$k],"Flujo $f incompleto.");
 $n30=susp_count($db,"SELECT COUNT(*) n FROM suspendidas_carga_cartera WHERE carga_id=$id AND umbral=30");
 $n60=susp_count($db,"SELECT COUNT(*) n FROM suspendidas_carga_cartera WHERE carga_id=$id AND umbral=60");
 $nm=susp_count($db,"SELECT COUNT(*) n FROM suspendidas_carga_manifest WHERE carga_id=$id");
 susp_require($n30===(int)$load['filas_30']&&$n60===(int)$load['filas_60']&&$nm===(int)$load['filas_pronostico'],'Conteos físicos no coinciden.');
}
function susp_verify_portfolio(mysqli $db,array $load): array {
 $id=(int)$load['id'];$join=susp_pairs($id);$n=susp_count($db,'SELECT COUNT(*) n'.$join);
 susp_require($n===(int)$load['filas_30']&&$n===(int)$load['filas_60'],'Llaves 30/60 no coinciden.');
 susp_require(susp_count($db,'SELECT COUNT(*) n'.$join.' AND (a.cuentas<>b.cuentas OR b.suspendidas>a.suspendidas)')===0,'Cartera 30/60 inconsistente.');
 $ym=(int)str_replace('-','',substr($load['fecha_corte'],0,7));$day=(int)substr($load['fecha_corte'],8,2);
 $where=" AND a.anomes=$ym AND a.dia_comparable=$day";
 $daily=susp_rows($db,"SELECT a.region,a.distrito,SUM(a.cuentas) cartera,SUM(a.suspendidas) susp30,SUM(b.suspendidas) susp60".$join.$where.' GROUP BY a.region,a.distrito');
 $sur=['cartera'=>0,'susp30'=>0,'susp60'=>0];$nat=$sur;$districts=[];$regions=[];
 foreach($daily as $r){$regions[$r['region']]=true;foreach($nat as $k=>$v)$nat[$k]+=(int)$r[$k];if($r['region']==='SUR'){$districts[$r['distrito']]=array_intersect_key($r,$sur);foreach($sur as $k=>$v)$sur[$k]+=(int)$r[$k];}}
 susp_require(!array_diff(SUSP_DIST,array_keys($districts))&&count($regions)>=12&&$sur['cartera']>0,'Cobertura nacional/SUR del día del corte incompleta.');
 $invalid=susp_count($db,"SELECT COUNT(*) n FROM suspendidas_carga_cartera WHERE carga_id=$id AND umbral=30 AND dia_comparable>DAY(LAST_DAY(STR_TO_DATE(CONCAT(anomes,'01'),'%Y%m%d')))");
 return ['sur'=>$sur,'nacional'=>$nat,'distritos'=>$districts,'dias_sin_fecha'=>$invalid];
}
function susp_after_expr(int $i): string {return "JSON_UNQUOTE(JSON_EXTRACT(d.datos_json,'$[$i]'))";}
function susp_next_expr(int $i): string {return $i===4?'m.atraso':($i===0?'m.cuenta':'COALESCE('.susp_after_expr($i).',r.`'.SUSP_FIELDS[$i].'`)');}
function susp_obj(string $mode): string {
 $pieces=[];foreach(SUSP_FIELDS as $i=>$c){$expr=$mode==='next'?susp_next_expr($i):'r.`'.$c.'`';$pieces[]="'$c',$expr";}
 $pieces[]="'presente',".($mode==='next'?'1':'r.presente_en_ultimo_corte');return 'JSON_OBJECT('.implode(',',$pieces).')';
}
function susp_movement_parts(string $cut): array {
 $unusual="(m.atraso<>r.atraso+DATEDIFF('$cut',prev.fecha_corte))";
 $changed="(r.hash_negocio<>m.hash_negocio OR $unusual)";
 $parts=["IF(r.presente_en_ultimo_corte=0,JSON_ARRAY('presente'),JSON_ARRAY())"];
 foreach(SUSP_FIELDS as $i=>$c){if($i===0)continue;$expr=susp_next_expr($i);$before='r.`'.$c.'`';
  $compare=$i===4?$unusual:($i===5?"NOT($before <=> CAST($expr AS DECIMAL(24,10)))":($i===3?"NOT($before <=> CAST($expr AS UNSIGNED))":"NOT(BINARY CAST($before AS CHAR) <=> BINARY CAST($expr AS CHAR))"));
  $parts[]="IF($compare,JSON_ARRAY('$c'),JSON_ARRAY())";}
 return [$unusual,$changed,'JSON_MERGE_PRESERVE('.implode(',',$parts).')'];
}
function susp_stats(mysqli $db,array $load): array {
 $id=(int)$load['id'];$cut=susp_date($load['fecha_corte']);[$unusual,$changed]=susp_movement_parts($cut);
 $r=susp_one($db,"SELECT COALESCE(SUM(r.cuenta IS NULL),0) altas,COALESCE(SUM(r.cuenta IS NOT NULL AND r.presente_en_ultimo_corte=0),0) reapariciones,COALESCE(SUM(r.presente_en_ultimo_corte=1 AND $changed),0) cambios,COALESCE(SUM(r.presente_en_ultimo_corte=1 AND NOT $changed AND m.atraso<>r.atraso),0) avance_natural FROM suspendidas_carga_manifest m LEFT JOIN suspendidas_registros r ON r.cuenta=m.cuenta LEFT JOIN suspendidas_cargas prev ON prev.id=r.ultima_carga_id WHERE m.carga_id=$id");
 $r['salidas']=susp_count($db,"SELECT COUNT(*) n FROM suspendidas_registros r LEFT JOIN suspendidas_carga_manifest m ON m.carga_id=$id AND m.cuenta=r.cuenta WHERE r.presente_en_ultimo_corte=1 AND m.cuenta IS NULL");
 return array_map('intval',$r);
}
function susp_preview(mysqli $db,array $load): array {
 $id=(int)$load['id'];susp_counts($db,$load);$portfolio=susp_verify_portfolio($db,$load);
 susp_require(susp_count($db,'SELECT COUNT(*) n'.susp_missing_sql($id))===0,'Faltan detalles diferenciales.');
 $seg=susp_rows($db,"SELECT COALESCE(".susp_after_expr(12).",r.region) region,COALESCE(".susp_after_expr(8).",r.distrito) distrito,COALESCE(".susp_after_expr(13).",r.tipo) tipo,COUNT(*) n FROM suspendidas_carga_manifest m LEFT JOIN suspendidas_registros r ON r.cuenta=m.cuenta LEFT JOIN suspendidas_carga_detalle d ON d.carga_id=m.carga_id AND d.cuenta=m.cuenta WHERE m.carga_id=$id GROUP BY 1,2,3");
 $sur=[];$total=0;$byDist=[];foreach($seg as $x){$n=(int)$x['n'];$total+=$n;if($x['region']==='SUR'){$sur[$x['tipo']]=($sur[$x['tipo']]??0)+$n;$byDist[$x['distrito']][$x['tipo']]=$n;}}
 susp_require($total===(int)$load['filas_pronostico']&&!array_diff(SUSP_DIST,array_keys($byDist)),'Pronóstico nacional/SUR incompleto.');
 $portfolio['pronostico_sur']=$sur;$portfolio['pronostico_distritos']=$byDist;$portfolio['pronostico_nacional']=$total;$portfolio['stats']=susp_stats($db,$load);
 $last=susp_latest($db);$portfolio['anterior']=$last?:null;
 $st=$portfolio['stats'];$prev=$last?(int)$last['filas_pronostico']:0;
 $present=susp_count($db,'SELECT COUNT(*) n FROM suspendidas_registros WHERE presente_en_ultimo_corte=1');
 susp_require($prev===$present&&$present===susp_count($db,'SELECT COUNT(*) n FROM suspendidas_registros'),'El inventario anterior no concilia o contiene cuentas históricas.');
 susp_require($prev+$st['altas']+$st['reapariciones']-$st['salidas']===$total,'La ecuación de entradas y salidas no concilia.');
 return $portfolio;
}
function susp_publish_portfolio(mysqli $db,int $id): void {
 $key=susp_keyjoin('a','b');$kd=susp_keyjoin('a','p');
 $hash="(CONVERT(SHA2(CONCAT_WS('|',a.cuentas,a.suspendidas,b.suspendidas,a.porcentaje_fuente,b.porcentaje_fuente),256) USING ascii) COLLATE ascii_bin)";
 $date="CASE WHEN a.dia_comparable<=DAY(LAST_DAY(STR_TO_DATE(CONCAT(a.anomes,'01'),'%Y%m%d'))) THEN STR_TO_DATE(CONCAT(a.anomes,LPAD(a.dia_comparable,2,'0')),'%Y%m%d') ELSE NULL END";
 $join=" FROM suspendidas_carga_cartera a JOIN suspendidas_carga_cartera b ON b.carga_id=a.carga_id AND b.umbral=60 AND $key";
 $filter="a.carga_id=$id AND a.umbral=30";
 susp_query($db,"UPDATE suspendidas_cartera_diaria p JOIN suspendidas_carga_cartera a ON $kd AND a.carga_id=$id AND a.umbral=30 JOIN suspendidas_carga_cartera b ON b.carga_id=a.carga_id AND b.umbral=60 AND $key SET p.fecha_calendario=$date,p.cuentas=a.cuentas,p.suspendidas_30=a.suspendidas,p.suspendidas_60=b.suspendidas,p.porcentaje_30_fuente=a.porcentaje_fuente,p.porcentaje_60_fuente=b.porcentaje_fuente,p.carga_id=$id,p.hash_negocio=$hash WHERE p.hash_negocio<>$hash");
 susp_query($db,"INSERT INTO suspendidas_cartera_diaria(anomes,dia_comparable,fecha_calendario,region,distrito,cluster,cuentas,suspendidas_30,suspendidas_60,porcentaje_30_fuente,porcentaje_60_fuente,carga_id,hash_negocio) SELECT a.anomes,a.dia_comparable,$date,a.region,a.distrito,a.cluster,a.cuentas,a.suspendidas,b.suspendidas,a.porcentaje_fuente,b.porcentaje_fuente,$id,$hash".$join." LEFT JOIN suspendidas_cartera_diaria p ON $kd WHERE $filter AND p.anomes IS NULL");
 // Deliberately never delete missing portfolio keys: monthly comparable-day windows shrink.
}
function susp_publish_summary(mysqli $db,array $load): void {
 $id=(int)$load['id'];$last=susp_latest($db);$base=$last?'ENTRADA':'BASE';
 $reg=susp_next_expr(12);$dist=susp_next_expr(8);$tipo=susp_next_expr(13);
 $join=" FROM suspendidas_carga_manifest m LEFT JOIN suspendidas_registros r ON r.cuenta=m.cuenta LEFT JOIN suspendidas_carga_detalle d ON d.carga_id=m.carga_id AND d.cuenta=m.cuenta WHERE m.carga_id=$id";
 $cols='carga_id,evento,region_anterior,distrito_anterior,tipo_anterior,region_actual,distrito_actual,tipo_actual,cuentas';
 susp_query($db,"INSERT INTO suspendidas_resumen_movimientos($cols) SELECT $id,'$base','','','',$reg,$dist,$tipo,COUNT(*)".$join." AND r.cuenta IS NULL GROUP BY 6,7,8");
 susp_query($db,"INSERT INTO suspendidas_resumen_movimientos($cols) SELECT $id,'SALIDA',r.region,r.distrito,r.tipo,'','','',COUNT(*) FROM suspendidas_registros r LEFT JOIN suspendidas_carga_manifest m ON m.carga_id=$id AND m.cuenta=r.cuenta WHERE m.cuenta IS NULL GROUP BY r.region,r.distrito,r.tipo");
 susp_query($db,"INSERT INTO suspendidas_resumen_movimientos($cols) SELECT $id,'CONTINUA',r.region,r.distrito,r.tipo,$reg,$dist,$tipo,COUNT(*)".$join." AND r.cuenta IS NOT NULL GROUP BY 3,4,5,6,7,8");
 $prev=$last?(int)$last['filas_pronostico']:0;
 $old=susp_count($db,"SELECT COALESCE(SUM(cuentas),0) n FROM suspendidas_resumen_movimientos WHERE carga_id=$id AND evento IN ('SALIDA','CONTINUA')");
 $new=susp_count($db,"SELECT COALESCE(SUM(cuentas),0) n FROM suspendidas_resumen_movimientos WHERE carga_id=$id AND evento IN ('BASE','ENTRADA','CONTINUA')");
 susp_require($old===$prev&&$new===(int)$load['filas_pronostico'],'Conciliación de movimientos consolidados fallida.');
}
function susp_publish_accounts(mysqli $db,array $load): void {
 $id=(int)$load['id'];
 $cols=[];$vals=[];$sets=[];foreach(SUSP_FIELDS as $i=>$c){$cols[]='`'.$c.'`';$vals[]=$i===0?'m.cuenta':($i===4?'m.atraso':susp_after_expr($i));if(!in_array($i,[0,4],true))$sets[]="r.`$c`=".susp_after_expr($i);}
 susp_query($db,'UPDATE suspendidas_registros r JOIN suspendidas_carga_manifest m ON m.cuenta=r.cuenta AND m.carga_id='.$id.' JOIN suspendidas_carga_detalle d ON d.carga_id=m.carga_id AND d.cuenta=m.cuenta SET '.implode(',',$sets).',r.hash_negocio=m.hash_negocio WHERE r.hash_negocio<>m.hash_negocio');
 susp_query($db,'INSERT INTO suspendidas_registros('.implode(',',$cols).',hash_negocio,presente_en_ultimo_corte,primer_carga_id,ultima_carga_id,baja_carga_id) SELECT '.implode(',',$vals).",m.hash_negocio,1,$id,$id,NULL FROM suspendidas_carga_manifest m JOIN suspendidas_carga_detalle d ON d.carga_id=m.carga_id AND d.cuenta=m.cuenta LEFT JOIN suspendidas_registros r ON r.cuenta=m.cuenta WHERE m.carga_id=$id AND r.cuenta IS NULL");
 susp_query($db,"UPDATE suspendidas_registros r JOIN suspendidas_carga_manifest m ON m.carga_id=$id AND m.cuenta=r.cuenta SET r.atraso=m.atraso,r.presente_en_ultimo_corte=1,r.ultima_carga_id=$id,r.baja_carga_id=NULL");
 susp_query($db,"DELETE r FROM suspendidas_registros r LEFT JOIN suspendidas_carga_manifest m ON m.carga_id=$id AND m.cuenta=r.cuenta WHERE m.cuenta IS NULL");
 susp_require(susp_count($db,'SELECT COUNT(*) n FROM suspendidas_registros')===(int)$load['filas_pronostico'],'Conciliación final de cuentas fallida.');
 susp_query($db,"INSERT INTO suspendidas_resumen_cortes(carga_id,region,distrito,tipo,cuentas,saldo_serv) SELECT $id,region,distrito,tipo,COUNT(*),SUM(saldo_serv) FROM suspendidas_registros GROUP BY region,distrito,tipo");
 susp_require(susp_count($db,"SELECT COALESCE(SUM(cuentas),0) n FROM suspendidas_resumen_cortes WHERE carga_id=$id")===(int)$load['filas_pronostico'],'Resumen del corte no concilia.');
}

// CLI can include validation functions for tests; no web endpoint is exposed in CLI.
if(PHP_SAPI==='cli')return;
set_time_limit(0);ini_set('memory_limit','256M');
header('Cache-Control: no-store, max-age=0');header('X-Content-Type-Options: nosniff');header('Referrer-Policy: no-referrer');
session_start();
$user=(string)($_SESSION['usuario']??$_SESSION['username']??$_SESSION['nombre_usuario']??$_SESSION['user']??'');
$allowed=array_values(array_filter(array_map('trim',explode(',',getenv('SUSPENDIDAS_IMPORT_USUARIOS')?:SUSP_USUARIOS_AUTORIZADOS))));
$base=SUSP_BASE_AUTORIZADA;
if($user===''||!in_array($user,$allowed,true)){session_write_close();http_response_code(403);header('Content-Type: text/plain; charset=utf-8');exit('Suspendidas · acceso restringido: acceso no autorizado. Configura el usuario de sesión permitido.');}

if(empty($_SESSION['csrf_suspendidas_v021']))$_SESSION['csrf_suspendidas_v021']=bin2hex(random_bytes(32));$csrf=$_SESSION['csrf_suspendidas_v021'];session_write_close();
if($_SERVER['REQUEST_METHOD']==='POST'){
 $db=null;$lock=false;$tx=false;$response=[];$http=200;$action='';$GLOBALS['susp_diagnostic_step']='Inicio';
 try {
  susp_require(hash_equals($csrf,(string)($_SERVER['HTTP_X_CSRF_TOKEN']??'')),'Sesión expirada: recarga la página.');
  $body=file_get_contents('php://input',false,null,0,8*1024*1024+1);susp_require(is_string($body)&&strlen($body)<=8*1024*1024&&$body!=='','Petición vacía o demasiado grande.');
  try{$p=json_decode($body,true,64,JSON_THROW_ON_ERROR);}catch(JsonException){susp_fail('JSON inválido.');}susp_require(is_array($p),'Petición inválida.');
  $action=(string)($_GET['action']??'');
  mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
  require $_SERVER['DOCUMENT_ROOT'].'/plataforma/includes/conexion.php';
  $db=$conexion;$db->set_charset('utf8mb4');
  $db->query("SET SESSION collation_connection = 'utf8mb4_bin'");
  susp_require((susp_one($db,'SELECT DATABASE() db')['db']??'')===$base,'La conexión habitual no apunta a la base autorizada. Operación bloqueada.');
  $db->query("SET SESSION sql_mode='STRICT_ALL_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
  // All mutations serialized per database, including init, batches, preview, discard and publish.
  $lockName='susp021_'.substr(hash('sha256',$base),0,40);$r=susp_bound_one($db,'SELECT GET_LOCK(?,10) AS l',[$lockName]);susp_require((int)($r['l']??0)===1,'Otra operación de Suspendidas está en curso. Reintenta.');$lock=true;
  $db->begin_transaction();$tx=true;
   $db->query('SELECT carga_id FROM suspendidas_resumen_cortes LIMIT 0');
   $db->query('SELECT carga_id FROM suspendidas_resumen_movimientos LIMIT 0');
  if($action==='active'){
   $active=susp_one($db,"SELECT id,archivo_origen,fecha_corte,usuario FROM suspendidas_cargas WHERE estado='PROCESANDO' ORDER BY id DESC LIMIT 1");$response=['active'=>$active?:null,'last'=>susp_latest($db)?:null];
  }elseif($action==='init'){
   [$file,$cut]=susp_filename($p['archivo']??null);$hash=susp_hex($p['hash']??null);
   $n30=susp_int($p['n30']??null,1,SUSP_MAX,'filas 30');$n60=susp_int($p['n60']??null,1,SUSP_MAX,'filas 60');$np=susp_int($p['np']??null,1,SUSP_MAX,'filas pronóstico');susp_require($n30===$n60,'Conteos 30 y 60 distintos.');
   $old=susp_bound_one($db,'SELECT * FROM suspendidas_cargas WHERE hash_archivo=? FOR UPDATE',[$hash]);
   if($old){susp_require($old['fecha_corte']===$cut&&(int)$old['filas_30']===$n30&&(int)$old['filas_60']===$n60&&(int)$old['filas_pronostico']===$np,'Archivo repetido con metadatos distintos.');}
   if($old&&$old['estado']==='OK'){$response=['repetido'=>true,'id'=>(int)$old['id'],'cut'=>$cut];}
   else{
    susp_guard_cut($db,$cut);$active=susp_one($db,"SELECT id,archivo_origen FROM suspendidas_cargas WHERE estado='PROCESANDO' LIMIT 1 FOR UPDATE");susp_require(!$active||($old&&(int)$active['id']===(int)$old['id']),'Existe otra carga incompleta. Reanúdala con el archivo original o descártala explícitamente.');
    if($old){$id=(int)$old['id'];susp_require($old['usuario']===$user,'Carga iniciada por otro usuario autorizado. Solicita su intervención.');susp_run($db,"UPDATE suspendidas_cargas SET estado='PROCESANDO',mensaje='Reanudando' WHERE id=?",[$id]);}
    else{susp_run($db,"INSERT INTO suspendidas_cargas(fecha_corte,archivo_origen,hash_archivo,usuario,filas_30,filas_60,filas_pronostico,estado,mensaje) VALUES (?,?,?,?,?,?,?,'PROCESANDO','Preparando staging')",[$cut,$file,$hash,$user,$n30,$n60,$np]);$id=(int)$db->insert_id;}
    $response=['id'=>$id,'cut'=>$cut,'offsets'=>susp_offsets($db,$id),'repetido'=>false];
   }
  }else{
   $id=susp_int($p['id']??null,1,PHP_INT_MAX,'carga');$load=susp_load($db,$id);susp_require($load['usuario']===$user,'Carga iniciada por otro usuario.');
   if($action==='cleanup'){
    susp_require($load['estado']==='OK','Solo se limpian temporales de una carga publicada.');$removed=0;
    foreach(['suspendidas_carga_detalle','suspendidas_carga_manifest','suspendidas_carga_cartera','suspendidas_carga_lotes'] as $t){$db->query("DELETE FROM $t WHERE carga_id=$id LIMIT 10000");$n=$db->affected_rows;$removed+=$n;if($n>0)break;}
    $response=['eliminados'=>$removed,'terminado'=>$removed===0];
   }elseif($action==='discard'){
    susp_require($load['estado']==='PROCESANDO'&&($p['confirmar']??false)===true,'No es posible descartar una carga publicada.');
    foreach(['suspendidas_carga_detalle','suspendidas_carga_manifest','suspendidas_carga_cartera','suspendidas_carga_lotes'] as $t)$db->query("DELETE FROM $t WHERE carga_id=$id");
    $db->query("UPDATE suspendidas_cargas SET estado='ERROR',mensaje='Descartada expresamente; estado vigente intacto' WHERE id=$id");$response=['descartado'=>true];
   }else{
    susp_require($load['estado']==='PROCESANDO','Carga no está en proceso.');susp_guard_cut($db,$load['fecha_corte']);
    if($action==='batch'){
     $flow=$p['flujo']??'';susp_require(in_array($flow,['30','60','MANIFEST'],true),'Flujo no válido.');
     $offset=susp_int($p['offset']??null,0,SUSP_MAX,'offset');$rows=$p['rows']??null;susp_require(is_array($rows)&&array_is_list($rows)&&count($rows)>0&&count($rows)<=SUSP_BATCH,'Lote inválido.');$n=count($rows);$hash=susp_hash($rows);
     $prior=susp_bound_one($db,'SELECT filas,hash_lote FROM suspendidas_carga_lotes WHERE carga_id=? AND flujo=? AND offset_lote=?',[$id,$flow,$offset]);
     if($prior){susp_require((int)$prior['filas']===$n&&hash_equals($prior['hash_lote'],$hash),'Reintento de lote con contenido distinto.');$response=['next'=>$offset+$n,'repetido'=>true];}
     else{
      $offs=susp_offsets($db,$id);$total=(int)$load[match($flow){'30'=>'filas_30','60'=>'filas_60','MANIFEST'=>'filas_pronostico'}];susp_require($offset===$offs[$flow]&&$offset+$n<=$total,'Lote fuera de orden o excede total.');
      $data=[];foreach($rows as $r)$data[]=$flow==='MANIFEST'?array_merge([$id],susp_manifest($r)):array_merge([$id,(int)$flow],susp_portfolio($r,$load['fecha_corte']));
      if($flow==='MANIFEST')susp_bulk($db,'suspendidas_carga_manifest',['carga_id','cuenta','atraso','hash_negocio'],$data);
      else susp_bulk($db,'suspendidas_carga_cartera',['carga_id','umbral','anomes','dia_comparable','region','distrito','cluster','cuentas','suspendidas','porcentaje_fuente'],$data);
      susp_run($db,'INSERT INTO suspendidas_carga_lotes(carga_id,flujo,offset_lote,filas,hash_lote) VALUES (?,?,?,?,?)',[$id,$flow,$offset,$n,$hash]);$response=['next'=>$offset+$n,'repetido'=>false];
     }
    }elseif($action==='need_details'){
     $offs=susp_offsets($db,$id);susp_require($offs['MANIFEST']===(int)$load['filas_pronostico'],'Manifiesto incompleto.');
     $after=$p['after']??'';susp_require(is_string($after)&&strlen($after)<=256,'Cursor inválido.');
     $s=susp_stmt($db,'SELECT m.cuenta'.susp_missing_sql($id).' AND m.cuenta>? ORDER BY m.cuenta LIMIT '.SUSP_BATCH,[$after]);$result=$s->get_result();$accounts=[];while($r=$result->fetch_assoc())$accounts[]=$r['cuenta'];$s->close();$response=['cuentas'=>$accounts];
    }elseif($action==='detail_batch'){
     $offs=susp_offsets($db,$id);susp_require($offs['MANIFEST']===(int)$load['filas_pronostico'],'Manifiesto incompleto.');
     $rows=$p['rows']??null;susp_require(is_array($rows)&&array_is_list($rows)&&count($rows)>0&&count($rows)<=SUSP_BATCH,'Lote de detalles inválido.');$validated=[];$accounts=[];
     foreach($rows as $r){$r=susp_detail($r);$k='k:'.$r[0];susp_require(!isset($validated[$k]),'Detalle duplicado.');$validated[$k]=$r;$accounts[]=$r[0];}
     $q=implode(',',array_fill(0,count($accounts),'?'));
     $s=susp_stmt($db,"SELECT m.cuenta,m.atraso,m.hash_negocio,r.cuenta existe,r.hash_negocio hash_actual,d.datos_json FROM suspendidas_carga_manifest m LEFT JOIN suspendidas_registros r ON r.cuenta=m.cuenta LEFT JOIN suspendidas_carga_detalle d ON d.carga_id=m.carga_id AND d.cuenta=m.cuenta WHERE m.carga_id=$id AND m.cuenta IN ($q)",$accounts);
     $res=$s->get_result();$data=[];$count=0;while($m=$res->fetch_assoc()){$count++;$r=$validated['k:'.$m['cuenta']];susp_require((int)$r[4]===(int)$m['atraso']&&hash_equals($m['hash_negocio'],susp_business($r)),'Detalle no coincide con manifiesto.');if($m['datos_json']!==null){susp_require(json_decode($m['datos_json'],true,64,JSON_THROW_ON_ERROR)===$r,'Reintento de detalle distinto.');continue;}susp_require($m['existe']===null||$m['hash_actual']!==$m['hash_negocio'],'Detalle no solicitado.');$data[]=[$id,$m['cuenta'],susp_json($r)];}$s->close();
     susp_require($count===count($rows),'Detalle sin manifiesto.');susp_bulk($db,'suspendidas_carga_detalle',['carga_id','cuenta','datos_json'],$data);$response=['recibidos'=>count($rows),'nuevos'=>count($data)];
    }elseif($action==='preview'){$response=['preview'=>susp_preview($db,$load)];}
    elseif($action==='publish'){
     susp_require(($p['confirmar']??false)===true,'Confirma la conciliación antes de publicar.');$GLOBALS['susp_diagnostic_step']='Conciliación previa a publicación';$preview=susp_preview($db,$load);$stats=$preview['stats'];
     $GLOBALS['susp_diagnostic_step']='Publicación cartera';susp_publish_portfolio($db,$id);susp_publish_summary($db,$load);$GLOBALS['susp_diagnostic_step']='Publicación cuentas';susp_publish_accounts($db,$load);
     $GLOBALS['susp_diagnostic_step']='Actualizar estado de carga';
     $msg='Corte nacional publicado. Pronóstico vigente sincronizado; histórico comparable y consolidados preservados. Salida no acredita pago.';
     susp_run($db,"UPDATE suspendidas_cargas SET estado='OK',altas=?,salidas=?,reapariciones=?,cambios=?,avance_natural=?,publicado_en=NOW(),mensaje=? WHERE id=?",[$stats['altas'],$stats['salidas'],$stats['reapariciones'],$stats['cambios'],$stats['avance_natural'],$msg,$id]);
     $response=['publicado'=>true,'preview'=>$preview,'mensaje'=>$msg];
    }else susp_fail('Acción desconocida.');
   }
  }
  $GLOBALS['susp_diagnostic_step']='COMMIT';$db->commit();$tx=false;$response=['ok'=>true]+$response;
 }catch(Throwable $e){if($tx&&$db)try{$db->rollback();}catch(Throwable){}$http=$e instanceof SuspInput?400:500;$message=$e instanceof SuspInput?$e->getMessage():'Error de base de datos o servidor. Revisa el registro PHP y reanuda el mismo archivo; el corte no se modifica si la transacción falló.';if(!($e instanceof SuspInput)){
  $step=$GLOBALS['susp_diagnostic_step']??'Desconocida';
  $state=$e instanceof mysqli_sql_exception?$e->getSqlState():'N/A';
  $diag='Acción: '.(in_array($action,['publish','preview','init','active','need_details','detail_batch','batch','cleanup','discard'],true)?$action:'otra').' | Etapa: '.$step.' | '.get_class($e).' | Código: '.$e->getCode().' | SQLSTATE: '.$state.' | Línea PHP: '.$e->getLine();
  error_log('Suspendidas · '.$diag);
  $message.="\nDiagnóstico: ".$diag;
 }$response=['ok'=>false,'mensaje'=>$message];}
 finally{if($lock&&$db)try{susp_bound_one($db,'SELECT RELEASE_LOCK(?)',[$lockName]);}catch(Throwable){}}
 susp_out($response,$http);
}
?>
<!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>TotalXpedient · Suspendidas · acceso restringido</title>
<style>
:root{--green:#197a43;--dark:#183e31;--muted:#5d6a63;--line:#dce7df;--bg:#f3f7f4}*{box-sizing:border-box}body{margin:0;padding:26px;background:var(--bg);color:var(--dark);font:15px/1.5 'Segoe UI',Arial,sans-serif}main{max-width:980px;margin:auto;background:white;border:1px solid var(--line);border-radius:18px;padding:28px;box-shadow:0 8px 26px #123d2415}h1{margin:5px 0 4px;font-size:28px;letter-spacing:-.6px}h2{font-size:18px;margin:18px 0 8px}.eyebrow{font-size:12px;font-weight:750;letter-spacing:.08em;color:var(--green)}.muted{color:var(--muted);font-size:13px}.warn{padding:11px 14px;border:1px solid #eddbac;background:#fffaf0;color:#79511a;border-radius:9px;margin:15px 0}.drop{display:block;border:2px dashed #68a883;background:#f4fcf7;text-align:center;padding:24px;border-radius:13px;cursor:pointer;margin:18px 0}.drop strong,.drop small{display:block}.drop input{max-width:100%;margin:12px auto 0}.tiles{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;margin:14px 0}.tile{border:1px solid var(--line);padding:12px;border-radius:10px;overflow-wrap:anywhere}.tile b{font-size:22px;display:block}.tile small{color:var(--muted)}button{border:0;border-radius:9px;background:var(--green);padding:12px 17px;color:white;font:600 15px 'Segoe UI',Arial;cursor:pointer}button:disabled{opacity:.45;cursor:not-allowed}button.secondary{background:white;color:var(--dark);border:1px solid var(--line)}button.danger{background:#9c3931}#status{white-space:pre-wrap;overflow-wrap:anywhere;padding:12px 14px;border-radius:9px;background:#f2f6fa;color:#254d69;margin:14px 0}#status.error{background:#fbeceb;color:#932f2c}#status.good{background:#e9f7ed;color:#1b6239}progress{width:100%;height:16px;accent-color:var(--green)}table{border-collapse:collapse;width:100%;font-size:14px;font-variant-numeric:tabular-nums}th,td{padding:8px 6px;border-bottom:1px solid var(--line);text-align:right}th:first-child,td:first-child{text-align:left}.scroll{overflow-x:auto}.actions{display:flex;gap:8px;flex-wrap:wrap}[hidden]{display:none!important}@media(max-width:620px){body{padding:9px}main{padding:16px}.tiles{grid-template-columns:repeat(2,minmax(0,1fr))}}
</style></head><body><main>
<div class="eyebrow">TOTALXPEDIENT / TALIA · V0.3.0 · PRODUCTIVO</div><h1>Importación de Suspendidas</h1><p class="muted">XLSB original · Cartera diaria nacional 30/60 · Pronóstico individual · Sin Python ni hojas Detalle.</p>
<div class="warn">Base compartida: <strong><?=htmlspecialchars($base,ENT_QUOTES,'UTF-8')?></strong>. La publicación solo afecta las tablas Suspendidas de esta base. Los datos por cuenta permanecen en el navegador y se envían al servidor autorizado por lotes.</div>
<p id="active" class="muted"></p><button id="discard" class="danger" hidden>Descartar carga incompleta</button>
<label class="drop"><strong>Selecciona el archivo original de OneDrive (.xlsb)</strong><small>Indicador Cuentas Suspendidas DD-MM-AAAA.xlsb</small><input type="file" id="file" accept=".xlsb"></label>
<div id="tiles" class="tiles" hidden></div><div id="actions" class="actions"><button id="start" disabled>Preparar carga y conciliar</button><button id="publish" disabled hidden>Confirmar y publicar corte</button><button id="cleanup" class="secondary" hidden>Continuar limpieza</button></div>
<div id="status" role="status" aria-live="polite">Selecciona el archivo original.</div><div id="progressWrap" hidden><progress id="progress" value="0" max="1"></progress><p id="progressText" class="muted"></p></div>
<section id="review" hidden><h2>Conciliación previa a publicación</h2><div id="reviewTiles" class="tiles"></div><div class="scroll"><table id="reviewTable"></table></div><p id="reviewNote" class="warn"></p></section>
<p class="muted">Solo se conservan cuentas del último corte; entradas no distinguen reincidencia. El pronóstico es una fotografía por corte; una salida del reporte no confirma pago. El histórico diario no elimina llaves ausentes en una carga posterior. Los días comparables sin fecha calendario válida se conservan sin corregir.</p>
</main><script type="module">
<?php readfile(__DIR__ . '/extractor_suspendidas.js'); ?>
const csrf=<?=json_encode($csrf,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?>,BATCH=2000,$=id=>document.getElementById(id),fmt=n=>Number(n).toLocaleString('es-MX'),enc=new TextEncoder();
let source=null,report=null,rows30=[],rows60=[],accounts=new Map(),loadId=0,activeId=0,busy=false,preview=null;
const pause=()=>new Promise(r=>setTimeout(r,0));
function ensure(ok,msg){if(!ok)throw Error(msg)}
function msg(t,kind=''){ $('status').className=kind;$('status').textContent=t; }
function prog(t,n,total){$('progressWrap').hidden=false;$('progress').max=Math.max(total,1);$('progress').value=n;$('progressText').textContent=`${t} · ${fmt(n)} / ${fmt(total)}`;}
function setBusy(v){busy=v;$('file').disabled=v;$('start').disabled=v||!report||!!preview;$('publish').disabled=v||!preview;$('discard').disabled=v;$('cleanup').disabled=v;}
function dateFromName(f){const m=f.match(/^Indicador Cuentas Suspendidas (\d{2})-(\d{2})-(20\d{2})(?:\s*\(\d+\))*\.xlsb$/iu);ensure(m,'Nombre de archivo inválido.');const s=`${m[3]}-${m[2]}-${m[1]}`;ensure(!isNaN(+new Date(s+'T00:00:00Z'))&&new Date(s+'T00:00:00Z').toISOString().slice(0,10)===s,'Fecha inválida.');return s;}
function dateVal(x){ensure(typeof x==='string'&&/^\d{4}-\d{2}-\d{2} 00:00:00$/.test(x),'Fecha de pronóstico/activación inesperada.');return x.slice(0,10)}
function textVal(x){ensure(typeof x==='string'&&x.trim()!==''&&!x.includes('\0'),'Campo textual inválido.');return x;}
function integer(x){ensure(Number.isSafeInteger(x),'Valor entero inválido.');return x;}
function account(r){ensure(r.length===14,'Detalle con columnas distintas.');const f=r.map((v,i)=>[1,2].includes(i)?dateVal(v):[3,4,10].includes(i)?String(integer(v)):i===5?(ensure(Number.isFinite(v)&&Math.abs(v)<1e14,'Saldo inválido.'),v.toFixed(10)):textVal(v));if(f[5]==='-0.0000000000')f[5]='0.0000000000';ensure(['MENOR A 60 DÍAS','MAYOR A 60 DÍAS'].includes(f[13]),'TIPO desconocido.');return f;}
function portfolio(r){ensure(r.length===12,'Cartera con columnas distintas.');ensure(typeof r[9]==='number'&&r[9]>=0&&r[9]<=1,'Porcentaje inválido.');return [integer(r[0]),integer(r[4]),textVal(r[6]),textVal(r[5]),textVal(r[1]),integer(r[2]),integer(r[3]),r[9].toFixed(12)];}
async function sha(r){const b=await crypto.subtle.digest('SHA-256',enc.encode(JSON.stringify(r.filter((_,i)=>i!==4))));return Array.from(new Uint8Array(b),v=>v.toString(16).padStart(2,'0')).join('');}
async function api(action,p={}){let res;try{res=await fetch(location.pathname+'?action='+encodeURIComponent(action),{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify(p)});}catch(e){throw Error('Conexión interrumpida. Selecciona nuevamente el mismo archivo para reanudar.');}let o;try{o=await res.json();}catch{throw Error('Respuesta no válida del servidor (HTTP '+res.status+'). Revisa PHP.');}ensure(res.ok&&o.ok,o.mensaje||'Error del servidor.');return o;}
function tiles(el,items){el.replaceChildren();for(const [label,value] of items){const div=document.createElement('div');div.className='tile';const cap=document.createElement('small'),b=document.createElement('b');cap.textContent=label;b.textContent=value;div.append(cap,b);el.append(div);}el.hidden=false;}
function tableRow(el,values,header=false){const tr=document.createElement('tr');for(const v of values){const c=document.createElement(header?'th':'td');c.textContent=String(v);tr.append(c);}el.append(tr);}
async function refresh(){try{const r=await api('active');activeId=Number(r.active?.id||0);$('active').textContent=(r.last?'Último corte publicado: '+r.last.fecha_corte+'. ':'Sin corte publicado. ')+(r.active?'Carga incompleta #'+r.active.id+': '+r.active.archivo_origen:'');$('discard').hidden=!activeId;}catch(e){msg(e.message,'error');}}
$('file').addEventListener('change',async()=>{source=$('file').files[0]||null;report=null;rows30=[];rows60=[];accounts=new Map();preview=null;loadId=0;$('tiles').hidden=true;$('review').hidden=true;$('publish').hidden=true;$('cleanup').hidden=true;$('progressWrap').hidden=true;if(!source){setBusy(false);return;}setBusy(true);try{ensure(window.isSecureContext&&crypto.subtle&&typeof DecompressionStream==='function','Se requiere Chrome/Edge reciente y HTTPS.');const cut=dateFromName(source.name);msg('Extrayendo las cachés binarias. No cierres la pestaña.');await pause();const result=await extractSuspendidas(await source.arrayBuffer(),{onRow(name,r){if(name==='BD_Suspendidas'){const f=account(r);ensure(!accounts.has(f[0]),'CUENTA duplicada en pronóstico.');accounts.set(f[0],f);}else (name==='BD_30Días'?rows30:rows60).push(portfolio(r));},onBase(name,n){msg('Base leída: '+name+' · '+fmt(n)+' filas.');}});
ensure(rows30.length===rows60.length&&rows30.length>0&&accounts.size>0,'Bases incompletas.');report={cut,...result};tiles($('tiles'),[['Fecha de corte',cut],['Cartera 30 días',fmt(rows30.length)],['Cartera 60 días',fmt(rows60.length)],['Pronóstico nacional',fmt(accounts.size)]]);msg('Extracción terminada. Prepara la carga para validar en MySQL.','good');}catch(e){report=null;rows30=[];rows60=[];accounts=new Map();msg(e.message,'error');}finally{setBusy(false);}});
async function clean(id){let n=0;while(true){const r=await api('cleanup',{id});n+=r.eliminados;if(r.terminado)break;msg('Corte publicado. Limpiando temporales: '+fmt(n)+' filas.');await pause();}$('cleanup').hidden=true;msg('Corte publicado y temporales depurados.','good');}
async function sendRows(flow,rows,offset){while(offset<rows.length){const part=rows.slice(offset,offset+BATCH);const r=await api('batch',{id:loadId,flujo:flow,offset,rows:part});ensure(r.next===offset+part.length,'Desfase de lote.');offset=r.next;prog('Cartera '+flow,offset,rows.length);}}
async function sendManifest(offset){let i=0,part=[];for(const f of accounts.values()){if(i++<offset)continue;part.push(f);if(part.length===BATCH||i===accounts.size){const packet=await Promise.all(part.map(async f=>[f[0],Number(f[4]),await sha(f)]));const r=await api('batch',{id:loadId,flujo:'MANIFEST',offset,rows:packet});ensure(r.next===offset+packet.length,'Desfase de manifiesto.');offset=r.next;part=[];prog('Manifiesto diferencial',offset,accounts.size);}}}
function showPreview(p){const a=p.sur,seg=p.pronostico_sur,st=p.stats;const total=Object.values(seg).reduce((x,y)=>x+y,0);tiles($('reviewTiles'),[['Cartera SUR',fmt(a.cartera)],['Susp. >30',fmt(a.susp30)+' · '+(100*a.susp30/a.cartera).toFixed(2)+'%'],['Susp. >60',fmt(a.susp60)+' · '+(100*a.susp60/a.cartera).toFixed(2)+'%'],['Pronóstico SUR',fmt(total)],['Menor a 60',fmt(seg['MENOR A 60 DÍAS']||0)],['Mayor a 60',fmt(seg['MAYOR A 60 DÍAS']||0)],[p.anterior?'Entradas vs corte anterior':'Inventario inicial',fmt(st.altas)],['Salidas / cambios',fmt(st.salidas)+' / '+fmt(st.cambios)]]);const t=$('reviewTable');t.replaceChildren();tableRow(t,['Distrito','Cartera','>30','>60','Pron. <60','Pron. 60+'],true);for(const [d,r] of Object.entries(p.distritos)){const s=p.pronostico_distritos[d]||{};tableRow(t,[d,fmt(r.cartera),fmt(r.susp30),fmt(r.susp60),fmt(s['MENOR A 60 DÍAS']||0),fmt(s['MAYOR A 60 DÍAS']||0)]);}tableRow(t,['SUR',fmt(a.cartera),fmt(a.susp30),fmt(a.susp60),fmt(seg['MENOR A 60 DÍAS']||0),fmt(seg['MAYOR A 60 DÍAS']||0)]);$('reviewNote').textContent='Pronóstico nacional: '+fmt(p.pronostico_nacional)+'. Avances naturales sin cambio relevante: '+fmt(st.avance_natural)+'. Llaves de día comparable sin fecha calendario: '+fmt(p.dias_sin_fecha)+'. '+(p.anterior?'Anterior: '+p.anterior.fecha_corte+'. ':'Primera carga. ')+'Entradas incluyen posibles reapariciones no identificables. El inventario de pronóstico y los indicadores de cartera son universos distintos. Verifica contra el reporte de origen antes de publicar.';$('review').hidden=false;}
$('start').addEventListener('click',async()=>{if(!report||busy)return;setBusy(true);try{msg('Iniciando importación.');const init=await api('init',{archivo:source.name,hash:report.sha256,n30:rows30.length,n60:rows60.length,np:accounts.size});loadId=init.id;if(init.repetido){report=null;msg('Archivo ya publicado; no se duplican datos.','good');$('cleanup').hidden=false;await clean(loadId);return;}await sendRows('30',rows30,init.offsets['30']);await sendRows('60',rows60,init.offsets['60']);await sendManifest(init.offsets.MANIFEST);let after='',sent=0;while(true){const q=await api('need_details',{id:loadId,after});if(!q.cuentas.length)break;const part=q.cuentas.map(c=>{const f=accounts.get(c);ensure(f,'Cuenta requerida no existe en el archivo.');return f;});await api('detail_batch',{id:loadId,rows:part});sent+=part.length;after=q.cuentas[q.cuentas.length-1];msg('Enviando únicamente detalles nuevos o modificados: '+fmt(sent));await pause();}const r=await api('preview',{id:loadId});preview=r.preview;showPreview(preview);$('publish').hidden=false;msg('Conciliación completa. Revisa los indicadores y confirma la publicación.','good');}catch(e){msg(e.message+'\nPuedes volver a seleccionar el mismo XLSB y reanudar desde el último lote confirmado.','error');}finally{setBusy(false);await refresh();}});
$('publish').addEventListener('click',async()=>{if(!preview||busy)return;if(!confirm('¿Publicar este corte en las tablas de Suspendidas de la base compartida? Verifica primero la conciliación.'))return;setBusy(true);try{msg('Publicación transaccional en MySQL. No cierres la pestaña.');const r=await api('publish',{id:loadId,confirmar:true});preview=null;report=null;$('publish').hidden=true;$('cleanup').hidden=false;msg(r.mensaje,'good');await clean(loadId);}catch(e){msg(e.message+'\nSi se interrumpió la respuesta durante publicación, vuelve a seleccionar el mismo XLSB para verificar si el corte ya quedó publicado.','error');}finally{setBusy(false);await refresh();}});
$('cleanup').addEventListener('click',async()=>{if(!loadId||busy)return;setBusy(true);try{await clean(loadId);}catch(e){msg(e.message,'error');}finally{setBusy(false);await refresh();}});
$('discard').addEventListener('click',async()=>{if(!activeId||busy||!confirm('¿Descartar los datos temporales de la carga incompleta? No modifica el corte publicado.'))return;setBusy(true);try{await api('discard',{id:activeId,confirmar:true});preview=null;loadId=0;$('publish').hidden=true;$('review').hidden=true;msg('Carga descartada. Puedes iniciar nuevamente.','good');}catch(e){msg(e.message,'error');}finally{setBusy(false);await refresh();}});
await refresh();
</script></body></html>
