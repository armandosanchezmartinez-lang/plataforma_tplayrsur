<?php
/**
 * TalIA / TotalXpedient · RANKING COMERCIAL v0.1.5 · COMPATIBILIDAD MOTOR COMERCIAL
 * ============================================================================
 * Ubicación: /plataforma/detalle/ranking_comercial.php
 * Dependencias: /plataforma/includes/motor_hc.php (PRODUCCIÓN v0.6.8)
 *               /plataforma/includes/motor_comercial.php (v0.2.1 / v0.2.3 / v0.2.4)
 * Escritura en BD: ninguna. Consume únicamente vistas y motores de lectura.
 *
 * CAMBIO v0.1.5 (08-DIC-2026)
 * - Autoriza Motor Comercial 0.2.4-salida-mix-canonica de produccion.
 * - resumirVendedores conserva su contrato; no cambia formulas ni atribucion.
 * - No modifica motor_comercial.php ni motor_hc.php.
 *
 * OBJETIVO
 * - Ranking comercial semanal y mensual para los niveles líder, coach y
 *   vendedor; navegación canónica por DISTRITO|ID_POSICION.
 * - Mantener idéntico universo de instalaciones de Ranking Productividad,
 *   ahora sobre TODOS los orígenes, siempre certificado por Motor HC.
 * - Separar responsabilidades: Motor HC determina cuenta/identidad/jerarquía
 *   mediante foto HC e historial_identidad_colaborador (HIC); Motor Comercial
 *   clasifica producto y calcula ARPU sin atribuir instalaciones.
 * - Comparar BASE y ACTUAL, enriquecer con 2P/3P, Residencial/Negocios,
 *   Bundle/No Bundle y precio lista neto de IVA (incluidos paquetes PYME).
 * - ARPU consolidado = SUM(ingreso neto) / SUM(cuentas con precio válido);
 *   nunca se promedian los ARPU individuales de los vendedores.
 * - Si el enriquecimiento comercial no concilia, preservar las instalaciones
 *   certificadas y comunicar la incidencia, sin corregir totales artificialmente.
 * - Antigüedad promedio de equipo: promedio simple de meses de antigüedad de vendedores
 *   ocupados con fecha_alta válida al corte ACTUAL; excluye VACANTES y no usa antigüedad del Líder/Coach.
 * - STATUS se conserva exclusivamente como dato de auditoría de la fotografía HC.
 *   VACACIONES/INCAPACIDAD operativas provienen únicamente de hc_standby;
 *   STATUS ya no genera fallback, jornadas ni exclusiones temporales.
 * - HC Activo/Total conserva plazas ocupadas. Productividad descuenta únicamente
 *   las jornadas-persona realmente no disponibles dentro del rango consultado.
 *
 * CAMBIO FUNCIONAL DOCUMENTADO 22-OCT-2026 · ANTIGÜEDAD PROMEDIO EN NIVEL VENDEDOR
 * - En drill-down Coach > Vendedor se restaura la visualización de la Antigüedad prom. equipo.
 * - Se calcula sobre la fotografía HC ACTUAL del Coach mediante rank05_resumen_hc():
 *   sólo vendedores ocupados con fecha_alta válida al corte; VACANTES quedan excluidas.
 * - Vendedores históricos presentes únicamente en BASE no alteran el promedio del equipo ACTUAL.
 * - No cambia identidad, atribución, instalaciones, STANDBY, Productividad ni métricas comerciales.
 *
 * CAMBIO FUNCIONAL DOCUMENTADO 21-OCT-2026 · v0.6.8 IDENTIDAD HISTÓRICA
 * - Motor HC expone vendedor_nombre desde la misma fotografía histórica que certifica
 *   cada instalación. El drill-down ya no depende sólo de las fotos BASE/ACTUAL de cierre.
 * - Prioridad visual: nombre histórico certificado -> nombre HC BASE/ACTUAL ->
 *   VENDEDOR NO IDENTIFICADO. El folio permanece interno para trazabilidad.
 * - Corrige el caso Crusita SEP 1-20 vs OCT 1-20 sin alterar instalaciones ni totales.
 * - Motor requerido: 0.6.8-hc-historical-seller-name-all-channels.
 *
 * CAMBIO FUNCIONAL DOCUMENTADO 21-OCT-2026 · v0.6.7 HC_STANDBY AUTORIDAD
 * - Se elimina el fallback operativo de STATUS para INCAPACIDAD/VACACIONES.
 * - Si no existe intervalo de hc_standby que cruce el período, el vendedor
 *   ocupado queda disponible en el período aunque el STATUS semanal conserve
 *   INCAPACIDAD/VACACIONES como dato de auditoría.
 * - VACANTE conserva su regla estructural. La regla STANDBY TOTAL >40%,
 *   Productividad por jornadas reales, HIC, atribución y jerarquía no cambian.
 * - Motor requerido: 0.6.7-hc-standby-authority-all-channels.
 *
 * CAMBIO FUNCIONAL DOCUMENTADO 21-OCT-2026 · REGLA HC SIN INS >40% STANDBY
 * - STANDBY TOTAL = unión de INCAPACIDAD + VACACIONES dentro de los días operativos.
 * - Si STANDBY TOTAL cubre más del 40% del período, el vendedor con 0 instalaciones
 *   NO cuenta como HC SIN INS. 40% exacto sí permanece elegible.
 * - Traslapes INCAPACIDAD/VACACIONES cuentan una sola vez.
 * - HC Activo/Vacante y Productividad por jornadas reales no cambian.
 * - La elegibilidad se resuelve mediante Motor HC; el Ranking sólo agrega/presenta.
 * - Motor requerido histórico v0.6.6: 0.6.6-hc-standby40-all-channels.
 *
 * CAMBIO FUNCIONAL DOCUMENTADO 20-OCT-2026 · STANDBY POR FECHAS
 * - hc_standby es autoridad operativa precisa para VACACIONES/INCAPACIDAD.
 * - HC Activo/Total permanece como plaza ocupada; VACANTE sigue fuera.
 * - HC operativo = vendedor con al menos un día disponible en el período.
 * - Productividad usa jornadas-persona exactas disponibles, no HC × días completos
 *   cuando existe una ausencia parcial.
 * - Regla histórica v0.6.5: existía fallback por STATUS; queda SUPERADA por v0.6.7.
 * - Solapamientos de standby descuentan cada fecha una sola vez; domingos/festivos
 *   no se descuentan nuevamente.
 * - En vendedor se muestran los intervalos reales que cruzan BASE/ACTUAL.
 * - Motor requerido: 0.6.5-hc-standby-fechas-all-channels.
 *
 * CAMBIO FUNCIONAL DOCUMENTADO 19-OCT-2026
 * - Motor requerido: 0.6.4-hc-status-vendedor-all-channels.
 * - La clasificación de STATUS ocurre en vendedor; Líder y Coach NO reciben STATUS propio.
 * - Regla histórica v0.6.4: STATUS afectaba hc_operativo; queda SUPERADA por v0.6.7.
 * - Se incorpora Antigüedad prom. equipo en niveles Líder y Coach.
 * - TOTAL de antigüedad es ponderado por vendedores con fecha_alta válida; nunca
 *   es promedio de promedios de Líderes/Coaches.
 * - fecha_alta vacía, inválida o futura se excluye sólo del promedio de antigüedad.
 * - No cambia atribución de instalaciones, jerarquía, ARPU, Plays, Oferta ni Bundles.
 *
 * COMPATIBILIDAD 19-OCT-2026
 * - Motor HC v0.6.4: salida '0.6.4-hc-status-vendedor-all-channels', en BASE y ACTUAL.
 * - Motor Comercial v0.2.1: VERSION '0.2.1-all-channels'.
 * - Folios '-', vacíos y VACANTE no definen personas; HIC unifica migraciones
 *   verificadas de número de talento, sin usar una misma plaza como identidad.
 * - Se conservan los seis roles habilitados, calendario, filtros, mini barras,
 *   claves de líder únicas, métricas y validaciones de integridad existentes.
 * - La ampliación de orígenes se ejecuta en los motores; este Ranking solo
 *   consume y presenta sus resultados sin duplicar reglas de certificación.
 */
/*
 * RANKING COMERCIAL — NOTAS DE MANTENIMIENTO (Oct-2026)
 * ============================================================================
 * Este archivo concentra la navegación temporal y el drill-down Líder > Coach
 * > Vendedor. Los cambios recientes NO deben interpretarse como simples aliases
 * de nombres: separan identidad de colaborador, estructura organizacional y
 * fecha real del evento para conservar correctamente el histórico.
 *
 * Reglas canónicas consolidadas esta semana:
 * 1) IDENTIDAD: folio/talento + historial_identidad_colaborador (HIC) se usan
 *    para dar continuidad a la MISMA persona cuando cambia su identificador.
 *    HIC no debe enlazar personas distintas que ocuparon la misma plaza.
 * 2) ESTRUCTURA: id_posicion / posicion_lr permiten reconstruir Líder > Coach
 *    cuando los nombres de línea de reporte vienen desactualizados o VACANTE.
 *    Caso de referencia: continuidad estructural Jovany -> Mercy en plaza líder.
 * 3) EVENTO HISTÓRICO: en mensual, una instalación conserva primero la
 *    atribución válida registrada en instalaciones en la fecha del evento.
 *    Un snapshot HC posterior no debe reescribir ventas históricas.
 * 4) FALLBACK: HC/HIC completa atribución cuando el evento no trae estructura
 *    suficiente; nunca debe sustituir una atribución directa válida.
 * 5) DRILL-DOWN Coach > Vendedor: el universo nace de las instalaciones del
 *    periodo (event-first), no únicamente de la plantilla HC de cierre. Esto
 *    evita perder vendedores que cambiaron de coach durante el mes.
 * 6) DEDUPLICACIÓN: coaches_match desacopla la estructura semanal del matching
 *    comercial para evitar duplicar instalaciones al comparar dos periodos.
 * 7) PERFORMANCE: los rangos de instalaciones son sargables por fecha y las
 *    vistas mensuales preagregan antes de cruzar HC/HIC para evitar 504.
 *
 * Selector continuo de fechas — alcance funcional #1 a #5:
 * 1) Muestra días adyacentes del mes anterior/siguiente dentro de la cuadrícula.
 * 2) Esos días adyacentes son seleccionables como fechas reales.
 * 3) Permite un rango ACTUAL que cruce meses/años sin partirlo artificialmente.
 * 4) BASE = un mes calendario antes del inicio ACTUAL + misma duración exacta.
 * 5) Etiquetas/encabezados muestran el rango real; "Mes completo" sigue siendo
 *    una acción independiente y conserva mes completo vs mes completo.
 *
 * Navegación mensual (Oct-2026):
 * - El calendario permite moverse al mes anterior/siguiente desde el propio
 *   selector y conservar el tipo de comparación/rango seleccionado.
 * - Un rango custom permanece dentro del mes ACTUAL. BASE inicia un mes atrás;
 *   si ese día no existe, usa el último día válido del mes BASE y conserva
 *   exactamente la misma duración del rango ACTUAL, aunque BASE cruce de mes.
 *   Ejemplo: ACTUAL 31-MAR a 05-ABR (6 días) => BASE 28-FEB a 05-MAR.
 * - "Mes completo" conserva la comparación mes completo vs mes completo; para
 *   el último mes con datos se limita al último día realmente cargado.
 * ============================================================================
 */
ini_set('display_errors', 0);
error_reporting(0);
header("Cache-Control: no-cache, no-store, must-revalidate");
session_start();

if (empty($_SESSION['usuario'])) {
    http_response_code(403);
    exit('Sesión de TalIA no disponible. Inicia sesión desde la plataforma.');
}

include '../conexion.php';

/*
 * TalIA - Rankings competitivos de la Region SUR (11-OCT-2026).
 * Los seis perfiles autenticados consultan el MISMO universo regional.
 * El rol se utiliza solo para AUTENTICACION/AUTORIZACION DE ENTRADA,
 * nunca como filtro de distrito, HC, cuentas, lider, coach o vendedor.
 * Motor HC y Motor Comercial conservan sus reglas de atribucion.
 * El dashboard index.php sigue siendo jerarquico e independiente.
 */
$rol = strtolower(trim((string)($_SESSION['rol'] ?? '')));
$roles_ranking = [
    'admin', 'director_regional', 'director_distrital',
    'lider', 'coach', 'vendedor'
];
if (!in_array($rol, $roles_ranking, true)) {
    http_response_code(403);
    exit('Perfil de TalIA no autorizado para Ranking.');
}

$roles_labels = [
    'admin'              => 'Administrador',
    'director_regional'  => 'Director Regional',
    'director_distrital' => 'Director Distrital',
    'lider'              => 'Líder',
    'coach'              => 'Coach',
    'vendedor'           => 'Vendedor',
];

function h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function fmt_num($v, $d=0) { return number_format((float)($v ?? 0), $d); }
function fmt_prod($v) { return ($v === null || $v === '') ? '-' : number_format((float)$v, 2); }
/**
 * Presentación gráfica exclusivamente (0-100%): etiqueta sobre minigráfico.
 * Valores nulos muestran raya y NO dibujan barra. Compatible con filtros.
 */
function rc_mini_pct(?int $pct, string $campo): string {
    $dim = in_array($campo, ['doble_play','triple_play'], true) ? 'plays'
        : (in_array($campo, ['residencial','negocios'], true) ? 'oferta' : 'bundle');
    $p = $pct === null ? null : max(0, min(100, (int)$pct));
    $text = $p === null ? '—' : $p.'%';
    return '<span class="rc-mini-pct rc-mini-pct--'.$dim.($p === null ? ' rc-mini-no-data' : '').'">'
        .'<span class="rc-mini-pct-label">'.$text.'</span>'
        .'<span class="rc-mini-pct-track" aria-hidden="true"><span class="rc-mini-pct-fill" style="width:'.($p ?? 0).'%"></span></span>'
        .'</span>';
}

function pct_class($pct) {
    if ($pct === null || $pct === '') return 'flat';
    $n = (float)$pct;
    if ($n >= 5) return 'up';
    if ($n <= -10) return 'down-hard';
    if ($n < 0) return 'down';
    return 'flat';
}
function prod_class($prod) {
    if ($prod === null || $prod === '') return 'muted';
    $p = (float)$prod;

    // Productividad diaria homologada.
    // Ajustable según criterio comercial:
    // Verde >= 0.50, Amarillo >= 0.40, Naranja >= 0.30, Rojo < 0.30
    if ($p >= 0.70) return 'tier-1';
    if ($p >= 0.55) return 'tier-2';
    if ($p >= 0.40) return 'tier-3';
    return 'tier-4';
}
function hc_sin_venta_class($v) {
    $n = (float)$v;
    if ($n <= 2) return 'hc-good';
    if ($n <= 5) return 'hc-mid';
    return 'hc-bad';
}
function pct_hc_sin_ins_class($pct) {
    if ($pct === null || $pct === '') return 'flat';
    $p = (float)$pct;
    if ($p <= 5) return 'up';
    if ($p <= 10) return 'flat';
    return 'down-hard';
}
function qs($arr) { return http_build_query($arr); }
function esc($conexion, $v) { return mysqli_real_escape_string($conexion, (string)$v); }

function identidad_key_php($v) {
    $v = strtoupper(trim((string)$v));
    $v = preg_replace('/\s+/', ' ', $v);
    return $v;
}

function table_has_column($conexion, $table, $column) {
    $table = mysqli_real_escape_string($conexion, $table);
    $column = mysqli_real_escape_string($conexion, $column);
    $res = mysqli_query($conexion, "SHOW COLUMNS FROM `$table` LIKE '$column'");
    return $res && mysqli_num_rows($res) > 0;
}
function first_existing_column($conexion, $table, $candidates) {
    foreach ($candidates as $c) {
        if (table_has_column($conexion, $table, $c)) return $c;
    }
    return null;
}

function table_exists($conexion, $table) {
    $table = mysqli_real_escape_string($conexion, $table);
    $res = mysqli_query($conexion, "SHOW TABLES LIKE '$table'");
    return $res && mysqli_num_rows($res) > 0;
}

function fecha_iso_semana_inicio($anio, $semana) {
    $d = new DateTime();
    $d->setISODate((int)$anio, (int)$semana, 1); // lunes ISO
    return $d;
}

function contar_dias_habiles($conexion, $fecha_inicio, $fecha_fin) {
    if (!$fecha_inicio || !$fecha_fin) return 1;

    $inicio = new DateTime($fecha_inicio);
    $fin = new DateTime($fecha_fin);

    if ($inicio > $fin) {
        $tmp = $inicio;
        $inicio = $fin;
        $fin = $tmp;
    }

    $festivos = [];
    if (table_exists($conexion, 'dias_inhabiles')) {
        $fi = mysqli_real_escape_string($conexion, $inicio->format('Y-m-d'));
        $ff = mysqli_real_escape_string($conexion, $fin->format('Y-m-d'));
        $sql = "
            SELECT fecha
            FROM dias_inhabiles
            WHERE activo = 1
              AND fecha BETWEEN '$fi' AND '$ff'
        ";
        $res = mysqli_query($conexion, $sql);
        if ($res) {
            while ($row = mysqli_fetch_assoc($res)) {
                $festivos[$row['fecha']] = true;
            }
        }
    }

    $habiles = 0;
    for ($d = clone $inicio; $d <= $fin; $d->modify('+1 day')) {
        $fecha = $d->format('Y-m-d');
        $dia_semana = (int)$d->format('N'); // 7 = domingo

        if ($dia_semana === 7) continue;       // domingo inhábil
        if (isset($festivos[$fecha])) continue; // festivo oficial/interno inhábil

        $habiles++;
    }

    return max(1, $habiles);
}

function contar_dias_habiles_semana_seleccionada($conexion, $anio, $semana, $dias_iso) {
    if (empty($dias_iso)) return 1;

    $lunes = fecha_iso_semana_inicio($anio, $semana);
    $fechas_seleccionadas = [];

    foreach ($dias_iso as $dia_iso) {
        $dia_iso = (int)$dia_iso;
        if ($dia_iso < 1 || $dia_iso > 7) continue; // 1=LUN ... 7=DOM

        // Domingo puede seleccionarse para filtrar ventas, pero NO cuenta como día hábil.
        if ($dia_iso === 7) continue;

        $fecha = clone $lunes;
        $fecha->modify('+'.($dia_iso - 1).' days');
        $fechas_seleccionadas[$fecha->format('Y-m-d')] = true;
    }

    if (empty($fechas_seleccionadas)) return 1;

    $festivos = [];
    if (table_exists($conexion, 'dias_inhabiles')) {
        $fechas_sql = [];
        foreach (array_keys($fechas_seleccionadas) as $fecha_sel) {
            $fechas_sql[] = "'".mysqli_real_escape_string($conexion, $fecha_sel)."'";
        }

        if (!empty($fechas_sql)) {
            $sql = "SELECT fecha FROM dias_inhabiles WHERE fecha IN (".implode(',', $fechas_sql).")";
            $res = mysqli_query($conexion, $sql);
            if ($res) {
                while ($row = mysqli_fetch_assoc($res)) {
                    if (!empty($row['fecha'])) $festivos[$row['fecha']] = true;
                }
            }
        }
    }

    $habiles = count($fechas_seleccionadas) - count(array_intersect_key($fechas_seleccionadas, $festivos));
    return max(1, $habiles);
}

function week_has_hc($conexion, $anio, $semana) {
    $sql = "SELECT 1 FROM hc WHERE anio = ".(int)$anio." AND semana = ".(int)$semana." LIMIT 1";
    $res = mysqli_query($conexion, $sql);
    return $res && mysqli_num_rows($res) > 0;
}

function previous_iso_week($anio, $semana) {
    $anio = (int)$anio;
    $semana = (int)$semana - 1;

    if ($semana >= 1) return [$anio, $semana];

    $prev_anio = $anio - 1;
    $last_week = (int)(new DateTime($prev_anio.'-12-28'))->format('W');

    return [$prev_anio, $last_week];
}

function base_metrics_totals($rows, $dias_habiles_base = 1, $dias_habiles_actual = 1) {
    $keys = [
        'ins_sem_base','ins_sem_actual','dif','hc_activo_base','hc_activo_actual',
        'hc_con_ins_base','hc_con_ins_actual','hc_sin_venta_base','hc_sin_venta_actual',
        'hc_operativo_base','hc_operativo_actual',
        'hc_elegible_sin_ins_base','hc_elegible_sin_ins_actual',
        'jornadas_operativas_base','jornadas_operativas_actual',
        'dias_standby_base','dias_standby_actual','personas_standby_base','personas_standby_actual',
        'activo_base','vacante_base','hc_total_base','activo_actual','vacante_actual','hc_total_actual',
        'antiguedad_suma_meses_actual','antiguedad_con_fecha_actual','antiguedad_ocupados_actual'
    ];
    $tot = array_fill_keys($keys, 0);
    foreach ($rows as $r) {
        foreach ($keys as $k) $tot[$k] += (float)($r[$k] ?? 0);
    }
    $tot['pct_dif'] = $tot['ins_sem_base'] > 0
        ? round((($tot['ins_sem_actual'] - $tot['ins_sem_base']) / $tot['ins_sem_base']) * 100, 0)
        : null;

    // HC sin INS mantiene semántica de personas disponibles al menos un día.
    $denBase=(float)$tot['hc_operativo_base'];
    $denActual=(float)$tot['hc_operativo_actual'];
    $tot['pct_hc_sin_ins_base'] = $denBase > 0 ? round(($tot['hc_sin_venta_base'] / $denBase) * 100, 0) : null;
    $tot['pct_hc_sin_ins_actual'] = $denActual > 0 ? round(($tot['hc_sin_venta_actual'] / $denActual) * 100, 0) : null;

    // Productividad v0.6.5: instalaciones / jornadas-persona realmente disponibles.
    $jorBase=(float)$tot['jornadas_operativas_base'];
    $jorActual=(float)$tot['jornadas_operativas_actual'];
    $tot['prod_base'] = $jorBase > 0 ? round($tot['ins_sem_base'] / $jorBase, 2) : null;
    $tot['prod_actual'] = $jorActual > 0 ? round($tot['ins_sem_actual'] / $jorActual, 2) : null;

    $tot['antiguedad_promedio_actual_meses'] = $tot['antiguedad_con_fecha_actual'] > 0
        ? (int)round($tot['antiguedad_suma_meses_actual'] / $tot['antiguedad_con_fecha_actual'])
        : null;
    $tot['antiguedad_promedio_actual'] = rank05_antiguedad_texto_meses($tot['antiguedad_promedio_actual_meses']);
    return $tot;
}

