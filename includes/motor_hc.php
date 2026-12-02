<?php
declare(strict_types=1);
/**
 * TalIA / TotalXpedient · MOTOR HC v0.6.10 QA · HIC + CONTINUIDAD HISTORICA DE BAJAS
 * ============================================================================
 * Ubicación QA propuesta: /plataforma/includes/motor_hc.php (tras aprobar pruebas)
 * Contrato: RankingAtribucionServiceV06(mysqli $conexion).
 * Fuentes: instalaciones, hc, hc_standby, historial_identidad_colaborador (HIC).
 * Escritura en BD: ninguna. Solo consultas de lectura.
 * PATCH 02-DIC-2026: atribución histórica de vendedores ausentes de HC semanal.
 * No reincorpora personas ni plazas al Headcount. Fuente HC_HISTORICO_AUSENCIA.
 * El rescate se limita a 8 semanas y requiere identidad + cadena inequívocas.
 * La ausencia en HC no demuestra por sí sola una BAJA; el motivo se registra en HIC.
 * Compatible con el contrato de Ranking 0.6.8 y Motor Productividad 0.6.9.
 *
 * EXTENSIÓN ADITIVA 22-OCT-2026: construcción de fotografía productiva,
 * jornadas-persona STANDBY y cálculo de productividad centralizados.
 * `version` original permanece estable para consumidores legacy.
 *
 * PATCH STATUS v5 · 02-NOV-2026
 * - read_hcv5.py deriva hc.status como ACTIVO | VACANTE | STANDBY.
 * - STANDBY es metadato/auditoría de plaza ocupada; NO descuenta jornadas por sí mismo.
 * - La única autoridad temporal continúa siendo hc_standby por fechas reales.
 * - Se mantiene compatibilidad histórica con INCAPACIDAD/VACACIONES en hc.status.
 *
 * REGLAS DE ATRIBUCIÓN
 * - Universo: todos los orígenes de instalaciones, sin exclusión por canal.
 * - Se certifica UNA cuenta por período solo cuando existe una cadena única
 *   vendedor (folio / HIC) -> coach (posición HC) -> líder (plaza HC).
 * - Los folios vacíos, '-' y 'VACANTE' no representan identidades; si hay dos
 *   folios reales no equivalentes, la cuenta se deja pendiente de auditoría.
 * - HIC homologa cambios documentados de número de talento sin asociar personas
 *   diferentes por compartir una posición. Bifurcaciones y ciclos quedan
 *   pendientes, nunca se elige un candidato de manera arbitraria.
 * - Cada instalación toma su fotografía semanal HC; cuando no existe, se usa
 *   exclusivamente la última fotografía ANTERIOR disponible, nunca una futura.
 * - La estructura se valida por posiciones (distrito|líder, coach, vendedor).
 *   Se mantiene la normalización de distrito de v0.6.1 y la resolución
 *   controlada de autorreferencias de coach de v0.6.2.
 * - Los campos de coach/líder registrados en instalaciones son diagnósticos,
 *   no sustituyen la autoridad jerárquica de Capital Humano.
 *
 * CAMBIO v0.6.8 (21-OCT-2026)
 * - Cada cuenta certificada expone vendedor_nombre y vendedor_fecha_alta tomados
 *   de la MISMA fotografía HC histórica que certificó vendedor -> coach -> líder.
 * - Los Rankings ya no dependen de la foto BASE/ACTUAL de cierre para nombrar
 *   vendedores que cambiaron de Coach o salieron de la estructura durante el período.
 * - Si la identidad histórica no puede resolverse de forma unívoca, el ID/folio se
 *   conserva para auditoría pero la presentación debe usar VENDEDOR NO IDENTIFICADO.
 * - No cambia atribución, HIC, jerarquía, STANDBY, Productividad ni totales.
 *
 * CAMBIO v0.6.7 (21-OCT-2026)
 * - hc_standby es la ÚNICA autoridad operativa para VACACIONES/INCAPACIDAD.
 * - hc.status se conserva para auditoría de la fotografía CH, pero INCAPACIDAD/
 *   VACACIONES ya NO modifican HC activo, HC operativo, jornadas, HC SIN INS
 *   ni generan indisponibilidad fuera de los intervalos reales de hc_standby.
 * - VACANTE mantiene su semántica estructural y sus controles de consistencia.
 * - Se conserva íntegra la regla >40% sobre STANDBY TOTAL y toda la atribución HIC.
 *
 * CAMBIO v0.6.6 (21-OCT-2026)
 * - Productividad conserva jornadas-persona reales disponibles por período.
 * - HC SIN INS incorpora elegibilidad centralizada: si STANDBY TOTAL (unión de
 *   INCAPACIDAD + VACACIONES) cubre más del 40% de los días operativos del período,
 *   el vendedor no cuenta como HC SIN INS.
 * - 40% exacto permanece elegible; los traslapes se cuentan una sola vez.
 * - HC Activo/Vacante no cambia por esta regla.
 *
 * CAMBIO v0.6.5 (20-OCT-2026)
 * - hc_standby es la fuente precisa por FECHA para VACACIONES e INCAPACIDAD.
 * - El Motor expone, por período, días operativos, días en standby y eventos que
 *   se cruzan con el rango consultado. Fechas futuras de término son válidas.
 * - La indisponibilidad se calcula como unión de fechas: eventos superpuestos
 *   nunca descuentan dos veces el mismo día.
 * - Domingos y días inhábiles no se descuentan de nuevo porque no forman parte
 *   de las jornadas operativas del período.
 * - HIC se aplica también al cruce con hc_standby para conservar identidad.
 * - STATUS se conserva en la fotografía HC sólo como dato de auditoría. Desde
 *   v0.6.7 ya no existe fallback operativo para INCAPACIDAD/VACACIONES.
 *
 * CAMBIO v0.6.4 (17-OCT-2026)
 * - HC incorpora status y fecha_alta en el contrato de fotografía.
 * - Se agrega clasificación canónica de estado operativo SOLO para nivel vendedor.
 * - INCAPACIDAD/VACACIONES conservan HC total/ocupado. Su impacto temporal
 *   se resuelve exclusivamente por hc_standby desde v0.6.7.
 *
 * CAMBIO v0.6.3 (13-OCT-2026)
 * - Atribución de todos los orígenes comerciales a la jerarquía HC certificada.
 * - Marcadores de folio inválido excluidos del conjunto de identidades.
 * - Se preserva cuenta única, auditoría, HIC, jerarquía y contratos públicos.
 *
 * Entrada: obtenerInstalacionesJerarquia($desde,$hasta,$idLider=null,
 *          $idCoach=null,$idVendedor=null,$diasIso=[],$equivalenciasTalento=[]).
 * Salida: cuentas, conciliacion, conciliacion_global,
 *         conciliacion_comercial, auditoria_pendientes, fotografias_hc.
 * Ámbito: CANCUN, COATZA-MINA, MERIDA, TUXTLA y VILLAHERMOSA.
 */
final class RankingAtribucionServiceV06
{
    private mysqli $db;
    private const DISTRITOS = ['CANCUN', 'COATZA-MINA', 'MERIDA', 'TUXTLA', 'VILLAHERMOSA'];

    /** Retroceso máximo desde la semana de instalación; evita atribuciones indefinidas. */
    private const MAX_SEMANAS_HC_HISTORICO = 8;


    public function __construct(mysqli $db)
    {
        $this->db=$db;
    }

    /**
     * Regla canónica HC SIN INS v0.6.6.
     * - El umbral aplica al STANDBY TOTAL = unión de INCAPACIDAD + VACACIONES.
     * - Más de 40% excluye; 40% exacto sigue elegible.
     * - Solapamientos se cuentan una sola vez porque se usa dias_standby.
     * - Cero días disponibles excluye por ausencia total de oportunidad operativa.
     */
    private const UMBRAL_STANDBY_HC_SIN_INS = 40.0;

    public static function evaluarElegibilidadHcSinIns(
        int $diasPeriodo,
        int $diasStandby,
        int $diasDisponibles
    ): array {
        $diasPeriodo=max(1,$diasPeriodo);
        $diasStandby=max(0,min($diasPeriodo,$diasStandby));
        $diasDisponibles=max(0,min($diasPeriodo,$diasDisponibles));
        $pctStandby=($diasStandby/$diasPeriodo)*100.0;

        if ($pctStandby > self::UMBRAL_STANDBY_HC_SIN_INS) {
            return [
                'elegible'=>false,
                'motivo'=>'STANDBY_MAYOR_40',
                'pct_standby'=>$pctStandby,
                'umbral'=>self::UMBRAL_STANDBY_HC_SIN_INS,
            ];
        }

        if ($diasDisponibles <= 0) {
            return [
                'elegible'=>false,
                'motivo'=>'SIN_DIAS_DISPONIBLES',
                'pct_standby'=>$pctStandby,
                'umbral'=>self::UMBRAL_STANDBY_HC_SIN_INS,
            ];
        }

        return [
            'elegible'=>true,
            'motivo'=>'',
            'pct_standby'=>$pctStandby,
            'umbral'=>self::UMBRAL_STANDBY_HC_SIN_INS,
        ];
    }


