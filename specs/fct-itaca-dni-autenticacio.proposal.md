# Correcció del DNI en l'autenticació ITACA

Domini: FCT, autenticació ITACA.
Punt d'entrada: ItacaSessionService::diagnose.
Docs/specs llegits: AGENTS.md, mapa FCT, contracte ITACA, specs/fct.md i flux OpenSpec.
Abast: format del nom d'usuari enviat al formulari automàtic, sense modificar el DNI local ni la contrasenya.

## Escenaris

1. Given un DNI amb un zero addicional davant de huit dígits i lletra (021652470V), When s'emplena el formulari d'accés, Then s'envia 21652470V.
2. Given un DNI ja format per huit dígits i lletra, inclosos els zeros propis (01234567L), When s'autentica, Then es conserva el zero inicial.
3. Given un NIE, When s'autentica, Then es conserva el seu identificador.

## Regles

- Retirar exclusivament el zero addicional, amb el mateix criteri que la comparació de NIF actual.
- No modificar dades persistides, identitats d'autorització ni contrasenyes.
- Conservar el flux manual.

## Fitxers afectats

- app/Services/Automation/ItacaSessionService.php: normalització abans d'emplenar usuari.
- tests/Unit/Sao/ItacaSessionServiceTest.php: regressions de formats d'identificador.
- docs/agents/fct/itaca-sao-importacio.md: documentar el format d'autenticació.

## Riscos

No eliminar zeros que formen part d'un DNI vàlid de huit dígits.

Aprovació explícita: «Aprovat».

Status: ready_for_review

## Validació

- ItacaSessionServiceTest: 15 tests passats, 163 comprovacions, amb navegador simulat.
- Sense accés real a ITACA ni canvis en producció. Revisió independent pendent.

Validació conjunta posterior: 204 tests passats i 1603 comprovacions (ITACA, notificacions i rutes).
