<?php


error_reporting(E_ALL);
ini_set('display_errors', 'On');
ini_set('log_errors', 'On');
error_log('=== NUEVO INTENTO VENDER PROPIEDAD ===');

// -----------------------------------------------------------------
// CORS
// -----------------------------------------------------------------
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Authorization, Content-Type, Access-Control-Allow-Headers, X-Requested-With");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Credentials: true");
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

// -----------------------------------------------------------------
// Solo POST
// -----------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(["error" => "Método no soportado. Use POST."]);
    exit();
}

// -----------------------------------------------------------------
// Conexión BD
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
// Constantes de negocio
// -----------------------------------------------------------------
const MAX_INTENTOS_ACEPTADOS = 2;          // 2 envíos por IP
const VENTANA_DIAS           = 1;         // ventana de 1 días
const MAX_NOMBRE             = 150;
const MAX_TELEFONO           = 30;
const MAX_UBICACION          = 255;
const MAX_OTRO                = 150;
const MAX_INFO               = 5000;

const TIPOS_VALIDOS = ['casa', 'departamento', 'terreno', 'local_comercial', 'otro'];

// -----------------------------------------------------------------
// Helpers
// -----------------------------------------------------------------

/**
 * Obtiene la IP real del cliente considerando proxies.
 */
function obtenerIpCliente(): string {
    $posibles = [
        'HTTP_CF_CONNECTING_IP', // Cloudflare
        'HTTP_X_FORWARDED_FOR',
        'HTTP_X_REAL_IP',
        'REMOTE_ADDR',
    ];
    foreach ($posibles as $k) {
        if (!empty($_SERVER[$k])) {
            $valor = $_SERVER[$k];
            // X-Forwarded-For puede traer lista: tomar la primera IP
            if (strpos($valor, ',') !== false) {
                $valor = trim(explode(',', $valor)[0]);
            }
            if (filter_var($valor, FILTER_VALIDATE_IP)) {
                return $valor;
            }
        }
    }
    return '0.0.0.0';
}

/**
 * Lee el body de la petición: JSON o form-data / urlencoded.
 */
function leerBody(): array {
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';

    if (stripos($contentType, 'application/json') !== false) {
        $raw = file_get_contents('php://input');
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }

    // multipart/form-data o application/x-www-form-urlencoded
    if (!empty($_POST)) return $_POST;

    // Fallback: parsear como urlencoded
    $raw = file_get_contents('php://input');
    if ($raw) {
        parse_str($raw, $data);
        return is_array($data) ? $data : [];
    }

    return [];
}

/**
 * Normaliza un booleano proveniente de JSON/HTML.
 */
function aBool($v): bool {
    if (is_bool($v)) return $v;
    if (is_int($v))  return $v === 1;
    if (is_string($v)) {
        $v = strtolower(trim($v));
        return in_array($v, ['1', 'true', 'si', 'sí', 'on', 'yes'], true);
    }
    return false;
}

/**
 * Cuenta los envíos ACEPTADOS de una IP dentro de la ventana.
 */
function contarIntentosAceptados(mysqli $conn, string $ip, int $dias): int {
    $sql = "SELECT COUNT(*) AS total
            FROM ventas_propiedad_intentos_ip
            WHERE ip_address = ?
              AND resultado = 'aceptado'
              AND created_at >= (NOW() - INTERVAL ? DAY)";
    $stmt = $conn->prepare($sql);
    if (!$stmt) throw new Exception("Error preparando conteo: " . $conn->error);
    $stmt->bind_param("si", $ip, $dias);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return (int)($res['total'] ?? 0);
}

/**
 * Registra un intento en la tabla de auditoría.
 */
function registrarIntento(
    mysqli $conn,
    string $ip,
    ?int $leadId,
    string $resultado,
    ?string $motivo,
    ?string $userAgent
): void {
    $sql = "INSERT INTO ventas_propiedad_intentos_ip
                (ip_address, lead_id, resultado, motivo, user_agent)
            VALUES (?,?,?,?,?)";
    $stmt = $conn->prepare($sql);
    if (!$stmt) return; // No romper el flujo si falla el log
    $stmt->bind_param("sisss", $ip, $leadId, $resultado, $motivo, $userAgent);
    $stmt->execute();
    $stmt->close();
}