    /** Contrato aditivo: no altera `version` 0.6.8 exigida por Ranking Comercial. */
    public const VERSION_PRODUCTIVIDAD = '0.6.9-hc-productividad-jornadas';

    /** Calcula sin estimación ni división por HC teórico cuando existe STANDBY. */
    public static function calcularProductividad(int $instalaciones, int $jornadasDisponibles): ?float
    {
        if ($instalaciones < 0 || $jornadasDisponibles < 0) throw new InvalidArgumentException('Productividad: negativos no permitidos');
        return $jornadasDisponibles > 0 ? round($instalaciones / $jornadasDisponibles, 2) : null;
    }

    /** Nombre normalizado para resolver exclusivamente aliases HC no ambiguos. */
    private static function claveNombreProductividad(string $nombre): string
    {
        $nombre = self::norm($nombre);
        $parts = array_values(array_filter(explode(' ', $nombre), static fn($x) => $x!==''));
        sort($parts, SORT_STRING);
        return implode(' ', $parts);
    }

    /** Antigüedad de equipo: misma semántica del Ranking, respecto al corte histórico. */
    private static function antiguedadProductividadCorte(?string $fechaAlta, string $corte): array
    {
        $fechaAlta=trim((string)$fechaAlta);
        if ($fechaAlta==='' || $fechaAlta==='0000-00-00') return ['texto'=>'-','meses'=>0,'valido'=>false];
        $alta=DateTimeImmutable::createFromFormat('!Y-m-d',$fechaAlta);
        $fin=DateTimeImmutable::createFromFormat('!Y-m-d',$corte);
        if (!$alta || !$fin || $alta>$fin) return ['texto'=>'-','meses'=>0,'valido'=>false];
        $dif=$alta->diff($fin);
        $meses=(int)$dif->y*12+(int)$dif->m;
        $texto=$meses<12 ? $meses.' meses' : intdiv($meses,12).' años '.($meses%12).' meses';
        return ['texto'=>$texto,'meses'=>$meses,'valido'=>true];
    }

    /** Productividad individual sobre la plaza ocupada del corte, con standby HC/HIC. */
    public static function productividadVendedor(int $instalaciones, array $plaza): array
    {
        $disp=self::disponibilidadPlazaProductividad($plaza);
        $jornadas=(!empty($plaza['vacante']) || !empty($plaza['es_vacante_status'])) ? 0 : (int)$disp['dias_disponibles'];
        return [
            'instalaciones'=>$instalaciones,
            'jornadas_operativas'=>$jornadas,
            'dias_standby'=>(int)$disp['dias_standby'],
            'productividad'=>self::calcularProductividad($instalaciones,$jornadas),
            'disponibilidad'=>$disp,
        ];
    }

    /** Productividad grupal desde LAS MISMAS cuentas certificadas por HC. */
    public static function productividadEquipo(int $instalaciones, array $resumenHc): array
    {
        $jornadas=(int)($resumenHc['jornadas_operativas']??0);
        return ['instalaciones'=>$instalaciones,'hc_activo'=>(int)($resumenHc['activo']??0),
            'jornadas_operativas'=>$jornadas,
            'dias_standby'=>(int)($resumenHc['dias_standby']??0),
            'productividad'=>self::calcularProductividad($instalaciones,$jornadas)];
    }

    public function construirFotoProductividad(
        string $desde,
    string $hasta,
    array $catalogo,
    array $canonicos,
    array $standbyPeriodo=[]
): array {
    $info=$this->cargarHc($desde,$hasta);
    $photos=$info['fotos'];
    $ultima=null;
    foreach ($photos as $k=>$p) { if ($p !== null) $ultima=$p; }
    if ($ultima===null) throw new RuntimeException('No hay fotografía HC histórica anterior al período seleccionado');
    $fotoKey=implode('-',$ultima);
    $hcs=$info['datos'][$fotoKey] ?? [];
    if (!$hcs) throw new RuntimeException('Fotografía HC sin filas: '.$fotoKey);
    $idsPorNombre=[];
    foreach ($catalogo as $lid=>$l) {
        foreach (array_unique(array_merge([(string)$l['nombre']], $l['aliases'])) as $alias) {
            $idKey=self::claveNombreProductividad($alias);
            $idsPorNombre[$idKey][$lid]=true;
        }
    }
    $coaches=[];$sellerByCoach=[];
    // La plaza identifica una posición, no una persona; HC da su ocupante en esta fotografía.
    foreach ($hcs as $h) {
        if (stripos((string)($h['puesto_lr']??''),'LIDER')===false) continue;
        $nombreLineal=self::claveNombreProductividad($h['nombre_linea_reporte']??'');
        $distrito=self::normalizarDistrito($h['distrito']??null);
        if ($distrito===null) continue;
        $candidates=[];
        foreach ($idsPorNombre[$nombreLineal]??[] as $lid=>$_) {
            if ($distrito===($catalogo[$lid]['hc']??'')) $candidates[$lid]=true;
        }
        foreach ($catalogo as $lid=>$l) {
            if ($l['plaza']!==null && (string)($h['posicion_lr']??'')===(string)$l['plaza'] && $distrito===$l['hc']) $candidates[$lid]=true;
        }
        if (count($candidates)!==1) continue;
        $lid=(string)array_key_first($candidates);
        $pos=(string)($h['id_posicion']??'');
        if ($pos==='') continue;
        $k=$lid.'|'.$pos;
        $coaches[$k]=['lider_id'=>$lid,'id'=>$pos,'nombre'=>self::norm($h['nombre_colaborador']??'VACANTE'),'distrito'=>$catalogo[$lid]['distrito']];
    }
    if (!$coaches) throw new RuntimeException('Ningún coach de Región SUR pudo relacionarse con HC '.$fotoKey);

    foreach ($hcs as $h) {
        if (stripos((string)($h['puesto_lr']??''),'COACH')===false) continue;
        $posCoach=(string)($h['posicion_lr']??'');
        $idPos=(string)($h['id_posicion']??'');
        if ($posCoach==='' || $idPos==='') continue;
        foreach ($catalogo as $lid=>$l) {
            $coachKey=$lid.'|'.$posCoach;
            if (!isset($coaches[$coachKey]) || self::normalizarDistrito($h['distrito']??null)!==$l['hc']) continue;
            $nombreVendedor=self::norm($h['nombre_colaborador']??'');
            $vac=$nombreVendedor==='VACANTE';
            $talento=(string)($h['numero_talento_gs']??'');
            if ($talento==='' || $talento==='VACANTE') $vac=true;
            $persona=(!$vac) ? (string)($canonicos[$talento]??$talento) : null;

            // STATUS conserva la fotografía semanal de CH sólo para auditoría.
            // VACACIONES/INCAPACIDAD operativas provienen exclusivamente de hc_standby.
            $estadoVendedor=self::clasificarEstadoVendedor(
                $h['status']??null,
                $h['nombre_colaborador']??null
            );
            $standbyPersona=(!$vac && $persona!==null)
                ? ($standbyPeriodo['por_talento'][$persona]??null)
                : null;

            // La ocupación se deduplica por posición en la fotografía, nunca por nombre.
            $sellerByCoach[$coachKey][$idPos]=[
                'id_posicion'=>$idPos,
                'persona'=>$persona,
                'nombre'=>$nombreVendedor,
                'vacante'=>$vac,
                'status'=>(string)($h['status']??''),
                'estado_hc'=>$estadoVendedor['estado_hc'],
                'hc_total'=>$estadoVendedor['hc_total'],
                'hc_ocupado'=>$estadoVendedor['hc_ocupado'],
                'hc_activo'=>$estadoVendedor['hc_activo'],
                'hc_operativo'=>$estadoVendedor['hc_operativo'],
                'es_vacante_status'=>$estadoVendedor['es_vacante'],
                'estado_valido'=>$estadoVendedor['valido'],
                'fecha_alta'=>$h['fecha_alta']??null,
                'dias_periodo'=>max(1,(int)($standbyPeriodo['dias_periodo']??1)),
                'standby'=>$standbyPersona,
            ];
        }
    }
    return [
        'foto'=>$fotoKey,
        'coaches'=>$coaches,
        'vendedores'=>$sellerByCoach,
        'standby'=>$standbyPeriodo,
    ];
}
    public static function disponibilidadPlazaProductividad(array $seat): array {
    if (empty($seat)) {
        return [
            'dias_periodo'=>0,
            'dias_standby'=>0,
            'dias_incapacidad'=>0,
            'dias_vacaciones'=>0,
            'dias_disponibles'=>0,
            'pct_incapacidad'=>0.0,
            'pct_standby'=>0.0,
            'operativo'=>false,
            'elegible_hc_sin_ins'=>false,
            'motivo_exclusion_hc_sin_ins'=>'AUSENTE_HC',
            'fuente'=>'AUSENTE_HC',
            'eventos'=>[],
        ];
    }

    $diasPeriodo=max(1,(int)($seat['dias_periodo']??1));
    $sb=$seat['standby']??null;

    // v0.6.7: hc_standby es la ÚNICA autoridad temporal para
    // INCAPACIDAD/VACACIONES. STATUS queda exclusivamente para auditoría.
    if (is_array($sb) && !empty($sb['tiene_intervalo'])) {
        $diasStandby=max(0,min($diasPeriodo,(int)($sb['dias_standby']??0)));
        $diasIncapacidad=max(0,min($diasPeriodo,(int)($sb['dias_incapacidad']??0)));
        $diasVacaciones=max(0,min($diasPeriodo,(int)($sb['dias_vacaciones']??0)));
        $diasDisponibles=max(0,min($diasPeriodo,(int)($sb['dias_disponibles']??($diasPeriodo-$diasStandby))));

        $regla=self::evaluarElegibilidadHcSinIns(
            $diasPeriodo,
            $diasStandby,
            $diasDisponibles
        );

        return [
            'dias_periodo'=>$diasPeriodo,
            'dias_standby'=>$diasStandby,
            'dias_incapacidad'=>$diasIncapacidad,
            'dias_vacaciones'=>$diasVacaciones,
            'dias_disponibles'=>$diasDisponibles,
            'pct_incapacidad'=>$diasPeriodo>0 ? ($diasIncapacidad/$diasPeriodo)*100.0 : 0.0,
            'pct_standby'=>(float)$regla['pct_standby'],
            'operativo'=>$diasDisponibles>0,
            'elegible_hc_sin_ins'=>(bool)$regla['elegible'],
            'motivo_exclusion_hc_sin_ins'=>(string)$regla['motivo'],
            'fuente'=>'STANDBY',
            'eventos'=>array_values($sb['eventos']??[]),
        ];
    }

    // Sin intervalo real en hc_standby NO existe ausencia temporal.
    // Para preservar únicamente controles estructurales ajenos a INCAPACIDAD/VACACIONES,
    // se respeta hc_operativo salvo que el STATUS sea precisamente uno de esos dos estados,
    // que desde v0.6.7/v5 son sólo informativos/auditables.
    $estado=strtoupper(trim((string)($seat['estado_hc']??$seat['status']??'ACTIVO')));
    $statusTemporalSoloAuditoria=in_array($estado,['STANDBY','INCAPACIDAD','VACACIONES'],true);
    $esOperativo=$statusTemporalSoloAuditoria
        ? true
        : ((int)($seat['hc_operativo']??1)===1);
    $diasDisponibles=$esOperativo?$diasPeriodo:0;

    $regla=self::evaluarElegibilidadHcSinIns(
        $diasPeriodo,
        0,
        $diasDisponibles
    );

    return [
        'dias_periodo'=>$diasPeriodo,
        'dias_standby'=>0,
        'dias_incapacidad'=>0,
        'dias_vacaciones'=>0,
        'dias_disponibles'=>$diasDisponibles,
        'pct_incapacidad'=>0.0,
        'pct_standby'=>(float)$regla['pct_standby'],
        'operativo'=>$esOperativo,
        'elegible_hc_sin_ins'=>(bool)$regla['elegible'],
        'motivo_exclusion_hc_sin_ins'=>(string)$regla['motivo'],
        'fuente'=>'HC',
        'eventos'=>[],
    ];
}

