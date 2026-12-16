<?php

declare(strict_types=1);

namespace Intranet\Application\AlumnoFct;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Intranet\Application\Empresa\SaoCompanyDataUpdater;
use RuntimeException;
use Intranet\Entities\Alumno;
use Intranet\Entities\AlumnoFct;
use Intranet\Entities\Ciclo;
use Intranet\Entities\Colaboracion;
use Intranet\Entities\Empresa;
use Intranet\Entities\Fct;
use Intranet\Entities\Instructor;

/**
 * Importa estades FE ja llegides d'ITACA sense modificar el flux SAO llegat.
 *
 * Resol les fitxes locals i dona d'alta les absents quan l'origen aporta
 * les dades necessàries i reutilitza les FCT compatibles del mateix instructor
 * i col·laboració. La comprovació usa el mateix pla sense guardar-lo.
 */
final class ItacaFeImportService
{
    /** Pas de persistència actual, sense dades del registre. */
    public string $stage = 'resolucio_relacions';

    /**
     * Importa les estades que es poden relacionar de forma segura.
     *
     * @param array<string, ItacaFeCentreDecision> $confirmedCentres Destins mostrats i confirmats.
     */
    public function import(ItacaFctImportRecord $record, string $idProfesor, array $confirmedCentres = []): ItacaFeImportResult
    {
        return $this->process($record, $idProfesor, false, $confirmedCentres);
    }

    /**
     * Comprova les mateixes relacions que la importació, sense escriptures.
     *
     * @param array<string, string|ItacaFeCentreDecision> $selectedCentres Destins seleccionats o confirmats.
     */
    public function preview(ItacaFctImportRecord $record, array $selectedCentres = []): ItacaFeImportResult
    {
        return $this->process($record, '', true, $selectedCentres);
    }

    /** Resol les dependències locals abans de decidir si es persistix. */
    private function process(ItacaFctImportRecord $record, string $idProfesor, bool $preview, array $centres): ItacaFeImportResult
    {
        $this->stage = 'resolucio_relacions';
        $result = new ItacaFeImportResult();
        $alumne = Alumno::find($record->nia);
        $resolution = $record->localCycleId === null
            ? (new ItacaFeCycleResolver())->resolve($record->cicle)
            : ['cycle' => Ciclo::find($record->localCycleId), 'reason' => 'El cicle seleccionat ja no existix.'];
        $cicle = $resolution['cycle'];

        foreach ($record->estades as $estada) {
            $key = $record->identityKey($estada);
            $result->detalls[$key] = [
                'nia' => $record->nia,
                'cicle_local' => $cicle === null ? '' : '#'.$cicle->id.' '.$cicle->ciclo.' — '.$cicle->cliteral.' / '.$cicle->vliteral,
                'alumnat' => $alumne === null ? '' : trim(implode(' ', array_filter([
                    $alumne->getRawOriginal('nombre'), $alumne->getRawOriginal('apellido1'), $alumne->getRawOriginal('apellido2'),
                ]))),
                'empresa' => $estada->nomEmpresa ?? ($estada->empresa['nombre'] ?? ''),
                'cif' => $estada->companyDocument(), 'centre' => $estada->centreTreball,
                'centre_itaca' => $estada->centreTreball, 'id_centre' => null,
                'codi' => $estada->codiCentre, 'adreca' => $estada->centre['direccion'] ?? '',
                'localitat' => $estada->centre['localidad'] ?? '',
                'adreca_itaca' => $estada->centre['direccion'] ?? '',
                'localitat_itaca' => $estada->centre['localidad'] ?? '',
                'inici' => $estada->dataInici, 'fi' => $estada->dataFi, 'hores' => $estada->hores,
                'estat' => 'pendent', 'motiu' => '', 'criteri' => '', 'nom_anterior' => null,
                'decisio' => null, 'candidats' => [], 'altes_previstes' => [],
            ];
        }
        if ($alumne === null) {
            foreach ($record->estades as $estada) {
                $result->addPending("No s'ha trobat l'alumnat amb NIA {$record->nia}.");
                $result->detalls[$record->identityKey($estada)]['motiu'] = $result->avisos()[0];
            }

            return $result;
        }
        if ($cicle === null) {
            foreach ($record->estades as $estada) {
                $result->addPending($resolution['reason']);
            }

            foreach ($result->detalls as &$detail) {
                $detail['motiu'] = $result->avisos()[0];
            }
            unset($detail);
            return $result;
        }

        foreach ($record->estades as $estada) {
            $this->importPlacement($record, $estada, $alumne, $cicle, $idProfesor, $result, $preview, $centres[$record->identityKey($estada)] ?? null);
        }

        return $result;
    }

