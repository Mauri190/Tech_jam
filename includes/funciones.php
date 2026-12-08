<?php
// Funciones comunes del servidor (validación, fotos, mensajes)
declare(strict_types=1);

function responder(array $datos, int $codigo = 200): void
{
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/** Lee un campo de texto, limpia caracteres de control y limita el largo. */
function campo(string $nombre, int $max, bool $obligatorio = true): string
{
    $v = $_POST[$nombre] ?? '';
    $v = is_string($v) ? $v : '';
    $v = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $v));
    if ($obligatorio && $v === '') {
        responder(['ok' => false, 'error' => "Falta el campo: $nombre"], 422);
    }
    if (mb_strlen($v) > $max) {
        responder(['ok' => false, 'error' => "El campo $nombre supera $max caracteres"], 422);
    }
    return $v;
}

function opcion(string $nombre, array $validas): string
{
    $v = campo($nombre, 30);
    if (!in_array($v, $validas, true)) {
        responder(['ok' => false, 'error' => "Valor no válido en: $nombre"], 422);
    }
    return $v;
}

function usuarioActual(): array
{
    if (empty($_SESSION['usuario'])) {
        responder(['ok' => false, 'error' => 'Sesión no iniciada'], 401);
    }
    // Si se re-importó la base, la sesión antigua deja de ser válida.
    $u = $_SESSION['usuario'];
    $q = db()->prepare('SELECT id, estado_seguridad FROM usuarios WHERE id = ? AND alias = ? AND comunidad = ?');
    $q->execute([$u['id'], $u['alias'], $u['comunidad']]);
    $fila = $q->fetch();
    if (!$fila) {
        unset($_SESSION['usuario']);
        responder(['ok' => false, 'error' => 'Sesión caducada'], 401);
    }
    return $fila;
}

/** Freno anti-spam sencillo por sesión. */
function limitar(string $clave, int $maximo, int $segundos): void
{
    $ahora = time();
    $marcas = array_filter($_SESSION['limite'][$clave] ?? [], fn($t) => $t > $ahora - $segundos);
    if (count($marcas) >= $maximo) {
        responder(['ok' => false, 'error' => 'Demasiados envíos seguidos. Espera unos segundos.'], 429);
    }
    $marcas[] = $ahora;
    $_SESSION['limite'][$clave] = array_values($marcas);
}

/**
 * Valida y guarda la foto enviada en base64. Devuelve su id, o null si no hay foto.
 * El navegador ya la comprime; aquí se comprueba de nuevo y se quitan los metadatos.
 */
function guardarFoto(int $usuario): ?string
{
    $b64 = $_POST['foto'] ?? '';
    if (!is_string($b64) || $b64 === '') {
        return null;
    }
    $b64 = (string) preg_replace('#^data:image/jpeg;base64,#', '', $b64);
    $datos = strlen($b64) <= 700000 ? base64_decode($b64, true) : false;
    $info = ($datos !== false && esJpeg($datos)) ? @getimagesizefromstring($datos) : false;
    if (!$info || $info[2] !== IMAGETYPE_JPEG || $info[0] > 1600 || $info[1] > 1600) {
        responder(['ok' => false, 'error' => 'La foto no es válida o es demasiado grande.'], 422);
    }
    limitar('foto', 8, 120);
    $id = bin2hex(random_bytes(16));
    $q = db()->prepare('INSERT INTO fotos (id, usuario_id, datos) VALUES (?, ?, ?)');
    $q->bindValue(1, $id);
    $q->bindValue(2, $usuario, PDO::PARAM_INT);
    $q->bindValue(3, sinMetadatos($datos), PDO::PARAM_LOB);
    $q->execute();
    return $id;
}

function esJpeg(string $d): bool
{
    return strncmp($d, "\xFF\xD8\xFF", 3) === 0;
}

/** Elimina los segmentos EXIF/XMP/comentarios de un JPEG (pueden contener la ubicación GPS). */
function sinMetadatos(string $jpg): string
{
    $salida = "\xFF\xD8";
    $i = 2;
    $n = strlen($jpg);
    while ($i + 4 <= $n && $jpg[$i] === "\xFF") {
        $marca = ord($jpg[$i + 1]);
        if ($marca === 0xDA) {                              // empiezan los píxeles
            break;
        }
        $largo = (ord($jpg[$i + 2]) << 8) + ord($jpg[$i + 3]) + 2;
        if (!(($marca >= 0xE1 && $marca <= 0xEF) || $marca === 0xFE)) {
            $salida .= substr($jpg, $i, $largo);
        }
        $i += $largo;
    }
    return $salida . substr($jpg, $i);
}

function yaEnviado(int $usuario, string $uid): bool
{
    $q = db()->prepare('SELECT 1 FROM mensajes_chat WHERE usuario_id = ? AND client_uid = ?');
    $q->execute([$usuario, $uid]);
    return (bool) $q->fetchColumn();
}

function guardarMensaje(int $usuario, string $texto, string $urgencia, string $uid, ?string $foto = null, string $canal = 'general'): void
{
    db()->prepare(
        'INSERT INTO mensajes_chat (usuario_id, mensaje, urgencia, client_uid, foto_id, canal) VALUES (?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE id = id'
    )->execute([$usuario, $texto, $urgencia, $uid, $foto, $canal]);
}
