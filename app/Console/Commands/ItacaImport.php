<?php

declare(strict_types=1);

namespace Intranet\Console\Commands;

use Facebook\WebDriver\Remote\RemoteWebDriver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Intranet\Application\AlumnoFct\ItacaFeImportResult;
use Intranet\Application\AlumnoFct\ItacaFeImportDraftService;
use Intranet\Application\AlumnoFct\ItacaFctImportRecord;
use Intranet\Application\AlumnoFct\ItacaFeImportService;
use Intranet\Application\AlumnoFct\ItacaFeImportPlan;
use Intranet\Entities\Profesor;
use Intranet\Sao\ItacaFeReader;
use Intranet\Services\Automation\ItacaSessionService;
use Throwable;
use Intranet\Application\AlumnoFct\ItacaFeCycleResolver;
use Intranet\Entities\Ciclo;

/** Importa localment les FE després d'una lectura completa i confirmada. */
class ItacaImport extends Command
{
    /** Ordre amb autenticació manual per Firefox VNC. */
    protected $signature = 'itaca:import {--manual : Completar el login en VNC}
        {--resume= : Reprendre un esborrany sense consultar ITACA}
        {--drafts : Llistar els esborranys del professor}
        {--delete-draft= : Eliminar un esborrany amb confirmació}';

    /** Descripció visible en l'ajuda d'Artisan. */
    protected $description = 'Importa les estades FE d’ITACA amb comprovació i confirmació prèvies';