    /** Classifica una estada i només la guarda fora del mode de comprovació. */
    private function importPlacement(
        ItacaFctImportRecord $record,
        ItacaFePlacement $estada,
        Alumno $alumne,
        Ciclo $cicle,
        string $idProfesor,
        ItacaFeImportResult $result,
        bool $preview,
        string|ItacaFeCentreDecision|null $decision
    ): void {
        $key = $record->identityKey($estada);
        if (AlumnoFct::query()->where('itacaImportKey', $key)->exists()) {
            $this->describeExisting($key, $result);
            $result->existents++;

            return;
        }

        try {
            if ($preview) {
                $plan = $this->relations($estada, $cicle, $idProfesor, $decision);
                $this->describePlan($plan, $result);
                $this->describeDetail($plan, $key, $result);
                $result->importables++;

                return;
            }

            $plan = DB::transaction(function () use ($record, $estada, $alumne, $cicle, $idProfesor, $key, $decision): ?array {
                if (AlumnoFct::query()->where('itacaImportKey', $key)->exists()) {
                    return null;
                }
                $plan = $this->relations($estada, $cicle, $idProfesor, $decision);
                $empresa = $plan['empresa'];
                $centre = $plan['centre'];
                $instructor = $plan['instructor'];
                $colaboracio = $plan['colaboracio'];
                $updater = new SaoCompanyDataUpdater();

                $this->stage = 'guardar_empresa';
                if (!$empresa->exists) {
                    $empresa->creador = $idProfesor;
                    $empresa->save();
                } else {
                    $updater->fillMissingEmpresa($empresa, $estada->empresa, true);
                    if ($empresa->isDirty()) {
                        $empresa->save();
                    }
                }
                $this->stage = 'guardar_centre';
                if ($decision instanceof ItacaFeCentreDecision) {
                    $centre->nombre = $decision->name;
                }
                $centre->idEmpresa = $empresa->id;
                $centre->itacaCode = $estada->codiCentre ?? $centre->itacaCode;
                $updater->fillMissingCentro($centre, $estada->centre, true);
                if (!$centre->exists || $centre->isDirty()) {
                    $centre->save();
                }
                $this->stage = 'guardar_instructor';
                if (!$instructor->exists) {
                    // La clau de l'instructor és el NIF, mai l'ID retornat per l'INSERT.
                    $instructor->setIncrementing(false);
                    $instructor->save();
                }
                $this->stage = 'guardar_colaboracio';
                if (!$colaboracio->exists) {
                    $colaboracio->idCentro = $centre->id;
                    $colaboracio->save();
                }
                $this->stage = 'guardar_fct';
                $fct = $this->resolveFct($colaboracio, $instructor);
                $this->stage = 'guardar_estada';
                AlumnoFct::query()->create([
                    'idFct' => $fct->id,
                    'idAlumno' => $alumne->nia,
                    'idProfesor' => $idProfesor,
                    'desde' => $estada->dataInici,
                    'hasta' => $estada->dataFi,
                    'horas' => $estada->hores,
                    'autorizacion' => $record->autoritzacio,
                    'itacaImportKey' => $key,
                ]);

                $this->stage = 'activar_colaboracio';
                $colaboracio->estado = 2;
                if (blank($colaboracio->tutor)) {
                    $colaboracio->tutor = $idProfesor;
                }
                if ($colaboracio->isDirty()) {
                    $colaboracio->save();
                }

                $this->stage = 'confirmar_transaccio';
                return $plan;
            });
            $this->stage = 'descriure_resultat';
            if ($plan === null) {
                $this->describeExisting($key, $result);
                $result->existents++;
            } else {
                $this->describePlan($plan, $result);
                $this->describeDetail($plan, $key, $result);
                $result->detalls[$key]['estat'] = 'creada';
                $result->creades++;
                if ($decision instanceof ItacaFeCentreDecision) {
                    $decision->expected = ItacaFeCentreDecision::snapshot($plan['centre']);
                }
            }
        } catch (ItacaFeCentreCandidates $exception) {
            $result->detalls[$key]['candidats'] = $exception->candidates;
            $result->detalls[$key]['motiu'] = $exception->getMessage();
            $result->addPending($exception->getMessage());
        } catch (RuntimeException $exception) {
            // Només els conflictes de domini són pendents; errors SQL es propaguen.
            if (get_class($exception) !== RuntimeException::class) {
                throw $exception;
            }
            $result->detalls[$key]['motiu'] = $exception->getMessage();
            $result->addPending($exception->getMessage());
        }
    }

