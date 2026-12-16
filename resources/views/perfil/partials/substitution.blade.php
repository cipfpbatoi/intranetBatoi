@php($profesor = $formulario->getElemento())
@if ($profesor instanceof \Intranet\Entities\Profesor && trim((string) $profesor->sustituye_a) !== '')
    @can('removeSubstitution', $profesor)
        @if ($vinculat = $profesor->substituit)
            <div class="mt-3" data-remove-substitution>
                <div data-substitution-details>
                    <p>{{ __('perfil.substitutes_teacher') }} <strong>{{ $vinculat->fullName }}</strong></p>
                    <button type="button" class="btn btn-warning"
                            data-url="{{ route('profesor.substitution.destroy', $profesor->dni) }}"
                            data-token="{{ csrf_token() }}"
                            data-error="{{ __('perfil.substitution_error') }}">
                        {{ __('perfil.remove_substitution') }}
                    </button>
                </div>
                <p class="mt-2" role="status" aria-live="polite" data-substitution-status></p>
            </div>
        @endif
    @endcan
@endif
