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

// ---------------- Vista ----------------
$pagina = basename($_SERVER['SCRIPT_NAME'] ?? 'landing.php', '.php');
$paginasPermitidas = ['landing', 'chat', 'mapa', 'personas', 'guia', 'avisos'];
if (!in_array($pagina, $paginasPermitidas, true)) $pagina = 'landing';
$usuario = $_SESSION['usuario'] ?? null;
if ($pagina === 'landing' && $usuario) {
    header('Location: chat.php');
    exit;
}
if ($pagina !== 'landing' && !$usuario) {
    header('Location: landing.php');
    exit;
}
if ($usuario && !isset($usuario['departamento'])) {        // sesión de la versión anterior
    unset($_SESSION['usuario']);
    $usuario = null;
}
$nonce = base64_encode(random_bytes(16));
$origenCalles = URL_CALLES === '' ? '' : ' https://' . parse_url(URL_CALLES, PHP_URL_HOST);
header("Content-Security-Policy: default-src 'self'; script-src 'nonce-$nonce'; style-src 'nonce-$nonce'; img-src 'self' data: blob:$origenCalles; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
header('Cache-Control: no-store');

function e(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}
function icono(string $n): string
{
    return '<svg class="ico" aria-hidden="true"><use href="#i-' . $n . '"/></svg>';
}
function selectorFoto(string $id): string
{
    return '<div class="adjunto"><input type="file" accept="image/*" id="' . $id . '">'
        . '<label for="' . $id . '">' . icono('camara') . ' Foto</label>'
        . '<img id="' . $id . 'Vista" alt="Vista previa" hidden>'
        . '<button type="button" id="' . $id . 'Quitar" hidden>Quitar</button></div>';
}
function opcionesDepto(string $actual = ''): string
{
    $h = '';
    foreach (DEPARTAMENTOS as $d) {
        $h .= '<option' . ($d === $actual ? ' selected' : '') . '>' . e($d) . '</option>';
    }
    return $h;
}
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#31513f">
<title>Help Connection · Red comunitaria de emergencia</title>
<link rel="icon" href="data:,">
<style nonce="<?= e($nonce) ?>">
.leaflet-pane,
.leaflet-tile,
.leaflet-marker-icon,
.leaflet-marker-shadow,
.leaflet-tile-container,
.leaflet-pane > svg,
.leaflet-pane > canvas,
.leaflet-zoom-box,
.leaflet-image-layer,
.leaflet-layer {
	position: absolute;
	left: 0;
	top: 0;
	}
.leaflet-container {
	overflow: hidden;
	}
.leaflet-tile,
.leaflet-marker-icon,
.leaflet-marker-shadow {
	-webkit-user-select: none;
	   -moz-user-select: none;
	        user-select: none;
	  -webkit-user-drag: none;
	}
.leaflet-tile::selection {
	background: transparent;
}
.leaflet-safari .leaflet-tile {
	image-rendering: -webkit-optimize-contrast;
	}
.leaflet-safari .leaflet-tile-container {
	width: 1600px;
	height: 1600px;
	-webkit-transform-origin: 0 0;
	}
.leaflet-marker-icon,
.leaflet-marker-shadow {
	display: block;
	}
.leaflet-container .leaflet-overlay-pane svg {
	max-width: none !important;
	max-height: none !important;
	}
.leaflet-container .leaflet-marker-pane img,
.leaflet-container .leaflet-shadow-pane img,
.leaflet-container .leaflet-tile-pane img,
.leaflet-container img.leaflet-image-layer,
.leaflet-container .leaflet-tile {
	max-width: none !important;
	max-height: none !important;
	width: auto;
	padding: 0;
	}
.leaflet-container img.leaflet-tile {
	mix-blend-mode: plus-lighter;
}
.leaflet-container.leaflet-touch-zoom {
	-ms-touch-action: pan-x pan-y;
	touch-action: pan-x pan-y;
	}
.leaflet-container.leaflet-touch-drag {
	-ms-touch-action: pinch-zoom;
	touch-action: none;
	touch-action: pinch-zoom;
}
.leaflet-container.leaflet-touch-drag.leaflet-touch-zoom {
	-ms-touch-action: none;
	touch-action: none;
}
.leaflet-container {
	-webkit-tap-highlight-color: transparent;
}
.leaflet-container a {
	-webkit-tap-highlight-color: rgba(51, 181, 229, 0.4);
}
.leaflet-tile {
	filter: inherit;
	visibility: hidden;
	}
.leaflet-tile-loaded {
	visibility: inherit;
	}
.leaflet-zoom-box {
	width: 0;
	height: 0;
	-moz-box-sizing: border-box;
	     box-sizing: border-box;
	z-index: 800;
	}
.leaflet-overlay-pane svg {
	-moz-user-select: none;
	}
.leaflet-pane         { z-index: 400; }
.leaflet-tile-pane    { z-index: 200; }
.leaflet-overlay-pane { z-index: 400; }
.leaflet-shadow-pane  { z-index: 500; }
.leaflet-marker-pane  { z-index: 600; }
.leaflet-tooltip-pane   { z-index: 650; }
.leaflet-popup-pane   { z-index: 700; }
.leaflet-map-pane canvas { z-index: 100; }
.leaflet-map-pane svg    { z-index: 200; }
.leaflet-vml-shape {
	width: 1px;
	height: 1px;
	}
.lvml {
	behavior: url(#default#VML);
	display: inline-block;
	position: absolute;
	}
.leaflet-control {
	position: relative;
	z-index: 800;
	pointer-events: visiblePainted; 
	pointer-events: auto;
	}
.leaflet-top,
.leaflet-bottom {
	position: absolute;
	z-index: 1000;
	pointer-events: none;
	}
.leaflet-top {
	top: 0;
	}
.leaflet-right {
	right: 0;
	}
.leaflet-bottom {
	bottom: 0;
	}
.leaflet-left {
	left: 0;
	}
.leaflet-control {
	float: left;
	clear: both;
	}
.leaflet-right .leaflet-control {
	float: right;
	}
.leaflet-top .leaflet-control {
	margin-top: 10px;
	}
.leaflet-bottom .leaflet-control {
	margin-bottom: 10px;
	}
.leaflet-left .leaflet-control {
	margin-left: 10px;
	}
.leaflet-right .leaflet-control {
	margin-right: 10px;
	}
.leaflet-fade-anim .leaflet-popup {
	opacity: 0;
	-webkit-transition: opacity 0.2s linear;
	   -moz-transition: opacity 0.2s linear;
	        transition: opacity 0.2s linear;
	}
.leaflet-fade-anim .leaflet-map-pane .leaflet-popup {
	opacity: 1;
	}
.leaflet-zoom-animated {
	-webkit-transform-origin: 0 0;
	    -ms-transform-origin: 0 0;
	        transform-origin: 0 0;
	}
svg.leaflet-zoom-animated {
	will-change: transform;
}
.leaflet-zoom-anim .leaflet-zoom-animated {
	-webkit-transition: -webkit-transform 0.25s cubic-bezier(0,0,0.25,1);
	   -moz-transition:    -moz-transform 0.25s cubic-bezier(0,0,0.25,1);
	        transition:         transform 0.25s cubic-bezier(0,0,0.25,1);
	}
.leaflet-zoom-anim .leaflet-tile,
.leaflet-pan-anim .leaflet-tile {
	-webkit-transition: none;
	   -moz-transition: none;
	        transition: none;
	}
.leaflet-zoom-anim .leaflet-zoom-hide {
	visibility: hidden;
	}
.leaflet-interactive {
	cursor: pointer;
	}
.leaflet-grab {
	cursor: -webkit-grab;
	cursor:    -moz-grab;
	cursor:         grab;
	}
.leaflet-crosshair,
.leaflet-crosshair .leaflet-interactive {
	cursor: crosshair;
	}
.leaflet-popup-pane,
.leaflet-control {
	cursor: auto;
	}
.leaflet-dragging .leaflet-grab,
.leaflet-dragging .leaflet-grab .leaflet-interactive,
.leaflet-dragging .leaflet-marker-draggable {
	cursor: move;
	cursor: -webkit-grabbing;
	cursor:    -moz-grabbing;
	cursor:         grabbing;
	}
.leaflet-marker-icon,
.leaflet-marker-shadow,
.leaflet-image-layer,
.leaflet-pane > svg path,
.leaflet-tile-container {
	pointer-events: none;
	}
.leaflet-marker-icon.leaflet-interactive,
.leaflet-image-layer.leaflet-interactive,
.leaflet-pane > svg path.leaflet-interactive,
svg.leaflet-image-layer.leaflet-interactive path {
	pointer-events: visiblePainted; 
	pointer-events: auto;
	}
.leaflet-container {
	background: #ddd;
	outline-offset: 1px;
	}
.leaflet-container a {
	color: #0078A8;
	}
.leaflet-zoom-box {
	border: 2px dotted #38f;
	background: rgba(255,255,255,0.5);
	}
.leaflet-container {
	font-family: "Helvetica Neue", Arial, Helvetica, sans-serif;
	font-size: 12px;
	font-size: 0.75rem;
	line-height: 1.5;
	}
.leaflet-bar {
	box-shadow: 0 1px 5px rgba(0,0,0,0.65);
	border-radius: 4px;
	}
.leaflet-bar a {
	background-color: #fff;
	border-bottom: 1px solid #ccc;
	width: 26px;
	height: 26px;
	line-height: 26px;
	display: block;
	text-align: center;
	text-decoration: none;
	color: black;
	}
.leaflet-bar a,
.leaflet-control-layers-toggle {
	background-position: 50% 50%;
	background-repeat: no-repeat;
	display: block;
	}
.leaflet-bar a:hover,
.leaflet-bar a:focus {
	background-color: #f4f4f4;
	}
.leaflet-bar a:first-child {
	border-top-left-radius: 4px;
	border-top-right-radius: 4px;
	}
.leaflet-bar a:last-child {
	border-bottom-left-radius: 4px;
	border-bottom-right-radius: 4px;
	border-bottom: none;
	}
.leaflet-bar a.leaflet-disabled {
	cursor: default;
	background-color: #f4f4f4;
	color: #bbb;
	}
.leaflet-touch .leaflet-bar a {
	width: 30px;
	height: 30px;
	line-height: 30px;
	}
.leaflet-touch .leaflet-bar a:first-child {
	border-top-left-radius: 2px;
	border-top-right-radius: 2px;
	}
.leaflet-touch .leaflet-bar a:last-child {
	border-bottom-left-radius: 2px;
	border-bottom-right-radius: 2px;
	}
.leaflet-control-zoom-in,
.leaflet-control-zoom-out {
	font: bold 18px 'Lucida Console', Monaco, monospace;
	text-indent: 1px;
	}
.leaflet-touch .leaflet-control-zoom-in, .leaflet-touch .leaflet-control-zoom-out  {
	font-size: 22px;
	}
.leaflet-control-layers {
	box-shadow: 0 1px 5px rgba(0,0,0,0.4);
	background: #fff;
	border-radius: 5px;
	}
.leaflet-control-layers-toggle {
	background-image: none;
	width: 36px;
	height: 36px;
	}
.leaflet-retina .leaflet-control-layers-toggle {
	background-image: none;
	background-size: 26px 26px;
	}
.leaflet-touch .leaflet-control-layers-toggle {
	width: 44px;
	height: 44px;
	}
.leaflet-control-layers .leaflet-control-layers-list,
.leaflet-control-layers-expanded .leaflet-control-layers-toggle {
	display: none;
	}
.leaflet-control-layers-expanded .leaflet-control-layers-list {
	display: block;
	position: relative;
	}
.leaflet-control-layers-expanded {
	padding: 6px 10px 6px 6px;
	color: #333;
	background: #fff;
	}
.leaflet-control-layers-scrollbar {
	overflow-y: scroll;
	overflow-x: hidden;
	padding-right: 5px;
	}
.leaflet-control-layers-selector {
	margin-top: 2px;
	position: relative;
	top: 1px;
	}
.leaflet-control-layers label {
	display: block;
	font-size: 13px;
	font-size: 1.08333em;
	}
.leaflet-control-layers-separator {
	height: 0;
	border-top: 1px solid #ddd;
	margin: 5px -10px 5px -6px;
	}
.leaflet-default-icon-path { 
	background-image: none;
	}
.leaflet-container .leaflet-control-attribution {
	background: #fff;
	background: rgba(255, 255, 255, 0.8);
	margin: 0;
	}
.leaflet-control-attribution,
.leaflet-control-scale-line {
	padding: 0 5px;
	color: #333;
	line-height: 1.4;
	}
.leaflet-control-attribution a {
	text-decoration: none;
	}
.leaflet-control-attribution a:hover,
.leaflet-control-attribution a:focus {
	text-decoration: underline;
	}
.leaflet-attribution-flag {
	display: inline !important;
	vertical-align: baseline !important;
	width: 1em;
	height: 0.6669em;
	}
.leaflet-left .leaflet-control-scale {
	margin-left: 5px;
	}
.leaflet-bottom .leaflet-control-scale {
	margin-bottom: 5px;
	}
.leaflet-control-scale-line {
	border: 2px solid #777;
	border-top: none;
	line-height: 1.1;
	padding: 2px 5px 1px;
	white-space: nowrap;
	-moz-box-sizing: border-box;
	     box-sizing: border-box;
	background: rgba(255, 255, 255, 0.8);
	text-shadow: 1px 1px #fff;
	}
.leaflet-control-scale-line:not(:first-child) {
	border-top: 2px solid #777;
	border-bottom: none;
	margin-top: -2px;
	}
.leaflet-control-scale-line:not(:first-child):not(:last-child) {
	border-bottom: 2px solid #777;
	}
.leaflet-touch .leaflet-control-attribution,
.leaflet-touch .leaflet-control-layers,
.leaflet-touch .leaflet-bar {
	box-shadow: none;
	}
.leaflet-touch .leaflet-control-layers,
.leaflet-touch .leaflet-bar {
	border: 2px solid rgba(0,0,0,0.2);
	background-clip: padding-box;
	}
.leaflet-popup {
	position: absolute;
	text-align: center;
	margin-bottom: 20px;
	}
.leaflet-popup-content-wrapper {
	padding: 1px;
	text-align: left;
	border-radius: 12px;
	}
.leaflet-popup-content {
	margin: 13px 24px 13px 20px;
	line-height: 1.3;
	font-size: 13px;
	font-size: 1.08333em;
	min-height: 1px;
	}
.leaflet-popup-content p {
	margin: 17px 0;
	margin: 1.3em 0;
	}
.leaflet-popup-tip-container {
	width: 40px;
	height: 20px;
	position: absolute;
	left: 50%;
	margin-top: -1px;
	margin-left: -20px;
	overflow: hidden;
	pointer-events: none;
	}
.leaflet-popup-tip {
	width: 17px;
	height: 17px;
	padding: 1px;
	margin: -10px auto 0;
	pointer-events: auto;
	-webkit-transform: rotate(45deg);
	   -moz-transform: rotate(45deg);
	    -ms-transform: rotate(45deg);
	        transform: rotate(45deg);
	}
.leaflet-popup-content-wrapper,
.leaflet-popup-tip {
	background: white;
	color: #333;
	box-shadow: 0 3px 14px rgba(0,0,0,0.4);
	}
.leaflet-container a.leaflet-popup-close-button {
	position: absolute;
	top: 0;
	right: 0;
	border: none;
	text-align: center;
	width: 24px;
	height: 24px;
	font: 16px/24px Tahoma, Verdana, sans-serif;
	color: #757575;
	text-decoration: none;
	background: transparent;
	}
.leaflet-container a.leaflet-popup-close-button:hover,
.leaflet-container a.leaflet-popup-close-button:focus {
	color: #585858;
	}
.leaflet-popup-scrolled {
	overflow: auto;
	}
.leaflet-oldie .leaflet-popup-content-wrapper {
	-ms-zoom: 1;
	}
.leaflet-oldie .leaflet-popup-tip {
	width: 24px;
	margin: 0 auto;
	-ms-filter: "progid:DXImageTransform.Microsoft.Matrix(M11=0.70710678, M12=0.70710678, M21=-0.70710678, M22=0.70710678)";
	filter: progid:DXImageTransform.Microsoft.Matrix(M11=0.70710678, M12=0.70710678, M21=-0.70710678, M22=0.70710678);
	}
.leaflet-oldie .leaflet-control-zoom,
.leaflet-oldie .leaflet-control-layers,
.leaflet-oldie .leaflet-popup-content-wrapper,
.leaflet-oldie .leaflet-popup-tip {
	border: 1px solid #999;
	}
.leaflet-div-icon {
	background: #fff;
	border: 1px solid #666;
	}
.leaflet-tooltip {
	position: absolute;
	padding: 6px;
	background-color: #fff;
	border: 1px solid #fff;
	border-radius: 3px;
	color: #222;
	white-space: nowrap;
	-webkit-user-select: none;
	-moz-user-select: none;
	-ms-user-select: none;
	user-select: none;
	pointer-events: none;
	box-shadow: 0 1px 3px rgba(0,0,0,0.4);
	}
.leaflet-tooltip.leaflet-interactive {
	cursor: pointer;
	pointer-events: auto;
	}
.leaflet-tooltip-top:before,
.leaflet-tooltip-bottom:before,
.leaflet-tooltip-left:before,
.leaflet-tooltip-right:before {
	position: absolute;
	pointer-events: none;
	border: 6px solid transparent;
	background: transparent;
	content: "";
	}
.leaflet-tooltip-bottom {
	margin-top: 6px;
}
.leaflet-tooltip-top {
	margin-top: -6px;
}
.leaflet-tooltip-bottom:before,
.leaflet-tooltip-top:before {
	left: 50%;
	margin-left: -6px;
	}
.leaflet-tooltip-top:before {
	bottom: 0;
	margin-bottom: -12px;
	border-top-color: #fff;
	}
.leaflet-tooltip-bottom:before {
	top: 0;
	margin-top: -12px;
	margin-left: -6px;
	border-bottom-color: #fff;
	}
.leaflet-tooltip-left {
	margin-left: -6px;
}
.leaflet-tooltip-right {
	margin-left: 6px;
}
.leaflet-tooltip-left:before,
.leaflet-tooltip-right:before {
	top: 50%;
	margin-top: -6px;
	}
.leaflet-tooltip-left:before {
	right: 0;
	margin-right: -12px;
	border-left-color: #fff;
	}
.leaflet-tooltip-right:before {
	left: 0;
	margin-left: -12px;
	border-right-color: #fff;
	}
@media print {
	.leaflet-control {
		-webkit-print-color-adjust: exact;
		print-color-adjust: exact;
		}
	}

/* Help Connection: navegación entre páginas PHP independientes */
.marca .logo { padding: 4px; }
.marca .logo img { display:block; width:34px; height:34px; object-fit:contain; }
.tabs a { color:inherit; text-decoration:none; display:flex; align-items:center; justify-content:center; gap:7px; padding:10px 14px; border-radius:10px; font:inherit; font-weight:650; }
.tabs a.seleccionado { background:var(--grad); color:#fff; }
body[data-page="chat"] .vista:not(#vChat),
body[data-page="mapa"] .vista:not(#vMapa),
body[data-page="personas"] .vista:not(#vPersonas),
body[data-page="guia"] .vista:not(#vGuia) { display:none !important; }
body[data-page="mapa"] #app > .panel > section:not(#vMapa),
body[data-page="personas"] #app > .panel > section:not(#vPersonas),
body[data-page="guia"] #app > .panel > section:not(#vGuia) { display:none !important; }
body[data-page="mapa"] #app > aside,
body[data-page="personas"] #app > aside,
body[data-page="guia"] #app > aside { display:none !important; }
body[data-page="avisos"] #app > .panel { display:none !important; }
body[data-page="avisos"] #app > aside { display:block !important; }
body[data-page="avisos"] #app { grid-template-columns:minmax(0,1fr); }
body[data-page="avisos"] #app > aside { max-width:none; }
@media (max-width: 850px) {
  .tabs a { flex:1; padding:9px 5px; font-size:.92rem; }
}

</style>
<style nonce="<?= e($nonce) ?>">
/* Paleta única: blanco, morado y azul (y sus tonos) */
:root{
  --blanco:#ffffff;
  --morado:#5b2bd1; --morado-osc:#2e1a78; --morado-suave:#f1ecff; --morado-borde:#d5c8fb;
  --azul:#1d55d6; --azul-osc:#0f2f86; --azul-suave:#eaf1ff; --azul-borde:#c3d6fb;
  --fondo:#f6f7ff; --panel:#ffffff; --panel2:#f6f7ff; --borde:#dadffa;
  --texto:#16164a; --suave:#4a4f8c; --acento:#5b2bd1; --enlace:#1d55d6;
  --grad:linear-gradient(135deg,#5b2bd1,#1d55d6);
  --sombra:0 10px 30px rgba(46,26,120,.10);
}
/* Modo ahorro de batería: mismos colores, fondo azul noche */
:root.noche{
  --morado-suave:#241c5e; --morado-borde:#4a3a9e; --azul-suave:#132a63; --azul-borde:#2c4c9c;
  --fondo:#0a0b26; --panel:#11133a; --panel2:#181b4b; --borde:#2d3272;
  --texto:#ffffff; --suave:#bcc4f5; --acento:#b9a6ff; --enlace:#9dbbff; --sombra:none;
}
*{box-sizing:border-box;margin:0;padding:0}
[hidden]{display:none!important}
body{background:var(--fondo);color:var(--texto);font:16px/1.55 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
a{color:var(--enlace)}
button,input,select,textarea{font:inherit;color:inherit}
input,select,textarea{width:100%;background:var(--panel);border:1px solid var(--borde);border-radius:12px;padding:11px 13px}
input::placeholder,textarea::placeholder{color:var(--suave);opacity:.75}
:focus-visible{outline:3px solid var(--enlace);outline-offset:2px}
button{cursor:pointer;border:1px solid var(--borde);background:var(--panel);border-radius:12px;padding:9px 14px;font-weight:700;display:inline-flex;align-items:center;justify-content:center;gap:7px}
button:hover{border-color:var(--acento)}
button:disabled{opacity:.55;cursor:default}
.btn-primario{background:var(--grad);border-color:transparent;color:#fff;font-weight:800}
label{display:block;font-size:.85rem;font-weight:700;color:var(--suave);margin-bottom:4px}
.ico{width:1.15em;height:1.15em;flex-shrink:0;fill:none;stroke:currentColor;stroke-width:2;stroke-linecap:round;stroke-linejoin:round}

header{display:flex;justify-content:space-between;align-items:center;gap:10px;padding:10px 20px;background:var(--panel);border-bottom:1px solid var(--borde);flex-wrap:wrap}
.marca{display:flex;align-items:center;gap:9px;font-weight:900;font-size:1.15rem;letter-spacing:-.02em;line-height:1.1}
.marca .logo{background:var(--grad);color:#fff;border-radius:11px;padding:7px;display:flex}
.marca b{color:var(--acento)}
.marca small{display:block;font-size:.68rem;font-weight:700;color:var(--suave);letter-spacing:.12em;text-transform:uppercase}
.estado{display:inline-flex;align-items:center;gap:8px;border:1px solid var(--azul-borde);background:var(--azul-suave);color:var(--enlace);border-radius:99px;padding:5px 12px;font-size:.8rem;font-weight:800}
.estado i{width:9px;height:9px;border-radius:50%;background:currentColor}
.estado.lento{border-style:dashed}
.estado.caido{background:var(--morado-osc);border-color:var(--morado-osc);color:#fff}
.derecha{display:flex;align-items:center;gap:8px;font-size:.84rem;color:var(--suave);flex-wrap:wrap}
.derecha button{padding:5px 10px;font-size:.82rem}
.demo{background:var(--morado-suave);color:var(--acento);text-align:center;font-size:.8rem;font-weight:700;padding:4px 12px}

/* Landing */
.landing{max-width:1100px;margin:0 auto;padding:36px 20px;display:grid;grid-template-columns:1.25fr .9fr;gap:36px;align-items:start}
.etiqueta-hero{display:inline-flex;align-items:center;gap:7px;color:var(--acento);background:var(--morado-suave);border-radius:99px;padding:5px 12px;font-weight:800;font-size:.76rem;letter-spacing:.08em;text-transform:uppercase}
h1{font-size:clamp(2.1rem,5.2vw,3.5rem);line-height:1.08;letter-spacing:-.035em;margin:14px 0 16px}
h1 span{color:var(--acento)}
.intro{color:var(--suave);font-size:1.12rem;max-width:54ch}
.metricas{display:grid;grid-template-columns:repeat(3,1fr);gap:10px;margin:24px 0}
.metrica{background:var(--panel);border:1px solid var(--borde);border-radius:16px;padding:14px;box-shadow:var(--sombra)}
.metrica strong{display:block;font-size:2rem;color:var(--enlace);line-height:1.15}
.metrica small{color:var(--suave);font-weight:600}
.pasos{list-style:none;display:grid;gap:10px}
.pasos li{display:flex;gap:10px;color:var(--suave)}
.pasos li .ico{color:var(--acento);margin-top:3px}
.pasos b{color:var(--texto)}
.tarjeta{background:var(--panel);border:1px solid var(--borde);border-top:6px solid var(--morado);border-radius:20px;padding:24px;box-shadow:var(--sombra)}
.tarjeta form{display:grid;gap:13px;margin-top:16px}
.nota{font-size:.82rem;color:var(--suave)}
.error{color:var(--acento);font-weight:700;font-size:.9rem}
.error:empty{display:none}
.publico{max-width:1100px;margin:0 auto;padding:0 20px 40px;display:grid;gap:18px}
.publico>section{background:var(--panel);border:1px solid var(--borde);border-radius:20px;padding:20px;box-shadow:var(--sombra)}

/* Plataforma */
body.en-app{height:100vh;height:100dvh;display:flex;flex-direction:column;overflow:hidden}
.seguridad{display:flex;align-items:center;gap:10px;flex-wrap:wrap;padding:10px 14px 0;max-width:1300px;width:100%;margin:0 auto}
.seguridad p{flex:1;min-width:200px;font-weight:700}
.seguridad p small{display:block;color:var(--suave);font-weight:600}
.btn-salvo{background:var(--azul);border-color:var(--azul);color:#fff}
.btn-sos{background:var(--morado-osc);border-color:var(--morado-osc);color:#fff;box-shadow:0 0 0 3px var(--morado-borde)}
.tabs{display:flex;gap:6px;padding:10px 14px 0;max-width:1300px;width:100%;margin:0 auto;overflow-x:auto;flex-shrink:0}
.tabs button{flex:1;white-space:nowrap}
.tabs button[aria-pressed="true"]{background:var(--grad);border-color:transparent;color:#fff}
.tabs .solo-movil{display:none}
.app{flex:1;min-height:0;display:grid;grid-template-columns:minmax(0,1fr) 380px;grid-template-rows:minmax(0,1fr);gap:14px;padding:10px 14px 14px;max-width:1300px;width:100%;margin:0 auto}
.panel{background:var(--panel);border:1px solid var(--borde);border-radius:18px;display:flex;flex-direction:column;min-height:0;overflow:hidden;box-shadow:var(--sombra)}
.vista{display:none;flex:1;flex-direction:column;min-height:0}
.vista.activo{display:flex}
.panel-titulo{display:flex;justify-content:space-between;align-items:center;gap:8px;padding:11px 14px;border-bottom:1px solid var(--borde);flex-wrap:wrap}
h2{font-size:1.05rem;line-height:1.3}
h3{font-size:.98rem;line-height:1.35}
.chips{display:flex;gap:6px;flex-wrap:wrap}
.chips button{padding:4px 11px;font-size:.8rem;border-radius:99px}
.chips button[aria-pressed="true"]{background:var(--morado);border-color:var(--morado);color:#fff}
.lista{flex:1;overflow-y:auto;padding:14px;display:flex;flex-direction:column;gap:10px;scrollbar-width:thin;scrollbar-color:var(--borde) transparent}
.lista>*{flex-shrink:0}
.msg{align-self:flex-start;max-width:min(85%,560px);background:var(--panel2);border:1px solid var(--borde);border-radius:16px 16px 16px 4px;padding:9px 13px;overflow-wrap:anywhere}
.msg.mio{align-self:flex-end;background:var(--morado-suave);border-color:var(--morado-borde);border-radius:16px 16px 4px 16px}
.msg.info{background:var(--azul-suave);border-color:var(--azul-borde)}
.msg.ayuda{background:var(--morado-osc);border-color:var(--morado-borde);border-width:2px;color:#fff}
.msg.ayuda .meta,.msg.ayuda .meta b{color:#fff}
.msg.pendiente{opacity:.65;border-style:dashed}
.meta{display:flex;gap:8px;flex-wrap:wrap;align-items:center;font-size:.76rem;color:var(--suave);margin-bottom:3px}
.meta b{color:var(--texto);font-size:.88rem}
.chip{font-weight:800;text-transform:uppercase;font-size:.66rem;border:1px solid currentColor;border-radius:99px;padding:0 8px}
.redactor{border-top:1px solid var(--borde);padding:10px;display:grid;gap:8px}
.urgencias{display:flex;gap:6px;border:0}
.urgencias label{margin:0;cursor:pointer}
.urgencias input{position:absolute;opacity:0;width:1px;height:1px}
.urgencias span{display:block;border:1px solid var(--borde);border-radius:99px;padding:3px 14px;font-weight:800}
.urgencias input:checked+span{background:var(--morado);border-color:var(--morado);color:#fff}
.urgencias input[value="info"]:checked+span{background:var(--azul);border-color:var(--azul)}
.urgencias input[value="ayuda"]:checked+span{background:var(--morado-osc);border-color:var(--morado-borde)}
.urgencias input:focus-visible+span{outline:3px solid var(--enlace)}
.fila{display:flex;gap:8px}
.fila input,.fila select{flex:1;min-width:0}
details{border-bottom:1px solid var(--borde);flex-shrink:0}
summary{cursor:pointer;padding:11px 14px;color:var(--acento);font-weight:800}
details form{display:grid;gap:8px;padding:0 14px 14px;max-height:42vh;overflow-y:auto}
.tarjetita{background:var(--panel2);border:1px solid var(--borde);border-left:5px solid var(--azul);border-radius:14px;padding:10px 12px;overflow-wrap:anywhere}
.tarjetita p{font-size:.9rem;color:var(--suave)}
.tarjetita.alerta,.tarjetita.necesidad,.tarjetita.necesita_ayuda{border-left-color:var(--morado)}
.tarjetita.alerta,.tarjetita.necesita_ayuda{background:var(--morado-suave)}
.tarjetita.resuelto{opacity:.55}
.tarjetita.resuelto h3{text-decoration:line-through}
.tarjetita button{margin-top:7px;padding:4px 11px;font-size:.8rem;color:var(--enlace)}

/* Mapa */
.mapa-cuerpo{display:grid;gap:10px;grid-template-columns:minmax(0,1fr)}
"/* El mapa. isolation evita que sus capas tapen avisos y menús */
.mapa{height:460px;width:100%;border:1px solid var(--azul-borde);border-radius:16px;isolation:isolate}
.app .mapa{height:max(300px,calc(100dvh - 400px))}
.leaflet-container{background:var(--azul-suave);font:inherit}
.leaflet-pane.leaflet-tile-pane{filter:grayscale(1) sepia(1) hue-rotate(190deg) saturate(1.5)}
.mapa.reales .leaflet-tile-pane{filter:none}
.noche .mapa:not(.reales) .leaflet-tile-pane{filter:grayscale(1) sepia(1) hue-rotate(190deg) saturate(1.5) brightness(.65)}
.leaflet-bar a,.leaflet-bar a:hover{background:var(--panel);color:var(--texto);border-color:var(--borde)}
.leaflet-container .leaflet-control-attribution{background:var(--panel);color:var(--suave);font-size:11px}
.leaflet-container .leaflet-control-attribution a{color:var(--enlace)}
.mapa.agregando,.mapa.agregando .leaflet-grab{cursor:crosshair}
.ciudad{white-space:nowrap;font-size:11px;font-weight:700;color:var(--suave);pointer-events:none}
.ciudad::before{content:'';display:inline-block;width:6px;height:6px;border-radius:50%;background:var(--morado);margin-right:4px}
.pin{display:flex;align-items:center;justify-content:center;width:100%;height:100%;border-radius:50%;background:var(--morado);border:3px solid #fff;box-shadow:0 2px 6px rgba(46,26,120,.45)}
.pin svg{width:70%;height:70%;fill:none;stroke:#fff;stroke-width:2.4;stroke-linecap:round;stroke-linejoin:round}
.pin.senal,.pin.agua{background:var(--azul)}
.pin.salud{background:#2e1a78}
.pin.sin-verificar{background:#fff;border:3px dashed var(--morado)}
.pin.sin-verificar svg{stroke:var(--morado)}
.pin.activo{outline:4px solid #2e1a78}
.leyenda .pin{width:20px;height:20px;border-width:1px}
.herramientas{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
.herramientas .nota{flex:1;min-width:160px}
.ubicador{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.ubicador label{margin:0}
.ubicador select{width:auto;flex:1;min-width:180px}
.cercanos{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:8px}
.cercanos button{display:block;text-align:left;font-weight:600}
.cercanos button b{display:block}
.cercanos small{display:block;color:var(--suave)}
.ficha{background:var(--azul-suave);border:1px solid var(--azul-borde);border-radius:14px;padding:12px;overflow-wrap:anywhere}
.ficha .herramientas{margin-top:8px}

/* Fotos */
.foto{display:block;width:230px;max-width:100%;height:160px;object-fit:cover;border-radius:12px;border:1px solid var(--borde);margin-top:6px;cursor:zoom-in;padding:0}
.adjunto{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.adjunto input{position:absolute;opacity:0;width:1px;height:1px}
.adjunto label{display:inline-flex;align-items:center;gap:6px;margin:0;cursor:pointer;border:1px solid var(--borde);border-radius:99px;padding:3px 12px;color:var(--enlace)}
.adjunto input:focus-visible+label{outline:3px solid var(--enlace)}
.adjunto img{width:48px;height:36px;object-fit:cover;border-radius:7px}
.adjunto button{padding:2px 10px;font-size:.8rem}
.redactor .barra{display:flex;gap:8px;flex-wrap:wrap;align-items:center;justify-content:space-between}
dialog.visor{width:auto;max-width:96vw;padding:10px;text-align:center}
.visor img{display:block;max-width:100%;max-height:78vh;margin:0 auto 8px;border-radius:10px}

/* Guía y diálogo */
.numeros{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:8px}
.numeros a{display:block;text-decoration:none;background:var(--azul-suave);border:1px solid var(--azul-borde);border-radius:14px;padding:10px 12px;color:var(--texto);font-size:.85rem;font-weight:700}
.numeros strong{display:block;font-size:1.45rem;color:var(--enlace)}
.guia{background:var(--panel2);border:1px solid var(--borde);border-radius:14px}
.guia ul{padding:0 16px 12px 34px;color:var(--suave)}
dialog{margin:auto;max-height:94vh;overflow-y:auto;width:min(440px,92vw);border:1px solid var(--borde);border-top:6px solid var(--morado);border-radius:18px;padding:20px;background:var(--panel);color:var(--texto)}
dialog::backdrop{background:rgba(15,16,60,.72)}
dialog form{display:grid;gap:11px;margin-top:12px}
.aviso{position:fixed;left:50%;bottom:84px;transform:translateX(-50%);background:var(--morado-osc);color:#fff;border:1px solid #fff;padding:10px 16px;border-radius:12px;font-weight:700;width:max-content;max-width:92vw;z-index:9}

@media (max-width:820px){
  .landing{grid-template-columns:1fr;padding:20px 14px;gap:22px}
  .landing .tarjeta{order:-1}
  .publico{padding:0 14px 28px}
  header{padding:6px 10px;gap:5px}
  .marca small,.derecha .quien{display:none}
  .marca .logo{padding:5px}
  .estado{order:3;width:100%;justify-content:center;padding:2px 8px;font-size:.72rem}
  .demo{font-size:.68rem;padding:2px 8px}
  .seguridad{padding:8px 8px 0;gap:6px}
  .seguridad p{flex-basis:100%;font-size:.82rem;line-height:1.3}
  .seguridad p small{display:none}
  .seguridad button{flex:1;padding:8px 6px;font-size:.88rem}
  .tabs{padding:8px 8px 0}
  .tabs{gap:4px}
  .tabs button{padding:7px 4px;font-size:.78rem}
  .app .panel-titulo{padding:7px 10px}
  .app .panel-titulo h2{font-size:.92rem}
  #vChat .panel-titulo h2{display:none}
  .redactor{padding:7px;gap:6px}
  .app .mapa{height:340px}
  .tabs .ico{display:none}
  .tabs .solo-movil{display:inline-flex}
  .app{grid-template-columns:minmax(0,1fr);padding:8px}
  .app>aside{display:none}
  .app.ver-tablon>aside{display:flex}
  .app.ver-tablon>div{display:none}
}
</style>
</head>
<body class="<?= $usuario ? 'en-app' : '' ?>">

<svg hidden xmlns="http://www.w3.org/2000/svg">
  <symbol id="i-escudo" viewBox="0 0 24 24"><path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.500-1-8-4-8-9V6z"/><path d="M8.500 12l2.500 2.500 4.500-5"/></symbol>
  <symbol id="i-senal" viewBox="0 0 24 24"><path d="M4 9a12 12 0 0 1 16 0M7 13a8 8 0 0 1 10 0M10 16.500a3.500 3.500 0 0 1 4 0M12 20h.01"/></symbol>
  <symbol id="i-sin-senal" viewBox="0 0 24 24"><path d="M3 3l18 18M8 8a6 6 0 0 0-2 2M16 8a6 6 0 0 1 2 2M12 20h.01"/></symbol>
  <symbol id="i-riesgo" viewBox="0 0 24 24"><path d="M12 3L22 20H2zM12 9v5M12 17h.01"/></symbol>
  <symbol id="i-chat" viewBox="0 0 24 24"><path d="M4 5h16v11H9l-5 4z"/></symbol>
  <symbol id="i-mapa" viewBox="0 0 24 24"><path d="M9 4L3 6v14l6-2 6 2 6-2V4l-6 2zM9 4v14M15 6v14"/></symbol>
  <symbol id="i-personas" viewBox="0 0 24 24"><circle cx="9" cy="8" r="3.500"/><path d="M3 20c0-3.500 2.500-6 6-6s6 2.500 6 6M16 5a3.500 3.500 0 0 1 0 6.500M18 14c2 .8 3 3 3 6"/></symbol>
  <symbol id="i-guia" viewBox="0 0 24 24"><path d="M5 4h11a3 3 0 0 1 3 3v13H8a3 3 0 0 1-3-3zM5 17a3 3 0 0 1 3-3h11"/></symbol>
  <symbol id="i-tablon" viewBox="0 0 24 24"><path d="M6 4h12v17H6zM9 9h6M9 13h6M9 17h3"/></symbol>
  <symbol id="i-alerta" viewBox="0 0 24 24"><path d="M12 4l9 16H3zM12 10v4M12 17h.01"/></symbol>
  <symbol id="i-camara" viewBox="0 0 24 24"><path d="M3 8h4l2-3h6l2 3h4v11H3z"/><circle cx="12" cy="13" r="3.500"/></symbol>
  <symbol id="i-bateria" viewBox="0 0 24 24"><path d="M3 8h15v8H3zM21 11v2M6 11v2M9 11v2"/></symbol>
</svg>

<header>
  <div class="marca"><span class="logo"><img src="logo.png" alt="Help Connection"></span><span>Help <b>Connection</b><small>El Salvador</small></span></div>
  <div class="estado lento" id="estado" role="status"><i></i><span id="estadoTexto">Buscando nodo…</span></div>
  <div class="derecha">
    <button type="button" id="noche" aria-pressed="false"><?= icono('bateria') ?> Ahorro</button>
<?php if ($usuario): ?>
    <span class="quien"><?= e($usuario['alias']) ?> · <?= e($usuario['comunidad']) ?> · <b id="enLinea">–</b> en línea</span>
<?php endif; ?>

<?php if ($usuario): ?>
    <button type="button" id="salir">Salir</button>
<?php endif; ?>
  </div>
</header>
<?php if (MODO_DEMO): ?>
<div class="demo">DEMOSTRACIÓN: personas, avisos y ubicaciones son ficticios.</div>
<?php endif; ?>

<?php
// ----- Bloques reutilizados en la portada y en la plataforma -----
ob_start();
?>
<div class="mapa-cuerpo">
  <div class="chips leyenda" id="capas">
    <button type="button" data-capa="segura" aria-pressed="true">Zonas seguras</button>
    <button type="button" data-capa="senal" aria-pressed="true">Con señal</button>
    <button type="button" data-capa="sin_senal" aria-pressed="true">Sin señal</button>
    <button type="button" data-capa="riesgo" aria-pressed="true">Zona de riesgo</button>
    <button type="button" data-capa="salud" aria-pressed="true">Salud</button>
    <button type="button" data-capa="agua" aria-pressed="true">Agua</button>
  </div>
  <div class="herramientas">
<?php if ($usuario): ?>
    <button type="button" class="btn-primario" id="agregar" aria-pressed="false">+ Agregar zona o punto</button>
<?php endif; ?>
    <p class="nota" id="modoMapa">Cargando mapa…</p>
  </div>
  <div class="mapa" id="mapa" role="region" aria-label="Mapa de El Salvador"></div>
  <p class="nota" id="ayudaMapa">Toca el mapa para marcar dónde estás. No se envía a nadie.</p>
  <div class="ubicador">
    <label for="aqui">Estoy en</label>
    <select id="aqui"><?= opcionesDepto($usuario['departamento'] ?? 'San Salvador') ?></select>
  </div>
  <div class="ficha" id="ficha" aria-live="polite">Toca un punto del mapa para ver sus detalles.</div>
  <h3>Lo más cercano a ti</h3>
  <div class="cercanos" id="cercanos"></div>
  <p class="nota">Distancias en línea recta, no son rutas. Los puntos con borde punteado los agregó un vecino y no están verificados: no aparecen en esta lista hasta que dos personas los confirmen.</p>
</div>
<?php $bloqueMapa = ob_get_clean(); ob_start(); ?>
<h2>Números de emergencia</h2>
<div class="numeros">
  <a href="tel:911"><strong>911</strong>Policía Nacional Civil</a>
  <a href="tel:913"><strong>913</strong>Bomberos</a>
  <a href="tel:132"><strong>132</strong>Emergencias médicas</a>
  <a href="tel:22810888"><strong>2281-0888</strong>Protección Civil</a>
  <a href="tel:22225155"><strong>2222-5155</strong>Cruz Roja Salvadoreña</a>
  <a href="tel:21330000"><strong>2133-0000</strong>Comandos de Salvamento</a>
</div>
<p class="nota">Las llamadas necesitan señal telefónica. Verifica estos números con fuentes oficiales.</p>
<?php $bloqueNumeros = ob_get_clean(); ?>

<?php if (!$usuario): ?>
<main>
  <div class="landing">
    <section>
      <div class="etiqueta-hero"><?= icono('escudo') ?> <?= e(NOMBRE_NODO) ?> · Red comunitaria</div>
      <h1>No estás solo.<br><span>Tu comunidad sigue conectada.</span></h1>
      <p class="intro">Aunque no haya Internet, aquí puedes avisar que estás a salvo, pedir ayuda y encontrar zonas seguras. Solo necesitas estar en el Wi-Fi del nodo.</p>
      <div class="metricas">
        <div class="metrica"><strong id="mLinea">–</strong><small>en línea</small></div>
        <div class="metrica"><strong id="mSalvo">–</strong><small>a salvo</small></div>
        <div class="metrica"><strong id="mReportes">–</strong><small>avisos activos</small></div>
      </div>
      <ul class="pasos">
        <li><?= icono('mapa') ?><span><b>Mapa de El Salvador</b> con zonas seguras, señal, salud y agua.</span></li>
        <li><?= icono('personas') ?><span><b>Encuentra a los tuyos:</b> mira quién avisó que está a salvo.</span></li>
        <li><?= icono('senal') ?><span><b>Resiste cortes:</b> tus mensajes esperan y se envían al volver la señal.</span></li>
      </ul>
    </section>
    <section class="tarjeta">
      <h2>Entrar a la red</h2>
      <p class="nota">Tres datos, sin contraseñas.</p>
      <form id="formEntrar">
        <div><label for="alias">Nombre o alias</label>
          <input id="alias" name="alias" maxlength="30" required autocomplete="nickname" placeholder="Ej. Marta R."></div>
        <div><label for="departamento">Departamento</label>
          <select id="departamento" name="departamento" required><option value="">Elige tu departamento</option><?= opcionesDepto() ?></select></div>
        <div><label for="comunidad">Colonia, cantón o comunidad</label>
          <input id="comunidad" name="comunidad" maxlength="40" required placeholder="Ej. Col. Las Flores"></div>
        <button class="btn-primario" type="submit">Conectarme ahora</button>
        <div class="error" id="errorEntrar" role="alert"></div>
        <p class="nota">Los nombres no se verifican y lo que publiques lo ve toda la red. No compartas datos sensibles.</p>
      </form>
    </section>
  </div>
  <div class="publico">
    <section><h2>Mapa de apoyo</h2><p class="nota">Puedes consultarlo sin registrarte. Para agregar lugares, entra a la red.</p><?= $bloqueMapa ?></section>
    <section><?= $bloqueNumeros ?></section>
  </div>
</main>
<?php else: ?>
<div class="seguridad">
  <p><span id="miEstado">¿Cómo estás? Avisa a tu comunidad.</span><small>Respira. Un paso a la vez: primero tu seguridad.</small></p>
  <button type="button" class="btn-salvo" id="btnSalvo"><?= icono('escudo') ?> Estoy a salvo</button>
  <button type="button" class="btn-sos" id="btnSos"><?= icono('alerta') ?> Necesito ayuda</button>
</div>
<nav class="tabs">
  <a href="chat.php" class="<?= $pagina === 'chat' ? 'seleccionado' : '' ?>"><?= icono('chat') ?> Chat</a>
  <a href="mapa.php" class="<?= $pagina === 'mapa' ? 'seleccionado' : '' ?>"><?= icono('mapa') ?> Mapa</a>
  <a href="personas.php" class="<?= $pagina === 'personas' ? 'seleccionado' : '' ?>"><?= icono('personas') ?> Personas</a>
  <a href="guia.php" class="<?= $pagina === 'guia' ? 'seleccionado' : '' ?>"><?= icono('guia') ?> Guía</a>
  <a href="avisos.php" class="solo-movil <?= $pagina === 'avisos' ? 'seleccionado' : '' ?>"><span>Avisos (<span id="numActivos">0</span>)</span></a>
</nav>
<main class="app" id="app">
  <div class="panel">
    <section class="vista activo" id="vChat">
      <div class="panel-titulo">
        <h2>Chat comunitario</h2>
        <label class="selector-canal" for="canalChat">Canal
          <select id="canalChat" aria-label="Seleccionar canal de chat">
            <option value="general">General</option><option value="ayuda">Ayuda</option><option value="info">Información</option>
            <?php foreach (DEPARTAMENTOS as $d): ?><option value="<?= e($d) ?>"><?= e($d) ?></option><?php endforeach; ?>
          </select>
        </label>
        <div class="chips" id="filtros">
          <button type="button" data-f="todos" aria-pressed="true">Todos</button>
          <button type="button" data-f="ayuda" aria-pressed="false">Ayuda</button>
          <button type="button" data-f="info" aria-pressed="false">Info</button>
          <button type="button" data-f="normal" aria-pressed="false">Normal</button>
        </div>
      </div>
      <div class="lista" id="chat" aria-live="polite"></div>
      <form class="redactor" id="formMensaje">
        <div class="barra">
          <fieldset class="urgencias" aria-label="Urgencia">
            <label><input type="radio" name="urgencia" value="normal" checked><span>Normal</span></label>
            <label><input type="radio" name="urgencia" value="ayuda"><span>Ayuda</span></label>
            <label><input type="radio" name="urgencia" value="info"><span>Info</span></label>
          </fieldset>
          <?= selectorFoto('fotoChat') ?>
        </div>
        <div class="fila">
          <input id="texto" maxlength="500" placeholder="Escribe… usa @ para mencionar a alguien" aria-label="Mensaje" autocomplete="off" list="menciones">
          <datalist id="menciones"></datalist>
          <button class="btn-primario" type="submit">Enviar</button>
        </div>
        <p class="nota">Puedes mencionar a una persona escribiendo @ seguido de su alias.</p>
      </form>
    </section>
    <section class="vista" id="vMapa">
      <div class="panel-titulo"><h2>Mapa de apoyo · El Salvador</h2></div>
      <div class="lista"><?= $bloqueMapa ?></div>
    </section>
    <section class="vista" id="vPersonas">
      <div class="panel-titulo"><h2>¿Quién está a salvo?</h2></div>
      <div class="redactor"><input id="buscar" maxlength="40" placeholder="Buscar por nombre, comunidad o departamento" aria-label="Buscar persona"></div>
      <div class="lista" id="personas"></div>
    </section>
    <section class="vista" id="vGuia">
      <div class="panel-titulo"><h2>Guía de actuación</h2></div>
      <div class="lista">
        <?= $bloqueNumeros ?>
        <details class="guia" open><summary>Sismo</summary><ul>
          <li>Durante: agáchate, cúbrete y sujétate. Aléjate de ventanas.</li>
          <li>Después: sal con cuidado, revisa heridas y espera réplicas.</li>
          <li>En la costa: si el sismo es fuerte o largo, sube a terreno alto.</li></ul></details>
        <details class="guia"><summary>Inundación</summary><ul>
          <li>Sube a un lugar alto antes de que el agua avance.</li>
          <li>No cruces ríos ni calles inundadas.</li>
          <li>Hierve o desinfecta el agua antes de beberla.</li></ul></details>
        <details class="guia"><summary>Erupción y ceniza</summary><ul>
          <li>Cubre nariz y boca y protege tus ojos.</li>
          <li>Cierra puertas y ventanas, y tapa los depósitos de agua.</li>
          <li>Sigue las órdenes de evacuación.</li></ul></details>
        <details class="guia"><summary>Derrumbe</summary><ul>
          <li>Aléjate de laderas con grietas o tierra que se mueve.</li>
          <li>No regreses hasta que las autoridades lo indiquen.</li></ul></details>
        <details class="guia"><summary>Para mantener la calma</summary><ul>
          <li>Inhala en 4 segundos, sostén 4 y exhala en 6. Repite 5 veces.</li>
          <li>Habla con alguien de confianza y acompaña a niñas, niños y personas mayores.</li></ul></details>
      </div>
    </section>
  </div>

  <aside class="panel">
    <div class="panel-titulo"><h2>Tablón de alertas y recursos</h2></div>
    <details id="nuevoReporte">
      <summary>+ Publicar aviso</summary>
      <form id="formReporte">
        <select name="tipo" aria-label="Tipo de aviso">
          <option value="alerta">Alerta</option>
          <option value="recurso">Recurso disponible</option>
          <option value="necesidad">Necesidad</option>
          <option value="via">Estado de vía</option>
        </select>
        <input name="titulo" maxlength="100" required placeholder="Título breve" aria-label="Título">
        <textarea name="detalle" maxlength="300" rows="2" placeholder="Detalle (opcional)" aria-label="Detalle"></textarea>
        <select name="departamento" aria-label="Departamento"><?= opcionesDepto($usuario['departamento']) ?></select>
        <input name="zona" maxlength="40" required value="<?= e($usuario['comunidad']) ?>" aria-label="Lugar">
        <?= selectorFoto('fotoReporte') ?>
        <button class="btn-primario" type="submit">Publicar</button>
      </form>
    </details>
    <div class="lista" id="reportes"></div>
  </aside>
</main>

<dialog id="dlgAvisoChat" aria-labelledby="avisoChatTitulo">
  <h2 id="avisoChatTitulo">Chat privado del aviso</h2>
  <p class="nota">Este espacio es para coordinar únicamente sobre este aviso.</p>
  <div id="avisoChatMensajes" class="lista" style="max-height:42vh;min-height:120px"></div>
  <form id="formAvisoChat"><input id="avisoChatTexto" maxlength="500" required placeholder="Escribe un mensaje…"><button class="btn-primario" type="submit">Enviar</button><button type="button" id="cerrarAvisoChat">Cerrar</button></form>
</dialog>

<dialog id="dlgSos" aria-labelledby="sosTitulo">
  <h2 id="sosTitulo">Vamos a pedir ayuda</h2>
  <p class="nota">Esto avisa a las personas de la red. <b>No llama a los cuerpos de socorro.</b> Si tienes señal, llama al <a href="tel:911">911</a>.</p>
  <form id="formSos">
    <div><label for="sosTipo">¿Qué pasa?</label>
      <select id="sosTipo"><option>Persona herida o enferma</option><option>Persona atrapada</option><option>Necesito evacuar</option><option>Falta agua o comida</option><option>Otra emergencia</option></select></div>
    <div><label for="sosLugar">¿Dónde estás? (punto de referencia)</label>
      <input id="sosLugar" maxlength="100" required placeholder="Ej. Frente a la cancha"></div>
    <button class="btn-sos" type="submit">Enviar pedido de ayuda</button>
    <button type="button" id="sosCancelar">Cancelar</button>
  </form>
</dialog>

<dialog id="dlgLugar" aria-labelledby="lugarTitulo">
  <h2 id="lugarTitulo">Agregar un lugar</h2>
  <p class="nota">Se mostrará como <b>sin verificar</b>. Agrega solo lugares que conozcas y que puedan recibir personas.</p>
  <form id="formLugar">
    <select name="tipo" aria-label="Tipo de lugar">
      <option value="segura">Refugio o zona segura</option><option value="senal">Punto con señal</option><option value="sin_senal">Zona sin señal</option>
      <option value="riesgo">Zona de riesgo</option><option value="salud">Atención de salud</option><option value="agua">Agua</option>
    </select>
    <input name="nombre" maxlength="80" required placeholder="Nombre del lugar" aria-label="Nombre">
    <textarea name="detalle" maxlength="200" rows="3" required placeholder="Describe el riesgo o agrega referencias, capacidad, horario…" aria-label="Detalle"></textarea>
    <?= selectorFoto('fotoLugar') ?>
    <p class="nota">La foto del lugar será visible para cualquiera en la red. Evita mostrar rostros sin permiso.</p>
    <button class="btn-primario" type="submit">Publicar en el mapa</button>
    <button type="button" id="lugarCancelar">Cancelar</button>
  </form>
</dialog>
<?php endif; ?>

<dialog class="visor" id="visor" aria-label="Foto ampliada">
  <img id="visorImg" alt="Foto enviada por la comunidad">
  <button type="button" id="visorCerrar">Cerrar</button>
</dialog>

<div class="aviso" id="aviso" role="alert" hidden></div>

<script nonce="<?= e($nonce) ?>">
/*! Leaflet 1.9.4 · (c) 2010-2023 Volodymyr Agafonkin, (c) 2010-2011 CloudMade. All rights reserved.
 *  BSD-2-Clause. Redistribution and use in source and binary forms, with or without modification, are permitted
 *  provided that the above copyright notice, this list of conditions and the following disclaimer are retained.
 *  THIS SOFTWARE IS PROVIDED BY THE COPYRIGHT HOLDERS AND CONTRIBUTORS "AS IS" AND ANY EXPRESS OR IMPLIED
 *  WARRANTIES ARE DISCLAIMED. IN NO EVENT SHALL THE COPYRIGHT HOLDER OR CONTRIBUTORS BE LIABLE FOR ANY DAMAGES. */
!function(t,e){"object"==typeof exports&&"undefined"!=typeof module?e(exports):"function"==typeof define&&define.amd?define(["exports"],e):e((t="undefined"!=typeof globalThis?globalThis:t||self).leaflet={})}(this,function(t){"use strict";function l(t){for(var e,i,n=1,o=arguments.length;n<o;n++)for(e in i=arguments[n])t[e]=i[e];return t}var R=Object.create||function(t){return N.prototype=t,new N};function N(){}function a(t,e){var i,n=Array.prototype.slice;return t.bind?t.bind.apply(t,n.call(arguments,1)):(i=n.call(arguments,2),function(){return t.apply(e,i.length?i.concat(n.call(arguments)):arguments)})}var D=0;function h(t){return"_leaflet_id"in t||(t._leaflet_id=++D),t._leaflet_id}function j(t,e,i){var n,o,s=function(){n=!1,o&&(r.apply(i,o),o=!1)},r=function(){n?o=arguments:(t.apply(i,arguments),setTimeout(s,e),n=!0)};return r}function H(t,e,i){var n=e[1],e=e[0],o=n-e;return t===n&&i?t:((t-e)%o+o)%o+e}function u(){return!1}function i(t,e){return!1===e?t:(e=Math.pow(10,void 0===e?6:e),Math.round(t*e)/e)}function W(t){return t.trim?t.trim():t.replace(/^\s+|\s+$/g,"")}function F(t){return W(t).split(/\s+/)}function c(t,e){for(var i in Object.prototype.hasOwnProperty.call(t,"options")||(t.options=t.options?R(t.options):{}),e)t.options[i]=e[i];return t.options}function U(t,e,i){var n,o=[];for(n in t)o.push(encodeURIComponent(i?n.toUpperCase():n)+"="+encodeURIComponent(t[n]));return(e&&-1!==e.indexOf("?")?"&":"?")+o.join("&")}var V=/\{ *([\w_ -]+) *\}/g;function q(t,i){return t.replace(V,function(t,e){e=i[e];if(void 0===e)throw new Error("No value provided for variable "+t);return e="function"==typeof e?e(i):e})}var d=Array.isArray||function(t){return"[object Array]"===Object.prototype.toString.call(t)};function G(t,e){for(var i=0;i<t.length;i++)if(t[i]===e)return i;return-1}var K="data:image/gif;base64,R0lGODlhAQABAAD/ACwAAAAAAQABAAACADs=";function Y(t){return window["webkit"+t]||window["moz"+t]||window["ms"+t]}var X=0;function J(t){var e=+new Date,i=Math.max(0,16-(e-X));return X=e+i,window.setTimeout(t,i)}var $=window.requestAnimationFrame||Y("RequestAnimationFrame")||J,Q=window.cancelAnimationFrame||Y("CancelAnimationFrame")||Y("CancelRequestAnimationFrame")||function(t){window.clearTimeout(t)};function x(t,e,i){if(!i||$!==J)return $.call(window,a(t,e));t.call(e)}function r(t){t&&Q.call(window,t)}var tt={__proto__:null,extend:l,create:R,bind:a,get lastId(){return D},stamp:h,throttle:j,wrapNum:H,falseFn:u,formatNum:i,trim:W,splitWords:F,setOptions:c,getParamString:U,template:q,isArray:d,indexOf:G,emptyImageUrl:K,requestFn:$,cancelFn:Q,requestAnimFrame:x,cancelAnimFrame:r};function et(){}et.extend=function(t){function e(){c(this),this.initialize&&this.initialize.apply(this,arguments),this.callInitHooks()}var i,n=e.__super__=this.prototype,o=R(n);for(i in(o.constructor=e).prototype=o,this)Object.prototype.hasOwnProperty.call(this,i)&&"prototype"!==i&&"__super__"!==i&&(e[i]=this[i]);if(t.statics&&l(e,t.statics),t.includes){var s=t.includes;if("undefined"!=typeof L&&L&&L.Mixin){s=d(s)?s:[s];for(var r=0;r<s.length;r++)s[r]===L.Mixin.Events&&console.warn("Deprecated include of L.Mixin.Events: this property will be removed in future releases, please inherit from L.Evented instead.",(new Error).stack)}l.apply(null,[o].concat(t.includes))}return l(o,t),delete o.statics,delete o.includes,o.options&&(o.options=n.options?R(n.options):{},l(o.options,t.options)),o._initHooks=[],o.callInitHooks=function(){if(!this._initHooksCalled){n.callInitHooks&&n.callInitHooks.call(this),this._initHooksCalled=!0;for(var t=0,e=o._initHooks.length;t<e;t++)o._initHooks[t].call(this)}},e},et.include=function(t){var e=this.prototype.options;return l(this.prototype,t),t.options&&(this.prototype.options=e,this.mergeOptions(t.options)),this},et.mergeOptions=function(t){return l(this.prototype.options,t),this},et.addInitHook=function(t){var e=Array.prototype.slice.call(arguments,1),i="function"==typeof t?t:function(){this[t].apply(this,e)};return this.prototype._initHooks=this.prototype._initHooks||[],this.prototype._initHooks.push(i),this};var e={on:function(t,e,i){if("object"==typeof t)for(var n in t)this._on(n,t[n],e);else for(var o=0,s=(t=F(t)).length;o<s;o++)this._on(t[o],e,i);return this},off:function(t,e,i){if(arguments.length)if("object"==typeof t)for(var n in t)this._off(n,t[n],e);else{t=F(t);for(var o=1===arguments.length,s=0,r=t.length;s<r;s++)o?this._off(t[s]):this._off(t[s],e,i)}else delete this._events;return this},_on:function(t,e,i,n){"function"!=typeof e?console.warn("wrong listener type: "+typeof e):!1===this._listens(t,e,i)&&(e={fn:e,ctx:i=i===this?void 0:i},n&&(e.once=!0),this._events=this._events||{},this._events[t]=this._events[t]||[],this._events[t].push(e))},_off:function(t,e,i){var n,o,s;if(this._events&&(n=this._events[t]))if(1===arguments.length){if(this._firingCount)for(o=0,s=n.length;o<s;o++)n[o].fn=u;delete this._events[t]}else"function"!=typeof e?console.warn("wrong listener type: "+typeof e):!1!==(e=this._listens(t,e,i))&&(i=n[e],this._firingCount&&(i.fn=u,this._events[t]=n=n.slice()),n.splice(e,1))},fire:function(t,e,i){if(this.listens(t,i)){var n=l({},e,{type:t,target:this,sourceTarget:e&&e.sourceTarget||this});if(this._events){var o=this._events[t];if(o){this._firingCount=this._firingCount+1||1;for(var s=0,r=o.length;s<r;s++){var a=o[s],h=a.fn;a.once&&this.off(t,h,a.ctx),h.call(a.ctx||this,n)}this._firingCount--}}i&&this._propagateEvent(n)}return this},listens:function(t,e,i,n){"string"!=typeof t&&console.warn('"string" type argument expected');var o=e,s=("function"!=typeof e&&(n=!!e,i=o=void 0),this._events&&this._events[t]);if(s&&s.length&&!1!==this._listens(t,o,i))return!0;if(n)for(var r in this._eventParents)if(this._eventParents[r].listens(t,e,i,n))return!0;return!1},_listens:function(t,e,i){if(this._events){var n=this._events[t]||[];if(!e)return!!n.length;i===this&&(i=void 0);for(var o=0,s=n.length;o<s;o++)if(n[o].fn===e&&n[o].ctx===i)return o}return!1},once:function(t,e,i){if("object"==typeof t)for(var n in t)this._on(n,t[n],e,!0);else for(var o=0,s=(t=F(t)).length;o<s;o++)this._on(t[o],e,i,!0);return this},addEventParent:function(t){return this._eventParents=this._eventParents||{},this._eventParents[h(t)]=t,this},removeEventParent:function(t){return this._eventParents&&delete this._eventParents[h(t)],this},_propagateEvent:function(t){for(var e in this._eventParents)this._eventParents[e].fire(t.type,l({layer:t.target,propagatedFrom:t.target},t),!0)}},it=(e.addEventListener=e.on,e.removeEventListener=e.clearAllEventListeners=e.off,e.addOneTimeEventListener=e.once,e.fireEvent=e.fire,e.hasEventListeners=e.listens,et.extend(e));function p(t,e,i){this.x=i?Math.round(t):t,this.y=i?Math.round(e):e}var nt=Math.trunc||function(t){return 0<t?Math.floor(t):Math.ceil(t)};function m(t,e,i){return t instanceof p?t:d(t)?new p(t[0],t[1]):null==t?t:"object"==typeof t&&"x"in t&&"y"in t?new p(t.x,t.y):new p(t,e,i)}function f(t,e){if(t)for(var i=e?[t,e]:t,n=0,o=i.length;n<o;n++)this.extend(i[n])}function _(t,e){return!t||t instanceof f?t:new f(t,e)}function s(t,e){if(t)for(var i=e?[t,e]:t,n=0,o=i.length;n<o;n++)this.extend(i[n])}function g(t,e){return t instanceof s?t:new s(t,e)}function v(t,e,i){if(isNaN(t)||isNaN(e))throw new Error("Invalid LatLng object: ("+t+", "+e+")");this.lat=+t,this.lng=+e,void 0!==i&&(this.alt=+i)}function w(t,e,i){return t instanceof v?t:d(t)&&"object"!=typeof t[0]?3===t.length?new v(t[0],t[1],t[2]):2===t.length?new v(t[0],t[1]):null:null==t?t:"object"==typeof t&&"lat"in t?new v(t.lat,"lng"in t?t.lng:t.lon,t.alt):void 0===e?null:new v(t,e,i)}p.prototype={clone:function(){return new p(this.x,this.y)},add:function(t){return this.clone()._add(m(t))},_add:function(t){return this.x+=t.x,this.y+=t.y,this},subtract:function(t){return this.clone()._subtract(m(t))},_subtract:function(t){return this.x-=t.x,this.y-=t.y,this},divideBy:function(t){return this.clone()._divideBy(t)},_divideBy:function(t){return this.x/=t,this.y/=t,this},multiplyBy:function(t){return this.clone()._multiplyBy(t)},_multiplyBy:function(t){return this.x*=t,this.y*=t,this},scaleBy:function(t){return new p(this.x*t.x,this.y*t.y)},unscaleBy:function(t){return new p(this.x/t.x,this.y/t.y)},round:function(){return this.clone()._round()},_round:function(){return this.x=Math.round(this.x),this.y=Math.round(this.y),this},floor:function(){return this.clone()._floor()},_floor:function(){return this.x=Math.floor(this.x),this.y=Math.floor(this.y),this},ceil:function(){return this.clone()._ceil()},_ceil:function(){return this.x=Math.ceil(this.x),this.y=Math.ceil(this.y),this},trunc:function(){return this.clone()._trunc()},_trunc:function(){return this.x=nt(this.x),this.y=nt(this.y),this},distanceTo:function(t){var e=(t=m(t)).x-this.x,t=t.y-this.y;return Math.sqrt(e*e+t*t)},equals:function(t){return(t=m(t)).x===this.x&&t.y===this.y},contains:function(t){return t=m(t),Math.abs(t.x)<=Math.abs(this.x)&&Math.abs(t.y)<=Math.abs(this.y)},toString:function(){return"Point("+i(this.x)+", "+i(this.y)+")"}},f.prototype={extend:function(t){var e,i;if(t){if(t instanceof p||"number"==typeof t[0]||"x"in t)e=i=m(t);else if(e=(t=_(t)).min,i=t.max,!e||!i)return this;this.min||this.max?(this.min.x=Math.min(e.x,this.min.x),this.max.x=Math.max(i.x,this.max.x),this.min.y=Math.min(e.y,this.min.y),this.max.y=Math.max(i.y,this.max.y)):(this.min=e.clone(),this.max=i.clone())}return this},getCenter:function(t){return m((this.min.x+this.max.x)/2,(this.min.y+this.max.y)/2,t)},getBottomLeft:function(){return m(this.min.x,this.max.y)},getTopRight:function(){return m(this.max.x,this.min.y)},getTopLeft:function(){return this.min},getBottomRight:function(){return this.max},getSize:function(){return this.max.subtract(this.min)},contains:function(t){var e,i;return(t=("number"==typeof t[0]||t instanceof p?m:_)(t))instanceof f?(e=t.min,i=t.max):e=i=t,e.x>=this.min.x&&i.x<=this.max.x&&e.y>=this.min.y&&i.y<=this.max.y},intersects:function(t){t=_(t);var e=this.min,i=this.max,n=t.min,t=t.max,o=t.x>=e.x&&n.x<=i.x,t=t.y>=e.y&&n.y<=i.y;return o&&t},overlaps:function(t){t=_(t);var e=this.min,i=this.max,n=t.min,t=t.max,o=t.x>e.x&&n.x<i.x,t=t.y>e.y&&n.y<i.y;return o&&t},isValid:function(){return!(!this.min||!this.max)},pad:function(t){var e=this.min,i=this.max,n=Math.abs(e.x-i.x)*t,t=Math.abs(e.y-i.y)*t;return _(m(e.x-n,e.y-t),m(i.x+n,i.y+t))},equals:function(t){return!!t&&(t=_(t),this.min.equals(t.getTopLeft())&&this.max.equals(t.getBottomRight()))}},s.prototype={extend:function(t){var e,i,n=this._southWest,o=this._northEast;if(t instanceof v)i=e=t;else{if(!(t instanceof s))return t?this.extend(w(t)||g(t)):this;if(e=t._southWest,i=t._northEast,!e||!i)return this}return n||o?(n.lat=Math.min(e.lat,n.lat),n.lng=Math.min(e.lng,n.lng),o.lat=Math.max(i.lat,o.lat),o.lng=Math.max(i.lng,o.lng)):(this._southWest=new v(e.lat,e.lng),this._northEast=new v(i.lat,i.lng)),this},pad:function(t){var e=this._southWest,i=this._northEast,n=Math.abs(e.lat-i.lat)*t,t=Math.abs(e.lng-i.lng)*t;return new s(new v(e.lat-n,e.lng-t),new v(i.lat+n,i.lng+t))},getCenter:function(){return new v((this._southWest.lat+this._northEast.lat)/2,(this._southWest.lng+this._northEast.lng)/2)},getSouthWest:function(){return this._southWest},getNorthEast:function(){return this._northEast},getNorthWest:function(){return new v(this.getNorth(),this.getWest())},getSouthEast:function(){return new v(this.getSouth(),this.getEast())},getWest:function(){return this._southWest.lng},getSouth:function(){return this._southWest.lat},getEast:function(){return this._northEast.lng},getNorth:function(){return this._northEast.lat},contains:function(t){t=("number"==typeof t[0]||t instanceof v||"lat"in t?w:g)(t);var e,i,n=this._southWest,o=this._northEast;return t instanceof s?(e=t.getSouthWest(),i=t.getNorthEast()):e=i=t,e.lat>=n.lat&&i.lat<=o.lat&&e.lng>=n.lng&&i.lng<=o.lng},intersects:function(t){t=g(t);var e=this._southWest,i=this._northEast,n=t.getSouthWest(),t=t.getNorthEast(),o=t.lat>=e.lat&&n.lat<=i.lat,t=t.lng>=e.lng&&n.lng<=i.lng;return o&&t},overlaps:function(t){t=g(t);var e=this._southWest,i=this._northEast,n=t.getSouthWest(),t=t.getNorthEast(),o=t.lat>e.lat&&n.lat<i.lat,t=t.lng>e.lng&&n.lng<i.lng;return o&&t},toBBoxString:function(){return[this.getWest(),this.getSouth(),this.getEast(),this.getNorth()].join(",")},equals:function(t,e){return!!t&&(t=g(t),this._southWest.equals(t.getSouthWest(),e)&&this._northEast.equals(t.getNorthEast(),e))},isValid:function(){return!(!this._southWest||!this._northEast)}};var ot={latLngToPoint:function(t,e){t=this.projection.project(t),e=this.scale(e);return this.transformation._transform(t,e)},pointToLatLng:function(t,e){e=this.scale(e),t=this.transformation.untransform(t,e);return this.projection.unproject(t)},project:function(t){return this.projection.project(t)},unproject:function(t){return this.projection.unproject(t)},scale:function(t){return 256*Math.pow(2,t)},zoom:function(t){return Math.log(t/256)/Math.LN2},getProjectedBounds:function(t){var e;return this.infinite?null:(e=this.projection.bounds,t=this.scale(t),new f(this.transformation.transform(e.min,t),this.transformation.transform(e.max,t)))},infinite:!(v.prototype={equals:function(t,e){return!!t&&(t=w(t),Math.max(Math.abs(this.lat-t.lat),Math.abs(this.lng-t.lng))<=(void 0===e?1e-9:e))},toString:function(t){return"LatLng("+i(this.lat,t)+", "+i(this.lng,t)+")"},distanceTo:function(t){return st.distance(this,w(t))},wrap:function(){return st.wrapLatLng(this)},toBounds:function(t){var t=180*t/40075017,e=t/Math.cos(Math.PI/180*this.lat);return g([this.lat-t,this.lng-e],[this.lat+t,this.lng+e])},clone:function(){return new v(this.lat,this.lng,this.alt)}}),wrapLatLng:function(t){var e=this.wrapLng?H(t.lng,this.wrapLng,!0):t.lng;return new v(this.wrapLat?H(t.lat,this.wrapLat,!0):t.lat,e,t.alt)},wrapLatLngBounds:function(t){var e=t.getCenter(),i=this.wrapLatLng(e),n=e.lat-i.lat,e=e.lng-i.lng;return 0==n&&0==e?t:(i=t.getSouthWest(),t=t.getNorthEast(),new s(new v(i.lat-n,i.lng-e),new v(t.lat-n,t.lng-e)))}},st=l({},ot,{wrapLng:[-180,180],R:6371e3,distance:function(t,e){var i=Math.PI/180,n=t.lat*i,o=e.lat*i,s=Math.sin((e.lat-t.lat)*i/2),e=Math.sin((e.lng-t.lng)*i/2),t=s*s+Math.cos(n)*Math.cos(o)*e*e,i=2*Math.atan2(Math.sqrt(t),Math.sqrt(1-t));return this.R*i}}),rt=6378137,rt={R:rt,MAX_LATITUDE:85.0511287798,project:function(t){var e=Math.PI/180,i=this.MAX_LATITUDE,i=Math.max(Math.min(i,t.lat),-i),i=Math.sin(i*e);return new p(this.R*t.lng*e,this.R*Math.log((1+i)/(1-i))/2)},unproject:function(t){var e=180/Math.PI;return new v((2*Math.atan(Math.exp(t.y/this.R))-Math.PI/2)*e,t.x*e/this.R)},bounds:new f([-(rt=rt*Math.PI),-rt],[rt,rt])};function at(t,e,i,n){d(t)?(this._a=t[0],this._b=t[1],this._c=t[2],this._d=t[3]):(this._a=t,this._b=e,this._c=i,this._d=n)}function ht(t,e,i,n){return new at(t,e,i,n)}at.prototype={transform:function(t,e){return this._transform(t.clone(),e)},_transform:function(t,e){return t.x=(e=e||1)*(this._a*t.x+this._b),t.y=e*(this._c*t.y+this._d),t},untransform:function(t,e){return new p((t.x/(e=e||1)-this._b)/this._a,(t.y/e-this._d)/this._c)}};var lt=l({},st,{code:"EPSG:3857",projection:rt,transformation:ht(lt=.5/(Math.PI*rt.R),.5,-lt,.5)}),ut=l({},lt,{code:"EPSG:900913"});function ct(t){return document.createElementNS("http://www.w3.org/2000/svg",t)}function dt(t,e){for(var i,n,o,s,r="",a=0,h=t.length;a<h;a++){for(i=0,n=(o=t[a]).length;i<n;i++)r+=(i?"L":"M")+(s=o[i]).x+" "+s.y;r+=e?b.svg?"z":"x":""}return r||"M0 0"}var _t=document.documentElement.style,pt="ActiveXObject"in window,mt=pt&&!document.addEventListener,n="msLaunchUri"in navigator&&!("documentMode"in document),ft=y("webkit"),gt=y("android"),vt=y("android 2")||y("android 3"),yt=parseInt(/WebKit\/([0-9]+)|$/.exec(navigator.userAgent)[1],10),yt=gt&&y("Google")&&yt<537&&!("AudioNode"in window),xt=!!window.opera,wt=!n&&y("chrome"),bt=y("gecko")&&!ft&&!xt&&!pt,Pt=!wt&&y("safari"),Lt=y("phantom"),o="OTransition"in _t,Tt=0===navigator.platform.indexOf("Win"),Mt=pt&&"transition"in _t,zt="WebKitCSSMatrix"in window&&"m11"in new window.WebKitCSSMatrix&&!vt,_t="MozPerspective"in _t,Ct=!window.L_DISABLE_3D&&(Mt||zt||_t)&&!o&&!Lt,Zt="undefined"!=typeof orientation||y("mobile"),St=Zt&&ft,Et=Zt&&zt,kt=!window.PointerEvent&&window.MSPointerEvent,Ot=!(!window.PointerEvent&&!kt),At="ontouchstart"in window||!!window.TouchEvent,Bt=!window.L_NO_TOUCH&&(At||Ot),It=Zt&&xt,Rt=Zt&&bt,Nt=1<(window.devicePixelRatio||window.screen.deviceXDPI/window.screen.logicalXDPI),Dt=function(){var t=!1;try{var e=Object.defineProperty({},"passive",{get:function(){t=!0}});window.addEventListener("testPassiveEventSupport",u,e),window.removeEventListener("testPassiveEventSupport",u,e)}catch(t){}return t}(),jt=!!document.createElement("canvas").getContext,Ht=!(!document.createElementNS||!ct("svg").createSVGRect),Wt=!!Ht&&((Wt=document.createElement("div")).innerHTML="<svg/>","http://www.w3.org/2000/svg"===(Wt.firstChild&&Wt.firstChild.namespaceURI));function y(t){return 0<=navigator.userAgent.toLowerCase().indexOf(t)}var b={ie:pt,ielt9:mt,edge:n,webkit:ft,android:gt,android23:vt,androidStock:yt,opera:xt,chrome:wt,gecko:bt,safari:Pt,phantom:Lt,opera12:o,win:Tt,ie3d:Mt,webkit3d:zt,gecko3d:_t,any3d:Ct,mobile:Zt,mobileWebkit:St,mobileWebkit3d:Et,msPointer:kt,pointer:Ot,touch:Bt,touchNative:At,mobileOpera:It,mobileGecko:Rt,retina:Nt,passiveEvents:Dt,canvas:jt,svg:Ht,vml:!Ht&&function(){try{var t=document.createElement("div"),e=(t.innerHTML='<v:shape adj="1"/>',t.firstChild);return e.style.behavior="url(#default#VML)",e&&"object"==typeof e.adj}catch(t){return!1}}(),inlineSvg:Wt,mac:0===navigator.platform.indexOf("Mac"),linux:0===navigator.platform.indexOf("Linux")},Ft=b.msPointer?"MSPointerDown":"pointerdown",Ut=b.msPointer?"MSPointerMove":"pointermove",Vt=b.msPointer?"MSPointerUp":"pointerup",qt=b.msPointer?"MSPointerCancel":"pointercancel",Gt={touchstart:Ft,touchmove:Ut,touchend:Vt,touchcancel:qt},Kt={touchstart:function(t,e){e.MSPOINTER_TYPE_TOUCH&&e.pointerType===e.MSPOINTER_TYPE_TOUCH&&O(e);ee(t,e)},touchmove:ee,touchend:ee,touchcancel:ee},Yt={},Xt=!1;function Jt(t,e,i){return"touchstart"!==e||Xt||(document.addEventListener(Ft,$t,!0),document.addEventListener(Ut,Qt,!0),document.addEventListener(Vt,te,!0),document.addEventListener(qt,te,!0),Xt=!0),Kt[e]?(i=Kt[e].bind(this,i),t.addEventListener(Gt[e],i,!1),i):(console.warn("wrong event specified:",e),u)}function $t(t){Yt[t.pointerId]=t}function Qt(t){Yt[t.pointerId]&&(Yt[t.pointerId]=t)}function te(t){delete Yt[t.pointerId]}function ee(t,e){if(e.pointerType!==(e.MSPOINTER_TYPE_MOUSE||"mouse")){for(var i in e.touches=[],Yt)e.touches.push(Yt[i]);e.changedTouches=[e],t(e)}}var ie=200;function ne(t,i){t.addEventListener("dblclick",i);var n,o=0;function e(t){var e;1!==t.detail?n=t.detail:"mouse"===t.pointerType||t.sourceCapabilities&&!t.sourceCapabilities.firesTouchEvents||((e=Ne(t)).some(function(t){return t instanceof HTMLLabelElement&&t.attributes.for})&&!e.some(function(t){return t instanceof HTMLInputElement||t instanceof HTMLSelectElement})||((e=Date.now())-o<=ie?2===++n&&i(function(t){var e,i,n={};for(i in t)e=t[i],n[i]=e&&e.bind?e.bind(t):e;return(t=n).type="dblclick",n.detail=2,n.isTrusted=!1,n._simulated=!0,n}(t)):n=1,o=e))}return t.addEventListener("click",e),{dblclick:i,simDblclick:e}}var oe,se,re,ae,he,le,ue=we(["transform","webkitTransform","OTransform","MozTransform","msTransform"]),ce=we(["webkitTransition","transition","OTransition","MozTransition","msTransition"]),de="webkitTransition"===ce||"OTransition"===ce?ce+"End":"transitionend";function _e(t){return"string"==typeof t?document.getElementById(t):t}function pe(t,e){var i=t.style[e]||t.currentStyle&&t.currentStyle[e];return"auto"===(i=i&&"auto"!==i||!document.defaultView?i:(t=document.defaultView.getComputedStyle(t,null))?t[e]:null)?null:i}function P(t,e,i){t=document.createElement(t);return t.className=e||"",i&&i.appendChild(t),t}function T(t){var e=t.parentNode;e&&e.removeChild(t)}function me(t){for(;t.firstChild;)t.removeChild(t.firstChild)}function fe(t){var e=t.parentNode;e&&e.lastChild!==t&&e.appendChild(t)}function ge(t){var e=t.parentNode;e&&e.firstChild!==t&&e.insertBefore(t,e.firstChild)}function ve(t,e){return void 0!==t.classList?t.classList.contains(e):0<(t=xe(t)).length&&new RegExp("(^|\\s)"+e+"(\\s|$)").test(t)}function M(t,e){var i;if(void 0!==t.classList)for(var n=F(e),o=0,s=n.length;o<s;o++)t.classList.add(n[o]);else ve(t,e)||ye(t,((i=xe(t))?i+" ":"")+e)}function z(t,e){void 0!==t.classList?t.classList.remove(e):ye(t,W((" "+xe(t)+" ").replace(" "+e+" "," ")))}function ye(t,e){void 0===t.className.baseVal?t.className=e:t.className.baseVal=e}function xe(t){return void 0===(t=t.correspondingElement?t.correspondingElement:t).className.baseVal?t.className:t.className.baseVal}function C(t,e){if("opacity"in t.style)t.style.opacity=e;else if("filter"in t.style){var i=!1,n="DXImageTransform.Microsoft.Alpha";try{i=t.filters.item(n)}catch(t){if(1===e)return}e=Math.round(100*e),i?(i.Enabled=100!==e,i.Opacity=e):t.style.filter+=" progid:"+n+"(opacity="+e+")"}}function we(t){for(var e=document.documentElement.style,i=0;i<t.length;i++)if(t[i]in e)return t[i];return!1}function be(t,e,i){e=e||new p(0,0);t.style[ue]=(b.ie3d?"translate("+e.x+"px,"+e.y+"px)":"translate3d("+e.x+"px,"+e.y+"px,0)")+(i?" scale("+i+")":"")}function Z(t,e){t._leaflet_pos=e,b.any3d?be(t,e):(t.style.left=e.x+"px",t.style.top=e.y+"px")}function Pe(t){return t._leaflet_pos||new p(0,0)}function Le(){S(window,"dragstart",O)}function Te(){k(window,"dragstart",O)}function Me(t){for(;-1===t.tabIndex;)t=t.parentNode;t.style&&(ze(),le=(he=t).style.outlineStyle,t.style.outlineStyle="none",S(window,"keydown",ze))}function ze(){he&&(he.style.outlineStyle=le,le=he=void 0,k(window,"keydown",ze))}function Ce(t){for(;!((t=t.parentNode).offsetWidth&&t.offsetHeight||t===document.body););return t}function Ze(t){var e=t.getBoundingClientRect();return{x:e.width/t.offsetWidth||1,y:e.height/t.offsetHeight||1,boundingClientRect:e}}ae="onselectstart"in document?(re=function(){S(window,"selectstart",O)},function(){k(window,"selectstart",O)}):(se=we(["userSelect","WebkitUserSelect","OUserSelect","MozUserSelect","msUserSelect"]),re=function(){var t;se&&(t=document.documentElement.style,oe=t[se],t[se]="none")},function(){se&&(document.documentElement.style[se]=oe,oe=void 0)});pt={__proto__:null,TRANSFORM:ue,TRANSITION:ce,TRANSITION_END:de,get:_e,getStyle:pe,create:P,remove:T,empty:me,toFront:fe,toBack:ge,hasClass:ve,addClass:M,removeClass:z,setClass:ye,getClass:xe,setOpacity:C,testProp:we,setTransform:be,setPosition:Z,getPosition:Pe,get disableTextSelection(){return re},get enableTextSelection(){return ae},disableImageDrag:Le,enableImageDrag:Te,preventOutline:Me,restoreOutline:ze,getSizedParentNode:Ce,getScale:Ze};function S(t,e,i,n){if(e&&"object"==typeof e)for(var o in e)ke(t,o,e[o],i);else for(var s=0,r=(e=F(e)).length;s<r;s++)ke(t,e[s],i,n);return this}var E="_leaflet_events";function k(t,e,i,n){if(1===arguments.length)Se(t),delete t[E];else if(e&&"object"==typeof e)for(var o in e)Oe(t,o,e[o],i);else if(e=F(e),2===arguments.length)Se(t,function(t){return-1!==G(e,t)});else for(var s=0,r=e.length;s<r;s++)Oe(t,e[s],i,n);return this}function Se(t,e){for(var i in t[E]){var n=i.split(/\d/)[0];e&&!e(n)||Oe(t,n,null,null,i)}}var Ee={mouseenter:"mouseover",mouseleave:"mouseout",wheel:!("onwheel"in window)&&"mousewheel"};function ke(e,t,i,n){var o,s,r=t+h(i)+(n?"_"+h(n):"");e[E]&&e[E][r]||(s=o=function(t){return i.call(n||e,t||window.event)},!b.touchNative&&b.pointer&&0===t.indexOf("touch")?o=Jt(e,t,o):b.touch&&"dblclick"===t?o=ne(e,o):"addEventListener"in e?"touchstart"===t||"touchmove"===t||"wheel"===t||"mousewheel"===t?e.addEventListener(Ee[t]||t,o,!!b.passiveEvents&&{passive:!1}):"mouseenter"===t||"mouseleave"===t?e.addEventListener(Ee[t],o=function(t){t=t||window.event,We(e,t)&&s(t)},!1):e.addEventListener(t,s,!1):e.attachEvent("on"+t,o),e[E]=e[E]||{},e[E][r]=o)}function Oe(t,e,i,n,o){o=o||e+h(i)+(n?"_"+h(n):"");var s,r,i=t[E]&&t[E][o];i&&(!b.touchNative&&b.pointer&&0===e.indexOf("touch")?(n=t,r=i,Gt[s=e]?n.removeEventListener(Gt[s],r,!1):console.warn("wrong event specified:",s)):b.touch&&"dblclick"===e?(n=i,(r=t).removeEventListener("dblclick",n.dblclick),r.removeEventListener("click",n.simDblclick)):"removeEventListener"in t?t.removeEventListener(Ee[e]||e,i,!1):t.detachEvent("on"+e,i),t[E][o]=null)}function Ae(t){return t.stopPropagation?t.stopPropagation():t.originalEvent?t.originalEvent._stopped=!0:t.cancelBubble=!0,this}function Be(t){return ke(t,"wheel",Ae),this}function Ie(t){return S(t,"mousedown touchstart dblclick contextmenu",Ae),t._leaflet_disable_click=!0,this}function O(t){return t.preventDefault?t.preventDefault():t.returnValue=!1,this}function Re(t){return O(t),Ae(t),this}function Ne(t){if(t.composedPath)return t.composedPath();for(var e=[],i=t.target;i;)e.push(i),i=i.parentNode;return e}function De(t,e){var i,n;return e?(n=(i=Ze(e)).boundingClientRect,new p((t.clientX-n.left)/i.x-e.clientLeft,(t.clientY-n.top)/i.y-e.clientTop)):new p(t.clientX,t.clientY)}var je=b.linux&&b.chrome?window.devicePixelRatio:b.mac?3*window.devicePixelRatio:0<window.devicePixelRatio?2*window.devicePixelRatio:1;function He(t){return b.edge?t.wheelDeltaY/2:t.deltaY&&0===t.deltaMode?-t.deltaY/je:t.deltaY&&1===t.deltaMode?20*-t.deltaY:t.deltaY&&2===t.deltaMode?60*-t.deltaY:t.deltaX||t.deltaZ?0:t.wheelDelta?(t.wheelDeltaY||t.wheelDelta)/2:t.detail&&Math.abs(t.detail)<32765?20*-t.detail:t.detail?t.detail/-32765*60:0}function We(t,e){var i=e.relatedTarget;if(!i)return!0;try{for(;i&&i!==t;)i=i.parentNode}catch(t){return!1}return i!==t}var mt={__proto__:null,on:S,off:k,stopPropagation:Ae,disableScrollPropagation:Be,disableClickPropagation:Ie,preventDefault:O,stop:Re,getPropagationPath:Ne,getMousePosition:De,getWheelDelta:He,isExternalTarget:We,addListener:S,removeListener:k},Fe=it.extend({run:function(t,e,i,n){this.stop(),this._el=t,this._inProgress=!0,this._duration=i||.25,this._easeOutPower=1/Math.max(n||.5,.2),this._startPos=Pe(t),this._offset=e.subtract(this._startPos),this._startTime=+new Date,this.fire("start"),this._animate()},stop:function(){this._inProgress&&(this._step(!0),this._complete())},_animate:function(){this._animId=x(this._animate,this),this._step()},_step:function(t){var e=+new Date-this._startTime,i=1e3*this._duration;e<i?this._runFrame(this._easeOut(e/i),t):(this._runFrame(1),this._complete())},_runFrame:function(t,e){t=this._startPos.add(this._offset.multiplyBy(t));e&&t._round(),Z(this._el,t),this.fire("step")},_complete:function(){r(this._animId),this._inProgress=!1,this.fire("end")},_easeOut:function(t){return 1-Math.pow(1-t,this._easeOutPower)}}),A=it.extend({options:{crs:lt,center:void 0,zoom:void 0,minZoom:void 0,maxZoom:void 0,layers:[],maxBounds:void 0,renderer:void 0,zoomAnimation:!0,zoomAnimationThreshold:4,fadeAnimation:!0,markerZoomAnimation:!0,transform3DLimit:8388608,zoomSnap:1,zoomDelta:1,trackResize:!0},initialize:function(t,e){e=c(this,e),this._handlers=[],this._layers={},this._zoomBoundLayers={},this._sizeChanged=!0,this._initContainer(t),this._initLayout(),this._onResize=a(this._onResize,this),this._initEvents(),e.maxBounds&&this.setMaxBounds(e.maxBounds),void 0!==e.zoom&&(this._zoom=this._limitZoom(e.zoom)),e.center&&void 0!==e.zoom&&this.setView(w(e.center),e.zoom,{reset:!0}),this.callInitHooks(),this._zoomAnimated=ce&&b.any3d&&!b.mobileOpera&&this.options.zoomAnimation,this._zoomAnimated&&(this._createAnimProxy(),S(this._proxy,de,this._catchTransitionEnd,this)),this._addLayers(this.options.layers)},setView:function(t,e,i){if((e=void 0===e?this._zoom:this._limitZoom(e),t=this._limitCenter(w(t),e,this.options.maxBounds),i=i||{},this._stop(),this._loaded&&!i.reset&&!0!==i)&&(void 0!==i.animate&&(i.zoom=l({animate:i.animate},i.zoom),i.pan=l({animate:i.animate,duration:i.duration},i.pan)),this._zoom!==e?this._tryAnimatedZoom&&this._tryAnimatedZoom(t,e,i.zoom):this._tryAnimatedPan(t,i.pan)))return clearTimeout(this._sizeTimer),this;return this._resetView(t,e,i.pan&&i.pan.noMoveStart),this},setZoom:function(t,e){return this._loaded?this.setView(this.getCenter(),t,{zoom:e}):(this._zoom=t,this)},zoomIn:function(t,e){return t=t||(b.any3d?this.options.zoomDelta:1),this.setZoom(this._zoom+t,e)},zoomOut:function(t,e){return t=t||(b.any3d?this.options.zoomDelta:1),this.setZoom(this._zoom-t,e)},setZoomAround:function(t,e,i){var n=this.getZoomScale(e),o=this.getSize().divideBy(2),t=(t instanceof p?t:this.latLngToContainerPoint(t)).subtract(o).multiplyBy(1-1/n),n=this.containerPointToLatLng(o.add(t));return this.setView(n,e,{zoom:i})},_getBoundsCenterZoom:function(t,e){e=e||{},t=t.getBounds?t.getBounds():g(t);var i=m(e.paddingTopLeft||e.padding||[0,0]),n=m(e.paddingBottomRight||e.padding||[0,0]),o=this.getBoundsZoom(t,!1,i.add(n));return(o="number"==typeof e.maxZoom?Math.min(e.maxZoom,o):o)===1/0?{center:t.getCenter(),zoom:o}:(e=n.subtract(i).divideBy(2),n=this.project(t.getSouthWest(),o),i=this.project(t.getNorthEast(),o),{center:this.unproject(n.add(i).divideBy(2).add(e),o),zoom:o})},fitBounds:function(t,e){if((t=g(t)).isValid())return t=this._getBoundsCenterZoom(t,e),this.setView(t.center,t.zoom,e);throw new Error("Bounds are not valid.")},fitWorld:function(t){return this.fitBounds([[-90,-180],[90,180]],t)},panTo:function(t,e){return this.setView(t,this._zoom,{pan:e})},panBy:function(t,e){var i;return e=e||{},(t=m(t).round()).x||t.y?(!0===e.animate||this.getSize().contains(t)?(this._panAnim||(this._panAnim=new Fe,this._panAnim.on({step:this._onPanTransitionStep,end:this._onPanTransitionEnd},this)),e.noMoveStart||this.fire("movestart"),!1!==e.animate?(M(this._mapPane,"leaflet-pan-anim"),i=this._getMapPanePos().subtract(t).round(),this._panAnim.run(this._mapPane,i,e.duration||.25,e.easeLinearity)):(this._rawPanBy(t),this.fire("move").fire("moveend"))):this._resetView(this.unproject(this.project(this.getCenter()).add(t)),this.getZoom()),this):this.fire("moveend")},flyTo:function(n,o,t){if(!1===(t=t||{}).animate||!b.any3d)return this.setView(n,o,t);this._stop();var s=this.project(this.getCenter()),r=this.project(n),e=this.getSize(),a=this._zoom,h=(n=w(n),o=void 0===o?a:o,Math.max(e.x,e.y)),i=h*this.getZoomScale(a,o),l=r.distanceTo(s)||1,u=1.42,c=u*u;function d(t){t=(i*i-h*h+(t?-1:1)*c*c*l*l)/(2*(t?i:h)*c*l),t=Math.sqrt(t*t+1)-t;return t<1e-9?-18:Math.log(t)}function _(t){return(Math.exp(t)-Math.exp(-t))/2}function p(t){return(Math.exp(t)+Math.exp(-t))/2}var m=d(0);function f(t){return h*(p(m)*(_(t=m+u*t)/p(t))-_(m))/c}var g=Date.now(),v=(d(1)-m)/u,y=t.duration?1e3*t.duration:1e3*v*.8;return this._moveStart(!0,t.noMoveStart),function t(){var e=(Date.now()-g)/y,i=(1-Math.pow(1-e,1.5))*v;e<=1?(this._flyToFrame=x(t,this),this._move(this.unproject(s.add(r.subtract(s).multiplyBy(f(i)/l)),a),this.getScaleZoom(h/(e=i,h*(p(m)/p(m+u*e))),a),{flyTo:!0})):this._move(n,o)._moveEnd(!0)}.call(this),this},flyToBounds:function(t,e){t=this._getBoundsCenterZoom(t,e);return this.flyTo(t.center,t.zoom,e)},setMaxBounds:function(t){return t=g(t),this.listens("moveend",this._panInsideMaxBounds)&&this.off("moveend",this._panInsideMaxBounds),t.isValid()?(this.options.maxBounds=t,this._loaded&&this._panInsideMaxBounds(),this.on("moveend",this._panInsideMaxBounds)):(this.options.maxBounds=null,this)},setMinZoom:function(t){var e=this.options.minZoom;return this.options.minZoom=t,this._loaded&&e!==t&&(this.fire("zoomlevelschange"),this.getZoom()<this.options.minZoom)?this.setZoom(t):this},setMaxZoom:function(t){var e=this.options.maxZoom;return this.options.maxZoom=t,this._loaded&&e!==t&&(this.fire("zoomlevelschange"),this.getZoom()>this.options.maxZoom)?this.setZoom(t):this},panInsideBounds:function(t,e){this._enforcingBounds=!0;var i=this.getCenter(),t=this._limitCenter(i,this._zoom,g(t));return i.equals(t)||this.panTo(t,e),this._enforcingBounds=!1,this},panInside:function(t,e){var i=m((e=e||{}).paddingTopLeft||e.padding||[0,0]),n=m(e.paddingBottomRight||e.padding||[0,0]),o=this.project(this.getCenter()),t=this.project(t),s=this.getPixelBounds(),i=_([s.min.add(i),s.max.subtract(n)]),s=i.getSize();return i.contains(t)||(this._enforcingBounds=!0,n=t.subtract(i.getCenter()),i=i.extend(t).getSize().subtract(s),o.x+=n.x<0?-i.x:i.x,o.y+=n.y<0?-i.y:i.y,this.panTo(this.unproject(o),e),this._enforcingBounds=!1),this},invalidateSize:function(t){if(!this._loaded)return this;t=l({animate:!1,pan:!0},!0===t?{animate:!0}:t);var e=this.getSize(),i=(this._sizeChanged=!0,this._lastCenter=null,this.getSize()),n=e.divideBy(2).round(),o=i.divideBy(2).round(),n=n.subtract(o);return n.x||n.y?(t.animate&&t.pan?this.panBy(n):(t.pan&&this._rawPanBy(n),this.fire("move"),t.debounceMoveend?(clearTimeout(this._sizeTimer),this._sizeTimer=setTimeout(a(this.fire,this,"moveend"),200)):this.fire("moveend")),this.fire("resize",{oldSize:e,newSize:i})):this},stop:function(){return this.setZoom(this._limitZoom(this._zoom)),this.options.zoomSnap||this.fire("viewreset"),this._stop()},locate:function(t){var e,i;return t=this._locateOptions=l({timeout:1e4,watch:!1},t),"geolocation"in navigator?(e=a(this._handleGeolocationResponse,this),i=a(this._handleGeolocationError,this),t.watch?this._locationWatchId=navigator.geolocation.watchPosition(e,i,t):navigator.geolocation.getCurrentPosition(e,i,t)):this._handleGeolocationError({code:0,message:"Geolocation not supported."}),this},stopLocate:function(){return navigator.geolocation&&navigator.geolocation.clearWatch&&navigator.geolocation.clearWatch(this._locationWatchId),this._locateOptions&&(this._locateOptions.setView=!1),this},_handleGeolocationError:function(t){var e;this._container._leaflet_id&&(e=t.code,t=t.message||(1===e?"permission denied":2===e?"position unavailable":"timeout"),this._locateOptions.setView&&!this._loaded&&this.fitWorld(),this.fire("locationerror",{code:e,message:"Geolocation error: "+t+"."}))},_handleGeolocationResponse:function(t){if(this._container._leaflet_id){var e,i,n=new v(t.coords.latitude,t.coords.longitude),o=n.toBounds(2*t.coords.accuracy),s=this._locateOptions,r=(s.setView&&(e=this.getBoundsZoom(o),this.setView(n,s.maxZoom?Math.min(e,s.maxZoom):e)),{latlng:n,bounds:o,timestamp:t.timestamp});for(i in t.coords)"number"==typeof t.coords[i]&&(r[i]=t.coords[i]);this.fire("locationfound",r)}},addHandler:function(t,e){return e&&(e=this[t]=new e(this),this._handlers.push(e),this.options[t]&&e.enable()),this},remove:function(){if(this._initEvents(!0),this.options.maxBounds&&this.off("moveend",this._panInsideMaxBounds),this._containerId!==this._container._leaflet_id)throw new Error("Map container is being reused by another instance");try{delete this._container._leaflet_id,delete this._containerId}catch(t){this._container._leaflet_id=void 0,this._containerId=void 0}for(var t in void 0!==this._locationWatchId&&this.stopLocate(),this._stop(),T(this._mapPane),this._clearControlPos&&this._clearControlPos(),this._resizeRequest&&(r(this._resizeRequest),this._resizeRequest=null),this._clearHandlers(),this._loaded&&this.fire("unload"),this._layers)this._layers[t].remove();for(t in this._panes)T(this._panes[t]);return this._layers=[],this._panes=[],delete this._mapPane,delete this._renderer,this},createPane:function(t,e){e=P("div","leaflet-pane"+(t?" leaflet-"+t.replace("Pane","")+"-pane":""),e||this._mapPane);return t&&(this._panes[t]=e),e},getCenter:function(){return this._checkIfLoaded(),this._lastCenter&&!this._moved()?this._lastCenter.clone():this.layerPointToLatLng(this._getCenterLayerPoint())},getZoom:function(){return this._zoom},getBounds:function(){var t=this.getPixelBounds();return new s(this.unproject(t.getBottomLeft()),this.unproject(t.getTopRight()))},getMinZoom:function(){return void 0===this.options.minZoom?this._layersMinZoom||0:this.options.minZoom},getMaxZoom:function(){return void 0===this.options.maxZoom?void 0===this._layersMaxZoom?1/0:this._layersMaxZoom:this.options.maxZoom},getBoundsZoom:function(t,e,i){t=g(t),i=m(i||[0,0]);var n=this.getZoom()||0,o=this.getMinZoom(),s=this.getMaxZoom(),r=t.getNorthWest(),t=t.getSouthEast(),i=this.getSize().subtract(i),t=_(this.project(t,n),this.project(r,n)).getSize(),r=b.any3d?this.options.zoomSnap:1,a=i.x/t.x,i=i.y/t.y,t=e?Math.max(a,i):Math.min(a,i),n=this.getScaleZoom(t,n);return r&&(n=Math.round(n/(r/100))*(r/100),n=e?Math.ceil(n/r)*r:Math.floor(n/r)*r),Math.max(o,Math.min(s,n))},getSize:function(){return this._size&&!this._sizeChanged||(this._size=new p(this._container.clientWidth||0,this._container.clientHeight||0),this._sizeChanged=!1),this._size.clone()},getPixelBounds:function(t,e){t=this._getTopLeftPoint(t,e);return new f(t,t.add(this.getSize()))},getPixelOrigin:function(){return this._checkIfLoaded(),this._pixelOrigin},getPixelWorldBounds:function(t){return this.options.crs.getProjectedBounds(void 0===t?this.getZoom():t)},getPane:function(t){return"string"==typeof t?this._panes[t]:t},getPanes:function(){return this._panes},getContainer:function(){return this._container},getZoomScale:function(t,e){var i=this.options.crs;return e=void 0===e?this._zoom:e,i.scale(t)/i.scale(e)},getScaleZoom:function(t,e){var i=this.options.crs,t=(e=void 0===e?this._zoom:e,i.zoom(t*i.scale(e)));return isNaN(t)?1/0:t},project:function(t,e){return e=void 0===e?this._zoom:e,this.options.crs.latLngToPoint(w(t),e)},unproject:function(t,e){return e=void 0===e?this._zoom:e,this.options.crs.pointToLatLng(m(t),e)},layerPointToLatLng:function(t){t=m(t).add(this.getPixelOrigin());return this.unproject(t)},latLngToLayerPoint:function(t){return this.project(w(t))._round()._subtract(this.getPixelOrigin())},wrapLatLng:function(t){return this.options.crs.wrapLatLng(w(t))},wrapLatLngBounds:function(t){return this.options.crs.wrapLatLngBounds(g(t))},distance:function(t,e){return this.options.crs.distance(w(t),w(e))},containerPointToLayerPoint:function(t){return m(t).subtract(this._getMapPanePos())},layerPointToContainerPoint:function(t){return m(t).add(this._getMapPanePos())},containerPointToLatLng:function(t){t=this.containerPointToLayerPoint(m(t));return this.layerPointToLatLng(t)},latLngToContainerPoint:function(t){return this.layerPointToContainerPoint(this.latLngToLayerPoint(w(t)))},mouseEventToContainerPoint:function(t){return De(t,this._container)},mouseEventToLayerPoint:function(t){return this.containerPointToLayerPoint(this.mouseEventToContainerPoint(t))},mouseEventToLatLng:function(t){return this.layerPointToLatLng(this.mouseEventToLayerPoint(t))},_initContainer:function(t){t=this._container=_e(t);if(!t)throw new Error("Map container not found.");if(t._leaflet_id)throw new Error("Map container is already initialized.");S(t,"scroll",this._onScroll,this),this._containerId=h(t)},_initLayout:function(){var t=this._container,e=(this._fadeAnimated=this.options.fadeAnimation&&b.any3d,M(t,"leaflet-container"+(b.touch?" leaflet-touch":"")+(b.retina?" leaflet-retina":"")+(b.ielt9?" leaflet-oldie":"")+(b.safari?" leaflet-safari":"")+(this._fadeAnimated?" leaflet-fade-anim":"")),pe(t,"position"));"absolute"!==e&&"relative"!==e&&"fixed"!==e&&"sticky"!==e&&(t.style.position="relative"),this._initPanes(),this._initControlPos&&this._initControlPos()},_initPanes:function(){var t=this._panes={};this._paneRenderers={},this._mapPane=this.createPane("mapPane",this._container),Z(this._mapPane,new p(0,0)),this.createPane("tilePane"),this.createPane("overlayPane"),this.createPane("shadowPane"),this.createPane("markerPane"),this.createPane("tooltipPane"),this.createPane("popupPane"),this.options.markerZoomAnimation||(M(t.markerPane,"leaflet-zoom-hide"),M(t.shadowPane,"leaflet-zoom-hide"))},_resetView:function(t,e,i){Z(this._mapPane,new p(0,0));var n=!this._loaded,o=(this._loaded=!0,e=this._limitZoom(e),this.fire("viewprereset"),this._zoom!==e);this._moveStart(o,i)._move(t,e)._moveEnd(o),this.fire("viewreset"),n&&this.fire("load")},_moveStart:function(t,e){return t&&this.fire("zoomstart"),e||this.fire("movestart"),this},_move:function(t,e,i,n){void 0===e&&(e=this._zoom);var o=this._zoom!==e;return this._zoom=e,this._lastCenter=t,this._pixelOrigin=this._getNewPixelOrigin(t),n?i&&i.pinch&&this.fire("zoom",i):((o||i&&i.pinch)&&this.fire("zoom",i),this.fire("move",i)),this},_moveEnd:function(t){return t&&this.fire("zoomend"),this.fire("moveend")},_stop:function(){return r(this._flyToFrame),this._panAnim&&this._panAnim.stop(),this},_rawPanBy:function(t){Z(this._mapPane,this._getMapPanePos().subtract(t))},_getZoomSpan:function(){return this.getMaxZoom()-this.getMinZoom()},_panInsideMaxBounds:function(){this._enforcingBounds||this.panInsideBounds(this.options.maxBounds)},_checkIfLoaded:function(){if(!this._loaded)throw new Error("Set map center and zoom first.")},_initEvents:function(t){this._targets={};var e=t?k:S;e((this._targets[h(this._container)]=this)._container,"click dblclick mousedown mouseup mouseover mouseout mousemove contextmenu keypress keydown keyup",this._handleDOMEvent,this),this.options.trackResize&&e(window,"resize",this._onResize,this),b.any3d&&this.options.transform3DLimit&&(t?this.off:this.on).call(this,"moveend",this._onMoveEnd)},_onResize:function(){r(this._resizeRequest),this._resizeRequest=x(function(){this.invalidateSize({debounceMoveend:!0})},this)},_onScroll:function(){this._container.scrollTop=0,this._container.scrollLeft=0},_onMoveEnd:function(){var t=this._getMapPanePos();Math.max(Math.abs(t.x),Math.abs(t.y))>=this.options.transform3DLimit&&this._resetView(this.getCenter(),this.getZoom())},_findEventTargets:function(t,e){for(var i,n=[],o="mouseout"===e||"mouseover"===e,s=t.target||t.srcElement,r=!1;s;){if((i=this._targets[h(s)])&&("click"===e||"preclick"===e)&&this._draggableMoved(i)){r=!0;break}if(i&&i.listens(e,!0)){if(o&&!We(s,t))break;if(n.push(i),o)break}if(s===this._container)break;s=s.parentNode}return n=n.length||r||o||!this.listens(e,!0)?n:[this]},_isClickDisabled:function(t){for(;t&&t!==this._container;){if(t._leaflet_disable_click)return!0;t=t.parentNode}},_handleDOMEvent:function(t){var e,i=t.target||t.srcElement;!this._loaded||i._leaflet_disable_events||"click"===t.type&&this._isClickDisabled(i)||("mousedown"===(e=t.type)&&Me(i),this._fireDOMEvent(t,e))},_mouseEvents:["click","dblclick","mouseover","mouseout","contextmenu"],_fireDOMEvent:function(t,e,i){"click"===t.type&&((a=l({},t)).type="preclick",this._fireDOMEvent(a,a.type,i));var n=this._findEventTargets(t,e);if(i){for(var o=[],s=0;s<i.length;s++)i[s].listens(e,!0)&&o.push(i[s]);n=o.concat(n)}if(n.length){"contextmenu"===e&&O(t);var r,a=n[0],h={originalEvent:t};for("keypress"!==t.type&&"keydown"!==t.type&&"keyup"!==t.type&&(r=a.getLatLng&&(!a._radius||a._radius<=10),h.containerPoint=r?this.latLngToContainerPoint(a.getLatLng()):this.mouseEventToContainerPoint(t),h.layerPoint=this.containerPointToLayerPoint(h.containerPoint),h.latlng=r?a.getLatLng():this.layerPointToLatLng(h.layerPoint)),s=0;s<n.length;s++)if(n[s].fire(e,h,!0),h.originalEvent._stopped||!1===n[s].options.bubblingMouseEvents&&-1!==G(this._mouseEvents,e))return}},_draggableMoved:function(t){return(t=t.dragging&&t.dragging.enabled()?t:this).dragging&&t.dragging.moved()||this.boxZoom&&this.boxZoom.moved()},_clearHandlers:function(){for(var t=0,e=this._handlers.length;t<e;t++)this._handlers[t].disable()},whenReady:function(t,e){return this._loaded?t.call(e||this,{target:this}):this.on("load",t,e),this},_getMapPanePos:function(){return Pe(this._mapPane)||new p(0,0)},_moved:function(){var t=this._getMapPanePos();return t&&!t.equals([0,0])},_getTopLeftPoint:function(t,e){return(t&&void 0!==e?this._getNewPixelOrigin(t,e):this.getPixelOrigin()).subtract(this._getMapPanePos())},_getNewPixelOrigin:function(t,e){var i=this.getSize()._divideBy(2);return this.project(t,e)._subtract(i)._add(this._getMapPanePos())._round()},_latLngToNewLayerPoint:function(t,e,i){i=this._getNewPixelOrigin(i,e);return this.project(t,e)._subtract(i)},_latLngBoundsToNewLayerBounds:function(t,e,i){i=this._getNewPixelOrigin(i,e);return _([this.project(t.getSouthWest(),e)._subtract(i),this.project(t.getNorthWest(),e)._subtract(i),this.project(t.getSouthEast(),e)._subtract(i),this.project(t.getNorthEast(),e)._subtract(i)])},_getCenterLayerPoint:function(){return this.containerPointToLayerPoint(this.getSize()._divideBy(2))},_getCenterOffset:function(t){return this.latLngToLayerPoint(t).subtract(this._getCenterLayerPoint())},_limitCenter:function(t,e,i){var n,o;return!i||(n=this.project(t,e),o=this.getSize().divideBy(2),o=new f(n.subtract(o),n.add(o)),o=this._getBoundsOffset(o,i,e),Math.abs(o.x)<=1&&Math.abs(o.y)<=1)?t:this.unproject(n.add(o),e)},_limitOffset:function(t,e){var i;return e?(i=new f((i=this.getPixelBounds()).min.add(t),i.max.add(t)),t.add(this._getBoundsOffset(i,e))):t},_getBoundsOffset:function(t,e,i){e=_(this.project(e.getNorthEast(),i),this.project(e.getSouthWest(),i)),i=e.min.subtract(t.min),e=e.max.subtract(t.max);return new p(this._rebound(i.x,-e.x),this._rebound(i.y,-e.y))},_rebound:function(t,e){return 0<t+e?Math.round(t-e)/2:Math.max(0,Math.ceil(t))-Math.max(0,Math.floor(e))},_limitZoom:function(t){var e=this.getMinZoom(),i=this.getMaxZoom(),n=b.any3d?this.options.zoomSnap:1;return n&&(t=Math.round(t/n)*n),Math.max(e,Math.min(i,t))},_onPanTransitionStep:function(){this.fire("move")},_onPanTransitionEnd:function(){z(this._mapPane,"leaflet-pan-anim"),this.fire("moveend")},_tryAnimatedPan:function(t,e){t=this._getCenterOffset(t)._trunc();return!(!0!==(e&&e.animate)&&!this.getSize().contains(t))&&(this.panBy(t,e),!0)},_createAnimProxy:function(){var t=this._proxy=P("div","leaflet-proxy leaflet-zoom-animated");this._panes.mapPane.appendChild(t),this.on("zoomanim",function(t){var e=ue,i=this._proxy.style[e];be(this._proxy,this.project(t.center,t.zoom),this.getZoomScale(t.zoom,1)),i===this._proxy.style[e]&&this._animatingZoom&&this._onZoomTransitionEnd()},this),this.on("load moveend",this._animMoveEnd,this),this._on("unload",this._destroyAnimProxy,this)},_destroyAnimProxy:function(){T(this._proxy),this.off("load moveend",this._animMoveEnd,this),delete this._proxy},_animMoveEnd:function(){var t=this.getCenter(),e=this.getZoom();be(this._proxy,this.project(t,e),this.getZoomScale(e,1))},_catchTransitionEnd:function(t){this._animatingZoom&&0<=t.propertyName.indexOf("transform")&&this._onZoomTransitionEnd()},_nothingToAnimate:function(){return!this._container.getElementsByClassName("leaflet-zoom-animated").length},_tryAnimatedZoom:function(t,e,i){if(!this._animatingZoom){if(i=i||{},!this._zoomAnimated||!1===i.animate||this._nothingToAnimate()||Math.abs(e-this._zoom)>this.options.zoomAnimationThreshold)return!1;var n=this.getZoomScale(e),n=this._getCenterOffset(t)._divideBy(1-1/n);if(!0!==i.animate&&!this.getSize().contains(n))return!1;x(function(){this._moveStart(!0,i.noMoveStart||!1)._animateZoom(t,e,!0)},this)}return!0},_animateZoom:function(t,e,i,n){this._mapPane&&(i&&(this._animatingZoom=!0,this._animateToCenter=t,this._animateToZoom=e,M(this._mapPane,"leaflet-zoom-anim")),this.fire("zoomanim",{center:t,zoom:e,noUpdate:n}),this._tempFireZoomEvent||(this._tempFireZoomEvent=this._zoom!==this._animateToZoom),this._move(this._animateToCenter,this._animateToZoom,void 0,!0),setTimeout(a(this._onZoomTransitionEnd,this),250))},_onZoomTransitionEnd:function(){this._animatingZoom&&(this._mapPane&&z(this._mapPane,"leaflet-zoom-anim"),this._animatingZoom=!1,this._move(this._animateToCenter,this._animateToZoom,void 0,!0),this._tempFireZoomEvent&&this.fire("zoom"),delete this._tempFireZoomEvent,this.fire("move"),this._moveEnd(!0))}});function Ue(t){return new B(t)}var B=et.extend({options:{position:"topright"},initialize:function(t){c(this,t)},getPosition:function(){return this.options.position},setPosition:function(t){var e=this._map;return e&&e.removeControl(this),this.options.position=t,e&&e.addControl(this),this},getContainer:function(){return this._container},addTo:function(t){this.remove(),this._map=t;var e=this._container=this.onAdd(t),i=this.getPosition(),t=t._controlCorners[i];return M(e,"leaflet-control"),-1!==i.indexOf("bottom")?t.insertBefore(e,t.firstChild):t.appendChild(e),this._map.on("unload",this.remove,this),this},remove:function(){return this._map&&(T(this._container),this.onRemove&&this.onRemove(this._map),this._map.off("unload",this.remove,this),this._map=null),this},_refocusOnMap:function(t){this._map&&t&&0<t.screenX&&0<t.screenY&&this._map.getContainer().focus()}}),Ve=(A.include({addControl:function(t){return t.addTo(this),this},removeControl:function(t){return t.remove(),this},_initControlPos:function(){var i=this._controlCorners={},n="leaflet-",o=this._controlContainer=P("div",n+"control-container",this._container);function t(t,e){i[t+e]=P("div",n+t+" "+n+e,o)}t("top","left"),t("top","right"),t("bottom","left"),t("bottom","right")},_clearControlPos:function(){for(var t in this._controlCorners)T(this._controlCorners[t]);T(this._controlContainer),delete this._controlCorners,delete this._controlContainer}}),B.extend({options:{collapsed:!0,position:"topright",autoZIndex:!0,hideSingleBase:!1,sortLayers:!1,sortFunction:function(t,e,i,n){return i<n?-1:n<i?1:0}},initialize:function(t,e,i){for(var n in c(this,i),this._layerControlInputs=[],this._layers=[],this._lastZIndex=0,this._handlingClick=!1,this._preventClick=!1,t)this._addLayer(t[n],n);for(n in e)this._addLayer(e[n],n,!0)},onAdd:function(t){this._initLayout(),this._update(),(this._map=t).on("zoomend",this._checkDisabledLayers,this);for(var e=0;e<this._layers.length;e++)this._layers[e].layer.on("add remove",this._onLayerChange,this);return this._container},addTo:function(t){return B.prototype.addTo.call(this,t),this._expandIfNotCollapsed()},onRemove:function(){this._map.off("zoomend",this._checkDisabledLayers,this);for(var t=0;t<this._layers.length;t++)this._layers[t].layer.off("add remove",this._onLayerChange,this)},addBaseLayer:function(t,e){return this._addLayer(t,e),this._map?this._update():this},addOverlay:function(t,e){return this._addLayer(t,e,!0),this._map?this._update():this},removeLayer:function(t){t.off("add remove",this._onLayerChange,this);t=this._getLayer(h(t));return t&&this._layers.splice(this._layers.indexOf(t),1),this._map?this._update():this},expand:function(){M(this._container,"leaflet-control-layers-expanded"),this._section.style.height=null;var t=this._map.getSize().y-(this._container.offsetTop+50);return t<this._section.clientHeight?(M(this._section,"leaflet-control-layers-scrollbar"),this._section.style.height=t+"px"):z(this._section,"leaflet-control-layers-scrollbar"),this._checkDisabledLayers(),this},collapse:function(){return z(this._container,"leaflet-control-layers-expanded"),this},_initLayout:function(){var t="leaflet-control-layers",e=this._container=P("div",t),i=this.options.collapsed,n=(e.setAttribute("aria-haspopup",!0),Ie(e),Be(e),this._section=P("section",t+"-list")),o=(i&&(this._map.on("click",this.collapse,this),S(e,{mouseenter:this._expandSafely,mouseleave:this.collapse},this)),this._layersLink=P("a",t+"-toggle",e));o.href="#",o.title="Layers",o.setAttribute("role","button"),S(o,{keydown:function(t){13===t.keyCode&&this._expandSafely()},click:function(t){O(t),this._expandSafely()}},this),i||this.expand(),this._baseLayersList=P("div",t+"-base",n),this._separator=P("div",t+"-separator",n),this._overlaysList=P("div",t+"-overlays",n),e.appendChild(n)},_getLayer:function(t){for(var e=0;e<this._layers.length;e++)if(this._layers[e]&&h(this._layers[e].layer)===t)return this._layers[e]},_addLayer:function(t,e,i){this._map&&t.on("add remove",this._onLayerChange,this),this._layers.push({layer:t,name:e,overlay:i}),this.options.sortLayers&&this._layers.sort(a(function(t,e){return this.options.sortFunction(t.layer,e.layer,t.name,e.name)},this)),this.options.autoZIndex&&t.setZIndex&&(this._lastZIndex++,t.setZIndex(this._lastZIndex)),this._expandIfNotCollapsed()},_update:function(){if(this._container){me(this._baseLayersList),me(this._overlaysList),this._layerControlInputs=[];for(var t,e,i,n=0,o=0;o<this._layers.length;o++)i=this._layers[o],this._addItem(i),e=e||i.overlay,t=t||!i.overlay,n+=i.overlay?0:1;this.options.hideSingleBase&&(this._baseLayersList.style.display=(t=t&&1<n)?"":"none"),this._separator.style.display=e&&t?"":"none"}return this},_onLayerChange:function(t){this._handlingClick||this._update();var e=this._getLayer(h(t.target)),t=e.overlay?"add"===t.type?"overlayadd":"overlayremove":"add"===t.type?"baselayerchange":null;t&&this._map.fire(t,e)},_createRadioElement:function(t,e){t='<input type="radio" class="leaflet-control-layers-selector" name="'+t+'"'+(e?' checked="checked"':"")+"/>",e=document.createElement("div");return e.innerHTML=t,e.firstChild},_addItem:function(t){var e,i=document.createElement("label"),n=this._map.hasLayer(t.layer),n=(t.overlay?((e=document.createElement("input")).type="checkbox",e.className="leaflet-control-layers-selector",e.defaultChecked=n):e=this._createRadioElement("leaflet-base-layers_"+h(this),n),this._layerControlInputs.push(e),e.layerId=h(t.layer),S(e,"click",this._onInputClick,this),document.createElement("span")),o=(n.innerHTML=" "+t.name,document.createElement("span"));return i.appendChild(o),o.appendChild(e),o.appendChild(n),(t.overlay?this._overlaysList:this._baseLayersList).appendChild(i),this._checkDisabledLayers(),i},_onInputClick:function(){if(!this._preventClick){var t,e,i=this._layerControlInputs,n=[],o=[];this._handlingClick=!0;for(var s=i.length-1;0<=s;s--)t=i[s],e=this._getLayer(t.layerId).layer,t.checked?n.push(e):t.checked||o.push(e);for(s=0;s<o.length;s++)this._map.hasLayer(o[s])&&this._map.removeLayer(o[s]);for(s=0;s<n.length;s++)this._map.hasLayer(n[s])||this._map.addLayer(n[s]);this._handlingClick=!1,this._refocusOnMap()}},_checkDisabledLayers:function(){for(var t,e,i=this._layerControlInputs,n=this._map.getZoom(),o=i.length-1;0<=o;o--)t=i[o],e=this._getLayer(t.layerId).layer,t.disabled=void 0!==e.options.minZoom&&n<e.options.minZoom||void 0!==e.options.maxZoom&&n>e.options.maxZoom},_expandIfNotCollapsed:function(){return this._map&&!this.options.collapsed&&this.expand(),this},_expandSafely:function(){var t=this._section,e=(this._preventClick=!0,S(t,"click",O),this.expand(),this);setTimeout(function(){k(t,"click",O),e._preventClick=!1})}})),qe=B.extend({options:{position:"topleft",zoomInText:'<span aria-hidden="true">+</span>',zoomInTitle:"Zoom in",zoomOutText:'<span aria-hidden="true">&#x2212;</span>',zoomOutTitle:"Zoom out"},onAdd:function(t){var e="leaflet-control-zoom",i=P("div",e+" leaflet-bar"),n=this.options;return this._zoomInButton=this._createButton(n.zoomInText,n.zoomInTitle,e+"-in",i,this._zoomIn),this._zoomOutButton=this._createButton(n.zoomOutText,n.zoomOutTitle,e+"-out",i,this._zoomOut),this._updateDisabled(),t.on("zoomend zoomlevelschange",this._updateDisabled,this),i},onRemove:function(t){t.off("zoomend zoomlevelschange",this._updateDisabled,this)},disable:function(){return this._disabled=!0,this._updateDisabled(),this},enable:function(){return this._disabled=!1,this._updateDisabled(),this},_zoomIn:function(t){!this._disabled&&this._map._zoom<this._map.getMaxZoom()&&this._map.zoomIn(this._map.options.zoomDelta*(t.shiftKey?3:1))},_zoomOut:function(t){!this._disabled&&this._map._zoom>this._map.getMinZoom()&&this._map.zoomOut(this._map.options.zoomDelta*(t.shiftKey?3:1))},_createButton:function(t,e,i,n,o){i=P("a",i,n);return i.innerHTML=t,i.href="#",i.title=e,i.setAttribute("role","button"),i.setAttribute("aria-label",e),Ie(i),S(i,"click",Re),S(i,"click",o,this),S(i,"click",this._refocusOnMap,this),i},_updateDisabled:function(){var t=this._map,e="leaflet-disabled";z(this._zoomInButton,e),z(this._zoomOutButton,e),this._zoomInButton.setAttribute("aria-disabled","false"),this._zoomOutButton.setAttribute("aria-disabled","false"),!this._disabled&&t._zoom!==t.getMinZoom()||(M(this._zoomOutButton,e),this._zoomOutButton.setAttribute("aria-disabled","true")),!this._disabled&&t._zoom!==t.getMaxZoom()||(M(this._zoomInButton,e),this._zoomInButton.setAttribute("aria-disabled","true"))}}),Ge=(A.mergeOptions({zoomControl:!0}),A.addInitHook(function(){this.options.zoomControl&&(this.zoomControl=new qe,this.addControl(this.zoomControl))}),B.extend({options:{position:"bottomleft",maxWidth:100,metric:!0,imperial:!0},onAdd:function(t){var e="leaflet-control-scale",i=P("div",e),n=this.options;return this._addScales(n,e+"-line",i),t.on(n.updateWhenIdle?"moveend":"move",this._update,this),t.whenReady(this._update,this),i},onRemove:function(t){t.off(this.options.updateWhenIdle?"moveend":"move",this._update,this)},_addScales:function(t,e,i){t.metric&&(this._mScale=P("div",e,i)),t.imperial&&(this._iScale=P("div",e,i))},_update:function(){var t=this._map,e=t.getSize().y/2,t=t.distance(t.containerPointToLatLng([0,e]),t.containerPointToLatLng([this.options.maxWidth,e]));this._updateScales(t)},_updateScales:function(t){this.options.metric&&t&&this._updateMetric(t),this.options.imperial&&t&&this._updateImperial(t)},_updateMetric:function(t){var e=this._getRoundNum(t);this._updateScale(this._mScale,e<1e3?e+" m":e/1e3+" km",e/t)},_updateImperial:function(t){var e,i,t=3.2808399*t;5280<t?(i=this._getRoundNum(e=t/5280),this._updateScale(this._iScale,i+" mi",i/e)):(i=this._getRoundNum(t),this._updateScale(this._iScale,i+" ft",i/t))},_updateScale:function(t,e,i){t.style.width=Math.round(this.options.maxWidth*i)+"px",t.innerHTML=e},_getRoundNum:function(t){var e=Math.pow(10,(Math.floor(t)+"").length-1),t=t/e;return e*(t=10<=t?10:5<=t?5:3<=t?3:2<=t?2:1)}})),Ke=B.extend({options:{position:"bottomright",prefix:'<a href="https://leafletjs.com" title="A JavaScript library for interactive maps">'+(b.inlineSvg?'<svg aria-hidden="true" xmlns="http://www.w3.org/2000/svg" width="12" height="8" viewBox="0 0 12 8" class="leaflet-attribution-flag"><path fill="#4C7BE1" d="M0 0h12v4H0z"/><path fill="#FFD500" d="M0 4h12v3H0z"/><path fill="#E0BC00" d="M0 7h12v1H0z"/></svg> ':"")+"Leaflet</a>"},initialize:function(t){c(this,t),this._attributions={}},onAdd:function(t){for(var e in(t.attributionControl=this)._container=P("div","leaflet-control-attribution"),Ie(this._container),t._layers)t._layers[e].getAttribution&&this.addAttribution(t._layers[e].getAttribution());return this._update(),t.on("layeradd",this._addAttribution,this),this._container},onRemove:function(t){t.off("layeradd",this._addAttribution,this)},_addAttribution:function(t){t.layer.getAttribution&&(this.addAttribution(t.layer.getAttribution()),t.layer.once("remove",function(){this.removeAttribution(t.layer.getAttribution())},this))},setPrefix:function(t){return this.options.prefix=t,this._update(),this},addAttribution:function(t){return t&&(this._attributions[t]||(this._attributions[t]=0),this._attributions[t]++,this._update()),this},removeAttribution:function(t){return t&&this._attributions[t]&&(this._attributions[t]--,this._update()),this},_update:function(){if(this._map){var t,e=[];for(t in this._attributions)this._attributions[t]&&e.push(t);var i=[];this.options.prefix&&i.push(this.options.prefix),e.length&&i.push(e.join(", ")),this._container.innerHTML=i.join(' <span aria-hidden="true">|</span> ')}}}),n=(A.mergeOptions({attributionControl:!0}),A.addInitHook(function(){this.options.attributionControl&&(new Ke).addTo(this)}),B.Layers=Ve,B.Zoom=qe,B.Scale=Ge,B.Attribution=Ke,Ue.layers=function(t,e,i){return new Ve(t,e,i)},Ue.zoom=function(t){return new qe(t)},Ue.scale=function(t){return new Ge(t)},Ue.attribution=function(t){return new Ke(t)},et.extend({initialize:function(t){this._map=t},enable:function(){return this._enabled||(this._enabled=!0,this.addHooks()),this},disable:function(){return this._enabled&&(this._enabled=!1,this.removeHooks()),this},enabled:function(){return!!this._enabled}})),ft=(n.addTo=function(t,e){return t.addHandler(e,this),this},{Events:e}),Ye=b.touch?"touchstart mousedown":"mousedown",Xe=it.extend({options:{clickTolerance:3},initialize:function(t,e,i,n){c(this,n),this._element=t,this._dragStartTarget=e||t,this._preventOutline=i},enable:function(){this._enabled||(S(this._dragStartTarget,Ye,this._onDown,this),this._enabled=!0)},disable:function(){this._enabled&&(Xe._dragging===this&&this.finishDrag(!0),k(this._dragStartTarget,Ye,this._onDown,this),this._enabled=!1,this._moved=!1)},_onDown:function(t){var e,i;this._enabled&&(this._moved=!1,ve(this._element,"leaflet-zoom-anim")||(t.touches&&1!==t.touches.length?Xe._dragging===this&&this.finishDrag():Xe._dragging||t.shiftKey||1!==t.which&&1!==t.button&&!t.touches||((Xe._dragging=this)._preventOutline&&Me(this._element),Le(),re(),this._moving||(this.fire("down"),i=t.touches?t.touches[0]:t,e=Ce(this._element),this._startPoint=new p(i.clientX,i.clientY),this._startPos=Pe(this._element),this._parentScale=Ze(e),i="mousedown"===t.type,S(document,i?"mousemove":"touchmove",this._onMove,this),S(document,i?"mouseup":"touchend touchcancel",this._onUp,this)))))},_onMove:function(t){var e;this._enabled&&(t.touches&&1<t.touches.length?this._moved=!0:!(e=new p((e=t.touches&&1===t.touches.length?t.touches[0]:t).clientX,e.clientY)._subtract(this._startPoint)).x&&!e.y||Math.abs(e.x)+Math.abs(e.y)<this.options.clickTolerance||(e.x/=this._parentScale.x,e.y/=this._parentScale.y,O(t),this._moved||(this.fire("dragstart"),this._moved=!0,M(document.body,"leaflet-dragging"),this._lastTarget=t.target||t.srcElement,window.SVGElementInstance&&this._lastTarget instanceof window.SVGElementInstance&&(this._lastTarget=this._lastTarget.correspondingUseElement),M(this._lastTarget,"leaflet-drag-target")),this._newPos=this._startPos.add(e),this._moving=!0,this._lastEvent=t,this._updatePosition()))},_updatePosition:function(){var t={originalEvent:this._lastEvent};this.fire("predrag",t),Z(this._element,this._newPos),this.fire("drag",t)},_onUp:function(){this._enabled&&this.finishDrag()},finishDrag:function(t){z(document.body,"leaflet-dragging"),this._lastTarget&&(z(this._lastTarget,"leaflet-drag-target"),this._lastTarget=null),k(document,"mousemove touchmove",this._onMove,this),k(document,"mouseup touchend touchcancel",this._onUp,this),Te(),ae();var e=this._moved&&this._moving;this._moving=!1,Xe._dragging=!1,e&&this.fire("dragend",{noInertia:t,distance:this._newPos.distanceTo(this._startPos)})}});function Je(t,e,i){for(var n,o,s,r,a,h,l,u=[1,4,2,8],c=0,d=t.length;c<d;c++)t[c]._code=si(t[c],e);for(s=0;s<4;s++){for(h=u[s],n=[],c=0,o=(d=t.length)-1;c<d;o=c++)r=t[c],a=t[o],r._code&h?a._code&h||((l=oi(a,r,h,e,i))._code=si(l,e),n.push(l)):(a._code&h&&((l=oi(a,r,h,e,i))._code=si(l,e),n.push(l)),n.push(r));t=n}return t}function $e(t,e){var i,n,o,s,r,a,h;if(!t||0===t.length)throw new Error("latlngs not passed");I(t)||(console.warn("latlngs are not flat! Only the first ring will be used"),t=t[0]);for(var l=w([0,0]),u=g(t),c=(u.getNorthWest().distanceTo(u.getSouthWest())*u.getNorthEast().distanceTo(u.getNorthWest())<1700&&(l=Qe(t)),t.length),d=[],_=0;_<c;_++){var p=w(t[_]);d.push(e.project(w([p.lat-l.lat,p.lng-l.lng])))}for(_=r=a=h=0,i=c-1;_<c;i=_++)n=d[_],o=d[i],s=n.y*o.x-o.y*n.x,a+=(n.x+o.x)*s,h+=(n.y+o.y)*s,r+=3*s;u=0===r?d[0]:[a/r,h/r],u=e.unproject(m(u));return w([u.lat+l.lat,u.lng+l.lng])}function Qe(t){for(var e=0,i=0,n=0,o=0;o<t.length;o++){var s=w(t[o]);e+=s.lat,i+=s.lng,n++}return w([e/n,i/n])}var ti,gt={__proto__:null,clipPolygon:Je,polygonCenter:$e,centroid:Qe};function ei(t,e){if(e&&t.length){var i=t=function(t,e){for(var i=[t[0]],n=1,o=0,s=t.length;n<s;n++)(function(t,e){var i=e.x-t.x,e=e.y-t.y;return i*i+e*e})(t[n],t[o])>e&&(i.push(t[n]),o=n);o<s-1&&i.push(t[s-1]);return i}(t,e=e*e),n=i.length,o=new(typeof Uint8Array!=void 0+""?Uint8Array:Array)(n);o[0]=o[n-1]=1,function t(e,i,n,o,s){var r,a,h,l=0;for(a=o+1;a<=s-1;a++)h=ri(e[a],e[o],e[s],!0),l<h&&(r=a,l=h);n<l&&(i[r]=1,t(e,i,n,o,r),t(e,i,n,r,s))}(i,o,e,0,n-1);var s,r=[];for(s=0;s<n;s++)o[s]&&r.push(i[s]);return r}return t.slice()}function ii(t,e,i){return Math.sqrt(ri(t,e,i,!0))}function ni(t,e,i,n,o){var s,r,a,h=n?ti:si(t,i),l=si(e,i);for(ti=l;;){if(!(h|l))return[t,e];if(h&l)return!1;a=si(r=oi(t,e,s=h||l,i,o),i),s===h?(t=r,h=a):(e=r,l=a)}}function oi(t,e,i,n,o){var s,r,a=e.x-t.x,e=e.y-t.y,h=n.min,n=n.max;return 8&i?(s=t.x+a*(n.y-t.y)/e,r=n.y):4&i?(s=t.x+a*(h.y-t.y)/e,r=h.y):2&i?(s=n.x,r=t.y+e*(n.x-t.x)/a):1&i&&(s=h.x,r=t.y+e*(h.x-t.x)/a),new p(s,r,o)}function si(t,e){var i=0;return t.x<e.min.x?i|=1:t.x>e.max.x&&(i|=2),t.y<e.min.y?i|=4:t.y>e.max.y&&(i|=8),i}function ri(t,e,i,n){var o=e.x,e=e.y,s=i.x-o,r=i.y-e,a=s*s+r*r;return 0<a&&(1<(a=((t.x-o)*s+(t.y-e)*r)/a)?(o=i.x,e=i.y):0<a&&(o+=s*a,e+=r*a)),s=t.x-o,r=t.y-e,n?s*s+r*r:new p(o,e)}function I(t){return!d(t[0])||"object"!=typeof t[0][0]&&void 0!==t[0][0]}function ai(t){return console.warn("Deprecated use of _flat, please use L.LineUtil.isFlat instead."),I(t)}function hi(t,e){var i,n,o,s,r,a;if(!t||0===t.length)throw new Error("latlngs not passed");I(t)||(console.warn("latlngs are not flat! Only the first ring will be used"),t=t[0]);for(var h=w([0,0]),l=g(t),u=(l.getNorthWest().distanceTo(l.getSouthWest())*l.getNorthEast().distanceTo(l.getNorthWest())<1700&&(h=Qe(t)),t.length),c=[],d=0;d<u;d++){var _=w(t[d]);c.push(e.project(w([_.lat-h.lat,_.lng-h.lng])))}for(i=d=0;d<u-1;d++)i+=c[d].distanceTo(c[d+1])/2;if(0===i)a=c[0];else for(n=d=0;d<u-1;d++)if(o=c[d],s=c[d+1],i<(n+=r=o.distanceTo(s))){a=[s.x-(r=(n-i)/r)*(s.x-o.x),s.y-r*(s.y-o.y)];break}l=e.unproject(m(a));return w([l.lat+h.lat,l.lng+h.lng])}var vt={__proto__:null,simplify:ei,pointToSegmentDistance:ii,closestPointOnSegment:function(t,e,i){return ri(t,e,i)},clipSegment:ni,_getEdgeIntersection:oi,_getBitCode:si,_sqClosestPointOnSegment:ri,isFlat:I,_flat:ai,polylineCenter:hi},yt={project:function(t){return new p(t.lng,t.lat)},unproject:function(t){return new v(t.y,t.x)},bounds:new f([-180,-90],[180,90])},xt={R:6378137,R_MINOR:6356752.314245179,bounds:new f([-20037508.34279,-15496570.73972],[20037508.34279,18764656.23138]),project:function(t){var e=Math.PI/180,i=this.R,n=t.lat*e,o=this.R_MINOR/i,o=Math.sqrt(1-o*o),s=o*Math.sin(n),s=Math.tan(Math.PI/4-n/2)/Math.pow((1-s)/(1+s),o/2),n=-i*Math.log(Math.max(s,1e-10));return new p(t.lng*e*i,n)},unproject:function(t){for(var e,i=180/Math.PI,n=this.R,o=this.R_MINOR/n,s=Math.sqrt(1-o*o),r=Math.exp(-t.y/n),a=Math.PI/2-2*Math.atan(r),h=0,l=.1;h<15&&1e-7<Math.abs(l);h++)e=s*Math.sin(a),e=Math.pow((1-e)/(1+e),s/2),a+=l=Math.PI/2-2*Math.atan(r*e)-a;return new v(a*i,t.x*i/n)}},wt={__proto__:null,LonLat:yt,Mercator:xt,SphericalMercator:rt},Pt=l({},st,{code:"EPSG:3395",projection:xt,transformation:ht(bt=.5/(Math.PI*xt.R),.5,-bt,.5)}),li=l({},st,{code:"EPSG:4326",projection:yt,transformation:ht(1/180,1,-1/180,.5)}),Lt=l({},ot,{projection:yt,transformation:ht(1,0,-1,0),scale:function(t){return Math.pow(2,t)},zoom:function(t){return Math.log(t)/Math.LN2},distance:function(t,e){var i=e.lng-t.lng,e=e.lat-t.lat;return Math.sqrt(i*i+e*e)},infinite:!0}),o=(ot.Earth=st,ot.EPSG3395=Pt,ot.EPSG3857=lt,ot.EPSG900913=ut,ot.EPSG4326=li,ot.Simple=Lt,it.extend({options:{pane:"overlayPane",attribution:null,bubblingMouseEvents:!0},addTo:function(t){return t.addLayer(this),this},remove:function(){return this.removeFrom(this._map||this._mapToAdd)},removeFrom:function(t){return t&&t.removeLayer(this),this},getPane:function(t){return this._map.getPane(t?this.options[t]||t:this.options.pane)},addInteractiveTarget:function(t){return this._map._targets[h(t)]=this},removeInteractiveTarget:function(t){return delete this._map._targets[h(t)],this},getAttribution:function(){return this.options.attribution},_layerAdd:function(t){var e,i=t.target;i.hasLayer(this)&&(this._map=i,this._zoomAnimated=i._zoomAnimated,this.getEvents&&(e=this.getEvents(),i.on(e,this),this.once("remove",function(){i.off(e,this)},this)),this.onAdd(i),this.fire("add"),i.fire("layeradd",{layer:this}))}})),ui=(A.include({addLayer:function(t){var e;if(t._layerAdd)return e=h(t),this._layers[e]||((this._layers[e]=t)._mapToAdd=this,t.beforeAdd&&t.beforeAdd(this),this.whenReady(t._layerAdd,t)),this;throw new Error("The provided object is not a Layer.")},removeLayer:function(t){var e=h(t);return this._layers[e]&&(this._loaded&&t.onRemove(this),delete this._layers[e],this._loaded&&(this.fire("layerremove",{layer:t}),t.fire("remove")),t._map=t._mapToAdd=null),this},hasLayer:function(t){return h(t)in this._layers},eachLayer:function(t,e){for(var i in this._layers)t.call(e,this._layers[i]);return this},_addLayers:function(t){for(var e=0,i=(t=t?d(t)?t:[t]:[]).length;e<i;e++)this.addLayer(t[e])},_addZoomLimit:function(t){isNaN(t.options.maxZoom)&&isNaN(t.options.minZoom)||(this._zoomBoundLayers[h(t)]=t,this._updateZoomLevels())},_removeZoomLimit:function(t){t=h(t);this._zoomBoundLayers[t]&&(delete this._zoomBoundLayers[t],this._updateZoomLevels())},_updateZoomLevels:function(){var t,e=1/0,i=-1/0,n=this._getZoomSpan();for(t in this._zoomBoundLayers)var o=this._zoomBoundLayers[t].options,e=void 0===o.minZoom?e:Math.min(e,o.minZoom),i=void 0===o.maxZoom?i:Math.max(i,o.maxZoom);this._layersMaxZoom=i===-1/0?void 0:i,this._layersMinZoom=e===1/0?void 0:e,n!==this._getZoomSpan()&&this.fire("zoomlevelschange"),void 0===this.options.maxZoom&&this._layersMaxZoom&&this.getZoom()>this._layersMaxZoom&&this.setZoom(this._layersMaxZoom),void 0===this.options.minZoom&&this._layersMinZoom&&this.getZoom()<this._layersMinZoom&&this.setZoom(this._layersMinZoom)}}),o.extend({initialize:function(t,e){var i,n;if(c(this,e),this._layers={},t)for(i=0,n=t.length;i<n;i++)this.addLayer(t[i])},addLayer:function(t){var e=this.getLayerId(t);return this._layers[e]=t,this._map&&this._map.addLayer(t),this},removeLayer:function(t){t=t in this._layers?t:this.getLayerId(t);return this._map&&this._layers[t]&&this._map.removeLayer(this._layers[t]),delete this._layers[t],this},hasLayer:function(t){return("number"==typeof t?t:this.getLayerId(t))in this._layers},clearLayers:function(){return this.eachLayer(this.removeLayer,this)},invoke:function(t){var e,i,n=Array.prototype.slice.call(arguments,1);for(e in this._layers)(i=this._layers[e])[t]&&i[t].apply(i,n);return this},onAdd:function(t){this.eachLayer(t.addLayer,t)},onRemove:function(t){this.eachLayer(t.removeLayer,t)},eachLayer:function(t,e){for(var i in this._layers)t.call(e,this._layers[i]);return this},getLayer:function(t){return this._layers[t]},getLayers:function(){var t=[];return this.eachLayer(t.push,t),t},setZIndex:function(t){return this.invoke("setZIndex",t)},getLayerId:h})),ci=ui.extend({addLayer:function(t){return this.hasLayer(t)?this:(t.addEventParent(this),ui.prototype.addLayer.call(this,t),this.fire("layeradd",{layer:t}))},removeLayer:function(t){return this.hasLayer(t)?((t=t in this._layers?this._layers[t]:t).removeEventParent(this),ui.prototype.removeLayer.call(this,t),this.fire("layerremove",{layer:t})):this},setStyle:function(t){return this.invoke("setStyle",t)},bringToFront:function(){return this.invoke("bringToFront")},bringToBack:function(){return this.invoke("bringToBack")},getBounds:function(){var t,e=new s;for(t in this._layers){var i=this._layers[t];e.extend(i.getBounds?i.getBounds():i.getLatLng())}return e}}),di=et.extend({options:{popupAnchor:[0,0],tooltipAnchor:[0,0],crossOrigin:!1},initialize:function(t){c(this,t)},createIcon:function(t){return this._createIcon("icon",t)},createShadow:function(t){return this._createIcon("shadow",t)},_createIcon:function(t,e){var i=this._getIconUrl(t);if(i)return i=this._createImg(i,e&&"IMG"===e.tagName?e:null),this._setIconStyles(i,t),!this.options.crossOrigin&&""!==this.options.crossOrigin||(i.crossOrigin=!0===this.options.crossOrigin?"":this.options.crossOrigin),i;if("icon"===t)throw new Error("iconUrl not set in Icon options (see the docs).");return null},_setIconStyles:function(t,e){var i=this.options,n=i[e+"Size"],n=m(n="number"==typeof n?[n,n]:n),o=m("shadow"===e&&i.shadowAnchor||i.iconAnchor||n&&n.divideBy(2,!0));t.className="leaflet-marker-"+e+" "+(i.className||""),o&&(t.style.marginLeft=-o.x+"px",t.style.marginTop=-o.y+"px"),n&&(t.style.width=n.x+"px",t.style.height=n.y+"px")},_createImg:function(t,e){return(e=e||document.createElement("img")).src=t,e},_getIconUrl:function(t){return b.retina&&this.options[t+"RetinaUrl"]||this.options[t+"Url"]}});var _i=di.extend({options:{iconUrl:"marker-icon.png",iconRetinaUrl:"marker-icon-2x.png",shadowUrl:"marker-shadow.png",iconSize:[25,41],iconAnchor:[12,41],popupAnchor:[1,-34],tooltipAnchor:[16,-28],shadowSize:[41,41]},_getIconUrl:function(t){return"string"!=typeof _i.imagePath&&(_i.imagePath=this._detectIconPath()),(this.options.imagePath||_i.imagePath)+di.prototype._getIconUrl.call(this,t)},_stripUrl:function(t){function e(t,e,i){return(e=e.exec(t))&&e[i]}return(t=e(t,/^url\((['"])?(.+)\1\)$/,2))&&e(t,/^(.*)marker-icon\.png$/,1)},_detectIconPath:function(){var t=P("div","leaflet-default-icon-path",document.body),e=pe(t,"background-image")||pe(t,"backgroundImage");return document.body.removeChild(t),(e=this._stripUrl(e))?e:(t=document.querySelector('link[href$="leaflet.css"]'))?t.href.substring(0,t.href.length-"leaflet.css".length-1):""}}),pi=n.extend({initialize:function(t){this._marker=t},addHooks:function(){var t=this._marker._icon;this._draggable||(this._draggable=new Xe(t,t,!0)),this._draggable.on({dragstart:this._onDragStart,predrag:this._onPreDrag,drag:this._onDrag,dragend:this._onDragEnd},this).enable(),M(t,"leaflet-marker-draggable")},removeHooks:function(){this._draggable.off({dragstart:this._onDragStart,predrag:this._onPreDrag,drag:this._onDrag,dragend:this._onDragEnd},this).disable(),this._marker._icon&&z(this._marker._icon,"leaflet-marker-draggable")},moved:function(){return this._draggable&&this._draggable._moved},_adjustPan:function(t){var e=this._marker,i=e._map,n=this._marker.options.autoPanSpeed,o=this._marker.options.autoPanPadding,s=Pe(e._icon),r=i.getPixelBounds(),a=i.getPixelOrigin(),a=_(r.min._subtract(a).add(o),r.max._subtract(a).subtract(o));a.contains(s)||(o=m((Math.max(a.max.x,s.x)-a.max.x)/(r.max.x-a.max.x)-(Math.min(a.min.x,s.x)-a.min.x)/(r.min.x-a.min.x),(Math.max(a.max.y,s.y)-a.max.y)/(r.max.y-a.max.y)-(Math.min(a.min.y,s.y)-a.min.y)/(r.min.y-a.min.y)).multiplyBy(n),i.panBy(o,{animate:!1}),this._draggable._newPos._add(o),this._draggable._startPos._add(o),Z(e._icon,this._draggable._newPos),this._onDrag(t),this._panRequest=x(this._adjustPan.bind(this,t)))},_onDragStart:function(){this._oldLatLng=this._marker.getLatLng(),this._marker.closePopup&&this._marker.closePopup(),this._marker.fire("movestart").fire("dragstart")},_onPreDrag:function(t){this._marker.options.autoPan&&(r(this._panRequest),this._panRequest=x(this._adjustPan.bind(this,t)))},_onDrag:function(t){var e=this._marker,i=e._shadow,n=Pe(e._icon),o=e._map.layerPointToLatLng(n);i&&Z(i,n),e._latlng=o,t.latlng=o,t.oldLatLng=this._oldLatLng,e.fire("move",t).fire("drag",t)},_onDragEnd:function(t){r(this._panRequest),delete this._oldLatLng,this._marker.fire("moveend").fire("dragend",t)}}),mi=o.extend({options:{icon:new _i,interactive:!0,keyboard:!0,title:"",alt:"Marker",zIndexOffset:0,opacity:1,riseOnHover:!1,riseOffset:250,pane:"markerPane",shadowPane:"shadowPane",bubblingMouseEvents:!1,autoPanOnFocus:!0,draggable:!1,autoPan:!1,autoPanPadding:[50,50],autoPanSpeed:10},initialize:function(t,e){c(this,e),this._latlng=w(t)},onAdd:function(t){this._zoomAnimated=this._zoomAnimated&&t.options.markerZoomAnimation,this._zoomAnimated&&t.on("zoomanim",this._animateZoom,this),this._initIcon(),this.update()},onRemove:function(t){this.dragging&&this.dragging.enabled()&&(this.options.draggable=!0,this.dragging.removeHooks()),delete this.dragging,this._zoomAnimated&&t.off("zoomanim",this._animateZoom,this),this._removeIcon(),this._removeShadow()},getEvents:function(){return{zoom:this.update,viewreset:this.update}},getLatLng:function(){return this._latlng},setLatLng:function(t){var e=this._latlng;return this._latlng=w(t),this.update(),this.fire("move",{oldLatLng:e,latlng:this._latlng})},setZIndexOffset:function(t){return this.options.zIndexOffset=t,this.update()},getIcon:function(){return this.options.icon},setIcon:function(t){return this.options.icon=t,this._map&&(this._initIcon(),this.update()),this._popup&&this.bindPopup(this._popup,this._popup.options),this},getElement:function(){return this._icon},update:function(){var t;return this._icon&&this._map&&(t=this._map.latLngToLayerPoint(this._latlng).round(),this._setPos(t)),this},_initIcon:function(){var t=this.options,e="leaflet-zoom-"+(this._zoomAnimated?"animated":"hide"),i=t.icon.createIcon(this._icon),n=!1,i=(i!==this._icon&&(this._icon&&this._removeIcon(),n=!0,t.title&&(i.title=t.title),"IMG"===i.tagName&&(i.alt=t.alt||"")),M(i,e),t.keyboard&&(i.tabIndex="0",i.setAttribute("role","button")),this._icon=i,t.riseOnHover&&this.on({mouseover:this._bringToFront,mouseout:this._resetZIndex}),this.options.autoPanOnFocus&&S(i,"focus",this._panOnFocus,this),t.icon.createShadow(this._shadow)),o=!1;i!==this._shadow&&(this._removeShadow(),o=!0),i&&(M(i,e),i.alt=""),this._shadow=i,t.opacity<1&&this._updateOpacity(),n&&this.getPane().appendChild(this._icon),this._initInteraction(),i&&o&&this.getPane(t.shadowPane).appendChild(this._shadow)},_removeIcon:function(){this.options.riseOnHover&&this.off({mouseover:this._bringToFront,mouseout:this._resetZIndex}),this.options.autoPanOnFocus&&k(this._icon,"focus",this._panOnFocus,this),T(this._icon),this.removeInteractiveTarget(this._icon),this._icon=null},_removeShadow:function(){this._shadow&&T(this._shadow),this._shadow=null},_setPos:function(t){this._icon&&Z(this._icon,t),this._shadow&&Z(this._shadow,t),this._zIndex=t.y+this.options.zIndexOffset,this._resetZIndex()},_updateZIndex:function(t){this._icon&&(this._icon.style.zIndex=this._zIndex+t)},_animateZoom:function(t){t=this._map._latLngToNewLayerPoint(this._latlng,t.zoom,t.center).round();this._setPos(t)},_initInteraction:function(){var t;this.options.interactive&&(M(this._icon,"leaflet-interactive"),this.addInteractiveTarget(this._icon),pi&&(t=this.options.draggable,this.dragging&&(t=this.dragging.enabled(),this.dragging.disable()),this.dragging=new pi(this),t&&this.dragging.enable()))},setOpacity:function(t){return this.options.opacity=t,this._map&&this._updateOpacity(),this},_updateOpacity:function(){var t=this.options.opacity;this._icon&&C(this._icon,t),this._shadow&&C(this._shadow,t)},_bringToFront:function(){this._updateZIndex(this.options.riseOffset)},_resetZIndex:function(){this._updateZIndex(0)},_panOnFocus:function(){var t,e,i=this._map;i&&(t=(e=this.options.icon.options).iconSize?m(e.iconSize):m(0,0),e=e.iconAnchor?m(e.iconAnchor):m(0,0),i.panInside(this._latlng,{paddingTopLeft:e,paddingBottomRight:t.subtract(e)}))},_getPopupAnchor:function(){return this.options.icon.options.popupAnchor},_getTooltipAnchor:function(){return this.options.icon.options.tooltipAnchor}});var fi=o.extend({options:{stroke:!0,color:"#3388ff",weight:3,opacity:1,lineCap:"round",lineJoin:"round",dashArray:null,dashOffset:null,fill:!1,fillColor:null,fillOpacity:.2,fillRule:"evenodd",interactive:!0,bubblingMouseEvents:!0},beforeAdd:function(t){this._renderer=t.getRenderer(this)},onAdd:function(){this._renderer._initPath(this),this._reset(),this._renderer._addPath(this)},onRemove:function(){this._renderer._removePath(this)},redraw:function(){return this._map&&this._renderer._updatePath(this),this},setStyle:function(t){return c(this,t),this._renderer&&(this._renderer._updateStyle(this),this.options.stroke&&t&&Object.prototype.hasOwnProperty.call(t,"weight")&&this._updateBounds()),this},bringToFront:function(){return this._renderer&&this._renderer._bringToFront(this),this},bringToBack:function(){return this._renderer&&this._renderer._bringToBack(this),this},getElement:function(){return this._path},_reset:function(){this._project(),this._update()},_clickTolerance:function(){return(this.options.stroke?this.options.weight/2:0)+(this._renderer.options.tolerance||0)}}),gi=fi.extend({options:{fill:!0,radius:10},initialize:function(t,e){c(this,e),this._latlng=w(t),this._radius=this.options.radius},setLatLng:function(t){var e=this._latlng;return this._latlng=w(t),this.redraw(),this.fire("move",{oldLatLng:e,latlng:this._latlng})},getLatLng:function(){return this._latlng},setRadius:function(t){return this.options.radius=this._radius=t,this.redraw()},getRadius:function(){return this._radius},setStyle:function(t){var e=t&&t.radius||this._radius;return fi.prototype.setStyle.call(this,t),this.setRadius(e),this},_project:function(){this._point=this._map.latLngToLayerPoint(this._latlng),this._updateBounds()},_updateBounds:function(){var t=this._radius,e=this._radiusY||t,i=this._clickTolerance(),t=[t+i,e+i];this._pxBounds=new f(this._point.subtract(t),this._point.add(t))},_update:function(){this._map&&this._updatePath()},_updatePath:function(){this._renderer._updateCircle(this)},_empty:function(){return this._radius&&!this._renderer._bounds.intersects(this._pxBounds)},_containsPoint:function(t){return t.distanceTo(this._point)<=this._radius+this._clickTolerance()}});var vi=gi.extend({initialize:function(t,e,i){if(c(this,e="number"==typeof e?l({},i,{radius:e}):e),this._latlng=w(t),isNaN(this.options.radius))throw new Error("Circle radius cannot be NaN");this._mRadius=this.options.radius},setRadius:function(t){return this._mRadius=t,this.redraw()},getRadius:function(){return this._mRadius},getBounds:function(){var t=[this._radius,this._radiusY||this._radius];return new s(this._map.layerPointToLatLng(this._point.subtract(t)),this._map.layerPointToLatLng(this._point.add(t)))},setStyle:fi.prototype.setStyle,_project:function(){var t,e,i,n,o,s=this._latlng.lng,r=this._latlng.lat,a=this._map,h=a.options.crs;h.distance===st.distance?(n=Math.PI/180,o=this._mRadius/st.R/n,t=a.project([r+o,s]),e=a.project([r-o,s]),e=t.add(e).divideBy(2),i=a.unproject(e).lat,n=Math.acos((Math.cos(o*n)-Math.sin(r*n)*Math.sin(i*n))/(Math.cos(r*n)*Math.cos(i*n)))/n,!isNaN(n)&&0!==n||(n=o/Math.cos(Math.PI/180*r)),this._point=e.subtract(a.getPixelOrigin()),this._radius=isNaN(n)?0:e.x-a.project([i,s-n]).x,this._radiusY=e.y-t.y):(o=h.unproject(h.project(this._latlng).subtract([this._mRadius,0])),this._point=a.latLngToLayerPoint(this._latlng),this._radius=this._point.x-a.latLngToLayerPoint(o).x),this._updateBounds()}});var yi=fi.extend({options:{smoothFactor:1,noClip:!1},initialize:function(t,e){c(this,e),this._setLatLngs(t)},getLatLngs:function(){return this._latlngs},setLatLngs:function(t){return this._setLatLngs(t),this.redraw()},isEmpty:function(){return!this._latlngs.length},closestLayerPoint:function(t){for(var e=1/0,i=null,n=ri,o=0,s=this._parts.length;o<s;o++)for(var r=this._parts[o],a=1,h=r.length;a<h;a++){var l,u,c=n(t,l=r[a-1],u=r[a],!0);c<e&&(e=c,i=n(t,l,u))}return i&&(i.distance=Math.sqrt(e)),i},getCenter:function(){if(this._map)return hi(this._defaultShape(),this._map.options.crs);throw new Error("Must add layer to map before using getCenter()")},getBounds:function(){return this._bounds},addLatLng:function(t,e){return e=e||this._defaultShape(),t=w(t),e.push(t),this._bounds.extend(t),this.redraw()},_setLatLngs:function(t){this._bounds=new s,this._latlngs=this._convertLatLngs(t)},_defaultShape:function(){return I(this._latlngs)?this._latlngs:this._latlngs[0]},_convertLatLngs:function(t){for(var e=[],i=I(t),n=0,o=t.length;n<o;n++)i?(e[n]=w(t[n]),this._bounds.extend(e[n])):e[n]=this._convertLatLngs(t[n]);return e},_project:function(){var t=new f;this._rings=[],this._projectLatlngs(this._latlngs,this._rings,t),this._bounds.isValid()&&t.isValid()&&(this._rawPxBounds=t,this._updateBounds())},_updateBounds:function(){var t=this._clickTolerance(),t=new p(t,t);this._rawPxBounds&&(this._pxBounds=new f([this._rawPxBounds.min.subtract(t),this._rawPxBounds.max.add(t)]))},_projectLatlngs:function(t,e,i){var n,o,s=t[0]instanceof v,r=t.length;if(s){for(o=[],n=0;n<r;n++)o[n]=this._map.latLngToLayerPoint(t[n]),i.extend(o[n]);e.push(o)}else for(n=0;n<r;n++)this._projectLatlngs(t[n],e,i)},_clipPoints:function(){var t=this._renderer._bounds;if(this._parts=[],this._pxBounds&&this._pxBounds.intersects(t))if(this.options.noClip)this._parts=this._rings;else for(var e,i,n,o,s=this._parts,r=0,a=0,h=this._rings.length;r<h;r++)for(e=0,i=(o=this._rings[r]).length;e<i-1;e++)(n=ni(o[e],o[e+1],t,e,!0))&&(s[a]=s[a]||[],s[a].push(n[0]),n[1]===o[e+1]&&e!==i-2||(s[a].push(n[1]),a++))},_simplifyPoints:function(){for(var t=this._parts,e=this.options.smoothFactor,i=0,n=t.length;i<n;i++)t[i]=ei(t[i],e)},_update:function(){this._map&&(this._clipPoints(),this._simplifyPoints(),this._updatePath())},_updatePath:function(){this._renderer._updatePoly(this)},_containsPoint:function(t,e){var i,n,o,s,r,a,h=this._clickTolerance();if(this._pxBounds&&this._pxBounds.contains(t))for(i=0,s=this._parts.length;i<s;i++)for(n=0,o=(r=(a=this._parts[i]).length)-1;n<r;o=n++)if((e||0!==n)&&ii(t,a[o],a[n])<=h)return!0;return!1}});yi._flat=ai;var xi=yi.extend({options:{fill:!0},isEmpty:function(){return!this._latlngs.length||!this._latlngs[0].length},getCenter:function(){if(this._map)return $e(this._defaultShape(),this._map.options.crs);throw new Error("Must add layer to map before using getCenter()")},_convertLatLngs:function(t){var t=yi.prototype._convertLatLngs.call(this,t),e=t.length;return 2<=e&&t[0]instanceof v&&t[0].equals(t[e-1])&&t.pop(),t},_setLatLngs:function(t){yi.prototype._setLatLngs.call(this,t),I(this._latlngs)&&(this._latlngs=[this._latlngs])},_defaultShape:function(){return(I(this._latlngs[0])?this._latlngs:this._latlngs[0])[0]},_clipPoints:function(){var t=this._renderer._bounds,e=this.options.weight,e=new p(e,e),t=new f(t.min.subtract(e),t.max.add(e));if(this._parts=[],this._pxBounds&&this._pxBounds.intersects(t))if(this.options.noClip)this._parts=this._rings;else for(var i,n=0,o=this._rings.length;n<o;n++)(i=Je(this._rings[n],t,!0)).length&&this._parts.push(i)},_updatePath:function(){this._renderer._updatePoly(this,!0)},_containsPoint:function(t){var e,i,n,o,s,r,a,h,l=!1;if(!this._pxBounds||!this._pxBounds.contains(t))return!1;for(o=0,a=this._parts.length;o<a;o++)for(s=0,r=(h=(e=this._parts[o]).length)-1;s<h;r=s++)i=e[s],n=e[r],i.y>t.y!=n.y>t.y&&t.x<(n.x-i.x)*(t.y-i.y)/(n.y-i.y)+i.x&&(l=!l);return l||yi.prototype._containsPoint.call(this,t,!0)}});var wi=ci.extend({initialize:function(t,e){c(this,e),this._layers={},t&&this.addData(t)},addData:function(t){var e,i,n,o=d(t)?t:t.features;if(o){for(e=0,i=o.length;e<i;e++)((n=o[e]).geometries||n.geometry||n.features||n.coordinates)&&this.addData(n);return this}var s,r=this.options;return(!r.filter||r.filter(t))&&(s=bi(t,r))?(s.feature=Zi(t),s.defaultOptions=s.options,this.resetStyle(s),r.onEachFeature&&r.onEachFeature(t,s),this.addLayer(s)):this},resetStyle:function(t){return void 0===t?this.eachLayer(this.resetStyle,this):(t.options=l({},t.defaultOptions),this._setLayerStyle(t,this.options.style),this)},setStyle:function(e){return this.eachLayer(function(t){this._setLayerStyle(t,e)},this)},_setLayerStyle:function(t,e){t.setStyle&&("function"==typeof e&&(e=e(t.feature)),t.setStyle(e))}});function bi(t,e){var i,n,o,s,r="Feature"===t.type?t.geometry:t,a=r?r.coordinates:null,h=[],l=e&&e.pointToLayer,u=e&&e.coordsToLatLng||Li;if(!a&&!r)return null;switch(r.type){case"Point":return Pi(l,t,i=u(a),e);case"MultiPoint":for(o=0,s=a.length;o<s;o++)i=u(a[o]),h.push(Pi(l,t,i,e));return new ci(h);case"LineString":case"MultiLineString":return n=Ti(a,"LineString"===r.type?0:1,u),new yi(n,e);case"Polygon":case"MultiPolygon":return n=Ti(a,"Polygon"===r.type?1:2,u),new xi(n,e);case"GeometryCollection":for(o=0,s=r.geometries.length;o<s;o++){var c=bi({geometry:r.geometries[o],type:"Feature",properties:t.properties},e);c&&h.push(c)}return new ci(h);case"FeatureCollection":for(o=0,s=r.features.length;o<s;o++){var d=bi(r.features[o],e);d&&h.push(d)}return new ci(h);default:throw new Error("Invalid GeoJSON object.")}}function Pi(t,e,i,n){return t?t(e,i):new mi(i,n&&n.markersInheritOptions&&n)}function Li(t){return new v(t[1],t[0],t[2])}function Ti(t,e,i){for(var n,o=[],s=0,r=t.length;s<r;s++)n=e?Ti(t[s],e-1,i):(i||Li)(t[s]),o.push(n);return o}function Mi(t,e){return void 0!==(t=w(t)).alt?[i(t.lng,e),i(t.lat,e),i(t.alt,e)]:[i(t.lng,e),i(t.lat,e)]}function zi(t,e,i,n){for(var o=[],s=0,r=t.length;s<r;s++)o.push(e?zi(t[s],I(t[s])?0:e-1,i,n):Mi(t[s],n));return!e&&i&&0<o.length&&o.push(o[0].slice()),o}function Ci(t,e){return t.feature?l({},t.feature,{geometry:e}):Zi(e)}function Zi(t){return"Feature"===t.type||"FeatureCollection"===t.type?t:{type:"Feature",properties:{},geometry:t}}Tt={toGeoJSON:function(t){return Ci(this,{type:"Point",coordinates:Mi(this.getLatLng(),t)})}};function Si(t,e){return new wi(t,e)}mi.include(Tt),vi.include(Tt),gi.include(Tt),yi.include({toGeoJSON:function(t){var e=!I(this._latlngs);return Ci(this,{type:(e?"Multi":"")+"LineString",coordinates:zi(this._latlngs,e?1:0,!1,t)})}}),xi.include({toGeoJSON:function(t){var e=!I(this._latlngs),i=e&&!I(this._latlngs[0]),t=zi(this._latlngs,i?2:e?1:0,!0,t);return Ci(this,{type:(i?"Multi":"")+"Polygon",coordinates:t=e?t:[t]})}}),ui.include({toMultiPoint:function(e){var i=[];return this.eachLayer(function(t){i.push(t.toGeoJSON(e).geometry.coordinates)}),Ci(this,{type:"MultiPoint",coordinates:i})},toGeoJSON:function(e){var i,n,t=this.feature&&this.feature.geometry&&this.feature.geometry.type;return"MultiPoint"===t?this.toMultiPoint(e):(i="GeometryCollection"===t,n=[],this.eachLayer(function(t){t.toGeoJSON&&(t=t.toGeoJSON(e),i?n.push(t.geometry):"FeatureCollection"===(t=Zi(t)).type?n.push.apply(n,t.features):n.push(t))}),i?Ci(this,{geometries:n,type:"GeometryCollection"}):{type:"FeatureCollection",features:n})}});var Mt=Si,Ei=o.extend({options:{opacity:1,alt:"",interactive:!1,crossOrigin:!1,errorOverlayUrl:"",zIndex:1,className:""},initialize:function(t,e,i){this._url=t,this._bounds=g(e),c(this,i)},onAdd:function(){this._image||(this._initImage(),this.options.opacity<1&&this._updateOpacity()),this.options.interactive&&(M(this._image,"leaflet-interactive"),this.addInteractiveTarget(this._image)),this.getPane().appendChild(this._image),this._reset()},onRemove:function(){T(this._image),this.options.interactive&&this.removeInteractiveTarget(this._image)},setOpacity:function(t){return this.options.opacity=t,this._image&&this._updateOpacity(),this},setStyle:function(t){return t.opacity&&this.setOpacity(t.opacity),this},bringToFront:function(){return this._map&&fe(this._image),this},bringToBack:function(){return this._map&&ge(this._image),this},setUrl:function(t){return this._url=t,this._image&&(this._image.src=t),this},setBounds:function(t){return this._bounds=g(t),this._map&&this._reset(),this},getEvents:function(){var t={zoom:this._reset,viewreset:this._reset};return this._zoomAnimated&&(t.zoomanim=this._animateZoom),t},setZIndex:function(t){return this.options.zIndex=t,this._updateZIndex(),this},getBounds:function(){return this._bounds},getElement:function(){return this._image},_initImage:function(){var t="IMG"===this._url.tagName,e=this._image=t?this._url:P("img");M(e,"leaflet-image-layer"),this._zoomAnimated&&M(e,"leaflet-zoom-animated"),this.options.className&&M(e,this.options.className),e.onselectstart=u,e.onmousemove=u,e.onload=a(this.fire,this,"load"),e.onerror=a(this._overlayOnError,this,"error"),!this.options.crossOrigin&&""!==this.options.crossOrigin||(e.crossOrigin=!0===this.options.crossOrigin?"":this.options.crossOrigin),this.options.zIndex&&this._updateZIndex(),t?this._url=e.src:(e.src=this._url,e.alt=this.options.alt)},_animateZoom:function(t){var e=this._map.getZoomScale(t.zoom),t=this._map._latLngBoundsToNewLayerBounds(this._bounds,t.zoom,t.center).min;be(this._image,t,e)},_reset:function(){var t=this._image,e=new f(this._map.latLngToLayerPoint(this._bounds.getNorthWest()),this._map.latLngToLayerPoint(this._bounds.getSouthEast())),i=e.getSize();Z(t,e.min),t.style.width=i.x+"px",t.style.height=i.y+"px"},_updateOpacity:function(){C(this._image,this.options.opacity)},_updateZIndex:function(){this._image&&void 0!==this.options.zIndex&&null!==this.options.zIndex&&(this._image.style.zIndex=this.options.zIndex)},_overlayOnError:function(){this.fire("error");var t=this.options.errorOverlayUrl;t&&this._url!==t&&(this._url=t,this._image.src=t)},getCenter:function(){return this._bounds.getCenter()}}),ki=Ei.extend({options:{autoplay:!0,loop:!0,keepAspectRatio:!0,muted:!1,playsInline:!0},_initImage:function(){var t="VIDEO"===this._url.tagName,e=this._image=t?this._url:P("video");if(M(e,"leaflet-image-layer"),this._zoomAnimated&&M(e,"leaflet-zoom-animated"),this.options.className&&M(e,this.options.className),e.onselectstart=u,e.onmousemove=u,e.onloadeddata=a(this.fire,this,"load"),t){for(var i=e.getElementsByTagName("source"),n=[],o=0;o<i.length;o++)n.push(i[o].src);this._url=0<i.length?n:[e.src]}else{d(this._url)||(this._url=[this._url]),!this.options.keepAspectRatio&&Object.prototype.hasOwnProperty.call(e.style,"objectFit")&&(e.style.objectFit="fill"),e.autoplay=!!this.options.autoplay,e.loop=!!this.options.loop,e.muted=!!this.options.muted,e.playsInline=!!this.options.playsInline;for(var s=0;s<this._url.length;s++){var r=P("source");r.src=this._url[s],e.appendChild(r)}}}});var Oi=Ei.extend({_initImage:function(){var t=this._image=this._url;M(t,"leaflet-image-layer"),this._zoomAnimated&&M(t,"leaflet-zoom-animated"),this.options.className&&M(t,this.options.className),t.onselectstart=u,t.onmousemove=u}});var Ai=o.extend({options:{interactive:!1,offset:[0,0],className:"",pane:void 0,content:""},initialize:function(t,e){t&&(t instanceof v||d(t))?(this._latlng=w(t),c(this,e)):(c(this,t),this._source=e),this.options.content&&(this._content=this.options.content)},openOn:function(t){return(t=arguments.length?t:this._source._map).hasLayer(this)||t.addLayer(this),this},close:function(){return this._map&&this._map.removeLayer(this),this},toggle:function(t){return this._map?this.close():(arguments.length?this._source=t:t=this._source,this._prepareOpen(),this.openOn(t._map)),this},onAdd:function(t){this._zoomAnimated=t._zoomAnimated,this._container||this._initLayout(),t._fadeAnimated&&C(this._container,0),clearTimeout(this._removeTimeout),this.getPane().appendChild(this._container),this.update(),t._fadeAnimated&&C(this._container,1),this.bringToFront(),this.options.interactive&&(M(this._container,"leaflet-interactive"),this.addInteractiveTarget(this._container))},onRemove:function(t){t._fadeAnimated?(C(this._container,0),this._removeTimeout=setTimeout(a(T,void 0,this._container),200)):T(this._container),this.options.interactive&&(z(this._container,"leaflet-interactive"),this.removeInteractiveTarget(this._container))},getLatLng:function(){return this._latlng},setLatLng:function(t){return this._latlng=w(t),this._map&&(this._updatePosition(),this._adjustPan()),this},getContent:function(){return this._content},setContent:function(t){return this._content=t,this.update(),this},getElement:function(){return this._container},update:function(){this._map&&(this._container.style.visibility="hidden",this._updateContent(),this._updateLayout(),this._updatePosition(),this._container.style.visibility="",this._adjustPan())},getEvents:function(){var t={zoom:this._updatePosition,viewreset:this._updatePosition};return this._zoomAnimated&&(t.zoomanim=this._animateZoom),t},isOpen:function(){return!!this._map&&this._map.hasLayer(this)},bringToFront:function(){return this._map&&fe(this._container),this},bringToBack:function(){return this._map&&ge(this._container),this},_prepareOpen:function(t){if(!(i=this._source)._map)return!1;if(i instanceof ci){var e,i=null,n=this._source._layers;for(e in n)if(n[e]._map){i=n[e];break}if(!i)return!1;this._source=i}if(!t)if(i.getCenter)t=i.getCenter();else if(i.getLatLng)t=i.getLatLng();else{if(!i.getBounds)throw new Error("Unable to get source layer LatLng.");t=i.getBounds().getCenter()}return this.setLatLng(t),this._map&&this.update(),!0},_updateContent:function(){if(this._content){var t=this._contentNode,e="function"==typeof this._content?this._content(this._source||this):this._content;if("string"==typeof e)t.innerHTML=e;else{for(;t.hasChildNodes();)t.removeChild(t.firstChild);t.appendChild(e)}this.fire("contentupdate")}},_updatePosition:function(){var t,e,i;this._map&&(e=this._map.latLngToLayerPoint(this._latlng),t=m(this.options.offset),i=this._getAnchor(),this._zoomAnimated?Z(this._container,e.add(i)):t=t.add(e).add(i),e=this._containerBottom=-t.y,i=this._containerLeft=-Math.round(this._containerWidth/2)+t.x,this._container.style.bottom=e+"px",this._container.style.left=i+"px")},_getAnchor:function(){return[0,0]}}),Bi=(A.include({_initOverlay:function(t,e,i,n){var o=e;return o instanceof t||(o=new t(n).setContent(e)),i&&o.setLatLng(i),o}}),o.include({_initOverlay:function(t,e,i,n){var o=i;return o instanceof t?(c(o,n),o._source=this):(o=e&&!n?e:new t(n,this)).setContent(i),o}}),Ai.extend({options:{pane:"popupPane",offset:[0,7],maxWidth:300,minWidth:50,maxHeight:null,autoPan:!0,autoPanPaddingTopLeft:null,autoPanPaddingBottomRight:null,autoPanPadding:[5,5],keepInView:!1,closeButton:!0,autoClose:!0,closeOnEscapeKey:!0,className:""},openOn:function(t){return!(t=arguments.length?t:this._source._map).hasLayer(this)&&t._popup&&t._popup.options.autoClose&&t.removeLayer(t._popup),t._popup=this,Ai.prototype.openOn.call(this,t)},onAdd:function(t){Ai.prototype.onAdd.call(this,t),t.fire("popupopen",{popup:this}),this._source&&(this._source.fire("popupopen",{popup:this},!0),this._source instanceof fi||this._source.on("preclick",Ae))},onRemove:function(t){Ai.prototype.onRemove.call(this,t),t.fire("popupclose",{popup:this}),this._source&&(this._source.fire("popupclose",{popup:this},!0),this._source instanceof fi||this._source.off("preclick",Ae))},getEvents:function(){var t=Ai.prototype.getEvents.call(this);return(void 0!==this.options.closeOnClick?this.options.closeOnClick:this._map.options.closePopupOnClick)&&(t.preclick=this.close),this.options.keepInView&&(t.moveend=this._adjustPan),t},_initLayout:function(){var t="leaflet-popup",e=this._container=P("div",t+" "+(this.options.className||"")+" leaflet-zoom-animated"),i=this._wrapper=P("div",t+"-content-wrapper",e);this._contentNode=P("div",t+"-content",i),Ie(e),Be(this._contentNode),S(e,"contextmenu",Ae),this._tipContainer=P("div",t+"-tip-container",e),this._tip=P("div",t+"-tip",this._tipContainer),this.options.closeButton&&((i=this._closeButton=P("a",t+"-close-button",e)).setAttribute("role","button"),i.setAttribute("aria-label","Close popup"),i.href="#close",i.innerHTML='<span aria-hidden="true">&#215;</span>',S(i,"click",function(t){O(t),this.close()},this))},_updateLayout:function(){var t=this._contentNode,e=t.style,i=(e.width="",e.whiteSpace="nowrap",t.offsetWidth),i=Math.min(i,this.options.maxWidth),i=(i=Math.max(i,this.options.minWidth),e.width=i+1+"px",e.whiteSpace="",e.height="",t.offsetHeight),n=this.options.maxHeight,o="leaflet-popup-scrolled";(n&&n<i?(e.height=n+"px",M):z)(t,o),this._containerWidth=this._container.offsetWidth},_animateZoom:function(t){var t=this._map._latLngToNewLayerPoint(this._latlng,t.zoom,t.center),e=this._getAnchor();Z(this._container,t.add(e))},_adjustPan:function(){var t,e,i,n,o,s,r,a;this.options.autoPan&&(this._map._panAnim&&this._map._panAnim.stop(),this._autopanning?this._autopanning=!1:(t=this._map,e=parseInt(pe(this._container,"marginBottom"),10)||0,e=this._container.offsetHeight+e,a=this._containerWidth,(i=new p(this._containerLeft,-e-this._containerBottom))._add(Pe(this._container)),i=t.layerPointToContainerPoint(i),o=m(this.options.autoPanPadding),n=m(this.options.autoPanPaddingTopLeft||o),o=m(this.options.autoPanPaddingBottomRight||o),s=t.getSize(),r=0,i.x+a+o.x>s.x&&(r=i.x+a-s.x+o.x),i.x-r-n.x<(a=0)&&(r=i.x-n.x),i.y+e+o.y>s.y&&(a=i.y+e-s.y+o.y),i.y-a-n.y<0&&(a=i.y-n.y),(r||a)&&(this.options.keepInView&&(this._autopanning=!0),t.fire("autopanstart").panBy([r,a]))))},_getAnchor:function(){return m(this._source&&this._source._getPopupAnchor?this._source._getPopupAnchor():[0,0])}})),Ii=(A.mergeOptions({closePopupOnClick:!0}),A.include({openPopup:function(t,e,i){return this._initOverlay(Bi,t,e,i).openOn(this),this},closePopup:function(t){return(t=arguments.length?t:this._popup)&&t.close(),this}}),o.include({bindPopup:function(t,e){return this._popup=this._initOverlay(Bi,this._popup,t,e),this._popupHandlersAdded||(this.on({click:this._openPopup,keypress:this._onKeyPress,remove:this.closePopup,move:this._movePopup}),this._popupHandlersAdded=!0),this},unbindPopup:function(){return this._popup&&(this.off({click:this._openPopup,keypress:this._onKeyPress,remove:this.closePopup,move:this._movePopup}),this._popupHandlersAdded=!1,this._popup=null),this},openPopup:function(t){return this._popup&&(this instanceof ci||(this._popup._source=this),this._popup._prepareOpen(t||this._latlng)&&this._popup.openOn(this._map)),this},closePopup:function(){return this._popup&&this._popup.close(),this},togglePopup:function(){return this._popup&&this._popup.toggle(this),this},isPopupOpen:function(){return!!this._popup&&this._popup.isOpen()},setPopupContent:function(t){return this._popup&&this._popup.setContent(t),this},getPopup:function(){return this._popup},_openPopup:function(t){var e;this._popup&&this._map&&(Re(t),e=t.layer||t.target,this._popup._source!==e||e instanceof fi?(this._popup._source=e,this.openPopup(t.latlng)):this._map.hasLayer(this._popup)?this.closePopup():this.openPopup(t.latlng))},_movePopup:function(t){this._popup.setLatLng(t.latlng)},_onKeyPress:function(t){13===t.originalEvent.keyCode&&this._openPopup(t)}}),Ai.extend({options:{pane:"tooltipPane",offset:[0,0],direction:"auto",permanent:!1,sticky:!1,opacity:.9},onAdd:function(t){Ai.prototype.onAdd.call(this,t),this.setOpacity(this.options.opacity),t.fire("tooltipopen",{tooltip:this}),this._source&&(this.addEventParent(this._source),this._source.fire("tooltipopen",{tooltip:this},!0))},onRemove:function(t){Ai.prototype.onRemove.call(this,t),t.fire("tooltipclose",{tooltip:this}),this._source&&(this.removeEventParent(this._source),this._source.fire("tooltipclose",{tooltip:this},!0))},getEvents:function(){var t=Ai.prototype.getEvents.call(this);return this.options.permanent||(t.preclick=this.close),t},_initLayout:function(){var t="leaflet-tooltip "+(this.options.className||"")+" leaflet-zoom-"+(this._zoomAnimated?"animated":"hide");this._contentNode=this._container=P("div",t),this._container.setAttribute("role","tooltip"),this._container.setAttribute("id","leaflet-tooltip-"+h(this))},_updateLayout:function(){},_adjustPan:function(){},_setPosition:function(t){var e,i=this._map,n=this._container,o=i.latLngToContainerPoint(i.getCenter()),i=i.layerPointToContainerPoint(t),s=this.options.direction,r=n.offsetWidth,a=n.offsetHeight,h=m(this.options.offset),l=this._getAnchor(),i="top"===s?(e=r/2,a):"bottom"===s?(e=r/2,0):(e="center"===s?r/2:"right"===s?0:"left"===s?r:i.x<o.x?(s="right",0):(s="left",r+2*(h.x+l.x)),a/2);t=t.subtract(m(e,i,!0)).add(h).add(l),z(n,"leaflet-tooltip-right"),z(n,"leaflet-tooltip-left"),z(n,"leaflet-tooltip-top"),z(n,"leaflet-tooltip-bottom"),M(n,"leaflet-tooltip-"+s),Z(n,t)},_updatePosition:function(){var t=this._map.latLngToLayerPoint(this._latlng);this._setPosition(t)},setOpacity:function(t){this.options.opacity=t,this._container&&C(this._container,t)},_animateZoom:function(t){t=this._map._latLngToNewLayerPoint(this._latlng,t.zoom,t.center);this._setPosition(t)},_getAnchor:function(){return m(this._source&&this._source._getTooltipAnchor&&!this.options.sticky?this._source._getTooltipAnchor():[0,0])}})),Ri=(A.include({openTooltip:function(t,e,i){return this._initOverlay(Ii,t,e,i).openOn(this),this},closeTooltip:function(t){return t.close(),this}}),o.include({bindTooltip:function(t,e){return this._tooltip&&this.isTooltipOpen()&&this.unbindTooltip(),this._tooltip=this._initOverlay(Ii,this._tooltip,t,e),this._initTooltipInteractions(),this._tooltip.options.permanent&&this._map&&this._map.hasLayer(this)&&this.openTooltip(),this},unbindTooltip:function(){return this._tooltip&&(this._initTooltipInteractions(!0),this.closeTooltip(),this._tooltip=null),this},_initTooltipInteractions:function(t){var e,i;!t&&this._tooltipHandlersAdded||(e=t?"off":"on",i={remove:this.closeTooltip,move:this._moveTooltip},this._tooltip.options.permanent?i.add=this._openTooltip:(i.mouseover=this._openTooltip,i.mouseout=this.closeTooltip,i.click=this._openTooltip,this._map?this._addFocusListeners():i.add=this._addFocusListeners),this._tooltip.options.sticky&&(i.mousemove=this._moveTooltip),this[e](i),this._tooltipHandlersAdded=!t)},openTooltip:function(t){return this._tooltip&&(this instanceof ci||(this._tooltip._source=this),this._tooltip._prepareOpen(t)&&(this._tooltip.openOn(this._map),this.getElement?this._setAriaDescribedByOnLayer(this):this.eachLayer&&this.eachLayer(this._setAriaDescribedByOnLayer,this))),this},closeTooltip:function(){if(this._tooltip)return this._tooltip.close()},toggleTooltip:function(){return this._tooltip&&this._tooltip.toggle(this),this},isTooltipOpen:function(){return this._tooltip.isOpen()},setTooltipContent:function(t){return this._tooltip&&this._tooltip.setContent(t),this},getTooltip:function(){return this._tooltip},_addFocusListeners:function(){this.getElement?this._addFocusListenersOnLayer(this):this.eachLayer&&this.eachLayer(this._addFocusListenersOnLayer,this)},_addFocusListenersOnLayer:function(t){var e="function"==typeof t.getElement&&t.getElement();e&&(S(e,"focus",function(){this._tooltip._source=t,this.openTooltip()},this),S(e,"blur",this.closeTooltip,this))},_setAriaDescribedByOnLayer:function(t){t="function"==typeof t.getElement&&t.getElement();t&&t.setAttribute("aria-describedby",this._tooltip._container.id)},_openTooltip:function(t){var e;this._tooltip&&this._map&&(this._map.dragging&&this._map.dragging.moving()&&!this._openOnceFlag?(this._openOnceFlag=!0,(e=this)._map.once("moveend",function(){e._openOnceFlag=!1,e._openTooltip(t)})):(this._tooltip._source=t.layer||t.target,this.openTooltip(this._tooltip.options.sticky?t.latlng:void 0)))},_moveTooltip:function(t){var e=t.latlng;this._tooltip.options.sticky&&t.originalEvent&&(t=this._map.mouseEventToContainerPoint(t.originalEvent),t=this._map.containerPointToLayerPoint(t),e=this._map.layerPointToLatLng(t)),this._tooltip.setLatLng(e)}}),di.extend({options:{iconSize:[12,12],html:!1,bgPos:null,className:"leaflet-div-icon"},createIcon:function(t){var t=t&&"DIV"===t.tagName?t:document.createElement("div"),e=this.options;return e.html instanceof Element?(me(t),t.appendChild(e.html)):t.innerHTML=!1!==e.html?e.html:"",e.bgPos&&(e=m(e.bgPos),t.style.backgroundPosition=-e.x+"px "+-e.y+"px"),this._setIconStyles(t,"icon"),t},createShadow:function(){return null}}));di.Default=_i;var Ni=o.extend({options:{tileSize:256,opacity:1,updateWhenIdle:b.mobile,updateWhenZooming:!0,updateInterval:200,zIndex:1,bounds:null,minZoom:0,maxZoom:void 0,maxNativeZoom:void 0,minNativeZoom:void 0,noWrap:!1,pane:"tilePane",className:"",keepBuffer:2},initialize:function(t){c(this,t)},onAdd:function(){this._initContainer(),this._levels={},this._tiles={},this._resetView()},beforeAdd:function(t){t._addZoomLimit(this)},onRemove:function(t){this._removeAllTiles(),T(this._container),t._removeZoomLimit(this),this._container=null,this._tileZoom=void 0},bringToFront:function(){return this._map&&(fe(this._container),this._setAutoZIndex(Math.max)),this},bringToBack:function(){return this._map&&(ge(this._container),this._setAutoZIndex(Math.min)),this},getContainer:function(){return this._container},setOpacity:function(t){return this.options.opacity=t,this._updateOpacity(),this},setZIndex:function(t){return this.options.zIndex=t,this._updateZIndex(),this},isLoading:function(){return this._loading},redraw:function(){var t;return this._map&&(this._removeAllTiles(),(t=this._clampZoom(this._map.getZoom()))!==this._tileZoom&&(this._tileZoom=t,this._updateLevels()),this._update()),this},getEvents:function(){var t={viewprereset:this._invalidateAll,viewreset:this._resetView,zoom:this._resetView,moveend:this._onMoveEnd};return this.options.updateWhenIdle||(this._onMove||(this._onMove=j(this._onMoveEnd,this.options.updateInterval,this)),t.move=this._onMove),this._zoomAnimated&&(t.zoomanim=this._animateZoom),t},createTile:function(){return document.createElement("div")},getTileSize:function(){var t=this.options.tileSize;return t instanceof p?t:new p(t,t)},_updateZIndex:function(){this._container&&void 0!==this.options.zIndex&&null!==this.options.zIndex&&(this._container.style.zIndex=this.options.zIndex)},_setAutoZIndex:function(t){for(var e,i=this.getPane().children,n=-t(-1/0,1/0),o=0,s=i.length;o<s;o++)e=i[o].style.zIndex,i[o]!==this._container&&e&&(n=t(n,+e));isFinite(n)&&(this.options.zIndex=n+t(-1,1),this._updateZIndex())},_updateOpacity:function(){if(this._map&&!b.ielt9){C(this._container,this.options.opacity);var t,e=+new Date,i=!1,n=!1;for(t in this._tiles){var o,s=this._tiles[t];s.current&&s.loaded&&(o=Math.min(1,(e-s.loaded)/200),C(s.el,o),o<1?i=!0:(s.active?n=!0:this._onOpaqueTile(s),s.active=!0))}n&&!this._noPrune&&this._pruneTiles(),i&&(r(this._fadeFrame),this._fadeFrame=x(this._updateOpacity,this))}},_onOpaqueTile:u,_initContainer:function(){this._container||(this._container=P("div","leaflet-layer "+(this.options.className||"")),this._updateZIndex(),this.options.opacity<1&&this._updateOpacity(),this.getPane().appendChild(this._container))},_updateLevels:function(){var t=this._tileZoom,e=this.options.maxZoom;if(void 0!==t){for(var i in this._levels)i=Number(i),this._levels[i].el.children.length||i===t?(this._levels[i].el.style.zIndex=e-Math.abs(t-i),this._onUpdateLevel(i)):(T(this._levels[i].el),this._removeTilesAtZoom(i),this._onRemoveLevel(i),delete this._levels[i]);var n=this._levels[t],o=this._map;return n||((n=this._levels[t]={}).el=P("div","leaflet-tile-container leaflet-zoom-animated",this._container),n.el.style.zIndex=e,n.origin=o.project(o.unproject(o.getPixelOrigin()),t).round(),n.zoom=t,this._setZoomTransform(n,o.getCenter(),o.getZoom()),u(n.el.offsetWidth),this._onCreateLevel(n)),this._level=n}},_onUpdateLevel:u,_onRemoveLevel:u,_onCreateLevel:u,_pruneTiles:function(){if(this._map){var t,e,i,n=this._map.getZoom();if(n>this.options.maxZoom||n<this.options.minZoom)this._removeAllTiles();else{for(t in this._tiles)(i=this._tiles[t]).retain=i.current;for(t in this._tiles)(i=this._tiles[t]).current&&!i.active&&(e=i.coords,this._retainParent(e.x,e.y,e.z,e.z-5)||this._retainChildren(e.x,e.y,e.z,e.z+2));for(t in this._tiles)this._tiles[t].retain||this._removeTile(t)}}},_removeTilesAtZoom:function(t){for(var e in this._tiles)this._tiles[e].coords.z===t&&this._removeTile(e)},_removeAllTiles:function(){for(var t in this._tiles)this._removeTile(t)},_invalidateAll:function(){for(var t in this._levels)T(this._levels[t].el),this._onRemoveLevel(Number(t)),delete this._levels[t];this._removeAllTiles(),this._tileZoom=void 0},_retainParent:function(t,e,i,n){var t=Math.floor(t/2),e=Math.floor(e/2),i=i-1,o=new p(+t,+e),o=(o.z=i,this._tileCoordsToKey(o)),o=this._tiles[o];return o&&o.active?o.retain=!0:(o&&o.loaded&&(o.retain=!0),n<i&&this._retainParent(t,e,i,n))},_retainChildren:function(t,e,i,n){for(var o=2*t;o<2*t+2;o++)for(var s=2*e;s<2*e+2;s++){var r=new p(o,s),r=(r.z=i+1,this._tileCoordsToKey(r)),r=this._tiles[r];r&&r.active?r.retain=!0:(r&&r.loaded&&(r.retain=!0),i+1<n&&this._retainChildren(o,s,i+1,n))}},_resetView:function(t){t=t&&(t.pinch||t.flyTo);this._setView(this._map.getCenter(),this._map.getZoom(),t,t)},_animateZoom:function(t){this._setView(t.center,t.zoom,!0,t.noUpdate)},_clampZoom:function(t){var e=this.options;return void 0!==e.minNativeZoom&&t<e.minNativeZoom?e.minNativeZoom:void 0!==e.maxNativeZoom&&e.maxNativeZoom<t?e.maxNativeZoom:t},_setView:function(t,e,i,n){var o=Math.round(e),o=void 0!==this.options.maxZoom&&o>this.options.maxZoom||void 0!==this.options.minZoom&&o<this.options.minZoom?void 0:this._clampZoom(o),s=this.options.updateWhenZooming&&o!==this._tileZoom;n&&!s||(this._tileZoom=o,this._abortLoading&&this._abortLoading(),this._updateLevels(),this._resetGrid(),void 0!==o&&this._update(t),i||this._pruneTiles(),this._noPrune=!!i),this._setZoomTransforms(t,e)},_setZoomTransforms:function(t,e){for(var i in this._levels)this._setZoomTransform(this._levels[i],t,e)},_setZoomTransform:function(t,e,i){var n=this._map.getZoomScale(i,t.zoom),e=t.origin.multiplyBy(n).subtract(this._map._getNewPixelOrigin(e,i)).round();b.any3d?be(t.el,e,n):Z(t.el,e)},_resetGrid:function(){var t=this._map,e=t.options.crs,i=this._tileSize=this.getTileSize(),n=this._tileZoom,o=this._map.getPixelWorldBounds(this._tileZoom);o&&(this._globalTileRange=this._pxBoundsToTileRange(o)),this._wrapX=e.wrapLng&&!this.options.noWrap&&[Math.floor(t.project([0,e.wrapLng[0]],n).x/i.x),Math.ceil(t.project([0,e.wrapLng[1]],n).x/i.y)],this._wrapY=e.wrapLat&&!this.options.noWrap&&[Math.floor(t.project([e.wrapLat[0],0],n).y/i.x),Math.ceil(t.project([e.wrapLat[1],0],n).y/i.y)]},_onMoveEnd:function(){this._map&&!this._map._animatingZoom&&this._update()},_getTiledPixelBounds:function(t){var e=this._map,i=e._animatingZoom?Math.max(e._animateToZoom,e.getZoom()):e.getZoom(),i=e.getZoomScale(i,this._tileZoom),t=e.project(t,this._tileZoom).floor(),e=e.getSize().divideBy(2*i);return new f(t.subtract(e),t.add(e))},_update:function(t){var e=this._map;if(e){var i=this._clampZoom(e.getZoom());if(void 0===t&&(t=e.getCenter()),void 0!==this._tileZoom){var n,e=this._getTiledPixelBounds(t),o=this._pxBoundsToTileRange(e),s=o.getCenter(),r=[],e=this.options.keepBuffer,a=new f(o.getBottomLeft().subtract([e,-e]),o.getTopRight().add([e,-e]));if(!(isFinite(o.min.x)&&isFinite(o.min.y)&&isFinite(o.max.x)&&isFinite(o.max.y)))throw new Error("Attempted to load an infinite number of tiles");for(n in this._tiles){var h=this._tiles[n].coords;h.z===this._tileZoom&&a.contains(new p(h.x,h.y))||(this._tiles[n].current=!1)}if(1<Math.abs(i-this._tileZoom))this._setView(t,i);else{for(var l=o.min.y;l<=o.max.y;l++)for(var u=o.min.x;u<=o.max.x;u++){var c,d=new p(u,l);d.z=this._tileZoom,this._isValidTile(d)&&((c=this._tiles[this._tileCoordsToKey(d)])?c.current=!0:r.push(d))}if(r.sort(function(t,e){return t.distanceTo(s)-e.distanceTo(s)}),0!==r.length){this._loading||(this._loading=!0,this.fire("loading"));for(var _=document.createDocumentFragment(),u=0;u<r.length;u++)this._addTile(r[u],_);this._level.el.appendChild(_)}}}}},_isValidTile:function(t){var e=this._map.options.crs;if(!e.infinite){var i=this._globalTileRange;if(!e.wrapLng&&(t.x<i.min.x||t.x>i.max.x)||!e.wrapLat&&(t.y<i.min.y||t.y>i.max.y))return!1}return!this.options.bounds||(e=this._tileCoordsToBounds(t),g(this.options.bounds).overlaps(e))},_keyToBounds:function(t){return this._tileCoordsToBounds(this._keyToTileCoords(t))},_tileCoordsToNwSe:function(t){var e=this._map,i=this.getTileSize(),n=t.scaleBy(i),i=n.add(i);return[e.unproject(n,t.z),e.unproject(i,t.z)]},_tileCoordsToBounds:function(t){t=this._tileCoordsToNwSe(t),t=new s(t[0],t[1]);return t=this.options.noWrap?t:this._map.wrapLatLngBounds(t)},_tileCoordsToKey:function(t){return t.x+":"+t.y+":"+t.z},_keyToTileCoords:function(t){var t=t.split(":"),e=new p(+t[0],+t[1]);return e.z=+t[2],e},_removeTile:function(t){var e=this._tiles[t];e&&(T(e.el),delete this._tiles[t],this.fire("tileunload",{tile:e.el,coords:this._keyToTileCoords(t)}))},_initTile:function(t){M(t,"leaflet-tile");var e=this.getTileSize();t.style.width=e.x+"px",t.style.height=e.y+"px",t.onselectstart=u,t.onmousemove=u,b.ielt9&&this.options.opacity<1&&C(t,this.options.opacity)},_addTile:function(t,e){var i=this._getTilePos(t),n=this._tileCoordsToKey(t),o=this.createTile(this._wrapCoords(t),a(this._tileReady,this,t));this._initTile(o),this.createTile.length<2&&x(a(this._tileReady,this,t,null,o)),Z(o,i),this._tiles[n]={el:o,coords:t,current:!0},e.appendChild(o),this.fire("tileloadstart",{tile:o,coords:t})},_tileReady:function(t,e,i){e&&this.fire("tileerror",{error:e,tile:i,coords:t});var n=this._tileCoordsToKey(t);(i=this._tiles[n])&&(i.loaded=+new Date,this._map._fadeAnimated?(C(i.el,0),r(this._fadeFrame),this._fadeFrame=x(this._updateOpacity,this)):(i.active=!0,this._pruneTiles()),e||(M(i.el,"leaflet-tile-loaded"),this.fire("tileload",{tile:i.el,coords:t})),this._noTilesToLoad()&&(this._loading=!1,this.fire("load"),b.ielt9||!this._map._fadeAnimated?x(this._pruneTiles,this):setTimeout(a(this._pruneTiles,this),250)))},_getTilePos:function(t){return t.scaleBy(this.getTileSize()).subtract(this._level.origin)},_wrapCoords:function(t){var e=new p(this._wrapX?H(t.x,this._wrapX):t.x,this._wrapY?H(t.y,this._wrapY):t.y);return e.z=t.z,e},_pxBoundsToTileRange:function(t){var e=this.getTileSize();return new f(t.min.unscaleBy(e).floor(),t.max.unscaleBy(e).ceil().subtract([1,1]))},_noTilesToLoad:function(){for(var t in this._tiles)if(!this._tiles[t].loaded)return!1;return!0}});var Di=Ni.extend({options:{minZoom:0,maxZoom:18,subdomains:"abc",errorTileUrl:"",zoomOffset:0,tms:!1,zoomReverse:!1,detectRetina:!1,crossOrigin:!1,referrerPolicy:!1},initialize:function(t,e){this._url=t,(e=c(this,e)).detectRetina&&b.retina&&0<e.maxZoom?(e.tileSize=Math.floor(e.tileSize/2),e.zoomReverse?(e.zoomOffset--,e.minZoom=Math.min(e.maxZoom,e.minZoom+1)):(e.zoomOffset++,e.maxZoom=Math.max(e.minZoom,e.maxZoom-1)),e.minZoom=Math.max(0,e.minZoom)):e.zoomReverse?e.minZoom=Math.min(e.maxZoom,e.minZoom):e.maxZoom=Math.max(e.minZoom,e.maxZoom),"string"==typeof e.subdomains&&(e.subdomains=e.subdomains.split("")),this.on("tileunload",this._onTileRemove)},setUrl:function(t,e){return this._url===t&&void 0===e&&(e=!0),this._url=t,e||this.redraw(),this},createTile:function(t,e){var i=document.createElement("img");return S(i,"load",a(this._tileOnLoad,this,e,i)),S(i,"error",a(this._tileOnError,this,e,i)),!this.options.crossOrigin&&""!==this.options.crossOrigin||(i.crossOrigin=!0===this.options.crossOrigin?"":this.options.crossOrigin),"string"==typeof this.options.referrerPolicy&&(i.referrerPolicy=this.options.referrerPolicy),i.alt="",i.src=this.getTileUrl(t),i},getTileUrl:function(t){var e={r:b.retina?"@2x":"",s:this._getSubdomain(t),x:t.x,y:t.y,z:this._getZoomForUrl()};return this._map&&!this._map.options.crs.infinite&&(t=this._globalTileRange.max.y-t.y,this.options.tms&&(e.y=t),e["-y"]=t),q(this._url,l(e,this.options))},_tileOnLoad:function(t,e){b.ielt9?setTimeout(a(t,this,null,e),0):t(null,e)},_tileOnError:function(t,e,i){var n=this.options.errorTileUrl;n&&e.getAttribute("src")!==n&&(e.src=n),t(i,e)},_onTileRemove:function(t){t.tile.onload=null},_getZoomForUrl:function(){var t=this._tileZoom,e=this.options.maxZoom;return(t=this.options.zoomReverse?e-t:t)+this.options.zoomOffset},_getSubdomain:function(t){t=Math.abs(t.x+t.y)%this.options.subdomains.length;return this.options.subdomains[t]},_abortLoading:function(){var t,e,i;for(t in this._tiles)this._tiles[t].coords.z!==this._tileZoom&&((i=this._tiles[t].el).onload=u,i.onerror=u,i.complete||(i.src=K,e=this._tiles[t].coords,T(i),delete this._tiles[t],this.fire("tileabort",{tile:i,coords:e})))},_removeTile:function(t){var e=this._tiles[t];if(e)return e.el.setAttribute("src",K),Ni.prototype._removeTile.call(this,t)},_tileReady:function(t,e,i){if(this._map&&(!i||i.getAttribute("src")!==K))return Ni.prototype._tileReady.call(this,t,e,i)}});function ji(t,e){return new Di(t,e)}var Hi=Di.extend({defaultWmsParams:{service:"WMS",request:"GetMap",layers:"",styles:"",format:"image/jpeg",transparent:!1,version:"1.1.1"},options:{crs:null,uppercase:!1},initialize:function(t,e){this._url=t;var i,n=l({},this.defaultWmsParams);for(i in e)i in this.options||(n[i]=e[i]);var t=(e=c(this,e)).detectRetina&&b.retina?2:1,o=this.getTileSize();n.width=o.x*t,n.height=o.y*t,this.wmsParams=n},onAdd:function(t){this._crs=this.options.crs||t.options.crs,this._wmsVersion=parseFloat(this.wmsParams.version);var e=1.3<=this._wmsVersion?"crs":"srs";this.wmsParams[e]=this._crs.code,Di.prototype.onAdd.call(this,t)},getTileUrl:function(t){var e=this._tileCoordsToNwSe(t),i=this._crs,i=_(i.project(e[0]),i.project(e[1])),e=i.min,i=i.max,e=(1.3<=this._wmsVersion&&this._crs===li?[e.y,e.x,i.y,i.x]:[e.x,e.y,i.x,i.y]).join(","),i=Di.prototype.getTileUrl.call(this,t);return i+U(this.wmsParams,i,this.options.uppercase)+(this.options.uppercase?"&BBOX=":"&bbox=")+e},setParams:function(t,e){return l(this.wmsParams,t),e||this.redraw(),this}});Di.WMS=Hi,ji.wms=function(t,e){return new Hi(t,e)};var Wi=o.extend({options:{padding:.1},initialize:function(t){c(this,t),h(this),this._layers=this._layers||{}},onAdd:function(){this._container||(this._initContainer(),M(this._container,"leaflet-zoom-animated")),this.getPane().appendChild(this._container),this._update(),this.on("update",this._updatePaths,this)},onRemove:function(){this.off("update",this._updatePaths,this),this._destroyContainer()},getEvents:function(){var t={viewreset:this._reset,zoom:this._onZoom,moveend:this._update,zoomend:this._onZoomEnd};return this._zoomAnimated&&(t.zoomanim=this._onAnimZoom),t},_onAnimZoom:function(t){this._updateTransform(t.center,t.zoom)},_onZoom:function(){this._updateTransform(this._map.getCenter(),this._map.getZoom())},_updateTransform:function(t,e){var i=this._map.getZoomScale(e,this._zoom),n=this._map.getSize().multiplyBy(.5+this.options.padding),o=this._map.project(this._center,e),n=n.multiplyBy(-i).add(o).subtract(this._map._getNewPixelOrigin(t,e));b.any3d?be(this._container,n,i):Z(this._container,n)},_reset:function(){for(var t in this._update(),this._updateTransform(this._center,this._zoom),this._layers)this._layers[t]._reset()},_onZoomEnd:function(){for(var t in this._layers)this._layers[t]._project()},_updatePaths:function(){for(var t in this._layers)this._layers[t]._update()},_update:function(){var t=this.options.padding,e=this._map.getSize(),i=this._map.containerPointToLayerPoint(e.multiplyBy(-t)).round();this._bounds=new f(i,i.add(e.multiplyBy(1+2*t)).round()),this._center=this._map.getCenter(),this._zoom=this._map.getZoom()}}),Fi=Wi.extend({options:{tolerance:0},getEvents:function(){var t=Wi.prototype.getEvents.call(this);return t.viewprereset=this._onViewPreReset,t},_onViewPreReset:function(){this._postponeUpdatePaths=!0},onAdd:function(){Wi.prototype.onAdd.call(this),this._draw()},_initContainer:function(){var t=this._container=document.createElement("canvas");S(t,"mousemove",this._onMouseMove,this),S(t,"click dblclick mousedown mouseup contextmenu",this._onClick,this),S(t,"mouseout",this._handleMouseOut,this),t._leaflet_disable_events=!0,this._ctx=t.getContext("2d")},_destroyContainer:function(){r(this._redrawRequest),delete this._ctx,T(this._container),k(this._container),delete this._container},_updatePaths:function(){if(!this._postponeUpdatePaths){for(var t in this._redrawBounds=null,this._layers)this._layers[t]._update();this._redraw()}},_update:function(){var t,e,i,n;this._map._animatingZoom&&this._bounds||(Wi.prototype._update.call(this),t=this._bounds,e=this._container,i=t.getSize(),n=b.retina?2:1,Z(e,t.min),e.width=n*i.x,e.height=n*i.y,e.style.width=i.x+"px",e.style.height=i.y+"px",b.retina&&this._ctx.scale(2,2),this._ctx.translate(-t.min.x,-t.min.y),this.fire("update"))},_reset:function(){Wi.prototype._reset.call(this),this._postponeUpdatePaths&&(this._postponeUpdatePaths=!1,this._updatePaths())},_initPath:function(t){this._updateDashArray(t);t=(this._layers[h(t)]=t)._order={layer:t,prev:this._drawLast,next:null};this._drawLast&&(this._drawLast.next=t),this._drawLast=t,this._drawFirst=this._drawFirst||this._drawLast},_addPath:function(t){this._requestRedraw(t)},_removePath:function(t){var e=t._order,i=e.next,e=e.prev;i?i.prev=e:this._drawLast=e,e?e.next=i:this._drawFirst=i,delete t._order,delete this._layers[h(t)],this._requestRedraw(t)},_updatePath:function(t){this._extendRedrawBounds(t),t._project(),t._update(),this._requestRedraw(t)},_updateStyle:function(t){this._updateDashArray(t),this._requestRedraw(t)},_updateDashArray:function(t){if("string"==typeof t.options.dashArray){for(var e,i=t.options.dashArray.split(/[, ]+/),n=[],o=0;o<i.length;o++){if(e=Number(i[o]),isNaN(e))return;n.push(e)}t.options._dashArray=n}else t.options._dashArray=t.options.dashArray},_requestRedraw:function(t){this._map&&(this._extendRedrawBounds(t),this._redrawRequest=this._redrawRequest||x(this._redraw,this))},_extendRedrawBounds:function(t){var e;t._pxBounds&&(e=(t.options.weight||0)+1,this._redrawBounds=this._redrawBounds||new f,this._redrawBounds.extend(t._pxBounds.min.subtract([e,e])),this._redrawBounds.extend(t._pxBounds.max.add([e,e])))},_redraw:function(){this._redrawRequest=null,this._redrawBounds&&(this._redrawBounds.min._floor(),this._redrawBounds.max._ceil()),this._clear(),this._draw(),this._redrawBounds=null},_clear:function(){var t,e=this._redrawBounds;e?(t=e.getSize(),this._ctx.clearRect(e.min.x,e.min.y,t.x,t.y)):(this._ctx.save(),this._ctx.setTransform(1,0,0,1,0,0),this._ctx.clearRect(0,0,this._container.width,this._container.height),this._ctx.restore())},_draw:function(){var t,e,i=this._redrawBounds;this._ctx.save(),i&&(e=i.getSize(),this._ctx.beginPath(),this._ctx.rect(i.min.x,i.min.y,e.x,e.y),this._ctx.clip()),this._drawing=!0;for(var n=this._drawFirst;n;n=n.next)t=n.layer,(!i||t._pxBounds&&t._pxBounds.intersects(i))&&t._updatePath();this._drawing=!1,this._ctx.restore()},_updatePoly:function(t,e){if(this._drawing){var i,n,o,s,r=t._parts,a=r.length,h=this._ctx;if(a){for(h.beginPath(),i=0;i<a;i++){for(n=0,o=r[i].length;n<o;n++)s=r[i][n],h[n?"lineTo":"moveTo"](s.x,s.y);e&&h.closePath()}this._fillStroke(h,t)}}},_updateCircle:function(t){var e,i,n,o;this._drawing&&!t._empty()&&(e=t._point,i=this._ctx,n=Math.max(Math.round(t._radius),1),1!=(o=(Math.max(Math.round(t._radiusY),1)||n)/n)&&(i.save(),i.scale(1,o)),i.beginPath(),i.arc(e.x,e.y/o,n,0,2*Math.PI,!1),1!=o&&i.restore(),this._fillStroke(i,t))},_fillStroke:function(t,e){var i=e.options;i.fill&&(t.globalAlpha=i.fillOpacity,t.fillStyle=i.fillColor||i.color,t.fill(i.fillRule||"evenodd")),i.stroke&&0!==i.weight&&(t.setLineDash&&t.setLineDash(e.options&&e.options._dashArray||[]),t.globalAlpha=i.opacity,t.lineWidth=i.weight,t.strokeStyle=i.color,t.lineCap=i.lineCap,t.lineJoin=i.lineJoin,t.stroke())},_onClick:function(t){for(var e,i,n=this._map.mouseEventToLayerPoint(t),o=this._drawFirst;o;o=o.next)(e=o.layer).options.interactive&&e._containsPoint(n)&&(("click"===t.type||"preclick"===t.type)&&this._map._draggableMoved(e)||(i=e));this._fireEvent(!!i&&[i],t)},_onMouseMove:function(t){var e;!this._map||this._map.dragging.moving()||this._map._animatingZoom||(e=this._map.mouseEventToLayerPoint(t),this._handleMouseHover(t,e))},_handleMouseOut:function(t){var e=this._hoveredLayer;e&&(z(this._container,"leaflet-interactive"),this._fireEvent([e],t,"mouseout"),this._hoveredLayer=null,this._mouseHoverThrottled=!1)},_handleMouseHover:function(t,e){if(!this._mouseHoverThrottled){for(var i,n,o=this._drawFirst;o;o=o.next)(i=o.layer).options.interactive&&i._containsPoint(e)&&(n=i);n!==this._hoveredLayer&&(this._handleMouseOut(t),n&&(M(this._container,"leaflet-interactive"),this._fireEvent([n],t,"mouseover"),this._hoveredLayer=n)),this._fireEvent(!!this._hoveredLayer&&[this._hoveredLayer],t),this._mouseHoverThrottled=!0,setTimeout(a(function(){this._mouseHoverThrottled=!1},this),32)}},_fireEvent:function(t,e,i){this._map._fireDOMEvent(e,i||e.type,t)},_bringToFront:function(t){var e,i,n=t._order;n&&(e=n.next,i=n.prev,e&&((e.prev=i)?i.next=e:e&&(this._drawFirst=e),n.prev=this._drawLast,(this._drawLast.next=n).next=null,this._drawLast=n,this._requestRedraw(t)))},_bringToBack:function(t){var e,i,n=t._order;n&&(e=n.next,(i=n.prev)&&((i.next=e)?e.prev=i:i&&(this._drawLast=i),n.prev=null,n.next=this._drawFirst,this._drawFirst.prev=n,this._drawFirst=n,this._requestRedraw(t)))}});function Ui(t){return b.canvas?new Fi(t):null}var Vi=function(){try{return document.namespaces.add("lvml","urn:schemas-microsoft-com:vml"),function(t){return document.createElement("<lvml:"+t+' class="lvml">')}}catch(t){}return function(t){return document.createElement("<"+t+' xmlns="urn:schemas-microsoft.com:vml" class="lvml">')}}(),zt={_initContainer:function(){this._container=P("div","leaflet-vml-container")},_update:function(){this._map._animatingZoom||(Wi.prototype._update.call(this),this.fire("update"))},_initPath:function(t){var e=t._container=Vi("shape");M(e,"leaflet-vml-shape "+(this.options.className||"")),e.coordsize="1 1",t._path=Vi("path"),e.appendChild(t._path),this._updateStyle(t),this._layers[h(t)]=t},_addPath:function(t){var e=t._container;this._container.appendChild(e),t.options.interactive&&t.addInteractiveTarget(e)},_removePath:function(t){var e=t._container;T(e),t.removeInteractiveTarget(e),delete this._layers[h(t)]},_updateStyle:function(t){var e=t._stroke,i=t._fill,n=t.options,o=t._container;o.stroked=!!n.stroke,o.filled=!!n.fill,n.stroke?(e=e||(t._stroke=Vi("stroke")),o.appendChild(e),e.weight=n.weight+"px",e.color=n.color,e.opacity=n.opacity,n.dashArray?e.dashStyle=d(n.dashArray)?n.dashArray.join(" "):n.dashArray.replace(/( *, *)/g," "):e.dashStyle="",e.endcap=n.lineCap.replace("butt","flat"),e.joinstyle=n.lineJoin):e&&(o.removeChild(e),t._stroke=null),n.fill?(i=i||(t._fill=Vi("fill")),o.appendChild(i),i.color=n.fillColor||n.color,i.opacity=n.fillOpacity):i&&(o.removeChild(i),t._fill=null)},_updateCircle:function(t){var e=t._point.round(),i=Math.round(t._radius),n=Math.round(t._radiusY||i);this._setPath(t,t._empty()?"M0 0":"AL "+e.x+","+e.y+" "+i+","+n+" 0,23592600")},_setPath:function(t,e){t._path.v=e},_bringToFront:function(t){fe(t._container)},_bringToBack:function(t){ge(t._container)}},qi=b.vml?Vi:ct,Gi=Wi.extend({_initContainer:function(){this._container=qi("svg"),this._container.setAttribute("pointer-events","none"),this._rootGroup=qi("g"),this._container.appendChild(this._rootGroup)},_destroyContainer:function(){T(this._container),k(this._container),delete this._container,delete this._rootGroup,delete this._svgSize},_update:function(){var t,e,i;this._map._animatingZoom&&this._bounds||(Wi.prototype._update.call(this),e=(t=this._bounds).getSize(),i=this._container,this._svgSize&&this._svgSize.equals(e)||(this._svgSize=e,i.setAttribute("width",e.x),i.setAttribute("height",e.y)),Z(i,t.min),i.setAttribute("viewBox",[t.min.x,t.min.y,e.x,e.y].join(" ")),this.fire("update"))},_initPath:function(t){var e=t._path=qi("path");t.options.className&&M(e,t.options.className),t.options.interactive&&M(e,"leaflet-interactive"),this._updateStyle(t),this._layers[h(t)]=t},_addPath:function(t){this._rootGroup||this._initContainer(),this._rootGroup.appendChild(t._path),t.addInteractiveTarget(t._path)},_removePath:function(t){T(t._path),t.removeInteractiveTarget(t._path),delete this._layers[h(t)]},_updatePath:function(t){t._project(),t._update()},_updateStyle:function(t){var e=t._path,t=t.options;e&&(t.stroke?(e.setAttribute("stroke",t.color),e.setAttribute("stroke-opacity",t.opacity),e.setAttribute("stroke-width",t.weight),e.setAttribute("stroke-linecap",t.lineCap),e.setAttribute("stroke-linejoin",t.lineJoin),t.dashArray?e.setAttribute("stroke-dasharray",t.dashArray):e.removeAttribute("stroke-dasharray"),t.dashOffset?e.setAttribute("stroke-dashoffset",t.dashOffset):e.removeAttribute("stroke-dashoffset")):e.setAttribute("stroke","none"),t.fill?(e.setAttribute("fill",t.fillColor||t.color),e.setAttribute("fill-opacity",t.fillOpacity),e.setAttribute("fill-rule",t.fillRule||"evenodd")):e.setAttribute("fill","none"))},_updatePoly:function(t,e){this._setPath(t,dt(t._parts,e))},_updateCircle:function(t){var e=t._point,i=Math.max(Math.round(t._radius),1),n="a"+i+","+(Math.max(Math.round(t._radiusY),1)||i)+" 0 1,0 ",e=t._empty()?"M0 0":"M"+(e.x-i)+","+e.y+n+2*i+",0 "+n+2*-i+",0 ";this._setPath(t,e)},_setPath:function(t,e){t._path.setAttribute("d",e)},_bringToFront:function(t){fe(t._path)},_bringToBack:function(t){ge(t._path)}});function Ki(t){return b.svg||b.vml?new Gi(t):null}b.vml&&Gi.include(zt),A.include({getRenderer:function(t){t=(t=t.options.renderer||this._getPaneRenderer(t.options.pane)||this.options.renderer||this._renderer)||(this._renderer=this._createRenderer());return this.hasLayer(t)||this.addLayer(t),t},_getPaneRenderer:function(t){var e;return"overlayPane"!==t&&void 0!==t&&(void 0===(e=this._paneRenderers[t])&&(e=this._createRenderer({pane:t}),this._paneRenderers[t]=e),e)},_createRenderer:function(t){return this.options.preferCanvas&&Ui(t)||Ki(t)}});var Yi=xi.extend({initialize:function(t,e){xi.prototype.initialize.call(this,this._boundsToLatLngs(t),e)},setBounds:function(t){return this.setLatLngs(this._boundsToLatLngs(t))},_boundsToLatLngs:function(t){return[(t=g(t)).getSouthWest(),t.getNorthWest(),t.getNorthEast(),t.getSouthEast()]}});Gi.create=qi,Gi.pointsToPath=dt,wi.geometryToLayer=bi,wi.coordsToLatLng=Li,wi.coordsToLatLngs=Ti,wi.latLngToCoords=Mi,wi.latLngsToCoords=zi,wi.getFeature=Ci,wi.asFeature=Zi,A.mergeOptions({boxZoom:!0});var _t=n.extend({initialize:function(t){this._map=t,this._container=t._container,this._pane=t._panes.overlayPane,this._resetStateTimeout=0,t.on("unload",this._destroy,this)},addHooks:function(){S(this._container,"mousedown",this._onMouseDown,this)},removeHooks:function(){k(this._container,"mousedown",this._onMouseDown,this)},moved:function(){return this._moved},_destroy:function(){T(this._pane),delete this._pane},_resetState:function(){this._resetStateTimeout=0,this._moved=!1},_clearDeferredResetState:function(){0!==this._resetStateTimeout&&(clearTimeout(this._resetStateTimeout),this._resetStateTimeout=0)},_onMouseDown:function(t){if(!t.shiftKey||1!==t.which&&1!==t.button)return!1;this._clearDeferredResetState(),this._resetState(),re(),Le(),this._startPoint=this._map.mouseEventToContainerPoint(t),S(document,{contextmenu:Re,mousemove:this._onMouseMove,mouseup:this._onMouseUp,keydown:this._onKeyDown},this)},_onMouseMove:function(t){this._moved||(this._moved=!0,this._box=P("div","leaflet-zoom-box",this._container),M(this._container,"leaflet-crosshair"),this._map.fire("boxzoomstart")),this._point=this._map.mouseEventToContainerPoint(t);var t=new f(this._point,this._startPoint),e=t.getSize();Z(this._box,t.min),this._box.style.width=e.x+"px",this._box.style.height=e.y+"px"},_finish:function(){this._moved&&(T(this._box),z(this._container,"leaflet-crosshair")),ae(),Te(),k(document,{contextmenu:Re,mousemove:this._onMouseMove,mouseup:this._onMouseUp,keydown:this._onKeyDown},this)},_onMouseUp:function(t){1!==t.which&&1!==t.button||(this._finish(),this._moved&&(this._clearDeferredResetState(),this._resetStateTimeout=setTimeout(a(this._resetState,this),0),t=new s(this._map.containerPointToLatLng(this._startPoint),this._map.containerPointToLatLng(this._point)),this._map.fitBounds(t).fire("boxzoomend",{boxZoomBounds:t})))},_onKeyDown:function(t){27===t.keyCode&&(this._finish(),this._clearDeferredResetState(),this._resetState())}}),Ct=(A.addInitHook("addHandler","boxZoom",_t),A.mergeOptions({doubleClickZoom:!0}),n.extend({addHooks:function(){this._map.on("dblclick",this._onDoubleClick,this)},removeHooks:function(){this._map.off("dblclick",this._onDoubleClick,this)},_onDoubleClick:function(t){var e=this._map,i=e.getZoom(),n=e.options.zoomDelta,i=t.originalEvent.shiftKey?i-n:i+n;"center"===e.options.doubleClickZoom?e.setZoom(i):e.setZoomAround(t.containerPoint,i)}})),Zt=(A.addInitHook("addHandler","doubleClickZoom",Ct),A.mergeOptions({dragging:!0,inertia:!0,inertiaDeceleration:3400,inertiaMaxSpeed:1/0,easeLinearity:.2,worldCopyJump:!1,maxBoundsViscosity:0}),n.extend({addHooks:function(){var t;this._draggable||(t=this._map,this._draggable=new Xe(t._mapPane,t._container),this._draggable.on({dragstart:this._onDragStart,drag:this._onDrag,dragend:this._onDragEnd},this),this._draggable.on("predrag",this._onPreDragLimit,this),t.options.worldCopyJump&&(this._draggable.on("predrag",this._onPreDragWrap,this),t.on("zoomend",this._onZoomEnd,this),t.whenReady(this._onZoomEnd,this))),M(this._map._container,"leaflet-grab leaflet-touch-drag"),this._draggable.enable(),this._positions=[],this._times=[]},removeHooks:function(){z(this._map._container,"leaflet-grab"),z(this._map._container,"leaflet-touch-drag"),this._draggable.disable()},moved:function(){return this._draggable&&this._draggable._moved},moving:function(){return this._draggable&&this._draggable._moving},_onDragStart:function(){var t,e=this._map;e._stop(),this._map.options.maxBounds&&this._map.options.maxBoundsViscosity?(t=g(this._map.options.maxBounds),this._offsetLimit=_(this._map.latLngToContainerPoint(t.getNorthWest()).multiplyBy(-1),this._map.latLngToContainerPoint(t.getSouthEast()).multiplyBy(-1).add(this._map.getSize())),this._viscosity=Math.min(1,Math.max(0,this._map.options.maxBoundsViscosity))):this._offsetLimit=null,e.fire("movestart").fire("dragstart"),e.options.inertia&&(this._positions=[],this._times=[])},_onDrag:function(t){var e,i;this._map.options.inertia&&(e=this._lastTime=+new Date,i=this._lastPos=this._draggable._absPos||this._draggable._newPos,this._positions.push(i),this._times.push(e),this._prunePositions(e)),this._map.fire("move",t).fire("drag",t)},_prunePositions:function(t){for(;1<this._positions.length&&50<t-this._times[0];)this._positions.shift(),this._times.shift()},_onZoomEnd:function(){var t=this._map.getSize().divideBy(2),e=this._map.latLngToLayerPoint([0,0]);this._initialWorldOffset=e.subtract(t).x,this._worldWidth=this._map.getPixelWorldBounds().getSize().x},_viscousLimit:function(t,e){return t-(t-e)*this._viscosity},_onPreDragLimit:function(){var t,e;this._viscosity&&this._offsetLimit&&(t=this._draggable._newPos.subtract(this._draggable._startPos),e=this._offsetLimit,t.x<e.min.x&&(t.x=this._viscousLimit(t.x,e.min.x)),t.y<e.min.y&&(t.y=this._viscousLimit(t.y,e.min.y)),t.x>e.max.x&&(t.x=this._viscousLimit(t.x,e.max.x)),t.y>e.max.y&&(t.y=this._viscousLimit(t.y,e.max.y)),this._draggable._newPos=this._draggable._startPos.add(t))},_onPreDragWrap:function(){var t=this._worldWidth,e=Math.round(t/2),i=this._initialWorldOffset,n=this._draggable._newPos.x,o=(n-e+i)%t+e-i,n=(n+e+i)%t-e-i,t=Math.abs(o+i)<Math.abs(n+i)?o:n;this._draggable._absPos=this._draggable._newPos.clone(),this._draggable._newPos.x=t},_onDragEnd:function(t){var e,i,n,o,s=this._map,r=s.options,a=!r.inertia||t.noInertia||this._times.length<2;s.fire("dragend",t),!a&&(this._prunePositions(+new Date),t=this._lastPos.subtract(this._positions[0]),a=(this._lastTime-this._times[0])/1e3,e=r.easeLinearity,a=(t=t.multiplyBy(e/a)).distanceTo([0,0]),i=Math.min(r.inertiaMaxSpeed,a),t=t.multiplyBy(i/a),n=i/(r.inertiaDeceleration*e),(o=t.multiplyBy(-n/2).round()).x||o.y)?(o=s._limitOffset(o,s.options.maxBounds),x(function(){s.panBy(o,{duration:n,easeLinearity:e,noMoveStart:!0,animate:!0})})):s.fire("moveend")}})),St=(A.addInitHook("addHandler","dragging",Zt),A.mergeOptions({keyboard:!0,keyboardPanDelta:80}),n.extend({keyCodes:{left:[37],right:[39],down:[40],up:[38],zoomIn:[187,107,61,171],zoomOut:[189,109,54,173]},initialize:function(t){this._map=t,this._setPanDelta(t.options.keyboardPanDelta),this._setZoomDelta(t.options.zoomDelta)},addHooks:function(){var t=this._map._container;t.tabIndex<=0&&(t.tabIndex="0"),S(t,{focus:this._onFocus,blur:this._onBlur,mousedown:this._onMouseDown},this),this._map.on({focus:this._addHooks,blur:this._removeHooks},this)},removeHooks:function(){this._removeHooks(),k(this._map._container,{focus:this._onFocus,blur:this._onBlur,mousedown:this._onMouseDown},this),this._map.off({focus:this._addHooks,blur:this._removeHooks},this)},_onMouseDown:function(){var t,e,i;this._focused||(i=document.body,t=document.documentElement,e=i.scrollTop||t.scrollTop,i=i.scrollLeft||t.scrollLeft,this._map._container.focus(),window.scrollTo(i,e))},_onFocus:function(){this._focused=!0,this._map.fire("focus")},_onBlur:function(){this._focused=!1,this._map.fire("blur")},_setPanDelta:function(t){for(var e=this._panKeys={},i=this.keyCodes,n=0,o=i.left.length;n<o;n++)e[i.left[n]]=[-1*t,0];for(n=0,o=i.right.length;n<o;n++)e[i.right[n]]=[t,0];for(n=0,o=i.down.length;n<o;n++)e[i.down[n]]=[0,t];for(n=0,o=i.up.length;n<o;n++)e[i.up[n]]=[0,-1*t]},_setZoomDelta:function(t){for(var e=this._zoomKeys={},i=this.keyCodes,n=0,o=i.zoomIn.length;n<o;n++)e[i.zoomIn[n]]=t;for(n=0,o=i.zoomOut.length;n<o;n++)e[i.zoomOut[n]]=-t},_addHooks:function(){S(document,"keydown",this._onKeyDown,this)},_removeHooks:function(){k(document,"keydown",this._onKeyDown,this)},_onKeyDown:function(t){if(!(t.altKey||t.ctrlKey||t.metaKey)){var e,i,n=t.keyCode,o=this._map;if(n in this._panKeys)o._panAnim&&o._panAnim._inProgress||(i=this._panKeys[n],t.shiftKey&&(i=m(i).multiplyBy(3)),o.options.maxBounds&&(i=o._limitOffset(m(i),o.options.maxBounds)),o.options.worldCopyJump?(e=o.wrapLatLng(o.unproject(o.project(o.getCenter()).add(i))),o.panTo(e)):o.panBy(i));else if(n in this._zoomKeys)o.setZoom(o.getZoom()+(t.shiftKey?3:1)*this._zoomKeys[n]);else{if(27!==n||!o._popup||!o._popup.options.closeOnEscapeKey)return;o.closePopup()}Re(t)}}})),Et=(A.addInitHook("addHandler","keyboard",St),A.mergeOptions({scrollWheelZoom:!0,wheelDebounceTime:40,wheelPxPerZoomLevel:60}),n.extend({addHooks:function(){S(this._map._container,"wheel",this._onWheelScroll,this),this._delta=0},removeHooks:function(){k(this._map._container,"wheel",this._onWheelScroll,this)},_onWheelScroll:function(t){var e=He(t),i=this._map.options.wheelDebounceTime,e=(this._delta+=e,this._lastMousePos=this._map.mouseEventToContainerPoint(t),this._startTime||(this._startTime=+new Date),Math.max(i-(+new Date-this._startTime),0));clearTimeout(this._timer),this._timer=setTimeout(a(this._performZoom,this),e),Re(t)},_performZoom:function(){var t=this._map,e=t.getZoom(),i=this._map.options.zoomSnap||0,n=(t._stop(),this._delta/(4*this._map.options.wheelPxPerZoomLevel)),n=4*Math.log(2/(1+Math.exp(-Math.abs(n))))/Math.LN2,i=i?Math.ceil(n/i)*i:n,n=t._limitZoom(e+(0<this._delta?i:-i))-e;this._delta=0,this._startTime=null,n&&("center"===t.options.scrollWheelZoom?t.setZoom(e+n):t.setZoomAround(this._lastMousePos,e+n))}})),kt=(A.addInitHook("addHandler","scrollWheelZoom",Et),A.mergeOptions({tapHold:b.touchNative&&b.safari&&b.mobile,tapTolerance:15}),n.extend({addHooks:function(){S(this._map._container,"touchstart",this._onDown,this)},removeHooks:function(){k(this._map._container,"touchstart",this._onDown,this)},_onDown:function(t){var e;clearTimeout(this._holdTimeout),1===t.touches.length&&(e=t.touches[0],this._startPos=this._newPos=new p(e.clientX,e.clientY),this._holdTimeout=setTimeout(a(function(){this._cancel(),this._isTapValid()&&(S(document,"touchend",O),S(document,"touchend touchcancel",this._cancelClickPrevent),this._simulateEvent("contextmenu",e))},this),600),S(document,"touchend touchcancel contextmenu",this._cancel,this),S(document,"touchmove",this._onMove,this))},_cancelClickPrevent:function t(){k(document,"touchend",O),k(document,"touchend touchcancel",t)},_cancel:function(){clearTimeout(this._holdTimeout),k(document,"touchend touchcancel contextmenu",this._cancel,this),k(document,"touchmove",this._onMove,this)},_onMove:function(t){t=t.touches[0];this._newPos=new p(t.clientX,t.clientY)},_isTapValid:function(){return this._newPos.distanceTo(this._startPos)<=this._map.options.tapTolerance},_simulateEvent:function(t,e){t=new MouseEvent(t,{bubbles:!0,cancelable:!0,view:window,screenX:e.screenX,screenY:e.screenY,clientX:e.clientX,clientY:e.clientY});t._simulated=!0,e.target.dispatchEvent(t)}})),Ot=(A.addInitHook("addHandler","tapHold",kt),A.mergeOptions({touchZoom:b.touch,bounceAtZoomLimits:!0}),n.extend({addHooks:function(){M(this._map._container,"leaflet-touch-zoom"),S(this._map._container,"touchstart",this._onTouchStart,this)},removeHooks:function(){z(this._map._container,"leaflet-touch-zoom"),k(this._map._container,"touchstart",this._onTouchStart,this)},_onTouchStart:function(t){var e,i,n=this._map;!t.touches||2!==t.touches.length||n._animatingZoom||this._zooming||(e=n.mouseEventToContainerPoint(t.touches[0]),i=n.mouseEventToContainerPoint(t.touches[1]),this._centerPoint=n.getSize()._divideBy(2),this._startLatLng=n.containerPointToLatLng(this._centerPoint),"center"!==n.options.touchZoom&&(this._pinchStartLatLng=n.containerPointToLatLng(e.add(i)._divideBy(2))),this._startDist=e.distanceTo(i),this._startZoom=n.getZoom(),this._moved=!1,this._zooming=!0,n._stop(),S(document,"touchmove",this._onTouchMove,this),S(document,"touchend touchcancel",this._onTouchEnd,this),O(t))},_onTouchMove:function(t){if(t.touches&&2===t.touches.length&&this._zooming){var e=this._map,i=e.mouseEventToContainerPoint(t.touches[0]),n=e.mouseEventToContainerPoint(t.touches[1]),o=i.distanceTo(n)/this._startDist;if(this._zoom=e.getScaleZoom(o,this._startZoom),!e.options.bounceAtZoomLimits&&(this._zoom<e.getMinZoom()&&o<1||this._zoom>e.getMaxZoom()&&1<o)&&(this._zoom=e._limitZoom(this._zoom)),"center"===e.options.touchZoom){if(this._center=this._startLatLng,1==o)return}else{i=i._add(n)._divideBy(2)._subtract(this._centerPoint);if(1==o&&0===i.x&&0===i.y)return;this._center=e.unproject(e.project(this._pinchStartLatLng,this._zoom).subtract(i),this._zoom)}this._moved||(e._moveStart(!0,!1),this._moved=!0),r(this._animRequest);n=a(e._move,e,this._center,this._zoom,{pinch:!0,round:!1},void 0);this._animRequest=x(n,this,!0),O(t)}},_onTouchEnd:function(){this._moved&&this._zooming?(this._zooming=!1,r(this._animRequest),k(document,"touchmove",this._onTouchMove,this),k(document,"touchend touchcancel",this._onTouchEnd,this),this._map.options.zoomAnimation?this._map._animateZoom(this._center,this._map._limitZoom(this._zoom),!0,this._map.options.zoomSnap):this._map._resetView(this._center,this._map._limitZoom(this._zoom))):this._zooming=!1}})),Xi=(A.addInitHook("addHandler","touchZoom",Ot),A.BoxZoom=_t,A.DoubleClickZoom=Ct,A.Drag=Zt,A.Keyboard=St,A.ScrollWheelZoom=Et,A.TapHold=kt,A.TouchZoom=Ot,t.Bounds=f,t.Browser=b,t.CRS=ot,t.Canvas=Fi,t.Circle=vi,t.CircleMarker=gi,t.Class=et,t.Control=B,t.DivIcon=Ri,t.DivOverlay=Ai,t.DomEvent=mt,t.DomUtil=pt,t.Draggable=Xe,t.Evented=it,t.FeatureGroup=ci,t.GeoJSON=wi,t.GridLayer=Ni,t.Handler=n,t.Icon=di,t.ImageOverlay=Ei,t.LatLng=v,t.LatLngBounds=s,t.Layer=o,t.LayerGroup=ui,t.LineUtil=vt,t.Map=A,t.Marker=mi,t.Mixin=ft,t.Path=fi,t.Point=p,t.PolyUtil=gt,t.Polygon=xi,t.Polyline=yi,t.Popup=Bi,t.PosAnimation=Fe,t.Projection=wt,t.Rectangle=Yi,t.Renderer=Wi,t.SVG=Gi,t.SVGOverlay=Oi,t.TileLayer=Di,t.Tooltip=Ii,t.Transformation=at,t.Util=tt,t.VideoOverlay=ki,t.bind=a,t.bounds=_,t.canvas=Ui,t.circle=function(t,e,i){return new vi(t,e,i)},t.circleMarker=function(t,e){return new gi(t,e)},t.control=Ue,t.divIcon=function(t){return new Ri(t)},t.extend=l,t.featureGroup=function(t,e){return new ci(t,e)},t.geoJSON=Si,t.geoJson=Mt,t.gridLayer=function(t){return new Ni(t)},t.icon=function(t){return new di(t)},t.imageOverlay=function(t,e,i){return new Ei(t,e,i)},t.latLng=w,t.latLngBounds=g,t.layerGroup=function(t,e){return new ui(t,e)},t.map=function(t,e){return new A(t,e)},t.marker=function(t,e){return new mi(t,e)},t.point=m,t.polygon=function(t,e){return new xi(t,e)},t.polyline=function(t,e){return new yi(t,e)},t.popup=function(t,e){return new Bi(t,e)},t.rectangle=function(t,e){return new Yi(t,e)},t.setOptions=c,t.stamp=h,t.svg=Ki,t.svgOverlay=function(t,e,i){return new Oi(t,e,i)},t.tileLayer=ji,t.tooltip=function(t,e){return new Ii(t,e)},t.transformation=ht,t.version="1.9.4",t.videoOverlay=function(t,e,i){return new ki(t,e,i)},window.L);t.noConflict=function(){return window.L=Xi,this},window.L=t});
</script>
<script nonce="<?= e($nonce) ?>">
'use strict';
const CSRF = <?= json_encode($_SESSION['csrf']) ?>;
const YO = <?= json_encode($usuario ? (int) $usuario['id'] : null) ?>;
const MI_DEPARTAMENTO = <?= json_encode($usuario['departamento'] ?? 'general') ?>;
const URL_CALLES = <?= json_encode(URL_CALLES) ?>;
const BASE = {"deptos":[["Ahuachapán",[[[[13.7314,-90.0983],[13.7963,-90.1143],[13.812,-90.1148],[13.8283,-90.1123],[13.8441,-90.107],[13.8585,-90.099],[13.8705,-90.0871],[13.8847,-90.0596],[13.8943,-90.0474],[13.9084,-90.0381],[13.9229,-90.0315],[13.937,-90.023],[13.9497,-90.0082],[14.0152,-89.9121],[14.0359,-89.8908],[14.0427,-89.8801],[14.0591,-89.8359],[14.0601,-89.8211],[14.0555,-89.803],[14.0358,-89.7769],[14.03,-89.7623],[14.0376,-89.7476],[14.0432,-89.7473],[14.0449,-89.748],[14.0415,-89.7397],[14.0303,-89.7216],[14.0273,-89.7179],[14.0252,-89.7162],[14.023,-89.715],[14.0149,-89.7128],[14.0125,-89.7118],[14.0103,-89.7103],[14.0069,-89.7067],[14.0038,-89.7027],[14.0002,-89.699],[14.0,-89.699],[13.9961,-89.6968],[13.9937,-89.6959],[13.9758,-89.6988],[13.909,-89.7188],[13.9017,-89.7366],[13.8958,-89.7585],[13.894,-89.7707],[13.8922,-89.7735],[13.8893,-89.7756],[13.8829,-89.7766],[13.8787,-89.7769],[13.86,-89.7745],[13.8541,-89.7728],[13.8496,-89.771],[13.845,-89.7686],[13.8427,-89.7677],[13.8392,-89.7683],[13.809,-89.7887],[13.8036,-89.7906],[13.7996,-89.7911],[13.7736,-89.7827],[13.768,-89.7816],[13.7641,-89.783],[13.7593,-89.7859],[13.7506,-89.7935],[13.7452,-89.7965],[13.7409,-89.7981],[13.7317,-89.7986],[13.7292,-89.7994],[13.7068,-89.8123],[13.7019,-89.8141],[13.6797,-89.8198],[13.6777,-89.8248],[13.6767,-89.8331],[13.6783,-89.8632],[13.6796,-89.8694],[13.681,-89.8714],[13.6877,-89.8787],[13.7024,-89.8918],[13.704,-89.8938],[13.7068,-89.8979],[13.7079,-89.9003],[13.7089,-89.903],[13.7092,-89.9065],[13.7092,-89.9106],[13.7082,-89.9163],[13.7071,-89.9196],[13.7058,-89.9226],[13.7042,-89.925],[13.7019,-89.9278],[13.6931,-89.9353],[13.6688,-89.9512],[13.6651,-89.9535],[13.6952,-90.0212],[13.7314,-90.0983]]]]],["Santa Ana",[[[[14.0449,-89.748],[14.0594,-89.7545],[14.0671,-89.7554],[14.0752,-89.7526],[14.1487,-89.7099],[14.17,-89.6898],[14.1889,-89.6646],[14.2006,-89.6383],[14.2256,-89.5309],[14.2318,-89.5245],[14.2474,-89.5247],[14.2515,-89.5279],[14.2576,-89.5405],[14.2618,-89.5449],[14.2683,-89.5468],[14.2836,-89.5486],[14.2883,-89.5499],[14.299,-89.5557],[14.3028,-89.5586],[14.3081,-89.5644],[14.3111,-89.5713],[14.3138,-89.5922],[14.328,-89.5984],[14.3364,-89.5924],[14.3434,-89.5824],[14.3531,-89.5761],[14.3648,-89.579],[14.3747,-89.5863],[14.386,-89.5906],[14.4018,-89.5841],[14.412,-89.5699],[14.4108,-89.5552],[14.4001,-89.5442],[14.3815,-89.5414],[14.3911,-89.5278],[14.4201,-89.503],[14.4229,-89.4961],[14.4274,-89.4853],[14.4254,-89.4694],[14.4196,-89.4581],[14.4155,-89.4468],[14.4187,-89.4311],[14.4415,-89.4084],[14.4454,-89.3982],[14.426,-89.3969],[14.4337,-89.3917],[14.436,-89.3906],[14.4155,-89.3618],[14.4155,-89.3616],[14.4131,-89.3462],[14.3785,-89.3081],[14.3713,-89.3014],[14.3694,-89.3002],[14.3619,-89.2968],[14.3546,-89.2924],[14.3524,-89.2902],[14.3497,-89.2866],[14.3421,-89.2718],[14.3404,-89.2696],[14.3341,-89.2648],[14.3228,-89.2465],[14.2866,-89.2594],[14.2665,-89.2633],[14.257,-89.2721],[14.2423,-89.3093],[14.2223,-89.3095],[14.2112,-89.3085],[14.2074,-89.3089],[14.2028,-89.3108],[14.1766,-89.3302],[14.1732,-89.3337],[14.1718,-89.3357],[14.1705,-89.338],[14.1696,-89.3405],[14.1688,-89.3433],[14.1683,-89.3464],[14.1677,-89.3567],[14.1673,-89.3593],[14.1666,-89.362],[14.1655,-89.3644],[14.1643,-89.3663],[14.1625,-89.3684],[14.1418,-89.38],[14.1386,-89.3824],[14.1368,-89.3844],[14.1355,-89.3867],[14.1346,-89.3892],[14.1358,-89.408],[14.0716,-89.4272],[14.0502,-89.4241],[14.0402,-89.413],[14.0374,-89.3981],[14.0375,-89.3831],[14.0406,-89.3714],[13.9853,-89.3822],[13.9708,-89.3839],[13.9677,-89.3837],[13.9486,-89.3852],[13.9454,-89.3863],[13.9427,-89.3885],[13.9405,-89.3937],[13.9403,-89.3974],[13.9404,-89.4007],[13.9401,-89.4035],[13.939,-89.4056],[13.9265,-89.4136],[13.9245,-89.4168],[13.9241,-89.4196],[13.9249,-89.4221],[13.9251,-89.4248],[13.9244,-89.4272],[13.9231,-89.4293],[13.9212,-89.4309],[13.9156,-89.4321],[13.8888,-89.4334],[13.8708,-89.4326],[13.8495,-89.4345],[13.8029,-89.452],[13.7751,-89.4566],[13.7839,-89.5043],[13.7882,-89.517],[13.7901,-89.5186],[13.7922,-89.52],[13.8068,-89.5261],[13.8189,-89.5393],[13.8342,-89.5605],[13.8398,-89.5701],[13.8427,-89.5769],[13.8421,-89.5796],[13.8407,-89.5816],[13.8388,-89.5833],[13.8346,-89.586],[13.8275,-89.5892],[13.822,-89.5905],[13.8131,-89.5905],[13.8106,-89.5911],[13.8084,-89.5934],[13.8066,-89.597],[13.8049,-89.6042],[13.8058,-89.6089],[13.8071,-89.6121],[13.8088,-89.6143],[13.8107,-89.616],[13.813,-89.6173],[13.8161,-89.6184],[13.8194,-89.6208],[13.824,-89.6254],[13.8251,-89.6316],[13.8271,-89.6348],[13.8292,-89.6361],[13.8317,-89.6357],[13.8339,-89.6345],[13.8359,-89.6328],[13.8389,-89.629],[13.8407,-89.6274],[13.8429,-89.6261],[13.8457,-89.6253],[13.8485,-89.6251],[13.8537,-89.6262],[13.8607,-89.6306],[13.8662,-89.6367],[13.8696,-89.6399],[13.8725,-89.6421],[13.8796,-89.6452],[13.8836,-89.6482],[13.899,-89.6644],[13.9032,-89.6703],[13.9054,-89.6749],[13.9054,-89.6781],[13.905,-89.6811],[13.9036,-89.6866],[13.9033,-89.6956],[13.909,-89.7188],[13.9758,-89.6988],[13.9937,-89.6959],[13.9961,-89.6968],[14.0,-89.699],[14.0002,-89.699],[14.0038,-89.7027],[14.0069,-89.7067],[14.0103,-89.7103],[14.0125,-89.7118],[14.0149,-89.7128],[14.023,-89.715],[14.0252,-89.7162],[14.0273,-89.7179],[14.0303,-89.7216],[14.0415,-89.7397],[14.0449,-89.748]]]]],["Chalatenango",[[[[14.4131,-89.3462],[14.4071,-89.3076],[14.3927,-89.2765],[14.3821,-89.2255],[14.3647,-89.2002],[14.3513,-89.154],[14.3597,-89.1445],[14.3867,-89.1301],[14.3947,-89.1222],[14.3971,-89.1133],[14.396,-89.1075],[14.3915,-89.1026],[14.384,-89.0968],[14.3748,-89.0918],[14.3649,-89.0897],[14.3547,-89.0906],[14.3449,-89.0945],[14.3353,-89.0831],[14.3315,-89.049],[14.3237,-89.033],[14.3113,-89.0266],[14.2807,-89.0226],[14.2717,-89.0181],[14.253,-88.9928],[14.2421,-88.9835],[14.2274,-88.9746],[14.2148,-88.9708],[14.2102,-88.9702],[14.202,-88.9692],[14.1914,-88.966],[14.1852,-88.9572],[14.1873,-88.9475],[14.194,-88.9356],[14.1999,-88.9216],[14.1996,-88.906],[14.1842,-88.8813],[14.1585,-88.8603],[14.1286,-88.8453],[14.1004,-88.8388],[14.1029,-88.8212],[14.0997,-88.7773],[14.1043,-88.7654],[14.1105,-88.7551],[14.1113,-88.7464],[14.0999,-88.7392],[14.083,-88.7401],[14.0666,-88.7461],[14.0525,-88.7466],[14.0425,-88.731],[14.0397,-88.7095],[14.038,-88.7049],[14.032,-88.6977],[14.0253,-88.6927],[14.0169,-88.6904],[14.0118,-88.6908],[14.005,-88.7369],[13.9953,-88.7576],[13.9854,-88.7651],[13.9803,-88.7719],[13.9749,-88.7838],[13.9553,-88.8453],[13.9497,-88.8604],[13.9464,-88.874],[13.9487,-88.9002],[13.9479,-88.9297],[13.9497,-88.9462],[13.9556,-88.9617],[13.9541,-88.9798],[13.964,-89.0012],[13.9663,-89.005],[13.9703,-89.0095],[13.978,-89.0148],[13.9834,-89.0175],[13.988,-89.0192],[13.9905,-89.0198],[13.993,-89.0202],[13.9957,-89.0202],[14.0,-89.0194],[14.0002,-89.0194],[14.0018,-89.0198],[14.0046,-89.0216],[14.0299,-89.0436],[14.0377,-89.0481],[14.0396,-89.0496],[14.0513,-89.0665],[14.0576,-89.0738],[14.0603,-89.0788],[14.0694,-89.1046],[14.0755,-89.1171],[14.0759,-89.1206],[14.076,-89.1237],[14.067,-89.1413],[14.0546,-89.169],[14.0574,-89.1803],[14.0682,-89.1944],[14.0558,-89.2008],[14.056,-89.2147],[14.0648,-89.2354],[14.0622,-89.2431],[14.0531,-89.256],[14.0511,-89.2602],[14.0521,-89.2673],[14.0564,-89.2768],[14.0573,-89.2801],[14.0596,-89.2964],[14.0696,-89.3144],[14.0716,-89.3248],[14.0644,-89.3346],[14.0596,-89.3437],[14.0573,-89.3555],[14.0542,-89.3638],[14.0474,-89.367],[14.0406,-89.3714],[14.0375,-89.3831],[14.0374,-89.3981],[14.0402,-89.413],[14.0502,-89.4241],[14.0716,-89.4272],[14.1358,-89.408],[14.1346,-89.3892],[14.1355,-89.3867],[14.1368,-89.3844],[14.1386,-89.3824],[14.1418,-89.38],[14.1625,-89.3684],[14.1643,-89.3663],[14.1655,-89.3644],[14.1666,-89.362],[14.1673,-89.3593],[14.1677,-89.3567],[14.1683,-89.3464],[14.1688,-89.3433],[14.1696,-89.3405],[14.1705,-89.338],[14.1718,-89.3357],[14.1732,-89.3337],[14.1766,-89.3302],[14.2028,-89.3108],[14.2074,-89.3089],[14.2112,-89.3085],[14.2223,-89.3095],[14.2423,-89.3093],[14.257,-89.2721],[14.2665,-89.2633],[14.2866,-89.2594],[14.3228,-89.2465],[14.3341,-89.2648],[14.3404,-89.2696],[14.3421,-89.2718],[14.3497,-89.2866],[14.3524,-89.2902],[14.3546,-89.2924],[14.3619,-89.2968],[14.3694,-89.3002],[14.3713,-89.3014],[14.3785,-89.3081],[14.4131,-89.3462]]]]],["Cabañas",[[[[14.0118,-88.6908],[14.01,-88.6909],[14.0123,-88.6848],[14.0161,-88.6593],[14.0145,-88.6339],[13.9909,-88.5581],[13.9876,-88.514],[13.9837,-88.5044],[13.9751,-88.4954],[13.972,-88.4962],[13.9696,-88.4965],[13.9691,-88.4971],[13.9684,-88.4979],[13.9684,-88.4982],[13.9689,-88.5023],[13.9666,-88.5012],[13.9557,-88.4961],[13.944,-88.4968],[13.9319,-88.5002],[13.9171,-88.5023],[13.9076,-88.4995],[13.8813,-88.4887],[13.8653,-88.488],[13.8512,-88.4968],[13.8496,-88.4987],[13.8457,-88.503],[13.8333,-88.4968],[13.8214,-88.4982],[13.8114,-88.5053],[13.8047,-88.516],[13.7908,-88.5139],[13.7769,-88.5232],[13.7597,-88.5324],[13.7594,-88.5323],[13.7487,-88.5486],[13.7512,-88.558],[13.7542,-88.5832],[13.7554,-88.5869],[13.7571,-88.5889],[13.7593,-88.5901],[13.7617,-88.5909],[13.7671,-88.5922],[13.7694,-88.5936],[13.7708,-88.5964],[13.7726,-88.6033],[13.7737,-88.6058],[13.7776,-88.6124],[13.7812,-88.6231],[13.7824,-88.6255],[13.7956,-88.6439],[13.7967,-88.6461],[13.7987,-88.6571],[13.7994,-88.6709],[13.8006,-88.6774],[13.8003,-88.7094],[13.8009,-88.7165],[13.8022,-88.7212],[13.8123,-88.7356],[13.812,-88.7389],[13.8102,-88.7425],[13.8037,-88.7475],[13.8003,-88.7508],[13.7981,-88.7543],[13.7986,-88.7602],[13.8004,-88.7673],[13.7986,-88.7739],[13.7852,-88.805],[13.7822,-88.8147],[13.7811,-88.8216],[13.7845,-88.832],[13.7858,-88.8378],[13.7861,-88.8442],[13.7823,-88.8471],[13.7793,-88.8489],[13.7506,-88.8503],[13.7598,-88.8849],[13.7649,-88.8938],[13.7674,-88.8948],[13.7769,-88.9013],[13.787,-88.9109],[13.7923,-88.915],[13.7967,-88.9174],[13.8032,-88.9188],[13.807,-88.92],[13.8157,-88.925],[13.8199,-88.9262],[13.8244,-88.927],[13.8322,-88.9306],[13.8374,-88.9355],[13.8428,-88.9436],[13.8492,-88.9498],[13.8761,-88.9693],[13.8847,-88.974],[13.891,-88.9765],[13.894,-88.976],[13.8968,-88.9752],[13.8992,-88.9742],[13.9013,-88.9727],[13.903,-88.9711],[13.9046,-88.9691],[13.9121,-88.9558],[13.9152,-88.952],[13.9187,-88.9486],[13.923,-88.9457],[13.9252,-88.9445],[13.9479,-88.9297],[13.9487,-88.9002],[13.9464,-88.874],[13.9497,-88.8604],[13.9553,-88.8453],[13.9749,-88.7838],[13.9803,-88.7719],[13.9854,-88.7651],[13.9953,-88.7576],[14.005,-88.7369],[14.0118,-88.6908]]]]],["Morazán",[[[[13.9929,-88.2351],[13.9913,-88.2201],[13.9908,-88.2177],[13.9856,-88.1935],[13.9852,-88.1775],[13.9913,-88.1254],[13.9898,-88.099],[13.9805,-88.0875],[13.9434,-88.0729],[13.9265,-88.0584],[13.9101,-88.04],[13.8912,-88.0236],[13.8664,-88.0153],[13.8885,-87.9697],[13.8925,-87.9548],[13.892,-87.9526],[13.8724,-87.9494],[13.8561,-87.945],[13.8279,-87.9431],[13.7672,-87.9472],[13.7639,-87.947],[13.7612,-87.9463],[13.7591,-87.945],[13.7534,-87.9405],[13.7512,-87.9391],[13.7489,-87.9381],[13.7463,-87.9374],[13.7403,-87.9364],[13.7212,-87.9367],[13.698,-87.9396],[13.6711,-87.9456],[13.6133,-87.9686],[13.5945,-87.9703],[13.5837,-87.9776],[13.5514,-88.0085],[13.5549,-88.0301],[13.5543,-88.0404],[13.5426,-88.0796],[13.5418,-88.087],[13.5425,-88.0919],[13.5441,-88.0933],[13.5469,-88.095],[13.5489,-88.0959],[13.5516,-88.0983],[13.5545,-88.1015],[13.5632,-88.1163],[13.5648,-88.1185],[13.5668,-88.12],[13.569,-88.1211],[13.5869,-88.124],[13.5921,-88.1255],[13.5989,-88.1292],[13.6043,-88.1335],[13.6065,-88.1372],[13.6077,-88.1409],[13.6047,-88.1796],[13.6035,-88.1853],[13.6016,-88.1904],[13.5969,-88.1985],[13.5953,-88.2039],[13.5965,-88.2056],[13.5983,-88.2057],[13.6004,-88.2045],[13.6082,-88.1986],[13.6106,-88.1976],[13.6132,-88.1974],[13.6158,-88.199],[13.618,-88.2013],[13.6224,-88.2084],[13.6242,-88.2106],[13.6261,-88.2122],[13.6285,-88.2131],[13.6312,-88.2139],[13.6343,-88.2143],[13.6381,-88.2164],[13.6428,-88.2201],[13.6497,-88.2296],[13.6532,-88.2333],[13.6592,-88.2351],[13.6642,-88.2384],[13.6753,-88.2511],[13.6811,-88.2563],[13.6858,-88.2594],[13.7109,-88.2611],[13.7136,-88.2609],[13.7157,-88.2598],[13.7175,-88.2581],[13.7406,-88.2252],[13.743,-88.2207],[13.7457,-88.213],[13.7471,-88.2107],[13.7487,-88.2088],[13.7506,-88.2072],[13.7535,-88.2064],[13.7572,-88.2065],[13.7631,-88.2082],[13.767,-88.2108],[13.7696,-88.2131],[13.7947,-88.2509],[13.7996,-88.2565],[13.8033,-88.2601],[13.8058,-88.261],[13.8086,-88.2617],[13.8183,-88.2622],[13.8239,-88.2612],[13.8257,-88.2607],[13.8274,-88.2601],[13.8294,-88.2589],[13.8331,-88.2559],[13.8346,-88.2541],[13.836,-88.2519],[13.8377,-88.2502],[13.8397,-88.2487],[13.8419,-88.2475],[13.8445,-88.2465],[13.8472,-88.2459],[13.8533,-88.2461],[13.8616,-88.2493],[13.8691,-88.2532],[13.8735,-88.2548],[13.8768,-88.2552],[13.8848,-88.257],[13.9118,-88.2687],[13.9191,-88.2742],[13.926,-88.2702],[13.9331,-88.2636],[13.9381,-88.2516],[13.9367,-88.2428],[13.9381,-88.2364],[13.9518,-88.2316],[13.9545,-88.2334],[13.9625,-88.2423],[13.9661,-88.2444],[13.9859,-88.2454],[13.9893,-88.2449],[13.9929,-88.2351]]]]],["San Miguel",[[[[13.8851,-88.3262],[13.8976,-88.3193],[13.9015,-88.3084],[13.9024,-88.2963],[13.906,-88.2854],[13.9133,-88.2775],[13.9191,-88.2742],[13.9118,-88.2687],[13.8848,-88.257],[13.8768,-88.2552],[13.8735,-88.2548],[13.8691,-88.2532],[13.8616,-88.2493],[13.8533,-88.2461],[13.8472,-88.2459],[13.8445,-88.2465],[13.8419,-88.2475],[13.8397,-88.2487],[13.8377,-88.2502],[13.836,-88.2519],[13.8346,-88.2541],[13.8331,-88.2559],[13.8294,-88.2589],[13.8274,-88.2601],[13.8257,-88.2607],[13.8239,-88.2612],[13.8183,-88.2622],[13.8086,-88.2617],[13.8058,-88.261],[13.8033,-88.2601],[13.7996,-88.2565],[13.7947,-88.2509],[13.7696,-88.2131],[13.767,-88.2108],[13.7631,-88.2082],[13.7572,-88.2065],[13.7535,-88.2064],[13.7506,-88.2072],[13.7487,-88.2088],[13.7471,-88.2107],[13.7457,-88.213],[13.743,-88.2207],[13.7406,-88.2252],[13.7175,-88.2581],[13.7157,-88.2598],[13.7136,-88.2609],[13.7109,-88.2611],[13.6858,-88.2594],[13.6811,-88.2563],[13.6753,-88.2511],[13.6642,-88.2384],[13.6592,-88.2351],[13.6532,-88.2333],[13.6497,-88.2296],[13.6428,-88.2201],[13.6381,-88.2164],[13.6343,-88.2143],[13.6312,-88.2139],[13.6285,-88.2131],[13.6261,-88.2122],[13.6242,-88.2106],[13.6224,-88.2084],[13.618,-88.2013],[13.6158,-88.199],[13.6132,-88.1974],[13.6106,-88.1976],[13.6082,-88.1986],[13.6004,-88.2045],[13.5983,-88.2057],[13.5965,-88.2056],[13.5953,-88.2039],[13.5969,-88.1985],[13.6016,-88.1904],[13.6035,-88.1853],[13.6047,-88.1796],[13.6077,-88.1409],[13.6065,-88.1372],[13.6043,-88.1335],[13.5989,-88.1292],[13.5921,-88.1255],[13.5869,-88.124],[13.569,-88.1211],[13.5668,-88.12],[13.5648,-88.1185],[13.5632,-88.1163],[13.5545,-88.1015],[13.5516,-88.0983],[13.5489,-88.0959],[13.5469,-88.095],[13.5441,-88.0933],[13.5425,-88.0919],[13.5418,-88.087],[13.5426,-88.0796],[13.5543,-88.0404],[13.5549,-88.0301],[13.5514,-88.0085],[13.5429,-88.0151],[13.5302,-88.0172],[13.5,-88.0167],[13.4856,-88.0128],[13.4824,-88.0128],[13.4789,-88.0138],[13.4746,-88.0175],[13.4722,-88.0203],[13.4703,-88.023],[13.4679,-88.0274],[13.4664,-88.0292],[13.4624,-88.0308],[13.456,-88.0316],[13.4303,-88.0311],[13.4127,-88.0282],[13.4102,-88.0273],[13.4078,-88.026],[13.3932,-88.0167],[13.3908,-88.0155],[13.3884,-88.0146],[13.386,-88.0142],[13.314,-88.0271],[13.3099,-88.0267],[13.304,-88.0252],[13.2979,-88.0259],[13.2562,-88.0389],[13.2539,-88.0413],[13.2525,-88.046],[13.2526,-88.0493],[13.2532,-88.0526],[13.2568,-88.0631],[13.2619,-88.0717],[13.2678,-88.0799],[13.2687,-88.082],[13.2589,-88.0846],[13.2511,-88.086],[13.1728,-88.0915],[13.1727,-88.0915],[13.174,-88.0984],[13.174,-88.1052],[13.1712,-88.1125],[13.2407,-88.1738],[13.2417,-88.1764],[13.2422,-88.1793],[13.2424,-88.1824],[13.2382,-88.2096],[13.2388,-88.2121],[13.2408,-88.2139],[13.2457,-88.214],[13.249,-88.2135],[13.2522,-88.2125],[13.2656,-88.205],[13.2683,-88.2056],[13.2715,-88.2079],[13.2749,-88.2145],[13.2778,-88.2183],[13.2815,-88.2206],[13.2963,-88.2209],[13.2992,-88.2212],[13.3023,-88.2222],[13.3053,-88.2238],[13.3088,-88.2271],[13.3093,-88.2314],[13.309,-88.2345],[13.304,-88.2439],[13.3019,-88.2489],[13.3014,-88.2518],[13.3012,-88.2547],[13.3016,-88.2574],[13.3025,-88.26],[13.3038,-88.2621],[13.307,-88.2659],[13.3084,-88.268],[13.3093,-88.2706],[13.3095,-88.2734],[13.3094,-88.2759],[13.3113,-88.2789],[13.3151,-88.283],[13.3254,-88.2919],[13.3295,-88.297],[13.332,-88.3015],[13.3342,-88.3211],[13.3356,-88.3264],[13.3388,-88.3339],[13.3401,-88.3361],[13.3415,-88.3379],[13.3503,-88.3449],[13.366,-88.355],[13.3767,-88.3604],[13.3947,-88.3657],[13.4023,-88.3672],[13.4083,-88.3678],[13.4147,-88.3676],[13.4178,-88.3682],[13.4204,-88.3697],[13.4217,-88.3737],[13.4201,-88.3783],[13.4201,-88.3802],[13.4212,-88.3815],[13.4244,-88.3827],[13.4428,-88.3859],[13.4493,-88.3861],[13.4627,-88.3878],[13.4657,-88.3879],[13.4687,-88.3877],[13.4712,-88.3868],[13.473,-88.3853],[13.4736,-88.3834],[13.473,-88.382],[13.4721,-88.3808],[13.4705,-88.3795],[13.4693,-88.3778],[13.4691,-88.376],[13.4707,-88.3746],[13.4732,-88.3736],[13.4795,-88.3732],[13.4856,-88.3734],[13.4886,-88.373],[13.4912,-88.3722],[13.4936,-88.3709],[13.4954,-88.3693],[13.5002,-88.364],[13.5005,-88.3638],[13.5031,-88.3625],[13.5052,-88.3622],[13.509,-88.3626],[13.5222,-88.3667],[13.5274,-88.3675],[13.5316,-88.3675],[13.5394,-88.3654],[13.5418,-88.3654],[13.5455,-88.3667],[13.5704,-88.3788],[13.5731,-88.3796],[13.576,-88.3799],[13.5819,-88.3802],[13.5849,-88.3797],[13.5874,-88.3788],[13.5897,-88.3778],[13.5915,-88.3761],[13.5927,-88.3738],[13.5945,-88.3684],[13.5956,-88.3662],[13.5974,-88.3645],[13.5994,-88.3631],[13.6019,-88.3621],[13.6046,-88.3617],[13.6082,-88.3622],[13.6123,-88.3635],[13.6193,-88.3664],[13.6277,-88.3683],[13.6307,-88.3683],[13.6336,-88.3678],[13.6466,-88.363],[13.6494,-88.3629],[13.652,-88.3663],[13.6538,-88.3724],[13.6568,-88.3968],[13.6594,-88.4045],[13.6654,-88.4132],[13.6717,-88.4201],[13.6846,-88.4284],[13.6921,-88.4345],[13.6928,-88.4465],[13.6883,-88.4873],[13.7057,-88.4988],[13.7358,-88.5297],[13.7594,-88.5323],[13.7597,-88.5324],[13.7769,-88.5232],[13.7908,-88.5139],[13.8047,-88.516],[13.8114,-88.5053],[13.8214,-88.4982],[13.8333,-88.4968],[13.8457,-88.503],[13.8496,-88.4987],[13.8512,-88.4968],[13.8525,-88.4702],[13.8636,-88.4514],[13.8711,-88.4332],[13.8798,-88.3929],[13.8793,-88.3834],[13.8731,-88.3674],[13.8724,-88.3601],[13.8753,-88.3589],[13.8812,-88.3589],[13.8874,-88.3582],[13.891,-88.3551],[13.8914,-88.3486],[13.89,-88.3406],[13.8877,-88.3326],[13.8851,-88.3262]]]]],["La Unión",[[[[13.9159,-87.8179],[13.9086,-87.8085],[13.8823,-87.7987],[13.8705,-87.7906],[13.8674,-87.7854],[13.8621,-87.7714],[13.8589,-87.7653],[13.8456,-87.7495],[13.8219,-87.7212],[13.815,-87.7036],[13.8005,-87.7126],[13.7551,-87.7328],[13.7388,-87.7378],[13.7222,-87.7314],[13.7115,-87.7363],[13.7022,-87.7463],[13.6899,-87.755],[13.6723,-87.7586],[13.6352,-87.7578],[13.6169,-87.7601],[13.5605,-87.7841],[13.5328,-87.7899],[13.51,-87.7795],[13.5064,-87.7692],[13.5132,-87.748],[13.5077,-87.7334],[13.499,-87.7257],[13.487,-87.7206],[13.4737,-87.7188],[13.4608,-87.7212],[13.4417,-87.7384],[13.4066,-87.8172],[13.4068,-87.8179],[13.4113,-87.8257],[13.4195,-87.8307],[13.4409,-87.8383],[13.3933,-87.8664],[13.3653,-87.8738],[13.3528,-87.8554],[13.3485,-87.8436],[13.3174,-87.8104],[13.305,-87.7915],[13.2991,-87.7899],[13.287,-87.7899],[13.2657,-87.7981],[13.2504,-87.818],[13.2139,-87.8923],[13.1982,-87.9125],[13.1822,-87.916],[13.1666,-87.8929],[13.1586,-87.9282],[13.1679,-88.066],[13.1727,-88.0915],[13.1728,-88.0915],[13.2511,-88.086],[13.2589,-88.0846],[13.2687,-88.082],[13.2678,-88.0799],[13.2619,-88.0717],[13.2568,-88.0631],[13.2532,-88.0526],[13.2526,-88.0493],[13.2525,-88.046],[13.2539,-88.0413],[13.2562,-88.0389],[13.2979,-88.0259],[13.304,-88.0252],[13.3099,-88.0267],[13.314,-88.0271],[13.386,-88.0142],[13.3884,-88.0146],[13.3908,-88.0155],[13.3932,-88.0167],[13.4078,-88.026],[13.4102,-88.0273],[13.4127,-88.0282],[13.4303,-88.0311],[13.456,-88.0316],[13.4624,-88.0308],[13.4664,-88.0292],[13.4679,-88.0274],[13.4703,-88.023],[13.4722,-88.0203],[13.4746,-88.0175],[13.4789,-88.0138],[13.4824,-88.0128],[13.4856,-88.0128],[13.5,-88.0167],[13.5302,-88.0172],[13.5429,-88.0151],[13.5514,-88.0085],[13.5837,-87.9776],[13.5945,-87.9703],[13.6133,-87.9686],[13.6711,-87.9456],[13.698,-87.9396],[13.7212,-87.9367],[13.7403,-87.9364],[13.7463,-87.9374],[13.7489,-87.9381],[13.7512,-87.9391],[13.7534,-87.9405],[13.7591,-87.945],[13.7612,-87.9463],[13.7639,-87.947],[13.7672,-87.9472],[13.8279,-87.9431],[13.8561,-87.945],[13.8724,-87.9494],[13.892,-87.9526],[13.8909,-87.9469],[13.8816,-87.9322],[13.8796,-87.9253],[13.8819,-87.9208],[13.8915,-87.9079],[13.8941,-87.9001],[13.8935,-87.8901],[13.8896,-87.8705],[13.8902,-87.8609],[13.8969,-87.8512],[13.9071,-87.843],[13.9153,-87.8329],[13.9159,-87.8179]]],[[[13.1984,-87.7263],[13.2111,-87.7272],[13.2162,-87.7199],[13.2117,-87.7061],[13.1933,-87.6976],[13.1781,-87.697],[13.1679,-87.6932],[13.1634,-87.7017],[13.1679,-87.7146],[13.1641,-87.7231],[13.1749,-87.723],[13.1857,-87.7284],[13.1984,-87.7263]]],[[[13.248,-87.7658],[13.2436,-87.7579],[13.2289,-87.7514],[13.2207,-87.7573],[13.2143,-87.7638],[13.2257,-87.7769],[13.2416,-87.7802],[13.2474,-87.7743],[13.248,-87.7658]]]]],["Sonsonate",[[[[13.5131,-89.6094],[13.5144,-89.6164],[13.5347,-89.6798],[13.528,-89.7131],[13.5269,-89.808],[13.5371,-89.8233],[13.5739,-89.8334],[13.5968,-89.8371],[13.6069,-89.8497],[13.6193,-89.8703],[13.6641,-89.9513],[13.6651,-89.9535],[13.6688,-89.9512],[13.6931,-89.9353],[13.7019,-89.9278],[13.7042,-89.925],[13.7058,-89.9226],[13.7071,-89.9196],[13.7082,-89.9163],[13.7092,-89.9106],[13.7092,-89.9065],[13.7089,-89.903],[13.7079,-89.9003],[13.7068,-89.8979],[13.704,-89.8938],[13.7024,-89.8918],[13.6877,-89.8787],[13.681,-89.8714],[13.6796,-89.8694],[13.6783,-89.8632],[13.6767,-89.8331],[13.6777,-89.8248],[13.6797,-89.8198],[13.7019,-89.8141],[13.7068,-89.8123],[13.7292,-89.7994],[13.7317,-89.7986],[13.7409,-89.7981],[13.7452,-89.7965],[13.7506,-89.7935],[13.7593,-89.7859],[13.7641,-89.783],[13.768,-89.7816],[13.7736,-89.7827],[13.7996,-89.7911],[13.8036,-89.7906],[13.809,-89.7887],[13.8392,-89.7683],[13.8427,-89.7677],[13.845,-89.7686],[13.8496,-89.771],[13.8541,-89.7728],[13.86,-89.7745],[13.8787,-89.7769],[13.8829,-89.7766],[13.8893,-89.7756],[13.8922,-89.7735],[13.894,-89.7707],[13.8958,-89.7585],[13.9017,-89.7366],[13.909,-89.7188],[13.9033,-89.6956],[13.9036,-89.6866],[13.905,-89.6811],[13.9054,-89.6781],[13.9054,-89.6749],[13.9032,-89.6703],[13.899,-89.6644],[13.8836,-89.6482],[13.8796,-89.6452],[13.8725,-89.6421],[13.8696,-89.6399],[13.8662,-89.6367],[13.8607,-89.6306],[13.8537,-89.6262],[13.8485,-89.6251],[13.8457,-89.6253],[13.8429,-89.6261],[13.8407,-89.6274],[13.8389,-89.629],[13.8359,-89.6328],[13.8339,-89.6345],[13.8317,-89.6357],[13.8292,-89.6361],[13.8271,-89.6348],[13.8251,-89.6316],[13.824,-89.6254],[13.8194,-89.6208],[13.8161,-89.6184],[13.813,-89.6173],[13.8107,-89.616],[13.8088,-89.6143],[13.8071,-89.6121],[13.8058,-89.6089],[13.8049,-89.6042],[13.8066,-89.597],[13.8084,-89.5934],[13.8106,-89.5911],[13.8131,-89.5905],[13.822,-89.5905],[13.8275,-89.5892],[13.8346,-89.586],[13.8388,-89.5833],[13.8407,-89.5816],[13.8421,-89.5796],[13.8427,-89.5769],[13.8398,-89.5701],[13.8342,-89.5605],[13.8189,-89.5393],[13.8068,-89.5261],[13.7922,-89.52],[13.7901,-89.5186],[13.7882,-89.517],[13.7839,-89.5043],[13.7751,-89.4566],[13.7716,-89.4452],[13.7704,-89.4428],[13.769,-89.4407],[13.7674,-89.439],[13.7653,-89.4377],[13.7629,-89.4367],[13.7601,-89.4362],[13.7564,-89.4376],[13.7524,-89.4403],[13.7463,-89.4475],[13.7418,-89.4538],[13.7335,-89.4685],[13.7286,-89.474],[13.7145,-89.4858],[13.7114,-89.4898],[13.7097,-89.4938],[13.7091,-89.5008],[13.7084,-89.503],[13.7061,-89.5071],[13.7043,-89.5091],[13.7006,-89.5113],[13.6952,-89.5135],[13.6833,-89.5164],[13.6717,-89.518],[13.6497,-89.5167],[13.6464,-89.517],[13.6415,-89.5197],[13.635,-89.5246],[13.6138,-89.5464],[13.6124,-89.5485],[13.6104,-89.5505],[13.6073,-89.5527],[13.6023,-89.5551],[13.594,-89.557],[13.582,-89.5583],[13.5779,-89.561],[13.573,-89.5654],[13.5514,-89.5907],[13.5429,-89.5961],[13.5194,-89.6067],[13.5131,-89.6094]]]]],["La Libertad",[[[[13.4145,-89.1357],[13.4431,-89.1835],[13.4723,-89.2515],[13.4893,-89.3249],[13.4893,-89.359],[13.4953,-89.385],[13.4942,-89.5271],[13.5089,-89.5878],[13.5131,-89.6094],[13.5194,-89.6067],[13.5429,-89.5961],[13.5514,-89.5907],[13.573,-89.5654],[13.5779,-89.561],[13.582,-89.5583],[13.594,-89.557],[13.6023,-89.5551],[13.6073,-89.5527],[13.6104,-89.5505],[13.6124,-89.5485],[13.6138,-89.5464],[13.635,-89.5246],[13.6415,-89.5197],[13.6464,-89.517],[13.6497,-89.5167],[13.6717,-89.518],[13.6833,-89.5164],[13.6952,-89.5135],[13.7006,-89.5113],[13.7043,-89.5091],[13.7061,-89.5071],[13.7084,-89.503],[13.7091,-89.5008],[13.7097,-89.4938],[13.7114,-89.4898],[13.7145,-89.4858],[13.7286,-89.474],[13.7335,-89.4685],[13.7418,-89.4538],[13.7463,-89.4475],[13.7524,-89.4403],[13.7564,-89.4376],[13.7601,-89.4362],[13.7629,-89.4367],[13.7653,-89.4377],[13.7674,-89.439],[13.769,-89.4407],[13.7704,-89.4428],[13.7716,-89.4452],[13.7751,-89.4566],[13.8029,-89.452],[13.8495,-89.4345],[13.8708,-89.4326],[13.8888,-89.4334],[13.9156,-89.4321],[13.9212,-89.4309],[13.9231,-89.4293],[13.9244,-89.4272],[13.9251,-89.4248],[13.9249,-89.4221],[13.9241,-89.4196],[13.9245,-89.4168],[13.9265,-89.4136],[13.939,-89.4056],[13.9401,-89.4035],[13.9404,-89.4007],[13.9403,-89.3974],[13.9405,-89.3937],[13.9427,-89.3885],[13.9454,-89.3863],[13.9486,-89.3852],[13.9677,-89.3837],[13.9708,-89.3839],[13.9853,-89.3822],[14.0406,-89.3714],[14.0474,-89.367],[14.0542,-89.3638],[14.0573,-89.3555],[14.0596,-89.3437],[14.0644,-89.3346],[14.0716,-89.3248],[14.0696,-89.3144],[14.0596,-89.2964],[14.0573,-89.2801],[14.0564,-89.2768],[14.0521,-89.2673],[14.0184,-89.2684],[13.997,-89.2738],[13.9915,-89.2741],[13.988,-89.2733],[13.9834,-89.2673],[13.9799,-89.2649],[13.9747,-89.262],[13.9634,-89.257],[13.958,-89.2541],[13.9544,-89.2513],[13.9518,-89.2471],[13.9495,-89.2424],[13.9472,-89.2343],[13.947,-89.2313],[13.9477,-89.222],[13.9476,-89.2189],[13.9472,-89.2159],[13.9465,-89.2131],[13.9456,-89.2104],[13.9438,-89.2071],[13.9409,-89.2035],[13.9381,-89.1981],[13.936,-89.1966],[13.9344,-89.1962],[13.9278,-89.1988],[13.9222,-89.2002],[13.921,-89.2005],[13.9203,-89.2014],[13.9205,-89.2088],[13.9198,-89.2114],[13.9181,-89.2133],[13.9148,-89.2143],[13.859,-89.2193],[13.8534,-89.2208],[13.8511,-89.2219],[13.8497,-89.2239],[13.8479,-89.2291],[13.8465,-89.2313],[13.845,-89.2333],[13.8413,-89.2364],[13.8365,-89.2384],[13.8317,-89.2396],[13.8143,-89.2414],[13.8065,-89.2435],[13.7992,-89.2468],[13.79,-89.2486],[13.774,-89.2498],[13.7697,-89.2507],[13.7672,-89.2514],[13.7546,-89.2583],[13.7421,-89.2627],[13.7381,-89.2624],[13.736,-89.2606],[13.7353,-89.258],[13.7351,-89.2548],[13.7287,-89.2498],[13.7187,-89.2507],[13.7092,-89.2501],[13.7067,-89.249],[13.7046,-89.2476],[13.7027,-89.2459],[13.6999,-89.2421],[13.6975,-89.2402],[13.6942,-89.239],[13.6863,-89.2372],[13.682,-89.2357],[13.6791,-89.2337],[13.6775,-89.2316],[13.67,-89.2172],[13.6689,-89.2155],[13.6651,-89.2112],[13.6565,-89.2045],[13.6527,-89.2035],[13.6496,-89.2038],[13.6436,-89.2071],[13.6381,-89.2094],[13.635,-89.2093],[13.6328,-89.2071],[13.6292,-89.1995],[13.6268,-89.1983],[13.6246,-89.1988],[13.6226,-89.2004],[13.6211,-89.2024],[13.6154,-89.2038],[13.606,-89.2046],[13.5647,-89.2027],[13.5615,-89.2032],[13.5457,-89.2094],[13.5371,-89.2117],[13.5324,-89.212],[13.5287,-89.2114],[13.5035,-89.1954],[13.4916,-89.1898],[13.4897,-89.1883],[13.4885,-89.1861],[13.4881,-89.1832],[13.4883,-89.18],[13.4896,-89.1744],[13.493,-89.1639],[13.4937,-89.158],[13.4932,-89.1543],[13.4925,-89.1517],[13.4893,-89.1444],[13.473,-89.1409],[13.4688,-89.1379],[13.4689,-89.1355],[13.4687,-89.1313],[13.4674,-89.1257],[13.4635,-89.1159],[13.4601,-89.1127],[13.4573,-89.1119],[13.453,-89.1144],[13.4472,-89.1192],[13.4451,-89.1205],[13.4432,-89.1221],[13.4297,-89.1299],[13.4238,-89.1327],[13.4145,-89.1357],[13.4145,-89.1357]]]]],["La Paz",[[[[13.2661,-88.8316],[13.372,-89.0648],[13.4145,-89.1357],[13.4145,-89.1357],[13.4238,-89.1327],[13.4297,-89.1299],[13.4432,-89.1221],[13.4451,-89.1205],[13.4472,-89.1192],[13.453,-89.1144],[13.4573,-89.1119],[13.4601,-89.1127],[13.4635,-89.1159],[13.4674,-89.1257],[13.4687,-89.1313],[13.4689,-89.1355],[13.4688,-89.1379],[13.473,-89.1409],[13.4893,-89.1444],[13.4977,-89.1422],[13.4996,-89.1392],[13.5073,-89.1321],[13.518,-89.127],[13.5427,-89.1185],[13.5535,-89.1162],[13.5606,-89.1157],[13.5655,-89.1176],[13.5787,-89.1253],[13.5867,-89.1282],[13.5954,-89.13],[13.6,-89.1296],[13.6031,-89.1282],[13.6044,-89.126],[13.6049,-89.1232],[13.6049,-89.1201],[13.6045,-89.117],[13.5994,-89.101],[13.5989,-89.0979],[13.5987,-89.0949],[13.6025,-89.0898],[13.6397,-89.0597],[13.6729,-89.0236],[13.6572,-88.9796],[13.6482,-88.9622],[13.6423,-88.9434],[13.6424,-88.9399],[13.6431,-88.9355],[13.6437,-88.9335],[13.6447,-88.9313],[13.6465,-88.9298],[13.6513,-88.9276],[13.6532,-88.926],[13.6544,-88.9238],[13.6552,-88.9211],[13.6567,-88.9085],[13.6585,-88.903],[13.6626,-88.8961],[13.6429,-88.8886],[13.6265,-88.8882],[13.6096,-88.8893],[13.6028,-88.8883],[13.5988,-88.8864],[13.5984,-88.8833],[13.5985,-88.8801],[13.5989,-88.8769],[13.6062,-88.853],[13.6064,-88.8489],[13.6056,-88.8444],[13.6028,-88.8365],[13.5995,-88.8338],[13.5481,-88.8092],[13.5453,-88.8085],[13.5424,-88.808],[13.536,-88.8082],[13.5302,-88.8095],[13.5098,-88.8172],[13.5074,-88.8177],[13.5051,-88.8186],[13.5019,-88.8192],[13.5004,-88.8194],[13.5001,-88.8194],[13.4782,-88.8234],[13.4736,-88.8236],[13.4562,-88.8221],[13.4505,-88.8208],[13.4464,-88.8194],[13.4393,-88.8128],[13.4347,-88.8068],[13.4295,-88.7981],[13.4231,-88.7912],[13.4148,-88.7845],[13.4097,-88.7823],[13.4055,-88.7813],[13.4024,-88.7816],[13.3966,-88.783],[13.3942,-88.7838],[13.3921,-88.7851],[13.3875,-88.7912],[13.3857,-88.7928],[13.3836,-88.7941],[13.381,-88.795],[13.378,-88.7954],[13.3748,-88.7956],[13.334,-88.791],[13.3283,-88.7913],[13.3261,-88.7926],[13.3242,-88.7942],[13.3224,-88.7962],[13.321,-88.7983],[13.3165,-88.8075],[13.3136,-88.8149],[13.3111,-88.8193],[13.308,-88.8232],[13.3061,-88.8248],[13.304,-88.8262],[13.3016,-88.8274],[13.2991,-88.8284],[13.2963,-88.8291],[13.2662,-88.8315],[13.2661,-88.8316]]]]],["San Vicente",[[[[13.2593,-88.8166],[13.2661,-88.8316],[13.2662,-88.8315],[13.2963,-88.8291],[13.2991,-88.8284],[13.3016,-88.8274],[13.304,-88.8262],[13.3061,-88.8248],[13.308,-88.8232],[13.3111,-88.8193],[13.3136,-88.8149],[13.3165,-88.8075],[13.321,-88.7983],[13.3224,-88.7962],[13.3242,-88.7942],[13.3261,-88.7926],[13.3283,-88.7913],[13.334,-88.791],[13.3748,-88.7956],[13.378,-88.7954],[13.381,-88.795],[13.3836,-88.7941],[13.3857,-88.7928],[13.3875,-88.7912],[13.3921,-88.7851],[13.3942,-88.7838],[13.3966,-88.783],[13.4024,-88.7816],[13.4055,-88.7813],[13.4097,-88.7823],[13.4148,-88.7845],[13.4231,-88.7912],[13.4295,-88.7981],[13.4347,-88.8068],[13.4393,-88.8128],[13.4464,-88.8194],[13.4505,-88.8208],[13.4562,-88.8221],[13.4736,-88.8236],[13.4782,-88.8234],[13.5001,-88.8194],[13.5004,-88.8194],[13.5019,-88.8192],[13.5051,-88.8186],[13.5074,-88.8177],[13.5098,-88.8172],[13.5302,-88.8095],[13.536,-88.8082],[13.5424,-88.808],[13.5453,-88.8085],[13.5481,-88.8092],[13.5995,-88.8338],[13.6028,-88.8365],[13.6056,-88.8444],[13.6064,-88.8489],[13.6062,-88.853],[13.5989,-88.8769],[13.5985,-88.8801],[13.5984,-88.8833],[13.5988,-88.8864],[13.6028,-88.8883],[13.6096,-88.8893],[13.6265,-88.8882],[13.6429,-88.8886],[13.6626,-88.8961],[13.6813,-88.8766],[13.6846,-88.8743],[13.6892,-88.8719],[13.7032,-88.8685],[13.7506,-88.8503],[13.7793,-88.8489],[13.7823,-88.8471],[13.7861,-88.8442],[13.7858,-88.8378],[13.7845,-88.832],[13.7811,-88.8216],[13.7822,-88.8147],[13.7852,-88.805],[13.7986,-88.7739],[13.8004,-88.7673],[13.7986,-88.7602],[13.7981,-88.7543],[13.8003,-88.7508],[13.8037,-88.7475],[13.8102,-88.7425],[13.812,-88.7389],[13.8123,-88.7356],[13.8022,-88.7212],[13.8009,-88.7165],[13.8003,-88.7094],[13.8006,-88.6774],[13.7994,-88.6709],[13.7987,-88.6571],[13.7967,-88.6461],[13.7956,-88.6439],[13.7824,-88.6255],[13.7812,-88.6231],[13.7776,-88.6124],[13.7737,-88.6058],[13.7726,-88.6033],[13.7708,-88.5964],[13.7694,-88.5936],[13.7671,-88.5922],[13.7617,-88.5909],[13.7593,-88.5901],[13.7571,-88.5889],[13.7554,-88.5869],[13.7542,-88.5832],[13.7512,-88.558],[13.7487,-88.5486],[13.7594,-88.5323],[13.7358,-88.5297],[13.7057,-88.4988],[13.6883,-88.4873],[13.6437,-88.5501],[13.626,-88.5559],[13.6061,-88.5706],[13.5937,-88.5908],[13.5987,-88.6128],[13.5639,-88.6416],[13.5577,-88.6429],[13.555,-88.6594],[13.5471,-88.6651],[13.5167,-88.6675],[13.4872,-88.6759],[13.4025,-88.7215],[13.392,-88.7257],[13.3793,-88.7281],[13.3483,-88.7294],[13.3415,-88.7319],[13.3249,-88.7494],[13.3114,-88.7587],[13.3004,-88.7648],[13.2929,-88.7741],[13.2902,-88.7938],[13.2858,-88.8056],[13.2757,-88.8132],[13.2616,-88.8172],[13.2596,-88.8171],[13.2593,-88.8166]]]]],["Usulután",[[[[13.1712,-88.1125],[13.1675,-88.1219],[13.1604,-88.2083],[13.1742,-88.3009],[13.1666,-88.3249],[13.1708,-88.3378],[13.174,-88.3523],[13.1802,-88.3523],[13.1817,-88.3297],[13.1971,-88.3281],[13.2161,-88.3402],[13.2287,-88.3584],[13.2209,-88.3545],[13.2047,-88.3426],[13.1945,-88.3379],[13.1957,-88.3741],[13.1939,-88.3918],[13.1877,-88.4069],[13.1836,-88.3972],[13.1848,-88.3894],[13.1874,-88.38],[13.1877,-88.3659],[13.1802,-88.3659],[13.1708,-88.3892],[13.1716,-88.4148],[13.1837,-88.4348],[13.2082,-88.441],[13.2039,-88.4312],[13.2014,-88.4274],[13.215,-88.4137],[13.2212,-88.4137],[13.2288,-88.4308],[13.2546,-88.4496],[13.2622,-88.4621],[13.2477,-88.4588],[13.2359,-88.4531],[13.2254,-88.4502],[13.215,-88.4547],[13.2231,-88.4692],[13.2335,-88.5115],[13.2429,-88.5298],[13.2718,-88.5463],[13.2764,-88.554],[13.2774,-88.5657],[13.2839,-88.5987],[13.2839,-88.6134],[13.2764,-88.6539],[13.275,-88.7104],[13.2696,-88.7228],[13.2644,-88.7161],[13.2605,-88.7087],[13.2593,-88.7014],[13.2622,-88.6949],[13.2558,-88.6666],[13.2642,-88.5863],[13.2628,-88.5774],[13.256,-88.5645],[13.2496,-88.5575],[13.2348,-88.545],[13.2287,-88.5366],[13.2212,-88.5366],[13.2243,-88.5553],[13.2268,-88.569],[13.2355,-88.5987],[13.2287,-88.5987],[13.2122,-88.5167],[13.1986,-88.4739],[13.1802,-88.4547],[13.1683,-88.4617],[13.1712,-88.4796],[13.1814,-88.4995],[13.1911,-88.5127],[13.1984,-88.5275],[13.2453,-88.7857],[13.2593,-88.8166],[13.2596,-88.8171],[13.2616,-88.8172],[13.2757,-88.8132],[13.2858,-88.8056],[13.2902,-88.7938],[13.2929,-88.7741],[13.3004,-88.7648],[13.3114,-88.7587],[13.3249,-88.7494],[13.3415,-88.7319],[13.3483,-88.7294],[13.3793,-88.7281],[13.392,-88.7257],[13.4025,-88.7215],[13.4872,-88.6759],[13.5167,-88.6675],[13.5471,-88.6651],[13.555,-88.6594],[13.5577,-88.6429],[13.5639,-88.6416],[13.5987,-88.6128],[13.5937,-88.5908],[13.6061,-88.5706],[13.626,-88.5559],[13.6437,-88.5501],[13.6883,-88.4873],[13.6928,-88.4465],[13.6921,-88.4345],[13.6846,-88.4284],[13.6717,-88.4201],[13.6654,-88.4132],[13.6594,-88.4045],[13.6568,-88.3968],[13.6538,-88.3724],[13.652,-88.3663],[13.6494,-88.3629],[13.6466,-88.363],[13.6336,-88.3678],[13.6307,-88.3683],[13.6277,-88.3683],[13.6193,-88.3664],[13.6123,-88.3635],[13.6082,-88.3622],[13.6046,-88.3617],[13.6019,-88.3621],[13.5994,-88.3631],[13.5974,-88.3645],[13.5956,-88.3662],[13.5945,-88.3684],[13.5927,-88.3738],[13.5915,-88.3761],[13.5897,-88.3778],[13.5874,-88.3788],[13.5849,-88.3797],[13.5819,-88.3802],[13.576,-88.3799],[13.5731,-88.3796],[13.5704,-88.3788],[13.5455,-88.3667],[13.5418,-88.3654],[13.5394,-88.3654],[13.5316,-88.3675],[13.5274,-88.3675],[13.5222,-88.3667],[13.509,-88.3626],[13.5052,-88.3622],[13.5031,-88.3625],[13.5005,-88.3638],[13.5002,-88.364],[13.4954,-88.3693],[13.4936,-88.3709],[13.4912,-88.3722],[13.4886,-88.373],[13.4856,-88.3734],[13.4795,-88.3732],[13.4732,-88.3736],[13.4707,-88.3746],[13.4691,-88.376],[13.4693,-88.3778],[13.4705,-88.3795],[13.4721,-88.3808],[13.473,-88.382],[13.4736,-88.3834],[13.473,-88.3853],[13.4712,-88.3868],[13.4687,-88.3877],[13.4657,-88.3879],[13.4627,-88.3878],[13.4493,-88.3861],[13.4428,-88.3859],[13.4244,-88.3827],[13.4212,-88.3815],[13.4201,-88.3802],[13.4201,-88.3783],[13.4217,-88.3737],[13.4204,-88.3697],[13.4178,-88.3682],[13.4147,-88.3676],[13.4083,-88.3678],[13.4023,-88.3672],[13.3947,-88.3657],[13.3767,-88.3604],[13.366,-88.355],[13.3503,-88.3449],[13.3415,-88.3379],[13.3401,-88.3361],[13.3388,-88.3339],[13.3356,-88.3264],[13.3342,-88.3211],[13.332,-88.3015],[13.3295,-88.297],[13.3254,-88.2919],[13.3151,-88.283],[13.3113,-88.2789],[13.3094,-88.2759],[13.3095,-88.2734],[13.3093,-88.2706],[13.3084,-88.268],[13.307,-88.2659],[13.3038,-88.2621],[13.3025,-88.26],[13.3016,-88.2574],[13.3012,-88.2547],[13.3014,-88.2518],[13.3019,-88.2489],[13.304,-88.2439],[13.309,-88.2345],[13.3093,-88.2314],[13.3088,-88.2271],[13.3053,-88.2238],[13.3023,-88.2222],[13.2992,-88.2212],[13.2963,-88.2209],[13.2815,-88.2206],[13.2778,-88.2183],[13.2749,-88.2145],[13.2715,-88.2079],[13.2683,-88.2056],[13.2656,-88.205],[13.2522,-88.2125],[13.249,-88.2135],[13.2457,-88.214],[13.2408,-88.2139],[13.2388,-88.2121],[13.2382,-88.2096],[13.2424,-88.1824],[13.2422,-88.1793],[13.2417,-88.1764],[13.2407,-88.1738],[13.1712,-88.1125]]]]],["Cuscatlán",[[[[13.9479,-88.9297],[13.9252,-88.9445],[13.923,-88.9457],[13.9187,-88.9486],[13.9152,-88.952],[13.9121,-88.9558],[13.9046,-88.9691],[13.903,-88.9711],[13.9013,-88.9727],[13.8992,-88.9742],[13.8968,-88.9752],[13.894,-88.976],[13.891,-88.9765],[13.8847,-88.974],[13.8761,-88.9693],[13.8492,-88.9498],[13.8428,-88.9436],[13.8374,-88.9355],[13.8322,-88.9306],[13.8244,-88.927],[13.8199,-88.9262],[13.8157,-88.925],[13.807,-88.92],[13.8032,-88.9188],[13.7967,-88.9174],[13.7923,-88.915],[13.787,-88.9109],[13.7769,-88.9013],[13.7674,-88.8948],[13.7649,-88.8938],[13.7598,-88.8849],[13.7506,-88.8503],[13.7032,-88.8685],[13.6892,-88.8719],[13.6846,-88.8743],[13.6813,-88.8766],[13.6626,-88.8961],[13.6585,-88.903],[13.6567,-88.9085],[13.6552,-88.9211],[13.6544,-88.9238],[13.6532,-88.926],[13.6513,-88.9276],[13.6465,-88.9298],[13.6447,-88.9313],[13.6437,-88.9335],[13.6431,-88.9355],[13.6424,-88.9399],[13.6423,-88.9434],[13.6482,-88.9622],[13.6572,-88.9796],[13.6729,-89.0236],[13.7031,-89.0244],[13.7081,-89.0266],[13.7134,-89.0284],[13.7193,-89.0333],[13.7515,-89.0507],[13.7563,-89.0521],[13.7779,-89.0504],[13.7823,-89.0514],[13.785,-89.0531],[13.7859,-89.0557],[13.7884,-89.0595],[13.7926,-89.0637],[13.8106,-89.0763],[13.8121,-89.0783],[13.8131,-89.0808],[13.8137,-89.0837],[13.814,-89.0901],[13.8195,-89.0971],[13.8297,-89.1062],[13.8704,-89.1329],[13.878,-89.1356],[13.8797,-89.1339],[13.8828,-89.1266],[13.8846,-89.124],[13.8867,-89.1221],[13.8904,-89.1203],[13.8927,-89.1212],[13.9003,-89.1274],[13.9335,-89.1482],[13.9525,-89.1577],[13.96,-89.1597],[13.9686,-89.1608],[13.9701,-89.1601],[13.9715,-89.1587],[13.973,-89.1568],[13.9746,-89.155],[13.9786,-89.1524],[13.9811,-89.1515],[13.9838,-89.1508],[13.9897,-89.1499],[13.9952,-89.1485],[13.9993,-89.148],[14.0003,-89.148],[14.0022,-89.1478],[14.0118,-89.1486],[14.0282,-89.1517],[14.0326,-89.1521],[14.0358,-89.1511],[14.0454,-89.1463],[14.0573,-89.1419],[14.067,-89.1413],[14.076,-89.1237],[14.0759,-89.1206],[14.0755,-89.1171],[14.0694,-89.1046],[14.0603,-89.0788],[14.0576,-89.0738],[14.0513,-89.0665],[14.0396,-89.0496],[14.0377,-89.0481],[14.0299,-89.0436],[14.0046,-89.0216],[14.0018,-89.0198],[14.0002,-89.0194],[14.0,-89.0194],[13.9957,-89.0202],[13.993,-89.0202],[13.9905,-89.0198],[13.988,-89.0192],[13.9834,-89.0175],[13.978,-89.0148],[13.9703,-89.0095],[13.9663,-89.005],[13.964,-89.0012],[13.9541,-88.9798],[13.9556,-88.9617],[13.9497,-88.9462],[13.9479,-88.9297]]]]],["San Salvador",[[[[14.067,-89.1413],[14.0573,-89.1419],[14.0454,-89.1463],[14.0358,-89.1511],[14.0326,-89.1521],[14.0282,-89.1517],[14.0118,-89.1486],[14.0022,-89.1478],[14.0003,-89.148],[13.9993,-89.148],[13.9952,-89.1485],[13.9897,-89.1499],[13.9838,-89.1508],[13.9811,-89.1515],[13.9786,-89.1524],[13.9746,-89.155],[13.973,-89.1568],[13.9715,-89.1587],[13.9701,-89.1601],[13.9686,-89.1608],[13.96,-89.1597],[13.9525,-89.1577],[13.9335,-89.1482],[13.9003,-89.1274],[13.8927,-89.1212],[13.8904,-89.1203],[13.8867,-89.1221],[13.8846,-89.124],[13.8828,-89.1266],[13.8797,-89.1339],[13.878,-89.1356],[13.8704,-89.1329],[13.8297,-89.1062],[13.8195,-89.0971],[13.814,-89.0901],[13.8137,-89.0837],[13.8131,-89.0808],[13.8121,-89.0783],[13.8106,-89.0763],[13.7926,-89.0637],[13.7884,-89.0595],[13.7859,-89.0557],[13.785,-89.0531],[13.7823,-89.0514],[13.7779,-89.0504],[13.7563,-89.0521],[13.7515,-89.0507],[13.7193,-89.0333],[13.7134,-89.0284],[13.7081,-89.0266],[13.7031,-89.0244],[13.6729,-89.0236],[13.6397,-89.0597],[13.6025,-89.0898],[13.5987,-89.0949],[13.5989,-89.0979],[13.5994,-89.101],[13.6045,-89.117],[13.6049,-89.1201],[13.6049,-89.1232],[13.6044,-89.126],[13.6031,-89.1282],[13.6,-89.1296],[13.5954,-89.13],[13.5867,-89.1282],[13.5787,-89.1253],[13.5655,-89.1176],[13.5606,-89.1157],[13.5535,-89.1162],[13.5427,-89.1185],[13.518,-89.127],[13.5073,-89.1321],[13.4996,-89.1392],[13.4977,-89.1422],[13.4893,-89.1444],[13.4925,-89.1517],[13.4932,-89.1543],[13.4937,-89.158],[13.493,-89.1639],[13.4896,-89.1744],[13.4883,-89.18],[13.4881,-89.1832],[13.4885,-89.1861],[13.4897,-89.1883],[13.4916,-89.1898],[13.5035,-89.1954],[13.5287,-89.2114],[13.5324,-89.212],[13.5371,-89.2117],[13.5457,-89.2094],[13.5615,-89.2032],[13.5647,-89.2027],[13.606,-89.2046],[13.6154,-89.2038],[13.6211,-89.2024],[13.6226,-89.2004],[13.6246,-89.1988],[13.6268,-89.1983],[13.6292,-89.1995],[13.6328,-89.2071],[13.635,-89.2093],[13.6381,-89.2094],[13.6436,-89.2071],[13.6496,-89.2038],[13.6527,-89.2035],[13.6565,-89.2045],[13.6651,-89.2112],[13.6689,-89.2155],[13.67,-89.2172],[13.6775,-89.2316],[13.6791,-89.2337],[13.682,-89.2357],[13.6863,-89.2372],[13.6942,-89.239],[13.6975,-89.2402],[13.6999,-89.2421],[13.7027,-89.2459],[13.7046,-89.2476],[13.7067,-89.249],[13.7092,-89.2501],[13.7187,-89.2507],[13.7287,-89.2498],[13.7351,-89.2548],[13.7353,-89.258],[13.736,-89.2606],[13.7381,-89.2624],[13.7421,-89.2627],[13.7546,-89.2583],[13.7672,-89.2514],[13.7697,-89.2507],[13.774,-89.2498],[13.79,-89.2486],[13.7992,-89.2468],[13.8065,-89.2435],[13.8143,-89.2414],[13.8317,-89.2396],[13.8365,-89.2384],[13.8413,-89.2364],[13.845,-89.2333],[13.8465,-89.2313],[13.8479,-89.2291],[13.8497,-89.2239],[13.8511,-89.2219],[13.8534,-89.2208],[13.859,-89.2193],[13.9148,-89.2143],[13.9181,-89.2133],[13.9198,-89.2114],[13.9205,-89.2088],[13.9203,-89.2014],[13.921,-89.2005],[13.9222,-89.2002],[13.9278,-89.1988],[13.9344,-89.1962],[13.936,-89.1966],[13.9381,-89.1981],[13.9409,-89.2035],[13.9438,-89.2071],[13.9456,-89.2104],[13.9465,-89.2131],[13.9472,-89.2159],[13.9476,-89.2189],[13.9477,-89.222],[13.947,-89.2313],[13.9472,-89.2343],[13.9495,-89.2424],[13.9518,-89.2471],[13.9544,-89.2513],[13.958,-89.2541],[13.9634,-89.257],[13.9747,-89.262],[13.9799,-89.2649],[13.9834,-89.2673],[13.988,-89.2733],[13.9915,-89.2741],[13.997,-89.2738],[14.0184,-89.2684],[14.0521,-89.2673],[14.0511,-89.2602],[14.0531,-89.256],[14.0622,-89.2431],[14.0648,-89.2354],[14.056,-89.2147],[14.0558,-89.2008],[14.0682,-89.1944],[14.0574,-89.1803],[14.0546,-89.169],[14.067,-89.1413]]]]]],"lagos":[[[[13.9692,-88.9964],[13.96,-88.967],[13.9556,-88.9618],[13.9438,-88.9621],[13.9374,-88.9673],[13.9365,-88.9749],[13.9412,-88.9823],[13.9412,-88.9891],[13.9206,-88.9891],[13.9206,-88.9964],[13.9515,-89.0259],[13.9586,-89.0306],[13.9742,-89.0323],[13.9845,-89.0373],[13.9915,-89.0459],[13.9965,-89.0579],[14.0027,-89.0579],[14.0027,-89.0529],[14.0042,-89.0521],[14.0068,-89.0525],[14.0101,-89.0512],[14.0027,-89.0437],[14.0116,-89.0448],[14.0168,-89.0472],[14.0201,-89.0513],[14.023,-89.0579],[14.0213,-89.0678],[14.0419,-89.0872],[14.0375,-89.0989],[14.0419,-89.1089],[14.0648,-89.133],[14.0648,-89.1399],[14.0575,-89.1498],[14.0601,-89.1595],[14.0687,-89.168],[14.0784,-89.1741],[14.0769,-89.1426],[14.0784,-89.133],[14.0834,-89.1292],[14.0913,-89.128],[14.0975,-89.1259],[14.0966,-89.1192],[14.0919,-89.1126],[14.0843,-89.1167],[14.0807,-89.1174],[14.0716,-89.1126],[14.0716,-89.1058],[14.0763,-89.1042],[14.0804,-89.1009],[14.0851,-89.0989],[14.0801,-89.0864],[14.0813,-89.0836],[14.0851,-89.0786],[14.0816,-89.0753],[14.0751,-89.0678],[14.0716,-89.0649],[14.0754,-89.0596],[14.0769,-89.0566],[14.0716,-89.0437],[14.0748,-89.0326],[14.0634,-89.0217],[14.0307,-89.0028],[14.0269,-89.0128],[14.0186,-89.0176],[14.0077,-89.0187],[13.9965,-89.017],[13.9827,-89.0142],[13.9768,-89.0123],[13.9692,-88.9964]]],[[[14.016,-88.7857],[14.0065,-88.7702],[14.0027,-88.7564],[13.9868,-88.7615],[13.9821,-88.7637],[13.978,-88.7739],[13.9759,-88.7861],[13.9721,-88.7974],[13.9618,-88.8046],[13.9653,-88.8151],[13.9586,-88.8363],[13.9618,-88.8519],[13.9695,-88.8407],[13.9771,-88.7995],[13.9856,-88.7904],[13.9983,-88.7807],[14.0063,-88.7783],[14.0101,-88.7867],[14.0118,-88.7951],[14.0166,-88.8049],[14.023,-88.8135],[14.0307,-88.8177],[14.0313,-88.8152],[14.0307,-88.8046],[14.016,-88.7857]]]],"rios":[[[13.9927,-88.7626],[13.9865,-88.7776],[13.9722,-88.8084],[13.9679,-88.821],[13.9654,-88.8304],[13.9629,-88.8371],[13.9617,-88.8519]],[[13.95,-88.9619],[13.9505,-88.9653],[13.9505,-88.9687],[13.951,-88.9722],[13.9522,-88.9759],[13.9639,-89.0013],[13.9663,-89.0051],[13.9703,-89.0096],[13.9779,-89.0149],[13.9834,-89.0176],[13.988,-89.0193],[13.9904,-89.0199],[13.9929,-89.0203],[13.9956,-89.0203],[13.9999,-89.0195],[14.0001,-89.0195],[14.0018,-89.0199],[14.0045,-89.0217],[14.0299,-89.0437],[14.0377,-89.0482],[14.0396,-89.0497],[14.0513,-89.0666],[14.0576,-89.0739],[14.0602,-89.0789],[14.0693,-89.1047],[14.0716,-89.1094],[14.0737,-89.1138],[14.0755,-89.1173],[14.0759,-89.1208],[14.0759,-89.1238],[14.067,-89.1415],[14.0591,-89.1555]],[[14.5712,-89.2703],[14.5638,-89.2639],[14.5457,-89.2554],[14.5377,-89.2497],[14.5322,-89.2406],[14.5271,-89.2294],[14.5196,-89.2197],[14.5067,-89.2156],[14.4827,-89.1979],[14.4725,-89.1945],[14.3792,-89.2075],[14.3698,-89.2122],[14.3384,-89.2497],[14.3228,-89.2467],[14.2866,-89.2595],[14.2664,-89.2634],[14.2569,-89.2722],[14.236,-89.3249],[14.23,-89.3299],[14.223,-89.334],[14.2174,-89.3403],[14.2155,-89.3522],[14.2193,-89.3641],[14.2262,-89.3705],[14.233,-89.3738],[14.236,-89.3764],[14.2339,-89.3942],[14.2269,-89.4115],[14.2142,-89.424],[14.1951,-89.4273],[14.1892,-89.4225],[14.1724,-89.4127],[14.1548,-89.4061],[14.1467,-89.4105],[14.1358,-89.4081],[14.0716,-89.4273],[14.0501,-89.4242],[14.0401,-89.4132],[14.0374,-89.3982],[14.0374,-89.3832],[14.0406,-89.3714],[14.0473,-89.3671],[14.0542,-89.3639],[14.0572,-89.3556],[14.0594,-89.3438],[14.0643,-89.3347],[14.0716,-89.3249],[14.0695,-89.3146],[14.0596,-89.2965],[14.0572,-89.2802],[14.0563,-89.2769],[14.0521,-89.2674],[14.0511,-89.2604],[14.0531,-89.2561],[14.0621,-89.2432],[14.0647,-89.2355],[14.0559,-89.2148],[14.0557,-89.2008],[14.0681,-89.1945],[14.0573,-89.1804],[14.0546,-89.1691],[14.0591,-89.1555]],[[13.9927,-88.7626],[14.0049,-88.7369],[14.0163,-88.6601],[14.0147,-88.6346],[13.9911,-88.5589],[13.9879,-88.5148],[13.9839,-88.5051],[13.9754,-88.4962],[13.9722,-88.497],[13.9698,-88.4973],[13.9686,-88.4987],[13.9691,-88.503],[13.9559,-88.4969],[13.9442,-88.4976],[13.932,-88.501],[13.9173,-88.503],[13.9078,-88.5004],[13.8815,-88.4895],[13.8655,-88.4888],[13.8495,-88.4988],[13.8456,-88.503],[13.8332,-88.4969],[13.8214,-88.4983],[13.8113,-88.5054],[13.8046,-88.5161],[13.7908,-88.514],[13.7768,-88.5233],[13.7596,-88.5325],[13.7358,-88.5298],[13.7056,-88.4989],[13.6882,-88.4874],[13.6436,-88.5503],[13.626,-88.556],[13.6061,-88.5707],[13.5937,-88.5909],[13.5986,-88.6129],[13.5638,-88.6417],[13.5576,-88.6431],[13.555,-88.6594],[13.547,-88.6652],[13.5167,-88.6676],[13.4871,-88.6759],[13.4025,-88.7215],[13.3919,-88.7258],[13.3792,-88.7282],[13.3482,-88.7295],[13.3414,-88.7319],[13.3249,-88.7495],[13.3113,-88.7589],[13.3004,-88.7649],[13.2928,-88.7742],[13.2901,-88.7939],[13.2858,-88.8057],[13.2757,-88.8133],[13.2615,-88.8173]],[[13.95,-88.9619],[13.9497,-88.9464],[13.9478,-88.9298],[13.9487,-88.9003],[13.9463,-88.8741],[13.9497,-88.8605],[13.9617,-88.8519]]],"vias":[[[13.7769,-90.0928],[13.73,-90.0251],[13.6744,-89.907],[13.6223,-89.8097]],[[13.9766,-89.5319],[14.2162,-89.6448]],[[13.9974,-89.9191],[14.0843,-90.0129],[14.2284,-90.1345]],[[13.9766,-89.5319],[13.9332,-89.5701],[13.8845,-89.5996]],[[13.8845,-89.5996],[13.8637,-89.6778],[13.829,-89.775],[13.8359,-89.8167],[13.855,-89.8462],[13.9488,-89.8862],[13.9974,-89.9191]],[[14.31,-90.718],[14.2892,-90.6954],[14.2475,-90.6659],[14.112,-90.5895],[14.0756,-90.553],[14.0513,-90.5131],[14.0096,-90.3741],[13.9905,-90.3272],[13.9627,-90.2838],[13.9297,-90.2474],[13.7769,-90.0928]],[[14.4021,-89.1724],[14.3395,-89.1863],[14.2944,-89.188],[14.1311,-89.162],[14.0669,-89.1568],[13.9175,-89.1603],[13.7317,-89.1776],[13.6935,-89.1776],[13.6553,-89.1672]],[[13.6553,-89.1672],[13.6432,-89.2054],[13.6484,-89.2471],[13.6692,-89.2888],[13.7005,-89.3322],[13.7751,-89.4103],[13.8359,-89.4642],[13.8707,-89.485],[13.9766,-89.5319]],[[13.4382,-88.1843],[13.4382,-88.1964],[13.4539,-88.2155],[13.5129,-88.325],[13.5598,-88.4326],[13.6136,-88.6375],[13.6623,-88.7018],[13.6727,-88.7244],[13.6692,-88.7556],[13.638,-88.8251],[13.6605,-88.8581],[13.7317,-88.9085],[13.7491,-88.9328],[13.7543,-89.0179],[13.7508,-89.0474],[13.7421,-89.07],[13.7109,-89.1134],[13.6553,-89.1672]],[[13.8845,-89.5996],[13.8446,-89.617],[13.7717,-89.6656],[13.6223,-89.8097]],[[13.5476,-87.7658],[13.5268,-87.83],[13.5008,-87.8439],[13.4417,-87.8908],[13.4191,-87.9012],[13.3914,-87.9082],[13.3549,-87.9064],[13.308,-87.896]],[[13.308,-87.896],[13.3288,-87.9325],[13.3827,-88.0072],[13.4139,-88.1183],[13.4278,-88.1461],[13.4382,-88.1843]],[[13.4382,-88.1843],[13.3236,-88.2208],[13.2542,-88.2312]],[[13.2542,-88.2312],[13.3254,-88.4326],[13.3983,-88.6792],[13.4139,-88.7487],[13.4278,-88.8511],[13.4504,-88.9623],[13.4886,-89.2002],[13.5285,-89.5562],[13.5511,-89.6465],[13.6223,-89.8097]],[[13.308,-87.896],[13.2767,-87.9047],[13.2524,-87.9203],[13.2368,-87.9394],[13.2264,-87.9637],[13.2281,-88.0801],[13.2542,-88.2312]]],"ciudades":[["Ahuachapán",13.919,-89.845],["Cojutepeque",13.7167,-88.9333],["Santa Tecla",13.674,-89.29],["Zacatecoluca",13.508,-88.868],["La Unión",13.332,-87.839],["San Francisco Gotera",13.7,-88.1],["San Vicente",13.641,-88.785],["Usulután",13.346,-88.432],["Chalatenango",14.0095,-88.9067],["Sensuntepeque",13.88,-88.63],["Sonsonate",13.72,-89.73],["San Miguel",13.4833,-88.1833],["Santa Ana",13.9946,-89.5598],["San Salvador",13.7033,-89.2156]]};
const CENTROS = {"Ahuachapán": [13.8657, -89.9057], "Cabañas": [13.9079, -88.7326], "Chalatenango": [14.1895, -89.0591], "Cuscatlán": [13.8166, -89.0055], "La Libertad": [13.7727, -89.3593], "La Paz": [13.4872, -88.9628], "La Unión": [13.302, -87.9301], "Morazán": [13.7736, -88.1055], "San Miguel": [13.4882, -88.1953], "San Salvador": [13.713, -89.1488], "San Vicente": [13.6291, -88.6917], "Santa Ana": [14.1024, -89.5013], "Sonsonate": [13.7165, -89.6937], "Usulután": [13.4104, -88.5293]};
const $ = id => document.getElementById(id);

/* ---------- Utilidades ---------- */
async function api(accion, datos, params = '') {
  const control = new AbortController();
  const reloj = setTimeout(() => control.abort(), datos && datos.foto ? 30000 : 8000);
  try {
    const opciones = { signal: control.signal, cache: 'no-store' };
    if (datos) {
      opciones.method = 'POST';
      opciones.headers = { 'X-CSRF-Token': CSRF };
      opciones.body = new URLSearchParams(datos);
    }
    const resp = await fetch(`?api=${accion}${params}`, opciones);
    const json = await resp.json();
    if (!resp.ok) {
      const error = new Error(json.error || 'Error del servidor');
      error.status = resp.status;
      throw error;
    }
    return json;
  } finally {
    clearTimeout(reloj);
  }
}

function pintarEstado(ms) {
  let clase = '', texto = `Nodo activo · conexión local estable (${ms} ms)`;
  if (ms === null) { clase = 'caido'; texto = 'Sin conexión con el nodo · reintentando'; }
  else if (ms > 1500) { clase = 'lento'; texto = `Nodo activo · conexión lenta (${ms} ms)`; }
  $('estado').className = `estado ${clase}`;
  if ($('estadoTexto').textContent !== texto) $('estadoTexto').textContent = texto;
}

function avisar(texto) {
  const a = $('aviso');
  a.textContent = texto;
  a.hidden = false;
  clearTimeout(avisar.t);
  avisar.t = setTimeout(() => { a.hidden = true; }, 4500);
}

/* Se usa textContent: el texto de usuarios nunca se interpreta como HTML. */
function el(tag, clase, texto) {
  const n = document.createElement(tag);
  if (clase) n.className = clase;
  if (texto !== undefined) n.textContent = texto;
  return n;
}
function svg(tag, atributos) {
  const n = document.createElementNS('http://www.w3.org/2000/svg', tag);
  for (const [k, v] of Object.entries(atributos)) n.setAttribute(k, v);
  return n;
}
const hora = ts => new Date(ts * 1000).toLocaleString('es-SV', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' });

/* ---------- Fotos ---------- */
function imagen(src) {
  const img = el('img', 'foto');
  img.src = src;
  img.alt = 'Foto adjunta. Toca para ampliar';
  img.tabIndex = 0;
  const abrir = () => { $('visorImg').src = src; $('visor').showModal(); };
  img.addEventListener('click', abrir);
  img.addEventListener('keydown', ev => { if (ev.key === 'Enter') abrir(); });
  return img;
}
$('visorCerrar').addEventListener('click', () => $('visor').close());

/* Reduce la foto en el teléfono (ahorra red y batería y descarta la ubicación GPS del archivo). */
function comprimir(archivo) {
  return new Promise((listo, fallo) => {
    const url = URL.createObjectURL(archivo), img = new Image();
    img.onload = () => {
      let lado = 1200, calidad = 0.72, datos;
      const lienzo = document.createElement('canvas');
      do {
        const f = Math.min(1, lado / Math.max(img.width, img.height));
        lienzo.width = Math.max(1, Math.round(img.width * f));
        lienzo.height = Math.max(1, Math.round(img.height * f));
        const c = lienzo.getContext('2d');
        c.fillStyle = '#fff';
        c.fillRect(0, 0, lienzo.width, lienzo.height);
        c.drawImage(img, 0, 0, lienzo.width, lienzo.height);
        datos = lienzo.toDataURL('image/jpeg', calidad);
        lado *= 0.8;
        calidad = Math.max(0.5, calidad - 0.07);
      } while (datos.length > 450000 && lado > 300);
      URL.revokeObjectURL(url);
      listo(datos);
    };
    img.onerror = () => { URL.revokeObjectURL(url); fallo(new Error('formato')); };
    img.src = url;
  });
}
function selectorFoto(id) {
  const entrada = $(id), vista = $(`${id}Vista`), quitar = $(`${id}Quitar`);
  let datos = '', tarea = Promise.resolve();
  const limpiar = () => { datos = ''; entrada.value = ''; vista.hidden = quitar.hidden = true; vista.removeAttribute('src'); };
  quitar.addEventListener('click', limpiar);
  entrada.addEventListener('change', () => {
    const archivo = entrada.files[0];
    if (!archivo) return;
    tarea = comprimir(archivo).then(d => {
      datos = d;
      vista.src = d;
      vista.hidden = quitar.hidden = false;
    }).catch(() => { limpiar(); avisar('No se pudo leer esa imagen. Prueba con una foto JPG o PNG.'); });
  });
  return { limpiar, obtener: () => tarea.then(() => datos) };    // espera si aún se está comprimiendo
}

/* ---------- Ahorro de batería ---------- */


function modoNoche(activo) {
  document.documentElement.classList.toggle('noche', activo);
  $('noche').setAttribute('aria-pressed', String(activo));
  try { localStorage.setItem('rv_noche', activo ? '1' : '0'); } catch (_) {}
}
try { modoNoche(localStorage.getItem('rv_noche') === '1'); } catch (_) {}
$('noche').addEventListener('click', () => modoNoche(!document.documentElement.classList.contains('noche')));

/* ---------- Mapa ---------- */
const TIPOS = { segura: 'Zona segura', senal: 'Punto con señal', sin_senal: 'Zona sin señal', riesgo: 'Zona de riesgo', salud: 'Salud', agua: 'Agua' };
const GLIFOS = {
  segura: 'M12 3L20 7V13C20 18 16 20 12 22C8 20 4 18 4 13V7Z',
  senal: 'M3 10Q12 1 21 10M7 15Q12 10 17 15M12 20h.1',
  salud: 'M12 4V20M4 12H20',
  agua: 'M12 3C17 10 19 13 19 15A7 7 0 0 1 5 15C5 13 7 10 12 3Z',
  sin_senal: 'M3 3L21 21M8 8a6 6 0 0 0-2 2M16 8a6 6 0 0 1 2 2M12 20h.1',
  riesgo: 'M12 3L22 20H2Z M12 9v5 M12 17h.1'
};
let mapa, capaPuntos, yo, contorno, puntos = [], posicion = null, elegido = null, agregando = false, ubicacionNueva = null;
const verificado = p => !p.autor || p.confirman >= 2;

function simbolo(p) {
  const pin = el('span', `pin ${p.tipo}${p.autor ? ' sin-verificar' : ''}${p.id && p.id === elegido ? ' activo' : ''}`);
  const s = svg('svg', { viewBox: '0 0 24 24', 'aria-hidden': 'true' });
  s.append(svg('path', { d: GLIFOS[p.tipo] }));
  pin.append(s);
  return pin;
}

function distancia([la1, lo1], la2, lo2) {                // km (haversine)
  const r = Math.PI / 180;
  const a = Math.sin((la2 - la1) * r / 2) ** 2 + Math.cos(la1 * r) * Math.cos(la2 * r) * Math.sin((lo2 - lo1) * r / 2) ** 2;
  return 12742 * Math.asin(Math.sqrt(a));
}
function rumbo([la1, lo1], la2, lo2) {
  const g = Math.atan2((lo2 - lo1) * 0.971, la2 - la1) * 180 / Math.PI;
  return ['norte', 'noreste', 'este', 'sureste', 'sur', 'suroeste', 'oeste', 'noroeste'][Math.round((g + 360) / 45) % 8];
}
const lejania = p => `a ${distancia(posicion, p.lat, p.lon).toFixed(1)} km al ${rumbo(posicion, p.lat, p.lon)}`;

function deptoEn(lat, lon) {                               // punto dentro de polígono
  const dentro = anillo => {
    let c = false;
    for (let i = 0, j = anillo.length - 1; i < anillo.length; j = i++) {
      const [yi, xi] = anillo[i], [yj, xj] = anillo[j];
      if ((yi > lat) !== (yj > lat) && lon < (xj - xi) * (lat - yi) / (yj - yi) + xi) c = !c;
    }
    return c;
  };
  return BASE.deptos.find(([, poligonos]) => poligonos.some(p => dentro(p[0])))?.[0];
}

function estadoPunto(p) {
  if (!p.autor) return 'Punto precargado en el nodo';
  const quien = `Agregado por ${p.autor}`;
  return p.confirman ? `${quien} · confirmado por ${p.confirman}` : `${quien} · SIN VERIFICAR`;
}

function botonLugar(texto, accion, datos) {
  const b = el('button', '', texto);
  b.type = 'button';
  b.addEventListener('click', async () => {
    b.disabled = true;
    try { await api(accion, datos); await cargarPuntos(); }
    catch (err) { avisar(err.status ? err.message : 'Sin conexión.'); b.disabled = false; }
  });
  return b;
}

function pintarFicha() {
  const p = puntos.find(x => x.id === elegido);
  if (!p) { $('ficha').textContent = 'Toca un punto del mapa para ver sus detalles.'; return; }
  const partes = [
    el('h3', '', p.nombre),
    el('div', '', `${TIPOS[p.tipo]} · ${p.departamento} · ${lejania(p)}`),
    el('div', 'nota', p.detalle),
    el('div', 'nota', estadoPunto(p) + (p.niegan ? ` · ${p.niegan} dicen que no está disponible` : ''))
  ];
  if (p.foto) partes.push(imagen(`?foto=${p.foto}`));
  if (YO !== null) {
    const acciones = el('div', 'herramientas');
    if (p.mio) acciones.append(botonLugar('Eliminar mi punto', 'borrar_lugar', { id: p.id }));
    else {
      const si = botonLugar('Confirmo que funciona', 'votar_lugar', { id: p.id, voto: 'confirma' });
      const no = botonLugar('Ya no está disponible', 'votar_lugar', { id: p.id, voto: 'no_disponible' });
      si.disabled = p.mi_voto === 'confirma';
      no.disabled = p.mi_voto === 'no_disponible';
      acciones.append(si, no);
    }
    partes.push(acciones);
  }
  $('ficha').replaceChildren(...partes);
}

function elegirPunto(p, centrar) {
  elegido = p.id;
  dibujarPuntos();
  pintarFicha();
  if (centrar) mapa.setView([p.lat, p.lon], Math.max(mapa.getZoom(), 13));
}

const capasVisibles = () => new Set([...$('capas').querySelectorAll('[aria-pressed="true"]')].map(b => b.dataset.capa));

function pintarCercanos() {
  const visibles = capasVisibles();
  const lista = Object.keys(TIPOS).filter(t => visibles.has(t)).map(t =>
    puntos.filter(p => p.tipo === t && verificado(p))
      .sort((a, b) => distancia(posicion, a.lat, a.lon) - distancia(posicion, b.lat, b.lon))[0]
  ).filter(Boolean);
  $('cercanos').replaceChildren(...lista.map(p => {
    const b = el('button');
    b.type = 'button';
    b.append(el('small', '', TIPOS[p.tipo]), el('b', '', p.nombre), el('small', '', lejania(p)));
    b.addEventListener('click', () => elegirPunto(p, true));
    return b;
  }));
}

function dibujarPuntos() {
  const visibles = capasVisibles();
  capaPuntos.clearLayers();
  for (const p of puntos.filter(x => visibles.has(x.tipo))) {
    const nombre = `${TIPOS[p.tipo]}: ${p.nombre}${p.autor ? ' (agregado por un vecino)' : ''}`;
    const icono = L.divIcon({ html: simbolo(p), className: '', iconSize: [32, 32] });
    L.marker([p.lat, p.lon], { icon: icono, title: nombre, alt: nombre })
      .on('click', () => elegirPunto(p))
      .addTo(capaPuntos);
  }
}

let firmaPuntos = '';
async function cargarPuntos() {
  const lista = (await api('puntos')).puntos;
  const firma = JSON.stringify(lista);
  if (firma === firmaPuntos) return;                       // sin cambios: no redibujar
  firmaPuntos = firma;
  puntos = lista;
  dibujarPuntos();
  pintarCercanos();
  pintarFicha();
}

function ubicar(lat, lon, depto) {
  posicion = [lat, lon];
  yo.setLatLng(posicion);
  $('aqui').value = depto;
  contorno.clearLayers();
  const d = BASE.deptos.find(x => x[0] === depto);
  L.polygon(d[1], { color: '#47745b', weight: 3, fill: false, interactive: false }).addTo(contorno);
  pintarCercanos();
  if (elegido) pintarFicha();
}

/* Mapa base propio (sin Internet). Queda debajo de las calles de OpenStreetMap. */
function dibujarBase() {
  mapa.createPane('base').style.zIndex = 150;
  const op = extra => ({ pane: 'base', interactive: false, ...extra });
  for (const [, poligonos] of BASE.deptos) L.polygon(poligonos, op({ color: '#47745b', weight: 1, fillColor: '#fff', fillOpacity: .92 })).addTo(mapa);
  L.polygon(BASE.lagos, op({ color: '#47745b', weight: 1, fillColor: '#c8d8cc', fillOpacity: 1 })).addTo(mapa);
  L.polyline(BASE.rios, op({ color: '#47745b', weight: 2, opacity: .7 })).addTo(mapa);
  L.polyline(BASE.vias, op({ color: '#31513f', weight: 2.5, opacity: .55 })).addTo(mapa);
  for (const [nombre, lat, lon] of BASE.ciudades) {
    const icono = L.divIcon({ html: el('span', 'ciudad', nombre), className: '', iconSize: [0, 0], iconAnchor: [3, 8] });
    L.marker([lat, lon], { icon: icono, pane: 'base', interactive: false, keyboard: false }).addTo(mapa);
  }
}

function iniciarMapa() {
  mapa = L.map('mapa', { zoomSnap: 0.25, minZoom: 7, maxZoom: 19, scrollWheelZoom: YO !== null, maxBounds: [[12.2, -91.3], [15.4, -86.5]] });
  mapa.attributionControl.setPrefix('Leaflet');
  mapa.attributionControl.addAttribution('Base: Natural Earth');
  mapa.setView([13.75, -88.9], 8);
  dibujarBase();

  const modo = texto => { $('modoMapa').textContent = texto; };
  const BASICO = 'Mapa básico sin Internet: departamentos, carreteras principales y ciudades.';
  modo(BASICO);
  if (URL_CALLES) {
    // Solo se piden las imágenes de lo que se está viendo (condición de uso de OpenStreetMap).
    const calles = L.tileLayer(URL_CALLES, {
      maxZoom: 19, referrerPolicy: 'strict-origin-when-cross-origin',
      attribution: '© colaboradores de <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>'
    });
    let cargadas = 0;
    calles.on('loading', () => { cargadas = 0; });
    calles.on('tileload', () => { cargadas++; modo('Mapa detallado con calles (usando Internet).'); });
    calles.on('load', () => { if (!cargadas) modo(BASICO); });
    calles.addTo(mapa);
  }

  contorno = L.layerGroup().addTo(mapa);
  capaPuntos = L.layerGroup().addTo(mapa);
  yo = L.circleMarker([13.7, -89.2], { radius: 8, color: '#fff', weight: 3, fillColor: '#31513f', fillOpacity: 1, interactive: false })
    .bindTooltip('Tú', { permanent: true, direction: 'top', offset: [0, -8] }).addTo(mapa);

  const desdeSelector = () => {
    const nombre = $('aqui').value;
    ubicar(...CENTROS[nombre], nombre);
    mapa.setView(CENTROS[nombre], 10);
  };
  $('aqui').addEventListener('change', desdeSelector);
  ubicar(...CENTROS[$('aqui').value], $('aqui').value);

  mapa.on('click', ev => {
    const { lat, lng } = ev.latlng;
    const depto = deptoEn(lat, lng);
    if (!depto) { if (agregando) avisar('Elige un punto dentro de El Salvador.'); return; }
    if (agregando) {
      ubicacionNueva = { lat: lat.toFixed(5), lon: lng.toFixed(5), departamento: depto };
      $('dlgLugar').showModal();
    } else {
      ubicar(lat, lng, depto);
    }
  });

  $('capas').querySelectorAll('button').forEach(b => b.prepend(simbolo({ tipo: b.dataset.capa })));
  $('capas').addEventListener('click', ev => {
    const b = ev.target.closest('button');
    if (!b) return;
    b.setAttribute('aria-pressed', String(b.getAttribute('aria-pressed') !== 'true'));
    dibujarPuntos();
    pintarCercanos();
  });

  // El mapa se recalcula cuando su pestaña pasa de oculta a visible.
  let encuadrado = false;
  new ResizeObserver(([caja]) => {
    mapa.invalidateSize();
    if (encuadrado || !caja.contentRect.width) return;
    encuadrado = true;                                     // primera vez visible: país completo
    mapa.fitBounds([[13.15, -90.13], [14.45, -87.69]], { padding: [6, 6], animate: false });
  }).observe($('mapa'));

  const intentar = () => cargarPuntos().catch(() => setTimeout(intentar, 4000));
  intentar();
}

function modoAgregar(activo) {
  agregando = activo;
  $('mapa').classList.toggle('agregando', activo);
  $('agregar').setAttribute('aria-pressed', String(activo));
  $('agregar').textContent = activo ? 'Cancelar' : '+ Agregar zona o punto';
  $('ayudaMapa').textContent = activo
    ? 'Acerca el mapa y toca el sitio exacto del lugar.'
    : 'Toca el mapa para marcar dónde estás. No se envía a nadie.';
}

function iniciarAgregar() {
  const foto = selectorFoto('fotoLugar');
  $('agregar').addEventListener('click', () => modoAgregar(!agregando));
  $('lugarCancelar').addEventListener('click', () => $('dlgLugar').close());
  $('formLugar').addEventListener('submit', async ev => {
    ev.preventDefault();
    const b = ev.target.querySelector('[type="submit"]');
    b.disabled = true;
    try {
      const datos = { ...Object.fromEntries(new FormData(ev.target)), ...ubicacionNueva, foto: await foto.obtener() };
      const r = await api('lugar', datos);
      ev.target.reset();
      foto.limpiar();
      $('dlgLugar').close();
      modoAgregar(false);
      elegido = r.id;
      await cargarPuntos();
      avisar('Lugar agregado. Aparece como sin verificar.');
    } catch (err) {
      // Los errores dentro del diálogo se muestran con alert para que no queden detrás.
      alert(err.status ? err.message : 'Sin conexión. Tus datos siguen en el formulario.');
    }
    b.disabled = false;
  });
}

/* ---------- Portada ---------- */
function iniciarLanding() {
  async function latido() {
    const t0 = performance.now();
    try {
      const d = await api('estado');
      pintarEstado(Math.round(performance.now() - t0));
      $('mLinea').textContent = d.en_linea;
      $('mSalvo').textContent = d.a_salvo;
      $('mReportes').textContent = d.reportes;
    } catch (_) {
      pintarEstado(null);
    }
    cargarPuntos().catch(() => {});
    setTimeout(latido, 5000);
  }
  latido();

  $('departamento').addEventListener('change', ev => {
    if (!ev.target.value) return;
    $('aqui').value = ev.target.value;
    $('aqui').dispatchEvent(new Event('change'));
  });

  $('formEntrar').addEventListener('submit', async ev => {
    ev.preventDefault();
    const boton = ev.target.querySelector('button');
    boton.disabled = true;
    $('errorEntrar').textContent = '';
    try {
      await api('entrar', new FormData(ev.target));
      location.href = 'chat.php';
    } catch (err) {
      $('errorEntrar').textContent = err.status ? err.message : 'No hay conexión con el nodo.';
      boton.disabled = false;
    }
  });
}

/* ---------- Plataforma ---------- */
function iniciarApp() {
  const chat = $('chat');
  const CLAVE_COLA = `rv2_cola_${YO}`;
  let ultimoId = 0, filtro = 'todos', canalActual = MI_DEPARTAMENTO || 'general', firmaReportes = '', temporizador = null, ocupado = false, repetir = false, enviando = false;
  $('canalChat').value = canalActual;
  let cola = [];                                              // envíos pendientes: {accion, datos}
  try { cola = JSON.parse(localStorage.getItem(CLAVE_COLA)) || []; } catch (_) {}
  const guardarCola = () => {
    try { localStorage.setItem(CLAVE_COLA, JSON.stringify(cola)); }
    catch (_) { if (cola.length) avisar('Sin espacio en el teléfono: no cierres esta página hasta que se envíe.'); }
  };
  const fotoChat = selectorFoto('fotoChat'), fotoReporte = selectorFoto('fotoReporte');
  iniciarAgregar();
  let ciclos = 0;
  // randomUUID() no existe en http:// por IP local, así que generamos el id a mano.
  const nuevoUid = () => Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 10);

  function mensajeVisible(m) {
    const canal = m.canal || 'general';
    const coincideCanal = canalActual === 'general' ? canal === 'general' : canal === canalActual;
    const coincideFiltro = filtro === 'todos' || filtro === m.urgencia;
    return coincideCanal && coincideFiltro;
  }

  function burbuja(m, pendiente) {
    const caja = el('article', `msg ${m.urgencia}`);
    if (pendiente) caja.classList.add('pendiente');
    if (pendiente || m.usuario_id === YO) caja.classList.add('mio');
    caja.dataset.urgencia = m.urgencia;
    caja.dataset.canal = m.canal || 'general';
    if (m.client_uid) caja.dataset.uid = `${pendiente ? YO : m.usuario_id}:${m.client_uid}`;
    const meta = el('div', 'meta');
    if (pendiente) {
      meta.append(el('b', '', 'Tú'), el('span', 'chip', m.urgencia), el('span', '', 'Pendiente de envío'));
    } else {
      meta.append(el('b', '', m.alias), el('span', '', `${m.comunidad} · ${m.departamento || ''}`), el('span', 'chip', m.urgencia), el('span', '', hora(m.ts)));
    }
    const cuerpo = el('div');
    const partes = String(m.mensaje || '').split(/(@[\p{L}\p{N}_.-]{1,40})/gu);
    for (const parte of partes) cuerpo.append(parte.startsWith('@') ? el('span', 'mencion', parte) : document.createTextNode(parte));
    caja.append(meta, cuerpo);
    const foto = pendiente ? m.foto : m.foto && `?foto=${m.foto}`;
    if (foto) caja.append(imagen(foto));
    caja.hidden = !mensajeVisible(m);
    return caja;
  }
  const quitarBurbuja = clave => chat.querySelector(`[data-uid="${CSS.escape(clave)}"]`)?.remove();
  const alFinal = () => chat.scrollHeight - chat.scrollTop - chat.clientHeight < 80;
  const bajar = () => { chat.scrollTop = chat.scrollHeight; };

  function pintarMensajes(lista) {
    if (!lista.length) return;
    const seguir = ultimoId === 0 || alFinal();
    for (const m of lista) {
      if (m.id <= ultimoId) continue;
      if (m.client_uid) quitarBurbuja(`${m.usuario_id}:${m.client_uid}`);
      const b = burbuja(m, false);
      chat.insertBefore(b, chat.querySelector('.pendiente'));
      ultimoId = m.id;
    }
    if (seguir) bajar();
  }

  function boton(texto, accion, id) {
    const b = el('button', '', texto);
    b.type = 'button';
    b.addEventListener('click', async () => {
      b.disabled = true;
      try {
        if (accion === 'estado_aviso') return;
        await api(accion, { id }); sincronizar();
      }
      catch (err) { avisar(err.status ? err.message : 'Sin conexión.'); b.disabled = false; }
    });
    return b;
  }

  function pintarReportes(lista) {
    $('numActivos').textContent = lista.filter(r => r.estado === 'activo').length;
    const firma = JSON.stringify(lista);
    if (firma === firmaReportes) return;                      // sin cambios: no redibujar
    firmaReportes = firma;
    const nombres = { alerta: 'Alerta', recurso: 'Recurso', necesidad: 'Necesidad', via: 'Estado de vía' };
    $('reportes').replaceChildren(...lista.map(r => {
      const caja = el('article', `tarjetita ${r.tipo} ${r.estado}`);
      const meta = el('div', 'meta');
      meta.append(el('span', 'chip', nombres[r.tipo]), el('span', '', hora(r.ts)));
      caja.append(meta, el('h3', '', r.titulo));
      if (r.detalle) caja.append(el('p', '', r.detalle));
      if (r.foto) caja.append(imagen(`?foto=${r.foto}`));
      caja.append(el('p', '', `${r.zona}, ${r.departamento} · por ${r.alias}${r.estado === 'resuelto' ? ' · Resuelto' : ''}`));
      if (r.confirmaciones > 0) caja.append(el('p', '', `Confirmado por ${r.confirmaciones} ${r.confirmaciones === 1 ? 'persona' : 'personas'}`));
      else caja.append(el('p', '', 'Sin confirmar todavía'));
      if (r.estado === 'activo') {
        if (r.usuario_id === YO) caja.append(boton('Marcar resuelto', 'resolver', r.id));
        else if (!r.confirmado) caja.append(boton('Yo también lo confirmo', 'confirmar', r.id));
        const estados = el('div', 'estado-aviso');
        const camino = boton(`Voy en camino (${Number(r.en_camino || 0)})`, 'estado_aviso', r.id);
        camino.addEventListener('click', () => {});
        camino.dataset.estado = 'en_camino';
        const informado = boton(`Informado (${Number(r.informados || 0)})`, 'estado_aviso', r.id);
        informado.dataset.estado = 'informado';
        if (r.mi_estado_aviso === 'en_camino') camino.disabled = true;
        if (r.mi_estado_aviso === 'informado') informado.disabled = true;
        estados.append(camino, informado);
        estados.addEventListener('click', async ev => {
          const b = ev.target.closest('button[data-estado]');
          if (!b) return;
          b.disabled = true;
          try { await api('estado_aviso', { id: r.id, estado: b.dataset.estado }); sincronizar(); }
          catch (err) { b.disabled = false; avisar(err.status ? err.message : 'Sin conexión.'); }
        });
        caja.append(estados);
      }
      const privado = el('button', '', 'Chat privado del aviso');
      privado.type = 'button';
      privado.addEventListener('click', () => abrirChatAviso(r.id, r.titulo));
      caja.append(privado);
      return caja;
    }));
  }

  function pintarMiEstado(estado) {
    const textos = {
      sin_dato: '¿Cómo estás? Avisa a tu comunidad.',
      a_salvo: 'Avisaste que estás a salvo. Gracias.',
      necesita_ayuda: 'Tu pedido de ayuda está publicado. Quédate en un lugar seguro.'
    };
    $('miEstado').textContent = textos[estado] || textos.sin_dato;
  }

  /* ----- Cola de envíos resistente a cortes ----- */
  function encolar(accion, datos) {
    cola.push({ accion, datos: { ...datos, client_uid: nuevoUid() } });
    guardarCola();
    pintarPendiente(cola[cola.length - 1]);
    return vaciarCola().then(sincronizar);
  }
  function pintarPendiente({ accion, datos }) {
    if (accion === 'mensaje') chat.append(burbuja(datos, true));
    else if (datos.estado === 'necesita_ayuda') chat.append(burbuja({ ...datos, urgencia: 'ayuda', mensaje: `SOS. ${datos.nota}` }, true));
    else return;
    bajar();
  }
  async function vaciarCola() {
    if (enviando) return;
    enviando = true;
    try {
      while (cola.length) {
        const envio = cola[0];
        try {
          await api(envio.accion, envio.datos);
          cola.shift();
          guardarCola();
          if (envio.accion === 'seguridad') {
            pintarMiEstado(envio.datos.estado);
            avisar(envio.datos.estado === 'a_salvo' ? 'Tu comunidad ya sabe que estás a salvo.' : 'Pedido de ayuda publicado en la red.');
          }
        } catch (err) {
          if (err.status === 422) {                           // envío inválido: descartar
            cola.shift();
            guardarCola();
            quitarBurbuja(`${YO}:${envio.datos.client_uid}`);
            avisar(err.message);
            continue;
          }
          if (err.status === 401) location.reload();
          else if (err.status === 429) avisar(err.message);
          else if (envio.accion === 'seguridad') avisar('Sin señal: tu aviso AÚN NO se ha enviado. Se enviará al reconectar.');
          break;                                              // se reintenta luego
        }
      }
    } finally {
      enviando = false;
    }
  }

  /* ----- Chat privado por aviso ----- */
  let avisoChatId = 0, avisoChatUltimo = 0, avisoChatTimer = null;
  async function leerChatAviso() {
    if (!avisoChatId) return;
    try {
      const d = await api('leer_aviso', null, `&id=${avisoChatId}&desde=${avisoChatUltimo}`);
      for (const m of d.mensajes) {
        const b = el('article', `msg ${m.usuario_id === YO ? 'mio' : ''}`);
        const meta = el('div', 'meta');
        meta.append(el('b', '', m.alias), el('span', '', hora(m.ts)));
        b.append(meta, el('div', '', m.mensaje));
        $('avisoChatMensajes').append(b);
        avisoChatUltimo = Math.max(avisoChatUltimo, Number(m.id));
      }
    } catch (_) {}
    clearTimeout(avisoChatTimer);
    if ($('dlgAvisoChat').open) avisoChatTimer = setTimeout(leerChatAviso, 2500);
  }
  function abrirChatAviso(id, titulo) {
    avisoChatId = Number(id); avisoChatUltimo = 0;
    $('avisoChatTitulo').textContent = `Chat: ${titulo}`;
    $('avisoChatMensajes').replaceChildren();
    $('dlgAvisoChat').showModal();
    leerChatAviso();
  }
  $('cerrarAvisoChat').addEventListener('click', () => { $('dlgAvisoChat').close(); clearTimeout(avisoChatTimer); avisoChatId = 0; });
  $('formAvisoChat').addEventListener('submit', async ev => {
    ev.preventDefault();
    const campo = $('avisoChatTexto');
    if (!campo.value.trim() || !avisoChatId) return;
    try { await api('mensaje_aviso', { id: avisoChatId, mensaje: campo.value.trim() }); campo.value = ''; leerChatAviso(); }
    catch (err) { avisar(err.status ? err.message : 'Sin conexión.'); }
  });

  /* ----- Personas ----- */
  let turno = 0;
  async function cargarPersonas() {
    const mio = ++turno;
    try {
      const d = await api('personas', null, `&q=${encodeURIComponent($('buscar').value)}`);
      if (mio !== turno) return;                              // llegó una búsqueda más nueva
      $('menciones').replaceChildren(...(d.menciones || []).map(alias => { const o = document.createElement('option'); o.value = `@${alias}`; return o; }));
      $('personas').replaceChildren(...(d.personas.length ? d.personas.map(p => {
        const caja = el('article', `tarjetita ${p.estado}`);
        const meta = el('div', 'meta');
        meta.append(el('span', 'chip', p.estado === 'a_salvo' ? 'A salvo' : 'Necesita ayuda'), el('span', '', hora(p.ts)));
        caja.append(meta, el('h3', '', p.alias), el('p', '', `${p.comunidad}, ${p.departamento}`));
        if (p.nota) caja.append(el('p', '', p.nota));
        return caja;
      }) : [el('p', 'nota', 'Sin resultados. Que no aparezca no significa que le haya pasado algo: quizá aún no tiene señal.')]));
    } catch (_) { /* el indicador de red ya informa del corte */ }
  }
  $('buscar').addEventListener('input', cargarPersonas);

  /* ----- Polling encadenado: nunca se solapan dos lecturas ----- */
  async function sincronizar() {
    if (ocupado) { repetir = true; return; }
    ocupado = true;
    clearTimeout(temporizador);
    const t0 = performance.now();
    try {
      const d = await api('sync', null, `&desde=${ultimoId}`);
      pintarEstado(Math.round(performance.now() - t0));
      pintarMensajes(d.mensajes);
      pintarReportes(d.reportes);
      $('enLinea').textContent = d.en_linea;
      if (!cola.some(c => c.accion === 'seguridad')) pintarMiEstado(d.mi_estado);
      if ($('vPersonas').classList.contains('activo')) cargarPersonas();
      vaciarCola();
      if (++ciclos % 4 === 0) cargarPuntos().catch(() => {});
    } catch (err) {
      if (err.status === 401) { location.reload(); return; }
      pintarEstado(null);
    }
    ocupado = false;
    if (repetir) { repetir = false; sincronizar(); return; }
    temporizador = setTimeout(sincronizar, document.hidden ? 15000 : 2500);   // ahorra batería
  }

  /* ----- Eventos ----- */
  $('formMensaje').addEventListener('submit', async ev => {
    ev.preventDefault();
    const form = ev.target, b = form.querySelector('[type="submit"]');
    b.disabled = true;
    const foto = await fotoChat.obtener();
    b.disabled = false;
    const texto = $('texto').value.trim();
    if (!texto && !foto) return;
    const urgencia = new FormData(form).get('urgencia');
    const canal = $('canalChat').value;
    $('texto').value = '';
    fotoChat.limpiar();
    form.querySelector('input[value="normal"]').checked = true;
    encolar('mensaje', foto ? { mensaje: texto, urgencia, foto, canal } : { mensaje: texto, urgencia, canal });
  });

  $('btnSalvo').addEventListener('click', () => encolar('seguridad', { estado: 'a_salvo', nota: '' }));
  $('btnSos').addEventListener('click', () => $('dlgSos').showModal());
  $('sosCancelar').addEventListener('click', () => $('dlgSos').close());
  $('formSos').addEventListener('submit', ev => {
    ev.preventDefault();
    const lugar = $('sosLugar').value.trim();
    if (!lugar) return;
    $('dlgSos').close();
    encolar('seguridad', { estado: 'necesita_ayuda', nota: `${$('sosTipo').value}. Referencia: ${lugar}` });
    ev.target.reset();
  });

  $('formReporte').addEventListener('submit', async ev => {
    ev.preventDefault();
    const b = ev.target.querySelector('[type="submit"]');
    b.disabled = true;
    try {
      await api('reporte', { ...Object.fromEntries(new FormData(ev.target)), foto: await fotoReporte.obtener() });
      ev.target.reset();
      fotoReporte.limpiar();
      $('nuevoReporte').open = false;
      avisar('Aviso publicado');
      sincronizar();
    } catch (err) {
      avisar(err.status ? err.message : 'Sin conexión. Tu texto sigue en el formulario.');
    }
    b.disabled = false;
  });

  $('filtros').addEventListener('click', ev => {
    const b = ev.target.closest('button');
    if (!b) return;
    filtro = b.dataset.f;
    for (const x of $('filtros').children) x.setAttribute('aria-pressed', String(x === b));
    for (const n of chat.children) {
      const u = n.dataset.urgencia || 'normal';
      const c = n.dataset.canal || 'general';
      n.hidden = !((filtro === 'todos' || filtro === u) && c === canalActual);
    }
    bajar();
  });

  $('canalChat').addEventListener('change', () => {
    canalActual = $('canalChat').value;
    for (const n of chat.children) {
      const u = n.dataset.urgencia || 'normal';
      const c = n.dataset.canal || 'general';
      n.hidden = !((filtro === 'todos' || filtro === u) && c === canalActual);
    }
    chat.scrollTop = 0;
  });

  const pestañas = document.querySelectorAll('.tabs button');
  pestañas.forEach(b => b.addEventListener('click', () => {
    const vista = b.dataset.vista;
    pestañas.forEach(x => x.setAttribute('aria-pressed', String(x === b)));
    $('app').classList.toggle('ver-tablon', vista === 'tablon');
    if (vista === 'tablon') return;
    document.querySelectorAll('.vista').forEach(v => v.classList.toggle('activo', v.id === vista));
    if (vista === 'vChat') bajar();
    if (vista === 'vPersonas') cargarPersonas();
  }));

  $('salir').addEventListener('click', async () => {
    if (cola.length && !confirm('Tienes envíos pendientes. ¿Salir y perderlos?')) return;
    try {
      await api('salir', {});
      try { localStorage.removeItem(CLAVE_COLA); } catch (_) {}
      location.reload();
    } catch (_) {
      avisar('Sin conexión con el nodo.');
    }
  });

  cargarPersonas();
  cola.forEach(pintarPendiente);
  document.addEventListener('visibilitychange', () => { if (!document.hidden) sincronizar(); });
  sincronizar();
}

iniciarMapa();
YO === null ? iniciarLanding() : iniciarApp();
</script>
</body>
</html>