    public static function resumenEquipoProductividad(array $hc, string $lider, ?string $coach, array $eventos, string $corte=''): array {
    $filas=[];
    foreach ($hc['vendedores'] as $k=>$seats) {
        if (!str_starts_with($k, $lider.'|')) continue;
        $idCoach=substr($k,strlen($lider)+1);
        if ($coach!==null && $idCoach!==$coach) continue;
        foreach ($seats as $pos=>$seat) $filas[$k.'|'.$pos]=$seat;
    }

    $identidadesConInst=[];
    foreach ($eventos as $ev) {
        if (($ev['lider_id']??null)!==$lider) continue;
        if ($coach!==null && (string)($ev['coach_id']??'SIN_COACH')!==$coach) continue;
        if (!empty($ev['vendedor_id'])) $identidadesConInst[(string)$ev['vendedor_id']]=true;
    }

    // v0.6.5 STANDBY:
    // - activo = plaza ocupada (HC mostrado).
    // - operativo = vendedor con al menos UN día operativo en el período.
    // - jornadas_operativas = suma exacta de días disponibles por vendedor.
    // - productividad = instalaciones / jornadas_operativas.
    // - hc_standby es autoridad temporal; STATUS queda sólo para auditoría.
    $activo=0; $operativo=0; $vacante=0; $conOperativo=0;
    $elegibleSinIns=0; $conInsElegible=0;
    $jornadasOperativas=0; $diasStandby=0; $personasStandby=0;
    $antiguedadSumaMeses=0; $antiguedadConFecha=0; $ocupadosEquipo=0;
    if ($corte==='') $corte=date('Y-m-d');

    foreach ($filas as $seat) {
        $esVacante=(bool)($seat['vacante']??false) || (bool)($seat['es_vacante_status']??false);
        if ($esVacante) {
            $vacante++;
            continue;
        }

        $activo++;
        $ocupadosEquipo++;
        $antig=self::antiguedadProductividadCorte($seat['fecha_alta']??null,$corte);
        if (($antig['valido']??false)===true) {
            $antiguedadSumaMeses+=(int)$antig['meses'];
            $antiguedadConFecha++;
        }

        $disp=self::disponibilidadPlazaProductividad($seat);
        $jornadasOperativas+=(int)$disp['dias_disponibles'];
        $diasStandby+=(int)$disp['dias_standby'];
        if (!empty($disp['eventos'])) $personasStandby++;

        $tieneInst=($seat['persona']??null)!==null
            && isset($identidadesConInst[(string)$seat['persona']]);

        // HC SIN INS es una métrica de personas, separada de Productividad.
        // El vendedor sólo puede entrar al universo SIN INS si Motor HC lo declara elegible.
        if (!empty($disp['elegible_hc_sin_ins'])) {
            $elegibleSinIns++;
            if ($tieneInst) $conInsElegible++;
        }

        if (empty($disp['operativo'])) continue;
        $operativo++;
        if ($tieneInst) $conOperativo++;
    }

    return [
        'activo'=>$activo,
        'operativo'=>$operativo,
        'vacante'=>$vacante,
        'con_ins'=>$conOperativo,
        'elegible_sin_ins'=>$elegibleSinIns,
        'con_ins_elegible'=>$conInsElegible,
        'jornadas_operativas'=>$jornadasOperativas,
        'dias_standby'=>$diasStandby,
        'personas_standby'=>$personasStandby,
        'antiguedad_suma_meses'=>$antiguedadSumaMeses,
        'antiguedad_con_fecha'=>$antiguedadConFecha,
        'antiguedad_ocupados'=>$ocupadosEquipo,
        'antiguedad_promedio_meses'=>$antiguedadConFecha>0 ? (int)round($antiguedadSumaMeses/$antiguedadConFecha) : null,
    ];
}
    /** Homologación de distrito (misma semántica para HC y otros motores). */
    public static function normalizarDistrito(?string $valor): ?string
    {
        $n=self::norm($valor);
        $n=strtr($n,['Á'=>'A','É'=>'E','Í'=>'I','Ó'=>'O','Ú'=>'U','Ü'=>'U']);
        $compact=preg_replace('/[^A-Z0-9]/','',$n);
        $equiv=[
            'CANCUN'=>'CANCUN',
            'COATZAMINA'=>'COATZA-MINA',
            'COATZACOALCOSMINATITLAN'=>'COATZA-MINA',
            'MERIDA'=>'MERIDA',
            'TUXTLA'=>'TUXTLA',
            'TUXTLAGUTIERREZ'=>'TUXTLA',
            'VILLAHERMOSA'=>'VILLAHERMOSA',
        ];
        return $equiv[$compact]??null;
    }

    /** Registro de posiciones de líder de una fotografía, no nombres predefinidos. */
    private static function plazasLideres(array $rows): array
    {
        $porPos=[]; $referencias=[];
        foreach ($rows as $r) {
            $d=self::normalizarDistrito($r['distrito']??null);
            $pos=trim((string)($r['id_posicion']??''));
            if (!$d || $pos==='') continue;
            $porPos[$d][$pos][]=$r;
            if (stripos((string)($r['puesto_lr']??''),'LIDER')!==false) {
                $super=trim((string)($r['posicion_lr']??''));
                if ($super!=='') $referencias[$d][$super]=true;
            }
        }
        $out=[];
        foreach ($referencias as $d=>$posiciones) foreach ($posiciones as $pos=>$_) {
            $asientos=$porPos[$d][$pos]??[];
            // Un solo registro para la plaza; una plaza sin fila o duplicada no se certifica.
            if (count($asientos)!==1) continue;
            $r=$asientos[0];
            // Una posición de líder debe reportar directamente a Dirección Distrital;
            // si el dato está vacío/vacante, se conserva la plaza si tiene subordinados.
            $sup=self::norm($r['puesto_lr']??'');
            if ($sup!=='' && !str_contains($sup,'DIRECTOR DISTRITAL')) continue;
            $nombre=self::norm($r['nombre_colaborador']??'');
            $id=$d.'|'.$pos;
            $out[$id]=[
                'distrito'=>$d,'hc'=>$d,'nombre'=>($nombre===''?'VACANTE':$nombre),
                'aliases'=>[$nombre], 'plaza'=>(string)$pos,
                'ocupante_talento'=>trim((string)($r['numero_talento_gs']??'')),
            ];
        }
        return $out;
    }

