@extends ('layouts/admin')
      <section class="f-admin">
        <h2>{!! __('Database backup title') !!}</h2>
@if ($form = $p->formExport)
        <div class="f-fdiv">
    @include ('layouts/form')
        </div>
@endif
      </section>
      <section class="f-admin">
        <h2>{!! __('Database restore title') !!}</h2>
@if ($form = $p->formImport)
        <div class="f-fdiv">
    @include ('layouts/form')
        </div>
@endif
      </section>
