<?php
/**
 * RedVecinal El Salvador · Red comunitaria de emergencia (MVP)
 * Un solo archivo: conexión PDO + API JSON + HTML/CSS/JS + mapa SVG.
 * Sin CDN, sin fuentes ni mapas externos: funciona sin Internet.
 * Mapa: Leaflet (BSD-2) incluido en este archivo. Base sin conexión: Natural Earth
 * (dominio público). Calles detalladas: OpenStreetMap, solo cuando hay Internet.
 */
declare(strict_types=1);

// ---------------- Configuración (XAMPP / Laragon por defecto) ----------------
const DB_HOST = '127.0.0.1';
const DB_NAME = 'red_vecinal';
const DB_USER = 'root';
const DB_PASS = '';
const NOMBRE_NODO = 'NODO SV-01';
const MODO_DEMO = true;   // muestra el aviso de "datos ficticios"
// Calles detalladas (requiere Internet). Deja '' para usar solo el mapa sin conexión.
const URL_CALLES = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';

const DEPARTAMENTOS = ['Ahuachapán','Cabañas','Chalatenango','Cuscatlán','La Libertad','La Paz','La Unión',
                       'Morazán','San Miguel','San Salvador','San Vicente','Santa Ana','Sonsonate','Usulután'];

// La sesión dura 24 h para no perder mensajes pendientes tras un corte largo.
ini_set('session.gc_maxlifetime', '86400');
session_set_cookie_params(['lifetime' => 86400, 'httponly' => true, 'samesite' => 'Lax', 'path' => '/']);
session_name('redvecinal');
session_start();
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO(
            'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            DB_USER,
            DB_PASS,
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]
        );
        // Extensiones compatibles con instalaciones existentes.
        $col = $pdo->query("SHOW COLUMNS FROM mensajes_chat LIKE 'canal'")->fetch();
        if (!$col) $pdo->exec("ALTER TABLE mensajes_chat ADD COLUMN canal VARCHAR(60) NOT NULL DEFAULT 'general'");
        $pdo->exec("CREATE TABLE IF NOT EXISTS rv_aviso_estados (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            reporte_id BIGINT UNSIGNED NOT NULL,
            usuario_id BIGINT UNSIGNED NOT NULL,
            estado ENUM('en_camino','informado') NOT NULL,
            actualizado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_aviso_usuario (reporte_id, usuario_id),
            KEY idx_aviso_reporte (reporte_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS rv_aviso_chat (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            reporte_id BIGINT UNSIGNED NOT NULL,
            usuario_id BIGINT UNSIGNED NOT NULL,
            mensaje VARCHAR(500) NOT NULL,
            creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_aviso_chat (reporte_id, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
    return $pdo;
}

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

// ---------------- Fotos:  index.php?foto=ID ----------------
if (isset($_GET['foto'])) {
    $id = is_string($_GET['foto']) ? $_GET['foto'] : '';
    $conSesion = !empty($_SESSION['usuario']);
    session_write_close();
    try {
        // Las fotos de lugares del mapa son públicas; las demás requieren haber entrado.
        $q = db()->prepare(
            'SELECT datos, EXISTS(SELECT 1 FROM puntos_mapa p WHERE p.foto_id = f.id) AS publica
             FROM fotos f WHERE f.id = ?'
        );
        $q->execute([$id]);
        $foto = $q->fetch();
    } catch (PDOException $ex) {
        error_log('RedVecinal: ' . $ex->getMessage());
        http_response_code(503);
        exit;
    }
    if (!$foto || (!$foto['publica'] && !$conSesion)) {
        http_response_code(404);
        exit;
    }
    header_remove('Pragma');
    header_remove('Expires');
    header('Content-Type: image/jpeg');
    header('Cache-Control: private, max-age=86400');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'");
    echo $foto['datos'];
    exit;
}

// ---------------- API interna:  index.php?api=accion ----------------
if (isset($_GET['api'])) {
    $accion = is_string($_GET['api']) ? $_GET['api'] : '';
    try {
        // ----- Público: disponible sin registrarse -----
        if ($accion === 'estado') {
            $r = db()->query(
                "SELECT
                  (SELECT COUNT(*) FROM usuarios WHERE ultima_actividad > NOW() - INTERVAL 2 MINUTE) AS en_linea,
                  (SELECT COUNT(*) FROM usuarios WHERE estado_seguridad = 'a_salvo') AS a_salvo,
                  (SELECT COUNT(*) FROM reportes_comunidad WHERE estado = 'activo') AS reportes"
            )->fetch();
            responder(['ok' => true] + array_map('intval', $r));
        }

        if ($accion === 'puntos') {
            $yo = (int) ($_SESSION['usuario']['id'] ?? 0);
            $q = db()->prepare(
                "SELECT p.id, p.tipo, p.nombre, p.departamento, p.detalle, p.lat, p.lon, p.foto_id AS foto,
                        u.alias AS autor, COALESCE(p.usuario_id = ?, 0) AS mio,
                        COALESCE(SUM(v.voto = 'confirma'), 0) AS confirman,
                        COALESCE(SUM(v.voto = 'no_disponible'), 0) AS niegan,
                        MAX(CASE WHEN v.usuario_id = ? THEN v.voto END) AS mi_voto
                 FROM puntos_mapa p
                 LEFT JOIN usuarios u ON u.id = p.usuario_id
                 LEFT JOIN puntos_votos v ON v.punto_id = p.id
                 GROUP BY p.id, u.alias
                 HAVING NOT (niegan >= 3 AND niegan > confirman)
                 ORDER BY p.id LIMIT 500"
            );
            $q->execute([$yo, $yo]);
            $puntos = $q->fetchAll();
            foreach ($puntos as &$p) {
                $p['lat'] = (float) $p['lat'];
                $p['lon'] = (float) $p['lon'];
                foreach (['mio', 'confirman', 'niegan'] as $c) {
                    $p[$c] = (int) $p[$c];
                }
            }
            unset($p);
            responder(['ok' => true, 'puntos' => $puntos]);
        }

        // ----- Privado: requiere sesión -----
        if ($accion === 'sync') {                          // chat + tablón en una sola petición
            $u = usuarioActual();
            session_write_close();                         // no bloquear otras peticiones
            db()->prepare('UPDATE usuarios SET ultima_actividad = NOW() WHERE id = ?')->execute([$u['id']]);

            $desde = max(0, (int) ($_GET['desde'] ?? 0));
            $columnas = 'SELECT m.id, m.mensaje, m.urgencia, m.foto_id AS foto, m.client_uid, m.usuario_id, u.alias, u.comunidad,
                                u.departamento, m.canal, UNIX_TIMESTAMP(m.creado_en) AS ts
                         FROM mensajes_chat m JOIN usuarios u ON u.id = m.usuario_id';
            if ($desde === 0) {                            // primera carga: últimos 100
                $mensajes = array_reverse(db()->query("$columnas ORDER BY m.id DESC LIMIT 100")->fetchAll());
            } else {
                $q = db()->prepare("$columnas WHERE m.id > ? ORDER BY m.id ASC LIMIT 100");
                $q->execute([$desde]);
                $mensajes = $q->fetchAll();
            }

            $q = db()->prepare(
                "SELECT r.id, r.tipo, r.titulo, r.detalle, r.zona, r.departamento, r.estado, r.foto_id AS foto, r.usuario_id, u.alias,
                        UNIX_TIMESTAMP(r.creado_en) AS ts,
                        (SELECT COUNT(*) FROM confirmaciones c WHERE c.reporte_id = r.id) AS confirmaciones,
                        (SELECT COUNT(*) FROM confirmaciones c WHERE c.reporte_id = r.id AND c.usuario_id = ?) AS confirmado,
                        (SELECT COUNT(*) FROM rv_aviso_estados s WHERE s.reporte_id = r.id AND s.estado = 'en_camino') AS en_camino,
                        (SELECT COUNT(*) FROM rv_aviso_estados s WHERE s.reporte_id = r.id AND s.estado = 'informado') AS informados,
                        (SELECT estado FROM rv_aviso_estados s WHERE s.reporte_id = r.id AND s.usuario_id = ? LIMIT 1) AS mi_estado_aviso
                 FROM reportes_comunidad r JOIN usuarios u ON u.id = r.usuario_id
                 ORDER BY (r.estado = 'activo') DESC, r.id DESC LIMIT 50"
            );
            $q->execute([$u['id'], $u['id']]);
            $reportes = $q->fetchAll();

            $enLinea = (int) db()->query(
                'SELECT COUNT(*) FROM usuarios WHERE ultima_actividad > NOW() - INTERVAL 2 MINUTE'
            )->fetchColumn();

            responder(['ok' => true, 'mensajes' => $mensajes, 'reportes' => $reportes,
                       'en_linea' => $enLinea, 'mi_estado' => $u['estado_seguridad']]);
        }

        if ($accion === 'personas') {
            usuarioActual();
            session_write_close();
            $buscar = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 40) : '';
            $patron = '%' . addcslashes($buscar, '%_\\') . '%';
            $q = db()->prepare(
                "SELECT alias, comunidad, departamento, estado_seguridad AS estado, nota_estado AS nota,
                        UNIX_TIMESTAMP(estado_en) AS ts
                 FROM usuarios
                 WHERE estado_seguridad <> 'sin_dato' AND (alias LIKE ? OR comunidad LIKE ? OR departamento LIKE ?)
                 ORDER BY (estado_seguridad = 'necesita_ayuda') DESC, estado_en DESC LIMIT 100"
            );
            $q->execute([$patron, $patron, $patron]);
            $personas = $q->fetchAll();
            $m = db()->prepare('SELECT alias FROM usuarios WHERE alias LIKE ? ORDER BY alias LIMIT 100');
            $m->execute([$patron]);
            responder(['ok' => true, 'personas' => $personas, 'menciones' => $m->fetchAll(PDO::FETCH_COLUMN)]);
        }

        if ($accion === 'leer_aviso') {
            usuarioActual();
            session_write_close();
            $id = (int) ($_GET['id'] ?? 0);
            $desde = max(0, (int) ($_GET['desde'] ?? 0));
            $q = db()->prepare(
                'SELECT c.id, c.mensaje, u.alias, UNIX_TIMESTAMP(c.creado_en) AS ts, c.usuario_id
                 FROM rv_aviso_chat c JOIN usuarios u ON u.id = c.usuario_id
                 WHERE c.reporte_id = ? AND c.id > ? ORDER BY c.id ASC LIMIT 100'
            );
            $q->execute([$id, $desde]);
            responder(['ok' => true, 'mensajes' => $q->fetchAll()]);
        }

        // A partir de aquí: solo POST con token CSRF
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            responder(['ok' => false, 'error' => 'Método no permitido'], 405);
        }
        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if (!hash_equals($_SESSION['csrf'], $token)) {
            responder(['ok' => false, 'error' => 'Token no válido. Recarga la página.'], 403);
        }

        if ($accion === 'entrar') {
            $alias = campo('alias', 30);
            $comunidad = campo('comunidad', 40);
            $depto = opcion('departamento', DEPARTAMENTOS);
            limitar('entrar', 5, 60);
            db()->prepare('INSERT INTO usuarios (alias, comunidad, departamento) VALUES (?, ?, ?)')
                ->execute([$alias, $comunidad, $depto]);
            $id = (int) db()->lastInsertId();
            session_regenerate_id(true);
            $_SESSION['usuario'] = ['id' => $id, 'alias' => $alias, 'comunidad' => $comunidad, 'departamento' => $depto];
            responder(['ok' => true]);
        }

        if ($accion === 'salir') {
            unset($_SESSION['usuario']);
            session_regenerate_id(true);
            responder(['ok' => true]);
        }

        $u = usuarioActual();

        if ($accion === 'mensaje') {
            $texto = campo('mensaje', 500, false);
            $urgencia = opcion('urgencia', ['normal', 'ayuda', 'info']);
            $canal = campo('canal', 60, false);
            $canalesValidos = array_merge(['general','ayuda','info'], DEPARTAMENTOS);
            if (!in_array($canal, $canalesValidos, true)) $canal = 'general';
            $uid = campo('client_uid', 40);
            if ($texto === '' && empty($_POST['foto'])) {
                responder(['ok' => false, 'error' => 'Escribe un mensaje o adjunta una foto.'], 422);
            }
            if (!yaEnviado($u['id'], $uid)) {              // un reintento no se duplica
                limitar('mensaje', 10, 20);
                db()->beginTransaction();
                $foto = guardarFoto($u['id']);
                guardarMensaje($u['id'], $texto, $urgencia, $uid, $foto, $canal);
                db()->commit();
            }
            responder(['ok' => true]);
        }

        if ($accion === 'seguridad') {                     // "Estoy a salvo" / "Necesito ayuda"
            $estado = opcion('estado', ['a_salvo', 'necesita_ayuda']);
            $nota = campo('nota', 160, false);
            $uid = campo('client_uid', 40);
            if ($estado === 'necesita_ayuda' && yaEnviado($u['id'], $uid)) {
                responder(['ok' => true]);
            }
            limitar('seguridad', 6, 60);
            db()->beginTransaction();
            db()->prepare('UPDATE usuarios SET estado_seguridad = ?, nota_estado = ?, estado_en = NOW() WHERE id = ?')
                ->execute([$estado, $nota, $u['id']]);
            if ($estado === 'necesita_ayuda') {            // además avisa en el chat
                $depto = $_SESSION['usuario']['departamento'];
                guardarMensaje($u['id'], mb_substr("SOS en $depto. $nota", 0, 500), 'ayuda', $uid);
            }
            db()->commit();
            responder(['ok' => true]);
        }

        if ($accion === 'reporte') {
            $tipo = opcion('tipo', ['alerta', 'recurso', 'necesidad', 'via']);
            $titulo = campo('titulo', 100);
            $detalle = campo('detalle', 300, false);
            $zona = campo('zona', 40);
            $depto = opcion('departamento', DEPARTAMENTOS);
            limitar('reporte', 5, 60);
            db()->beginTransaction();
            $foto = guardarFoto($u['id']);
            db()->prepare(
                'INSERT INTO reportes_comunidad (usuario_id, tipo, titulo, detalle, zona, departamento, foto_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute([$u['id'], $tipo, $titulo, $detalle, $zona, $depto, $foto]);
            db()->commit();
            responder(['ok' => true]);
        }

        if ($accion === 'lugar') {                         // refugio u otro punto agregado por un vecino
            $tipo = opcion('tipo', ['segura', 'senal', 'salud', 'agua', 'sin_senal', 'riesgo']);
            $nombre = campo('nombre', 80);
            $detalle = campo('detalle', 200);
            $depto = opcion('departamento', DEPARTAMENTOS);
            $lat = filter_var($_POST['lat'] ?? null, FILTER_VALIDATE_FLOAT);
            $lon = filter_var($_POST['lon'] ?? null, FILTER_VALIDATE_FLOAT);
            if ($lat === false || $lon === false || $lat < 13.0 || $lat > 14.5 || $lon < -90.2 || $lon > -87.6) {
                responder(['ok' => false, 'error' => 'La ubicación debe estar dentro de El Salvador.'], 422);
            }
            limitar('lugar', 4, 300);
            db()->beginTransaction();
            $foto = guardarFoto($u['id']);
            db()->prepare(
                'INSERT INTO puntos_mapa (tipo, nombre, departamento, detalle, lat, lon, usuario_id, foto_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([$tipo, $nombre, $depto, $detalle, $lat, $lon, $u['id'], $foto]);
            $nuevo = (int) db()->lastInsertId();
            db()->commit();
            responder(['ok' => true, 'id' => $nuevo]);
        }

        if ($accion === 'votar_lugar') {                   // un voto por persona, nunca al propio
            $voto = opcion('voto', ['confirma', 'no_disponible']);
            db()->prepare(
                'INSERT INTO puntos_votos (punto_id, usuario_id, voto)
                 SELECT id, ?, ? FROM puntos_mapa WHERE id = ? AND (usuario_id IS NULL OR usuario_id <> ?)
                 ON DUPLICATE KEY UPDATE voto = ?'
            )->execute([$u['id'], $voto, (int) ($_POST['id'] ?? 0), $u['id'], $voto]);
            responder(['ok' => true]);
        }

        if ($accion === 'borrar_lugar') {                  // solo quien lo agregó
            $id = (int) ($_POST['id'] ?? 0);
            $q = db()->prepare('SELECT foto_id FROM puntos_mapa WHERE id = ? AND usuario_id = ?');
            $q->execute([$id, $u['id']]);
            $fila = $q->fetch();
            if (!$fila) {
                responder(['ok' => false]);
            }
            db()->prepare('DELETE FROM puntos_mapa WHERE id = ?')->execute([$id]);
            db()->prepare('DELETE FROM fotos WHERE id = ?')->execute([$fila['foto_id']]);
            responder(['ok' => true]);
        }

        if ($accion === 'estado_aviso') {
            $id = (int) ($_POST['id'] ?? 0);
            $estado = opcion('estado', ['en_camino', 'informado']);
            db()->prepare(
                'INSERT INTO rv_aviso_estados (reporte_id, usuario_id, estado) SELECT id, ?, ? FROM reportes_comunidad WHERE id = ?
                 ON DUPLICATE KEY UPDATE estado = VALUES(estado), actualizado_en = CURRENT_TIMESTAMP'
            )->execute([$u['id'], $estado, $id]);
            responder(['ok' => true]);
        }

        if ($accion === 'mensaje_aviso') {
            $id = (int) ($_POST['id'] ?? 0);
            $texto = campo('mensaje', 500);
            $q = db()->prepare('SELECT 1 FROM reportes_comunidad WHERE id = ?');
            $q->execute([$id]);
            if (!$q->fetchColumn()) responder(['ok' => false, 'error' => 'Aviso no encontrado'], 404);
            limitar('mensaje_aviso', 15, 30);
            db()->prepare('INSERT INTO rv_aviso_chat (reporte_id, usuario_id, mensaje) VALUES (?, ?, ?)')
                ->execute([$id, $u['id'], $texto]);
            responder(['ok' => true]);
        }

        if ($accion === 'confirmar') {                     // un voto por persona, nunca al propio
            $id = (int) ($_POST['id'] ?? 0);
            db()->prepare(
                "INSERT IGNORE INTO confirmaciones (reporte_id, usuario_id)
                 SELECT id, ? FROM reportes_comunidad WHERE id = ? AND usuario_id <> ? AND estado = 'activo'"
            )->execute([$u['id'], $id, $u['id']]);
            responder(['ok' => true]);
        }

        if ($accion === 'resolver') {                      // solo el autor del reporte
            $q = db()->prepare("UPDATE reportes_comunidad SET estado = 'resuelto' WHERE id = ? AND usuario_id = ?");
            $q->execute([(int) ($_POST['id'] ?? 0), $u['id']]);
            responder(['ok' => $q->rowCount() > 0]);
        }

        responder(['ok' => false, 'error' => 'Acción desconocida'], 404);
    } catch (PDOException $e) {
        error_log('RedVecinal: ' . $e->getMessage());      // el detalle queda en el log, no en pantalla
        responder(['ok' => false, 'error' => 'Base de datos no disponible. Revisa MySQL y database.sql.'], 503);
    }
}


$usuario = $_SESSION['usuario'] ?? null;
if ($usuario && !isset($usuario['departamento'])) { unset($_SESSION['usuario']); $usuario = null; }
function h(string $v): string { return htmlspecialchars($v, ENT_QUOTES, 'UTF-8'); }
?>
<!doctype html><html lang="es"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= h($_SESSION['csrf'] ?? '') ?>">
<meta name="theme-color" content="#24128d"><title>Avisos comunitarios · Help Connection</title>
<style>
:root{--ink:#20223a;--muted:#687087;--purple:#4a1597;--blue:#1716a8;--line:#e5e7ef;--bg:#f5f6fb}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:16px/1.5 system-ui,sans-serif}
header{background:#fff;border-bottom:1px solid var(--line);padding:12px 20px;display:flex;align-items:center;justify-content:space-between;gap:18px;flex-wrap:wrap}
.brand{display:flex;align-items:center;gap:10px;text-decoration:none;color:var(--ink);font-weight:800}.brand img{width:52px;height:52px;object-fit:contain}
nav{display:flex;gap:7px;flex-wrap:wrap}nav a{padding:8px 12px;border-radius:10px;color:var(--purple);text-decoration:none;font-weight:650}nav a.active,nav a:hover{background:#eee9fa}
main{max-width:1120px;margin:26px auto;padding:0 18px}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(250px,1fr));gap:16px}
.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:20px;box-shadow:0 5px 22px #20223a08}
h1,h2{line-height:1.2}h1{font-size:clamp(2rem,5vw,3.4rem)}h2{font-size:1.35rem;margin-top:0}p{color:var(--muted)}
label{display:block;font-weight:650;margin:10px 0 5px}input,select,textarea{width:100%;padding:11px 12px;border:1px solid #ccd0dd;border-radius:10px;font:inherit;background:#fff;color:var(--ink)}
button,.btn{border:0;border-radius:10px;background:var(--purple);color:#fff;padding:10px 15px;font:inherit;font-weight:700;cursor:pointer;text-decoration:none;display:inline-block}
button:disabled{opacity:.5}.btn-sec{background:#ece9f5;color:var(--purple)}.row{display:flex;gap:10px;align-items:center;flex-wrap:wrap}.row>*{flex:1}
.stat{font-size:2rem;font-weight:800;color:var(--blue)}.notice{padding:12px;border-radius:10px;background:#f1effa;color:var(--purple);margin:12px 0}
.list{display:grid;gap:10px}.item{background:#fff;border:1px solid var(--line);border-radius:12px;padding:14px}.item small{color:var(--muted)}
.error{color:#b42318;min-height:1.4em}footer{max-width:1120px;margin:40px auto;padding:0 18px;color:var(--muted);font-size:.85rem}
@media(max-width:640px){header{align-items:flex-start}nav{width:100%}nav a{padding:7px 9px;font-size:.9rem}main{margin-top:16px}}
</style></head><body>
<header><a class="brand" href="index.php"><img src="logo.png" alt="Help Connection"><span>Help Connection<br><small>El Salvador</small></span></a><nav aria-label="Navegación"><a href="landing.php" class="">Portada</a><a href="index.php" class="">Inicio</a><a href="chat.php" class="">Chat</a><a href="mapa.php" class="">Mapa</a><a href="personas.php" class="">Personas</a><a href="guia.php" class="">Guía</a><a href="avisos.php" class="active">Avisos</a></nav></header>

<main><div class="grid"><section class="card"><h1>Avisos comunitarios</h1><p>Alertas, recursos, necesidades y estado de vías.</p><div id="reports" class="list"></div><p class="error" id="err"></p></section>
<section class="card"><h2>Publicar un aviso</h2><form id="publish"><label>Tipo</label><select name="tipo"><option value="alerta">Alerta</option><option value="recurso">Recurso disponible</option><option value="necesidad">Necesidad</option><option value="via">Estado de vía</option></select>
<label>Título</label><input name="titulo" maxlength="100" required><label>Detalle</label><textarea name="detalle" maxlength="300" rows="3"></textarea>
<label>Departamento</label><select name="departamento"><?php foreach (DEPARTAMENTOS as $d): ?><option <?= $usuario && $usuario['departamento']===$d?'selected':'' ?>><?= h($d) ?></option><?php endforeach; ?></select>
<label>Zona</label><input name="zona" maxlength="40" required value="<?= h($usuario['comunidad'] ?? '') ?>"><button>Publicar aviso</button></form></section></div></main>

<footer>Help Connection · Comunidad conectada, comunidad preparada.</footer>
<script>
const CSRF=document.querySelector('meta[name="csrf-token"]').content;
async function api(action,data=null,query=''){
 const opt={cache:'no-store'};
 if(data){opt.method='POST';opt.headers={'X-CSRF-Token':CSRF};opt.body=new URLSearchParams(data);}
 const r=await fetch('?api='+encodeURIComponent(action)+query,opt);
 const d=await r.json();if(!r.ok)throw new Error(d.error||'No se pudo completar la solicitud');return d;
}
function esc(s){return String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));}
</script>
<script>
async function load(){try{const d=await api('sync',null,'&desde=0');reports.replaceChildren();for(const r of d.reportes){const a=document.createElement('article');a.className='item';a.innerHTML='<b>'+esc(r.titulo)+'</b><p>'+esc(r.tipo)+' · '+esc(r.departamento)+' · '+esc(r.zona)+'</p><p>'+esc(r.detalle||'')+'</p><small>Estado: '+esc(r.estado)+'</small>';reports.append(a);}if(!d.reportes.length)reports.textContent='No hay avisos activos.';}catch(e){err.textContent=e.message;}}
publish.addEventListener('submit',async e=>{e.preventDefault();try{await api('reporte',Object.fromEntries(new FormData(publish)));publish.reset();await load();}catch(x){err.textContent=x.message;}});load();setInterval(load,5000);
</script>
</body></html>