    /** Catálogo visible en Ranking: todas las plazas de ambas fechas, con etiqueta de la última fotografía. */
    public function catalogoLideres(string $desde, string $hasta): array
    {
        $hc=$this->cargarHc($desde,$hasta);
        $out=[];
        foreach ($hc['datos'] as $foto=>$rows) {
            foreach (self::plazasLideres($rows) as $id=>$info) {
                if (!isset($out[$id])) $out[$id]=$info;
                else {
                    $out[$id]['aliases']=array_values(array_unique(array_merge($out[$id]['aliases'],$info['aliases'])));
                    // Cada foto procesada por orden temporal ascendente, última etiqueta gana.
                    $out[$id]['nombre']=$info['nombre'];
                    $out[$id]['ocupante_talento']=$info['ocupante_talento'];
                }
            }
        }
        ksort($out);
        return $out;
    }

    public static function norm(?string $s): string
    {
        return preg_replace('/\s+/u', ' ', (function_exists('mb_strtoupper') ? mb_strtoupper(trim((string)$s), 'UTF-8') : strtoupper(trim((string)$s)))) ?? '';
    }

    /**
     * Clasificación canónica de STATUS para NIVEL VENDEDOR (v0.6.7).
     * STATUS se conserva como metadato/auditoría de la fotografía CH.
     * VACACIONES e INCAPACIDAD NO producen indisponibilidad por STATUS:
     * la única autoridad temporal es hc_standby.
     *
     * Reglas:
     * - ACTIVO o blanco: HC total=1, ocupado=1, activo=1, operativo=1.
     * - VACANTE: sólo se acepta como vacante si el nombre contiene "VACANT".
     * - STANDBY / INCAPACIDAD / VACACIONES: plaza ocupada y operativa por defecto;
     *   cualquier descuento real se resuelve exclusivamente con hc_standby.
     * - Cualquier otro STATUS contradictorio se conserva como INCONSISTENTE para auditoría.
     */
    public static function clasificarEstadoVendedor(?string $status, ?string $nombre): array
    {
        $st=self::norm($status);
        $nom=self::norm($nombre);
        if ($st==='') $st='ACTIVO';

        $base=[
            'status'=>$st,
            'estado_hc'=>$st,
            'hc_total'=>1,
            'hc_ocupado'=>1,
            'hc_activo'=>0,
            'hc_operativo'=>0,
            'es_vacante'=>false,
            'valido'=>true,
        ];

        if ($st==='ACTIVO' || $st==='STANDBY' || $st==='INCAPACIDAD' || $st==='VACACIONES') {
            $base['hc_activo']=1;
            $base['hc_operativo']=1;
            return $base;
        }

        if ($st==='VACANTE') {
            if (str_contains($nom,'VACANT')) {
                $base['hc_ocupado']=0;
                $base['es_vacante']=true;
                return $base;
            }
            $base['estado_hc']='INCONSISTENTE_STATUS_VACANTE';
            $base['valido']=false;
            return $base;
        }

        $base['estado_hc']='INCONSISTENTE_STATUS';
        $base['valido']=false;
        return $base;
    }

    private static function nameKey(string $name): string
    {
        $v = self::norm($name);
        $parts = array_values(array_filter(explode(' ', $v), static fn($p)=>$p!==''));
        sort($parts, SORT_STRING);
        return implode(' ', $parts);
    }

    private static function isValidName(?string $v): bool
    {
        return !in_array(self::norm($v), ['', '-', 'VACANTE', 'SIN COACH', 'NO IDENTIFICADO', 'COACH NO IDENTIFICADO'], true);
    }

    private static function isoWeek(string $date): array
    {
        $d = new DateTimeImmutable($date);
        return [(int)$d->format('o'), (int)$d->format('W')];
    }

    private function query(string $sql, string $types='', array $params=[]): array
    {
        $st = $this->db->prepare($sql);
        if ($types !== '') $st->bind_param($types, ...$params);
        $st->execute();
        $out = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st->close();
        return $out;
    }

    /**
     * HIC es identidad de PERSONA. Nunca relacionar individuos por id_posicion.
     * Detecta bifurcaciones/ciclos y las deja expresamente sin certificación.
     * $historial: pares numero_talento_anterior/numero_talento_nuevo.
     */
    public static function resolverEquivalenciasHic(array $historial): array
    {
        $next=[]; $previous=[]; $nodes=[]; $ambiguous=[];
        foreach ($historial as $h) {
            $a=trim((string)($h['numero_talento_anterior']??''));
            $b=trim((string)($h['numero_talento_nuevo']??''));
            if ($a==='' || $b==='' || $a===$b || $a==='-' || $b==='-') continue;
            $nodes[$a]=true; $nodes[$b]=true;
            $next[$a][$b]=true;
            $previous[$b][$a]=true;
        }
        foreach ($next as $node=>$successors) if(count($successors)>1) $ambiguous[$node]=true;
        foreach ($previous as $node=>$predecessors) if(count($predecessors)>1) $ambiguous[$node]=true;
        $adj=[];
        foreach ($next as $a=>$bs) foreach($bs as $b=>$_) {
            $adj[$a][$b]=true; $adj[$b][$a]=true;
        }
        $aliases=[]; $canonical=[]; $status=[]; $visited=[];
        foreach (array_keys($nodes) as $start) {
            if (isset($visited[$start])) continue;
            $stack=[$start]; $component=[];
            while ($stack) {
                $v=array_pop($stack);
                if (isset($visited[$v])) continue;
                $visited[$v]=true; $component[$v]=true;
                foreach (array_keys($adj[$v]??[]) as $neighbor) if(!isset($visited[$neighbor])) $stack[]=$neighbor;
            }
            $ids=array_keys($component); sort($ids,SORT_STRING);
            $isAmbiguous=false; $tips=[];
            foreach ($ids as $id) {
                if (isset($ambiguous[$id])) $isAmbiguous=true;
                if (empty($next[$id])) $tips[]=$id;
            }
            if(count($tips)!==1) $isAmbiguous=true;
            $end=$isAmbiguous?null:$tips[0];
            foreach ($ids as $id) {
                $status[$id]=$isAmbiguous?'HIC_AMBIGUA':'HIC_VERIFICABLE';
                if (!$isAmbiguous) {
                    $canonical[$id]=$end;
                    $aliases[$id]=array_values(array_diff($ids,[$id]));
                }
            }
        }
        return ['equivalencias'=>$aliases,'canonicos'=>$canonical,'estados'=>$status,
                'componentes_ambiguos'=>count(array_unique(array_filter(array_map(
                    static fn($id)=>($status[$id]??'')==='HIC_AMBIGUA'?$id:null,array_keys($status)))) )];
    }

    /** Se ejecuta una única consulta HIC por selección, en modo lectura. */
    public function cargarHic(): array
    {
        return $this->query('SELECT numero_talento_anterior, numero_talento_nuevo FROM historial_identidad_colaborador');
    }

    /**
     * Fechas operativas reales del período.
     * - Domingo nunca cuenta.
     * - En semanal respeta el selector $diasIso y conserva la semántica histórica:
     *   cualquier fecha registrada en dias_inhabiles se excluye.
     * - En mensual/rango continuo se excluyen únicamente dias_inhabiles activos.
     */
    private function fechasOperativasPeriodo(string $desde, string $hasta, array $diasIso=[]): array
    {
        $ini=DateTimeImmutable::createFromFormat('!Y-m-d',$desde);
        $fin=DateTimeImmutable::createFromFormat('!Y-m-d',$hasta);
        if (!$ini || !$fin || $ini>$fin) throw new InvalidArgumentException('Rango standby inválido');

        $diasIso=array_values(array_unique(array_map('intval',$diasIso)));
        foreach ($diasIso as $d) if ($d<1 || $d>7) throw new InvalidArgumentException('Día ISO standby inválido');

        $festivos=[];
        if ($diasIso) {
            // Homologa contar_dias_habiles_semana_seleccionada() de los Rankings.
            $rows=$this->query(
                'SELECT fecha FROM dias_inhabiles WHERE fecha>=? AND fecha<=?',
                'ss',[$desde,$hasta]
            );
        } else {
            // Homologa contar_dias_habiles() de los Rankings.
            $rows=$this->query(
                'SELECT fecha FROM dias_inhabiles WHERE activo=1 AND fecha>=? AND fecha<=?',
                'ss',[$desde,$hasta]
            );
        }
        foreach ($rows as $r) {
            $f=substr((string)($r['fecha']??''),0,10);
            if ($f!=='') $festivos[$f]=true;
        }

        $fechas=[];
        for ($d=$ini; $d<=$fin; $d=$d->modify('+1 day')) {
            $iso=(int)$d->format('N');
            if ($iso===7) continue;
            if ($diasIso && !in_array($iso,$diasIso,true)) continue;
            $f=$d->format('Y-m-d');
            if (isset($festivos[$f])) continue;
            $fechas[$f]=true;
        }
        return array_keys($fechas);
    }