/* Semanas disponibles */
$semanas = [];
$res_sem = mysqli_query($conexion, "
    SELECT DISTINCT anio, semana
    FROM hc
    WHERE anio IS NOT NULL AND semana IS NOT NULL
    ORDER BY anio DESC, semana DESC
");
while ($res_sem && $row = mysqli_fetch_assoc($res_sem)) {
    $semanas[] = ['anio' => (int)$row['anio'], 'semana' => (int)$row['semana']];
}

// Última semana con plantilla HC. Sirve para histórico y fallback.
$anio_hc_default = $semanas[0]['anio'] ?? (int)date('Y');
$semana_hc_default = $semanas[0]['semana'] ?? (int)date('W');

// Semana operativa máxima: se obtiene de la última fecha real cargada en instalaciones.
// Esta es la que debe abrir por default, aunque aún no exista plantilla HC propia.
$max_anio_operativo = $anio_hc_default;
$max_semana_operativa = $semana_hc_default;
$ultima_fecha_operativa_global = null;

$res_max_inst = mysqli_query($conexion, "SELECT MAX(fecha) AS ultima_fecha FROM instalaciones WHERE fecha IS NOT NULL AND fecha <= CURDATE()");
if ($res_max_inst && $row_max_inst = mysqli_fetch_assoc($res_max_inst)) {
    if (!empty($row_max_inst['ultima_fecha'])) {
        $ultima_fecha_operativa_global = $row_max_inst['ultima_fecha'];
        $max_anio_operativo = (int)date('o', strtotime($row_max_inst['ultima_fecha']));
        $max_semana_operativa = (int)date('W', strtotime($row_max_inst['ultima_fecha']));
    }
}

// Abrir por default la última semana con información cargada en instalaciones.
// Si es lunes y aún no hay carga de la semana corriente, se queda en la semana vencida completa.
$anio_actual = $max_anio_operativo;
$semana_actual = $max_semana_operativa;

if (isset($_GET['anio'])) $anio_actual = max(2020, min(2100, (int)$_GET['anio']));
if (isset($_GET['semana'])) $semana_actual = max(1, min(53, (int)$_GET['semana']));

// Bloquear semanas sin información operativa.
// Si por URL intentan abrir una semana mayor a la última cargada, regresar a la última semana con datos.
if (
    $anio_actual > $max_anio_operativo
    || ($anio_actual == $max_anio_operativo && $semana_actual > $max_semana_operativa)
) {
    $anio_actual = $max_anio_operativo;
    $semana_actual = $max_semana_operativa;
}

$semana_base = $semana_actual - 1;
$anio_base = $anio_actual;
if ($semana_base < 1) {
    $semana_base = 52;
    $anio_base = $anio_actual - 1;
}

$semanas_key = [];
foreach ($semanas as $s) $semanas_key[$s['anio'].'-'.$s['semana']] = true;

$prev_semana = $semana_actual - 1; $prev_anio = $anio_actual;
if ($prev_semana < 1) { $prev_semana = 52; $prev_anio--; }

$next_semana = $semana_actual + 1; $next_anio = $anio_actual;
if ($next_semana > 53) { $next_semana = 1; $next_anio++; }

$has_prev = isset($semanas_key[$prev_anio.'-'.$prev_semana]);
// Solo permitir navegar a semanas con datos operativos reales.
// La semana futura queda bloqueada aunque exista por calendario.
$has_next = (
    $next_anio < $max_anio_operativo
    || ($next_anio == $max_anio_operativo && $next_semana <= $max_semana_operativa)
);

$view = $_GET['view'] ?? 'lideres';
if (!in_array($view, ['lideres','ranking_coach','coaches','vendedores','ventas'], true)) $view = 'lideres';
if ($view === 'ventas') $view = 'vendedores'; // Evita mostrar historial no deduplicado fuera del motor.

$periodo = $_GET['periodo'] ?? 'semanal';
if (!in_array($periodo, ['semanal','mensual'], true)) $periodo = 'semanal';

$meses_es = [
    1=>'Enero',2=>'Febrero',3=>'Marzo',4=>'Abril',5=>'Mayo',6=>'Junio',
    7=>'Julio',8=>'Agosto',9=>'Septiembre',10=>'Octubre',11=>'Noviembre',12=>'Diciembre'
];

$mes_actual = isset($_GET['mes']) ? max(1, min(12, (int)$_GET['mes'])) : (int)date('n');
$anio_mes_actual = isset($_GET['anio_mes']) ? max(2020, min(2100, (int)$_GET['anio_mes'])) : $anio_actual;

// Límite mensual: último mes con instalaciones cargadas.
$ultimo_anio_datos = (int)date('Y');
$ultimo_mes_datos = (int)date('n');
$res_ultima_fecha = mysqli_query($conexion, "SELECT MAX(fecha) AS ultima_fecha FROM instalaciones WHERE fecha IS NOT NULL");
if ($res_ultima_fecha && $row_ultima_fecha = mysqli_fetch_assoc($res_ultima_fecha)) {
    if (!empty($row_ultima_fecha['ultima_fecha'])) {
        $ultimo_anio_datos = (int)date('Y', strtotime($row_ultima_fecha['ultima_fecha']));
        $ultimo_mes_datos = (int)date('n', strtotime($row_ultima_fecha['ultima_fecha']));
    }
}

// Si entran por URL a un mes sin datos futuros, regresar al último mes con datos.
if ($anio_mes_actual > $ultimo_anio_datos || ($anio_mes_actual == $ultimo_anio_datos && $mes_actual > $ultimo_mes_datos)) {
    $anio_mes_actual = $ultimo_anio_datos;
    $mes_actual = $ultimo_mes_datos;
}

// PERIODO BASE mensual: siempre es el mes calendario inmediatamente anterior
// al mes que el usuario está visualizando/seleccionando en el calendario.
// El rango de días se homologa más abajo (ej. SEP 1-5 vs OCT 1-5).
$mes_base = $mes_actual - 1;
$anio_mes_base = $anio_mes_actual;
if ($mes_base < 1) {
    $mes_base = 12;
    $anio_mes_base--;
}

function semanas_del_mes_iso($anio, $mes) {
    $inicio = new DateTime(sprintf('%04d-%02d-01', $anio, $mes));
    $fin = clone $inicio;
    $fin->modify('last day of this month');
    $weeks = [];
    for ($d = clone $inicio; $d <= $fin; $d->modify('+1 day')) {
        $weeks[(int)$d->format('W')] = true;
    }
    return array_keys($weeks);
}

function ultima_semana_hc_mes($conexion, $anio, $mes, $fallback_semana) {
    $weeks = semanas_del_mes_iso($anio, $mes);
    if (empty($weeks)) return (int)$fallback_semana;
    $in = implode(',', array_map('intval', $weeks));
    $sql = "SELECT MAX(semana) AS semana FROM hc WHERE anio = ".(int)$anio." AND semana IN ($in)";
    $res = mysqli_query($conexion, $sql);
    if ($res && $row = mysqli_fetch_assoc($res)) {
        if (!empty($row['semana'])) return (int)$row['semana'];
    }
    return (int)$fallback_semana;
}

function ultima_semana_hc_disponible_hasta($conexion, $anio, $semana_limite) {
    $anio = (int)$anio;
    $semana_limite = (int)$semana_limite;

    $sql = "
        SELECT anio, semana
        FROM hc
        WHERE anio IS NOT NULL
          AND semana IS NOT NULL
          AND (
                anio < {$anio}
             OR (anio = {$anio} AND semana <= {$semana_limite})
          )
        ORDER BY anio DESC, semana DESC
        LIMIT 1
    ";

    $res = mysqli_query($conexion, $sql);
    if ($res && $row = mysqli_fetch_assoc($res)) {
        return [(int)$row['anio'], (int)$row['semana']];
    }

    return [$anio, $semana_limite];
}

$hc_anio_base = $anio_base;
$hc_semana_base = $semana_base;
$hc_anio_actual = $anio_actual;
$hc_semana_actual = $semana_actual;

$hc_actual_fallback = false;
if ($periodo === 'semanal') {
    [$hc_anio_base, $hc_semana_base] = ultima_semana_hc_disponible_hasta($conexion, $anio_base, $semana_base);
    [$hc_anio_actual, $hc_semana_actual] = ultima_semana_hc_disponible_hasta($conexion, $anio_actual, $semana_actual);
    $hc_actual_fallback = ($hc_anio_actual !== $anio_actual || $hc_semana_actual !== $semana_actual);
}

if ($periodo === 'mensual') {
    $hc_anio_base = $anio_mes_base;
    $hc_semana_base = ultima_semana_hc_mes($conexion, $anio_mes_base, $mes_base, $semana_base);

    $hc_anio_actual = $anio_mes_actual;
    $hc_semana_actual = ultima_semana_hc_mes($conexion, $anio_mes_actual, $mes_actual, $semana_actual);

    // Si el mes actual todavía no tiene HC propio (ej. Junio inicia en SEM23,
    // pero HC solo está cargado hasta SEM22), usar la última plantilla HC disponible.
    if (!week_has_hc($conexion, $hc_anio_actual, $hc_semana_actual)) {
        [$hc_anio_actual, $hc_semana_actual] = ultima_semana_hc_disponible_hasta(
            $conexion,
            $anio_mes_actual,
            $semana_actual
        );
        $hc_actual_fallback = true;
    }
}

// Corte operativo por default: día vencido del calendario actual.
// El calendario mensual trabaja ahora con FECHAS REALES, no sólo con números de día.
// Esto permite seleccionar rangos continuos que crucen meses (ej. 28-SEP -> 05-OCT).
$dia_default_mensual = (int)date('j', strtotime('-1 day'));
$dia_default_mensual = min(
    $dia_default_mensual,
    (int)date('t', strtotime(sprintf('%04d-%02d-01', $anio_mes_actual, $mes_actual)))
);

$ultimo_dia_base = (int)date('t', strtotime(sprintf('%04d-%02d-01', $anio_mes_base, $mes_base)));
$ultimo_dia_actual = (int)date('t', strtotime(sprintf('%04d-%02d-01', $anio_mes_actual, $mes_actual)));

$rango_mode = $_GET['rango_mode'] ?? 'mtd';
if (!in_array($rango_mode, ['mtd','completo','custom'], true)) $rango_mode = 'mtd';

// Mes completo ignora cualquier selección manual heredada.
if ($rango_mode === 'completo') {
    unset($_GET['dia_inicio'], $_GET['dia_fin'], $_GET['fecha_inicio'], $_GET['fecha_fin']);
}

if ($rango_mode === 'completo') {
    // "Mes completo": mes seleccionado vs mes calendario inmediato anterior.
    // Para el último mes con datos, ACTUAL se limita al último día realmente cargado.
    $fecha_inicio_actual = sprintf('%04d-%02d-01', $anio_mes_actual, $mes_actual);
    $dia_fin_actual_completo = $ultimo_dia_actual;
    if ($anio_mes_actual == $ultimo_anio_datos && $mes_actual == $ultimo_mes_datos && !empty($row_ultima_fecha['ultima_fecha'])) {
        $dia_fin_actual_completo = min($ultimo_dia_actual, (int)date('j', strtotime($row_ultima_fecha['ultima_fecha'])));
    }
    $fecha_fin_actual = sprintf('%04d-%02d-%02d', $anio_mes_actual, $mes_actual, $dia_fin_actual_completo);

    $fecha_inicio_base = sprintf('%04d-%02d-01', $anio_mes_base, $mes_base);
    $fecha_fin_base = sprintf('%04d-%02d-%02d', $anio_mes_base, $mes_base, $ultimo_dia_base);
} elseif ($rango_mode === 'custom' && !empty($_GET['fecha_inicio']) && !empty($_GET['fecha_fin'])) {
    // RANGO CONTINUO:
    // 1) Se respetan las fechas exactas elegidas, incluso si cruzan mes/año.
    // 2) BASE inicia un mes calendario antes del inicio ACTUAL.
    // 3) BASE conserva exactamente la misma cantidad de días calendario.
    //    Ej.: 28-SEP -> 05-OCT (8 días) => 28-AGO -> 04-SEP (8 días).
    $fi = DateTime::createFromFormat('!Y-m-d', (string)$_GET['fecha_inicio']);
    $ff = DateTime::createFromFormat('!Y-m-d', (string)$_GET['fecha_fin']);

    if (!$fi || !$ff) {
        $fi = new DateTime(sprintf('%04d-%02d-01', $anio_mes_actual, $mes_actual));
        $ff = new DateTime(sprintf('%04d-%02d-%02d', $anio_mes_actual, $mes_actual, $dia_default_mensual));
    }
    if ($fi > $ff) {
        $tmp = $fi; $fi = $ff; $ff = $tmp;
    }

    // No permitir seleccionar fechas posteriores al último dato cargado.
    $maxFechaDatos = !empty($row_ultima_fecha['ultima_fecha'])
        ? new DateTime($row_ultima_fecha['ultima_fecha'])
        : new DateTime(sprintf('%04d-%02d-%02d', $ultimo_anio_datos, $ultimo_mes_datos, $ultimo_dia_actual));
    if ($ff > $maxFechaDatos) $ff = clone $maxFechaDatos;
    if ($fi > $ff) $fi = clone $ff;

    $fecha_inicio_actual = $fi->format('Y-m-d');
    $fecha_fin_actual = $ff->format('Y-m-d');

    $duracion_rango_dias = (int)$fi->diff($ff)->days + 1;

    // Subtract-month seguro: conserva el día cuando existe; si no, usa último día del mes BASE.
    $baseYear = (int)$fi->format('Y');
    $baseMonth = (int)$fi->format('n') - 1;
    if ($baseMonth < 1) { $baseMonth = 12; $baseYear--; }
    $baseLastDay = (int)date('t', strtotime(sprintf('%04d-%02d-01', $baseYear, $baseMonth)));
    $baseDay = min((int)$fi->format('j'), $baseLastDay);

    $baseIni = new DateTime(sprintf('%04d-%02d-%02d', $baseYear, $baseMonth, $baseDay));
    $baseFin = clone $baseIni;
    if ($duracion_rango_dias > 1) $baseFin->modify('+'.($duracion_rango_dias - 1).' days');

    $fecha_inicio_base = $baseIni->format('Y-m-d');
    $fecha_fin_base = $baseFin->format('Y-m-d');
} else {
    // MTD/default: conserva el comportamiento operativo existente.
    $fecha_inicio_actual = sprintf('%04d-%02d-01', $anio_mes_actual, $mes_actual);
    $fecha_fin_actual = sprintf('%04d-%02d-%02d', $anio_mes_actual, $mes_actual, $dia_default_mensual);

    $fi = new DateTime($fecha_inicio_actual);
    $ff = new DateTime($fecha_fin_actual);
    $duracion_rango_dias = (int)$fi->diff($ff)->days + 1;

    $baseIni = new DateTime(sprintf('%04d-%02d-01', $anio_mes_base, $mes_base));
    $baseFin = clone $baseIni;
    if ($duracion_rango_dias > 1) $baseFin->modify('+'.($duracion_rango_dias - 1).' days');

    $fecha_inicio_base = $baseIni->format('Y-m-d');
    $fecha_fin_base = $baseFin->format('Y-m-d');
}

// Variables de compatibilidad usadas por UI/navegación existente.
$dia_inicio_actual = (int)date('j', strtotime($fecha_inicio_actual));
$dia_fin_actual = (int)date('j', strtotime($fecha_fin_actual));
$dia_inicio_base = (int)date('j', strtotime($fecha_inicio_base));
$dia_fin_base = (int)date('j', strtotime($fecha_fin_base));
$dia_inicio_mensual = $dia_inicio_actual;
$dia_fin_mensual = $dia_fin_actual;

$dias_semana_labels = [
    1 => 'LUN',
    2 => 'MAR',
    3 => 'MIÉ',
    4 => 'JUE',
    5 => 'VIE',
    6 => 'SÁB',
    7 => 'DOM'
];

// Selector semanal operativo.
// Por default muestra solo días vencidos con base en la última fecha cargada.
// Ejemplo: si última carga es viernes de SEM21, default = LUN-VIE.
// Semanas históricas: permitir semana completa LUN-DOM.
// Semana corriente: limitar únicamente a días con información cargada/vencida.
$dias_semana_disponibles = [1,2,3,4,5,6,7];
if ($periodo === 'semanal' && $anio_actual == $max_anio_operativo && $semana_actual == $max_semana_operativa) {
    // Última semana cargada: mostrar solo hasta el último día con información.
    // Si la última carga fue domingo, queda semana completa LUN-DOM.
    $ultima_fecha_operativa = $ultima_fecha_operativa_global;

    if ($ultima_fecha_operativa) {
        $dow_ultima = (int)date('N', strtotime($ultima_fecha_operativa)); // 1=LUN ... 7=DOM
        $dow_ultima = min(7, max(1, $dow_ultima));
        $dias_semana_disponibles = range(1, $dow_ultima);
    }
}

$dias_semana_seleccionados = $dias_semana_disponibles;
if ($periodo === 'semanal' && isset($_GET['dias_semana'])) {
    $raw_dias = explode(',', (string)$_GET['dias_semana']);
    $tmp_dias = [];
    foreach ($raw_dias as $d) {
        $n = (int)$d;
        if ($n >= 1 && $n <= 7 && in_array($n, $dias_semana_disponibles, true) && !in_array($n, $tmp_dias, true)) {
            $tmp_dias[] = $n;
        }
    }
    if (!empty($tmp_dias)) {
        sort($tmp_dias);
        $dias_semana_seleccionados = $tmp_dias;
    }
}

// ISO 1=LUN ... 7=DOM -> MySQL DAYOFWEEK 2=LUN ... 1=DOM
$dias_semana_mysql = array_map(function($d) { return ((int)$d === 7) ? 1 : ((int)$d + 1); }, $dias_semana_seleccionados);
$dias_semana_mysql_in = implode(',', $dias_semana_mysql);
$dias_semana_label = implode(', ', array_map(function($d) use ($dias_semana_labels) {
    return $dias_semana_labels[$d] ?? '';
}, $dias_semana_seleccionados));

if ($periodo === 'semanal') {
    $sem_base_inicio = fecha_iso_semana_inicio($anio_base, $semana_base);
    $sem_base_fin = clone $sem_base_inicio;
    $sem_base_fin->modify('+6 days');

    $sem_actual_inicio = fecha_iso_semana_inicio($anio_actual, $semana_actual);
    $sem_actual_fin = clone $sem_actual_inicio;
    $sem_actual_fin->modify('+6 days');

    $fecha_inicio_base_calc = $sem_base_inicio->format('Y-m-d');
    $fecha_fin_base_calc = $sem_base_fin->format('Y-m-d');

    $fecha_inicio_actual_calc = $sem_actual_inicio->format('Y-m-d');
    $fecha_fin_actual_calc = $sem_actual_fin->format('Y-m-d');
} else {
    $fecha_inicio_base_calc = $fecha_inicio_base;
    $fecha_fin_base_calc = $fecha_fin_base;

    $fecha_inicio_actual_calc = $fecha_inicio_actual;
    $fecha_fin_actual_calc = $fecha_fin_actual;
}

if ($periodo === 'semanal') {
    $dias_habiles_base = contar_dias_habiles_semana_seleccionada($conexion, $anio_base, $semana_base, $dias_semana_seleccionados);
    $dias_habiles_actual = contar_dias_habiles_semana_seleccionada($conexion, $anio_actual, $semana_actual, $dias_semana_seleccionados);
} else {
    $dias_habiles_base = contar_dias_habiles($conexion, $fecha_inicio_base_calc, $fecha_fin_base_calc);
    $dias_habiles_actual = contar_dias_habiles($conexion, $fecha_inicio_actual_calc, $fecha_fin_actual_calc);
}

$rango_dias_label = $dia_inicio_mensual === $dia_fin_mensual
    ? 'día '.$dia_fin_mensual
    : 'días '.$dia_inicio_mensual.'-'.$dia_fin_mensual;

function etiqueta_rango_mensual($fecha_inicio, $fecha_fin, $meses_es, $corta = false) {
    $ini = new DateTime($fecha_inicio);
    $fin = new DateTime($fecha_fin);
    $mi = (int)$ini->format('n');
    $mf = (int)$fin->format('n');
    $ai = (int)$ini->format('Y');
    $af = (int)$fin->format('Y');
    $nom_i = $corta ? strtoupper(substr($meses_es[$mi], 0, 3)) : $meses_es[$mi];
    $nom_f = $corta ? strtoupper(substr($meses_es[$mf], 0, 3)) : $meses_es[$mf];

    if ($mi === $mf && $ai === $af) {
        return $nom_i.' '.(int)$ini->format('j').'-'.(int)$fin->format('j').($corta ? '' : ' '.$ai);
    }
    return $nom_i.' '.(int)$ini->format('j').' - '.$nom_f.' '.(int)$fin->format('j').($corta ? '' : ' '.$af);
}

$label_periodo_base = $periodo === 'mensual'
    ? etiqueta_rango_mensual($fecha_inicio_base, $fecha_fin_base, $meses_es, false)
    : 'Semana '.$semana_base;

$label_periodo_actual = $periodo === 'mensual'
    ? etiqueta_rango_mensual($fecha_inicio_actual, $fecha_fin_actual, $meses_es, false)
    : 'Semana '.$semana_actual;

$label_col_base = $periodo === 'mensual' ? etiqueta_rango_mensual($fecha_inicio_base, $fecha_fin_base, $meses_es, true) : 'SEM'.$semana_base;
$label_col_actual = $periodo === 'mensual' ? etiqueta_rango_mensual($fecha_inicio_actual, $fecha_fin_actual, $meses_es, true) : 'SEM'.$semana_actual;

// Condiciones sargables por rango de fecha.
// FIX performance: la vista mensual estaba usando YEAR()/MONTH()/DAY() sobre instalaciones.fecha,
// lo que fuerza full scan y puede terminar en 504 Gateway Time-out.
$fecha_inicio_base_sql = esc($conexion, $fecha_inicio_base_calc);
$fecha_fin_base_sql = esc($conexion, $fecha_fin_base_calc);
$fecha_inicio_actual_sql = esc($conexion, $fecha_inicio_actual_calc);
$fecha_fin_actual_sql = esc($conexion, $fecha_fin_actual_calc);

$cond_i_base = "i.fecha BETWEEN '{$fecha_inicio_base_sql}' AND '{$fecha_fin_base_sql}'"
    . ($periodo === 'semanal' ? " AND DAYOFWEEK(i.fecha) IN ({$dias_semana_mysql_in})" : "");

$cond_i_actual = "i.fecha BETWEEN '{$fecha_inicio_actual_sql}' AND '{$fecha_fin_actual_sql}'"
    . ($periodo === 'semanal' ? " AND DAYOFWEEK(i.fecha) IN ({$dias_semana_mysql_in})" : "");

/*
 * FIX temporal mensual HIC-Fallback v2.1
 * --------------------------------------
 * En mensual, la atribucion directa registrada en instalaciones tiene prioridad.
 * El fallback por HC/HIC solo entra cuando el coach no tiene atribucion directa
 * en el periodo. Esto evita que el snapshot HC del cierre reasigne hacia atras
 * ventas historicas de vendedores que cambiaron de coach durante el mes.
 * En semanal se conserva GREATEST() para no alterar el comportamiento validado.
 */
$venta_base_expr = ($periodo === 'mensual')
    ? "CASE WHEN COALESCE(vb.ins_sem_base,0) > 0 THEN COALESCE(vb.ins_sem_base,0) ELSE COALESCE(vbh.ins_sem_base_hc,0) END"
    : "GREATEST(COALESCE(vb.ins_sem_base,0), COALESCE(vbh.ins_sem_base_hc,0))";
$venta_actual_expr = ($periodo === 'mensual')
    ? "CASE WHEN COALESCE(va.ins_sem_actual,0) > 0 THEN COALESCE(va.ins_sem_actual,0) ELSE COALESCE(vah.ins_sem_actual_hc,0) END"
    : "GREATEST(COALESCE(va.ins_sem_actual,0), COALESCE(vah.ins_sem_actual_hc,0))";

$cond_ibase = "ibase.fecha BETWEEN '{$fecha_inicio_base_sql}' AND '{$fecha_fin_base_sql}'"
    . ($periodo === 'semanal' ? " AND DAYOFWEEK(ibase.fecha) IN ({$dias_semana_mysql_in})" : "");

$cond_iactual = "iactual.fecha BETWEEN '{$fecha_inicio_actual_sql}' AND '{$fecha_fin_actual_sql}'"
    . ($periodo === 'semanal' ? " AND DAYOFWEEK(iactual.fecha) IN ({$dias_semana_mysql_in})" : "");

$cond_mix_actual = "i.fecha BETWEEN '{$fecha_inicio_actual_sql}' AND '{$fecha_fin_actual_sql}'"
    . ($periodo === 'semanal' ? " AND DAYOFWEEK(i.fecha) IN ({$dias_semana_mysql_in})" : "");

// Condiciones específicas para conteos por coach histórico del evento.
// Evita usar el alias incorrecto dentro de JOINs adicionales.
$cond_ibase_coach = str_replace('ibase.', 'ibase_coach.', $cond_ibase);
$cond_iactual_coach = str_replace('iactual.', 'iactual_coach.', $cond_iactual);

$distrito_param  = $_GET['distrito'] ?? '';
$lider_param     = $_GET['lider'] ?? '';
// Plaza canónica recibida del Motor HC: no usar 'VACANTE' como identificador.
$lider_id_param  = trim((string)($_GET['lider_id'] ?? ''));
$coach_param     = $_GET['coach'] ?? '';
$coach_pos_param = $_GET['coach_pos'] ?? '';
$vendedor_param  = $_GET['vendedor'] ?? '';
$folio_param     = $_GET['folio'] ?? '';

$distrito_sql  = esc($conexion, $distrito_param);

// Normalización específica de distrito para cruces HC vs Ranking.
// Ranking muestra COATZA-MINA, pero la tabla HC conserva COATZA MINA.
$distrito_hc_param = $distrito_param;
if (strtoupper(trim($distrito_hc_param)) === 'COATZA-MINA') {
    $distrito_hc_param = 'COATZA MINA';
}
$distrito_hc_sql = esc($conexion, $distrito_hc_param);

$lider_sql     = esc($conexion, $lider_param);
$coach_sql     = esc($conexion, $coach_param);
$coach_pos_sql = esc($conexion, $coach_pos_param);
$folio_sql     = esc($conexion, $folio_param);

$antiguedad_expr = "
    CASE
        WHEN h.fecha_alta IS NULL OR h.fecha_alta = '' OR h.fecha_alta = '0000-00-00' THEN '-'
        WHEN TIMESTAMPDIFF(MONTH, h.fecha_alta, CURDATE()) < 12
            THEN CONCAT(TIMESTAMPDIFF(MONTH, h.fecha_alta, CURDATE()), ' meses')
        ELSE CONCAT(
            FLOOR(TIMESTAMPDIFF(MONTH, h.fecha_alta, CURDATE()) / 12),
            ' años ',
            MOD(TIMESTAMPDIFF(MONTH, h.fecha_alta, CURDATE()), 12),
            ' meses'
        )
    END
";

$segmento_col = first_existing_column($conexion, 'instalaciones', [
    'segmento',
    'tipo_cliente',
    'tipo_venta',
    'mercado',
    'unidad_negocio',
    'negocio',
    'linea_negocio',
    'canal_segmento'
]);

$segmento_select_expr = $segmento_col ? "i.`$segmento_col`" : "''";

// Clasificación comercial para el rollout a nivel vendedor.
// Antes solo se tomaba NEGOCIOS si el campo segmento contenía "NEGOC".
// En instalaciones legacy, algunos paquetes de oferta negocios viajan en plan/subcanal
// y el segmento puede venir vacío o como residencial; por eso se arma una señal amplia.
$clasificacion_negocio_expr = "UPPER(CONCAT_WS(' ',
    COALESCE({$segmento_select_expr},''),
    COALESCE(i.plan,''),
    COALESCE(i.subcanal,'')
))";

$cond_negocios_actual = "{$cond_mix_actual} AND (
       {$clasificacion_negocio_expr} LIKE '%NEGOC%'
    OR {$clasificacion_negocio_expr} LIKE '%PYME%'
    OR {$clasificacion_negocio_expr} LIKE '%EMPRES%'
    OR {$clasificacion_negocio_expr} LIKE '%BUSINESS%'
    OR {$clasificacion_negocio_expr} LIKE '%COMERCIAL%'
    OR {$clasificacion_negocio_expr} LIKE '%SOHO%'
)";

$lideres_cte = "
lideres_activos AS (
    SELECT 'CANCUN' AS distrito_reporte, 'CANCUN' AS distrito_hc, 'COTO FELIX ERICK DANIEL' AS lider_hc, 'COTO FELIX ERICK DANIEL' AS lider_instalaciones, NULL AS lider_pos
    UNION ALL SELECT 'CANCUN', 'CANCUN', 'GAMBOA LARA LUIS ANTONIO', 'GAMBOA LARA LUIS ANTONIO', NULL
    UNION ALL SELECT 'COATZA-MINA', 'COATZA MINA', 'HECTOR ANDRES PALMA HERNANDEZ', 'HECTOR ANDRES PALMA HERNANDEZ', NULL
    UNION ALL SELECT 'MERIDA', 'MERIDA', 'ESTRADA MEDINA MERCY GUADALUPE', 'JOVANY DAMIAN PARAMO AVILA', '1739397' /* Plaza líder 1739397: HC vigente = Mercy; instalaciones conserva alias legacy Jovany */
    UNION ALL SELECT 'MERIDA', 'MERIDA', 'PAREDES ROCHEL MARIA JOSE', 'PAREDES ROCHEL MARIA JOSE', NULL
    UNION ALL SELECT 'TUXTLA', 'TUXTLA', 'LOPEZ MANCILLA JOSE ALBERTO', 'JOSE ALBERTO LOPEZ MANCILLA', NULL
    UNION ALL SELECT 'TUXTLA', 'TUXTLA', 'SANCHEZ SANCHEZ CHRISTIANNE MIGUEL', 'CHRISTIANNE MIGUEL SANCHEZ SANCHEZ', NULL
    UNION ALL SELECT 'VILLAHERMOSA', 'VILLAHERMOSA', 'HERNANDEZ PALMA MIRIAN GABRIELA', 'MIRIAN GABRIELA HERNANDEZ PALMA', NULL
)";


/**
 * Ranking Comercial - ÚNICA fuente de instalaciones certificadas:
 * Motor HC v0.6.7 -> una fila por cuenta -> agregación jerárquica.
 * Las funciones siguientes no consultan instalaciones ni modifican fuentes.
 */
