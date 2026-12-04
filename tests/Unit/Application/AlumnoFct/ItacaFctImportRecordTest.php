<?php

declare(strict_types=1);

namespace Tests\Unit\Application\AlumnoFct;

use InvalidArgumentException;
use Intranet\Application\AlumnoFct\ItacaFctImportRecord;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Proves del contracte normalitzat per a la importació d'FCT des d'ITACA.
 */
class ItacaFctImportRecordTest extends TestCase
{
    #[Test]
    public function normalitza_una_fe_i_calcula_una_clau_determinista(): void
    {
        $record = ItacaFctImportRecord::fromItaca($this->validRecord());

        $this->assertSame('2026-03-01', $record->dataInici);
        $this->assertSame('2026-06-15', $record->dataFi);
        $this->assertSame(380, $record->horesPrevistes);
        $this->assertSame(120, $record->horesRealitzades);
        $this->assertCount(1, $record->estades);
        $this->assertStringStartsWith('itaca-fe:', $record->identityKey($record->estades[0]));
        $this->assertSame(
            $record->identityKey($record->estades[0]),
            ItacaFctImportRecord::fromItaca($this->validRecord())->identityKey(
                ItacaFctImportRecord::fromItaca($this->validRecord())->estades[0]
            )
        );
    }

    #[Test]
    public function la_clau_canvia_quan_canvia_un_component_de_la_fe(): void
    {
        $original = ItacaFctImportRecord::fromItaca($this->validRecord());
        $changed = ItacaFctImportRecord::fromItaca(array_merge($this->validRecord(), [
            'estades' => [[
                'cif_empresa' => 'B12345678',
                'centre_treball' => 'Un altre centre',
                'nif_instructor' => '12345678Z',
                'data_inici' => '01/03/2026',
                'data_fi' => '15/06/2026',
                'hores' => '190',
            ]],
        ]));

        $this->assertNotSame(
            $original->identityKey($original->estades[0]),
            $changed->identityKey($changed->estades[0])
        );
    }

    #[Test]
    public function conserva_hores_i_dates_distintes_per_estada(): void
    {
        $source = $this->validRecord();
        $second = $source['estades'][0];
        $second['data_inici'] = '01/05/2026';
        $second['hores'] = '90';
        $source['estades'][] = $second;
        $record = ItacaFctImportRecord::fromItaca($source);
        $this->assertSame(190, $record->estades[0]->hores);
        $this->assertSame(90, $record->estades[1]->hores);
        $this->assertSame('2026-05-01', $record->estades[1]->dataInici);
        $this->assertNotSame($record->identityKey($record->estades[0]), $record->identityKey($record->estades[1]));
    }

    /** L'autorització local indica si cal tramitar-la, independentment de l'aprovació. */
    #[Test]
    public function autoritzacio_itaca_no_condiciona_la_lectura_de_la_fe(): void
    {
        $source = $this->validRecord();
        $expected = ItacaFctImportRecord::fromItaca($source);

        foreach (['APROBADO', 'PENDIENTE', 'DENEGADO', 'NO REQUERIDA', ' No   requerida '] as $status) {
            $record = ItacaFctImportRecord::fromItaca(array_replace($source, ['autoritzacio' => $status]));
            $this->assertSame(!in_array($status, ['NO REQUERIDA', ' No   requerida ']), $record->autoritzacio);
            $this->assertSame($expected->identityKey($expected->estades[0]), $record->identityKey($record->estades[0]));
        }
    }

    #[Test]
    public function rebutja_un_registre_sense_nia(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Falta el camp obligatori d'ITACA: nia.");

        ItacaFctImportRecord::fromItaca(array_merge($this->validRecord(), ['nia' => '']));
    }