    /**
     * Disponibilidad precisa por talento para el período.
     * Identidad del evento en BD: numero_talento_gs + tipo_standby + fecha_inicio.
     * Para cálculo se usa la UNIÓN de fechas afectadas, de modo que solapamientos
     * VACACIONES/INCAPACIDAD o múltiples eventos no descuentan doble.
     */
    public function cargarStandby(
        string $desde,
        string $hasta,
        array $diasIso=[],
        array $canonicosTalento=[]
    ): array {
        $fechasOperativas=$this->fechasOperativasPeriodo($desde,$hasta,$diasIso);
        // Compatibilidad con el comportamiento histórico del Ranking cuando el
        // selector contiene únicamente días no hábiles.
        $diasPeriodo=max(1,count($fechasOperativas));

        $rows=$this->query(
            "SELECT numero_talento_gs,nombre_colaborador,puesto,tipo_standby,
                    fecha_inicio,fecha_fin,responsable_nombre,responsable_rol,
                    sociedad,ceco,area,semana_carga,anio_carga
             FROM hc_standby
             WHERE fecha_inicio<=?
               AND (fecha_fin IS NULL OR fecha_fin>=?)
               AND tipo_standby IN ('VACACIONES','INCAPACIDAD')
             ORDER BY numero_talento_gs,fecha_inicio,tipo_standby",
            'ss',[$hasta,$desde]
        );

        $porTalento=[];
        foreach ($rows as $r) {
            $tal=trim((string)($r['numero_talento_gs']??''));
            if ($tal==='' || self::norm($tal)==='VACANTE') continue;
            $persona=(string)($canonicosTalento[$tal]??$tal);

            $fi=substr((string)($r['fecha_inicio']??''),0,10);
            $ffRaw=trim((string)($r['fecha_fin']??''));
            $ff=$ffRaw!=='' ? substr($ffRaw,0,10) : null;
            if ($fi==='') continue;

            $overIni=max($desde,$fi);
            $overFin=min($hasta,$ff??$hasta);
            if ($overIni>$overFin) continue;

            $tipo=self::norm($r['tipo_standby']??'');
            $evento=[
                'tipo_standby'=>$tipo,
                'fecha_inicio'=>$fi,
                'fecha_fin'=>$ff,
                'overlap_inicio'=>$overIni,
                'overlap_fin'=>$overFin,
                'responsable_nombre'=>(string)($r['responsable_nombre']??''),
                'responsable_rol'=>(string)($r['responsable_rol']??''),
                'nombre_colaborador'=>(string)($r['nombre_colaborador']??''),
                'puesto'=>(string)($r['puesto']??''),
                'semana_carga'=>(int)($r['semana_carga']??0),
                'anio_carga'=>(int)($r['anio_carga']??0),
            ];

            if (!isset($porTalento[$persona])) {
                $porTalento[$persona]=[
                    'eventos'=>[],
                    'fechas_standby'=>[],
                    'fechas_incapacidad'=>[],
                    'fechas_vacaciones'=>[],
                    'dias_standby'=>0,
                    'dias_incapacidad'=>0,
                    'dias_vacaciones'=>0,
                    'dias_disponibles'=>$diasPeriodo,
                    'dias_periodo'=>$diasPeriodo,
                    'pct_incapacidad'=>0.0,
                    'pct_standby'=>0.0,
                    'elegible_hc_sin_ins'=>true,
                    'motivo_exclusion_hc_sin_ins'=>'',
                    'tiene_intervalo'=>false,
                ];
            }
            $porTalento[$persona]['eventos'][]=$evento;
            $porTalento[$persona]['tiene_intervalo']=true;

            foreach ($fechasOperativas as $fechaOperativa) {
                if ($fechaOperativa >= $overIni && $fechaOperativa <= $overFin) {
                    // Unión general: una fecha nunca se descuenta dos veces de Productividad.
                    $porTalento[$persona]['fechas_standby'][$fechaOperativa]=true;

                    // Separación por causa para la regla HC SIN INS.
                    // Un mismo día puede pertenecer a ambos conjuntos por una anomalía/solapamiento;
                    // Productividad lo descuenta una sola vez, mientras INCAPACIDAD conserva su señal.
                    if ($tipo==='INCAPACIDAD') {
                        $porTalento[$persona]['fechas_incapacidad'][$fechaOperativa]=true;
                    } elseif ($tipo==='VACACIONES') {
                        $porTalento[$persona]['fechas_vacaciones'][$fechaOperativa]=true;
                    }
                }
            }
        }

        foreach ($porTalento as &$p) {
            usort($p['eventos'],static fn($a,$b)=>
                strcmp((string)$a['fecha_inicio'],(string)$b['fecha_inicio'])
                ?: strcmp((string)$a['tipo_standby'],(string)$b['tipo_standby'])
            );
            $p['fechas_standby']=array_keys($p['fechas_standby']);
            sort($p['fechas_standby'],SORT_STRING);
            $p['fechas_incapacidad']=array_keys($p['fechas_incapacidad']);
            sort($p['fechas_incapacidad'],SORT_STRING);
            $p['fechas_vacaciones']=array_keys($p['fechas_vacaciones']);
            sort($p['fechas_vacaciones'],SORT_STRING);

            $p['dias_standby']=count($p['fechas_standby']);
            $p['dias_incapacidad']=count($p['fechas_incapacidad']);
            $p['dias_vacaciones']=count($p['fechas_vacaciones']);
            $p['dias_disponibles']=max(0,$diasPeriodo-$p['dias_standby']);

            $regla=self::evaluarElegibilidadHcSinIns(
                $diasPeriodo,
                $p['dias_standby'],
                $p['dias_disponibles']
            );
            $p['pct_incapacidad']=$diasPeriodo>0 ? ((float)$p['dias_incapacidad']/$diasPeriodo)*100.0 : 0.0;
            $p['pct_standby']=(float)$regla['pct_standby'];
            $p['elegible_hc_sin_ins']=(bool)$regla['elegible'];
            $p['motivo_exclusion_hc_sin_ins']=(string)$regla['motivo'];
        }
        unset($p);

        return [
            'desde'=>$desde,
            'hasta'=>$hasta,
            'dias_periodo'=>$diasPeriodo,
            'fechas_operativas'=>$fechasOperativas,
            'por_talento'=>$porTalento,
            'eventos_fuente'=>count($rows),
            'umbral_standby_hc_sin_ins'=>self::UMBRAL_STANDBY_HC_SIN_INS,
        ];
    }

    /** Última fotografía <= semana de la FECHA del evento; nunca futura. */
    private function fotografia(string $fecha): ?array
    {
        [$a,$s] = self::isoWeek($fecha);
        $r = $this->query('SELECT anio, semana FROM hc WHERE anio < ? OR (anio = ? AND semana <= ?) GROUP BY anio, semana ORDER BY anio DESC, semana DESC LIMIT 1','iii',[$a,$a,$s]);
        return $r ? [(int)$r[0]['anio'], (int)$r[0]['semana']] : null;
    }

    /** Todos los orígenes: HC/HIC certifican la jerarquía sin inferencias por canal. */
    public function cargarEventos(string $desde, string $hasta, array $diasIso=[]): array
    {
        $ini = DateTimeImmutable::createFromFormat('!Y-m-d',$desde);
        $fin = DateTimeImmutable::createFromFormat('!Y-m-d',$hasta);
        if (!$ini || !$fin || $ini->format('Y-m-d')!==$desde || $fin->format('Y-m-d')!==$hasta || $ini>$fin) {
            throw new InvalidArgumentException('Rango de fechas inválido');
        }
        foreach ($diasIso as $d) if (!is_int($d) || $d<1 || $d>7) throw new InvalidArgumentException('Día ISO inválido');
        $sql="SELECT i.cuenta,i.fecha,i.folio_empleado,i.lider,i.coach,i.origen_prospecto,i.subcanal
              FROM instalaciones i
              WHERE i.fecha>=? AND i.fecha<?
                AND i.cuenta IS NOT NULL AND TRIM(i.cuenta)<>''";
        $hastaExcl=$fin->modify('+1 day')->format('Y-m-d');
        $rows=$this->query($sql,'ss',[$desde,$hastaExcl]);
        $out=[];
        foreach ($rows as $r) {
            if ($diasIso && !in_array((int)(new DateTimeImmutable(substr($r['fecha'],0,10)))->format('N'),$diasIso,true)) continue;
            $r['lider_id']=null; // El texto del evento es diagnóstico, no autoridad.
            $out[]=$r;
        }
        return $out;
    }