/**
 * Valida los datos del formulario. Devuelve arreglo de errores.
 */
function validarDatos(array $d): array {
    $errores = [];

    $nombre = trim($d['nombre'] ?? '');
    if ($nombre === '') {
        $errores[] = "El nombre es obligatorio.";
    } elseif (mb_strlen($nombre) > MAX_NOMBRE) {
        $errores[] = "El nombre excede " . MAX_NOMBRE . " caracteres.";
    }

    $telefono = trim($d['telefono'] ?? '');
    if ($telefono === '') {
        $errores[] = "El teléfono/whatsapp es obligatorio.";
    } elseif (mb_strlen($telefono) > MAX_TELEFONO) {
        $errores[] = "El teléfono excede " . MAX_TELEFONO . " caracteres.";
    } elseif (!preg_match('/^[0-9+\-\s().ext]{7,30}$/i', $telefono)) {
        $errores[] = "El teléfono no tiene un formato válido.";
    }

    $tipo = strtolower(trim($d['tipo_propiedad'] ?? ''));
    if ($tipo === '') {
        $errores[] = "El tipo de propiedad es obligatorio.";
    } elseif (!in_array($tipo, TIPOS_VALIDOS, true)) {
        $errores[] = "El tipo de propiedad no es válido.";
    }

    if ($tipo === 'otro') {
        $otro = trim($d['tipo_propiedad_otro'] ?? '');
        if ($otro === '') {
            $errores[] = "Debes describir el tipo de propiedad cuando eliges 'Otro'.";
        } elseif (mb_strlen($otro) > MAX_OTRO) {
            $errores[] = "La descripción del tipo excede " . MAX_OTRO . " caracteres.";
        }
    }

    $ubicacion = trim($d['ubicacion'] ?? '');
    if ($ubicacion === '') {
        $errores[] = "La ubicación de la propiedad es obligatoria.";
    } elseif (mb_strlen($ubicacion) > MAX_UBICACION) {
        $errores[] = "La ubicación excede " . MAX_UBICACION . " caracteres.";
    }

    // Precio: opcional, pero si viene debe ser numérico >= 0
    if (isset($d['precio_aproximado']) && $d['precio_aproximado'] !== '') {
        $precio = str_replace([',', '$', ' '], '', (string)$d['precio_aproximado']);
        if (!is_numeric($precio)) {
            $errores[] = "El precio aproximado debe ser numérico.";
        } elseif ((float)$precio < 0) {
            $errores[] = "El precio aproximado no puede ser negativo.";
        }
    }

    if (!empty($d['info_adicional']) && mb_strlen((string)$d['info_adicional']) > MAX_INFO) {
        $errores[] = "La información adicional excede " . MAX_INFO . " caracteres.";
    }

    // Aviso de privacidad obligatorio
    if (!aBool($d['acepta_aviso'] ?? false)) {
        $errores[] = "Debes aceptar el aviso de privacidad.";
    }

    return $errores;
}

// -----------------------------------------------------------------
// Flujo principal
// -----------------------------------------------------------------

$ip        = obtenerIpCliente();
$userAgent = isset($_SERVER['HTTP_USER_AGENT'])
    ? mb_substr($_SERVER['HTTP_USER_AGENT'], 0, 255)
    : null;

$datos = leerBody();

// 1) Validación básica
$errores = validarDatos($datos);

if (!empty($errores)) {
    registrarIntento(
        $conn, $ip, null, 'rechazado_validacion',
        implode(' | ', $errores), $userAgent
    );
    http_response_code(422);
    echo json_encode([
        "ok"      => false,
        "error"   => "Datos inválidos",
        "detalle" => $errores,
    ]);
    $conn->close();
    exit();
}

// 2) Normalizar valores
$nombre          = trim($datos['nombre']);
$telefono        = trim($datos['telefono']);
$tipoPropiedad   = strtolower(trim($datos['tipo_propiedad']));
$tipoOtro        = $tipoPropiedad === 'otro'
                    ? trim($datos['tipo_propiedad_otro'])
                    : null;