    /** Valida l'entorn i la identitat abans de llegir i persistir les estades. */
    public function handle(ItacaSessionService $sessions, ItacaFeImportService $imports, ItacaFeImportDraftService $drafts): int
    {
        $actions = array_filter([$this->option('resume'), $this->option('drafts'), $this->option('delete-draft')]);
        if (count($actions) > 1) {
            $this->error('Tria només una opció: --resume, --drafts o --delete-draft.');
            return self::FAILURE;
        }
        $newReading = $actions === [];
        if ($newReading && !$this->option('manual')) {
            $this->error('Usa itaca:import --manual i completa l’accés en Firefox.');
            return self::FAILURE;
        }
        $columns = ['itaca_import_drafts' => 'payload'];
        if ($newReading || $this->option('resume')) {
            $columns += ['centros' => 'itacaCode', 'alumno_fcts' => 'itacaImportKey', 'itaca_cycle_mappings' => 'cycle_id'];
        }
        foreach ($columns as $table => $column) {
            if (!Schema::hasColumn($table, $column)) {
                $this->error('Falta l’esquema necessari: '.$table.'.'.$column.'. Aplica la migració corresponent abans d’importar.');
                return self::FAILURE;
            }
        }
        $dni = trim((string) $this->ask('DNI del professor que s’autentica'));
        $surname = $newReading ? trim((string) $this->ask('Cognom del tutor per cercar candidats')) : '';
        if ($dni === '' || ($newReading && $surname === '')) {
            $this->error('Cal indicar el DNI i el cognom.');
            return self::FAILURE;
        }
        // Es conserva la clau local encara que ITACA afija farciment al DNI.
        $teachers = Profesor::query()->select('dni')->get()->filter(
            fn (Profesor $teacher) => ItacaFeReader::document((string) $teacher->dni) === ItacaFeReader::document($dni)
        );
        if ($teachers->count() !== 1) {
            $this->error('El DNI no identifica un únic professor local. No s’ha importat cap dada.');
            return self::FAILURE;
        }
        $teacherId = (string) $teachers->first()->getKey();
        if ($this->option('drafts') || $this->option('delete-draft')) {
            return $this->manageDrafts($drafts, $teacherId);
        }
        if ($this->option('resume')) {
            try {
                $draft = $drafts->owned((string) $this->option('resume'), $teacherId);
                $records = $drafts->records($draft);
            } catch (Throwable) {
                $this->error('Esborrany no disponible o amb format no compatible per a este professor.');
                return self::FAILURE;
            }
            $this->info('Lectura recopilada el '.$draft->created_at->format('d/m/Y H:i').'. Es revalidaran les dades locals.');
            $cancelled = false;
            $reading = ['records' => $this->resumeCycles($records, $cancelled), 'warnings' => []];
            if ($cancelled) {
                $this->info('Represa cancel·lada. L’esborrany es conserva.');
                return self::SUCCESS;
            }
        } else {
            $this->info('Completa l’accés en '.config('itaca.vnc_url'));
            $reading = null;
            $stage = null;
            $cancelled = false;
            $browserLock = \Illuminate\Support\Facades\Cache::store(config('itaca.lock_store'))
                ->lock(\Intranet\Application\AlumnoFct\ItacaFeWebImportService::BROWSER_LOCK, 1920);
            if (!$browserLock->get()) {
                $this->error('El navegador ITACA està ocupat. Torna-ho a provar més tard.');
                return self::FAILURE;
            }
            try {
                $session = $sessions->diagnose($dni, '', function (): void {
                    $this->info('Esperant l’autenticació en Firefox.');
                }, true, 0, function (RemoteWebDriver $driver) use ($dni, $surname, &$reading, &$stage, &$cancelled): void {
                    $reader = app()->make(ItacaFeReader::class, ['driver' => $driver]);
                    try {
                        $reading = $reader->read($dni, $surname, function (string $name) use (&$cancelled): ?string {
                            return $this->chooseCycle($name, $cancelled);
                        });
                    } catch (Throwable $exception) {
                        if (!$cancelled) {
                            throw $exception;
                        }
                    } finally {
                        $stage = $reader->stage();
                    }
                });
            } finally {
                $browserLock->release();
            }
            if ($cancelled) {
                $this->info('Importació cancel·lada. No s’ha importat cap dada.');
                return self::SUCCESS;
            }
            if ($session['status'] !== 'ok' || $reading === null || $reading['warnings'] !== []) {
                foreach ($reading['warnings'] ?? [] as $warning) {
                    $this->warn($warning);
                }
                $this->error('Lectura incompleta. No s’ha importat cap dada. Pas: '.($stage ?? ($session['code'] ?? 'reading_failed')));
                return self::FAILURE;
            }
            $this->info('Formacions omeses per cicle: '.($reading['omitted'] ?? 0).'.');
            try {
                $draft = $drafts->create($teacherId, $reading['records']);
            } catch (Throwable) {
                $this->error('No s’ha pogut guardar l’esborrany. No s’ha importat cap dada.');
                return self::FAILURE;
            }
        }
        $this->info('Esborrany guardat: '.$draft->id);
        $this->info('Per reprendre: ./vendor/bin/sail artisan itaca:import --resume='.$draft->id);
        $plan = new ItacaFeImportPlan($imports);
        $plan->prepare($reading['records'], fn (array $detail) => $this->chooseCentre($detail));
        try {
            $drafts->prepared($draft, $plan);
        } catch (Throwable) {
            $this->error('No s’ha pogut actualitzar l’esborrany. Es conserva la lectura; no s’ha importat cap dada.');
            return self::FAILURE;
        }
        $totals = $plan->totals();
        $ready = $totals['importable'];
        $existing = $totals['existent'];
        $pending = $totals['pendent'];
        $this->showPlan($plan);
        $warnings = array_values(array_unique(array_filter(array_map(
            fn ($entry) => $entry['detail']['estat'] === 'pendent' ? $entry['detail']['motiu'] : null,
            $plan->entries
        ))));
        $this->info("Estades importables: {$ready}. Existents: {$existing}. Pendents: {$pending}.");
        foreach ($warnings as $warning) {
            $this->warn($warning);
        }
        if ($ready === 0) {
            $this->info('No hi ha estades noves importables. No s’ha importat cap dada.');
            return self::SUCCESS;
        }
        $this->info('Cada estada requerix confirmació. Aturar conserva les estades ja guardades.');
        $result = $plan->import($teacherId, fn (array $detail) => $this->confirmPlacement($detail),
            fn (string $key, string $state) => $drafts->progress($draft, $key, $state));
        foreach (array_unique(array_diff($result->avisos(), $warnings)) as $warning) {
            $this->warn($warning);
        }
        if ($result->error !== null) {
            $reference = (string) Str::uuid();
            $exception = $result->error;
            $trace = array_map(fn (array $frame) => array_intersect_key($frame, array_flip([
                'file', 'line', 'class', 'type', 'function',
            ])), $exception->getTrace());
            Log::error('Error tècnic en la importació ITACA', [
                'reference' => $reference, 'stage' => $result->errorStage,
                'class' => get_class($exception), 'code' => $exception->getCode(),
                'file' => $exception->getFile(), 'line' => $exception->getLine(), 'trace' => $trace,
            ]);
            $this->error('Importació interrompuda. Referència: '.$reference.'. Error: '.get_class($exception).'. Pas: '.$result->errorStage.'.');
        } elseif ($result->aturada) {
            $this->info('Importació aturada. Es conserven les estades ja guardades.');
        }
        $this->showResult($result);
        if ($result->error !== null) {
            return self::FAILURE;
        }
        return self::SUCCESS;
    }

