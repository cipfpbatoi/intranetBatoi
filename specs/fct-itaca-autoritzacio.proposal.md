# Autorització en la importació ITACA FE

Domini: FCT. Entrada: ItacaFctImportRecord → ItacaFeImportService.
Abast: conservar en el booleà local si cal autorització, sense filtrar la FE.

## Escenaris aprovats per aclariment de l'usuari

1. **Given** autorització NO REQUERIDA, **When** es normalitza la FE, **Then** autoritzacio és false, ignorant majúscules i espais.
2. **Given** qualsevol altre valor informat, inclòs APROBADO, **When** es normalitza, **Then** autoritzacio és true.
3. **Given** una FE vàlida, **When** s'importa, **Then** es guarda autorizacion sense excloure la FE per l'estat d'autorització; canviar-lo no canvia la clau idempotent.

## Regles i riscos

- El booleà indica necessitat d'autorització, no aprovació administrativa.
- No s'afigen camps nous per a l'estat del procés.
- La previsualització no persistix dades.
- El lector normalitza hores enteres presentades amb decimals zero; rebutja fraccions sense truncar-les.

## Fitxers afectats

- app/Application/AlumnoFct/ItacaFctImportRecord.php
- app/Application/AlumnoFct/ItacaFePlacement.php
- app/Application/AlumnoFct/ItacaFeImportService.php
- app/Sao/ItacaFeReader.php
- tests/Unit/Application/AlumnoFct/ItacaFctImportRecordTest.php
- docs/agents/fct/itaca-sao-importacio.md

Status: ready_for_review
