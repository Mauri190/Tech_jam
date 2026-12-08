'use strict';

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
  if (!p.autor) return 'Punto de referencia';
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