    /** Llista metadades o elimina només l'esborrany del professor identificat. */
    private function manageDrafts(ItacaFeImportDraftService $drafts, string $teacherId): int
    {
        try {
            if ($this->option('drafts')) {
                $this->table(['ID', 'Data de lectura', 'Estades', 'Importades / existents', 'Omeses', 'Pendents'], $drafts->summaries($teacherId));
                return self::SUCCESS;
            }
            $draft = $drafts->owned((string) $this->option('delete-draft'), $teacherId);
            if ($this->confirm('Vols eliminar este esborrany? Les estades importades es conserven.', false)) {
                $drafts->delete($draft);
                $this->info('Esborrany eliminat.');
            } else {
                $this->info('Eliminació cancel·lada. Es conserva l’esborrany.');
            }
            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('No s’ha pogut consultar o eliminar l’esborrany per a este professor.');
            return self::FAILURE;
        }
    }

    /** Revalida el cicle proposat; les decisions de centre es reconstruïxen sempre. */
    private function resumeCycles(array $records, bool &$cancelled): array
    {
        $choices = $accepted = [];
        foreach ($records as $record) {
            $key = ItacaFeCycleResolver::key($record->cicle).'|'.$record->localCycleId;
            if (!array_key_exists($key, $choices)) {
                $resolution = (new ItacaFeCycleResolver())->resolve($record->cicle);
                $proposed = $record->localCycleId === null ? null : Ciclo::find($record->localCycleId);
                $current = $resolution['cycle'];
                $conflict = $proposed !== null && (($current !== null && (string) $current->id !== (string) $proposed->id)
                    || ($resolution['mapping'] !== null && $current === null));
                if ($proposed !== null && !$conflict) {
                    $choices[$key] = (string) $proposed->id;
                } else {
                    try {
                        $choices[$key] = $this->chooseCycle($record->cicle, $cancelled, $conflict ? $record->localCycleId : null);
                    } catch (Throwable $exception) {
                        if (!$cancelled) {
                            throw $exception;
                        }
                        return [];
                    }
                }
            }
            if ($choices[$key] !== null) {
                $accepted[] = $record->withLocalCycle($choices[$key]);
            }
        }
        return $accepted;
    }

    /** Mostra el resultat conegut, incloses omissions i estades encara no processades. */
    private function showResult(ItacaFeImportResult $result): void
    {
        $this->info("Estades creades: {$result->creades}. Existents: {$result->existents}. Pendents: {$result->pendents}.");
        $this->info("Omeses manualment: {$result->omeses}. No processades: {$result->noProcessades}. Resultat desconegut: {$result->desconegudes}.");
    }

    /** Presenta l'origen, el destí i les altes abans d'autoritzar una única transacció. */
    private function confirmPlacement(array $detail): string
    {
        $this->table(['Dada', 'Valor'], [
            ['Alumnat', $detail['alumnat'].' (NIA '.$detail['nia'].')'],
            ['Cicle local', $detail['cicle_local']],
            ['Empresa / CIF', $detail['empresa'].' ('.$detail['cif'].')'],
            ['Centre d’ITACA', $detail['centre_itaca']],
            ['Centre local de destí', $detail['id_centre'] === null ? 'Centre nou' : '#'.$detail['id_centre'].' '.$detail['centre']],
            ['Inici / Fi', $detail['inici'].' / '.$detail['fi']], ['Hores', $detail['hores']],
        ]);
        foreach ($detail['altes_previstes'] as $type) {
            $this->info('Alta prevista: '.$type);
        }
        if ($detail['nom_anterior'] !== null) {
            $this->warn('Canvi de nom: '.$detail['nom_anterior'].' → '.$detail['centre_itaca']);
        }
        $choice = $this->choice('Què vols fer amb esta estada?', ['Ometre', 'Importar', 'Aturar el lot'], 0);
        return ['Importar' => 'importar', 'Aturar el lot' => 'aturar'][$choice] ?? 'ometre';
    }

    /** Resol una denominació abans dels detalls i només guarda amb confirmació explícita. */
    private function chooseCycle(string $name, bool &$cancelled, ?string $previous = null): ?string
    {
        $resolver = new ItacaFeCycleResolver();
        $resolution = $resolver->resolve($name);
        if ($resolution['cycle'] !== null && $previous === null) {
            return (string) $resolution['cycle']->id;
        }
        $this->warn($previous === null ? $resolution['reason'] : 'El cicle proposat #'.$previous.' contradiu la correspondència actual; cal tornar a triar-lo.');
        $this->info('Cicle d’ITACA: '.$name);
        $options = ['Ometre este cicle', 'Cancel·lar la lectura'];
        $ids = [];
        foreach (Ciclo::query()->orderBy('ciclo')->get() as $cycle) {
            $label = '#'.$cycle->id.' | '.$cycle->ciclo.' | '.$cycle->cliteral.' / '.$cycle->vliteral.' | '.$cycle->normativa;
            $options[] = $label;
            $ids[$label] = (string) $cycle->id;
        }
        $choice = $this->choice('Quin cicle local correspon al cicle d’ITACA?', $options, 0);
        if ($choice === 'Cancel·lar la lectura') {
            $cancelled = true;
            throw new \RuntimeException('Lectura cancel·lada per l’usuari.');
        }
        if (!isset($ids[$choice])) {
            return null;
        }
        $mapping = $resolution['mapping'];
        if ($mapping !== null) {
            $this->warn('Equivalència anterior: #'.$mapping->cycle_id.' → nova selecció: '.$choice);
        }
        $this->info('L’equivalència serà compartida i es conservarà encara que cancel·les la importació.');
        if ($this->confirm('Vols guardar esta equivalència per a futures importacions?', false)) {
            $resolver->remember($name, $ids[$choice]);
        }
        return $ids[$choice];
    }

