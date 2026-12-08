<dialog id="dlgSos" aria-labelledby="sosTitulo">
  <h2 id="sosTitulo">Vamos a pedir ayuda</h2>
  <p class="nota">Esto avisa a las personas de la red. <b>No llama a los cuerpos de socorro.</b> Si tienes señal, llama al <a href="tel:911">911</a>.</p>
  <form id="formSos">
    <div><label for="sosTipo">¿Qué pasa?</label>
      <select id="sosTipo"><option>Persona herida o enferma</option><option>Persona atrapada</option><option>Necesito evacuar</option><option>Falta agua o comida</option><option>Otra emergencia</option></select></div>
    <div><label for="sosLugar">¿Dónde estás? (punto de referencia)</label>
      <input id="sosLugar" maxlength="100" required placeholder="Ej. Frente a la cancha"></div>
    <button class="btn-sos" type="submit">Enviar pedido de ayuda</button>
    <button type="button" id="sosCancelar">Cancelar</button>
  </form>
</dialog>
