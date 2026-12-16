<?php

declare(strict_types=1);

namespace Tests\Unit\Sao;

use Intranet\Application\AlumnoFct\ItacaFctImportRecord;
use Intranet\Application\AlumnoFct\ItacaFePlacement;
use PHPUnit\Framework\TestCase;

/** Verifica que el JSON de l'esborrany conserva identitats sense guardar dades de sessió. */
class ItacaFeDraftContractTest extends TestCase
{
    /** El CIF fiscal verificat sobreviu a la represa d'una empresa administrativa. */
    public function test_reconstrueix_cif_fiscal_i_claus_sense_serialitzar_objectes(): void
    {
        $source = [
            'cif_empresa' => 'GVA0001', 'nom_empresa' => 'Empresa administrativa',
            'centre_treball' => 'Centre de proves', 'nif_instructor' => '12345678Z',
            'data_inici' => '01/03/2026', 'data_fi' => '30/04/2026', 'hores' => '100',
            'centre' => ['localidad' => 'Alcoi'],
        ];
        $placement = ItacaFePlacement::fromItaca($source)->withCompanyDetails('Q1234567A', 'Empresa administrativa', [
            'codi_centre' => 'GVA0001-1', 'nom_centre_verificat' => 'Centre de proves',
            'centre' => ['direccion' => 'Carrer 1', 'localidad' => 'Alcoi'],
            'empresa' => ['nombre' => 'Empresa administrativa', 'direccion' => 'Carrer 2', 'localidad' => 'Alcoi', 'telefono' => '960000000'],
            'instructor' => ['name' => 'Persona', 'surnames' => 'De Proves', 'email' => 'persona@example.test'],
        ]);
        $record = ItacaFctImportRecord::fromItaca([
            'nia' => '12345678', 'cicle' => 'Cicle (LFP)', 'tipus' => 'GEN',
            'data_inici' => '01/03/2026', 'data_fi' => '30/04/2026', 'hores_previstes' => '100',
            'autoritzacio' => 'NO REQUERIDA', 'estades' => [$source],
            'password' => 'SECRET_NO_PERMES', 'cookies' => 'SECRET_NO_PERMES',
            'html' => 'SECRET_NO_PERMES',
        ])->withPlacements([$placement])->withLocalCycle('1');
        $json = json_encode($record->toDraft(), JSON_THROW_ON_ERROR);
        $restored = ItacaFctImportRecord::fromDraft(json_decode($json, true, 512, JSON_THROW_ON_ERROR));
        $this->assertSame($record->toDraft(), $restored->toDraft());
        $this->assertSame('Q1234567A', $restored->estades[0]->companyDocument());
        $this->assertSame('GVA0001', $restored->estades[0]->cifEmpresa);
        $this->assertSame($record->identityKey($placement), $restored->identityKey($restored->estades[0]));
        $this->assertFalse($restored->autoritzacio);
        $this->assertSame('1', $restored->localCycleId);
        $this->assertStringNotContainsString('SECRET_NO_PERMES', $json);
        $this->assertStringNotContainsString('ItacaFeCentreDecision', $json);
    }

    /** Un CIF alternatiu lliure no es convertix en evidència administrativa vàlida. */
    public function test_rebutja_cif_alternatiu_sense_evidencia(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ItacaFePlacement::fromDraft([
            'cif_empresa' => 'B12345678', 'cif_fiscal_empresa' => 'Q1234567A',
            'centre_treball' => 'Centre', 'nif_instructor' => '12345678Z',
            'data_inici' => '2026-03-01', 'data_fi' => '2026-04-30', 'hores' => 100,
        ]);
    }
}
