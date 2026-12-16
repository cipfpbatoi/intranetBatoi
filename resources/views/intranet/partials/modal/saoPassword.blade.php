<!-- Modal Nou -->
<x-modal name="password" title='Password SAO' action="/externalAuth"
         message='Selecciona'>
    <label class="control-label" for="accion">Operació a realitzar:</label>
    <select class="form-control" name="accion" id="accion" data-itaca-url="{{ route('itaca.import.open') }}" data-itaca-password-label="{{ __('itaca.password', [], 'ca') }}" data-sao-password-label="{{ __('itaca.password_sao', [], 'ca') }}">
        @foreach (config('auxiliares.sao') as $key => $value)
            <option value="{{ $key }}">{{ $value }}</option>
        @endforeach
    </select>
    <br/>
    <div id="sao-password-fields">
    <label class="control-label" id="sao-password-label" for="sao-password">{{ __('itaca.password', [], 'ca') }}</label>
    <input type="password" id="sao-password" name="password" class="form-control" autocomplete="off" required/>
    @if(file_exists(storage_path('app/zip/'.authUser()->fileName.'.tmp')))
        <div id="decrypt-fields" hidden>
            <label class="control-label" for="sao-decrypt">Introduir Password Intranet:</label>
            <input type="password" id="sao-decrypt" name="decrypt" class="form-control"/>
            <label class="control-label" for="sao-cert">Introduir Password Certificat:</label>
            <input type="password" id="sao-cert" name="cert" class="form-control"/>
        </div>
    @endif
    </div>
    <p id="itaca-import-help" class="text-muted">{{ __('itaca.login_help', [], 'ca') }}</p>
    @if((new \Intranet\Policies\ItacaImportDraftPolicy())->canDelegate(authUser()))
        <a class="btn btn-outline-primary" href="{{ route('itaca.import.index') }}">{{ __('itaca.delegated_import', [], 'ca') }}</a>
    @endif
    <x-ui.errors />

</x-modal>
