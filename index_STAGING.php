<?php
ini_set('display_errors', 0);
error_reporting(0);
header("Cache-Control: no-cache, no-store, must-revalidate");
header("Pragma: no-cache");
header("Expires: 0");
session_start();

if (!isset($_SESSION['usuario'])) {
    header("Location: login.php");
    exit();
}

include 'conexion.php';
// Equivalencia puntual de líneas de reporte: conserva HC/HIC históricos intactos.
require_once __DIR__ . '/includes/jerarquia_excepciones_sur.php';

// --- CONFIGURACIÓN DE USUARIO Y ROLES ---
$rol            = $_SESSION['rol'] ?? 'vendedor';
$talento_gs     = $_SESSION['numero_talento_gs'] ?? '';
$id_posicion    = $_SESSION['id_posicion'] ?? '';
$nombre_usuario = $_SESSION['usuario'] ?? '';

$puestos_comerciales = "'PROMOVENDEDOR PUNTO DE VENTA','VENDEDOR','VENDEDOR NEGOCIOS','VENDEDOR NEGOCIO'";

// --- FUNCIONES DE JERARQUÍA ---
function getSubordinados($conexion, $id_pos, $semana = null, $anio = null) {
    $ids = [];

    /*
    |--------------------------------------------------------------------------
    | HIC-Fallback v1.0 en jerarquía
    |--------------------------------------------------------------------------
    | Cuando un Coach/Líder migra de nómina, algunos vendedores pueden conservar
    | en HC una referencia de posicion_lr anterior/nueva. Por eso la búsqueda de
    | subordinados no debe limitarse únicamente al id_posicion vigente: debe
    | considerar también las posiciones equivalentes en historial_identidad_colaborador.
    |
    | Esto corrige casos como CARRILLO CAMACHO FRANCISCO MAURICIO, donde el
    | Ranking Coach sí trae sus vendedores/instalaciones, pero el Dashboard dejaba
    | el renglón en 0 al reconstruir la jerarquía sólo por posicion_lr exacta.
    |--------------------------------------------------------------------------
    */
    $posiciones_lr = [$id_pos];
    if (function_exists('tx_hic_aliases_posiciones_dashboard')) {
        $aliases_pos = tx_hic_aliases_posiciones_dashboard($conexion, [$id_pos]);
        if (!empty($aliases_pos)) {
            $posiciones_lr = array_values(array_unique(array_merge($posiciones_lr, $aliases_pos)));
        }
    }

    $ph = implode(',', array_fill(0, count($posiciones_lr), '?'));
    // Sólo reconoce dos directores distritales SUR que HC liga a la referencia 1740346.
    // No homologa globalmente esas posiciones ni modifica ninguna fila histórica.
    $extra_lr_sur = tx_sur_hc_relacion_excepcional_sql((string)$id_pos, $anio !== null ? (int)$anio : null);
    $condicion_lr = "(posicion_lr IN ($ph)$extra_lr_sur)";

    if ($semana && $anio) {
        $stmt = mysqli_prepare($conexion, "SELECT DISTINCT id_posicion FROM hc WHERE $condicion_lr AND numero_talento_gs NOT LIKE '%VACANTE%' AND semana = ? AND anio = ?");
        $tipos = str_repeat('s', count($posiciones_lr)) . 'ii';
        $bind = array_merge(array_values($posiciones_lr), [(int)$semana, (int)$anio]);
        mysqli_stmt_bind_param($stmt, $tipos, ...$bind);
    } else {
        $stmt = mysqli_prepare($conexion, "SELECT DISTINCT id_posicion FROM hc WHERE $condicion_lr AND numero_talento_gs NOT LIKE '%VACANTE%'");
        $tipos = str_repeat('s', count($posiciones_lr));
        mysqli_stmt_bind_param($stmt, $tipos, ...array_values($posiciones_lr));
    }
    if (!$stmt) return $ids;
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    while ($row = mysqli_fetch_assoc($res)) $ids[] = $row['id_posicion'];
    mysqli_stmt_close($stmt);
    return array_unique(array_values($ids));
}

function getTodosSubordinados($conexion, $id_pos, $niveles_restantes, $semana = null, $anio = null) {
    if ($niveles_restantes <= 0) return [];
    $directos = getSubordinados($conexion, $id_pos, $semana, $anio);
    $todos = $directos;
    foreach ($directos as $id) {
        $sub = getTodosSubordinados($conexion, $id, $niveles_restantes - 1, $semana, $anio);
        $todos = array_merge($todos, $sub);
    }
    return array_unique($todos);
}

function getFoliosPorPosiciones($conexion, $posiciones_ids) {
    $folios = [];
    if (empty($posiciones_ids)) return $folios;

    $ph = implode(',', array_fill(0, count($posiciones_ids), '?'));
    $stmt = mysqli_prepare($conexion, "SELECT DISTINCT numero_talento_gs FROM hc WHERE id_posicion IN ($ph) AND numero_talento_gs NOT LIKE '%VACANTE%' AND numero_talento_gs <> ''");
    if (!$stmt) return $folios;

    $tipos = str_repeat('s', count($posiciones_ids));
    mysqli_stmt_bind_param($stmt, $tipos, ...array_values($posiciones_ids));
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    while ($row = mysqli_fetch_assoc($res)) {
        if (!empty($row['numero_talento_gs'])) $folios[] = $row['numero_talento_gs'];
    }
    mysqli_stmt_close($stmt);

    return array_unique(array_values($folios));
}

function nivel_dashboard_hc($posicion, $puesto_lr) {
    $p = strtoupper((string)$posicion);

    if (strpos($p, 'DIRECTOR DISTRITAL') !== false) return 'director_distrital';
    if (strpos($p, 'LIDER VENTAS') !== false) return 'lider';
    if (strpos($p, 'COACH') !== false) return 'coach';
    if (
        $p === 'VENDEDOR'
        || $p === 'VENDEDOR NEGOCIOS'
        || $p === 'VENDEDOR NEGOCIO'
        || strpos($p, 'PROMOVENDEDOR PUNTO DE VENTA') !== false
    ) return 'vendedor';

    return 'otro';
}


function tx_meta_propia_operativa_dashboard($conexion, $anio, $semana, $id_posicion) {
    $sql = "
        SELECT meta_asignada
        FROM ejecucion_operativa_metas
        WHERE anio = ?
          AND semana = ?
          AND id_subordinado = ?
          AND meta_asignada > 0
        ORDER BY updated_at DESC, id DESC
        LIMIT 1
    ";
    $stmt = mysqli_prepare($conexion, $sql);
    if (!$stmt) return 0;
    mysqli_stmt_bind_param($stmt, "iis", $anio, $semana, $id_posicion);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);
    return (int)($row['meta_asignada'] ?? 0);
}

function label_nivel_dashboard($nivel) {
    $labels = [
        'director_distrital' => 'Directores Distritales',
        'lider' => 'Líderes',
        'coach' => 'Coaches',
        'vendedor' => 'Vendedores',
        'otro' => 'Otros'
    ];
    return $labels[$nivel] ?? 'Otros';
}

// --- TIEMPO Y FECHAS ---
$semana_actual = null; $anio_actual = null; $semana_base = null;
$res_sem = mysqli_query($conexion, "SELECT semana, anio FROM hc ORDER BY anio DESC, semana DESC LIMIT 1");
if ($res_sem && $row_sem = mysqli_fetch_assoc($res_sem)) {
    $semana_base   = (int)$row_sem['semana'];
    $anio_actual   = (int)$row_sem['anio'];
    $semana_actual = $semana_base;
}

$niveles = ['admin'=>6,'director_regional'=>5,'director_distrital'=>4,'lider'=>3,'coach'=>2,'vendedor'=>1];
$nivel   = $niveles[$rol] ?? 1;

/*
|--------------------------------------------------------------------------
| TOTALXPEDIENT - IDENTIDAD DEL USUARIO EN DASHBOARD
|--------------------------------------------------------------------------
|
| FIX 2026-06:
| Antes se buscaba el nombre únicamente por id_posicion con LIMIT 1.
| Eso podía mostrar al ocupante anterior del puesto cuando una posición
| había cambiado de colaborador.
|
| Nueva regla:
| 1) Buscar primero por numero_talento_gs en la semana/año vigente.
| 2) Si no existe, respaldar por id_posicion en la semana/año vigente.
| 3) Si tampoco existe, tomar el último registro histórico del id_posicion.
|--------------------------------------------------------------------------
*/
$nombre_completo  = $nombre_usuario;
$posicion_usuario = '';
$distrito_usuario = '';

if (!empty($talento_gs) && $semana_actual && $anio_actual) {
    $stmt_nombre = mysqli_prepare($conexion, "
        SELECT nombre_colaborador, posicion, distrito, id_posicion
        FROM hc
        WHERE numero_talento_gs = ?
          AND semana = ?
          AND anio = ?
        ORDER BY anio DESC, semana DESC, id DESC
        LIMIT 1
    ");
    if ($stmt_nombre) {
        mysqli_stmt_bind_param($stmt_nombre, "sii", $talento_gs, $semana_actual, $anio_actual);
        mysqli_stmt_execute($stmt_nombre);
        $res_nombre = mysqli_stmt_get_result($stmt_nombre);
        if ($row_nombre = mysqli_fetch_assoc($res_nombre)) {
            $nombre_completo  = $row_nombre['nombre_colaborador'] ?? $nombre_usuario;
            $posicion_usuario = $row_nombre['posicion'] ?? '';
            $distrito_usuario = $row_nombre['distrito'] ?? '';
            // Refresca id_posicion en memoria si el HC vigente lo trae actualizado.
            if (!empty($row_nombre['id_posicion'])) {
                $id_posicion = $row_nombre['id_posicion'];
            }
        }
        mysqli_stmt_close($stmt_nombre);
    }
}

if (($nombre_completo === $nombre_usuario || $posicion_usuario === '') && !empty($id_posicion) && $semana_actual && $anio_actual) {
    $stmt_nombre = mysqli_prepare($conexion, "
        SELECT nombre_colaborador, posicion, distrito
        FROM hc
        WHERE id_posicion = ?
          AND semana = ?
          AND anio = ?
        ORDER BY id DESC
        LIMIT 1
    ");
    if ($stmt_nombre) {
        mysqli_stmt_bind_param($stmt_nombre, "sii", $id_posicion, $semana_actual, $anio_actual);
        mysqli_stmt_execute($stmt_nombre);
        $res_nombre = mysqli_stmt_get_result($stmt_nombre);
        if ($row_nombre = mysqli_fetch_assoc($res_nombre)) {
            $nombre_completo  = $row_nombre['nombre_colaborador'] ?? $nombre_usuario;
            $posicion_usuario = $row_nombre['posicion'] ?? '';
            $distrito_usuario = $row_nombre['distrito'] ?? '';
        }
        mysqli_stmt_close($stmt_nombre);
    }
}

if (($nombre_completo === $nombre_usuario || $posicion_usuario === '') && !empty($id_posicion)) {
    $stmt_nombre = mysqli_prepare($conexion, "
        SELECT nombre_colaborador, posicion, distrito
        FROM hc
        WHERE id_posicion = ?
        ORDER BY anio DESC, semana DESC, id DESC
        LIMIT 1
    ");
    if ($stmt_nombre) {
        mysqli_stmt_bind_param($stmt_nombre, "s", $id_posicion);
        mysqli_stmt_execute($stmt_nombre);
        $res_nombre = mysqli_stmt_get_result($stmt_nombre);
        if ($row_nombre = mysqli_fetch_assoc($res_nombre)) {
            $nombre_completo  = $row_nombre['nombre_colaborador'] ?? $nombre_usuario;
            $posicion_usuario = $row_nombre['posicion'] ?? '';
            $distrito_usuario = $row_nombre['distrito'] ?? '';
        }
        mysqli_stmt_close($stmt_nombre);
    }
}

// --- FILTRADO POR JERARQUÍA ---
$subordinados_ids = [];
$folio_ids        = [];
if ($rol !== 'admin') {
    $subordinados_ids = getTodosSubordinados($conexion, $id_posicion, $nivel, $semana_actual, $anio_actual);
    $subordinados_ids[] = $id_posicion;
    $subordinados_ids = array_unique(array_values($subordinados_ids));
    if (!empty($subordinados_ids)) {
        $ph_sub = implode(',', array_fill(0, count($subordinados_ids), '?'));
        $stmt_folios = mysqli_prepare($conexion, "SELECT DISTINCT numero_talento_gs FROM hc WHERE id_posicion IN ($ph_sub) AND numero_talento_gs NOT LIKE '%VACANTE%'");
        $tipos_sub = str_repeat('s', count($subordinados_ids));
        mysqli_stmt_bind_param($stmt_folios, $tipos_sub, ...array_values($subordinados_ids));
        mysqli_stmt_execute($stmt_folios);
        $res_folios = mysqli_stmt_get_result($stmt_folios);
        while ($row_f = mysqli_fetch_assoc($res_folios)) $folio_ids[] = $row_f['numero_talento_gs'];
        mysqli_stmt_close($stmt_folios);
    }

    // Parche HIC-Fallback v1.0 global:
    // A partir de aquí, los KPIs y tarjetas del dashboard que consultan por folio
    // deben incluir folios históricos equivalentes. El HC se sigue calculando por
    // id_posicion vigente para no inflar plantilla/productividad.
    if (!empty($subordinados_ids)) {
        // HIC-Fallback v1.0: tomar folios vigentes + históricos desde las posiciones
        // autorizadas para que KPIs y tarjetas cuadren con ranking_productividad.php.
        $folio_ids = tx_hic_folios_por_posiciones_dashboard($conexion, $subordinados_ids);
    } elseif (!empty($folio_ids)) {
        $folio_ids = tx_hic_aliases_folios_dashboard($conexion, $folio_ids);
    }
}

// ── VISTA JERÁRQUICA DEL DASHBOARD ───────────────────────────────────────────
// Por default el dashboard carga la posición del usuario.
// Si se elige una posición subordinada, se recalculan KPIs, mix y evolución para su línea completa.
$scope_pos = $_GET['scope_pos'] ?? '';
$scope_activo = false;
$scope_registro = null;
$scope_nivel = '';
$scope_distritos_sql = '';
$scope_filtrar_por_distrito = false;
$scope_ids = [];
$scope_autorizado_ids = [];
$jerarquia_opciones = [
    'director_distrital' => [],
    'lider' => [],
    'coach' => [],
    'vendedor' => []
];

if ($rol === 'admin') {
    $scope_autorizado_ids = null; // admin puede consultar cualquier posición comercial/jerárquica.
} else {
    $scope_autorizado_ids = getTodosSubordinados($conexion, $id_posicion, $nivel, $semana_actual, $anio_actual);
    $scope_autorizado_ids[] = $id_posicion;
    $scope_autorizado_ids = array_unique(array_values($scope_autorizado_ids));
}

$where_autorizado_opciones = "";
if (is_array($scope_autorizado_ids)) {
    if (!empty($scope_autorizado_ids)) {
        $ids_esc = array_map(function($id) use ($conexion) {
            return "'" . mysqli_real_escape_string($conexion, (string)$id) . "'";
        }, $scope_autorizado_ids);
        $where_autorizado_opciones = " AND id_posicion IN (" . implode(',', $ids_esc) . ")";
    } else {
        $where_autorizado_opciones = " AND 1=0";
    }
}

$sql_opciones = "
    SELECT DISTINCT id_posicion, nombre_colaborador, posicion, puesto_lr, distrito
    FROM hc
    WHERE semana = " . (int)$semana_actual . "
      AND anio = " . (int)$anio_actual . "
      AND nombre_colaborador <> 'VACANTE'
      AND numero_talento_gs NOT LIKE '%VACANTE%'
      $where_autorizado_opciones
    ORDER BY distrito, posicion, nombre_colaborador
";
$res_opciones = mysqli_query($conexion, $sql_opciones);
while ($res_opciones && $row_op = mysqli_fetch_assoc($res_opciones)) {
    $nivel_op = nivel_dashboard_hc($row_op['posicion'] ?? '', $row_op['puesto_lr'] ?? '');
    if (isset($jerarquia_opciones[$nivel_op])) {
        $jerarquia_opciones[$nivel_op][] = $row_op;
    }
}

if ($scope_pos !== '') {
    $scope_pos_esc = mysqli_real_escape_string($conexion, $scope_pos);
    $sql_scope = "
        SELECT id_posicion, nombre_colaborador, posicion, puesto_lr, distrito
        FROM hc
        WHERE id_posicion = '$scope_pos_esc'
          AND semana = " . (int)$semana_actual . "
          AND anio = " . (int)$anio_actual . "
        LIMIT 1
    ";
    $res_scope = mysqli_query($conexion, $sql_scope);
    if ($res_scope && $row_scope = mysqli_fetch_assoc($res_scope)) {
        $permitido = ($rol === 'admin') || (is_array($scope_autorizado_ids) && in_array($row_scope['id_posicion'], $scope_autorizado_ids, true));
        if ($permitido) {
            $scope_activo = true;
            $scope_registro = $row_scope;
            $scope_ids = getTodosSubordinados($conexion, $row_scope['id_posicion'], 6, $semana_actual, $anio_actual);
            $scope_ids[] = $row_scope['id_posicion'];
            $scope_ids = array_unique(array_values($scope_ids));

            $folio_ids = tx_hic_folios_por_posiciones_dashboard($conexion, $scope_ids);
            // Parche HIC-Fallback v1.0 global para scope jerárquico:
            // suma instalaciones/ventas históricas por folios equivalentes sin alterar HC.
            if (!empty($folio_ids)) {
                $folio_ids = tx_hic_aliases_folios_dashboard($conexion, $folio_ids);
            }
            $subordinados_ids = $scope_ids;

            $nombre_completo_scope = $row_scope['nombre_colaborador'] ?? '';
            $posicion_scope = $row_scope['posicion'] ?? '';
            $distrito_scope = $row_scope['distrito'] ?? $distrito_usuario;
            $scope_nivel = nivel_dashboard_hc($posicion_scope, $row_scope['puesto_lr'] ?? '');

            // Para Director Distrital el dashboard debe cuadrar contra el índice base por distrito,
            // no por folios de HC. Esto evita perder instalaciones cargadas con distrito correcto
            // pero sin folio/hc perfectamente amarrado.
            if ($scope_nivel === 'director_distrital') {
                $scope_filtrar_por_distrito = true;
                $scope_distritos_equivalentes = [$distrito_scope];
                if ($distrito_scope === 'COATZA MINA') {
                    $scope_distritos_equivalentes[] = 'COATZA / MINA';
                } elseif ($distrito_scope === 'COATZA / MINA') {
                    $scope_distritos_equivalentes[] = 'COATZA MINA';
                }
                $scope_distritos_equivalentes = array_unique($scope_distritos_equivalentes);
                $scope_distritos_sql = "'" . implode("','", array_map(function($d) use ($conexion) {
                    return mysqli_real_escape_string($conexion, $d);
                }, $scope_distritos_equivalentes)) . "'";
            }
        }
    }
}

$rol_consulta = $scope_activo ? 'scoped' : $rol;

// ── NAVEGACIÓN CANÓNICA — PARIDAD CON RANKING PRODUCTIVIDAD ──────────────
// Semana ISO (lunes-domingo), días comparables y calendario de 42 celdas.
// Los filtros son siempre fechas reales; una selección cruzada no se trunca
// a los días de un único mes. El rol/jerarquía continúa independiente.
$periodo = ($_GET['periodo'] ?? 'mensual') === 'semanal' ? 'semanal' : 'mensual';
// Comparativo histórico opcional: sin consulta extra cuando está desactivado.
$tx_yoy_enabled = (($_GET['comparar_anterior'] ?? '') === '1');
$meses_es = [
    1=>'Enero',2=>'Febrero',3=>'Marzo',4=>'Abril',5=>'Mayo',6=>'Junio',
    7=>'Julio',8=>'Agosto',9=>'Septiembre',10=>'Octubre',11=>'Noviembre',12=>'Diciembre'
];
$tx_hoy = new DateTimeImmutable('today');
$tx_ayer = $tx_hoy->modify('-1 day');
$res_tx_ultima = mysqli_query($conexion, 'SELECT MAX(fecha) AS ultima_fecha FROM instalaciones WHERE fecha <= CURDATE()');
$row_tx_ultima = $res_tx_ultima ? mysqli_fetch_assoc($res_tx_ultima) : null;
$tx_ultima_fecha_operativa = (string)($row_tx_ultima['ultima_fecha'] ?? '');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tx_ultima_fecha_operativa)) {
    $tx_ultima_fecha_operativa = $tx_ayer->format('Y-m-d');
}
$tx_fecha_limite = new DateTimeImmutable($tx_ultima_fecha_operativa);
$fecha_corte_real_timestamp = strtotime($tx_ultima_fecha_operativa);
$tx_fin_datos_mes = $tx_fecha_limite->format('Y-m');
$tx_nav_semana_max = (int)$tx_fecha_limite->format('W');
$tx_nav_anio_semana_max = (int)$tx_fecha_limite->format('o');
$tx_nav_anio_semana = isset($_GET['anio_semana']) ? (int)$_GET['anio_semana']
    : (($periodo === 'semanal' && isset($_GET['anio'])) ? (int)$_GET['anio'] : $tx_nav_anio_semana_max);
$tx_nav_semana = isset($_GET['semana']) ? (int)$_GET['semana'] : $tx_nav_semana_max;
$tx_nav_anio_semana = max(2020,min(2100,$tx_nav_anio_semana));
$tx_nav_semana = max(1,min(53,$tx_nav_semana));
$tx_semana_lunes = (new DateTimeImmutable('today'))->setISODate($tx_nav_anio_semana,$tx_nav_semana,1);
if ((int)$tx_semana_lunes->format('W') !== $tx_nav_semana || (int)$tx_semana_lunes->format('o') !== $tx_nav_anio_semana) {
    $tx_semana_lunes = $tx_fecha_limite->modify('monday this week');
    $tx_nav_anio_semana = (int)$tx_semana_lunes->format('o');
    $tx_nav_semana = (int)$tx_semana_lunes->format('W');
}
$tx_semana_max_lunes = $tx_fecha_limite->modify('monday this week');
if ($tx_semana_lunes > $tx_semana_max_lunes) {
    $tx_semana_lunes = $tx_semana_max_lunes;
    $tx_nav_anio_semana = (int)$tx_semana_lunes->format('o');
    $tx_nav_semana = (int)$tx_semana_lunes->format('W');
}
$tx_semana_domingo = $tx_semana_lunes->modify('+6 days');
$tx_prev_lunes = $tx_semana_lunes->modify('-7 days');
$tx_next_lunes = $tx_semana_lunes->modify('+7 days');
$tx_semana_has_next = $tx_next_lunes <= $tx_semana_max_lunes;
$tx_dias_semana_labels = [1=>'LUN',2=>'MAR',3=>'MIÉ',4=>'JUE',5=>'VIE',6=>'SÁB',7=>'DOM'];
$tx_dias_semana_disponibles = range(1,7);
if ($tx_semana_lunes == $tx_semana_max_lunes) {
    $tx_dias_semana_disponibles = range(1, (int)$tx_fecha_limite->format('N'));
}
$tx_dias_semana_seleccionados = $tx_dias_semana_disponibles;
if ($periodo === 'semanal' && isset($_GET['dias_semana'])) {
    $tx_dias_solicitados = array_unique(array_map('intval',explode(',',(string)$_GET['dias_semana'])));
    $tx_dias_validos = array_values(array_intersect($tx_dias_semana_disponibles,$tx_dias_solicitados));
    if ($tx_dias_validos) $tx_dias_semana_seleccionados = $tx_dias_validos;
}
$mes_actual = isset($_GET['mes']) ? max(1,min(12,(int)$_GET['mes'])) : (int)$tx_fecha_limite->format('n');
$anio_query = isset($_GET['anio_mes']) ? (int)$_GET['anio_mes'] : (
    isset($_GET['anio']) && $periodo !== 'semanal' ? (int)$_GET['anio'] : (int)$tx_fecha_limite->format('Y'));
$anio_query = max(2020,min((int)$tx_fecha_limite->format('Y'),$anio_query));
if (sprintf('%04d-%02d',$anio_query,$mes_actual) > $tx_fin_datos_mes) {
    $anio_query = (int)$tx_fecha_limite->format('Y');
    $mes_actual = (int)$tx_fecha_limite->format('n');
}
$rango_mode = $_GET['rango_mode'] ?? 'mtd';
if (!in_array($rango_mode,['mtd','completo','custom'],true)) $rango_mode = 'mtd';
$ultimo_dia_mes_actual = (int)date('t',strtotime(sprintf('%04d-%02d-01',$anio_query,$mes_actual)));
$es_mes_actual_real = sprintf('%04d-%02d',$anio_query,$mes_actual) === $tx_fin_datos_mes;
$dia_max_corte = $es_mes_actual_real ? (int)$tx_fecha_limite->format('j') : $ultimo_dia_mes_actual;
// Ranking Productividad: MTD histórico conserva el mismo corte de día del último mes operativo.
$tx_dia_default_mtd = min($ultimo_dia_mes_actual, (int)$tx_fecha_limite->format('j'));
$primer_dia_semana_mes = (int)date('N',strtotime(sprintf('%04d-%02d-01',$anio_query,$mes_actual)));
$tx_dashboard_dias_iso = [];

if ($periodo === 'semanal') {
    $rango_mode = 'semanal';
    $tx_fechas_seleccionadas = [];
    foreach ($tx_dias_semana_seleccionados as $diaISO) {
        $f = $tx_semana_lunes->modify('+'.($diaISO-1).' days')->format('Y-m-d');
        if ($f <= $tx_ultima_fecha_operativa) $tx_fechas_seleccionadas[] = $f;
    }
    sort($tx_fechas_seleccionadas);
    $fecha_inicio_dashboard = $tx_fechas_seleccionadas[0];
    $fecha_fin_dashboard = end($tx_fechas_seleccionadas);
    $tx_dashboard_dias_iso = $tx_dias_semana_seleccionados;
    $dias_rango_dashboard = count($tx_fechas_seleccionadas);
    // Fecha operativa semanal puede cruzar meses. Para las tendencias se usa
    // el mes del último evento del corte, no se fuerza una fecha del mes anterior.
    $mes_actual = (int)date('n',strtotime($fecha_fin_dashboard));
    $anio_query = (int)date('Y',strtotime($fecha_fin_dashboard));
} else {
    if ($rango_mode === 'completo') {
        $fecha_inicio_dashboard = sprintf('%04d-%02d-01',$anio_query,$mes_actual);
        $fecha_fin_dashboard = sprintf('%04d-%02d-%02d',$anio_query,$mes_actual,$dia_max_corte);
    } elseif ($rango_mode === 'custom' && !empty($_GET['fecha_inicio']) && !empty($_GET['fecha_fin'])) {
        $tx_inicio_elegido = DateTimeImmutable::createFromFormat('!Y-m-d',(string)$_GET['fecha_inicio']);
        $tx_fin_elegido = DateTimeImmutable::createFromFormat('!Y-m-d',(string)$_GET['fecha_fin']);
        if ($tx_inicio_elegido && $tx_fin_elegido && $tx_inicio_elegido->format('Y-m-d') === $_GET['fecha_inicio']
            && $tx_fin_elegido->format('Y-m-d') === $_GET['fecha_fin']) {
            if ($tx_inicio_elegido > $tx_fin_elegido) [$tx_inicio_elegido,$tx_fin_elegido] = [$tx_fin_elegido,$tx_inicio_elegido];
            if ($tx_fin_elegido > $tx_fecha_limite) $tx_fin_elegido = $tx_fecha_limite;
            if ($tx_inicio_elegido > $tx_fin_elegido) $tx_inicio_elegido = $tx_fin_elegido;
            $fecha_inicio_dashboard = $tx_inicio_elegido->format('Y-m-d');
            $fecha_fin_dashboard = $tx_fin_elegido->format('Y-m-d');
        } else $rango_mode = 'mtd';
    }
    if (!isset($fecha_inicio_dashboard)) {
        $dia_inicio_dashboard = ($rango_mode === 'custom') ? max(1,min($dia_max_corte,(int)($_GET['dia_inicio']??1))) : 1;
        $dia_fin_dashboard = ($rango_mode === 'custom') ? max(1,min($dia_max_corte,(int)($_GET['dia_fin']??$dia_max_corte))) : $tx_dia_default_mtd;
        if ($dia_inicio_dashboard > $dia_fin_dashboard) [$dia_inicio_dashboard,$dia_fin_dashboard]=[$dia_fin_dashboard,$dia_inicio_dashboard];
        $fecha_inicio_dashboard = sprintf('%04d-%02d-%02d',$anio_query,$mes_actual,$dia_inicio_dashboard);
        $fecha_fin_dashboard = sprintf('%04d-%02d-%02d',$anio_query,$mes_actual,$dia_fin_dashboard);
    }
    $dias_rango_dashboard = (int)(new DateTimeImmutable($fecha_inicio_dashboard))->diff(new DateTimeImmutable($fecha_fin_dashboard))->days + 1;
}
$tx_dashboard_cruza_mes = substr($fecha_inicio_dashboard,0,7) !== substr($fecha_fin_dashboard,0,7);
// Meses históricos completos ANTES del primer mes elegido; primer mes parcial
// y último mes parcial. El Mix circular usa solo las fechas seleccionadas.
$tx_evo_inicio_rango_cruzado = ($periodo === 'mensual' && $tx_dashboard_cruza_mes)
    ? $fecha_inicio_dashboard : null;
$tx_evo_filtro_mes_inicio = $tx_evo_inicio_rango_cruzado !== null
    ? substr($fecha_inicio_dashboard,0,7).'-01' : null;
$dia_inicio_dashboard = (int)date('j',strtotime($fecha_inicio_dashboard));
$dia_fin_dashboard = (int)date('j',strtotime($fecha_fin_dashboard));
$fecha_corte_timestamp = strtotime($fecha_fin_dashboard);
$semana_operativa_dashboard = (int)date('W',$fecha_corte_timestamp);
$anio_operativo_dashboard = (int)date('o',$fecha_corte_timestamp);
$ayer_timestamp = $fecha_corte_timestamp;
$dia_ayer = $dia_fin_dashboard;
$dias_transcurridos = $dias_rango_dashboard;
$tx_esc_ini = mysqli_real_escape_string($conexion,$fecha_inicio_dashboard);
$tx_esc_fin = mysqli_real_escape_string($conexion,$fecha_fin_dashboard);
$tx_dashboard_dow_sql = $periodo === 'semanal'
    ? ' AND DAYOFWEEK(%s) IN ('.implode(',',array_map(static fn($d) => $d === 7 ? 1 : $d+1,$tx_dashboard_dias_iso)).')' : '';
function tx_dashboard_where_fecha(string $campo): string {
    global $tx_esc_ini,$tx_esc_fin,$tx_dashboard_dow_sql;
    if (!in_array($campo,['fecha','fecha_cierre','i.fecha','v.fecha_cierre'],true)) throw new InvalidArgumentException('Columna de fecha no autorizada');
    $f = str_replace('%s',$campo,$tx_dashboard_dow_sql);
    return "$campo >= '$tx_esc_ini' AND $campo <= '$tx_esc_fin'".$f;
}
$tx_dashboard_where_inst = tx_dashboard_where_fecha('fecha');
$tx_dashboard_where_ventas = tx_dashboard_where_fecha('fecha_cierre');
$tx_dashboard_filtro_inst = ' AND '.$tx_dashboard_where_inst;
$tx_dashboard_filtro_ventas = ' AND '.$tx_dashboard_where_ventas;
// Adaptación de funciones históricas que reciben mes/año a períodos cruzados.
$cond_dia_fecha = $periodo === 'mensual' && substr($fecha_inicio_dashboard,0,7) === substr($fecha_fin_dashboard,0,7)
    ? ' AND DAY(fecha) BETWEEN '.$dia_inicio_dashboard.' AND '.$dia_fin_dashboard : $tx_dashboard_filtro_inst;
$cond_dia_fecha_cierre = $periodo === 'mensual' && substr($fecha_inicio_dashboard,0,7) === substr($fecha_fin_dashboard,0,7)
    ? ' AND DAY(fecha_cierre) BETWEEN '.$dia_inicio_dashboard.' AND '.$dia_fin_dashboard : $tx_dashboard_filtro_ventas;
// Evolución siempre representa series MENSUALES; en modo semanal son referencia
// completa hasta el corte, no se confunden con los KPI de la semana elegida.
$cond_dia_evolucion_fecha = ($periodo === 'semanal' || $rango_mode === 'completo' || $tx_dashboard_cruza_mes) ? '' : $cond_dia_fecha;
$cond_dia_evolucion_fecha_cierre = ($periodo === 'semanal' || $rango_mode === 'completo' || $tx_dashboard_cruza_mes) ? '' : $cond_dia_fecha_cierre;
$tx_month_init = new DateTimeImmutable(sprintf('%04d-%02d-01',$anio_query,$mes_actual));
$mes_prev_ts = $tx_month_init->modify('-1 month')->getTimestamp();
$mes_next_ts = $tx_month_init->modify('+1 month')->getTimestamp();
$mes_prev = (int)date('n',$mes_prev_ts);$anio_prev=(int)date('Y',$mes_prev_ts);
$mes_next = (int)date('n',$mes_next_ts);$anio_next=(int)date('Y',$mes_next_ts);
$puede_mes_next = sprintf('%04d-%02d',$anio_next,$mes_next) <= $tx_fin_datos_mes;
$tx_calendar_month_first = new DateTimeImmutable(sprintf('%04d-%02d-01',$anio_query,$mes_actual));
$tx_calendar_grid_start = $tx_calendar_month_first->modify('-'.((int)$tx_calendar_month_first->format('N')-1).' days');
$tx_calendar_max_date = $tx_ultima_fecha_operativa;
if ($periodo === 'semanal') {
    $dashboard_fecha_label = 'Semana '.$tx_nav_semana.' · '.$tx_nav_anio_semana.' · '.date('d/m',strtotime($fecha_inicio_dashboard)).'–'.date('d/m/Y',strtotime($fecha_fin_dashboard));
} elseif (substr($fecha_inicio_dashboard,0,7) !== substr($fecha_fin_dashboard,0,7)) {
    $dashboard_fecha_label = date('d/m/Y',strtotime($fecha_inicio_dashboard)).' – '.date('d/m/Y',strtotime($fecha_fin_dashboard));
} else {
    $dashboard_fecha_label = sprintf('%02d',$dia_inicio_dashboard).'-'.sprintf('%02d',$dia_fin_dashboard).' de '.strtolower($meses_es[$mes_actual]).' '.$anio_query;
}
function tx_dashboard_link(array $changes): string {
    $p = array_merge($_GET,$changes);
    foreach ($p as $key=>$value) if ($value === null || is_array($value)) unset($p[$key]);
    return '?'.htmlspecialchars(http_build_query($p),ENT_QUOTES,'UTF-8');
}
function tx_dashboard_meta_fecha_where(string $alias = ''): string {
    global $periodo,$fecha_inicio_dashboard,$fecha_fin_dashboard,$tx_dashboard_dias_iso;
    $prefix = $alias !== '' ? $alias.'.' : '';
    $d = new DateTimeImmutable($fecha_inicio_dashboard);$end=new DateTimeImmutable($fecha_fin_dashboard);
    $chunks=[];
    while ($d <= $end) {
        $iso=(int)$d->format('N');
        if ($periodo !== 'semanal' || in_array($iso,$tx_dashboard_dias_iso,true)) {
            $chunks[]='('.$prefix.'anio='.(int)$d->format('Y').' AND '.$prefix.'mes_num='.(int)$d->format('n').' AND '.$prefix.'dia='.(int)$d->format('j').')';
        }
        $d=$d->modify('+1 day');
    }
    return $chunks ? '('.implode(' OR ',$chunks).')' : '1=0';
}
// La foto HC del HEADCOUNT es la última semana publicada no posterior al corte.
$tx_iso_hc_year = (int)date('o', $fecha_corte_timestamp);
$tx_iso_hc_week = (int)date('W', $fecha_corte_timestamp);
$tx_hc_res_corte = mysqli_query($conexion, "SELECT anio,semana FROM hc
    WHERE anio < $tx_iso_hc_year OR (anio = $tx_iso_hc_year AND semana <= $tx_iso_hc_week)
    ORDER BY anio DESC,semana DESC LIMIT 1");
if ($tx_hc_res_corte && ($tx_hc_fila_corte = mysqli_fetch_assoc($tx_hc_res_corte))) {
    $anio_actual = (int)$tx_hc_fila_corte['anio'];
    $semana_actual = $semana_base = (int)$tx_hc_fila_corte['semana'];
}
$distrito_esc = mysqli_real_escape_string($conexion, $distrito_usuario);

// Equivalencias de distrito
$distritos_equivalentes = [$distrito_usuario];
if ($distrito_usuario === 'COATZA MINA') {
    $distritos_equivalentes[] = 'COATZA / MINA';
}
$distritos_equivalentes = array_unique($distritos_equivalentes);
$distritos_sql = "'" . implode("','", array_map(function($d) use ($conexion) {
    return mysqli_real_escape_string($conexion, $d);
}, $distritos_equivalentes)) . "'";

// Director Regional mantiene su perfil pero visualiza la region completa.
// Solo Director Distrital aplica el filtro por su distrito.
$tx_consulta_regional = (!$scope_activo && in_array($rol_consulta, ['admin','director_regional'], true));
$por_distrito = (!$scope_activo && $rol_consulta === 'director_distrital');

// Contexto jerárquico temprano para activar meta propia en tablero inicial o scope.
// IMPORTANTE: debe calcularse antes de $mostrar_meta.
$nivel_actual_dashboard_pre = $scope_activo
    ? $scope_nivel
    : ($rol === 'admin' ? 'admin' : nivel_dashboard_hc($posicion_usuario ?? '', ''));

$root_dashboard_id_pre = $scope_activo
    ? ($scope_registro['id_posicion'] ?? '')
    : $id_posicion;

$meta_propia_operativa_dashboard = 0;
if (!empty($root_dashboard_id_pre) && in_array($nivel_actual_dashboard_pre, ['lider','coach','vendedor'], true)) {
    // Meta propia de Ejecución Operativa prorrateada contra el rango seleccionado.
    // Evita comparar instalaciones acumuladas de varias semanas contra una sola meta semanal.
    $meta_propia_operativa_dashboard = tx_meta_propia_operativa_periodo_dashboard(
        $conexion,
        $fecha_inicio_dashboard,
        $fecha_fin_dashboard,
        $root_dashboard_id_pre
    );
}

$mostrar_meta = $tx_consulta_regional || $por_distrito || $scope_filtrar_por_distrito || (($meta_propia_operativa_dashboard ?? 0) > 0);

// ── INSTALACIONES ────────────────────────────────────────────────────────────
if (in_array($rol_consulta, ['admin','director_regional'], true)) {
    $r_inst = mysqli_query($conexion, "SELECT COUNT(cuenta) as total FROM instalaciones WHERE $tx_dashboard_where_inst AND origen_prospecto <> '-'");
} elseif ($scope_filtrar_por_distrito) {
    $r_inst = mysqli_query($conexion, "SELECT COUNT(cuenta) as total FROM instalaciones WHERE $tx_dashboard_where_inst AND origen_prospecto <> '-' AND distrito IN ($scope_distritos_sql)");
} elseif ($por_distrito) {
    $r_inst = mysqli_query($conexion, "SELECT COUNT(cuenta) as total FROM instalaciones WHERE $tx_dashboard_where_inst AND origen_prospecto <> '-' AND distrito IN ($distritos_sql)");
} else {
    if (empty($folio_ids)) {
        $r_inst = mysqli_query($conexion, "SELECT 0 as total");
    } else {
        $ph = implode(',', array_fill(0, count($folio_ids), '?'));
        $stmt_inst = mysqli_prepare($conexion, "SELECT COUNT(cuenta) as total FROM instalaciones WHERE $tx_dashboard_where_inst AND origen_prospecto <> '-' AND folio_empleado IN ($ph)");
        $tipos = str_repeat('s', count($folio_ids));
        $bind  = array_values($folio_ids);
        mysqli_stmt_bind_param($stmt_inst, $tipos, ...$bind);
        mysqli_stmt_execute($stmt_inst);
        $r_inst = mysqli_stmt_get_result($stmt_inst);
    }
}
$kpi_inst = $r_inst ? (mysqli_fetch_assoc($r_inst)['total'] ?? 0) : 0;

// ── VENTAS ───────────────────────────────────────────────────────────────────
if (in_array($rol_consulta, ['admin','director_regional'], true)) {
    $r_vent = mysqli_query($conexion, "SELECT COUNT(*) as total FROM ventas WHERE $tx_dashboard_where_ventas");
} elseif ($scope_filtrar_por_distrito) {
    $r_vent = mysqli_query($conexion, "SELECT COUNT(*) as total FROM ventas WHERE $tx_dashboard_where_ventas AND distrito IN ($scope_distritos_sql)");
} elseif ($por_distrito) {
    $r_vent = mysqli_query($conexion, "SELECT COUNT(*) as total FROM ventas WHERE $tx_dashboard_where_ventas AND distrito IN ($distritos_sql)");
} else {
    if (empty($folio_ids)) {
        $r_vent = mysqli_query($conexion, "SELECT 0 as total");
    } else {
        $ph = implode(',', array_fill(0, count($folio_ids), '?'));
        $stmt_vent = mysqli_prepare($conexion, "SELECT COUNT(*) as total FROM ventas WHERE $tx_dashboard_where_ventas AND folio_empleado IN ($ph)");
        $tipos = str_repeat('s', count($folio_ids));
        $bind  = array_values($folio_ids);
        mysqli_stmt_bind_param($stmt_vent, $tipos, ...$bind);
        mysqli_stmt_execute($stmt_vent);
        $r_vent = mysqli_stmt_get_result($stmt_vent);
    }
}
$kpi_vent = $r_vent ? (mysqli_fetch_assoc($r_vent)['total'] ?? 0) : 0;
$kpi_conv = ($kpi_vent > 0) ? round(($kpi_inst / $kpi_vent) * 100, 1) : 0;

// ── KPI COMPARATIVO VS PERÍODO ANTERIOR · INDEX 2026-10-23 ────────────────
// Mensual: mismo rango de días en el mes anterior, topando al último día real.
// Semanal: semana ISO anterior y exactamente los mismos días ISO elegidos.
// No altera el valor ACTUAL de los KPIs, ni la atribución, ni Motor HC/Comercial.
function tx_index_mes_previo_fecha(string $ymd): string {
    $f = new DateTimeImmutable($ymd);
    $ancla = $f->modify('first day of this month')->modify('-1 month');
    $dia = min((int)$f->format('j'), (int)$ancla->format('t'));
    return $ancla->setDate((int)$ancla->format('Y'), (int)$ancla->format('n'), $dia)->format('Y-m-d');
}
function tx_index_etiqueta_periodo(string $inicio, string $fin): string {
    $a = new DateTimeImmutable($inicio); $b = new DateTimeImmutable($fin);
    $meses=[1=>'ene',2=>'feb',3=>'mar',4=>'abr',5=>'may',6=>'jun',
            7=>'jul',8=>'ago',9=>'sep',10=>'oct',11=>'nov',12=>'dic'];
    if ($a->format('Y-m') === $b->format('Y-m')) {
        return sprintf('%02d–%02d %s %s',(int)$a->format('j'),(int)$b->format('j'),
            $meses[(int)$a->format('n')],$a->format('Y'));
    }
    return sprintf('%02d %s %s – %02d %s %s',(int)$a->format('j'),
        $meses[(int)$a->format('n')],$a->format('Y'),(int)$b->format('j'),
        $meses[(int)$b->format('n')],$b->format('Y'));
}
function tx_index_kpi_previo(
    mysqli $conexion, string $tipo, string $desde, string $hasta,
    array $diasIso, string $rolConsulta, bool $scopeDistrito, string $scopeDistritos,
    bool $porDistrito, string $distritos, array $folios
): ?int {
    $esInst = $tipo === 'instalaciones';
    $tabla = $esInst ? 'instalaciones' : 'ventas';
    $colFecha = $esInst ? 'fecha' : 'fecha_cierre';
    $contar = $esInst ? 'COUNT(cuenta)' : 'COUNT(*)';
    $where = "$colFecha BETWEEN ? AND ?";
    // Mismos días elegidos que el período semanal original (incluye domingo si se seleccionó).
    if ($diasIso) {
        $diasMysql = array_map(static fn($d) => $d === 7 ? 1 : $d+1, $diasIso);
        $where .= ' AND DAYOFWEEK('.$colFecha.') IN ('.implode(',',array_map('intval',$diasMysql)).')';
    }
    if ($esInst) $where .= " AND origen_prospecto <> '-'";
    $withFolios = false;
    if (in_array($rolConsulta, ['admin','director_regional'], true)) {
        // Admin: toda Región SUR (misma consulta que KPI vigente).
    } elseif ($scopeDistrito) {
        $where .= " AND distrito IN ($scopeDistritos)";
    } elseif ($porDistrito) {
        $where .= " AND distrito IN ($distritos)";
    } else {
        $folios = array_values(array_unique(array_filter($folios,static fn($f) => trim((string)$f)!=='')));
        if (!$folios) return 0;
        $where .= ' AND folio_empleado IN ('.implode(',',array_fill(0,count($folios),'?')).')';
        $withFolios = true;
    }
    $stmt = mysqli_prepare($conexion,"SELECT $contar AS total FROM $tabla WHERE $where");
    if (!$stmt) { error_log('TalIA INDEX comparativo: error preparando KPI '.$tipo); return null; }
    $params = [$desde,$hasta];
    if ($withFolios) $params = array_merge($params,$folios);
    $types = str_repeat('s',count($params));
    mysqli_stmt_bind_param($stmt,$types,...$params);
    if (!mysqli_stmt_execute($stmt)) {
        error_log('TalIA INDEX comparativo: error ejecutando KPI '.$tipo);
        mysqli_stmt_close($stmt);
        return null;
    }
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);
    return $row === null ? null : (int)$row['total'];
}
function tx_index_kpi_variacion(?float $actual, ?float $anterior, bool $conversion=false): array {
    if ($actual === null || $anterior === null) {
        return ['estado'=>'na','icono'=>'—','dif'=>'N/D','pct'=>'N/D'];
    }
    $dif = $conversion ? round($actual-$anterior,1) : (int)($actual-$anterior);
    $estado = $dif > 0 ? 'up' : ($dif < 0 ? 'down' : 'flat');
    $icono = $dif > 0 ? '↑' : ($dif < 0 ? '↓' : '→');
    $signo = $dif > 0 ? '+' : ($dif < 0 ? '−' : '');
    $formatoDif = $conversion
        ? $signo.number_format(abs($dif),1). ' pp'
        : $signo.number_format(abs((int)$dif));
    if ($anterior == 0.0) {
        $formatoPct = ($actual == 0.0) ? '0.0%' : 'N/D';
    } else {
        $porcentaje = round(($actual-$anterior)/$anterior*100,1);
        $formatoPct = ($porcentaje > 0 ? '+' : ($porcentaje < 0 ? '−' : ''))
            .number_format(abs($porcentaje),1).'%';
    }
    return ['estado'=>$estado,'icono'=>$icono,'dif'=>$formatoDif,'pct'=>$formatoPct];
}
/** Mismo día/mes del año anterior; 29/feb sin homólogo se alinea al 28/feb. */
function tx_yoy_fecha_anterior(string $fecha): string {
    $d = new DateTimeImmutable($fecha);
    $y = (int)$d->format('Y') - 1;
    $m = (int)$d->format('n');
    $dia = (int)$d->format('j');
    $primero = new DateTimeImmutable(sprintf('%04d-%02d-01', $y, $m));
    return $primero->setDate($y, $m, min($dia, (int)$primero->format('t')))->format('Y-m-d');
}
/** Conserva la semana ISO (incluido su año ISO) y los días elegidos. */
function tx_yoy_semana_iso_anterior(int $isoYear, int $semana): ?DateTimeImmutable {
    $lunes = (new DateTimeImmutable('2020-01-01'))->setISODate($isoYear - 1, $semana, 1);
    return ((int)$lunes->format('W') === $semana && (int)$lunes->format('o') === $isoYear - 1)
        ? $lunes : null;
}
$tx_yoy_inicio = tx_yoy_fecha_anterior($fecha_inicio_dashboard);
$tx_yoy_fin = tx_yoy_fecha_anterior($fecha_fin_dashboard);
$tx_yoy_iso_days = [];
$tx_yoy_week_valid = true;
if ($periodo === 'semanal') {
    $lunesAnterior = tx_yoy_semana_iso_anterior($tx_nav_anio_semana, $tx_nav_semana);
    $tx_yoy_week_valid = ($lunesAnterior !== null);
    if ($lunesAnterior) {
        $seleccionDias = $tx_dashboard_dias_iso ?: range(1,7);
        $diasFechas = [];
        foreach ($seleccionDias as $numeroDia) {
            $diasFechas[] = $lunesAnterior->modify('+'.((int)$numeroDia-1).' days')->format('Y-m-d');
        }
        sort($diasFechas);
        $tx_yoy_inicio = reset($diasFechas);
        $tx_yoy_fin = end($diasFechas);
        $tx_yoy_iso_days = $seleccionDias;
    }
}
if ($periodo === 'semanal') {
    $tx_cmp_inicio = (new DateTimeImmutable($fecha_inicio_dashboard))->modify('-7 days')->format('Y-m-d');
    $tx_cmp_fin = (new DateTimeImmutable($fecha_fin_dashboard))->modify('-7 days')->format('Y-m-d');
    $tx_cmp_dias_iso = $tx_dashboard_dias_iso;
} elseif ($rango_mode === 'custom') {
    // Fechas personalizadas: comparar contra el bloque INMEDIATAMENTE anterior
    // con la misma cantidad de días calendario, incluso cuando cruza meses.
    $tx_cmp_inicio = (new DateTimeImmutable($fecha_inicio_dashboard))
        ->modify('-'.(int)$dias_rango_dashboard.' days')->format('Y-m-d');
    $tx_cmp_fin = (new DateTimeImmutable($fecha_inicio_dashboard))
        ->modify('-1 day')->format('Y-m-d');
    $tx_cmp_dias_iso = [];
} else {
    // Mes / MTD: conserva los mismos días de calendario del mes previo.
    $tx_cmp_inicio = tx_index_mes_previo_fecha($fecha_inicio_dashboard);
    $tx_cmp_fin = tx_index_mes_previo_fecha($fecha_fin_dashboard);
    $tx_cmp_dias_iso = [];
}
if ($tx_yoy_enabled) {
    $tx_cmp_inicio = $tx_yoy_inicio;
    $tx_cmp_fin = $tx_yoy_fin;
    $tx_cmp_dias_iso = $tx_yoy_iso_days;
}
$tx_cmp_periodo = tx_index_etiqueta_periodo($tx_cmp_inicio,$tx_cmp_fin);
$tx_cmp_inst = tx_index_kpi_previo($conexion,'instalaciones',$tx_cmp_inicio,$tx_cmp_fin,
    $tx_cmp_dias_iso,$rol_consulta,(bool)$scope_filtrar_por_distrito,(string)$scope_distritos_sql,
    (bool)$por_distrito,(string)$distritos_sql,$folio_ids);
$tx_cmp_vent = tx_index_kpi_previo($conexion,'ventas',$tx_cmp_inicio,$tx_cmp_fin,
    $tx_cmp_dias_iso,$rol_consulta,(bool)$scope_filtrar_por_distrito,(string)$scope_distritos_sql,
    (bool)$por_distrito,(string)$distritos_sql,$folio_ids);
// Sin historial NO interpretamos cero registros como desempeño de cero.
if ($tx_yoy_enabled && (!$tx_yoy_week_valid || ($tx_cmp_inst === 0 && $tx_cmp_vent === 0))) {
    $tx_cmp_inst = $tx_cmp_vent = null;
}
$tx_cmp_conv = ($tx_cmp_inst !== null && $tx_cmp_vent !== null)
    ? ($tx_cmp_vent > 0 ? round($tx_cmp_inst/$tx_cmp_vent*100,1) : 0.0) : null;
$tx_cmp_kpis = [
    'inst'=>tx_index_kpi_variacion((float)$kpi_inst,$tx_cmp_inst !== null ? (float)$tx_cmp_inst : null),
    'vent'=>tx_index_kpi_variacion((float)$kpi_vent,$tx_cmp_vent !== null ? (float)$tx_cmp_vent : null),
    'conv'=>tx_index_kpi_variacion((float)$kpi_conv,$tx_cmp_conv,true),
];
// Etiqueta accesible con base real (sin tercer campo en cada tarjeta).
$tx_cmp_base = [
    'inst'=>$tx_cmp_inst !== null ? number_format($tx_cmp_inst) : 'N/D',
    'vent'=>$tx_cmp_vent !== null ? number_format($tx_cmp_vent) : 'N/D',
    'conv'=>$tx_cmp_conv !== null ? number_format($tx_cmp_conv,1).'%' : 'N/D',
];


// ── HC ───────────────────────────────────────────────────────────────────────
$kpi_hc_act = 0; $kpi_hc_vac = 0;
if ($semana_actual && $anio_actual) {
    if (in_array($rol_consulta, ['admin','director_regional'], true)) {
        $r_hc_act = mysqli_query($conexion, "SELECT COUNT(*) as total FROM hc WHERE numero_talento_gs NOT LIKE '%VACANTE%' AND semana=$semana_actual AND anio=$anio_actual AND posicion IN ($puestos_comerciales)");
        $r_hc_vac = mysqli_query($conexion, "SELECT COUNT(*) as total FROM hc WHERE numero_talento_gs LIKE '%VACANTE%' AND semana=$semana_actual AND anio=$anio_actual AND posicion IN ($puestos_comerciales)");
    } else {
        if (!empty($subordinados_ids)) {
            $ph = implode(',', array_fill(0, count($subordinados_ids), '?'));
            $stmt_act = mysqli_prepare($conexion, "SELECT COUNT(*) as total FROM hc WHERE numero_talento_gs NOT LIKE '%VACANTE%' AND semana=? AND anio=? AND posicion IN ($puestos_comerciales) AND id_posicion IN ($ph)");
            $tipos = 'ii' . str_repeat('s', count($subordinados_ids));
            $bind  = array_merge([$semana_actual, $anio_actual], array_values($subordinados_ids));
            mysqli_stmt_bind_param($stmt_act, $tipos, ...$bind);
            mysqli_stmt_execute($stmt_act);
            $r_hc_act = mysqli_stmt_get_result($stmt_act);
            $stmt_vac = mysqli_prepare($conexion, "SELECT COUNT(*) as total FROM hc WHERE numero_talento_gs LIKE '%VACANTE%' AND semana=? AND anio=? AND posicion IN ($puestos_comerciales) AND posicion_lr IN ($ph)");
            mysqli_stmt_bind_param($stmt_vac, $tipos, ...$bind);
            mysqli_stmt_execute($stmt_vac);
            $r_hc_vac = mysqli_stmt_get_result($stmt_vac);
        } else {
            $r_hc_act = mysqli_query($conexion, "SELECT 0 as total");
            $r_hc_vac = mysqli_query($conexion, "SELECT 0 as total");
        }
    }
    $kpi_hc_act = $r_hc_act ? (mysqli_fetch_assoc($r_hc_act)['total'] ?? 0) : 0;
    $kpi_hc_vac = $r_hc_vac ? (mysqli_fetch_assoc($r_hc_vac)['total'] ?? 0) : 0;
}
$kpi_hc_total = $kpi_hc_act + $kpi_hc_vac;
$kpi_hc_pct   = $kpi_hc_total > 0 ? round(($kpi_hc_act / $kpi_hc_total) * 100) : 0;

// ── META ─────────────────────────────────────────────────────────────────────
// Se reutiliza la misma fecha de corte definida arriba.
$ayer_timestamp = $fecha_corte_timestamp;
$dia_ayer           = $dia_fin_dashboard;
$dias_transcurridos = $dias_rango_dashboard; 

$kpi_meta_acum      = 0;
$kpi_meta_pct       = 0;

if ($mostrar_meta) {
    if (($meta_propia_operativa_dashboard ?? 0) > 0 && !$scope_filtrar_por_distrito && !$por_distrito) {
        // Meta asignada al tablero actual desde Ejecución Operativa.
        // Ejemplo: meta del Líder capturada por su Director Distrital.
        $kpi_meta_acum = (int)$meta_propia_operativa_dashboard;
        $kpi_meta_pct  = $kpi_meta_acum > 0 ? round(($kpi_inst / $kpi_meta_acum) * 100) : 0;
    } else {
        if (in_array($rol_consulta, ['admin','director_regional'], true)) {
            $r_meta = mysqli_query($conexion, "SELECT SUM(meta_diaria) as meta_diaria_total FROM metas_instalacion WHERE " . tx_dashboard_meta_fecha_where() . "");
        } elseif ($scope_filtrar_por_distrito) {
            $r_meta = mysqli_query($conexion, "SELECT SUM(meta_diaria) as meta_diaria_total FROM metas_instalacion WHERE " . tx_dashboard_meta_fecha_where() . " AND distrito IN ($scope_distritos_sql)");
        } else {
            $r_meta = mysqli_query($conexion, "SELECT SUM(meta_diaria) as meta_diaria_total FROM metas_instalacion WHERE " . tx_dashboard_meta_fecha_where() . " AND distrito IN ($distritos_sql)");
        }

        if ($r_meta && $row_meta = mysqli_fetch_assoc($r_meta)) {
            $meta_diaria_total = (float)($row_meta['meta_diaria_total'] ?? 0);
            $kpi_meta_acum     = round($meta_diaria_total);
            $kpi_meta_pct      = $kpi_meta_acum > 0 ? round(($kpi_inst / $kpi_meta_acum) * 100) : 0;
        }
    }
}


// ── CUMPLIMIENTO NIVEL INFERIOR VS META ──────────────────────────────────────
// Muestra el desempeño del nivel jerárquico inmediato inferior.
// Admin/Regional: Distritos. Director: Líderes. Líder: Coaches. Coach: Vendedores.
function tx_distrito_equivalentes_array($distrito) {
    $d = trim((string)$distrito);
    $arr = [$d];
    if ($d === 'COATZA MINA') $arr[] = 'COATZA / MINA';
    if ($d === 'COATZA / MINA') $arr[] = 'COATZA MINA';
    return array_values(array_unique($arr));
}

function tx_sql_in_escaped($conexion, $vals) {
    $vals = array_values(array_filter(array_unique($vals), function($v) { return trim((string)$v) !== ''; }));
    if (empty($vals)) return "''";
    return "'" . implode("','", array_map(function($v) use ($conexion) {
        return mysqli_real_escape_string($conexion, (string)$v);
    }, $vals)) . "'";
}


function tx_dias_habiles_rango_mes($conexion, $anio, $mes, $dia_inicio, $dia_fin) {
    $inicio = sprintf('%04d-%02d-%02d', (int)$anio, (int)$mes, (int)$dia_inicio);
    $fin    = sprintf('%04d-%02d-%02d', (int)$anio, (int)$mes, (int)$dia_fin);

    // Se excluyen domingos y fechas registradas en dias_inhabiles.
    // Si la tabla dias_inhabiles no existe o no trae datos, al menos excluye domingos.
    $sql = "
        SELECT COUNT(*) AS total
        FROM (
            SELECT DATE_ADD('$inicio', INTERVAL n DAY) AS fecha
            FROM (
                SELECT a.N + b.N * 10 + c.N * 100 AS n
                FROM 
                    (SELECT 0 N UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) a,
                    (SELECT 0 N UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) b,
                    (SELECT 0 N UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3) c
            ) nums
            WHERE DATE_ADD('$inicio', INTERVAL n DAY) <= '$fin'
        ) calendario
        WHERE DAYOFWEEK(fecha) <> 1
          AND NOT EXISTS (
              SELECT 1
              FROM dias_inhabiles di
              WHERE di.fecha = calendario.fecha
          )
    ";
    $r = mysqli_query($conexion, $sql);
    if ($r && $row = mysqli_fetch_assoc($r)) {
        return (int)($row['total'] ?? 0);
    }

    // Fallback defensivo si algo falla en SQL.
    $count = 0;
    $ts_ini = strtotime($inicio);
    $ts_fin = strtotime($fin);
    for ($ts = $ts_ini; $ts <= $ts_fin; $ts += 86400) {
        if ((int)date('w', $ts) !== 0) $count++;
    }
    return $count;
}



function tx_dias_habiles_rango_fechas($conexion, $fecha_inicio, $fecha_fin) {
    /*
    |--------------------------------------------------------------------------
    | TOTALXPEDIENT - DÍAS HÁBILES POR RANGO DE FECHAS
    |--------------------------------------------------------------------------
    |
    | Uso:
    |   Prorratear metas semanales capturadas en ejecucion_operativa_metas
    |   cuando el dashboard analiza un periodo mayor o menor a una semana.
    |
    | Regla:
    |   - Excluye domingos.
    |   - Excluye fechas registradas en dias_inhabiles.
    |--------------------------------------------------------------------------
    */
    $fecha_inicio = date('Y-m-d', strtotime($fecha_inicio));
    $fecha_fin    = date('Y-m-d', strtotime($fecha_fin));
    if (($GLOBALS['periodo'] ?? '') === 'semanal'
        && $fecha_inicio === ($GLOBALS['fecha_inicio_dashboard'] ?? '')
        && $fecha_fin === ($GLOBALS['fecha_fin_dashboard'] ?? '')) {
        $dias=[];
        foreach (($GLOBALS['tx_fechas_seleccionadas'] ?? []) as $f) {
            if ((int)date('N',strtotime($f))!==7) $dias[$f]=true;
        }
        if ($dias) {
            $fechaIniSql=mysqli_real_escape_string($conexion,min(array_keys($dias)));
            $fechaFinSql=mysqli_real_escape_string($conexion,max(array_keys($dias)));
            $festivos=mysqli_query($conexion,"SELECT fecha FROM dias_inhabiles WHERE activo=1 AND fecha BETWEEN '$fechaIniSql' AND '$fechaFinSql'");
            while($festivos && $fila=mysqli_fetch_assoc($festivos)) unset($dias[$fila['fecha']]);
        }
        return count($dias);
    }


    if ($fecha_inicio > $fecha_fin) {
        $tmp = $fecha_inicio;
        $fecha_inicio = $fecha_fin;
        $fecha_fin = $tmp;
    }

    $inicio_sql = mysqli_real_escape_string($conexion, $fecha_inicio);
    $fin_sql    = mysqli_real_escape_string($conexion, $fecha_fin);

    $sql = "
        SELECT COUNT(*) AS total
        FROM (
            SELECT DATE_ADD('$inicio_sql', INTERVAL n DAY) AS fecha
            FROM (
                SELECT a.N + b.N * 10 + c.N * 100 AS n
                FROM
                    (SELECT 0 N UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) a,
                    (SELECT 0 N UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) b,
                    (SELECT 0 N UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3) c
            ) nums
            WHERE DATE_ADD('$inicio_sql', INTERVAL n DAY) <= '$fin_sql'
        ) calendario
        WHERE DAYOFWEEK(fecha) <> 1
          AND NOT EXISTS (
              SELECT 1
              FROM dias_inhabiles di
              WHERE di.fecha = calendario.fecha
          )
    ";

    $r = mysqli_query($conexion, $sql);
    if ($r && $row = mysqli_fetch_assoc($r)) {
        return (int)($row['total'] ?? 0);
    }

    // Fallback defensivo.
    $count = 0;
    $ts_ini = strtotime($fecha_inicio);
    $ts_fin = strtotime($fecha_fin);
    for ($ts = $ts_ini; $ts <= $ts_fin; $ts += 86400) {
        if ((int)date('w', $ts) !== 0) $count++;
    }
    return $count;
}

function tx_canales_cumplimiento_dashboard() {
    /*
    |--------------------------------------------------------------------------
    | TOTALXPEDIENT - HOMOLOGACIÓN DE CANALES PARA CUMPLIMIENTO
    |--------------------------------------------------------------------------
    |
    | REGLA VIGENTE JUNIO 2026:
    |
    |   CALL CENTER:
    |       Meta = Call Center BTL + Call Center Web
    |       Real = origen_prospecto Call Center, excluyendo subcanal Venta Técnico.
    |
    |   CAMBACEO:
    |       Meta = Cambaceo
    |       Real = Cambaceo
    |
    |   PUNTO DE VENTA:
    |       Meta = Punto de Venta
    |       Real = Punto de Venta
    |
    |   ECOMMERCE:
    |       Meta = Ecommerce
    |       Real = eCommerce
    |
    |   AUTOEMPRESARIOS AUTORIZADOS:
    |       Meta = Autoempresarios
    |       Real = Autoempresarios Autorizados
    |
    |   VENTA TÉCNICO:
    |       Meta = Venta Técnico
    |       Real = registros de Call Center con subcanal Venta Técnico.
    |
    |   OTROS - Sin meta:
    |       Meta = 0
    |       Real = Venta Digital + Winback + Desarrollos + Distribuidor + Otro
    |
    | IMPORTANTE:
    | Antes se sumaba Autoempresarios + Venta Técnico dentro de
    | Autoempresarios Autorizados. Esa lógica queda separada por el hallazgo
    | del subcanal Venta Técnico.
    |--------------------------------------------------------------------------
    */
    return [
        'CALL CENTER' => [
            'meta' => ['Call Center BTL', 'Call Center Web'],
            'real' => ['Call Center'],
            'exclude_subcanal' => ['Venta Técnico', 'Venta Tecnico']
        ],
        'CAMBACEO' => [
            'meta' => ['Cambaceo'],
            'real' => ['Cambaceo']
        ],
        'PUNTO DE VENTA' => [
            'meta' => ['Punto de Venta'],
            'real' => ['Punto de Venta']
        ],
        'ECOMMERCE' => [
            'meta' => ['Ecommerce'],
            'real' => ['eCommerce']
        ],
        'AUTOEMPRESARIOS AUTORIZADOS' => [
            'meta' => ['Autoempresarios'],
            'real' => ['Autoempresarios Autorizados']
        ],
        'VENTA TÉCNICO' => [
            'meta' => ['Venta Técnico'],
            'real' => ['Call Center'],
            'only_subcanal' => ['Venta Técnico', 'Venta Tecnico']
        ],
        'OTROS - Sin meta' => [
            'meta' => [],
            'real' => ['Venta Digital', 'Winback', 'Desarrollos', 'Distribuidor', 'Otro']
        ],
    ];
}

function tx_subcanal_column_instalaciones($conexion) {
    /*
     * Campo esperado: instalaciones.subcanal.
     * Se valida de forma defensiva para no romper el dashboard si en algún
     * ambiente el campo aún no existe. Si no existe, no aplica filtro.
     */
    static $col = null;
    if ($col !== null) return $col;

    $candidatos = ['subcanal', 'sub_canal', 'subcanal_venta'];
    foreach ($candidatos as $cand) {
        $cand_esc = mysqli_real_escape_string($conexion, $cand);
        $r = mysqli_query($conexion, "SHOW COLUMNS FROM instalaciones LIKE '$cand_esc'");
        if ($r && mysqli_num_rows($r) > 0) {
            $col = $cand;
            return $col;
        }
    }

    $col = '';
    return $col;
}

function tx_sql_subcanal_filter_dashboard($conexion, $canales, $mode = 'only') {
    $col = tx_subcanal_column_instalaciones($conexion);
    if ($col === '' || empty($canales)) return '';

    $col_sql = "`" . str_replace("`", "", $col) . "`";
    $canales_sql = tx_sql_in_upper_trim($conexion, $canales);

    if ($mode === 'exclude') {
        return " AND (
            $col_sql IS NULL
            OR TRIM($col_sql) = ''
            OR UPPER(TRIM($col_sql)) NOT IN ($canales_sql)
        )";
    }

    return " AND UPPER(TRIM(COALESCE($col_sql,''))) IN ($canales_sql)";
}

function tx_sql_in_upper_trim($conexion, $vals) {
    $vals = array_values(array_filter(array_unique($vals), function($v) {
        return trim((string)$v) !== '';
    }));
    if (empty($vals)) return "''";
    return "'" . implode("','", array_map(function($v) use ($conexion) {
        return mysqli_real_escape_string($conexion, strtoupper(trim((string)$v)));
    }, $vals)) . "'";
}

function tx_meta_canal_dashboard($conexion, $canal, $mes, $anio, $rango_mode, $dia_inicio, $dia_fin, $scope_sql = '') {
    $where_scope = $scope_sql !== '' ? " AND distrito IN ($scope_sql)" : "";
    $mapa = tx_canales_cumplimiento_dashboard();
    $canales_meta = $mapa[$canal]['meta'] ?? [];

    if (empty($canales_meta)) return 0;

    $canales_sql = tx_sql_in_upper_trim($conexion, $canales_meta);

    /*
    |--------------------------------------------------------------------------
    | TOTALXPEDIENT - META POR CANAL DE VENTA
    |--------------------------------------------------------------------------
    |
    | La meta por canal se calcula con:
    |
    |     META = SUM(meta_diaria)
    |
    | usando el rango seleccionado en el calendario del dashboard.
    |
    | Esto respeta la carga diaria real de metas:
    | si un día viene con meta 0, especial o ajustada, se toma tal cual.
    |
    | La suma de metas por canal debe cuadrar con la meta del velocímetro
    | Avance vs Meta, siempre que ambos usen el mismo rango y el mismo scope.
    |--------------------------------------------------------------------------
    */

    $r = mysqli_query($conexion, "
        SELECT COALESCE(SUM(meta_diaria),0) AS meta_rango
        FROM metas_instalacion
        WHERE " . tx_dashboard_meta_fecha_where() . "
          AND UPPER(TRIM(canal)) IN ($canales_sql)
          $where_scope
    ");
    $row = $r ? mysqli_fetch_assoc($r) : null;
    return (int)round((float)($row['meta_rango'] ?? 0));
}

function tx_real_inst_canal_dashboard($conexion, $canal, $mes, $anio, $cond_dia_fecha, $scope_sql = '') {
    $where_scope = $scope_sql !== '' ? " AND distrito IN ($scope_sql)" : "";
    $mapa = tx_canales_cumplimiento_dashboard();
    $regla = $mapa[$canal] ?? [];
    $canales_real = $regla['real'] ?? [];

    if (empty($canales_real)) return 0;

    $canales_sql = tx_sql_in_upper_trim($conexion, $canales_real);
    $where_subcanal = '';

    if (!empty($regla['only_subcanal'])) {
        $where_subcanal = tx_sql_subcanal_filter_dashboard($conexion, $regla['only_subcanal'], 'only');
    } elseif (!empty($regla['exclude_subcanal'])) {
        $where_subcanal = tx_sql_subcanal_filter_dashboard($conexion, $regla['exclude_subcanal'], 'exclude');
    }

    $r = mysqli_query($conexion, "
        SELECT COUNT(cuenta) AS total
        FROM instalaciones
        WHERE " . tx_dashboard_where_fecha('fecha') . "
          AND origen_prospecto IS NOT NULL
          AND origen_prospecto <> '-'
          AND UPPER(TRIM(origen_prospecto)) IN ($canales_sql)
          $where_subcanal
          $where_scope
    ");
    $row = $r ? mysqli_fetch_assoc($r) : null;
    return (int)($row['total'] ?? 0);
}

function tx_arpu_instalaciones_dashboard($conexion, $mes, $anio, $cond_dia_fecha, $scope_sql = '', $folios = []) {
    /*
    |--------------------------------------------------------------------------
    | TOTALXPEDIENT - ARPU COMERCIAL
    |--------------------------------------------------------------------------
    |
    | Fuente oficial:
    |   instalaciones.precio_pronto_pago
    |
    | Regla de negocio:
    |   ARPU = SUM(precio_pronto_pago) / instalaciones válidas
    |
    | Exclusiones:
    |   - precio_pronto_pago <= 0
    |   - origen_prospecto '-' o vacío
    |   - registros sin estructura comercial: lider '-' o vacío
    |
    | Esto evita contaminar el ARPU comercial con instalaciones corporativas,
    | Solución a la Medida o registros no asignados.
    |
    | La función respeta el mismo rango de días y scope jerárquico del dashboard.
    |--------------------------------------------------------------------------
    */
    $where_scope = $scope_sql !== '' ? " AND distrito IN ($scope_sql)" : "";
    $where_folios = "";

    if (!empty($folios)) {
        $folios_sql = tx_sql_in_escaped($conexion, $folios);
        $where_folios = " AND folio_empleado IN ($folios_sql)";
    }

    $r = mysqli_query($conexion, "
        SELECT 
            COALESCE(SUM(precio_pronto_pago),0) AS ingreso,
            COUNT(cuenta) AS instalaciones_validas
        FROM instalaciones
        WHERE MONTH(fecha)=".(int)$mes."
          AND YEAR(fecha)=".(int)$anio."
          $cond_dia_fecha
          AND precio_pronto_pago > 0
          AND origen_prospecto IS NOT NULL
          AND TRIM(origen_prospecto) <> ''
          AND origen_prospecto <> '-'
          AND lider IS NOT NULL
          AND TRIM(lider) <> ''
          AND lider <> '-'
          $where_scope
          $where_folios
    ");
    $row = $r ? mysqli_fetch_assoc($r) : null;
    $instalaciones = (int)($row['instalaciones_validas'] ?? 0);
    $ingreso = (float)($row['ingreso'] ?? 0);

    return $instalaciones > 0 ? round($ingreso / $instalaciones, 2) : 0;
}

function tx_meta_acum_distrito($conexion, $distrito, $mes, $anio, $dias) {
    $dsql = tx_sql_in_escaped($conexion, tx_distrito_equivalentes_array($distrito));
    $r = mysqli_query($conexion, "SELECT SUM(meta_diaria) AS meta FROM metas_instalacion WHERE " . tx_dashboard_meta_fecha_where() . " AND distrito IN ($dsql)");
    $row = $r ? mysqli_fetch_assoc($r) : null;
    // Meta ya es SUM(meta_diaria) del rango exacto; no multiplicar otra vez por días.
    return (int)round((float)($row['meta'] ?? 0));
}

function tx_real_inst_distrito($conexion, $distrito, $mes, $anio, $cond_dia_fecha) {
    $dsql = tx_sql_in_escaped($conexion, tx_distrito_equivalentes_array($distrito));
    $r = mysqli_query($conexion, "SELECT COUNT(cuenta) AS total FROM instalaciones WHERE " . tx_dashboard_where_fecha('fecha') . " AND origen_prospecto <> '-' AND distrito IN ($dsql)");
    $row = $r ? mysqli_fetch_assoc($r) : null;
    return (int)($row['total'] ?? 0);
}

function tx_direct_children($conexion, $root_id, $semana, $anio, $target_nivel = '') {
    $root = mysqli_real_escape_string($conexion, (string)$root_id);
    $extra_lr_sur = tx_sur_hc_relacion_excepcional_sql((string)$root_id, $anio !== null ? (int)$anio : null);
    $sql = "
        SELECT DISTINCT id_posicion, nombre_colaborador, posicion, puesto_lr, distrito
        FROM hc
        WHERE (posicion_lr = '$root'$extra_lr_sur)
          AND semana = ".(int)$semana."
          AND anio = ".(int)$anio."
          AND nombre_colaborador <> 'VACANTE'
          AND numero_talento_gs NOT LIKE '%VACANTE%'
        ORDER BY nombre_colaborador
    ";
    $res = mysqli_query($conexion, $sql);
    $out = [];
    while ($res && $row = mysqli_fetch_assoc($res)) {
        $nivel_row = nivel_dashboard_hc($row['posicion'] ?? '', $row['puesto_lr'] ?? '');
        if ($target_nivel === '' || $nivel_row === $target_nivel) {
            $out[] = $row;
        }
    }
    return $out;
}

function tx_hc_activo_posiciones($conexion, $ids, $semana, $anio, $puestos_comerciales) {
    if (empty($ids)) return 0;
    $ids_sql = tx_sql_in_escaped($conexion, $ids);
    $r = mysqli_query($conexion, "SELECT COUNT(*) AS total FROM hc WHERE semana=".(int)$semana." AND anio=".(int)$anio." AND numero_talento_gs NOT LIKE '%VACANTE%' AND posicion IN ($puestos_comerciales) AND id_posicion IN ($ids_sql)");
    $row = $r ? mysqli_fetch_assoc($r) : null;
    return (int)($row['total'] ?? 0);
}

function tx_real_inst_folios($conexion, $folios, $mes, $anio, $cond_dia_fecha) {
    if (empty($folios)) return 0;
    $folios_sql = tx_sql_in_escaped($conexion, $folios);
    $r = mysqli_query($conexion, "SELECT COUNT(cuenta) AS total FROM instalaciones WHERE " . tx_dashboard_where_fecha('fecha') . " AND origen_prospecto <> '-' AND folio_empleado IN ($folios_sql)");
    $row = $r ? mysqli_fetch_assoc($r) : null;
    return (int)($row['total'] ?? 0);
}

function tx_columna_existe_dashboard($conexion, $tabla, $columna) {
    static $cache = [];
    $key = $tabla . '.' . $columna;
    if (array_key_exists($key, $cache)) return $cache[$key];

    $tabla_esc = mysqli_real_escape_string($conexion, $tabla);
    $col_esc = mysqli_real_escape_string($conexion, $columna);
    $r = mysqli_query($conexion, "SHOW COLUMNS FROM `$tabla_esc` LIKE '$col_esc'");
    $cache[$key] = ($r && mysqli_num_rows($r) > 0);
    return $cache[$key];
}

function tx_tabla_existe_dashboard($conexion, $tabla) {
    static $cache = [];
    if (array_key_exists($tabla, $cache)) return $cache[$tabla];

    $tabla_esc = mysqli_real_escape_string($conexion, $tabla);
    $r = mysqli_query($conexion, "SHOW TABLES LIKE '$tabla_esc'");
    $cache[$tabla] = ($r && mysqli_num_rows($r) > 0);
    return $cache[$tabla];
}

function tx_segmento_instalacion_expr_dashboard($conexion, $alias = '') {
    /*
    |--------------------------------------------------------------------------
    | TOTALXPEDIENT - RESIDENCIAL / NEGOCIOS
    |--------------------------------------------------------------------------
    | Misma lógica base de Ranking Vendedor:
    | el paquete instalado se clasifica contra catalogo_paquetes.
    |
    | Matching:
    |   instalaciones.plan / nombre_plan / paquete / nombre_paquete
    |   contra catalogo_paquetes.nombre_plan.
    |
    | Negocios:
    |   si el valor clasificador contiene NEGOC / BUSINESS / EMPRES / PYME / SME.
    | Resto:
    |   Residencial.
    |--------------------------------------------------------------------------
    */
    $prefix = $alias !== '' ? "`" . str_replace("`", "", $alias) . "`." : "";

    $plan_cols = ['plan', 'nombre_plan', 'paquete', 'nombre_paquete'];
    $plan_parts = [];
    foreach ($plan_cols as $col) {
        if (tx_columna_existe_dashboard($conexion, 'instalaciones', $col)) {
            $plan_parts[] = "NULLIF(TRIM(" . $prefix . "`" . str_replace("`", "", $col) . "`),'')";
        }
    }
    $plan_expr = !empty($plan_parts) ? "COALESCE(" . implode(", ", $plan_parts) . ", '')" : "''";

    $sources = [];

    if (
        tx_tabla_existe_dashboard($conexion, 'catalogo_paquetes') &&
        tx_columna_existe_dashboard($conexion, 'catalogo_paquetes', 'nombre_plan') &&
        !empty($plan_parts)
    ) {
        $cat_cols = [
            'segmento','tipo_segmento','tipo_cliente','tipo_servicio','tipo_venta',
            'mercado','unidad_negocio','negocio','linea_negocio','categoria',
            'familia','tipo','producto'
        ];
        $cat_parts = [];
        foreach ($cat_cols as $col) {
            if (tx_columna_existe_dashboard($conexion, 'catalogo_paquetes', $col)) {
                $cat_parts[] = "NULLIF(TRIM(cp.`" . str_replace("`", "", $col) . "`),'')";
            }
        }
        $cat_parts[] = "NULLIF(TRIM(cp.`nombre_plan`),'')";

        $sources[] = "(
            SELECT COALESCE(" . implode(", ", $cat_parts) . ", '')
            FROM catalogo_paquetes cp
            WHERE UPPER(TRIM(cp.`nombre_plan`)) = UPPER(TRIM($plan_expr))
            LIMIT 1
        )";
    }

    // Respaldo defensivo si falta catálogo o no empata el plan.
    $inst_cols = [
        'segmento','tipo_segmento','tipo_cliente','tipo_servicio','tipo_venta',
        'mercado','unidad_negocio','negocio','linea_negocio','canal_segmento','categoria'
    ];
    foreach ($inst_cols as $col) {
        if (tx_columna_existe_dashboard($conexion, 'instalaciones', $col)) {
            $sources[] = "NULLIF(TRIM(" . $prefix . "`" . str_replace("`", "", $col) . "`),'')";
        }
    }
    if (!empty($plan_parts)) $sources[] = $plan_expr;

    if (empty($sources)) return "'RES'";

    $segmento_expr = "UPPER(COALESCE(" . implode(", ", $sources) . ", ''))";

    return "CASE
        WHEN $segmento_expr LIKE '%NEGOC%'
          OR $segmento_expr LIKE '%BUSINESS%'
          OR $segmento_expr LIKE '%EMPRES%'
          OR $segmento_expr LIKE '%PYME%'
          OR $segmento_expr LIKE '%SME%'
        THEN 'NEG'
        ELSE 'RES'
    END";
}


function tx_segmento_venta_expr_dashboard($conexion, $alias = '') {
    /*
    |--------------------------------------------------------------------------
    | TOTALXPEDIENT - VENTAS POR OFERTA RES-NEG
    |--------------------------------------------------------------------------
    | Regla final:
    |   ventas.nombre_plan = catalogo_paquetes.nombre_plan
    |   catalogo_paquetes.tipo = RESIDENCIAL / NEGOCIOS
    |
    | IMPORTANTE:
    | Se usa MATCH EXACTO contra nombre_plan. No usar LIKE parcial porque puede
    | cruzar contra paquetes incorrectos y distorsionar la mezcla RES-NEG.
    |--------------------------------------------------------------------------
    */
    $prefix = $alias !== '' ? "`" . str_replace("`", "", $alias) . "`." : "";

    if (
        !tx_columna_existe_dashboard($conexion, 'ventas', 'nombre_plan') ||
        !tx_tabla_existe_dashboard($conexion, 'catalogo_paquetes') ||
        !tx_columna_existe_dashboard($conexion, 'catalogo_paquetes', 'nombre_plan') ||
        !tx_columna_existe_dashboard($conexion, 'catalogo_paquetes', 'tipo')
    ) {
        return "'RESIDENCIAL'";
    }

    return "COALESCE((
        SELECT cp.`tipo`
        FROM catalogo_paquetes cp
        WHERE UPPER(TRIM(cp.`nombre_plan`)) = UPPER(TRIM(" . $prefix . "`nombre_plan`))
        LIMIT 1
    ), 'RESIDENCIAL')";
}

function tx_mix_res_neg_where_dashboard($conexion, $where_sql) {
    $expr = tx_segmento_instalacion_expr_dashboard($conexion);
    $sql = "
        SELECT
            COUNT(cuenta) AS total,
            SUM(CASE WHEN ($expr) = 'NEG' THEN 1 ELSE 0 END) AS negocios
        FROM instalaciones
        WHERE $where_sql
    ";
    $r = mysqli_query($conexion, $sql);
    $row = $r ? mysqli_fetch_assoc($r) : null;

    $total = (int)($row['total'] ?? 0);
    $neg = (int)($row['negocios'] ?? 0);
    if ($total <= 0) return ['total'=>0,'res_pct'=>null,'neg_pct'=>null];

    $neg_pct = (int)round(($neg / $total) * 100);
    $res_pct = max(0, 100 - $neg_pct);
    return ['total'=>$total, 'res_pct'=>$res_pct, 'neg_pct'=>$neg_pct];
}

function tx_mix_res_neg_distrito_dashboard($conexion, $distrito, $mes, $anio, $cond_dia_fecha) {
    $dsql = tx_sql_in_escaped($conexion, tx_distrito_equivalentes_array($distrito));
    return tx_mix_res_neg_where_dashboard(
        $conexion,
        tx_dashboard_where_fecha('fecha') . "
         AND origen_prospecto <> '-'
         AND distrito IN ($dsql)"
    );
}

function tx_mix_res_neg_folios_dashboard($conexion, $folios, $mes, $anio, $cond_dia_fecha) {
    if (empty($folios)) return ['total'=>0,'res_pct'=>null,'neg_pct'=>null];

    $folios_sql = tx_sql_in_escaped($conexion, $folios);
    return tx_mix_res_neg_where_dashboard(
        $conexion,
        tx_dashboard_where_fecha('fecha') . "
         AND origen_prospecto <> '-'
         AND folio_empleado IN ($folios_sql)"
    );
}

function tx_mix_res_neg_canal_dashboard($conexion, $canal, $mes, $anio, $cond_dia_fecha, $scope_sql = '') {
    $mapa = tx_canales_cumplimiento_dashboard();
    $regla = $mapa[$canal] ?? [];
    $canales_real = $regla['real'] ?? [];
    if (empty($canales_real)) return ['total'=>0,'res_pct'=>null,'neg_pct'=>null];

    $canales_sql = tx_sql_in_upper_trim($conexion, $canales_real);
    $where_subcanal = '';
    if (!empty($regla['only_subcanal'])) {
        $where_subcanal = tx_sql_subcanal_filter_dashboard($conexion, $regla['only_subcanal'], 'only');
    } elseif (!empty($regla['exclude_subcanal'])) {
        $where_subcanal = tx_sql_subcanal_filter_dashboard($conexion, $regla['exclude_subcanal'], 'exclude');
    }
    $where_scope = $scope_sql !== '' ? " AND distrito IN ($scope_sql)" : "";

    return tx_mix_res_neg_where_dashboard(
        $conexion,
        tx_dashboard_where_fecha('fecha') . "
         AND origen_prospecto IS NOT NULL
         AND origen_prospecto <> '-'
         AND UPPER(TRIM(origen_prospecto)) IN ($canales_sql)
         $where_subcanal
         $where_scope"
    );
}



function tx_meta_operativa_asignada($conexion, $anio, $semana, $id_superior, $id_subordinado, $nivel_superior, $nivel_subordinado) {
    // 1) Búsqueda exacta: semana/año + superior + subordinado + niveles.
    $sql = "
        SELECT COALESCE(SUM(meta_asignada),0) AS meta
        FROM ejecucion_operativa_metas
        WHERE anio = ?
          AND semana = ?
          AND id_superior = ?
          AND id_subordinado = ?
          AND nivel_superior = ?
          AND nivel_subordinado = ?
    ";
    $stmt = mysqli_prepare($conexion, $sql);
    if ($stmt) {
        mysqli_stmt_bind_param(
            $stmt,
            "iissss",
            $anio,
            $semana,
            $id_superior,
            $id_subordinado,
            $nivel_superior,
            $nivel_subordinado
        );
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        mysqli_stmt_close($stmt);
        $meta = (int)($row['meta'] ?? 0);
        if ($meta > 0) return $meta;
    }

    // 2) Respaldo: si el dashboard está consultando desde admin/scope y el id_superior no coincide,
    // tomar la última meta positiva capturada para ese subordinado en la misma semana/año/niveles.
    $sql = "
        SELECT meta_asignada AS meta
        FROM ejecucion_operativa_metas
        WHERE anio = ?
          AND semana = ?
          AND id_subordinado = ?
          AND nivel_superior = ?
          AND nivel_subordinado = ?
          AND meta_asignada > 0
        ORDER BY updated_at DESC, id DESC
        LIMIT 1
    ";
    $stmt = mysqli_prepare($conexion, $sql);
    if (!$stmt) return 0;
    mysqli_stmt_bind_param(
        $stmt,
        "iisss",
        $anio,
        $semana,
        $id_subordinado,
        $nivel_superior,
        $nivel_subordinado
    );
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);
    return (int)($row['meta'] ?? 0);
}


function tx_meta_operativa_asignada_periodo($conexion, $fecha_inicio, $fecha_fin, $id_superior, $id_subordinado, $nivel_superior, $nivel_subordinado) {
    /*
    |--------------------------------------------------------------------------
    | TOTALXPEDIENT - META OPERATIVA VIGENTE PRORRATEADA AL PERIODO
    |--------------------------------------------------------------------------
    |
    | Corrige la tarjeta "Cumplimiento del nivel inferior vs meta".
    |
    | Regla vigente:
    |   Si existe meta_asignada > 0 en ejecucion_operativa_metas, se toma la
    |   meta semanal vigente del subordinado y se prorratea contra el rango
    |   seleccionado del dashboard.
    |
    | Formula:
    |   meta_periodo = (meta_semanal_vigente / 6) * dias_habiles_del_periodo
    |
    | Ejemplo:
    |   Maria Jose:
    |       meta semanal vigente = 170
    |       rango 01-16 junio = 14 dias habiles
    |       meta_periodo = 170 / 6 * 14 = 396.67 ~= 397
    |
    | IMPORTANTE:
    |   Antes se sumaban solo las semanas que tenian registro capturado. Eso
    |   provocaba que, si una semana del periodo no tenia captura, la meta
    |   quedara subestimada. Ahora se toma la meta vigente y se proyecta al
    |   periodo completo.
    |--------------------------------------------------------------------------
    */

    $inicio_ts = strtotime($fecha_inicio);
    $fin_ts    = strtotime($fecha_fin);
    if (!$inicio_ts || !$fin_ts) return 0;

    if ($inicio_ts > $fin_ts) {
        $tmp = $inicio_ts;
        $inicio_ts = $fin_ts;
        $fin_ts = $tmp;
    }

    $anio_fin = (int)date('o', $fin_ts);
    $semana_fin = (int)date('W', $fin_ts);

    $id_superior_esc = mysqli_real_escape_string($conexion, (string)$id_superior);
    $id_subordinado_esc = mysqli_real_escape_string($conexion, (string)$id_subordinado);
    $nivel_superior_esc = mysqli_real_escape_string($conexion, (string)$nivel_superior);
    $nivel_subordinado_esc = mysqli_real_escape_string($conexion, (string)$nivel_subordinado);

    // 1) Busqueda preferente: misma linea superior -> subordinado.
    $sql = "
        SELECT meta_asignada
        FROM ejecucion_operativa_metas
        WHERE id_superior = '$id_superior_esc'
          AND id_subordinado = '$id_subordinado_esc'
          AND nivel_superior = '$nivel_superior_esc'
          AND nivel_subordinado = '$nivel_subordinado_esc'
          AND meta_asignada > 0
          AND (
                anio < $anio_fin
                OR (anio = $anio_fin AND semana <= $semana_fin)
          )
        ORDER BY anio DESC, semana DESC, updated_at DESC, id DESC
        LIMIT 1
    ";
    $r = mysqli_query($conexion, $sql);
    $row = $r ? mysqli_fetch_assoc($r) : null;
    $meta_semanal = (int)($row['meta_asignada'] ?? 0);

    // 2) Respaldo: si el dashboard esta en scope/admin y no coincide id_superior,
    // toma la ultima meta positiva vigente para ese subordinado.
    if ($meta_semanal <= 0) {
        $sql = "
            SELECT meta_asignada
            FROM ejecucion_operativa_metas
            WHERE id_subordinado = '$id_subordinado_esc'
              AND nivel_superior = '$nivel_superior_esc'
              AND nivel_subordinado = '$nivel_subordinado_esc'
              AND meta_asignada > 0
              AND (
                    anio < $anio_fin
                    OR (anio = $anio_fin AND semana <= $semana_fin)
              )
            ORDER BY anio DESC, semana DESC, updated_at DESC, id DESC
            LIMIT 1
        ";
        $r = mysqli_query($conexion, $sql);
        $row = $r ? mysqli_fetch_assoc($r) : null;
        $meta_semanal = (int)($row['meta_asignada'] ?? 0);
    }

    if ($meta_semanal <= 0) return 0;

    $dias_periodo = tx_dias_habiles_rango_fechas(
        $conexion,
        date('Y-m-d', $inicio_ts),
        date('Y-m-d', $fin_ts)
    );

    if ($dias_periodo <= 0) return 0;

    // Meta semanal operativa estandar: 6 dias habiles por semana.
    return (int)round(((float)$meta_semanal / 6.0) * (float)$dias_periodo);
}

function tx_meta_propia_operativa_periodo_dashboard($conexion, $fecha_inicio, $fecha_fin, $id_posicion) {
    /*
     * Meta propia del tablero actual para Lider, Coach o Vendedor.
     *
     * Toma la meta semanal vigente capturada para el id_subordinado y la
     * prorratea al rango seleccionado:
     *
     *   meta_periodo = (meta_semanal_vigente / 6) * dias_habiles_del_periodo
     */
    $inicio_ts = strtotime($fecha_inicio);
    $fin_ts    = strtotime($fecha_fin);
    if (!$inicio_ts || !$fin_ts || empty($id_posicion)) return 0;

    if ($inicio_ts > $fin_ts) {
        $tmp = $inicio_ts;
        $inicio_ts = $fin_ts;
        $fin_ts = $tmp;
    }

    $anio_fin = (int)date('o', $fin_ts);
    $semana_fin = (int)date('W', $fin_ts);
    $id_posicion_esc = mysqli_real_escape_string($conexion, (string)$id_posicion);

    $sql = "
        SELECT meta_asignada
        FROM ejecucion_operativa_metas
        WHERE id_subordinado = '$id_posicion_esc'
          AND meta_asignada > 0
          AND (
                anio < $anio_fin
                OR (anio = $anio_fin AND semana <= $semana_fin)
          )
        ORDER BY anio DESC, semana DESC, updated_at DESC, id DESC
        LIMIT 1
    ";
    $r = mysqli_query($conexion, $sql);
    $row = $r ? mysqli_fetch_assoc($r) : null;
    $meta_semanal = (int)($row['meta_asignada'] ?? 0);

    if ($meta_semanal <= 0) return 0;

    $dias_periodo = tx_dias_habiles_rango_fechas(
        $conexion,
        date('Y-m-d', $inicio_ts),
        date('Y-m-d', $fin_ts)
    );

    if ($dias_periodo <= 0) return 0;

    // Meta semanal operativa estandar: 6 dias habiles por semana.
    return (int)round(((float)$meta_semanal / 6.0) * (float)$dias_periodo);
}

function tx_nivel_operativo_meta($nivel_dashboard) {
    if ($nivel_dashboard === 'director_distrital') return 'DIRECTOR_DISTRITAL';
    if ($nivel_dashboard === 'lider') return 'LIDER_VENTAS';
    if ($nivel_dashboard === 'coach') return 'COACH_VENTAS';
    return '';
}

function tx_nivel_operativo_subordinado($nivel_dashboard) {
    if ($nivel_dashboard === 'lider') return 'LIDER_VENTAS';
    if ($nivel_dashboard === 'coach') return 'COACH_VENTAS';
    if ($nivel_dashboard === 'vendedor') return 'VENDEDOR';
    return '';
}


$cumplimiento_inferior_titulo = 'Cumplimiento del nivel inferior vs meta';
$cumplimiento_inferior_subtitulo = '';
$cumplimiento_inferior_labels = [];
$cumplimiento_inferior_real = [];
$cumplimiento_inferior_meta = [];
$cumplimiento_inferior_pct = [];
$cumplimiento_inferior_fuente = [];
$cumplimiento_inferior_visual_pct = [];
$cumplimiento_inferior_res_pct = [];
$cumplimiento_inferior_neg_pct = [];
$cumplimiento_inferior_mix_total = [];
$cumplimiento_inferior_yoy_context = [];
$cumplimiento_inferior_items = [];

$nivel_actual_dashboard = $scope_activo ? $scope_nivel : ($rol === 'admin' ? 'admin' : nivel_dashboard_hc($posicion_usuario ?? '', ''));
$root_dashboard_id = $scope_activo ? ($scope_registro['id_posicion'] ?? '') : $id_posicion;
$root_dashboard_distrito = $scope_activo ? ($distrito_scope ?? $distrito_usuario) : $distrito_usuario;


// Determinar vendedor ANTES de evaluar las ramas; el TalIA previo lo evaluaba sin inicializar.
$tx_stg_es_vendedor = ($rol === 'vendedor' || ($scope_activo && $scope_nivel === 'vendedor'));
// Solo vendedor y administracion regional sin scope mantienen el bloque legado de esta tarjeta.
if ($tx_stg_es_vendedor || (!$scope_activo && in_array($rol, ['admin','director_regional'], true))) {
if (in_array($rol, ['admin','director_regional'], true) && !$scope_activo) {
    $cumplimiento_inferior_subtitulo = 'Distritos · Real vs Meta';
    $distritos_raw = [];
    $res_dist = mysqli_query($conexion, "
        SELECT DISTINCT distrito FROM metas_instalacion
        WHERE " . tx_dashboard_meta_fecha_where() . "
        UNION
        SELECT DISTINCT distrito FROM instalaciones
        WHERE $tx_dashboard_where_inst AND origen_prospecto <> '-'
    ");
    while ($res_dist && $drow = mysqli_fetch_assoc($res_dist)) {
        $d = trim((string)($drow['distrito'] ?? ''));
        if ($d === '') continue;
        $norm = ($d === 'COATZA MINA' || $d === 'COATZA / MINA') ? 'COATZA / MINA' : $d;
        $distritos_raw[$norm] = $norm;
    }

    $tmp = [];
    foreach ($distritos_raw as $dist) {
        $real = tx_real_inst_distrito($conexion, $dist, $mes_actual, $anio_query, $cond_dia_fecha);
        $meta = tx_meta_acum_distrito($conexion, $dist, $mes_actual, $anio_query, $dias_transcurridos);
        if ($real <= 0 && $meta <= 0) continue;
        $pct = $meta > 0 ? round(($real / $meta) * 100, 1) : 0;
        $mix_res_neg = tx_mix_res_neg_distrito_dashboard($conexion, $dist, $mes_actual, $anio_query, $cond_dia_fecha);
        $tmp[] = [
            'label'=>$dist,
            'yoy_distrito'=>$dist,
            'real'=>$real,
            'meta'=>$meta,
            'pct'=>$pct,
            'res_pct'=>$mix_res_neg['res_pct'],
            'neg_pct'=>$mix_res_neg['neg_pct'],
            'mix_total'=>$mix_res_neg['total']
        ];
    }
} else {
    $target_nivel_inferior = '';
    if ($nivel_actual_dashboard === 'director_distrital') $target_nivel_inferior = 'lider';
    elseif ($nivel_actual_dashboard === 'lider') $target_nivel_inferior = 'coach';
    elseif ($nivel_actual_dashboard === 'coach') $target_nivel_inferior = 'vendedor';

    $tmp = [];
    if ($target_nivel_inferior !== '' && $root_dashboard_id !== '') {
        $cumplimiento_inferior_subtitulo = label_nivel_dashboard($target_nivel_inferior) . ' · Real vs Meta';
        $children = tx_direct_children($conexion, $root_dashboard_id, $semana_actual, $anio_actual, $target_nivel_inferior);
        $meta_base = tx_meta_acum_distrito($conexion, $root_dashboard_distrito, $mes_actual, $anio_query, $dias_transcurridos);

        $children_calc = [];
        $hc_total_children = 0;
        foreach ($children as $child) {
            $child_ids = getTodosSubordinados($conexion, $child['id_posicion'], 6, $semana_actual, $anio_actual);
            $child_ids[] = $child['id_posicion'];
            $child_ids = array_unique(array_values($child_ids));
            $child_folios = tx_hic_folios_por_posiciones_dashboard($conexion, $child_ids);
            // Parche HIC-Fallback v1.0 en cumplimiento inferior:
            // reales por folios actuales + históricos; HC/meta permanecen con plantilla vigente.
            if (!empty($child_folios)) {
                $child_folios = tx_hic_aliases_folios_dashboard($conexion, $child_folios);
            }
            $child_hc = tx_hc_activo_posiciones($conexion, $child_ids, $semana_actual, $anio_actual, $puestos_comerciales);
            if ($target_nivel_inferior === 'vendedor' && $child_hc === 0) $child_hc = 1;
            $hc_total_children += $child_hc;
            $children_calc[] = [
                'id_posicion' => $child['id_posicion'] ?? '',
                'label' => $child['nombre_colaborador'] ?? '',
                'folios' => $child_folios,
                'hc' => $child_hc,
                'nivel_dashboard' => $target_nivel_inferior
            ];
        }

        foreach ($children_calc as $child) {
            $real = tx_real_inst_folios($conexion, $child['folios'], $mes_actual, $anio_query, $cond_dia_fecha);

            // Meta oficial de Ejecución Operativa:
            // Si existe meta_asignada > 0 en ejecucion_operativa_metas, se calcula con la meta semanal vigente
            // prorrateada contra los dias habiles del rango seleccionado.
            // Si no existe o es 0, se conserva el cálculo automático por proporción de HC.
            $nivel_superior_meta = tx_nivel_operativo_meta($nivel_actual_dashboard);
            $nivel_subordinado_meta = tx_nivel_operativo_subordinado($target_nivel_inferior);
            $meta_oficial = 0;
            if ($nivel_superior_meta !== '' && $nivel_subordinado_meta !== '' && !empty($child['id_posicion'])) {
                $meta_oficial = tx_meta_operativa_asignada_periodo(
                    $conexion,
                    $fecha_inicio_dashboard,
                    $fecha_fin_dashboard,
                    $root_dashboard_id,
                    $child['id_posicion'],
                    $nivel_superior_meta,
                    $nivel_subordinado_meta
                );
            }

            if ($meta_oficial > 0) {
                $meta = $meta_oficial;
                $meta_fuente = 'operativa';
            } elseif (in_array($nivel_actual_dashboard, ['lider','coach'], true)) {
                // Para Líder -> Coaches y Coach -> Vendedores:
                // si no hay meta capturada en ejecucion_operativa_metas, NO se calcula meta artificial.
                // Se muestra el desempeño como "sin meta" para no confundir con una meta oficial.
                $meta = 0;
                $meta_fuente = 'sin_meta';
            } else {
                // Fallback para otros niveles donde aún no exista meta operativa asignada.
                $meta = ($hc_total_children > 0) ? round($meta_base * ($child['hc'] / $hc_total_children)) : 0;
                $meta_fuente = 'hc';
            }

            if ($real <= 0 && $meta <= 0) continue;
            $pct = $meta > 0 ? round(($real / $meta) * 100, 1) : 0;
            $mix_res_neg = tx_mix_res_neg_folios_dashboard($conexion, $child['folios'], $mes_actual, $anio_query, $cond_dia_fecha);
            $tmp[] = [
                'label'=>$child['label'],
                'yoy_folios'=>$child['folios'],
                'real'=>$real,
                'meta'=>$meta,
                'pct'=>$pct,
                'meta_fuente'=>$meta_fuente,
                'res_pct'=>$mix_res_neg['res_pct'],
                'neg_pct'=>$mix_res_neg['neg_pct'],
                'mix_total'=>$mix_res_neg['total']
            ];
        }
    }
}

}

// ============================================================================
// TalIA INDEX productivo - despliegue 2026-10-12.
// La atribucion HC y clasificacion comercial conservan sus contratos.
// NO cambia selectores, KPIs superiores, canal de ventas ni perfil vendedor.
// Motor HC v0.6.2: solo Cambaceo/PDV con jerarquia certificada.
// Motor Comercial v0.2.0: resumen comercial de LAS MISMAS cuentas HC.
// Vista gerencial: ARPU/Mix universales por registros; Lider/Coach mantienen HC.
// ============================================================================
// Vista diaria SOLO para un rango mensual personalizado elegido por calendario.
// No modifica los KPI del corte ni la vista VENDEDOR.
$tx_evo_daily_custom = !$tx_stg_es_vendedor && $periodo === 'mensual'
    && $rango_mode === 'custom' && $fecha_inicio_dashboard >= '2026-01-01';
$tx_stg_aplicable = !$tx_stg_es_vendedor && (int)$anio_query >= 2026;
$tx_stg_ok = false;
$tx_stg_error = null;
$tx_stg_arpu_labels = [];
$tx_stg_arpu_data = [];
$tx_stg_mix_2p = 0;
$tx_stg_mix_3p = 0;
$tx_stg_mix_sin_clasificar = 0;
$tx_stg_universo_mes = 0;
$tx_stg_resumen_mes = [];
$tx_stg_eventos_mes = [];
$tx_stg_ambito = 'SIN_ACCESO';
$tx_stg_distrito = null;
$tx_stg_posicion = '';
$tx_stg_catalogo_lideres = [];
$tx_stg_hc_foto = [];
$tx_stg_hic_canonicos = [];

// Alcance comercial gerencial: todas las instalaciones de TODOS los canales.
// Jamás se obtiene de parámetros GET. Una vista drill-down prevalece sobre rol.
$tx_stg_scope_gerencial = null;
if ($tx_stg_aplicable && !$scope_activo && in_array($rol, ['admin','director_regional'], true)) {
    $tx_stg_scope_gerencial = ['tipo'=>'REGION'];
} elseif ($tx_stg_aplicable && (($scope_activo && $scope_nivel === 'director_distrital') || (!$scope_activo && $rol === 'director_distrital'))) {
    $tx_stg_scope_gerencial = [
        'tipo'=>'DISTRITO',
        'distrito'=>(string)($scope_activo ? ($distrito_scope ?? '') : $distrito_usuario),
    ];
}
$tx_stg_gerencial = ($tx_stg_scope_gerencial !== null);
$tx_stg_ambito_comercial_label = $tx_stg_gerencial
    ? (($tx_stg_scope_gerencial['tipo'] === 'REGION') ? 'Todos los canales · Región SUR' : 'Todos los canales · Distrito')
    : 'HC certificado Cambaceo/PDV';
$tx_stg_hc_ok = false;
$tx_stg_auditoria_arpu = ['validos'=>0,'catalogo_actual'=>0];

if ($tx_stg_aplicable && !($tx_stg_gerencial && !$scope_activo && in_array($rol, ['admin','director_regional'], true))) {
    try {
        if (!($conexion instanceof mysqli)) {
            throw new RuntimeException('No hay conexion mysqli activa para motores TalIA');
        }
        require_once __DIR__ . '/includes/motor_hc.php';
        require_once __DIR__ . '/includes/motor_comercial.php';
        if (!class_exists('RankingAtribucionServiceV06') || !class_exists('MotorComercial')) {
            throw new RuntimeException('Motores no disponibles');
        }
        $tx_stg_motor_hc = new RankingAtribucionServiceV06($conexion);
        $tx_stg_motor_com = new MotorComercial($conexion);
        // El rol de sesion manda. Administradores y direccion regional NO requieren HC propio.
        if ($scope_activo) {
            $tx_stg_nivel = $scope_nivel;
            $tx_stg_distrito = RankingAtribucionServiceV06::normalizarDistrito((string)($distrito_scope ?? ''));
            $tx_stg_posicion = trim((string)($scope_registro['id_posicion'] ?? ''));
        } else {
            $tx_stg_nivel = $rol;
            $tx_stg_distrito = RankingAtribucionServiceV06::normalizarDistrito((string)$distrito_usuario);
            $tx_stg_posicion = trim((string)$id_posicion);
        }
        if (!$scope_activo && in_array($rol, ['admin','director_regional'], true)) {
            $tx_stg_ambito = 'REGION';
        } elseif ($tx_stg_nivel === 'director_distrital' && $tx_stg_distrito !== null) {
            $tx_stg_ambito = 'DISTRITO';
        } elseif ($tx_stg_nivel === 'lider' && $tx_stg_distrito !== null && $tx_stg_posicion !== '') {
            $tx_stg_ambito = 'LIDER';
        } elseif ($tx_stg_nivel === 'coach' && $tx_stg_distrito !== null && $tx_stg_posicion !== '') {
            $tx_stg_ambito = 'COACH';
        }
        // Fail-closed: no convertir un perfil desconocido o sin HC en vista regional.
        if ($tx_stg_ambito === 'SIN_ACCESO') {
            throw new RuntimeException('El perfil no tiene linea HC certificable para esta vista');
        }

        // UNA sola certificacion HC para toda la tendencia Ene-2026..periodo elegido.
        // Cada mes se recorta al rango seleccionado (MTD, custom o completo).
        $tx_stg_inicio_tendencia = $tx_evo_daily_custom ? $fecha_inicio_dashboard : (($periodo === 'semanal') ? min('2025-12-29', $fecha_inicio_dashboard) : min('2026-01-01', $fecha_inicio_dashboard));
        $tx_stg_hasta_tendencia = $fecha_fin_dashboard;
        if ($tx_stg_hasta_tendencia < $tx_stg_inicio_tendencia) {
            throw new RuntimeException('Periodo anterior a enero de 2026');
        }
        $tx_stg_respuesta_hc = $tx_stg_motor_hc->obtenerInstalacionesJerarquia(
            $tx_stg_inicio_tendencia, $tx_stg_hasta_tendencia
        );
        if (empty($tx_stg_respuesta_hc['conciliacion_comercial']['verificada'])) {
            throw new RuntimeException('La conciliacion del Motor HC no es valida');
        }
        $tx_stg_por_mes = [];
        foreach (($tx_stg_respuesta_hc['cuentas'] ?? []) as $tx_stg_evento) {
            $tx_stg_lid = (string)($tx_stg_evento['lider_id'] ?? '');
            $tx_stg_partes = explode('|', $tx_stg_lid, 2);
            $tx_stg_distrito_evento = $tx_stg_partes[0] ?? '';
            $tx_stg_lider_pos = $tx_stg_partes[1] ?? '';
            $tx_stg_permitido = false;
            if ($tx_stg_ambito === 'REGION') $tx_stg_permitido = true;
            elseif ($tx_stg_ambito === 'DISTRITO') $tx_stg_permitido = ($tx_stg_distrito_evento === $tx_stg_distrito);
            elseif ($tx_stg_ambito === 'LIDER') $tx_stg_permitido = ($tx_stg_distrito_evento === $tx_stg_distrito && $tx_stg_lider_pos === $tx_stg_posicion);
            elseif ($tx_stg_ambito === 'COACH') $tx_stg_permitido = ($tx_stg_distrito_evento === $tx_stg_distrito && (string)($tx_stg_evento['coach_id'] ?? '') === $tx_stg_posicion);
            // Segundo control: un drill-down no amplía la línea del usuario autenticado.
            // Admin/Regional no necesitan HC propio; distrital/lider/coach sí.
            if ($scope_activo && $tx_stg_permitido && !in_array($rol, ['admin','director_regional'], true)) {
                $tx_stg_distrito_dueno = RankingAtribucionServiceV06::normalizarDistrito((string)$distrito_usuario);
                if ($rol === 'director_distrital') {
                    $tx_stg_permitido = ($tx_stg_distrito_evento === $tx_stg_distrito_dueno);
                } elseif ($rol === 'lider') {
                    $tx_stg_permitido = ($tx_stg_lid === ($tx_stg_distrito_dueno . '|' . trim((string)$id_posicion)));
                } elseif ($rol === 'coach') {
                    $tx_stg_permitido = ($tx_stg_distrito_evento === $tx_stg_distrito_dueno && (string)($tx_stg_evento['coach_id'] ?? '') === trim((string)$id_posicion));
                } else {
                    $tx_stg_permitido = false;
                }
            }
            if (!$tx_stg_permitido) continue;
            $tx_stg_fecha = substr((string)($tx_stg_evento['fecha'] ?? ''), 0, 10);
            if ($tx_stg_fecha < $tx_stg_inicio_tendencia || $tx_stg_fecha > $tx_stg_hasta_tendencia) continue;
            $tx_stg_ym = substr($tx_stg_fecha, 0, 7);
            $tx_stg_por_mes[$tx_stg_ym][] = $tx_stg_evento;
        }

        $tx_stg_inicio_mes = new DateTimeImmutable('2026-01-01');
        $tx_stg_fin_mes = new DateTimeImmutable(sprintf('%04d-%02d-01', $anio_query, $mes_actual));
        for ($tx_stg_mes_obj = $tx_stg_inicio_mes; $tx_stg_mes_obj <= $tx_stg_fin_mes; $tx_stg_mes_obj = $tx_stg_mes_obj->modify('first day of next month')) {
            $tx_stg_ym = $tx_stg_mes_obj->format('Y-m');
            $tx_stg_ultimo_dia = (int)$tx_stg_mes_obj->format('t');
            if ($rango_mode === 'completo' || $periodo === 'semanal' || $tx_dashboard_cruza_mes) {
                $tx_stg_dia_ini = 1;
                $tx_stg_dia_fin = $tx_stg_ultimo_dia;
            } else {
                $tx_stg_dia_ini = min((int)$dia_inicio_dashboard, $tx_stg_ultimo_dia);
                $tx_stg_dia_fin = min((int)$dia_fin_dashboard, $tx_stg_ultimo_dia);
            }
            $tx_stg_desde = sprintf('%s-%02d', $tx_stg_ym, $tx_stg_dia_ini);
            $tx_stg_hasta = sprintf('%s-%02d', $tx_stg_ym, $tx_stg_dia_fin);
            if ($tx_evo_inicio_rango_cruzado !== null && $tx_stg_ym === substr($tx_evo_inicio_rango_cruzado,0,7)) {
                $tx_stg_desde = max($tx_stg_desde,$tx_evo_inicio_rango_cruzado);
            }
            // Nunca consultar dias posteriores al corte elegido del mes actual.
            if ($tx_stg_ym === substr($fecha_fin_dashboard, 0, 7) && $tx_stg_hasta > $fecha_fin_dashboard) {
                $tx_stg_hasta = $fecha_fin_dashboard;
            }
            $tx_stg_eventos = array_values(array_filter($tx_stg_por_mes[$tx_stg_ym] ?? [], static function(array $e) use ($tx_stg_desde, $tx_stg_hasta): bool {
                $f = substr((string)($e['fecha'] ?? ''), 0, 10);
                return $f >= $tx_stg_desde && $f <= $tx_stg_hasta;
            }));
            $tx_stg_detalles = $tx_stg_motor_com->resumirVendedores($tx_stg_eventos, $tx_stg_desde, $tx_stg_hasta);
            $tx_stg_total = $tx_stg_neto = $tx_stg_precios = 0;
            $tx_stg_p2 = $tx_stg_p3 = $tx_stg_indef = 0;
            foreach ($tx_stg_detalles as $tx_stg_resumen) {
                $tx_stg_total += (int)$tx_stg_resumen['total'];
                $tx_stg_p2 += (int)$tx_stg_resumen['doble_play'];
                $tx_stg_p3 += (int)$tx_stg_resumen['triple_play'];
                $tx_stg_indef += (int)$tx_stg_resumen['play_sin_clasificar'];
                $tx_stg_neto += (float)$tx_stg_resumen['arpu_ingreso_neto'];
                $tx_stg_precios += (int)$tx_stg_resumen['arpu_cuentas'];
            }
            if ($tx_stg_total !== count($tx_stg_eventos) || $tx_stg_total !== ($tx_stg_p2 + $tx_stg_p3 + $tx_stg_indef)) {
                throw new LogicException('Index: conciliacion comercial distinta al universo Motor HC');
            }
            $tx_stg_arpu_labels[] = $tx_stg_mes_obj->format('M Y');
            $tx_stg_arpu_data[] = $tx_stg_precios > 0 ? round($tx_stg_neto / $tx_stg_precios, 2) : null;
            if ($tx_stg_ym === sprintf('%04d-%02d', $anio_query, $mes_actual)) {
                $tx_stg_mix_2p = $tx_stg_p2;
                $tx_stg_mix_3p = $tx_stg_p3;
                $tx_stg_mix_sin_clasificar = $tx_stg_indef;
                $tx_stg_universo_mes = $tx_stg_total;
                $tx_stg_resumen_mes = $tx_stg_detalles;
                $tx_stg_eventos_mes = $tx_stg_eventos;
            }
        }
        if (($periodo === 'semanal' || $tx_dashboard_cruza_mes) && !$tx_stg_gerencial) {
            // Resumen operativo por fechas REALES, incluso si cruza dos meses.
            // Evita mostrar Mix o cumplimiento de la foto mensual cuando se eligió una semana.
            $eventosSeleccionados=[];
            foreach ($tx_stg_por_mes as $listaMensual) foreach ($listaMensual as $e) {
                $f=substr((string)($e['fecha']??''),0,10);
                if ($f < $fecha_inicio_dashboard || $f > $fecha_fin_dashboard) continue;
                if ($tx_dashboard_dias_iso && !in_array((int)date('N',strtotime($f)),$tx_dashboard_dias_iso,true)) continue;
                $eventosSeleccionados[]=$e;
            }
            $detallesSeleccionados = $tx_stg_motor_com->resumirVendedores(
                $eventosSeleccionados,$fecha_inicio_dashboard,$fecha_fin_dashboard);
            $sum2=$sum3=$sumIndef=$sumTotal=0;
            foreach($detallesSeleccionados as $r) {
                $sum2+=(int)($r['doble_play']??0);
                $sum3+=(int)($r['triple_play']??0);
                $sumIndef+=(int)($r['play_sin_clasificar']??0);
                $sumTotal+=(int)($r['total']??0);
            }
            if ($sumTotal !== count($eventosSeleccionados) || $sumTotal !== $sum2+$sum3+$sumIndef) {
                throw new LogicException('Motor Comercial HC: rango semanal no concilia');
            }
            $tx_stg_eventos_mes=$eventosSeleccionados;
            $tx_stg_resumen_mes=$detallesSeleccionados;
            $tx_stg_universo_mes=$sumTotal;
            $tx_stg_mix_2p=$sum2;
            $tx_stg_mix_3p=$sum3;
            $tx_stg_mix_sin_clasificar=$sumIndef;
        }
        $tx_stg_ok = true;

        // Solo para la tarjeta de nivel inferior, usa el catalogo/foto del MOTOR HC.
        // El ADMIN/REGIONAL sin scope conserva el comparativo regional de TODOS los canales.
        if (!(!$scope_activo && in_array($rol, ['admin','director_regional'], true))) {
            $tx_stg_cumplimiento_nivel = $scope_activo ? $scope_nivel : $rol;
            $tx_stg_catalogo_lideres = $tx_stg_motor_hc->catalogoLideres($fecha_inicio_dashboard, $fecha_fin_dashboard);
            $tx_stg_hc_fotografias = $tx_stg_motor_hc->cargarHc($fecha_inicio_dashboard, $fecha_fin_dashboard);
            $tx_stg_fotos = array_keys($tx_stg_hc_fotografias['datos'] ?? []);
            usort($tx_stg_fotos, static fn($a, $b) => strcmp($b, $a));
            $tx_stg_hc_foto = $tx_stg_hc_fotografias['datos'][$tx_stg_fotos[0] ?? ''] ?? [];
            if ($tx_stg_cumplimiento_nivel === 'coach') {
                $tx_stg_hic = RankingAtribucionServiceV06::resolverEquivalenciasHic($tx_stg_motor_hc->cargarHic());
                $tx_stg_hic_canonicos = $tx_stg_hic['canonicos'] ?? [];
            }
        }
    } catch (Throwable $tx_stg_ex) {
        $tx_stg_error = $tx_stg_ex->getMessage();
        $tx_stg_ok = false;
        error_log('TalIA index: ' . $tx_stg_error);
    }
}

// Preservar resultado de MOTOR HC para la tarjeta jerárquica.
// En perfiles gerenciales, ARPU y Mix se calculan con un universo independiente.
$tx_stg_hc_ok = $tx_stg_ok;
if ($tx_stg_aplicable && $tx_stg_gerencial && $periodo !== 'semanal' && !$tx_evo_daily_custom) {
    try {
        require_once __DIR__ . '/includes/motor_comercial.php';
        $tx_stg_motor_gerencial = (isset($tx_stg_motor_com) && $tx_stg_motor_com instanceof MotorComercial)
            ? $tx_stg_motor_com : new MotorComercial($conexion);
        $tx_stg_indicador_modo = ($tx_dashboard_cruza_mes ? 'completo' : $rango_mode);
        $tx_stg_indicador_dia_ini = ($tx_stg_indicador_modo === 'completo') ? 1 : (int)$dia_inicio_dashboard;
        $tx_stg_indicador_dia_fin = ($tx_stg_indicador_modo === 'completo') ? 31 : (int)$dia_fin_dashboard;
        $tx_stg_res_gerencial = $tx_stg_motor_gerencial->indicadoresInstalacionesPorCatalogo(
            '2026-01-01', $fecha_fin_dashboard, $tx_stg_indicador_modo,
            $tx_stg_indicador_dia_ini, $tx_stg_indicador_dia_fin,
            $tx_stg_scope_gerencial, $tx_evo_inicio_rango_cruzado
        );
        $tx_stg_arpu_labels = [];
        $tx_stg_arpu_data = [];
        $tx_stg_mix_2p = $tx_stg_mix_3p = $tx_stg_mix_sin_clasificar = $tx_stg_universo_mes = 0;
        $tx_stg_ym_vigente = sprintf('%04d-%02d',$anio_query,$mes_actual);
        foreach ($tx_stg_res_gerencial['meses'] as $tx_stg_ym) {
            $tx_stg_r = $tx_stg_res_gerencial['datos'][$tx_stg_ym];
            $tx_stg_arpu_labels[] = (new DateTimeImmutable($tx_stg_ym.'-01'))->format('M Y');
            $tx_stg_arpu_data[] = $tx_stg_r['arpu'];
            if ($tx_stg_ym === $tx_stg_ym_vigente) {
                $tx_stg_mix_2p = (int)$tx_stg_r['doble_play'];
                $tx_stg_mix_3p = (int)$tx_stg_r['triple_play'];
                $tx_stg_mix_sin_clasificar = (int)$tx_stg_r['play_sin_clasificar'];
                $tx_stg_universo_mes = (int)$tx_stg_r['total'];
                $tx_stg_auditoria_arpu = [
                    'validos'=>(int)$tx_stg_r['arpu_cuentas'],
                    'catalogo_actual'=>(int)$tx_stg_r['arpu_fuente_catalogo'],
                ];
            }
        }
        if ($tx_stg_universo_mes !== ($tx_stg_mix_2p + $tx_stg_mix_3p + $tx_stg_mix_sin_clasificar)) {
            throw new LogicException('TalIA: Mix gerencial no concilia con total instalaciones');
        }
        if ($periodo === 'semanal' || $tx_dashboard_cruza_mes) {
            // El Mix es de las fechas reales elegidas, no solo del último mes.
            // La tendencia histórica mensual conserva sus propias series parciales.
            $gruposFechas = [];
            if ($periodo === 'semanal') {
                $fechas = $tx_fechas_seleccionadas;
                $iniBloque = $finBloque = null;
                foreach ($fechas as $f) {
                    if ($iniBloque === null) { $iniBloque=$finBloque=$f; continue; }
                    $diaSiguiente = (new DateTimeImmutable($finBloque))->modify('+1 day')->format('Y-m-d');
                    if ($f === $diaSiguiente) { $finBloque=$f; continue; }
                    $gruposFechas[]=[$iniBloque,$finBloque];$iniBloque=$finBloque=$f;
                }
                if ($iniBloque !== null) $gruposFechas[]=[$iniBloque,$finBloque];
            } else $gruposFechas=[[$fecha_inicio_dashboard,$fecha_fin_dashboard]];
            $suma=['total'=>0,'doble_play'=>0,'triple_play'=>0,'play_sin_clasificar'=>0,'arpu_cuentas'=>0,'arpu_fuente_catalogo'=>0];
            foreach ($gruposFechas as [$inicioGrupo,$finGrupo]) {
                $rangoRes=$tx_stg_motor_gerencial->indicadoresInstalacionesPorCatalogo(
                    $inicioGrupo,$finGrupo,'completo',1,31,$tx_stg_scope_gerencial);
                foreach ($rangoRes['datos'] as $resMes) {
                    foreach (array_keys($suma) as $k) $suma[$k]+=(int)($resMes[$k]??0);
                }
            }
            $tx_stg_universo_mes=$suma['total'];
            $tx_stg_mix_2p=$suma['doble_play'];
            $tx_stg_mix_3p=$suma['triple_play'];
            $tx_stg_mix_sin_clasificar=$suma['play_sin_clasificar'];
            $tx_stg_auditoria_arpu = [
                'validos'=>$suma['arpu_cuentas'],
                'catalogo_actual'=>$suma['arpu_fuente_catalogo'],
            ];
            if ($tx_stg_universo_mes !== ($tx_stg_mix_2p+$tx_stg_mix_3p+$tx_stg_mix_sin_clasificar)) {
                throw new LogicException('Mix seleccionado Motor Comercial no concilia');
            }
        }
        $tx_stg_ok = true;
        $tx_stg_error = null;
    } catch (Throwable $tx_stg_gerencial_ex) {
        $tx_stg_ok = false;
        $tx_stg_error = $tx_stg_gerencial_ex->getMessage();
        error_log('TalIA INDEX ARPU/MIX: '.$tx_stg_error);
    }
}

// Reconstruir SOLO la tarjeta jerarquica de DIRECTOR/LIDER/COACH con universo HC.
// Metrica real = cuentas certificadas Cambaceo/PDV del motor, sin atribucion textual.
if ($tx_stg_aplicable && $tx_stg_hc_ok && !(!$scope_activo && in_array($rol, ['admin','director_regional'], true))) {
    $tmp = [];
    $tx_stg_nivel = $scope_activo ? $scope_nivel : $rol;
    $tx_stg_children = [];
    $tx_stg_names = [];
    foreach ($tx_stg_hc_foto as $tx_stg_hc_row) {
        $tx_stg_d = RankingAtribucionServiceV06::normalizarDistrito((string)($tx_stg_hc_row['distrito'] ?? ''));
        if ($tx_stg_d !== $tx_stg_distrito) continue;
        $tx_stg_p = (string)($tx_stg_hc_row['id_posicion'] ?? '');
        $tx_stg_f = (string)($tx_stg_hc_row['numero_talento_gs'] ?? '');
        if ($tx_stg_p !== '') $tx_stg_names['pos:'.$tx_stg_p] = (string)($tx_stg_hc_row['nombre_colaborador'] ?? '');
        if ($tx_stg_f !== '') {
            $tx_stg_key = $tx_stg_hic_canonicos[$tx_stg_f] ?? $tx_stg_f;
            $tx_stg_names['tal:'.$tx_stg_key] = (string)($tx_stg_hc_row['nombre_colaborador'] ?? '');
        }
        // Plazas SIN eventos: incluir solo relaciones explicitas de la foto HC.
        // Las autorreferencias se incorporan exclusivamente si el Motor HC las certifica.
        $tx_stg_parent = (string)($tx_stg_hc_row['posicion_lr'] ?? '');
        $tx_stg_nom = trim((string)($tx_stg_hc_row['nombre_colaborador'] ?? ''));
        if ($tx_stg_nom === '' || strtoupper($tx_stg_nom) === 'VACANTE' || stripos($tx_stg_f, 'VACANTE') !== false) continue;
        if ($tx_stg_nivel === 'lider' && $tx_stg_parent === $tx_stg_posicion && $tx_stg_p !== $tx_stg_posicion && stripos((string)($tx_stg_hc_row['puesto_lr'] ?? ''), 'LIDER') !== false) {
            $tx_stg_children[$tx_stg_p] = ['id'=>$tx_stg_p, 'pos'=>$tx_stg_p, 'nombre'=>$tx_stg_nom, 'nivel'=>'coach', 'real'=>0];
        } elseif ($tx_stg_nivel === 'coach' && $tx_stg_parent === $tx_stg_posicion && $tx_stg_p !== $tx_stg_posicion && $tx_stg_f !== '') {
            $tx_stg_key = $tx_stg_hic_canonicos[$tx_stg_f] ?? $tx_stg_f;
            $tx_stg_children[$tx_stg_key] = ['id'=>$tx_stg_key, 'pos'=>$tx_stg_p, 'nombre'=>$tx_stg_nom, 'nivel'=>'vendedor', 'real'=>0];
        }
    }
    if ($tx_stg_nivel === 'director_distrital') {
        $cumplimiento_inferior_subtitulo = 'Lideres · HC certificado Cambaceo/PDV vs meta EO';
        foreach ($tx_stg_catalogo_lideres as $tx_stg_id => $tx_stg_lider) {
            if (($tx_stg_lider['distrito'] ?? null) !== $tx_stg_distrito) continue;
            $tx_stg_pos = (string)($tx_stg_lider['plaza'] ?? '');
            if ($tx_stg_pos === '') continue;
            $tx_stg_children[$tx_stg_id] = ['id'=>$tx_stg_id, 'pos'=>$tx_stg_pos, 'nombre'=>(string)($tx_stg_lider['nombre'] ?? $tx_stg_pos), 'nivel'=>'lider', 'real'=>0];
        }
    } elseif ($tx_stg_nivel === 'lider') {
        $cumplimiento_inferior_subtitulo = 'Coaches · HC certificado Cambaceo/PDV vs meta EO';
    } elseif ($tx_stg_nivel === 'coach') {
        $cumplimiento_inferior_subtitulo = 'Vendedores · HC certificado Cambaceo/PDV vs meta EO';
    }
    foreach ($tx_stg_eventos_mes as $tx_stg_e) {
        $tx_stg_child_id = ($tx_stg_nivel === 'director_distrital') ? (string)$tx_stg_e['lider_id'] : (($tx_stg_nivel === 'lider') ? (string)$tx_stg_e['coach_id'] : (string)$tx_stg_e['vendedor_id']);
        if (!isset($tx_stg_children[$tx_stg_child_id])) {
            $tx_stg_child_pos = ($tx_stg_nivel === 'director_distrital') ? (string)($tx_stg_e['lider_posicion'] ?? '') : (($tx_stg_nivel === 'lider') ? (string)($tx_stg_e['coach_id'] ?? '') : '');
            $tx_stg_display_name = ($tx_stg_nivel === 'director_distrital') ? (string)($tx_stg_catalogo_lideres[$tx_stg_child_id]['nombre'] ?? $tx_stg_child_id) : (($tx_stg_nivel === 'lider') ? (string)($tx_stg_names['pos:'.$tx_stg_child_id] ?? $tx_stg_child_id) : (string)($tx_stg_names['tal:'.$tx_stg_child_id] ?? $tx_stg_child_id));
            $tx_stg_children[$tx_stg_child_id] = ['id'=>$tx_stg_child_id, 'pos'=>$tx_stg_child_pos, 'nombre'=>$tx_stg_display_name, 'nivel'=>($tx_stg_nivel==='director_distrital'?'lider':($tx_stg_nivel==='lider'?'coach':'vendedor')), 'real'=>0];
        }
        $tx_stg_children[$tx_stg_child_id]['real']++;
    }
    foreach ($tx_stg_children as $tx_stg_child) {
        $tx_stg_child_id = (string)$tx_stg_child['id'];
        $tx_stg_meta = 0;
        $tx_stg_meta_fuente = 'sin_meta';
        $tx_stg_nivel_sup = tx_nivel_operativo_meta($tx_stg_nivel);
        $tx_stg_nivel_sub = tx_nivel_operativo_subordinado($tx_stg_child['nivel']);
        if ($tx_stg_nivel_sup !== '' && $tx_stg_nivel_sub !== '' && $tx_stg_child['pos'] !== '') {
            $tx_stg_meta = tx_meta_operativa_asignada_periodo($conexion, $fecha_inicio_dashboard, $fecha_fin_dashboard, $tx_stg_posicion, $tx_stg_child['pos'], $tx_stg_nivel_sup, $tx_stg_nivel_sub);
            if ($tx_stg_meta > 0) $tx_stg_meta_fuente = 'operativa';
        }
        $tx_stg_res = $tx_stg_neg = 0;
        foreach ($tx_stg_resumen_mes as $tx_stg_grupo_id => $tx_stg_stats) {
            $tx_stg_ids = explode('|', (string)$tx_stg_grupo_id);
            $tx_stg_match = ($tx_stg_nivel === 'director_distrital') ? (implode('|', array_slice($tx_stg_ids, 0, 2)) === $tx_stg_child_id) : (($tx_stg_nivel === 'lider') ? (($tx_stg_ids[2] ?? '') === $tx_stg_child_id) : (($tx_stg_ids[3] ?? '') === $tx_stg_child_id));
            if (!$tx_stg_match) continue;
            $tx_stg_res += (int)($tx_stg_stats['residencial'] ?? 0);
            $tx_stg_neg += (int)($tx_stg_stats['negocios'] ?? 0);
        }
        $tx_stg_real = (int)$tx_stg_child['real'];
        if ($tx_stg_real <= 0 && $tx_stg_meta <= 0) continue;
        $tmp[] = [
            'label'=>$tx_stg_child['nombre'], 'yoy_pos'=>$tx_stg_child['pos'], 'real'=>$tx_stg_real,
            'meta'=>$tx_stg_meta, 'pct'=>$tx_stg_meta > 0 ? round($tx_stg_real * 100 / $tx_stg_meta, 1) : 0,
            'meta_fuente'=>$tx_stg_meta_fuente,
            'res_pct'=>$tx_stg_real > 0 ? (int)round($tx_stg_res * 100 / $tx_stg_real) : null,
            'neg_pct'=>$tx_stg_real > 0 ? (int)round($tx_stg_neg * 100 / $tx_stg_real) : null,
            'mix_total'=>$tx_stg_real,
        ];
    }
}

usort($tmp, function($a, $b) {
    if ($a['pct'] == $b['pct']) return $b['real'] <=> $a['real'];
    return $b['pct'] <=> $a['pct'];
});
$tmp = array_slice($tmp, 0, 10);
// Las líneas jerárquicas usan los folios conocidos de la posición ACTUAL.
// No se afirma que representan la fotografía histórica de HC de 2025.
if ($tx_yoy_enabled) {
    foreach ($tmp as &$rTmpYoy) {
        if (empty($rTmpYoy['yoy_folios']) && !empty($rTmpYoy['yoy_pos'])) {
            $posicionesYoy = getTodosSubordinados($conexion, $rTmpYoy['yoy_pos'], 6, $semana_actual, $anio_actual);
            $posicionesYoy[] = $rTmpYoy['yoy_pos'];
            $rTmpYoy['yoy_folios'] = tx_hic_folios_por_posiciones_dashboard($conexion, array_unique($posicionesYoy));
        }
    }
    unset($rTmpYoy);
}

$max_real_sin_meta = 0;
foreach ($tmp as $r_tmp) {
    if (($r_tmp['meta_fuente'] ?? '') === 'sin_meta') {
        $max_real_sin_meta = max($max_real_sin_meta, (int)($r_tmp['real'] ?? 0));
    }
}

foreach ($tmp as $r) {
    $cumplimiento_inferior_labels[] = $r['label'];
    $cumplimiento_inferior_real[] = (int)$r['real'];
    $cumplimiento_inferior_meta[] = (int)$r['meta'];
    $cumplimiento_inferior_pct[] = (float)$r['pct'];
    $cumplimiento_inferior_fuente[] = $r['meta_fuente'] ?? '';
    $cumplimiento_inferior_res_pct[] = $r['res_pct'] ?? null;
    $cumplimiento_inferior_neg_pct[] = $r['neg_pct'] ?? null;
    $cumplimiento_inferior_mix_total[] = (int)($r['mix_total'] ?? 0);
    $cumplimiento_inferior_yoy_context[] = ['distrito'=>$r['yoy_distrito']??null, 'folios'=>$r['yoy_folios']??[], 'pos'=>$r['yoy_pos']??null];
    $cumplimiento_inferior_visual_pct[] = (($r['meta_fuente'] ?? '') === 'sin_meta' && $max_real_sin_meta > 0)
        ? round(((int)$r['real'] / $max_real_sin_meta) * 100, 1)
        : (float)$r['pct'];
}



// ── CUMPLIMIENTO POR CANAL DE VENTA ──────────────────────────────────────────
// Visible únicamente para Administrador, Director Regional y Director Distrital.
// Compara Venta instalada (instalaciones.origen_prospecto) vs meta por canal en metas_instalacion.
// Usa mapa consolidado para homologar nombres y separar Venta Técnico del Call Center.
$cumplimiento_canal_items = [];
$mostrar_cumplimiento_canal = false;
$scope_canal_sql = '';

if (in_array($rol_consulta, ['admin','director_regional'], true)) {
    $mostrar_cumplimiento_canal = true;
    $scope_canal_sql = '';
} elseif ($scope_filtrar_por_distrito) {
    $mostrar_cumplimiento_canal = true;
    $scope_canal_sql = $scope_distritos_sql;
} elseif (!$scope_activo && in_array($rol, ['director_regional','director_distrital'], true)) {
    $mostrar_cumplimiento_canal = true;
    if ($rol === 'director_distrital') {
        $scope_canal_sql = $distritos_sql;
    }
}

if ($mostrar_cumplimiento_canal) {
    // Catálogo fijo consolidado para evitar duplicados como:
    // Call Center / Call Center BTL / Call Center Web.
    $canales_cumplimiento = array_keys(tx_canales_cumplimiento_dashboard());

    foreach ($canales_cumplimiento as $canal) {
        $real_canal = tx_real_inst_canal_dashboard(
            $conexion,
            $canal,
            $mes_actual,
            $anio_query,
            $cond_dia_fecha,
            $scope_canal_sql
        );
        $meta_canal = tx_meta_canal_dashboard(
            $conexion,
            $canal,
            $mes_actual,
            $anio_query,
            $rango_mode,
            $dia_inicio_dashboard,
            $dia_fin_dashboard,
            $scope_canal_sql
        );

        if ($real_canal <= 0 && $meta_canal <= 0) continue;

        $pct_canal = $meta_canal > 0 ? round(($real_canal / $meta_canal) * 100, 1) : 0;
        $mix_res_neg_canal = tx_mix_res_neg_canal_dashboard($conexion, $canal, $mes_actual, $anio_query, $cond_dia_fecha, $scope_canal_sql);
        $cumplimiento_canal_items[] = [
            'nombre' => $canal,
            'real' => $real_canal,
            'meta' => $meta_canal,
            'pct' => $pct_canal,
            'visual_pct' => $pct_canal,
            'res_pct' => $mix_res_neg_canal['res_pct'],
            'neg_pct' => $mix_res_neg_canal['neg_pct'],
            'mix_total' => $mix_res_neg_canal['total']
        ];
    }

    usort($cumplimiento_canal_items, function($a, $b) {
        if ((float)$a['pct'] == (float)$b['pct']) {
            return ((int)$b['real']) <=> ((int)$a['real']);
        }
        return ((float)$b['pct']) <=> ((float)$a['pct']);
    });
    $cumplimiento_canal_items = array_slice($cumplimiento_canal_items, 0, 10);
}


// ── MIX INSTALACIONES ────────────────────────────────────────────────────────
if ($tx_stg_aplicable) {
    // No ejecutar de nuevo el cálculo legado por LIKE TV: Motor Comercial manda.
    $inst_2p = $tx_stg_ok ? $tx_stg_mix_2p : 0;
    $inst_3p = $tx_stg_ok ? $tx_stg_mix_3p : 0;
} else {
if (in_array($rol_consulta, ['admin','director_regional'], true)) {
    $r_mix_inst = mysqli_query($conexion, "SELECT SUM(plan LIKE '%TV%') as p3, SUM(plan NOT LIKE '%TV%') as p2 FROM instalaciones WHERE $tx_dashboard_where_inst AND origen_prospecto <> '-'");
} elseif ($scope_filtrar_por_distrito) {
    $r_mix_inst = mysqli_query($conexion, "SELECT SUM(plan LIKE '%TV%') as p3, SUM(plan NOT LIKE '%TV%') as p2 FROM instalaciones WHERE $tx_dashboard_where_inst AND origen_prospecto <> '-' AND distrito IN ($scope_distritos_sql)");
} elseif ($por_distrito) {
    $r_mix_inst = mysqli_query($conexion, "SELECT SUM(plan LIKE '%TV%') as p3, SUM(plan NOT LIKE '%TV%') as p2 FROM instalaciones WHERE $tx_dashboard_where_inst AND origen_prospecto <> '-' AND distrito IN ($distritos_sql)");
} else {
    if (empty($folio_ids)) {
        $r_mix_inst = mysqli_query($conexion, "SELECT 0 as p3, 0 as p2");
    } else {
        $ph = implode(',', array_fill(0, count($folio_ids), '?'));
        $stmt_mix = mysqli_prepare($conexion, "SELECT SUM(plan LIKE '%TV%') as p3, SUM(plan NOT LIKE '%TV%') as p2 FROM instalaciones WHERE $tx_dashboard_where_inst AND origen_prospecto <> '-' AND folio_empleado IN ($ph)");
        $tipos = str_repeat('s', count($folio_ids));
        $bind  = array_values($folio_ids);
        mysqli_stmt_bind_param($stmt_mix, $tipos, ...$bind);
        mysqli_stmt_execute($stmt_mix);
        $r_mix_inst = mysqli_stmt_get_result($stmt_mix);
    }
}
$mix_inst = $r_mix_inst ? mysqli_fetch_assoc($r_mix_inst) : ['p3'=>0,'p2'=>0];
$inst_3p = (int)($mix_inst['p3'] ?? 0);
$inst_2p = (int)($mix_inst['p2'] ?? 0);




}

// ── MIX VENTAS ───────────────────────────────────────────────────────────────
if (in_array($rol_consulta, ['admin','director_regional'], true)) {
    $r_mix_vent = mysqli_query($conexion, "SELECT SUM(nombre_plan LIKE '%TV%') as p3, SUM(nombre_plan NOT LIKE '%TV%') as p2 FROM ventas WHERE $tx_dashboard_where_ventas");
} elseif ($scope_filtrar_por_distrito) {
    $r_mix_vent = mysqli_query($conexion, "SELECT SUM(nombre_plan LIKE '%TV%') as p3, SUM(nombre_plan NOT LIKE '%TV%') as p2 FROM ventas WHERE $tx_dashboard_where_ventas AND distrito IN ($scope_distritos_sql)");
} elseif ($por_distrito) {
    $r_mix_vent = mysqli_query($conexion, "SELECT SUM(nombre_plan LIKE '%TV%') as p3, SUM(nombre_plan NOT LIKE '%TV%') as p2 FROM ventas WHERE $tx_dashboard_where_ventas AND distrito IN ($distritos_sql)");
} else {
    if (empty($folio_ids)) {
        $r_mix_vent = mysqli_query($conexion, "SELECT 0 as p3, 0 as p2");
    } else {
        $ph = implode(',', array_fill(0, count($folio_ids), '?'));
        $stmt_mix_v = mysqli_prepare($conexion, "SELECT SUM(nombre_plan LIKE '%TV%') as p3, SUM(nombre_plan NOT LIKE '%TV%') as p2 FROM ventas WHERE $tx_dashboard_where_ventas AND folio_empleado IN ($ph)");
        $tipos = str_repeat('s', count($folio_ids));
        $bind  = array_values($folio_ids);
        mysqli_stmt_bind_param($stmt_mix_v, $tipos, ...$bind);
        mysqli_stmt_execute($stmt_mix_v);
        $r_mix_vent = mysqli_stmt_get_result($stmt_mix_v);
    }
}
$mix_vent = $r_mix_vent ? mysqli_fetch_assoc($r_mix_vent) : ['p3'=>0,'p2'=>0];
$vent_3p = (int)($mix_vent['p3'] ?? 0);
$vent_2p = (int)($mix_vent['p2'] ?? 0);

// ── EVOLUCIÓN TalIA: desde enero 2026; cada selector tiene sus propias matrices/tablas. ──
// Canal conserva consultas históricas originales, solo amplía ventana de fechas.
$tx_evo_desde_enero = ((int)$anio_query >= 2026 && !$tx_stg_es_vendedor);
$meses_labels = [];
$tx_evo_week_keys = [];
$tx_evo_week_ranges = [];
$tx_evo_daily_dates = [];
if ($tx_evo_daily_custom) {
    $cursorDia = new DateTimeImmutable($fecha_inicio_dashboard);
    $finDia = new DateTimeImmutable($fecha_fin_dashboard);
    for ($d=$cursorDia; $d<=$finDia; $d=$d->modify('+1 day')) {
        $tx_evo_daily_dates[] = $d->format('Y-m-d');
        $meses_labels[] = $d->format('d/m');
    }
    $fecha_inicio_evolucion = $fecha_inicio_dashboard;
} elseif ($periodo === 'semanal' && (int)$tx_nav_anio_semana >= 2026) {
    // ISO 2026-S01: LUN 29/12/2025 a DOM 04/01/2026. No iniciar el 01-ene.
    $tx_evo_primer_lunes = (new DateTimeImmutable('2026-01-04'))->setISODate(2026,1,1);
    $tx_evo_ultimo_lunes = $tx_semana_lunes;
    for ($lunes = $tx_evo_primer_lunes; $lunes <= $tx_evo_ultimo_lunes; $lunes = $lunes->modify('+7 days')) {
        $domingo = $lunes->modify('+6 days');
        // En el último período se rotula la fecha del corte, no un domingo futuro.
        $finRotulo = ($lunes == $tx_evo_ultimo_lunes && $domingo->format('Y-m-d') > $fecha_fin_dashboard)
            ? new DateTimeImmutable($fecha_fin_dashboard) : $domingo;
        $tx_evo_week_keys[] = $lunes->format('oW');
        $esSemanaCambioAnio = $lunes->format('Y') !== $finRotulo->format('Y');
        $meses_labels[] = 'S'.$lunes->format('W').' · '.($esSemanaCambioAnio
            ? $lunes->format('d/m/y').'–'.$finRotulo->format('d/m/y')
            : $lunes->format('d/m').'–'.$finRotulo->format('d/m'));
        $tx_evo_week_ranges[] = [$lunes->format('Y-m-d'),$finRotulo->format('Y-m-d')];
    }
    $fecha_inicio_evolucion = '2025-12-29';
} elseif ($tx_evo_desde_enero) {
    $tx_evo_cursor = new DateTimeImmutable('2026-01-01');
    $tx_evo_hasta = new DateTimeImmutable(sprintf('%04d-%02d-01',$anio_query,$mes_actual));
    while ($tx_evo_cursor <= $tx_evo_hasta) {
        $meses_labels[] = $tx_evo_cursor->format('M Y');
        $tx_evo_cursor = $tx_evo_cursor->modify('+1 month');
    }
    $fecha_inicio_evolucion = '2026-01-01';
} else {
    $fecha_inicio_evolucion = date('Y-m-01',mktime(0,0,0,$mes_actual-5,1,$anio_query));
    for ($i=5;$i>=0;$i--) $meses_labels[]=date('M Y',mktime(0,0,0,$mes_actual-$i,1,$anio_query));
}
$tx_evo_nmeses = count($meses_labels);
$datos_inst_stacked=[];
$datos_vent_stacked=[];
$datos_inst_oferta_stacked=['Residencial'=>array_fill(0,$tx_evo_nmeses,0),'Negocios'=>array_fill(0,$tx_evo_nmeses,0)];
$datos_vent_oferta_stacked=['Residencial'=>array_fill(0,$tx_evo_nmeses,0),'Negocios'=>array_fill(0,$tx_evo_nmeses,0)];
$datos_inst_play_stacked=[];
$datos_vent_play_stacked=[];
$datos_inst_bundle_stacked=[];
$datos_vent_bundle_stacked=[];
$evo_view = in_array($_GET['evo_view'] ?? '',['canal','oferta','play','bundle'],true) ? $_GET['evo_view'] : 'canal';
if ($tx_stg_es_vendedor && in_array($evo_view,['play','bundle'],true)) $evo_view='canal';
$evo_titulo = match($evo_view) {
    'oferta'=>'Evolución — Desde enero 2026 por oferta RES-NEG',
    'play'=>'Evolución — Desde enero 2026 por Plays',
    'bundle'=>'Evolución — Desde enero 2026 por Bundle',
    default=>$tx_evo_desde_enero?'Evolución — Desde enero 2026 por canal':'Evolución — Últimos 6 meses por canal',
};
$evo_participacion_titulo = match($evo_view) {
    'oferta'=>'Participación por oferta RES-NEG — Desde enero 2026 (%)',
    'play'=>'Participación por Plays — Desde enero 2026 (%)',
    'bundle'=>'Participación por Bundle — Desde enero 2026 (%)',
    default=>$tx_evo_desde_enero?'Participación por canal — Desde enero 2026 (%)':'Participación por canal — Últimos 6 meses (%)',
};
$evo_vent_sub=match($evo_view) { 'oferta'=>'Ventas por oferta RES-NEG', 'play'=>'Ventas por Plays', 'bundle'=>'Ventas por Bundle', default=>'Ventas por canal' };
$evo_inst_sub=match($evo_view) { 'oferta'=>'Instalaciones por oferta RES-NEG', 'play'=>'Instalaciones por Plays', 'bundle'=>'Instalaciones por Bundle', default=>'Instalaciones por origen' };
$evo_col_label=match($evo_view) { 'oferta'=>'Oferta', 'play'=>'Play', 'bundle'=>'Bundle', default=>'Canal' };
if ($tx_evo_daily_custom) {
    $tx_nombre_evo=match($evo_view) {'oferta'=>'Oferta RES-NEG','play'=>'Plays','bundle'=>'Bundle',default=>'Canal de venta'};
    $tx_etiqueta_diaria=date('d/m/Y',strtotime($fecha_inicio_dashboard)).' – '.date('d/m/Y',strtotime($fecha_fin_dashboard));
    $evo_titulo='Evolución diaria · '.$tx_nombre_evo.' · '.$tx_etiqueta_diaria;
    $evo_participacion_titulo='Participación diaria por '.$tx_nombre_evo.' (%) · '.$tx_etiqueta_diaria;
}


// En modo semanal los encabezados y las tablas representan SEMANAS ISO.
if ($periodo === 'semanal' && $tx_evo_week_keys) {
    $tx_evo_wlabel = 'Semanal ISO · desde S01 de 2026';
    $evo_titulo = match($evo_view) {
        'oferta' => 'Evolución semanal — Oferta RES-NEG',
        'play' => 'Evolución semanal — Plays',
        'bundle' => 'Evolución semanal — Bundle',
        default => 'Evolución semanal — Canal de venta',
    };
    $evo_participacion_titulo = match($evo_view) {
        'oferta' => 'Participación semanal por oferta RES-NEG (%)',
        'play' => 'Participación semanal por Plays (%)',
        'bundle' => 'Participación semanal por Bundle (%)',
        default => 'Participación semanal por canal (%)',
    };
}
// ARPU anterior del TalIA conserva íntegra su lógica.
if ($tx_evo_daily_custom) {
    $arpu_labels = $meses_labels;
    $arpu_data = array_fill(0, $tx_evo_nmeses, null);
} elseif ($periodo === 'semanal' && $tx_evo_week_keys) {
    $arpu_labels = array_map(static fn($k) => 'S'.(int)substr((string)$k,4),$tx_evo_week_keys);
    $arpu_data = array_fill(0,count($meses_labels),null);
} elseif ($tx_stg_aplicable && $tx_stg_ok) {
    $arpu_labels = $tx_stg_arpu_labels;
    $arpu_data = $tx_stg_arpu_data;
} elseif (!$tx_stg_aplicable) {
    $arpu_labels = $meses_labels;
    $arpu_data = array_fill(0,$tx_evo_nmeses,0);
    foreach ($meses_labels as $idx_arpu=>$etiqueta) {
        $fecha_mes = DateTimeImmutable::createFromFormat('!M Y',$etiqueta);
        if (!$fecha_mes) continue;
        $mes_arpu=(int)$fecha_mes->format('n');$anio_arpu=(int)$fecha_mes->format('Y');
        $ultimo_dia_mes_arpu=(int)$fecha_mes->format('t');
        $cond_arpu_dia=($rango_mode==='completo' || $periodo==='semanal' || $tx_dashboard_cruza_mes)?'':(' AND DAY(fecha) BETWEEN '.min($dia_inicio_dashboard,$ultimo_dia_mes_arpu).' AND '.min($dia_fin_dashboard,$ultimo_dia_mes_arpu));
        if ($tx_consulta_regional) $arpu_data[$idx_arpu]=tx_arpu_instalaciones_dashboard($conexion,$mes_arpu,$anio_arpu,$cond_arpu_dia);
        elseif ($scope_filtrar_por_distrito) $arpu_data[$idx_arpu]=tx_arpu_instalaciones_dashboard($conexion,$mes_arpu,$anio_arpu,$cond_arpu_dia,$scope_distritos_sql);
        elseif ($por_distrito) $arpu_data[$idx_arpu]=tx_arpu_instalaciones_dashboard($conexion,$mes_arpu,$anio_arpu,$cond_arpu_dia,$distritos_sql);
        else $arpu_data[$idx_arpu]=tx_arpu_instalaciones_dashboard($conexion,$mes_arpu,$anio_arpu,$cond_arpu_dia,'',$folio_ids);
    }
} else { $arpu_labels=[];$arpu_data=[]; }

// CANAL DE VENTA: mismos SELECT, filtros, clasificaciones y participaciones del producto.
// Sólo se amplía el período inicial; se limita al cierre seleccionado.
if (!$tx_evo_daily_custom && ($periodo !== 'semanal' || !$tx_evo_week_keys)) {
$tx_evo_where_cruce_inst = $tx_evo_inicio_rango_cruzado !== null
    ? " AND (fecha < '$tx_evo_filtro_mes_inicio' OR fecha >= '$tx_esc_ini')" : '';
$tx_evo_where_cruce_vent = $tx_evo_inicio_rango_cruzado !== null
    ? " AND (fecha_cierre < '$tx_evo_filtro_mes_inicio' OR fecha_cierre >= '$tx_esc_ini')" : '';
$query_inst = "SELECT MONTH(fecha) as mes, YEAR(fecha) as anio, origen_prospecto, COUNT(*) as total
    FROM instalaciones
    WHERE fecha >= '$fecha_inicio_evolucion' AND fecha <= '$fecha_fin_dashboard' $cond_dia_evolucion_fecha $tx_evo_where_cruce_inst AND origen_prospecto <> '-' ";
if (!in_array($rol_consulta, ['admin','director_regional'],true) && $scope_filtrar_por_distrito) {
    $query_inst .= " AND distrito IN ($scope_distritos_sql)";
} elseif (!in_array($rol_consulta, ['admin','director_regional'],true) && $por_distrito) {
    $query_inst .= " AND distrito IN ($distritos_sql)";
} elseif (!in_array($rol_consulta, ['admin','director_regional'],true) && !empty($folio_ids)) {
    $ph = tx_sql_in_escaped($conexion, $folio_ids);
    $query_inst .= " AND folio_empleado IN ($ph)";
}
$query_inst .= " GROUP BY anio, mes, origen_prospecto";
$res_i = mysqli_query($conexion,$query_inst);
while ($res_i && ($row=mysqli_fetch_assoc($res_i))) {
    $label_mes=date('M Y',mktime(0,0,0,$row['mes'],1,$row['anio']));
    $idx=array_search($label_mes,$meses_labels,true);
    if ($idx!==false) {
        $orig=$row['origen_prospecto']?:'OTROS';
        if (!isset($datos_inst_stacked[$orig])) $datos_inst_stacked[$orig]=array_fill(0,$tx_evo_nmeses,0);
        $datos_inst_stacked[$orig][$idx]=(int)$row['total'];
    }
}
$query_vent = "SELECT MONTH(fecha_cierre) as mes, YEAR(fecha_cierre) as anio, canal_venta, COUNT(*) as total
    FROM ventas
    WHERE fecha_cierre >= '$fecha_inicio_evolucion' AND fecha_cierre <= '$fecha_fin_dashboard' $cond_dia_evolucion_fecha_cierre $tx_evo_where_cruce_vent ";
if (!in_array($rol_consulta, ['admin','director_regional'],true) && $scope_filtrar_por_distrito) {
    $query_vent .= " AND distrito IN ($scope_distritos_sql)";
} elseif (!in_array($rol_consulta, ['admin','director_regional'],true) && $por_distrito) {
    $query_vent .= " AND distrito IN ($distritos_sql)";
} elseif (!in_array($rol_consulta, ['admin','director_regional'],true) && !empty($folio_ids)) {
    $ph = tx_sql_in_escaped($conexion, $folio_ids);
    $query_vent .= " AND folio_empleado IN ($ph)";
}
$query_vent .= " GROUP BY anio, mes, canal_venta";
$res_v = mysqli_query($conexion,$query_vent);
while ($res_v && ($row=mysqli_fetch_assoc($res_v))) {
    $label_mes=date('M Y',mktime(0,0,0,$row['mes'],1,$row['anio']));
    $idx=array_search($label_mes,$meses_labels,true);
    if ($idx!==false) {
        $canal=$row['canal_venta']?:'OTROS';
        if (!isset($datos_vent_stacked[$canal])) $datos_vent_stacked[$canal]=array_fill(0,$tx_evo_nmeses,0);
        $datos_vent_stacked[$canal][$idx]=(int)$row['total'];
    }
}

}
$tx_evo_fuente_catalogo_ok=false;
$tx_evo_catalogo_error=null;
$tx_evo_total_inst=[];$tx_evo_total_vent=[];
if ($tx_evo_desde_enero && $periodo !== 'semanal' && !$tx_evo_daily_custom) {
    try {
        if (!($conexion instanceof mysqli)) throw new RuntimeException('Conexión comercial no disponible');
        require_once __DIR__.'/includes/motor_comercial.php';
        $tx_evo_motor = isset($tx_stg_motor_com) && $tx_stg_motor_com instanceof MotorComercial ? $tx_stg_motor_com : new MotorComercial($conexion);
        // Visibilidad ADMIN/REGIONAL sin HC propio; filtro de distrito y línea para demás.
        if ($tx_stg_gerencial) {
            $tx_evo_scope=$tx_stg_scope_gerencial;
        } else {
            $tx_evo_scope=['tipo'=>'FOLIOS','folios'=>$folio_ids];
        }
        $tx_evo_modo = $tx_dashboard_cruza_mes ? 'completo' : $rango_mode;
        $tx_evo_res=$tx_evo_motor->evolucionPorCatalogo(
            $fecha_inicio_evolucion,$fecha_fin_dashboard,$tx_evo_modo,
            $tx_evo_modo === 'completo' ? 1 : (int)$dia_inicio_dashboard,
            $tx_evo_modo === 'completo' ? 31 : (int)$dia_fin_dashboard,
            $tx_evo_scope,$tx_evo_inicio_rango_cruzado
        );
        $tx_evo_total_inst=$tx_evo_res['totales']['instalaciones'];
        $tx_evo_total_vent=$tx_evo_res['totales']['ventas'];
        // Conciliación cruzada contra el Canal de Venta que el ADMIN ya validó.
        // Falla explícita: un universo comercial distinto no se disfraza de igualdad.
        if (!$scope_activo && $rol === 'admin') {
            foreach ($meses_labels as $idx_can => $label_can) {
                $ym_can=date('Y-m',strtotime('1 '.$label_can));
                $c_inst=array_sum(array_map(static fn($a)=>(int)($a[$idx_can]??0),$datos_inst_stacked));
                $c_vent=array_sum(array_map(static fn($a)=>(int)($a[$idx_can]??0),$datos_vent_stacked));
                if ($c_inst !== (int)($tx_evo_total_inst[$ym_can]??-1) || $c_vent !== (int)($tx_evo_total_vent[$ym_can]??-1)) {
                    throw new LogicException('Evolución: no concilia con Canal de Venta para '.$ym_can);
                }
            }
        }
        foreach (['oferta','play','bundle'] as $dim) {
            foreach (['instalaciones','ventas'] as $source) {
                $matrix=[];
                foreach ($tx_evo_res['datos'][$dim][$source] as $cat=>$months) $matrix[$cat]=array_values($months);
                if ($dim==='oferta' && $source==='instalaciones') $datos_inst_oferta_stacked=$matrix;
                elseif ($dim==='oferta') $datos_vent_oferta_stacked=$matrix;
                elseif ($dim==='play' && $source==='instalaciones') $datos_inst_play_stacked=$matrix;
                elseif ($dim==='play') $datos_vent_play_stacked=$matrix;
                elseif ($source==='instalaciones') $datos_inst_bundle_stacked=$matrix;
                else $datos_vent_bundle_stacked=$matrix;
            }
        }
        // Validación ARPU/MIX vs evolución comercial: MISMO universo de instalaciones
        // por mes (incluyendo «Sin clasificar»). Si no concilia, no mostrar cifras.
        if ($tx_stg_gerencial && $tx_stg_ok && $periodo !== 'semanal') {
            foreach (($tx_stg_res_gerencial['meses'] ?? []) as $ym_auditoria) {
                $total_indicadores = (int)($tx_stg_res_gerencial['datos'][$ym_auditoria]['total'] ?? -1);
                $total_evolucion = (int)($tx_evo_total_inst[$ym_auditoria] ?? -2);
                if ($total_indicadores !== $total_evolucion) {
                    $tx_stg_ok = false;
                    $tx_stg_error = 'ARPU/Mix y Evolución no concilian para '.$ym_auditoria;
                    error_log('TalIA: '.$tx_stg_error);
                    break;
                }
            }
        }
        $tx_evo_fuente_catalogo_ok=true;
    } catch (Throwable $tx_evo_exc) {
        $tx_evo_catalogo_error=$tx_evo_exc->getMessage();
        error_log('TalIA Index Evolution: '.$tx_evo_catalogo_error);
    }
} elseif ($periodo !== 'semanal' && !$tx_evo_daily_custom) {
    // Perfil vendedor intacto: rama legado de RES/NEG de evolución, sin botón Bundle.
    $segmento_inst_expr_evo=tx_segmento_instalacion_expr_dashboard($conexion);
    $query_inst_oferta = "SELECT MONTH(fecha) as mes, YEAR(fecha) as anio, ($segmento_inst_expr_evo) as oferta, COUNT(*) as total FROM instalaciones
       WHERE fecha >= '$fecha_inicio_evolucion' $cond_dia_evolucion_fecha AND origen_prospecto <> '-' ";
    if (!in_array($rol_consulta, ['admin','director_regional'], true) && $scope_filtrar_por_distrito) $query_inst_oferta.=" AND distrito IN ($scope_distritos_sql)";
    elseif (!in_array($rol_consulta, ['admin','director_regional'], true) && $por_distrito) $query_inst_oferta.=" AND distrito IN ($distritos_sql)";
    elseif (!in_array($rol_consulta, ['admin','director_regional'], true) && !empty($folio_ids)) $query_inst_oferta.=" AND folio_empleado IN (".tx_sql_in_escaped($conexion,$folio_ids).")";
    $query_inst_oferta.=' GROUP BY anio, mes, oferta';
    $res_io=mysqli_query($conexion,$query_inst_oferta);
    while($res_io && ($row=mysqli_fetch_assoc($res_io))) {
        $idx=array_search(date('M Y',mktime(0,0,0,$row['mes'],1,$row['anio'])),$meses_labels,true);
        if ($idx!==false) {
            $cat=in_array(strtoupper((string)$row['oferta']),['NEG','NEGOCIOS'],true)?'Negocios':'Residencial';
            $datos_inst_oferta_stacked[$cat][$idx]=(int)$row['total'];
        }
    }
    $segmento_venta_expr_evo=tx_segmento_venta_expr_dashboard($conexion,'v');
    $query_vent_oferta="SELECT MONTH(v.fecha_cierre) as mes,YEAR(v.fecha_cierre) as anio,($segmento_venta_expr_evo) as oferta,COUNT(*) as total FROM ventas v WHERE v.fecha_cierre >= '$fecha_inicio_evolucion' ".str_replace('fecha_cierre','v.fecha_cierre',$cond_dia_evolucion_fecha_cierre)." ";
    if (!in_array($rol_consulta, ['admin','director_regional'], true) && $scope_filtrar_por_distrito) $query_vent_oferta.=" AND v.distrito IN ($scope_distritos_sql)";
    elseif (!in_array($rol_consulta, ['admin','director_regional'], true) && $por_distrito) $query_vent_oferta.=" AND v.distrito IN ($distritos_sql)";
    elseif (!in_array($rol_consulta, ['admin','director_regional'], true) && !empty($folio_ids)) $query_vent_oferta.=" AND v.folio_empleado IN (".tx_sql_in_escaped($conexion,$folio_ids).")";
    $query_vent_oferta.=' GROUP BY anio, mes, oferta';
    $res_vo=mysqli_query($conexion,$query_vent_oferta);
    while($res_vo && ($row=mysqli_fetch_assoc($res_vo))) {
        $idx=array_search(date('M Y',mktime(0,0,0,$row['mes'],1,$row['anio'])),$meses_labels,true);
        if ($idx!==false) {
            $cat=in_array(strtoupper((string)$row['oferta']),['NEG','NEGOCIOS'],true)?'Negocios':'Residencial';
            $datos_vent_oferta_stacked[$cat][$idx]=(int)$row['total'];
        }
    }
}
// ── SEMANAS ISO: una sola consulta agrupada por fuente; ENERO 2026 empieza 29-DIC-2025 ──
// Nunca obtener el alcance desde GET: se reutiliza el scope de rol ya autorizado.
// El motor TalIA clasifica con las MISMAS funciones que el mensual.
if ($periodo === 'semanal' && $tx_evo_week_keys) {
    try {
        require_once __DIR__.'/includes/motor_comercial.php';
        $tx_evo_motor_sem = (isset($tx_stg_motor_com) && $tx_stg_motor_com instanceof MotorComercial)
            ? $tx_stg_motor_com : new MotorComercial($conexion);
        if (!method_exists($tx_evo_motor_sem,'seriesSemanalesPorCatalogo')) {
            throw new RuntimeException('Actualizar también motor_comercial.php: faltan series ISO');
        }
        $tx_evo_scope_sem = $tx_stg_gerencial ? $tx_stg_scope_gerencial : ['tipo'=>'FOLIOS','folios'=>$folio_ids];
        $tx_evo_result_sem = $tx_evo_motor_sem->seriesSemanalesPorCatalogo(
            $fecha_inicio_evolucion,$fecha_fin_dashboard,$tx_evo_scope_sem,$tx_dashboard_dias_iso
        );
        if ($tx_evo_result_sem['semanas'] !== $tx_evo_week_keys) {
            throw new LogicException('Semanas ISO de índice y Motor Comercial no concilian');
        }
        $tx_evo_fuente_catalogo_ok = true;
        $tx_evo_total_inst = $tx_evo_result_sem['totales']['instalaciones'];
        $tx_evo_total_vent = $tx_evo_result_sem['totales']['ventas'];
        $tx_evo_dim_arrays = [];
        foreach (['canal','oferta','play','bundle'] as $dim) {
            foreach (['instalaciones','ventas'] as $origen) {
                $matrix = [];
                foreach ($tx_evo_result_sem['datos'][$dim][$origen] as $categoria => $serie) {
                    $matrix[$categoria] = array_values($serie);
                }
                $tx_evo_dim_arrays[$dim][$origen]=$matrix;
            }
        }
        $datos_inst_stacked=$tx_evo_dim_arrays['canal']['instalaciones'];
        $datos_vent_stacked=$tx_evo_dim_arrays['canal']['ventas'];
        $datos_inst_oferta_stacked=$tx_evo_dim_arrays['oferta']['instalaciones'];
        $datos_vent_oferta_stacked=$tx_evo_dim_arrays['oferta']['ventas'];
        $datos_inst_play_stacked=$tx_evo_dim_arrays['play']['instalaciones'];
        $datos_vent_play_stacked=$tx_evo_dim_arrays['play']['ventas'];
        $datos_inst_bundle_stacked=$tx_evo_dim_arrays['bundle']['instalaciones'];
        $datos_vent_bundle_stacked=$tx_evo_dim_arrays['bundle']['ventas'];
        // ARPU gerencial: TODOS los canales. Coach/Líder: SOLO eventos certificados HC.
        if ($tx_stg_gerencial) {
            $arpu_data=array_values($tx_evo_result_sem['arpu']);
            $tx_stg_ok=true; $tx_stg_error=null;
            $tx_stg_auditoria_arpu=[
                'validos'=>(int)($tx_evo_result_sem['arpu_cuentas'][end($tx_evo_week_keys)]??0),
                'catalogo_actual'=>0,
            ];
            $tx_evo_ultima_key=end($tx_evo_week_keys);
            $tx_stg_universo_mes=(int)($tx_evo_total_inst[$tx_evo_ultima_key]??0);
            $tx_stg_mix_2p=(int)($tx_evo_result_sem['datos']['play']['instalaciones']['2P'][$tx_evo_ultima_key]??0);
            $tx_stg_mix_3p=(int)($tx_evo_result_sem['datos']['play']['instalaciones']['3P'][$tx_evo_ultima_key]??0);
            $tx_stg_mix_sin_clasificar=(int)($tx_evo_result_sem['datos']['play']['instalaciones']['Sin clasificar'][$tx_evo_ultima_key]??0);
        } elseif ($tx_stg_aplicable && $tx_stg_hc_ok) {
            if (!method_exists($tx_evo_motor_sem,'indicadoresSemanalesHc')) {
                throw new RuntimeException('Actualizar Motor Comercial: falta serie HC ISO');
            }
            $eventosHc = [];
            foreach (($tx_stg_por_mes ?? []) as $eventosMes) foreach ($eventosMes as $e) {
                $f=substr((string)($e['fecha']??''),0,10);
                if ($f>=$fecha_inicio_evolucion && $f<=$fecha_fin_dashboard) $eventosHc[]=$e;
            }
            $arpuHcPorSemana = $tx_evo_motor_sem->indicadoresSemanalesHc(
                $eventosHc,$fecha_inicio_evolucion,$fecha_fin_dashboard,$tx_dashboard_dias_iso
            );
            $arpu_data=[];
            foreach ($tx_evo_week_keys as $key) $arpu_data[]=$arpuHcPorSemana[$key]['arpu']??null;
            $tx_stg_ok=true; $tx_stg_error=null;
        } elseif ($tx_stg_aplicable) {
            // No convertir una falla del HC en permiso para mostrar ARPU de otros canales.
            $arpu_data=array_fill(0,count($tx_evo_week_keys),null);
        } else {
            // Vendedor: se conserva alcance limitado exclusivamente a sus folios.
            $arpu_data=array_values($tx_evo_result_sem['arpu']);
        }
        $arpu_labels=array_map(static fn($k) => 'S'.(int)substr((string)$k,4),$tx_evo_week_keys);
        $tx_evo_semana_last=end($tx_evo_week_keys);
        $tx_evo_semana_resumen=(string)($tx_evo_result_sem['rangos'][$tx_evo_semana_last]['desde']??'');
        // El total semanal por dimensión debe coincidir EXACTAMENTE con el KPI de corte
        // solo cuando están seleccionados los mismos días y se usa el mismo scope.
        foreach (['ventas','instalaciones'] as $fuente) foreach (['canal','oferta','play','bundle'] as $dim) {
            foreach ($tx_evo_week_keys as $k) {
                $n=0;
                foreach ($tx_evo_result_sem['datos'][$dim][$fuente] as $serie) $n+=(int)($serie[$k]??0);
                if ($n !== (int)$tx_evo_result_sem['totales'][$fuente][$k]) {
                    throw new LogicException('Índice: totales semanales no concilian '.$fuente.' '.$dim.' '.$k);
                }
            }
        }
    } catch (Throwable $tx_evo_sem_ex) {
        $tx_evo_fuente_catalogo_ok=false;
        $tx_evo_catalogo_error=$tx_evo_sem_ex->getMessage();
        error_log('TalIA INDEX series ISO: '.$tx_evo_catalogo_error);
        $datos_inst_stacked=$datos_vent_stacked=[];
        $datos_inst_oferta_stacked=$datos_vent_oferta_stacked=[];
        $datos_inst_play_stacked=$datos_vent_play_stacked=[];
        $datos_inst_bundle_stacked=$datos_vent_bundle_stacked=[];
        $arpu_data=array_fill(0,count($meses_labels),null);
        $arpu_labels=$meses_labels;
        if ($tx_stg_aplicable) {
            $tx_stg_ok=false;
            $tx_stg_error=$tx_evo_catalogo_error;
        }
    }
}
// ── RANGO PERSONALIZADO: EVOLUCIÓN DIARIA DEL INTERVALO EXACTO ────────────────
// 28-sep a 10-oct = 13 columnas. Nunca se incluyen enero-agosto ni septiembre 1–27.
// Las 4 dimensiones y el ARPU usan un único resultado comercial clasificado.
if ($tx_evo_daily_custom && $tx_evo_daily_dates) {
    try {
        require_once __DIR__.'/includes/motor_comercial.php';
        $motorDiario = isset($tx_stg_motor_com) && $tx_stg_motor_com instanceof MotorComercial
            ? $tx_stg_motor_com : new MotorComercial($conexion);
        if (!method_exists($motorDiario, 'seriesDiariasPorCatalogo')) {
            throw new RuntimeException('Actualizar motor_comercial.php: faltan series diarias');
        }
        $scopeDiario = $tx_stg_gerencial ? $tx_stg_scope_gerencial : ['tipo'=>'FOLIOS','folios'=>$folio_ids];
        $resultadoDiario = $motorDiario->seriesDiariasPorCatalogo(
            $fecha_inicio_dashboard, $fecha_fin_dashboard, $scopeDiario
        );
        if ($resultadoDiario['dias'] !== $tx_evo_daily_dates) {
            throw new LogicException('El calendario diario del Motor Comercial no concilia con el INDEX');
        }
        $tx_evo_fuente_catalogo_ok = true;
        $tx_evo_total_inst = $resultadoDiario['totales']['instalaciones'];
        $tx_evo_total_vent = $resultadoDiario['totales']['ventas'];
        $matricesDiarias = [];
        foreach (['canal','oferta','play','bundle'] as $dimension) {
            foreach (['ventas','instalaciones'] as $origen) {
                $matricesDiarias[$dimension][$origen] = [];
                foreach ($resultadoDiario['datos'][$dimension][$origen] as $categoria=>$serie) {
                    $matricesDiarias[$dimension][$origen][$categoria] = array_values($serie);
                }
            }
        }
        $datos_inst_stacked = $matricesDiarias['canal']['instalaciones'];
        $datos_vent_stacked = $matricesDiarias['canal']['ventas'];
        $datos_inst_oferta_stacked = $matricesDiarias['oferta']['instalaciones'];
        $datos_vent_oferta_stacked = $matricesDiarias['oferta']['ventas'];
        $datos_inst_play_stacked = $matricesDiarias['play']['instalaciones'];
        $datos_vent_play_stacked = $matricesDiarias['play']['ventas'];
        $datos_inst_bundle_stacked = $matricesDiarias['bundle']['instalaciones'];
        $datos_vent_bundle_stacked = $matricesDiarias['bundle']['ventas'];
        if ($tx_stg_gerencial) {
            $arpu_labels = $meses_labels;
            $arpu_data = array_values($resultadoDiario['arpu']);
            $tx_stg_universo_mes = array_sum($resultadoDiario['totales']['instalaciones']);
            $tx_stg_mix_2p = array_sum($resultadoDiario['datos']['play']['instalaciones']['2P']);
            $tx_stg_mix_3p = array_sum($resultadoDiario['datos']['play']['instalaciones']['3P']);
            $tx_stg_mix_sin_clasificar = array_sum($resultadoDiario['datos']['play']['instalaciones']['Sin clasificar']);
            $tx_stg_auditoria_arpu = [
                'validos'=>array_sum($resultadoDiario['arpu_cuentas']),
                'catalogo_actual'=>0
            ];
            if ($tx_stg_universo_mes !== ($tx_stg_mix_2p + $tx_stg_mix_3p + $tx_stg_mix_sin_clasificar)) {
                throw new LogicException('El Mix diario no concilia con instalaciones del intervalo');
            }
            if (!$scope_activo && $rol === 'admin') {
                $totalDiasInst = array_sum($resultadoDiario['totales']['instalaciones']);
                $totalDiasVent = array_sum($resultadoDiario['totales']['ventas']);
                if ($totalDiasInst !== (int)$kpi_inst || $totalDiasVent !== (int)$kpi_vent) {
                    throw new LogicException('El rango diario no concilia con KPI: instalaciones o ventas');
                }
            }
            $tx_stg_ok = true;
            $tx_stg_error = null;
        } elseif ($tx_stg_aplicable && $tx_stg_hc_ok) {
            // ARPU de la línea: usar SOLO cuentas certificadas por HC, no todos los folios.
            if (!method_exists($motorDiario,'indicadoresDiariosHc')) {
                throw new RuntimeException('Actualizar Motor Comercial: falta ARPU diario HC');
            }
            $eventosDiariosHC=[];
            foreach (($tx_stg_por_mes??[]) as $eventosMes) foreach ($eventosMes as $evento) {
                $f=substr((string)($evento['fecha']??''),0,10);
                if ($f>=$fecha_inicio_dashboard && $f<=$fecha_fin_dashboard) $eventosDiariosHC[]=$evento;
            }
            $indicadoresHC=$motorDiario->indicadoresDiariosHc($eventosDiariosHC,$fecha_inicio_dashboard,$fecha_fin_dashboard);
            $arpu_labels=$meses_labels;
            $arpu_data=[];
            foreach ($tx_evo_daily_dates as $dia) $arpu_data[]=$indicadoresHC[$dia]['arpu']??null;
            $tx_stg_ok=true; $tx_stg_error=null;
        }
        foreach (['ventas','instalaciones'] as $fuente) foreach (['canal','oferta','play','bundle'] as $dim) {
            foreach ($tx_evo_daily_dates as $dia) {
                $sum=0;
                foreach ($resultadoDiario['datos'][$dim][$fuente] as $series) $sum+=(int)($series[$dia]??0);
                if ($sum !== (int)$resultadoDiario['totales'][$fuente][$dia]) {
                    throw new LogicException('Evolución diaria no concilia: '.$dim.' '.$fuente.' '.$dia);
                }
            }
        }
    } catch (Throwable $errorDiario) {
        $tx_evo_fuente_catalogo_ok=false;
        $tx_evo_catalogo_error=$errorDiario->getMessage();
        error_log('TalIA INDEX diaria: '.$tx_evo_catalogo_error);
        $datos_inst_stacked=$datos_vent_stacked=[];
        $datos_inst_oferta_stacked=$datos_vent_oferta_stacked=[];
        $datos_inst_play_stacked=$datos_vent_play_stacked=[];
        $datos_inst_bundle_stacked=$datos_vent_bundle_stacked=[];
        $arpu_labels=$meses_labels;
        $arpu_data=array_fill(0,count($meses_labels),null);
        if ($tx_stg_aplicable) { $tx_stg_ok=false; $tx_stg_error=$tx_evo_catalogo_error; }
    }
}

// El MIX circular se inicializó antes de cargar las series semanales. Sincronizar
// sus variables finales con el Motor Comercial para evitar un donut en cero.
if ((($periodo === 'semanal' && $tx_evo_week_keys) || $tx_evo_daily_custom) && $tx_stg_aplicable && $tx_stg_ok && $tx_stg_gerencial) {
    $inst_2p = (int)$tx_stg_mix_2p;
    $inst_3p = (int)$tx_stg_mix_3p;
}
// La vista vendedor conserva acceso limitado; las 4 dimensiones siguen el motor único.
// Los títulos se ajustan para que la caché JS no restituya textos mensuales.
$tx_evo_periodo_descripcion = $tx_evo_daily_custom ? 'Rango diario personalizado' : (($periodo === 'semanal' && $tx_evo_week_keys)
    ? 'Semanal ISO · desde S01 de 2026' : 'Desde enero 2026');

// Guardar las cuatro vistas completas para navegación instantánea en cliente.
// Canal conserva su fuente original; Oferta/Plays/Bundle provienen del Motor Comercial.
$tx_evo_cache_views = [
    'canal' => [
        'inst' => $datos_inst_stacked,
        'vent' => $datos_vent_stacked,
        'titulo' => $tx_evo_desde_enero ? 'Evolución — Desde enero 2026 por canal' : 'Evolución — Últimos 6 meses por canal',
        'participacion_titulo' => $tx_evo_desde_enero ? 'Participación por canal — Desde enero 2026 (%)' : 'Participación por canal — Últimos 6 meses (%)',
        'vent_sub' => 'Ventas por canal',
        'inst_sub' => 'Instalaciones por origen',
        'col_label' => 'Canal',
        'catalogo' => false,
    ],
    'oferta' => [
        'inst' => $tx_evo_desde_enero && !$tx_evo_fuente_catalogo_ok ? [] : $datos_inst_oferta_stacked,
        'vent' => $tx_evo_desde_enero && !$tx_evo_fuente_catalogo_ok ? [] : $datos_vent_oferta_stacked,
        'titulo' => 'Evolución — Desde enero 2026 por oferta RES-NEG',
        'participacion_titulo' => 'Participación por oferta RES-NEG — Desde enero 2026 (%)',
        'vent_sub' => 'Ventas por oferta RES-NEG',
        'inst_sub' => 'Instalaciones por oferta RES-NEG',
        'col_label' => 'Oferta',
        'catalogo' => true,
    ],
    'play' => [
        'inst' => $tx_evo_fuente_catalogo_ok ? $datos_inst_play_stacked : [],
        'vent' => $tx_evo_fuente_catalogo_ok ? $datos_vent_play_stacked : [],
        'titulo' => 'Evolución — Desde enero 2026 por Plays',
        'participacion_titulo' => 'Participación por Plays — Desde enero 2026 (%)',
        'vent_sub' => 'Ventas por Plays',
        'inst_sub' => 'Instalaciones por Plays',
        'col_label' => 'Play',
        'catalogo' => true,
    ],
    'bundle' => [
        'inst' => $tx_evo_fuente_catalogo_ok ? $datos_inst_bundle_stacked : [],
        'vent' => $tx_evo_fuente_catalogo_ok ? $datos_vent_bundle_stacked : [],
        'titulo' => 'Evolución — Desde enero 2026 por Bundle',
        'participacion_titulo' => 'Participación por Bundle — Desde enero 2026 (%)',
        'vent_sub' => 'Ventas por Bundle',
        'inst_sub' => 'Instalaciones por Bundle',
        'col_label' => 'Bundle',
        'catalogo' => true,
    ],
];

if ($tx_evo_daily_custom) {
    $desdeTitulo = (new DateTimeImmutable($fecha_inicio_dashboard))->format('d/m/Y');
    $hastaTitulo = (new DateTimeImmutable($fecha_fin_dashboard))->format('d/m/Y');
    foreach ($tx_evo_cache_views as $key=>&$cfg) {
        $dimension = match($key) {'oferta'=>'Oferta RES-NEG','play'=>'Plays','bundle'=>'Bundle',default=>'Canal de venta'};
        $cfg['titulo'] = 'Evolución diaria · '.$dimension.' · '.$desdeTitulo.' – '.$hastaTitulo;
        $cfg['participacion_titulo'] = 'Participación diaria por '.$dimension.' (%) · '.$desdeTitulo.' – '.$hastaTitulo;
    }
    unset($cfg);
} elseif ($periodo === 'semanal' && $tx_evo_week_keys) {
    foreach ($tx_evo_cache_views as $key => &$cfg) {
        $label = match($key) {
            'oferta'=>'Oferta RES-NEG', 'play'=>'Plays', 'bundle'=>'Bundle', default=>'Canal de venta'
        };
        $cfg['titulo']='Evolución semanal ISO — '.$label;
        $cfg['participacion_titulo']='Participación semanal ISO por '.$label.' (%)';
    }
    unset($cfg);
}
if ($evo_view==='oferta') {
    $datos_inst_stacked=$tx_evo_cache_views['oferta']['inst'];
    $datos_vent_stacked=$tx_evo_cache_views['oferta']['vent'];
} elseif ($evo_view==='play') {
    $datos_inst_stacked=$tx_evo_cache_views['play']['inst'];
    $datos_vent_stacked=$tx_evo_cache_views['play']['vent'];
} elseif ($evo_view==='bundle') {
    $datos_inst_stacked=$tx_evo_cache_views['bundle']['inst'];
    $datos_vent_stacked=$tx_evo_cache_views['bundle']['vent'];
}
$colores_palette = ['#FF006C', '#7A2BFF', '#00A6FF', '#00E5FF', '#FF6500', '#7CFF00', '#2C2F3A'];

// ── TABLA DE PARTICIPACIÓN POR CANAL ─────────────────────────────────────────
// Calcular totales por mes para instalaciones
$totales_inst_mes = array_fill(0, $tx_evo_nmeses, 0);
foreach ($datos_inst_stacked as $canal => $vals) {
    foreach ($vals as $i => $v) $totales_inst_mes[$i] += $v;
}
// Calcular totales por mes para ventas
$totales_vent_mes = array_fill(0, $tx_evo_nmeses, 0);
foreach ($datos_vent_stacked as $canal => $vals) {
    foreach ($vals as $i => $v) $totales_vent_mes[$i] += $v;
}

// Ordenamiento de tablas de participación.
// Vista inicial: mes en curso (última columna) de mayor a menor.
// Cada encabezado de mes permite alternar mayor-menor / menor-mayor.
$sort_vent_idx = isset($_GET['sort_vent_mes']) ? max(0, min($tx_evo_nmeses - 1, (int)$_GET['sort_vent_mes'])) : ($tx_evo_nmeses - 1);
$sort_vent_dir = (isset($_GET['sort_vent_dir']) && $_GET['sort_vent_dir'] === 'asc') ? 'asc' : 'desc';

$sort_inst_idx = isset($_GET['sort_inst_mes']) ? max(0, min($tx_evo_nmeses - 1, (int)$_GET['sort_inst_mes'])) : ($tx_evo_nmeses - 1);
$sort_inst_dir = (isset($_GET['sort_inst_dir']) && $_GET['sort_inst_dir'] === 'asc') ? 'asc' : 'desc';

$datos_vent_table = $datos_vent_stacked;
uasort($datos_vent_table, function($a, $b) use ($sort_vent_idx, $sort_vent_dir) {
    $av = (float)($a[$sort_vent_idx] ?? 0);
    $bv = (float)($b[$sort_vent_idx] ?? 0);
    if ($av == $bv) return 0;
    return ($sort_vent_dir === 'asc') ? ($av <=> $bv) : ($bv <=> $av);
});

$datos_inst_table = $datos_inst_stacked;
uasort($datos_inst_table, function($a, $b) use ($sort_inst_idx, $sort_inst_dir) {
    $av = (float)($a[$sort_inst_idx] ?? 0);
    $bv = (float)($b[$sort_inst_idx] ?? 0);
    if ($av == $bv) return 0;
    return ($sort_inst_dir === 'asc') ? ($av <=> $bv) : ($bv <=> $av);
});

function dashboard_sort_url($sort_key, $dir_key, $idx, $current_idx, $current_dir) {
    $qs = $_GET;
    $qs[$sort_key] = $idx;
    $qs[$dir_key] = ((int)$current_idx === (int)$idx && $current_dir === 'desc') ? 'asc' : 'desc';
    return '?' . htmlspecialchars(http_build_query($qs), ENT_QUOTES, 'UTF-8');
}

function dashboard_sort_arrow($idx, $current_idx, $current_dir) {
    if ((int)$idx !== (int)$current_idx) return '⇅';
    return $current_dir === 'desc' ? '↓' : '↑';
}



/*
|--------------------------------------------------------------------------
| TOTALXPEDIENT - Parche HIC-Fallback v1.0 global + TOP/BOTTOM
|--------------------------------------------------------------------------
|
| Alcance:
|   - Global para KPIs, scope jerárquico, cumplimiento inferior, evolución, ARPU, mix y georreferencia.
|   - TOP/BOTTOM ya usan el mismo helper HIC, conservando HC vigente como denominador.
|
| Objetivo:
|   Unificar ventas/instalaciones históricas cuando un colaborador cambió
|   de número de talento o se conserva compatibilidad por id_posicion.
|
| Diseño defensivo:
|   El parche detecta columnas disponibles en historial_identidad_colaborador.
|   Si la tabla no existe o no contiene datos compatibles, regresa el folio
|   original y el dashboard sigue funcionando igual que antes.
|--------------------------------------------------------------------------
*/
function tx_hic_cols_dashboard($conexion) {
    static $cache = null;
    if ($cache !== null) return $cache;

    $cache = ['existe'=>false, 'folio_cols'=>[], 'pos_cols'=>[]];
    if (!tx_tabla_existe_dashboard($conexion, 'historial_identidad_colaborador')) {
        return $cache;
    }

    $r = mysqli_query($conexion, "SHOW COLUMNS FROM historial_identidad_colaborador");
    if (!$r) return $cache;

    $cache['existe'] = true;
    while ($row = mysqli_fetch_assoc($r)) {
        $field = (string)($row['Field'] ?? '');
        $f = strtolower($field);

        // Columnas de número de talento / folio.
        if (
            strpos($f, 'talento') !== false ||
            strpos($f, 'folio') !== false ||
            $f === 'numero_empleado' ||
            $f === 'num_empleado'
        ) {
            $cache['folio_cols'][] = $field;
        }

        // Columnas de posición.
        if (strpos($f, 'posicion') !== false || strpos($f, 'posición') !== false) {
            $cache['pos_cols'][] = $field;
        }
    }

    $cache['folio_cols'] = array_values(array_unique($cache['folio_cols']));
    $cache['pos_cols'] = array_values(array_unique($cache['pos_cols']));
    return $cache;
}

function tx_hic_clean_folio_dashboard($folio) {
    $folio = trim((string)$folio);
    if ($folio === '') return '';
    if (stripos($folio, 'VACANTE') !== false) return '';
    return $folio;
}

function tx_hic_aliases_por_identidad_dashboard($conexion, $identidades) {
    /*
     * Entrada:
     *   [ key => ['folio'=>'...', 'id_posicion'=>'...'] ]
     * Salida:
     *   [ key => ['folio_actual', 'folio_historico_1', ...] ]
     */
    $out = [];
    foreach ($identidades as $key => $id) {
        $folio = tx_hic_clean_folio_dashboard($id['folio'] ?? '');
        $out[$key] = $folio !== '' ? [$folio] : [];
    }

    $cfg = tx_hic_cols_dashboard($conexion);
    if (!$cfg['existe'] || (empty($cfg['folio_cols']) && empty($cfg['pos_cols']))) {
        return $out;
    }

    foreach ($identidades as $key => $id) {
        $folio = tx_hic_clean_folio_dashboard($id['folio'] ?? '');
        $pos = trim((string)($id['id_posicion'] ?? ''));
        $where = [];

        if ($folio !== '' && !empty($cfg['folio_cols'])) {
            $folio_esc = mysqli_real_escape_string($conexion, $folio);
            foreach ($cfg['folio_cols'] as $col) {
                $col_sql = "`" . str_replace("`", "", $col) . "`";
                $where[] = "UPPER(TRIM(COALESCE($col_sql,''))) = UPPER('$folio_esc')";
            }
        }

        if ($pos !== '' && !empty($cfg['pos_cols'])) {
            $pos_esc = mysqli_real_escape_string($conexion, $pos);
            foreach ($cfg['pos_cols'] as $col) {
                $col_sql = "`" . str_replace("`", "", $col) . "`";
                $where[] = "UPPER(TRIM(COALESCE($col_sql,''))) = UPPER('$pos_esc')";
            }
        }

        if (empty($where)) continue;

        $cols = array_values(array_unique(array_merge($cfg['folio_cols'], $cfg['pos_cols'])));
        $select_cols = implode(', ', array_map(function($c) {
            return "`" . str_replace("`", "", $c) . "`";
        }, $cols));

        $sql = "SELECT $select_cols FROM historial_identidad_colaborador WHERE " . implode(' OR ', $where);
        $r = mysqli_query($conexion, $sql);
        while ($r && $row = mysqli_fetch_assoc($r)) {
            foreach ($cfg['folio_cols'] as $col) {
                $alias = tx_hic_clean_folio_dashboard($row[$col] ?? '');
                if ($alias !== '') $out[$key][] = $alias;
            }
        }

        $out[$key] = array_values(array_unique(array_filter($out[$key], function($v) {
            return tx_hic_clean_folio_dashboard($v) !== '';
        })));
    }

    return $out;
}

function tx_hic_aliases_folios_dashboard($conexion, $folios, $posiciones = []) {
    $identidades = [];
    foreach (array_values($folios) as $i => $folio) {
        $identidades[$i] = [
            'folio' => $folio,
            'id_posicion' => $posiciones[$i] ?? ''
        ];
    }
    $aliases = tx_hic_aliases_por_identidad_dashboard($conexion, $identidades);
    $out = [];
    foreach ($aliases as $arr) {
        foreach ($arr as $folio_alias) {
            $folio_alias = tx_hic_clean_folio_dashboard($folio_alias);
            if ($folio_alias !== '') $out[] = $folio_alias;
        }
    }
    return array_values(array_unique($out));
}

function tx_hic_aliases_posiciones_dashboard($conexion, $posiciones) {
    /*
    |--------------------------------------------------------------------------
    | TOTALXPEDIENT - HIC-Fallback de posiciones
    |--------------------------------------------------------------------------
    | Devuelve id_posicion anterior/nueva equivalentes desde
    | historial_identidad_colaborador. Se usa para reconstruir jerarquía por
    | posicion_lr, no para contar HC.
    |--------------------------------------------------------------------------
    */
    $out = [];
    $posiciones = array_values(array_filter(array_unique(array_map('trim', array_map('strval', $posiciones))), function($v) {
        return $v !== '';
    }));
    if (empty($posiciones)) return [];

    foreach ($posiciones as $p) $out[] = $p;

    $cfg = tx_hic_cols_dashboard($conexion);
    if (!$cfg['existe'] || empty($cfg['pos_cols'])) {
        return array_values(array_unique($out));
    }

    foreach ($posiciones as $pos) {
        $pos_esc = mysqli_real_escape_string($conexion, $pos);
        $where = [];
        foreach ($cfg['pos_cols'] as $col) {
            $col_sql = "`" . str_replace("`", "", $col) . "`";
            $where[] = "UPPER(TRIM(COALESCE($col_sql,''))) = UPPER('$pos_esc')";
        }
        if (empty($where)) continue;

        $select_cols = implode(', ', array_map(function($c) {
            return "`" . str_replace("`", "", $c) . "`";
        }, $cfg['pos_cols']));

        $sql = "SELECT $select_cols FROM historial_identidad_colaborador WHERE " . implode(' OR ', $where);
        $r = mysqli_query($conexion, $sql);
        while ($r && $row = mysqli_fetch_assoc($r)) {
            foreach ($cfg['pos_cols'] as $col) {
                $alias = trim((string)($row[$col] ?? ''));
                if ($alias !== '') $out[] = $alias;
            }
        }
    }

    return array_values(array_unique($out));
}


function tx_hic_folios_por_posiciones_dashboard($conexion, $posiciones_ids) {
    /*
    |--------------------------------------------------------------------------
    | TOTALXPEDIENT - HIC-Fallback por id_posicion
    |--------------------------------------------------------------------------
    | Recupera los folios vigentes de HC y agrega folios históricos usando
    | numero_talento_gs + id_posicion. Este punto corrige los casos donde el
    | cambio de nominera conserva la posición, pero el folio vigente no empata
    | por sí solo contra instalaciones históricas.
    |
    | Importante:
    |   Sólo se usa para sumar ventas/instalaciones por folio.
    |   El HC activo se sigue calculando por id_posicion vigente.
    |--------------------------------------------------------------------------
    */
    $folios = [];
    if (empty($posiciones_ids)) return $folios;

    // HIC-Fallback v1.0: ampliar posiciones antes de leer HC.
    // Si un vendedor aún reporta a una posición histórica del Coach, se incluye.
    $posiciones_ids = tx_hic_aliases_posiciones_dashboard($conexion, $posiciones_ids);

    $ids_sql = tx_sql_in_escaped($conexion, $posiciones_ids);
    $sql = "
        SELECT DISTINCT
            numero_talento_gs AS folio,
            id_posicion
        FROM hc
        WHERE id_posicion IN ($ids_sql)
          AND numero_talento_gs IS NOT NULL
          AND numero_talento_gs <> ''
          AND numero_talento_gs NOT LIKE '%VACANTE%'
    ";
    $res = mysqli_query($conexion, $sql);

    $identidades = [];
    while ($res && $row = mysqli_fetch_assoc($res)) {
        $folio = tx_hic_clean_folio_dashboard($row['folio'] ?? '');
        $pos = trim((string)($row['id_posicion'] ?? ''));
        if ($folio === '' && $pos === '') continue;

        $key = $pos !== '' ? $pos . '|' . $folio : $folio;
        $identidades[$key] = [
            'folio' => $folio,
            'id_posicion' => $pos
        ];
    }

    if (empty($identidades)) return [];

    $aliases = tx_hic_aliases_por_identidad_dashboard($conexion, $identidades);
    foreach ($aliases as $arr) {
        foreach ($arr as $folio_alias) {
            $folio_alias = tx_hic_clean_folio_dashboard($folio_alias);
            if ($folio_alias !== '') $folios[] = $folio_alias;
        }
    }

    return array_values(array_unique($folios));
}



// ── TOP REGIONAL PRODUCTIVIDAD VENDEDORES ───────────────────────────────────
// Estas tablas son regionales y se muestran a todos los niveles para incentivar
// mejora y permanencia. No dependen del scope jerárquico del tablero actual.
function tx_get_vendedores_regional_dashboard($conexion, $semana, $anio, $puestos_comerciales) {
    /*
    |--------------------------------------------------------------------------
    | TOTALXPEDIENT - TOP REGIONAL PRODUCTIVIDAD
    |--------------------------------------------------------------------------
    |
    | Regla de visualización:
    |   Este ranking se muestra a todos los niveles como referencia regional.
    |
    | Fuente HC:
    |   Se toma la plantilla comercial activa de la última semana cargada en HC.
    |
    | Jerarquía:
    |   Vendedor -> Coach -> Líder -> Director Distrital.
    |
    | Se resuelve con self-joins sobre hc usando:
    |   vendedor.posicion_lr = coach.id_posicion
    |   coach.posicion_lr    = lider.id_posicion
    |   lider.posicion_lr    = director.id_posicion
    |
    | Fecha documentación: Junio 2026
    | Proyecto: TotalXpedient Dashboard Ejecutivo
    |--------------------------------------------------------------------------
    */

    $sql = "
        SELECT DISTINCT
            h.id_posicion AS id_posicion,
            h.numero_talento_gs AS folio,
            h.nombre_colaborador AS vendedor,
            h.distrito,
            COALESCE(
                NULLIF(TRIM(c.nombre_colaborador), ''),
                NULLIF(TRIM(c_nombre.nombre_colaborador), ''),
                NULLIF(TRIM(h.nombre_linea_reporte), ''),
                ''
            ) AS coach,
            COALESCE(
                NULLIF(TRIM(l.nombre_colaborador), ''),
                NULLIF(TRIM(l_nombre.nombre_colaborador), ''),
                ''
            ) AS lider,
            COALESCE(d.nombre_colaborador, '') AS director
        FROM hc h
        /*
         * FIX Coach vendedor:
         * 1) Match principal por posicion_lr -> id_posicion.
         * 2) Fallback por nombre_linea_reporte dentro de la misma semana/distrito.
         * Esto cubre vendedores cuya posicion_lr quedó desfasada tras una migración,
         * pero conservan correctamente el nombre del Coach en HC.
         */
        LEFT JOIN hc c
            ON c.id_posicion = h.posicion_lr
           AND c.semana = h.semana
           AND c.anio = h.anio
        LEFT JOIN hc c_nombre
            ON UPPER(TRIM(c_nombre.nombre_colaborador)) = UPPER(TRIM(h.nombre_linea_reporte))
           AND c_nombre.distrito = h.distrito
           AND c_nombre.semana = h.semana
           AND c_nombre.anio = h.anio
           AND c_nombre.numero_talento_gs NOT LIKE '%VACANTE%'
           AND UPPER(TRIM(COALESCE(c_nombre.nombre_colaborador,''))) <> 'VACANTE'
        LEFT JOIN hc l
            ON l.id_posicion = COALESCE(NULLIF(c.posicion_lr,''), NULLIF(c_nombre.posicion_lr,''))
           AND l.semana = h.semana
           AND l.anio = h.anio
        LEFT JOIN hc l_nombre
            ON UPPER(TRIM(l_nombre.nombre_colaborador)) = UPPER(TRIM(COALESCE(c.nombre_linea_reporte, c_nombre.nombre_linea_reporte)))
           AND l_nombre.distrito = h.distrito
           AND l_nombre.semana = h.semana
           AND l_nombre.anio = h.anio
           AND l_nombre.numero_talento_gs NOT LIKE '%VACANTE%'
           AND UPPER(TRIM(COALESCE(l_nombre.nombre_colaborador,''))) <> 'VACANTE'
        LEFT JOIN hc d
            ON d.id_posicion = l.posicion_lr
           AND d.semana = h.semana
           AND d.anio = h.anio
        WHERE h.semana=".(int)$semana."
          AND h.anio=".(int)$anio."
          AND h.numero_talento_gs NOT LIKE '%VACANTE%'
          AND h.numero_talento_gs <> ''
          AND UPPER(TRIM(COALESCE(h.nombre_colaborador,''))) <> 'VACANTE'
          AND h.posicion IN ($puestos_comerciales)
        ORDER BY h.distrito, h.nombre_colaborador
    ";

    $res = mysqli_query($conexion, $sql);
    $out = [];
    while ($res && $row = mysqli_fetch_assoc($res)) {
        $folio = trim((string)($row['folio'] ?? ''));
        if ($folio === '') continue;

        $out[$folio] = [
            'folio' => $folio,
            'id_posicion' => $row['id_posicion'] ?? '',
            'folios' => [$folio],
            'vendedor' => $row['vendedor'] ?? '',
            'distrito' => $row['distrito'] ?? '',
            'coach' => $row['coach'] ?? '',
            'instalaciones' => 0,
            'arpu' => 0,
            'productividad' => 0,
            'prod3m' => 0,
            'spark' => []
        ];
    }

    // Parche HIC-Fallback v1.0: agrega folios históricos equivalentes a cada vendedor.
    $identidades_hic = [];
    foreach ($out as $key => $v) {
        $identidades_hic[$key] = [
            'folio' => $v['folio'] ?? '',
            'id_posicion' => $v['id_posicion'] ?? ''
        ];
    }
    $aliases_hic = tx_hic_aliases_por_identidad_dashboard($conexion, $identidades_hic);
    foreach ($aliases_hic as $key => $aliases) {
        if (isset($out[$key])) {
            $out[$key]['folios'] = !empty($aliases) ? $aliases : [$out[$key]['folio']];
        }
    }

    return $out;
}

function tx_sparkline_vendedor_dashboard($conexion, $folio, $fecha_corte_timestamp) {
    // Mini tendencia: instalaciones de las últimas 6 semanas calendario.
    // Parche HIC-Fallback v1.0: $folio puede ser folio único o arreglo de folios equivalentes.
    $out = array_fill(0, 6, 0);
    $fecha_fin = date('Y-m-d', $fecha_corte_timestamp);
    $fecha_ini = date('Y-m-d', strtotime('-5 weeks', strtotime('monday this week', $fecha_corte_timestamp)));
    $folios = is_array($folio) ? $folio : [$folio];
    $folios = array_values(array_filter(array_unique($folios), function($f) {
        return tx_hic_clean_folio_dashboard($f) !== '';
    }));
    if (empty($folios)) return $out;
    $folios_sql = tx_sql_in_escaped($conexion, $folios);

    $sql = "
        SELECT YEARWEEK(fecha, 3) AS yw, COUNT(cuenta) AS total
        FROM instalaciones
        WHERE fecha BETWEEN '$fecha_ini' AND '$fecha_fin'
          AND folio_empleado IN ($folios_sql)
          AND origen_prospecto <> '-'
        GROUP BY YEARWEEK(fecha, 3)
        ORDER BY yw
    ";
    $res = mysqli_query($conexion, $sql);

    $keys = [];
    for ($i = 5; $i >= 0; $i--) {
        $ts = strtotime('-'.$i.' weeks', strtotime('monday this week', $fecha_corte_timestamp));
        $keys[] = date('oW', $ts);
    }
    $map = array_fill_keys($keys, 0);

    while ($res && $row = mysqli_fetch_assoc($res)) {
        $yw = (string)($row['yw'] ?? '');
        if (isset($map[$yw])) $map[$yw] = (int)($row['total'] ?? 0);
    }

    return array_values($map);
}

function tx_dias_habiles_ultimos_3_meses_dashboard($conexion, $fecha_corte_timestamp) {
    $dias = 0;
    for ($i = 3; $i >= 1; $i--) {
        $ts = strtotime("first day of -$i month", $fecha_corte_timestamp);
        $anio = (int)date('Y', $ts);
        $mes = (int)date('n', $ts);
        $ultimo = (int)date('t', $ts);
        $dias += tx_dias_habiles_rango_mes($conexion, $anio, $mes, 1, $ultimo);
    }
    return max(1, (int)$dias);
}

function tx_build_top_regional_productividad_dashboard($conexion, $vendedores, $mes, $anio, $cond_dia_fecha, $dias_productividad, $fecha_corte_timestamp) {
    if (empty($vendedores)) return [[], []];

    // Parche HIC-Fallback v1.0: cada vendedor puede tener folios históricos equivalentes.
    $folio_to_key = [];
    $folios = [];
    foreach ($vendedores as $key => $v) {
        $aliases = $v['folios'] ?? [$key];
        foreach ($aliases as $alias) {
            $alias = tx_hic_clean_folio_dashboard($alias);
            if ($alias === '') continue;
            $folios[] = $alias;
            if (!isset($folio_to_key[$alias])) $folio_to_key[$alias] = $key;
        }
    }
    $folios = array_values(array_unique($folios));
    if (empty($folios)) return [[], []];
    $folios_sql = tx_sql_in_escaped($conexion, $folios);

    // Desempeño del rango seleccionado.
    $sql = "
        SELECT
            folio_empleado AS folio,
            COUNT(cuenta) AS instalaciones,
            COALESCE(SUM(precio_pronto_pago),0) AS ingreso,
            SUM(CASE WHEN precio_pronto_pago > 0 THEN 1 ELSE 0 END) AS inst_arpu
        FROM instalaciones
        WHERE " . tx_dashboard_where_fecha('fecha') . "
          AND origen_prospecto <> '-'
          AND folio_empleado IN ($folios_sql)
        GROUP BY folio_empleado
    ";
    $res = mysqli_query($conexion, $sql);
    while ($res && $row = mysqli_fetch_assoc($res)) {
        $folio = tx_hic_clean_folio_dashboard($row['folio'] ?? '');
        $key = $folio_to_key[$folio] ?? '';
        if ($key === '' || !isset($vendedores[$key])) continue;

        $inst = (int)($row['instalaciones'] ?? 0);
        $ingreso = (float)($row['ingreso'] ?? 0);
        $inst_arpu = (int)($row['inst_arpu'] ?? 0);

        $vendedores[$key]['instalaciones'] += $inst;
        $vendedores[$key]['ingreso_hic'] = (float)($vendedores[$key]['ingreso_hic'] ?? 0) + $ingreso;
        $vendedores[$key]['inst_arpu_hic'] = (int)($vendedores[$key]['inst_arpu_hic'] ?? 0) + $inst_arpu;
        $vendedores[$key]['productividad'] = $dias_productividad > 0 ? round($vendedores[$key]['instalaciones'] / $dias_productividad, 2) : 0;
        $vendedores[$key]['arpu'] = ((int)$vendedores[$key]['inst_arpu_hic'] > 0) ? round(((float)$vendedores[$key]['ingreso_hic']) / ((int)$vendedores[$key]['inst_arpu_hic']), 2) : 0;
    }

    // Productividad 3M: instalaciones de los 3 meses completos anteriores / días hábiles de esos 3 meses.
    $fecha_ini_3m = date('Y-m-01', strtotime('first day of -3 month', $fecha_corte_timestamp));
    $fecha_fin_3m = date('Y-m-t', strtotime('last day of -1 month', $fecha_corte_timestamp));
    $dias_3m = tx_dias_habiles_ultimos_3_meses_dashboard($conexion, $fecha_corte_timestamp);

    $sql3 = "
        SELECT
            folio_empleado AS folio,
            COUNT(cuenta) AS instalaciones_3m
        FROM instalaciones
        WHERE fecha BETWEEN '$fecha_ini_3m' AND '$fecha_fin_3m'
          AND origen_prospecto <> '-'
          AND folio_empleado IN ($folios_sql)
        GROUP BY folio_empleado
    ";
    $res3 = mysqli_query($conexion, $sql3);
    while ($res3 && $row = mysqli_fetch_assoc($res3)) {
        $folio = tx_hic_clean_folio_dashboard($row['folio'] ?? '');
        $key = $folio_to_key[$folio] ?? '';
        if ($key === '' || !isset($vendedores[$key])) continue;

        $inst3m = (int)($row['instalaciones_3m'] ?? 0);
        $vendedores[$key]['inst3m_hic'] = (int)($vendedores[$key]['inst3m_hic'] ?? 0) + $inst3m;
        $vendedores[$key]['prod3m'] = $dias_3m > 0 ? round(((int)$vendedores[$key]['inst3m_hic']) / $dias_3m, 2) : 0;
    }

    foreach ($vendedores as $folio => &$v) {
        $v['spark'] = tx_sparkline_vendedor_dashboard($conexion, $v['folios'] ?? [$folio], $fecha_corte_timestamp);
    }
    unset($v);

    $lista = array_values(array_filter($vendedores, function($r) {
        return strtoupper(trim((string)($r['vendedor'] ?? ''))) !== 'VACANTE';
    }));

    $top = $lista;
    usort($top, function($a, $b) {
        if ($a['productividad'] == $b['productividad']) return $b['instalaciones'] <=> $a['instalaciones'];
        return $b['productividad'] <=> $a['productividad'];
    });
    $top = array_slice($top, 0, 10);

    // TOP OFFENDER:
    // Prioridad: vendedores con 0 instalaciones en el rango seleccionado.
    // Entre ellos, ordenar por productividad 3M más baja para evitar sesgo alfabético por distrito.
    $off_zero = array_values(array_filter($lista, function($r) {
        return (int)($r['instalaciones'] ?? 0) === 0;
    }));
    usort($off_zero, function($a, $b) {
        if ($a['prod3m'] == $b['prod3m']) {
            return strcmp((string)$a['vendedor'], (string)$b['vendedor']);
        }
        return $a['prod3m'] <=> $b['prod3m'];
    });

    $off = array_slice($off_zero, 0, 10);

    // Si no hay suficientes ceros, completar con los de menor productividad actual.
    if (count($off) < 10) {
        $ya = array_column($off, 'folio');
        $resto = array_values(array_filter($lista, function($r) use ($ya) {
            return !in_array($r['folio'], $ya, true);
        }));
        usort($resto, function($a, $b) {
            if ($a['productividad'] == $b['productividad']) return $a['prod3m'] <=> $b['prod3m'];
            return $a['productividad'] <=> $b['productividad'];
        });
        $off = array_merge($off, array_slice($resto, 0, 10 - count($off)));
    }

    return [$top, $off];
}


/** Antigüedad de la plaza HC a la fecha del corte, en meses completos. */
function tx_antiguedad_meses_hc_index(?string $fechaAlta, string $corte): ?int {
    $fechaAlta = trim((string)$fechaAlta);
    if ($fechaAlta === '' || $fechaAlta === '0000-00-00') return null;
    $alta = DateTimeImmutable::createFromFormat('!Y-m-d', $fechaAlta);
    $fin = DateTimeImmutable::createFromFormat('!Y-m-d', $corte);
    if (!$alta || !$fin || $alta->format('Y-m-d') !== $fechaAlta || $alta > $fin) return null;
    $dif = $alta->diff($fin);
    return ((int)$dif->y * 12) + (int)$dif->m;
}

/**
 * Elegibilidad de antigüedad EXCLUSIVA DEL BOTTOM Regional Vendedor:
 * mayor de 3 meses calendario al cierre del rango. No basta con truncar
 * meses: 3 meses y 1 día puede mostrarse como "3m" y SÍ cumple >3 meses.
 * Sin fecha de alta HC verificable => se excluye SOLO del BOTTOM.
 * TOP Regional Vendedor admite nuevos ingresos, sin importar antigüedad,
 * siempre que Motor HC determine una productividad válida; el TOP NO filtra STANDBY.
 * No modifica la antigüedad presentada ni la clasificación de Coaches.
 */
function tx_vendedor_mayor_3m_hc_index(?string $fechaAlta, string $corte): bool {
    $fechaAlta = trim((string)$fechaAlta);
    $alta = DateTimeImmutable::createFromFormat('!Y-m-d', $fechaAlta);
    $fin = DateTimeImmutable::createFromFormat('!Y-m-d', $corte);
    if (!$alta || !$fin || $alta->format('Y-m-d') !== $fechaAlta
        || $fin->format('Y-m-d') !== $corte || $alta > $fin) return false;
    $dif = $alta->diff($fin);
    $meses = ((int)$dif->y * 12) + (int)$dif->m;
    return $meses > 3 || ($meses === 3 && (int)$dif->d > 0);
}

/** Etiqueta legible para la misma antigüedad en coaches y vendedores. */
function tx_antiguedad_texto_hc_index(?int $meses, bool $compacto = false): string {
    if ($meses === null || $meses < 0) return '—';
    $anios = intdiv($meses, 12);
    $resto = $meses % 12;
    if ($compacto) return $anios > 0 ? $anios.'a '.$resto.'m' : $resto.'m';
    return $anios > 0 ? $anios.' años '.$resto.' meses' : $resto.' meses';
}

// ── TOP REGIONAL PRODUCTIVIDAD COACHES ──────────────────────────────────────
// Se muestra antes del Top de vendedores y es regional para todos los niveles.
// Productividad Coach = instalaciones HC / jornadas-persona disponibles (STANDBY).
// ── TOP/BOTTOM COACHES · FUENTE MOTOR HC v0.6.2 ─────────────────────────────
// La atribución de cada cuenta procede del HC histórico por semana del evento.
// NO se reconstruye el vendedor→coach con nombres de instalaciones o folios
// de la foto vigente. El HC activo se toma de la última foto <= fecha de corte.
// Así el numerador es el mismo universo certificado que Ranking Productividad.

/** Clave de nombre solo para fallback HC de líder autorreferenciado. */
function tx_coach_nombre_clave_hc_staging(string $nombre): string {
    $nombre = RankingAtribucionServiceV06::norm($nombre);
    $partes = array_values(array_filter(preg_split('/\s+/u', $nombre) ?: []));
    sort($partes, SORT_STRING);
    return implode(' ', $partes);
}

/**
 * Catálogo regional de coaches y HC activo de la foto vigente AL CORTE.
 * El nombre y el líder proceden exclusivamente de HC, nunca de instalaciones.
 * El HC usa personas distintas (con HIC verificable), no cantidad de aliases.
 * Cada coach queda identificado como DISTRITO_CANONICO|ID_POSICION.
 */
function tx_coaches_foto_motor_hc_staging(RankingAtribucionServiceV06 $motor, string $inicio, string $fin, array $standby): array {
    // Fuente única HC/HIC y misma fotografía/resumen utilizados por Ranking Productividad.
    $catalogo=$motor->catalogoLideres($inicio,$fin);
    $hic=RankingAtribucionServiceV06::resolverEquivalenciasHic($motor->cargarHic());
    $foto=$motor->construirFotoProductividad($inicio,$fin,$catalogo,$hic['canonicos'],$standby);
    $coaches=[];
    foreach ($foto['coaches'] as $key=>$c) {
        $lider=(string)$c['lider_id'];
        $id=(string)$c['id'];
        $d=explode('|',$lider,2)[0];
        $nombre=trim((string)($c['nombre']??''));
        // Una plaza Coach VACANTE sigue siendo una estructura válida si conserva
        // vendedores/eventos certificados. No descartarla: Ranking Productividad
        // la representa como "PLAZA {id_posicion}".
        if ($id==='') continue;
        $coachLabel=($nombre==='' || strtoupper($nombre)==='VACANTE') ? 'PLAZA '.$id : $nombre;
        $coaches[$d.'|'.$id]=[
            'id_posicion'=>$id,'coach'=>$coachLabel,'distrito'=>$d,
            'lider'=>(string)($catalogo[$lider]['nombre']??'VACANTE'),'lider_id'=>$lider,
            'hc_activo'=>0,'jornadas_operativas'=>0,'dias_standby'=>0,
            'antiguedad_meses'=>null,'antiguedad_con_fecha'=>0,'antiguedad_ocupados'=>0,
            'instalaciones'=>0,'productividad'=>null,'arpu'=>0.0,
            'spark'=>array_fill(0,6,0),'_ingreso_neto'=>0.0,'_arpu_cuentas'=>0,
        ];
    }
    return ['coaches'=>$coaches,'foto'=>$foto];
}

/**
 * TalIA — Piso mínimo TOP Five Coaches.
 * 150 instalaciones por mes natural, prorrateadas por días CALENDARIO
 * inclusivos. Un período que cruza meses suma sus componentes, y el
 * redondeo se realiza UNA sola vez al final (hacia arriba).
 * Ejemplo: 26-30 Sep + 01-05 Oct = ceil(150*5/30 + 150*5/31) = 50.
 * Esta regla solo determina elegibilidad del TOP; NO modifica PROD ni BOTTOM.
 */
function tx_piso_volumen_top_coaches_dashboard(string $fecha_inicio, string $fecha_fin, int $piso_mensual = 150): int {
    $inicio = DateTimeImmutable::createFromFormat('!Y-m-d', $fecha_inicio);
    $fin = DateTimeImmutable::createFromFormat('!Y-m-d', $fecha_fin);
    if (!$inicio || !$fin || $inicio->format('Y-m-d') !== $fecha_inicio
        || $fin->format('Y-m-d') !== $fecha_fin || $inicio > $fin || $piso_mensual < 0) {
        throw new InvalidArgumentException('TOP Coaches: rango de fechas o piso mensual inválido');
    }

    $piso_prorrateado = 0.0;
    for ($mes = $inicio->modify('first day of this month'); $mes <= $fin; $mes = $mes->modify('first day of next month')) {
        $ultimo_dia = $mes->modify('last day of this month');
        $desde = $inicio > $mes ? $inicio : $mes;
        $hasta = $fin < $ultimo_dia ? $fin : $ultimo_dia;
        $dias_inclusivos = (int)$desde->diff($hasta)->days + 1;
        $dias_del_mes = (int)$mes->format('t');
        $piso_prorrateado += $piso_mensual * $dias_inclusivos / $dias_del_mes;
    }
    // Evitar que errores minúsculos de coma flotante eleven un piso entero exacto.
    return (int)ceil($piso_prorrateado - 1e-9);
}

/** Piso de 150/mes con selección discontinua semanal (un único redondeo). */
function tx_piso_volumen_top_coaches_fechas_dashboard(string $desde,string $hasta,array $diasISO): int {
    $d=new DateTimeImmutable($desde);$end=new DateTimeImmutable($hasta);$total=0.0;
    while($d<=$end){
        if(in_array((int)$d->format('N'),$diasISO,true)) $total+=150.0/(int)$d->format('t');
        $d=$d->modify('+1 day');
    }
    return (int)ceil($total-1e-9);
}

/**
 * Calcula ambos cuadros sobre EXACTAMENTE las cuentas certificadas de Motor HC.
 * TOP mantiene el piso prorrateado (150/mes); BOTTOM no aplica filtro de piso.
 * Reutiliza el cálculo HC ya disponible en INDEX si cubre la ventana necesaria.
 */
function tx_build_coaches_motor_hc_staging(
    mysqli $conexion, RankingAtribucionServiceV06 $motor,
    string $desde, string $hasta, int $diasHabiles,
    ?array $respuestaAnterior = null, ?string $respuestaDesde = null, array $diasIso = []
): array {
    $fechaCorte = new DateTimeImmutable($hasta);
    $lunesActual = $fechaCorte->modify('monday this week');
    $inicioSpark = $lunesActual->modify('-5 weeks')->format('Y-m-d');
    $mesesVerificados = false;
    if ($respuestaAnterior !== null && $respuestaDesde !== null && $respuestaDesde <= $inicioSpark
        && !empty($respuestaAnterior['conciliacion_comercial']['verificada'])) {
        $respuesta = $respuestaAnterior;
        $mesesVerificados = true;
    } else {
        $fechaInicioMotor = min($desde, $inicioSpark);
        $respuesta = $motor->obtenerInstalacionesJerarquia($fechaInicioMotor, $hasta);
    }
    if (empty($respuesta['conciliacion_comercial']['verificada'])) {
        throw new RuntimeException('TOP/BOTTOM Coaches: conciliación Motor HC no verificada');
    }
    // La respuesta ampliada puede abarcar 6 semanas, pero la foto STANDBY
    // debe cubrir EXCLUSIVAMENTE el corte solicitado, igual que en Ranking.
    $hicCorte=RankingAtribucionServiceV06::resolverEquivalenciasHic($motor->cargarHic());
    $standbyCorte=$motor->cargarStandby($desde,$hasta,$diasIso,$hicCorte['canonicos']);
    $paqueteFoto=tx_coaches_foto_motor_hc_staging($motor,$desde,$hasta,$standbyCorte);
    $coaches=$paqueteFoto['coaches'];
    $fotoProductiva=$paqueteFoto['foto'];

    $clavesSemana = [];
    for ($i = 5; $i >= 0; --$i) {
        $fecha = $lunesActual->modify('-'.$i.' weeks');
        $clavesSemana[$fecha->format('oW')] = count($clavesSemana);
    }

    $eventosPeriodo = []; $claveGrupoCoach = []; $sinPlaza = 0;
    foreach (($respuesta['cuentas'] ?? []) as $evento) {
        $fecha = substr((string)($evento['fecha'] ?? ''), 0, 10);
        if ($fecha < $inicioSpark || $fecha > $hasta) {
            if ($fecha < $desde || $fecha > $hasta) continue;
        }
        $lider = (string)($evento['lider_id'] ?? '');
        $idCoach = trim((string)($evento['coach_id'] ?? ''));
        if ($lider === '' || $idCoach === '') continue;
        $d = explode('|', $lider, 2)[0];
        $clave = $d.'|'.$idCoach;
        if (!isset($coaches[$clave])) { if ($fecha >= $desde && $fecha <= $hasta) ++$sinPlaza; continue; }
        $fechaISO = new DateTimeImmutable($fecha);
        $semana = $fechaISO->format('oW');
        if (isset($clavesSemana[$semana])) {
            $coaches[$clave]['spark'][$clavesSemana[$semana]]++;
        }
        if ($fecha >= $desde && $fecha <= $hasta && (!$diasIso || in_array((int)$fechaISO->format('N'), $diasIso, true))) {
            $coaches[$clave]['instalaciones']++;
            $eventosPeriodo[] = $evento;
            $grupo = $lider.'|'.$idCoach.'|'.(string)($evento['vendedor_id'] ?? '');
            if (isset($claveGrupoCoach[$grupo]) && $claveGrupoCoach[$grupo] !== $clave) {
                throw new LogicException('Motor HC: agrupación comercial de Coach inconsistente');
            }
            $claveGrupoCoach[$grupo] = $clave;
        }
    }

    // Precio lista sin IVA del Motor Comercial, sobre LAS MISMAS cuentas HC.
    $detalles=[];
    if ($eventosPeriodo) {
        require_once __DIR__.'/includes/motor_comercial.php';
        if (!class_exists('MotorComercial')) throw new RuntimeException('Motor Comercial no disponible para ARPU Coach');
        $motorComercial = new MotorComercial($conexion);
        $detalles = $motorComercial->resumirVendedores($eventosPeriodo, $desde, $hasta);
        $acumuladas = 0;
        foreach ($detalles as $grupo => $detalle) {
            $clave = $claveGrupoCoach[$grupo] ?? null;
            if ($clave === null || !isset($coaches[$clave])) throw new LogicException('Grupo HC del Coach sin correspondencia');
            $coaches[$clave]['_ingreso_neto'] += (float)($detalle['arpu_ingreso_neto'] ?? 0);
            $coaches[$clave]['_arpu_cuentas'] += (int)($detalle['arpu_cuentas'] ?? 0);
            $acumuladas += (int)($detalle['total'] ?? 0);
        }
        if ($acumuladas !== count($eventosPeriodo)) throw new LogicException('TOP/BOTTOM Coaches: Motor Comercial no concilia con Motor HC');
    }

    foreach ($coaches as &$coach) {
        $ins = (int)$coach['instalaciones'];
        $liderId=(string)$coach['lider_id'];
        $coachId=(string)$coach['id_posicion'];
        $resumen=RankingAtribucionServiceV06::resumenEquipoProductividad(
            $fotoProductiva,$liderId,$coachId,$eventosPeriodo,$hasta
        );
        $prod=RankingAtribucionServiceV06::productividadEquipo($ins,$resumen);
        $coach['hc_activo']=$prod['hc_activo'];
        $coach['jornadas_operativas']=$prod['jornadas_operativas'];
        $coach['dias_standby']=$prod['dias_standby'];
        // Edad promedio de vendedores ocupados del equipo, sin consultas adicionales.
        $coach['antiguedad_meses']=$resumen['antiguedad_promedio_meses'];
        $coach['antiguedad_con_fecha']=(int)$resumen['antiguedad_con_fecha'];
        $coach['antiguedad_ocupados']=(int)$resumen['antiguedad_ocupados'];
        $coach['productividad']=$prod['productividad'];
        $coach['arpu'] = (int)$coach['_arpu_cuentas'] > 0
            ? round($coach['_ingreso_neto'] / $coach['_arpu_cuentas'], 2) : 0.0;
        unset($coach['_arpu_cuentas'], $coach['_ingreso_neto']);
    }
    unset($coach);

    $lista = array_values($coaches);
    $piso = $diasIso ? tx_piso_volumen_top_coaches_fechas_dashboard($desde, $hasta, $diasIso) : tx_piso_volumen_top_coaches_dashboard($desde, $hasta);
    $top = array_values(array_filter($lista, static fn($c)=>(int)$c['instalaciones'] >= $piso && $c['productividad'] !== null));
    usort($top, static function($a,$b) {
        $r = $b['productividad'] <=> $a['productividad'];
        if ($r !== 0) return $r;
        $r = $b['instalaciones'] <=> $a['instalaciones'];
        if ($r !== 0) return $r;
        $r = (float)$b['arpu'] <=> (float)$a['arpu'];
        return $r !== 0 ? $r : strcmp((string)$a['coach'], (string)$b['coach']);
    });
    $bottom = array_values(array_filter($lista, static fn($c)=>$c['productividad'] !== null));
    usort($bottom, static function($a,$b) {
        $r = $a['productividad'] <=> $b['productividad'];
        if ($r !== 0) return $r;
        $r = $a['instalaciones'] <=> $b['instalaciones'];
        if ($r !== 0) return $r;
        $r = (float)$a['arpu'] <=> (float)$b['arpu'];
        return $r !== 0 ? $r : strcmp((string)$a['coach'], (string)$b['coach']);
    });
    return [array_slice($top,0,5), array_slice($bottom,0,5),
        ['coaches'=>count($coaches),'certificadas'=>count($eventosPeriodo),
         'sin_coach_foto'=>$sinPlaza, 'hc_reutilizado'=>$mesesVerificados],
        ['foto'=>$fotoProductiva,'cuentas_periodo'=>$eventosPeriodo,
         'cuentas_historicas'=>$respuesta['cuentas']??[],'arpu_grupos'=>$detalles,
         'desde'=>$desde,'hasta'=>$hasta,'dias_iso'=>$diasIso,
         'fecha_inicio_historia'=>($mesesVerificados ? $respuestaDesde : min($desde,$inicioSpark))]];
}

/**
 * TOP/BOTTOM Vendedores — idénticas cuentas y disponibilidades que Motor HC.
 * TOP: volumen DESC, productividad DESC, ARPU DESC.
 * BOTTOM: volumen ASC, productividad ASC, ARPU ASC (incluye ceros).
 * La productividad publicada NUNCA se reconstruye por folio bruto ni HC*días.
 * Elegibilidad ejecutiva, sin alterar Motor HC ni rankings:
 * - TOP: sin filtro de antigüedad NI porcentaje STANDBY. Reconoce el
 *        volumen excepcional también de nuevos ingresos o colaboradores
 *        con STANDBY >40%, siempre que Motor HC certifique productividad.
 * - BOTTOM: antigüedad estrictamente > 3 meses (HC.fecha_alta verificable)
 *           Y STANDBY total <= 40% del rango (Motor HC).
 * - AMBOS: productividad no nula calculada por Motor HC, sin recalcular jornadas.
 * - Sin fecha de alta válida: puede entrar al TOP, NUNCA al BOTTOM.
 */
function tx_build_vendedores_regional_hc_dashboard(
    mysqli $conexion, RankingAtribucionServiceV06 $motor, array $ctx, int $fechaCorteTs
): array {
    $foto=$ctx['foto']??[];
    $cuentas=$ctx['cuentas_periodo']??[];
    $historia=$ctx['cuentas_historicas']??[];
    $arpu=$ctx['arpu_grupos']??[];
    $desde=(string)($ctx['desde']??'');
    $hasta=(string)($ctx['hasta']??'');
    $vend=[];
    // La fotografía es por plaza, la identidad es por persona (HIC).
    foreach (($foto['vendedores']??[]) as $claveCoach=>$plazas) {
        $liderCoach=explode('|',$claveCoach);
        $coachPos=(string)array_pop($liderCoach);
        $liderId=implode('|',$liderCoach);
        $d=explode('|',$liderId,2)[0];
        $coachNombre=trim((string)($foto['coaches'][$claveCoach]['nombre']??''));
        // Paridad visual con Ranking: si la posición Coach está vacante pero la
        // estructura conserva vendedores, mostrar la plaza en lugar de "VACANTE".
        if ($coachNombre==='' || strtoupper($coachNombre)==='VACANTE') $coachNombre='PLAZA '.$coachPos;
        foreach ($plazas as $seat) {
            if (!empty($seat['vacante']) || !empty($seat['es_vacante_status'])) continue;
            $persona=(string)($seat['persona']??'');
            if ($persona==='') continue;
            $clave=$liderId.'|'.$coachPos.'|'.$persona;
            if (isset($vend[$clave])) throw new LogicException('HC vendedor duplicado en misma estructura: '.$clave);
            $vend[$clave]=[
                'folio'=>$persona,'id_posicion'=>$seat['id_posicion']??'',
                'vendedor'=>$seat['nombre']??'VENDEDOR NO IDENTIFICADO',
                'distrito'=>$d,'coach'=>$coachNombre,'lider_id'=>$liderId,
                'coach_id'=>$coachPos,'instalaciones'=>0,'productividad'=>null,
                'jornadas_operativas'=>0,'dias_standby'=>0,
                'arpu'=>0.0,'spark'=>array_fill(0,6,0),
                'antiguedad_meses'=>tx_antiguedad_meses_hc_index($seat['fecha_alta']??null,$hasta),
                'cumple_antiguedad'=>tx_vendedor_mayor_3m_hc_index($seat['fecha_alta']??null,$hasta),
                '_seat'=>$seat,
            ];
        }
    }
    // Índice secundario por identidad HIC del vendedor. La llave estructural
    // Líder|Coach|Vendedor sigue siendo la primera opción; este índice SOLO se usa
    // cuando una promoción/movimiento jerárquico cambió Líder o Coach entre la
    // certificación del evento y la fotografía HC del corte.
    $vendPorPersona=[];
    foreach ($vend as $claveVend=>$vendedorFoto) {
        $personaFoto=(string)($vendedorFoto['folio']??'');
        if ($personaFoto!=='') $vendPorPersona[$personaFoto][]=$claveVend;
    }
    $resolverClaveVendedor=static function(string $liderId,string $coachId,string $persona) use (&$vend,$vendPorPersona): ?string {
        $exacta=$liderId.'|'.$coachId.'|'.$persona;
        if (isset($vend[$exacta])) return $exacta;
        if ($persona==='' || empty($vendPorPersona[$persona]) || count($vendPorPersona[$persona])!==1) return null;
        return (string)$vendPorPersona[$persona][0];
    };

    $lunes=(new DateTimeImmutable($hasta))->modify('monday this week');
    $weeks=[];
    for($i=5;$i>=0;--$i){$w=$lunes->modify('-'.$i.' weeks');$weeks[$w->format('oW')]=count($weeks);}
    $fueraFoto=0;
    $fallbackIdentidadHistoria=0;
    $fallbackIdentidadPeriodo=0;
    $fallbackIdentidadArpu=0;
    foreach ($historia as $ev) {
        $lid=(string)($ev['lider_id']??'');
        $c=(string)($ev['coach_id']??'');
        $p=(string)($ev['vendedor_id']??'');
        $exacta=$lid.'|'.$c.'|'.$p;
        $key=$resolverClaveVendedor($lid,$c,$p);
        if ($key===null) {
            if (($ev['fecha']??'') >= $desde && ($ev['fecha']??'') <= $hasta) $fueraFoto++;
            continue;
        }
        if ($key!==$exacta) ++$fallbackIdentidadHistoria;
        $f=(string)($ev['fecha']??'');
        $dt=new DateTimeImmutable($f);
        $sem=$dt->format('oW');
        if (isset($weeks[$sem])) $vend[$key]['spark'][$weeks[$sem]]++;
    }
    foreach ($cuentas as $ev) {
        $lid=(string)($ev['lider_id']??'');
        $c=(string)($ev['coach_id']??'');
        $p=(string)($ev['vendedor_id']??'');
        $exacta=$lid.'|'.$c.'|'.$p;
        $key=$resolverClaveVendedor($lid,$c,$p);
        if ($key===null) continue;
        if ($key!==$exacta) ++$fallbackIdentidadPeriodo;
        $vend[$key]['instalaciones']++;
    }

    // ARPU usa el mismo fallback de identidad para que una corrección de INS no deje
    // el desempate comercial en cero. Se agregan ingreso neto y cuentas válidas, no
    // promedios simples, cuando Motor Comercial entrega esos acumuladores.
    $arpuPorClave=[];
    foreach ($arpu as $grupo=>$com) {
        $partes=explode('|',(string)$grupo);
        $personaGrupo=(string)array_pop($partes);
        $coachGrupo=(string)array_pop($partes);
        $liderGrupo=implode('|',$partes);
        $keyArpu=$resolverClaveVendedor($liderGrupo,$coachGrupo,$personaGrupo);
        if ($keyArpu===null) continue;
        if ($keyArpu!==(string)$grupo) ++$fallbackIdentidadArpu;
        if (!isset($arpuPorClave[$keyArpu])) $arpuPorClave[$keyArpu]=['ingreso'=>0.0,'cuentas'=>0];
        if (array_key_exists('arpu_ingreso_neto',$com) && array_key_exists('arpu_cuentas',$com)) {
            $arpuPorClave[$keyArpu]['ingreso']+=(float)($com['arpu_ingreso_neto']??0);
            $arpuPorClave[$keyArpu]['cuentas']+=(int)($com['arpu_cuentas']??0);
        } else {
            $cuentasArpu=(int)($com['arpu_cuentas']??($com['total']??0));
            $arpuPorClave[$keyArpu]['ingreso']+=(float)($com['arpu']??0)*$cuentasArpu;
            $arpuPorClave[$keyArpu]['cuentas']+=$cuentasArpu;
        }
    }

    foreach ($vend as $key=>&$v) {
        $p=RankingAtribucionServiceV06::productividadVendedor((int)$v['instalaciones'],$v['_seat']);
        $v['jornadas_operativas']=$p['jornadas_operativas'];
        $v['dias_standby']=$p['dias_standby'];
        $v['productividad']=$p['productividad'];
        // Mismo dictamen del Motor HC que usa HC SIN INS: >40% STANDBY
        // excluye, 40% exacto NO excluye. Fuente exclusiva: hc_standby.
        $v['pct_standby']=(float)($p['disponibilidad']['pct_standby']??0.0);
        $v['cumple_standby']=(bool)($p['disponibilidad']['elegible_hc_sin_ins']??false);
        $arpuAcum=$arpuPorClave[$key]??null;
        $v['arpu']=($arpuAcum!==null && (int)$arpuAcum['cuentas']>0)
            ? round((float)$arpuAcum['ingreso']/(int)$arpuAcum['cuentas'],2) : 0.0;
        unset($v['_seat']);
    }
    unset($v);
    // El desempate histórico 3M deja de intervenir: ahora manda VOLUMEN del corte.
    // Al no necesitar 3M, eliminamos su SELECT y el reprocesamiento HIC adicional.
    // Filtros sólo de exhibición ejecutiva: no recalcular PROD ni cambiar cuentas,
    // HC SIN INS, fotografía de plantilla, ni Ranking Productividad.
    $excluidosAntiguedad=0; $excluidosStandby=0; $excluidosSinJornadas=0;
    foreach ($vend as $candidato) {
        if (empty($candidato['cumple_antiguedad'])) ++$excluidosAntiguedad;
        if (empty($candidato['cumple_standby'])) ++$excluidosStandby;
        if ($candidato['productividad']===null) ++$excluidosSinJornadas;
    }
    // TOP: SIN restricciones de antigüedad o STANDBY.
    // Solo se exige productividad CERTIFICADA por Motor HC (no nula).
    // BOTTOM: SI conserva antigüedad >3m y STANDBY <=40% del período.
    // Los universos se filtran de forma INDEPENDIENTE para evitar que las
    // restricciones del BOTTOM terminen limitando el reconocimiento TOP.
    $listaTop=array_values(array_filter($vend,static function($v): bool {
        return $v['productividad']!==null;
    }));
    $listaBottom=array_values(array_filter($vend,static function($v): bool {
        return $v['productividad']!==null
            && !empty($v['cumple_antiguedad'])
            && !empty($v['cumple_standby']);
    }));
    $top=$listaTop;
    usort($top,static function($a,$b) {
        return ((int)$b['instalaciones'] <=> (int)$a['instalaciones'])
            ?: ((float)$b['productividad'] <=> (float)$a['productividad'])
            ?: ((float)$b['arpu'] <=> (float)$a['arpu'])
            ?: strcmp((string)$a['vendedor'],(string)$b['vendedor'])
            ?: strcmp((string)$a['folio'],(string)$b['folio']);
    });
    $top=array_slice($top,0,10);
    $bottom=$listaBottom;
    usort($bottom,static function($a,$b) {
        return ((int)$a['instalaciones'] <=> (int)$b['instalaciones'])
            ?: ((float)$a['productividad'] <=> (float)$b['productividad'])
            ?: ((float)$a['arpu'] <=> (float)$b['arpu'])
            ?: strcmp((string)$a['vendedor'],(string)$b['vendedor'])
            ?: strcmp((string)$a['folio'],(string)$b['folio']);
    });
    $bottom=array_slice($bottom,0,10);
    return [$top,$bottom,[
        'vendedores'=>count($vend),
        'elegibles'=>count($listaBottom), // compatibilidad: universo elegible del BOTTOM
        'elegibles_top'=>count($listaTop),
        'elegibles_bottom'=>count($listaBottom),
        'excluidos_antiguedad'=>$excluidosAntiguedad, // aplica exclusivamente al BOTTOM
        'excluidos_standby'=>$excluidosStandby, // aplica exclusivamente al BOTTOM
        'excluidos_sin_jornadas'=>$excluidosSinJornadas,
        'fuera_foto'=>$fueraFoto,
        'fallback_identidad_historia'=>$fallbackIdentidadHistoria,
        'fallback_identidad_periodo'=>$fallbackIdentidadPeriodo,
        'fallback_identidad_arpu'=>$fallbackIdentidadArpu,
    ]];
}

// Días operativos del período: sólo referencia visual y cálculos heredados.
// La PRODUCTIVIDAD de las tarjetas Vendedor y Coach procede de Motor HC 0.6.9.
$dias_productividad_vendedor = tx_dias_habiles_rango_fechas(
    $conexion, $fecha_inicio_dashboard, $fecha_fin_dashboard
);
if ($dias_productividad_vendedor <= 0) $dias_productividad_vendedor = $dias_rango_dashboard;

// Productividad para días exactos elegidos: mismo criterio que Ranking Productividad.
if ($periodo === 'semanal') {
    $tx_habiles = [];
    foreach ($tx_fechas_seleccionadas as $f) {
        if ((int)date('N',strtotime($f)) !== 7) $tx_habiles[$f] = true;
    }
    if ($tx_habiles) {
        $fiSql=mysqli_real_escape_string($conexion,min(array_keys($tx_habiles)));
        $ffSql=mysqli_real_escape_string($conexion,max(array_keys($tx_habiles)));
        $festSql="SELECT fecha FROM dias_inhabiles WHERE activo=1 AND fecha BETWEEN '$fiSql' AND '$ffSql'";
        $festRes=mysqli_query($conexion,$festSql);
        while ($festRes && $feriado=mysqli_fetch_assoc($festRes)) unset($tx_habiles[$feriado['fecha']]);
    }
    $dias_productividad_vendedor=max(1,count($tx_habiles));
}

// TOP/BOTTOM COACHES: cuenta certificada con jerarquía por semana del evento.
// Se calcula REGIONAL para todos los perfiles, independiente del drill-down.
$tx_piso_min_top_coaches = $periodo === 'semanal'
    ? tx_piso_volumen_top_coaches_fechas_dashboard($fecha_inicio_dashboard,$fecha_fin_dashboard,$tx_dashboard_dias_iso)
    : tx_piso_volumen_top_coaches_dashboard($fecha_inicio_dashboard, $fecha_fin_dashboard);
$tx_dias_cal_top_coaches = $dias_rango_dashboard;
$top_productividad_coaches = [];
$top_offender_coaches = [];
$tx_coaches_motor_auditoria = [];
$tx_coaches_motor_error = null;
$tx_contexto_productividad = null;
try {
    require_once __DIR__.'/includes/motor_hc.php';
    if (!class_exists('RankingAtribucionServiceV06')) {
        throw new RuntimeException('La clase Motor HC no está disponible');
    }
    if (RankingAtribucionServiceV06::VERSION_PRODUCTIVIDAD !== '0.6.9-hc-productividad-jornadas') {
        throw new RuntimeException('INDEX requiere Motor HC Productividad 0.6.9');
    }
    $tx_motor_coaches = isset($tx_stg_motor_hc) && $tx_stg_motor_hc instanceof RankingAtribucionServiceV06
        ? $tx_stg_motor_hc : new RankingAtribucionServiceV06($conexion);
    $tx_respuesta_previa_coaches = isset($tx_stg_respuesta_hc) && is_array($tx_stg_respuesta_hc)
        ? $tx_stg_respuesta_hc : null;
    list($top_productividad_coaches, $top_offender_coaches, $tx_coaches_motor_auditoria, $tx_contexto_productividad) =
        tx_build_coaches_motor_hc_staging(
            $conexion, $tx_motor_coaches,
            $fecha_inicio_dashboard, $fecha_fin_dashboard,
            $dias_productividad_vendedor,
            $tx_respuesta_previa_coaches,
            $tx_respuesta_previa_coaches !== null ? ($tx_stg_inicio_tendencia ?? null) : null,
            $tx_dashboard_dias_iso
        );
} catch (Throwable $e) {
    // Fallo explícito: NO exhibir números reconstruidos por texto/folios.
    $tx_coaches_motor_error = $e->getMessage();
    error_log('TalIA INDEX TOP/BOTTOM Coaches Motor HC: '.$tx_coaches_motor_error);
}

// TOP REGIONAL: se calcula con toda la plantilla comercial activa, sin importar el scope del tablero.
$top_productividad_vendedores=[];
$top_offender_vendedores=[];
$tx_vendedores_motor_auditoria=[];
$tx_vendedores_motor_error=null;
try {
    if ($tx_coaches_motor_error !== null || empty($tx_contexto_productividad)) {
        throw new RuntimeException('No se obtuvo contexto HC certificado para Ranking Regional Vendedores');
    }
    [$top_productividad_vendedores,$top_offender_vendedores,$tx_vendedores_motor_auditoria] =
        tx_build_vendedores_regional_hc_dashboard($conexion,$tx_motor_coaches,$tx_contexto_productividad,$fecha_corte_timestamp);
} catch (Throwable $e) {
    $tx_vendedores_motor_error=$e->getMessage();
    error_log('TalIA INDEX TOP/BOTTOM Vendedores HC: '.$tx_vendedores_motor_error);
}



// Preparar lista ejecutiva para Cumplimiento del nivel inferior.
// Barra única por nivel: % cumplimiento + Real / Meta.
$cumplimiento_inferior_items = [];
foreach ($cumplimiento_inferior_labels as $idx_ci => $nombre_ci) {
    $cumplimiento_inferior_items[] = [
        'nombre' => $nombre_ci,
        'real'   => (int)($cumplimiento_inferior_real[$idx_ci] ?? 0),
        'meta'   => (int)($cumplimiento_inferior_meta[$idx_ci] ?? 0),
        'pct'    => (float)($cumplimiento_inferior_pct[$idx_ci] ?? 0),
        'visual_pct' => (float)($cumplimiento_inferior_visual_pct[$idx_ci] ?? ($cumplimiento_inferior_pct[$idx_ci] ?? 0)),
        'fuente' => $cumplimiento_inferior_fuente[$idx_ci] ?? '',
        'res_pct' => $cumplimiento_inferior_res_pct[$idx_ci] ?? null,
        'neg_pct' => $cumplimiento_inferior_neg_pct[$idx_ci] ?? null,
        'mix_total' => (int)($cumplimiento_inferior_mix_total[$idx_ci] ?? 0),
        'yoy_context' => $cumplimiento_inferior_yoy_context[$idx_ci] ?? [],
    ];
}
usort($cumplimiento_inferior_items, function($a, $b) {
    if ((float)$a['pct'] == (float)$b['pct']) {
        return ((int)$b['real']) <=> ((int)$a['real']);
    }
    return ((float)$b['pct']) <=> ((float)$a['pct']);
});

// ── AÑO ANTERIOR: agregación opcional, SIN alterar los cálculos productivos ──
// Un solo lector comercial 2025 para todas las cuatro dimensiones y ARPU.
// Ninguna consulta adicional se ejecuta cuando el check está desactivado.
$tx_yoy_evo_views = [];
$tx_yoy_arpu_data = [];
$tx_yoy_mix = null;
$tx_yoy_error = null;
$tx_yoy_cobertura = false;
$tx_yoy_canal_actual = [];
if ($tx_yoy_enabled && $tx_yoy_week_valid) {
    try {
        require_once __DIR__.'/includes/motor_comercial.php';
        if (!class_exists('MotorComercial')) throw new RuntimeException('Motor Comercial no disponible');
        $motorYoy = new MotorComercial($conexion);
        $scopeYoy = $tx_stg_gerencial ? $tx_stg_scope_gerencial : ['tipo'=>'FOLIOS','folios'=>$folio_ids];
        if ($periodo === 'semanal') {
            $primerSemana = tx_yoy_semana_iso_anterior((int)substr($tx_evo_week_keys[0]??'202601',0,4), 1);
            $yoyEvoInicio = $primerSemana ? $primerSemana->format('Y-m-d') : $tx_yoy_inicio;
        } elseif ($tx_evo_daily_custom) {
            $yoyEvoInicio = tx_yoy_fecha_anterior($tx_evo_daily_dates[0] ?? $fecha_inicio_dashboard);
        } else {
            $yoyEvoInicio = sprintf('%04d-01-01', (int)$anio_query-1);
        }
        $yoyEvoFin = $tx_yoy_fin;
        if ($yoyEvoFin < $yoyEvoInicio) throw new RuntimeException('Año anterior: rango sin fechas comparables');
        // Respeta EXACTAMENTE el alcance autorizado y la clasificación del motor.
        $histYoy = $motorYoy->seriesDiariasPorCatalogo($yoyEvoInicio, $yoyEvoFin, $scopeYoy);
        $mapaIndiceFecha = []; $nEje = count($meses_labels);
        if ($tx_evo_daily_custom) {
            foreach ($tx_evo_daily_dates as $idx => $diaActual) {
                $mapaIndiceFecha[tx_yoy_fecha_anterior($diaActual)] = $idx;
            }
        } elseif ($periodo === 'semanal') {
            foreach ($tx_evo_week_keys as $idx => $claveSemana) {
                $anioIso = (int)substr((string)$claveSemana,0,4);
                $numSemana = (int)substr((string)$claveSemana,4,2);
                $lunesPrevio = tx_yoy_semana_iso_anterior($anioIso, $numSemana);
                if (!$lunesPrevio) continue; // Sin semana ISO homóloga (S53).
                for ($diaIso=1;$diaIso<=7;$diaIso++) {
                    if ($tx_dashboard_dias_iso && !in_array($diaIso,$tx_dashboard_dias_iso,true)) continue;
                    $diaPrevio = $lunesPrevio->modify('+'.($diaIso-1).' days')->format('Y-m-d');
                    if ($diaPrevio <= $yoyEvoFin) $mapaIndiceFecha[$diaPrevio] = $idx;
                }
            }
        } else {
            foreach ($meses_labels as $idx => $etiquetaMes) {
                $fechaMes = DateTimeImmutable::createFromFormat('!M Y',(string)$etiquetaMes);
                if (!$fechaMes) continue;
                $mesPrevio = $fechaMes->modify('-1 year');
                $mesInicio = $mesPrevio->modify('first day of this month');
                $mesFin = $mesPrevio->modify('last day of this month');
                for ($fechaP=$mesInicio;$fechaP<=$mesFin;$fechaP=$fechaP->modify('+1 day')) {
                    $f = $fechaP->format('Y-m-d');
                    if ($f > $yoyEvoFin) continue;
                    if ($rango_mode !== 'completo' && !$tx_dashboard_cruza_mes) {
                        $dia = (int)$fechaP->format('j');
                        if ($dia < $dia_inicio_dashboard || $dia > $dia_fin_dashboard) continue;
                    }
                    if ($tx_dashboard_cruza_mes) {
                        $fPrimer = substr($tx_yoy_inicio,0,7).'-01';
                        if ($f >= $fPrimer && $f < $tx_yoy_inicio) continue;
                    }
                    $mapaIndiceFecha[$f]=$idx;
                }
            }
        }
        $totalesPrev = [
            'inst'=>array_fill(0,$nEje,0), 'vent'=>array_fill(0,$nEje,0)
        ];
        foreach (['inst'=>'instalaciones','vent'=>'ventas'] as $prefijo=>$fuente) {
            foreach (($histYoy['totales'][$fuente] ?? []) as $dia=>$n) {
                if (isset($mapaIndiceFecha[$dia])) $totalesPrev[$prefijo][$mapaIndiceFecha[$dia]] += (int)$n;
            }
        }
        foreach (['canal','oferta','play','bundle'] as $dimension) {
            $mapasPrev = [];
            foreach (['inst'=>'instalaciones','vent'=>'ventas'] as $prefijo=>$fuente) {
                $matriz = [];
                foreach (($histYoy['datos'][$dimension][$fuente] ?? []) as $cat=>$serie) {
                    $valores = array_fill(0,$nEje,0);
                    foreach ($serie as $dia=>$n) {
                        if (isset($mapaIndiceFecha[$dia])) $valores[$mapaIndiceFecha[$dia]] += (int)$n;
                    }
                    if (array_sum($valores)>0) $matriz[$cat]=$valores;
                }
                $mapasPrev[$prefijo]=$matriz;
            }
            $tx_yoy_evo_views[$dimension] = [
                'inst'=>$mapasPrev['inst'],'vent'=>$mapasPrev['vent'],
                'inst_totales'=>$totalesPrev['inst'],'vent_totales'=>$totalesPrev['vent']
            ];
            // Los totales por dimensión deben conciliar con el origen.
            foreach (['inst','vent'] as $prefijo) {
                foreach (range(0,max(0,$nEje-1)) as $idx) {
                    $suma=0; foreach ($mapasPrev[$prefijo] as $serie) $suma+=(int)($serie[$idx]??0);
                    if ($suma !== (int)($totalesPrev[$prefijo][$idx]??0)) {
                        throw new LogicException('Comparativo histórico sin conciliación: '.$dimension.' '.$prefijo.' '.$idx);
                    }
                }
            }
        }
        // ARPU HISTÓRICO: solo precio pronto pago guardado en la instalación.
        // Nunca sustituir aquí un precio 2025 faltante con catálogo ACTUAL 2026.
        $sumasArpu = array_fill(0,$nEje,0.0);
        $validosArpu = array_fill(0,$nEje,0);
        $sqlPrecioYoy = "SELECT DATE(fecha) AS dia, SUM(precio_pronto_pago) AS suma,
            COUNT(*) AS n FROM instalaciones WHERE fecha >= ? AND fecha <= ?
            AND origen_prospecto <> '-' AND precio_pronto_pago > 0";
        $paramsPrecioYoy = [$yoyEvoInicio, $yoyEvoFin];
        if ($scopeYoy['tipo'] === 'DISTRITO') {
            $distritoYoy = strtoupper(trim((string)$scopeYoy['distrito']));
            $aliasesYoy = tx_distrito_equivalentes_array($distritoYoy);
            if (str_contains($distritoYoy, 'TUXTLA')) {
                $aliasesYoy = ['TUXTLA','TUXTLA GUTIERREZ','TUXTLA GUTIÉRREZ'];
            } elseif (str_contains($distritoYoy, 'COATZA')) {
                $aliasesYoy = ['COATZA MINA','COATZA/MINA','COATZA / MINA','COATZA-MINA',
                    'COATZACOALCOS MINATITLAN','COATZACOALCOS - MINATITLAN','COATZACOALCOS - MINATITLÁN'];
            }
            $aliasesYoy = array_values(array_unique($aliasesYoy));
            $sqlPrecioYoy .= ' AND UPPER(TRIM(distrito)) IN ('.implode(',',array_fill(0,count($aliasesYoy),'?')).')';
            foreach ($aliasesYoy as $aliasYoy) $paramsPrecioYoy[] = strtoupper(trim($aliasYoy));
        } elseif ($scopeYoy['tipo'] === 'FOLIOS') {
            $foliosYoy = array_values(array_unique(array_filter(array_map('strval',$scopeYoy['folios']),static fn($x)=>trim($x)!=='')));
            if (!$foliosYoy) $sqlPrecioYoy .= ' AND 1=0';
            else {
                $sqlPrecioYoy .= ' AND folio_empleado IN ('.implode(',',array_fill(0,count($foliosYoy),'?')).')';
                array_push($paramsPrecioYoy,...$foliosYoy);
            }
        }
        $sqlPrecioYoy .= ' GROUP BY DATE(fecha)';
        $stmtPrecioYoy = mysqli_prepare($conexion,$sqlPrecioYoy);
        if (!$stmtPrecioYoy) throw new RuntimeException('No se pudo preparar ARPU histórico');
        $tipoPrecioYoy = str_repeat('s',count($paramsPrecioYoy));
        mysqli_stmt_bind_param($stmtPrecioYoy,$tipoPrecioYoy,...$paramsPrecioYoy);
        if (!mysqli_stmt_execute($stmtPrecioYoy)) throw new RuntimeException('Fallo de lectura ARPU histórico');
        $resPrecioYoy=mysqli_stmt_get_result($stmtPrecioYoy);
        if (!$resPrecioYoy) throw new RuntimeException('Sin resultado ARPU histórico');
        while($filaPrecioYoy=mysqli_fetch_assoc($resPrecioYoy)) {
            $dia=(string)$filaPrecioYoy['dia'];
            if (!isset($mapaIndiceFecha[$dia])) continue;
            $idx=$mapaIndiceFecha[$dia];
            $sumasArpu[$idx]+=(float)$filaPrecioYoy['suma'];
            $validosArpu[$idx]+=(int)$filaPrecioYoy['n'];
        }
        mysqli_stmt_close($stmtPrecioYoy);
        foreach ($sumasArpu as $idx=>$suma) {
            $tx_yoy_arpu_data[$idx]=$validosArpu[$idx]>0 ? round($suma/$validosArpu[$idx],2) : null;
        }
        // Mix: rango exacto seleccionado (NO necesariamente el último mes del gráfico).
        $mixHist=['2P'=>0,'3P'=>0,'Sin clasificar'=>0];
        foreach ($mixHist as $cat=>&$total) {
            foreach (($histYoy['datos']['play']['instalaciones'][$cat]??[]) as $dia=>$n) {
                if ($dia < $tx_yoy_inicio || $dia > $tx_yoy_fin) continue;
                if ($tx_yoy_iso_days && !in_array((int)(new DateTimeImmutable($dia))->format('N'),$tx_yoy_iso_days,true)) continue;
                $total+=(int)$n;
            }
        }
        unset($total);
        if (array_sum($mixHist)>0) $tx_yoy_mix=$mixHist;
        $tx_yoy_cobertura = array_sum($totalesPrev['inst'])+array_sum($totalesPrev['vent'])>0;
    } catch (Throwable $exYoy) {
        // Fallar cerrado: los KPI vigentes no se modifican ni se inventan comparativos.
        $tx_yoy_error=$exYoy->getMessage();
        $tx_yoy_evo_views=[]; $tx_yoy_arpu_data=[]; $tx_yoy_mix=null;
        error_log('TalIA INDEX YOY: '.$tx_yoy_error);
    }
}
// Unir las matrices al caché actual: los botones Canal/Oferta/Play/Bundle siguen instantáneos.
foreach ($tx_evo_cache_views as $dimension=>&$configYoy) {
    $configYoy['yoy_inst']=$tx_yoy_evo_views[$dimension]['inst']??[];
    $configYoy['yoy_vent']=$tx_yoy_evo_views[$dimension]['vent']??[];
    $configYoy['yoy_inst_totales']=$tx_yoy_evo_views[$dimension]['inst_totales']??[];
    $configYoy['yoy_vent_totales']=$tx_yoy_evo_views[$dimension]['vent_totales']??[];
}
unset($configYoy);

// Comparativo jerárquico: distritos por distrito histórico; subniveles por folios
// equivalentes de su línea VIGENTE (se señala expresamente la limitación histórica).
if ($tx_yoy_enabled && $tx_yoy_week_valid && !empty($cumplimiento_inferior_items)) {
    $iniEscYoy=mysqli_real_escape_string($conexion,$tx_yoy_inicio);
    $finEscYoy=mysqli_real_escape_string($conexion,$tx_yoy_fin);
    $filtroDiasYoy=$tx_yoy_iso_days ? ' AND (WEEKDAY(fecha)+1) IN ('.implode(',',array_map('intval',$tx_yoy_iso_days)).')' : '';
    $prevDistrito=[]; $prevFolio=[];
    $necesitaDistritosYoy=false;
    foreach ($cumplimiento_inferior_items as $filaYoy) {
        if (!empty($filaYoy['yoy_context']['distrito'])) { $necesitaDistritosYoy=true; break; }
    }
    $hayHistDistrito=false;
    // Solo las vistas Admin/Regional trabajan con la distribución regional.
    if ($necesitaDistritosYoy && !$scope_activo && in_array($rol,['admin','director_regional'],true)) {
        $histDist = mysqli_query($conexion,"SELECT distrito, COUNT(cuenta) AS n FROM instalaciones
            WHERE fecha >= '$iniEscYoy' AND fecha <= '$finEscYoy' $filtroDiasYoy
              AND origen_prospecto <> '-' GROUP BY distrito");
        $hayHistDistrito=($histDist && mysqli_num_rows($histDist)>0);
        while($histDist && ($r=mysqli_fetch_assoc($histDist))) {
            $clave=trim((string)$r['distrito']);
            if ($clave==='COATZA MINA' || $clave==='COATZA / MINA') $clave='COATZA / MINA';
            $prevDistrito[$clave]=($prevDistrito[$clave]??0)+(int)$r['n'];
        }
    }
    $foliosItems=[];
    $hayHistoricoFolios=false;
    foreach ($cumplimiento_inferior_items as $r) foreach (($r['yoy_context']['folios']??[]) as $folio) {
        if (trim((string)$folio)!=='') $foliosItems[(string)$folio]=true;
    }
    if ($foliosItems) {
        $foliosSql=tx_sql_in_escaped($conexion,array_keys($foliosItems));
        $rFolios=mysqli_query($conexion,"SELECT folio_empleado,COUNT(cuenta) AS n FROM instalaciones
            WHERE fecha >= '$iniEscYoy' AND fecha <= '$finEscYoy' $filtroDiasYoy
              AND origen_prospecto <> '-' AND folio_empleado IN ($foliosSql)
            GROUP BY folio_empleado");
        $hayHistoricoFolios=($rFolios && mysqli_num_rows($rFolios)>0);
        while($rFolios && ($r=mysqli_fetch_assoc($rFolios))) $prevFolio[(string)$r['folio_empleado']]=(int)$r['n'];
    }
    foreach ($cumplimiento_inferior_items as &$itemYoy) {
        $ctx=$itemYoy['yoy_context']??[];
        if (!empty($ctx['distrito'])) {
            $itemYoy['yoy_real']=$hayHistDistrito ? (int)($prevDistrito[$ctx['distrito']]??0) : null;
        } elseif (!empty($ctx['folios'])) {
            $itemYoy['yoy_real']=$hayHistoricoFolios ? 0 : null;
            if ($hayHistoricoFolios) {
                foreach (array_unique($ctx['folios']) as $folio) $itemYoy['yoy_real']+=(int)($prevFolio[(string)$folio]??0);
            }
        } else $itemYoy['yoy_real']=null;
    }
    unset($itemYoy);
}

// Canal: consulta agregada por canal/subcanal para respetar Venta Técnico.
if ($tx_yoy_enabled && $tx_yoy_week_valid && $mostrar_cumplimiento_canal && $cumplimiento_canal_items) {
    $campoSub=tx_subcanal_column_instalaciones($conexion);
    $subExp=$campoSub!=='' ? '`'.$campoSub.'`' : "''";
    $whereYoyCanal="fecha >= '".mysqli_real_escape_string($conexion,$tx_yoy_inicio)."' AND fecha <= '".
        mysqli_real_escape_string($conexion,$tx_yoy_fin)."' AND origen_prospecto <> '-'";
    if ($tx_yoy_iso_days) $whereYoyCanal.=' AND (WEEKDAY(fecha)+1) IN ('.implode(',',array_map('intval',$tx_yoy_iso_days)).')';
    if ($scope_canal_sql !== '') $whereYoyCanal.=" AND distrito IN ($scope_canal_sql)";
    $resYoyCanal=mysqli_query($conexion,"SELECT origen_prospecto AS canal,$subExp AS subcanal,
        COUNT(cuenta) AS n FROM instalaciones WHERE $whereYoyCanal GROUP BY origen_prospecto".
        ($campoSub!=='' ? ",`$campoSub`" : ''));
    $histCanal=[]; $hayHistoricoCanal=$resYoyCanal && mysqli_num_rows($resYoyCanal)>0;
    $mapaCanales=tx_canales_cumplimiento_dashboard();
    while($resYoyCanal && ($r=mysqli_fetch_assoc($resYoyCanal))) {
        $canal=strtoupper(trim((string)$r['canal']));
        $sub=strtoupper(trim((string)$r['subcanal']));
        foreach ($mapaCanales as $nombreCanal=>$regla) {
            $reales=array_map(static fn($v)=>strtoupper(trim((string)$v)),$regla['real']);
            if (!in_array($canal,$reales,true)) continue;
            $only=array_map(static fn($v)=>strtoupper(trim((string)$v)),$regla['only_subcanal']??[]);
            $exclude=array_map(static fn($v)=>strtoupper(trim((string)$v)),$regla['exclude_subcanal']??[]);
            if ($campoSub!=='' && $only && !in_array($sub,$only,true)) continue;
            if ($campoSub!=='' && $exclude && in_array($sub,$exclude,true)) continue;
            $histCanal[$nombreCanal]=($histCanal[$nombreCanal]??0)+(int)$r['n'];
        }
    }
    foreach ($cumplimiento_canal_items as &$itemCanalYoy) {
        $itemCanalYoy['yoy_real']=$hayHistoricoCanal ? (int)($histCanal[$itemCanalYoy['nombre']]??0) : null;
    }
    unset($itemCanalYoy);
}


// ── COMPARATIVOS EJECUTIVOS POR DISTRITO Y CANAL ─────────────────────────────
// El calendario, los días ISO y los permisos vienen del comparativo KPI ya
// calculado. No se reescribe ningún conteo de las tarjetas existentes.
function tx_index_resumen_comparativo_inst(
    mysqli $conexion, string $desde, string $hasta, array $diasIso,
    string $scopeSql, string $dimension
): array {
    $esDistrito = $dimension === 'distrito';
    $colSub = $esDistrito ? '' : tx_subcanal_column_instalaciones($conexion);
    $subExpr = $colSub !== '' ? '`'.str_replace('`','',$colSub).'`' : "''";
    $columnas = $esDistrito ? 'distrito' : "origen_prospecto AS canal, $subExpr AS subcanal";
    $groupBy = $esDistrito ? 'distrito' : 'origen_prospecto'.($colSub !== '' ? ',`'.$colSub.'`' : '');
    $where = "fecha >= ? AND fecha <= ? AND origen_prospecto IS NOT NULL AND origen_prospecto <> '-'";
    if ($diasIso) {
        $mysqlDays = array_map(static fn($d) => (int)$d === 7 ? 1 : (int)$d+1, $diasIso);
        $where .= ' AND DAYOFWEEK(fecha) IN ('.implode(',',array_unique($mysqlDays)).')';
    }
    if ($scopeSql !== '') $where .= " AND distrito IN ($scopeSql)";
    $sql = "SELECT $columnas, COUNT(cuenta) AS n FROM instalaciones WHERE $where GROUP BY $groupBy";
    $st = mysqli_prepare($conexion,$sql);
    if (!$st) {
        error_log('INDEX comparativo '.$dimension.': no se pudo preparar SQL');
        return ['ok'=>false,'datos'=>[],'filas'=>0];
    }
    mysqli_stmt_bind_param($st,'ss',$desde,$hasta);
    if (!mysqli_stmt_execute($st)) {
        error_log('INDEX comparativo '.$dimension.': error de consulta');
        mysqli_stmt_close($st);
        return ['ok'=>false,'datos'=>[],'filas'=>0];
    }
    $res = mysqli_stmt_get_result($st);
    $datos=[]; $filas=0;
    $reglas = $esDistrito ? [] : tx_canales_cumplimiento_dashboard();
    while ($res && ($row = mysqli_fetch_assoc($res))) {
        ++$filas;
        $n=(int)$row['n'];
        if ($esDistrito) {
            $nombre=strtoupper(trim((string)($row['distrito']??'')));
            if (in_array($nombre,['COATZA MINA','COATZA / MINA','COATZA-MINA'],true)) $nombre='COATZA / MINA';
            if ($nombre!=='') $datos[$nombre]=($datos[$nombre]??0)+$n;
            continue;
        }
        $origen=strtoupper(trim((string)($row['canal']??'')));
        $sub=strtoupper(trim((string)($row['subcanal']??'')));
        foreach ($reglas as $nombre=>$regla) {
            $reales=array_map(static fn($v)=>strtoupper(trim((string)$v)),$regla['real']??[]);
            if (!in_array($origen,$reales,true)) continue;
            $only=array_map(static fn($v)=>strtoupper(trim((string)$v)),$regla['only_subcanal']??[]);
            $exclude=array_map(static fn($v)=>strtoupper(trim((string)$v)),$regla['exclude_subcanal']??[]);
            // Misma separación de CALL CENTER vs VENTA TÉCNICO de Cumplimiento.
            if ($colSub!=='' && $only && !in_array($sub,$only,true)) continue;
            if ($colSub!=='' && $exclude && in_array($sub,$exclude,true)) continue;
            $datos[$nombre]=($datos[$nombre]??0)+$n;
        }
    }
    mysqli_stmt_close($st);
    return ['ok'=>true,'datos'=>$datos,'filas'=>$filas];
}

function tx_index_filas_comparativas(array $actual, array $previo, bool $hayPrevio, array $orden=[]): array {
    $nombres=array_values(array_unique(array_merge($orden,array_keys($actual),array_keys($previo))));
    $filas=[]; $maxDelta=0;
    foreach ($nombres as $nombre) {
        $a=(int)($actual[$nombre]??0);
        $p=(int)($previo[$nombre]??0);
        if ($a===0 && $p===0) continue;
        $delta=$hayPrevio ? $a-$p : null;
        $maxDelta=max($maxDelta,abs($delta??0));
        $filas[]=['nombre'=>$nombre,'actual'=>$a,'previo'=>$hayPrevio?$p:null,
            'delta'=>$delta,'porcentaje'=>($hayPrevio && $p>0) ? 100.0*($a-$p)/$p : null];
    }
    foreach ($filas as &$fila) {
        $fila['ancho']=($maxDelta>0 && $fila['delta']!==null)
            ? round(50.0*abs($fila['delta'])/$maxDelta,2) : 0.0;
    }
    unset($fila);
    return $filas;
}

$tx_comp_distritos=[]; $tx_comp_canales=[];
$tx_comp_error=null;
// Sólo en el nivel de Director Distrital, la primera comparativa será de líderes.
// Incluye la vista propia y la consulta jerárquica autorizada (scope_pos).
$tx_comp_es_director = ($nivel_actual_dashboard === 'director_distrital');
$tx_comp_inferior_error = null;
$tx_comp_scope = $scope_canal_sql; // Ya autorizado para Admin/Regional/Distrital.
if ($mostrar_cumplimiento_canal) {
    $cmpActualDist=tx_index_resumen_comparativo_inst($conexion,$fecha_inicio_dashboard,$fecha_fin_dashboard,
        $tx_dashboard_dias_iso,$tx_comp_scope,'distrito');
    $cmpPrevioDist=tx_index_resumen_comparativo_inst($conexion,$tx_cmp_inicio,$tx_cmp_fin,
        $tx_cmp_dias_iso,$tx_comp_scope,'distrito');
    $cmpActualCan=tx_index_resumen_comparativo_inst($conexion,$fecha_inicio_dashboard,$fecha_fin_dashboard,
        $tx_dashboard_dias_iso,$tx_comp_scope,'canal');
    $cmpPrevioCan=tx_index_resumen_comparativo_inst($conexion,$tx_cmp_inicio,$tx_cmp_fin,
        $tx_cmp_dias_iso,$tx_comp_scope,'canal');
    if (!$cmpActualDist['ok'] || !$cmpPrevioDist['ok'] || !$cmpActualCan['ok'] || !$cmpPrevioCan['ok']) {
        $tx_comp_error='No se pudo verificar el comparativo. Consulta el registro de errores.';
    } else {
        // Alineación horizontal: los comparativos heredan el orden por % de
        // cumplimiento ya calculado en las dos tarjetas de la izquierda.
        // Para un Director Distrital la tarjeta inferior es de LÍDERES, no de
        // distritos: se conserva el orden distrital predeterminado en esa vista.
        $tx_comp_orden_distritos = [];
        if ($tx_consulta_regional) {
            foreach ($cumplimiento_inferior_items as $filaCumplimiento) {
                $nombre = trim((string)($filaCumplimiento['nombre'] ?? ''));
                $nombre = strtoupper(strtr($nombre, [
                    'Á'=>'A','É'=>'E','Í'=>'I','Ó'=>'O','Ú'=>'U',
                    'á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u',
                ]));
                if (in_array($nombre, ['COATZA MINA','COATZA / MINA','COATZA-MINA'], true)) {
                    $nombre = 'COATZA / MINA';
                }
                if ($nombre !== '') $tx_comp_orden_distritos[] = $nombre;
            }
        }
        $tx_comp_orden_canales = [];
        foreach ($cumplimiento_canal_items as $filaCanalCumplimiento) {
            $nombre = trim((string)($filaCanalCumplimiento['nombre'] ?? ''));
            if ($nombre !== '') $tx_comp_orden_canales[] = $nombre;
        }

        // tx_index_filas_comparativas conserva al final los elementos que
        // aparecen solo en el comparativo y no en la tarjeta de cumplimiento.
        $tx_comp_hay_previo = (!$tx_yoy_enabled || $tx_yoy_week_valid)
            && $cmpPrevioDist['filas']>0;
        $tx_comp_distritos=tx_index_filas_comparativas(
            $cmpActualDist['datos'],$cmpPrevioDist['datos'],$tx_comp_hay_previo,
            $tx_comp_orden_distritos ?: ['CANCUN','COATZA / MINA','MERIDA','TUXTLA','VILLAHERMOSA']);
        $tx_comp_canales=tx_index_filas_comparativas(
            $cmpActualCan['datos'],$cmpPrevioCan['datos'],
            (!$tx_yoy_enabled || $tx_yoy_week_valid) && $cmpPrevioCan['filas']>0,
            $tx_comp_orden_canales ?: array_keys(tx_canales_cumplimiento_dashboard()));
    }
}

// Respaldo exclusivamente visual para Año Anterior sin HC histórico por líder.
// Se conserva el comparativo consolidado del distrito (instalaciones por distrito),
// calculado y filtrado previamente por el scope autorizado. No se atribuyen cuentas
// de 2025 a líderes usando la plantilla vigente.
$tx_comp_distritos_consolidado = $tx_comp_distritos;
$tx_comp_fallback_distrito_anual = false;

// FIX 04-NOV-2026: Director Distrital -> comparativo NIVEL INFERIOR (LÍDERES).
// Mismo orden, renglones y reales actuales que Cumplimiento del nivel inferior.
// Comparación anterior: Motor HC certificado, no conteo textual ni folios sueltos.
// No cambia las comparativas regionales por distrito ni las de canal de venta.
if ($tx_comp_es_director && $mostrar_cumplimiento_canal) {
    $tx_comp_distritos = [];
    if (!$tx_stg_hc_ok || !isset($tx_stg_motor_hc) || !($tx_stg_motor_hc instanceof RankingAtribucionServiceV06)) {
        $tx_comp_inferior_error = 'Motor HC no disponible para comparar líderes.';
    } elseif ($tx_yoy_enabled && !$tx_yoy_week_valid) {
        $tx_comp_inferior_error = 'La semana ISO no tiene equivalente válido en el año anterior.';
    } else {
        try {
            $tx_comp_hist = $tx_stg_motor_hc->obtenerInstalacionesJerarquia($tx_cmp_inicio, $tx_cmp_fin);
            if (empty($tx_comp_hist['conciliacion_comercial']['verificada'])) {
                throw new RuntimeException('La conciliación HC del período comparado no fue verificada');
            }
            $tx_comp_lideres_prev = [];
            $tx_comp_distrito_prev = RankingAtribucionServiceV06::normalizarDistrito((string)$root_dashboard_distrito);
            $tx_comp_hay_prev = false;
            foreach (($tx_comp_hist['cuentas'] ?? []) as $tx_comp_evento) {
                $fechaEvento = substr((string)($tx_comp_evento['fecha'] ?? ''), 0, 10);
                if ($fechaEvento < $tx_cmp_inicio || $fechaEvento > $tx_cmp_fin) continue;
                if ($tx_cmp_dias_iso && !in_array((int)date('N',strtotime($fechaEvento)), $tx_cmp_dias_iso, true)) continue;
                $idLider = (string)($tx_comp_evento['lider_id'] ?? '');
                $partesLider = explode('|', $idLider, 2);
                if (($partesLider[0] ?? '') !== $tx_comp_distrito_prev) continue;
                $tx_comp_hay_prev = true;
                $tx_comp_lideres_prev[$idLider] = ($tx_comp_lideres_prev[$idLider] ?? 0) + 1;
            }
            $tx_comp_max_delta = 0;
            foreach ($cumplimiento_inferior_items as $itemLider) {
                $posLider = trim((string)($itemLider['yoy_context']['pos'] ?? ''));
                if ($posLider === '') {
                    throw new RuntimeException('Posición de líder no disponible para la comparativa');
                }
                $idLider = $tx_comp_distrito_prev.'|'.$posLider;
                $actual = (int)($itemLider['real'] ?? 0);
                $previo = $tx_comp_hay_prev ? (int)($tx_comp_lideres_prev[$idLider] ?? 0) : null;
                $delta = $previo !== null ? $actual - $previo : null;
                $tx_comp_max_delta = max($tx_comp_max_delta, abs($delta ?? 0));
                $tx_comp_distritos[] = [
                    'nombre'=>(string)$itemLider['nombre'], 'actual'=>$actual,
                    'previo'=>$previo, 'delta'=>$delta,
                    'porcentaje'=>$previo !== null && $previo > 0 ? 100.0*$delta/$previo : null,
                    'ancho'=>0.0,
                ];
            }
            foreach ($tx_comp_distritos as &$filaLider) {
                $filaLider['ancho'] = ($tx_comp_max_delta > 0 && $filaLider['delta'] !== null)
                    ? round(50.0 * abs($filaLider['delta'])/$tx_comp_max_delta, 2) : 0.0;
            }
            unset($filaLider);
        } catch (Throwable $e) {
            $tx_comp_distritos = [];
            $tx_comp_inferior_error = 'No se pudo verificar la comparación de líderes con Motor HC.';
            error_log('INDEX comparativo líderes Motor HC: '.$e->getMessage());
        }
    }
}

// FIX 04-NOV-2026: Sin HC anual desglosado, mostrar distrito consolidado.
// Se activa SOLO para Director Distrital con Año Anterior marcado y únicamente
// cuando NINGÚN líder dispone de un valor histórico certificado. Si una parte
// del histórico es utilizable, no mezclamos universos a nivel de fila.
// El fallback requiere un valor previo del distrito realmente consultado;
// ante ausencia de instalaciones históricas mantiene N/D sin inventar cero.
if ($tx_comp_es_director && $tx_yoy_enabled) {
    $tx_comp_todos_nd = !empty($tx_comp_distritos);
    foreach ($tx_comp_distritos as $tx_comp_fila_test) {
        if (($tx_comp_fila_test['previo'] ?? null) !== null) {
            $tx_comp_todos_nd = false;
            break;
        }
    }
    $tx_comp_sin_desglose = $tx_comp_inferior_error !== null
        || empty($tx_comp_distritos) || $tx_comp_todos_nd;
    $tx_comp_consolidado_valido = $tx_comp_error === null
        && !empty($tx_comp_distritos_consolidado);
    $tx_comp_consolidado_con_historia = false;
    if ($tx_comp_consolidado_valido) {
        foreach ($tx_comp_distritos_consolidado as $tx_comp_fila_dist) {
            if (($tx_comp_fila_dist['previo'] ?? null) !== null) {
                $tx_comp_consolidado_con_historia = true;
                break;
            }
        }
    }
    if ($tx_comp_sin_desglose && $tx_comp_consolidado_con_historia) {
        $tx_comp_distritos = $tx_comp_distritos_consolidado;
        $tx_comp_inferior_error = null;
        $tx_comp_fallback_distrito_anual = true;
    }
}

// Misma clasificación 2P/3P de Motor Comercial. El check YOY reutiliza el mix
// histórico YA consultado; sin check se lee exclusivamente el período previo.
$tx_mix_previo=null; $tx_mix_previo_error=null;
if ($mostrar_cumplimiento_canal) {
    if ($tx_yoy_enabled) {
        $tx_mix_previo=$tx_yoy_week_valid ? $tx_yoy_mix : null;
    } else {
        try {
            require_once __DIR__.'/includes/motor_comercial.php';
            if (!class_exists('MotorComercial')) throw new RuntimeException('Motor Comercial no disponible');
            $motorPrev=new MotorComercial($conexion);
            $scopePrev=$tx_stg_gerencial ? $tx_stg_scope_gerencial : ['tipo'=>'FOLIOS','folios'=>$folio_ids];
            $dataPrev=$motorPrev->seriesDiariasPorCatalogo($tx_cmp_inicio,$tx_cmp_fin,$scopePrev);
            $sumaPrev=['2P'=>0,'3P'=>0,'Sin clasificar'=>0];
            foreach ($sumaPrev as $play=>&$cantidad) {
                foreach (($dataPrev['datos']['play']['instalaciones'][$play]??[]) as $fecha=>$n) {
                    if ($tx_cmp_dias_iso && !in_array((int)(new DateTimeImmutable((string)$fecha))->format('N'),$tx_cmp_dias_iso,true)) continue;
                    $cantidad+=(int)$n;
                }
            }
            unset($cantidad);
            if (array_sum($sumaPrev)>0) $tx_mix_previo=$sumaPrev;
        } catch (Throwable $ex) {
            $tx_mix_previo_error=$ex->getMessage();
            error_log('INDEX Mix período previo: '.$tx_mix_previo_error);
        }
    }
}

// Layout dinámico del dashboard:
 // En Admin / Regional / Director Distrital se muestra Cumplimiento por Canal y HC en el renglón superior.
 // En Líder / Coach / Vendedor no aplica Cumplimiento por Canal; por legibilidad,
 // HC regresa al renglón inferior junto a Cumplimiento del nivel inferior y Mix.
$layout_hc_top = !empty($mostrar_cumplimiento_canal);
$layout_hc_bottom = !$layout_hc_top;

$roles_labels = [
    'admin'              => 'Administrador',
    'director_regional'  => 'Director Regional',
    'director_distrital' => 'Director Distrital',
    'lider'              => 'Líder',
    'coach'              => 'Coach',
    'vendedor'           => 'Vendedor',
];

// ── GEORREFERENCIA TOTALXPEDIENT ─────────────────────────────────────────────
// Mapa de calor de instalaciones georreferenciadas.
// Respeta el mismo rango operativo, scope jerárquico y permisos del dashboard.
$tx_geo_heat_points = [];
$tx_geo_marker_points = [];
$tx_geo_total = 0;
$tx_geo_invalidas = 0;
$tx_geo_centro = [20.9674, -89.5926]; // Default Mérida / Región Sur
$tx_geo_zoom = 7;
$tx_geo_zona_caliente = 'Sin datos';
$tx_geo_zona_caliente_total = 0;
$tx_geo_distrito_top = 'Sin datos';
$tx_geo_distrito_top_total = 0;
$tx_geo_cobertura_pct = 0;
$tx_geo_inst_periodo = 0;
$tx_geo_ventas_periodo = (int)$kpi_vent;
$tx_geo_canales_disponibles = [];
$tx_geo_canales_sel = [];
$tx_geo_where_canal = "";
$tx_geo_mostrar_filtro_canales = in_array($rol, ['admin','director_regional','director_distrital'], true);


function tx_geo_instalaciones_columna($conexion, $candidatos) {
    foreach ($candidatos as $cand) {
        $cand_esc = mysqli_real_escape_string($conexion, $cand);
        $r = mysqli_query($conexion, "SHOW COLUMNS FROM instalaciones LIKE '$cand_esc'");
        if ($r && mysqli_num_rows($r) > 0) {
            return $cand;
        }
    }
    return '';
}

function tx_geo_sql_col_expr($col, $default_label) {
    if ($col === '') return "'" . str_replace("'", "''", $default_label) . "'";
    $col_sql = "`" . str_replace("`", "", $col) . "`";
    return "COALESCE(NULLIF(TRIM($col_sql),''),'" . str_replace("'", "''", $default_label) . "')";
}

function tx_geo_sql_multi_col_expr($conexion, $candidatos, $default_label, $extra_exprs = []) {
    /*
     * Devuelve el primer valor no vacío de una lista de columnas candidatas.
     * Esto corrige casos donde existe una columna genérica como vendedor,
     * pero el nombre real viene en otro campo o debe recuperarse desde HC.
     */
    $exprs = [];
    foreach ($candidatos as $cand) {
        $cand_esc = mysqli_real_escape_string($conexion, $cand);
        $r = mysqli_query($conexion, "SHOW COLUMNS FROM instalaciones LIKE '$cand_esc'");
        if ($r && mysqli_num_rows($r) > 0) {
            $col_sql = "`" . str_replace("`", "", $cand) . "`";
            $exprs[] = "NULLIF(TRIM($col_sql),'')";
        }
    }

    foreach ($extra_exprs as $expr) {
        if (trim((string)$expr) !== '') {
            $exprs[] = $expr;
        }
    }

    $default_sql = "'" . str_replace("'", "''", $default_label) . "'";
    if (empty($exprs)) return $default_sql;
    return "COALESCE(" . implode(',', $exprs) . ",$default_sql)";
}

function tx_geo_sql_precio_expr($col) {
    if ($col === '') return "0";
    $col_sql = "`" . str_replace("`", "", $col) . "`";
    return "COALESCE(CAST($col_sql AS DECIMAL(12,2)),0)";
}

$tx_geo_col_coach    = tx_geo_instalaciones_columna($conexion, ['coach','nombre_coach']);
$tx_geo_col_plan     = tx_geo_instalaciones_columna($conexion, ['plan','nombre_plan','paquete']);
$tx_geo_col_precio   = tx_geo_instalaciones_columna($conexion, ['precio_pronto_pago','precio_lista_con_descuento','precio_descuento','precio_lista','precio']);

$tx_geo_hc_vendedor_expr = "(SELECT NULLIF(TRIM(hgeo.nombre_colaborador),'') FROM hc hgeo WHERE hgeo.numero_talento_gs = folio_empleado AND hgeo.numero_talento_gs NOT LIKE '%VACANTE%' AND hgeo.semana = " . (int)$semana_actual . " AND hgeo.anio = " . (int)$anio_actual . " ORDER BY hgeo.id DESC LIMIT 1)";
$tx_geo_expr_vendedor = tx_geo_sql_multi_col_expr(
    $conexion,
    ['nombre_vendedor','vendedor','vendedor_nombre','nombre_colaborador','asesor','ejecutivo'],
    'SIN VENDEDOR',
    [$tx_geo_hc_vendedor_expr]
);
$tx_geo_expr_coach    = tx_geo_sql_multi_col_expr($conexion, ['coach','nombre_coach','coach_nombre'], 'SIN COACH');
$tx_geo_expr_precio   = tx_geo_sql_precio_expr($tx_geo_col_precio);

if ($tx_geo_col_plan !== '') {
    $tx_geo_col_plan_sql = "`" . str_replace("`", "", $tx_geo_col_plan) . "`";
    $tx_geo_expr_play = "CASE WHEN UPPER(COALESCE($tx_geo_col_plan_sql,'')) LIKE '%TV%' THEN '3P' ELSE '2P' END";
} else {
    $tx_geo_expr_play = "'SIN PLAN'";
}

$tx_geo_where_scope = "";
if (in_array($rol_consulta, ['admin','director_regional'], true)) {
    $tx_geo_where_scope = "";
} elseif ($scope_filtrar_por_distrito) {
    $tx_geo_where_scope = " AND distrito IN ($scope_distritos_sql)";
} elseif ($por_distrito) {
    $tx_geo_where_scope = " AND distrito IN ($distritos_sql)";
} else {
    if (empty($folio_ids)) {
        $tx_geo_where_scope = " AND 1=0";
    } else {
        $tx_geo_where_scope = " AND folio_empleado IN (" . tx_sql_in_escaped($conexion, $folio_ids) . ")";
    }
}

$tx_geo_where_base = "
    FROM instalaciones
    WHERE $tx_dashboard_where_inst
      AND origen_prospecto IS NOT NULL
      AND origen_prospecto <> '-'
      $tx_geo_where_scope
";

$tx_geo_where_validas = "
    AND latitud IS NOT NULL
    AND longitud IS NOT NULL
    AND TRIM(CAST(latitud AS CHAR)) <> ''
    AND TRIM(CAST(longitud AS CHAR)) <> ''
    AND CAST(latitud AS DECIMAL(10,6)) BETWEEN 14 AND 33
    AND CAST(longitud AS DECIMAL(10,6)) BETWEEN -119 AND -86
";

// Filtro interactivo por canal de venta dentro de la tarjeta de georreferencia.
// Sólo se muestra para ADMIN, DIRECTOR REGIONAL y DIRECTOR DISTRITAL.
$r_tx_geo_canales = mysqli_query($conexion, "
    SELECT DISTINCT TRIM(origen_prospecto) AS canal
    $tx_geo_where_base
      AND TRIM(COALESCE(origen_prospecto,'')) <> ''
    ORDER BY canal
");
while ($r_tx_geo_canales && $row_geo_canal = mysqli_fetch_assoc($r_tx_geo_canales)) {
    $canal = trim((string)($row_geo_canal['canal'] ?? ''));
    if ($canal !== '' && $canal !== '-') $tx_geo_canales_disponibles[] = $canal;
}
$tx_geo_canales_disponibles = array_values(array_unique($tx_geo_canales_disponibles));

$tx_geo_canales_request = $_GET['geo_canales'] ?? [];
if (!is_array($tx_geo_canales_request)) {
    $tx_geo_canales_request = [$tx_geo_canales_request];
}
foreach ($tx_geo_canales_request as $canal_req) {
    $canal_req = trim((string)$canal_req);
    if ($canal_req !== '' && in_array($canal_req, $tx_geo_canales_disponibles, true)) {
        $tx_geo_canales_sel[] = $canal_req;
    }
}
$tx_geo_canales_sel = array_values(array_unique($tx_geo_canales_sel));

if ($tx_geo_mostrar_filtro_canales && !empty($tx_geo_canales_sel)) {
    $tx_geo_where_canal = " AND origen_prospecto IN (" . tx_sql_in_escaped($conexion, $tx_geo_canales_sel) . ")";
}

// Universo de instalaciones considerado por la tarjeta, ya con filtro de canal si aplica.
$r_tx_geo_inst_periodo = mysqli_query($conexion, "
    SELECT COUNT(*) AS total
    $tx_geo_where_base
    $tx_geo_where_canal
");
if ($r_tx_geo_inst_periodo && $row_geo_inst_periodo = mysqli_fetch_assoc($r_tx_geo_inst_periodo)) {
    $tx_geo_inst_periodo = (int)($row_geo_inst_periodo['total'] ?? 0);
}

// Si la tabla ventas tiene campo de canal compatible, también se calcula ventas consideradas por canal.
// Si no existe, se conserva el universo de ventas del dashboard para no romper compatibilidad.
if ($tx_geo_mostrar_filtro_canales && !empty($tx_geo_canales_sel)) {
    $tx_geo_col_venta_canal = '';
    foreach (['origen_prospecto','canal_venta','canal'] as $cand_col) {
        $cand_col_esc = mysqli_real_escape_string($conexion, $cand_col);
        $r_col = mysqli_query($conexion, "SHOW COLUMNS FROM ventas LIKE '$cand_col_esc'");
        if ($r_col && mysqli_num_rows($r_col) > 0) {
            $tx_geo_col_venta_canal = $cand_col;
            break;
        }
    }

    if ($tx_geo_col_venta_canal !== '') {
        $tx_geo_where_scope_ventas = '';
        if (in_array($rol_consulta, ['admin','director_regional'], true)) {
            $tx_geo_where_scope_ventas = '';
        } elseif ($scope_filtrar_por_distrito) {
            $tx_geo_where_scope_ventas = " AND distrito IN ($scope_distritos_sql)";
        } elseif ($por_distrito) {
            $tx_geo_where_scope_ventas = " AND distrito IN ($distritos_sql)";
        } else {
            $tx_geo_where_scope_ventas = empty($folio_ids) ? " AND 1=0" : " AND folio_empleado IN (" . tx_sql_in_escaped($conexion, $folio_ids) . ")";
        }

        $tx_geo_col_venta_canal_sql = "`" . str_replace("`", "", $tx_geo_col_venta_canal) . "`";
        $r_tx_geo_ventas_periodo = mysqli_query($conexion, "
            SELECT COUNT(*) AS total
            FROM ventas
            WHERE $tx_dashboard_where_ventas
              AND $tx_geo_col_venta_canal_sql IN (" . tx_sql_in_escaped($conexion, $tx_geo_canales_sel) . ")
              $tx_geo_where_scope_ventas
        ");
        if ($r_tx_geo_ventas_periodo && $row_geo_ventas_periodo = mysqli_fetch_assoc($r_tx_geo_ventas_periodo)) {
            $tx_geo_ventas_periodo = (int)($row_geo_ventas_periodo['total'] ?? 0);
        }
    }
}

$r_tx_geo_total = mysqli_query($conexion, "
    SELECT COUNT(*) AS total
    $tx_geo_where_base
    $tx_geo_where_canal
    $tx_geo_where_validas
");
if ($r_tx_geo_total && $row_geo_total = mysqli_fetch_assoc($r_tx_geo_total)) {
    $tx_geo_total = (int)($row_geo_total['total'] ?? 0);
}

$tx_geo_invalidas = max(0, (int)$tx_geo_inst_periodo - (int)$tx_geo_total);

$r_tx_geo = mysqli_query($conexion, "
    SELECT
        ROUND(CAST(latitud AS DECIMAL(10,6)), 5) AS lat,
        ROUND(CAST(longitud AS DECIMAL(10,6)), 5) AS lng,
        COALESCE(NULLIF(TRIM(distrito),''),'SIN DISTRITO') AS distrito,
        COALESCE(NULLIF(TRIM(origen_prospecto),''),'SIN CANAL') AS canal,
        $tx_geo_expr_vendedor AS vendedor,
        $tx_geo_expr_coach AS coach,
        $tx_geo_expr_play AS play,
        $tx_geo_expr_precio AS precio_lista_descuento,
        COUNT(*) AS total,
        COUNT(DISTINCT folio_empleado) AS vendedores,
        MIN(fecha) AS fecha_min,
        MAX(fecha) AS fecha_max
    $tx_geo_where_base
    $tx_geo_where_canal
    $tx_geo_where_validas
    GROUP BY ROUND(CAST(latitud AS DECIMAL(10,6)), 5),
             ROUND(CAST(longitud AS DECIMAL(10,6)), 5),
             COALESCE(NULLIF(TRIM(distrito),''),'SIN DISTRITO'),
             COALESCE(NULLIF(TRIM(origen_prospecto),''),'SIN CANAL'),
             vendedor,
             coach,
             play,
             precio_lista_descuento
    ORDER BY total DESC
    LIMIT 5000
");

$tx_geo_sum_lat = 0;
$tx_geo_sum_lng = 0;
$tx_geo_sum_count = 0;

while ($r_tx_geo && $row_geo = mysqli_fetch_assoc($r_tx_geo)) {
    $lat = (float)($row_geo['lat'] ?? 0);
    $lng = (float)($row_geo['lng'] ?? 0);
    $count = (int)($row_geo['total'] ?? 0);
    if ($lat == 0 || $lng == 0 || $count <= 0) continue;

    $intensity = min(1, 0.25 + ($count / 8));
    $tx_geo_heat_points[] = [$lat, $lng, $intensity];
    $tx_geo_marker_points[] = [
        'lat' => $lat,
        'lng' => $lng,
        'total' => $count,
        'distrito' => $row_geo['distrito'] ?? 'SIN DISTRITO',
        'canal' => $row_geo['canal'] ?? 'SIN CANAL',
        'vendedor' => $row_geo['vendedor'] ?? 'SIN VENDEDOR',
        'coach' => $row_geo['coach'] ?? 'SIN COACH',
        'play' => $row_geo['play'] ?? 'SIN PLAN',
        'precio_lista_descuento' => (float)($row_geo['precio_lista_descuento'] ?? 0),
        'vendedores' => (int)($row_geo['vendedores'] ?? 0),
        'fecha_min' => $row_geo['fecha_min'] ?? '',
        'fecha_max' => $row_geo['fecha_max'] ?? ''
    ];

    $tx_geo_sum_lat += ($lat * $count);
    $tx_geo_sum_lng += ($lng * $count);
    $tx_geo_sum_count += $count;
}

$r_tx_geo_distrito = mysqli_query($conexion, "
    SELECT
        COALESCE(NULLIF(TRIM(distrito),''),'SIN DISTRITO') AS distrito,
        COUNT(*) AS total
    $tx_geo_where_base
    $tx_geo_where_canal
    $tx_geo_where_validas
    GROUP BY COALESCE(NULLIF(TRIM(distrito),''),'SIN DISTRITO')
    ORDER BY total DESC
    LIMIT 1
");
if ($r_tx_geo_distrito && $row_geo_dist = mysqli_fetch_assoc($r_tx_geo_distrito)) {
    $tx_geo_distrito_top = $row_geo_dist['distrito'] ?? 'Sin datos';
    $tx_geo_distrito_top_total = (int)($row_geo_dist['total'] ?? 0);
    $tx_geo_zona_caliente = $tx_geo_distrito_top;
    $tx_geo_zona_caliente_total = $tx_geo_distrito_top_total;
}

$tx_geo_cobertura_pct = ((int)$tx_geo_inst_periodo > 0) ? round(((int)$tx_geo_total / (int)$tx_geo_inst_periodo) * 100, 1) : 0;

if ($tx_geo_sum_count > 0) {
    $tx_geo_centro = [
        round($tx_geo_sum_lat / $tx_geo_sum_count, 6),
        round($tx_geo_sum_lng / $tx_geo_sum_count, 6)
    ];
    $tx_geo_zoom = ($rol_consulta === 'admin' || $rol === 'director_regional') ? 7 : 10;
}
// NPPF 360 (solo lectura): motor único de reglas canónicas y métricas.
// Index ejecuta modo completo; Ranking utiliza su modo SOLO_REGLAS.
// Este bloque no modifica ni limita las fechas de los demás indicadores.
// STAGING NPPF: ejecutar el motor completo alternativo, sin modificar la versión productiva.
require_once __DIR__.'/includes/motor_nppf_STAGING.php';
$tx_nppf_version_reglas = NppfReglasCanonicas::VERSION;

// Renderizadores NPPF compartidos por todos los perfiles del Dashboard.
if (!function_exists('tx360_class_rate')) {
    function tx360_class_rate(?float $pct): string {
        if ($pct === null) return 'na';
        if ($pct < 4) return 'good';
        if ($pct <= 5) return 'warn';
        return 'bad';
    }
}
if (!function_exists('tx360_render_list_card')) {
    function tx360_render_list_card(array $tx360, string $group, string $dimension, string $title): void {
        $rows = $tx360['groups'][$group][$dimension] ?? [];
        $groupTotal = $tx360['totals'][$group] ?? ['nppf'=>0,'ins'=>0,'prevent'=>0];
        $esc=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');
        echo '<div class="tx360-card tx360-dynamic-list" data-dimension="'.$esc($dimension).'">';
        echo '<div class="tx360-card-title">'.$esc($title).'</div>';
        $subtitle = $group==='older' ? 'Cosechas '.implode(' / ',array_map(static fn($m)=>$tx360['cohortLabels'][$m]??'N/D',['m4','m3','m2'])) : 'Cosecha '.($tx360['cohortLabels']['m1']??'N/D');
        echo '<div class="tx360-subtitle">'.$esc($subtitle).'</div>';
        echo '<div class="tx360-total">NPPF <strong>'.number_format((float)$groupTotal['nppf']).' / '.number_format((float)$groupTotal['ins']).'</strong> · '.(tx360_rate($groupTotal)===null?'N/D':number_format((float)tx360_rate($groupTotal),2).'%');
        if($group==='m1')echo ' · <em>Preventivo '.number_format((float)$groupTotal['prevent']).'</em>';
        echo '</div><div class="tx360-items">';
        foreach($rows as $name=>$row){
            $pct=tx360_rate($row);$class=tx360_class_rate($pct);
            $bar=$pct===null?0:min(100,$pct*6);
            echo '<div class="tx360-item">';
            echo '<div class="tx360-line"><strong title="'.$esc($name).'">'.$esc($name).'</strong>';
            if($group==='older')echo '<span class="tx360-rate '.$class.'">'.($pct===null?'N/D':number_format($pct,2).'%').'</span>';
            echo '</div>';
            if($group==='m1'){
                $prevPct=($row['ins']??0)>0?100*(float)($row['prevent']??0)/(float)$row['ins']:null;
                $prevBar=$prevPct===null?0:min(100,$prevPct*6);
                echo '<div class="tx360-m1-bars">';
                echo '<div class="tx360-m1-col"><div class="tx360-m1-label"><span>M1</span><b class="tx360-rate '.$class.'">'.($pct===null?'N/D':number_format($pct,2).'%').'</b></div><div class="tx360-track"><div class="tx360-fill '.$class.'" style="width:'.$bar.'%"></div></div></div>';
                echo '<div class="tx360-m1-col"><div class="tx360-m1-label"><span>Preventivo</span><b class="tx360-prevent-label">'.($prevPct===null?'N/D':number_format($prevPct,2).'%').'</b></div><div class="tx360-track"><div class="tx360-fill tx360-prevent-fill" style="width:'.$prevBar.'%"></div></div></div>';
                echo '</div>';
            }else echo '<div class="tx360-track"><div class="tx360-fill '.$class.'" style="width:'.$bar.'%"></div></div>';
            echo '<div class="tx360-line tx360-mini"><span>'.number_format((float)$row['nppf']).' / '.number_format((float)$row['ins']).' instalaciones</span>';
            if($group==='m1')echo '<span>Prev. '.number_format((float)$row['prevent']).'</span>';
            echo '</div></div>';
        }
        echo '</div></div>';
    }
}
if (!function_exists('tx360_render_cluster_card')) {
    function tx360_render_cluster_card(array $tx360, string $which): void {
        $esc=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');
        $isTop=$which==='top';
        echo '<div class="tx360-card tx360-cluster-card" data-half="'.$which.'">';
        echo '<div class="tx360-card-title">'.($isTop?'TOP · Mejor NPPF por Clúster':'BOTTOM · Peor NPPF por Clúster').'</div>';
        echo '<div class="tx360-subtitle">'.($isTop?'Menor':'Mayor').' tasa NPPF · Distrito incluido · Desliza para ver toda la mitad</div>';
        if (!empty($tx360['clusters']['error']))echo '<div class="tx360-message">'.$esc($tx360['clusters']['error']).'</div>';
        echo '<div class="tx360-cluster-count"></div><div class="tx360-cluster-list" tabindex="0" aria-label="Lista desplazable de clústeres"></div>';
        echo '<div class="tx360-package-legend">Orden por tasa NPPF; en empates, primero mayor volumen. Revisa siempre el denominador.</div></div>';
    }
}
if (!function_exists('tx360_render_packages_comparison')) {
    function tx360_render_packages_comparison(array $tx360): void {
        $rank = $tx360['package_rank'] ?? array_slice(array_keys($tx360['packages']['older'] ?? []),0,8);
        $esc = static fn($s) => htmlspecialchars((string)$s, ENT_QUOTES,'UTF-8');
        echo '<div class="tx360-card tx360-package-comparison">';
        echo '<div class="tx360-card-title">NPPF · Paquetes de mayor volumen</div>';
        echo '<div class="tx360-subtitle">Ordenados por instalaciones M4–M2, de mayor a menor. Mismo orden para comparar M1 y Preventivo.</div>';
        if (!$rank) { echo '<div class="tx360-message">Sin instalaciones por paquete para las cosechas seleccionadas.</div></div>'; return; }
        echo '<div class="tx360-package-columns">';
        foreach (['older'=>'M4–M2 confirmado','m1'=>'M1 confirmado','prevent'=>'M1 preventivo'] as $key=>$title) {
            $field = $key==='prevent'?'prevent':'nppf';
            echo '<div class="tx360-package-column"><div class="tx360-package-colhead">'.$esc($title).'</div>';
            foreach($rank as $name) {
                $row=$tx360['packages'][$key][$name] ?? ['ins'=>0,'nppf'=>0,'prevent'=>0];
                $ins=(int)($row['ins']??0);$cases=(int)($row[$field]??0);
                $pct=$ins>0?round(100*$cases/$ins,2):null;
                $bar=$pct===null?0:min(100,$pct*6);
                $cls=$key==='prevent'?'tx360-prevent-fill':tx360_class_rate($pct);
                $rate=$pct===null?'N/D':number_format($pct,2).'%';
                echo '<div class="tx360-package-item">';
                echo '<div class="tx360-package-name" title="'.$esc($name).'">'.$esc($name).'</div>';
                echo '<div class="tx360-package-rate"><strong>'.($key==='prevent'?'<span class="tx360-prevent-label">'.$rate.'</span>':'<span class="tx360-rate '. $cls .'">'.$rate.'</span>').'</strong><span>'.number_format($cases).' / '.number_format($ins).' INS</span></div>';
                echo '<div class="tx360-track"><div class="tx360-fill '.$cls.'" style="width:'.$bar.'%"></div></div>';
                echo '</div>';
            }
            echo '</div>';
        }
        echo '</div><div class="tx360-package-legend">Porcentaje = casos de la cosecha / instalaciones del mismo paquete · Preventivo no se suma a NPPF.</div></div>';
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>STAGING NPPF · Dashboard — TOTALXPEDIENT</title>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/chartjs-plugin-datalabels/2.2.0/chartjs-plugin-datalabels.min.js"></script>
    <link rel="stylesheet" href="assets/css/xpedient-v2.css?v=160">
    <style>
        .dashboard-range-card{
            margin: -8px 0 22px;
            background: rgba(255,255,255,.72);
            border: 1px solid rgba(226,232,240,.95);
            border-radius: 24px;
            padding: 14px 16px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 14px;
            box-shadow: 0 12px 28px rgba(22,28,60,.07);
        }
        .dashboard-range-info{display:flex;align-items:center;gap:12px;flex-wrap:wrap}
        .dashboard-range-label{
            font-size:.68rem;
            text-transform:uppercase;
            letter-spacing:.7px;
            font-weight:900;
            color:#6b7a99;
        }
        .dashboard-range-value{font-weight:900;color:#1a2540}
        .dashboard-range-actions{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
        .range-dropdown{position:relative}
        .range-trigger,.range-action-btn{
            border:0;
            border-radius:999px;
            padding:10px 14px;
            font-weight:900;
            font-family:inherit;
            cursor:pointer;
            text-decoration:none;
            display:inline-flex;
            align-items:center;
            gap:7px;
        }
        .range-trigger{
            color:#fff;
            background:linear-gradient(135deg,#7A2BFF,#FF006C);
            box-shadow:0 10px 22px rgba(122,43,255,.20);
        }
        .range-action-btn{
            color:#1a2540;
            background:#eef4ff;
            border:1px solid #dbe4f0;
        }
        .range-action-btn.active{
            color:#fff;
            background:linear-gradient(135deg,#7A2BFF,#FF006C);
            border-color:transparent;
        }
        .range-panel{
            display:none;
            position:absolute;
            left:0;
            top:46px;
            z-index:50;
            width:335px;
            background:#fff;
            border:1px solid #e2e8f0;
            border-radius:22px;
            padding:16px;
            box-shadow:0 24px 50px rgba(15,23,42,.18);
        }
        .range-dropdown.open .range-panel{display:block}
        .range-panel-title{
            font-size:.82rem;
            font-weight:900;
            color:#1a2540;
            margin-bottom:12px;
        }
        .calendar-grid-real{
            display:grid;
            grid-template-columns:repeat(7,1fr);
            gap:6px;
        }
        .calendar-weekday{
            font-size:.66rem;
            font-weight:900;
            text-align:center;
            color:#6b7a99;
            text-transform:uppercase;
        }
        .calendar-empty{min-height:34px}
        .calendar-day{
            border:1px solid #e2e8f0;
            background:#f8fafc;
            border-radius:12px;
            min-height:34px;
            font-weight:900;
            color:#1a2540;
            cursor:pointer;
        }
        .calendar-day:hover{border-color:#7A2BFF;background:#f3e8ff}
        .calendar-day.in-range{background:#ede9fe;border-color:#c4b5fd}
        .calendar-day.selected-start,.calendar-day.selected-end{
            background:linear-gradient(135deg,#7A2BFF,#FF006C);
            border-color:transparent;
            color:#fff;
        }
        .range-summary{
            margin:12px 0 10px;
            color:#6b7a99;
            font-size:.78rem;
            font-weight:800;
        }
        .range-actions{
            display:flex;
            justify-content:flex-end;
            gap:10px;
            align-items:center;
        }
        .range-actions button{
            border:0;
            border-radius:999px;
            padding:10px 14px;
            font-weight:900;
            color:#fff;
            background:linear-gradient(135deg,#7A2BFF,#FF006C);
            cursor:pointer;
        }
        .hierarchy-card{
            margin: 0 0 22px;
            background: rgba(255,255,255,.78);
            border: 1px solid rgba(226,232,240,.95);
            border-radius: 24px;
            padding: 16px;
            box-shadow: 0 12px 28px rgba(22,28,60,.07);
        }
        .hierarchy-head{display:flex;align-items:flex-start;justify-content:space-between;gap:14px;flex-wrap:wrap;margin-bottom:12px}
        .hierarchy-title{font-size:.82rem;text-transform:uppercase;letter-spacing:.7px;font-weight:900;color:#6b7a99}
        .hierarchy-current{font-weight:900;color:#1a2540;font-size:1rem}
        .hierarchy-form{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
        .hierarchy-select{
            min-width:360px;
            max-width:100%;
            border:1px solid #dbe4f0;
            border-radius:999px;
            padding:12px 14px;
            background:#fff;
            color:#1a2540;
            font-family:inherit;
            font-weight:800;
        }
        .hierarchy-btn,.hierarchy-clear{
            border:0;
            border-radius:999px;
            padding:12px 16px;
            font-weight:900;
            font-family:inherit;
            cursor:pointer;
            text-decoration:none;
            display:inline-flex;
            align-items:center;
            gap:7px;
        }
        .hierarchy-btn{color:#fff;background:linear-gradient(135deg,#7A2BFF,#FF006C)}
        .hierarchy-clear{color:#1a2540;background:#eef4ff;border:1px solid #dbe4f0}
        .hierarchy-note{font-size:.78rem;color:#6b7a99;font-weight:800}

        .hierarchy-performance-card{
            margin: 0 0 22px;
        }
        .hierarchy-performance-head{
            display:flex;
            justify-content:space-between;
            align-items:flex-start;
            gap:12px;
            flex-wrap:wrap;
            margin-bottom:12px;
        }
        .hierarchy-performance-sub{
            font-size:.74rem;
            color:#6b7a99;
            font-weight:900;
            text-transform:uppercase;
            letter-spacing:.7px;
        }
        .hierarchy-performance-wrap{
            height:280px;
            position:relative;
        }
        .hierarchy-performance-note{
            color:#6b7a99;
            font-size:.76rem;
            font-weight:800;
            margin-top:8px;
        }


        .cumplimiento-list{
            display:flex;
            flex-direction:column;
            gap:12px;
            margin-top:14px;
        }
        .cumplimiento-row{
            display:grid;
            grid-template-columns:150px 1fr 130px;
            align-items:center;
            gap:12px;
        }
        .cumplimiento-name{
            font-size:.78rem;
            font-weight:900;
            color:#1a2540;
            text-transform:uppercase;
            white-space:nowrap;
            overflow:hidden;
            text-overflow:ellipsis;
        }
        .cumplimiento-track{
            height:20px;
            background:#EEF2FF;
            border-radius:999px;
            overflow:hidden;
            border:1px solid #E0E3EA;
        }
        .cumplimiento-fill{
            height:100%;
            border-radius:999px;
            min-width:4px;
        }
        .cumplimiento-fill.ok{background:linear-gradient(90deg,#00A6FF,#00E5FF);}
        .cumplimiento-fill.warn{background:linear-gradient(90deg,#7A2BFF,#B026FF);}
        .cumplimiento-fill.risk{background:linear-gradient(90deg,#FF006C,#FF4FA3);}
        .cumplimiento-fill.neutral{background:linear-gradient(90deg,#64748B,#CBD5E1);}

        .cumplimiento-track{ position:relative; }
        .cumplimiento-fill{ position:relative; overflow:hidden; }
        .cumplimiento-bar-block{
            display:flex;
            flex-direction:column;
            gap:4px;
            min-width:0;
        }
        .cumplimiento-resneg-divider{
            position:absolute;
            top:1px;
            bottom:1px;
            width:3px;
            background:#111827;
            border-radius:999px;
            transform:translateX(-1.5px);
            box-shadow:0 0 0 1px rgba(255,255,255,.85);
            z-index:5;
            pointer-events:none;
        }
        .cumplimiento-mix{
            font-size:.66rem;
            color:#6b7280;
            font-weight:900;
            line-height:1.1;
            white-space:nowrap;
            overflow:hidden;
            text-overflow:ellipsis;
        }

        .cumplimiento-metric{
            font-size:.86rem;
            font-weight:950;
            color:#1a2540;
            text-align:right;
            white-space:nowrap;
        }
        .cumplimiento-sub{
            font-size:.68rem;
            color:#6b7a99;
            font-weight:800;
            margin-left:6px;
        }


        
        .top-productividad-grid{
            display:grid;
            grid-template-columns:minmax(0,1fr) minmax(0,1fr);
            gap:18px;
            margin:20px 0 0;
        }
        .top-productividad-card{
            padding:20px;
            overflow:hidden;
        }
        .top-productividad-head{
            display:flex;
            justify-content:space-between;
            align-items:flex-start;
            gap:12px;
            margin-bottom:12px;
        }
        .top-productividad-title{
            font-size:1rem;
            font-weight:950;
            color:#1a2540;
        }
        .top-productividad-sub{
            font-size:.68rem;
            text-transform:uppercase;
            letter-spacing:.08em;
            font-weight:900;
            color:#6b7a99;
            margin-top:4px;
        }

        /* INDEX: comparativos KPI compactos, no afectan otros módulos. */
        .kpi-grid-main .kpi-card:has(.tx-kpi-compare){display:flex;flex-direction:column;}
        .kpi-grid-main .kpi-card .tx-kpi-compare{width:100%;box-sizing:border-box;
            margin-top:auto;padding:7px 9px 5px;background:#f7f9ff;
            border:1px solid #e5eafd;border-radius:12px;
            font-variant-numeric:tabular-nums;min-width:0;}
        .tx-kpi-compare-row{display:flex;justify-content:space-between;align-items:center;
            flex-wrap:wrap;gap:2px 5px;margin:3px 0;}
        .tx-kpi-compare-row span{font-size:.62rem;color:#60718f;font-weight:800;white-space:nowrap;}
        .tx-kpi-compare-row strong{font-size:.78rem;font-weight:950;white-space:nowrap;}
        .tx-kpi-change-up{color:#047857;}.tx-kpi-change-flat{color:#b7791f;}
        .tx-kpi-change-down{color:#dc2626;}.tx-kpi-change-na{color:#64748b;}
        .tx-kpi-compare-period{font-size:.56rem;line-height:1.35;color:#71819c;
            border-top:1px solid #e5eafd;margin-top:5px;padding-top:5px;overflow-wrap:anywhere;}
        /* Ordenación local de las 4 tablas: encabezados accesibles; badge no se renumera. */
        .top-productividad-table .tx-index-sort{display:inline-flex;gap:3px;align-items:center;
            width:100%;max-width:100%;border:0;background:transparent;color:inherit;
            text-align:inherit;justify-content:flex-start;padding:0;font:inherit;font-weight:inherit;
            text-transform:inherit;letter-spacing:inherit;cursor:pointer;line-height:1.2;}
        .top-productividad-table th:nth-child(n+6) .tx-index-sort{justify-content:flex-end;text-align:right;}
        .top-productividad-table .tx-index-sort:hover{color:#7a2bff;}
        .top-productividad-table .tx-index-sort:focus-visible{outline:2px solid #7a2bff;outline-offset:2px;border-radius:3px;}
        .top-productividad-table .tx-index-sort-arrow{font-size:.70rem;color:#7a2bff;opacity:.65;flex:0 0 auto;}
        .top-productividad-table th[aria-sort="ascending"] .tx-index-sort-arrow,
        .top-productividad-table th[aria-sort="descending"] .tx-index-sort-arrow{opacity:1;}
        @media(max-width:1250px){.tx-kpi-compare-row strong{font-size:.70rem;}}

        .top-productividad-table{
            width:100%;
            border-collapse:collapse;
            font-size:.68rem;
            table-layout:fixed;
        }
        .top-productividad-table th{
            text-align:left;
            padding:7px 6px;
            color:#6b7a99;
            text-transform:uppercase;
            letter-spacing:.05em;
            font-size:.64rem;
            border-bottom:1px solid #e2e8f4;
        }
        .top-productividad-table td{
            padding:7px 6px;
            border-bottom:1px solid #edf2fb;
            color:#1a2540;
            font-weight:800;
            vertical-align:middle;
        }
        
        .top-productividad-table-wrap{
            width:100%;
            max-width:100%;
            overflow-x:hidden;
        }
        .top-productividad-table th:nth-child(1),
        .top-productividad-table td:nth-child(1){width:6%;}
        .top-productividad-table th:nth-child(2),
        .top-productividad-table td:nth-child(2){width:29%;}
        .top-productividad-table th:nth-child(3),
        .top-productividad-table td:nth-child(3){width:10%;}
        .top-productividad-table th:nth-child(4),
        .top-productividad-table td:nth-child(4){width:19%;}
        .top-productividad-table th:nth-child(5),
        .top-productividad-table td:nth-child(5){width:10%;}
        .top-productividad-table th:nth-child(6),
        .top-productividad-table td:nth-child(6){width:10%;}
        .top-productividad-table th:nth-child(7),
        .top-productividad-table td:nth-child(7){width:9%;}
        .top-productividad-table th:nth-child(8),
        .top-productividad-table td:nth-child(8){width:7%;}
        .top-productividad-table .seller-antiguedad{
            white-space:nowrap;
            color:#516381;
            font-size:.69rem;
            font-weight:800;
        }
        @media(max-width:1100px){
            .top-productividad-table-wrap{overflow-x:auto;}
            .top-productividad-table{min-width:640px;}
        }

.top-productividad-table tr:last-child td{
            border-bottom:0;
        }
        .seller-name{
            font-weight:950;
            max-width:180px;
            white-space:nowrap;
            overflow:hidden;
            text-overflow:ellipsis;
        }
        .seller-district{
            color:#6b7a99;
            font-weight:850;
            white-space:nowrap;
        }
        .seller-small{
            color:#334155;
            font-weight:850;
            max-width:145px;
            white-space:nowrap;
            overflow:hidden;
            text-overflow:ellipsis;
        }
        .seller-num{
            text-align:right;
            white-space:nowrap;
        }
        .seller-prod{
            display:flex;
            flex-direction:column;
            align-items:flex-end;
            gap:4px;
        }
        .sparkline{
            display:flex;
            align-items:flex-end;
            gap:2px;
            height:16px;
            min-width:46px;
        }
        .sparkline span{
            display:block;
            width:5px;
            min-height:3px;
            border-radius:3px 3px 0 0;
            background:linear-gradient(180deg,#00E5FF,#00A6FF);
        }
        .top-offender .sparkline span{
            background:linear-gradient(180deg,#FF4FA3,#FF006C);
        }
        .rank-badge{
            width:22px;
            height:22px;
            border-radius:999px;
            display:inline-flex;
            align-items:center;
            justify-content:center;
            font-size:.68rem;
            font-weight:950;
            color:white;
            background:linear-gradient(135deg,#00A6FF,#00E5FF);
        }
        .top-offender .rank-badge{
            background:linear-gradient(135deg,#FF006C,#FF4FA3);
        }
        @media(max-width:1100px){
            .top-productividad-grid{
                grid-template-columns:1fr;
            }
        }


        /* INDEX 2026-10-23 · Reconocimiento visible: nombres COMPLETOS.
         * Nunca recortar con puntos suspensivos nombres de coach, vendedor ni
         * responsables. Celdas multilínea de alto automático; tablas ordenables.
         * No se modifica ninguna consulta, filtro, productividad ni posición #.
         */
        .top-productividad-card .top-productividad-table .seller-name,
        .top-productividad-card .top-productividad-table .seller-small{
            display:block;
            width:100%;
            max-width:none;
            white-space:normal;
            overflow:visible;
            text-overflow:clip;
            overflow-wrap:anywhere;
            word-break:normal;
            line-height:1.35;
        }
        .top-productividad-card .top-productividad-table .seller-name{
            font-size:.75rem;
            font-weight:950;
        }
        .top-productividad-card .top-productividad-table .seller-small{
            font-size:.70rem;
            font-weight:850;
        }
        .top-productividad-card .top-productividad-table .seller-district{
            display:block;
            white-space:normal;
            overflow-wrap:anywhere;
            line-height:1.32;
        }
        .top-productividad-card .top-productividad-table th,
        .top-productividad-card .top-productividad-table td{
            overflow-wrap:anywhere;
        }
        .top-productividad-card .top-productividad-table th .tx-index-sort{
            white-space:normal;
            flex-wrap:wrap;
        }
        .top-productividad-card .top-productividad-table td{
            padding-top:10px;
            padding-bottom:10px;
        }
        /* En pantallas intermedias no comprimir ocho columnas en media tarjeta. */
        @media (max-width:1450px){
            .top-productividad-grid{grid-template-columns:minmax(0,1fr);}
        }

.dashboard-analytics-grid{
            display:grid;
            gap:18px;
            align-items:stretch;
            margin:0 0 22px;
            width:100%;
            max-width:100%;
            overflow:hidden;
        }
        .dashboard-analytics-grid.with-channel{
            /*
             * Admin/Regional/Director Distrital:
             * Cumplimiento inferior 28% | Cumplimiento por canal 28% | ARPU 28% | Mix instalaciones 16%.
             * ARPU necesita más ancho para mostrar completo el último mes.
             */
            grid-template-columns:minmax(0, 28fr) minmax(0, 28fr) minmax(0, 28fr) minmax(0, 16fr);
        }
        .dashboard-analytics-grid.with-hc-bottom{
            /*
             * Líder/Coach/Vendedor:
             * Cumplimiento inferior | Headcount | Mix ventas | Mix instalaciones
             */
            grid-template-columns:minmax(0, 3fr) minmax(0, 3fr) minmax(0, 2fr) minmax(0, 2fr);
        }
        .dashboard-analytics-grid > .evo-card,
        .dashboard-analytics-grid > .kpi-card,
        .dashboard-analytics-grid > .chart-card{
            margin:0;
            min-width:0;
            height:100%;
        }
        .dashboard-analytics-grid .chart-wrap{
            min-height:230px;
        }
        .dashboard-analytics-grid .kpi-speed-layout{
            min-height:230px;
        }
        .dashboard-analytics-grid .chart-card{
            padding:18px;
        }
        .arpu-card .chart-wrap{
            min-height:230px;
        }
        .dashboard-analytics-grid.with-channel .arpu-card .chart-wrap{
            min-height:245px;
        }
        .dashboard-analytics-grid.with-channel .chart-card:last-child{
            padding:14px 10px;
        }
        .dashboard-analytics-grid.with-channel .chart-card:last-child .chart-title{
            font-size:.78rem;
            line-height:1.15;
        }
        .dashboard-analytics-grid.with-channel .chart-card:last-child .chart-wrap{
            min-height:245px;
        }

        /* FIX 04-NOV-2026: dos niveles analíticos, sin comprimir ARPU ni Mix. */
        .dashboard-analytics-grid.with-channel{
            grid-template-columns:minmax(0,30fr) minmax(0,30fr) minmax(0,20fr) minmax(0,20fr);
            align-items:stretch;
        }
        .dashboard-insight-grid{
            display:grid;
            grid-template-columns:minmax(0,2.2fr) minmax(0,1fr) minmax(0,1fr);
            gap:18px;
            align-items:stretch;
            margin:0 0 22px;
            width:100%;
        }
        .dashboard-insight-grid > .chart-card{
            min-width:0;min-height:290px;max-width:100%;margin:0;
            box-sizing:border-box;display:flex;flex-direction:column;justify-content:space-between;
        }
        .dashboard-insight-grid .chart-wrap{min-height:245px;max-width:100%;}
        .dashboard-insight-grid .arpu-card .chart-wrap{min-height:255px;}
        .dashboard-insight-grid .tx-historical-scroll{min-width:0;max-width:100%;}
        .tx-compare-card{padding:17px 13px;}
        .tx-compare-card .chart-title{font-size:.84rem;line-height:1.24;font-weight:900;}
        .tx-compare-subtitle{font-size:.67rem;color:#64748b;line-height:1.3;margin:5px 0 10px;}
        .tx-compare-list{display:flex;flex-direction:column;gap:14px;}
        .tx-compare-item{display:flex;flex-direction:column;gap:5px;min-width:0;}
        .tx-compare-line{display:flex;align-items:baseline;justify-content:space-between;gap:5px;}
        .tx-compare-name{font-weight:900;font-size:.69rem;color:#17213d;line-height:1.2;
            overflow-wrap:anywhere;min-width:0;}
        .tx-compare-values{font-size:.64rem;font-weight:800;color:#475569;white-space:nowrap;text-align:right;}
        .tx-compare-graph{position:relative;height:10px;background:#edf1fa;border-radius:8px;overflow:hidden;}
        .tx-compare-graph:after{content:'';position:absolute;top:0;bottom:0;left:50%;width:1px;background:#98a6c4;z-index:2;}
        .tx-compare-bar{position:absolute;top:0;bottom:0;border-radius:6px;min-width:2px;}
        .tx-compare-bar.positive{left:50%;background:linear-gradient(90deg,#1dabf4,#00d6e9);}
        .tx-compare-bar.negative{right:50%;background:linear-gradient(270deg,#fb4384,#ff006c);}
        .tx-compare-bar.flat{left:calc(50% - 1px);background:#94a3b8;}
        .tx-compare-delta{display:flex;justify-content:space-between;align-items:center;gap:7px;font-size:.67rem;}
        .tx-compare-delta strong{font-weight:950;white-space:nowrap;}
        .tx-compare-delta .positive{color:#068caa;}
        .tx-compare-delta .negative{color:#dc236a;}
        .tx-compare-delta .flat{color:#64748b;}
        .tx-compare-legend{display:flex;gap:10px;flex-wrap:wrap;margin-top:10px;font-size:.64rem;color:#64748b;}
        .tx-compare-footer{margin-top:auto;padding-top:13px;font-size:.67rem;line-height:1.35;color:#64748b;}
        .tx-compare-empty{font-size:.76rem;line-height:1.4;color:#64748b;padding:10px 0;}
        .tx-mix-prev-summary{font-size:.74rem;color:#40506c;display:flex;justify-content:center;gap:12px;flex-wrap:wrap;padding:8px 0;}
        .tx-mix-prev-summary strong{color:#182443;}
        .tx-mix-prev-change{font-size:.70rem;color:#64748b;text-align:center;line-height:1.5;}
        @media(max-width:1420px){
            .dashboard-analytics-grid.with-channel{grid-template-columns:repeat(2,minmax(0,1fr));}
            .dashboard-insight-grid{grid-template-columns:minmax(0,1.8fr) minmax(0,1fr) minmax(0,1fr);}
        }
        @media(max-width:1040px){
            .dashboard-insight-grid{grid-template-columns:repeat(2,minmax(0,1fr));}
            .dashboard-insight-grid .arpu-card{grid-column:1 / -1;}
        }
        @media(max-width:760px){
            .dashboard-analytics-grid.with-channel,.dashboard-insight-grid{grid-template-columns:minmax(0,1fr);}
            .dashboard-insight-grid .arpu-card{grid-column:auto;}
        }

        .cumplimiento-panel{
            padding:20px;
        }
        .cumplimiento-panel .hierarchy-performance-head{
            margin-bottom:8px;
        }
        .cumplimiento-panel .chart-title{
            font-size:.92rem;
            line-height:1.15;
            font-weight:900;
        }
        .cumplimiento-panel .hierarchy-performance-sub,
        .cumplimiento-panel .hierarchy-performance-note{
            font-size:.64rem;
            line-height:1.15;
        }
        .cumplimiento-panel .cumplimiento-list{
            gap:13px;
            margin-top:12px;
        }
        .cumplimiento-panel .cumplimiento-row{
            display:grid;
            grid-template-columns:1fr auto;
            gap:5px 10px;
            align-items:end;
        }
        .cumplimiento-panel .cumplimiento-name{
            font-size:.72rem;
            grid-column:1;
            grid-row:1;
        }
        .cumplimiento-panel .cumplimiento-track{
            height:22px;
            grid-column:1 / -1;
            grid-row:2;
            box-shadow: inset 0 1px 3px rgba(15,23,42,.08);
        }
        .cumplimiento-panel .cumplimiento-metric{
            grid-column:2;
            grid-row:1;
            text-align:right;
            font-size:.82rem;
            line-height:1;
            font-weight:950;
        }
        .cumplimiento-panel .cumplimiento-sub{
            font-size:.66rem;
            margin-left:6px;
        }

        .kpi-grid-main{
            display:grid;
            gap:18px;
            align-items:stretch;
            margin:0 0 22px;
            width:100%;
            max-width:100%;
            overflow:hidden;
        }
        .kpi-grid-main.with-hc{
            /*
             * Admin/Regional/Director Distrital:
             * Avance vs Meta | Instalaciones | Ventas | Conversión | Headcount
             * Avance vs Meta y Headcount conservan el mismo ancho porque contienen velocímetro.
             * Las 3 tarjetas centrales son más compactas porque sólo muestran KPI numérico.
             */
            grid-template-columns:minmax(0, 28fr) minmax(0, 14fr) minmax(0, 14fr) minmax(0, 14fr) minmax(0, 28fr);
        }
        .kpi-grid-main.without-hc{
            /*
             * Líder/Coach/Vendedor:
             * Headcount baja al segundo renglón para recuperar proporción visual.
             */
            grid-template-columns:minmax(0, 30fr) minmax(0, 23fr) minmax(0, 23fr) minmax(0, 24fr);
        }
        .kpi-grid-main > .kpi-card{
            margin:0;
            min-width:0;
            height:100%;
        }
        .kpi-grid-main .kpi-speed-layout{
            min-height:150px;
            overflow:hidden;
        }
        .kpi-grid-main .speedometer-container{
            transform:scale(.86);
            transform-origin:center;
        }
        .kpi-grid-main .speed-numbers .speed-val{
            font-size:1.85rem;
        }
        .kpi-grid-main .kpi-val{
            font-size:1.9rem;
        }
        .cumplimiento-panel-canal{
            padding:20px;
        }

        /* Contención general para evitar que tarjetas o gráficas rompan el ancho del dashboard */
        .main{
            max-width:100%;
            overflow-x:hidden;
        }
        .kpi-card,
        .chart-card,
        .evo-card,
        .hierarchy-performance-card{
            min-width:0;
            max-width:100%;
            box-sizing:border-box;
            overflow:hidden;
        }
        /* Semanal: todas las semanas caben en el ancho nativo de cada tarjeta.
           Únicamente la matriz de Participación conserva desplazamiento horizontal. */
        .tx-historical-scroll {max-width:100%;min-width:0;}
        .tx-weekly-scroll {width:100%;overflow:hidden;}
        .tx-weekly-scroll .tx-weekly-evo-inner,
        .tx-weekly-scroll .tx-weekly-arpu-inner {width:100%;max-width:100%;min-width:0;}
        .tx-weekly-scroll .tx-weekly-arpu-inner canvas,
        .tx-weekly-scroll .tx-weekly-evo-inner canvas {max-width:100% !important;}
        .chart-wrap,
        .evo-wrap{
            position:relative;
            width:100%;
            max-width:100%;
            overflow:hidden;
        }
        .chart-wrap canvas,
        .evo-wrap canvas{
            max-width:100% !important;
        }
        .dashboard-analytics-grid .chart-wrap{
            min-height:210px;
        }
        .dashboard-analytics-grid .kpi-speed-layout{
            min-height:210px;
            overflow:hidden;
        }
        .dashboard-analytics-grid .speedometer-container{
            max-width:100%;
            transform:scale(.82);
            transform-origin:center;
        }
        .dashboard-analytics-grid .speed-numbers .speed-val{
            font-size:1.65rem;
        }
        .dashboard-analytics-grid .speed-numbers{
            min-width:96px;
        }
        .dashboard-analytics-grid .chart-title{
            font-size:.88rem;
            line-height:1.15;
        }
        .dashboard-analytics-grid .chart-card{
            display:flex;
            flex-direction:column;
            justify-content:space-between;
        }

        @media(max-width:1200px){
            .kpi-grid-main{
                grid-template-columns:1fr 1fr;
            }
        }

        @media(max-width:1200px){
            .dashboard-analytics-grid{
                grid-template-columns:minmax(0,1fr) minmax(0,1fr);
            }
        }

        @media(max-width:760px){
            .dashboard-analytics-grid,
            .kpi-grid-main{
                grid-template-columns:1fr;
            }
        }

        @media(max-width:900px){
            .dashboard-range-card{align-items:flex-start;flex-direction:column}
            .range-panel{left:auto;right:0;width:320px}
            .hierarchy-select{min-width:100%}
        }

        /* ── GEORREFERENCIA TOTALXPEDIENT ───────────────────────────── */
        .geo-card{
            margin-top:22px;
            padding:20px;
            border-radius:22px;
            background:rgba(255,255,255,.86);
            border:1px solid rgba(122,43,255,.12);
            box-shadow:0 18px 45px rgba(35,20,80,.12);
            overflow:hidden;
        }
        .geo-header{
            display:flex;
            align-items:flex-start;
            justify-content:space-between;
            gap:16px;
            margin-bottom:14px;
        }
        .geo-title{
            font-weight:900;
            font-size:1.05rem;
            color:#17213a;
            letter-spacing:.02em;
        }
        .geo-subtitle{
            margin-top:4px;
            font-size:.74rem;
            font-weight:800;
            color:#6b7a99;
            text-transform:uppercase;
            letter-spacing:.08em;
        }
        .geo-filter{
            margin:10px 0 14px;
            padding:12px 14px;
            border-radius:18px;
            background:linear-gradient(135deg,rgba(0,166,255,.07),rgba(122,43,255,.07));
            border:1px solid rgba(122,43,255,.12);
        }
        .geo-filter-top{
            display:flex;
            align-items:center;
            justify-content:space-between;
            gap:12px;
            margin-bottom:10px;
        }
        .geo-filter-title{
            font-size:.72rem;
            font-weight:950;
            color:#17213a;
            text-transform:uppercase;
            letter-spacing:.08em;
        }
        .geo-filter-actions{
            display:flex;
            align-items:center;
            gap:8px;
            flex-wrap:wrap;
        }
        .geo-filter-clear,
        .geo-filter-btn{
            border:0;
            border-radius:999px;
            padding:8px 12px;
            font-size:.68rem;
            font-weight:950;
            text-transform:uppercase;
            letter-spacing:.06em;
            cursor:pointer;
            text-decoration:none;
        }
        .geo-filter-btn{
            color:white;
            background:linear-gradient(90deg,var(--magenta),var(--purple));
            box-shadow:0 8px 18px rgba(122,43,255,.18);
        }
        .geo-filter-clear{
            color:#6b7a99;
            background:rgba(255,255,255,.75);
            border:1px solid rgba(107,122,153,.18);
        }
        .geo-channel-pills{
            display:flex;
            align-items:center;
            flex-wrap:wrap;
            gap:8px;
            max-height:92px;
            overflow:auto;
            padding-right:4px;
        }
        .geo-channel-pill{
            display:inline-flex;
            align-items:center;
            gap:6px;
            padding:8px 10px;
            border-radius:999px;
            background:rgba(255,255,255,.72);
            border:1px solid rgba(122,43,255,.13);
            color:#24314d;
            font-size:.7rem;
            font-weight:900;
            cursor:pointer;
            user-select:none;
        }
        .geo-channel-pill input{accent-color:#7A2BFF;}
        .geo-channel-pill.active{
            color:#17213a;
            background:linear-gradient(135deg,rgba(255,0,108,.13),rgba(0,166,255,.13));
            border-color:rgba(122,43,255,.28);
        }
        .geo-kpis{
            display:grid;
            grid-template-columns:repeat(6,minmax(140px,1fr));
            gap:10px;
            margin-bottom:14px;
        }
        .geo-kpi{
            padding:12px 14px;
            border-radius:16px;
            background:linear-gradient(135deg,rgba(122,43,255,.08),rgba(0,166,255,.08));
            border:1px solid rgba(122,43,255,.12);
        }
        .geo-kpi span{
            display:block;
            font-size:.66rem;
            font-weight:900;
            color:#6b7a99;
            text-transform:uppercase;
            letter-spacing:.08em;
        }
        .geo-kpi strong{
            display:block;
            margin-top:4px;
            font-size:1.25rem;
            color:#17213a;
            font-weight:950;
        }
        .geo-kpi small{
            display:block;
            margin-top:2px;
            font-size:.68rem;
            color:#6b7a99;
            font-weight:800;
        }
        .geo-map-wrap{position:relative;}
        .geo-legend{
            position:absolute;
            right:14px;
            bottom:14px;
            z-index:500;
            padding:10px 12px;
            border-radius:14px;
            background:rgba(255,255,255,.92);
            border:1px solid rgba(122,43,255,.14);
            box-shadow:0 10px 25px rgba(35,20,80,.14);
            font-size:.7rem;
            font-weight:900;
            color:#17213a;
        }
        .geo-gradient{
            display:inline-block;
            width:120px;
            height:10px;
            margin:0 7px;
            border-radius:999px;
            background:linear-gradient(90deg,#2878ff,#20e8ff,#4dff5d,#ffe600,#ff2d00);
            vertical-align:middle;
        }
        #txGeoMap{
            height:760px;
            min-height:70vh;
            width:100%;
            border-radius:20px;
            overflow:hidden;
            border:1px solid rgba(122,43,255,.16);
            box-shadow:inset 0 0 0 1px rgba(255,255,255,.45);
            background:#e9edf5;
        }
        .geo-empty{
            height:240px;
            display:flex;
            align-items:center;
            justify-content:center;
            text-align:center;
            border-radius:20px;
            border:1px dashed rgba(107,122,153,.35);
            background:rgba(255,255,255,.5);
            color:#6b7a99;
            font-weight:800;
        }
        @media(max-width:900px){
            .geo-header{flex-direction:column}
            .geo-filter-top{align-items:flex-start;flex-direction:column}
            .geo-kpis{grid-template-columns:1fr}
            #txGeoMap{height:420px}
        }

    
        .evo-card-head{
            display:flex;
            align-items:center;
            justify-content:space-between;
            gap:14px;
            flex-wrap:wrap;
        }
        .evo-toggle{
            display:inline-flex;
            gap:6px;
            padding:4px;
            border-radius:999px;
            background:#EEF2FF;
            border:1px solid #E0E3EA;
        }
        .evo-toggle a{
            display:inline-flex;
            align-items:center;
            justify-content:center;
            padding:7px 11px;
            border-radius:999px;
            font-size:.72rem;
            font-weight:900;
            text-decoration:none;
            color:#64748B;
            white-space:nowrap;
        }
        .evo-toggle a.active{
            color:#fff;
            background:linear-gradient(135deg,#7A2BFF,#FF006C);
            box-shadow:0 8px 18px rgba(122,43,255,.18);
        }


        /* Evolución ISO: el total del último período vive en el encabezado,
           no encima de la última barra (evita recorte a la derecha en 42 semanas). */
        .tx-evo-caption-row {
            display:flex;
            align-items:center;
            justify-content:space-between;
            flex-wrap:wrap;
            gap:7px 10px;
            margin-bottom:6px;
        }
        .tx-evo-caption-row .evo-sub { margin-bottom:0; }
        .tx-evo-last-total {
            display:inline-flex;
            align-items:center;
            gap:7px;
            padding:5px 10px;
            background:#f0eeff;
            border:1px solid #ddd6fe;
            border-radius:999px;
            color:#483679;
            font-size:11px;
            font-weight:800;
            line-height:1.2;
            white-space:nowrap;
            font-variant-numeric:tabular-nums;
        }
        .tx-evo-last-total strong {
            font-size:13px;
            font-weight:950;
            color:#17213a;
        }
        .tx-evo-last-total[hidden] { display:none; }

        /* INDEX – última etiqueta ARPU protegida contra recorte. */
        .tx-arpu-ultimo { display:flex;justify-content:space-between;align-items:baseline;
            flex-wrap:wrap;gap:5px 8px;margin:6px 0 3px;padding:7px 9px;
            background:rgba(122,43,255,.055);border:1px solid rgba(122,43,255,.12);border-radius:10px; }
        .tx-arpu-ultimo span {font-size:.65rem;font-weight:800;color:#617291;}
        .tx-arpu-ultimo strong {font-size:.90rem;font-weight:950;color:#152642;white-space:nowrap;}
        .tx-evo-source-note {font-size:.70rem;color:#64748b;margin:9px 0 3px;line-height:1.5;}
        .tx-evo-error {font-size:.72rem;color:#b91c1c;margin:8px 0;font-weight:800;}
        .tx-evo-table-scroll {
            width:100%;
            max-width:100%;
            overflow-x:scroll !important;
            overflow-y:hidden;
            scrollbar-width:auto;
            scrollbar-gutter:stable both-edges;
            padding-bottom:8px;
            overscroll-behavior-x:contain;
            -webkit-overflow-scrolling:touch;
        }
        .tx-evo-table-scroll::-webkit-scrollbar{height:12px;}
        .tx-evo-table-scroll::-webkit-scrollbar-track{background:#eef2f8;border-radius:999px;}
        .tx-evo-table-scroll::-webkit-scrollbar-thumb{background:#9aa8bf;border-radius:999px;border:2px solid #eef2f8;}
        .tx-evo-table-scroll::-webkit-scrollbar-thumb:hover{background:#71819b;}
        .tx-evo-participacion-table {min-width:1040px;width:max-content !important;table-layout:auto;}
        .tx-evo-participacion-table th:first-child, .tx-evo-participacion-table td:first-child {
            position:sticky;left:0;z-index:2;background:#f0f5ff;min-width:130px;
            box-shadow:2px 0 4px rgba(15,23,42,.06);
        }
        .tx-evo-participacion-table td:first-child {background:#fff;}
        .tx-evo-participacion-table tr:last-child td:first-child {background:#e8f0fe;}
        .tx-evo-participacion-table th:not(:first-child) {min-width:67px;}
        .tx-evo-participacion-table td:not(:first-child) {min-width:67px;}
        .evo-toggle {flex-wrap:wrap;}
        /* TalIA navegabilidad v2.1: dos matrices independientes en su tarjeta.
           minmax(0,1fr) impide que el contenido de 10 meses empuje Instalaciones fuera.
           Sólo afecta Participación; NO cambia la grilla de gráficas Evolución. */
        #txEvoParticipationCard .tx-participacion-grid {
            display:grid;
            grid-template-columns:repeat(2,minmax(0,1fr));
            gap:22px;
            width:100%;
            max-width:100%;
            align-items:start;
        }
        #txEvoParticipationCard .tx-participacion-grid > div {
            min-width:0;
            max-width:100%;
            width:100%;
            overflow:hidden;
        }
        #txEvoParticipationCard .tx-evo-table-scroll {
            display:block;
            width:100%;
            min-width:0;
            max-width:100%;
            overflow-x:auto !important;
            overflow-y:hidden;
            box-sizing:border-box;
            scrollbar-width:thin;
            scrollbar-color:#8b9db7 #eef2f8;
            scrollbar-gutter:auto;
            -webkit-overflow-scrolling:touch;
            touch-action:pan-x pan-y;
        }
        #txEvoParticipationCard .tx-evo-participacion-table {
            width:max-content !important;
            min-width:100%;
            table-layout:auto;
        }
        #txEvoParticipationCard .tx-evo-participacion-table th,
        #txEvoParticipationCard .tx-evo-participacion-table td {white-space:nowrap;}
        #txEvoParticipationCard .tx-evo-participacion-table th:first-child,
        #txEvoParticipationCard .tx-evo-participacion-table td:first-child {min-width:130px;}
        .tx-participacion-nav {
            display:flex;
            justify-content:space-between;
            align-items:center;
            gap:10px;
            flex-wrap:wrap;
            margin-bottom:7px;
        }
        .tx-participacion-nav-controls {display:inline-flex;align-items:center;gap:7px;}
        .tx-participacion-nav-label {font-size:.63rem;font-weight:700;color:#71809d;white-space:nowrap;}
        .tx-participacion-arrow {
            width:29px;height:28px;display:inline-flex;align-items:center;justify-content:center;
            border:1px solid #d8def0;background:#f0f4ff;border-radius:9px;
            color:#6f28cf;font-size:1rem;font-weight:900;cursor:pointer;
        }
        .tx-participacion-arrow:hover:not(:disabled){background:#e7deff;border-color:#ae8aff;}
        .tx-participacion-arrow:disabled{opacity:.3;cursor:default;}
        .tx-participacion-arrow:focus-visible,
        #txEvoParticipationCard .tx-evo-table-scroll:focus-visible{outline:2px solid #8237e8;outline-offset:2px;}
        @media(max-width:900px){
            #txEvoParticipationCard .tx-participacion-grid{grid-template-columns:minmax(0,1fr);}
        }

        /* Navegación homologada a Ranking Productividad — sin tocar sidebar */
        .tx-nav-card{position:relative;overflow:visible;flex-wrap:wrap;z-index:80;}
        .tx-nav-actions{gap:7px;justify-content:flex-end;}
        .tx-nav-modes{display:inline-flex;gap:5px;margin-right:6px;}
        .tx-yoy-toggle{display:inline-flex;align-items:center;gap:6px;text-decoration:none;
            font-size:.72rem;font-weight:850;color:#34436a;padding:7px 10px;
            border:1px solid #cbd5e1;background:#fff;border-radius:999px;white-space:nowrap;}
        .tx-yoy-toggle.is-on{border-color:#8b5cf6;background:#f3e8ff;color:#6d28d9;}
        .tx-yoy-toggle:focus-visible{outline:2px solid #7c3aed;outline-offset:2px;}
        .tx-yoy-checkbox{width:15px;height:15px;border:1.5px solid #94a3b8;border-radius:4px;
            display:inline-flex;align-items:center;justify-content:center;font-size:.73rem;line-height:1;}
        .tx-yoy-toggle.is-on .tx-yoy-checkbox{background:#7c3aed;border-color:#7c3aed;color:white;}
        .tx-yoy-secondary{display:flex;gap:7px;align-items:center;justify-content:space-between;
            font-size:.66rem;color:#64748b;font-weight:850;flex-wrap:wrap;margin:4px 0;}
        .tx-yoy-secondary strong{color:#334155;font-variant-numeric:tabular-nums;}
        /* TalIA YOY: variaciones ejecutivas junto a la barra del año anterior. */
        .tx-yoy-secondary-values{display:flex;align-items:center;justify-content:flex-end;gap:8px;flex-wrap:wrap;text-align:right;}
        .tx-yoy-secondary-detail{display:flex;justify-content:flex-end;gap:8px;flex-wrap:wrap;margin:4px 0 6px;}
        .tx-yoy-pill{display:inline-flex;align-items:center;gap:4px;padding:2px 8px;border-radius:999px;font-size:.66rem;font-weight:800;line-height:1.2;border:1px solid transparent;}
        .tx-yoy-pill.up{color:#047857;background:#ecfdf5;border-color:#a7f3d0;}
        .tx-yoy-pill.down{color:#dc2626;background:#fef2f2;border-color:#fecaca;}
        .tx-yoy-pill.flat{color:#a16207;background:#fffbeb;border-color:#fde68a;}
        .tx-yoy-pill.na{color:#64748b;background:#f8fafc;border-color:#e2e8f0;}
        .tx-yoy-prev-track{height:7px;border-radius:9px;background:#eef2f7;overflow:hidden;border:1px solid #e2e8f0;}
        .tx-yoy-prev-fill{height:100%;background:repeating-linear-gradient(45deg,#94a3b8 0px,#94a3b8 4px,#cbd5e1 4px,#cbd5e1 8px);border-radius:9px;}
        .tx-yoy-legend{font-size:.66rem;color:#64748b;font-weight:800;margin:7px 0 0;line-height:1.35;}
        .tx-yoy-mix{margin-top:6px;padding:8px 10px;border-radius:10px;background:#f8fafc;
            color:#475569;font-size:.73rem;font-weight:800;line-height:1.5;}
        .tx-yoy-table-prior{display:block;font-size:.64rem;color:#64748b;font-weight:650;margin-top:2px;white-space:nowrap;}
        .tx-yoy-missing{font-size:.68rem;color:#64748b;padding:4px 0;}
        @media(max-width:840px){.tx-yoy-toggle{font-size:.67rem;padding:6px 8px;}}
        .tx-nav-button{
            background:#fff; border:1px solid #e4e9f4; border-radius:14px; padding:10px 13px;
            color:#25344f; text-decoration:none; font-size:.78rem;font-weight:900;
            cursor:pointer;display:inline-flex;align-items:center;justify-content:center;
            font-family:inherit;white-space:nowrap;min-height:40px;
        }
        .tx-nav-button:hover:not(.is-disabled){background:#f4eaff;border-color:#cbb7ff;}
        .tx-nav-button.is-active{background:linear-gradient(135deg,#7A2BFF,#FF006C);color:white;border-color:transparent;box-shadow:0 7px 18px rgba(122,43,255,.15);}
        .tx-nav-button.is-disabled,.tx-nav-month-arrow.is-disabled{opacity:.35;pointer-events:none;cursor:default;}
        .tx-nav-dropdown{z-index:75;}
        .tx-nav-panel{z-index:100;left:50%;right:auto;transform:translateX(-50%);top:49px;width:348px;max-width:calc(100vw - 32px);}
        .tx-nav-panel .range-actions{justify-content:space-between;margin-top:12px;}
        .tx-nav-month-title{display:flex;align-items:center;justify-content:space-between;gap:8px;text-align:center;}
        .tx-nav-month-arrow{text-decoration:none;font-size:24px;line-height:1;color:#7629c9;}
        .tx-nav-panel .calendar-day.adjacent-month{opacity:.48;}
        .tx-nav-panel .calendar-day.adjacent-month.in-range,
        .tx-nav-panel .calendar-day.adjacent-month.selected-start,
        .tx-nav-panel .calendar-day.adjacent-month.selected-end{opacity:1;}
        .tx-nav-panel .calendar-day.disabled-date{opacity:.2;cursor:not-allowed;}
        .tx-nav-weekday-grid{margin:13px 0 18px;}
        .tx-nav-weekday{min-height:46px;font-size:.68rem;padding:0 2px;}
        .tx-nav-panel .tx-nav-full-btn{display:inline-flex;align-items:center;border:0;border-radius:999px;padding:10px 12px;background:#f1eaff;color:#6d28d9;font-size:.74rem;font-weight:850;text-decoration:none;cursor:pointer;}
        .tx-nav-info{margin:-10px 0 18px;padding:0 4px;color:#71809d;font-size:.74rem;}
        @media(max-width:900px){.tx-nav-panel{left:auto;right:0;transform:none;}.tx-nav-actions{justify-content:flex-start;}}

/* INDEX NPPF 360 · dos renglones entre cumplimiento y ARPU */
.tx360-section{grid-column:1/-1;min-width:0;margin:16px 0 4px;color:#172c4a}
.tx360-heading{display:flex;justify-content:space-between;align-items:flex-end;gap:12px;margin:0 0 10px;padding:0 4px}
.tx360-heading strong{display:block;font-weight:800;font-size:15px}
.tx360-heading span,.tx360-heading small{font-size:10px;color:#697c98}
.tx360-toprow{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px}
.tx360-bottomrow{display:grid;grid-template-columns:minmax(0,1.7fr) repeat(3,minmax(0,1fr));gap:12px;margin-top:12px;align-items:stretch}
.tx360-card{background:rgba(255,255,255,.93);border:1px solid #e5eaf6;border-radius:16px;padding:14px 14px 12px;box-shadow:0 5px 16px rgba(21,42,83,.045);min-width:0}
.tx360-card-title{font-size:11px;font-weight:800;color:#172c4a;line-height:1.25}
.tx360-subtitle{color:#72809b;font-size:9px;line-height:1.45;margin:5px 0 8px;min-height:24px}
.tx360-total{font-size:10px;color:#64748b;margin:8px 0 11px}.tx360-total strong{color:#1f3658}.tx360-total em{font-style:normal;color:#b48518;font-weight:750}
.tx360-items{display:flex;flex-direction:column;gap:10px}.tx360-line{display:flex;justify-content:space-between;gap:7px;align-items:baseline;font-size:10px}
.tx360-line strong{font-size:10px;font-weight:800;text-overflow:ellipsis;overflow:hidden;white-space:nowrap;max-width:80%}.tx360-rate{font-weight:800;white-space:nowrap;font-size:10px}
.tx360-rate.good{color:#008eaf}.tx360-rate.warn{color:#b37f00}.tx360-rate.bad{color:#e03879}.tx360-rate.na{color:#8993a5}
.tx360-track{height:10px;background:#e9edf7;border-radius:999px;overflow:hidden;margin:4px 0}.tx360-fill{height:100%;border-radius:999px;background:#21bedf}
.tx360-fill.good{background:#08b8d9}.tx360-fill.warn{background:#9b32eb}.tx360-fill.bad{background:#f14289}.tx360-fill.na{background:#abb5c4}
.tx360-mini{font-size:9px;color:#8090a7}.tx360-trendwrap{position:relative;height:290px;max-width:100%}
.tx360-note{font-size:9px;color:#7b8ba4;line-height:1.45;margin-top:8px}
.tx360-kicker{display:inline-block;background:#fff6cc;color:#8a6a00;border:1px solid #f6da76;border-radius:999px;padding:2px 8px;font-size:9px;font-weight:800;margin-top:6px}
.tx360-packagecard .tx360-subtitle{min-height:24px}.tx360-packagecard .tx360-items{gap:9px}
.tx360-foot{font-size:9px;color:#687a96;padding:8px 4px}.tx360-message{padding:15px;background:#fff;border-radius:12px;color:#a3323b}
@media(max-width:1500px){.tx360-bottomrow{grid-template-columns:1fr 1fr}.tx360-trendcard{grid-column:1/-1}}
@media(max-width:1320px){.tx360-toprow{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:680px){.tx360-toprow,.tx360-bottomrow{grid-template-columns:1fr}.tx360-heading{align-items:flex-start;flex-direction:column}}

/* NPPF 360 v3: paridad visual con cards de Cumplimiento y barras M1 + Preventivo */
.tx360-heading strong{font-size:16px;font-weight:900}
.tx360-heading span,.tx360-heading small{font-size:11px;color:#50627e;font-weight:650}
.tx360-card{padding:18px 16px 16px;border-radius:18px}
.tx360-card-title{font-size:13px;font-weight:900;color:#142541}
.tx360-subtitle{font-size:10.5px;color:#536783;line-height:1.45;min-height:0}
.tx360-total{font-size:12px;font-weight:750;color:#344662;line-height:1.5;margin:9px 0 13px}
.tx360-total strong{font-size:13px;font-weight:900;color:#152945}
.tx360-total em{font-size:11px;font-weight:850}
.tx360-items{gap:12px}
.tx360-line{font-size:12px;color:#172a47;font-weight:750}
.tx360-line strong{font-size:11px;font-weight:900;max-width:77%;white-space:normal;line-height:1.3;overflow-wrap:anywhere}
.tx360-rate{font-size:12px;font-weight:900}
.tx360-track{height:17px;margin:6px 0 5px;background:#e8edf7}
.tx360-fill{min-height:100%}
.tx360-mini{font-size:10.5px;color:#526681;font-weight:700}
.tx360-mini span{line-height:1.35}
.tx360-packagecard .tx360-items{gap:11px}
.tx360-packagecard .tx360-track{height:15px}
.tx360-packagecard .tx360-line strong{font-size:11px}
.tx360-trendwrap{height:305px}
.tx360-trendcard .tx360-card-title{font-size:13px}
.tx360-kicker,.tx360-note,.tx360-foot{font-size:10.5px;font-weight:650}
.tx360-m1-bars{display:grid;grid-template-columns:1fr 1fr;gap:7px;margin:7px 0 5px}
.tx360-m1-col{min-width:0}
.tx360-m1-label{display:flex;justify-content:space-between;align-items:center;gap:3px;font-size:10px;font-weight:850;color:#31445f;margin-bottom:4px}
.tx360-m1-label b{font-size:11px;font-weight:900;white-space:nowrap}
.tx360-m1-col .tx360-track{margin:0;height:11px}
.tx360-prevent-fill{background:linear-gradient(90deg,#f8ca45,#efa51b)!important}
.tx360-prevent-label{color:#a56d00}
.tx360-message{font-size:11px;font-weight:700}
@media(min-width:1501px){.tx360-bottomrow{grid-template-columns:minmax(0,1.7fr) repeat(3,minmax(0,1fr))}}


/* NPPF 360 v4 · distribución 50/50, tendencia rosa frontal y paquetes homogéneos */
.tx360-bottomrow{grid-template-columns:minmax(0,1fr) minmax(0,1fr)!important;align-items:stretch}
.tx360-trendcard,.tx360-package-comparison{min-width:0;grid-column:auto!important}
.tx360-trendwrap{height:350px}
.tx360-package-columns{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}
.tx360-package-column{min-width:0}
.tx360-package-colhead{border-bottom:2px solid #dce6f4;padding:7px 0 9px;font-size:12px;font-weight:900;color:#172a47;min-height:42px}
.tx360-package-item{min-width:0;border-bottom:1px solid #eef2f8;padding:9px 0 7px}
.tx360-package-name{font-size:10px;font-weight:850;color:#243654;line-height:1.35;min-height:32px;overflow-wrap:anywhere}
.tx360-package-rate{display:flex;align-items:baseline;justify-content:space-between;gap:4px;margin-top:3px}
.tx360-package-rate strong{font-size:12px;font-weight:900;white-space:nowrap}
.tx360-package-rate>span{font-size:10px;font-weight:750;color:#536783;white-space:nowrap}
.tx360-package-item .tx360-track{height:13px;margin:5px 0 0}
.tx360-package-legend{margin-top:12px;color:#526681;font-size:10.5px;font-weight:650}
@media(max-width:1100px){.tx360-bottomrow{grid-template-columns:1fr!important}.tx360-package-columns{gap:8px}}
@media(max-width:580px){.tx360-package-columns{grid-template-columns:1fr}.tx360-package-colhead{min-height:0}.tx360-trendwrap{height:310px}}


/* NPPF 360 · Velocidades ordenadas y participación de casos */
.tx360-speedfilters{display:flex;gap:7px;flex-wrap:wrap;margin:9px 0 14px}
.tx360-speedfilters label{font-size:11px;font-weight:800;color:#203755;border:1px solid #dce6f2;background:#f4f7fd;padding:6px 8px;border-radius:9px;cursor:pointer;white-space:nowrap}
.tx360-speedfilters input{accent-color:#ee3986;vertical-align:middle}
.tx360-speedbody{display:grid;grid-template-columns:minmax(0,1.28fr) minmax(180px,.85fr);gap:16px;align-items:center;min-width:0}
.tx360-speedcanvas{height:250px;min-width:0;position:relative}
.tx360-speedlegend{display:flex;flex-direction:column;gap:7px;min-width:0}
.tx360-speedentry{display:grid;grid-template-columns:92px minmax(30px,1fr) 113px;gap:8px;align-items:center;padding:3px 0;border-bottom:1px solid #edf1f7;min-width:0}
.tx360-speedname{display:flex;align-items:center;gap:5px;font-size:10.5px;font-weight:850;color:#213752;white-space:nowrap}
.tx360-speeddot{height:9px;width:9px;flex-shrink:0;border-radius:2px}
.tx360-speedtrack{height:11px;border-radius:99px;background:#e8edf6;overflow:hidden;min-width:0}
.tx360-speedfill{height:100%;border-radius:99px;background:#f0448b}
.tx360-speedvalues{font-size:10px;white-space:nowrap;color:#536985;text-align:right;font-weight:800;font-variant-numeric:tabular-nums}
.tx360-speedvalues strong{color:#1e3653}
@media(max-width:1400px){.tx360-speedbody{grid-template-columns:1fr}.tx360-speedcanvas{height:230px;max-width:360px;width:100%;margin:auto}.tx360-speedentry{grid-template-columns:90px minmax(30px,1fr) 112px}}
@media(max-width:600px){.tx360-speedentry{grid-template-columns:78px minmax(30px,1fr) 104px;gap:5px}.tx360-speedvalues,.tx360-speedname{font-size:9px}}


/* NPPF M4–M2: ranking por clúster */
.tx360-cluster-card .tx360-cluster-list{display:flex;flex-direction:column;gap:10px;margin-top:12px}
.tx360-cluster-card .tx360-cluster-item{min-width:0}
.tx360-cluster-card .tx360-cluster-head{display:flex;align-items:baseline;justify-content:space-between;gap:8px;font-size:11px;font-weight:850;color:#152b4a}
.tx360-cluster-card .tx360-cluster-head strong{overflow:hidden;text-overflow:ellipsis;white-space:nowrap;min-width:0}
.tx360-cluster-card .tx360-cluster-head .tx360-rate{white-space:nowrap;font-size:12px}
.tx360-cluster-card .tx360-cluster-district{display:flex;justify-content:space-between;gap:8px;color:#63748e;font-size:10px;font-weight:750;margin:3px 0 4px}
.tx360-cluster-card .tx360-track{height:14px;margin:0}
.tx360-cluster-card .tx360-package-legend{font-size:10px;margin-top:12px}

/* NPPF GLOBAL COHORT FILTER / CLUSTER SCROLL */
.tx360-global-filter{display:flex;align-items:center;flex-wrap:wrap;gap:8px;margin:4px 4px 13px}
.tx360-global-filter .tx360-filter-title{font-size:12px;font-weight:900;color:#183053;margin-right:3px}
.tx360-global-filter label{font-size:11px;font-weight:800;color:#203755;border:1px solid #dce6f2;background:#fff;padding:7px 10px;border-radius:9px;cursor:pointer;white-space:nowrap}
.tx360-global-filter input{accent-color:#ed3985;vertical-align:middle}
.tx360-selection-hint{color:#65738a;font-size:10px;font-weight:600}
.tx360-cluster-card .tx360-cluster-list{max-height:420px;overflow-y:auto;overscroll-behavior:contain;scrollbar-width:thin;scrollbar-color:#b2c1d6 #edf2f8;padding-right:6px}
.tx360-cluster-count{margin-top:7px;font-size:10px;color:#526681;font-weight:750}
.tx360-cluster-card .tx360-cluster-item{padding-bottom:5px;border-bottom:1px solid #eef1f8}
/* INDEX NPPF · v2026-11-28b: aprovechar toda la altura disponible de la tarjeta. */
.tx360-cluster-card{display:flex;flex-direction:column;min-height:0}
.tx360-cluster-card .tx360-cluster-list{
    flex:1 1 0;min-height:0;max-height:none;overflow-y:auto;
    align-content:flex-start;gap:10px;
}
.tx360-cluster-card .tx360-package-legend{flex:0 0 auto;margin-top:10px}
@media(max-width:1320px){
    /* En dos columnas la fila puede quedar sin una tarjeta alta de referencia. */
    .tx360-cluster-card .tx360-cluster-list{min-height:320px;max-height:540px;flex:1 1 auto}
}
@media(max-width:900px){.tx360-global-filter{gap:5px}.tx360-global-filter label{padding:6px}}
</style>

    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
</head>
<body class="page-dashboard">
<?php
$current_page = 'dashboard';
include __DIR__ . '/includes/sidebar.php';
?>

<main class="main">
  <div role="status" style="border:1px solid #d5b2ed;background:#f5ebff;color:#5d2688;border-radius:11px;padding:10px 15px;margin:0 0 14px;font-weight:800;font-size:13px;">AMBIENTE STAGING NPPF · VISTA DE PRUEBAS · DATOS COMPARTIDOS CON PRODUCCIÓN · Motor v1.2.0 STAGING · Navegación y KPIs generales: misma lógica productiva</div>
    <div class="page-header">
        <div>
            <h2>
                <?php if ($scope_activo): ?>
                    <?= htmlspecialchars($posicion_scope) ?> · <?= htmlspecialchars($nombre_completo_scope) ?>
                <?php else: ?>
                    <?= htmlspecialchars($roles_labels[$rol] ?? $rol) ?> <?= htmlspecialchars($distrito_usuario) ?>
                <?php endif; ?>
            </h2>
            <p><?= htmlspecialchars($dashboard_fecha_label) ?></p>
        </div>
        <div class="user-badge" id="userBadge" onclick="toggleUserMenu(event)">
            <div class="user-avatar"><?= strtoupper(substr($nombre_completo, 0, 1)) ?></div>
            <div>
                <div class="user-name"><?= htmlspecialchars($nombre_completo) ?></div>
                <div class="user-role"><?= htmlspecialchars($roles_labels[$rol] ?? $rol) ?></div>
            </div>
            <span class="user-caret">▾</span>
            <div class="user-dropdown" id="userDropdown">
                <button class="user-dropdown-item" onclick="openChangePassword(event)">
                    <span>🔑</span> Cambiar contraseña
                </button>
                <div class="user-dropdown-divider"></div>
                <a class="user-dropdown-item user-dropdown-logout" href="logout.php" onclick="event.stopPropagation()">
                    <span>⎋</span> Cerrar sesión
                </a>
            </div>
        </div>
    </div>

    <!-- Selector temporal homologado a Ranking Productividad (TalIA) -->
    <section class="dashboard-range-card tx-nav-card">
        <div class="dashboard-range-info">
            <div><div class="dashboard-range-label">Corte operativo</div>
                <div class="dashboard-range-value"><?= htmlspecialchars($dashboard_fecha_label, ENT_QUOTES, 'UTF-8') ?></div></div>
            <div class="dashboard-range-label" style="max-width:300px">
                <?= $periodo === 'semanal' ? 'Semana ISO · Selección de días comparables (LUN–DOM)' : 'Rango mensual continuo · Fechas reales, incluso entre meses' ?>
            </div>
        </div>
        <div class="dashboard-range-actions tx-nav-actions">
            <a href="<?= tx_dashboard_link(['comparar_anterior'=>$tx_yoy_enabled ? null : '1']) ?>"
               class="tx-yoy-toggle <?= $tx_yoy_enabled ? 'is-on' : '' ?>"
               role="checkbox" aria-checked="<?= $tx_yoy_enabled ? 'true' : 'false' ?>"
               title="Comparar contra las mismas fechas o semana ISO del año anterior">
                <span class="tx-yoy-checkbox" aria-hidden="true"><?= $tx_yoy_enabled ? '✓' : '' ?></span>
                Año anterior
            </a>
            <div class="tx-nav-modes" aria-label="Modo de navegación temporal">
                <a class="tx-nav-button <?= $periodo === 'semanal' ? 'is-active' : '' ?>"
                   href="<?= tx_dashboard_link(['periodo'=>'semanal','anio_semana'=>$tx_nav_anio_semana_max,'semana'=>$tx_nav_semana_max,'dias_semana'=>null,'rango_mode'=>null,'fecha_inicio'=>null,'fecha_fin'=>null]) ?>">Semanal</a>
                <a class="tx-nav-button <?= $periodo === 'mensual' ? 'is-active' : '' ?>"
                   href="<?= tx_dashboard_link(['periodo'=>'mensual','mes'=>(int)$tx_fecha_limite->format('n'),'anio'=>(int)$tx_fecha_limite->format('Y'),'anio_mes'=>null,'rango_mode'=>'mtd','dias_semana'=>null,'fecha_inicio'=>null,'fecha_fin'=>null]) ?>">Mensual</a>
            </div>
            <?php if ($periodo === 'semanal'): ?>
                <a class="tx-nav-button" href="<?= tx_dashboard_link(['periodo'=>'semanal','anio_semana'=>(int)$tx_prev_lunes->format('o'),'semana'=>(int)$tx_prev_lunes->format('W'),'dias_semana'=>null]) ?>">← Semana <?= (int)$tx_prev_lunes->format('W') ?></a>
                <div class="range-dropdown tx-nav-dropdown" id="dashboardRangeDropdown">
                    <button class="tx-nav-button is-active tx-nav-picker" id="dashboardRangeTrigger" type="button">Semana <?= (int)$tx_nav_semana ?> · <?= (int)$tx_nav_anio_semana ?> ▾</button>
                    <div class="range-panel tx-nav-panel" id="dashboardRangePanel">
                        <form method="get" id="dashboardRangeForm">
                            <?php foreach ($_GET as $k=>$v): if (in_array($k,['periodo','anio_semana','semana','dias_semana','rango_mode','fecha_inicio','fecha_fin','dia_inicio','dia_fin','mes','anio','anio_mes'],true) || is_array($v)) continue; ?>
                                <input type="hidden" name="<?= htmlspecialchars((string)$k,ENT_QUOTES,'UTF-8') ?>" value="<?= htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8') ?>">
                            <?php endforeach; ?>
                            <input type="hidden" name="periodo" value="semanal">
                            <input type="hidden" name="anio_semana" value="<?= (int)$tx_nav_anio_semana ?>">
                            <input type="hidden" name="semana" value="<?= (int)$tx_nav_semana ?>">
                            <input type="hidden" name="dias_semana" id="dashDiasSemanaInput" value="<?= htmlspecialchars(implode(',',$tx_dias_semana_seleccionados)) ?>">
                            <div class="range-panel-title">Selecciona días comparables de Semana <?= (int)$tx_nav_semana ?> · <?= (int)$tx_nav_anio_semana ?></div>
                            <div class="calendar-grid-real tx-nav-weekday-grid" id="dashWeekdayGrid">
                                <?php foreach ($tx_dias_semana_labels as $numero=>$nombre): $dis = !in_array($numero,$tx_dias_semana_disponibles,true); ?>
                                    <button type="button" class="calendar-day tx-nav-weekday <?= in_array($numero,$tx_dias_semana_seleccionados,true)?'selected-start selected-end':'' ?>"
                                       data-weekday="<?= $numero ?>" <?= $dis?'disabled':'' ?>><?= htmlspecialchars($nombre) ?></button>
                                <?php endforeach; ?>
                            </div>
                            <div class="range-actions">
                                <button type="button" class="tx-nav-full-btn" id="dashWeekFullBtn">Semana completa disponible</button>
                                <button type="submit">Aplicar</button>
                            </div>
                        </form>
                    </div>
                </div>
                <?php if ($tx_semana_has_next): ?>
                    <a class="tx-nav-button" href="<?= tx_dashboard_link(['periodo'=>'semanal','anio_semana'=>(int)$tx_next_lunes->format('o'),'semana'=>(int)$tx_next_lunes->format('W'),'dias_semana'=>null]) ?>">Semana <?= (int)$tx_next_lunes->format('W') ?> →</a>
                <?php else: ?><span class="tx-nav-button is-disabled">Semana <?= (int)$tx_next_lunes->format('W') ?> →</span><?php endif; ?>
            <?php else: ?>
                <a class="tx-nav-button" href="<?= tx_dashboard_link(['periodo'=>'mensual','anio'=>$anio_prev,'mes'=>$mes_prev,'rango_mode'=>'mtd','fecha_inicio'=>null,'fecha_fin'=>null,'dia_inicio'=>null,'dia_fin'=>null]) ?>">← <?= htmlspecialchars($meses_es[$mes_prev]) ?></a>
                <div class="range-dropdown tx-nav-dropdown" id="dashboardRangeDropdown">
                    <button class="tx-nav-button is-active tx-nav-picker" id="dashboardRangeTrigger" type="button"><?= htmlspecialchars($dashboard_fecha_label) ?> ▾</button>
                    <div class="range-panel tx-nav-panel" id="dashboardRangePanel">
                        <form method="get" id="dashboardRangeForm">
                            <?php foreach ($_GET as $k=>$v): if (in_array($k,['periodo','anio_semana','semana','dias_semana','rango_mode','fecha_inicio','fecha_fin','dia_inicio','dia_fin','mes','anio','anio_mes'],true) || is_array($v)) continue; ?>
                                <input type="hidden" name="<?= htmlspecialchars((string)$k,ENT_QUOTES,'UTF-8') ?>" value="<?= htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8') ?>">
                            <?php endforeach; ?>
                            <input type="hidden" name="periodo" value="mensual"><input type="hidden" name="rango_mode" value="custom">
                            <input type="hidden" name="mes" value="<?= (int)$mes_actual ?>"><input type="hidden" name="anio" value="<?= (int)$anio_query ?>">
                            <input type="hidden" name="fecha_inicio" id="dashFechaInicio" value="<?= htmlspecialchars($fecha_inicio_dashboard) ?>">
                            <input type="hidden" name="fecha_fin" id="dashFechaFin" value="<?= htmlspecialchars($fecha_fin_dashboard) ?>">
                            <div class="range-panel-title tx-nav-month-title">
                                <a class="tx-nav-month-arrow" href="<?= tx_dashboard_link(['periodo'=>'mensual','anio'=>$anio_prev,'mes'=>$mes_prev,'rango_mode'=>'mtd','fecha_inicio'=>null,'fecha_fin'=>null]) ?>">‹</a>
                                <span>Selecciona rango de <?= htmlspecialchars($meses_es[$mes_actual]) ?> <?= (int)$anio_query ?></span>
                                <?php if ($puede_mes_next): ?><a class="tx-nav-month-arrow" href="<?= tx_dashboard_link(['periodo'=>'mensual','anio'=>$anio_next,'mes'=>$mes_next,'rango_mode'=>'mtd','fecha_inicio'=>null,'fecha_fin'=>null]) ?>">›</a>
                                <?php else: ?><span class="tx-nav-month-arrow is-disabled">›</span><?php endif; ?>
                            </div>
                            <div class="calendar-grid-real" id="dashCalendarGrid"
                                 data-start-date="<?= htmlspecialchars($fecha_inicio_dashboard) ?>" data-end-date="<?= htmlspecialchars($fecha_fin_dashboard) ?>">
                                <?php foreach (['Lun','Mar','Mié','Jue','Vie','Sáb','Dom'] as $dayname): ?><div class="calendar-weekday"><?= htmlspecialchars($dayname) ?></div><?php endforeach; ?>
                                <?php for ($idx=0;$idx<42;$idx++):
                                    $fechaCelda=$tx_calendar_grid_start->modify('+'.$idx.' days');
                                    $fechaISO=$fechaCelda->format('Y-m-d');
                                    $celdaClasses=[];
                                    if ((int)$fechaCelda->format('n') !== $mes_actual) $celdaClasses[]='adjacent-month';
                                    if ($fechaISO === $fecha_inicio_dashboard) $celdaClasses[]='selected-start';
                                    if ($fechaISO === $fecha_fin_dashboard) $celdaClasses[]='selected-end';
                                    if ($fechaISO > $fecha_inicio_dashboard && $fechaISO < $fecha_fin_dashboard) $celdaClasses[]='in-range';
                                    if ($fechaISO > $tx_calendar_max_date) $celdaClasses[]='disabled-date';
                                ?>
                                    <button class="calendar-day <?= htmlspecialchars(implode(' ',$celdaClasses)) ?>" type="button"
                                        data-date="<?= $fechaISO ?>" <?= $fechaISO > $tx_calendar_max_date ? 'disabled' : '' ?>><?= (int)$fechaCelda->format('j') ?></button>
                                <?php endfor; ?>
                            </div>
                            <div class="range-summary" id="dashRangeSummary">Rango seleccionado: <?= htmlspecialchars($fecha_inicio_dashboard.' – '.$fecha_fin_dashboard) ?></div>
                            <div class="range-actions">
                                <a class="tx-nav-full-btn" href="<?= tx_dashboard_link(['periodo'=>'mensual','rango_mode'=>'completo','fecha_inicio'=>null,'fecha_fin'=>null,'dia_inicio'=>null,'dia_fin'=>null]) ?>">Mes completo</a>
                                <button type="submit">Aplicar</button>
                            </div>
                        </form>
                    </div>
                </div>
                <?php if ($puede_mes_next): ?><a class="tx-nav-button" href="<?= tx_dashboard_link(['periodo'=>'mensual','anio'=>$anio_next,'mes'=>$mes_next,'rango_mode'=>'mtd','fecha_inicio'=>null,'fecha_fin'=>null,'dia_inicio'=>null,'dia_fin'=>null]) ?>"><?= htmlspecialchars($meses_es[$mes_next]) ?> →</a>
                <?php else: ?><span class="tx-nav-button is-disabled"><?= htmlspecialchars($meses_es[$mes_next]) ?> →</span><?php endif; ?>
            <?php endif; ?>
        </div>
    </section>
    <?php if ($periodo === 'semanal' || $tx_dashboard_cruza_mes): ?>
        <div class="tx-nav-info">Los indicadores operativos consultan las fechas seleccionadas. Las tendencias desde enero se mantienen como referencia mensual histórica.</div>
    <?php endif; ?>

    <section class="hierarchy-card">
        <div class="hierarchy-head">
            <div>
                <div class="hierarchy-title">Vista jerárquica</div>
                <div class="hierarchy-current">
                    <?php if ($scope_activo): ?>
                        Viendo tablero de <?= htmlspecialchars($nombre_completo_scope) ?> · <?= htmlspecialchars($posicion_scope) ?> · <?= htmlspecialchars($distrito_scope) ?>
                    <?php else: ?>
                        Vista inicial de tu posición
                    <?php endif; ?>
                </div>
                <div class="hierarchy-note">Puedes consultar cualquier nivel permitido por tu línea de reporte. Directores distritales se calculan por distrito para cuadrar contra el tablero inicial.</div>
            </div>
        </div>

        <form method="get" class="hierarchy-form">
            <?php foreach ($_GET as $k => $v): ?>
                <?php if (!in_array($k, ['scope_pos'], true)): ?>
                    <?php if (is_array($v)): ?>
                        <?php foreach ($v as $v_item): ?>
                            <input type="hidden" name="<?= htmlspecialchars($k) ?>[]" value="<?= htmlspecialchars((string)$v_item) ?>">
                        <?php endforeach; ?>
                    <?php else: ?>
                        <input type="hidden" name="<?= htmlspecialchars($k) ?>" value="<?= htmlspecialchars((string)$v) ?>">
                    <?php endif; ?>
                <?php endif; ?>
            <?php endforeach; ?>

            <select name="scope_pos" class="hierarchy-select">
                <option value="">Mi tablero / vista inicial</option>
                <?php foreach ($jerarquia_opciones as $nivel_op => $opciones): ?>
                    <?php if (!empty($opciones)): ?>
                        <optgroup label="<?= htmlspecialchars(label_nivel_dashboard($nivel_op)) ?>">
                            <?php foreach ($opciones as $op): ?>
                                <option value="<?= htmlspecialchars($op['id_posicion']) ?>" <?= ($scope_pos === $op['id_posicion']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($op['distrito']) ?> · <?= htmlspecialchars($op['nombre_colaborador']) ?> · <?= htmlspecialchars($op['posicion']) ?>
                                </option>
                            <?php endforeach; ?>
                        </optgroup>
                    <?php endif; ?>
                <?php endforeach; ?>
            </select>

            <button type="submit" class="hierarchy-btn">Ver tablero</button>
            <?php if ($scope_activo): ?>
                <?php
                    $qs_clear_scope = $_GET;
                    unset($qs_clear_scope['scope_pos']);
                ?>
                <a class="hierarchy-clear" href="?<?= htmlspecialchars(http_build_query($qs_clear_scope)) ?>">Regresar a mi vista</a>
            <?php endif; ?>
        </form>
    </section>


<?php
$tx_index_render_kpi_comparativo = static function(string $codigo) use ($tx_cmp_kpis,$tx_cmp_periodo,$tx_cmp_base,$tx_yoy_enabled): void {
    $k = $tx_cmp_kpis[$codigo];
    $estado = htmlspecialchars($k['estado'], ENT_QUOTES,'UTF-8');
    $dif = htmlspecialchars($k['dif'], ENT_QUOTES,'UTF-8');
    $pct = htmlspecialchars($k['pct'], ENT_QUOTES,'UTF-8');
    $icono = htmlspecialchars($k['icono'], ENT_QUOTES,'UTF-8');
    $periodo = htmlspecialchars($tx_cmp_periodo, ENT_QUOTES,'UTF-8');
    $base = htmlspecialchars($tx_cmp_base[$codigo], ENT_QUOTES,'UTF-8');
    echo '<div class="tx-kpi-compare" title="Base anterior: '.$base.' · '.$periodo.'">';
    echo '<div class="tx-kpi-compare-row"><span>'.($tx_yoy_enabled ? 'Dif. vs año anterior' : 'Dif. vs anterior').'</span><strong class="tx-kpi-change-'.$estado.'">'.$icono.' '.$dif.'</strong></div>';
    echo '<div class="tx-kpi-compare-row"><span>% Dif.</span><strong class="tx-kpi-change-'.$estado.'">'.$icono.' '.$pct.'</strong></div>';
    echo '<div class="tx-kpi-compare-period">vs '.$periodo.' · base '.$base.'</div>';
    echo '</div>';
};
?>
    <div class="kpi-grid-main <?= $layout_hc_top ? 'with-hc' : 'without-hc' ?>">

        <?php if ($mostrar_meta): 
            $porcentaje_visual_aguja_meta = min((float)$kpi_meta_pct, 100); 
            $angulo_aguja_meta = ($porcentaje_visual_aguja_meta / 100 * 180) - 90;
            $color_porcentaje_meta = ($kpi_meta_pct >= 100) ? 'var(--green)' : (($kpi_meta_pct >= 80) ? '#f59e0b' : 'var(--red)');
        ?>
        <div class="kpi-card" style="padding-right: 15px;">
            <div class="kpi-header" style="margin-bottom: 5px;">
                <div class="kpi-icon kpi-orange" style="width: 32px; height: 32px;">🎯</div>
                <div class="kpi-label">Avance vs Meta</div>
            </div>
            
            <div class="kpi-speed-layout">
                <div class="speedometer-container">
                    <div class="speedometer-arco-mascara">
                        <div class="speedometer-gradiente"></div>
                        <div class="speedometer-centro-blanco"></div>
                    </div>
                    <div class="needle-pivote"></div>
                    <div class="needle" style="transform: rotate(<?= $angulo_aguja_meta ?>deg);"></div>
                    <div class="porcentaje-sobre-arco" style="color: <?= $color_porcentaje_meta ?>;">
                        <?= $kpi_meta_pct ?>%
                    </div>
                </div>

                <div class="speed-numbers">
                    <span class="speed-val"><?= number_format($kpi_inst) ?></span>
                    <span class="kpi-sub" style="margin-bottom: 10px;">Instalaciones</span>
                    
                    <span class="kpi-val" style="color:#f59e0b; font-size: 1.3rem;"><?= number_format($kpi_meta_acum) ?></span>
                    <span class="kpi-sub"><?= (($meta_propia_operativa_dashboard ?? 0) > 0 && !$scope_filtrar_por_distrito && !$por_distrito) ? "Meta EO" : ("Meta (Día " . $dias_transcurridos . ")") ?></span>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <div class="kpi-card">
            <div class="kpi-header">
                <div class="kpi-icon kpi-blue">🔧</div>
                <div class="kpi-label">Instalaciones</div>
            </div>
            <div class="kpi-numbers">
                <div class="kpi-num">
                    <span class="kpi-val blue"><?= number_format($kpi_inst) ?></span>
                    <span class="kpi-sub">del período</span>
                </div>
            </div>
            <?php $tx_index_render_kpi_comparativo('inst'); ?>
        </div>
        
        <div class="kpi-card">
            <div class="kpi-header">
                <div class="kpi-icon kpi-green">📈</div>
                <div class="kpi-label">Ventas</div>
            </div>
            <div class="kpi-numbers">
                <div class="kpi-num">
                    <span class="kpi-val green"><?= number_format($kpi_vent) ?></span>
                    <span class="kpi-sub">del período</span>
                </div>
            </div>
            <?php $tx_index_render_kpi_comparativo('vent'); ?>
        </div>
        
        <div class="kpi-card">
            <div class="kpi-header">
                <div class="kpi-icon kpi-green">🔄</div>
                <div class="kpi-label">Conversión</div>
            </div>
            <div class="kpi-numbers">
                <div class="kpi-num">
                    <span class="kpi-val green"><?= number_format($kpi_conv, 1) ?>%</span>
                    <span class="kpi-sub">del período</span>
                </div>
            </div>
            <?php $tx_index_render_kpi_comparativo('conv'); ?>
        </div>


        <?php if ($layout_hc_top): ?>
        <?php 
            $porcentaje_visual_aguja_hc = min((float)$kpi_hc_pct, 100); 
            $angulo_aguja_hc = ($porcentaje_visual_aguja_hc / 100 * 180) - 90;
            $color_porcentaje_hc = ($kpi_hc_pct >= 100) ? 'var(--green)' : (($kpi_hc_pct >= 80) ? '#f59e0b' : 'var(--red)');
        ?>
        <div class="kpi-card" style="padding-right: 15px;">
             <div class="kpi-header" style="margin-bottom: 5px;">
                <div class="kpi-icon kpi-purple" style="width: 32px; height: 32px;">👥</div>
                <div class="kpi-label">Headcount — Semana <?= $semana_base ?> · <?= $anio_actual ?></div>
            </div>

             <div class="kpi-speed-layout">
                <div class="speedometer-container">
                    <div class="speedometer-arco-mascara">
                        <div class="speedometer-gradiente"></div>
                        <div class="speedometer-centro-blanco"></div>
                    </div>
                    <div class="needle-pivote"></div>
                    <div class="needle" style="transform: rotate(<?= $angulo_aguja_hc ?>deg);"></div>
                    <div class="porcentaje-sobre-arco" style="color: <?= $color_porcentaje_hc ?>;">
                        <?= $kpi_hc_pct ?>%
                    </div>
                </div>

                <div class="speed-numbers" style="align-items: flex-start; margin-left: 20px;">
                    <div style="display:flex; gap: 20px;">
                        <div class="kpi-num">
                            <span class="kpi-val purple" style="font-size: 1.8rem;"><?= number_format($kpi_hc_act) ?></span>
                            <span class="kpi-sub">Activo</span>
                        </div>
                        <div class="kpi-num">
                            <span class="kpi-val red" style="font-size: 1.8rem;"><?= number_format($kpi_hc_vac) ?></span>
                            <span class="kpi-sub">Vacante</span>
                        </div>
                    </div>
                    <div style="margin-top: 10px;">
                        <span class="kpi-val" style="color:var(--text); font-size: 1.2rem;"><?= number_format($kpi_hc_total) ?></span>
                        <span class="kpi-sub">Total Plantilla</span>
                    </div>
                </div>
            </div>
        </div>

        <?php endif; ?>


    </div>


    <div class="dashboard-analytics-grid <?= $layout_hc_bottom ? 'with-hc-bottom' : 'with-channel' ?>">

    <?php if ($tx_stg_aplicable && !$tx_stg_ok && !(!$scope_activo && in_array($rol, ['admin','director_regional'], true))): ?>
      <div class="evo-card hierarchy-performance-card cumplimiento-panel">
        <div class="chart-title">Cumplimiento del nivel inferior vs meta</div>
        <div style="margin-top:14px;color:#b91c1c;font-size:13px;">Datos HC no disponibles. Consulta de motores fallida; revisa el registro de errores. Se conserva el alcance autorizado.</div>
      </div>
    <?php elseif (!empty($cumplimiento_inferior_items)): ?>
    <div class="evo-card hierarchy-performance-card cumplimiento-panel">
        <div class="hierarchy-performance-head">
            <div>
                <div class="chart-title"><?= htmlspecialchars($cumplimiento_inferior_titulo) ?></div>
                <div class="hierarchy-performance-sub"><?= htmlspecialchars($cumplimiento_inferior_subtitulo) ?></div>
            </div>
            <div class="hierarchy-performance-note">Ordenado por % de cumplimiento</div>
        </div>

        <div class="cumplimiento-list">
            <?php foreach ($cumplimiento_inferior_items as $item): ?>
                <?php
                    $pct_item = (float)($item['pct'] ?? 0);
                    $visual_pct_item = (float)($item['visual_pct'] ?? $pct_item);
                    $real_item = (int)($item['real'] ?? 0);
                    $meta_item = (int)($item['meta'] ?? 0);
                    $sin_meta_item = (($item['fuente'] ?? '') === 'sin_meta');
                    $bar_width = min($visual_pct_item, 100);
                    $bar_class = $sin_meta_item ? 'neutral' : (($pct_item >= 100) ? 'ok' : (($pct_item >= 80) ? 'warn' : 'risk'));
                ?>
                <div class="cumplimiento-row">
                    <div class="cumplimiento-name" title="<?= htmlspecialchars($item['nombre'] ?? '') ?>">
                        <?= htmlspecialchars($item['nombre'] ?? '') ?>
                    </div>
                    <div class="cumplimiento-bar-block">
                        <div class="cumplimiento-track">
                            <div class="cumplimiento-fill <?= $bar_class ?>" style="width:<?= $bar_width ?>%;"></div>
                            <?php if (($item['mix_total'] ?? 0) > 0 && ($item['res_pct'] ?? null) !== null && (int)$item['res_pct'] > 0 && (int)$item['res_pct'] < 100): ?>
                                <span class="cumplimiento-resneg-divider" style="left:<?= (int)$item['res_pct'] ?>%;"></span>
                            <?php endif; ?>
                        </div>
                        <div class="cumplimiento-mix">
                            <?php if (($item['mix_total'] ?? 0) > 0 && ($item['res_pct'] ?? null) !== null): ?>
                                🏠 Res <?= number_format((int)$item['res_pct']) ?>% &nbsp;&nbsp; 🏢 Neg <?= number_format((int)$item['neg_pct']) ?>%
                            <?php else: ?>
                                🏠 Res -- &nbsp;&nbsp; 🏢 Neg --
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="cumplimiento-metric">
                        <?php if ($sin_meta_item): ?>
                            <?= number_format($real_item) ?>
                            <span class="cumplimiento-sub">Sin meta</span>
                        <?php else: ?>
                            <?= number_format($pct_item, 0) ?>%
                            <span class="cumplimiento-sub"><?= number_format($real_item) ?> / <?= number_format($meta_item) ?><?= (($item['fuente'] ?? '') === 'operativa') ? ' · EO' : '' ?></span>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($layout_hc_bottom): ?>
        <?php 
            $porcentaje_visual_aguja_hc = min((float)$kpi_hc_pct, 100); 
            $angulo_aguja_hc = ($porcentaje_visual_aguja_hc / 100 * 180) - 90;
            $color_porcentaje_hc = ($kpi_hc_pct >= 100) ? 'var(--green)' : (($kpi_hc_pct >= 80) ? '#f59e0b' : 'var(--red)');
        ?>
        <div class="kpi-card" style="padding-right: 15px;">
             <div class="kpi-header" style="margin-bottom: 5px;">
                <div class="kpi-icon kpi-purple" style="width: 32px; height: 32px;">👥</div>
                <div class="kpi-label">Headcount — Semana <?= $semana_base ?> · <?= $anio_actual ?></div>
            </div>

             <div class="kpi-speed-layout">
                <div class="speedometer-container">
                    <div class="speedometer-arco-mascara">
                        <div class="speedometer-gradiente"></div>
                        <div class="speedometer-centro-blanco"></div>
                    </div>
                    <div class="needle-pivote"></div>
                    <div class="needle" style="transform: rotate(<?= $angulo_aguja_hc ?>deg);"></div>
                    <div class="porcentaje-sobre-arco" style="color: <?= $color_porcentaje_hc ?>;">
                        <?= $kpi_hc_pct ?>%
                    </div>
                </div>

                <div class="speed-numbers" style="align-items: flex-start; margin-left: 20px;">
                    <div style="display:flex; gap: 20px;">
                        <div class="kpi-num">
                            <span class="kpi-val purple" style="font-size: 1.8rem;"><?= number_format($kpi_hc_act) ?></span>
                            <span class="kpi-sub">Activo</span>
                        </div>
                        <div class="kpi-num">
                            <span class="kpi-val red" style="font-size: 1.8rem;"><?= number_format($kpi_hc_vac) ?></span>
                            <span class="kpi-sub">Vacante</span>
                        </div>
                    </div>
                    <div style="margin-top: 10px;">
                        <span class="kpi-val" style="color:var(--text); font-size: 1.2rem;"><?= number_format($kpi_hc_total) ?></span>
                        <span class="kpi-sub">Total Plantilla</span>
                    </div>
                </div>
            </div>
        </div>

    <?php endif; ?>

    <?php if ($mostrar_cumplimiento_canal && !empty($cumplimiento_canal_items)): ?>
    <div class="evo-card hierarchy-performance-card cumplimiento-panel cumplimiento-panel-canal">
        <div class="hierarchy-performance-head">
            <div>
                <div class="chart-title">Cumplimiento por canal de venta</div>
                <div class="hierarchy-performance-sub">Canales · Venta instalada vs Meta</div>
            </div>
            <div class="hierarchy-performance-note">Ordenado por % de cumplimiento</div>
        </div>

        <div class="cumplimiento-list">
            <?php foreach ($cumplimiento_canal_items as $item): ?>
                <?php
                    $pct_item = (float)($item['pct'] ?? 0);
                    $visual_pct_item = (float)($item['visual_pct'] ?? $pct_item);
                    $real_item = (int)($item['real'] ?? 0);
                    $meta_item = (int)($item['meta'] ?? 0);
                    $bar_width = min($visual_pct_item, 100);
                    $bar_class = ($pct_item >= 100) ? 'ok' : (($pct_item >= 80) ? 'warn' : 'risk');
                ?>
                <div class="cumplimiento-row">
                    <div class="cumplimiento-name" title="<?= htmlspecialchars($item['nombre'] ?? '') ?>">
                        <?= htmlspecialchars($item['nombre'] ?? '') ?>
                    </div>
                    <div class="cumplimiento-bar-block">
                        <div class="cumplimiento-track">
                            <div class="cumplimiento-fill <?= $bar_class ?>" style="width:<?= $bar_width ?>%;"></div>
                            <?php if (($item['mix_total'] ?? 0) > 0 && ($item['res_pct'] ?? null) !== null && (int)$item['res_pct'] > 0 && (int)$item['res_pct'] < 100): ?>
                                <span class="cumplimiento-resneg-divider" style="left:<?= (int)$item['res_pct'] ?>%;"></span>
                            <?php endif; ?>
                        </div>
                        <div class="cumplimiento-mix">
                            <?php if (($item['mix_total'] ?? 0) > 0 && ($item['res_pct'] ?? null) !== null): ?>
                                🏠 Res <?= number_format((int)$item['res_pct']) ?>% &nbsp;&nbsp; 🏢 Neg <?= number_format((int)$item['neg_pct']) ?>%
                            <?php else: ?>
                                🏠 Res -- &nbsp;&nbsp; 🏢 Neg --
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="cumplimiento-metric">
                        <?= number_format($pct_item, 0) ?>%
                        <span class="cumplimiento-sub"><?= number_format($real_item) ?> / <?= number_format($meta_item) ?></span>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>


    <?php if ($mostrar_cumplimiento_canal): ?>
    <?php foreach (['distrito'=>[($tx_comp_es_director && !$tx_comp_fallback_distrito_anual) ? 'nivel inferior' : 'por distrito',$tx_comp_distritos],
                   'canal'=>['por canal de venta',$tx_comp_canales]] as $cmpTipo=>$cmpConfig): ?>
    <div class="evo-card tx-compare-card" aria-label="Comparativo de instalaciones <?= htmlspecialchars($cmpConfig[0]) ?>">
        <div class="chart-title">Comparativo <?= htmlspecialchars($cmpConfig[0]) ?></div>
        <div class="tx-compare-subtitle">
            <?= $tx_yoy_enabled ? 'Vs año anterior' : 'Vs período anterior' ?> · <?= htmlspecialchars($tx_cmp_periodo,ENT_QUOTES,'UTF-8') ?>
            <?php if ($cmpTipo === 'distrito' && $tx_comp_fallback_distrito_anual): ?>
                · Consolidado distrital (sin HC histórico por líder)
            <?php endif; ?>
        </div>
        <?php if ($cmpTipo === 'distrito' && $tx_comp_es_director && $tx_comp_inferior_error !== null): ?>
            <div class="tx-compare-empty"><?= htmlspecialchars($tx_comp_inferior_error,ENT_QUOTES,'UTF-8') ?></div>
        <?php elseif ($tx_comp_error !== null && !($cmpTipo === 'distrito' && $tx_comp_es_director)): ?>
            <div class="tx-compare-empty"><?= htmlspecialchars($tx_comp_error,ENT_QUOTES,'UTF-8') ?></div>
        <?php elseif (!$cmpConfig[1]): ?>
            <div class="tx-compare-empty">Sin instalaciones para mostrar en los períodos seleccionados.</div>
        <?php else: ?>
        <div class="tx-compare-list">
        <?php foreach ($cmpConfig[1] as $cmpFila):
            $cmpDif=$cmpFila['delta'];
            $cmpClase=$cmpDif===null?'flat':($cmpDif>0?'positive':($cmpDif<0?'negative':'flat'));
        ?>
            <div class="tx-compare-item">
                <div class="tx-compare-line">
                    <span class="tx-compare-name" title="<?= htmlspecialchars($cmpFila['nombre'],ENT_QUOTES,'UTF-8') ?>"><?= htmlspecialchars($cmpFila['nombre'],ENT_QUOTES,'UTF-8') ?></span>
                    <span class="tx-compare-values"><?= number_format($cmpFila['actual']) ?> / <?= $cmpFila['previo']===null?'N/D':number_format($cmpFila['previo']) ?></span>
                </div>
                <div class="tx-compare-graph" aria-hidden="true">
                    <?php if ($cmpDif!==null): ?>
                    <div class="tx-compare-bar <?= $cmpClase ?>" style="width:<?= number_format((float)$cmpFila['ancho'],2,'.','') ?>%"></div>
                    <?php endif; ?>
                </div>
                <div class="tx-compare-delta">
                    <strong class="<?= $cmpClase ?>"><?= $cmpDif===null?'N/D':sprintf('%+d',$cmpDif) ?> INS</strong>
                    <strong class="<?= $cmpClase ?>"><?= $cmpDif===null?'N/D':($cmpFila['porcentaje']===null?'N/D':sprintf('%+.1f%%',$cmpFila['porcentaje'])) ?></strong>
                </div>
            </div>
        <?php endforeach; ?>
        </div>
        <div class="tx-compare-footer">Actual / comparación · Barras: diferencia en instalaciones · % respecto al período comparado.</div>
        <?php endif; ?>
    </div>
    <?php endforeach; ?>
    </div><!-- dashboard-analytics-grid: cumplimiento + comparativos -->
    <!-- NPPF 360: dos renglones ejecutivos antes de ARPU. -->
    <section class="tx360-section" aria-label="Calidad de venta NPPF">
        <div class="tx360-heading"><div><strong>Calidad de venta · NPPF</strong>
            <span><?= htmlspecialchars((string)$tx360['universe'],ENT_QUOTES,'UTF-8') ?></span></div>
            <small>Fuente NPPF: <?= htmlspecialchars((string)($tx360['cut']??'Sin corte'),ENT_QUOTES,'UTF-8') ?> · Evaluación: <?= htmlspecialchars((string)$tx360['eval'],ENT_QUOTES,'UTF-8') ?> · Referencia: <?= htmlspecialchars((string)($tx360['ref_start']??'N/D'),ENT_QUOTES,'UTF-8') ?> · Reglas v<?= htmlspecialchars($tx_nppf_version_reglas,ENT_QUOTES,'UTF-8') ?></small>
        </div>
        <div class="tx360-global-filter" role="group" aria-label="Cosechas para todas las tarjetas NPPF">
            <span class="tx360-filter-title">Cosechas:</span>
            <?php foreach (['m4'=>'M4','m3'=>'M3','m2'=>'M2','m1'=>'M1','prevent'=>'M1 preventivo'] as $key=>$label): ?>
            <label><input type="checkbox" class="tx360-speedcheck" value="<?= $key ?>" <?= in_array($key,['m4','m3','m2'],true)?'checked':'' ?>> <?= htmlspecialchars($label,ENT_QUOTES,'UTF-8') ?></label>
            <?php endforeach; ?>
            <span class="tx360-selection-hint">Preventivo separado del NPPF confirmado</span>
        </div>
        <?php if (!$tx360['ok']): ?>
            <div class="tx360-message">NPPF no disponible: <?= htmlspecialchars((string)$tx360['error'],ENT_QUOTES,'UTF-8') ?>. No se muestran cifras estimadas.</div>
        <?php else: ?>
        <div class="tx360-toprow">
            <?php tx360_render_list_card($tx360,'older','district','NPPF por distrito · M4–M2'); ?>
            <?php tx360_render_list_card($tx360,'older','channel','NPPF por canal · M4–M2'); ?>
            <?php tx360_render_cluster_card($tx360,'top'); ?>
            <?php tx360_render_cluster_card($tx360,'bottom'); ?>
        </div>
        <div class="tx360-bottomrow">
            <div class="tx360-card tx360-trendcard">
                <div class="tx360-card-title">Tendencia NPPF por cosechas seleccionadas</div>
                <div class="tx360-subtitle">Barras = instalaciones · línea = % NPPF confirmado · punto amarillo = M1 preventivo</div>
                <div class="tx360-trendwrap"><canvas id="tx360Trend" aria-label="Tendencia mensual de NPPF"></canvas></div>
                <?php if(!empty($tx360['m1_month'])): ?><div class="tx360-kicker">M1: <?= htmlspecialchars((new DateTimeImmutable($tx360['m1_month'].'-01'))->format('m/Y'),ENT_QUOTES,'UTF-8') ?></div><?php endif; ?>
                <div class="tx360-note">Se muestran únicamente los meses de instalación correspondientes a las cosechas elegidas. Preventivo permanece separado.</div>
            </div>
            <div class="tx360-card tx360-speedcard">
                <div class="tx360-card-title">NPPF · Calidad de venta por velocidad</div>
                <div class="tx360-subtitle">Tasa NPPF de menor a mayor velocidad. El anillo muestra participación de casos, no tasa.</div>

                <div class="tx360-speedbody">
                    <div class="tx360-speedlegend" id="tx360SpeedLegend" aria-live="polite"></div>
                    <div class="tx360-speedcanvas"><canvas id="tx360Speed" aria-label="Participación de los casos NPPF por velocidad"></canvas></div>
                </div>
                <div class="tx360-package-legend" id="tx360SpeedSummary"></div>
            </div>
        </div>
        <div class="tx360-foot">M4–M2: NPPF de primera factura aún pendiente, sin M1 · M1 preventivo se informa por separado y nunca se suma a la tasa NPPF. Reversos incluidos. Los datos pendientes reflejan el último snapshot NPPF, no pagos posteriores.</div>
        <?php endif; ?>
    </section>


    <div class="dashboard-insight-grid"><!-- ARPU y Mix en segunda fila -->
    <?php else: ?>
    <!-- NPPF 360: dos renglones ejecutivos antes de ARPU. -->
    <section class="tx360-section" aria-label="Calidad de venta NPPF">
        <div class="tx360-heading"><div><strong>Calidad de venta · NPPF</strong>
            <span><?= htmlspecialchars((string)$tx360['universe'],ENT_QUOTES,'UTF-8') ?></span></div>
            <small>Fuente NPPF: <?= htmlspecialchars((string)($tx360['cut']??'Sin corte'),ENT_QUOTES,'UTF-8') ?> · Evaluación: <?= htmlspecialchars((string)$tx360['eval'],ENT_QUOTES,'UTF-8') ?> · Referencia: <?= htmlspecialchars((string)($tx360['ref_start']??'N/D'),ENT_QUOTES,'UTF-8') ?> · Reglas v<?= htmlspecialchars($tx_nppf_version_reglas,ENT_QUOTES,'UTF-8') ?></small>
        </div>
        <div class="tx360-global-filter" role="group" aria-label="Cosechas para todas las tarjetas NPPF">
            <span class="tx360-filter-title">Cosechas:</span>
            <?php foreach (['m4'=>'M4','m3'=>'M3','m2'=>'M2','m1'=>'M1','prevent'=>'M1 preventivo'] as $key=>$label): ?>
            <label><input type="checkbox" class="tx360-speedcheck" value="<?= $key ?>" <?= in_array($key,['m4','m3','m2'],true)?'checked':'' ?>> <?= htmlspecialchars($label,ENT_QUOTES,'UTF-8') ?></label>
            <?php endforeach; ?>
            <span class="tx360-selection-hint">Preventivo separado del NPPF confirmado</span>
        </div>
        <?php if (!$tx360['ok']): ?>
            <div class="tx360-message">NPPF no disponible: <?= htmlspecialchars((string)$tx360['error'],ENT_QUOTES,'UTF-8') ?>. No se muestran cifras estimadas.</div>
        <?php else: ?>
        <div class="tx360-toprow">
            <?php tx360_render_list_card($tx360,'older','district','NPPF por distrito · M4–M2'); ?>
            <?php tx360_render_list_card($tx360,'older','channel','NPPF por canal · M4–M2'); ?>
            <?php tx360_render_cluster_card($tx360,'top'); ?>
            <?php tx360_render_cluster_card($tx360,'bottom'); ?>
        </div>
        <div class="tx360-bottomrow">
            <div class="tx360-card tx360-trendcard">
                <div class="tx360-card-title">Tendencia NPPF por cosechas seleccionadas</div>
                <div class="tx360-subtitle">Barras = instalaciones · línea = % NPPF confirmado · punto amarillo = M1 preventivo</div>
                <div class="tx360-trendwrap"><canvas id="tx360Trend" aria-label="Tendencia mensual de NPPF"></canvas></div>
                <?php if(!empty($tx360['m1_month'])): ?><div class="tx360-kicker">M1: <?= htmlspecialchars((new DateTimeImmutable($tx360['m1_month'].'-01'))->format('m/Y'),ENT_QUOTES,'UTF-8') ?></div><?php endif; ?>
                <div class="tx360-note">Se muestran únicamente los meses de instalación correspondientes a las cosechas elegidas. Preventivo permanece separado.</div>
            </div>
            <div class="tx360-card tx360-speedcard">
                <div class="tx360-card-title">NPPF · Calidad de venta por velocidad</div>
                <div class="tx360-subtitle">Tasa NPPF de menor a mayor velocidad. El anillo muestra participación de casos, no tasa.</div>

                <div class="tx360-speedbody">
                    <div class="tx360-speedlegend" id="tx360SpeedLegend" aria-live="polite"></div>
                    <div class="tx360-speedcanvas"><canvas id="tx360Speed" aria-label="Participación de los casos NPPF por velocidad"></canvas></div>
                </div>
                <div class="tx360-package-legend" id="tx360SpeedSummary"></div>
            </div>
        </div>
        <div class="tx360-foot">M4–M2: NPPF de primera factura aún pendiente, sin M1 · M1 preventivo se informa por separado y nunca se suma a la tasa NPPF. Reversos incluidos. Los datos pendientes reflejan el último snapshot NPPF, no pagos posteriores.</div>
        <?php endif; ?>
    </section>


    <?php endif; ?>

        <div class="chart-card arpu-card">
            <div class="chart-title"><?= ($tx_evo_daily_custom ? 'ARPU — Evolución diaria del rango seleccionado' : ($periodo === 'semanal' && $tx_evo_week_keys ? 'ARPU — Tendencia semanal ISO desde S01 de 2026' : ($tx_stg_aplicable ? 'ARPU — Tendencia desde enero 2026' : 'ARPU — Tendencia 6 meses'))) ?></div>

            <?php if ($tx_stg_aplicable && $tx_stg_ok && count($arpu_labels) > 0):
                $tx_arpu_last = count($arpu_labels)-1;
                $tx_arpu_last_value = $arpu_data[$tx_arpu_last] ?? null;
                $tx_arpu_last_label = $tx_evo_daily_custom ? (new DateTimeImmutable($fecha_fin_dashboard))->format('d/m/Y') : (($periodo === 'semanal' && $tx_evo_week_keys)
                    ? (($meses_labels[$tx_arpu_last] ?? '') ?: ($arpu_labels[$tx_arpu_last] ?? ''))
                    : ($arpu_labels[$tx_arpu_last] ?? ''));
            ?>
                <div class="tx-arpu-ultimo" aria-label="ARPU del último período seleccionado">
                    <span><?= $tx_evo_daily_custom ? 'Último día' : ($periodo === 'semanal' ? 'Última semana' : 'Último mes') ?> · <?= htmlspecialchars((string)$tx_arpu_last_label,ENT_QUOTES,'UTF-8') ?></span>
                    <strong><?= $tx_arpu_last_value !== null && $tx_arpu_last_value > 0 ? '$'.number_format((float)$tx_arpu_last_value,0) : 'Sin precio válido' ?></strong>
                </div>
            <?php endif; ?>
            <?php if ($tx_yoy_enabled):
                $arpuLastIndex=count($arpu_labels)-1;
                $arpuActual=$arpu_data[$arpuLastIndex]??null;
                $arpuHistorico=$tx_yoy_arpu_data[$arpuLastIndex]??null;
            ?>
            <div class="tx-yoy-mix">Año anterior: <?= $arpuHistorico === null ? 'Sin precio histórico válido en instalaciones' : '$'.number_format((float)$arpuHistorico,2) ?>
                <?php if (!$tx_stg_gerencial): ?> · Histórico orientativo por folios vigentes (no certifica jerarquía HC de <?= (int)date('Y',strtotime($tx_yoy_fin)) ?>).<?php endif; ?>
                <?php if ($arpuHistorico !== null && $arpuActual !== null): ?>
                 · Variación <?= $arpuActual-$arpuHistorico>=0?'+':'' ?>$<?= number_format((float)($arpuActual-$arpuHistorico),2) ?>
                <?php endif; ?>
            </div>
            <?php endif; ?>
            <?php if ($tx_stg_gerencial && $tx_stg_ok && $periodo !== 'semanal' && !$tx_dashboard_cruza_mes && ($tx_stg_auditoria_arpu['validos'] ?? 0) < $tx_stg_universo_mes): ?>
                <div style="font-size:10px;color:#64748b;padding:3px 0;">ARPU: <?= number_format((int)($tx_stg_auditoria_arpu['validos'] ?? 0)) ?> instalaciones con precio válido de <?= number_format((int)$tx_stg_universo_mes) ?>.</div>
            <?php endif; ?>
            <?php if ($tx_stg_aplicable && $tx_stg_error !== null): ?>
                <div style="font-size:12px;color:#b91c1c;padding:8px 0;">Indicador no disponible: revisar el registro de errores. No se muestran valores incompletos.</div>
            <?php endif; ?>
            <div class="tx-historical-scroll<?= $periodo === 'semanal' ? ' tx-weekly-scroll' : '' ?>" id="txArpuScroll"><div class="chart-wrap tx-weekly-arpu-inner"<?= ($tx_stg_aplicable && !$tx_stg_ok) ? ' style="display:none"' : '' ?>><canvas id="cArpuHist"></canvas></div></div>
        </div>

        <?php if ($mostrar_cumplimiento_canal): ?>
        <div class="chart-card tx-mix-previous-card">
            <div class="chart-title">Mix 2P y 3P — <?= $tx_yoy_enabled ? 'Año anterior' : 'Período anterior' ?></div>
            <div class="tx-compare-subtitle"><?= htmlspecialchars($tx_cmp_periodo,ENT_QUOTES,'UTF-8') ?></div>
            <?php if ($tx_mix_previo === null || array_sum($tx_mix_previo)===0 || ($tx_stg_aplicable && !$tx_stg_ok)): ?>
                <div class="tx-compare-empty"><?= $tx_mix_previo_error!==null ? 'No se pudo verificar el Mix del período anterior.' : 'Sin información comparable clasificada en el Motor Comercial.' ?></div>
            <?php else:
                $tx_mix_previo_total=array_sum($tx_mix_previo);
                $tx_mix_actual_total=(int)$inst_2p+(int)$inst_3p+(int)($tx_stg_mix_sin_clasificar??0);
                $tx_mix_prev_pct2=100.0*(int)$tx_mix_previo['2P']/$tx_mix_previo_total;
                $tx_mix_prev_pct3=100.0*(int)$tx_mix_previo['3P']/$tx_mix_previo_total;
                $tx_mix_actual_pct2=$tx_mix_actual_total>0 ? 100.0*$inst_2p/$tx_mix_actual_total : null;
                $tx_mix_actual_pct3=$tx_mix_actual_total>0 ? 100.0*$inst_3p/$tx_mix_actual_total : null;
            ?>
                <div class="tx-mix-prev-summary"><strong><?= number_format($tx_mix_previo_total) ?> INS</strong>
                    <span>2P: <?= number_format($tx_mix_previo['2P']) ?></span>
                    <span>3P: <?= number_format($tx_mix_previo['3P']) ?></span>
                    <?php if ($tx_mix_previo['Sin clasificar']>0): ?><span>Sin clasificar: <?= number_format($tx_mix_previo['Sin clasificar']) ?></span><?php endif; ?>
                </div>
                <div class="chart-wrap"><canvas id="cInstMixPrev"></canvas></div>
                <div class="tx-mix-prev-change">
                    Cambio vs actual: 2P <?= $tx_mix_actual_pct2===null?'N/D':sprintf('%+.1f pp',$tx_mix_actual_pct2-$tx_mix_prev_pct2) ?>
                    · 3P <?= $tx_mix_actual_pct3===null?'N/D':sprintf('%+.1f pp',$tx_mix_actual_pct3-$tx_mix_prev_pct3) ?>
                </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <div class="chart-card">
            <div class="chart-title">Mix 2P y 3P — Instalaciones<?= ($periodo === 'semanal' ? ' · Semana seleccionada' : (($tx_dashboard_cruza_mes || $tx_evo_daily_custom) ? ' · Rango seleccionado' : '')) ?></div>
            <?php if ($tx_stg_aplicable): ?>

                <?php if ($tx_stg_error !== null): ?>
                    <div style="font-size:12px;color:#b91c1c;padding:8px 0;">Indicador no disponible: revisar el registro de errores.</div>
                <?php elseif ($tx_stg_mix_sin_clasificar > 0): ?>
                    <div style="font-size:11px;color:#64748b;padding:4px 0;">Sin clasificar: <?= number_format((int)$tx_stg_mix_sin_clasificar) ?> instalación(es); se muestran separadas.</div>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($tx_yoy_enabled && !$mostrar_cumplimiento_canal):
                $mixPrevTotal=$tx_yoy_mix !== null ? array_sum($tx_yoy_mix) : 0;
                $mixActualTotal=(int)$inst_2p+(int)$inst_3p+(int)($tx_stg_mix_sin_clasificar??0);
            ?>
            <div class="tx-yoy-mix">
                <?php if ($mixPrevTotal>0 && $mixActualTotal>0):
                    $mixPrev2p=100*$tx_yoy_mix['2P']/$mixPrevTotal;
                    $mixPrev3p=100*$tx_yoy_mix['3P']/$mixPrevTotal;
                    $mixHoy2p=100*$inst_2p/$mixActualTotal;
                    $mixHoy3p=100*$inst_3p/$mixActualTotal;
                ?>
                Año anterior (<?= number_format($mixPrevTotal) ?> INS):
                2P <?= number_format($mixPrev2p,1) ?>% (<?= number_format($tx_yoy_mix['2P']) ?>)
                · Cambio <?= sprintf('%+.1f',$mixHoy2p-$mixPrev2p) ?> pp
                &nbsp; | &nbsp;3P <?= number_format($mixPrev3p,1) ?>% (<?= number_format($tx_yoy_mix['3P']) ?>)
                · Cambio <?= sprintf('%+.1f',$mixHoy3p-$mixPrev3p) ?> pp
                <?php else: ?>Sin datos comparables de Mix del año anterior<?php endif; ?>
            </div>
            <?php endif; ?>
            <div class="chart-wrap"<?= ($tx_stg_aplicable && !$tx_stg_ok) ? ' style="display:none"' : '' ?>><canvas id="cInstMix"></canvas></div>
        </div>


    </div>

    <?php
        $qs_evo_canal = $_GET;
        $qs_evo_canal['evo_view'] = 'canal';
        $qs_evo_oferta = $_GET;
        $qs_evo_oferta['evo_view'] = 'oferta';
        $qs_evo_play = $_GET;
        $qs_evo_play['evo_view'] = 'play';
        $qs_evo_bundle = $_GET;
        $qs_evo_bundle['evo_view'] = 'bundle';
    ?>
    <div class="evo-card">
        <div class="evo-card-head">
            <div class="chart-title" id="txEvoTitle"><?= htmlspecialchars($evo_titulo) ?></div>
        <?php if ($tx_yoy_enabled): ?><div class="tx-yoy-legend">Línea gris discontinua: volumen total del mismo período del año anterior. En tablas: AA = año anterior y cambio en puntos porcentuales.</div><?php endif; ?>
            <div class="evo-toggle" aria-label="Selector de vista de evolución">
                <a class="tx-evo-toggle-link <?= $evo_view === 'canal' ? 'active' : '' ?>" data-evo-view="canal" href="?<?= htmlspecialchars(http_build_query($qs_evo_canal)) ?>">CANAL DE VENTA</a>
                <a class="tx-evo-toggle-link <?= $evo_view === 'oferta' ? 'active' : '' ?>" data-evo-view="oferta" href="?<?= htmlspecialchars(http_build_query($qs_evo_oferta)) ?>">OFERTA RES-NEG</a>
                <?php if (!$tx_stg_es_vendedor && $tx_evo_desde_enero): ?>
                    <a class="tx-evo-toggle-link <?= $evo_view === 'play' ? 'active' : '' ?>" data-evo-view="play" href="?<?= htmlspecialchars(http_build_query($qs_evo_play)) ?>">PLAYS</a>
                    <a class="tx-evo-toggle-link <?= $evo_view === 'bundle' ? 'active' : '' ?>" data-evo-view="bundle" href="?<?= htmlspecialchars(http_build_query($qs_evo_bundle)) ?>">BUNDLE</a>
                <?php endif; ?>
            </div>
        </div>

        <div id="txEvoError" class="tx-evo-error" style="<?= ($tx_evo_desde_enero && $evo_view !== 'canal' && !$tx_evo_fuente_catalogo_ok) ? '' : 'display:none;' ?>">No se pudo verificar la clasificación comercial. Consulta el registro de errores; no se muestran resultados estimados.</div>
        <?php if ($tx_yoy_enabled && ($tx_yoy_error !== null || !$tx_yoy_cobertura)): ?>
        <div class="tx-yoy-missing">Año anterior: <?= $tx_yoy_error !== null ? 'no se pudo verificar la serie histórica; revisa los logs.' : 'sin registros disponibles en el mismo alcance.' ?> Se conservan los resultados actuales.</div>
        <?php endif; ?>
        <div class="evo-grid">
            <div>
                <div class="tx-evo-caption-row">
                    <div class="evo-sub" id="txEvoVentSub"><?= htmlspecialchars($evo_vent_sub) ?></div>
                    <?php if ($periodo === 'semanal' && $tx_evo_week_keys): ?>
                    <div class="tx-evo-last-total" id="txEvoVentUltima" title="Total de ventas de la última semana mostrada">
                        <span class="tx-evo-badge-semana">Última semana</span>
                        <strong class="tx-evo-badge-total">—</strong>
                    </div>
                    <?php endif; ?>
                </div>
                <div class="tx-historical-scroll<?= $periodo === 'semanal' ? ' tx-weekly-scroll' : '' ?>" id="txVentEvoScroll"><div class="evo-wrap tx-weekly-evo-inner"><canvas id="cVentEvo"></canvas></div></div>
            </div>
            <div>
                <div class="tx-evo-caption-row">
                    <div class="evo-sub" id="txEvoInstSub"><?= htmlspecialchars($evo_inst_sub) ?></div>
                    <?php if ($periodo === 'semanal' && $tx_evo_week_keys): ?>
                    <div class="tx-evo-last-total" id="txEvoInstUltima" title="Total de instalaciones de la última semana mostrada">
                        <span class="tx-evo-badge-semana">Última semana</span>
                        <strong class="tx-evo-badge-total">—</strong>
                    </div>
                    <?php endif; ?>
                </div>
                <div class="tx-historical-scroll<?= $periodo === 'semanal' ? ' tx-weekly-scroll' : '' ?>" id="txInstEvoScroll"><div class="evo-wrap tx-weekly-evo-inner"><canvas id="cInstEvo"></canvas></div></div>
            </div>
        </div>
    </div>


    <!-- TABLA DE PARTICIPACIÓN POR CANAL -->
    <?php if (!empty($datos_inst_stacked) || !empty($datos_vent_stacked) || $tx_evo_desde_enero): ?>
    <div class="evo-card" id="txEvoParticipationCard" style="margin-top:20px;">
        <div class="chart-title" id="txEvoParticipationTitle"><?= htmlspecialchars($evo_participacion_titulo) ?></div>
        <div class="evo-grid tx-participacion-grid" style="margin-top:16px;">
            <!-- VENTAS -->
            <div>
                <div class="tx-participacion-nav">
                    <div class="evo-sub" id="txEvoParticipationVentSub"><?= htmlspecialchars($evo_vent_sub) ?></div>
                    <div class="tx-participacion-nav-controls" aria-label="Navegar los períodos de ventas">
                        <button type="button" class="tx-participacion-arrow" data-scroll-table="vent" data-scroll-dir="-1" aria-label="Ver períodos anteriores en Ventas" title="Meses anteriores">&#8592;</button>
                        <span class="tx-participacion-nav-label">Desplazar <?= $tx_evo_daily_custom ? 'días' : ($periodo === 'semanal' ? 'semanas' : 'meses') ?></span>
                        <button type="button" class="tx-participacion-arrow" data-scroll-table="vent" data-scroll-dir="1" aria-label="Ver períodos siguientes en Ventas" title="Meses siguientes">&#8594;</button>
                    </div>
                </div>
                <div class="top-productividad-table-wrap tx-evo-table-scroll" id="txEvoVentScroll" tabindex="0" role="region" aria-label="Matriz de participación de ventas, desplázate horizontalmente para consultar todos los períodos">
                <table class="tx-evo-participacion-table" id="txEvoVentTable" style="width:100%;border-collapse:collapse;font-size:0.75rem;">
                    <thead id="txEvoVentThead">
                        <tr>
                            <th style="text-align:left;padding:7px 10px;background:#e8f0fe;color:#000;border-radius:6px 0 0 0;font-size:0.7rem;"><?= htmlspecialchars($evo_col_label) ?></th>
                            <?php foreach ($meses_labels as $idx_mes => $ml): ?>
                            <th style="text-align:center;padding:7px 8px;background:#e8f0fe;color:#000;font-size:0.7rem;">
                                <a href="<?= dashboard_sort_url('sort_vent_mes','sort_vent_dir',$idx_mes,$sort_vent_idx,$sort_vent_dir) ?>" style="color:#000;text-decoration:none;display:inline-flex;gap:4px;align-items:center;justify-content:center;font-weight:700;">
                                    <?= htmlspecialchars($ml) ?> <span><?= dashboard_sort_arrow($idx_mes,$sort_vent_idx,$sort_vent_dir) ?></span>
                                </a>
                            </th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody id="txEvoVentTbody">
                    <?php foreach ($datos_vent_table as $canal => $vals):
                        if (array_sum($vals) == 0) continue;
                    ?>
                        <tr style="border-bottom:1px solid #e2e8f4;">
                            <td style="padding:6px 10px;font-weight:600;color:#1a2540;"><?= htmlspecialchars($canal) ?></td>
                            <?php foreach ($vals as $i => $v):
                                $pct = $totales_vent_mes[$i] > 0 ? round(($v / $totales_vent_mes[$i]) * 100, 1) : 0;
                            ?>
                            <td style="text-align:center;padding:6px 8px;color:<?= $pct > 0 ? '#1a2540' : '#9ca3af' ?>;">
                                <?= $pct > 0 ? $pct . '%' : '—' ?>
                            </td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                        <tr style="background:#e8f0fe;font-weight:700;">
                            <td style="padding:6px 10px;color:#2b57a7;">Total</td>
                            <?php foreach ($totales_vent_mes as $t): ?>
                            <td style="text-align:center;padding:6px 8px;color:#2b57a7;"><?= number_format($t) ?></td>
                            <?php endforeach; ?>
                        </tr>
                    </tbody>
                </table>
                </div>
            </div>
            <!-- INSTALACIONES -->
            <div>
                <div class="tx-participacion-nav">
                    <div class="evo-sub" id="txEvoParticipationInstSub"><?= htmlspecialchars($evo_inst_sub) ?></div>
                    <div class="tx-participacion-nav-controls" aria-label="Navegar los períodos de instalaciones">
                        <button type="button" class="tx-participacion-arrow" data-scroll-table="inst" data-scroll-dir="-1" aria-label="Ver períodos anteriores en Instalaciones" title="Meses anteriores">&#8592;</button>
                        <span class="tx-participacion-nav-label">Desplazar <?= $tx_evo_daily_custom ? 'días' : ($periodo === 'semanal' ? 'semanas' : 'meses') ?></span>
                        <button type="button" class="tx-participacion-arrow" data-scroll-table="inst" data-scroll-dir="1" aria-label="Ver períodos siguientes en Instalaciones" title="Meses siguientes">&#8594;</button>
                    </div>
                </div>
                <div class="top-productividad-table-wrap tx-evo-table-scroll" id="txEvoInstScroll" tabindex="0" role="region" aria-label="Matriz de participación de instalaciones, desplázate horizontalmente para consultar todos los períodos">
                <table class="tx-evo-participacion-table" id="txEvoInstTable" style="width:100%;border-collapse:collapse;font-size:0.75rem;">
                    <thead id="txEvoInstThead">
                        <tr>
                            <th style="text-align:left;padding:7px 10px;background:#e8f0fe;color:#000;border-radius:6px 0 0 0;font-size:0.7rem;"><?= htmlspecialchars($evo_col_label) ?></th>
                            <?php foreach ($meses_labels as $idx_mes => $ml): ?>
                            <th style="text-align:center;padding:7px 8px;background:#e8f0fe;color:#000;font-size:0.7rem;">
                                <a href="<?= dashboard_sort_url('sort_inst_mes','sort_inst_dir',$idx_mes,$sort_inst_idx,$sort_inst_dir) ?>" style="color:#000;text-decoration:none;display:inline-flex;gap:4px;align-items:center;justify-content:center;font-weight:700;">
                                    <?= htmlspecialchars($ml) ?> <span><?= dashboard_sort_arrow($idx_mes,$sort_inst_idx,$sort_inst_dir) ?></span>
                                </a>
                            </th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody id="txEvoInstTbody">
                    <?php foreach ($datos_inst_table as $canal => $vals):
                        if (array_sum($vals) == 0) continue;
                    ?>
                        <tr style="border-bottom:1px solid #e2e8f4;">
                            <td style="padding:6px 10px;font-weight:600;color:#1a2540;"><?= htmlspecialchars($canal) ?></td>
                            <?php foreach ($vals as $i => $v):
                                $pct = $totales_inst_mes[$i] > 0 ? round(($v / $totales_inst_mes[$i]) * 100, 1) : 0;
                            ?>
                            <td style="text-align:center;padding:6px 8px;color:<?= $pct > 0 ? '#1a2540' : '#9ca3af' ?>;">
                                <?= $pct > 0 ? $pct . '%' : '—' ?>
                            </td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                        <tr style="background:#e8f0fe;font-weight:700;">
                            <td style="padding:6px 10px;color:#2b57a7;">Total</td>
                            <?php foreach ($totales_inst_mes as $t): ?>
                            <td style="text-align:center;padding:6px 8px;color:#2b57a7;"><?= number_format($t) ?></td>
                            <?php endforeach; ?>
                        </tr>
                    </tbody>
                </table>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>


    <!-- TOP REGIONAL PRODUCTIVIDAD COACHES -->
    <?php if (!empty($top_productividad_coaches) || !empty($top_offender_coaches) || $tx_coaches_motor_error !== null): ?>
    <div class="top-productividad-grid">
        <?php
            $renderTopCoachTable = function($titulo, $subtitulo, $items, $extraClass = '', $mensajeVacio = 'Sin datos para el rango seleccionado.') {
        ?>
        <div class="evo-card top-productividad-card <?= $extraClass ?>">
            <div class="top-productividad-head">
                <div>
                    <div class="top-productividad-title"><?= htmlspecialchars($titulo) ?></div>
                    <div class="top-productividad-sub"><?= htmlspecialchars($subtitulo) ?></div>
                </div>
                <div class="hierarchy-performance-note">TOP REGIONAL · <?= (int)$GLOBALS['dias_productividad_vendedor'] ?> días hábiles</div>
            </div>
            <div class="top-productividad-table-wrap">
                <table class="top-productividad-table">
                    <thead>
                        <tr>
                            <th style="width:34px;"><button type="button" class="tx-index-sort" data-sort-key="rank" aria-label="Ordenar por #"># <span aria-hidden="true" class="tx-index-sort-arrow">⇅</span></button></th>
                            <th><button type="button" class="tx-index-sort" data-sort-key="name" aria-label="Ordenar por Nombre Coach">Nombre Coach <span aria-hidden="true" class="tx-index-sort-arrow">⇅</span></button></th>
                            <th><button type="button" class="tx-index-sort" data-sort-key="district" aria-label="Ordenar por Distrito">Distrito <span aria-hidden="true" class="tx-index-sort-arrow">⇅</span></button></th>
                            <th><button type="button" class="tx-index-sort" data-sort-key="parent" aria-label="Ordenar por Líder">Líder <span aria-hidden="true" class="tx-index-sort-arrow">⇅</span></button></th>
                            <th title="Antigüedad promedio de vendedores ocupados del equipo (HC.fecha_alta)"><button type="button" class="tx-index-sort" data-sort-key="tenure" aria-label="Ordenar por Antig. equipo">Antig. equipo <span aria-hidden="true" class="tx-index-sort-arrow">⇅</span></button></th>
                            <th style="text-align:right;"><button type="button" class="tx-index-sort" data-sort-key="installed" aria-label="Ordenar por Ventas instaladas">Ventas instaladas <span aria-hidden="true" class="tx-index-sort-arrow">⇅</span></button></th>
                            <th style="text-align:right;"><button type="button" class="tx-index-sort" data-sort-key="productivity" aria-label="Ordenar por Prod.">Prod. <span aria-hidden="true" class="tx-index-sort-arrow">⇅</span></button></th>
                            <th style="text-align:right;"><button type="button" class="tx-index-sort" data-sort-key="arpu" aria-label="Ordenar por ARPU">ARPU <span aria-hidden="true" class="tx-index-sort-arrow">⇅</span></button></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($items as $i => $row): ?>
                        <?php
                            $spark = $row['spark'] ?? [];
                            $sparkMax = max(1, !empty($spark) ? max($spark) : 1);
                        ?>
                        <tr class="tx-index-rank-row"
                            data-sort-rank="<?= (int)($i+1) ?>"
                            data-sort-name="<?= htmlspecialchars((string)($row['coach']??''),ENT_QUOTES,'UTF-8') ?>"
                            data-sort-district="<?= htmlspecialchars((string)($row['distrito']??''),ENT_QUOTES,'UTF-8') ?>"
                            data-sort-parent="<?= htmlspecialchars((string)($row['lider']??''),ENT_QUOTES,'UTF-8') ?>"
                            data-sort-tenure="<?= $row['antiguedad_meses']===null ? '-1' : (float)$row['antiguedad_meses'] ?>"
                            data-sort-installed="<?= (int)($row['instalaciones']??0) ?>"
                            data-sort-productivity="<?= (float)($row['productividad']??0) ?>"
                            data-sort-arpu="<?= (float)($row['arpu']??0) ?>">
                            <td><span class="rank-badge"><?= $i + 1 ?></span></td>
                            <td><div class="seller-name" title="<?= htmlspecialchars($row['coach'] ?? '') ?>"><?= htmlspecialchars($row['coach'] ?? '') ?></div></td>
                            <td><span class="seller-district"><?= htmlspecialchars($row['distrito'] ?? '') ?></span></td>
                            <td><div class="seller-small" title="<?= htmlspecialchars($row['lider'] ?? '') ?>"><?= htmlspecialchars($row['lider'] ?? '') ?></div></td>
                            <td class="seller-antiguedad" title="<?= htmlspecialchars(tx_antiguedad_texto_hc_index($row['antiguedad_meses'] ?? null).' · '.$row['antiguedad_con_fecha'].' de '.$row['antiguedad_ocupados'].' vendedores con fecha de alta válida',ENT_QUOTES,'UTF-8') ?>"><?= htmlspecialchars(tx_antiguedad_texto_hc_index($row['antiguedad_meses'] ?? null,true),ENT_QUOTES,'UTF-8') ?></td>
                            <td class="seller-num" title="Cuentas certificadas por Motor HC v0.6.2"><?= number_format((int)($row['instalaciones'] ?? 0)) ?></td>
                            <td class="seller-num">
                                <div class="seller-prod">
                                    <strong title="<?= htmlspecialchars(number_format((int)($row['instalaciones'] ?? 0)).' INS / '.number_format((int)($row['jornadas_operativas'] ?? 0)).' jornadas-persona disponibles (STANDBY descontado)', ENT_QUOTES, 'UTF-8') ?>"><?= number_format((float)($row['productividad'] ?? 0), 2) ?></strong>
                                    <div class="sparkline" title="Tendencia últimas 6 semanas">
                                        <?php foreach ($spark as $sv): ?>
                                            <span style="height:<?= max(3, round(((int)$sv / $sparkMax) * 16)) ?>px;"></span>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            </td>
                            <td class="seller-num">$<?= number_format((float)($row['arpu'] ?? 0), 0) ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (empty($items)): ?>
                        <tr><td colspan="8" style="text-align:center;color:#6b7a99;padding:18px;"><?= htmlspecialchars($mensajeVacio, ENT_QUOTES, 'UTF-8') ?></td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php }; ?>

        <?php $renderTopCoachTable(
            'TOP Five Coaches',
            'PROD. → INS → ARPU · Piso mínimo '.number_format($tx_piso_min_top_coaches).' INS ('.$tx_dias_cal_top_coaches.' días)',
            $top_productividad_coaches,
            'top-productividad',
            ($tx_coaches_motor_error !== null ? 'Sin datos certificados: revisar el log del motor HC.' : 'Ningún coach cumple el piso mínimo de '.number_format($tx_piso_min_top_coaches).' instalaciones para este rango.')
        ); ?>
        <?php $renderTopCoachTable('BOTTOM Five Coaches', 'Menor PROD. → INS → ARPU · HC certificado', $top_offender_coaches, 'top-offender', $tx_coaches_motor_error !== null ? 'Sin datos certificados: revisar el log del motor HC.' : 'Sin coaches activos para este corte.'); ?>
    </div>
    <?php endif; ?>


    <!-- TOP REGIONAL PRODUCTIVIDAD VENDEDORES -->
    <?php if (!empty($top_productividad_vendedores) || !empty($top_offender_vendedores) || $tx_vendedores_motor_error !== null): ?>
    <div class="top-productividad-grid">
        <?php
            $renderTopTable = function($titulo, $subtitulo, $items, $extraClass = '') {
        ?>
        <div class="evo-card top-productividad-card <?= $extraClass ?>">
            <div class="top-productividad-head">
                <div>
                    <div class="top-productividad-title"><?= htmlspecialchars($titulo) ?></div>
                    <div class="top-productividad-sub"><?= htmlspecialchars($subtitulo) ?></div>
                </div>
                <div class="hierarchy-performance-note">TOP REGIONAL · <?= (int)$GLOBALS['dias_productividad_vendedor'] ?> días hábiles</div>
            </div>
            <div class="top-productividad-table-wrap">
                <table class="top-productividad-table">
                    <thead>
                        <tr>
                            <th style="width:34px;"><button type="button" class="tx-index-sort" data-sort-key="rank" aria-label="Ordenar por #"># <span aria-hidden="true" class="tx-index-sort-arrow">⇅</span></button></th>
                            <th><button type="button" class="tx-index-sort" data-sort-key="name" aria-label="Ordenar por Nombre vendedor">Nombre vendedor <span aria-hidden="true" class="tx-index-sort-arrow">⇅</span></button></th>
                            <th><button type="button" class="tx-index-sort" data-sort-key="district" aria-label="Ordenar por Distrito">Distrito <span aria-hidden="true" class="tx-index-sort-arrow">⇅</span></button></th>
                            <th><button type="button" class="tx-index-sort" data-sort-key="parent" aria-label="Ordenar por Coach">Coach <span aria-hidden="true" class="tx-index-sort-arrow">⇅</span></button></th>
                            <th title="Antigüedad individual del vendedor al cierre del corte (HC.fecha_alta)"><button type="button" class="tx-index-sort" data-sort-key="tenure" aria-label="Ordenar por Antigüedad">Antigüedad <span aria-hidden="true" class="tx-index-sort-arrow">⇅</span></button></th>
                            <th style="text-align:right;"><button type="button" class="tx-index-sort" data-sort-key="installed" aria-label="Ordenar por Ventas instaladas">Ventas instaladas <span aria-hidden="true" class="tx-index-sort-arrow">⇅</span></button></th>
                            <th style="text-align:right;"><button type="button" class="tx-index-sort" data-sort-key="productivity" aria-label="Ordenar por Prod.">Prod. <span aria-hidden="true" class="tx-index-sort-arrow">⇅</span></button></th>
                            <th style="text-align:right;"><button type="button" class="tx-index-sort" data-sort-key="arpu" aria-label="Ordenar por ARPU">ARPU <span aria-hidden="true" class="tx-index-sort-arrow">⇅</span></button></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($items as $i => $row): ?>
                        <?php
                            $spark = $row['spark'] ?? [];
                            $sparkMax = max(1, !empty($spark) ? max($spark) : 1);
                        ?>
                        <tr class="tx-index-rank-row"
                            data-sort-rank="<?= (int)($i+1) ?>"
                            data-sort-name="<?= htmlspecialchars((string)($row['vendedor']??''),ENT_QUOTES,'UTF-8') ?>"
                            data-sort-district="<?= htmlspecialchars((string)($row['distrito']??''),ENT_QUOTES,'UTF-8') ?>"
                            data-sort-parent="<?= htmlspecialchars((string)($row['coach']??''),ENT_QUOTES,'UTF-8') ?>"
                            data-sort-tenure="<?= $row['antiguedad_meses']===null ? '-1' : (float)$row['antiguedad_meses'] ?>"
                            data-sort-installed="<?= (int)($row['instalaciones']??0) ?>"
                            data-sort-productivity="<?= (float)($row['productividad']??0) ?>"
                            data-sort-arpu="<?= (float)($row['arpu']??0) ?>">
                            <td><span class="rank-badge"><?= $i + 1 ?></span></td>
                            <td><div class="seller-name" title="<?= htmlspecialchars($row['vendedor'] ?? '') ?>"><?= htmlspecialchars($row['vendedor'] ?? '') ?></div></td>
                            <td><span class="seller-district"><?= htmlspecialchars($row['distrito'] ?? '') ?></span></td>
                            <td><div class="seller-small" title="<?= htmlspecialchars($row['coach'] ?? '') ?>"><?= htmlspecialchars($row['coach'] ?? '') ?></div></td>
                            <td class="seller-antiguedad" title="<?= htmlspecialchars(tx_antiguedad_texto_hc_index($row['antiguedad_meses'] ?? null),ENT_QUOTES,'UTF-8') ?>"><?= htmlspecialchars(tx_antiguedad_texto_hc_index($row['antiguedad_meses'] ?? null,true),ENT_QUOTES,'UTF-8') ?></td>
                            <td class="seller-num"><?= number_format((int)($row['instalaciones'] ?? 0)) ?></td>
                            <td class="seller-num">
                                <div class="seller-prod">
                                    <strong><?= number_format((float)($row['productividad'] ?? 0), 2) ?></strong>
                                    <div class="sparkline" title="Tendencia últimas 6 semanas">
                                        <?php foreach ($spark as $sv): ?>
                                            <span style="height:<?= max(3, round(((int)$sv / $sparkMax) * 16)) ?>px;"></span>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            </td>
                            <td class="seller-num">$<?= number_format((float)($row['arpu'] ?? 0), 0) ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (empty($items)): ?>
                        <tr><td colspan="8" style="text-align:center;color:#6b7a99;padding:18px;"><?= htmlspecialchars($GLOBALS['tx_vendedores_motor_error'] !== null ? 'Datos HC no disponibles: revisar log de Motor HC.' : 'Sin datos para el rango seleccionado.', ENT_QUOTES, 'UTF-8') ?></td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php }; ?>

        <?php $renderTopTable('TOP Regional Vendedor', 'Mayor INS → PROD. → ARPU · Nuevos incluidos · Sin filtro STANDBY', $top_productividad_vendedores, 'top-productividad'); ?>
        <?php $renderTopTable('BOTTOM Regional Vendedor', 'Menor INS → PROD. → ARPU · >3 meses · STANDBY ≤40%', $top_offender_vendedores, 'top-offender'); ?>
    </div>
    <?php endif; ?>




<script>
// Ordenación sin recarga: cada tarjeta TOP/BOTTOM conserva su universo oficial.
// "#" es la posición original del ranking, no el orden temporal de presentación.
(() => {
    const strings = new Intl.Collator('es-MX',{numeric:true,sensitivity:'base'});
    const numeros = new Set(['rank','tenure','installed','productivity','arpu']);
    for (const table of document.querySelectorAll('.top-productividad-table')) {
        const body = table.tBodies[0];
        if (!body) continue;
        const rows = Array.from(body.querySelectorAll('tr.tx-index-rank-row'));
        if (!rows.length) continue;
        const headers = Array.from(table.tHead?.rows[0]?.cells || []);
        for (const header of headers) header.setAttribute('aria-sort','none');
        for (const button of table.querySelectorAll('.tx-index-sort')) {
            button.addEventListener('click', () => {
                const key = button.dataset.sortKey;
                if (!key) return;
                const isActive = table.dataset.currentSort === key;
                const previous = table.dataset.currentDir;
                const dir = isActive ? (previous === 'desc' ? 'asc' : 'desc')
                    : (numeros.has(key) ? 'desc' : 'asc');
                table.dataset.currentSort=key;
                table.dataset.currentDir=dir;
                const sorted=rows.slice().sort((a,b) => {
                    const x=a.dataset['sort'+key.charAt(0).toUpperCase()+key.slice(1)] ?? '';
                    const y=b.dataset['sort'+key.charAt(0).toUpperCase()+key.slice(1)] ?? '';
                    const comparison=numeros.has(key) ? (Number(x)-Number(y)) : strings.compare(x,y);
                    return (dir === 'asc' ? comparison : -comparison)
                        || (Number(a.dataset.sortRank)-Number(b.dataset.sortRank));
                });
                for (const tr of sorted) body.appendChild(tr);
                table.querySelectorAll('.tx-index-sort').forEach(b => {
                    const h=b.closest('th');
                    const active = b === button;
                    if (h) h.setAttribute('aria-sort', active ? (dir==='asc'?'ascending':'descending') : 'none');
                    const arrow=b.querySelector('.tx-index-sort-arrow');
                    if (arrow) arrow.textContent=active ? (dir === 'asc' ? '↑' : '↓') : '⇅';
                });
            });
        }
    }
})();
</script>

    <!-- GEORREFERENCIA TOTALXPEDIENT -->
    <section class="geo-card">
        <div class="geo-header">
            <div>
                <div class="geo-title">Georreferencia TotalXpedient</div>
                <div class="geo-subtitle">Mapa de calor de instalaciones · <?= htmlspecialchars($dashboard_fecha_label) ?></div>
            </div>
            <div class="geo-subtitle">
                <?= $scope_activo ? 'Vista jerárquica seleccionada' : 'Vista actual del dashboard' ?>
            </div>
        </div>

        <?php if ($tx_geo_mostrar_filtro_canales && !empty($tx_geo_canales_disponibles)): ?>
        <form method="get" class="geo-filter">
            <?php foreach ($_GET as $gk => $gv): ?>
                <?php if ($gk === 'geo_canales') continue; ?>
                <?php if (is_array($gv)): ?>
                    <?php foreach ($gv as $gv_item): ?>
                        <input type="hidden" name="<?= htmlspecialchars($gk) ?>[]" value="<?= htmlspecialchars((string)$gv_item) ?>">
                    <?php endforeach; ?>
                <?php else: ?>
                    <input type="hidden" name="<?= htmlspecialchars($gk) ?>" value="<?= htmlspecialchars((string)$gv) ?>">
                <?php endif; ?>
            <?php endforeach; ?>
            <div class="geo-filter-top">
                <div>
                    <div class="geo-filter-title">Filtrar mapa por canal de venta</div>
                    <div class="geo-subtitle" style="margin-top:3px;text-transform:none;letter-spacing:.03em;">
                        <?= empty($tx_geo_canales_sel) ? 'Mostrando todos los canales disponibles' : (count($tx_geo_canales_sel) . ' canal(es) seleccionado(s)') ?>
                    </div>
                </div>
                <div class="geo-filter-actions">
                    <button type="submit" class="geo-filter-btn">Aplicar filtro</button>
                    <?php
                        $qs_geo_clear = $_GET;
                        unset($qs_geo_clear['geo_canales']);
                    ?>
                    <a class="geo-filter-clear" href="?<?= htmlspecialchars(http_build_query($qs_geo_clear)) ?>">Todos los canales</a>
                </div>
            </div>
            <div class="geo-channel-pills">
                <?php foreach ($tx_geo_canales_disponibles as $canal_geo): ?>
                    <?php $is_checked_geo = in_array($canal_geo, $tx_geo_canales_sel, true); ?>
                    <label class="geo-channel-pill <?= $is_checked_geo ? 'active' : '' ?>">
                        <input type="checkbox" name="geo_canales[]" value="<?= htmlspecialchars($canal_geo) ?>" <?= $is_checked_geo ? 'checked' : '' ?>>
                        <?= htmlspecialchars($canal_geo) ?>
                    </label>
                <?php endforeach; ?>
            </div>
        </form>
        <?php endif; ?>

        <div class="geo-kpis">
            <div class="geo-kpi">
                <span>Ventas consideradas</span>
                <strong><?= number_format((int)$tx_geo_ventas_periodo) ?></strong>
                <small><?= empty($tx_geo_canales_sel) ? 'Universo de ventas del periodo' : 'Ventas según canal seleccionado' ?></small>
            </div>
            <div class="geo-kpi">
                <span>Instalaciones del periodo</span>
                <strong><?= number_format((int)$tx_geo_inst_periodo) ?></strong>
                <small><?= empty($tx_geo_canales_sel) ? 'Base contra conversión' : 'Base filtrada por canal' ?></small>
            </div>
            <div class="geo-kpi">
                <span>Instalaciones georreferenciadas</span>
                <strong><?= number_format((int)$tx_geo_total) ?></strong>
                <small><?= number_format((float)$tx_geo_cobertura_pct, 1) ?>% con coordenada válida</small>
            </div>
            <div class="geo-kpi">
                <span>Puntos agrupados en mapa</span>
                <strong><?= number_format(count($tx_geo_marker_points)) ?></strong>
                <small>Coordenadas visibles agrupadas</small>
            </div>
            <div class="geo-kpi">
                <span>Zona más caliente</span>
                <strong><?= htmlspecialchars($tx_geo_zona_caliente) ?></strong>
                <small><?= number_format((int)$tx_geo_zona_caliente_total) ?> instalaciones</small>
            </div>
            <div class="geo-kpi">
                <span>Sin coordenada válida</span>
                <strong><?= number_format((int)$tx_geo_invalidas) ?></strong>
                <small>Registros no mapeados</small>
            </div>
        </div>

        <?php if (!empty($tx_geo_heat_points)): ?>
            <div class="geo-map-wrap">
                <div id="txGeoMap"></div>
                <div class="geo-kmz-badge">Cobertura <span class="geo-kmz-line"></span> Distrito</div>
                <div class="geo-legend">Menor concentración <span class="geo-gradient"></span> Mayor concentración</div>
            </div>
        <?php else: ?>
            <div class="geo-empty">
                No hay instalaciones con latitud/longitud válida para el rango y jerarquía seleccionados.
            </div>
        <?php endif; ?>
    </section>


</main>

<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script src="https://cdn.jsdelivr.net/npm/leaflet.heat@0.2.0/dist/leaflet-heat.js"></script>

<script>
// --- PALETA TOTAL STORE / TOTALXPEDIENT ---
// Manual de identidad: primarios Magenta, Purpura, Azul Electrico;
// secundarios Cian, Lima y Naranja; neutros para apoyo visual.
const txBrandColors = {
    magenta: '#FF006C',
    purpura: '#7A2BFF',
    azulElectrico: '#00A6FF',
    cian: '#00E5FF',
    lima: '#7CFF00',
    naranja: '#FF6500',
    carbon: '#030916',
    grisOscuro: '#2C2F3A',
    grisClaro: '#E0E3EA'
};




// --- GEORREFERENCIA TOTALXPEDIENT ---
const txGeoHeatPoints = <?= json_encode($tx_geo_heat_points, JSON_NUMERIC_CHECK) ?>;
const txGeoMarkerPoints = <?= json_encode($tx_geo_marker_points, JSON_NUMERIC_CHECK) ?>;
const txGeoCentro = <?= json_encode($tx_geo_centro, JSON_NUMERIC_CHECK) ?>;
const txGeoZoom = <?= (int)$tx_geo_zoom ?>;
const txGeoKmzLayers = [
    { name: 'Cobertura Mérida', url: 'assets/kmz/MERIDA.geojson' },
    { name: 'Cobertura Cancún', url: 'assets/kmz/CANCUN.geojson' },
    { name: 'Cobertura Tuxtla', url: 'assets/kmz/TUXTLA.geojson' },
    { name: 'Cobertura Villahermosa', url: 'assets/kmz/VILLAHERMOSA.geojson' },
    { name: 'Cobertura Coatza / Mina', url: 'assets/kmz/COATZA_MINA.geojson' }
];

if (document.getElementById('txGeoMap') && typeof L !== 'undefined') {
    const txGeoMap = L.map('txGeoMap', {
        scrollWheelZoom: false
    }).setView(txGeoCentro, txGeoZoom);

    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; OpenStreetMap'
    }).addTo(txGeoMap);

    const txGeoOverlayMaps = {};
    const txGeoOverlayControl = L.control.layers(null, txGeoOverlayMaps, { collapsed: false, position: 'topright' }).addTo(txGeoMap);

    txGeoKmzLayers.forEach(layerInfo => {
        const overlayGroup = L.layerGroup().addTo(txGeoMap);
        txGeoOverlayControl.addOverlay(overlayGroup, layerInfo.name);

        fetch(layerInfo.url, { cache: 'no-store' })
            .then(response => response.ok ? response.json() : null)
            .then(data => {
                if (!data) return;
                const geoJsonLayer = L.geoJSON(data, {
                    style: {
                        color: '#7A2BFF',
                        weight: 1.4,
                        opacity: 0.9,
                        fillColor: '#7A2BFF',
                        fillOpacity: 0.10
                    },
                    onEachFeature: function(feature, layer) {
                        const nombre = feature && feature.properties && feature.properties.name ? feature.properties.name : layerInfo.name;
                        layer.bindTooltip('<strong>' + nombre + '</strong><br>Cobertura comercial', { sticky: true, opacity: 0.95 });
                    }
                });
                geoJsonLayer.addTo(overlayGroup);
                overlayGroup.bringToBack();
            })
            .catch(() => {
                console.warn('No se pudo cargar la capa de cobertura:', layerInfo.url);
            });
    });

    if (typeof L.heatLayer !== 'undefined' && txGeoHeatPoints.length) {
        L.heatLayer(txGeoHeatPoints, {
            radius: 27,
            blur: 20,
            maxZoom: 17,
            minOpacity: 0.35
        }).addTo(txGeoMap);
    }

    txGeoMarkerPoints.slice(0, 900).forEach(p => {
        const totalGeo = Number(p.total || 0);
        const canalGeo = p.canal || 'SIN CANAL';
        const distritoGeo = p.distrito || 'SIN DISTRITO';
        const vendedorGeo = p.vendedor || 'SIN VENDEDOR';
        const coachGeo = p.coach || 'SIN COACH';
        const playGeo = p.play || 'SIN PLAN';
        const precioGeo = Number(p.precio_lista_descuento || 0);
        const precioGeoFmt = precioGeo > 0
            ? precioGeo.toLocaleString('es-MX', { style: 'currency', currency: 'MXN', maximumFractionDigits: 0 })
            : 'Sin precio';
        const rangoGeo = (p.fecha_min && p.fecha_max)
            ? `${p.fecha_min}${p.fecha_min !== p.fecha_max ? ' al ' + p.fecha_max : ''}`
            : '';
        const detalleGeo =
            `Canal de venta: <strong>${canalGeo}</strong><br>` +
            `Vendedor: <strong>${vendedorGeo}</strong><br>` +
            `Coach: <strong>${coachGeo}</strong><br>` +
            `Play: <strong>${playGeo}</strong><br>` +
            `Precio lista con descuento: <strong>${precioGeoFmt}</strong>` +
            `${totalGeo > 1 ? '<br>Instalaciones agrupadas: <strong>' + totalGeo.toLocaleString('es-MX') + '</strong>' : ''}`;

        L.circleMarker([p.lat, p.lng], {
            radius: Math.min(13, 4 + totalGeo),
            weight: 1,
            fillOpacity: 0.72
        }).addTo(txGeoMap)
          .bindTooltip(detalleGeo, { sticky: true, direction: 'top', opacity: 0.98 })
          .bindPopup(
            `<strong>${distritoGeo}</strong><br>` +
            detalleGeo +
            `${rangoGeo ? '<br>Rango: <strong>' + rangoGeo + '</strong>' : ''}`
        );
    });

    if (txGeoMarkerPoints.length > 1) {
        const bounds = L.latLngBounds(txGeoMarkerPoints.map(p => [p.lat, p.lng]));
        txGeoMap.fitBounds(bounds, { padding: [24, 24], maxZoom: txGeoZoom });
    }

    setTimeout(() => txGeoMap.invalidateSize(), 250);
}


// --- DONUTS (MIX) ---
const inst2p = <?= $inst_2p ?>; const inst3p = <?= $inst_3p ?>;
const instSinClasificar = <?= ($tx_stg_aplicable && $tx_stg_ok) ? (int)$tx_stg_mix_sin_clasificar : 0 ?>;
const vent2p = <?= $vent_2p ?>; const vent3p = <?= $vent_3p ?>; // mostrar % en el mix
const donutOpts = () => ({
    responsive: true, maintainAspectRatio: false,
    plugins: {
        legend: { position: 'bottom', labels: { font: { size: 10 }, padding: 10 } },
        datalabels: {
            color: '#fff', font: { size: 11, weight: 'bold' },
            formatter: (value, ctx) => {
                const t = ctx.dataset.data.reduce((a,b)=>a+b,0);
                return (t === 0 || value === 0) ? '' : ((value/t)*100).toFixed(1) + '%';
            }
        },
        tooltip: { callbacks: { label: ctx => {
            const t = ctx.dataset.data.reduce((a,b)=>a+b,0);
            const p = t > 0 ? ((ctx.parsed/t)*100).toFixed(1) : 0;
            return ` ${ctx.label}: ${ctx.parsed.toLocaleString()} (${p}%)`;
        }}}
    }
});

new Chart(document.getElementById('cInstMix'), {
    type: 'doughnut',
    data: { labels: instSinClasificar > 0 ? ['2P','3P','Sin clasificar'] : ['2P','3P'], datasets: [{ data: instSinClasificar > 0 ? [inst2p, inst3p, instSinClasificar] : [inst2p, inst3p], backgroundColor: instSinClasificar > 0 ? [txBrandColors.azulElectrico, txBrandColors.cian, '#94a3b8'] : [txBrandColors.azulElectrico, txBrandColors.cian], borderWidth: 0 }] },
    options: donutOpts(),
    plugins: [ChartDataLabels]
});
// La segunda dona usa exactamente la misma clasificación del Motor Comercial.
const txPrevMixCanvas = document.getElementById('cInstMixPrev');
if (txPrevMixCanvas) {
    const txPrevMixData = <?= json_encode($tx_mix_previo ?? [],JSON_UNESCAPED_UNICODE) ?>;
    const txPrevSinClasificar = Number(txPrevMixData['Sin clasificar'] || 0);
    new Chart(txPrevMixCanvas, {
        type:'doughnut',
        data: {
            labels: txPrevSinClasificar>0 ? ['2P','3P','Sin clasificar'] : ['2P','3P'],
            datasets: [{
                data: txPrevSinClasificar>0
                    ? [Number(txPrevMixData['2P']||0),Number(txPrevMixData['3P']||0),txPrevSinClasificar]
                    : [Number(txPrevMixData['2P']||0),Number(txPrevMixData['3P']||0)],
                backgroundColor: txPrevSinClasificar>0
                    ? [txBrandColors.azulElectrico,txBrandColors.cian,'#94a3b8']
                    : [txBrandColors.azulElectrico,txBrandColors.cian],
                borderWidth:0
            }]
        },
        options:donutOpts(), plugins:[ChartDataLabels]
    });
}
const txWeeklyMode = <?= ($periodo === 'semanal' && (bool)$tx_evo_week_keys) ? 'true' : 'false' ?>;
const txDailyMode = <?= $tx_evo_daily_custom ? 'true' : 'false' ?>;
const txCompactMode = txWeeklyMode || txDailyMode;
const txDailyFullLabels = <?= json_encode($tx_evo_daily_dates, JSON_UNESCAPED_UNICODE) ?>;
const txArpuFullWeekLabels = <?= json_encode($meses_labels, JSON_UNESCAPED_UNICODE) ?>;
const arpuLabels = <?= json_encode($arpu_labels) ?>;
const arpuData = <?= json_encode($arpu_data) ?>;
const txYoyEnabled = <?= $tx_yoy_enabled ? 'true' : 'false' ?>;
const txYoyArpuData = <?= json_encode($tx_yoy_enabled ? $tx_yoy_arpu_data : []) ?>;

// ARPU: gráfica de línea para visualizar tendencia.
// El eje Y NO inicia en cero; se ajusta alrededor de los valores reales:
// límite inferior = 30% abajo del mínimo, límite superior = 30% arriba del máximo.
const arpuValores = arpuData.concat(txYoyArpuData).map(v => Number(v || 0)).filter(v => v > 0);
const arpuMinReal = arpuValores.length ? Math.min(...arpuValores) : 0;
const arpuMaxReal = arpuValores.length ? Math.max(...arpuValores) : 0;
const arpuYMin = arpuMinReal > 0 ? Math.floor((arpuMinReal * 0.70) / 10) * 10 : 0;
const arpuYMax = arpuMaxReal > 0 ? Math.ceil((arpuMaxReal * 1.30) / 10) * 10 : 100;

new Chart(document.getElementById('cArpuHist'), {
    type: 'line',
    data: {
        labels: arpuLabels,
        datasets: [{
            label: 'ARPU',
            data: arpuData,
            borderColor: txBrandColors.magenta,
            backgroundColor: 'rgba(255, 0, 108, 0.10)',
            pointBackgroundColor: txBrandColors.magenta,
            pointBorderColor: '#ffffff',
            pointBorderWidth: 2,
            pointRadius: ctx => txCompactMode ? (ctx.dataIndex === arpuLabels.length-1 ? 3 : 1.4) : (arpuLabels.length > 8 ? 3 : 4),
            pointHoverRadius: 6,
            pointHitRadius: txCompactMode ? 12 : 6,
            borderWidth: 3,
            tension: 0.35,
            fill: true
        }, ...(txYoyEnabled ? [{
            label: 'ARPU año anterior',
            data: txYoyArpuData,
            borderColor: '#64748b',
            backgroundColor: 'rgba(100,116,139,.08)',
            pointRadius: 2,
            borderDash: [6, 4],
            borderWidth: 2,
            tension: 0.35,
            spanGaps: false,
            fill: false
        }] : [])]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        layout: { padding: { top: 32, right: 32, left: 4 } },
        plugins: {
            legend: { display: txYoyEnabled, position: 'bottom', labels:{boxWidth:12,font:{size:10}} },
            datalabels: {
                anchor: 'end',
                align: 'top',
                offset: ctx => ctx.dataIndex === arpuLabels.length - 1 ? 9 : 5,
                clip: false,
                color: '#1a2540',
                font: { weight: '900', size: 10 },
                display: ctx => ctx.datasetIndex === 0 && (txCompactMode
                    ? ctx.dataIndex === arpuLabels.length - 1
                    : ((arpuLabels.length - 1 - ctx.dataIndex) % 2 === 0))
                    && Number(arpuData[ctx.dataIndex] || 0) > 0,
                formatter: value => value > 0 ? '$' + Math.round(value).toLocaleString('es-MX') : ''
            },
            tooltip: {
                mode: 'index', intersect: false,
                callbacks: {
                    title: contexts => {
                        const i = contexts?.[0]?.dataIndex ?? -1;
                        return txDailyMode ? (txDailyFullLabels[i] ? txDailyFullLabels[i].split('-').reverse().join('/') : (arpuLabels[i] || '')) : (txWeeklyMode ? (txArpuFullWeekLabels[i] || arpuLabels[i] || '') : (arpuLabels[i] || ''));
                    },
                    label: ctx => ctx.parsed.y === null ? ' ' + ctx.dataset.label + ': sin precio válido'
                        : ' ' + ctx.dataset.label + ': $' + Number(ctx.parsed.y).toLocaleString('es-MX', {maximumFractionDigits: 2})
                }
            }
        },
        scales: {
            y: {
                min: arpuYMin,
                max: arpuYMax,
                grid: { color: '#e2e8f4' },
                ticks: {
                    font: { size: 10 },
                    callback: value => '$' + Number(value).toLocaleString('es-MX')
                }
            },
            x: {
                grid: { display: false },
                ticks: { font: { size: txCompactMode ? 9 : 10, weight: 'bold' },
                    minRotation: 0, maxRotation: txCompactMode ? 0 : 50,
                    autoSkip: true, maxTicksLimit: txDailyMode ? 12 : (txWeeklyMode ? 6 : 7) }
            }
        }
    },
    plugins: [ChartDataLabels]
});

// --- EVOLUCIÓN APILADA (ENERO 2026 → CORTE SELECCIONADO) ---
const labels6 = <?= json_encode($meses_labels) ?>;

const canalColores = {
    // Paleta alineada al manual de identidad Total Store
    'Cambaceo':                    txBrandColors.azulElectrico,
    'Punto de Venta':              txBrandColors.magenta,
    'Call Center':                 txBrandColors.naranja,
    'eCommerce':                   txBrandColors.purpura,
    'Venta Digital':               txBrandColors.cian,
    'Winback':                     '#FF00B8',
    'Desarrollos':                 txBrandColors.lima,
    'Distribuidor':                '#FF8A00',
    'Autoempresarios Autorizados': '#3B5BFF',
    'Otro':                        txBrandColors.grisClaro,
    'Residencial':                 txBrandColors.azulElectrico,
    'Negocios':                    txBrandColors.magenta,
    '2P':                          txBrandColors.azulElectrico,
    '3P':                          txBrandColors.magenta,
    'Bundle':                      txBrandColors.magenta,
    'No Bundle':                   txBrandColors.azulElectrico,
    'Sin clasificar':              '#94a3b8',
};

// ... (Obtención de datasets igual que antes) ...
const instCanales = <?= json_encode(empty($datos_inst_stacked) ? [] : array_keys($datos_inst_stacked)) ?>;
const instData    = <?= json_encode(empty($datos_inst_stacked) ? [] : array_values($datos_inst_stacked)) ?>;
const ventCanales = <?= json_encode(empty($datos_vent_stacked) ? [] : array_keys($datos_vent_stacked)) ?>;
const ventData    = <?= json_encode(empty($datos_vent_stacked) ? [] : array_values($datos_vent_stacked)) ?>;

// CACHE CLIENTE DE EVOLUCIÓN
// Las cuatro vistas se calculan una sola vez en PHP y se entregan juntas.
// Al cambiar de botón no se hace request, no se recarga el dashboard y no se recalculan KPIs.
const txEvoViewCache = <?= json_encode($tx_evo_cache_views, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const txEvoInitialView = <?= json_encode($evo_view) ?>;
const txYoyHistoryAvailable = <?= $tx_yoy_cobertura ? 'true' : 'false' ?>;
const txEvoCatalogOk = <?= $tx_evo_fuente_catalogo_ok ? 'true' : 'false' ?>;
window.txEvoViewCache = txEvoViewCache;
try {
    const txEvoStorageKey = 'talia:evo:' + <?= json_encode(hash('sha256', ($rol ?? '').'|'.($scope_pos ?? '').'|'.$periodo.'|'.$fecha_inicio_dashboard.'|'.$fecha_fin_dashboard.'|'.implode(',',$tx_dashboard_dias_iso))) ?>;
    sessionStorage.setItem(txEvoStorageKey, JSON.stringify(txEvoViewCache));
} catch (e) { /* cache persistente opcional */ }

// 1. PLUGIN PARA LOS TOTALES (Con ajuste de margen superior)
const pluginTotalesArriba = {
    id: 'pluginTotalesArriba',
    afterDatasetsDraw: (chart) => {
        if (!chart.data.datasets || !chart.data.datasets.length) return;
        const ctx = chart.ctx;

        // Mantener etiquetas del total ACTUAL en mensual/diario.
        // En semanal se omiten para evitar saturacion.
        if (!txWeeklyMode && chart.data.datasets[0] && Array.isArray(chart.data.datasets[0].data)) {
            chart.data.datasets[0].data.forEach((_, index) => {
                let total = 0, topY = chart.scales.y.bottom, metaX = 0, hasData = false;
                for (let k = 0; k < chart.data.datasets.length; k++) {
                    if (chart.data.datasets[k].txYoyHistorical || !chart.isDatasetVisible(k)) continue;
                    const meta = chart.getDatasetMeta(k);
                    const val = Number(chart.data.datasets[k].data[index] || 0);
                    if (val > 0 && meta.data[index]) {
                        total += val;
                        metaX = meta.data[index].x;
                        topY = Math.min(topY, meta.data[index].y);
                        hasData = true;
                    }
                }
                if (hasData && total > 0) {
                    ctx.save();
                    ctx.fillStyle = '#1a2540';
                    ctx.font = (txDailyMode ? 'bold 10px' : 'bold 13px') + ' "Segoe UI", sans-serif';
                    ctx.textAlign = 'center';
                    ctx.textBaseline = 'bottom';
                    ctx.fillText(total.toLocaleString('es-MX'), metaX, topY - 8);
                    ctx.restore();
                }
            });
        }

        // Etiquetas explicitas sobre el TOTAL DEL ANO ANTERIOR.
        // En semanal se rotulan hasta 10 puntos mas el ultimo, sin consultas extra.
        const historicalIndex = chart.data.datasets.findIndex(ds => ds && ds.txYoyHistorical);
        if (!txYoyEnabled || historicalIndex < 0 || !chart.isDatasetVisible(historicalIndex)) return;
        const ds = chart.data.datasets[historicalIndex];
        const meta = chart.getDatasetMeta(historicalIndex);
        const values = Array.isArray(ds.data) ? ds.data.map(v => Number(v || 0)) : [];
        const nonZero = values.filter(v => v > 0).length;
        const step = txWeeklyMode ? Math.max(1, Math.ceil(nonZero / 10)) : 1;
        let seen = 0;
        const lastValidIndex = values.findLastIndex(v => v > 0);
        values.forEach((value, index) => {
            if (value <= 0) return;
            const shouldLabel = ((seen++ % step) === 0) || index === lastValidIndex;
            if (!shouldLabel) return;
            const point = meta.data[index];
            if (!point || !Number.isFinite(point.x) || !Number.isFinite(point.y)) return;
            ctx.save();
            ctx.fillStyle = '#475569';
            ctx.font = (txWeeklyMode ? '600 9px' : '700 10px') + ' "Segoe UI", sans-serif';
            ctx.textAlign = 'center';
            ctx.textBaseline = 'bottom';
            ctx.fillText(value.toLocaleString('es-MX'), point.x, point.y - 8);
            ctx.restore();
        });
    }
};

// 2. OPCIONES DE LAS BARRAS
// FIX: ampliar el eje Y con un colchón de 10% sobre el valor mensual más alto.
// Esto evita que la etiqueta superior del mes más alto quede recortada.
function txStackTotals(matrix){
    if (!matrix || !matrix.length) return [];
    const len = Math.max(...matrix.map(row => row.length || 0));
    const totals = Array(len).fill(0);
    matrix.forEach(row => {
        row.forEach((value, idx) => {
            totals[idx] += Number(value || 0);
        });
    });
    return totals;
}

function txRoundedAxisMax(maxValue){
    const padded = Math.ceil((Number(maxValue || 0) * 1.10));
    if (padded <= 100) return 100;
    const step = padded <= 1000 ? 100 : 200;
    return Math.ceil(padded / step) * step;
}

function makeStackOpts(matrix, historicalTotals = []){
    const totals = txStackTotals(matrix);
    const maxTotal = Math.max(0, ...(totals.length?totals:[0]), ...(historicalTotals||[]));
    const axisMax = txRoundedAxisMax(maxTotal);

    return {
        responsive: true,
        maintainAspectRatio: false,
        layout: {
            padding: { top: 26 }
        },
        datasets: { bar: { categoryPercentage: txCompactMode ? 0.92 : 0.8,
            barPercentage: txCompactMode ? 0.9 : 0.9, maxBarThickness: txWeeklyMode ? 16 : (txDailyMode ? 32 : 42) } },
        plugins: { 
            legend: { display: true, position: 'bottom', labels: { boxWidth: 12, font: { size: 10 } } },
            tooltip: {
                // Un solo tooltip por semana/mes/dia: todas las categorias y su total.
                // En vez de repetir cifras sobre cada barra, los datos quedan al pasar el cursor.
                mode: 'index',
                intersect: false,
                filter: item => Number(item.parsed?.y || 0) > 0,
                callbacks: {
                    title: contexts => {
                        const i = contexts?.[0]?.dataIndex ?? -1;
                        return txDailyMode ? (txDailyFullLabels[i] ? txDailyFullLabels[i].split('-').reverse().join('/') : (labels6[i] || '')) : (labels6[i] || '');
                    },
                    label: item => ' ' + item.dataset.label + ': ' + Number(item.parsed?.y || 0).toLocaleString('es-MX'),
                    footer: items => {
                        if (!items.length) return '';
                        const total = items.filter(item => !item.dataset.txYoyHistorical)
                            .reduce((s, item) => s + Number(item.parsed?.y || 0), 0);
                        const tipo = txWeeklyMode ? 'SEMANAL' : (txDailyMode ? 'DIARIO' : 'MENSUAL');
                        return 'TOTAL ' + tipo + ': ' + total.toLocaleString('es-MX');
                    }
                }
            },
            datalabels: { 
                display: (context) => !txCompactMode && !context.dataset.txYoyHistorical && context.dataset.data[context.dataIndex] > 0,
                color: '#ffffff',
                font: { weight: 'bold', size: 11 },
                textShadowColor: 'rgba(0, 0, 0, 0.5)',
                textShadowBlur: 4,
                formatter: Math.round
            }
        },
        scales: {
            y: { 
                stacked: true, 
                beginAtZero: true,
                max: axisMax,
                grace: '10%',
                grid: { color: '#e2e8f4' },
                ticks: { font: { size: 11 } }
            },
            x: { 
                stacked: true, 
                grid: { display: false },
                ticks: { font: { size: txCompactMode ? 9 : 10, weight: 'bold' }, autoSkip: true,
                    maxTicksLimit: txDailyMode ? 13 : (txWeeklyMode ? 8 : 10), maxRotation: txCompactMode ? 0 : 40 } 
            }
        }
    };
}

const txInstEvoChart = new Chart(document.getElementById('cInstEvo'), {
    type: 'bar',
    data: {
        labels: labels6,
        datasets: instCanales.map((c, i) => ({
            label: c,
            data: instData[i],
            backgroundColor: canalColores[c] || txBrandColors.grisClaro,
            borderRadius: i === instCanales.length - 1 ? 4 : 0,
        }))
    },
    options: makeStackOpts(instData),
    plugins: [pluginTotalesArriba]
});

const txVentEvoChart = new Chart(document.getElementById('cVentEvo'), {
    type: 'bar',
    data: {
        labels: labels6,
        datasets: ventCanales.map((c, i) => ({
            label: c,
            data: ventData[i],
            backgroundColor: canalColores[c] || txBrandColors.grisClaro,
            borderRadius: i === ventCanales.length - 1 ? 4 : 0,
        }))
    },
    options: makeStackOpts(ventData),
    plugins: [pluginTotalesArriba]
});

function txEvoMatrix(view, source){
    const cfg = txEvoViewCache[view] || txEvoViewCache.canal || {};
    const matrix = cfg[source] || {};
    const labels = Object.keys(matrix);
    return {
        labels,
        data: labels.map(label => Array.isArray(matrix[label]) ? matrix[label].map(v => Number(v || 0)) : [])
    };
}

function txEvoDatasets(matrix, historicalTotals=[]){
    const actual = matrix.labels.map((label, i) => ({
        label,
        data: matrix.data[i],
        backgroundColor: canalColores[label] || txBrandColors.grisClaro,
        borderRadius: i === matrix.labels.length - 1 ? 4 : 0,
    }));
    if (txYoyEnabled && historicalTotals && historicalTotals.length && historicalTotals.some(v=>v>0)) {
        actual.push({
            type: 'line', txYoyHistorical:true, label:'Total año anterior',
            data:historicalTotals, borderColor:'#475569', backgroundColor:'#475569',
            pointRadius: txWeeklyMode ? 2 : 2.5, pointHoverRadius:5, pointHitRadius:12, borderDash:[6,4], borderWidth:2,
            tension:0.2, fill:false, stack:'historico', order:0
        });
    }
    return actual;
}

const txEvoSortState = {
    vent: { idx: Math.max(0, labels6.length - 1), dir: 'desc' },
    inst: { idx: Math.max(0, labels6.length - 1), dir: 'desc' }
};

function txEscapeHtml(value){
    return String(value ?? '')
        .replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;')
        .replaceAll('"','&quot;').replaceAll("'",'&#039;');
}

function txEvoTotals(matrix){
    const totals = Array(labels6.length).fill(0);
    Object.values(matrix || {}).forEach(vals => {
        (vals || []).forEach((v, i) => { if (i < totals.length) totals[i] += Number(v || 0); });
    });
    return totals;
}

function txRenderEvoTable(view, source){
    const cfg = txEvoViewCache[view] || txEvoViewCache.canal;
    const matrix = cfg[source] || {};
    const totals = txEvoTotals(matrix);
    const previous = txYoyEnabled ? (cfg['yoy_' + source] || {}) : {};
    const totalsPrevious = txYoyEnabled ? (cfg['yoy_' + source + '_totales'] || []) : [];
    const stateKey = source === 'vent' ? 'vent' : 'inst';
    const state = txEvoSortState[stateKey];
    const thead = document.getElementById(source === 'vent' ? 'txEvoVentThead' : 'txEvoInstThead');
    const tbody = document.getElementById(source === 'vent' ? 'txEvoVentTbody' : 'txEvoInstTbody');
    if (!thead || !tbody) return;

    const arrow = idx => idx === state.idx ? (state.dir === 'desc' ? '↓' : '↑') : '⇅';
    thead.innerHTML = '<tr>' +
        '<th style="text-align:left;padding:7px 10px;background:#e8f0fe;color:#000;border-radius:6px 0 0 0;font-size:0.7rem;">' + txEscapeHtml(cfg.col_label) + '</th>' +
        labels6.map((label, idx) => '<th style="text-align:center;padding:7px 8px;background:#e8f0fe;color:#000;font-size:0.7rem;">' +
            '<button type="button" class="tx-evo-sort-btn" data-evo-source="' + stateKey + '" data-evo-idx="' + idx + '" style="border:0;background:transparent;color:#000;display:inline-flex;gap:4px;align-items:center;justify-content:center;font-weight:700;cursor:pointer;white-space:nowrap;">' +
            txEscapeHtml(label) + ' <span>' + arrow(idx) + '</span></button></th>').join('') + '</tr>';

    const names = [...new Set([...Object.keys(matrix), ...Object.keys(previous)])];
    const entries = names.map(name => [name, matrix[name] || Array(labels6.length).fill(0)])
        .filter(([name,vals]) => (vals || []).reduce((a,v)=>a+Number(v||0),0)>0 ||
            ((previous[name]||[]).reduce((a,v)=>a+Number(v||0),0)>0));
    entries.sort((a,b) => {
        const av = Number((a[1] || [])[state.idx] || 0);
        const bv = Number((b[1] || [])[state.idx] || 0);
        return state.dir === 'asc' ? av - bv : bv - av;
    });

    let html = '';
    entries.forEach(([name, vals]) => {
        html += '<tr style="border-bottom:1px solid #e2e8f4;">';
        html += '<td style="padding:6px 10px;font-weight:600;color:#1a2540;">' + txEscapeHtml(name) + '</td>';
        labels6.forEach((_, i) => {
            const v = Number((vals || [])[i] || 0);
            const pct = totals[i] > 0 ? Math.round((v / totals[i]) * 1000) / 10 : 0;
            let cell = pct > 0 ? pct.toLocaleString('es-MX',{maximumFractionDigits:1}) + '%' : '—';
            if (txYoyEnabled) {
                const oldVal = Number((previous[name] || [])[i] || 0);
                const oldTotal = Number(totalsPrevious[i] || 0);
                if (oldTotal > 0) {
                    const oldPct = oldVal / oldTotal * 100;
                    const delta = pct - oldPct;
                    const sign = delta > 0 ? '+' : '';
                    cell += '<span class="tx-yoy-table-prior">AA ' + oldVal.toLocaleString('es-MX') + ' (' + oldPct.toLocaleString('es-MX',{maximumFractionDigits:1}) + '%) · '+sign+delta.toLocaleString('es-MX',{maximumFractionDigits:1})+' pp</span>';
                } else cell += '<span class="tx-yoy-table-prior">AA sin datos</span>';
            }
            html += '<td style="text-align:center;padding:6px 8px;color:' + (pct > 0 ? '#1a2540' : '#9ca3af') + ';">' + cell + '</td>';
        });
        html += '</tr>';
    });
    html += '<tr style="background:#e8f0fe;font-weight:700;"><td style="padding:6px 10px;color:#2b57a7;">Total</td>' +
        totals.map((t,i) => '<td style="text-align:center;padding:6px 8px;color:#2b57a7;">' + Number(t).toLocaleString('es-MX') +
            (txYoyEnabled ? '<span class="tx-yoy-table-prior">AA ' + (Number(totalsPrevious[i]||0)>0 ? Number(totalsPrevious[i]).toLocaleString('es-MX') : 'sin datos') + '</span>' : '') + '</td>').join('') + '</tr>';
    tbody.innerHTML = html;

    thead.querySelectorAll('.tx-evo-sort-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            const idx = Number(btn.dataset.evoIdx || 0);
            if (state.idx === idx) state.dir = state.dir === 'desc' ? 'asc' : 'desc';
            else { state.idx = idx; state.dir = 'desc'; }
            txRenderEvoTable(view, source);
        });
    });
}

// Resumen ejecutivo del último período; se recalcula al alternar Canal/Oferta/Plays/Bundle.
// Se suma la misma matriz que dibuja la gráfica. No requiere consultas adicionales.
function txEvoMostrarUltimoTotal(id, matrix) {
    const badge = document.getElementById(id);
    if (!badge) return;
    const last = labels6.length - 1;
    const series = Array.isArray(matrix?.data) ? matrix.data : [];
    if (last < 0 || !series.length) {
        badge.hidden = true;
        return;
    }
    const total = series.reduce((s, fila) => s + Number((fila || [])[last] || 0), 0);
    const etiqueta = String(labels6[last] || '');
    const semana = (etiqueta.match(/^S\d+/i) || [])[0] || 'Última semana';
    badge.hidden = false;
    badge.querySelector('.tx-evo-badge-semana').textContent = semana + ' · Total';
    badge.querySelector('.tx-evo-badge-total').textContent = total.toLocaleString('es-MX');
    badge.setAttribute('aria-label', semana + ': ' + total.toLocaleString('es-MX') + ' en total');
}

function txApplyEvoView(view, updateUrl = true){
    if (!txEvoViewCache[view]) view = 'canal';
    const cfg = txEvoViewCache[view];
    const inst = txEvoMatrix(view, 'inst');
    const vent = txEvoMatrix(view, 'vent');

    const historyInst = txYoyEnabled ? (cfg.yoy_inst_totales || []) : [];
    const historyVent = txYoyEnabled ? (cfg.yoy_vent_totales || []) : [];
    txInstEvoChart.data.datasets = txEvoDatasets(inst, historyInst);
    txInstEvoChart.options = makeStackOpts(inst.data, historyInst);
    txInstEvoChart.update();

    txVentEvoChart.data.datasets = txEvoDatasets(vent, historyVent);
    txVentEvoChart.options = makeStackOpts(vent.data, historyVent);
    txVentEvoChart.update();

    if (txWeeklyMode) {
        txEvoMostrarUltimoTotal('txEvoInstUltima', inst);
        txEvoMostrarUltimoTotal('txEvoVentUltima', vent);
    }

    const mapText = {
        txEvoTitle: cfg.titulo,
        txEvoParticipationTitle: cfg.participacion_titulo,
        txEvoVentSub: cfg.vent_sub,
        txEvoInstSub: cfg.inst_sub,
        txEvoParticipationVentSub: cfg.vent_sub,
        txEvoParticipationInstSub: cfg.inst_sub,
    };
    Object.entries(mapText).forEach(([id, value]) => {
        const el = document.getElementById(id);
        if (el) el.textContent = value || '';
    });

    const sourceError = document.getElementById('txEvoError');
    if (sourceError) sourceError.style.display = (cfg.catalogo && !txEvoCatalogOk) ? '' : 'none';

    document.querySelectorAll('.tx-evo-toggle-link').forEach(a => {
        a.classList.toggle('active', a.dataset.evoView === view);
    });

    txRenderEvoTable(view, 'vent');
    txRenderEvoTable(view, 'inst');

    if (updateUrl && window.history && window.history.replaceState) {
        const url = new URL(window.location.href);
        url.searchParams.set('evo_view', view);
        history.replaceState({evo_view:view}, '', url.toString());
    }
}

document.querySelectorAll('.tx-evo-toggle-link').forEach(a => {
    a.addEventListener('click', (ev) => {
        ev.preventDefault();
        txApplyEvoView(a.dataset.evoView || 'canal', true);
    });
});

// TalIA navegabilidad: control por matriz, independiente de la otra tabla.
// Por defecto se muestra el mes más reciente, que es el corte ejecutivo vigente.
const txEvoScrollElements = {
    vent: document.getElementById('txEvoVentScroll'),
    inst: document.getElementById('txEvoInstScroll')
};
function txUpdateParticipationArrows(source) {
    const el = txEvoScrollElements[source];
    if (!el) return;
    const max = Math.max(0, el.scrollWidth - el.clientWidth);
    document.querySelectorAll('.tx-participacion-arrow[data-scroll-table="' + source + '"]').forEach(btn => {
        const dir = Number(btn.dataset.scrollDir || 0);
        btn.disabled = dir < 0 ? el.scrollLeft <= 2 : el.scrollLeft >= max - 2;
    });
}
function txResetParticipationToLatest() {
    Object.entries(txEvoScrollElements).forEach(([source, el]) => {
        if (!el) return;
        el.scrollLeft = Math.max(0, el.scrollWidth - el.clientWidth);
        txUpdateParticipationArrows(source);
    });
}
Object.entries(txEvoScrollElements).forEach(([source, el]) => {
    if (el) el.addEventListener('scroll', () => txUpdateParticipationArrows(source), {passive:true});
});
document.querySelectorAll('.tx-participacion-arrow').forEach(btn => {
    btn.addEventListener('click', () => {
        const source = btn.dataset.scrollTable;
        const el = txEvoScrollElements[source];
        if (!el) return;
        const dir = Number(btn.dataset.scrollDir || 0);
        const delta = Math.max(200, Math.round(el.clientWidth * .70));
        el.scrollBy({left:delta * dir,behavior:'smooth'});
    });
});
// En Semanal, no ampliar artificialmente las gráficas: todas las semanas
// quedan visibles; conservar scroll sólo en la tabla de Participación.
// Re-render inicial para que tablas y controles queden bajo el mismo motor JS.
txApplyEvoView(txEvoInitialView, false);
requestAnimationFrame(txResetParticipationToLatest);
window.addEventListener('resize', () => {
    Object.keys(txEvoScrollElements).forEach(txUpdateParticipationArrows);
}, {passive:true});
</script>


<script>
(function(){
    const dropdown=document.getElementById('dashboardRangeDropdown');
    const trigger=document.getElementById('dashboardRangeTrigger');
    const panel=document.getElementById('dashboardRangePanel');
    if(!dropdown || !trigger || !panel)return;
    trigger.addEventListener('click',e=>{e.stopPropagation();dropdown.classList.toggle('open');});
    panel.addEventListener('click',e=>e.stopPropagation());
    document.addEventListener('click',()=>dropdown.classList.remove('open'));

    const weekGrid=document.getElementById('dashWeekdayGrid');
    if(weekGrid){
        const input=document.getElementById('dashDiasSemanaInput');
        const weekButtons=[...weekGrid.querySelectorAll('.tx-nav-weekday:not(:disabled)')];
        function sync(){
            let selected=weekButtons.filter(x=>x.classList.contains('selected-start'));
            if(!selected.length && weekButtons[0]) {weekButtons[0].classList.add('selected-start','selected-end');selected=[weekButtons[0]];}
            input.value=selected.map(x=>Number(x.dataset.weekday)).sort((a,b)=>a-b).join(',');
        }
        weekButtons.forEach(b=>b.addEventListener('click',()=>{
            const chosen=!b.classList.contains('selected-start');
            b.classList.toggle('selected-start',chosen);b.classList.toggle('selected-end',chosen);sync();
        }));
        document.getElementById('dashWeekFullBtn')?.addEventListener('click',()=>{
            weekButtons.forEach(b=>b.classList.add('selected-start','selected-end'));sync();
        });
        sync();
        return;
    }
    const grid=document.getElementById('dashCalendarGrid');
    const inputFrom=document.getElementById('dashFechaInicio');
    const inputTo=document.getElementById('dashFechaFin');
    const summary=document.getElementById('dashRangeSummary');
    if(!grid || !inputFrom || !inputTo)return;
    let start=grid.dataset.startDate, end=grid.dataset.endDate;
    let clickMode='start';
    const months=['Enero','Febrero','Marzo','Abril','Mayo','Junio','Julio','Agosto','Septiembre','Octubre','Noviembre','Diciembre'];
    function parseLocal(iso){let p=iso.split('-').map(Number);return new Date(p[0],p[1]-1,p[2],12);}
    function toISO(d){return `${d.getFullYear()}-${String(d.getMonth()+1).padStart(2,'0')}-${String(d.getDate()).padStart(2,'0')}`;}
    function human(a,b){let x=parseLocal(a),y=parseLocal(b);return x.getFullYear()===y.getFullYear()&&x.getMonth()===y.getMonth()
      ? `${months[x.getMonth()]} ${x.getDate()}–${y.getDate()} ${x.getFullYear()}`
      : `${months[x.getMonth()]} ${x.getDate()} - ${months[y.getMonth()]} ${y.getDate()} ${y.getFullYear()}`;}
    function paint(){
        if(start>end)[start,end]=[end,start];
        inputFrom.value=start;inputTo.value=end;
        grid.querySelectorAll('.calendar-day[data-date]').forEach(btn=>{
            let d=btn.dataset.date;
            btn.classList.toggle('selected-start',d===start);
            btn.classList.toggle('selected-end',d===end);
            btn.classList.toggle('in-range',d>start&&d<end);
        });
        if(summary){
            let d=parseLocal(start),y=d.getFullYear(),m=d.getMonth()-1;
            if(m<0){m=11;y--;}
            let back=new Date(y,m,Math.min(d.getDate(),new Date(y,m+1,0).getDate()),12);
            let n=Math.round((parseLocal(end)-parseLocal(start))/86400000);
            let backEnd=new Date(back);backEnd.setDate(backEnd.getDate()+n);
            summary.textContent=human(toISO(back),toISO(backEnd))+' vs '+human(start,end);
        }
    }
    grid.querySelectorAll('.calendar-day[data-date]:not(:disabled)').forEach(btn=>btn.addEventListener('click',()=>{
        let d=btn.dataset.date;
        if(clickMode==='start'){start=d;end=d;clickMode='end';}
        else {end=d;clickMode='start';}
        paint();
    }));
    paint();
})();
</script>

<!-- ── MODAL CAMBIAR CONTRASEÑA ── -->
<div class="modal-overlay" id="modalPassword">
    <div class="modal-box" onclick="event.stopPropagation()">
        <div class="modal-title">🔑 Cambiar contraseña</div>
        <div class="modal-subtitle">La nueva contraseña debe tener al menos 8 caracteres</div>

        <div class="modal-field">
            <label for="pwdActual">Contraseña actual</label>
            <input type="password" id="pwdActual" placeholder="••••••••" autocomplete="current-password">
            <div class="modal-msg" id="msgActual"></div>
        </div>

        <div class="modal-field">
            <label for="pwdNueva">Nueva contraseña</label>
            <input type="password" id="pwdNueva" placeholder="••••••••" autocomplete="new-password" oninput="checkStrength()">
            <div class="pwd-strength"><div class="pwd-strength-bar" id="strengthBar"></div></div>
            <div class="modal-msg" id="msgNueva"></div>
        </div>

        <div class="modal-field">
            <label for="pwdConfirm">Confirmar nueva contraseña</label>
            <input type="password" id="pwdConfirm" placeholder="••••••••" autocomplete="new-password">
            <div class="modal-msg" id="msgConfirm"></div>
        </div>

        <div class="modal-msg" id="msgGeneral" style="font-size:0.85rem;margin-top:4px;"></div>

        <div class="modal-actions">
            <button class="btn-cancel" onclick="closeChangePassword()">Cancelar</button>
            <button class="btn-save" id="btnGuardar" onclick="submitChangePassword()">Guardar cambios</button>
        </div>
    </div>
</div>

<script>
/* ── DROPDOWN USER BADGE ── */
function toggleUserMenu(e) {
    e.stopPropagation();
    const badge = document.getElementById('userBadge');
    badge.classList.toggle('open');
}
document.addEventListener('click', () => {
    document.getElementById('userBadge').classList.remove('open');
});

/* ── MODAL CONTRASEÑA ── */
function openChangePassword(e) {
    e.stopPropagation();
    document.getElementById('userBadge').classList.remove('open');
    resetPasswordModal();
    document.getElementById('modalPassword').classList.add('active');
    setTimeout(() => document.getElementById('pwdActual').focus(), 150);
}
function closeChangePassword() {
    document.getElementById('modalPassword').classList.remove('active');
}
document.getElementById('modalPassword').addEventListener('click', closeChangePassword);

function resetPasswordModal() {
    ['pwdActual','pwdNueva','pwdConfirm'].forEach(id => {
        const el = document.getElementById(id);
        el.value = '';
        el.classList.remove('error');
    });
    ['msgActual','msgNueva','msgConfirm','msgGeneral'].forEach(id => {
        const el = document.getElementById(id);
        el.textContent = '';
        el.className = 'modal-msg';
    });
    document.getElementById('strengthBar').style.width = '0';
    document.getElementById('strengthBar').style.background = '';
    document.getElementById('btnGuardar').disabled = false;
}

function checkStrength() {
    const pwd = document.getElementById('pwdNueva').value;
    const bar = document.getElementById('strengthBar');
    let score = 0;
    if (pwd.length >= 8)  score++;
    if (/[A-Z]/.test(pwd)) score++;
    if (/[0-9]/.test(pwd)) score++;
    if (/[^A-Za-z0-9]/.test(pwd)) score++;
    const colors = ['#ef4444','#f59e0b','#10b981','#2b57a7'];
    const widths = ['25%','50%','75%','100%'];
    bar.style.width  = pwd.length ? widths[score - 1] || '10%' : '0';
    bar.style.background = pwd.length ? colors[score - 1] || '#ef4444' : '';
}

async function submitChangePassword() {
    const actual  = document.getElementById('pwdActual').value.trim();
    const nueva   = document.getElementById('pwdNueva').value.trim();
    const confirm = document.getElementById('pwdConfirm').value.trim();
    let ok = true;

    // Reset
    ['pwdActual','pwdNueva','pwdConfirm'].forEach(id => document.getElementById(id).classList.remove('error'));
    ['msgActual','msgNueva','msgConfirm','msgGeneral'].forEach(id => { document.getElementById(id).textContent=''; document.getElementById(id).className='modal-msg'; });

    if (!actual) {
        document.getElementById('pwdActual').classList.add('error');
        document.getElementById('msgActual').textContent = 'Ingresa tu contraseña actual';
        document.getElementById('msgActual').className = 'modal-msg error';
        ok = false;
    }
    if (nueva.length < 8) {
        document.getElementById('pwdNueva').classList.add('error');
        document.getElementById('msgNueva').textContent = 'Mínimo 8 caracteres';
        document.getElementById('msgNueva').className = 'modal-msg error';
        ok = false;
    }
    if (nueva !== confirm) {
        document.getElementById('pwdConfirm').classList.add('error');
        document.getElementById('msgConfirm').textContent = 'Las contraseñas no coinciden';
        document.getElementById('msgConfirm').className = 'modal-msg error';
        ok = false;
    }
    if (!ok) return;

    const btn = document.getElementById('btnGuardar');
    btn.disabled = true;
    btn.textContent = 'Guardando…';

    try {
        const res = await fetch('cambiar_password.php', {
            method: 'POST',
            headers: {'Content-Type':'application/json'},
            body: JSON.stringify({ actual, nueva })
        });

        // Leer siempre texto crudo primero para detectar errores PHP/HTML
        const rawText = await res.text();
        let data;
        try {
            data = JSON.parse(rawText);
        } catch(parseErr) {
            // El servidor no devolvio JSON puro — mostramos la respuesta real
            const msg = document.getElementById('msgGeneral');
            msg.innerHTML = '<b>Error del servidor (HTTP ' + res.status + '):</b><br><code style="font-size:0.72rem;word-break:break-all;white-space:pre-wrap;">' + rawText.substring(0, 500).replace(/</g,'&lt;') + '</code>';
            msg.className = 'modal-msg error';
            btn.disabled = false;
            btn.textContent = 'Guardar cambios';
            return;
        }

        if (data.ok) {
            const msg = document.getElementById('msgGeneral');
            msg.textContent = '✅ Contraseña actualizada correctamente';
            msg.className = 'modal-msg success';
            setTimeout(closeChangePassword, 2000);
        } else {
            document.getElementById('pwdActual').classList.add('error');
            const msg = document.getElementById('msgActual');
            msg.textContent = data.error || 'Contraseña actual incorrecta';
            msg.className = 'modal-msg error';
            btn.disabled = false;
            btn.textContent = 'Guardar cambios';
        }
    } catch(err) {
        const msg = document.getElementById('msgGeneral');
        msg.textContent = 'Error de red: ' + err.message;
        msg.className = 'modal-msg error';
        btn.disabled = false;
        btn.textContent = 'Guardar cambios';
    }
}
</script>
<script>
// NPPF 360: Chart.js ya está cargado por INDEX; sin dependencias adicionales.
(function(){
 if(typeof Chart==='undefined')return;
 const data=<?= json_encode($tx360, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?: 'null' ?>;
 if(!data || !data.ok)return;
 const fmt=(v)=>Number(v).toLocaleString('es-MX');
 const fmtPct=v=>Number(v).toFixed(2)+'%';
 const safe=s=>String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
 const speedCanvas=document.getElementById('tx360Speed');
 let speedChart=null,trendChart=null;
 const speedPalette=['#16b9db','#f0448b','#923cf0','#f1b532','#00a6ff','#19bda0','#686fd9','#e1784f','#9aa8bc','#746fc0'];
 const speedNumber=s=>{const m=String(s).match(/[\d,.]+/);return m?Number(m[0].replace(/,/g,'')):Number.POSITIVE_INFINITY;};
 const selected=()=>[...document.querySelectorAll('.tx360-global-filter .tx360-speedcheck:checked')].map(e=>e.value);
 // Escala local: máximo observado + 10% de aire, sin modificar tasas reales.
 const scaleMax=(rates,cap=100)=>{
  const peak=Math.max(0,...rates.filter(Number.isFinite));
  if(peak<=0)return 1;
  if(peak>=cap)return cap;
  const target=Math.min(cap,peak*1.10);
  const step=target<=10?0.5:target<=40?1:target<=70?2:5;
  return Math.min(cap,Math.ceil((target-1e-9)/step)*step);
 };
 const barWidth=(pct,max)=>Math.max(0,Math.min(100,100*pct/Math.max(max,0.001)));

 function combineMetrics(chosen, dimension){
  const result={};
  for(const period of [...new Set(chosen.map(k=>k==='prevent'?'m1':k))]){
   for(const [key,row] of Object.entries(data.cohortGroups?.[period]?.[dimension]||{})){
    const v=result[key]??={ins:0,nppf:0,prevent:0}; v.ins+=Number(row.ins||0);
   }
  }
  for(const cohort of chosen){const period=cohort==='prevent'?'m1':cohort;
   for(const [key,row] of Object.entries(data.cohortGroups?.[period]?.[dimension]||{})){
    const v=result[key]??={ins:0,nppf:0,prevent:0};
    if(cohort==='prevent')v.prevent+=Number(row.prevent||0);
    else v.nppf+=Number(row.nppf||0);
   }
  }
  return result;
 }
 function renderLists(chosen){
  document.querySelectorAll('.tx360-dynamic-list').forEach(card=>{
   const dim=card.dataset.dimension, items=combineMetrics(chosen,dim);
   const ordered=Object.entries(items).sort((a,b)=>{
    const ar=a[1].ins? (a[1].nppf+a[1].prevent)/a[1].ins:Infinity;
    const br=b[1].ins? (b[1].nppf+b[1].prevent)/b[1].ins:Infinity;
    return ar-br || b[1].ins-a[1].ins;
   });
   const maxBar=scaleMax(ordered.map(([,r])=>r.ins?100*(r.nppf+r.prevent)/r.ins:0));
   const total=Object.values(items).reduce((s,r)=>({ins:s.ins+r.ins,nppf:s.nppf+r.nppf,prevent:s.prevent+r.prevent}),{ins:0,nppf:0,prevent:0});
   const cases=total.nppf+total.prevent;
   const title=card.querySelector('.tx360-card-title'); if(title)title.textContent=(dim==='district'?'NPPF por distrito':'NPPF por canal')+' · selección';
   const subtitle=card.querySelector('.tx360-subtitle');if(subtitle)subtitle.textContent=chosen.map(k=>k==='prevent'?'M1 preventivo':k.toUpperCase()).join(' · ')||'Ninguna cosecha seleccionada';
   const totalEl=card.querySelector('.tx360-total'); if(totalEl)totalEl.innerHTML='NPPF <strong>'+fmt(total.nppf)+' / '+fmt(total.ins)+'</strong> · '+(total.ins?fmtPct(100*total.nppf/total.ins):'N/D')+(chosen.includes('prevent')?' · <em>Preventivo '+fmt(total.prevent)+'</em>':'');
   const holder=card.querySelector('.tx360-items');if(!holder)return;
   holder.innerHTML=ordered.map(([name,r])=>{
    const cases=r.nppf+r.prevent, rate=r.ins?100*cases/r.ins:0;
    const cls=rate<4?'good':rate<=5?'warn':'bad';
    return '<div class="tx360-item"><div class="tx360-line"><strong title="'+safe(name)+'">'+safe(name)+'</strong><span class="tx360-rate '+cls+'">'+(r.ins?fmtPct(rate):'N/D')+'</span></div><div class="tx360-track"><div class="tx360-fill '+cls+'" style="width:'+barWidth(rate,maxBar)+'%"></div></div><div class="tx360-line tx360-mini"><span>'+fmt(r.nppf)+' NPPF / '+fmt(r.ins)+' INS</span>'+(chosen.includes('prevent')?'<span>Prev. '+fmt(r.prevent)+'</span>':'')+'</div></div>';
   }).join('')||'<div class="tx360-message">Selecciona una cosecha.</div>';
  });
 }
 function combineClusters(chosen){
  const rows={};
  const periods=[...new Set(chosen.map(k=>k==='prevent'?'m1':k))];
  for(const period of periods)for(const [key,r] of Object.entries(data.clusters?.byCohort?.[period]||{})){
   const v=rows[key]??={name:r.name,district:r.district,ins:0,nppf:0,prevent:0};v.ins+=Number(r.ins||0);
  }
  for(const k of chosen){const period=k==='prevent'?'m1':k;
   for(const [key,r] of Object.entries(data.clusters?.byCohort?.[period]||{})){
    const v=rows[key]??={name:r.name,district:r.district,ins:0,nppf:0,prevent:0};
    if(k==='prevent')v.prevent+=Number(r.prevent||0); else v.nppf+=Number(r.nppf||0);
   }
  }
  return Object.values(rows).filter(r=>r.ins>0).sort((a,b)=>(a.nppf+a.prevent)/a.ins-(b.nppf+b.prevent)/b.ins || b.ins-a.ins || (a.district+'|'+a.name).localeCompare(b.district+'|'+b.name,'es'));
 }
 function renderClusters(chosen){
  const all=combineClusters(chosen),half=Math.ceil(all.length/2);
  const halves={top:all.slice(0,half),bottom:all.slice(half).reverse()};
  // BOTTOM: una instalación aislada (1/1=100%) mantiene su porcentaje visible,
  // pero no distorsiona la escala de las demás barras. El siguiente máximo con
  // exposición de al menos 2 INS define la escala (+10% de margen).
  // Si todos los clústeres tienen una única instalación, usar escala normal.
  const bottomScalable=halves.bottom.filter(r=>r.ins>1);
  const bottomReference=bottomScalable.length?bottomScalable:halves.bottom;
  const scales={
   top:scaleMax(halves.top.map(r=>100*(r.nppf+r.prevent)/r.ins)),
   bottom:scaleMax(bottomReference.map(r=>100*(r.nppf+r.prevent)/r.ins))
  };
  document.querySelectorAll('.tx360-cluster-card').forEach(card=>{
   const mode=card.dataset.half,list=card.querySelector('.tx360-cluster-list');if(!list)return;
   const rows=halves[mode]||[];
   const count=card.querySelector('.tx360-cluster-count');if(count)count.textContent=fmt(rows.length)+' de '+fmt(all.length)+' clústeres · '+(mode==='top'?'mejor':'peor')+' mitad';
   list.innerHTML=rows.map((r,j)=>{
    const cases=r.nppf+r.prevent,pct=100*cases/r.ins,cls=pct<4?'good':pct<=5?'warn':'bad';
    return '<div class="tx360-cluster-item"><div class="tx360-cluster-head"><strong title="'+safe(r.name)+'">'+(mode==='top'?j+1:all.length-j)+'. '+safe(r.name)+'</strong><span class="tx360-rate '+cls+'">'+fmtPct(pct)+'</span></div><div class="tx360-cluster-district">'+safe(r.district)+' <span>'+fmt(cases)+' / '+fmt(r.ins)+' INS'+(chosen.includes('prevent')?' · prev '+fmt(r.prevent):'')+'</span></div><div class="tx360-track"><div class="tx360-fill '+cls+'" style="width:'+barWidth(pct,scales[mode])+'%"></div></div></div>';
   }).join('')||'<div class="tx360-message">Sin clústeres para la selección.</div>';
   list.scrollTop=0;
  });
 }
 function renderSpeed(chosen){
  if(!speedCanvas)return;
  const records=data.speeds||{},counts={};
  const periods=[...new Set(chosen.map(k=>k==='prevent'?'m1':k))];
  for(const period of periods)for(const [name,row] of Object.entries(records[period]||{})){
   (counts[name]??={ins:0,nppf:0,prevent:0}).ins+=Number(row.ins||0);
  }
  for(const period of chosen){const key=period==='prevent'?'m1':period;
   for(const [name,row] of Object.entries(records[key]||{})){
    const r=counts[name]??={ins:0,nppf:0,prevent:0};
    if(period==='prevent')r.prevent+=Number(row.prevent||0);
    else r.nppf+=Number(row.nppf||0);
   }
  }
  const ordered=Object.entries(counts).map(([name,v])=>({name,...v,cases:v.nppf+v.prevent})).filter(r=>r.ins||r.cases)
    .sort((a,b)=>speedNumber(a.name)-speedNumber(b.name) || a.name.localeCompare(b.name,'es'));
  const totalCases=ordered.reduce((n,r)=>n+r.cases,0),totalIns=ordered.reduce((n,r)=>n+r.ins,0);
  const maxRate=scaleMax(ordered.map(r=>r.ins?100*r.cases/r.ins:0));
  const legend=document.getElementById('tx360SpeedLegend');
  legend.innerHTML=ordered.map((r,i)=>{
   const rate=r.ins?100*r.cases/r.ins:null;
   const w=rate===null?0:Math.min(100,rate/maxRate*100);
   const clr=speedPalette[i%speedPalette.length];
   return '<div class="tx360-speedentry"><div class="tx360-speedname"><span class="tx360-speeddot" style="background:'+clr+'"></span>'+safe(r.name)+'</div><div class="tx360-speedtrack" title="'+(rate===null?'Sin instalaciones':fmtPct(rate))+'"><div class="tx360-speedfill" style="width:'+w+'%"></div></div><div class="tx360-speedvalues">'+fmt(r.cases)+' / '+fmt(r.ins)+' · <strong>'+(rate===null?'N/D':fmtPct(rate))+'</strong></div></div>';
  }).join('')||'<span>Selecciona al menos una cosecha.</span>';
  document.getElementById('tx360SpeedSummary').textContent=totalIns
   ?fmt(totalCases)+' casos · '+fmt(totalIns)+' instalaciones · '+fmtPct(100*totalCases/totalIns)+' (selección). Barras = tasa por velocidad; anillo = participación de casos.'
   :'Sin instalaciones para la selección.';
  if(speedChart){speedChart.destroy();speedChart=null;}
  const included=ordered.filter(r=>r.cases>0);
  if(included.length){speedChart=new Chart(speedCanvas,{type:'doughnut',data:{labels:included.map(r=>r.name),datasets:[{
   data:included.map(r=>r.cases),backgroundColor:included.map(r=>speedPalette[ordered.indexOf(r)%speedPalette.length]),borderColor:'#fff',borderWidth:2,hoverOffset:5
  }]},options:{responsive:true,maintainAspectRatio:false,cutout:'65%',plugins:{legend:{display:false},tooltip:{callbacks:{label:ctx=>ctx.label+': '+fmt(ctx.raw)+' casos ('+fmtPct(100*ctx.raw/totalCases)+' de los casos)'}}}}});}
 }
 // Cada cosecha se grafica por su MES REAL de instalación, no por todo 2026.
 // Prevención M1 se presenta como punto separado y no se suma a confirmado.
 const cohortMonth=(key)=>{
  const label=String(data.cohortLabels?.[key]||'');
  const match=label.match(/(\d{2})\/(\d{2})\/(\d{4})/);
  return match?match[3]+'-'+match[2]:null;
 };
 const monthLabel=(m)=>{const [y,mm]=m.split('-');return new Date(Number(y),Number(mm)-1,1).toLocaleDateString('es-MX',{month:'short',year:'2-digit'});};
 function updateTrend(chosen){
  if(!trendChart)return;
  const selectedMonths=[...new Set(chosen.map(k=>cohortMonth(k==='prevent'?'m1':k)).filter(Boolean))].sort();
  const activeMonths=selectedMonths.filter(m=>Object.prototype.hasOwnProperty.call(data.trend||{},m));
  trendChart.$tx360ActiveMonths=activeMonths;
  trendChart.data.labels=activeMonths.map(monthLabel);
  trendChart.data.datasets.forEach(ds=>{
   if(ds.label==='Instalaciones')ds.data=activeMonths.map(m=>Number(data.trend[m]?.ins||0));
   if(ds.label==='NPPF confirmado (%)')ds.data=activeMonths.map(m=>{
    const r=data.trend[m]||{},ins=Number(r.ins||0);
    const key=Object.entries(data.cohortLabels||{}).find(([k])=>k!=='prevent'&&cohortMonth(k)===m)?.[0];
    return key&&chosen.includes(key)&&ins?+(100*Number(r.nppf||0)/ins).toFixed(2):null;
   });
   if(ds.label==='M1 preventivo (%)')ds.data=activeMonths.map(m=>{
    const r=data.trend[m]||{},ins=Number(r.ins||0);
    return chosen.includes('prevent')&&m===cohortMonth('m1')&&ins&&Number(r.prevent||0)>0?+(100*Number(r.prevent)/ins).toFixed(2):null;
   });
  });
  trendChart.update();
 }
 function updateAll(){const chosen=selected();renderLists(chosen);renderClusters(chosen);renderSpeed(chosen);updateTrend(chosen);}
 document.querySelectorAll('.tx360-global-filter .tx360-speedcheck').forEach(el=>el.addEventListener('change',updateAll));
 // FIX: pintar tarjetas/listados desde el primer render, ANTES de crear la tendencia Chart.js.
 // Si un plugin de la tendencia falla durante su primer dibujo, el selector ya no
 // dejara los rankings y las velocidades vacios hasta que el usuario cambie M2.
 updateAll();
 const trend=document.getElementById('tx360Trend');
 if(trend){
  const months=Object.keys(data.trend||{}), values=months.map(m=>data.trend[m]);
  const monthLabels=months.map(m=>{const [y,mm]=m.split('-');return new Date(Number(y),Number(mm)-1,1).toLocaleDateString('es-MX',{month:'short',year:'2-digit'});});
  const m1Key=data.m1_month||null;
  const installData=values.map(v=>v.ins||0);
  const confirmedPct=values.map(v=>v.ins?+(100*v.nppf/v.ins).toFixed(2):null);
  const preventPts=values.map((v,i)=> months[i]===m1Key && v.ins && v.prevent ? +(100*v.prevent/v.ins).toFixed(2) : null);
  const highlightPlugin={id:'tx360M1Highlight',beforeDatasetsDraw(chart,args,opts){const m1Index=(chart.$tx360ActiveMonths||[]).indexOf(m1Key);if(m1Index<0)return;const {ctx,chartArea,scales:{x}}=chart;const meta=x.getPixelForValue(m1Index);const prev=x.getPixelForValue(Math.max(0,m1Index-0.5));const next=x.getPixelForValue(Math.min((chart.$tx360ActiveMonths||[]).length-1,m1Index+0.5));ctx.save();ctx.fillStyle='rgba(246,218,118,0.16)';ctx.fillRect(prev,chartArea.top,next-prev,chartArea.bottom-chartArea.top);ctx.restore();},afterDraw(chart,args,opts){const m1Index=(chart.$tx360ActiveMonths||[]).indexOf(m1Key);if(m1Index<0)return;const {ctx,chartArea,scales:{x}}=chart;const xPos=x.getPixelForValue(m1Index);ctx.save();ctx.fillStyle='#8a6a00';ctx.font='700 10px Arial';ctx.textAlign='center';ctx.fillText('M1',xPos,chartArea.top+12);ctx.restore();}};
  const nppfPointLabels={id:'tx360NppfPointLabels',afterDatasetsDraw(chart){
   const datasetIndex=chart.data.datasets.findIndex(d=>d.label==='NPPF confirmado (%)');
   if(datasetIndex<0)return;
   const meta=chart.getDatasetMeta(datasetIndex);
   const ctx=chart.ctx;ctx.save();ctx.font='bold 11px Arial, sans-serif';ctx.textAlign='center';ctx.textBaseline='bottom';
   const top=chart.chartArea.top;
   meta.data.forEach((point,i)=>{
    const value=Number(chart.data.datasets[datasetIndex].data[i]);if(chart.data.datasets[datasetIndex].data[i]===null || !Number.isFinite(value) || !point || point.skip)return;
    const label=value.toFixed(2)+'%';const x=point.x;const y=Math.max(top+15,point.y-9);
    const width=ctx.measureText(label).width+8;
    ctx.fillStyle='rgba(255,255,255,.93)';ctx.fillRect(x-width/2,y-12,width,14);
    ctx.fillStyle='#d71569';ctx.fillText(label,x,y);
   });ctx.restore();
  }};
  trendChart=new Chart(trend,{type:'bar',data:{labels:monthLabels,datasets:[
   {type:'bar',label:'Instalaciones',order:10,data:installData,backgroundColor:'rgba(11,165,239,.68)',borderColor:'#0289d5',borderWidth:0,yAxisID:'yIns',borderRadius:4,maxBarThickness:54,categoryPercentage:.82,barPercentage:.88},
   {type:'line',label:'NPPF confirmado (%)',order:1,data:confirmedPct,borderColor:'#f01879',backgroundColor:'rgba(243,41,127,.25)',tension:.3,fill:'origin',borderWidth:4,pointRadius:4,pointHoverRadius:7,yAxisID:'yPct'},
   {type:'line',label:'M1 preventivo (%)',order:0,data:preventPts,borderColor:'#f3af25',backgroundColor:'#f3af25',showLine:false,pointRadius:5,pointHoverRadius:6,yAxisID:'yPct'}
  ]},options:{responsive:true,maintainAspectRatio:false,layout:{padding:{top:20}},plugins:{legend:{position:'bottom',labels:{boxWidth:13,color:'#233756',font:{size:12,weight:'bold'}}},tooltip:{callbacks:{afterBody:(items)=>{const idx=items[0].dataIndex;const month=trendChart?.$tx360ActiveMonths?.[idx];const v=(data.trend||{})[month]||{};return 'NPPF: '+fmt(v.nppf||0)+' · Prev.: '+fmt(v.prevent||0)+' · INS: '+fmt(v.ins||0);}}}},scales:{yIns:{beginAtZero:true,position:'left',grid:{drawBorder:false},ticks:{color:'#344963',font:{size:11,weight:'bold'},callback:v=>fmt(v)}},yPct:{beginAtZero:true,position:'right',grid:{drawOnChartArea:false},ticks:{color:'#344963',font:{size:11,weight:'bold'},callback:v=>v+'%'}},x:{ticks:{color:'#344963',font:{size:11,weight:'bold'},maxRotation:0,autoSkip:true,maxTicksLimit:12}}}},plugins:[highlightPlugin,nppfPointLabels]});
 }
 updateAll();
})();
</script>
</body>
</html>