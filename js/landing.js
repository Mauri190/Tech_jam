'use strict';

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
      location.reload();
    } catch (err) {
      $('errorEntrar').textContent = err.status ? err.message : 'No hay conexión con Help Connection.';
      boton.disabled = false;
    }
  });
}