function rank05_name_key($nombre): string {
    $s = RankingAtribucionServiceV06::norm((string)$nombre);
    $p = array_values(array_filter(explode(' ', $s), static fn($x)=>$x!==''));
    sort($p, SORT_STRING);
    return implode(' ', $p);
}
function rank05_catalogo(RankingAtribucionServiceV06 $motor, string $desde, string $hasta): array {
    return $motor->catalogoLideres($desde, $hasta);
}
function rank05_ficha(array $catalogo, string $liderId): array {
    return $catalogo[$liderId] ?? ['distrito'=>'SIN_DISTRITO','hc'=>'','nombre'=>'LÍDER NO IDENTIFICADO','aliases'=>[],'plaza'=>null];
}
function rank05_foto_hc(
    RankingAtribucionServiceV06 $motor,
    string $desde,
    string $hasta,
    array $catalogo,
    array $canonicos,
    array $standbyPeriodo=[]
): array {
    $info=$motor->cargarHc($desde,$hasta);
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
            $idKey=rank05_name_key($alias);
            $idsPorNombre[$idKey][$lid]=true;
        }
    }
    $coaches=[];$sellerByCoach=[];
    // La plaza identifica una posición, no una persona; HC da su ocupante en esta fotografía.
    foreach ($hcs as $h) {
        if (stripos((string)($h['puesto_lr']??''),'LIDER')===false) continue;
        $nombreLineal=rank05_name_key($h['nombre_linea_reporte']??'');
        $distrito=RankingAtribucionServiceV06::normalizarDistrito($h['distrito']??null);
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
        $coaches[$k]=['lider_id'=>$lid,'id'=>$pos,'nombre'=>RankingAtribucionServiceV06::norm($h['nombre_colaborador']??'VACANTE'),'distrito'=>$catalogo[$lid]['distrito']];
    }
    if (!$coaches) throw new RuntimeException('Ningún coach de Región SUR pudo relacionarse con HC '.$fotoKey);

    foreach ($hcs as $h) {
        if (stripos((string)($h['puesto_lr']??''),'COACH')===false) continue;
        $posCoach=(string)($h['posicion_lr']??'');
        $idPos=(string)($h['id_posicion']??'');
        if ($posCoach==='' || $idPos==='') continue;
        foreach ($catalogo as $lid=>$l) {
            $coachKey=$lid.'|'.$posCoach;
            if (!isset($coaches[$coachKey]) || RankingAtribucionServiceV06::normalizarDistrito($h['distrito']??null)!==$l['hc']) continue;
            $nombreVendedor=RankingAtribucionServiceV06::norm($h['nombre_colaborador']??'');
            $vac=$nombreVendedor==='VACANTE';
            $talento=(string)($h['numero_talento_gs']??'');
            if ($talento==='' || $talento==='VACANTE') $vac=true;
            $persona=(!$vac) ? (string)($canonicos[$talento]??$talento) : null;

            // STATUS conserva la fotografía semanal de CH sólo para auditoría.
            // VACACIONES/INCAPACIDAD operativas provienen exclusivamente de hc_standby.
            $estadoVendedor=RankingAtribucionServiceV06::clasificarEstadoVendedor(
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
/**
 * Disponibilidad de una plaza VENDEDOR dentro del período consultado.
 * Prioridad:
 * 1) hc_standby con fechas exactas.
 * 2) STATUS semanal como fallback cuando no existe intervalo preciso.
 *
 * "operativo" sigue siendo HC de personas con al menos un día disponible.
 * "dias_disponibles" alimenta el denominador exacto de productividad.
 */
function rank05_disponibilidad_seat(array $seat): array {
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

        $regla=RankingAtribucionServiceV06::evaluarElegibilidadHcSinIns(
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
    // que desde v0.6.7 son sólo informativos/auditables.
    $estado=strtoupper(trim((string)($seat['estado_hc']??$seat['status']??'ACTIVO')));
    $statusTemporalSoloAuditoria=in_array($estado,['INCAPACIDAD','VACACIONES'],true);
    $esOperativo=$statusTemporalSoloAuditoria
        ? true
        : ((int)($seat['hc_operativo']??1)===1);
    $diasDisponibles=$esOperativo?$diasPeriodo:0;

    $regla=RankingAtribucionServiceV06::evaluarElegibilidadHcSinIns(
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

function rank05_fecha_corta_es(?string $fecha): string {
    $fecha=trim((string)$fecha);
    if ($fecha==='') return 'VIGENTE';
    $d=DateTimeImmutable::createFromFormat('!Y-m-d',$fecha);
    if (!$d) return $fecha;
    $meses=[1=>'ene',2=>'feb',3=>'mar',4=>'abr',5=>'may',6=>'jun',7=>'jul',8=>'ago',9=>'sep',10=>'oct',11=>'nov',12=>'dic'];
    return (int)$d->format('j').' '.($meses[(int)$d->format('n')]??$d->format('m')).' '.$d->format('Y');
}

function rank05_standby_texto(array $evento): string {
    $tipo=strtoupper(trim((string)($evento['tipo_standby']??'STANDBY')));
    $fi=rank05_fecha_corta_es($evento['fecha_inicio']??null);
    $ff=rank05_fecha_corta_es($evento['fecha_fin']??null);
    return $tipo.' · '.$fi.' – '.$ff;
}

/**
 * Antigüedad promedio del EQUIPO (vendedores), no del Líder/Coach.
 * - Excluye VACANTES.
 * - Incluye plazas ocupadas aunque estén temporalmente en INCAPACIDAD/VACACIONES.
 * - Excluye del promedio fechas de alta vacías/inválidas/futuras, sin eliminar a la persona del HC.
 * - El corte siempre corresponde al fin del período consultado (ACTUAL o BASE).
 */
function rank05_antiguedad_texto_meses($meses): string {
    if ($meses === null || $meses === '') return '-';
    $m=max(0,(int)round((float)$meses));
    if ($m < 12) return $m.' meses';
    return intdiv($m,12).' años '.($m%12).' meses';
}

function rank05_antiguedad_corte(?string $fechaAlta, string $corte): array {
    $fechaAlta=trim((string)$fechaAlta);
    if ($fechaAlta==='' || $fechaAlta==='0000-00-00') return ['texto'=>'-','meses'=>0,'valido'=>false];

    $alta=DateTimeImmutable::createFromFormat('!Y-m-d',$fechaAlta);
    $fin=DateTimeImmutable::createFromFormat('!Y-m-d',$corte);
    if (!$alta || !$fin || $alta>$fin) return ['texto'=>'-','meses'=>0,'valido'=>false];

    $diff=$alta->diff($fin);
    $meses=((int)$diff->y*12)+(int)$diff->m;
    return ['texto'=>rank05_antiguedad_texto_meses($meses),'meses'=>$meses,'valido'=>true];
}

function rank05_resumen_hc(array $hc, string $lider, ?string $coach, array $eventos, string $corte=''): array {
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
        $antig=rank05_antiguedad_corte($seat['fecha_alta']??null,$corte);
        if (($antig['valido']??false)===true) {
            $antiguedadSumaMeses+=(int)$antig['meses'];
            $antiguedadConFecha++;
        }

        $disp=rank05_disponibilidad_seat($seat);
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
function rank05_num_cuentas(array $filas, string $lider, ?string $coach=null, ?string $vendedor=null): int {
    $n=0;
    foreach ($filas as $r) {
        if (($r['lider_id']??null)!==$lider) continue;
        if ($coach!==null && (string)($r['coach_id']??'SIN_COACH')!==$coach) continue;
        if ($vendedor!==null && (string)($r['vendedor_id']??'SIN_VENDEDOR')!==$vendedor) continue;
        $n++;
    }
    return $n;
}
function rank05_row(string $lider, string $coachId, string $nombre, array $catalogo, int $insBase, int $insActual, array $hb, array $ha, int $diasBase, int $diasActual): array {
    $l=rank05_ficha($catalogo,$lider);
    $hcActivoBase=(int)$hb['activo'];$hcActivoActual=(int)$ha['activo'];
    $hcOperativoBase=(int)($hb['operativo']??$hcActivoBase);
    $hcOperativoActual=(int)($ha['operativo']??$hcActivoActual);
    $jornadasBase=(int)($hb['jornadas_operativas']??0);
    $jornadasActual=(int)($ha['jornadas_operativas']??0);
    $elegibleSinBase=(int)($hb['elegible_sin_ins']??$hcOperativoBase);
    $elegibleSinActual=(int)($ha['elegible_sin_ins']??$hcOperativoActual);
    $conInsElegibleBase=(int)($hb['con_ins_elegible']??$hb['con_ins']??0);
    $conInsElegibleActual=(int)($ha['con_ins_elegible']??$ha['con_ins']??0);
    $sinBase=max(0,$elegibleSinBase-$conInsElegibleBase);
    $sinActual=max(0,$elegibleSinActual-$conInsElegibleActual);
    $dif=$insActual-$insBase;
    return [
        'distrito'=>$l['distrito'],'entidad'=>$nombre,'lider'=>$l['nombre'],
        'lider_id'=>$lider, 'coach_id'=>$coachId,
        'coach'=>$coachId!==''?$nombre:'','coach_pos'=>$coachId,'folio_empleado'=>'',
        'ins_sem_base'=>$insBase,'ins_sem_actual'=>$insActual,'dif'=>$dif,
        'pct_dif'=>$insBase>0?round(100*$dif/$insBase):null,
        'hc_activo_base'=>$hcActivoBase,'hc_activo_actual'=>$hcActivoActual,
        'hc_operativo_base'=>$hcOperativoBase,'hc_operativo_actual'=>$hcOperativoActual,
        'hc_elegible_sin_ins_base'=>$elegibleSinBase,'hc_elegible_sin_ins_actual'=>$elegibleSinActual,
        'hc_con_ins_base'=>$hb['con_ins'],'hc_con_ins_actual'=>$ha['con_ins'],
        'hc_sin_venta_base'=>$sinBase,'hc_sin_venta_actual'=>$sinActual,
        'pct_hc_sin_ins_base'=>$hcOperativoBase>0?round(100*$sinBase/$hcOperativoBase):null,
        'pct_hc_sin_ins_actual'=>$hcOperativoActual>0?round(100*$sinActual/$hcOperativoActual):null,
        'jornadas_operativas_base'=>$jornadasBase,
        'jornadas_operativas_actual'=>$jornadasActual,
        'dias_standby_base'=>(int)($hb['dias_standby']??0),
        'dias_standby_actual'=>(int)($ha['dias_standby']??0),
        'personas_standby_base'=>(int)($hb['personas_standby']??0),
        'personas_standby_actual'=>(int)($ha['personas_standby']??0),
        'prod_base'=>$jornadasBase>0?round($insBase/$jornadasBase,2):null,
        'prod_actual'=>$jornadasActual>0?round($insActual/$jornadasActual,2):null,
        'activo_base'=>$hcActivoBase,'vacante_base'=>$hb['vacante'],'hc_total_base'=>$hcActivoBase+$hb['vacante'],
        'activo_actual'=>$hcActivoActual,'vacante_actual'=>$ha['vacante'],'hc_total_actual'=>$hcActivoActual+$ha['vacante'],
        'antiguedad_suma_meses_actual'=>(int)($ha['antiguedad_suma_meses']??0),
        'antiguedad_con_fecha_actual'=>(int)($ha['antiguedad_con_fecha']??0),
        'antiguedad_ocupados_actual'=>(int)($ha['antiguedad_ocupados']??0),
        'antiguedad_promedio_actual_meses'=>$ha['antiguedad_promedio_meses']??null,
        'antiguedad_promedio_actual'=>rank05_antiguedad_texto_meses($ha['antiguedad_promedio_meses']??null),
    ];
}
function rank05_build(array $base, array $actual, array $fotoBase, array $fotoActual, array $catalogo, string $view, string $liderParam, string $coachPos, int $diasBase, int $diasActual, string $distritoParam='', string $liderIdParam='', string $corteBase='', string $corteActual=''): array {
    $ids=array_keys($catalogo);
    $seleccion=null;
    if (in_array($view,['coaches','vendedores'],true)) {
        $distrito=RankingAtribucionServiceV06::normalizarDistrito($distritoParam);
        if ($distrito===null) throw new RuntimeException('Distrito no identificado al navegar por jerarquía');

        if ($liderIdParam!=='') {
            // La plaza, NO el nombre visible, identifica al líder incluso cuando está VACANTE.
            if (!isset($catalogo[$liderIdParam]) || (string)$catalogo[$liderIdParam]['distrito']!==$distrito) {
                throw new RuntimeException('La plaza del líder no corresponde al distrito seleccionado');
            }
            $seleccion=$liderIdParam;
        } else {
            // Compatibilidad con URLs anteriores. Exigir coincidencia UNÍVOCA por distrito.
            $candidatos=[];
            $nombreBuscado=rank05_name_key($liderParam);
            foreach ($catalogo as $lid=>$l) {
                if ((string)$l['distrito']!==$distrito) continue;
                foreach (array_merge([(string)$l['nombre']],$l['aliases']??[]) as $alias) {
                    if ($nombreBuscado!=='' && $nombreBuscado===rank05_name_key((string)$alias)) {
                        $candidatos[$lid]=true;
                        break;
                    }
                }
            }
            if (count($candidatos)!==1) {
                throw new RuntimeException(count($candidatos)>1
                    ? 'Nombre de líder ambiguo: regresa al Ranking y selecciona la plaza específica'
                    : 'Líder no identificado en el distrito seleccionado');
            }
            $seleccion=(string)array_key_first($candidatos);
        }
        $ids=[$seleccion];
    }
    $rows=[];$matrix=[];$resumenEquipoActual=null;
    if (in_array($view,['lideres','ranking_coach','coaches'],true)) {
        foreach ($ids as $lid) {
            if ($view==='lideres') {
                $hb=rank05_resumen_hc($fotoBase,$lid,null,$base,$corteBase);
                $ha=rank05_resumen_hc($fotoActual,$lid,null,$actual,$corteActual);
                $rows[]=rank05_row($lid,'',$catalogo[$lid]['nombre'],$catalogo,rank05_num_cuentas($base,$lid),rank05_num_cuentas($actual,$lid),$hb,$ha,$diasBase,$diasActual);
                continue;
            }
            $coachIds=[];$nombres=[];
            foreach ([$fotoBase,$fotoActual] as $h) foreach ($h['coaches'] as $c) {
                if ($c['lider_id']===$lid) { $coachIds[$c['id']]=true; $nombres[$c['id']]=$c['nombre']; }
            }
            foreach ([$base,$actual] as $es) foreach ($es as $e) {
                if (($e['lider_id']??null)!==$lid) continue;
                $co=(string)($e['coach_id']??'SIN_COACH');
                $coachIds[$co]=true;
                if (!isset($nombres[$co])) $nombres[$co]=RankingAtribucionServiceV06::norm($e['coach_evento']??'');
            }
            foreach (array_keys($coachIds) as $co) {
                $nombre=$nombres[$co]??'';
                if ($co==='SIN_COACH') $nombre='COACH NO IDENTIFICADO';
                elseif ($nombre==='' || $nombre==='VACANTE') {
                    $nombre=($co==='VACANTE'?'VACANTE':(str_starts_with($co,'EVENT|') ? 'EVENTO · '.str_replace('|',' ',substr($co,strrpos($co,'|')+1)) : ('PLAZA '.$co)));
                }
                if (str_starts_with($co,'EVENT|')) $nombre.=' · IDENTIDAD PROVISIONAL';
                $rows[]=rank05_row($lid,$co,$nombre,$catalogo,
                    rank05_num_cuentas($base,$lid,$co),rank05_num_cuentas($actual,$lid,$co),
                    rank05_resumen_hc($fotoBase,$lid,$co,$base,$corteBase),rank05_resumen_hc($fotoActual,$lid,$co,$actual,$corteActual),$diasBase,$diasActual);
            }
        }
        usort($rows,static fn($a,$b)=>(int)$b['ins_sem_actual']<=>(int)$a['ins_sem_actual'] ?: strcmp($a['entidad'],$b['entidad']));
    } elseif ($view==='vendedores') {
        if ($coachPos==='') throw new RuntimeException('Falta ID de coach en la navegación canónica (coach_pos)');
        $lid=$seleccion;
        // Promedio de antigüedad del equipo ACTUAL del Coach.
        // Se reutiliza la misma regla canónica de Líder/Coach: ocupados, no VACANTES, fecha_alta válida.
        $resumenEquipoActual=rank05_resumen_hc($fotoActual,$lid,$coachPos,$actual,$corteActual);
        $ventas=[];$nombresHistoricos=[];$fechasAltaHistoricas=[];
        foreach (['base'=>$base,'actual'=>$actual] as $lado=>$es) foreach ($es as $r) {
            if (($r['lider_id']??null)!==$lid || (string)($r['coach_id']??'SIN_COACH')!==$coachPos) continue;
            $v=(string)($r['vendedor_id']??'SIN_VENDEDOR');
            $ventas[$v] ??= ['base'=>0,'actual'=>0];
            $ventas[$v][$lado]++;

            // v0.6.8: identidad visible certificada por la MISMA foto histórica
            // que atribuyó la cuenta en Motor HC. El folio nunca se usa como nombre.
            $nombreHist=RankingAtribucionServiceV06::norm((string)($r['vendedor_nombre']??''));
            if ($nombreHist!=='' && !in_array($nombreHist,['VACANTE','VENDEDOR NO IDENTIFICADO'],true)) {
                $nombresHistoricos[$v][$nombreHist]=true;
            }
            $fechaAltaHist=substr(trim((string)($r['vendedor_fecha_alta']??'')),0,10);
            if ($fechaAltaHist!=='' && $fechaAltaHist!=='0000-00-00') {
                $fechasAltaHistoricas[$v][$fechaAltaHist]=true;
            }
        }
        $nombres=[];$metaVendedores=[];
        foreach (['base'=>$fotoBase,'actual'=>$fotoActual] as $ladoFoto=>$h) {
            foreach ($h['vendedores'][$lid.'|'.$coachPos]??[] as $seat) {
                if ($seat['vacante'] || ($seat['es_vacante_status']??false) || $seat['persona']===null) continue;
                $persona=(string)$seat['persona'];
                $nombres[$persona]=$seat['nombre'];
                $metaVendedores[$persona][$ladoFoto]=$seat;
                $ventas[$persona] ??= ['base'=>0,'actual'=>0];
            }
        }
        foreach ($ventas as $v=>$vcts) {
            $histNombres=array_keys($nombresHistoricos[$v]??[]);
            $nombre=count($histNombres)===1
                ? (string)$histNombres[0]
                : (string)($nombres[$v]??'VENDEDOR NO IDENTIFICADO');
            if ($nombre==='' || $v==='SIN_VENDEDOR') $nombre='VENDEDOR NO IDENTIFICADO';

            $metaActual=$metaVendedores[$v]['actual']??[];
            $metaBase=$metaVendedores[$v]['base']??[];
            $fechasHist=array_keys($fechasAltaHistoricas[$v]??[]);
            sort($fechasHist,SORT_STRING);
            $fechaAltaHist=$fechasHist ? (string)$fechasHist[0] : '';
            $fechaAlta=(string)($metaActual['fecha_alta']??($metaBase['fecha_alta']??$fechaAltaHist));
            $corteAntig=$corteActual!==''?$corteActual:date('Y-m-d');
            $antig=rank05_antiguedad_corte($fechaAlta,$corteAntig);
            $dispBase=rank05_disponibilidad_seat($metaBase);
            $dispActual=rank05_disponibilidad_seat($metaActual);

            $matrix[$lid.'|'.$coachPos.'|'.$v]=[
                'vendedor'=>$nombre,
                'folio_empleado'=>$v==='SIN_VENDEDOR'?'':$v,
                'fecha_alta'=>$fechaAlta,
                'antiguedad'=>$antig['texto'],
                'antiguedad_meses'=>$antig['meses'],
                'status_base'=>(string)($metaBase['status']??''),
                'status_actual'=>(string)($metaActual['status']??''),
                'estado_hc_base'=>(string)($metaBase['estado_hc']??'ACTIVO'),
                'estado_hc_actual'=>(string)($metaActual['estado_hc']??'ACTIVO'),
                'hc_total_base'=>(int)($metaBase['hc_total']??0),
                'hc_total_actual'=>(int)($metaActual['hc_total']??0),
                'hc_operativo_base'=>!empty($dispBase['operativo'])?1:0,
                'hc_operativo_actual'=>!empty($dispActual['operativo'])?1:0,
                'dias_operativos_base'=>(int)($dispBase['dias_disponibles']??0),
                'dias_operativos_actual'=>(int)($dispActual['dias_disponibles']??0),
                'dias_standby_base'=>(int)($dispBase['dias_standby']??0),
                'dias_standby_actual'=>(int)($dispActual['dias_standby']??0),
                'dias_incapacidad_base'=>(int)($dispBase['dias_incapacidad']??0),
                'dias_incapacidad_actual'=>(int)($dispActual['dias_incapacidad']??0),
                'pct_incapacidad_base'=>(float)($dispBase['pct_incapacidad']??0),
                'pct_incapacidad_actual'=>(float)($dispActual['pct_incapacidad']??0),
                'pct_standby_base'=>(float)($dispBase['pct_standby']??0),
                'pct_standby_actual'=>(float)($dispActual['pct_standby']??0),
                'elegible_hc_sin_ins_base'=>!empty($dispBase['elegible_hc_sin_ins']),
                'elegible_hc_sin_ins_actual'=>!empty($dispActual['elegible_hc_sin_ins']),
                'motivo_exclusion_hc_sin_ins_base'=>(string)($dispBase['motivo_exclusion_hc_sin_ins']??''),
                'motivo_exclusion_hc_sin_ins_actual'=>(string)($dispActual['motivo_exclusion_hc_sin_ins']??''),
                'disponibilidad_fuente_base'=>(string)($dispBase['fuente']??'HC'),
                'disponibilidad_fuente_actual'=>(string)($dispActual['fuente']??'HC'),
                'standby_eventos_base'=>array_values($dispBase['eventos']??[]),
                'standby_eventos_actual'=>array_values($dispActual['eventos']??[]),
                'ins_base'=>$vcts['base'],'ins_actual'=>$vcts['actual'],
                'total'=>$vcts['base']+$vcts['actual'],
                'doble_play'=>0,'triple_play'=>0,'residencial'=>0,'negocios'=>0,
            ];
        }
        uasort($matrix,static fn($a,$b)=>($b['ins_actual']<=>$a['ins_actual']) ?: strcmp($a['vendedor'],$b['vendedor']));
    }
    // Prueba independiente del indicador HC: cuentas únicas y conservación exacta de jerarquía.
    $verifica=function(array $eventos,string $lado) use ($catalogo): void {
        $keys=[];$leaders=[];$coaches=[];$vendedores=[];
        foreach ($eventos as $ev) {
            $cuenta=(string)($ev['cuenta']??'');
            if ($cuenta==='' || isset($keys[$cuenta])) throw new LogicException('Cuenta ausente o duplicada en '.$lado);
            $keys[$cuenta]=true;
            $lid=(string)($ev['lider_id']??'SIN_LIDER');
            $co=(string)($ev['coach_id']??'SIN_COACH');
            $ve=(string)($ev['vendedor_id']??'SIN_VENDEDOR');
            $leaders[$lid]=($leaders[$lid]??0)+1;
            $coaches[$lid.'|'.$co]=($coaches[$lid.'|'.$co]??0)+1;
            $vendedores[$lid.'|'.$co.'|'.$ve]=($vendedores[$lid.'|'.$co.'|'.$ve]??0)+1;
        }
        if (array_sum($leaders)!==count($keys) || array_sum($coaches)!==count($keys) || array_sum($vendedores)!==count($keys)) throw new LogicException('Discrepancia jerárquica en '.$lado);
    };
    $verifica($base,'BASE');$verifica($actual,'ACTUAL');
    if ($view==='lideres' && (array_sum(array_column($rows,'ins_sem_base'))!==count($base) || array_sum(array_column($rows,'ins_sem_actual'))!==count($actual))) {
        throw new LogicException('Ranking líder no conserva universo motor');
    }
    if ($view==='coaches') {
        if (array_sum(array_column($rows,'ins_sem_base'))!==rank05_num_cuentas($base,$seleccion) || array_sum(array_column($rows,'ins_sem_actual'))!==rank05_num_cuentas($actual,$seleccion)) throw new LogicException('Ranking coach no conserva universo líder');
    }
    if ($view==='vendedores') {
        if (array_sum(array_column($matrix,'ins_base'))!==rank05_num_cuentas($base,$seleccion,$coachPos) || array_sum(array_column($matrix,'ins_actual'))!==rank05_num_cuentas($actual,$seleccion,$coachPos)) throw new LogicException('Ranking vendedor no conserva universo coach');
    }
    return ['rows'=>$rows,'matrix'=>$matrix,'total_base'=>count($base),'total_actual'=>count($actual),'resumen_equipo_actual'=>$resumenEquipoActual];
}

$query_error = '';
$rows = [];
$ventas_hist = [];

if ($view === 'lideres') {
$sql = "
WITH {$lideres_cte},
coaches_lider AS (
    SELECT DISTINCT
        la.distrito_reporte AS distrito,
        la.distrito_hc,
        la.lider_hc AS lider,
        la.lider_instalaciones AS lider_instalaciones,
        h.nombre_colaborador AS coach,
        h.id_posicion AS coach_pos,
        CASE
            WHEN h.nombre_colaborador = 'VACANTE'
                THEN CONCAT(la.distrito_reporte, '|', la.lider_hc, '|VACANTE|', h.id_posicion)
            ELSE CONCAT(la.distrito_reporte, '|', la.lider_hc, '|', UPPER(TRIM(h.nombre_colaborador)))
        END AS coach_key,
        h.semana,
        h.anio
    FROM lideres_activos la
    INNER JOIN hc h
        ON (
            h.nombre_linea_reporte = la.lider_hc
            OR (la.lider_pos IS NOT NULL AND la.lider_pos <> '' AND h.posicion_lr = la.lider_pos)
       )
       AND h.distrito = la.distrito_hc
       AND (
            (h.anio = {$hc_anio_base} AND h.semana = {$hc_semana_base})
         OR (h.anio = {$hc_anio_actual} AND h.semana = {$hc_semana_actual})
       )
       AND h.puesto_lr LIKE '%LIDER%'
),
vendedores AS (
    SELECT DISTINCT
        c.distrito,
        c.lider,
        c.coach_key,
        h.numero_talento_gs AS folio_empleado,
        COALESCE(NULLIF(hic.numero_talento_nuevo,''), NULLIF(hic.numero_talento_anterior,''), h.numero_talento_gs) AS folio_unificado,
        hic.numero_talento_anterior AS folio_anterior,
        hic.numero_talento_nuevo AS folio_nuevo,
        COALESCE(NULLIF(hic.id_posicion_nueva,''), NULLIF(hic.id_posicion_anterior,''), h.id_posicion) AS id_posicion_unificado,
        h.nombre_colaborador,
        h.id_posicion,
        h.posicion_lr,
        h.semana,
        h.anio
    FROM coaches_lider c
    INNER JOIN hc h
        ON (
            (
                c.coach <> 'VACANTE'
                AND (
                    h.nombre_linea_reporte = c.coach
                    OR h.posicion_lr = c.coach_pos
                    OR EXISTS (
                        SELECT 1
                        FROM historial_identidad_colaborador hicc
                        WHERE (
                                h.posicion_lr = hicc.id_posicion_anterior
                             OR h.posicion_lr = hicc.id_posicion_nueva
                        )
                          AND (
                                c.coach_pos = hicc.id_posicion_anterior
                             OR c.coach_pos = hicc.id_posicion_nueva
                             OR UPPER(TRIM(hicc.nombre_colaborador)) = UPPER(TRIM(c.coach))
                          )
                    )
                )
            )
            OR
            (
                c.coach = 'VACANTE'
                AND (
                    h.posicion_lr = c.coach_pos
                    OR EXISTS (
                        SELECT 1
                        FROM historial_identidad_colaborador hicv
                        WHERE (c.coach_pos = hicv.id_posicion_anterior OR c.coach_pos = hicv.id_posicion_nueva)
                          AND (h.posicion_lr = hicv.id_posicion_anterior OR h.posicion_lr = hicv.id_posicion_nueva)
                    )
                )
            )
        )
       AND h.distrito = c.distrito_hc
       AND h.semana = c.semana
       AND h.anio = c.anio
       AND h.puesto_lr LIKE '%COACH%'
    LEFT JOIN historial_identidad_colaborador hic
        ON (
            h.numero_talento_gs = hic.numero_talento_anterior
            OR h.numero_talento_gs = hic.numero_talento_nuevo
            OR h.id_posicion = hic.id_posicion_anterior
            OR h.id_posicion = hic.id_posicion_nueva
        )
       AND (
            hic.nombre_colaborador IS NULL
            OR hic.nombre_colaborador = ''
            OR UPPER(TRIM(hic.nombre_colaborador)) = UPPER(TRIM(h.nombre_colaborador))
        )
),
coaches_match AS (
    SELECT
        distrito,
        distrito_hc,
        lider,
        lider_instalaciones,
        coach,
        MAX(coach_pos) AS coach_pos,
        coach_key
    FROM coaches_lider
    GROUP BY distrito, distrito_hc, lider, lider_instalaciones, coach, coach_key
),
install_base AS (
    SELECT
        la.distrito_reporte AS distrito,
        la.lider_hc AS lider,
        UPPER(TRIM(i.coach)) AS coach_inst,
        COUNT(DISTINCT i.cuenta) AS ins_sem_base
    FROM lideres_activos la
    INNER JOIN instalaciones i
        ON i.lider = la.lider_instalaciones
       AND {$cond_i_base}
    GROUP BY la.distrito_reporte, la.lider_hc, UPPER(TRIM(i.coach))
),
install_actual AS (
    SELECT
        la.distrito_reporte AS distrito,
        la.lider_hc AS lider,
        UPPER(TRIM(i.coach)) AS coach_inst,
        COUNT(DISTINCT i.cuenta) AS ins_sem_actual
    FROM lideres_activos la
    INNER JOIN instalaciones i
        ON i.lider = la.lider_instalaciones
       AND {$cond_i_actual}
    GROUP BY la.distrito_reporte, la.lider_hc, UPPER(TRIM(i.coach))
),
ventas_base AS (
    SELECT c.coach_key, SUM(ib.ins_sem_base) AS ins_sem_base
    FROM coaches_match c
    INNER JOIN install_base ib
        ON ib.distrito = c.distrito
       AND ib.lider = c.lider
       AND (
            ib.coach_inst = UPPER(TRIM(c.coach))
            OR (ib.coach_inst LIKE CONCAT('%', SUBSTRING_INDEX(UPPER(TRIM(c.coach)), ' ', 1), '%')
                AND ib.coach_inst LIKE CONCAT('%', SUBSTRING_INDEX(UPPER(TRIM(c.coach)), ' ', -1), '%'))
            OR (ib.coach_inst LIKE CONCAT('%', SUBSTRING_INDEX(UPPER(TRIM(c.coach)), ' ', 2), '%')
                AND ib.coach_inst LIKE CONCAT('%', SUBSTRING_INDEX(UPPER(TRIM(c.coach)), ' ', -2), '%'))
       )
    GROUP BY c.coach_key
),
ventas_actual AS (
    SELECT c.coach_key, SUM(ia.ins_sem_actual) AS ins_sem_actual
    FROM coaches_match c
    INNER JOIN install_actual ia
        ON ia.distrito = c.distrito
       AND ia.lider = c.lider
       AND (
            ia.coach_inst = UPPER(TRIM(c.coach))
            OR (ia.coach_inst LIKE CONCAT('%', SUBSTRING_INDEX(UPPER(TRIM(c.coach)), ' ', 1), '%')
                AND ia.coach_inst LIKE CONCAT('%', SUBSTRING_INDEX(UPPER(TRIM(c.coach)), ' ', -1), '%'))
            OR (ia.coach_inst LIKE CONCAT('%', SUBSTRING_INDEX(UPPER(TRIM(c.coach)), ' ', 2), '%')
                AND ia.coach_inst LIKE CONCAT('%', SUBSTRING_INDEX(UPPER(TRIM(c.coach)), ' ', -2), '%'))
       )
    GROUP BY c.coach_key
),
inst_folio_base AS (
    SELECT folio_empleado, COUNT(DISTINCT cuenta) AS ins_cnt
    FROM instalaciones i
    WHERE {$cond_i_base}
      AND folio_empleado IS NOT NULL AND folio_empleado <> ''
    GROUP BY folio_empleado
),
inst_folio_actual AS (
    SELECT folio_empleado, COUNT(DISTINCT cuenta) AS ins_cnt
    FROM instalaciones i
    WHERE {$cond_i_actual}
      AND folio_empleado IS NOT NULL AND folio_empleado <> ''
    GROUP BY folio_empleado
),
ventas_base_hc AS (
    SELECT v.coach_key,
           SUM(GREATEST(COALESCE(fb1.ins_cnt,0),COALESCE(fb2.ins_cnt,0),COALESCE(fb3.ins_cnt,0),COALESCE(fb4.ins_cnt,0))) AS ins_sem_base_hc
    FROM vendedores v
    LEFT JOIN inst_folio_base fb1 ON fb1.folio_empleado=v.folio_empleado
    LEFT JOIN inst_folio_base fb2 ON fb2.folio_empleado=v.folio_unificado
    LEFT JOIN inst_folio_base fb3 ON fb3.folio_empleado=v.folio_anterior
    LEFT JOIN inst_folio_base fb4 ON fb4.folio_empleado=v.folio_nuevo
    WHERE v.anio={$hc_anio_base} AND v.semana={$hc_semana_base}
      AND v.folio_empleado <> 'VACANTE' AND v.nombre_colaborador <> 'VACANTE'
    GROUP BY v.coach_key
),
ventas_actual_hc AS (
    SELECT v.coach_key,
           SUM(GREATEST(COALESCE(fa1.ins_cnt,0),COALESCE(fa2.ins_cnt,0),COALESCE(fa3.ins_cnt,0),COALESCE(fa4.ins_cnt,0))) AS ins_sem_actual_hc
    FROM vendedores v
    LEFT JOIN inst_folio_actual fa1 ON fa1.folio_empleado=v.folio_empleado
    LEFT JOIN inst_folio_actual fa2 ON fa2.folio_empleado=v.folio_unificado
    LEFT JOIN inst_folio_actual fa3 ON fa3.folio_empleado=v.folio_anterior
    LEFT JOIN inst_folio_actual fa4 ON fa4.folio_empleado=v.folio_nuevo
    WHERE v.anio={$hc_anio_actual} AND v.semana={$hc_semana_actual}
      AND v.folio_empleado <> 'VACANTE' AND v.nombre_colaborador <> 'VACANTE'
    GROUP BY v.coach_key
),
ventas_lider AS (
    SELECT
        la.distrito_reporte AS distrito,
        la.lider_hc AS entidad,
        la.lider_hc AS lider,
        COALESCE(SUM({$venta_base_expr}),0) AS ins_sem_base,
        COALESCE(SUM({$venta_actual_expr}),0) AS ins_sem_actual
    FROM lideres_activos la
    LEFT JOIN coaches_match c
      ON c.distrito=la.distrito_reporte AND c.lider=la.lider_hc
    LEFT JOIN ventas_base vb ON vb.coach_key=c.coach_key
    LEFT JOIN ventas_actual va ON va.coach_key=c.coach_key
    LEFT JOIN ventas_base_hc vbh ON vbh.coach_key=c.coach_key
    LEFT JOIN ventas_actual_hc vah ON vah.coach_key=c.coach_key
    GROUP BY la.distrito_reporte, la.lider_hc
),
hc_resumen AS (
    SELECT
        v.distrito,
        v.lider,
        COUNT(DISTINCT CASE WHEN v.anio={$hc_anio_base} AND v.semana={$hc_semana_base} AND v.folio_empleado <> 'VACANTE' AND v.nombre_colaborador <> 'VACANTE' THEN v.folio_unificado END) AS hc_activo_base,
        COUNT(DISTINCT CASE WHEN v.anio={$hc_anio_actual} AND v.semana={$hc_semana_actual} AND v.folio_empleado <> 'VACANTE' AND v.nombre_colaborador <> 'VACANTE' THEN v.folio_unificado END) AS hc_activo_actual,
        COUNT(DISTINCT CASE WHEN v.anio={$hc_anio_base} AND v.semana={$hc_semana_base} AND (v.folio_empleado='VACANTE' OR v.nombre_colaborador='VACANTE') THEN v.id_posicion END) AS vacante_base,
        COUNT(DISTINCT CASE WHEN v.anio={$hc_anio_actual} AND v.semana={$hc_semana_actual} AND (v.folio_empleado='VACANTE' OR v.nombre_colaborador='VACANTE') THEN v.id_posicion END) AS vacante_actual,
        COUNT(DISTINCT CASE WHEN v.anio={$hc_anio_base} AND v.semana={$hc_semana_base} AND v.folio_empleado <> 'VACANTE' AND v.nombre_colaborador <> 'VACANTE' AND ibase.folio_empleado IS NOT NULL THEN v.folio_unificado END) AS hc_con_ins_base,
        COUNT(DISTINCT CASE WHEN v.anio={$hc_anio_actual} AND v.semana={$hc_semana_actual} AND v.folio_empleado <> 'VACANTE' AND v.nombre_colaborador <> 'VACANTE' AND iactual.folio_empleado IS NOT NULL THEN v.folio_unificado END) AS hc_con_ins_actual
    FROM vendedores v
    LEFT JOIN instalaciones ibase ON (ibase.folio_empleado = v.folio_empleado OR ibase.folio_empleado = v.folio_unificado OR ibase.folio_empleado = v.folio_anterior OR ibase.folio_empleado = v.folio_nuevo) AND {$cond_ibase}
    LEFT JOIN instalaciones iactual ON (iactual.folio_empleado = v.folio_empleado OR iactual.folio_empleado = v.folio_unificado OR iactual.folio_empleado = v.folio_anterior OR iactual.folio_empleado = v.folio_nuevo) AND {$cond_iactual}
    GROUP BY v.distrito, v.lider
)
SELECT
    vl.distrito,
    vl.entidad,
    vl.lider,
    '' AS coach,
    '' AS coach_pos,
    '' AS folio_empleado,
    vl.ins_sem_base,
    vl.ins_sem_actual,
    vl.ins_sem_actual - vl.ins_sem_base AS dif,
    ROUND(((vl.ins_sem_actual - vl.ins_sem_base) / NULLIF(vl.ins_sem_base,0)) * 100,0) AS pct_dif,
    COALESCE(h.hc_activo_base,0) AS hc_activo_base,
    COALESCE(h.hc_activo_actual,0) AS hc_activo_actual,
    COALESCE(h.hc_con_ins_base,0) AS hc_con_ins_base,
    COALESCE(h.hc_con_ins_actual,0) AS hc_con_ins_actual,
    COALESCE(h.hc_activo_base,0) - COALESCE(h.hc_con_ins_base,0) AS hc_sin_venta_base,
    COALESCE(h.hc_activo_actual,0) - COALESCE(h.hc_con_ins_actual,0) AS hc_sin_venta_actual,
    ROUND(((COALESCE(h.hc_activo_base,0) - COALESCE(h.hc_con_ins_base,0)) / NULLIF(h.hc_activo_base,0)) * 100,0) AS pct_hc_sin_ins_base,
    ROUND(((COALESCE(h.hc_activo_actual,0) - COALESCE(h.hc_con_ins_actual,0)) / NULLIF(h.hc_activo_actual,0)) * 100,0) AS pct_hc_sin_ins_actual,
    ROUND(vl.ins_sem_base / NULLIF(h.hc_activo_base * {$dias_habiles_base},0),2) AS prod_base,
    ROUND(vl.ins_sem_actual / NULLIF(h.hc_activo_actual * {$dias_habiles_actual},0),2) AS prod_actual,
    COALESCE(h.hc_activo_base,0) AS activo_base,
    COALESCE(h.vacante_base,0) AS vacante_base,
    COALESCE(h.hc_activo_base,0) + COALESCE(h.vacante_base,0) AS hc_total_base,
    COALESCE(h.hc_activo_actual,0) AS activo_actual,
    COALESCE(h.vacante_actual,0) AS vacante_actual,
    COALESCE(h.hc_activo_actual,0) + COALESCE(h.vacante_actual,0) AS hc_total_actual
FROM ventas_lider vl
LEFT JOIN hc_resumen h ON vl.distrito = h.distrito AND vl.lider = h.lider
ORDER BY prod_actual DESC, ins_sem_actual DESC, entidad ASC
";
} elseif ($view === 'ranking_coach') {

/*
 * FIX performance Ranking Coach mensual
 * -------------------------------------
 * El 504 se provocaba porque la vista global Ranking Coach hacía matching flexible
 * directamente contra instalaciones por cada coach/vendedor, y en mensual el set crece.
 *
 * Ajuste:
 * 1) Pre-agrega instalaciones por líder/coach y por folio en CTEs pequeños.
 * 2) Después cruza contra HC/historial_identidad_colaborador.
 * 3) Mantiene fallback por folio de vendedores cuando el match por nombre de coach viene en cero.
 */
$sql = "
WITH {$lideres_cte},
coaches_raw AS (
    SELECT DISTINCT
        la.distrito_reporte AS distrito,
        la.distrito_hc,
        la.lider_hc AS lider,
        la.lider_instalaciones AS lider_instalaciones,
        h.nombre_colaborador AS coach,
        h.id_posicion AS coach_pos,
        CASE
            WHEN h.nombre_colaborador = 'VACANTE'
                THEN CONCAT(la.distrito_reporte, '|', la.lider_hc, '|VACANTE|', h.id_posicion)
            ELSE CONCAT(la.distrito_reporte, '|', la.lider_hc, '|', UPPER(TRIM(h.nombre_colaborador)))
        END AS coach_key,
        h.semana,
        h.anio
    FROM lideres_activos la
    INNER JOIN hc h
        ON (
            h.nombre_linea_reporte = la.lider_hc
            OR (la.lider_pos IS NOT NULL AND la.lider_pos <> '' AND h.posicion_lr = la.lider_pos)
       )
       AND h.distrito = la.distrito_hc
       AND (
            (h.anio = {$hc_anio_base} AND h.semana = {$hc_semana_base})
         OR (h.anio = {$hc_anio_actual} AND h.semana = {$hc_semana_actual})
       )
       AND h.puesto_lr LIKE '%LIDER%'
),
coaches_base AS (
    SELECT
        distrito,
        distrito_hc,
        lider,
        lider_instalaciones,
        coach,
        MAX(coach_pos) AS coach_pos,
        coach_key
    FROM coaches_raw
    GROUP BY distrito, distrito_hc, lider, lider_instalaciones, coach, coach_key
),
vendedores AS (
    SELECT DISTINCT
        c.distrito,
        c.distrito_hc,
        c.lider,
        c.coach,
        c.coach_pos,
        c.coach_key,
        h.numero_talento_gs AS folio_empleado,
        COALESCE(NULLIF(hic.numero_talento_nuevo,''), NULLIF(hic.numero_talento_anterior,''), h.numero_talento_gs) AS folio_unificado,
        hic.numero_talento_anterior AS folio_anterior,
        hic.numero_talento_nuevo AS folio_nuevo,
        COALESCE(NULLIF(hic.id_posicion_nueva,''), NULLIF(hic.id_posicion_anterior,''), h.id_posicion) AS id_posicion_unificado,
        h.nombre_colaborador,
        h.id_posicion,
        h.posicion_lr,
        h.semana,
        h.anio
    FROM coaches_raw c
    INNER JOIN hc h
        ON (
            (
                c.coach <> 'VACANTE'
                AND (
                    h.nombre_linea_reporte = c.coach
                    OR h.posicion_lr = c.coach_pos
                    OR EXISTS (
                        SELECT 1
                        FROM historial_identidad_colaborador hicc
                        WHERE (
                                h.posicion_lr = hicc.id_posicion_anterior
                             OR h.posicion_lr = hicc.id_posicion_nueva
                        )
                          AND (
                                c.coach_pos = hicc.id_posicion_anterior
                             OR c.coach_pos = hicc.id_posicion_nueva
                             OR UPPER(TRIM(hicc.nombre_colaborador)) = UPPER(TRIM(c.coach))
                          )
                    )
                )
            )
            OR
            (
                c.coach = 'VACANTE'
                AND (
                    h.posicion_lr = c.coach_pos
                    OR EXISTS (
                        SELECT 1
                        FROM historial_identidad_colaborador hicv
                        WHERE (c.coach_pos = hicv.id_posicion_anterior OR c.coach_pos = hicv.id_posicion_nueva)
                          AND (h.posicion_lr = hicv.id_posicion_anterior OR h.posicion_lr = hicv.id_posicion_nueva)
                    )
                )
            )
        )
       AND h.distrito = c.distrito_hc
       AND h.semana = c.semana
       AND h.anio = c.anio
       AND h.puesto_lr LIKE '%COACH%'
    LEFT JOIN historial_identidad_colaborador hic
        ON (
            h.numero_talento_gs = hic.numero_talento_anterior
            OR h.numero_talento_gs = hic.numero_talento_nuevo
            OR h.id_posicion = hic.id_posicion_anterior
            OR h.id_posicion = hic.id_posicion_nueva
        )
       AND (
            hic.nombre_colaborador IS NULL
            OR hic.nombre_colaborador = ''
            OR UPPER(TRIM(hic.nombre_colaborador)) = UPPER(TRIM(h.nombre_colaborador))
        )
),
install_base AS (
    SELECT
        la.distrito_reporte AS distrito,
        la.lider_hc AS lider,
        UPPER(TRIM(i.coach)) AS coach_inst,
        COUNT(DISTINCT i.cuenta) AS ins_sem_base
    FROM lideres_activos la
    INNER JOIN instalaciones i
        ON i.lider = la.lider_instalaciones
       AND {$cond_i_base}
    GROUP BY la.distrito_reporte, la.lider_hc, UPPER(TRIM(i.coach))
),
install_actual AS (
    SELECT
        la.distrito_reporte AS distrito,
        la.lider_hc AS lider,
        UPPER(TRIM(i.coach)) AS coach_inst,
        COUNT(DISTINCT i.cuenta) AS ins_sem_actual
    FROM lideres_activos la
    INNER JOIN instalaciones i
        ON i.lider = la.lider_instalaciones
       AND {$cond_i_actual}
    GROUP BY la.distrito_reporte, la.lider_hc, UPPER(TRIM(i.coach))
),
ventas_base AS (
    SELECT
        c.coach_key,
        SUM(ib.ins_sem_base) AS ins_sem_base
    FROM coaches_base c
    INNER JOIN install_base ib
        ON ib.distrito = c.distrito
       AND ib.lider = c.lider
       AND (
            ib.coach_inst = UPPER(TRIM(c.coach))
            OR (
                ib.coach_inst LIKE CONCAT('%', SUBSTRING_INDEX(UPPER(TRIM(c.coach)), ' ', 1), '%')
                AND ib.coach_inst LIKE CONCAT('%', SUBSTRING_INDEX(UPPER(TRIM(c.coach)), ' ', -1), '%')
            )
            OR (
                ib.coach_inst LIKE CONCAT('%', SUBSTRING_INDEX(UPPER(TRIM(c.coach)), ' ', 2), '%')
                AND ib.coach_inst LIKE CONCAT('%', SUBSTRING_INDEX(UPPER(TRIM(c.coach)), ' ', -2), '%')
            )
       )
    GROUP BY c.coach_key
),
ventas_actual AS (
    SELECT
        c.coach_key,
        SUM(ia.ins_sem_actual) AS ins_sem_actual
    FROM coaches_base c
    INNER JOIN install_actual ia
        ON ia.distrito = c.distrito
       AND ia.lider = c.lider
       AND (
            ia.coach_inst = UPPER(TRIM(c.coach))
            OR (
                ia.coach_inst LIKE CONCAT('%', SUBSTRING_INDEX(UPPER(TRIM(c.coach)), ' ', 1), '%')
                AND ia.coach_inst LIKE CONCAT('%', SUBSTRING_INDEX(UPPER(TRIM(c.coach)), ' ', -1), '%')
            )
            OR (
                ia.coach_inst LIKE CONCAT('%', SUBSTRING_INDEX(UPPER(TRIM(c.coach)), ' ', 2), '%')
                AND ia.coach_inst LIKE CONCAT('%', SUBSTRING_INDEX(UPPER(TRIM(c.coach)), ' ', -2), '%')
            )
       )
    GROUP BY c.coach_key
),
inst_folio_base AS (
    SELECT
        folio_empleado,
        COUNT(DISTINCT cuenta) AS ins_cnt
    FROM instalaciones i
    WHERE {$cond_i_base}
      AND folio_empleado IS NOT NULL
      AND folio_empleado <> ''
    GROUP BY folio_empleado
),
inst_folio_actual AS (
    SELECT
        folio_empleado,
        COUNT(DISTINCT cuenta) AS ins_cnt
    FROM instalaciones i
    WHERE {$cond_i_actual}
      AND folio_empleado IS NOT NULL
      AND folio_empleado <> ''
    GROUP BY folio_empleado
),
ventas_base_hc AS (
    SELECT
        v.coach_key,
        SUM(GREATEST(
            COALESCE(fb1.ins_cnt,0),
            COALESCE(fb2.ins_cnt,0),
            COALESCE(fb3.ins_cnt,0),
            COALESCE(fb4.ins_cnt,0)
        )) AS ins_sem_base_hc
    FROM vendedores v
    LEFT JOIN inst_folio_base fb1 ON fb1.folio_empleado = v.folio_empleado
    LEFT JOIN inst_folio_base fb2 ON fb2.folio_empleado = v.folio_unificado
    LEFT JOIN inst_folio_base fb3 ON fb3.folio_empleado = v.folio_anterior
    LEFT JOIN inst_folio_base fb4 ON fb4.folio_empleado = v.folio_nuevo
    WHERE v.anio={$hc_anio_base}
      AND v.semana={$hc_semana_base}
      AND v.folio_empleado <> 'VACANTE'
      AND v.nombre_colaborador <> 'VACANTE'
    GROUP BY v.coach_key
),
ventas_actual_hc AS (
    SELECT
        v.coach_key,
        SUM(GREATEST(
            COALESCE(fa1.ins_cnt,0),
            COALESCE(fa2.ins_cnt,0),
            COALESCE(fa3.ins_cnt,0),
            COALESCE(fa4.ins_cnt,0)
        )) AS ins_sem_actual_hc
    FROM vendedores v
    LEFT JOIN inst_folio_actual fa1 ON fa1.folio_empleado = v.folio_empleado
    LEFT JOIN inst_folio_actual fa2 ON fa2.folio_empleado = v.folio_unificado
    LEFT JOIN inst_folio_actual fa3 ON fa3.folio_empleado = v.folio_anterior
    LEFT JOIN inst_folio_actual fa4 ON fa4.folio_empleado = v.folio_nuevo
    WHERE v.anio={$hc_anio_actual}
      AND v.semana={$hc_semana_actual}
      AND v.folio_empleado <> 'VACANTE'
      AND v.nombre_colaborador <> 'VACANTE'
    GROUP BY v.coach_key
),
hc_resumen AS (
    SELECT
        c.distrito,
        c.lider,
        c.coach AS entidad,
        c.coach,
        c.coach_pos,
        c.coach_key,
        COUNT(DISTINCT CASE WHEN v.anio={$hc_anio_base} AND v.semana={$hc_semana_base} AND v.folio_empleado <> 'VACANTE' AND v.nombre_colaborador <> 'VACANTE' THEN v.folio_unificado END) AS hc_activo_base,
        COUNT(DISTINCT CASE WHEN v.anio={$hc_anio_actual} AND v.semana={$hc_semana_actual} AND v.folio_empleado <> 'VACANTE' AND v.nombre_colaborador <> 'VACANTE' THEN v.folio_unificado END) AS hc_activo_actual,
        COUNT(DISTINCT CASE WHEN v.anio={$hc_anio_base} AND v.semana={$hc_semana_base} AND (v.folio_empleado='VACANTE' OR v.nombre_colaborador='VACANTE') THEN v.id_posicion END) AS vacante_base,
        COUNT(DISTINCT CASE WHEN v.anio={$hc_anio_actual} AND v.semana={$hc_semana_actual} AND (v.folio_empleado='VACANTE' OR v.nombre_colaborador='VACANTE') THEN v.id_posicion END) AS vacante_actual,
        COUNT(DISTINCT CASE
            WHEN v.anio={$hc_anio_base}
             AND v.semana={$hc_semana_base}
             AND v.folio_empleado <> 'VACANTE'
             AND v.nombre_colaborador <> 'VACANTE'
             AND GREATEST(COALESCE(fb1.ins_cnt,0), COALESCE(fb2.ins_cnt,0), COALESCE(fb3.ins_cnt,0), COALESCE(fb4.ins_cnt,0)) > 0
            THEN v.folio_unificado END
        ) AS hc_con_ins_base,
        COUNT(DISTINCT CASE
            WHEN v.anio={$hc_anio_actual}
             AND v.semana={$hc_semana_actual}
             AND v.folio_empleado <> 'VACANTE'
             AND v.nombre_colaborador <> 'VACANTE'
             AND GREATEST(COALESCE(fa1.ins_cnt,0), COALESCE(fa2.ins_cnt,0), COALESCE(fa3.ins_cnt,0), COALESCE(fa4.ins_cnt,0)) > 0
            THEN v.folio_unificado END
        ) AS hc_con_ins_actual
    FROM coaches_base c
    LEFT JOIN vendedores v
        ON c.coach_key = v.coach_key
    LEFT JOIN inst_folio_base fb1 ON fb1.folio_empleado = v.folio_empleado
    LEFT JOIN inst_folio_base fb2 ON fb2.folio_empleado = v.folio_unificado
    LEFT JOIN inst_folio_base fb3 ON fb3.folio_empleado = v.folio_anterior
    LEFT JOIN inst_folio_base fb4 ON fb4.folio_empleado = v.folio_nuevo
    LEFT JOIN inst_folio_actual fa1 ON fa1.folio_empleado = v.folio_empleado
    LEFT JOIN inst_folio_actual fa2 ON fa2.folio_empleado = v.folio_unificado
    LEFT JOIN inst_folio_actual fa3 ON fa3.folio_empleado = v.folio_anterior
    LEFT JOIN inst_folio_actual fa4 ON fa4.folio_empleado = v.folio_nuevo
    GROUP BY c.distrito, c.lider, c.coach, c.coach_key
)
SELECT
    h.distrito,
    h.entidad,
    h.lider,
    h.coach,
    h.coach_pos,
    '' AS folio_empleado,
    {$venta_base_expr} AS ins_sem_base,
    {$venta_actual_expr} AS ins_sem_actual,
    {$venta_actual_expr} - {$venta_base_expr} AS dif,
    ROUND((({$venta_actual_expr} - {$venta_base_expr}) / NULLIF({$venta_base_expr},0)) * 100,0) AS pct_dif,
    h.hc_activo_base,
    h.hc_activo_actual,
    h.hc_con_ins_base,
    h.hc_con_ins_actual,
    h.hc_activo_base - h.hc_con_ins_base AS hc_sin_venta_base,
    h.hc_activo_actual - h.hc_con_ins_actual AS hc_sin_venta_actual,
    ROUND(((h.hc_activo_base - h.hc_con_ins_base) / NULLIF(h.hc_activo_base,0)) * 100,0) AS pct_hc_sin_ins_base,
    ROUND(((h.hc_activo_actual - h.hc_con_ins_actual) / NULLIF(h.hc_activo_actual,0)) * 100,0) AS pct_hc_sin_ins_actual,
    ROUND({$venta_base_expr} / NULLIF(h.hc_activo_base * {$dias_habiles_base},0),2) AS prod_base,
    ROUND({$venta_actual_expr} / NULLIF(h.hc_activo_actual * {$dias_habiles_actual},0),2) AS prod_actual,
    h.hc_activo_base AS activo_base,
    h.vacante_base,
    h.hc_activo_base + h.vacante_base AS hc_total_base,
    h.hc_activo_actual AS activo_actual,
    h.vacante_actual,
    h.hc_activo_actual + h.vacante_actual AS hc_total_actual
FROM hc_resumen h
LEFT JOIN ventas_base vb ON h.coach_key = vb.coach_key
LEFT JOIN ventas_actual va ON h.coach_key = va.coach_key
LEFT JOIN ventas_base_hc vbh ON h.coach_key = vbh.coach_key
LEFT JOIN ventas_actual_hc vah ON h.coach_key = vah.coach_key
WHERE
       {$venta_base_expr} > 0
    OR {$venta_actual_expr} > 0
    OR COALESCE(h.hc_activo_base + h.vacante_base,0) > 0
    OR COALESCE(h.hc_activo_actual + h.vacante_actual,0) > 0
ORDER BY prod_actual DESC, ins_sem_actual DESC, entidad ASC
";
} elseif ($view === 'coaches') {
/*
 * Historial de atribución v1.1 - Evento primero + continuidad Mercy/Jovany.
 * Diagnostico SEM40: 50 cuentas Mercy/Jovany, 84 Maria Jose; todas coach unico.
 * Coach del evento prevalece; HC/HIC solo resuelve coach vacio de manera UNIVOCA.
 * Nunca se calcula NO IDENTIFICADO por diferencia de totales.
 * Identidad plaza 1739397: Jovany + Mercy (ambos nombres del evento).
 * Esta regla se mantiene limitada a view=coaches y exige conciliación con HC.
 */
$cond_ibase_hc_exists = str_replace('ibase.', 'ix.', $cond_ibase);
$cond_iactual_hc_exists = str_replace('iactual.', 'ix.', $cond_iactual);
$sql = "
WITH {$lideres_cte},
selected_lider AS (
    SELECT * FROM lideres_activos
    WHERE (distrito_reporte = '{$distrito_sql}' OR distrito_hc = '{$distrito_hc_sql}')
      AND lider_hc = '{$lider_sql}'
),
coaches_base AS (
    SELECT DISTINCT
        la.distrito_reporte AS distrito,
        la.distrito_hc,
        la.lider_hc AS lider,
        la.lider_instalaciones AS lider_instalaciones,
        h.nombre_colaborador AS coach,
        h.id_posicion AS coach_pos,
        CASE
            WHEN h.nombre_colaborador = 'VACANTE'
                THEN CONCAT('VACANTE|', h.id_posicion)
            ELSE UPPER(TRIM(h.nombre_colaborador))
        END AS coach_key,
        h.semana,
        h.anio
    FROM selected_lider la
    INNER JOIN hc h
        ON (
            h.nombre_linea_reporte = la.lider_hc
            OR (la.lider_pos IS NOT NULL AND la.lider_pos <> '' AND h.posicion_lr = la.lider_pos)
       )
       AND h.distrito = la.distrito_hc
       AND (
            (h.anio = {$hc_anio_base} AND h.semana = {$hc_semana_base})
         OR (h.anio = {$hc_anio_actual} AND h.semana = {$hc_semana_actual})
       )
       AND h.puesto_lr LIKE '%LIDER%'
),
coaches_match AS (
    SELECT
        distrito,
        distrito_hc,
        lider,
        lider_instalaciones,
        coach,
        MAX(coach_pos) AS coach_pos,
        coach_key
    FROM coaches_base
    GROUP BY distrito, distrito_hc, lider, lider_instalaciones, coach, coach_key
),
vendedores AS (
    SELECT DISTINCT
        c.distrito,
        c.distrito_hc,
        c.lider,
        c.coach,
        c.coach_pos,
        c.coach_key,
        h.numero_talento_gs AS folio_empleado,
        COALESCE(NULLIF(hic.numero_talento_nuevo,''), NULLIF(hic.numero_talento_anterior,''), h.numero_talento_gs) AS folio_unificado,
        hic.numero_talento_anterior AS folio_anterior,
        hic.numero_talento_nuevo AS folio_nuevo,
        COALESCE(NULLIF(hic.id_posicion_nueva,''), NULLIF(hic.id_posicion_anterior,''), h.id_posicion) AS id_posicion_unificado,
        h.nombre_colaborador,
        h.id_posicion,
        h.posicion_lr,
        h.semana,
        h.anio
    FROM coaches_base c
    INNER JOIN hc h
        ON (
            (
                c.coach <> 'VACANTE'
                AND (
                    h.nombre_linea_reporte = c.coach
                    OR h.posicion_lr = c.coach_pos
                    OR EXISTS (
                        SELECT 1
                        FROM historial_identidad_colaborador hicc
                        WHERE (
                                h.posicion_lr = hicc.id_posicion_anterior
                             OR h.posicion_lr = hicc.id_posicion_nueva
                        )
                          AND (
                                c.coach_pos = hicc.id_posicion_anterior
                             OR c.coach_pos = hicc.id_posicion_nueva
                             OR UPPER(TRIM(hicc.nombre_colaborador)) = UPPER(TRIM(c.coach))
                          )
                    )
                )
            )
            OR
            (
                c.coach = 'VACANTE'
                AND (
                    h.posicion_lr = c.coach_pos
                    OR EXISTS (
                        SELECT 1
                        FROM historial_identidad_colaborador hicv
                        WHERE (c.coach_pos = hicv.id_posicion_anterior OR c.coach_pos = hicv.id_posicion_nueva)
                          AND (h.posicion_lr = hicv.id_posicion_anterior OR h.posicion_lr = hicv.id_posicion_nueva)
                    )
                )
            )
        )
       AND h.distrito = c.distrito_hc
       AND h.semana = c.semana
       AND h.anio = c.anio
       AND h.puesto_lr LIKE '%COACH%'
    LEFT JOIN historial_identidad_colaborador hic
        ON (
            h.numero_talento_gs = hic.numero_talento_anterior
            OR h.numero_talento_gs = hic.numero_talento_nuevo
            OR h.id_posicion = hic.id_posicion_anterior
            OR h.id_posicion = hic.id_posicion_nueva
        )
       AND (
            hic.nombre_colaborador IS NULL
            OR hic.nombre_colaborador = ''
            OR UPPER(TRIM(hic.nombre_colaborador)) = UPPER(TRIM(h.nombre_colaborador))
        )
),
-- Fotos HC para ambos periodos y resolucion HIC vigentes
snapshot_coaches AS (
    SELECT distrito, lider, coach,
           CASE WHEN coach = 'VACANTE' THEN CONCAT('VACANTE|', coach_pos)
                ELSE UPPER(TRIM(coach)) END AS coach_key,
           MAX(coach_pos) AS coach_pos
    FROM coaches_base
    GROUP BY distrito, lider, coach, coach_pos
),
-- Universo UNICO de cuentas por periodo/lider. No sumar cuentas dos veces.
eventos_raw AS (
    SELECT la.distrito_reporte AS distrito, la.lider_hc AS lider,
           'BASE' AS periodo_key, i.cuenta, i.fecha, i.folio_empleado,
           UPPER(TRIM(COALESCE(i.coach,''))) AS coach_evento
    FROM selected_lider la
    INNER JOIN instalaciones i ON (
        UPPER(TRIM(i.lider)) = UPPER(TRIM(la.lider_instalaciones))
        OR (la.lider_pos = '1739397'
            AND UPPER(TRIM(i.lider)) = 'MERCY GUADALUPE ESTRADA MEDINA')
    ) AND {$cond_i_base}
    WHERE i.cuenta IS NOT NULL AND TRIM(i.cuenta) <> ''
    UNION ALL
    SELECT la.distrito_reporte, la.lider_hc,
           'ACTUAL', i.cuenta, i.fecha, i.folio_empleado,
           UPPER(TRIM(COALESCE(i.coach,'')))
    FROM selected_lider la
    INNER JOIN instalaciones i ON (
        UPPER(TRIM(i.lider)) = UPPER(TRIM(la.lider_instalaciones))
        OR (la.lider_pos = '1739397'
            AND UPPER(TRIM(i.lider)) = 'MERCY GUADALUPE ESTRADA MEDINA')
    ) AND {$cond_i_actual}
    WHERE i.cuenta IS NOT NULL AND TRIM(i.cuenta) <> ''
),
-- Si una misma cuenta tiene mas de un nombre de coach, no elegir arbitrariamente.
eventos_cuenta AS (
    SELECT distrito, lider, periodo_key, cuenta,
           COUNT(DISTINCT CASE
               WHEN coach_evento NOT IN ('','-','VACANTE','SIN COACH','NO IDENTIFICADO')
               THEN coach_evento END) AS coaches_distintos,
           MIN(CASE
               WHEN coach_evento NOT IN ('','-','VACANTE','SIN COACH','NO IDENTIFICADO')
               THEN coach_evento END) AS coach_evento,
           COUNT(DISTINCT NULLIF(folio_empleado,'')) AS folios_distintos,
           MIN(NULLIF(folio_empleado,'')) AS folio_evento
    FROM eventos_raw
    GROUP BY distrito, lider, periodo_key, cuenta
),
-- Resolver nombres invertidos / alias solo con match de HC NO ambiguo.
-- Eventos sin coach directo podran recurrir a HC/HIC por folio.
match_directo AS (
    SELECT e.distrito,e.lider,e.periodo_key,e.cuenta,
           COUNT(DISTINCT c.coach_key) AS opciones,
           MIN(c.coach_key) AS coach_key,
           MIN(c.coach) AS coach
    FROM eventos_cuenta e
    INNER JOIN snapshot_coaches c
      ON c.distrito=e.distrito AND c.lider=e.lider
     AND e.coaches_distintos=1
     AND c.coach <> 'VACANTE'
     AND (
         e.coach_evento = UPPER(TRIM(c.coach))
         OR (e.coach_evento LIKE CONCAT('%',SUBSTRING_INDEX(UPPER(TRIM(c.coach)),' ',1),'%')
             AND e.coach_evento LIKE CONCAT('%',SUBSTRING_INDEX(UPPER(TRIM(c.coach)),' ',-1),'%'))
         OR (e.coach_evento LIKE CONCAT('%',SUBSTRING_INDEX(UPPER(TRIM(c.coach)),' ',2),'%')
             AND e.coach_evento LIKE CONCAT('%',SUBSTRING_INDEX(UPPER(TRIM(c.coach)),' ',-2),'%'))
     )
    GROUP BY e.distrito,e.lider,e.periodo_key,e.cuenta
),
-- Evidencia de estructura: solo cuando no hay coach de evento y folio unico.
match_hc AS (
    SELECT e.distrito,e.lider,e.periodo_key,e.cuenta,
           COUNT(DISTINCT v.coach_key) AS opciones,
           MIN(v.coach_key) AS coach_key,
           MIN(v.coach) AS coach
    FROM eventos_cuenta e
    INNER JOIN vendedores v
       ON v.distrito=e.distrito AND v.lider=e.lider
      AND ((e.periodo_key='BASE' AND v.anio={$hc_anio_base} AND v.semana={$hc_semana_base})
        OR (e.periodo_key='ACTUAL' AND v.anio={$hc_anio_actual} AND v.semana={$hc_semana_actual}))
      AND (e.folio_evento=v.folio_empleado
        OR e.folio_evento=v.folio_unificado
        OR e.folio_evento=v.folio_anterior
        OR e.folio_evento=v.folio_nuevo)
    WHERE e.coaches_distintos=0 AND e.folios_distintos=1
      AND v.coach <> 'VACANTE'
    GROUP BY e.distrito,e.lider,e.periodo_key,e.cuenta
),
-- Garantiza UNA atribucion por cuenta y periodo, sin compensacion artificial.
atribucion AS (
    SELECT e.distrito,e.lider,e.periodo_key,e.cuenta,
       CASE
         WHEN e.coaches_distintos=1 AND COALESCE(md.opciones,0)=1 THEN md.coach_key
         WHEN e.coaches_distintos=1 THEN CONCAT('EVENT|',e.coach_evento)
         WHEN e.coaches_distintos=0 AND COALESCE(mh.opciones,0)=1 THEN mh.coach_key
         ELSE 'NO_IDENTIFICADO'
       END AS coach_key,
       CASE
         WHEN e.coaches_distintos=1 AND COALESCE(md.opciones,0)=1 THEN md.coach
         WHEN e.coaches_distintos=1 THEN e.coach_evento
         WHEN e.coaches_distintos=0 AND COALESCE(mh.opciones,0)=1 THEN mh.coach
         ELSE 'COACH NO IDENTIFICADO'
       END AS coach,
       CASE
         WHEN e.coaches_distintos=1 THEN 'EVENTO'
         WHEN e.coaches_distintos=0 AND COALESCE(mh.opciones,0)=1 THEN 'HC_HIC'
         ELSE 'NO_IDENTIFICADO'
       END AS fuente
    FROM eventos_cuenta e
    LEFT JOIN match_directo md
       ON md.distrito=e.distrito AND md.lider=e.lider
      AND md.periodo_key=e.periodo_key AND md.cuenta=e.cuenta
    LEFT JOIN match_hc mh
       ON mh.distrito=e.distrito AND mh.lider=e.lider
      AND mh.periodo_key=e.periodo_key AND mh.cuenta=e.cuenta
),
ins_coach AS (
    SELECT distrito,lider,coach_key,MAX(coach) AS coach,
       COUNT(DISTINCT CASE WHEN periodo_key='BASE' THEN cuenta END) AS ins_sem_base,
       COUNT(DISTINCT CASE WHEN periodo_key='ACTUAL' THEN cuenta END) AS ins_sem_actual
    FROM atribucion
    GROUP BY distrito,lider,coach_key
),
-- Universo combinado: roster HC y coaches que tuvieron eventos aunque hayan rotado.
universo AS (
    SELECT distrito,lider,coach_key,MAX(coach) AS coach,
           MAX(coach_pos) AS coach_pos
    FROM (
       SELECT distrito,lider,coach_key,coach,coach_pos FROM snapshot_coaches
       UNION ALL
       SELECT distrito,lider,coach_key,coach,'' AS coach_pos FROM ins_coach
    ) x
    GROUP BY distrito,lider,coach_key
),
-- HC se calcula por fotografia, independiente de las instalaciones atribuidas.
hc_agrupado AS (
    SELECT v.distrito,v.lider,v.coach_key,
       COUNT(DISTINCT CASE WHEN v.anio={$hc_anio_base} AND v.semana={$hc_semana_base}
           AND v.folio_empleado <> 'VACANTE' AND v.nombre_colaborador <> 'VACANTE'
           THEN v.folio_unificado END) AS hc_activo_base,
       COUNT(DISTINCT CASE WHEN v.anio={$hc_anio_actual} AND v.semana={$hc_semana_actual}
           AND v.folio_empleado <> 'VACANTE' AND v.nombre_colaborador <> 'VACANTE'
           THEN v.folio_unificado END) AS hc_activo_actual,
       COUNT(DISTINCT CASE WHEN v.anio={$hc_anio_base} AND v.semana={$hc_semana_base}
           AND (v.folio_empleado='VACANTE' OR v.nombre_colaborador='VACANTE')
           THEN v.id_posicion END) AS vacante_base,
       COUNT(DISTINCT CASE WHEN v.anio={$hc_anio_actual} AND v.semana={$hc_semana_actual}
           AND (v.folio_empleado='VACANTE' OR v.nombre_colaborador='VACANTE')
           THEN v.id_posicion END) AS vacante_actual,
       COUNT(DISTINCT CASE WHEN v.anio={$hc_anio_base} AND v.semana={$hc_semana_base}
           AND v.folio_empleado <> 'VACANTE' AND v.nombre_colaborador <> 'VACANTE'
           AND EXISTS (SELECT 1 FROM instalaciones ix
                       WHERE {$cond_ibase_hc_exists}
                       AND (ix.folio_empleado=v.folio_empleado
                         OR ix.folio_empleado=v.folio_unificado
                         OR ix.folio_empleado=v.folio_anterior
                         OR ix.folio_empleado=v.folio_nuevo))
           THEN v.folio_unificado END) AS hc_con_ins_base,
       COUNT(DISTINCT CASE WHEN v.anio={$hc_anio_actual} AND v.semana={$hc_semana_actual}
           AND v.folio_empleado <> 'VACANTE' AND v.nombre_colaborador <> 'VACANTE'
           AND EXISTS (SELECT 1 FROM instalaciones ix
                       WHERE {$cond_iactual_hc_exists}
                       AND (ix.folio_empleado=v.folio_empleado
                         OR ix.folio_empleado=v.folio_unificado
                         OR ix.folio_empleado=v.folio_anterior
                         OR ix.folio_empleado=v.folio_nuevo))
           THEN v.folio_unificado END) AS hc_con_ins_actual
    FROM vendedores v
    GROUP BY v.distrito,v.lider,v.coach_key
),
resultado AS (
    SELECT u.distrito,u.lider,u.coach AS entidad,u.coach,u.coach_pos,
           COALESCE(ic.ins_sem_base,0) AS ins_sem_base,
           COALESCE(ic.ins_sem_actual,0) AS ins_sem_actual,
           COALESCE(ha.hc_activo_base,0) AS hc_activo_base,
           COALESCE(ha.hc_activo_actual,0) AS hc_activo_actual,
           COALESCE(ha.hc_con_ins_base,0) AS hc_con_ins_base,
           COALESCE(ha.hc_con_ins_actual,0) AS hc_con_ins_actual,
           COALESCE(ha.vacante_base,0) AS vacante_base,
           COALESCE(ha.vacante_actual,0) AS vacante_actual
    FROM universo u
    LEFT JOIN ins_coach ic ON ic.distrito=u.distrito AND ic.lider=u.lider AND ic.coach_key=u.coach_key
    LEFT JOIN hc_agrupado ha ON ha.distrito=u.distrito AND ha.lider=u.lider AND ha.coach_key=u.coach_key
)
SELECT r.distrito,r.entidad,r.lider,r.coach,r.coach_pos,'' AS folio_empleado,
       r.ins_sem_base,r.ins_sem_actual,
       r.ins_sem_actual-r.ins_sem_base AS dif,
       ROUND((r.ins_sem_actual-r.ins_sem_base)/NULLIF(r.ins_sem_base,0)*100,0) AS pct_dif,
       r.hc_activo_base,r.hc_activo_actual,r.hc_con_ins_base,r.hc_con_ins_actual,
       r.hc_activo_base-r.hc_con_ins_base AS hc_sin_venta_base,
       r.hc_activo_actual-r.hc_con_ins_actual AS hc_sin_venta_actual,
       ROUND((r.hc_activo_base-r.hc_con_ins_base)/NULLIF(r.hc_activo_base,0)*100,0) AS pct_hc_sin_ins_base,
       ROUND((r.hc_activo_actual-r.hc_con_ins_actual)/NULLIF(r.hc_activo_actual,0)*100,0) AS pct_hc_sin_ins_actual,
       ROUND(r.ins_sem_base/NULLIF(r.hc_activo_base*{$dias_habiles_base},0),2) AS prod_base,
       ROUND(r.ins_sem_actual/NULLIF(r.hc_activo_actual*{$dias_habiles_actual},0),2) AS prod_actual,
       r.hc_activo_base AS activo_base,r.vacante_base,
       r.hc_activo_base+r.vacante_base AS hc_total_base,
       r.hc_activo_actual AS activo_actual,r.vacante_actual,
       r.hc_activo_actual+r.vacante_actual AS hc_total_actual
FROM resultado r
WHERE r.ins_sem_base>0 OR r.ins_sem_actual>0
   OR r.hc_activo_base+r.vacante_base>0 OR r.hc_activo_actual+r.vacante_actual>0
ORDER BY CASE WHEN r.coach='COACH NO IDENTIFICADO' THEN 1 ELSE 0 END,
         prod_actual DESC, ins_sem_actual DESC, entidad ASC
";
} elseif ($view === 'vendedores') {
/*
 * PATCH GENERAL Coach -> Vendedores v1.0 (event-first)
 * ----------------------------------------------------
 * Regla canónica:
 * 1) El universo nace de las instalaciones que YA fueron atribuidas al Coach
 *    en cada periodo (BASE / ACTUAL), no del snapshot HC del cierre.
 * 2) folio_empleado identifica al vendedor; HIC sólo unifica continuidad de
 *    identidad y HC enriquece nombre/antigüedad.
 * 3) Un cambio posterior de Coach NO reescribe ventas históricas.
 * 4) Cada cuenta se cuenta una sola vez por periodo.
 *
 * Esto conserva los fixes previos en Líder/Coach (HIC-Fallback, 504,
 * coaches_match, continuidad estructural Mercy/Jovany) porque el cambio queda
 * encapsulado exclusivamente en view='vendedores'.
 */
$sql = "
WITH {$lideres_cte},
selected_lider AS (
    SELECT *
    FROM lideres_activos
    WHERE (distrito_reporte = '{$distrito_sql}' OR distrito_hc = '{$distrito_hc_sql}')
      AND lider_hc = '{$lider_sql}'
),
eventos_raw AS (
    SELECT DISTINCT
        la.distrito_reporte AS distrito,
        la.lider_hc AS lider,
        '{$coach_sql}' AS coach,
        '{$coach_pos_sql}' AS coach_pos,
        i.cuenta,
        i.fecha,
        i.folio_empleado AS folio_original,
        CASE
            WHEN {$cond_i_base} THEN {$semana_base}
            WHEN {$cond_i_actual} THEN {$semana_actual}
            ELSE NULL
        END AS periodo_key,
        CASE WHEN {$cond_i_actual} THEN 1 ELSE 0 END AS es_actual,
        i.plan
    FROM selected_lider la
    INNER JOIN instalaciones i
        ON i.lider = la.lider_instalaciones
       AND (({$cond_i_base}) OR ({$cond_i_actual}))
       AND (
            UPPER(TRIM(i.coach)) = UPPER(TRIM('{$coach_sql}'))
            OR (
                UPPER(TRIM(i.coach)) LIKE CONCAT('%', SUBSTRING_INDEX(UPPER(TRIM('{$coach_sql}')), ' ', 1), '%')
                AND UPPER(TRIM(i.coach)) LIKE CONCAT('%', SUBSTRING_INDEX(UPPER(TRIM('{$coach_sql}')), ' ', -1), '%')
            )
            OR (
                UPPER(TRIM(i.coach)) LIKE CONCAT('%', SUBSTRING_INDEX(UPPER(TRIM('{$coach_sql}')), ' ', 2), '%')
                AND UPPER(TRIM(i.coach)) LIKE CONCAT('%', SUBSTRING_INDEX(UPPER(TRIM('{$coach_sql}')), ' ', -2), '%')
            )
       )
    WHERE i.cuenta IS NOT NULL
      AND i.cuenta <> ''
),
eventos AS (
    SELECT
        e.*,
        COALESCE(
            NULLIF((
                SELECT COALESCE(NULLIF(hx.numero_talento_nuevo,''), NULLIF(hx.numero_talento_anterior,''))
                FROM historial_identidad_colaborador hx
                WHERE e.folio_original = hx.numero_talento_anterior
                   OR e.folio_original = hx.numero_talento_nuevo
                ORDER BY hx.fecha_movimiento DESC, hx.id DESC
                LIMIT 1
            ),''),
            e.folio_original
        ) AS folio_canonico
    FROM eventos_raw e
),
identidades AS (
    SELECT
        f.folio_canonico,
        COALESCE(
            NULLIF((
                SELECT h2.nombre_colaborador
                FROM hc h2
                LEFT JOIN historial_identidad_colaborador hi2
                    ON (h2.numero_talento_gs = hi2.numero_talento_anterior OR h2.numero_talento_gs = hi2.numero_talento_nuevo)
                   AND (hi2.nombre_colaborador IS NULL OR hi2.nombre_colaborador = '' OR UPPER(TRIM(hi2.nombre_colaborador)) = UPPER(TRIM(h2.nombre_colaborador)))
                WHERE h2.distrito = '{$distrito_hc_sql}'
                  AND h2.numero_talento_gs <> 'VACANTE'
                  AND h2.nombre_colaborador <> 'VACANTE'
                  AND (
                        h2.numero_talento_gs = f.folio_canonico
                     OR h2.numero_talento_gs IN (
                            SELECT hi3.numero_talento_anterior FROM historial_identidad_colaborador hi3 WHERE hi3.numero_talento_nuevo = f.folio_canonico
                        )
                     OR h2.numero_talento_gs IN (
                            SELECT hi4.numero_talento_nuevo FROM historial_identidad_colaborador hi4 WHERE hi4.numero_talento_anterior = f.folio_canonico
                        )
                  )
                ORDER BY h2.anio DESC, h2.semana DESC, h2.id DESC
                LIMIT 1
            ),''),
            CONCAT('FOLIO ', f.folio_canonico)
        ) AS vendedor,
        (
            SELECT MIN(h3.fecha_alta)
            FROM hc h3
            WHERE h3.distrito = '{$distrito_hc_sql}'
              AND h3.numero_talento_gs <> 'VACANTE'
              AND h3.nombre_colaborador <> 'VACANTE'
              AND (
                    h3.numero_talento_gs = f.folio_canonico
                 OR h3.numero_talento_gs IN (
                        SELECT hi5.numero_talento_anterior FROM historial_identidad_colaborador hi5 WHERE hi5.numero_talento_nuevo = f.folio_canonico
                    )
                 OR h3.numero_talento_gs IN (
                        SELECT hi6.numero_talento_nuevo FROM historial_identidad_colaborador hi6 WHERE hi6.numero_talento_anterior = f.folio_canonico
                    )
              )
        ) AS fecha_alta
    FROM (SELECT DISTINCT folio_canonico FROM eventos WHERE folio_canonico IS NOT NULL AND folio_canonico <> '') f
),
ventas_vendedor AS (
    SELECT
        e.distrito,
        e.lider,
        e.coach,
        e.coach_pos,
        COALESCE(id.vendedor, CONCAT('FOLIO ', COALESCE(NULLIF(e.folio_canonico,''),'SIN FOLIO'))) AS vendedor,
        COALESCE(NULLIF(e.folio_canonico,''), e.folio_original) AS folio_empleado,
        CASE
            WHEN id.fecha_alta IS NULL THEN '-'
            ELSE CONCAT(
                TIMESTAMPDIFF(YEAR, id.fecha_alta, '{$fecha_fin_actual_sql}'), ' años ',
                MOD(TIMESTAMPDIFF(MONTH, id.fecha_alta, '{$fecha_fin_actual_sql}'), 12), ' meses'
            )
        END AS antiguedad,
        e.periodo_key AS semana,
        COUNT(DISTINCT e.cuenta) AS ventas,
        COUNT(DISTINCT CASE WHEN e.es_actual = 1 AND cp.play = 'TRIPLE PLAY' THEN e.cuenta END) AS triple_play,
        COUNT(DISTINCT CASE WHEN e.es_actual = 1 AND cp.play = 'DOBLE PLAY' THEN e.cuenta END) AS doble_play,
        COUNT(DISTINCT CASE WHEN e.es_actual = 1 AND cp.tipo = 'NEGOCIOS' THEN e.cuenta END) AS negocios,
        COUNT(DISTINCT CASE WHEN e.es_actual = 1 AND cp.tipo = 'RESIDENCIAL' THEN e.cuenta END) AS residencial
    FROM eventos e
    LEFT JOIN identidades id ON id.folio_canonico = e.folio_canonico
    LEFT JOIN catalogo_paquetes cp ON UPPER(TRIM(e.plan)) = UPPER(TRIM(cp.nombre_plan))
    WHERE e.periodo_key IS NOT NULL
    GROUP BY
        e.distrito, e.lider, e.coach, e.coach_pos,
        COALESCE(id.vendedor, CONCAT('FOLIO ', COALESCE(NULLIF(e.folio_canonico,''),'SIN FOLIO'))),
        COALESCE(NULLIF(e.folio_canonico,''), e.folio_original),
        id.fecha_alta,
        e.periodo_key
)
SELECT
    distrito, lider, coach, coach_pos, vendedor, folio_empleado, antiguedad,
    semana, ventas, triple_play, doble_play, negocios, residencial
FROM ventas_vendedor
ORDER BY vendedor ASC, semana ASC
";
} else {
$sql = "
SELECT
    WEEK(fecha,1) AS semana,
    COUNT(*) AS ventas
FROM instalaciones
WHERE folio_empleado = '{$folio_sql}'
  AND YEAR(fecha) = {$anio_actual}
  AND WEEK(fecha,1) BETWEEN 1 AND {$semana_actual}
GROUP BY WEEK(fecha,1)
ORDER BY semana ASC
";
}

/**
 * Acumula el resultado de UN vendedor ya certificado por Motor HC.
 * Nunca suma ARPUs; acumula importes netos y denominador real.
 * @param array $target Resumen agrupado por lider o coach.
 * @param array $part   Resumen de vendedor de motor_comercial.php.
 */
function rc_agregar_comercial(array &$target, array $part): void {
    foreach ([
        'total','doble_play','triple_play','play_sin_clasificar',
        'residencial','negocios','oferta_sin_clasificar',
        'no_bundle','bundle','bundle_sin_clasificar',
        'arpu_ingreso_neto','arpu_cuentas',
        'arpu_fuente_catalogo','arpu_precio_ambiguo',
        'instalacion_no_encontrada','instalacion_plan_ambiguo',
        'catalogo_sin_match','catalogo_ambiguo'
    ] as $field) {
        $target[$field] += $part[$field] ?? 0;
    }
    $target['arpu'] = $target['arpu_cuentas'] > 0
        ? $target['arpu_ingreso_neto'] / $target['arpu_cuentas'] : null;
}
/**
 * Contrato: un vendedor HC => un único grupo del nivel seleccionado.
 * No se confía en separar la clave por '|', ya que EVENT|... es válida.
 */
function rc_agrupar_por_nivel(array $eventos, array $sumarios, string $nivel): array {
    $map = [];
    foreach ($eventos as $ev) {
        $lid = (string)$ev['lider_id'];
        $cid = (string)$ev['coach_id'];
        $vid = (string)$ev['vendedor_id'];
        $sellerKey = $lid.'|'.$cid.'|'.$vid;
        $groupKey = $nivel === 'lideres' ? $lid : $lid.'|'.$cid;
        if (isset($map[$sellerKey]) && $map[$sellerKey] !== $groupKey) {
            throw new LogicException('Motor Comercial: vendedor vinculado a múltiples grupos');
        }
        $map[$sellerKey] = $groupKey;
    }
    $out = [];
    foreach ($sumarios as $sellerKey => $sumario) {
        if (!array_key_exists($sellerKey, $map)) {
            throw new LogicException('Motor Comercial: resumen sin atribución HC: '.$sellerKey);
        }
        $key = $map[$sellerKey];
        $out[$key] ??= MotorComercial::resumenVacio();
        rc_agregar_comercial($out[$key], $sumario);
    }
    $expected = count($eventos);
    $observed = array_sum(array_column($out, 'total'));
    if ($expected !== $observed) {
        throw new LogicException('Conciliación regional comercial fallida: HC '.$expected.' vs Comercial '.$observed);
    }
    return $out;
}

$coach_matrix = [];
$coach_resumen_actual = [];
$rank05_estado='';
$rank05_fotografias=[];
$rank05_auditoria=[];
$comercial05_ok=false;
$comercial05_error='';
$comercial05_auditoria=[];
if ($view !== 'ventas') {
    try {
        require_once __DIR__.'/../includes/motor_hc.php';
        $motor05=new RankingAtribucionServiceV06($conexion);
        $catalogo05=rank05_catalogo($motor05,$fecha_inicio_base_calc,$fecha_fin_actual_calc);
        $dias05=$periodo==='semanal' ? array_values(array_map('intval',$dias_semana_seleccionados)) : [];
        $resBase05=$motor05->obtenerInstalacionesJerarquia($fecha_inicio_base_calc,$fecha_fin_base_calc,null,null,null,$dias05);
        $resActual05=$motor05->obtenerInstalacionesJerarquia($fecha_inicio_actual_calc,$fecha_fin_actual_calc,null,null,null,$dias05);
        // CONTRATO v0.6.8: ambos periodos deben provenir de la version exacta
        // desplegada de Motor HC en producción. La verificacion protege la comparacion
        // BASE/ACTUAL de mezclar reglas entre versiones distintas del motor.
        $versionMotorRequerida05 = '0.6.8-hc-historical-seller-name-all-channels';
        if (($resBase05['version'] ?? '') !== $versionMotorRequerida05 || ($resActual05['version'] ?? '') !== $versionMotorRequerida05) {
            throw new RuntimeException(
                'Version de Motor HC incompatible. Ranking requiere '.$versionMotorRequerida05.
                '; BASE='.($resBase05['version'] ?? 'SIN_VERSION').
                '; ACTUAL='.($resActual05['version'] ?? 'SIN_VERSION')
            );
        }
        $canonicos05=RankingAtribucionServiceV06::resolverEquivalenciasHic($motor05->cargarHic())['canonicos'];
        $fotoBase05=rank05_foto_hc($motor05,$fecha_inicio_base_calc,$fecha_fin_base_calc,$catalogo05,$canonicos05,$resBase05['standby']??[]);
        $fotoActual05=rank05_foto_hc($motor05,$fecha_inicio_actual_calc,$fecha_fin_actual_calc,$catalogo05,$canonicos05,$resActual05['standby']??[]);
        $rank05_fotografias=['base'=>$fotoBase05['foto'],'actual'=>$fotoActual05['foto']];
        $datos05=rank05_build($resBase05['cuentas'],$resActual05['cuentas'],$fotoBase05,$fotoActual05,$catalogo05,$view,$lider_param,(string)$coach_pos_param,$dias_habiles_base,$dias_habiles_actual,(string)$distrito_param,(string)$lider_id_param,$fecha_fin_base_calc,$fecha_fin_actual_calc);
        $rows=$datos05['rows'];
        $coach_matrix=$datos05['matrix'];
        $coach_resumen_actual=$datos05['resumen_equipo_actual']??[];
        $rank05_estado='CERTIFICADO_HC|'.count($resBase05['cuentas']).'|'.count($resActual05['cuentas']);
        $rank05_auditoria=['base'=>$resBase05['conciliacion_comercial'],'actual'=>$resActual05['conciliacion_comercial']];
        /*
         * MOTOR COMERCIAL: ENRIQUECIMIENTO, NO REATRIBUCIÓN.
         * Nunca modifica $resBase05/$resActual05 ni Motor HC. En caso de error
         * mantiene íntegro el ranking de instalaciones y muestra advertencia.
         */
        if (in_array($view, ['lideres','ranking_coach','coaches','vendedores'], true)) {
            try {
                require_once __DIR__.'/../includes/motor_comercial.php';
                $motorComercial05 = new MotorComercial($conexion);
                // El universo HC multicanal exige el clasificador comercial homólogo.
                // La incidencia solo desactiva el enriquecimiento, nunca las INS HC.
                // Compatibilidad explícita para despliegue y reversión segura:
                // v0.2.1 anterior, v0.2.3 integrado y v0.2.4 salida Mix canonica.
                // No modifica los eventos HC ni la atribución de instalaciones.
                $versionesComercialesCompatibles05 = [
                    '0.2.1-all-channels',
                    '0.2.3-integracion-arpu-ppp-velocidad',
                    '0.2.4-salida-mix-canonica',
                ];
                if (!in_array(MotorComercial::VERSION, $versionesComercialesCompatibles05, true)) {
                    throw new RuntimeException(
                        'Motor Comercial incompatible. Versiones permitidas: '.
                        implode(', ', $versionesComercialesCompatibles05).
                        '; disponible '.MotorComercial::VERSION
                    );
                }
                $mixBase05 = $motorComercial05->resumirVendedores(
                    $resBase05['cuentas'], $fecha_inicio_base_calc, $fecha_fin_base_calc, $dias05
                );
                $mixActual05 = $motorComercial05->resumirVendedores(
                    $resActual05['cuentas'], $fecha_inicio_actual_calc, $fecha_fin_actual_calc, $dias05
                );
                if ($view === 'vendedores') {
                // Vendedor: misma implementación funcional que ranking_productividad.php.
                // Preparamos toda la matriz fuera de la vista; commit atómico.
                $nuevaMatrix05 = $coach_matrix;
                foreach ($nuevaMatrix05 as $clave05 => &$fila05) {
                    $b05 = $mixBase05[$clave05] ?? MotorComercial::resumenVacio();
                    $a05 = $mixActual05[$clave05] ?? MotorComercial::resumenVacio();
                    if ((int)$b05['total'] !== (int)$fila05['ins_base'] ||
                        (int)$a05['total'] !== (int)$fila05['ins_actual']) {
                        throw new LogicException(
                            'CONTRASTE NO CONCILIADO en vendedor '.($fila05['vendedor'] ?? $clave05).
                            ' (HC BASE/ACTUAL='.$fila05['ins_base'].'/'.$fila05['ins_actual'].
                            ', Comercial='.$b05['total'].'/'.$a05['total'].')'
                        );
                    }
                    $fila05['arpu_base'] = $b05['arpu'];
                    $fila05['arpu_actual'] = $a05['arpu'];
                    $fila05['arpu_cuentas_base'] = $b05['arpu_cuentas'];
                    $fila05['arpu_cuentas_actual'] = $a05['arpu_cuentas'];
                    $fila05['arpu_neto_base'] = $b05['arpu_ingreso_neto'];
                    $fila05['arpu_neto_actual'] = $a05['arpu_ingreso_neto'];
                     // Conserva los contadores de AMBOS periodos. La atribucion
                     // HC no cambia: solo anexa las propiedades comerciales.
                     foreach (['doble_play','triple_play','play_sin_clasificar',
                               'residencial','negocios','oferta_sin_clasificar',
                               'no_bundle','bundle','bundle_sin_clasificar',
                               'catalogo_sin_match','catalogo_ambiguo',
                               'instalacion_no_encontrada','instalacion_plan_ambiguo',
                               'arpu_fuente_catalogo','arpu_precio_ambiguo'] as $campo05) {
                         $fila05[$campo05.'_base'] = $b05[$campo05];
                         $fila05[$campo05.'_actual'] = $a05[$campo05];
                    }
                }
                unset($fila05);
                $coach_matrix = $nuevaMatrix05;
                } else {
                    // Lideres/Coaches: sumar contadores de vendedor por la atribución
                    // certificada del mismo período; no introducir nuevas cuentas.
                    $nivelRc05 = $view === 'lideres' ? 'lideres' : 'coaches';
                    $sumaBaseRc05 = rc_agrupar_por_nivel($resBase05['cuentas'], $mixBase05, $nivelRc05);
                    $sumaActualRc05 = rc_agrupar_por_nivel($resActual05['cuentas'], $mixActual05, $nivelRc05);
                    $nuevasFilasRc05 = $rows;
                    $contBaseRc05 = 0; $contActualRc05 = 0;
                    foreach ($nuevasFilasRc05 as &$filaRc05) {
                        $grupoRc05 = $view === 'lideres'
                            ? (string)$filaRc05['lider_id']
                            : (string)$filaRc05['lider_id'].'|'.(string)$filaRc05['coach_id'];
                        $bRc05 = $sumaBaseRc05[$grupoRc05] ?? MotorComercial::resumenVacio();
                        $aRc05 = $sumaActualRc05[$grupoRc05] ?? MotorComercial::resumenVacio();
                        if ((int)$bRc05['total'] !== (int)$filaRc05['ins_sem_base'] ||
                            (int)$aRc05['total'] !== (int)$filaRc05['ins_sem_actual']) {
                            throw new LogicException(
                                'CONTRASTE HC/COMERCIAL NO CONCILIADO: '.($filaRc05['entidad'] ?? $grupoRc05).
                                ' [HC '.$filaRc05['ins_sem_base'].'/'.$filaRc05['ins_sem_actual'].
                                '; comercial '.$bRc05['total'].'/'.$aRc05['total'].']'
                            );
                        }
                        $contBaseRc05 += (int)$bRc05['total'];
                        $contActualRc05 += (int)$aRc05['total'];
                        $filaRc05['_mc_base'] = $bRc05;
                        $filaRc05['_mc_actual'] = $aRc05;
                    }
                    unset($filaRc05);
                    if ($view === 'lideres' || $view === 'ranking_coach') {
                        if ($contBaseRc05 !== count($resBase05['cuentas']) ||
                            $contActualRc05 !== count($resActual05['cuentas'])) {
                            throw new LogicException('El nivel regional no conserva el total de cuentas certificadas');
                        }
                    }
                    $rows = $nuevasFilasRc05;
                }
                $comercial05_ok = true;
                $comercial05_auditoria = ['base_grupos'=>count($mixBase05), 'actual_grupos'=>count($mixActual05)];
            } catch (Throwable $comError05) {
                $comercial05_error = $comError05->getMessage();
                // NO se borra $coach_matrix: HC v0.6.2 sigue siendo autoridad.
            }
        }

    } catch (Throwable $e) {
        $query_error='Motor canónico: '.$e->getMessage();
        $rows=[]; $coach_matrix=[];
    }
} else {
$res = mysqli_query($conexion, $sql);
if (!$res) {
    $query_error = mysqli_error($conexion);
} else {
    if ($view === 'ventas') {
        $map = [];
        while ($r = mysqli_fetch_assoc($res)) $map[(int)$r['semana']] = (int)$r['ventas'];
        for ($w = 1; $w <= $semana_actual; $w++) {
            $ventas_hist[] = ['semana' => $w, 'ventas' => $map[$w] ?? 0];
        }
    } elseif ($view === 'vendedores') {
        while ($r = mysqli_fetch_assoc($res)) {
            $folio = $r['folio_empleado'] ?? '';
            $matrix_key = identidad_key_php($r['vendedor'] ?? '');
            if ($matrix_key === '') $matrix_key = (string)$folio;
            if (!isset($coach_matrix[$matrix_key])) {
                $coach_matrix[$matrix_key] = [
                    'vendedor' => $r['vendedor'] ?? '',
                    'folio_empleado' => $folio,
                    'antiguedad' => $r['antiguedad'] ?? '-',
                    'semanas' => array_fill(1, $semana_actual, 0),
                    'total' => 0,
                    'triple_play' => 0,
                    'doble_play' => 0,
                    'negocios' => 0,
                    'residencial' => 0
                ];
            }
            $sem = (int)($r['semana'] ?? 0);
            $ventas = (int)($r['ventas'] ?? 0);
            if ($sem >= 1 && $sem <= $semana_actual) {
                $coach_matrix[$matrix_key]['semanas'][$sem] = $ventas;
                $coach_matrix[$matrix_key]['total'] += $ventas;
                $coach_matrix[$matrix_key]['triple_play'] += (int)($r['triple_play'] ?? 0);
                $coach_matrix[$matrix_key]['doble_play'] += (int)($r['doble_play'] ?? 0);
                $coach_matrix[$matrix_key]['negocios'] += (int)($r['negocios'] ?? 0);
                $coach_matrix[$matrix_key]['residencial'] += (int)($r['residencial'] ?? 0);
            }
        }
        uasort($coach_matrix, function($a, $b) use ($semana_actual) {
            $a_actual = (int)($a['semanas'][$semana_actual] ?? 0);
            $b_actual = (int)($b['semanas'][$semana_actual] ?? 0);

            if ($a_actual === $b_actual) {
                return strcmp($a['vendedor'], $b['vendedor']);
            }

            return $b_actual <=> $a_actual;
        });
    } else {
        while ($r = mysqli_fetch_assoc($res)) $rows[] = $r;
    }
}

} // FIN ruta heredada solo para vista ventas. Ranking L/C/V proviene exclusivamente del motor.

$tot = base_metrics_totals($rows, $dias_habiles_base, $dias_habiles_actual);
$districts = [];
if (in_array($view, ['lideres','ranking_coach'], true)) {
    foreach ($rows as $r) if (!in_array($r['distrito'], $districts, true)) $districts[] = $r['distrito'];
    sort($districts);
}

$fecha_label = date('d/m/Y');
$entity_label = $view === 'lideres' ? 'Líder' : (in_array($view, ['coaches','ranking_coach'], true) ? 'Coach' : 'Semana');
$title_label = [
    'lideres'        => 'Ranking Comercial',
    'ranking_coach'  => 'Ranking Comercial · Coaches',
    'coaches'        => 'Ranking Comercial por Coach',
    'vendedores' => 'Instalaciones del Coach',
    'ventas'     => 'Ventas Semanales del Vendedor',
][$view];

/* Mantener el rango seleccionado al navegar entre niveles del ranking. */
// v0.5: la metodología canónica es la vista principal; no existe modo paralelo.
$motor_modo = false;
$nav_estado = [
    'motor'       => $motor_modo ? '1' : '0',
    'periodo'     => $periodo,
    'anio'        => $anio_actual,
    'semana'      => $semana_actual,
    'anio_mes'    => $anio_mes_actual,
    'mes'         => $mes_actual,
    'dias_semana' => implode(',', $dias_semana_seleccionados),
];
if ($periodo === 'mensual') {
    $nav_estado['rango_mode'] = $rango_mode;
    if ($rango_mode === 'custom') {
        $nav_estado['dia_inicio'] = $dia_inicio_actual;
        $nav_estado['dia_fin']    = $dia_fin_actual;
    }
}

$base_link = '?' . qs(array_merge($nav_estado, ['view'=>'lideres']));
$ranking_coach_link = '?' . qs(array_merge($nav_estado, ['view'=>'ranking_coach']));
$lider_link = '?' . qs(array_merge($nav_estado, ['view'=>'coaches', 'distrito'=>$distrito_param, 'lider'=>$lider_param, 'lider_id'=>$lider_id_param]));
$coach_link = '?' . qs(array_merge($nav_estado, ['view'=>'vendedores', 'distrito'=>$distrito_param, 'lider'=>$lider_param, 'lider_id'=>$lider_id_param, 'coach'=>$coach_param, 'coach_pos'=>$coach_pos_param]));

$subtitle = ($periodo === 'mensual' ? 'MTD día vencido · ' : '') . "Comparativo {$label_periodo_base} vs {$label_periodo_actual} · {$fecha_label} · " . ($roles_labels[$rol] ?? $rol);
if ($periodo === 'semanal') $subtitle .= " · Días: {$dias_semana_label}";
if (!empty($hc_actual_fallback)) $subtitle .= " · HC actual usando SEM{$hc_semana_actual}";
if (in_array($view, ['coaches','vendedores','ventas'], true)) $subtitle .= " · Líder: {$lider_param}";
if ($view === 'vendedores' || $view === 'ventas') $subtitle .= " · Coach: {$coach_param}";
if ($view === 'ventas') $subtitle .= " · Vendedor: {$vendedor_param}";

/* Calendario mensual: lunes = 1, domingo = 7 */
$primer_dia_semana = (int)(new DateTime(sprintf('%04d-%02d-01', $anio_mes_actual, $mes_actual)))->format('N');

// Calendario continuo de 6 semanas: incluye días visibles del mes anterior/siguiente.
// Los días adyacentes son seleccionables y conservan su fecha real.
$calendar_month_first = new DateTime(sprintf('%04d-%02d-01', $anio_mes_actual, $mes_actual));
$calendar_grid_start = clone $calendar_month_first;
$calendar_grid_start->modify('-'.($primer_dia_semana - 1).' days');
$calendar_grid_end = clone $calendar_grid_start;
$calendar_grid_end->modify('+41 days');
$calendar_max_date = !empty($row_ultima_fecha['ultima_fecha'])
    ? $row_ultima_fecha['ultima_fecha']
    : sprintf('%04d-%02d-%02d', $ultimo_anio_datos, $ultimo_mes_datos, $ultimo_dia_actual);
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= h($title_label) ?> — TOTALXPEDIENT</title>
<link rel="stylesheet" href="../assets/css/xpedient-v2.css?v=162">

<style>
/*
 * Ajuste UI v0.1.3: barras horizontales compactas debajo de cada porcentaje.
 * El valor numérico permanece visible y es la misma cifra certificada.
 * Las barras son decorativas y no cambian la base del porcentaje.
 */
/* Calendario continuo: los días adyacentes siguen siendo seleccionables. */
body.page-ranking .calendar-day.adjacent-month { opacity:.48; }
body.page-ranking .calendar-day.adjacent-month.selected-start,
body.page-ranking .calendar-day.adjacent-month.selected-end,
body.page-ranking .calendar-day.adjacent-month.in-range { opacity:1; }
body.page-ranking .calendar-day.disabled-date { opacity:.20; cursor:not-allowed; }
/* Solo tabla de vendedores: separación legible de 4 comparativos. */
body.page-ranking .commercial-compare-table thead th { vertical-align:middle; font-size:11px; line-height:1.45; padding:10px 7px; }
body.page-ranking .commercial-compare-table thead th.group { font-size:11px; letter-spacing:.025em; }
body.page-ranking .commercial-compare-table td { white-space:nowrap; padding-left:7px; padding-right:7px; }
body.page-ranking .commercial-compare-table td.entity { white-space:normal; min-width:210px; }
body.page-ranking .vendedor-status{
    display:block;
    width:max-content;
    max-width:100%;
    margin-top:4px;
    padding:2px 7px;
    border-radius:999px;
    font-size:.67rem;
    font-weight:800;
    line-height:1.35;
    letter-spacing:.02em;
}
body.page-ranking .vendedor-status--incapacidad{ color:#9a3412; background:#ffedd5; }
body.page-ranking .vendedor-status--vacaciones{ color:#075985; background:#e0f2fe; }
body.page-ranking .vendedor-status--base{ opacity:.82; }
body.page-ranking .vendedor-status--actual{ opacity:1; }
body.page-ranking .vendedor-status--alerta{ color:#991b1b; background:#fee2e2; }

/* Ranking Comercial: idéntico acabado suave del nivel Vendedor. */
body.page-ranking .rc-summary-table thead th { vertical-align:middle; font-size:11px; line-height:1.45; padding:10px 7px; }
body.page-ranking .rc-summary-table thead th.group { font-size:11px; letter-spacing:.025em; }
body.page-ranking .rc-summary-table td { padding-left:8px; padding-right:8px; white-space:nowrap; }
body.page-ranking .rc-summary-table td.entity { min-width:210px; white-space:normal; font-weight:700; }
body.page-ranking .rc-summary-table tbody tr.rc-row { cursor:pointer; }
body.page-ranking .rc-summary-table tbody tr.rc-row:hover { background:#f1efff; }
/*
 * AJUSTE EXCLUSIVAMENTE VISUAL 10-OCT-2026 | VISTAS LÍDER / COACH.
 * Referencia de las tres primeras columnas: Ranking de Productividad.
 * La tabla se adapta al ancho disponible: sin width/min-width de 2450px.
 * Los campos comerciales conservan su orden y sus valores; se agrega Antigüedad prom. equipo; no se toca el Vendedor,
 * la atribución de Motor HC, Motor Comercial ni las rutinas de cálculo.
 */
body.page-ranking #rcRankingTable {
    width: 100% !important;
    min-width: 0 !important;
    max-width: 100% !important;
    table-layout: fixed !important;
    border-collapse: separate;
    border-spacing: 0;
}
body.page-ranking #rcRankingTable thead th {
    padding: 9px 2px !important;
    font-size: 10px !important;
    line-height: 1.28 !important;
    white-space: normal;
    overflow-wrap: normal;
    word-break: normal;
}
body.page-ranking #rcRankingTable thead th.group {
    font-size: 10.5px !important;
    letter-spacing: 0;
}
body.page-ranking #rcRankingTable tbody > tr > td {
    padding: 13px 2px !important;
    font-size: 10.5px;
    line-height: 1.32;
    white-space: nowrap;
    text-align: center;
    vertical-align: middle;
}
/* # ~40px; distrito ~95px; nombre ~235px a 1390px de ancho. */
body.page-ranking #rcRankingTable thead tr:first-child > th:first-child,
body.page-ranking #rcRankingTable tbody > tr > td:first-child {
    min-width: 0 !important;
    max-width: none !important;
    text-align: center;
}
body.page-ranking #rcRankingTable thead tr:first-child > th:nth-child(2),
body.page-ranking #rcRankingTable tbody > tr > td:nth-child(2) {
    min-width: 0 !important;
    max-width: none !important;
    text-align: center;
    white-space: normal;
    overflow-wrap: normal;
}
body.page-ranking #rcRankingTable thead tr:first-child > th:nth-child(3),
body.page-ranking #rcRankingTable tbody > tr > td:nth-child(3) {
    min-width: 0 !important;
    max-width: none !important;
    text-align: left;
    white-space: normal !important;
    overflow-wrap: normal;
    word-break: normal;
}
body.page-ranking #rcRankingTable tbody > tr > td.entity {
    min-width: 0 !important;
    font-size: 11px;
    font-weight: 700;
}
body.page-ranking #rcRankingTable tbody > tr > td.num {
    text-align: center;
    font-variant-numeric: tabular-nums;
}
body.page-ranking #rcRankingTable tbody > tr > td .badge {
    padding: 5px 6px;
    font-size: 10px;
    white-space: nowrap;
}

/* Los nombres siempre parten del margen izquierdo; corrige centrado externo. */
body.page-ranking #rcRankingTable thead tr:first-child > th:nth-child(3),
body.page-ranking #rcRankingTable tbody > tr > td:nth-child(3),
body.page-ranking #rcRankingTable tbody > tr > td.entity {
    text-align: left !important;
    padding-left: 10px !important;
    padding-right: 3px !important;
}
body.page-ranking table.commercial-compare-table:not(#rcRankingTable) thead tr:first-child > th:first-child,
body.page-ranking table.commercial-compare-table:not(#rcRankingTable) tbody > tr > td.entity {
    text-align: left !important;
    padding-left: 10px !important;
}
/* Barras independientes POR CELDA (no trazos separadores de filas). */
body.page-ranking .commercial-compare-table .rc-mini-cell { text-align: center !important; }
body.page-ranking .commercial-compare-table .rc-mini-pct {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 4px;
    width: 100%;
    min-width: 0;
    line-height: 1.1;
}
body.page-ranking .commercial-compare-table .rc-mini-pct-label {
    display: block;
    font-variant-numeric: tabular-nums;
    line-height: 1.1;
}
body.page-ranking .commercial-compare-table .rc-mini-pct-track {
    display: block;
    width: 100%;
    max-width: 52px;
    height: 4px;
    border-radius: 6px;
    background: rgba(133, 145, 174, .18);
    overflow: hidden;
}
body.page-ranking .commercial-compare-table .rc-mini-pct-fill {
    display: block;
    height: 100%;
    max-width: 100%;
    border-radius: inherit;
    background: var(--rc-mini-accent, #8b5cf6);
}
body.page-ranking .commercial-compare-table .rc-mini-pct--plays  { --rc-mini-accent: #7c6ade; }
body.page-ranking .commercial-compare-table .rc-mini-pct--oferta { --rc-mini-accent: #21a6b6; }
body.page-ranking .commercial-compare-table .rc-mini-pct--bundle { --rc-mini-accent: #d077b5; }
body.page-ranking .commercial-compare-table .rc-mini-pct.rc-mini-no-data .rc-mini-pct-track { visibility: hidden; }
/* Totales: barra algo más visible, sin alterar el suave fondo existente. */
body.page-ranking .commercial-compare-table tr.total-row .rc-mini-pct-fill { filter: saturate(1.1); }

/* UX: mostrar la manita solo en encabezados con ordenacion activa.
 * Misma indicacion visual que Ranking de Productividad; sin cambiar el JS. */
body.page-ranking #rcRankingTable thead th.rc-sortable,
body.page-ranking .commercial-compare-table thead th.matrix-sortable {
    cursor: pointer !important;
}

</style>

</head>
<body class="page-ranking">
<?php
// Sidebar compartido de TalIA, igual al Ranking de Productividad productivo.
$current_page = 'ranking';
include __DIR__ . '/../includes/sidebar.php';
?>

<main class="main">
<section class="topbar">
    <div class="page-title">
        <h1><?= h($title_label) ?> <span class="week-pill"><?= h($periodo === 'mensual' ? 'Mensual · '.$label_periodo_actual : 'Semana '.$semana_actual.' · '.$anio_actual) ?></span></h1>
        <p><?= h($subtitle) ?> · Días hábiles: <?= h($label_col_base) ?> <?= h($dias_habiles_base) ?> / <?= h($label_col_actual) ?> <?= h($dias_habiles_actual) ?></p>
    </div>
    <div class="week-nav">
        <a class="week-btn <?= $periodo === 'semanal' ? 'week-current' : '' ?>" href="?<?= qs(array_merge($_GET, ['periodo'=>'semanal','view'=>'lideres','distrito'=>null,'lider'=>null,'lider_id'=>null,'coach'=>null,'coach_pos'=>null,'vendedor'=>null,'folio'=>null])) ?>">Semanal</a>
        <a class="week-btn <?= $periodo === 'mensual' ? 'week-current' : '' ?>" href="?<?= qs(array_merge($_GET, ['periodo'=>'mensual','view'=>'lideres','distrito'=>null,'lider'=>null,'lider_id'=>null,'coach'=>null,'coach_pos'=>null,'vendedor'=>null,'folio'=>null])) ?>">Mensual</a>
        <?php if ($periodo === 'semanal'): ?>
            <a class="week-btn <?= $has_prev ? '' : 'disabled' ?>" href="?<?= qs(array_merge($_GET, ['periodo'=>'semanal','anio'=>$prev_anio,'semana'=>$prev_semana])) ?>">← Semana <?= h($prev_semana) ?></a>
            <div class="range-dropdown week-range-dropdown">
                <button type="button" class="week-current range-trigger" id="weekRangeTrigger"><?= h($label_periodo_actual) ?></button>
                <div class="range-panel week-range-panel" id="weekRangePanel">
                    <form method="get" id="weekRangeForm">
                        <?php foreach ($_GET as $k => $v): ?>
                            <?php if (!in_array($k, ['dias_semana'], true)): ?>
                                <input type="hidden" name="<?= h($k) ?>" value="<?= h($v) ?>">
                            <?php endif; ?>
                        <?php endforeach; ?>
                        <input type="hidden" name="periodo" value="semanal">
                        <input type="hidden" name="dias_semana" id="diasSemanaInput" value="<?= h(implode(',', $dias_semana_seleccionados)) ?>">

                        <div class="range-panel-title">Selecciona días comparables de Semana <?= h($semana_actual) ?> · <?= h($anio_actual) ?></div>
                        <div class="calendar-grid-real weekday-grid-real" id="weekdayGrid">
                            <div class="calendar-weekday">Lun</div>
                            <div class="calendar-weekday">Mar</div>
                            <div class="calendar-weekday">Mié</div>
                            <div class="calendar-weekday">Jue</div>
                            <div class="calendar-weekday">Vie</div>
                            <div class="calendar-weekday">Sáb</div>
                            <div class="calendar-weekday">Dom</div>

                            <?php for ($dia_num = 1; $dia_num <= 7; $dia_num++): ?>
                                <?php
                                    $disabled_week_day = !in_array($dia_num, $dias_semana_disponibles, true);
                                    $selected_week_day = in_array($dia_num, $dias_semana_seleccionados, true);
                                    $week_day_class = $selected_week_day ? 'selected-start selected-end' : '';
                                    if ($disabled_week_day) $week_day_class .= ' disabled-day';
                                ?>
                                <button type="button"
                                        class="calendar-day weekday-day <?= h(trim($week_day_class)) ?>"
                                        data-day="<?= h($dia_num) ?>"
                                        <?= $disabled_week_day ? 'disabled' : '' ?>>
                                    <?= h($dias_semana_labels[$dia_num]) ?>
                                </button>
                            <?php endfor; ?>
                        </div>
                        <div class="range-actions">
                            <button type="button" class="quick-week" id="weekFullBtn">Semana completa disponible</button>
                            <button type="submit">Aplicar</button>
                        </div>
                    </form>
                </div>
            </div>
            <?php if ($has_next): ?>
                <a class="week-btn" href="?<?= qs(array_merge($_GET, ['periodo'=>'semanal','anio'=>$next_anio,'semana'=>$next_semana])) ?>">Semana <?= h($next_semana) ?> →</a>
            <?php else: ?>
                <span class="week-btn disabled">Semana <?= h($next_semana) ?> →</span>
            <?php endif; ?>
        <?php else:
            $prev_mes_nav = $mes_actual - 1; $prev_anio_mes_nav = $anio_mes_actual;
            if ($prev_mes_nav < 1) { $prev_mes_nav = 12; $prev_anio_mes_nav--; }
            $next_mes_nav = $mes_actual + 1; $next_anio_mes_nav = $anio_mes_actual;
            if ($next_mes_nav > 12) { $next_mes_nav = 1; $next_anio_mes_nav++; }
        ?>
            <?php
                $has_next_month = (
                    $next_anio_mes_nav < $ultimo_anio_datos
                    || ($next_anio_mes_nav == $ultimo_anio_datos && $next_mes_nav <= $ultimo_mes_datos)
                );
            ?>
            <div class="month-nav-row">
                <a class="week-btn" href="?<?= qs(array_merge($_GET, ['periodo'=>'mensual','anio_mes'=>$prev_anio_mes_nav,'mes'=>$prev_mes_nav,'rango_mode'=>'mtd','dia_inicio'=>1,'dia_fin'=>null,'fecha_inicio'=>null,'fecha_fin'=>null])) ?>">← <?= h($meses_es[$prev_mes_nav]) ?></a>
                <div class="range-dropdown">
                    <button type="button" class="week-current range-trigger" id="rangeTrigger"><?= h($label_periodo_actual) ?></button>
                    <div class="range-panel" id="rangePanel">
                        <form method="get" id="rangeForm">
                            <?php foreach ($_GET as $k => $v): ?>
                                <?php if (!in_array($k, ['dia_inicio','dia_fin','fecha_inicio','fecha_fin','rango_mode'], true)): ?>
                                    <input type="hidden" name="<?= h($k) ?>" value="<?= h($v) ?>">
                                <?php endif; ?>
                            <?php endforeach; ?>
                            <input type="hidden" name="rango_mode" value="custom">
                            <input type="hidden" name="fecha_inicio" id="fechaInicioInput" value="<?= h($fecha_inicio_actual) ?>">
                            <input type="hidden" name="fecha_fin" id="fechaFinInput" value="<?= h($fecha_fin_actual) ?>">
                            <input type="hidden" name="dia_inicio" id="diaInicioInput" value="<?= h($dia_inicio_actual) ?>">
                            <input type="hidden" name="dia_fin" id="diaFinInput" value="<?= h($dia_fin_actual) ?>">

                            <?php
                                // Navegación DENTRO del calendario. A diferencia de las flechas externas,
                                // conserva el modo actual (custom/completo) y el rango de días cuando aplica.
                                $calendar_prev_params = array_merge($_GET, [
                                    'periodo'=>'mensual',
                                    'anio_mes'=>$prev_anio_mes_nav,
                                    'mes'=>$prev_mes_nav,
                                    'rango_mode'=>$rango_mode
                                ]);
                                $calendar_next_params = array_merge($_GET, [
                                    'periodo'=>'mensual',
                                    'anio_mes'=>$next_anio_mes_nav,
                                    'mes'=>$next_mes_nav,
                                    'rango_mode'=>$rango_mode
                                ]);
                                if ($rango_mode === 'completo') {
                                    $calendar_prev_params['dia_inicio'] = null;
                                    $calendar_prev_params['dia_fin'] = null;
                                    $calendar_next_params['dia_inicio'] = null;
                                    $calendar_next_params['dia_fin'] = null;
                                }
                            ?>
                            <div class="range-panel-title" style="display:flex;align-items:center;justify-content:space-between;gap:10px;">
                                <a class="calendar-month-nav" href="?<?= qs($calendar_prev_params) ?>" title="Mes anterior" style="text-decoration:none;font-weight:800;font-size:20px;line-height:1;">‹</a>
                                <span>Selecciona rango de <?= h($meses_es[$mes_actual]) ?> <?= h($anio_mes_actual) ?></span>
                                <?php if ($has_next_month): ?>
                                    <a class="calendar-month-nav" href="?<?= qs($calendar_next_params) ?>" title="Mes siguiente" style="text-decoration:none;font-weight:800;font-size:20px;line-height:1;">›</a>
                                <?php else: ?>
                                    <span class="calendar-month-nav" aria-disabled="true" style="opacity:.25;font-weight:800;font-size:20px;line-height:1;">›</span>
                                <?php endif; ?>
                            </div>
                            <div class="calendar-grid-real" id="calendarGrid"
     data-start-date="<?= h($fecha_inicio_actual) ?>"
     data-end-date="<?= h($fecha_fin_actual) ?>"
     data-display-year="<?= h($anio_mes_actual) ?>"
     data-display-month="<?= h($mes_actual) ?>">

    <div class="calendar-weekday">Lun</div>
    <div class="calendar-weekday">Mar</div>
    <div class="calendar-weekday">Mié</div>
    <div class="calendar-weekday">Jue</div>
    <div class="calendar-weekday">Vie</div>
    <div class="calendar-weekday">Sáb</div>
    <div class="calendar-weekday">Dom</div>

    <?php
        $calendar_cursor = clone $calendar_grid_start;
        for ($cell = 0; $cell < 42; $cell++):
            $cell_date = $calendar_cursor->format('Y-m-d');
            $cell_day = (int)$calendar_cursor->format('j');
            $cell_month = (int)$calendar_cursor->format('n');
            $classes = [];
            if ($cell_month !== $mes_actual) $classes[] = 'adjacent-month';
            if ($cell_date === $fecha_inicio_actual) $classes[] = 'selected-start';
            if ($cell_date === $fecha_fin_actual) $classes[] = 'selected-end';
            if ($cell_date > $fecha_inicio_actual && $cell_date < $fecha_fin_actual) $classes[] = 'in-range';
            $disabled = ($cell_date > $calendar_max_date);
            if ($disabled) $classes[] = 'disabled-date';
    ?>
        <button
            type="button"
            class="calendar-day <?= h(implode(' ', $classes)) ?>"
            data-date="<?= h($cell_date) ?>"
            data-day="<?= h($cell_day) ?>"
            <?= $disabled ? 'disabled' : '' ?>
        ><?= h($cell_day) ?></button>
    <?php
            $calendar_cursor->modify('+1 day');
        endfor;
    ?>
</div>

                            <div class="range-summary">
                                <span id="rangeSummary"><?= h($label_periodo_base) ?> vs <?= h($label_periodo_actual) ?></span>
                            </div>

		<div class="range-actions">
    			<a class="quick-range <?= ($rango_mode === 'completo') ? 'active' : '' ?>"
       				style="<?= ($rango_mode === 'completo') ? 'background:linear-gradient(135deg,#7A2BFF,#FF0AC8)!important;color:#fff!important;box-shadow:0 8px 18px rgba(122,43,255,.18)!important;' : '' ?>"
       					href="?<?= qs(array_merge($_GET, [
            					'periodo'=>'mensual',
            					'rango_mode'=>'completo',
            					'dia_inicio'=>null,
            					'dia_fin'=>null,
            					'fecha_inicio'=>null,
            					'fecha_fin'=>null
        			])) ?>">Mes completo</a>

    			<button type="submit">Aplicar</button>
		</div>

                        </form>
                    </div>
                </div>
                <?php if ($has_next_month): ?>
                    <a class="week-btn" href="?<?= qs(array_merge($_GET, ['periodo'=>'mensual','anio_mes'=>$next_anio_mes_nav,'mes'=>$next_mes_nav,'rango_mode'=>'mtd','dia_inicio'=>1,'dia_fin'=>null,'fecha_inicio'=>null,'fecha_fin'=>null])) ?>"><?= h($meses_es[$next_mes_nav]) ?> →</a>
                <?php else: ?>
                    <span class="week-btn disabled"><?= h($meses_es[$next_mes_nav]) ?> →</span>
                <?php endif; ?>
            </div>


        <?php endif; ?>
    </div>
</section>
<section class="breadcrumb-card">
    <div class="breadcrumb-top">
        <div>
            <div class="breadcrumb-title">Nivel de análisis</div>
            <div class="breadcrumb-path">
                <?php if ($view === 'lideres'): ?>
                    <span class="breadcrumb-current">🏆 Ranking Líder</span>
                    <a class="breadcrumb-link" href="<?= h($ranking_coach_link) ?>">👥 Ranking Coach</a>
                <?php elseif ($view === 'ranking_coach'): ?>
                    <a class="breadcrumb-link" href="<?= h($base_link) ?>">🏆 Ranking Líder</a>
                    <span class="breadcrumb-current">👥 Ranking Coach</span>
                <?php else: ?>
                    <a class="breadcrumb-link" href="<?= h($base_link) ?>">🏆 Ranking Líder</a>
                    <a class="breadcrumb-link" href="<?= h($ranking_coach_link) ?>">👥 Ranking Coach</a>
                    <span class="breadcrumb-sep">›</span>
                    <?php if ($view === 'coaches'): ?>
                        <span class="breadcrumb-current">👤 <?= h($lider_param) ?></span>
                    <?php elseif (!$query_error && $view === 'vendedores'): ?>
                        <a class="breadcrumb-link" href="<?= h($lider_link) ?>">👤 <?= h($lider_param) ?></a>
                        <span class="breadcrumb-sep">›</span>
                        <span class="breadcrumb-current">🧭 <?= h($coach_param) ?></span>
                    <?php else: ?>
                        <a class="breadcrumb-link" href="<?= h($lider_link) ?>">👤 <?= h($lider_param) ?></a>
                        <span class="breadcrumb-sep">›</span>
                        <a class="breadcrumb-link" href="<?= h($coach_link) ?>">🧭 <?= h($coach_param) ?></a>
                        <span class="breadcrumb-sep">›</span>
                        <span class="breadcrumb-current">🧑‍💼 <?= h($vendedor_param) ?></span>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
            <?php if (!in_array($view, ['lideres','ranking_coach'], true)): ?><div class="context-chip">Distrito: <?= h($distrito_param) ?></div><?php endif; ?>
        </div>
        <div class="level-actions">
            <?php if (!in_array($view, ['lideres','ranking_coach'], true)): ?><a class="level-action" href="<?= h($base_link) ?>">← Ver líderes</a><?php endif; ?>
            <?php if ($view === 'vendedores' || $view === 'ventas'): ?><a class="level-action primary" href="<?= h($lider_link) ?>">← Ver coaches</a><?php endif; ?>
            <?php if ($view === 'ventas'): ?><a class="level-action primary" href="<?= h($coach_link) ?>">← Ver vendedores</a><?php endif; ?>
        </div>
    </div>
</section>

<?php if ($query_error): ?><div class="error">Error al generar ranking: <?= h($query_error) ?></div><?php endif; ?>

<?php
/* Conciliacion comercial interna del motor v0.5.1.
 * Se conserva en $rank05_auditoria para trazabilidad tecnica,
 * pero no se presenta en la interfaz operativa del Ranking.
 */
?>


<?php if ($query_error): ?>
<section class="table-card" style="padding:20px"><strong>No se muestran indicadores porque el motor no pudo calcularlos.</strong><p>Corrige el error informado arriba y vuelve a cargar la página.</p></section>
<?php elseif (!in_array($view, ['ventas','vendedores'], true)): ?>
<?php
// Misma taxonomia y orden que el nivel Vendedor del archivo base.
$dimensionesRc = [
    ['campo'=>'doble_play','rotulo'=>'% 2P'],
    ['campo'=>'triple_play','rotulo'=>'% 3P'],
    ['campo'=>'residencial','rotulo'=>'% RES.'],
    ['campo'=>'negocios','rotulo'=>'% NEG.'],
    ['campo'=>'no_bundle','rotulo'=>'% NO BUNDLE'],
    ['campo'=>'bundle','rotulo'=>'% BUNDLE'],
];
$rcPct = static fn($n,$total): ?int => (float)$total > 0 ? (int)round(100*(float)$n/(float)$total) : null;
$rcArpu = static fn($a): ?float => (int)($a['arpu_cuentas']??0)>0
    ? (float)$a['arpu_ingreso_neto']/(int)$a['arpu_cuentas'] : null;
$rcDif = static fn($a,$b): ?float => $a === null || $b === null ? null : $b-$a;
$rcPctDif = static fn($a,$b): ?float => $a === null || $b === null || $a<=0 ? null : ($b-$a)/$a*100;
$rcFmtDif = static fn($d): string => $d === null ? '—'
    : (($d>0?'+':($d<0?'−':'')) . '$'.fmt_num(abs($d),2));
$rcFmtPctDif = static fn($d): string => $d === null ? '—'
    : (($d>0?'+':($d<0?'−':'')) . fmt_num(abs($d),1).'%');
// La vista HC permanece utilizable aun si falta el archivo del Motor Comercial.
$rcEmpty = class_exists('MotorComercial') ? MotorComercial::resumenVacio() : [
    'total'=>0,'doble_play'=>0,'triple_play'=>0,'play_sin_clasificar'=>0,
    'residencial'=>0,'negocios'=>0,'oferta_sin_clasificar'=>0,
    'no_bundle'=>0,'bundle'=>0,'bundle_sin_clasificar'=>0,
    'arpu'=>null,'arpu_ingreso_neto'=>0.0,'arpu_cuentas'=>0,
    'arpu_fuente_catalogo'=>0,'arpu_precio_ambiguo'=>0,
    'instalacion_no_encontrada'=>0,'instalacion_plan_ambiguo'=>0,
    'catalogo_sin_match'=>0,'catalogo_ambiguo'=>0
];
$rcTotalBase = $rcEmpty;
$rcTotalActual = $rcEmpty;
if ($comercial05_ok) {
    foreach ($rows as $rr) {
        rc_agregar_comercial($rcTotalBase,$rr['_mc_base']);
        rc_agregar_comercial($rcTotalActual,$rr['_mc_actual']);
    }
}
$rcHead = $view === 'lideres' ? 'Líder' : 'Coach';
$rcCardArpuBase = $comercial05_ok ? $rcArpu($rcTotalBase) : null;
$rcCardArpuActual = $comercial05_ok ? $rcArpu($rcTotalActual) : null;
$rcCardMix3pBase = $comercial05_ok ? $rcPct($rcTotalBase['triple_play'], $tot['ins_sem_base']) : null;
$rcCardMix3pActual = $comercial05_ok ? $rcPct($rcTotalActual['triple_play'], $tot['ins_sem_actual']) : null;
$rcCardBundleBase = $comercial05_ok ? $rcPct($rcTotalBase['bundle'], $tot['ins_sem_base']) : null;
$rcCardBundleActual = $comercial05_ok ? $rcPct($rcTotalActual['bundle'], $tot['ins_sem_actual']) : null;
?>
<section class="cards">
    <div class="card"><div class="label">Instalaciones <?= h($label_col_actual) ?></div><div class="value" id="rc-kpi-ins"><?= fmt_num($tot['ins_sem_actual']) ?></div><div class="hint"><?= h($label_col_base) ?>: <span id="rc-kpi-ins-base"><?= fmt_num($tot['ins_sem_base']) ?></span></div></div>
    <div class="card"><div class="label">ARPU <?= h($label_col_actual) ?></div><div class="value" id="rc-kpi-arpu"><?= $rcCardArpuActual === null ? '—' : '$'.fmt_num($rcCardArpuActual,2) ?></div><div class="hint"><?= h($label_col_base) ?>: <span id="rc-kpi-arpu-base"><?= $rcCardArpuBase === null ? '—' : '$'.fmt_num($rcCardArpuBase,2) ?></span></div></div>
    <div class="card"><div class="label">Mix 3P <?= h($label_col_actual) ?></div><div class="value" id="rc-kpi-3p"><?= $rcCardMix3pActual === null ? '—' : fmt_num($rcCardMix3pActual).'%' ?></div><div class="hint"><?= h($label_col_base) ?>: <span id="rc-kpi-3p-base"><?= $rcCardMix3pBase === null ? '—' : fmt_num($rcCardMix3pBase).'%' ?></span></div></div>
    <div class="card"><div class="label">Mix Bundle <?= h($label_col_actual) ?></div><div class="value" id="rc-kpi-bundle"><?= $rcCardBundleActual === null ? '—' : fmt_num($rcCardBundleActual).'%' ?></div><div class="hint"><?= h($label_col_base) ?>: <span id="rc-kpi-bundle-base"><?= $rcCardBundleBase === null ? '—' : fmt_num($rcCardBundleBase).'%' ?></span></div></div>
</section>
<?php if (!$comercial05_ok): ?>
<section class="table-card" style="padding:15px 20px; margin-bottom:16px">
  <strong>Motor HC operativo · Indicadores comerciales no disponibles.</strong>
  <p><?= h($comercial05_error ?: 'No fue posible conciliar los datos comerciales con el HC certificado.') ?></p>
  <p>Las instalaciones certificadas continúan visibles, sin atribución comercial no verificada.</p>
</section>
<?php endif; ?>
<section class="filters">
    <?php if (count($districts) > 1): ?>
        <span class="filter-label">Distrito:</span>
        <button class="filter-btn active" data-district="ALL">Todos</button>
        <?php foreach ($districts as $d): ?><button class="filter-btn" data-district="<?= h($d) ?>"><?= h($d) ?></button><?php endforeach; ?>
    <?php else: ?>
        <span class="filter-label">Vista:</span><span class="context-chip"><?= h($title_label) ?></span>
    <?php endif; ?>
    <span class="counter" id="visibleCounter">Mostrando <?= count($rows) ?> registros</span>
</section>
<section class="table-card">
    <div class="table-head">
        <strong><?= h($title_label) ?></strong>
        <span>Comparativo comercial <?= h($label_col_base) ?> vs <?= h($label_col_actual) ?> · <?= $view === 'lideres' ? 'Selecciona un líder para ver coaches' : 'Selecciona un coach para ver vendedores' ?></span>
    </div>
    <div class="table-wrap">
        <table class="sales-table commercial-compare-table rc-summary-table" id="rcRankingTable" style="width:100%; min-width:0; table-layout:fixed">
        <colgroup>
            <col style="width:2.87977%">
            <col style="width:6.83945%">
            <col style="width:11.41865%">
            <col style="width:5.50000%">
            <col style="width:4.24766%">
            <col style="width:4.24766%">
            <col style="width:3.16775%">
            <col style="width:4.10367%">
            <col style="width:5.18359%">
            <col style="width:5.18359%">
            <col style="width:5.47156%">
            <col style="width:4.60763%">
            <col style="width:3.09575%">
            <col style="width:3.09575%">
            <col style="width:3.09575%">
            <col style="width:3.09575%">
            <col style="width:3.09575%">
            <col style="width:3.09575%">
            <col style="width:3.09575%">
            <col style="width:3.09575%">
            <col style="width:3.09575%">
            <col style="width:3.09575%">
            <col style="width:3.09575%">
            <col style="width:3.09575%">
        </colgroup>
            <thead>
                <tr>
                    <th rowspan="2" class="center">#</th>
                    <th rowspan="2">Distrito</th>
                    <th rowspan="2"><?= h($rcHead) ?></th>
                    <th rowspan="2" class="center rc-sortable" data-sort="antiguedad_promedio_actual_meses">Antigüedad prom.<br>equipo <span class="sort-icon">↕</span></th>
                    <th rowspan="2" class="num rc-sortable" data-sort="ins_base">INS<br><?= h($label_col_base) ?> <span class="sort-icon">↕</span></th>
                    <th rowspan="2" class="num rc-sortable" data-sort="ins_actual">INS<br><?= h($label_col_actual) ?> <span class="sort-icon">↕</span></th>
                    <th rowspan="2" class="num rc-sortable" data-sort="dif">Dif. <span class="sort-icon">↕</span></th>
                    <th rowspan="2" class="center rc-sortable" data-sort="pct_dif">% Dif. <span class="sort-icon">↕</span></th>
                    <th colspan="4" class="group center">ARPU</th>
                    <th colspan="4" class="group center">PLAYS</th>
                    <th colspan="4" class="group center">OFERTA (RESIDENCIAL / NEGOCIOS)</th>
                    <th colspan="4" class="group center">BUNDLES</th>
                </tr>
                <tr>
                    <th class="num rc-sortable" data-sort="arpu_base">$ARPU<br><?= h($label_col_base) ?> <span class="sort-icon">↕</span></th>
                    <th class="num rc-sortable" data-sort="arpu_actual">$ARPU<br><?= h($label_col_actual) ?> <span class="sort-icon">↕</span></th>
                    <th class="num rc-sortable" data-sort="arpu_dif">DIF $ <span class="sort-icon">↕</span></th>
                    <th class="center rc-sortable" data-sort="arpu_pct_dif">% DIF <span class="sort-icon">↕</span></th>
                    <?php foreach ($dimensionesRc as $dim): ?>
                        <th class="center rc-sortable" data-sort="pct_<?= h($dim['campo']) ?>_base"><?= h($dim['rotulo']) ?><br><?= h($label_col_base) ?> <span class="sort-icon">↕</span></th>
                        <th class="center rc-sortable" data-sort="pct_<?= h($dim['campo']) ?>_actual"><?= h($dim['rotulo']) ?><br><?= h($label_col_actual) ?> <span class="sort-icon">↕</span></th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
                <?php $rcRank=1; foreach ($rows as $r):
                    $nb=(int)$r['ins_sem_base']; $na=(int)$r['ins_sem_actual'];
                    $nd=$na-$nb; $np=$rcPct($nd,$nb);
                    $cb=$comercial05_ok ? $r['_mc_base'] : $rcEmpty;
                    $ca=$comercial05_ok ? $r['_mc_actual'] : $rcEmpty;
                    $ab=$comercial05_ok ? $rcArpu($cb) : null;
                    $aa=$comercial05_ok ? $rcArpu($ca) : null;
                    $ad=$rcDif($ab,$aa); $ap=$rcPctDif($ab,$aa);
                    $rcUrl = $view === 'lideres'
                        ? '?' . qs(array_merge($nav_estado,['view'=>'coaches','distrito'=>$r['distrito'],'lider'=>$r['lider'],'lider_id'=>$r['lider_id']]))
                        : '?' . qs(array_merge($nav_estado,['view'=>'vendedores','distrito'=>$r['distrito'],'lider'=>$r['lider'],'lider_id'=>$r['lider_id'],'coach'=>$r['coach'],'coach_pos'=>$r['coach_pos']]));
                    $rcData = [ 'ins_base'=>$nb, 'ins_actual'=>$na, 'base'=>$cb, 'actual'=>$ca ];
                    $rcSort = ['antiguedad_promedio_actual_meses'=>$r['antiguedad_promedio_actual_meses']??-1,
                        'ins_base'=>$nb,'ins_actual'=>$na,'dif'=>$nd,'pct_dif'=>$np,
                        'arpu_base'=>$ab,'arpu_actual'=>$aa,'arpu_dif'=>$ad,'arpu_pct_dif'=>$ap];
                    foreach ($dimensionesRc as $dim) {
                        $f=$dim['campo'];
                        $rcSort['pct_'.$f.'_base']=$comercial05_ok?$rcPct($cb[$f],$nb):null;
                        $rcSort['pct_'.$f.'_actual']=$comercial05_ok?$rcPct($ca[$f],$na):null;
                    }
                ?>
                <tr class="rc-row" data-district="<?= h($r['distrito']) ?>" data-href="<?= h($rcUrl) ?>"
                    data-rc-metrics="<?= h(json_encode($rcData,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE)) ?>"
                    data-antig-sum="<?= h($r['antiguedad_suma_meses_actual'] ?? 0) ?>"
                    data-antig-count="<?= h($r['antiguedad_con_fecha_actual'] ?? 0) ?>"
                    <?php foreach ($rcSort as $k=>$v): ?>data-<?= h($k) ?>="<?= $v===null?'-999999':h($v) ?>" <?php endforeach; ?>>
                    <td class="center"><span class="rank"><?= $rcRank++ ?></span></td>
                    <td class="district"><?= h($r['distrito']) ?></td>
                    <td class="entity"><?= h($r['entidad']) ?></td>
                    <td class="center" title="<?= h(($r['antiguedad_con_fecha_actual'] ?? 0).' de '.($r['antiguedad_ocupados_actual'] ?? 0).' vendedores con fecha de alta válida') ?>"><?= h($r['antiguedad_promedio_actual'] ?? '-') ?></td>
                    <td class="num"><?= fmt_num($nb) ?></td>
                    <td class="num"><?= fmt_num($na) ?></td>
                    <td class="num"><?= fmt_num($nd) ?></td>
                    <td class="center"><span class="badge <?= pct_class($np) ?>"><?= $np===null?'—':fmt_num($np).'%' ?></span></td>
                    <td class="num"><?= $ab===null?'—':'$'.fmt_num($ab,2) ?></td>
                    <td class="num"><?= $aa===null?'—':'$'.fmt_num($aa,2) ?></td>
                    <td class="num"><?= $rcFmtDif($ad) ?></td>
                    <td class="center"><span class="badge <?= pct_class($ap) ?>"><?= $rcFmtPctDif($ap) ?></span></td>
                    <?php foreach ($dimensionesRc as $dim): $f=$dim['campo'];
                        $pb=$comercial05_ok?$rcPct($cb[$f],$nb):null;
                        $pa=$comercial05_ok?$rcPct($ca[$f],$na):null; ?>
                        <td class="center rc-mini-cell"><?= rc_mini_pct($pb, $f) ?></td>
                        <td class="center rc-mini-cell"><?= rc_mini_pct($pa, $f) ?></td>
                    <?php endforeach; ?>
                </tr>
                <?php endforeach; ?>
                <tr class="total-row" id="rcTotalRow">
                    <td></td><td></td><td>TOTAL</td>
                    <td class="center" data-rc-total="antiguedad_promedio_actual"><?= h($tot['antiguedad_promedio_actual'] ?? '-') ?></td>
                    <td class="num" data-rc-total="ins_base"><?= fmt_num($tot['ins_sem_base']) ?></td>
                    <td class="num" data-rc-total="ins_actual"><?= fmt_num($tot['ins_sem_actual']) ?></td>
                    <td class="num" data-rc-total="dif"><?= fmt_num($tot['dif']) ?></td>
                    <td class="center"><span class="badge <?= pct_class($tot['pct_dif']) ?>" data-rc-total="pct_dif"><?= $tot['pct_dif']===null?'—':fmt_num($tot['pct_dif']).'%' ?></span></td>
                    <?php $tAb=$comercial05_ok?$rcArpu($rcTotalBase):null; $tAa=$comercial05_ok?$rcArpu($rcTotalActual):null; ?>
                    <td class="num" data-rc-total="arpu_base"><?= $tAb===null?'—':'$'.fmt_num($tAb,2) ?></td>
                    <td class="num" data-rc-total="arpu_actual"><?= $tAa===null?'—':'$'.fmt_num($tAa,2) ?></td>
                    <td class="num" data-rc-total="arpu_dif"><?= $rcFmtDif($rcDif($tAb,$tAa)) ?></td>
                    <td class="center"><span class="badge <?= pct_class($rcPctDif($tAb,$tAa)) ?>" data-rc-total="arpu_pct_dif"><?= $rcFmtPctDif($tAb===null||$tAa===null?null:$rcPctDif($tAb,$tAa)) ?></span></td>
                    <?php foreach ($dimensionesRc as $dim): $f=$dim['campo'];
                        $tb=$comercial05_ok?$rcPct($rcTotalBase[$f],$tot['ins_sem_base']):null;
                        $ta=$comercial05_ok?$rcPct($rcTotalActual[$f],$tot['ins_sem_actual']):null; ?>
                        <td class="center rc-mini-cell" data-rc-total="pct_<?= h($f) ?>_base"><?= rc_mini_pct($tb, $f) ?></td>
                        <td class="center rc-mini-cell" data-rc-total="pct_<?= h($f) ?>_actual"><?= rc_mini_pct($ta, $f) ?></td>
                    <?php endforeach; ?>
                </tr>
            </tbody>
        </table>
    </div>
</section>
<?php elseif ($view === 'vendedores'): ?>
<?php
/**
 * TALIA - COMPARATIVO COMERCIAL VENDEDOR (FORMATO PROD 10-OCT-2026)
 * ----------------------------------------------------------
 * Mismo universo certificado del Motor HC para BASE y ACTUAL.
 * Mix = cuentas clasificadas / TODAS las cuentas HC del MISMO periodo.
 * ARPU se agrega por importe neto y cuentas validas (no por promedio simple
 * de ARPU entre vendedores). Si no existe ARPU en BASE o ACTUAL, DIF/%DIF
 * permanecen sin dato. Motor Comercial y Motor HC no se modifican aqui.
 */
$total_coach = 0;
$mejor_vendedor = '';
$mejor_total = -1;
$camposComerciales05 = [
    'doble_play','triple_play','play_sin_clasificar',
    'residencial','negocios','oferta_sin_clasificar',
    'no_bundle','bundle','bundle_sin_clasificar',
    'catalogo_sin_match','catalogo_ambiguo',
    'instalacion_no_encontrada','instalacion_plan_ambiguo',
    'arpu_fuente_catalogo','arpu_precio_ambiguo'
];
$sum05 = array_fill_keys([
    'ins_base','ins_actual',
    'arpu_cuentas_base','arpu_cuentas_actual',
    'arpu_neto_base','arpu_neto_actual'
], 0);
foreach ($camposComerciales05 as $campo05) {
    $sum05[$campo05.'_base'] = 0;
    $sum05[$campo05.'_actual'] = 0;
}
foreach ($coach_matrix as $v) {
    $ventas_actual_v = (int)($v['ins_actual'] ?? 0);
    $total_coach += $ventas_actual_v;
    if ($ventas_actual_v > $mejor_total) {
        $mejor_total = $ventas_actual_v;
        $mejor_vendedor = (string)($v['vendedor'] ?? '');
    }
    foreach ($sum05 as $campo05 => &$valor05) {
        $valor05 += (float)($v[$campo05] ?? 0);
    }
    unset($valor05);
}
// ARPU TOTAL = suma de importes netos / suma de cuentas con precio valido.
$arpuTotBase05 = $sum05['arpu_cuentas_base'] > 0
    ? $sum05['arpu_neto_base'] / $sum05['arpu_cuentas_base'] : null;
$arpuTotActual05 = $sum05['arpu_cuentas_actual'] > 0
    ? $sum05['arpu_neto_actual'] / $sum05['arpu_cuentas_actual'] : null;
$pct_mc05 = static function($parte, $total): ?int {
    return (float)$total > 0 ? (int)round(100 * (float)$parte / (float)$total) : null;
};
$arpuDif05 = static function($base, $actual): ?float {
    return $base === null || $actual === null ? null : (float)$actual-(float)$base;
};
$arpuPctDif05 = static function($base, $actual): ?float {
    return $base === null || $actual === null || (float)$base <= 0
        ? null : (100 * ((float)$actual-(float)$base) / (float)$base);
};
$fmtDifArpu05 = static function($dif): string {
    if ($dif === null) return '—';
    $v = (float)$dif;
    return ($v > 0 ? '+' : ($v < 0 ? '−' : '')).'$'.fmt_num(abs($v), 2);
};
$fmtPctArpu05 = static function($pct): string {
    if ($pct === null) return '—';
    $v = (float)$pct;
    return ($v > 0 ? '+' : ($v < 0 ? '−' : '')).fmt_num(abs($v), 1).'%';
};
// Orden solicitado: cada dimensión BASE y ACTUAL, seguida por la siguiente.
$dimensiones05 = [
    ['campo'=>'doble_play', 'rotulo'=>'% 2P'],
    ['campo'=>'triple_play', 'rotulo'=>'% 3P'],
    ['campo'=>'residencial', 'rotulo'=>'% RES.'],
    ['campo'=>'negocios', 'rotulo'=>'% NEG.'],
    ['campo'=>'no_bundle', 'rotulo'=>'% NO BUNDLE'],
    ['campo'=>'bundle', 'rotulo'=>'% BUNDLE'],
];
$antiguedad_prom_equipo = rank05_antiguedad_texto_meses($coach_resumen_actual['antiguedad_promedio_meses'] ?? null);
$antiguedad_validos_equipo = (int)($coach_resumen_actual['antiguedad_con_fecha'] ?? 0);
$antiguedad_ocupados_equipo = (int)($coach_resumen_actual['antiguedad_ocupados'] ?? 0);
?>
<section class="cards">
    <div class="card"><div class="label">Instalaciones del coach <?= h($label_col_actual) ?></div><div class="value"><?= fmt_num($total_coach) ?></div><div class="hint">Periodo actual: <?= h($label_periodo_actual) ?></div></div>
    <div class="card"><div class="label">Vendedores considerados</div><div class="value"><?= fmt_num(count($coach_matrix)) ?></div><div class="hint" title="<?= h($antiguedad_validos_equipo.' de '.$antiguedad_ocupados_equipo.' vendedores ocupados con fecha de alta válida') ?>">Estructura <?= h($label_col_base) ?> o <?= h($label_col_actual) ?><br><strong>Antigüedad prom. equipo: <?= h($antiguedad_prom_equipo) ?></strong></div></div>
    <div class="card"><div class="label">Mejor vendedor</div><div class="value" style="font-size:1.05rem"><?= h($mejor_vendedor ?: '-') ?></div><div class="hint"><?= fmt_num(max(0,$mejor_total)) ?> instalaciones</div></div>
    <div class="card"><div class="label">Coach</div><div class="value" style="font-size:1.05rem"><?= h($coach_param) ?></div><div class="hint">Líder: <?= h($lider_param) ?></div></div>
</section>
<?php if (!$comercial05_ok): ?>
<section class="table-card" style="padding:15px 20px; margin-bottom:16px">
    <strong>Motor HC operativo · Mix comercial no disponible.</strong>
    <p><?= h($comercial05_error ?: 'No se ha podido obtener clasificación comercial.') ?></p>
    <p>No se alteran las instalaciones de los vendedores. Verifica el motor en <code>includes/motor_comercial.php</code>.</p>
</section>
<?php endif; ?>
<section class="table-card">
    <div class="table-head">
        <strong>Resumen comparativo por vendedor del coach</strong>
        <span>ARPU, Plays, Oferta y Bundles: <?= h($label_col_base) ?> vs <?= h($label_col_actual) ?> · Universo Motor HC v0.6.4 · Todos los orígenes</span>
    </div>
    <div class="table-wrap">
        <table class="sales-table commercial-compare-table" style="min-width:2390px">
            <thead>
                <tr>
                    <th rowspan="2">Nombre vendedor</th>
                    <th rowspan="2" class="center matrix-sortable" data-sort="antiguedad">Antigüedad <span class="sort-icon">↕</span></th>
                    <th rowspan="2" class="num matrix-sortable" data-sort="ins_base">INS<br><?= h($label_col_base) ?> <span class="sort-icon">↕</span></th>
                    <th rowspan="2" class="num matrix-sortable" data-sort="ins_actual">INS<br><?= h($label_col_actual) ?> <span class="sort-icon">↕</span></th>
                    <th rowspan="2" class="num matrix-sortable" data-sort="dif">Dif. <span class="sort-icon">↕</span></th>
                    <th rowspan="2" class="center matrix-sortable" data-sort="pct_dif">% Dif. <span class="sort-icon">↕</span></th>
                    <th colspan="4" class="group center">ARPU</th>
                    <th colspan="4" class="group center">PLAYS</th>
                    <th colspan="4" class="group center">OFERTA (RESIDENCIAL / NEGOCIOS)</th>
                    <th colspan="4" class="group center">BUNDLES</th>
                </tr>
                <tr>
                    <th class="num matrix-sortable" data-sort="arpu_base">$ARPU<br><?= h($label_col_base) ?> <span class="sort-icon">↕</span></th>
                    <th class="num matrix-sortable" data-sort="arpu_actual">$ARPU<br><?= h($label_col_actual) ?> <span class="sort-icon">↕</span></th>
                    <th class="num matrix-sortable" data-sort="arpu_dif">DIF $ <span class="sort-icon">↕</span></th>
                    <th class="center matrix-sortable" data-sort="arpu_pct_dif">% DIF <span class="sort-icon">↕</span></th>
                    <?php foreach ($dimensiones05 as $dimension05): ?>
                        <th class="center matrix-sortable" data-sort="pct_<?= h($dimension05['campo']) ?>_base"><?= h($dimension05['rotulo']) ?><br><?= h($label_col_base) ?> <span class="sort-icon">↕</span></th>
                        <th class="center matrix-sortable" data-sort="pct_<?= h($dimension05['campo']) ?>_actual"><?= h($dimension05['rotulo']) ?><br><?= h($label_col_actual) ?> <span class="sort-icon">↕</span></th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($coach_matrix as $v): ?>
                <?php
                    $ins_base_v = (int)($v['ins_base'] ?? 0);
                    $ins_actual_v = (int)($v['ins_actual'] ?? 0);
                    $dif_v = $ins_actual_v - $ins_base_v;
                    $pct_v = $pct_mc05($dif_v, $ins_base_v);
                    $ab05 = $comercial05_ok ? ($v['arpu_base'] ?? null) : null;
                    $aa05 = $comercial05_ok ? ($v['arpu_actual'] ?? null) : null;
                    $difArpu05 = $arpuDif05($ab05, $aa05);
                    $pctArpu05 = $arpuPctDif05($ab05, $aa05);
                    $mixPct05 = [];
                    foreach ($dimensiones05 as $dimension05) {
                        $campo05 = $dimension05['campo'];
                        $mixPct05[$campo05.'_base'] = $comercial05_ok
                            ? $pct_mc05($v[$campo05.'_base'] ?? 0, $ins_base_v) : null;
                        $mixPct05[$campo05.'_actual'] = $comercial05_ok
                            ? $pct_mc05($v[$campo05.'_actual'] ?? 0, $ins_actual_v) : null;
                    }
                    $antig_meses = (int)($v['antiguedad_meses'] ?? 0);
                    $estado_hc_base_v = strtoupper(trim((string)($v['estado_hc_base'] ?? 'ACTIVO')));
                    $estado_hc_actual_v = strtoupper(trim((string)($v['estado_hc_actual'] ?? 'ACTIVO')));
                    $standby_base_v = array_values($v['standby_eventos_base'] ?? []);
                    $standby_actual_v = array_values($v['standby_eventos_actual'] ?? []);
                ?>
                <tr class="matrix-row"
                    data-antiguedad="<?= h($antig_meses) ?>"
                    data-ins_base="<?= h($ins_base_v) ?>" data-ins_actual="<?= h($ins_actual_v) ?>"
                    data-dif="<?= h($dif_v) ?>" data-pct_dif="<?= h($pct_v ?? -999999) ?>"
                    data-arpu_base="<?= h($ab05 ?? -999999) ?>" data-arpu_actual="<?= h($aa05 ?? -999999) ?>"
                    data-arpu_dif="<?= h($difArpu05 ?? -999999) ?>" data-arpu_pct_dif="<?= h($pctArpu05 ?? -999999) ?>"
                    <?php foreach ($dimensiones05 as $dimension05):
                        $campo05=$dimension05['campo']; ?>
                        data-pct_<?= h($campo05) ?>_base="<?= h($mixPct05[$campo05.'_base'] ?? -999999) ?>"
                        data-pct_<?= h($campo05) ?>_actual="<?= h($mixPct05[$campo05.'_actual'] ?? -999999) ?>"
                    <?php endforeach; ?>>
                    <td class="entity">
                        <?= h($v['vendedor']) ?>
                        <?php foreach ($standby_base_v as $ev_sb):
                            $tipo_sb = strtoupper(trim((string)($ev_sb['tipo_standby'] ?? 'STANDBY')));
                            $title_sb = trim((string)($ev_sb['responsable_rol'] ?? '').' · '.(string)($ev_sb['responsable_nombre'] ?? ''));
                        ?>
                            <span class="vendedor-status vendedor-status--base vendedor-status--<?= strtolower(h($tipo_sb)) ?>"
                                  title="<?= h($title_sb) ?>"><?= h($label_col_base) ?> · <?= h(rank05_standby_texto($ev_sb)) ?></span>
                        <?php endforeach; ?>

                        <?php foreach ($standby_actual_v as $ev_sb):
                            $tipo_sb = strtoupper(trim((string)($ev_sb['tipo_standby'] ?? 'STANDBY')));
                            $title_sb = trim((string)($ev_sb['responsable_rol'] ?? '').' · '.(string)($ev_sb['responsable_nombre'] ?? ''));
                        ?>
                            <span class="vendedor-status vendedor-status--actual vendedor-status--<?= strtolower(h($tipo_sb)) ?>"
                                  title="<?= h($title_sb) ?>"><?= h($label_col_actual) ?> · <?= h(rank05_standby_texto($ev_sb)) ?></span>
                        <?php endforeach; ?>

                        <?php if (str_starts_with($estado_hc_actual_v, 'INCONSISTENTE')): ?>
                            <span class="vendedor-status vendedor-status--alerta">REVISAR HC · <?= h($estado_hc_actual_v) ?></span>
                        <?php endif; ?>
                    </td>
                    <td class="center"><?= h($v['antiguedad']) ?></td>
                    <td class="num"><?= fmt_num($ins_base_v) ?></td>
                    <td class="num"><?= fmt_num($ins_actual_v) ?></td>
                    <td class="num"><?= fmt_num($dif_v) ?></td>
                    <td class="center"><span class="badge <?= pct_class($pct_v) ?>"><?= $pct_v === null ? '—' : fmt_num($pct_v).'%' ?></span></td>
                    <td class="num"><?= $ab05 === null ? '—' : '$'.fmt_num($ab05,2) ?></td>
                    <td class="num"><?= $aa05 === null ? '—' : '$'.fmt_num($aa05,2) ?></td>
                    <td class="num"><?= $fmtDifArpu05($difArpu05) ?></td>
                    <td class="center"><span class="badge <?= pct_class($pctArpu05) ?>"><?= $fmtPctArpu05($pctArpu05) ?></span></td>
                    <?php foreach ($dimensiones05 as $dimension05):
                        $campo05=$dimension05['campo']; ?>
                        <td class="center rc-mini-cell"><?= rc_mini_pct($mixPct05[$campo05.'_base'], $campo05) ?></td>
                        <td class="center rc-mini-cell"><?= rc_mini_pct($mixPct05[$campo05.'_actual'], $campo05) ?></td>
                    <?php endforeach; ?>
                </tr>
                <?php endforeach; ?>
                <?php
                    $difTotArpu05 = $comercial05_ok ? $arpuDif05($arpuTotBase05, $arpuTotActual05) : null;
                    $pctTotArpu05 = $comercial05_ok ? $arpuPctDif05($arpuTotBase05, $arpuTotActual05) : null;
                    $difTot05=$pct_mc05($sum05['ins_actual']-$sum05['ins_base'],$sum05['ins_base']);
                ?>
                <tr class="total-row">
                    <td>TOTAL</td>
                    <?php // Antigüedad promedio del HC ACTUAL; evita promediar vendedores históricos de BASE. ?>
                    <td class="center" title="<?= h($antiguedad_validos_equipo.' de '.$antiguedad_ocupados_equipo.' vendedores ocupados con fecha de alta válida') ?>"><?= h($antiguedad_prom_equipo) ?></td>
                    <td class="num"><?= fmt_num($sum05['ins_base']) ?></td>
                    <td class="num"><?= fmt_num($sum05['ins_actual']) ?></td>
                    <td class="num"><?= fmt_num($sum05['ins_actual']-$sum05['ins_base']) ?></td>
                    <td class="center"><span class="badge <?= pct_class($difTot05) ?>"><?= $difTot05===null?'—':fmt_num($difTot05).'%' ?></span></td>
                    <td class="num"><?= $comercial05_ok && $arpuTotBase05!==null?'$'.fmt_num($arpuTotBase05,2):'—' ?></td>
                    <td class="num"><?= $comercial05_ok && $arpuTotActual05!==null?'$'.fmt_num($arpuTotActual05,2):'—' ?></td>
                    <td class="num"><?= $fmtDifArpu05($difTotArpu05) ?></td>
                    <td class="center"><span class="badge <?= pct_class($pctTotArpu05) ?>"><?= $fmtPctArpu05($pctTotArpu05) ?></span></td>
                    <?php foreach ($dimensiones05 as $dimension05):
                        $campo05=$dimension05['campo'];
                        $pBase05=$comercial05_ok ? $pct_mc05($sum05[$campo05.'_base'],$sum05['ins_base']) : null;
                        $pActual05=$comercial05_ok ? $pct_mc05($sum05[$campo05.'_actual'],$sum05['ins_actual']) : null;
                    ?>
                        <td class="center rc-mini-cell"><?= rc_mini_pct($pBase05, $campo05) ?></td>
                        <td class="center rc-mini-cell"><?= rc_mini_pct($pActual05, $campo05) ?></td>
                    <?php endforeach; ?>
                </tr>
            </tbody>
        </table>
    </div>
</section>

<?php elseif (!$query_error): ?>
<?php
$total_ventas_hist = 0;
$best_week = 0;
$best_sales = 0;
foreach ($ventas_hist as $vh) {
    $total_ventas_hist += (int)$vh['ventas'];
    if ((int)$vh['ventas'] > $best_sales) { $best_sales = (int)$vh['ventas']; $best_week = (int)$vh['semana']; }
}
?>
<section class="cards">
    <div class="card"><div class="label">Ventas acumuladas</div><div class="value"><?= fmt_num($total_ventas_hist) ?></div><div class="hint">Semana 1 a <?= h($label_periodo_actual) ?></div></div>
    <div class="card"><div class="label">Mejor semana</div><div class="value">SEM <?= h($best_week) ?></div><div class="hint"><?= fmt_num($best_sales) ?> ventas</div></div>
    <div class="card"><div class="label">Promedio semanal</div><div class="value"><?= $semana_actual > 0 ? fmt_prod($total_ventas_hist / $semana_actual) : '-' ?></div><div class="hint">Año <?= h($anio_actual) ?></div></div>
    <div class="card"><div class="label">Folio empleado</div><div class="value" style="font-size:1.05rem"><?= h($folio_param) ?></div><div class="hint"><?= h($vendedor_param) ?></div></div>
</section>
<section class="table-card">
    <div class="table-head">
        <strong>Ventas semanales del vendedor</strong>
        <span>Semana 1 de <?= h($anio_actual) ?> a <?= h($label_periodo_actual) ?></span>
    </div>
    <div class="table-wrap">
        <table class="sales-table">
            <thead><tr><th class="center">Semana</th><th class="num">Ventas / Instalaciones</th></tr></thead>
            <tbody>
                <?php foreach ($ventas_hist as $vh): ?>
                <tr>
                    <td class="center"><span class="rank">SEM <?= h($vh['semana']) ?></span></td>
                    <td class="num <?= ((int)$vh['ventas'] > 0) ? 'sales-hit' : 'sales-zero' ?>"><?= fmt_num($vh['ventas']) ?></td>
                </tr>
                <?php endforeach; ?>
                <tr class="total-row"><td>TOTAL</td><td class="num"><?= fmt_num($total_ventas_hist) ?></td></tr>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>
</main>

<?php if (!in_array($view, ['ventas','vendedores'], true)): ?>
<script>
/* Ranking Comercial: filtros y ordenación sin alterar la matriz certificada. */
(function(){
 const table=document.getElementById('rcRankingTable');
 if(!table)return;
 const body=table.querySelector('tbody'), totalRow=document.getElementById('rcTotalRow');
 const validCommercial=<?= $comercial05_ok ? 'true' : 'false' ?>;
 const fields=['total','doble_play','triple_play','play_sin_clasificar','residencial','negocios',
   'oferta_sin_clasificar','no_bundle','bundle','bundle_sin_clasificar','arpu_ingreso_neto',
   'arpu_cuentas','catalogo_sin_match','catalogo_ambiguo','instalacion_no_encontrada',
   'instalacion_plan_ambiguo','arpu_fuente_catalogo','arpu_precio_ambiguo'];
 const dims=['doble_play','triple_play','residencial','negocios','no_bundle','bundle'];
 const allRows=()=>[...body.querySelectorAll('.rc-row')];
 let district='ALL',sortKey='ins_actual',sortDir='desc';
 function number(v){const n=Number(v);return Number.isFinite(n)?n:0;}
 function format0(n){return Math.round(n).toLocaleString('en-US');}
 function format2(n){return n.toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:2});}
 function formatAntig(m){if(m===null||!Number.isFinite(m))return '—';m=Math.max(0,Math.round(m));return m<12?m+' meses':Math.floor(m/12)+' años '+(m%12)+' meses';}
 function percent(n,d){return d>0?Math.round(100*n/d):null;}
 function arpu(o){return o.arpu_cuentas>0?o.arpu_ingreso_neto/o.arpu_cuentas:null;}
 function pctDiff(a,b){return a!==null&&b!==null&&a>0?100*(b-a)/a:null;}
 function signed(n,d=2,prefix='$'){
   if(n===null)return '—';return (n>0?'+':n<0?'−':'')+prefix+(d===2?format2(Math.abs(n)):(Math.abs(n)).toFixed(d));
 }
 function badgeClass(n){return n===null?'flat':n>=5?'up':n<=-10?'down-hard':n<0?'down':'flat';}
 function updateField(k,value){
   const el=table.querySelector('[data-rc-total="'+k+'"]');if(!el)return;
   // La barra conserva exactamente el porcentaje recalculado al filtrar.
   if(el.classList.contains('rc-mini-cell')){
     const holder=el.querySelector('.rc-mini-pct');
     const label=el.querySelector('.rc-mini-pct-label');
     const bar=el.querySelector('.rc-mini-pct-fill');
     if(holder&&label&&bar){
       const parsed=value==='—'?null:Number(String(value).replace('%',''));
       const pct=parsed===null||!Number.isFinite(parsed)?null:Math.min(100,Math.max(0,parsed));
       label.textContent=value;
       bar.style.width=(pct===null?0:pct)+'%';
       holder.classList.toggle('rc-mini-no-data',pct===null);
       return;
     }
   }
   el.textContent=value;
 }
 function setBadge(k,val,value){
   updateField(k,value);
   const el=table.querySelector('[data-rc-total="'+k+'"]');if(el)el.className='badge '+badgeClass(val);
 }
 function calc(){
   const visible=allRows().filter(r=>r.style.display!=='none');
   const empty=()=>Object.fromEntries(fields.map(f=>[f,0]));
   const base=empty(),actual=empty();let insBase=0,insActual=0,antigSum=0,antigCount=0;
   visible.forEach((r,index)=>{
     const rn=r.querySelector('.rank');if(rn)rn.textContent=index+1;
     const m=JSON.parse(r.dataset.rcMetrics);
     insBase+=number(m.ins_base);insActual+=number(m.ins_actual);
     antigSum+=number(r.dataset.antigSum);antigCount+=number(r.dataset.antigCount);
     if(validCommercial)for(const f of fields){base[f]+=number(m.base[f]);actual[f]+=number(m.actual[f]);}
   });
   const diff=insActual-insBase, pd=percent(diff,insBase);
   const a=validCommercial?arpu(base):null,z=validCommercial?arpu(actual):null;
   const d=a===null||z===null?null:z-a,p=pctDiff(a,z);
   updateField('ins_base',format0(insBase));
   updateField('ins_actual',format0(insActual));
   updateField('dif',format0(diff));
   updateField('antiguedad_promedio_actual',formatAntig(antigCount>0?antigSum/antigCount:null));
   setBadge('pct_dif',pd,pd===null?'—':format0(pd)+'%');
   updateField('arpu_base',a===null?'—':'$'+format2(a));
   updateField('arpu_actual',z===null?'—':'$'+format2(z));
   updateField('arpu_dif',signed(d));
   setBadge('arpu_pct_dif',p,p===null?'—':signed(p,1,'')+'%');
   for(const f of dims){
     const x=validCommercial?percent(base[f],insBase):null;
     const y=validCommercial?percent(actual[f],insActual):null;
     updateField('pct_'+f+'_base',x===null?'—':format0(x)+'%');
     updateField('pct_'+f+'_actual',y===null?'—':format0(y)+'%');
   }
   document.getElementById('rc-kpi-ins').textContent=format0(insActual);
   document.getElementById('rc-kpi-ins-base').textContent=format0(insBase);
   document.getElementById('rc-kpi-arpu').textContent=z===null?'—':'$'+format2(z);
   document.getElementById('rc-kpi-arpu-base').textContent=a===null?'—':'$'+format2(a);
   for(const [f,id] of [['triple_play','3p'],['bundle','bundle']]){
     const x=validCommercial?percent(base[f],insBase):null;
     const y=validCommercial?percent(actual[f],insActual):null;
     document.getElementById('rc-kpi-'+id).textContent=y===null?'—':format0(y)+'%';
     document.getElementById('rc-kpi-'+id+'-base').textContent=x===null?'—':format0(x)+'%';
   }
   const counter=document.getElementById('visibleCounter');
   if(counter)counter.textContent='Mostrando '+visible.length+' de '+allRows().length+' registros'+
       (district==='ALL'?'':' · '+district);
 }
 function apply(){
   allRows().forEach(r=>r.style.display=district==='ALL'||r.dataset.district===district?'':'none');
   calc();
 }
 document.querySelectorAll('.filter-btn').forEach(btn=>btn.addEventListener('click',()=>{
   document.querySelectorAll('.filter-btn').forEach(b=>b.classList.remove('active'));
   btn.classList.add('active');district=btn.dataset.district||'ALL';apply();
 }));
 document.querySelectorAll('#rcRankingTable .rc-sortable').forEach(th=>th.addEventListener('click',()=>{
   const key=th.dataset.sort;
   sortDir=sortKey===key&&sortDir==='desc'?'asc':'desc';sortKey=key;
   allRows().sort((a,b)=>{
     const av=number(a.getAttribute('data-'+key)),bv=number(b.getAttribute('data-'+key));
     const delta=sortDir==='desc'?bv-av:av-bv;
     return delta!==0?delta:a.querySelector('.entity').textContent.localeCompare(b.querySelector('.entity').textContent);
   }).forEach(r=>body.insertBefore(r,totalRow));
   document.querySelectorAll('#rcRankingTable .rc-sortable .sort-icon').forEach(i=>i.textContent='↕');
   const icon=th.querySelector('.sort-icon');if(icon)icon.textContent=sortDir==='desc'?'↓':'↑';
   apply();
 }));
 allRows().forEach(r=>r.addEventListener('click',()=>{
   if(r.dataset.href)window.location.href=r.dataset.href;
 }));
 apply();
})();
</script>
<?php endif; ?>

