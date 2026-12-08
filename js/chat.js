'use strict';

/* Chat comunitario */
const chat = $('chat');
let ultimoId = 0, filtro = 'todos', canalActual = MI_DEPARTAMENTO || 'general', fotoChat;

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

function iniciarChat() {
  $('canalChat').value = canalActual;
  fotoChat = selectorFoto('fotoChat');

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
}
