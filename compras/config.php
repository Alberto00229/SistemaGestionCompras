<?php
if (PHP_SAPI !== 'cli' && strcasecmp((string)realpath($_SERVER['SCRIPT_FILENAME'] ?? ''), (string)realpath(__FILE__)) === 0) {
    http_response_code(403);
    exit('Acceso directo no permitido.');
}
$dbCfg = [
    'host' => 'localhost',
    'port' => 3306,
    'dbname' => 'compras',
    'user' => 'root',
    'pass' => '',
];
$mailCfg = [
    'smtp_host'       => 'smtp.gmail.com',
    'smtp_port'       => 587,
    'smtp_encryption' => 'tls',
    'smtp_user'       => '',
    'smtp_pass'       => '',
    'from_email'      => '',
    'from_name'       => 'Sistema de Gestión de Compras',
    'app_url'         => 'http://localhost:8000',
];
$appDebug = false;
$appTimezone = 'America/Santo_Domingo';
$localCfgFile = __DIR__ . '/config.local.php';
if (is_file($localCfgFile)) {
    $customCfg = require $localCfgFile;
    if (is_array($customCfg)) {
        if (isset($customCfg['mail']) && is_array($customCfg['mail'])) {
            $mailCfg = array_merge($mailCfg, $customCfg['mail']);
        }
        $appDebug = !empty($customCfg['debug']);
        if (!empty($customCfg['timezone'])) {
            $appTimezone = trim((string)$customCfg['timezone']);
        }
        unset($customCfg['mail'], $customCfg['debug'], $customCfg['timezone']);
        $dbCfg = array_merge($dbCfg, $customCfg);
    }
}

error_reporting(E_ALL);
ini_set('log_errors', '1');
ini_set('display_errors', $appDebug ? '1' : '0');
ini_set('display_startup_errors', $appDebug ? '1' : '0');
if (!@date_default_timezone_set($appTimezone !== '' ? $appTimezone : 'America/Santo_Domingo')) {
    date_default_timezone_set('America/Santo_Domingo');
}

function isMailConfigured(array $mailCfg): bool {
    return trim((string)($mailCfg['smtp_host'] ?? '')) !== ''
        && trim((string)($mailCfg['smtp_user'] ?? '')) !== ''
        && trim((string)($mailCfg['smtp_pass'] ?? '')) !== ''
        && filter_var((string)($mailCfg['from_email'] ?? ''), FILTER_VALIDATE_EMAIL) !== false
        && trim((string)($mailCfg['app_url'] ?? '')) !== '';
}

try {
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        $dbCfg['host'],
        (int)$dbCfg['port'],
        $dbCfg['dbname']
    );
    $db = new PDO($dsn, $dbCfg['user'], $dbCfg['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (PDOException $e) {
    $isApi = str_contains($_SERVER['SCRIPT_NAME'] ?? '', 'api');
    if ($isApi) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(500);
        echo json_encode(['ok' => false, 'msg' => 'Error de conexión con la base de datos.']);
    } else {
        http_response_code(500);
        echo '<!doctype html><html lang="es"><meta charset="utf-8"><body style="font-family:sans-serif;padding:2rem;"><h2>Error de conexión</h2><p>No se pudo conectar con la base de datos. Verifique que MySQL esté iniciado y revise la configuración.</p></body></html>';
    }
    exit;
}

function e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