<?php if ($view === 'vendedores'): ?>
<script>
(function(){
  const tbody = document.querySelector('.sales-table tbody');
  if(!tbody) return;
  const totalRow = tbody.querySelector('.total-row');
  let state = {key:null, dir:'desc'};
  function n(v){ const x=parseFloat(v); return isNaN(x)?0:x; }
  function rows(){ return [...tbody.querySelectorAll('tr.matrix-row')]; }
  document.querySelectorAll('.matrix-sortable').forEach(th=>{
    th.addEventListener('click',()=>{
      const key = th.dataset.sort;
      const dir = (state.key === key && state.dir === 'desc') ? 'asc' : 'desc';
      state = {key,dir};
      const rs = rows();
      rs.sort((a,b)=> dir === 'desc' ? n(b.dataset[key])-n(a.dataset[key]) : n(a.dataset[key])-n(b.dataset[key]));
      rs.forEach(r=>tbody.insertBefore(r,totalRow));
      document.querySelectorAll('.matrix-sortable .sort-icon').forEach(i=>i.textContent='↕');
      const icon = th.querySelector('.sort-icon');
      if(icon) icon.textContent = dir === 'desc' ? '↓' : '↑';
    });
  });
})();
</script>
<?php endif; ?>


<script>
(function(){
    const dropdown = document.querySelector('.range-dropdown');
    const trigger = document.getElementById('rangeTrigger');
    const panel = document.getElementById('rangePanel');
    const grid = document.getElementById('calendarGrid');
    const startDateInput = document.getElementById('fechaInicioInput');
    const endDateInput = document.getElementById('fechaFinInput');
    const startDayInput = document.getElementById('diaInicioInput');
    const endDayInput = document.getElementById('diaFinInput');
    const summary = document.getElementById('rangeSummary');

    if(!dropdown || !trigger || !grid || !startDateInput || !endDateInput) return;

    let start = grid.dataset.startDate || startDateInput.value;
    let end = grid.dataset.endDate || endDateInput.value || start;
    let clickMode = 'start';
    const meses = <?= json_encode(array_values($meses_es), JSON_UNESCAPED_UNICODE) ?>;

    function parseLocal(iso){
        const p = iso.split('-').map(Number);
        return new Date(p[0], p[1]-1, p[2], 12, 0, 0);
    }
    function isoLocal(d){
        const y=d.getFullYear(), m=String(d.getMonth()+1).padStart(2,'0'), day=String(d.getDate()).padStart(2,'0');
        return `${y}-${m}-${day}`;
    }
    function addDays(d,n){ const x=new Date(d); x.setDate(x.getDate()+n); return x; }
    function daysInclusive(a,b){ return Math.round((parseLocal(b)-parseLocal(a))/86400000)+1; }
    function baseStartFor(iso){
        const d=parseLocal(iso);
        let y=d.getFullYear(), m=d.getMonth()-1;
        if(m<0){m=11;y--;}
        const last=new Date(y,m+1,0).getDate();
        return new Date(y,m,Math.min(d.getDate(),last),12,0,0);
    }
    function label(a,b){
        const x=parseLocal(a), y=parseLocal(b);
        if(x.getFullYear()===y.getFullYear() && x.getMonth()===y.getMonth()){
            return `${meses[x.getMonth()]} ${x.getDate()}-${y.getDate()}`;
        }
        return `${meses[x.getMonth()]} ${x.getDate()} - ${meses[y.getMonth()]} ${y.getDate()}`;
    }
    function paint(){
        if(start > end){ const t=start; start=end; end=t; }
        startDateInput.value=start;
        endDateInput.value=end;
        if(startDayInput) startDayInput.value=parseLocal(start).getDate();
        if(endDayInput) endDayInput.value=parseLocal(end).getDate();

        grid.querySelectorAll('.calendar-day[data-date]').forEach(btn=>{
            const d=btn.dataset.date;
            btn.classList.toggle('selected-start', d===start);
            btn.classList.toggle('selected-end', d===end);
            btn.classList.toggle('in-range', d>start && d<end);
        });

        if(summary){
            const duration=daysInclusive(start,end);
            const bs=baseStartFor(start);
            const be=addDays(bs,duration-1);
            summary.textContent=label(isoLocal(bs),isoLocal(be))+' vs '+label(start,end);
        }
    }

    trigger.addEventListener('click', e=>{
        e.stopPropagation();
        dropdown.classList.toggle('open');
    });
    panel.addEventListener('click', e=>e.stopPropagation());
    document.addEventListener('click', ()=>dropdown.classList.remove('open'));

    grid.querySelectorAll('.calendar-day[data-date]:not(:disabled)').forEach(btn=>{
        btn.addEventListener('click', ()=>{
            const d=btn.dataset.date;
            if(clickMode==='start'){
                start=d; end=d; clickMode='end';
            }else{
                end=d; clickMode='start';
            }
            paint();
        });
    });
    paint();
})();
</script>