    /** Mostra candidats de la mateixa empresa; deixar pendent és l'opció predeterminada. */
    private function chooseCentre(array $detail): ?string
    {
        $this->info('Centre d’ITACA: '.$detail['centre_itaca'].' — '.$detail['empresa'].' ('.$detail['cif'].')');
        $missing = fn ($value) => blank($value) ? 'No informat' : $value;
        $this->table(['Origen', 'Nom', 'Codi ITACA', 'Empresa / CIF', 'Adreça', 'Localitat'], [[
            'ITACA', $detail['centre_itaca'], $missing($detail['codi']),
            $missing($detail['empresa']).' ('.$detail['cif'].')', $missing($detail['adreca']), $missing($detail['localitat']),
        ]]);
        $this->table(['ID', 'Centre existent', 'Codi ITACA', 'Adreça', 'Localitat', 'Criteri'], array_map(
            fn ($candidate) => [$candidate['id'], $candidate['nom'], $missing($candidate['codi']), $missing($candidate['adreca']), $missing($candidate['localitat']), $candidate['motiu']],
            $detail['candidats']
        ));
        $options = ['Deixar pendent'];
        $ids = [];
        foreach ($detail['candidats'] as $candidate) {
            $label = '#'.$candidate['id'].' '.$candidate['nom'];
            $options[] = $label;
            $ids[$label] = $candidate['id'];
        }
        $choice = $this->choice('Quin centre existent correspon al centre d’ITACA?', $options, 0);
        return $ids[$choice] ?? null;
    }

    /** Presenta totes les estades i les altes/canvis de nom abans de les confirmacions individuals. */
    private function showPlan(ItacaFeImportPlan $plan): void
    {
        $rows = $new = $reused = $renames = [];
        foreach ($plan->entries as $entry) {
            $detail = $entry['detail'];
            $destination = $detail['id_centre'] === null ? $detail['centre'] : '#'.$detail['id_centre'].' '.$detail['centre'];
            $rows[] = [$detail['alumnat'], $detail['nia'], $detail['empresa'].' ('.$detail['cif'].')',
                $destination, $detail['inici'], $detail['fi'], $detail['hores'],
                $detail['estat'].($detail['motiu'] === '' ? '' : ': '.$detail['motiu'])];
            if ($detail['estat'] !== 'importable') {
                continue;
            }
            $identity = $detail['cif'].'|'.($detail['codi'] ?? $detail['centre_itaca']);
            if ($detail['id_centre'] === null) {
                $new[$identity] = [$detail['empresa'], $detail['cif'], $detail['centre_itaca'],
                    $detail['codi'], $detail['adreca'], $detail['localitat']];
            } else {
                $reused[$detail['id_centre']] = [$detail['id_centre'], $detail['centre'], $detail['criteri']];
                if ($detail['nom_anterior'] !== null) {
                    $renames[$detail['id_centre']] = [$detail['id_centre'], $detail['nom_anterior'],
                        $detail['centre_itaca'], $detail['criteri']];
                }
            }
        }
        $this->info('Estades previstes');
        $this->table(['Alumnat', 'NIA', 'Empresa / CIF', 'Centre de destí', 'Inici', 'Fi', 'Hores', 'Resultat'], $rows);
        $this->info('Centres nous: '.count($new));
        if ($new !== []) {
            $this->table(['Empresa', 'CIF', 'Centre nou', 'Codi ITACA', 'Adreça', 'Localitat'], array_values($new));
        }
        if ($reused !== []) {
            $this->info('Centres reutilitzats');
            $this->table(['ID', 'Nom actual', 'Criteri'], array_values($reused));
        }
        if ($renames !== []) {
            $this->info('Canvis de nom que s’aplicaran en confirmar');
            $this->table(['ID', 'Nom anterior', 'Nom d’ITACA', 'Criteri'], array_values($renames));
        }
    }

}
