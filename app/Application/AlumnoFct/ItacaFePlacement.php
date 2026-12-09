<?php

declare(strict_types=1);

namespace Intranet\Application\AlumnoFct;

use InvalidArgumentException;
use DateTimeImmutable;
use Illuminate\Support\Str;

/** Dades d'una estada empresa-centre-instructor dins d'una FE d'ITACA. */
final class ItacaFePlacement
{
    /**
     * @param array<string, string> $empresa
     * @param array<string, string> $centre
     * @param array<string, string> $instructor
     */
    private function __construct(
        public readonly string $cifEmpresa,
        public readonly string $centreTreball,
        public readonly string $nifInstructor,
        public readonly string $dataInici,
        public readonly string $dataFi,
        public readonly int $hores,
        public readonly ?string $codiCentre,
        public readonly array $empresa,
        public readonly array $centre,
        public readonly array $instructor,
        public readonly ?string $nomEmpresa,
        public readonly ?string $cifFiscalEmpresa,
    ) {
    }

    /** @param array<string, mixed> $source */
    public static function fromItaca(array $source): self
    {
        $inici = self::date($source, 'data_inici');
        $fi = self::date($source, 'data_fi');
        $hores = self::required($source, 'hores');
        $hores = preg_replace('/[.]0+$/', '', $hores) ?? $hores;
        if ($fi < $inici || !ctype_digit($hores) || (int) $hores <= 0) {
            throw new InvalidArgumentException('Dates o hores del període no vàlides.');
        }
        return new self(
            self::required($source, 'cif_empresa'),
            self::required($source, 'centre_treball'),
            self::required($source, 'nif_instructor'),
            $inici,
            $fi,
            (int) $hores,
            self::optional($source, 'codi_centre'),
            self::details($source, 'empresa', ['nombre', 'direccion', 'localidad', 'telefono', 'email']),
            self::details($source, 'centre', ['direccion', 'localidad', 'telefono', 'email', 'codiPostal']),
            self::details($source, 'instructor', ['name', 'surnames', 'telefono', 'email']),
            self::optional($source, 'nom_empresa'),
            null,
        );
    }

    /** Exporta únicament camps necessaris per reconstruir una estada ja llegida. */
    public function toDraft(): array
    {
        return [
            'cif_empresa' => $this->cifEmpresa, 'centre_treball' => $this->centreTreball,
            'nif_instructor' => $this->nifInstructor, 'data_inici' => $this->dataInici,
            'data_fi' => $this->dataFi, 'hores' => $this->hores, 'codi_centre' => $this->codiCentre,
            'empresa' => $this->empresa, 'centre' => $this->centre, 'instructor' => $this->instructor,
            'nom_empresa' => $this->nomEmpresa, 'cif_fiscal_empresa' => $this->cifFiscalEmpresa,
        ];
    }

    /** Reconstruïx camps permesos i revalida també la identitat fiscal administrativa. */
    public static function fromDraft(array $source): self
    {
        $placement = self::fromItaca($source);
        $fiscal = self::optional($source, 'cif_fiscal_empresa');
        if ($fiscal === null) {
            return $placement;
        }
        return $placement->withCompanyDetails($fiscal, $placement->nomEmpresa ?? ($placement->empresa['nombre'] ?? ''), [
            'codi_centre' => $placement->codiCentre, 'nom_centre_verificat' => $placement->centreTreball,
            'empresa' => $placement->empresa, 'centre' => $placement->centre, 'instructor' => $placement->instructor,
        ]);
    }

    /** Normalitza documents sense truncar identificadors especials d'ITACA. */
    public static function document(string $value): string
    {
        $value = strtoupper(preg_replace('/[\s-]+/u', '', trim($value)) ?? '');

        $value = preg_replace('/^0(?=\d{8}[A-Z]$)/', '', $value) ?? $value;

        return preg_replace('/^([XYZ])0(?=\d{7}[A-Z]$)/', '$1', $value) ?? $value;
    }

    /** Amplia la fitxa des de consultes d'ITACA sense canviar la identitat de l'estada. */
    public function withDetails(array $data): self
    {
        return self::fromItaca([
            'cif_empresa' => $this->cifEmpresa, 'centre_treball' => $this->centreTreball,
            'nif_instructor' => $this->nifInstructor, 'data_inici' => $this->dataInici,
            'data_fi' => $this->dataFi, 'hores' => (string) $this->hores,
            'codi_centre' => $data['codi_centre'] ?? $this->codiCentre,
            'empresa' => $data['empresa'] ?? $this->empresa,
            'centre' => $data['centre'] ?? $this->centre,
            'instructor' => $data['instructor'] ?? $this->instructor,
            'nom_empresa' => $this->nomEmpresa,
        ]);
    }