// Campo: [etiqueta, tipo (text|email|tel|number|select|fk|estado), extra, obligatorio (default true)]
$MODULES = [
  'empleados' => ['t' => 'Empleados', 'table' => 'empleados', 'f' => [
      'cedula' => ['Cédula', 'text'], 'nombre' => ['Nombre', 'text'], 'apellido' => ['Apellido', 'text'],
      'email' => ['Correo', 'email', null, false], 'departamento_id' => ['Departamento', 'fk', 'departamentos'],
      'estado' => ['Estado', 'estado']]],
  'departamentos' => ['t' => 'Departamentos', 'table' => 'departamentos', 'f' => [
      'nombre' => ['Nombre', 'text'], 'estado' => ['Estado', 'estado']]],
  'articulos' => ['t' => 'Artículos', 'table' => 'articulos', 'f' => [
      'codigo' => ['Código', 'text'], 'nombre' => ['Nombre', 'text'], 'marca' => ['Marca', 'text', null, false],
      'unidad' => ['Unidad de medida', 'select', ['Unidad', 'Caja', 'Paquete', 'Resma', 'Libra', 'Litro', 'Metro']],
      'existencia' => ['Existencia', 'number'], 'estado' => ['Estado', 'estado']]],
  'proveedores' => ['t' => 'Proveedores', 'table' => 'proveedores', 'f' => [
      'rnc' => ['RNC', 'text'], 'nombre' => ['Nombre', 'text'], 'telefono' => ['Teléfono', 'tel', null, false],
      'email' => ['Correo', 'email', null, false], 'estado' => ['Estado', 'estado']]],
];

// Sidebar: [clave, icono, título, habilitado]
$SIDE = [
  ['empleados', 'bi-people-fill', 'Empleados', 1],
  ['departamentos', 'bi-diagram-3-fill', 'Departamentos', 1],
  ['articulos', 'bi-box-seam-fill', 'Artículos', 1],
  ['proveedores', 'bi-truck', 'Proveedores', 1],
  ['solicitudes', 'bi-cart-plus-fill', 'Solicitudes de artículos', 1],
  ['ordenes', 'bi-file-earmark-text-fill', 'Órdenes de compra', 1],
  ['consultas', 'bi-search', 'Consultas', 1],
  ['reportes', 'bi-bar-chart-fill', 'Reportes', 1],
  ['usuarios', 'bi-shield-lock-fill', 'Usuarios', 1],
];

function getPerPage(): int {
    $raw = $_GET['per_page'] ?? ($_COOKIE['sgc_per_page'] ?? 10);
    $val = (int)$raw;
    return in_array($val, [10, 25, 50], true) ? $val : 10;
}

function getStockMin(): int {
    $raw = $_GET['stock_min'] ?? ($_COOKIE['sgc_stock_min'] ?? 25);
    if ($raw === '' || !is_numeric($raw)) return 25;
    $val = (int)$raw;
    return max(0, min(100000, $val));
}

function getPage(): int {
    return max(1, (int)($_GET['page'] ?? 1));
}

function buildQueryUrl(array $params): string {
    $clean = array_filter($params, fn($v) => $v !== '' && $v !== null);
    return '?' . http_build_query($clean);
}

