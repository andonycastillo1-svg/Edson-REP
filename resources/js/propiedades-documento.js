function opciones(select, elementos, seleccion = '') {
    select.replaceChildren(...Object.entries(elementos).map(([valor, etiqueta]) => new Option(etiqueta, valor)));
    select.value = seleccion;
}

function formatosDe(clase) {
    return {
        fecha: ['original', 'fecha', 'iso', 'hora'],
        moneda: ['original', 'moneda', 'decimal', 'entero'],
        numero: ['original', 'entero', 'decimal'],
    }[clase] ?? ['original'];
}

function formatear(valor, estilo, moneda) {
    if (valor === null || valor === undefined || valor === '') return '—';
    if (['fecha', 'iso', 'hora'].includes(estilo)) {
        const fecha = String(valor).match(/^(\d{4})-(\d{2})-(\d{2})(?:T(\d{2}:\d{2}))?/);
        if (!fecha) return valor;
        const [, anio, mes, dia, hora = '00:00'] = fecha;
        return estilo === 'iso' ? [anio, mes, dia].join('-') : [dia, mes, anio].join('/') + (estilo === 'hora' ? ' ' + hora : '');
    }
    if (['entero', 'decimal', 'moneda'].includes(estilo) && Number.isFinite(Number(valor))) {
        const decimales = estilo === 'entero' ? 0 : 2;
        const numero = new Intl.NumberFormat('en-US', { minimumFractionDigits: decimales, maximumFractionDigits: decimales }).format(valor);
        return estilo === 'moneda' ? moneda + ' ' + numero : numero;
    }
    return valor;
}

