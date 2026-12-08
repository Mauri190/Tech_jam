'use strict';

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
  let clase = '', texto = `Help Connection activo · conexión estable (${ms} ms)`;
  if (ms === null) { clase = 'caido'; texto = 'Sin conexión · intentando reconectar'; }
  else if (ms > 1500) { clase = 'lento'; texto = `Help Connection activo · conexión lenta (${ms} ms)`; }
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
