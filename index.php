<?php
/**
 * RedVecinal · Red comunitaria de emergencia (MVP)
 * Un solo archivo: conexión PDO + API JSON + HTML/CSS/JS.
 * Sin CDN ni fuentes externas: funciona sin Internet.
 */
declare(strict_types=1);

// ---------------- Configuración (XAMPP / Laragon por defecto) ----------------
const DB_HOST = '127.0.0.1';
const DB_NAME = 'red_vecinal';
const DB_USER = 'root';
const DB_PASS = '';
const NOMBRE_NODO = 'NODO-01';

session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'path' => '/']);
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
    $v = campo($nombre, 20);
    if (!in_array($v, $validas, true)) {
        responder(['ok' => false, 'error' => "Valor no válido en: $nombre"], 422);
    }
    return $v;
}

function usuarioActual(): array
{
    if (empty($_SESSION['usuario'])) {
        responder(['ok' => false, 'error' => 'Sesión no iniciada', 'sesion' => false], 401);
    }
    // Si se re-importó la base, la sesión antigua deja de ser válida.
    $q = db()->prepare('SELECT id, alias, comunidad FROM usuarios WHERE id = ? AND alias = ? AND comunidad = ?');
    $u = $_SESSION['usuario'];
    $q->execute([$u['id'], $u['alias'], $u['comunidad']]);
    $fila = $q->fetch();
    if (!$fila) {
        unset($_SESSION['usuario']);
        responder(['ok' => false, 'error' => 'Sesión caducada', 'sesion' => false], 401);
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

// ---------------- API interna:  index.php?api=accion ----------------
if (isset($_GET['api'])) {
    $accion = is_string($_GET['api']) ? $_GET['api'] : '';
    try {
        if ($accion === 'estado') {                       // público (landing)
            $r = db()->query(
                "SELECT
                  (SELECT COUNT(*) FROM usuarios WHERE ultima_actividad > NOW() - INTERVAL 2 MINUTE) AS en_linea,
                  (SELECT COUNT(*) FROM mensajes_chat) AS mensajes,
                  (SELECT COUNT(*) FROM reportes_comunidad WHERE estado = 'activo') AS reportes"
            )->fetch();
            responder(['ok' => true] + array_map('intval', $r));
        }

        if ($accion === 'sync') {                         // chat + tablón en una sola petición
            $u = usuarioActual();
            session_write_close();                        // no bloquear otras peticiones
            db()->prepare('UPDATE usuarios SET ultima_actividad = NOW() WHERE id = ?')->execute([$u['id']]);

            $desde = max(0, (int) ($_GET['desde'] ?? 0));
            $columnas = 'SELECT m.id, m.mensaje, m.urgencia, m.client_uid, m.usuario_id, u.alias, u.comunidad,
                                UNIX_TIMESTAMP(m.creado_en) AS ts
                         FROM mensajes_chat m JOIN usuarios u ON u.id = m.usuario_id';
            if ($desde === 0) {                           // primera carga: últimos 100
                $mensajes = array_reverse(db()->query("$columnas ORDER BY m.id DESC LIMIT 100")->fetchAll());
            } else {
                $q = db()->prepare("$columnas WHERE m.id > ? ORDER BY m.id ASC LIMIT 100");
                $q->execute([$desde]);
                $mensajes = $q->fetchAll();
            }

            $reportes = db()->query(
                "SELECT r.id, r.tipo, r.titulo, r.detalle, r.zona, r.estado, r.usuario_id, u.alias,
                        UNIX_TIMESTAMP(r.creado_en) AS ts
                 FROM reportes_comunidad r JOIN usuarios u ON u.id = r.usuario_id
                 ORDER BY (r.estado = 'activo') DESC, r.id DESC LIMIT 50"
            )->fetchAll();

            $enLinea = (int) db()->query(
                'SELECT COUNT(*) FROM usuarios WHERE ultima_actividad > NOW() - INTERVAL 2 MINUTE'
            )->fetchColumn();

            responder(['ok' => true, 'mensajes' => $mensajes, 'reportes' => $reportes, 'en_linea' => $enLinea]);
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
            limitar('entrar', 5, 60);
            db()->prepare('INSERT INTO usuarios (alias, comunidad) VALUES (?, ?)')->execute([$alias, $comunidad]);
            session_regenerate_id(true);
            $_SESSION['usuario'] = ['id' => (int) db()->lastInsertId(), 'alias' => $alias, 'comunidad' => $comunidad];
            responder(['ok' => true]);
        }

        if ($accion === 'salir') {
            unset($_SESSION['usuario']);
            session_regenerate_id(true);
            responder(['ok' => true]);
        }

        $u = usuarioActual();

        if ($accion === 'mensaje') {
            $texto = campo('mensaje', 500);
            $urgencia = opcion('urgencia', ['normal', 'ayuda', 'info']);
            $uid = campo('client_uid', 40);
            // Un reintento de algo ya guardado no cuenta ni se duplica.
            $q = db()->prepare('SELECT id FROM mensajes_chat WHERE usuario_id = ? AND client_uid = ?');
            $q->execute([$u['id'], $uid]);
            if (!$q->fetch()) {
                limitar('mensaje', 10, 20);
                db()->prepare(
                    'INSERT INTO mensajes_chat (usuario_id, mensaje, urgencia, client_uid) VALUES (?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE id = id'
                )->execute([$u['id'], $texto, $urgencia, $uid]);
            }
            responder(['ok' => true]);
        }

        if ($accion === 'reporte') {
            $tipo = opcion('tipo', ['alerta', 'recurso', 'necesidad', 'via']);
            $titulo = campo('titulo', 100);
            $detalle = campo('detalle', 300, false);
            $zona = campo('zona', 40);
            limitar('reporte', 5, 60);
            db()->prepare(
                'INSERT INTO reportes_comunidad (usuario_id, tipo, titulo, detalle, zona) VALUES (?, ?, ?, ?, ?)'
            )->execute([$u['id'], $tipo, $titulo, $detalle, $zona]);
            responder(['ok' => true]);
        }

        if ($accion === 'resolver') {                     // solo el autor del reporte
            $q = db()->prepare("UPDATE reportes_comunidad SET estado = 'resuelto' WHERE id = ? AND usuario_id = ?");
            $q->execute([(int) ($_POST['id'] ?? 0), $u['id']]);
            responder(['ok' => $q->rowCount() > 0]);
        }

        responder(['ok' => false, 'error' => 'Acción desconocida'], 404);
    } catch (PDOException $e) {
        error_log('RedVecinal: ' . $e->getMessage());     // el detalle queda en el log, no en pantalla
        responder(['ok' => false, 'error' => 'Base de datos no disponible. Revisa MySQL y database.sql.'], 503);
    }
}

// ---------------- Vista ----------------
$usuario = $_SESSION['usuario'] ?? null;
$nonce = base64_encode(random_bytes(16));
header("Content-Security-Policy: default-src 'self'; script-src 'nonce-$nonce'; style-src 'nonce-$nonce'; img-src 'self' data:; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
header('Cache-Control: no-store');
function e(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}
$zonas = ['Centro', 'Zona Norte', 'Zona Sur', 'Zona Oriente', 'Zona Poniente', 'La Loma'];
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#0a0a1f">
<title>RedVecinal · Red comunitaria de emergencia</title>
<link rel="icon" href="data:,">
<style nonce="<?= e($nonce) ?>">
:root{
  --bg:#0a0a1f; --bg2:#0f1030; --panel:#13143a; --panel2:#1b1c4d; --borde:#2f3172;
  --texto:#ffffff; --suave:#b7bbe3;
  --morado:#7c3aed; --lila:#a78bfa; --azul:#3b82f6; --cian:#38bdf8;
  --verde:#34d399; --rojo:#fb7185; --ambar:#fbbf24;
  --grad:linear-gradient(135deg,#7c3aed 0%,#3b82f6 100%);
  --brillo:0 8px 28px rgba(99,102,241,.28);
}
*{box-sizing:border-box;margin:0;padding:0}
[hidden]{display:none!important}
body{
  background:var(--bg);
  background-image:
    radial-gradient(900px 500px at 12% -10%,rgba(124,58,237,.28),transparent 60%),
    radial-gradient(800px 500px at 100% 0%,rgba(59,130,246,.22),transparent 60%);
  background-repeat:no-repeat;
  color:var(--texto);
  font:16px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;
}
button,input,select,textarea{font:inherit;color:inherit}
input,select,textarea{width:100%;background:var(--bg2);border:1px solid var(--borde);border-radius:12px;padding:11px 13px;transition:border-color .2s,box-shadow .2s}
input::placeholder,textarea::placeholder{color:#7f84b8}
input:focus,select:focus,textarea:focus{border-color:var(--lila);box-shadow:0 0 0 3px rgba(167,139,250,.25)}
:focus-visible{outline:3px solid var(--cian);outline-offset:2px}
button{cursor:pointer;border:1px solid var(--borde);background:var(--panel2);border-radius:12px;padding:10px 14px;font-weight:600;transition:transform .15s,background .2s,border-color .2s}
button:hover{border-color:var(--lila)}
button:active{transform:scale(.97)}
button:disabled{opacity:.5;cursor:wait}
.btn-primario{background:var(--grad);border-color:transparent;color:#fff;font-weight:800;box-shadow:var(--brillo)}
.btn-primario:hover{filter:brightness(1.12);border-color:transparent}
label{display:block;font-size:.85rem;color:var(--suave);margin-bottom:4px}

header{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:12px 20px;border-bottom:1px solid var(--borde);background:rgba(10,10,31,.75);backdrop-filter:blur(8px);flex-wrap:wrap}
.marca{font-weight:900;font-size:1.2rem;letter-spacing:-.02em}
.marca b{background:var(--grad);-webkit-background-clip:text;background-clip:text;-webkit-text-fill-color:transparent;color:var(--lila)}
.estado{display:inline-flex;align-items:center;gap:8px;border:1px solid var(--verde);background:rgba(52,211,153,.08);color:var(--verde);border-radius:99px;padding:5px 12px;font-size:.82rem;font-weight:700}
.estado i{width:9px;height:9px;border-radius:50%;background:currentColor;animation:pulso 2s infinite}
.estado.lento{border-color:var(--ambar);background:rgba(251,191,36,.08);color:var(--ambar)}
.estado.caido{border-color:var(--rojo);background:rgba(251,113,133,.08);color:var(--rojo)}
@keyframes pulso{50%{opacity:.3}}
@media (prefers-reduced-motion:reduce){*{animation:none!important;transition:none!important;scroll-behavior:auto!important}}

/* Landing */
.landing{max-width:1100px;margin:0 auto;padding:40px 20px;display:grid;grid-template-columns:1.25fr .9fr;gap:40px;align-items:start}
.etiqueta-hero{display:inline-block;color:var(--lila);background:rgba(124,58,237,.15);border:1px solid rgba(167,139,250,.35);border-radius:99px;padding:4px 12px;font-weight:800;font-size:.75rem;letter-spacing:.12em;text-transform:uppercase}
h1{font-size:clamp(2.1rem,5.5vw,3.7rem);line-height:1.05;letter-spacing:-.035em;margin:14px 0 18px}
h1 span{color:var(--lila);background:linear-gradient(90deg,#a78bfa,#60a5fa);-webkit-background-clip:text;background-clip:text;-webkit-text-fill-color:transparent}
.intro{color:var(--suave);font-size:1.12rem;max-width:56ch}
.metricas{display:grid;grid-template-columns:repeat(3,1fr);gap:10px;margin:28px 0}
.metrica{background:linear-gradient(180deg,var(--panel2),var(--panel));border:1px solid var(--borde);border-radius:16px;padding:14px;box-shadow:var(--brillo)}
.metrica strong{display:block;font-size:1.9rem;color:#fff;line-height:1.2}
.metrica small{color:var(--suave)}
.pasos{list-style:none;display:grid;gap:10px}
.pasos li{border-left:3px solid var(--morado);padding-left:12px;color:var(--suave)}
.pasos li b{color:var(--texto)}
.tarjeta{background:linear-gradient(180deg,var(--panel2),var(--panel));border:1px solid var(--borde);border-radius:20px;padding:24px;box-shadow:0 20px 50px rgba(0,0,0,.45),var(--brillo)}
.tarjeta h2{margin-bottom:4px}
.tarjeta form{display:grid;gap:14px;margin-top:18px}
.nota{font-size:.82rem;color:var(--suave)}
.error{color:var(--rojo);font-size:.9rem;min-height:1.4em}

/* Plataforma */
.app{height:calc(100vh - 62px);height:calc(100dvh - 62px);display:grid;grid-template-columns:minmax(0,1fr) 380px;gap:14px;padding:14px;max-width:1300px;margin:0 auto}
.panel{background:var(--panel);border:1px solid var(--borde);border-radius:18px;display:flex;flex-direction:column;min-height:0;overflow:hidden;box-shadow:0 10px 30px rgba(0,0,0,.35)}
.panel-titulo{display:flex;justify-content:space-between;align-items:center;gap:8px;padding:12px 14px;border-bottom:1px solid var(--borde);background:linear-gradient(90deg,rgba(124,58,237,.18),rgba(59,130,246,.10));flex-wrap:wrap}
.panel-titulo h2{font-size:1rem}
.filtros{display:flex;gap:6px;flex-wrap:wrap}
.filtros button{padding:4px 10px;font-size:.8rem;border-radius:99px}
.filtros button[aria-pressed="true"]{background:#fff;color:#1a1347;border-color:#fff}
.lista{flex:1;overflow-y:auto;padding:14px;display:flex;flex-direction:column;gap:10px;scrollbar-width:thin;scrollbar-color:var(--borde) transparent}
.msg{align-self:flex-start;max-width:min(85%,560px);background:var(--panel2);border:1px solid var(--borde);border-left:4px solid var(--lila);border-radius:14px;padding:9px 12px;overflow-wrap:anywhere}
.msg.mio{align-self:flex-end;background:linear-gradient(135deg,#3b2a8f,#254a9e);border-color:#4f56c9}
.msg.ayuda{border-left-color:var(--rojo);background:#3a1633}
.msg.info{border-left-color:var(--cian)}
.msg.pendiente{opacity:.6;border-style:dashed}
.meta{display:flex;gap:8px;flex-wrap:wrap;align-items:center;font-size:.76rem;color:var(--suave);margin-bottom:3px}
.meta b{color:var(--texto);font-size:.88rem}
.chip{font-weight:800;text-transform:uppercase;font-size:.66rem;border:1px solid currentColor;border-radius:99px;padding:0 7px}
.normal .chip{color:var(--suave)} .ayuda .chip{color:var(--rojo)} .info .chip{color:var(--cian)}
.redactor{border-top:1px solid var(--borde);padding:10px;display:grid;gap:8px;background:var(--bg2)}
.urgencias{display:flex;gap:6px;border:0}
.urgencias label{margin:0;cursor:pointer}
.urgencias input{position:absolute;opacity:0;width:1px;height:1px}
.urgencias span{display:block;border:1px solid var(--borde);border-radius:99px;padding:3px 14px;font-weight:700;color:var(--suave)}
.urgencias input:checked + span{background:#fff;color:#1a1347;border-color:#fff}
.urgencias input[value="ayuda"]:checked + span{background:var(--rojo);border-color:var(--rojo);color:#2a0612}
.urgencias input[value="info"]:checked + span{background:var(--cian);border-color:var(--cian);color:#03212e}
.urgencias input:focus-visible + span{outline:3px solid var(--cian)}
.fila{display:flex;gap:8px}
.fila input{flex:1;min-width:0}
details{border-bottom:1px solid var(--borde)}
summary{cursor:pointer;padding:11px 14px;color:var(--lila);font-weight:800}
details form{display:grid;gap:8px;padding:0 14px 14px;max-height:45vh;overflow-y:auto}
.reporte{background:var(--panel2);border:1px solid var(--borde);border-top:3px solid var(--azul);border-radius:14px;padding:10px 12px;overflow-wrap:anywhere;flex-shrink:0}
.reporte.alerta{border-top-color:var(--rojo)} .reporte.recurso{border-top-color:var(--verde)}
.reporte.necesidad{border-top-color:var(--lila)} .reporte.via{border-top-color:var(--ambar)}
.reporte h3{font-size:.98rem;line-height:1.35}
.reporte p{font-size:.9rem;color:var(--suave)}
.reporte.resuelto{opacity:.55}
.reporte.resuelto h3{text-decoration:line-through}
.reporte button{margin-top:6px;padding:4px 10px;font-size:.8rem;color:var(--verde)}
.aviso{position:fixed;left:50%;bottom:90px;transform:translateX(-50%);background:#fff;color:#1a1347;padding:9px 16px;border-radius:12px;font-weight:700;width:max-content;max-width:92vw;z-index:9;box-shadow:0 10px 30px rgba(0,0,0,.5)}
.tabs{display:none}
.quien{display:flex;align-items:center;gap:10px;font-size:.85rem;color:var(--suave)}
.quien button{padding:4px 10px}

@media (max-width:820px){
  .landing{grid-template-columns:1fr;padding:24px 16px;gap:24px}
  .landing .tarjeta{order:-1}
  header{padding:8px 12px;gap:6px}
  body.en-app{height:100vh;height:100dvh;display:flex;flex-direction:column;overflow:hidden}
  .app{flex:1;height:auto;min-height:0;grid-template-columns:minmax(0,1fr);grid-template-rows:minmax(0,1fr);padding:8px}
  .tabs{display:grid;grid-template-columns:1fr 1fr;gap:6px;padding:8px 8px 0}
  .tabs button[aria-pressed="true"]{background:var(--grad);border-color:transparent;color:#fff}
  .app .panel:not(.activo){display:none}
}
</style>
</head>
<body class="<?= $usuario ? 'en-app' : '' ?>">

<header>
  <div class="marca">📡 Red<b>Vecinal</b></div>
  <div class="estado lento" id="estado" role="status"><i></i><span id="estadoTexto">Buscando nodo…</span></div>
<?php if ($usuario): ?>
  <div class="quien">
    <span><?= e($usuario['alias']) ?> · <?= e($usuario['comunidad']) ?> · <b id="enLinea">–</b> en línea</span>
    <button type="button" id="salir">Salir</button>
  </div>
<?php endif; ?>
</header>

<?php if (!$usuario): ?>
<main class="landing">
  <section>
    <div class="etiqueta-hero">Red comunitaria de emergencia · <?= e(NOMBRE_NODO) ?></div>
    <h1>Cuando cae Internet,<br><span>el barrio sigue conectado.</span></h1>
    <p class="intro">Pide ayuda, comparte recursos y avisa del estado de las vías a través de un nodo local. Basta con estar en el mismo Wi-Fi: sin datos móviles y sin instalar nada.</p>
    <div class="metricas">
      <div class="metrica"><strong id="mLinea">–</strong><small>en línea</small></div>
      <div class="metrica"><strong id="mMensajes">–</strong><small>mensajes</small></div>
      <div class="metrica"><strong id="mReportes">–</strong><small>reportes activos</small></div>
    </div>
    <ul class="pasos">
      <li><b>Chat vecinal</b> con prioridad: Normal, Ayuda o Info.</li>
      <li><b>Tablón</b> de alertas, recursos, necesidades y vías.</li>
      <li><b>Resistente a cortes:</b> si pierdes la señal, tus mensajes esperan y se envían al volver.</li>
    </ul>
  </section>
  <section class="tarjeta">
    <h2>Entrar a la red</h2>
    <p class="nota">Sin contraseñas ni registro.</p>
    <form id="formEntrar">
      <div>
        <label for="alias">Nombre o alias</label>
        <input id="alias" name="alias" maxlength="30" required autocomplete="nickname" placeholder="Ej. Marta R.">
      </div>
      <div>
        <label for="comunidad">Comunidad o zona</label>
        <input id="comunidad" name="comunidad" maxlength="40" required list="zonas" placeholder="Ej. Zona Norte">
      </div>
      <button class="btn-primario" type="submit">Conectarme ahora →</button>
      <div class="error" id="errorEntrar" role="alert"></div>
      <p class="nota">⚠️ Los nombres no se verifican y todo lo publicado es visible para la red. No compartas datos sensibles.</p>
    </form>
  </section>
</main>
<?php else: ?>
<nav class="tabs">
  <button type="button" data-tab="panelChat" aria-pressed="true">💬 Chat</button>
  <button type="button" data-tab="panelTablon" aria-pressed="false">📋 Tablón (<span id="numActivos">0</span>)</button>
</nav>
<main class="app">
  <section class="panel activo" id="panelChat">
    <div class="panel-titulo">
      <h2>Chat comunitario</h2>
      <div class="filtros" id="filtros">
        <button type="button" data-f="todos" aria-pressed="true">Todos</button>
        <button type="button" data-f="ayuda" aria-pressed="false">Ayuda</button>
        <button type="button" data-f="info" aria-pressed="false">Info</button>
        <button type="button" data-f="normal" aria-pressed="false">Normal</button>
      </div>
    </div>
    <div class="lista" id="chat" aria-live="polite"></div>
    <form class="redactor" id="formMensaje">
      <fieldset class="urgencias" aria-label="Urgencia">
        <label><input type="radio" name="urgencia" value="normal" checked><span>Normal</span></label>
        <label><input type="radio" name="urgencia" value="ayuda"><span>Ayuda</span></label>
        <label><input type="radio" name="urgencia" value="info"><span>Info</span></label>
      </fieldset>
      <div class="fila">
        <input id="texto" maxlength="500" required placeholder="Escribe a la comunidad…" aria-label="Mensaje" autocomplete="off">
        <button class="btn-primario" type="submit">Enviar</button>
      </div>
    </form>
  </section>

  <aside class="panel" id="panelTablon">
    <div class="panel-titulo"><h2>Tablón de alertas y recursos</h2></div>
    <details id="nuevoReporte">
      <summary>+ Publicar reporte</summary>
      <form id="formReporte">
        <select name="tipo" aria-label="Tipo de reporte">
          <option value="alerta">🚨 Alerta</option>
          <option value="recurso">💧 Recurso disponible</option>
          <option value="necesidad">🆘 Necesidad</option>
          <option value="via">🚧 Estado de vía</option>
        </select>
        <input name="titulo" maxlength="100" required placeholder="Título breve" aria-label="Título">
        <textarea name="detalle" maxlength="300" rows="2" placeholder="Detalle (opcional)" aria-label="Detalle"></textarea>
        <input name="zona" maxlength="40" required list="zonas" value="<?= e($usuario['comunidad']) ?>" aria-label="Zona">
        <button class="btn-primario" type="submit">Publicar</button>
      </form>
    </details>
    <div class="lista" id="reportes"></div>
  </aside>
</main>
<?php endif; ?>

<datalist id="zonas">
<?php foreach ($zonas as $z): ?>
  <option value="<?= e($z) ?>"></option>
<?php endforeach; ?>
</datalist>
<div class="aviso" id="aviso" role="alert" hidden></div>

<script nonce="<?= e($nonce) ?>">
'use strict';
const CSRF = <?= json_encode($_SESSION['csrf']) ?>;
const YO = <?= json_encode($usuario ? (int) $usuario['id'] : null) ?>;
const $ = id => document.getElementById(id);

/* ---------- Red ---------- */
async function api(accion, datos, params = '') {
  const control = new AbortController();
  const reloj = setTimeout(() => control.abort(), 8000);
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
  const caja = $('estado');
  let clase = '', texto = `Nodo activo · conexión local estable (${ms} ms)`;
  if (ms === null) { clase = 'caido'; texto = 'Sin conexión con el nodo · reintentando'; }
  else if (ms > 1500) { clase = 'lento'; texto = `Nodo activo · conexión lenta (${ms} ms)`; }
  caja.className = `estado ${clase}`;
  if ($('estadoTexto').textContent !== texto) $('estadoTexto').textContent = texto;
}

function avisar(texto) {
  const a = $('aviso');
  a.textContent = texto;
  a.hidden = false;
  clearTimeout(avisar.t);
  avisar.t = setTimeout(() => { a.hidden = true; }, 4000);
}

/* Crea elementos usando textContent: el texto de usuarios nunca se interpreta como HTML. */
function el(tag, clase, texto) {
  const n = document.createElement(tag);
  if (clase) n.className = clase;
  if (texto !== undefined) n.textContent = texto;
  return n;
}
const hora = ts => new Date(ts * 1000).toLocaleString('es', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' });

/* ---------- Landing ---------- */
function iniciarLanding() {
  async function latido() {
    const t0 = performance.now();
    try {
      const d = await api('estado');
      pintarEstado(Math.round(performance.now() - t0));
      $('mLinea').textContent = d.en_linea;
      $('mMensajes').textContent = d.mensajes;
      $('mReportes').textContent = d.reportes;
    } catch (_) {
      pintarEstado(null);
    }
    setTimeout(latido, 5000);
  }
  latido();

  $('formEntrar').addEventListener('submit', async ev => {
    ev.preventDefault();
    const boton = ev.target.querySelector('button');
    boton.disabled = true;
    $('errorEntrar').textContent = '';
    try {
      await api('entrar', new FormData(ev.target));
      location.reload();
    } catch (err) {
      $('errorEntrar').textContent = err.status ? err.message : 'No hay conexión con el nodo.';
      boton.disabled = false;
    }
  });
}

/* ---------- Plataforma ---------- */
function iniciarApp() {
  const chat = $('chat');
  const CLAVE_COLA = `rv_cola_${YO}`;
  let ultimoId = 0, filtro = 'todos', firmaReportes = '', temporizador = null, ocupado = false, repetir = false, enviando = false;
  let cola = [];
  try { cola = JSON.parse(localStorage.getItem(CLAVE_COLA)) || []; } catch (_) {}
  const guardarCola = () => { try { localStorage.setItem(CLAVE_COLA, JSON.stringify(cola)); } catch (_) {} };

  // randomUUID() no existe en http:// por IP local, así que generamos el id a mano.
  const nuevoUid = () => Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 10);

  function burbuja(m, pendiente) {
    const caja = el('article', `msg ${m.urgencia}`);
    if (pendiente) caja.classList.add('pendiente');
    if (pendiente || m.usuario_id === YO) caja.classList.add('mio');
    caja.dataset.urgencia = m.urgencia;
    if (m.client_uid) caja.dataset.uid = `${pendiente ? YO : m.usuario_id}:${m.client_uid}`;
    const meta = el('div', 'meta');
    if (pendiente) {
      meta.append(el('b', '', 'Tú'), el('span', 'chip', m.urgencia), el('span', '', '⏳ pendiente de envío'));
    } else {
      meta.append(el('b', '', m.alias), el('span', '', m.comunidad), el('span', 'chip', m.urgencia), el('span', '', hora(m.ts)));
    }
    caja.append(meta, el('div', '', m.mensaje));
    caja.hidden = filtro !== 'todos' && filtro !== m.urgencia;
    return caja;
  }

  const alFinal = () => chat.scrollHeight - chat.scrollTop - chat.clientHeight < 80;
  const bajar = () => { chat.scrollTop = chat.scrollHeight; };

  function pintarMensajes(lista) {
    if (!lista.length) return;
    const seguir = ultimoId === 0 || alFinal();
    for (const m of lista) {
      if (m.id <= ultimoId) continue;
      if (m.client_uid) chat.querySelector(`[data-uid="${CSS.escape(`${m.usuario_id}:${m.client_uid}`)}"]`)?.remove();
      chat.insertBefore(burbuja(m, false), chat.querySelector('.pendiente'));
      ultimoId = m.id;
    }
    if (seguir) bajar();
  }

  function pintarReportes(lista) {
    $('numActivos').textContent = lista.filter(r => r.estado === 'activo').length;
    const firma = JSON.stringify(lista);
    if (firma === firmaReportes) return;           // sin cambios: no redibujar
    firmaReportes = firma;
    const nombres = { alerta: '🚨 Alerta', recurso: '💧 Recurso', necesidad: '🆘 Necesidad', via: '🚧 Vía' };
    $('reportes').replaceChildren(...lista.map(r => {
      const caja = el('article', `reporte ${r.tipo} ${r.estado}`);
      const meta = el('div', 'meta');
      meta.append(el('b', '', nombres[r.tipo]), el('span', '', r.zona), el('span', '', hora(r.ts)));
      caja.append(meta, el('h3', '', r.titulo));
      if (r.detalle) caja.append(el('p', '', r.detalle));
      caja.append(el('p', '', `Por ${r.alias}${r.estado === 'resuelto' ? ' · ✔ Resuelto' : ''}`));
      if (r.usuario_id === YO && r.estado === 'activo') {
        const b = el('button', '', '✔ Marcar resuelto');
        b.type = 'button';
        b.addEventListener('click', async () => {
          b.disabled = true;
          try { await api('resolver', { id: r.id }); sincronizar(); }
          catch (err) { avisar(err.status ? err.message : 'Sin conexión.'); b.disabled = false; }
        });
        caja.append(b);
      }
      return caja;
    }));
  }

  async function vaciarCola() {
    if (enviando) return;
    enviando = true;
    try {
      while (cola.length) {
        try {
          await api('mensaje', cola[0]);
          cola.shift();
          guardarCola();
        } catch (err) {
          if (err.status === 422) {                // mensaje inválido: descartar
            const malo = cola.shift();
            guardarCola();
            chat.querySelector(`[data-uid="${CSS.escape(`${YO}:${malo.client_uid}`)}"]`)?.remove();
            avisar(err.message);
            continue;
          }
          if (err.status === 401) location.reload();
          if (err.status === 429) avisar(err.message);
          break;                                   // sin red: se reintenta luego
        }
      }
    } finally {
      enviando = false;
    }
  }

  // Polling encadenado: nunca se solapan dos peticiones de lectura.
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
      vaciarCola();
    } catch (err) {
      if (err.status === 401) { location.reload(); return; }
      pintarEstado(null);
    }
    ocupado = false;
    if (repetir) { repetir = false; sincronizar(); return; }
    temporizador = setTimeout(sincronizar, document.hidden ? 15000 : 2500);  // ahorra batería
  }

  $('formMensaje').addEventListener('submit', async ev => {
    ev.preventDefault();
    const texto = $('texto').value.trim();
    if (!texto) return;
    const m = { mensaje: texto, urgencia: new FormData(ev.target).get('urgencia'), client_uid: nuevoUid() };
    cola.push(m);
    guardarCola();
    chat.append(burbuja(m, true));
    bajar();
    $('texto').value = '';
    ev.target.querySelector('input[value="normal"]').checked = true;
    await vaciarCola();
    sincronizar();
  });

  $('formReporte').addEventListener('submit', async ev => {
    ev.preventDefault();
    const boton = ev.target.querySelector('button');
    boton.disabled = true;
    try {
      await api('reporte', new FormData(ev.target));
      ev.target.reset();
      $('nuevoReporte').open = false;
      avisar('Reporte publicado');
      sincronizar();
    } catch (err) {
      avisar(err.status ? err.message : 'Sin conexión. Tu texto sigue en el formulario.');
    }
    boton.disabled = false;
  });

  $('filtros').addEventListener('click', ev => {
    const b = ev.target.closest('button');
    if (!b) return;
    filtro = b.dataset.f;
    for (const x of $('filtros').children) x.setAttribute('aria-pressed', String(x === b));
    for (const n of chat.children) n.hidden = filtro !== 'todos' && filtro !== n.dataset.urgencia;
    bajar();
  });

  document.querySelectorAll('.tabs button').forEach(b => b.addEventListener('click', () => {
    document.querySelectorAll('.tabs button').forEach(x => x.setAttribute('aria-pressed', String(x === b)));
    document.querySelectorAll('.app .panel').forEach(p => p.classList.toggle('activo', p.id === b.dataset.tab));
    if (b.dataset.tab === 'panelChat') bajar();
  }));

  $('salir').addEventListener('click', async () => {
    if (cola.length && !confirm('Tienes mensajes sin enviar. ¿Salir y perderlos?')) return;
    try {
      await api('salir', {});
      try { localStorage.removeItem(CLAVE_COLA); } catch (_) {}
      location.reload();
    } catch (_) {
      avisar('Sin conexión con el nodo.');
    }
  });

  cola.forEach(m => chat.append(burbuja(m, true)));
  document.addEventListener('visibilitychange', () => { if (!document.hidden) sincronizar(); });
  sincronizar();
}

YO === null ? iniciarLanding() : iniciarApp();
</script>
</body>
</html>