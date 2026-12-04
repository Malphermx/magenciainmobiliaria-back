<?php
/**
 * Endpoint ADMIN: listado de leads de "Vende tu propiedad".
 * Ruta: /back/vender_propiedad_admin.php
 *
 * Requiere JWT válido (Bearer). Solo rol admin.
 *
 * Métodos:
 *   GET    ?page=1&limit=25&estado=&tipo_propiedad=&buscar=&fecha_desde=&fecha_hasta=&orden=DESC
 *   GET    ?id=123
 *   PUT    ?id=123   { "estado": "contactado" }
 *   DELETE ?id=123
 */

error_reporting(E_ALL);
ini_set('display_errors', 'Off');
ini_set('log_errors', 'On');

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Authorization, Content-Type, Access-Control-Allow-Headers, X-Requested-With");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
header("Access-Control-Allow-Credentials: true");
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

// -----------------------------------------------------------------
// Autenticación (auth_helpers.php + decode.php existentes)
// -----------------------------------------------------------------
require_once __DIR__ . '/auth_helpers.php';

// -----------------------------------------------------------------
// Fallback local: extractUserType() no existe en auth_helpers.php
// ni en decode.php. Se define aquí con guard para no chocar.
// El JWT guarda idTipoUsuario en la raíz del payload.
// -----------------------------------------------------------------
if (!function_exists('extractUserType')) {
    function extractUserType($jwt) {
        try {
            $decoded = \Firebase\JWT\JWT::decode(
                $jwt,
                new \Firebase\JWT\Key(SECRET_KEY, 'HS256')
            );
            return $decoded->idTipoUsuario ?? null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}

$headers = apache_request_headers();
$jwt = isset($headers['Authorization'])
    ? str_replace('Bearer ', '', $headers['Authorization'])
    : "";

if (!$jwt || !validateToken($jwt)) {
    http_response_code(401);
    echo json_encode(["message" => "Unauthorized"]);
    exit();
}

$user_id      = extractToken($jwt);
$tipo_usuario = extractUserType($jwt);

// -----------------------------------------------------------------
// Conexión
// -----------------------------------------------------------------
require_once __DIR__ . '/conectar.php';

try {
    $conn = conectarDB();
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(["error" => "Error de conexión a la base de datos"]);
    exit();
}

if ($conn->connect_error) {
    http_response_code(500);
    echo json_encode(["error" => "Error de conexión: " . $conn->connect_error]);
    exit();
}

$conn->set_charset("utf8mb4");

// -----------------------------------------------------------------
// Permisos (solo admin)
// -----------------------------------------------------------------
verificarAccesoAdmin($tipo_usuario);

// -----------------------------------------------------------------
// Router
// -----------------------------------------------------------------
$method = $_SERVER['REQUEST_METHOD'];

try {
    switch ($method) {
        case 'GET':
            if (isset($_GET['id']) && $_GET['id'] !== '') {
                obtenerLeadPorId($conn, (int)$_GET['id']);
            } else {
                listarLeads($conn);
            }
            break;

        case 'PUT':
        case 'PATCH':
            actualizarEstadoLead($conn);
            break;

        case 'DELETE':
            eliminarLead($conn);
            break;

        default:
            http_response_code(405);
            echo json_encode(["error" => "Método no soportado"]);
            break;
    }
} catch (Throwable $e) {
    error_log("ERROR vender_propiedad_admin: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(["error" => "Error interno del servidor"]);
}

$conn->close();

/* =========================================================
   HELPERS
   ========================================================= */

function verificarAccesoAdmin($tipoUsuarioActual) {
    $rol = 'admin';
    switch ((string)$tipoUsuarioActual) {
        case "2":
            $rol = 'Usuario';
            break;
        default:
            $rol = 'admin';
    }

    if ($rol !== 'admin') {
        http_response_code(403);
        echo json_encode(["error" => "Acceso denegado"]);
        exit();
    }
}

function obtenerDatosEntrada(): array {
    if (!empty($_POST)) return $_POST;

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (in_array($method, ['PUT', 'PATCH', 'DELETE'], true)) {
        $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
        if (stripos($contentType, 'application/json') !== false) {
            $raw = file_get_contents('php://input');
            $data = json_decode($raw, true);
            return is_array($data) ? $data : [];
        }
        $raw = file_get_contents('php://input');
        if ($raw) {
            parse_str($raw, $data);
            return is_array($data) ? $data : [];
        }
    }
    return [];
}

/* =========================================================
   GET - LISTAR LEADS
   ========================================================= */
function listarLeads(mysqli $conn): void {
    $page   = max(1, (int)($_GET['page']  ?? 1));
    $limit  = (int)($_GET['limit'] ?? 25);
    $limit  = max(1, min(100, $limit));
    $offset = ($page - 1) * $limit;

    $estado  = isset($_GET['estado']) ? trim($_GET['estado']) : '';
    $buscar  = isset($_GET['buscar']) ? trim($_GET['buscar']) : '';
    $tipo    = isset($_GET['tipo_propiedad']) ? trim($_GET['tipo_propiedad']) : '';
    $fechaDe = isset($_GET['fecha_desde']) ? trim($_GET['fecha_desde']) : '';
    $fechaA  = isset($_GET['fecha_hasta']) ? trim($_GET['fecha_hasta']) : '';
    $orden   = strtoupper($_GET['orden'] ?? 'DESC') === 'ASC' ? 'ASC' : 'DESC';

    $where  = [];
    $tipos  = '';
    $params = [];

    if ($estado !== '' && in_array($estado, ['nuevo','contactado','descartado','cerrado'], true)) {
        $where[]  = "estado = ?";
        $tipos   .= 's';
        $params[] = $estado;
    }

    if ($tipo !== '' && in_array($tipo, ['casa','departamento','terreno','local_comercial','otro'], true)) {
        $where[]  = "tipo_propiedad = ?";
        $tipos   .= 's';
        $params[] = $tipo;
    }

    if ($buscar !== '') {
        $where[]  = "(nombre LIKE ? OR telefono LIKE ? OR ubicacion LIKE ?)";
        $like     = '%' . $buscar . '%';
        $tipos   .= 'sss';
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
    }

    if ($fechaDe !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaDe)) {
        $where[]  = "created_at >= ?";
        $tipos   .= 's';
        $params[] = $fechaDe . ' 00:00:00';
    }

    if ($fechaA !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaA)) {
        $where[]  = "created_at <= ?";
        $tipos   .= 's';
        $params[] = $fechaA . ' 23:59:59';
    }

    $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

    // Total
    $sqlCount = "SELECT COUNT(*) AS total FROM ventas_propiedad_lead $whereSql";
    $stmtCount = $conn->prepare($sqlCount);
    if (!$stmtCount) throw new Exception("Error preparando COUNT: " . $conn->error);
    if ($tipos !== '') $stmtCount->bind_param($tipos, ...$params);
    $stmtCount->execute();
    $total = (int)($stmtCount->get_result()->fetch_assoc()['total'] ?? 0);
    $stmtCount->close();

    // Listado
    $sql = "
        SELECT l.*,
            (SELECT COUNT(*) FROM ventas_propiedad_intentos_ip i
             WHERE i.ip_address = l.ip_address AND i.resultado = 'aceptado') AS total_envios_ip
        FROM ventas_propiedad_lead l
        $whereSql
        ORDER BY l.created_at $orden, l.id $orden
        LIMIT ? OFFSET ?
    ";
    $stmt = $conn->prepare($sql);
    if (!$stmt) throw new Exception("Error preparando SELECT: " . $conn->error);

    $tiposListado  = $tipos . 'ii';
    $paramsListado = array_merge($params, [$limit, $offset]);
    $stmt->bind_param($tiposListado, ...$paramsListado);
    $stmt->execute();
    $res = $stmt->get_result();

    $leads = [];
    while ($row = $res->fetch_assoc()) $leads[] = normalizarLead($row);
    $stmt->close();

    echo json_encode([
        "ok"   => true,
        "data" => $leads,
        "meta" => [
            "page"        => $page,
            "limit"       => $limit,
            "total"       => $total,
            "total_pages" => (int)ceil($total / max(1, $limit)),
        ],
        "filtros" => [
            "estado"         => $estado,
            "tipo_propiedad" => $tipo,
            "buscar"         => $buscar,
            "fecha_desde"    => $fechaDe,
            "fecha_hasta"    => $fechaA,
            "orden"          => $orden,
        ],
    ]);
}

/* =========================================================
   GET - DETALLE DE UN LEAD
   ========================================================= */
function obtenerLeadPorId(mysqli $conn, int $id): void {
    if ($id <= 0) {
        http_response_code(400);
        echo json_encode(["error" => "El parámetro 'id' es inválido"]);
        return;
    }

    $sql = "
        SELECT l.*,
            (SELECT COUNT(*) FROM ventas_propiedad_intentos_ip i
             WHERE i.ip_address = l.ip_address AND i.resultado = 'aceptado') AS total_envios_ip
        FROM ventas_propiedad_lead l
        WHERE l.id = ?
        LIMIT 1
    ";
    $stmt = $conn->prepare($sql);
    if (!$stmt) throw new Exception("Error preparando SELECT: " . $conn->error);
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $res = $stmt->get_result();

    if ($res->num_rows === 0) {
        $stmt->close();
        http_response_code(404);
        echo json_encode(["ok" => false, "error" => "Lead no encontrado"]);
        return;
    }

    $lead = normalizarLead($res->fetch_assoc());
    $stmt->close();

    $lead['intentos_ip'] = [];
    $stmtI = $conn->prepare("
        SELECT id, ip_address, resultado, motivo, user_agent, created_at
        FROM ventas_propiedad_intentos_ip
        WHERE ip_address = ?
        ORDER BY created_at DESC
        LIMIT 20
    ");
    if ($stmtI) {
        $stmtI->bind_param("s", $lead['ip_address']);
        $stmtI->execute();
        $resI = $stmtI->get_result();
        while ($r = $resI->fetch_assoc()) $lead['intentos_ip'][] = $r;
        $stmtI->close();
    }

    echo json_encode(["ok" => true, "data" => $lead]);
}

/* =========================================================
   PUT - ACTUALIZAR ESTADO DEL LEAD
   ========================================================= */
function actualizarEstadoLead(mysqli $conn): void {
    $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
    if ($id <= 0) {
        http_response_code(400);
        echo json_encode(["error" => "El parámetro 'id' es obligatorio"]);
        return;
    }

    $datos = obtenerDatosEntrada();
    $nuevoEstado = trim($datos['estado'] ?? '');

    $estadosValidos = ['nuevo','contactado','descartado','cerrado'];
    if (!in_array($nuevoEstado, $estadosValidos, true)) {
        http_response_code(422);
        echo json_encode([
            "ok" => false,
            "error" => "Estado inválido. Use: " . implode(', ', $estadosValidos),
        ]);
        return;
    }

    $chk = $conn->prepare("SELECT id FROM ventas_propiedad_lead WHERE id = ?");
    $chk->bind_param("i", $id);
    $chk->execute();
    if ($chk->get_result()->num_rows === 0) {
        $chk->close();
        http_response_code(404);
        echo json_encode(["ok" => false, "error" => "Lead no encontrado"]);
        return;
    }
    $chk->close();

    $upd = $conn->prepare("UPDATE ventas_propiedad_lead SET estado = ? WHERE id = ?");
    if (!$upd) throw new Exception("Error preparando UPDATE: " . $conn->error);
    $upd->bind_param("si", $nuevoEstado, $id);
    if (!$upd->execute()) throw new Exception("Error al actualizar: " . $upd->error);
    $upd->close();

    echo json_encode([
        "ok"      => true,
        "message" => "Estado actualizado correctamente",
        "id"      => $id,
        "estado"  => $nuevoEstado,
    ]);
}

/* =========================================================
   DELETE - ELIMINAR LEAD
   ========================================================= */
function eliminarLead(mysqli $conn): void {
    $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
    if ($id <= 0) {
        http_response_code(400);
        echo json_encode(["error" => "El parámetro 'id' es obligatorio"]);
        return;
    }

    $chk = $conn->prepare("SELECT id FROM ventas_propiedad_lead WHERE id = ?");
    $chk->bind_param("i", $id);
    $chk->execute();
    if ($chk->get_result()->num_rows === 0) {
        $chk->close();
        http_response_code(404);
        echo json_encode(["ok" => false, "error" => "Lead no encontrado"]);
        return;
    }
    $chk->close();

    $conn->begin_transaction();
    try {
        $upd = $conn->prepare("UPDATE ventas_propiedad_intentos_ip SET lead_id = NULL WHERE lead_id = ?");
        if ($upd) {
            $upd->bind_param("i", $id);
            $upd->execute();
            $upd->close();
        }

        $del = $conn->prepare("DELETE FROM ventas_propiedad_lead WHERE id = ?");
        $del->bind_param("i", $id);
        if (!$del->execute()) throw new Exception("Error al eliminar: " . $del->error);
        $del->close();

        $conn->commit();
        echo json_encode(["ok" => true, "eliminado" => true, "id" => $id]);
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

/* =========================================================
   NORMALIZACIÓN DE UN LEAD
   ========================================================= */
function normalizarLead(array $row): array {
    $row['precio_aproximado'] = isset($row['precio_aproximado']) && $row['precio_aproximado'] !== null
        ? (float)$row['precio_aproximado']
        : null;

    $row['id']              = (int)$row['id'];
    $row['acepta_aviso']    = (int)$row['acepta_aviso'];
    $row['total_envios_ip'] = isset($row['total_envios_ip']) ? (int)$row['total_envios_ip'] : 0;

    $etiquetas = [
        'casa'            => 'Casa',
        'departamento'    => 'Departamento',
        'terreno'         => 'Terreno',
        'local_comercial' => 'Local Comercial',
        'otro'            => 'Otro',
    ];
    $row['tipo_propiedad_label'] = $etiquetas[$row['tipo_propiedad']] ?? $row['tipo_propiedad'];

    $estados = [
        'nuevo'      => 'Nuevo',
        'contactado' => 'Contactado',
        'descartado' => 'Descartado',
        'cerrado'    => 'Cerrado',
    ];
    $row['estado_label'] = $estados[$row['estado']] ?? $row['estado'];

    $soloDigitos = preg_replace('/\D+/', '', (string)$row['telefono']);
    $row['whatsapp_link'] = $soloDigitos !== '' ? 'https://wa.me/' . $soloDigitos : null;

    return $row;
}