$ubicacion       = trim($datos['ubicacion']);

$precioAprox = null;
if (isset($datos['precio_aproximado']) && $datos['precio_aproximado'] !== '') {
    $precioAprox = (float)str_replace([',', '$', ' '], '', (string)$datos['precio_aproximado']);
}

$infoAdicional = !empty($datos['info_adicional'])
    ? trim((string)$datos['info_adicional'])
    : null;

$aceptaAviso   = 1; // ya validado
$aceptaAvisoAt = date('Y-m-d H:i:s');

// 3) Verificar límite por IP
try {
    $aceptadosPrevios = contarIntentosAceptados($conn, $ip, VENTANA_DIAS);

    if ($aceptadosPrevios >= MAX_INTENTOS_ACEPTADOS) {
        registrarIntento(
            $conn, $ip, null, 'rechazado_limite',
            "Límite de " . MAX_INTENTOS_ACEPTADOS . " envíos cada " . VENTANA_DIAS . " días alcanzado",
            $userAgent
        );
        http_response_code(429);
        echo json_encode([
            "ok"    => false,
            "error" => "Ya alcanzaste el límite de " . MAX_INTENTOS_ACEPTADOS .
                       " envíos, cada día. " .
                       "Si necesitas registrar otra propiedad, contáctanos directamente.",
            "limite"=> true,
        ]);
        $conn->close();
        exit();
    }
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(["ok" => false, "error" => "Error al validar el límite de envíos."]);
    $conn->close();
    exit();
}

// 4) Insertar lead + intento en transacción
$conn->begin_transaction();

try {
    $sql = "INSERT INTO ventas_propiedad_lead
                (nombre, telefono, tipo_propiedad, tipo_propiedad_otro,
                 ubicacion, precio_aproximado, info_adicional,
                 acepta_aviso, acepta_aviso_at, ip_address, user_agent)
            VALUES (?,?,?,?,?,?,?,?,?,?,?)";

    $stmt = $conn->prepare($sql);
    if (!$stmt) throw new Exception("Error preparando INSERT: " . $conn->error);

    $stmt->bind_param(
        "ssssssdisss",
        $nombre,
        $telefono,
        $tipoPropiedad,
        $tipoOtro,
        $ubicacion,
        $precioAprox,
        $infoAdicional,
        $aceptaAviso,
        $aceptaAvisoAt,
        $ip,
        $userAgent
    );

    if (!$stmt->execute()) {
        throw new Exception("Error al registrar el lead: " . $stmt->error);
    }

    $leadId = (int)$conn->insert_id;
    $stmt->close();

    // Registrar intento aceptado
    $motivoOk = "Registro exitoso";
    $stmtI = $conn->prepare(
        "INSERT INTO ventas_propiedad_intentos_ip
            (ip_address, lead_id, resultado, motivo, user_agent)
         VALUES (?,?,?,?,?)"
    );
    if ($stmtI) {
        $resultado = 'aceptado';
        $stmtI->bind_param("sisss", $ip, $leadId, $resultado, $motivoOk, $userAgent);
        if (!$stmtI->execute()) {
            throw new Exception("Error al registrar intento: " . $stmtI->error);
        }
        $stmtI->close();
    }

    $conn->commit();

    http_response_code(201);
    echo json_encode([
        "ok"         => true,
        "message"    => "¡Gracias! Hemos recibido tu información. Un asesor se pondrá en contacto contigo.",
        "id"         => $leadId,
        "intentos_restantes" => max(
            0,
            MAX_INTENTOS_ACEPTADOS - ($aceptadosPrevios + 1)
        ),
    ]);

} catch (Throwable $e) {
    $conn->rollback();

    // Intentar dejar rastro del fallo (fuera de la transacción)
    registrarIntento(
        $conn, $ip, null, 'rechazado_validacion',
        "Error interno: " . mb_substr($e->getMessage(), 0, 200),
        $userAgent
    );

    http_response_code(500);
    echo json_encode([
        "ok"    => false,
        "error" => "No se pudo registrar la propiedad. Intenta nuevamente.",
    ]);
}

$conn->close();