function renderPagination(int $page, int $totalPages, int $totalRows, int $perPage, array $queryParams): string {
    $totalPages = max(1, $totalPages);
    $page = max(1, min($page, $totalPages));
    $from = $totalRows > 0 ? (($page - 1) * $perPage + 1) : 0;
    $to = min($totalRows, $page * $perPage);

    $html = '<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3 pt-2 border-top no-print">';
    $html .= '<div class="small text-muted">Mostrando ' . $from . '–' . $to . ' de ' . $totalRows . ' registro(s)</div>';
    $html .= '<div class="d-flex flex-wrap align-items-center gap-2">';

    $html .= '<div class="d-flex align-items-center gap-1 small">';
    $html .= '<label class="text-muted mb-0" for="perPageSel">Por página:</label>';
    $html .= '<select id="perPageSel" class="form-select form-select-sm" style="width:auto;" onchange="location.href=this.value">';
    foreach ([10, 25, 50] as $opt) {
        $url = buildQueryUrl(array_merge($queryParams, ['per_page' => $opt, 'page' => 1]));
        $sel = $opt === $perPage ? ' selected' : '';
        $html .= '<option value="' . e($url) . '"' . $sel . '>' . $opt . '</option>';
    }
    $html .= '</select></div>';

    if ($totalPages > 1) {
        $html .= '<nav aria-label="Paginación"><ul class="pagination pagination-sm mb-0">';
        $prevDisabled = $page <= 1 ? ' disabled' : '';
        $prevUrl = $page > 1 ? buildQueryUrl(array_merge($queryParams, ['per_page' => $perPage, 'page' => $page - 1])) : '#';
        $html .= '<li class="page-item' . $prevDisabled . '"><a class="page-link" href="' . e($prevUrl) . '">Anterior</a></li>';

        $start = max(1, $page - 2);
        $end = min($totalPages, $page + 2);
        if ($start > 1) {
            $u1 = buildQueryUrl(array_merge($queryParams, ['per_page' => $perPage, 'page' => 1]));
            $html .= '<li class="page-item"><a class="page-link" href="' . e($u1) . '">1</a></li>';
            if ($start > 2) $html .= '<li class="page-item disabled"><span class="page-link">…</span></li>';
        }
        for ($i = $start; $i <= $end; $i++) {
            $active = $i === $page ? ' active' : '';
            $ui = buildQueryUrl(array_merge($queryParams, ['per_page' => $perPage, 'page' => $i]));
            $html .= '<li class="page-item' . $active . '"><a class="page-link" href="' . e($ui) . '">' . $i . '</a></li>';
        }
        if ($end < $totalPages) {
            if ($end < $totalPages - 1) $html .= '<li class="page-item disabled"><span class="page-link">…</span></li>';
            $uLast = buildQueryUrl(array_merge($queryParams, ['per_page' => $perPage, 'page' => $totalPages]));
            $html .= '<li class="page-item"><a class="page-link" href="' . e($uLast) . '">' . $totalPages . '</a></li>';
        }

        $nextDisabled = $page >= $totalPages ? ' disabled' : '';
        $nextUrl = $page < $totalPages ? buildQueryUrl(array_merge($queryParams, ['per_page' => $perPage, 'page' => $page + 1])) : '#';
        $html .= '<li class="page-item' . $nextDisabled . '"><a class="page-link" href="' . e($nextUrl) . '">Siguiente</a></li>';
        $html .= '</ul></nav>';
    }

    $html .= '</div></div>';
    return $html;
}

function validDateOrEmpty(?string $val): string {
    $v = trim((string)$val);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) return '';
    [$y, $mo, $d] = array_map('intval', explode('-', $v));
    return checkdate($mo, $d, $y) ? $v : '';
}

