<?php
// bot-meta.php
$id = isset($_GET['id']) ? $_GET['id'] : null;

if (!$id) {
    header("HTTP/1.1 404 Not Found");
    exit;
}

// Consultamos tu API (usando la misma URL que en tu React)
$apiUrl = "https://magenciainmobiliaria.com/back/propiedades_publicas.php?id=" . $id;
$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, $apiUrl);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
$response = curl_exec($ch);
curl_close($ch);

$data = json_decode($response, true);

if (!$data || !isset($data['data'])) {
    header("HTTP/1.1 404 Not Found");
    exit;
}

$propiedad = $data['data'];
$titulo = $propiedad['titulo'] ?? 'Propiedad en Venta o Renta';
$descripcion = $propiedad['descripcion'] ?? 'Descubre esta propiedad exclusiva.';
$direccion = $propiedad['direccion'] ?? '';
$moneda = $propiedad['moneda'] ?? 'MXN';
$precio = $propiedad['operacion'] === 'venta' ? ($propiedad['precio_venta'] ?? 0) : ($propiedad['precio_renta'] ?? 0);
$precioFormateado = number_format($precio, 0, '.', ',');

// Obtenemos la primera foto
$imagen = 'https://magenciainmobiliaria.com/back/default-image.jpg'; // Imagen por defecto
if (!empty($propiedad['fotos'])) {
    usort($propiedad['fotos'], function($a, $b) { return $a['orden'] - $b['orden']; });
    $imagen = 'https://magenciainmobiliaria.com/back/' . $propiedad['fotos'][0]['ruta_archivo'];
}

$urlActual = "https://magenciainmobiliaria.com/propiedad/" . $id;
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($titulo); ?></title>

    <!-- Etiquetas Open Graph para Facebook y WhatsApp -->
    <meta property="og:title" content="<?php echo htmlspecialchars($titulo); ?>" />
    <meta property="og:description" content="<?php echo htmlspecialchars($direccion . ' | $' . $precioFormateado . ' ' . $moneda . '. ' . substr($descripcion, 0, 100) . '...'); ?>" />
    <meta property="og:image" content="<?php echo $imagen; ?>" />
    <meta property="og:url" content="<?php echo $urlActual; ?>" />
    <meta property="og:type" content="website" />
    <meta property="og:site_name" content="Magencia Inmobiliaria" />

    <!-- Etiquetas para Twitter -->
    <meta name="twitter:card" content="summary_large_image" />
    <meta name="twitter:title" content="<?php echo htmlspecialchars($titulo); ?>" />
    <meta name="twitter:description" content="<?php echo htmlspecialchars($direccion); ?>" />
    <meta name="twitter:image" content="<?php echo $imagen; ?>" />

    <!-- Redirigir a usuarios humanos a la aplicación React -->
    <script>
        window.location.href = "<?php echo $urlActual; ?>";
    </script>
</head>
<body>
    <p>Redirigiendo a la propiedad...</p>
</body>
</html>