# Proposta: correspondència automàtica de cicle a partir del tutor

Domini: FCT, importació web ITACA.
Punt d'entrada: ReadItacaFeImport::resolveCycle i ItacaFeWebImportService::prepare.
Docs/specs llegits: AGENTS.md, mapa FCT, contracte ITACA, specs/fct.md, proposta d'importació delegada i flux OpenSpec.
Abast: resoldre i guardar una correspondència absent amb l'únic cicle de tutoria del destinatari. Sense importació per lots ni canvis al CLI.

## Escenaris

1. Given una denominació ITACA sense correspondència ni coincidència local i un tutor amb un únic cicle, When es resol durant la lectura web, Then es tria eixe cicle, es guarda en itaca_cycle_mappings i no es pregunta a l'operador.
2. Given una importació delegada, When es deduïx el cicle, Then s'usen els grups del destinatari, mai els de l'operador.
3. Given una correspondència o coincidència local vàlida, When es resol, Then es reutilitza. Si contradiu el cicle permés o la correspondència és invàlida, es manté la revisió manual i no se sobreescriu automàticament.
4. Given diversos cicles de tutoria o cap cicle vàlid, When no hi ha correspondència clara, Then no es tria el primer i es manté la selecció manual o la validació actual d'accés.
5. Given un esborrany pendent sense correspondència, When es reprén en la revisió web amb un únic cicle del tutor, Then s'aplica la mateixa resolució automàtica sense connectar a ITACA. Les decisions manuals explícites es conserven.

## Regles

- La taula compartida existent es conserva; només es creen correspondències absents i inequívoces.
- Diversos grups del mateix cicle compten com un únic cicle.
- No canvien les dades llegides, les claus idempotents, l'autorització ni les confirmacions d'estades.
- El CLI conserva el comportament actual.

## Fitxers previstos

- app/Application/AlumnoFct/ItacaFeCycleResolver.php: resolució contextual reutilitzable i persistència de correspondències noves.
- app/Jobs/ReadItacaFeImport.php: aplicar la resolució del destinatari abans de preguntar.
- app/Application/AlumnoFct/ItacaFeWebImportService.php: coherència en la revisió i represa.
- tests/Feature/ItacaFeWebImportTest.php i proves del resolver: regressions de resolució, delegació i conflictes.
- docs/agents/fct/itaca-sao-importacio.md: descriure la nova deducció.

## Riscos

La taula és compartida: no deduir si hi ha diversos cicles i no sobreescriure equivalències existents. Una execució concurrent que cree una equivalència ha de revalidar-se abans d'usar-la.

Aprovació explícita de l’usuari: «aprovat».

Status: ready_for_review

## Implementació i validació

- Resolució contextual compartida entre lectura web i represa. Inserció amb clau única sense sobreescriure equivalències concurrents i nova resolució del resultat guardat.
- Es reconsulten els cicles vigents del destinatari durant la lectura.
- Suite web: 45 tests passats, 262 comprovacions, amb SQLite i navegador simulat.
- Suite CLI: 41 tests passats, 596 comprovacions. Total: 86 tests i 858 comprovacions. `git diff --check` correcte.
- Revisió independent pendent; sense connexió real a ITACA ni canvis de dades de negoci. Cal reiniciar el worker dedicat perquè carregue el canvi quan s’active.
