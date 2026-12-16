@php($profesor = $formulario->getElemento())
@if ($profesor instanceof \Intranet\Entities\Profesor && trim((string) $profesor->sustituye_a) !== '')
    @can('removeSubstitution', $profesor)
        @if ($vinculat = $profesor->substituit)
            <div class="form-group">
                <div class="col-md-6 offset-md-3">
                    <p>{{ __('perfil.substitutes_teacher') }} <strong>{{ $vinculat->fullName }}</strong></p>
                    <label>
                        <input type="checkbox" name="remove_substitution" value="1"
                               @checked(old('remove_substitution') == '1')>
                        {{ __('perfil.remove_substitution') }}
                    </label>
                </div>
            </div>
        @endif
    @endcan
@endif
