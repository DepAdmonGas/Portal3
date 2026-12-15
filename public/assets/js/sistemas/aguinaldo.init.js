(() => {
    const modal = document.getElementById('modalSemanaAguinaldo');
    if (!modal) return;

    const selector = modal.querySelector('#aguinaldo-year');
    const consulta = modal.querySelector('#formConsultarAguinaldo');
    const contenido = modal.querySelector('#aguinaldo-contenido');
    const guardar = modal.querySelector('#aguinaldo-guardar');
    const mensaje = modal.querySelector('#aguinaldo-mensaje');
    let yearCargado = selector.value;
    let pendiente = false;

    function mostrarMensaje(texto, exito = false) {
        mensaje.textContent = texto;
        mensaje.classList.toggle('d-none', !texto);
        mensaje.classList.toggle('alert-success', Boolean(texto) && exito);
        mensaje.classList.toggle('alert-warning', Boolean(texto) && !exito);
    }

    async function enviar(formulario) {
        if (pendiente) return;

        const esConsulta = formulario === consulta;
        const datos = new FormData(formulario);
        pendiente = selector.disabled = guardar.disabled = true;
        mostrarMensaje('');

        try {
            const respuesta = await fetch(formulario.action, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-Token': modal.dataset.csrfToken,
                    'X-Portal3-Skip-Action-Loader': '1'
                },
                body: datos
            });
            const resultado = await respuesta.json();
            if (resultado.new_token) modal.dataset.csrfToken = resultado.new_token;
            if (!respuesta.ok || !resultado.success) {
                throw new Error(resultado.message || 'No se pudo completar la operación.');
            }
            if (typeof resultado.contenido === 'string') {
                contenido.innerHTML = resultado.contenido;
                yearCargado = String(datos.get('year'));
                guardar.classList.toggle('d-none', !contenido.querySelector('#formSemanaAguinaldo'));
            } else if (!esConsulta) {
                guardar.classList.add('d-none');
            }
            if (!esConsulta) mostrarMensaje(resultado.message, true);
        } catch (error) {
            if (esConsulta) selector.value = yearCargado;
            mostrarMensaje(error instanceof SyntaxError
                ? 'No se pudo leer la respuesta del portal. Intenta de nuevo.'
                : error.message);
        } finally {
            pendiente = selector.disabled = guardar.disabled = false;
        }
    }

    selector.addEventListener('change', () => enviar(consulta));
    modal.addEventListener('submit', event => {
        if (event.target !== consulta && event.target.id !== 'formSemanaAguinaldo') return;
        event.preventDefault();
        enviar(event.target);
    });
})();
