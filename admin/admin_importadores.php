<?php
require_once __DIR__ . '/admin_guard.php';
require_once __DIR__ . '/admin_helpers.php';

$grupos = [
    'Ventas y operaciones' => [
        'import_ventas.php' => 'Ventas',
        'import_instalaciones.php' => 'Instalaciones',
        'import_cancelaciones.php' => 'Cancelaciones',
        'import_pronostico_cancelaciones.php' => 'Pronóstico de cancelaciones',
        'import_buen_mes_reto.php' => 'Reto Buen Mes',
        'import_nppf.php' => 'NPPF',
    ],
    'Headcount e identidad' => [
        'import_hc.php' => 'Headcount (HC)',
        'import_historial_identidad_colaborador.php' => 'Historial de identidad del colaborador',
        'import_hc v24062026.php' => 'Headcount (HC) - v24/06/2026',
        'import_hcv16102026.php' => 'Headcount (HC) - v16/10/2026',
        'import_hcv20102026.php' => 'Headcount (HC) - v20/10/2026',
    ],
    'Metas y forecast' => [
        'import_metas_forecast_directores_final.php' => 'Metas y forecast de directores (final)',
        'import_metas_instalacion.php' => 'Metas de instalación',
        'import_metas_semanales.php' => 'Metas semanales',
    ],
    'Catálogos y clusters' => [
        'import_catalogo.php' => 'Catálogo',
        'import_clusters_bdu.php' => 'Clusters BDU',
    ],
];
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>ADMIN TotalXpedient | Importadores</title>
    <link rel="stylesheet" href="../xpedient-v2.css">
    <style>
        body {font-family:Arial,sans-serif;padding:24px;background:#f5f7fa}
        .import-grid {display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:16px;align-items:start}
        .import-card {background:#fff;padding:20px;border-radius:14px;box-shadow:0 2px 8px rgba(0,0,0,.08)}
        .import-card h2 {margin:0 0 16px;font-size:21px}
        a.import-btn {display:block;text-decoration:none;color:#fff;background:#111827;padding:12px;border-radius:10px;margin:8px 0;text-align:center;overflow-wrap:anywhere}
        a.import-btn:hover {background:#374151}
        a.import-back {display:inline-block;text-decoration:none;color:#111827;background:#fff;border:1px solid #d1d5db;padding:10px 16px;border-radius:10px;margin-bottom:20px}
        a.import-back:hover {background:#e5e7eb}
        a.import-btn:focus-visible,a.import-back:focus-visible {outline:3px solid #2563eb;outline-offset:3px}
        .import-file {display:block;font-size:12px;font-weight:normal;margin-top:5px;color:#d1d5db}
        @media (max-width:600px) {body{padding:16px}.import-grid{grid-template-columns:minmax(0,1fr)}}
    </style>
</head>
<body>
    <h1>ADMIN TotalXpedient - Importadores</h1>
    <p>Módulo exclusivo para perfil ADMIN. Selecciona el importador que deseas utilizar.</p>
    <a class="import-back" href="admin_dashboard.php">&larr; Volver al panel de administración</a>
    <div class="import-grid">
        <?php foreach ($grupos as $titulo => $importadores): ?>
            <section class="import-card">
                <h2><?= admin_escape($titulo) ?></h2>
                <?php foreach ($importadores as $archivo => $nombre): ?>
                    <a class="import-btn" href="<?= admin_escape('../import/' . rawurlencode($archivo)) ?>">
                        <?= admin_escape($nombre) ?>
                        <span class="import-file"><?= admin_escape($archivo) ?></span>
                    </a>
                <?php endforeach; ?>
            </section>
        <?php endforeach; ?>
    </div>
</body>
</html>
