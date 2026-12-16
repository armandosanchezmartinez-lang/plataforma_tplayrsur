<?php
set_time_limit(0);
ini_set('memory_limit', '512M');

// Solamente los administradores pueden ejecutar el importador.
require_once __DIR__ . '/../admin/admin_guard.php';

require_once $_SERVER['DOCUMENT_ROOT'] . '/plataforma/includes/SimpleXLSX.php';
use Shuchkin\SimpleXLSX;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
include $_SERVER['DOCUMENT_ROOT'] . '/plataforma/includes/conexion.php';

$mensaje = "";
$tipo_mensaje = "";

if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_FILES['archivo'])) {
    $archivo = $_FILES['archivo'];
    $ext = strtolower(pathinfo($archivo['name'], PATHINFO_EXTENSION));

    if ($archivo['error'] !== UPLOAD_ERR_OK) {
        $mensaje = "No se pudo recibir el archivo.";
        $tipo_mensaje = "error";
    } elseif ($ext !== 'xlsx') {
        $mensaje = "Solo se permiten archivos .xlsx";
        $tipo_mensaje = "error";
    } elseif ($xlsx = SimpleXLSX::parse($archivo['tmp_name'])) {
        // La primera hoja contiene los datos; no se importa la hoja Información.
        $filas = $xlsx->rows();
        $encabezado = $filas[0] ?? [];

        // Validar las columnas B, C, D y E antes de importar.
        if (trim((string)($encabezado[1] ?? '')) !== 'CuentaFactura: Id de Cuenta BRM'
            || strpos(trim((string)($encabezado[2] ?? '')), 'NombreProducto') !== 0
            || trim((string)($encabezado[3] ?? '')) !== 'PrecioUnitarioBase'
            || trim((string)($encabezado[4] ?? '')) !== 'Fecha de creación') {
            $mensaje = "El archivo no tiene los encabezados esperados en las columnas B, C, D y E.";
            $tipo_mensaje = "error";
        } else {
            $total = 0;
            $nuevos = 0;
            $coincidencias = 0;
            $errores = 0;

            // Convierte una fecha Excel (serial o texto) a YYYY-MM-DD.
            $fecha = function($val) {
                $val = trim((string)$val);
                if ($val === '') return null;

                // Excel guarda las fechas como números en su sistema de 1900.
                if (is_numeric($val)) {
                    $serial = (int)$val;
                    if ($serial < 61 || $serial > 2958465) return null;
                    return gmdate('Y-m-d', ($serial - 25569) * 86400);
                }

                // SimpleXLSX puede devolver fecha ISO con hora o texto dd/mm/yyyy.
                $val = explode(' ', str_replace('T', ' ', $val))[0];
                if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $val, $m)) {
                    $anio = (int)$m[1];
                    $mes = (int)$m[2];
                    $dia = (int)$m[3];
                } elseif (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/', $val, $m)) {
                    $dia = (int)$m[1];
                    $mes = (int)$m[2];
                    $anio = (int)$m[3];
                } else {
                    return null;
                }

                if ($anio < 1000 || !checkdate($mes, $dia, $anio)) return null;
                return sprintf('%04d-%02d-%02d', $anio, $mes, $dia);
            };

            // El índice UNIQUE de los cuatro campos detecta las coincidencias.
            // Si ya existen los cuatro valores, se conserva el ID del registro.
            try {
                $stmt = mysqli_prepare($conexion, "INSERT INTO complementos_instalaciones (
                    cuenta, nombre_producto, precio_unitario_base, fecha_creacion
                ) VALUES (?,?,?,?)
                ON DUPLICATE KEY UPDATE
                    cuenta = VALUES(cuenta),
                    nombre_producto = VALUES(nombre_producto),
                    precio_unitario_base = VALUES(precio_unitario_base),
                    fecha_creacion = VALUES(fecha_creacion)");

                mysqli_stmt_bind_param($stmt, "ssss",
                    $v_cuenta, $v_nombre_producto, $v_precio_unitario_base, $v_fecha_creacion
                );

                // 0: N.º de fila (se ignora)
                // 1: CuentaFactura: Id de Cuenta BRM
                // 2: NombreProducto
                // 3: PrecioUnitarioBase
                // 4: Fecha de creación
                for ($i = 1; $i < count($filas); $i++) {
                    $f = $filas[$i];

                    $v_cuenta = trim((string)($f[1] ?? ''));
                    $v_nombre_producto = trim((string)($f[2] ?? ''));
                    $precio = trim((string)($f[3] ?? ''));
                    $fecha_excel = $f[4] ?? '';

                    // No contar filas completamente vacías como errores.
                    if ($v_cuenta === '' && $v_nombre_producto === ''
                        && $precio === '' && trim((string)$fecha_excel) === '') continue;

                    // Fuera de Pulso, las cuentas BRM se guardan sin ceros iniciales.
                    $v_cuenta = ltrim($v_cuenta, '0');

                    $precio = str_replace(['$', ',', ' '], '', $precio);
                    $v_fecha_creacion = $fecha($fecha_excel);

                    if ($v_cuenta === '' || strlen($v_cuenta) > 20
                        || $v_nombre_producto === ''
                        || !is_numeric($precio) || abs((float)$precio) > 99999999.99
                        || $v_fecha_creacion === null) {
                        $errores++;
                        continue;
                    }

                    // Conservar los dos decimales que admite la tabla.
                    $v_precio_unitario_base = number_format((float)$precio, 2, '.', '');

                    try {
                        mysqli_stmt_execute($stmt);
                        $total++;

                        // INSERT: 1 fila afectada. Coincidencia: 0 o 2.
                        if (mysqli_stmt_affected_rows($stmt) === 1) {
                            $nuevos++;
                        } else {
                            $coincidencias++;
                        }
                    } catch (mysqli_sql_exception $e) {
                        $errores++;
                        error_log('Importar complementos, fila ' . ($i + 1) . ': ' . $e->getMessage());
                    }
                }

                mysqli_stmt_close($stmt);

                $mensaje = "Registros procesados: $total. Nuevos: $nuevos. Coincidencias: $coincidencias. Errores: $errores.";
                $tipo_mensaje = $errores > 0 ? "error" : "exito";
            } catch (mysqli_sql_exception $e) {
                error_log('Importar complementos: ' . $e->getMessage());
                $mensaje = "No se pudo completar la importación. Revisa la tabla y su índice UNIQUE. Registros procesados: $total.";
                $tipo_mensaje = "error";
            }
        }
    } else {
        $mensaje = "Error al leer el archivo Excel: " . SimpleXLSX::parseError();
        $tipo_mensaje = "error";
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Importar Complementos de Instalaciones</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: 'Segoe UI', sans-serif; background: #f0f2f5; display: flex; justify-content: center; align-items: center; min-height: 100vh; padding: 16px; }
        .card { background: white; padding: 40px; border-radius: 12px; box-shadow: 0 4px 20px rgba(0,0,0,0.1); width: 100%; max-width: 500px; }
        h2 { color: #1a1a2e; margin-bottom: 8px; }
        p.sub { color: #666; font-size: 0.9rem; margin-bottom: 24px; }
        .zona-upload { border: 2px dashed #059669; border-radius: 10px; padding: 40px; text-align: center; color: #059669; cursor: pointer; margin-bottom: 20px; transition: background 0.2s; overflow-wrap: anywhere; }
        .zona-upload:hover { background: #ecfdf5; }
        input[type="file"] { display: none; }
        button { width: 100%; padding: 12px; background: #059669; color: white; border: none; border-radius: 8px; font-size: 1rem; font-weight: 600; cursor: pointer; }
        button:hover { background: #047857; }
        .exito { background: #dcfce7; color: #166534; padding: 14px; border-radius: 8px; margin-bottom: 20px; }
        .error { background: #fee2e2; color: #991b1b; padding: 14px; border-radius: 8px; margin-bottom: 20px; }
        .back { display: block; text-align: center; margin-top: 16px; color: #059669; text-decoration: none; font-size: 0.9rem; }
    </style>
</head>
<body>
<div class="card">
    <h2>Importar Complementos de Instalaciones</h2>
    <p class="sub">Sube el reporte Excel (.xlsx) de complementos de instalaciones.</p>
    <?php if ($mensaje): ?>
        <div class="<?= $tipo_mensaje ?>"><?= htmlspecialchars($mensaje, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <form method="POST" enctype="multipart/form-data">
        <label for="archivo">
            <div class="zona-upload" id="zona">
                Haz clic para seleccionar tu archivo .xlsx
                <br><small id="nombre-archivo"></small>
            </div>
        </label>
        <input type="file" name="archivo" id="archivo" accept=".xlsx" required onchange="mostrarNombre(this)">
        <button type="submit">Importar datos</button>
    </form>
    <a href="../admin/admin_importadores.php" class="back">← Volver a Importadores</a>
</div>
<script>
function mostrarNombre(input) {
    const nombre = input.files[0]?.name || '';
    document.getElementById('nombre-archivo').textContent = nombre;
    document.getElementById('zona').style.background = '#ecfdf5';
}
</script>
</body>
</html>
