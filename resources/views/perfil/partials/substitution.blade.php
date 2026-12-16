@php($profesor = $formulario->getElemento())
@if ($profesor instanceof \Intranet\Entities\Profesor && trim((string) $profesor->sustituye_a) !== '')
    @can('removeSubstitution', $profesor)
        <div class="mt-3" data-remove-substitution>
            <button type="button" class="btn btn-warning"
                    data-url="{{ route('profesor.substitution.destroy', $profesor->dni) }}"
                    data-token="{{ csrf_token() }}"
                    data-error="{{ __('perfil.substitution_error') }}">
                {{ __('perfil.remove_substitution') }}
            </button>
            <p class="mt-2" role="status" aria-live="polite" data-substitution-status></p>
        </div>
    @endcan
@endif