    /** Reutilitza la FCT compatible segons els mateixos criteris del SAO llegat. */
    private function resolveFct(Colaboracion $colaboracio, Instructor $instructor): Fct
    {
        $fct = Fct::where('idColaboracion', $colaboracio->id)
            ->where('idInstructor', $instructor->dni)
            ->where('correoInstructor', 0)
            ->where('asociacion', 4)
            ->where('erasmus', 0)
            ->orderBy('id')
            ->first();
        if ($fct !== null) {
            return $fct;
        }
        $fct = new Fct([
            'idColaboracion' => $colaboracio->id,
            'idInstructor' => $instructor->dni,
            'asociacion' => 4,
            'erasmus' => 0,
        ]);
        $fct->cotutor = $colaboracio->Propietario ? $colaboracio->tutor : null;
        $fct->save();
        return $fct;
    }

    /** Construeix models nous en memòria o reutilitza fitxes locals sense modificar-les. */
    private function relations(ItacaFePlacement $estada, Ciclo $cicle, string $idProfesor, string|ItacaFeCentreDecision|null $decision): array
    {
        if ($estada->cifFiscalEmpresa === null && preg_match('/^GVA\d+$/', $estada->companyDocument())) {
            throw new RuntimeException('Falta el CIF fiscal verificat de l’empresa amb identificador administratiu.');
        }
        $empresa = $this->byDocument(Empresa::class, 'cif', $estada->companyDocument());
        if ($empresa === null) {
            $this->requireFields($estada->empresa, ['nombre', 'direccion', 'localidad', 'telefono'], 'empresa');
            $empresa = new Empresa($estada->empresa + ['cif' => $estada->companyDocument()]);
        }

        $resolver = new ItacaFeCentreResolver();
        [$centre, $criteri] = $decision instanceof ItacaFeCentreDecision
            ? $resolver->confirmed($estada, $empresa, $decision)
            : $resolver->resolve($estada, $empresa, $decision);

        $instructor = $this->byDocument(Instructor::class, 'dni', $estada->nifInstructor);
        if ($instructor === null) {
            $this->requireFields($estada->instructor, ['name', 'surnames', 'email'], 'instructor');
            if (!filter_var($estada->instructor['email'], FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('El correu de l’instructor d’ITACA no és vàlid.');
            }
            $instructor = new Instructor($estada->instructor + [
                'dni' => ItacaFePlacement::document($estada->nifInstructor), 'departamento' => $cicle->ciclo,
            ]);
        }
        $colaboracio = $centre->exists
            ? Colaboracion::where('idCentro', $centre->id)->where('idCiclo', $cicle->id)->first()
            : null;
        $colaboracio ??= new Colaboracion([
            'idCentro' => $centre->id, 'idCiclo' => $cicle->id, 'tutor' => $idProfesor,
            'telefono' => $centre->telefono, 'email' => $centre->email,
        ]);

        return compact('empresa', 'centre', 'instructor', 'colaboracio', 'estada', 'cicle', 'criteri');
    }

    /** Afig destí, criteri i estat confirmable sense modificar el model local. */
    private function describeDetail(array $plan, string $key, ItacaFeImportResult $result): void
    {
        $centre = $plan['centre'];
        $placement = $plan['estada'];
        $detail = &$result->detalls[$key];
        $detail['estat'] = 'importable';
        $detail['altes_previstes'] = array_values(array_filter(['empresa', 'centre', 'instructor', 'colaboracio'],
            fn ($type) => !$plan[$type]->exists));
        $detail['empresa'] = $plan['empresa']->nombre ?? $detail['empresa'];
        $detail['centre'] = $centre->nombre;
        $detail['id_centre'] = $centre->exists ? (string) $centre->id : null;
        $detail['adreca'] = $centre->direccion ?? '';
        $detail['localitat'] = $centre->localidad ?? '';
        $detail['decisio_codi_local'] = $centre->itacaCode;
        $detail['criteri'] = $plan['criteri'];
        $detail['nom_anterior'] = $centre->exists && $centre->nombre !== $placement->centreTreball ? $centre->nombre : null;
        $detail['decisio'] = new ItacaFeCentreDecision(
            ItacaFeCentreDecision::snapshot($centre), $placement->companyDocument(),
            $placement->centreTreball, $placement->codiCentre, $plan['criteri']
        );
    }

    /** Mostra el destí real d'una estada existent, sense tornar a resoldre ni renomenar. */
    private function describeExisting(string $key, ItacaFeImportResult $result): void
    {
        $detail = &$result->detalls[$key];
        $detail['estat'] = 'existent';
        $existing = DB::table('alumno_fcts')->join('fcts', 'fcts.id', '=', 'alumno_fcts.idFct')
            ->join('colaboraciones', 'colaboraciones.id', '=', 'fcts.idColaboracion')
            ->join('centros', 'centros.id', '=', 'colaboraciones.idCentro')
            ->join('empresas', 'empresas.id', '=', 'centros.idEmpresa')
            ->where('alumno_fcts.itacaImportKey', $key)
            ->first(['centros.id', 'centros.nombre', 'empresas.nombre as empresa', 'empresas.cif']);
        $detail['centre'] = $existing->nombre ?? 'Destí local no disponible';
        $detail['id_centre'] = isset($existing) ? (string) $existing->id : null;
        $detail['empresa'] = $existing->empresa ?? $detail['empresa'];
        $detail['cif'] = $existing->cif ?? $detail['cif'];
    }

    /** Resol documents normalitzats i rebutja identitats locals duplicades. */
    private function byDocument(string $model, string $field, string $document): mixed
    {
        $normalized = ItacaFePlacement::document($document);
        $matches = $model::query()->get()->filter(
            fn ($entity) => ItacaFePlacement::document((string) $entity->{$field}) === $normalized
        );
        if ($matches->count() > 1) {
            throw new RuntimeException('Identificador fiscal ambigu en les fitxes locals.');
        }

        return $matches->first();
    }

    /** Comprova les dades mínimes abans de proposar una alta, sense inventar valors. */
    private function requireFields(array $data, array $fields, string $entity): void
    {
        foreach ($fields as $field) {
            if (!isset($data[$field]) || trim((string) $data[$field]) === '') {
                throw new RuntimeException("Falten dades per donar d’alta {$entity}: {$field}.");
            }
        }
    }

    /** Normalitza només per comparar noms i adreces, conservant els valors originals. */
    private function text(string $value): string
    {
        return Str::lower(Str::ascii(preg_replace('/\s+/u', ' ', trim($value)) ?? $value));
    }

    /** Anota fitxes úniques previstes o reutilitzades sense publicar-ne les dades. */
    private function describePlan(array $plan, ItacaFeImportResult $result): void
    {
        $estada = $plan['estada'];
        $companyKey = $estada->companyDocument();
        $centreKey = $companyKey.'|'.($estada->codiCentre ?? $this->text($estada->centreTreball));
        foreach (['empresa' => $companyKey, 'centre' => $centreKey,
            'instructor' => ItacaFePlacement::document($estada->nifInstructor),
            'colaboracio' => $centreKey.'|'.$plan['cicle']->id] as $type => $key) {
            if ($plan[$type]->wasRecentlyCreated || !$plan[$type]->exists) {
                $result->altes[$type][$key] = true;
            } else {
                $result->reutilitzacions[$type][$key] = true;
            }
        }
        if ($plan['centre']->exists && !$plan['centre']->wasRecentlyCreated
            && blank($plan['centre']->itacaCode) && $estada->codiCentre !== null) {
            $result->codisCentres[$centreKey] = true;
        }
    }
}
