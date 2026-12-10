@extends ('layouts/admin')

<section class="f-admin">
    <h2>{!! __('Database backup title') !!}</h2>

    @if ($form = $p->formExport)
    <div class="f-fbox">
        @include ('layouts/form')
    </div>
    @endif

    @if ($form = $p->formImport)
    <div class="f-fbox">
        @include ('layouts/form')
    </div>
    @endif
</section>
