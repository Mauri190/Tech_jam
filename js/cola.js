'use strict';

/* Envíos pendientes y estado de seguridad ("a salvo" / SOS). */
const CLAVE_COLA = `rv2_cola_${YO}`;
let enviando = false;
let cola = [];                                              // envíos pendientes: {accion, datos}
try { cola = JSON.parse(localStorage.getItem(CLAVE_COLA)) || []; } catch (_) {}
const guardarCola = () => {
  try { localStorage.setItem(CLAVE_COLA, JSON.stringify(cola)); }
  catch (_) { if (cola.length) avisar('Sin espacio en el teléfono: no cierres esta página hasta que se envíe.'); }
};
// randomUUID() no existe en http:// por IP local, así que generamos el id a mano.
const nuevoUid = () => Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 10);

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

function iniciarSeguridad() {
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
}
