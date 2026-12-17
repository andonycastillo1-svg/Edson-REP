import '../css/editor-documento.css';
import { propiedadesDocumento } from './propiedades-documento';

export function iniciarEditor(editor) {
    const buscar = selector => editor.querySelector(selector);
    const todos = selector => editor.querySelectorAll(selector);
    const accion = nombre => buscar('[data-accion="' + nombre + '"]');
    const { catalogo, borrador, ...estado } = JSON.parse(editor.dataset.config);
    const [anchoPapel, altoPapel] = JSON.parse(editor.dataset.papel).map(pulgadas => pulgadas * 96);
    const configDatos = JSON.parse(editor.dataset.campos);
    const lienzo = buscar('[data-lienzo]');
    const paginas = buscar('[data-paginas]');
    paginas.style.width = anchoPapel + 'px';
    const publicar = buscar('[data-publicar]');
    const pdf = buscar('[data-pdf]');
    const margen = buscar('[data-margen]');
    const vigente = borrador?.base === estado.base;
    const copiar = datos => JSON.parse(JSON.stringify(datos));
    let diseno = copiar(vigente ? borrador.diseno : estado.inicial);
    let indice = Math.max(0, diseno.bloques.findIndex(b => b.tipo === 'encabezado'));
    let escala = null;
    let origen = null;
    let destino = null;
    let cambios = false;
    let pendiente = false;

    const controlesDatos = propiedadesDocumento(buscar, configDatos, () => diseno.bloques[indice], actualizar, () => {
        cambios = true;
        avisar('Cambios sin guardar');
        dibujar();
    });

    function avisar(mensaje, error = false) {
        const aviso = buscar('[data-estado]');
        aviso.textContent = mensaje;
        aviso.toggleAttribute('data-fallo', error);
    }

    function ajustarZoom() {
        if (!lienzo.clientWidth) return;
        const valor = escala ?? Math.min(1, (lienzo.clientWidth - 32) / anchoPapel);
        paginas.style.zoom = valor;
        buscar('[data-zoom]').textContent = Math.round(valor * 100) + '%';
    }

    function nuevaPagina() {
        const pagina = document.createElement('div');
        pagina.className = 'ev-papel';
        pagina.style.width = anchoPapel + 'px';
        pagina.style.minHeight = altoPapel + 'px';
        pagina.style.padding = diseno.margen + 'pt';
        paginas.append(pagina);
        return pagina;
    }

    function pieza(bloque, pos) {
        const elemento = document.createElement('div');
        elemento.className = 'ev-pieza ep-bloque ep-' + bloque.tipo;
        elemento.dataset.pos = pos;
        elemento.tabIndex = 0;
        elemento.draggable = true;
        elemento.setAttribute('role', 'button');
        elemento.setAttribute('aria-label', catalogo[bloque.tipo].nombre + ', bloque ' + (pos + 1));
        elemento.setAttribute('aria-pressed', pos === indice);
        Object.assign(elemento.style, {
            fontSize: bloque.tamano + 'pt', fontFamily: bloque.fuente, textAlign: bloque.alineacion,
            border: bloque.borde + 'pt solid #426487', padding: bloque.relleno + 'pt',
            width: bloque.ancho + '%', marginBottom: bloque.separacion + 'pt',
            marginLeft: bloque.alineacion === 'left' ? '0' : 'auto',
            marginRight: bloque.alineacion === 'right' ? '0' : 'auto',
        });
        const modelo = buscar('[data-modelo="' + bloque.tipo + '"]');
        elemento.append(modelo.content.cloneNode(true));
        controlesDatos.pintar(elemento, bloque);
        if (bloque.tipo === 'imagen') {
            if (bloque.imagen) {
                const img = document.createElement('img');
                img.className = 'ep-ilustracion';
                img.src = bloque.imagen;
                img.alt = 'Imagen del documento';
                elemento.append(img);
            } else elemento.append('Selecciona una imagen');
        } else if (bloque.tipo === 'tabla') {
            const [titulos = [], ...filas] = (bloque.texto || '').split(/\r?\n/).filter(linea => linea.trim())
                .map(linea => linea.split('|').map(celda => celda.trim()));
            const tabla = elemento.querySelector('[data-tabla]');
            titulos.forEach(titulo => {
                const celda = document.createElement('th');
                celda.scope = 'col';
                celda.textContent = titulo;
                tabla.tHead.rows[0].append(celda);
            });
            filas.forEach(fila => {
                const linea = tabla.tBodies[0].insertRow();
                fila.forEach(celda => { linea.insertCell().textContent = celda; });
            });
        } else if (bloque.texto) elemento.querySelector('[data-texto]').textContent = bloque.texto;
        if (pos === indice) {
            const tirador = document.createElement('span');
            tirador.dataset.tirador = bloque.alineacion === 'right' ? 'left' : 'right';
            tirador.title = 'Arrastra para cambiar el ancho';
            elemento.append(tirador);
        }
        return elemento;
    }

    function dibujar() {
        const { scrollTop, scrollLeft } = lienzo;
        paginas.replaceChildren();
        let pagina = nuevaPagina();
        diseno.bloques.forEach((bloque, i) => {
            if (i && bloque.salto) pagina = nuevaPagina();
            const nodo = pieza(bloque, i);
            pagina.append(nodo);
            if (pagina.childElementCount > 1 && pagina.scrollHeight > Math.ceil(altoPapel) + 1) {
                pagina = nuevaPagina();
                pagina.append(nodo);
            }
        });
        if (editor.dataset.pie) {
            const pie = document.createElement('p');
            pie.textContent = editor.dataset.pie;
            pagina.append(pie);
        }
        lienzo.scrollTo(scrollLeft, scrollTop);
    }

    function propiedades() {
        const bloque = diseno.bloques[indice];
        const info = catalogo[bloque.tipo];
        buscar('[data-nombre]').textContent = info.nombre;
        buscar('[data-obligatorio]').hidden = !info.obligatorio;
        buscar('[data-tipografia]').hidden = ['logo', 'imagen'].includes(bloque.tipo);
        buscar('[data-editar-imagen]').hidden = bloque.tipo !== 'imagen';
        buscar('[data-editar-tabla]').hidden = bloque.tipo !== 'tabla';
        controlesDatos.mostrar(bloque);
        buscar('[data-editar-texto]').hidden = !['encabezado', 'condiciones', 'texto'].includes(bloque.tipo);
        const texto = buscar('[data-prop=texto]');
        texto.placeholder = buscar('[data-modelo="' + bloque.tipo + '"]').content.querySelector('[data-texto]')?.textContent || 'Escribe una nota';
        buscar('[data-editar-texto] small').hidden = bloque.tipo === 'texto';
        buscar('[data-prop=ancho]').min = info.minimo;
        buscar('[data-prop=tamano]').max = info.maximo;
        buscar('[data-prop=tamano]').closest('label').hidden = ['logo', 'imagen'].includes(bloque.tipo);
        buscar('[data-prop=salto]').disabled = indice === 0;
        todos('[data-prop]').forEach(control => {
            const propiedad = control.dataset.prop === 'textoTabla' ? 'texto' : control.dataset.prop;
            if (control.type === 'checkbox') control.checked = Boolean(bloque[propiedad]) && (propiedad !== 'salto' || indice > 0);
            else if (control !== document.activeElement || !['INPUT', 'TEXTAREA'].includes(control.tagName)) {
                control.value = bloque[propiedad] ?? (propiedad === 'formato' ? 'original' : '');
            }
            if (control.type === 'range') buscar('[data-valor="' + propiedad + '"]').textContent = control.value + (propiedad === 'ancho' ? '%' : ' pt');
        });
        margen.value = diseno.margen;
        buscar('[data-margen-valor]').textContent = diseno.margen + ' pt';
        accion('subir').disabled = indice === 0;
        accion('bajar').disabled = indice === diseno.bloques.length - 1;
        accion('quitar').disabled = diseno.bloques.length === 1;
        todos('[data-elemento]').forEach(boton => {
            const tipo = boton.dataset.elemento;
            boton.setAttribute('aria-pressed', bloque.tipo === tipo);
            boton.querySelector('span').textContent = !catalogo[tipo].repetible && diseno.bloques.some(b => b.tipo === tipo) ? '✓' : '+';
        });
    }

    function actualizar(modificado = true, enfocar = false) {
        if (modificado) {
            cambios = true;
            avisar('Cambios sin guardar');
        }
        diseno.bloques[0].salto = false;
        dibujar();
        propiedades();
        if (enfocar) {
            const nodo = buscar('.ev-pieza[aria-pressed="true"]');
            nodo.focus({ preventScroll: true });
            nodo.scrollIntoView({ block: 'nearest', inline: 'nearest' });
        }
    }

    function mover(desde, hasta) {
        const [bloque] = diseno.bloques.splice(desde, 1);
        diseno.bloques.splice(hasta, 0, bloque);
        indice = hasta;
        actualizar(true, true);
    }

    function insertar(tipo, hasta) {
        const existe = diseno.bloques.findIndex(b => b.tipo === tipo);
        if (!catalogo[tipo].repetible && existe >= 0) {
            if (hasta === undefined) {
                indice = existe;
                actualizar(false, true);
            } else mover(existe, hasta > existe ? hasta - 1 : hasta);
            return;
        }
        if (diseno.bloques.length >= 12) return avisar('Se permiten hasta 12 bloques.', true);
        indice = hasta ?? indice + 1;
        diseno.bloques.splice(indice, 0, { ...catalogo[tipo].bloque });
        actualizar(true, true);
    }

    editor.addEventListener('input', e => {
        const campo = e.target;
        if (campo === margen) diseno.margen = Number(margen.value);
        else if (campo.dataset.prop) {
            const propiedad = campo.dataset.prop === 'textoTabla' ? 'texto' : campo.dataset.prop;
            diseno.bloques[indice][propiedad] = campo.type === 'range' ? Number(campo.value)
                : campo.type === 'checkbox' ? campo.checked : campo.value || null;
            if (propiedad === 'campo') diseno.bloques[indice].formato = controlesDatos.sugerirFormato(campo.value);
        } else return;
        actualizar();
    });

    buscar('[data-imagen]').addEventListener('change', async ({ target }) => {
        const archivo = target.files[0];
        const bloque = diseno.bloques[indice];
        target.value = '';
        if (!archivo || bloque.tipo !== 'imagen') return;
        if (!['image/png', 'image/jpeg'].includes(archivo.type) || archivo.size > 3_000_000) {
            avisar('Selecciona un PNG o JPEG de hasta 3 MB.', true);
            return;
        }
        try {
            const foto = await createImageBitmap(archivo);
            const factor = Math.min(1, 700 / Math.max(foto.width, foto.height));
            const lienzoImagen = document.createElement('canvas');
            lienzoImagen.width = Math.max(1, Math.round(foto.width * factor));
            lienzoImagen.height = Math.max(1, Math.round(foto.height * factor));
            const pincel = lienzoImagen.getContext('2d');
            pincel.fillStyle = '#fff';
            pincel.fillRect(0, 0, lienzoImagen.width, lienzoImagen.height);
            pincel.drawImage(foto, 0, 0, lienzoImagen.width, lienzoImagen.height);
            foto.close();
            const imagen = lienzoImagen.toDataURL('image/jpeg', .78);
            if (imagen.length > 275000) throw new Error();
            if (diseno.bloques.includes(bloque)) {
                bloque.imagen = imagen;
                actualizar();
            }
        } catch {
            avisar('No se pudo leer la imagen. Intenta con otro archivo.', true);
        }
    });

    paginas.addEventListener('keydown', e => {
        if (!e.target.matches('.ev-pieza')) return;
        if (['Enter', ' '].includes(e.key)) {
            e.preventDefault();
            indice = Number(e.target.dataset.pos);
            actualizar(false, true);
        }
    });

    editor.addEventListener('dragstart', e => {
        const nodo = e.target.closest('[data-elemento], [data-pos]');
        if (!nodo) return;
        origen = nodo.dataset.elemento ?? Number(nodo.dataset.pos);
        e.dataTransfer.setData('text/plain', String(origen));
        e.dataTransfer.effectAllowed = 'move';
    });
    function limpiarDestino() {
        paginas.querySelector('.ev-destino, .ev-final')?.classList.remove('ev-destino', 'ev-final');
        destino = null;
    }
    lienzo.addEventListener('dragover', e => {
        if (origen === null) return;
        e.preventDefault();
        e.dataTransfer.dropEffect = 'move';
        limpiarDestino();
        const nodos = [...paginas.querySelectorAll('.ev-pieza')];
        destino = nodos.findIndex(n => {
            const rect = n.getBoundingClientRect();
            return e.clientY < rect.top + rect.height / 2;
        });
        if (destino < 0) {
            destino = nodos.length;
            nodos.at(-1).classList.add('ev-final');
        } else nodos[destino].classList.add('ev-destino');
    });
    lienzo.addEventListener('drop', e => {
        e.preventDefault();
        if (destino === null || origen === null) return;
        if (typeof origen === 'string') insertar(origen, destino);
        else mover(origen, destino > origen ? destino - 1 : destino);
        origen = null;
        limpiarDestino();
    });
    editor.addEventListener('dragend', () => { origen = null; limpiarDestino(); });

    paginas.addEventListener('pointerdown', e => {
        if (!e.target.matches('[data-tirador]')) return;
        e.preventDefault();
        const bloque = diseno.bloques[indice];
        const ancho = bloque.ancho;
        const unidad = e.target.parentElement.getBoundingClientRect().width / ancho;
        const factor = { center: 2, left: 1, right: -1 }[bloque.alineacion];
        paginas.setPointerCapture(e.pointerId);
        paginas.onpointermove = evento => {
            const nuevo = Math.round(ancho + (evento.clientX - e.clientX) * factor / unidad);
            bloque.ancho = Math.max(catalogo[bloque.tipo].minimo, Math.min(100, nuevo));
            actualizar();
        };
        paginas.onlostpointercapture = () => { paginas.onpointermove = null; };
    });

    async function enviar(tipo) {
        if (pendiente) return;
        pendiente = true;
        const cuerpo = { base: estado.base, diseno };
        if (tipo === 'publicar') cuerpo.current_password = publicar.querySelector('input').value;
        if (editor.dataset.revision) cuerpo.revision = editor.dataset.revision;
        if (estado.origen !== null) cuerpo.origen = estado.origen;
        if (tipo === 'muestra') {
            const escenario = buscar('[data-cantidad]').value;
            cuerpo.vacios = escenario === 'vacios';
            cuerpo.cantidad = cuerpo.vacios ? 2 : Number(escenario);
        }
        editor.inert = true;
        publicar.querySelector('[type=submit]').disabled = true;
        buscar('[data-error]').textContent = '';
        try {
            const respuesta = await fetch(editor.dataset.url + '/' + tipo, {
                method: 'POST', credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json', 'Accept': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                },
                body: JSON.stringify(cuerpo),
            });
            if (!respuesta.ok) {
                const error = await respuesta.json().catch(() => ({}));
                const camposError = Object.keys(error.errors ?? {});
                const posicion = camposError.find(campo => /^diseno\.bloques\.\d+/.test(campo))?.split('.')[2];
                if (posicion !== undefined && diseno.bloques[Number(posicion)]) {
                    indice = Number(posicion);
                    actualizar(false, true);
                    buscar('.ev-pieza[aria-pressed="true"]')?.classList.add('ev-error-bloque');
                }
                throw new Error(Object.values(error.errors ?? {}).flat()[0] || error.message || 'No se completó la solicitud. Revisa tu sesión.');
            }
            if (tipo === 'muestra') {
                if (!respuesta.headers.get('content-type')?.includes('application/pdf')) throw new Error('No se recibió un PDF válido.');
                const url = URL.createObjectURL(await respuesta.blob());
                pdf.querySelector('iframe').src = url;
                pdf.querySelector('a').href = url;
                pdf.showModal();
                return;
            }
            const resultado = await respuesta.json();
            if (tipo === 'validar') {
                avisar(resultado.mensaje);
                publicar.showModal();
                return;
            }
            if (tipo === 'publicar') {
                publicar.close();
                estado.origen = null;
                estado.base = resultado.version;
                estado.inicial = copiar(diseno);
            }
            cambios = false;
            buscar('[data-anterior]').hidden = true;
            avisar(resultado.mensaje);
        } catch (error) {
            if (publicar.open) buscar('[data-error]').textContent = error.message;
            else avisar(error.message, true);
        } finally {
            editor.inert = false;
            publicar.querySelector('[type=submit]').disabled = false;
            pendiente = false;
        }
    }

    publicar.querySelector('form').addEventListener('submit', e => { e.preventDefault(); enviar('publicar'); });
    publicar.addEventListener('close', () => { publicar.querySelector('form').reset(); buscar('[data-error]').textContent = ''; });
    pdf.addEventListener('close', () => {
        URL.revokeObjectURL(pdf.querySelector('a').href);
        pdf.querySelector('iframe').removeAttribute('src');
    });
    editor.addEventListener('click', e => {
        const elemento = e.target.closest('[data-elemento]');
        if (elemento) return insertar(elemento.dataset.elemento);
        const bloque = e.target.closest('[data-pos]');
        if (bloque) {
            indice = Number(bloque.dataset.pos);
            return actualizar(false);
        }
        const tipo = e.target.closest('[data-accion]')?.dataset.accion;
        switch (tipo) {
            case 'subir': case 'bajar': return mover(indice, indice + (tipo === 'subir' ? -1 : 1));
            case 'quitar':
                diseno.bloques.splice(indice, 1);
                indice = Math.min(indice, diseno.bloques.length - 1);
                return actualizar();
            case 'mas': case 'menos': case 'ajustar':
                escala = tipo === 'ajustar' ? null : Math.min(1.5, Math.max(.25, Number(paginas.style.zoom) + (tipo === 'mas' ? .1 : -.1)));
                return ajustarZoom();
            case 'reiniciar': case 'recuperar':
                if (cambios && !confirm('¿Descartar los cambios sin guardar?')) return;
                diseno = copiar(tipo === 'reiniciar' ? estado.inicial : borrador.diseno);
                indice = 0;
                return actualizar();
            case 'muestra': case 'borrador': return enviar(tipo);
            case 'confirmar': return enviar('validar');
            case 'cerrar': return e.target.closest('dialog').close();
        }
    });
    window.addEventListener('beforeunload', e => {
        if (cambios) { e.preventDefault(); e.returnValue = true; }
    });
    buscar('[data-anterior]').hidden = !borrador || vigente;
    avisar(vigente ? 'Borrador personal' : estado.base ? 'Versión vigente #' + estado.base : 'Diseño inicial');
    new ResizeObserver(ajustarZoom).observe(lienzo);
    ajustarZoom();
    actualizar(false);
}
