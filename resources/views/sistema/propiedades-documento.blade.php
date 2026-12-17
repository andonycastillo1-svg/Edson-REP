<fieldset data-editar-campo class="ev-grupo">
    <legend class="font-semibold">Datos dinámicos</legend>
    <label data-elegir-origen>Origen
        <select class="ui-input" data-origen>
            @foreach($fuentes as $clave => $fuente)
                <option value="{{ $clave }}">{{ $fuente['nombre'] }}</option>
            @endforeach
        </select>
    </label>
    <label data-elegir-campo>Campo
        <select class="ui-input" data-prop="campo"></select>
    </label>
    <label>Etiqueta
        <input class="ui-input" data-prop="etiqueta" maxlength="65" placeholder="Etiqueta del campo">
    </label>
    <label>Formato
        <select class="ui-input" data-prop="formato"></select>
    </label>
    <label class="ui-check"><input type="checkbox" data-prop="ocultar_vacio"> Ocultar si el dato está vacío</label>
</fieldset>

<fieldset data-editar-columnas class="ev-grupo" hidden>
    <legend class="font-semibold">Columnas</legend>
    <label class="ui-check" data-config-tabla><input type="checkbox" data-personalizar="columnas"> Configurar columnas</label>
    <div data-config-columnas hidden>
        <div data-lista-columnas></div>
        <label>Agregar campo
            <select class="ui-input" data-nueva-columna aria-label="Agregar campo a la tabla"></select>
        </label>
        <small>Las columnas obligatorias se pueden mover y renombrar. Los encabezados se repiten en el PDF.</small>
    </div>
</fieldset>

<fieldset data-editar-firmas class="ev-grupo" hidden>
    <legend class="font-semibold">Cuadros de firmas</legend>
    <label class="ui-check"><input type="checkbox" data-personalizar="firmas"> Configurar firmas</label>
    <div data-config-firmas class="space-y-2" hidden>
        <label>Distribución
            <select class="ui-input" data-firma="distribucion">
                <option value="columnas">Una al lado de la otra</option>
                <option value="filas">Una debajo de la otra</option>
            </select>
        </label>
        <label>Etiqueta de la primera firma
            <input data-titulo-firma="0" class="ui-input" maxlength="65" placeholder="{{ $formato['firma_1'] }}">
        </label>
        <label>Etiqueta de la segunda firma
            <input data-titulo-firma="1" class="ui-input" maxlength="65" placeholder="{{ $formato['firma_2'] }}">
        </label>
        <label>Espacio para firmar (pt)<input type="number" min="8" max="54" class="ui-input" data-firma="altura"></label>
        <label>Separación de campos (pt)<input type="number" min="0" max="16" class="ui-input" data-firma="espacio"></label>
        @foreach(\App\Services\DatosDocumento::FIRMA_CAMPOS as $clave => $nombre)
            <label class="ui-check">
                <input type="checkbox" data-campo-firma="{{ $clave }}" @disabled($clave === 'firma')>
                {{ $nombre }}
            </label>
        @endforeach
    </div>
</fieldset>