<script>
(function(){
    const dropdown = document.querySelector('body.page-ranking .week-range-dropdown');
    const trigger = document.getElementById('weekRangeTrigger');
    const panel = document.getElementById('weekRangePanel');
    const grid = document.getElementById('weekdayGrid');
    const input = document.getElementById('diasSemanaInput');
    const fullBtn = document.getElementById('weekFullBtn');

    if(!dropdown || !trigger || !grid || !input) return;

    function buttons(){
        return [...grid.querySelectorAll('.weekday-day:not(:disabled)')];
    }

    function selectedDays(){
        return buttons()
            .filter(btn => btn.classList.contains('selected-start'))
            .map(btn => parseInt(btn.dataset.day, 10))
            .filter(n => n >= 1 && n <= 7)
            .sort((a,b)=>a-b);
    }

    function sync(){
        let days = selectedDays();

        if(days.length === 0){
            const first = buttons()[0];
            if(first) first.classList.add('selected-start','selected-end');
            days = selectedDays();
        }

        input.value = days.join(',');
    }

    function markSelected(btn, selected){
        btn.classList.toggle('selected-start', selected);
        btn.classList.toggle('selected-end', selected);
    }

    trigger.addEventListener('click', (e)=>{
        e.stopPropagation();
        dropdown.classList.toggle('open');
    });

    panel.addEventListener('click', (e)=>e.stopPropagation());

    document.addEventListener('click', ()=>{
        dropdown.classList.remove('open');
    });

    buttons().forEach(btn=>{
        btn.addEventListener('click', ()=>{
            const selected = !(btn.classList.contains('selected-start') || btn.classList.contains('selected-end'));
            markSelected(btn, selected);
            sync();
        });
    });

    if(fullBtn){
        fullBtn.addEventListener('click', ()=>{
            buttons().forEach(btn=>markSelected(btn, true));
            sync();
        });
    }

    sync();
})();
</script>

</body>
</html>
