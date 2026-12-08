'use strict';

/* Plataforma: sincronización, pestañas y salida. Une chat, mapa, personas y avisos. */
let temporizador = null, ocupado = false, repetir = false, ciclos = 0;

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

function iniciarApp() {
  iniciarChat();
  iniciarSeguridad();
  iniciarPersonas();
  iniciarAvisos();
  iniciarAgregar();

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
      avisar('Sin conexión con Help Connection.');
    }
  });

  cargarPersonas();
  cola.forEach(pintarPendiente);
  document.addEventListener('visibilitychange', () => { if (!document.hidden) sincronizar(); });
  sincronizar();
}
