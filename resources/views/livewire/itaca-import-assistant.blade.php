<div @if($run && in_array($run->status, ['queued','login','reading','cycle'])) wire:poll.2s="refreshStatus" @endif>
    @php($t = fn($key) => __('itaca.'.$key, [], 'ca'))
    <form method="POST" action="{{ route('itaca.import.open') }}" class="mb-3">
        @csrf
        <input type="hidden" name="accion" value="importa">
        @if($canDelegate)
            <label class="form-label" for="itaca-target">{{ $t('target_dni') }}</label>
            <input type="text" name="target_teacher_id" id="itaca-target" class="form-control mb-2" maxlength="10" wire:model.live.debounce.300ms="targetTeacherId">
            <p class="small text-muted">{{ $t('target_help') }}</p>
            @if($previewTarget)
                <div wire:key="target-{{ $previewTarget->dni }}">
                    <p>{{ $t('target') }}: <strong>{{ $previewTarget->fullName ?: $previewTarget->dni }}</strong></p>
                    <label class="d-block mb-2"><input type="checkbox" name="confirm_target" value="1"> {{ $t('confirm_target') }}</label>
                </div>
            @endif
        @endif
        <label class="form-label" for="itaca-password">{{ $t('password') }}</label>
        <input type="password" name="password" id="itaca-password" class="form-control mb-2" autocomplete="off" required>
        <p class="small text-muted">{{ $t('login_help') }}</p>
        <div class="d-flex gap-2">
            <button type="submit" class="btn btn-primary">{{ $t('start') }}</button>
            <a href="{{ route('alumnofct.index') }}" class="btn btn-secondary">{{ $t('back') }}</a>
        </div>
    </form>
    @foreach($errors->all() as $error)
        <div class="alert alert-danger" role="alert">{{ $error }}</div>
    @endforeach
    @if($run)
        <p>{{ $t('target') }}: <strong>{{ $target->fullName ?: $target->dni }}</strong></p>
        <div class="alert alert-info" role="status">{{ $t('status.'.$run->status) }}</div>
        @if($run->status === 'awaiting_tutor' && $run->stage === 'notification_pending')
            <p class="text-warning">{{ $t('notification_pending') }}</p>
            <button type="button" class="btn btn-primary" wire:click="notifyTutor" wire:loading.attr="disabled">{{ $t('retry_notification') }}</button>
        @endif
        @if(in_array($run->status, ['queued','login','reading','cycle']))
            <p>{{ $t('login') }}</p>
            <button type="button" class="btn btn-outline-danger" wire:click="cancel" wire:loading.attr="disabled">{{ $t('cancel') }}</button>
        @endif
        @if($run->error_reference)
            @if(in_array($run->stage, ['authentication_form_still_visible', 'authentication_screen_unrecognized', 'credentials_expired', 'authentication_rejected', 'authentication_additional_verification', 'authentication_timeout', 'authentication_form_missing', 'selenium_unavailable', 'navigation_failed'], true))
                <p class="text-danger">{{ $t('errors.'.$run->stage) }}</p>
            @endif
            <p class="text-danger">{{ $t('reference') }}: {{ $run->error_reference }}</p>
        @endif
        @if($question && ($canReview || $run->status === 'cycle') && in_array($run->status, ['ready','cycle']))
            <div class="card my-3" wire:key="question-{{ $token }}">
                <div class="card-body">
                    <h2 class="h5">{{ $t('cycle') }}</h2>
                    <p><strong>ITACA:</strong> {{ $question['name'] }}</p>
                    @if($question['previous_cycle_id'] ?? null)<p class="text-warning">{{ __('itaca.previous_cycle', ['id' => $question['previous_cycle_id']], 'ca') }}</p>@endif
                    <select class="form-select mb-2" wire:model="cycleId" aria-label="{{ $t('local_cycle') }}">
                        <option value="">{{ $t('skip_cycle') }}</option>
                        @foreach($cycleOptions as $cycle)
                            <option value="{{ $cycle->id }}">#{{ $cycle->id }} · {{ $cycle->ciclo }} · {{ $cycle->cliteral }} / {{ $cycle->vliteral }} · {{ $cycle->normativa }}</option>
                        @endforeach
                    </select>
                    <label class="d-block"><input type="checkbox" wire:model="remember"> {{ $t('remember') }}</label>
                    <p class="small text-muted">{{ $t('remember_help') }}</p>
                    <button type="button" class="btn btn-primary" wire:click="answerCycle" wire:loading.attr="disabled">{{ $t('answer') }}</button>
                </div>
            </div>
        @endif
        @if(!empty($review['states']))
            @php($counts = array_count_values($review['states']))
            <div class="d-flex gap-3 flex-wrap my-3" role="status">
                @foreach($counts as $state => $count)<span><strong>{{ $t('states.'.$state) }}:</strong> {{ $count }}</span>@endforeach
            </div>
        @endif
        @if($canReview && $run->status === 'ready' && !$question)
            <p>{{ $t('stop_help') }}</p>
            @foreach($entries as $key => $detail)
                @php($state = $review['states'][$key] ?? 'pendent')
                <article class="card mb-3" wire:key="entry-{{ $key }}-{{ $token }}">
                    <div class="card-body">
                        <h2 class="h5">{{ $detail['alumnat'] }} · NIA {{ $detail['nia'] }} <small class="text-muted">{{ $t('states.'.$state) }}</small></h2>
                        <p>{{ $detail['cicle_local'] }}<br>{{ $detail['empresa'] }} ({{ $detail['cif'] }})<br>
                            {{ $detail['inici'] }} → {{ $detail['fi'] }} · {{ $detail['hores'] }} {{ $t('hours') }}</p>
                        <div class="table-responsive">
                            <table class="table table-sm">
                                <thead><tr><th>{{ $t('origin') }}</th><th>{{ $t('centre') }}</th><th>Codi ITACA</th><th>{{ $t('address') }}</th><th>{{ $t('town') }}</th></tr></thead>
                                <tbody><tr><td>ITACA</td><td>{{ $detail['centre_itaca'] }}</td><td>{{ $detail['codi'] ?: $t('not_informed') }}</td><td>{{ $detail['adreca_itaca'] ?? $detail['adreca'] ?: $t('not_informed') }}</td><td>{{ $detail['localitat_itaca'] ?? $detail['localitat'] ?: $t('not_informed') }}</td></tr>
                                    @if($detail['id_centre'])<tr><td>Intranet #{{ $detail['id_centre'] }}</td><td>{{ $detail['centre'] }}</td><td>{{ $detail['decisio_codi_local'] ?? $t('not_informed') }}</td><td>{{ $detail['adreca'] ?: $t('not_informed') }}</td><td>{{ $detail['localitat'] ?: $t('not_informed') }}</td></tr>@endif
                                </tbody>
                            </table>
                        </div>
                        @if($detail['nom_anterior'])<p class="text-warning">{{ $t('rename') }}: {{ $detail['nom_anterior'] }} → {{ $detail['centre_itaca'] }}</p>@endif
                        @foreach($detail['altes_previstes'] as $type)<span class="badge bg-info text-dark me-1">{{ $t('new_record') }}: {{ $type }}</span>@endforeach
                        @if($state === 'centre_pendent')
                            <p>{{ $t('pending_centre') }}</p>
                            <table class="table table-sm"><thead><tr><th>ID</th><th>{{ $t('local_centre') }}</th><th>Codi ITACA</th><th>{{ $t('address') }}</th><th>{{ $t('town') }}</th><th>{{ $t('criterion') }}</th></tr></thead><tbody>
                            @foreach($detail['candidats'] as $candidate)
                                <tr><td>{{ $candidate['id'] }}</td><td>{{ $candidate['nom'] }}</td><td>{{ $candidate['codi'] ?: $t('not_informed') }}</td><td>{{ $candidate['adreca'] ?: $t('not_informed') }}</td><td>{{ $candidate['localitat'] ?: $t('not_informed') }}</td><td>{{ $candidate['motiu'] }}</td></tr>
                            @endforeach
                            </tbody></table>
                            <select class="form-select mb-2" wire:model="centreId" aria-label="{{ $t('local_centre') }}">
                                <option value="">{{ $t('no_centre') }}</option>
                                @foreach($detail['candidats'] as $candidate)<option value="{{ $candidate['id'] }}">#{{ $candidate['id'] }} {{ $candidate['nom'] }}</option>@endforeach
                            </select>
                            <button type="button" class="btn btn-primary" wire:click="chooseCentre('{{ $key }}')" wire:loading.attr="disabled">{{ $t('choose_centre') }}</button>
                        @elseif($state === 'per_confirmar')
                            <div class="d-flex gap-2 mt-2">
                                <button type="button" class="btn btn-success" wire:click="decide('{{ $key }}', 'importar')" wire:loading.attr="disabled">{{ $t('import') }}</button>
                                <button type="button" class="btn btn-outline-secondary" wire:click="decide('{{ $key }}', 'ometre')" wire:loading.attr="disabled">{{ $t('skip') }}</button>
                                <button type="button" class="btn btn-outline-danger" wire:click="decide('{{ $key }}', 'aturar')" wire:loading.attr="disabled">{{ $t('stop') }}</button>
                            </div>
                        @endif
                        @if($state === 'pendent')<p class="text-warning mt-2">{{ $review['messages'][$key] ?? $detail['motiu'] }}</p>@endif
                    </div>
                </article>
            @endforeach
        @endif
    @endif
    <h2 class="h4 mt-4">{{ $t('drafts') }}</h2>
    @if($deleteId)
        <div class="alert alert-warning">{{ $t('delete_question') }}
            <button type="button" class="btn btn-danger" wire:click="deleteDraft" wire:loading.attr="disabled">{{ $t('delete') }}</button>
            <button type="button" class="btn btn-secondary" wire:click="keepDraft">{{ $t('keep') }}</button>
        </div>
    @endif
    <table class="table table-sm"><thead><tr><th>ID</th><th>{{ $t('read_at') }}</th><th>{{ $t('placements') }}</th><th>{{ $t('imported_existing') }}</th><th>{{ $t('skipped') }}</th><th>{{ $t('pending') }}</th><th>{{ $t('target') }}</th><th>{{ $t('actions') }}</th></tr></thead><tbody>
        @foreach($drafts as $draft)
            <tr wire:key="draft-{{ $draft[0] }}">@foreach($draft as $value)<td>{{ $value }}</td>@endforeach
                <td>@can('confirm', $metadata[$draft[0]])
                    <button type="button" class="btn btn-sm btn-primary" wire:click="resume('{{ $draft[0] }}')" wire:loading.attr="disabled">{{ $t('resume') }}</button>
                    <button type="button" class="btn btn-sm btn-outline-danger" wire:click="askDelete('{{ $draft[0] }}')" wire:loading.attr="disabled">{{ $t('delete') }}</button>
                @else
                    {{ $t('status.awaiting_tutor') }}
                @endcan</td>
            </tr>
        @endforeach
    </tbody></table>
    @if($drafts === [])<p class="text-muted">{{ $t('empty') }}</p>@endif
</div>
