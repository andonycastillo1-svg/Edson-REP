<x-app-layout>
    @section('title', 'Editor visual de '.$formato['titulo'])
    @php
        $papel = $formato['papel'] ?? 'letter';
        [$nombrePapel, $anchoPapel, $altoPapel] = \App\Services\DisenoDocumento::PAPELES[$papel];
        $valoresCampos = ['empresa' => $formato['empresa'], 'referencia' => $referencia] + $datos;
    @endphp
    @include('documentos.estilos-visual')
    <div class="editor-hoja" data-editor-documento
         data-config="{{ json_encode(compact('catalogo', 'base', 'inicial', 'borrador'), JSON_THROW_ON_ERROR) }}"
         data-pie="{{ $formato['pie'] }}" data-url="{{ route('sistema.documentos.editor', $tipo) }}"
         data-revision="{{ $personalizado['revision'] ?? '' }}" data-papel="{{ json_encode([$anchoPapel, $altoPapel]) }}"
         data-campos="{{ json_encode($valoresCampos, JSON_THROW_ON_ERROR) }}">
        <div class="ev-cabecera">
            <div>
                <a class="ui-link text-sm" href="{{ route('sistema.documentos') }}">‹ Plantillas de documentos</a>
                <h1 class="ui-page-title">{{ $formato['titulo'] }}</h1>
            </div>
            <div class="ev-botones">
                <button type="button" class="ui-btn-secondary" data-accion="borrador">Guardar borrador</button>
                <button type="button" class="ui-btn-secondary" data-accion="muestra"><x-ui.icono nombre="archivo" />Vista previa PDF</button>
                <button type="button" class="ui-btn-primary" data-accion="confirmar">Publicar versión</button>
            </div>
        </div>
        <div class="ev-estado">
            <span data-estado role="status" aria-live="polite">Cargando el editor…</span>
            <a class="ui-link" href="{{ $personalizado ? route('sistema.documentos.personalizados.editar', $tipo) : route('sistema.documentos', ['tipo' => $tipo]) }}">{{ $personalizado ? 'Datos del documento e historial' : 'Plantilla clásica e historial' }}</a>
        </div>
        <div class="ev-borrador" data-anterior hidden>
            Hay un borrador de una versión anterior.
            <button type="button" class="ui-link" data-accion="recuperar">Recuperar sobre la versión vigente</button>
        </div>
        <div class="ev-columnas">
            <aside class="ev-panel ev-elementos">
                <h2>Elementos</h2>
                <p>Arrastra a la hoja o pulsa para añadir o seleccionar.</p>
                <div class="ev-lista">
                    @foreach($catalogo as $tipo => $info)
                        <button type="button" draggable="true" data-elemento="{{ $tipo }}">
                            <x-ui.icono :nombre="$info['icono']" />{{ $info['nombre'] }}<span aria-hidden="true">+</span>
                        </button>
                    @endforeach
                </div>
                <div class="ev-grupo">
                    <h2>Página</h2>
                    <label>Márgenes <output data-margen-valor></output>
                        <input data-margen type="range" min="18" max="60" aria-label="Márgenes en puntos">
                    </label>
                    @unless($personalizado)
                    <label>Productos de muestra
                        <select data-cantidad class="ui-input">
                            <option value="2">2 productos</option>
                            <option value="25">25 productos</option>
                            <option value="100">100 productos</option>
                        </select>
                    </label>
                    <p>La cantidad se aplica al PDF de prueba.</p>
                    @endunless
                </div>
                <button type="button" class="ui-link" data-accion="reiniciar">Volver al diseño vigente</button>
            </aside>
            <section class="ev-centro" aria-label="Hoja de edición">
                <div class="ev-regla">
                    <span>{{ $nombrePapel }}</span>
                    <div class="ev-botones">
                        <button type="button" aria-label="Alejar" data-accion="menos">−</button>
                        <button type="button" title="Ajustar a la ventana" data-accion="ajustar" data-zoom>100%</button>
                        <button type="button" aria-label="Acercar" data-accion="mas">+</button>
                    </div>
                </div>
                <div class="ev-lienzo" data-lienzo>
                    <div data-paginas></div>
                </div>
                <p class="ev-ayuda">Datos ficticios · Comprueba los saltos definitivos en el PDF.</p>
            </section>
            <aside class="ev-panel ev-propiedades">
                <h2>Propiedades</h2>
                <div class="ev-actual">
                    <strong data-nombre></strong>
                    <button type="button" data-accion="subir" aria-label="Subir bloque" title="Subir bloque">↑</button>
                    <button type="button" data-accion="bajar" aria-label="Bajar bloque" title="Bajar bloque">↓</button>
                </div>
                <label data-editar-texto>Texto
                    <textarea rows="3" maxlength="1500" class="ui-input" data-prop="texto"></textarea>
                    <small>Solo texto simple. Deja en blanco para heredar el texto de la plantilla.</small>
                </label>
                <label data-editar-tabla>Contenido de la tabla
                    <textarea rows="4" maxlength="1500" class="ui-input" data-prop="textoTabla"></textarea>
                    <small>La primera línea contiene los títulos. Usa | para separar columnas y una línea por fila.</small>
                </label>
                <label data-editar-campo>Campo dinámico
                    <select class="ui-input" data-prop="campo">
                        @foreach($camposDinamicos as $clave => $nombre)<option value="{{ $clave }}">{{ $nombre }}</option>@endforeach
                    </select>
                </label>
                <label data-editar-imagen>Imagen
                    <input class="ui-input" type="file" data-imagen accept="image/png,image/jpeg">
                    <small>PNG o JPEG. La imagen se ajusta al ancho del bloque.</small>
                </label>
                <label data-tipografia>Tipografía
                    <select class="ui-input" data-prop="fuente">
                        @foreach(\App\Services\DisenoDocumento::FUENTES as $fuente)
                            <option>{{ $fuente }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Alineación
                    <select class="ui-input" data-prop="alineacion">
                        <option value="left">Izquierda</option>
                        <option value="center">Centrada</option>
                        <option value="right">Derecha</option>
                    </select>
                </label>
                @foreach(['tamano' => ['Tamaño', 8, 18], 'ancho' => ['Ancho', 8, 100], 'separacion' => ['Espacio después', 0, 32], 'relleno' => ['Relleno', 0, 10], 'borde' => ['Borde', 0, 3]] as $clave => [$nombre, $min, $max])
                    <label>{{ $nombre }}<output data-valor="{{ $clave }}"></output>
                        <input type="range" data-prop="{{ $clave }}" aria-label="{{ $nombre }}" min="{{ $min }}" max="{{ $max }}">
                    </label>
                @endforeach
                <label class="ui-check"><input type="checkbox" data-prop="salto"> Nueva página antes</label>
                <p data-obligatorio>Bloque necesario para publicar.</p>
                <button type="button" class="ui-btn-secondary" data-accion="quitar">Quitar bloque</button>
            </aside>
        </div>

        @foreach($catalogo as $tipo => $info)
            <template data-modelo="{{ $tipo }}">
                @include('documentos.bloque', ['tipoBloque' => $tipo, 'texto' => null])
            </template>
        @endforeach
        <dialog data-publicar class="ev-dialogo" aria-label="Publicar versión">
            <form method="dialog" class="space-y-4">
                <h2>Publicar versión</h2>
                <p>El diseño se aplicará a las próximas emisiones de este documento.</p>
                <x-sistema.confirmacion />
                <p role="alert" data-error></p>
                <div class="ev-botones">
                    <button type="button" class="ui-btn-secondary" data-accion="cerrar">Cancelar</button>
                    <button type="submit" class="ui-btn-primary">Confirmar publicación</button>
                </div>
            </form>
        </dialog>
        <dialog data-pdf class="ev-dialogo ev-pdf" aria-label="Vista previa PDF">
            <div class="ev-cabecera">
                <h2>Vista previa PDF</h2>
                <a class="ui-link" download="muestra-documento.pdf">Descargar muestra</a>
                <button type="button" class="ui-btn-secondary" data-accion="cerrar">Cerrar</button>
            </div>
            <iframe title="PDF de muestra del documento"></iframe>
        </dialog>
    </div>
</x-app-layout>