    /** Incorpora un CIF fiscal només amb evidència coherent de la fitxa d'origen. */
    public function withCompanyDetails(string $fiscal, string $companyName, array $data): self
    {
        $source = self::document($this->cifEmpresa);
        $fiscal = self::document($fiscal);
        if (preg_match('/^GVA\d+$/D', $source)) {
            $code = (string) ($data['codi_centre'] ?? '');
            $name = (string) ($data['nom_centre_verificat'] ?? '');
            $sourceLocality = $this->centre['localidad'] ?? '';
            $locality = $data['centre']['localidad'] ?? '';
            if (!preg_match('/^(?:[A-Z]\d{7}[A-Z0-9]|\d{8}[A-Z]|[XYZ]\d{7}[A-Z])$/D', $fiscal)
                || $this->nomEmpresa === null || self::text($this->nomEmpresa) !== self::text($companyName)
                || preg_match('/^'.preg_quote($source, '/').'-[0-9]+$/D', $code) !== 1
                || self::text($this->centreTreball) !== self::text($name)
                || $sourceLocality === '' || $locality === ''
                || self::text($sourceLocality) !== self::text($locality)) {
                throw new InvalidArgumentException('No es pot verificar el CIF fiscal de la fitxa administrativa.');
            }
        } elseif ($source !== $fiscal) {
            throw new InvalidArgumentException('El CIF fiscal no coincidix amb el document d’origen.');
        }

        return $this->withDetails($data)->withFiscalDocument($fiscal);
    }

    /** La còpia fiscal és privada: no s'accepta un CIF alternatiu des d'un array lliure. */
    private function withFiscalDocument(?string $fiscal): self
    {
        return new self(
            $this->cifEmpresa, $this->centreTreball, $this->nifInstructor,
            $this->dataInici, $this->dataFi, $this->hores, $this->codiCentre,
            $this->empresa, $this->centre, $this->instructor, $this->nomEmpresa, $fiscal,
        );
    }

    /** Compara evidència d'identitat sense modificar-ne els valors originals. */
    private static function text(string $value): string
    {
        return Str::lower(Str::ascii(preg_replace('/\s+/u', ' ', trim($value)) ?? $value));
    }

    /** El CIF verificat de la fitxa és diferent del codi administratiu d'alguns períodes. */
    public function companyDocument(): string
    {
        return self::document($this->cifFiscalEmpresa ?? $this->cifEmpresa);
    }

    /** @return array<string, string> Dades llegides, sense camps inventats ni IDs llegats. */
    private static function details(array $source, string $group, array $fields): array
    {
        $values = $source[$group] ?? [];
        if (!is_array($values)) {
            throw new InvalidArgumentException('Format de fitxa ITACA no vàlid.');
        }
        $result = [];
        foreach ($fields as $field) {
            $value = self::optional($values, $field);
            if ($value !== null) {
                $result[$field] = $value;
            }
        }

        return $result;
    }

    /** Retorna únicament text informat de la fitxa. */
    private static function optional(array $source, string $field): ?string
    {
        $value = trim((string) ($source[$field] ?? ''));

        return $value === '' ? null : (preg_replace('/\s+/u', ' ', $value) ?? $value);
    }

    /** Normalitza una data pròpia del període. */
    private static function date(array $source, string $field): string
    {
        $value = self::required($source, $field);
        foreach (['Y-m-d', 'd/m/Y'] as $format) {
            $date = DateTimeImmutable::createFromFormat('!'.$format, $value);
            if ($date && $date->format($format) === $value) {
                return $date->format('Y-m-d');
            }
        }
        throw new InvalidArgumentException('Data del període no vàlida.');
    }

    /** @param array<string, mixed> $source */
    private static function required(array $source, string $field): string
    {
        $value = trim((string) ($source[$field] ?? ''));
        if ($value === '') {
            throw new InvalidArgumentException("Falta el camp obligatori de l'estada ITACA: $field.");
        }

        return preg_replace('/\s+/u', ' ', $value) ?? $value;
    }
}
