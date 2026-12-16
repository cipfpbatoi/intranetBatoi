# Proposta: recuperar la reutilització de FCT del flux SAO

Domini: persistència FCT en la importació ITACA.
Punt d'entrada: ItacaFeImportService::importPlacement(), compartit per web i CLI.
Docs/specs llegits: AGENTS.md, convencions, mapa FCT, contracte ITACA, specs/fct.md, proposta d'execució ITACA i SaoImportaAction::getFct()/saveFctAl().
Abast: recuperar el criteri de reutilització del SAO llegat per a noves importacions ITACA, conservant una relació AlumnoFct per estada.

## Escenaris

1. **Given** una FCT amb la mateixa col·laboració i instructor, `correoInstructor = 0`, `asociacion = 4` (FE usada per ITACA) i `erasmus = 0`, **When** es confirma una estada nova, **Then** es reutilitza eixa FCT i es crea únicament l'AlumnoFct de l'estada, amb el professor destinatari, dates, hores, autorització i clau ITACA corresponents. Diversos alumnes o períodes compatibles compartixen la FCT.
2. **Given** que no existix cap FCT compatible, **When** es confirma l'estada, **Then** es crea una FCT i el seu AlumnoFct dins de la mateixa transacció. Les estades compatibles següents reutilitzen la FCT acabada de crear. Com en SAO, la nova FCT rep el cotutor de la col·laboració quan esta té Propietario; la reutilització no sobreescriu les dades d'una FCT existent.
3. **Given** una FCT amb una altra col·laboració, instructor, associació, Erasmus o `correoInstructor` distint de zero, **When** s'importa una estada FE, **Then** eixa FCT no es reutilitza. Repetir una estada amb la mateixa `itacaImportKey` continua sense crear ni FCT ni AlumnoFct addicionals.
4. **Given** una previsualització o una importació fallida, **When** es prepara el pla o falla la transacció, **Then** no es creen relacions durant la previsualització i el rollback no modifica una FCT reutilitzada ni deixa una FCT nova òrfena.

## Regles

- Es recuperen els cinc criteris de SaoImportaAction::getFct(); no es modifica el significat de `correoInstructor`, associació ni Erasmus.
- Es mantenen les confirmacions individuals, la idempotència de les estades i les regles d'activació i titularitat de col·laboracions vigents.
- Si ja hi ha més d'una FCT compatible, es reutilitza una d'existent amb selecció estable pel menor ID; no se'n crea una altra ni s'unifiquen les anteriors.
- Els duplicats ja persistits es conserven: la seua reparació queda fora d'esta correcció.
- Sense migracions ni canvis al flux SAO llegat.

## Fitxers afectats

- `app/Application/AlumnoFct/ItacaFeImportService.php`: buscar la FCT compatible abans de crear-la i aplicar les dades inicials del flux anterior.
- `tests/Feature/ItacaFePreflightTest.php`, `ItacaFeImportCommandTest.php` i `ItacaFeWebImportTest.php`: regressions de reutilització, incompatibilitats, idempotència, transaccions i actualització de fixtures/recomptes que assumien una FCT per estada.
- `docs/agents/fct/itaca-sao-importacio.md`: documentar la FCT compartida i els criteris de compatibilitat.

## Riscos

- Els tests actuals usen esquemes mínims de FCT que no inclouen tots els camps del criteri llegat; cal completar-los amb els defaults reals.
- No s'introduïx una restricció única global: el model permet FCT diferents segons correu i modalitat, i poden existir duplicats previs.

Aprovació explícita: «Aprovat».

## Implementació i validació

- ItacaFeImportService busca una FCT pels cinc criteris de SAO abans de crear-la i selecciona el menor ID si n'hi ha diverses. La nova FCT inicialitza el cotutor segons el propietari de la col·laboració.
- Es mantenen les relacions AlumnoFct per estada i la idempotència de les claus ITACA, amb transacció per estada.
- Fixtures de preflight, CLI i web ampliades amb els camps reals de compatibilitat. Recomptes actualitzats per esperar una FCT compartida.
- Regressions per a diversos alumnes i períodes, selecció estable entre candidates, cinc incompatibilitats, cotutor inicial, previsualització sense escriptures i rollback sense modificar la FCT reutilitzada. La represa web també verifica el mateix idFct compartit.
- Suite acotada ITACA, autenticació i rutes dins de Sail: 166 tests passats, 1373 comprovacions. `git diff --check` correcte.
- Sense migracions, importacions reals ni unificació de duplicats existents.
- Revisió independent pendent. Sense commit.

Status: ready_for_review