    /** HC resuelto por fotografía histórica. No enlaza colaboradores por plaza. */
    public function cargarHc(string $desde, string $hasta): array
    {
        $photos=[];
        // Recorre SEMANAS ISO intersectadas, no saltos de 7 dias desde el dia inicial.
        // Ej. 2026-10-01..07 incluye S40 y S41 (antes omitía S41).
        $day=(new DateTimeImmutable($desde))->modify('monday this week');
        $end=new DateTimeImmutable($hasta);
        while ($day <= $end) {
            [$a,$s]=self::isoWeek($day->format('Y-m-d'));
            $k="$a-$s";
            if (!array_key_exists($k,$photos)) $photos[$k]=$this->fotografia($day->format('Y-m-d'));
            $day=$day->modify('+7 days');
        }
        $unique=[];
        foreach ($photos as $photo) if ($photo) $unique[implode('-',$photo)]=$photo;
        $hc=[];
        foreach ($unique as [$a,$s]) {
            $rows=$this->query("SELECT anio,semana,distrito,numero_talento_gs,nombre_colaborador,id_posicion,posicion_lr,nombre_linea_reporte,puesto_lr,status,fecha_alta FROM hc WHERE anio=? AND semana=?",'ii',[$a,$s]);
            $hc["$a-$s"]=$rows;
        }
        return ['fotos'=>$photos,'datos'=>$hc];
    }

    /**
     * Rescate dirigido de vendedores ausentes de la foto de la semana de instalación.
     * La tabla hc ya conserva las semanas anteriores: NO se necesitan nuevas plazas
     * ni modificaciones a Headcount. Consulta sólo folios pendientes y carga la
     * fotografía COMPLETA del período histórico para certificar la cadena real.
     *
     * HIC conserva equivalencias de identidad. Las bajas registradas en HIC con
     * numero_talento_nuevo=NULL no crean equivalencias (resolverEquivalenciasHic
     * ya las ignora); se usan para auditoría administrativa, no para inferir HC.
     *
     * Importante: esta búsqueda NO certifica nada; resolverFilas valida identidad
     * única, misma fotografía, posición de coach y plaza de líder sin suposiciones.
     */
    private function anexarFotosHistoricasPendientes(
        array $filas,
        array $hc,
        array $equivalenciasHic=[]
    ): array {
        $folios=[];
        $primeraFecha=null;
        $ultimaFecha=null;
        foreach ($filas as $fila) {
            if (($fila['fuente']??'')!=='PENDIENTE_HC'
                || ($fila['estado']??'')!=='SIN_ASOCIACION_HC'
                || ($fila['identidad_hic']??'')==='HIC_AMBIGUA') continue;
            // Si dos folios históricos HIC convergen a una misma persona, el
            // folio original puede ser NULL; usar su identidad canónica y aliases.
            $original=trim((string)($fila['vendedor_folio_original']??$fila['vendedor_id']??''));
            $fecha=substr((string)($fila['fecha']??''),0,10);
            if ($original==='' || $original==='-' || $original==='VACANTE'
                || !preg_match('/^\d{4}-\d{2}-\d{2}$/',$fecha)) continue;
            $folios[$original]=true;
            foreach (($equivalenciasHic[$original]??[]) as $alias) {
                $alias=trim((string)$alias);
                if ($alias!=='' && $alias!=='-' && $alias!=='VACANTE') $folios[$alias]=true;
            }
            if ($primeraFecha===null || $fecha<$primeraFecha) $primeraFecha=$fecha;
            if ($ultimaFecha===null || $fecha>$ultimaFecha) $ultimaFecha=$fecha;
        }
        if (!$folios || $primeraFecha===null || $ultimaFecha===null) return $hc;

        $minDate=(new DateTimeImmutable($primeraFecha))->modify('-'.(7*self::MAX_SEMANAS_HC_HISTORICO).' days');
        $maxDate=new DateTimeImmutable($ultimaFecha);
        $minWeek=(int)$minDate->format('o')*100+(int)$minDate->format('W');
        $maxWeek=(int)$maxDate->format('o')*100+(int)$maxDate->format('W');

        // Consultas acotadas para que una lista grande de pendientes no genere
        // una instrucción SQL inmanejable. El filtro por talento evita descargar
        // toda la plantilla de cada semana a priori.
        $fotosNecesarias=[];
        foreach (array_chunk(array_keys($folios),150) as $parte) {
            $marcadores=implode(',',array_fill(0,count($parte),'?'));
            $sql="SELECT DISTINCT anio,semana FROM hc
                  WHERE numero_talento_gs IN ($marcadores)
                    AND (anio*100+semana)>=? AND (anio*100+semana)<=?
                  ORDER BY anio DESC,semana DESC";
            $rows=$this->query($sql,str_repeat('s',count($parte)).'ii',array_merge($parte,[$minWeek,$maxWeek]));
            foreach ($rows as $r) {
                $a=(int)$r['anio'];$sem=(int)$r['semana'];
                if ($a>0 && $sem>=1 && $sem<=53) $fotosNecesarias[$a.'-'.$sem]=[$a,$sem];
            }
        }
        foreach ($fotosNecesarias as $key=>[$anio,$semana]) {
            if (isset($hc['datos'][$key])) continue;
            $hc['datos'][$key]=$this->query(
                'SELECT anio,semana,distrito,numero_talento_gs,nombre_colaborador,id_posicion,posicion_lr,nombre_linea_reporte,puesto_lr,status,fecha_alta
                 FROM hc WHERE anio=? AND semana=?',
                'ii',[$anio,$semana]
            );
        }
        // NO agregar fotos retroactivas a hc['fotos']: ese contrato es la foto
        // operativa del rango, y su alteración afectaría HC, jornadas y STANDBY.
        return $hc;
    }

