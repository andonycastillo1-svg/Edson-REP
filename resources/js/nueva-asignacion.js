import { conectarSelectorRemoto, consultarJson } from './selector-remoto';

const disponibles = articulo => (articulo?.nuevo ?? 0) + (articulo?.usado ?? 0);
const codigoComparable = codigo => codigo.toLowerCase();

function resumenStock(articulo) {
    const total = disponibles(articulo);
    if (total === 0) return 'Sin existencias en esta bodega';
    const condicion = articulo.nuevo && articulo.usado
        ? `Nuevo (${articulo.nuevo}) · Usado (${articulo.usado})`
        : (articulo.nuevo ? 'Nuevo' : 'Usado');
    return `Disponibles: ${total} ${total === 1 ? 'unidad' : 'unidades'} | Condición: ${condicion}`;
}

export function conectarNuevaAsignacion(forma) {
    const config = JSON.parse(forma.dataset.nuevaAsignacion);
    const filas = forma.querySelector('#items-wrapper');
    const plantilla = forma.querySelector('#item-template');
    const origen = forma.elements.consolidado_id;
    const medio = forma.elements.medio_solicitud;
    const agregarOtro = forma.querySelector('#add-item');
    const estado = forma.querySelector('#estado-productos');
    const pendientes = forma.querySelector('#productos-pendientes');
    const fichaPersona = forma.querySelector('#ficha-colaborador');
    const guardar = forma.querySelector('button[type=submit]');
    const editores = new Map();
    let contexto = null;
    let consulta;
    let identificador = 0;
    let medioIndependiente = medio.value;
    let borrador = [];

    const selectorPersona = conectarSelectorRemoto(forma.querySelector('[data-selector-remoto]'), {
        id: 'buscar-colaborador-asignacion',
        buscar: (q, signal) => consultarJson(config.personas, { q, consolidado_id: origen?.value }, signal),
        presentar: persona => ({
            titulo: `${persona.nombre} — ${persona.codigo}`,
            detalle: [persona.puesto, persona.region].filter(Boolean).join(' · '),
        }),
        alCambiar: persona => {
            pintarPersona(persona);
            if (persona) {
                const anteriores = borrador.length ? borrador : [...editores.values()].map(editor => editor.datos());
                borrador = [];
                cargarContexto(origen?.value ? [] : anteriores);
            } else {
                if (!origen?.value && editores.size) borrador = [...editores.values()].map(editor => editor.datos());
                vaciar();
                estado.hidden = false;
                estado.textContent = 'Selecciona un colaborador para consultar las existencias disponibles.';
            }
        },
        sinResultados: 'No se encontraron colaboradores autorizados con esa búsqueda.',
    });
    selectorPersona.habilitar(true);

    function pintarPersona(persona) {
        fichaPersona.hidden = !persona;
        for (const campo of fichaPersona.querySelectorAll('[data-persona]')) {
            campo.textContent = persona?.[campo.dataset.persona] || '—';
        }
        selectorPersona.input.setCustomValidity(persona ? '' : 'Selecciona un colaborador de los resultados.');
    }

    function actualizarMedio() {
        medio.disabled = Boolean(origen?.value);
        medio.value = origen?.value ? config.medioInterno : medioIndependiente;
    }

    function pintar() {
        const selecciones = [...editores.values()].map(editor => codigoComparable(editor.selector.valor.value));
        [...editores.values()].forEach((editor, indice) => {
            const codigo = selecciones[indice];
            const duplicado = codigo && selecciones.filter(valor => valor === codigo).length > 1;
            editor.validar(indice, duplicado);
        });
        const listo = Boolean(selectorPersona.valor.value && contexto?.bodegas.length);
        guardar.disabled = !listo || !editores.size;
        agregarOtro.disabled = !listo || editores.size >= 100;
        agregarOtro.hidden = Boolean(origen?.value);
        for (const boton of pendientes.querySelectorAll('button')) {
            boton.disabled = !listo || boton.dataset.sinStock === '1'
                || selecciones.includes(codigoComparable(boton.dataset.codigo)) || editores.size >= 100;
        }
    }

    function agregar(datos = {}, enfocar = false, mensajes = []) {
        const fila = plantilla.content.firstElementChild.cloneNode(true);
        const campo = clave => fila.querySelector(`[data-campo="${clave}"]`);
        const bodega = campo('bodega_id');
        const cantidad = campo('cantidad_asignada');
        const reemplazo = campo('sustituir_asignacion_id');
        const motivo = campo('motivo_asignacion');
        const nuevo = campo('motivo_inventario_nuevo');
        const condicion = fila.querySelector('[data-condicion-anterior]');
        const aviso = fila.querySelector('[data-surtido]');
        const errores = fila.querySelector('[data-errores-articulo]');
        for (const mensaje of mensajes) {
            const aviso = document.createElement('li');
            aviso.textContent = mensaje;
            errores.append(aviso);
        }
        errores.hidden = mensajes.length === 0;
        const opcionesCondicion = condicion.querySelectorAll('[data-campo]');
        const grupoProducto = fila.querySelector('[data-selector-remoto]');
        const id = ++identificador;
        const anterior = contexto;
        let articulo;
        let restaurando;
        let reemplazoInicial = datos.sustituir_asignacion_id ?? '';

        const autorizadas = contexto.bodegas.map(String);
        for (const opcion of [...bodega.options]) {
            if (opcion.value && !autorizadas.includes(opcion.value)) opcion.remove();
        }
        bodega.value = datos.bodega_id != null ? String(datos.bodega_id) : (autorizadas[0] ?? '');
        if (!autorizadas.includes(bodega.value)) bodega.value = '';

        for (const opcion of opcionesCondicion) opcion.value = datos.condicion_anterior?.[opcion.dataset.campo] ?? '';
        window.configurarCondicion(condicion.querySelector('[data-condicion]'));
        cantidad.value = datos.cantidad_asignada ?? 1;
        motivo.value = datos.motivo_asignacion ?? '';
        if (nuevo && datos.motivo_inventario_nuevo) {
            nuevo.value = datos.motivo_inventario_nuevo;
            nuevo.closest('details').open = true;
        }

        function parametros() {
            return {
                bodega_id: bodega.value,
                colaborador_codigo: selectorPersona.valor.value,
                consolidado_id: origen?.value,
            };
        }
        const selector = conectarSelectorRemoto(grupoProducto, {
            id: `buscar-producto-asignacion-${id}`,
            buscar: async (q, signal) => {
                const elegidos = new Set([...editores.values()].filter(editor => editor.selector !== selector)
                    .map(editor => codigoComparable(editor.selector.valor.value)));
                const resultados = await consultarJson(config.productos, { ...parametros(), q }, signal);
                return resultados.filter(item => !elegidos.has(codigoComparable(item.codigo)));
            },
            presentar: item => ({
                titulo: item.nombre ? `${item.codigo} — ${item.nombre}` : item.codigo,
                detalle: [resumenStock(item), item.descripcion].filter(Boolean).join(' · '),
            }),
            alCambiar: item => {
                restaurando?.abort();
                articulo = item;
                errores.hidden = true;
                limpiarSustitucion();
                actualizar(true);
            },
            sinResultados: 'Sin productos disponibles para esta búsqueda en la bodega.',
        });
        aviso.id = `disponibilidad-asignacion-${id}`;
        errores.id = `errores-asignacion-${id}`;
        selector.input.setAttribute('aria-describedby', mensajes.length ? `${aviso.id} ${errores.id}` : aviso.id);
        selector.habilitar(Boolean(bodega.value && selectorPersona.valor.value));

        function limpiarCondicion() {
            for (const opcion of opcionesCondicion) opcion.value = '';
            campo('estado_devolucion').dispatchEvent(new Event('change'));
        }

        function limpiarSustitucion() {
            reemplazo.value = motivo.value = reemplazoInicial = '';
            limpiarCondicion();
        }

        function actualizar(sugerir = false) {
            const codigo = selector.valor.value;
            const pendiente = contexto?.productos.find(item => item.codigo === codigo);
            const excepcion = Boolean(nuevo?.value.trim());
            const stock = excepcion ? (articulo?.nuevo ?? 0) : disponibles(articulo);
            const maximo = origen?.value ? Math.min(pendiente?.pendiente ?? 0, stock, config.maxUnidades) : Math.min(stock, 1);
            cantidad.max = maximo;
            if (sugerir) cantidad.value = Math.max(1, maximo);
            fila.querySelector('[data-cantidad]').hidden = !origen?.value;

            const custodias = contexto?.custodias.filter(item => item.producto_codigo === codigo) ?? [];
            const asignacion = reemplazo.value || reemplazoInicial;
            reemplazo.replaceChildren(new Option('Entrega sin sustitución', ''), ...custodias.map(item =>
                new Option(`Asignación #${item.id} · ${item.fecha?.slice(0, 10) ?? 'Sin fecha'} · ${item.vida_restante === 0
                    ? 'Vida vencida' : (item.vida_restante === null ? 'Vida desconocida · verifica la recepción y duración' : 'Vida vigente')}`, item.id)));
            reemplazo.value = String(asignacion);
            reemplazoInicial = '';
            reemplazo.closest('label').hidden = reemplazo.disabled = custodias.length === 0;
            motivo.closest('label').hidden = motivo.disabled = !reemplazo.value;
            const previa = custodias.find(item => String(item.id) === reemplazo.value);
            motivo.required = Boolean(previa && previa.vida_restante !== 0);
            condicion.hidden = condicion.disabled = !previa?.puede_resolver;
            if (reemplazo.value) cantidad.max = Math.min(1, Number(cantidad.max));

            aviso.hidden = !codigo && Boolean(bodega.value);
            aviso.textContent = !bodega.value ? 'Selecciona una bodega para buscar productos.'
                : (codigo ? resumenStock(articulo) : '');
            if (codigo && stock > 0 && articulo?.usado && !excepcion) aviso.textContent += ' · Se utiliza primero el inventario usado.';
            if (codigo && excepcion) aviso.textContent += ` · Inventario nuevo para esta entrega: ${stock}.`;
            if (pendiente?.pendiente_proveedor > 0) aviso.textContent += ` · Pendientes del proveedor: ${pendiente.pendiente_proveedor}.`;
            pintar();
        }

        const editor = {
            selector,
            datos: () => Object.fromEntries([...fila.querySelectorAll('[data-campo]')]
                .filter(control => !control.closest('[data-condicion-anterior]')
                    && !['sustituir_asignacion_id', 'motivo_asignacion'].includes(control.dataset.campo))
                .map(control => [control.dataset.campo, control.value])),
            validar(indice, duplicado) {
                fila.querySelector('[data-numero-producto]').textContent = `Producto ${indice + 1}`;
                fila.querySelector('[data-quitar]').setAttribute('aria-label', `Quitar producto ${indice + 1}`);
                for (const control of fila.querySelectorAll('[data-campo]')) {
                    const prefijo = control.closest('[data-condicion-anterior]') ? '[condicion_anterior]' : '';
                    control.name = `items[${indice}]${prefijo}[${control.dataset.campo}]`;
                }
                const mensaje = duplicado ? 'Selecciona cada código una sola vez.'
                    : selector.valor.value ? (Number(cantidad.max) < 1 ? 'El producto no tiene unidades disponibles para esta asignación.' : '')
                    : 'Selecciona un producto de los resultados.';
                selector.input.setCustomValidity(mensaje);
                if (duplicado || (!errores.hidden && mensajes.length)) selector.input.setAttribute('aria-invalid', 'true');
                else selector.input.removeAttribute('aria-invalid');
            },
            cancelar() {
                restaurando?.abort();
                selector.cerrar();
            },
        };

        fila.addEventListener('change', () => { errores.hidden = true; pintar(); });
        bodega.addEventListener('change', () => {
            selector.elegir(null);
            selector.habilitar(Boolean(bodega.value && selectorPersona.valor.value));
            if (bodega.value) selector.input.focus();
        });
        reemplazo.addEventListener('change', () => {
            limpiarCondicion();
            if (reemplazo.value) cantidad.value = 1;
            else motivo.value = '';
            actualizar();
        });
        nuevo?.addEventListener('input', () => actualizar());
        fila.querySelector('[data-quitar]').addEventListener('click', () => {
            editor.cancelar();
            editores.delete(fila);
            fila.remove();
            pintar();
            const siguiente = [...editores.values()].at(-1);
            (siguiente && !siguiente.selector.input.disabled ? siguiente.selector.input : (origen?.value ? pendientes.querySelector('button:not(:disabled)') ?? selectorPersona.input : agregarOtro)).focus();
        });

        editores.set(fila, editor);
        filas.append(fila);

        if (datos.producto_codigo) {
            const codigo = datos.producto_codigo;
            selector.elegir({ codigo }, false);
            if (bodega.value) {
                restaurando = new AbortController();
                const peticion = restaurando;
                consultarJson(config.productos, { ...parametros(), codigo }, peticion.signal).then(([resultado]) => {
                    if (peticion.signal.aborted || contexto !== anterior) return;
                    articulo = resultado;
                    if (resultado) selector.elegir(resultado, false);
                    actualizar();
                }).catch(() => {
                    if (peticion.signal.aborted) return;
                    aviso.textContent = 'No fue posible verificar las existencias. Vuelve a seleccionar el producto.';
                });
            }
        }
        actualizar();
        if (enfocar) (bodega.value ? selector.input : bodega).focus();
    }

    function mostrarPendientes() {
        pendientes.replaceChildren();
        pendientes.hidden = !origen?.value || !contexto.productos.length;
        for (const producto of contexto.productos) {
            const item = document.createElement('li');
            item.className = 'flex flex-wrap items-center justify-between gap-x-3 gap-y-1 border-b border-line py-2 last:border-b-0';
            const datos = document.createElement('div');
            datos.className = 'min-w-0 flex-1 break-words';
            const nombre = document.createElement('strong');
            nombre.className = 'text-sm';
            nombre.textContent = `${producto.codigo} — ${producto.nombre}`;
            const saldo = document.createElement('p');
            saldo.className = 'text-sm text-muted';
            const bodegas = Object.entries(producto.existencias).filter(([, n]) => n > 0).sort((a, b) => b[1] - a[1]);
            const stock = bodegas.reduce((total, [, n]) => total + n, 0);
            saldo.textContent = `Aprobadas: ${producto.aprobada} · Entregadas: ${producto.entregada} · Pendientes: ${producto.pendiente} · ${stock ? 'Disponibles: ' + stock : 'Sin existencias'}`;
            if (producto.pendiente_proveedor > 0) saldo.textContent += ` · Pendientes de recepción del proveedor: ${producto.pendiente_proveedor}`;
            const boton = document.createElement('button');
            boton.className = 'ui-btn-secondary';
            boton.type = 'button';
            boton.textContent = 'Agregar';
            boton.setAttribute('aria-label', 'Agregar ' + producto.nombre);
            boton.dataset.codigo = producto.codigo;
            boton.dataset.sinStock = stock ? '0' : '1';
            boton.addEventListener('click', () => agregar({
                producto_codigo: producto.codigo, bodega_id: bodegas[0][0],
                cantidad_asignada: Math.min(config.maxUnidades, producto.pendiente, bodegas[0][1]),
            }, true));
            datos.append(nombre, saldo);
            item.append(datos, boton);
            pendientes.append(item);
        }
    }

    function vaciar() {
        consulta?.abort();
        contexto = null;
        for (const editor of editores.values()) editor.cancelar();
        editores.clear();
        filas.replaceChildren();
        pendientes.replaceChildren();
        pendientes.hidden = true;
        pintar();
    }

    async function cargarContexto(restaurar = [], validarAnteriores = false) {
        vaciar();
        if (!selectorPersona.valor.value) {
            estado.textContent = 'Selecciona un colaborador para consultar las existencias disponibles.';
            return;
        }
        const peticion = new AbortController();
        consulta = peticion;
        estado.hidden = false;
        estado.textContent = 'Consultando las bodegas y los productos…';
        try {
            const datos = await consultarJson(config.contexto, {
                colaborador_codigo: selectorPersona.valor.value, consolidado_id: origen?.value,
            }, peticion.signal);
            if (peticion.signal.aborted) return;
            contexto = datos;
            estado.textContent = origen?.value
                ? (contexto.productos.length ? 'Agrega los productos aprobados que estén disponibles.' : 'Este colaborador no tiene productos pendientes disponibles para asignar en el consolidado.')
                : '';
            estado.hidden = !estado.textContent;
            mostrarPendientes();
            Object.entries(restaurar).forEach(([indice, item]) => {
                const mensajes = validarAnteriores ? Object.entries(config.errores)
                    .filter(([campo]) => campo.startsWith(`items.${indice}.`)).flatMap(([, errores]) => errores) : [];
                agregar(item, false, mensajes);
            });
            if (!origen?.value && !Object.keys(restaurar).length) agregar();
            pintar();
        } catch (error) {
            if (peticion.signal.aborted) return;
            estado.hidden = false;
            estado.textContent = 'No se pudo consultar la asignación. Vuelve a seleccionar el colaborador para reintentar.';
        }
    }

    medio.addEventListener('change', () => medioIndependiente = medio.value);
    origen?.addEventListener('change', () => {
        actualizarMedio();
        borrador = [];
        selectorPersona.elegir(null, false);
        pintarPersona(null);
        vaciar();
        estado.hidden = false;
        estado.textContent = 'Selecciona un colaborador para consultar las existencias disponibles.';
        selectorPersona.input.focus();
    });
    agregarOtro.addEventListener('click', () => agregar({}, true));
    actualizarMedio();
    pintarPersona(null);
    pintar();

    if (config.personaInicial) {
        const carga = new AbortController();
        selectorPersona.input.addEventListener('input', () => carga.abort(), { once: true });
        origen?.addEventListener('change', () => carga.abort(), { once: true });
        consultarJson(config.personas, { codigo: config.personaInicial, consolidado_id: origen?.value }, carga.signal)
            .then(([persona]) => {
                if (carga.signal.aborted) return;
                if (!persona) {
                    estado.textContent = 'El colaborador anterior ya no está disponible para esta asignación.';
                    return;
                }
                selectorPersona.elegir(persona, false);
                pintarPersona(persona);
                cargarContexto(config.articulosIniciales, true);
            }).catch(() => {
                if (!carga.signal.aborted) estado.textContent = 'No se pudo cargar el colaborador anterior. Búscalo para continuar.';
            });
    }

    const modalidad = forma.elements.modalidad;
    const tercero = forma.elements.tercero;
    function mostrarEntrega() {
        tercero.disabled = modalidad.value !== 'tercero';
        tercero.closest('label').hidden = tercero.disabled;
        forma.querySelector('#entrega-ayuda').textContent = {
            tercero: 'Al guardar, registras la salida con el tercero.',
            regional: 'La salida quedará pendiente de despacho y verificación en la región.',
            directa: 'Al guardar, registras la entrega directa al colaborador.',
        }[modalidad.value];
    }
    modalidad.addEventListener('change', mostrarEntrega);
    mostrarEntrega();
}
