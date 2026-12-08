export async function consultarJson(ruta, parametros, signal) {
    const url = new URL(ruta, location.href);
    for (const [clave, valor] of Object.entries(parametros)) {
        if (valor !== '' && valor != null) url.searchParams.set(clave, valor);
    }
    const respuesta = await fetch(url, { signal, headers: { Accept: 'application/json' } });
    if (!respuesta.ok) throw new Error('La consulta no está disponible.');
    return respuesta.json();
}

export function conectarSelectorRemoto(grupo, { id, buscar, presentar, alCambiar, sinResultados }) {
    const input = grupo.querySelector('[data-selector-busqueda]');
    const valor = grupo.querySelector('[data-selector-valor]');
    const etiqueta = grupo.querySelector('[data-selector-etiqueta]');
    const panel = grupo.querySelector('[data-selector-desplegable]');
    const lista = grupo.querySelector('[data-selector-opciones]');
    const estado = grupo.querySelector('[data-selector-estado]');
    let consulta;
    let espera;
    let seleccionado;
    let resultados = [];
    let activo = -1;

    input.id = id;
    etiqueta.htmlFor = id;
    lista.id = `${id}-opciones`;
    lista.setAttribute('aria-labelledby', etiqueta.id = `${id}-etiqueta`);
    input.setAttribute('aria-controls', lista.id);

    function abrir() {
        panel.hidden = false;
        input.setAttribute('aria-expanded', 'true');
    }

    function cerrar() {
        clearTimeout(espera);
        consulta?.abort();
        panel.hidden = true;
        input.setAttribute('aria-expanded', 'false');
        input.removeAttribute('aria-activedescendant');
        resultados = [];
        activo = -1;
        lista.replaceChildren();
    }

    function elegir(item, notificar = true) {
        cerrar();
        seleccionado = item;
        valor.value = item?.codigo ?? '';
        input.value = item ? presentar(item).titulo : '';
        if (notificar) alCambiar(item);
    }

    function marcar(indice) {
        if (!resultados.length) return;
        activo = (indice + resultados.length) % resultados.length;
        [...lista.children].forEach((opcion, i) => opcion.setAttribute('aria-selected', String(i === activo)));
        const opcion = lista.children[activo];
        input.setAttribute('aria-activedescendant', opcion.id);
        opcion.scrollIntoView({ block: 'nearest' });
    }

    async function actualizar() {
        const pendiente = new AbortController();
        consulta = pendiente;
        lista.replaceChildren();
        resultados = [];
        activo = -1;
        input.removeAttribute('aria-activedescendant');
        abrir();
        estado.hidden = false;
        estado.textContent = 'Buscando…';
        try {
            const opciones = await buscar(seleccionado ? '' : input.value.trim(), pendiente.signal);
            if (pendiente.signal.aborted) return;
            resultados = opciones;
            estado.hidden = opciones.length > 0;
            estado.textContent = sinResultados;
            lista.replaceChildren(...opciones.map((item, i) => {
                const datos = presentar(item);
                const opcion = document.createElement('li');
                opcion.id = `${lista.id}-${i}`;
                opcion.setAttribute('role', 'option');
                opcion.setAttribute('aria-selected', 'false');
                opcion.className = 'cursor-pointer border-b border-line px-3 py-2 text-sm last:border-b-0 hover:bg-blue-50 aria-selected:bg-blue-100';
                const titulo = document.createElement('strong');
                titulo.className = 'block break-words';
                titulo.textContent = datos.titulo;
                opcion.append(titulo);
                if (datos.detalle) {
                    const detalle = document.createElement('span');
                    detalle.className = 'block break-words text-xs text-slate-700';
                    detalle.textContent = datos.detalle;
                    opcion.append(detalle);
                }
                opcion.addEventListener('mousedown', event => event.preventDefault());
                opcion.addEventListener('click', () => elegir(item));
                return opcion;
            }));
        } catch (error) {
            if (pendiente.signal.aborted) return;
            estado.textContent = 'No se pudo consultar. Vuelve a abrir el buscador para reintentar.';
        }
    }

    input.addEventListener('input', () => {
        cerrar();
        if (seleccionado) {
            seleccionado = null;
            valor.value = '';
            alCambiar(null);
        }
        espera = setTimeout(actualizar, 220);
    });
    input.addEventListener('click', () => {
        if (panel.hidden) {
            clearTimeout(espera);
            actualizar();
        }
    });
    input.addEventListener('blur', () => {
        cerrar();
        if (seleccionado) input.value = presentar(seleccionado).titulo;
    });
    input.addEventListener('keydown', event => {
        if (event.key === 'Escape' && !panel.hidden) {
            event.preventDefault();
            cerrar();
        } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            if (panel.hidden) {
                clearTimeout(espera);
                actualizar().then(() => marcar(event.key === 'ArrowDown' ? 0 : -1));
            } else {
                marcar(activo === -1 ? (event.key === 'ArrowDown' ? 0 : -1) : activo + (event.key === 'ArrowDown' ? 1 : -1));
            }
        } else if (event.key === 'Enter' && !panel.hidden) {
            event.preventDefault();
            if (activo !== -1) elegir(resultados[activo]);
        }
    });

    return {
        input,
        valor,
        elegir,
        cerrar,
        habilitar(habilitado) {
            input.disabled = !habilitado;
            if (!habilitado) cerrar();
        },
    };
}
