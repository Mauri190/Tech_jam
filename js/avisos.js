'use strict';

/* Tablón de avisos */
let firmaReportes = '', fotoReporte;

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

function iniciarAvisos() {
  fotoReporte = selectorFoto('fotoReporte');
  $('cerrarAvisoChat').addEventListener('click', () => { $('dlgAvisoChat').close(); clearTimeout(avisoChatTimer); avisoChatId = 0; });
  $('formAvisoChat').addEventListener('submit', async ev => {
    ev.preventDefault();
    const campo = $('avisoChatTexto');
    if (!campo.value.trim() || !avisoChatId) return;
    try { await api('mensaje_aviso', { id: avisoChatId, mensaje: campo.value.trim() }); campo.value = ''; leerChatAviso(); }
    catch (err) { avisar(err.status ? err.message : 'Sin conexión.'); }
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
}