function queryConsultas(PDO $db, array $filters, ?int $limit = null, int $offset = 0): array {
    $tipo = $filters['tipo'] ?? 'solicitudes';
    if (!in_array($tipo, ['solicitudes', 'ordenes', 'recepciones', 'inventario'], true)) {
        $tipo = 'solicitudes';
    }
    $desde = validDateOrEmpty($filters['desde'] ?? '');
    $hasta = validDateOrEmpty($filters['hasta'] ?? '');
    $depId = max(0, (int)($filters['departamento_id'] ?? 0));
    $empId = max(0, (int)($filters['empleado_id'] ?? 0));
    $provId = max(0, (int)($filters['proveedor_id'] ?? 0));
    $artId = max(0, (int)($filters['articulo_id'] ?? 0));
    $estado = trim((string)($filters['estado'] ?? ''));
    $q = trim((string)($filters['q'] ?? ''));

    $where = [];
    $params = [];

    if ($tipo === 'solicitudes') {
        if ($desde !== '') { $where[] = 's.fecha >= ?'; $params[] = $desde; }
        if ($hasta !== '') { $where[] = 's.fecha <= ?'; $params[] = $hasta; }
        if ($depId > 0) { $where[] = 's.departamento_id = ?'; $params[] = $depId; }
        if ($empId > 0) { $where[] = 's.empleado_id = ?'; $params[] = $empId; }
        if ($artId > 0) {
            $where[] = 'EXISTS (SELECT 1 FROM solicitud_detalles sda WHERE sda.solicitud_id = s.id AND sda.articulo_id = ?)';
            $params[] = $artId;
        }
        if (in_array($estado, ['Pendiente', 'Aprobada', 'Rechazada'], true)) {
            $where[] = 's.estado = ?';
            $params[] = $estado;
        }
        if ($q !== '') {
            $where[] = "(CONCAT_WS(' ', s.numero, s.fecha, e.nombre, e.apellido, e.cedula, d.nombre, COALESCE(s.observaciones,'')) LIKE ? OR EXISTS (SELECT 1 FROM solicitud_detalles sdq JOIN articulos aq ON aq.id = sdq.articulo_id WHERE sdq.solicitud_id = s.id AND CONCAT_WS(' ', aq.codigo, aq.nombre) LIKE ?))";
            $params[] = "%$q%";
            $params[] = "%$q%";
        }
        $fromSql = "FROM solicitudes s JOIN empleados e ON e.id = s.empleado_id JOIN departamentos d ON d.id = s.departamento_id" . ($where ? ' WHERE ' . implode(' AND ', $where) : '');
        $cntSt = $db->prepare("SELECT COUNT(*) $fromSql");
        $cntSt->execute($params);
        $total = (int)$cntSt->fetchColumn();

        $sql = "SELECT s.id, s.numero, s.fecha, CONCAT(e.nombre, ' ', e.apellido) AS empleado_txt, d.nombre AS departamento_txt,
                       (SELECT COUNT(*) FROM solicitud_detalles sd WHERE sd.solicitud_id = s.id) AS total_items,
                       (SELECT COALESCE(SUM(sd.cantidad), 0) FROM solicitud_detalles sd WHERE sd.solicitud_id = s.id) AS total_unidades,
                       s.estado, COALESCE(s.observaciones, '') AS observaciones
                $fromSql ORDER BY s.id DESC";
    } elseif ($tipo === 'ordenes') {
        if ($desde !== '') { $where[] = 'oc.fecha >= ?'; $params[] = $desde; }
        if ($hasta !== '') { $where[] = 'oc.fecha <= ?'; $params[] = $hasta; }
        if ($provId > 0) { $where[] = 'oc.proveedor_id = ?'; $params[] = $provId; }
        if ($depId > 0) { $where[] = 's.departamento_id = ?'; $params[] = $depId; }
        if ($empId > 0) { $where[] = 's.empleado_id = ?'; $params[] = $empId; }
        if ($artId > 0) {
            $where[] = 'EXISTS (SELECT 1 FROM orden_detalles oda WHERE oda.orden_id = oc.id AND oda.articulo_id = ?)';
            $params[] = $artId;
        }
        if (in_array($estado, ['Borrador', 'Pendiente', 'Parcialmente recibida', 'Recibida', 'Cancelada'], true)) {
            $where[] = 'oc.estado = ?';
            $params[] = $estado;
        }
        if ($q !== '') {
            $where[] = "(CONCAT_WS(' ', oc.numero, oc.fecha, p.nombre, p.rnc, COALESCE(s.numero,''), COALESCE(oc.observaciones,'')) LIKE ? OR EXISTS (SELECT 1 FROM orden_detalles odq JOIN articulos aq ON aq.id = odq.articulo_id WHERE odq.orden_id = oc.id AND CONCAT_WS(' ', aq.codigo, aq.nombre) LIKE ?))";
            $params[] = "%$q%";
            $params[] = "%$q%";
        }
        $fromSql = "FROM ordenes_compra oc JOIN proveedores p ON p.id = oc.proveedor_id LEFT JOIN solicitudes s ON s.id = oc.solicitud_id" . ($where ? ' WHERE ' . implode(' AND ', $where) : '');
        $cntSt = $db->prepare("SELECT COUNT(*) $fromSql");
        $cntSt->execute($params);
        $total = (int)$cntSt->fetchColumn();

        $sql = "SELECT oc.id, oc.numero, oc.fecha, p.nombre AS proveedor_txt, COALESCE(s.numero, 'Directa') AS origen_txt,
                       (SELECT COALESCE(SUM(od.cantidad_recibida), 0) FROM orden_detalles od WHERE od.orden_id = oc.id) AS unidades_recibidas,
                       (SELECT COALESCE(SUM(od.cantidad), 0) FROM orden_detalles od WHERE od.orden_id = oc.id) AS total_unidades,
                       oc.total, oc.estado, COALESCE(oc.observaciones, '') AS observaciones
                $fromSql ORDER BY oc.id DESC";
    } elseif ($tipo === 'recepciones') {
        if ($desde !== '') { $where[] = 'DATE(r.fecha) >= ?'; $params[] = $desde; }
        if ($hasta !== '') { $where[] = 'DATE(r.fecha) <= ?'; $params[] = $hasta; }
        if ($provId > 0) { $where[] = 'oc.proveedor_id = ?'; $params[] = $provId; }
        if ($artId > 0) { $where[] = 'rd.articulo_id = ?'; $params[] = $artId; }
        if ($depId > 0) { $where[] = 's.departamento_id = ?'; $params[] = $depId; }
        if ($empId > 0) { $where[] = 's.empleado_id = ?'; $params[] = $empId; }
        if (in_array($estado, ['Parcialmente recibida', 'Recibida'], true)) {
            $where[] = 'oc.estado = ?';
            $params[] = $estado;
        }
        if ($q !== '') {
            $where[] = "CONCAT_WS(' ', oc.numero, p.nombre, p.rnc, a.codigo, a.nombre, COALESCE(r.observaciones,'')) LIKE ?";
            $params[] = "%$q%";
        }
        $fromSql = "FROM recepcion_detalles rd
                    JOIN recepciones r ON r.id = rd.recepcion_id
                    JOIN ordenes_compra oc ON oc.id = r.orden_id
                    JOIN proveedores p ON p.id = oc.proveedor_id
                    JOIN articulos a ON a.id = rd.articulo_id
                    LEFT JOIN solicitudes s ON s.id = oc.solicitud_id" . ($where ? ' WHERE ' . implode(' AND ', $where) : '');
        $cntSt = $db->prepare("SELECT COUNT(*) $fromSql");
        $cntSt->execute($params);
        $total = (int)$cntSt->fetchColumn();

        $sql = "SELECT r.id AS recepcion_id, r.fecha, oc.id AS orden_id, oc.numero AS orden_numero, oc.estado AS orden_estado,
                       p.nombre AS proveedor_txt, a.codigo AS articulo_codigo, a.nombre AS articulo_nombre, a.unidad,
                       rd.cantidad_recibida, COALESCE(r.observaciones, '') AS observaciones
                $fromSql ORDER BY r.id DESC, rd.id ASC";
    } else {
        if ($artId > 0) { $where[] = 'a.id = ?'; $params[] = $artId; }
        if ($estado === '1' || $estado === 'Activo') { $where[] = 'a.estado = 1'; }
        elseif ($estado === '0' || $estado === 'Inactivo') { $where[] = 'a.estado = 0'; }
        if ($q !== '') {
            $where[] = "CONCAT_WS(' ', a.codigo, a.nombre, COALESCE(a.marca,''), a.unidad) LIKE ?";
            $params[] = "%$q%";
        }
        $fromSql = "FROM articulos a" . ($where ? ' WHERE ' . implode(' AND ', $where) : '');
        $cntSt = $db->prepare("SELECT COUNT(*) $fromSql");
        $cntSt->execute($params);
        $total = (int)$cntSt->fetchColumn();

        $solDate = [];
        $solP = [];
        if ($desde !== '') { $solDate[] = 's.fecha >= ?'; $solP[] = $desde; }
        if ($hasta !== '') { $solDate[] = 's.fecha <= ?'; $solP[] = $hasta; }
        $solCond = $solDate ? ' AND ' . implode(' AND ', $solDate) : '';

        $ocDate = [];
        $ocP = [];
        if ($desde !== '') { $ocDate[] = 'oc.fecha >= ?'; $ocP[] = $desde; }
        if ($hasta !== '') { $ocDate[] = 'oc.fecha <= ?'; $ocP[] = $hasta; }
        $ocCond = $ocDate ? ' AND ' . implode(' AND ', $ocDate) : '';

        $sql = "SELECT a.id, a.codigo, a.nombre, COALESCE(a.marca, '') AS marca, a.unidad, a.existencia, a.estado,
                       COALESCE((SELECT SUM(sd.cantidad) FROM solicitud_detalles sd JOIN solicitudes s ON s.id = sd.solicitud_id WHERE sd.articulo_id = a.id AND s.estado = 'Aprobada'$solCond), 0) AS total_solicitado,
                       COALESCE((SELECT SUM(od.cantidad) FROM orden_detalles od JOIN ordenes_compra oc ON oc.id = od.orden_id WHERE od.articulo_id = a.id AND oc.estado <> 'Cancelada'$ocCond), 0) AS total_ordenado,
                       COALESCE((SELECT SUM(od.cantidad_recibida) FROM orden_detalles od JOIN ordenes_compra oc ON oc.id = od.orden_id WHERE od.articulo_id = a.id AND oc.estado <> 'Cancelada'$ocCond), 0) AS total_recibido
                $fromSql ORDER BY a.nombre ASC";
        $params = array_merge($solP, $ocP, $ocP, $params);
    }

    if ($limit !== null) {
        $sql .= ' LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset);
    }
    $st = $db->prepare($sql);
    $st->execute($params);
    return ['rows' => $st->fetchAll(), 'total' => $total];
}

