<?php

declare(strict_types=1);

namespace Intranet\Application\AlumnoFct;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Intranet\Entities\Centro;
use Intranet\Entities\Empresa;
use RuntimeException;

/** Resol centres dins de l'empresa sense confondre instructor compartit amb identitat. */
final class ItacaFeCentreResolver
{
    /** Retorna el centre i el criteri; els candidats requerixen una selecció explícita. */
    public function resolve(ItacaFePlacement $placement, Empresa $company, ?string $selected = null, array $ownLinkedCentreIds = [], bool $lock = false): array
    {
        $centres = $company->exists
            ? Centro::where('idEmpresa', $company->id)->when($lock, fn ($query) => $query->lockForUpdate())->get()
            : collect();
        $byCode = $placement->codiCentre === null ? collect() : $centres->filter(
            fn (Centro $centre) => (string) $centre->itacaCode === $placement->codiCentre
        );
        if ($byCode->count() > 1) {
            throw new RuntimeException('Codi ITACA de centre ambigu dins de l’empresa.');
        }
        $centre = $byCode->first();
        $reason = 'Codi ITACA';
        if ($centre === null) {
            $names = $centres->filter(fn (Centro $candidate) => self::text((string) $candidate->nombre) === self::text($placement->centreTreball));
            $address = self::text($placement->centre['direccion'] ?? '');
            $addresses = $address === '' ? collect() : $centres->filter(
                fn (Centro $candidate) => self::text((string) $candidate->direccion) !== ''
                    && self::text((string) $candidate->direccion) === $address
            );
            $matches = $names->merge($addresses)->unique('id');
            if ($matches->count() > 1) {
                throw new RuntimeException('Nom o adreça del centre coincidixen amb diversos centres de l’empresa.');
            }
            $centre = $matches->first();
            $reason = $names->isNotEmpty() ? 'Nom' : 'Adreça';
        }
        if ($centre !== null) {
            if ($selected !== null && (string) $centre->id !== $selected) {
                throw new RuntimeException('El centre seleccionat contradiu la correspondència actual.');
            }
            $this->compatible($centre, $placement);
            return [$centre, $reason];
        }
        $candidates = $this->candidates($placement, $centres->all(), $ownLinkedCentreIds, $lock);
        if ($selected !== null) {
            if (!in_array($selected, array_column($candidates, 'id'), true)) {
                throw new RuntimeException('El centre seleccionat ja no és un candidat compatible de l’empresa.');
            }
            $centre = $centres->first(fn (Centro $candidate) => (string) $candidate->id === $selected);
            $this->compatible($centre, $placement);
            return [$centre, 'Instructor i selecció manual'];
        }
        if ($candidates !== []) {
            throw new ItacaFeCentreCandidates($candidates);
        }
        foreach (['direccion', 'localidad'] as $field) {
            if (trim($placement->centre[$field] ?? '') === '') {
                throw new RuntimeException('Falten dades per donar d’alta centre: '.$field.'.');
            }
        }
        if ($placement->codiCentre === null) {
            throw new RuntimeException('Falta el codi estable ITACA per donar d’alta el centre.');
        }
        return [new Centro($placement->centre + [
            'nombre' => $placement->centreTreball, 'idEmpresa' => $company->id,
            'itacaCode' => $placement->codiCentre,
        ]), 'Centre nou'];
    }

    /** Revalida el criteri i el destí exacte confirmats sense redireccions silencioses. */
    public function confirmed(ItacaFePlacement $placement, Empresa $company, ItacaFeCentreDecision $decision): array
    {
        $id = $decision->expected['id'];
        if ($id !== null) {
            $locked = Centro::where('idEmpresa', $company->id)->whereKey($id)->lockForUpdate()->first();
            if ($locked === null) {
                throw new RuntimeException('El centre confirmat ja no pertany a l’empresa o no existix.');
            }
            $decision->validate($locked, $placement);
        }
        $selected = $decision->reason === 'Instructor i selecció manual' ? $id : null;
        [$centre] = $this->resolve($placement, $company, $selected,
            $decision->ownInstructorLinks[ItacaFePlacement::document($placement->nifInstructor)] ?? [], true);
        $decision->validate($centre, $placement);
        return [$locked ?? $centre, $decision->reason];
    }

    /** Recull candidats per NIF des dels vincles directes i les FCT existents. */
    private function candidates(ItacaFePlacement $placement, array $centres, array $ownLinkedCentreIds, bool $lock): array
    {
        if ($centres === []) {
            return [];
        }
        $ids = array_map(fn (Centro $centre) => $centre->id, $centres);
        $links = DB::table('centros_instructores')->whereIn('idCentro', $ids)
            ->when($lock, fn ($query) => $query->lockForUpdate())->get(['idCentro', 'idInstructor']);
        $historic = DB::table('fcts')->join('colaboraciones', 'colaboraciones.id', '=', 'fcts.idColaboracion')
            ->whereIn('colaboraciones.idCentro', $ids)
            ->when($lock, fn ($query) => $query->lockForUpdate())->get(['colaboraciones.idCentro', 'fcts.idInstructor']);
        $linked = $links->concat($historic)->filter(
            fn ($link) => ItacaFePlacement::document((string) $link->idInstructor) === ItacaFePlacement::document($placement->nifInstructor)
        )->pluck('idCentro')->map(fn ($id) => (string) $id)->all();
        $result = [];
        $incompatible = false;
        foreach ($centres as $centre) {
            if (in_array((string) $centre->id, $ownLinkedCentreIds, true) || !in_array((string) $centre->id, $linked, true)) {
                continue;
            }
            if (filled($centre->itacaCode) && $placement->codiCentre !== null
                && (string) $centre->itacaCode !== $placement->codiCentre) {
                $incompatible = true;
                continue;
            }
            $result[] = ['id' => (string) $centre->id, 'nom' => $centre->nombre, 'codi' => $centre->itacaCode,
                'adreca' => $centre->direccion, 'localitat' => $centre->localidad,
                'motiu' => 'Instructor vinculat al centre'];
        }
        if ($result === [] && $incompatible) {
            throw new RuntimeException('Els centres vinculats a l’instructor ja tenen un altre codi ITACA.');
        }
        return $result;
    }

    /** Un codi diferent no es pot sobreescriure, encara que coincidisca l'instructor. */
    private function compatible(Centro $centre, ItacaFePlacement $placement): void
    {
        if (filled($centre->itacaCode) && $placement->codiCentre !== null
            && (string) $centre->itacaCode !== $placement->codiCentre) {
            throw new RuntimeException('El centre local ja té un altre codi ITACA.');
        }
    }

    /** Comparació sense accents ni diferències de caixa i espais. */
    public static function text(string $value): string
    {
        return Str::lower(Str::ascii(preg_replace('/\s+/u', ' ', trim($value)) ?? $value));
    }
}
