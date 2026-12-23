@php
    $customPageDocument = implode('', [
        '<!doctype html><html><head>',
        '<meta name="viewport" content="width=device-width, initial-scale=1">',
        '<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; script-src \'unsafe-inline\'; style-src \'unsafe-inline\'; img-src data: blob: https: http:; media-src data: blob: https: http:; font-src data:; connect-src \'none\'; form-action \'none\'; base-uri \'none\'; frame-src \'none\'">',
        '<style>'.$customCode['css'].'</style>',
        '</head><body>',
        $customCode['html'],
        $customCode['javascript'] !== '' ? '<script>'.$customCode['javascript'].'</script>' : '',
        '<script>(()=>{const resize=()=>parent.postMessage({type:"website-page-custom-code-size",height:document.documentElement.scrollHeight},"*");addEventListener("load",resize);new ResizeObserver(resize).observe(document.documentElement);resize()})()</script>',
        '</body></html>',
    ]);
@endphp
<iframe
    class="website-public-custom-code"
    title="Isolated custom page code"
    referrerpolicy="no-referrer"
    sandbox="allow-scripts"
    srcdoc="{{ $customPageDocument }}"
    height="180"
    style="display:block;width:100%;min-height:180px;border:0;background:#fff"
></iframe>