function queryReportes(PDO $db, string $desde, string $hasta, int $stockMin): array {
    $ocCond = [];
    $ocParams = [];
    if ($desde !== '') { $ocCond[] = 'oc.fecha >= ?'; $ocParams[] = $desde; }
    if ($hasta !== '') { $ocCond[] = 'oc.fecha <= ?'; $ocParams[] = $hasta; }
    $ocWhereSql = $ocCond ? ' AND ' . implode(' AND ', $ocCond) : '';
    $ocOnlyWhere = $ocCond ? ' WHERE ' . implode(' AND ', $ocCond) : '';

    $solCond = [];
    $solParams = [];
    if ($desde !== '') { $solCond[] = 's.fecha >= ?'; $solParams[] = $desde; }
    if ($hasta !== '') { $solCond[] = 's.fecha <= ?'; $solParams[] = $hasta; }
    $solWhereSql = $solCond ? ' AND ' . implode(' AND ', $solCond) : '';
    $solOnlyWhere = $solCond ? ' WHERE ' . implode(' AND ', $solCond) : '';

    $stInv = $db->prepare("SELECT COUNT(*) AS ordenes_activas, COALESCE(SUM(oc.total), 0) AS monto_total FROM ordenes_compra oc WHERE oc.estado <> 'Cancelada'$ocWhereSql");
    $stInv->execute($ocParams);
    $kpiInv = $stInv->fetch() ?: ['ordenes_activas' => 0, 'monto_total' => 0];

    $stSol = $db->prepare("SELECT COUNT(*) AS total, COALESCE(SUM(s.estado='Pendiente'), 0) AS pendientes, COALESCE(SUM(s.estado='Aprobada'), 0) AS aprobadas, COALESCE(SUM(s.estado='Rechazada'), 0) AS rechazadas FROM solicitudes s$solOnlyWhere");
    $stSol->execute($solParams);
    $kpiSol = $stSol->fetch() ?: ['total' => 0, 'pendientes' => 0, 'aprobadas' => 0, 'rechazadas' => 0];

    $stPend = $db->prepare("SELECT COUNT(DISTINCT oc.id) AS ordenes_pendientes, COALESCE(SUM(od.cantidad - od.cantidad_recibida), 0) AS unidades_pendientes FROM ordenes_compra oc JOIN orden_detalles od ON od.orden_id = oc.id WHERE oc.estado IN ('Pendiente', 'Parcialmente recibida')$ocWhereSql");
    $stPend->execute($ocParams);
    $kpiPend = $stPend->fetch() ?: ['ordenes_pendientes' => 0, 'unidades_pendientes' => 0];

    $stLowCnt = $db->prepare('SELECT COUNT(*) FROM articulos WHERE estado = 1 AND existencia <= ?');
    $stLowCnt->execute([$stockMin]);
    $lowCount = (int)$stLowCnt->fetchColumn();

    $stProv = $db->prepare("
        SELECT p.id, p.rnc, p.nombre,
               COUNT(oc.id) AS ordenes,
               COALESCE(SUM(od_sum.uds_ord), 0) AS unidades_ordenadas,
               COALESCE(SUM(od_sum.uds_rec), 0) AS unidades_recibidas,
               COALESCE(SUM(oc.total), 0) AS monto_total
        FROM proveedores p
        LEFT JOIN ordenes_compra oc ON oc.proveedor_id = p.id AND oc.estado <> 'Cancelada'$ocWhereSql
        LEFT JOIN (SELECT orden_id, SUM(cantidad) AS uds_ord, SUM(cantidad_recibida) AS uds_rec FROM orden_detalles GROUP BY orden_id) od_sum ON od_sum.orden_id = oc.id
        GROUP BY p.id, p.rnc, p.nombre, p.estado
        HAVING ordenes > 0 OR p.estado = 1
        ORDER BY monto_total DESC, p.nombre ASC
    ");
    $stProv->execute($ocParams);

    $stDep = $db->prepare("
        SELECT d.id, d.nombre,
               COUNT(s.id) AS total_solicitudes,
               COALESCE(SUM(s.estado = 'Pendiente'), 0) AS pendientes,
               COALESCE(SUM(s.estado = 'Aprobada'), 0) AS aprobadas,
               COALESCE(SUM(s.estado = 'Rechazada'), 0) AS rechazadas,
               COALESCE(SUM(sd_sum.uds_sol), 0) AS unidades_solicitadas
        FROM departamentos d
        LEFT JOIN solicitudes s ON s.departamento_id = d.id$solWhereSql
        LEFT JOIN (SELECT solicitud_id, SUM(cantidad) AS uds_sol FROM solicitud_detalles GROUP BY solicitud_id) sd_sum ON sd_sum.solicitud_id = s.id
        GROUP BY d.id, d.nombre, d.estado
        HAVING total_solicitudes > 0 OR d.estado = 1
        ORDER BY total_solicitudes DESC, d.nombre ASC
    ");
    $stDep->execute($solParams);

    $stEst = $db->prepare("
        SELECT oc.estado, COUNT(*) AS cantidad, COALESCE(SUM(oc.total), 0) AS monto_total
        FROM ordenes_compra oc$ocOnlyWhere
        GROUP BY oc.estado
        ORDER BY FIELD(oc.estado, 'Borrador', 'Pendiente', 'Parcialmente recibida', 'Recibida', 'Cancelada')
    ");
    $stEst->execute($ocParams);

    $stLow = $db->prepare('SELECT id, codigo, nombre, COALESCE(marca, \'\') AS marca, unidad, existencia, estado FROM articulos WHERE estado = 1 AND existencia <= ? ORDER BY existencia ASC, nombre ASC');
    $stLow->execute([$stockMin]);

    return [
        'kpis' => [
            'ordenes_activas' => (int)$kpiInv['ordenes_activas'],
            'monto_total' => (float)$kpiInv['monto_total'],
            'sol_total' => (int)$kpiSol['total'],
            'sol_pendientes' => (int)$kpiSol['pendientes'],
            'sol_aprobadas' => (int)$kpiSol['aprobadas'],
            'sol_rechazadas' => (int)$kpiSol['rechazadas'],
            'ordenes_pendientes' => (int)$kpiPend['ordenes_pendientes'],
            'unidades_pendientes' => (int)$kpiPend['unidades_pendientes'],
            'stock_bajo_count' => $lowCount,
        ],
        'proveedores' => $stProv->fetchAll(),
        'departamentos' => $stDep->fetchAll(),
        'estados' => $stEst->fetchAll(),
        'stock_bajo' => $stLow->fetchAll(),
    ];
}

require_once __DIR__ . '/auth.php';