    /**
     * Resuelve sin escribir DB; devuelve una fila por cuenta dentro del alcance.
     * $equivalenciasTalento: solo relaciones HIC previamente validadas de la MISMA persona.
     * Si hay conflicto real, nunca lo resuelve alfabéticamente.
     */
    public function resolverFilas(array $eventos, array $hc, array $equivalenciasTalento=[], array $canonicosTalento=[], array $estadosHic=[], bool $permitirHistorico=false): array
    {
        // Índices POR fotografía, no por fotografía actual global: jamás usar HC futuro.
        $indices=[];
        foreach ($hc['datos'] as $foto=>$rows) {
            $byFolio=[]; $coachSeats=[]; $coachDuplicado=[];
            $plazas=self::plazasLideres($rows);
            // Indice EXCLUSIVAMENTE de ocupantes de plazas de lider certificadas
            // en la fotografia. Permite resolver autorreferencias de coach sin
            // catalogos de personas fijos y sin consultar nombres del evento.
            // Una misma firma de nombre puede corresponder a varias plazas:
            // nunca elegir una de forma arbitraria.
            $plazasPorNombre=[];
            foreach ($plazas as $liderId=>$liderInfo) {
                $nombreLider=(string)($liderInfo['nombre']??'');
                $distritoLider=(string)($liderInfo['distrito']??'');
                if (!self::isValidName($nombreLider) || $distritoLider==='') continue;
                $plazasPorNombre[$distritoLider][self::nameKey($nombreLider)][$liderId]=true;
            }
            foreach ($rows as $row) {
                $district=self::normalizarDistrito($row['distrito']??null);
                if (!$district) continue;
                $pos=trim((string)($row['id_posicion']??''));
                $tal=trim((string)($row['numero_talento_gs']??''));
                if ($pos!=='' && $tal!=='' && $tal!=='VACANTE' && self::norm($row['nombre_colaborador']??'')!=='VACANTE') {
                    $person=($estadosHic[$tal]??'')==='HIC_AMBIGUA' ? 'AMBIGUA|'.$tal : ($canonicosTalento[$tal]??$tal);
                    // Identidad en más de una posición permanece como varios candidatos.
                    $byFolio[$person][$district.'|'.$pos]=$row;
                }
            }
            foreach ($rows as $coach) {
                if (stripos((string)($coach['puesto_lr']??''),'LIDER')===false) continue;
                $district=self::normalizarDistrito($coach['distrito']??null);
                if (!$district) continue;
                $coachPos=trim((string)($coach['id_posicion']??''));
                $superPos=trim((string)($coach['posicion_lr']??''));
                if ($coachPos==='' || $superPos==='') continue;
                if ($superPos===$coachPos) {
                    // Anomalia HC: posicion_lr apunta a la MISMA plaza del coach.
                    // Fallback controlado: nombre del SUPERIOR contenido en HC,
                    // no el nombre del coach ni el texto de instalaciones.
                    // Unicamente si existe un ocupante de lider univoco y
                    // validado por posicion en la misma foto y distrito.
                    $superiorNombre=(string)($coach['nombre_linea_reporte']??'');
                    if (!self::isValidName($superiorNombre)) continue;
                    $posibles=array_keys($plazasPorNombre[$district][self::nameKey($superiorNombre)]??[]);
                    if (count($posibles)!==1) continue;
                    $lid=(string)$posibles[0];
                    if (!isset($plazas[$lid]) || (string)$plazas[$lid]['plaza']===$coachPos) continue;
                } else {
                    // Regla ordinaria: la posicion superior determina el lider.
                    // Un nombre solo NUNCA puede invalidar/cambiar este vinculo.
                    $lid=$district.'|'.$superPos;
                    if (!isset($plazas[$lid])) continue;
                }
                // Dos filas diferentes para la misma posición de coach => no asignar.
                if (array_key_exists($coachPos,$coachSeats[$district]??[])) {
                    $coachDuplicado[$district][$coachPos]=true;
                    $coachSeats[$district][$coachPos]=null;
                    continue;
                }
                if (isset($coachDuplicado[$district][$coachPos])) continue;
                $coachSeats[$district][$coachPos]=[
                    'lider_id'=>$lid,'coach_id'=>$coachPos,
                    'coach_nombre'=>self::norm($coach['nombre_colaborador']??''),
                ];
            }
            $indices[$foto]=['personas'=>$byFolio,'coaches'=>$coachSeats];
        }
        $groups=[];
        foreach ($eventos as $event) {
            $cuenta=trim((string)($event['cuenta']??''));
            if ($cuenta!=='') $groups[$cuenta][]=$event;
        }
        $out=[];
        foreach ($groups as $cuenta=>$evs) {
            $fechasSemanas=[];
            foreach ($evs as $ev) {
                $ef=substr((string)($ev['fecha']??''),0,10);
                $fechasSemanas[implode('-',self::isoWeek($ef))]=true;
            }
            $fecha=substr((string)$evs[0]['fecha'],0,10);
            $fechaAmbigua=count($fechasSemanas)>1;
            $foto=$hc['fotos'][implode('-',self::isoWeek($fecha))]??null;
            $fotoKey=$foto?implode('-',$foto):null;
            $folios=[]; $eventLeaders=[]; $eventCoaches=[];
            foreach ($evs as $e) {
                if (($e['lider_id']??null)!==null) $eventLeaders[(string)$e['lider_id']]=true;
                if (self::isValidName($e['coach']??null)) $eventCoaches[self::nameKey((string)$e['coach'])]=self::norm($e['coach']);
                $f=trim((string)($e['folio_empleado']??''));
                // Un marcador de folio (p. ej. Call Center sin folio) no es otro vendedor.
                // Solo los folios reales participan en la identidad HC/HIC. Dos
                // folios reales distintos siguen siendo ambiguos y no se certifican.
                if (!in_array(self::norm($f), ['', '-', 'VACANTE'], true)) $folios[$f]=true;
            }
            $personas=[]; $hicAmbiguo=false;
            foreach (array_keys($folios) as $f) {
                if (($estadosHic[$f]??'')==='HIC_AMBIGUA') $hicAmbiguo=true;
                $personas[(($estadosHic[$f]??'')==='HIC_AMBIGUA')?'AMBIGUA|'.$f:($canonicosTalento[$f]??$f)]=true;
            }
            $seller=count($personas)===1?(string)array_key_first($personas):null;
            $original=count($folios)===1?(string)array_key_first($folios):null;
            $liderOriginal=count($eventLeaders)===1?(string)array_key_first($eventLeaders):null;
            $coachOriginal=count($eventCoaches)===1?(string)array_key_first($eventCoaches):null;
            $candidatos=[];
            if ($seller!==null && !$hicAmbiguo && !$fechaAmbigua && $fotoKey!==null) {
                foreach ($indices[$fotoKey]['personas'][$seller]??[] as $h) {
                    // CRITICO: las plazas/los coaches se indexaron por distrito CANONICO.
                    // La fila HC puede decir COATZA MINA / COATZA-MINA / COATZA/MINA.
                    // Consultar con el texto crudo provocaba perder TODA la atribucion
                    // de Coatza-Mina pese a existir vendedor, coach y lider en HC.
                    $district=self::normalizarDistrito($h['distrito']??null);
                    if ($district===null) continue;
                    $coachPos=trim((string)($h['posicion_lr']??''));
                    $coach=$indices[$fotoKey]['coaches'][$district][$coachPos]??null;
                    if (!$coach) continue;
                    $key=$coach['lider_id'].'|'.$coachPos;

                    // v0.6.8: conservar identidad visible desde la MISMA foto histórica
                    // que certifica la jerarquía. Nunca buscar el nombre sólo en la foto
                    // de cierre BASE/ACTUAL porque el vendedor pudo cambiar de Coach.
                    if (!isset($candidatos[$key])) {
                        $candidatos[$key]=$coach;
                        $candidatos[$key]['vendedor_nombres']=[];
                        $candidatos[$key]['vendedor_fechas_alta']=[];
                    }
                    $nombreHist=self::norm($h['nombre_colaborador']??'');
                    if (self::isValidName($nombreHist)) {
                        $candidatos[$key]['vendedor_nombres'][$nombreHist]=true;
                    }
                    $fechaAltaHist=substr(trim((string)($h['fecha_alta']??'')),0,10);
                    if ($fechaAltaHist!=='' && $fechaAltaHist!=='0000-00-00') {
                        $candidatos[$key]['vendedor_fechas_alta'][$fechaAltaHist]=true;
                    }
                }
            }
            // Si HC S perdió a la persona/posición por optimización, buscar la
            // última fotografía ANTERIOR que todavía la tenía. No usar fotos
            // posteriores, ni resolver por posiciones compartidas o por nombres.
            // No rescatar si el vendedor existe en HC S pero su cadena es rota:
            // ese caso requiere auditoría estructural, no una atribución vieja.
            $fotoHistorica=null;
            $semanasHistorico=null;
            if ($permitirHistorico && count($candidatos)===0 && $seller!==null
                && !$hicAmbiguo && !$fechaAmbigua && $fotoKey!==null
                && empty($indices[$fotoKey]['personas'][$seller])) {
                $semanaEvento=(new DateTimeImmutable($fecha))->modify('monday this week');
                $candidatas=[];
                foreach (array_keys($hc['datos']) as $keyFoto) {
                    if (!preg_match('/^(\d{4})-(\d{1,2})$/',$keyFoto,$m)) continue;
                    $monday=(new DateTimeImmutable())->setISODate((int)$m[1],(int)$m[2],1)->setTime(0,0);
                    if ($monday >= $semanaEvento) continue;
                    $difDias=(int)$monday->diff($semanaEvento)->days;
                    if ($difDias>7*self::MAX_SEMANAS_HC_HISTORICO) continue;
                    if (!empty($indices[$keyFoto]['personas'][$seller])) $candidatas[$monday->format('Ymd')]=$keyFoto;
                }
                krsort($candidatas,SORT_STRING);
                foreach ($candidatas as $keyFoto) {
                    $asientos=$indices[$keyFoto]['personas'][$seller]??[];
                    // En la foto MÁS RECIENTE con esa identidad: exigir una sola
                    // plaza. Si está duplicada o sin cadena no retroceder a una
                    // foto todavía más antigua (podría atribuir a otro equipo).
                    if (count($asientos)!==1) break;
                    $h=array_values($asientos)[0];
                    $district=self::normalizarDistrito($h['distrito']??null);
                    $coachPos=trim((string)($h['posicion_lr']??''));
                    $coach=($district!==null && $coachPos!=='')
                        ? ($indices[$keyFoto]['coaches'][$district][$coachPos]??null) : null;
                    if (!$coach) break;
                    // Fuente instalaciones = corroboración, nunca autoridad para
                    // inventar un coach/líder. Si el evento declara un responsable
                    // distinto del HC histórico, dejar pendiente de auditoría.
                    $coachRegistrado=self::isValidName($evs[0]['coach']??null)
                        ? $coachOriginal : null;
                    $liderRegistrado=self::isValidName($evs[0]['lider']??null)
                        ? self::nameKey((string)$evs[0]['lider']) : null;
                    if ($coachRegistrado===null && $liderRegistrado===null) break;
                    if ($coachRegistrado!==null
                        && self::nameKey((string)$coach['coach_nombre'])!==$coachRegistrado) break;
                    if ($liderRegistrado!==null) {
                        $partes=explode('|',(string)$coach['lider_id'],2);
                        $posLider=$partes[1]??'';
                        $nombresLider=[];
                        foreach (($hc['datos'][$keyFoto]??[]) as $plaza) {
                            if (self::normalizarDistrito($plaza['distrito']??null)!==$district
                                || trim((string)($plaza['id_posicion']??''))!==$posLider) continue;
                            $nombresLider[self::nameKey((string)($plaza['nombre_colaborador']??''))]=true;
                        }
                        if (count($nombresLider)!==1 || !isset($nombresLider[$liderRegistrado])) break;
                    }
                    $key=$coach['lider_id'].'|'.$coachPos;
                    $coach['vendedor_nombres']=[];
                    $coach['vendedor_fechas_alta']=[];
                    $nomHist=self::norm($h['nombre_colaborador']??'');
                    if (self::isValidName($nomHist)) $coach['vendedor_nombres'][$nomHist]=true;
                    $altaHist=substr(trim((string)($h['fecha_alta']??'')),0,10);
                    if ($altaHist!=='' && $altaHist!=='0000-00-00')
                        $coach['vendedor_fechas_alta'][$altaHist]=true;
                    $candidatos[$key]=$coach;
                    $fotoHistorica=$keyFoto;
                    $diaFoto=(new DateTimeImmutable())->setISODate((int)explode('-',$keyFoto)[0],(int)explode('-',$keyFoto)[1],1)->setTime(0,0);
                    $semanasHistorico=intdiv((int)$diaFoto->diff($semanaEvento)->days,7);
                    break;
                }
            }

            $estado='OK'; $fuente='HC_FOTO'; $lid=null; $coachId=null; $coachNombre=null;
            $vendedorNombre=null; $vendedorFechaAlta=null;
            if (count($candidatos)===1) {
                $c=array_values($candidatos)[0];
                $lid=$c['lider_id']; $coachId=$c['coach_id']; $coachNombre=$c['coach_nombre'];
                if ($fotoHistorica!==null) {
                    $fuente='HC_HISTORICO_AUSENCIA';
                    $estado='ATRIBUCION_HISTORICA_HC';
                }
                $nombresHist=array_keys($c['vendedor_nombres']??[]);
                if (count($nombresHist)===1) $vendedorNombre=(string)$nombresHist[0];
                $fechasAltaHist=array_keys($c['vendedor_fechas_alta']??[]);
                sort($fechasAltaHist,SORT_STRING);
                if ($fechasAltaHist) $vendedorFechaAlta=(string)$fechasAltaHist[0];
                // Evento líder es informativo: una posición nunca se invalida por nombre.
                if ($fotoHistorica===null && $coachOriginal!==null && self::nameKey($coachNombre)!==$coachOriginal) $estado='CAMBIO_ESTRUCTURA_COACH';
            } else {
                // HC no certificado: la cuenta permanece en AUDITORIA, jamás bajo
                // un líder comercial inferido ni como venta certificada.
                $lid=null;
                $coachNombre=null;
                $coachId=null;
                $fuente='PENDIENTE_HC';
                $estado=$fechaAmbigua?'CUENTA_SEMANAS_MULTIPLES':($hicAmbiguo?'HIC_AMBIGUA':($seller===null?'SIN_FOLIO_UNICO':($fotoKey===null?'SIN_FOTO_HC':(count($candidatos)>1?'HC_JERARQUIA_AMBIGUA':'SIN_ASOCIACION_HC'))));
            }
            // No sobrescribir el motivo específico de ausencia de HC.
            $out[]=[
                'cuenta'=>(string)$cuenta,'fecha'=>$fecha,
                'origen_prospecto'=>$evs[0]['origen_prospecto']??'',
                'subcanal'=>$evs[0]['subcanal']??'',
                'lider_evento_original'=>$evs[0]['lider']??'',
                'coach_evento_texto'=>$evs[0]['coach']??'',
                'lider_id'=>$lid,'lider_posicion'=>($lid!==null?substr($lid,strpos($lid,'|')+1):null),'coach_id'=>$coachId,'vendedor_id'=>$seller,
                'vendedor_nombre'=>$vendedorNombre,
                'vendedor_fecha_alta'=>$vendedorFechaAlta,
                'vendedor_folio_original'=>$original,
                'identidad_hic'=>$hicAmbiguo?'HIC_AMBIGUA':($seller!==null && $seller!==$original?'HIC_VERIFICABLE':'DIRECTA_O_SIN_HIC'),
                'coach_evento'=>$coachNombre,'lider_evento_id'=>$liderOriginal,
                'coach_evento_original'=>$coachOriginal,'fuente'=>$fuente,
                'estado'=>$estado,'hc_foto'=>($fotoHistorica??$fotoKey),'hc_foto_semana_evento'=>$fotoKey,
                 'hc_foto_atribucion'=>($fotoHistorica??$fotoKey),'semanas_hc_retroceso'=>$semanasHistorico,
                 'filas_origen'=>count($evs)
            ];
        }
        return $out;
    }