export function propiedadesDocumento(buscar, datos, bloqueActual, actualizar, redibujar) {
    const origen = buscar('[data-origen]');
    const selectorCampo = buscar('[data-prop=campo]');
    const selectorFormato = buscar('[data-prop=formato]');
    const listaColumnas = buscar('[data-lista-columnas]');
    const nuevaColumna = buscar('[data-nueva-columna]');
    const configCampos = Object.assign({}, ...Object.values(datos.fuentes).map(fuente => fuente.campos));
    const clases = Object.fromEntries(Object.entries(datos.columnas).map(([clave, [, clase]]) => [clave, clase]));
    let columnasMostradas = null;
    const obligatorias = datos.personalizado ? [] : ['Código', 'Producto', 'Cantidad', ...(datos.tipo === 'devolucion' ? ['Condición'] : [])];
    const etiquetas = claves => Object.fromEntries(claves.map(clave => [clave, datos.formatos[clave]]));
    const etiquetaColumna = clave => datos.columnas[clave]?.[0] ?? clave;

    function sugerirFormato(campo, catalogo = configCampos) {
        const clase = catalogo[campo]?.[1];
        return clase === 'fecha' || clase === 'moneda' ? clase : 'original';
    }

    function mostrarCampos(bloque) {
        const campo = bloque.tipo === 'campo';
        const fecha = bloque.tipo === 'fecha';
        buscar('[data-editar-campo]').hidden = !campo && !fecha;
        buscar('[data-elegir-origen]').hidden = !campo;
        buscar('[data-elegir-campo]').hidden = !campo;
        if (!campo && !fecha) return;
        if (campo) {
            origen.value = Object.keys(datos.fuentes).find(clave => Object.hasOwn(datos.fuentes[clave].campos, bloque.campo));
            const fuente = datos.fuentes[origen.value].campos;
            opciones(selectorCampo, Object.fromEntries(Object.entries(fuente).map(([clave, [nombre]]) => [clave, nombre])), bloque.campo);
        }
        opciones(selectorFormato, etiquetas(formatosDe(fecha ? 'fecha' : configCampos[bloque.campo]?.[1])), bloque.formato || 'original');
        buscar('[data-prop=etiqueta]').placeholder = fecha ? 'Fecha' : datos.etiquetas[bloque.campo];
    }

    function mostrarColumnas(bloque) {
        const esTabla = ['productos', 'tabla_datos'].includes(bloque.tipo);
        buscar('[data-editar-columnas]').hidden = !esTabla;
        if (!esTabla) return;
        buscar('[data-config-tabla]').hidden = bloque.tipo === 'tabla_datos';
        buscar('[data-personalizar=columnas]').checked = Boolean(bloque.columnas);
        buscar('[data-config-columnas]').hidden = !bloque.columnas;
        if (!bloque.columnas || columnasMostradas === bloque.columnas) return;
        columnasMostradas = bloque.columnas;
        listaColumnas.replaceChildren();
        bloque.columnas.forEach((columna, i) => {
            const fila = document.createElement('div');
            fila.className = 'ev-columna-config';
            const encabezado = document.createElement('label');
            encabezado.textContent = etiquetaColumna(columna.campo);
            const texto = document.createElement('input');
            texto.className = 'ui-input';
            texto.placeholder = 'Encabezado';
            texto.maxLength = 65;
            texto.value = columna.etiqueta ?? '';
            texto.addEventListener('input', () => { columna.etiqueta = texto.value || null; redibujar(); });
            encabezado.append(texto);
            const formato = document.createElement('select');
            formato.className = 'ui-input';
            formato.setAttribute('aria-label', 'Formato de ' + etiquetaColumna(columna.campo));
            opciones(formato, etiquetas(formatosDe(clases[columna.campo])), columna.formato);
            formato.addEventListener('change', () => { columna.formato = formato.value; redibujar(); });
            const botones = document.createElement('div');
            botones.className = 'ev-botones';
            const operaciones = [
                ['↑', 'Subir columna', i === 0, () => mover(i, -1)],
                ['↓', 'Bajar columna', i === bloque.columnas.length - 1, () => mover(i, 1)],
                ['Quitar', 'Quitar columna', obligatorias.includes(columna.campo) || bloque.columnas.length === 1,
                    () => cambiarColumnas(bloque.columnas.filter((_, pos) => pos !== i))],
            ];
            for (const [simbolo, nombre, deshabilitado, accion] of operaciones) {
                const boton = document.createElement('button');
                boton.type = 'button';
                boton.className = 'ui-btn-secondary';
                boton.textContent = simbolo;
                boton.setAttribute('aria-label', nombre + ' ' + etiquetaColumna(columna.campo));
                boton.disabled = deshabilitado;
                boton.addEventListener('click', accion);
                botones.append(boton);
            }
            fila.append(encabezado);
            if (formatosDe(clases[columna.campo]).length > 1) fila.append(formato);
            fila.append(botones);
            listaColumnas.append(fila);
        });
        const disponibles = Object.keys(datos.columnas).filter(campo =>
            !bloque.columnas.some(columna => columna.campo === campo) &&
            (datos.personalizado || datos.columnasMuestra.includes(campo)));
        opciones(nuevaColumna, { '': 'Selecciona una columna', ...Object.fromEntries(disponibles.map(campo => [campo, etiquetaColumna(campo)])) });
        nuevaColumna.disabled = !disponibles.length || bloque.columnas.length >= 8;
    }

    function cambiarColumnas(columnas) {
        bloqueActual().columnas = columnas;
        actualizar();
    }

    function mover(indice, cambio) {
        const columnas = [...bloqueActual().columnas];
        [columnas[indice], columnas[indice + cambio]] = [columnas[indice + cambio], columnas[indice]];
        cambiarColumnas(columnas);
    }

    function mostrarFirmas(bloque) {
        buscar('[data-editar-firmas]').hidden = bloque.tipo !== 'firmas';
        if (bloque.tipo !== 'firmas') return;
        const panel = buscar('[data-config-firmas]');
        panel.hidden = !bloque.firmas;
        buscar('[data-personalizar=firmas]').checked = Boolean(bloque.firmas);
        if (!bloque.firmas) return;
        panel.querySelectorAll('[data-firma]').forEach(control => {
            if (control !== document.activeElement) control.value = bloque.firmas[control.dataset.firma];
        });
        panel.querySelectorAll('[data-titulo-firma]').forEach(control => {
            if (control !== document.activeElement) control.value = bloque.firmas.titulos[control.dataset.tituloFirma] ?? '';
        });
        panel.querySelectorAll('[data-campo-firma]').forEach(control => {
            control.checked = bloque.firmas.campos.includes(control.dataset.campoFirma);
        });
    }

    function pintarCampo(elemento, bloque) {
        const fecha = bloque.tipo === 'fecha';
        const estilo = bloque.formato || 'original';
        const valor = fecha && estilo === 'original' ? datos.fecha : datos.valores[fecha ? 'fecha_registro' : bloque.campo];
        elemento.querySelector('[data-etiqueta-campo]').textContent = bloque.etiqueta || (fecha ? 'Fecha' : datos.etiquetas[bloque.campo]);
        elemento.querySelector('[data-valor-campo]').textContent = bloque.ocultar_vacio && (valor === '' || valor == null)
            ? 'Oculto si el dato está vacío' : formatear(valor, estilo, datos.moneda);
    }

    function pintarColumnas(elemento, bloque) {
        const tabla = elemento.querySelector('table');
        tabla.tHead.rows[0].replaceChildren();
        tabla.tBodies[0].replaceChildren();
        const columnas = bloque.columnas.filter(columna => datos.personalizado || datos.columnasMuestra.includes(columna.campo));
        for (const columna of columnas) {
            const celda = document.createElement('th');
            celda.scope = 'col';
            celda.textContent = columna.etiqueta || etiquetaColumna(columna.campo);
            tabla.tHead.rows[0].append(celda);
        }
        const filas = datos.personalizado ? [datos.valores] : datos.filas;
        filas.forEach((fila, i) => {
            const linea = tabla.tBodies[0].insertRow();
            for (const columna of columnas) {
                const valor = datos.personalizado ? fila[columna.campo]
                    : (columna.formato !== 'original' ? datos.tipadosFila[i]?.[columna.campo] : null) ??
                        fila[datos.columnasMuestra.indexOf(columna.campo)];
                linea.insertCell().textContent = formatear(valor, columna.formato, datos.moneda);
            }
        });
    }

    function pintarFirmas(elemento, bloque) {
        const tabla = elemento.querySelector('table');
        const cuerpo = tabla.tBodies[0];
        cuerpo.replaceChildren();
        const config = bloque.firmas;
        let fila = cuerpo.insertRow();
        datos.firmantes.forEach((nombre, i) => {
            if (i > 0 && config.distribucion === 'filas') fila = cuerpo.insertRow();
            const celda = fila.insertCell();
            if (config.distribucion === 'filas') celda.style.width = '100%';
            const titulo = document.createElement('b');
            titulo.className = 'ep-titulo';
            titulo.textContent = config.titulos[i] || datos.titulosFirma[i];
            celda.append(titulo);
            for (const campo of config.campos) {
                const renglon = document.createElement('p');
                const valor = campo === 'nombre' ? nombre : campo === 'puesto' ? datos.puestos[i] : null;
                renglon.textContent = datos.camposFirma[campo] + (valor ? ' · ' + valor : '');
                renglon.style.marginTop = config.espacio + 'pt';
                if (campo === 'firma') renglon.style.paddingTop = config.altura + 'pt';
                celda.append(renglon);
            }
        });
    }

    origen.addEventListener('change', () => {
        const bloque = bloqueActual();
        bloque.campo = Object.keys(datos.fuentes[origen.value].campos)[0];
        bloque.formato = sugerirFormato(bloque.campo);
        actualizar();
    });
    nuevaColumna.addEventListener('change', () => {
        const campo = nuevaColumna.value;
        if (campo) cambiarColumnas([...bloqueActual().columnas, { campo, formato: sugerirFormato(campo, datos.columnas) }]);
    });
    buscar('[data-personalizar=columnas]').addEventListener('change', ({ target }) => {
        const bloque = bloqueActual();
        if (target.checked) {
            bloque.columnas = datos.columnasMuestra.filter(campo => Object.hasOwn(datos.columnas, campo))
                .map(campo => ({ campo, formato: 'original' }));
        } else delete bloque.columnas;
        actualizar();
    });
    buscar('[data-personalizar=firmas]').addEventListener('change', ({ target }) => {
        const bloque = bloqueActual();
        if (target.checked) bloque.firmas = JSON.parse(JSON.stringify(datos.firmas));
        else delete bloque.firmas;
        actualizar();
    });
    buscar('[data-config-firmas]').addEventListener('input', ({ target }) => {
        const firma = bloqueActual().firmas;
        if (target.dataset.firma) {
            firma[target.dataset.firma] = target.type === 'number' ? Number(target.value) : target.value;
        } else if (target.hasAttribute('data-titulo-firma')) {
            firma.titulos[target.dataset.tituloFirma] = target.value || null;
        } else if (target.hasAttribute('data-campo-firma')) {
            const campos = [...buscar('[data-config-firmas]').querySelectorAll('[data-campo-firma]:checked')];
            firma.campos = campos.map(campo => campo.dataset.campoFirma);
        }
        redibujar();
    });

    return {
        sugerirFormato,
        mostrar(bloque) {
            mostrarCampos(bloque);
            mostrarColumnas(bloque);
            mostrarFirmas(bloque);
        },
        pintar(elemento, bloque) {
            if (['campo', 'fecha'].includes(bloque.tipo)) pintarCampo(elemento, bloque);
            if (['productos', 'tabla_datos'].includes(bloque.tipo) && bloque.columnas) pintarColumnas(elemento, bloque);
            if (bloque.tipo === 'firmas' && bloque.firmas) pintarFirmas(elemento, bloque);
        },
    };
}