    /** Les hores enteres d'ITACA poden mostrar decimals zero, sense perdre precisió. */
    #[Test]
    public function normalitza_hores_amb_decimals_zero_i_rebutja_fraccions(): void
    {
        $source = $this->validRecord();
        $source['hores_previstes'] = '380.00';
        $source['estades'][0]['hores'] = '190.0';
        $record = ItacaFctImportRecord::fromItaca($source);
        $this->assertSame(380, $record->horesPrevistes);
        $this->assertSame(190, $record->estades[0]->hores);

        $source['hores_previstes'] = '380.5';
        $this->expectException(InvalidArgumentException::class);
        ItacaFctImportRecord::fromItaca($source);
    }

    /** Enriquir fitxes i guardar codis no ha de duplicar una estada coneguda. */
    #[Test]
    public function dades_ampliades_no_canvien_la_clau_de_estada(): void
    {
        $record = ItacaFctImportRecord::fromItaca($this->validRecord());
        $placement = $record->estades[0]->withDetails([
            'codi_centre' => 'CODI-001',
            'cif_fiscal_empresa' => 'B87654321',
            'empresa' => ['nombre' => 'Empresa de proves', 'idSao' => 'NO-COPIAR'],
            'centre' => ['direccion' => 'Carrer 1'],
            'instructor' => ['name' => 'Persona', 'surnames' => 'De Proves'],
        ]);
        $expanded = $record->withPlacements([$placement]);
        $this->assertSame($record->identityKey($record->estades[0]), $expanded->identityKey($placement));
        $this->assertSame('CODI-001', $placement->codiCentre);
        $this->assertArrayNotHasKey('idSao', $placement->empresa);
        $this->assertSame($record->autoritzacio, $expanded->autoritzacio);
        $this->assertNull($placement->cifFiscalEmpresa);
    }

    /** Un CIF alternatiu només s'incorpora amb tota l'evidència coherent d'ITACA. */
    #[Test]
    public function no_accepta_un_cif_alternatiu_sense_evidencia_administrativa(): void
    {
        $source = $this->validRecord();
        $source['estades'][0] = array_replace($source['estades'][0], [
            'cif_empresa' => 'GVA0001', 'cif_fiscal_empresa' => 'B12345678',
            'nom_empresa' => 'Empresa pública de proves', 'centre' => ['localidad' => 'Alcoi'],
        ]);
        $placement = ItacaFctImportRecord::fromItaca($source)->estades[0];
        $this->assertNull($placement->cifFiscalEmpresa);
        $details = ['codi_centre' => 'GVA0001-1', 'nom_centre_verificat' => 'Centre de proves', 'centre' => ['localidad' => 'Alcoi']];
        foreach ([['codi_centre' => 'GVA0002-1'], ['nom_centre_verificat' => 'Centre alié'], ['centre' => []]] as $changes) {
            try {
                $placement->withCompanyDetails('B12345678', 'Empresa pública de proves', array_replace($details, $changes));
                $this->fail('La correspondència incompleta no s’ha d’acceptar.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('verificar', $exception->getMessage());
            }
        }
        $this->expectException(InvalidArgumentException::class);
        $placement->withCompanyDetails('B12345678', 'Una altra empresa', $details);
    }

    #[Test]
    public function rebutja_dates_i_hores_no_valides(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("La data d'ITACA no és vàlida: data_inici.");

        ItacaFctImportRecord::fromItaca(array_merge($this->validRecord(), ['data_inici' => '31/02/2026']));
    }

    /**
     * @return array<string, string>
     */
    private function validRecord(): array
    {
        return [
            'nia' => '12345678',
            'cicle' => 'CFGM Prova',
            'centre_treball' => 'Centre de proves',
            'tutor' => 'Tutor de proves',
            'data_inici' => '01/03/2026',
            'data_fi' => '15/06/2026',
            'tipus' => 'FE: GEN',
            'autoritzacio' => 'Sí',
            'confirmacio' => 'Pendent',
            'hores_previstes' => '380',
            'hores_realitzades' => '120',
            'estades' => [[
                'cif_empresa' => 'B12345678',
                'centre_treball' => 'Centre de proves',
                'nif_instructor' => '12345678Z',
                'data_inici' => '01/03/2026',
                'data_fi' => '15/06/2026',
                'hores' => '190',
            ]],
        ];
    }
}