    /**
     * Punto de entrada del motor. Carga una vez, resuelve una vez y luego filtra.
     * $equivalenciasTalento debe contener únicamente identidades HIC certificadas
     * por misma persona; no se infiere identidad por plaza compartida.
     */
    public function obtenerInstalacionesJerarquia(
        string $desde,
        string $hasta,
        ?string $idLider = null,
        ?string $idCoach = null,
        ?string $idVendedor = null,
        array $diasIso = [],
        array $equivalenciasTalento = []
    ): array {
        $eventos=$this->cargarEventos($desde,$hasta,$diasIso);
        $hc=$this->cargarHc($desde,$hasta);
        // v0.6.5: HIC se consulta siempre. Aunque el período tenga 0 instalaciones,
        // hc_standby debe homologarse contra la misma identidad canónica del HC.
        $hic=self::resolverEquivalenciasHic($this->cargarHic());
        $map=$hic['equivalencias'];
        foreach ($equivalenciasTalento as $folio=>$aliases) {
            if (isset($hic['estados'][(string)$folio]) && $hic['estados'][(string)$folio]==='HIC_AMBIGUA') continue;
            $map[(string)$folio]=array_values(array_unique(array_merge($map[(string)$folio]??[],(array)$aliases)));
        }
        $standby=$this->cargarStandby($desde,$hasta,$diasIso,$hic['canonicos']);
        $filas=$this->resolverFilas($eventos,$hc,$map,$hic['canonicos'],$hic['estados']);
        $hayAusentes=false;
        foreach ($filas as $fila) {
            if (($fila['estado']??'')==='SIN_ASOCIACION_HC' && ($fila['fuente']??'')==='PENDIENTE_HC') {
                $hayAusentes=true;break;
            }
        }
        if ($hayAusentes) {
            $hcAmpliado=$this->anexarFotosHistoricasPendientes($filas,$hc,$map);
            // También es imprescindible reintentar si S47 ya estaba cargada
            // (por ejemplo, una consulta mensual que abarca S47 y S48).
            $filas=$this->resolverFilas($eventos,$hcAmpliado,$map,$hic['canonicos'],$hic['estados'],true);
        }
        // Se conserva la versión pública 0.6.8. La fuente histórica queda
        // explícitamente identificada y SÓLO suma cuando su cadena es única.
        $certificadas=array_values(array_filter($filas,static fn($r)=>
            in_array(($r['fuente']??''),['HC_FOTO','HC_HISTORICO_AUSENCIA'],true)
            && ($r['lider_id']??null)!==null && ($r['coach_id']??null)!==null
        ));
        $pendientes=array_values(array_filter($filas,static fn($r)=>
            !in_array(($r['fuente']??''),['HC_FOTO','HC_HISTORICO_AUSENCIA'],true)
        ));
        $seleccion=self::filtrar($certificadas,$idLider,$idCoach,$idVendedor);
        if (count($certificadas)+count($pendientes)!==count($filas)) {
            throw new LogicException('Conciliación v0.6 incongruente');
        }
        return [
            'version'=>'0.6.8-hc-historical-seller-name-all-channels',
            'version_productividad'=>self::VERSION_PRODUCTIVIDAD,
            'fuente_identidad'=>'historial_identidad_colaborador',
            'cuentas'=>$seleccion,
            'conciliacion'=>self::conciliar($seleccion),
            'conciliacion_global'=>self::conciliar($filas),
            'conciliacion_comercial'=>[
                'total_todos_origenes'=>count($filas),
                'certificadas_region_sur'=>count($certificadas),
                'certificadas_foto_semanal'=>count(array_filter($certificadas,static fn($r)=>($r['fuente']??'')==='HC_FOTO')),
                'recuperadas_hc_historico'=>count(array_filter($certificadas,static fn($r)=>($r['fuente']??'')==='HC_HISTORICO_AUSENCIA')),
                'pendientes_hc_o_fuera_scope'=>count($pendientes),
                'verificada'=>count($certificadas)+count($pendientes)===count($filas),
                'motivos_pendientes'=>self::conciliar($pendientes)['estados_no_ok'],
            ],
            'auditoria_pendientes'=>$pendientes,
            'fotografias_hc'=>$hc['fotos'],
            'standby'=>$standby,
        ];
    }

    /** La consulta por jerarquía filtra el MISMO universo; null = nivel no filtrado. */
    public static function filtrar(array $cuentas, ?string $idLider=null, ?string $idCoach=null, ?string $idVendedor=null): array
    {
        return array_values(array_filter($cuentas, static fn($r) =>
            ($idLider===null || $r['lider_id']===$idLider)
            && ($idCoach===null || $r['coach_id']===$idCoach)
            && ($idVendedor===null || $r['vendedor_id']===$idVendedor)
        ));
    }

    public static function conciliar(array $filas): array
    {
        $total=count($filas);$porLider=[];$conflictos=[];
        foreach ($filas as $r) {
            $lid=$r['lider_id']??'SIN_LIDER';
            $coach=$r['coach_id']??'SIN_COACH';
            $vend=$r['vendedor_id']??'SIN_VENDEDOR';
            $porLider[$lid]['total']=($porLider[$lid]['total']??0)+1;
            $porLider[$lid]['coaches'][$coach]=($porLider[$lid]['coaches'][$coach]??0)+1;
            $porLider[$lid]['vendedores'][$vend]=($porLider[$lid]['vendedores'][$vend]??0)+1;
            if (($r['estado']??'OK')!=='OK') $conflictos[$r['estado']]=($conflictos[$r['estado']]??0)+1;
        }
        foreach ($porLider as &$l) {
            $l['coincide_coaches']=array_sum($l['coaches'])===$l['total'];
            $l['coincide_vendedores']=array_sum($l['vendedores'])===$l['total'];
        }
        unset($l);
        return ['total_cuentas'=>$total,'lideres'=>$porLider,'estados_no_ok'=>$conflictos];
    }
}
