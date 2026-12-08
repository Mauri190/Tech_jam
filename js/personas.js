'use strict';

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

function iniciarPersonas() {
  $('buscar').addEventListener('input', cargarPersonas);
}
