<?php
// Chat comunitario y estado de seguridad
declare(strict_types=1);

function apiChat(string $accion, array $u): void
{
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
}
