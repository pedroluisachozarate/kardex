<link rel="stylesheet" href="{{ asset('css/pdf-viewer.css') }}?v={{ filemtime(public_path('css/pdf-viewer.css')) }}">
<script defer src="{{ asset('js/pdf-viewer.js') }}?v={{ filemtime(public_path('js/pdf-viewer.js')) }}"></script>
<dialog id="pdf-viewer" aria-labelledby="pdf-title">
    <div class="pdf-head">
        <button type="button" data-action="close" aria-label="Volver" autofocus><x-icon name="back"/></button>
        <div><strong id="pdf-title">Kardex</strong><small id="pdf-info"></small></div>
        <button type="button" data-action="expand" aria-label="Pantalla completa"><x-icon name="expand"/></button>
    </div>
    <div id="pdf-message" role="status"></div>
    <div id="pdf-pages" tabindex="0" aria-label="Páginas del PDF"></div>
    <div class="pdf-nav">
        <button type="button" data-action="prev" aria-label="Página anterior"><x-icon name="back"/></button>
        <span id="pdf-count"></span>
        <button type="button" data-action="next" aria-label="Página siguiente"><x-icon name="next"/></button>
        <button type="button" data-action="minus" aria-label="Reducir"><x-icon name="minus"/></button>
        <button type="button" data-action="reset" aria-label="Ajustar al ancho">100%</button>
        <button type="button" data-action="plus" aria-label="Ampliar"><x-icon name="plus"/></button>
    </div>
    <div class="pdf-actions">
        @foreach(['share'=>'Compartir','download'=>'Descargar','print'=>'Imprimir'] as $action=>$label)
            <button type="button" data-action="{{ $action }}"><x-icon :name="$action"/>{{ $label }}</button>
        @endforeach
    </div>
</dialog>
