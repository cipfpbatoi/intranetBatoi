# Comprovació local prèvia de FE ITACA

Domini: FCT. Entrada: ItacaPreview i ItacaFeImportService.
Abast aprovat amb «Vinga»: comprovar relacions locals i mostrar importables, existents i pendents sense guardar dades.

## Escenaris

1. **Given** una estada amb totes les relacions locals resoltes, **When** es comprova, **Then** compta com a importable sense crear Fct ni AlumnoFct ni executar escriptures.
2. **Given** una estada amb la mateixa itacaImportKey ja guardada, **When** es comprova, **Then** compta com a existent.
3. **Given** una estada sense alumnat, cicle, empresa, centre, instructor o col·laboració local, **When** es comprova, **Then** compta com a pendent i indica el primer requisit que falta segons les regles de l'importador.
4. **Given** una lectura incompleta d'ITACA, **When** acaba la previsualització, **Then** informa de lectura incompleta i no presenta una comprovació parcial com a completa.

## Regles i riscos

- Aclariment de l'usuari: la denominació d'ITACA pot estar en castellà o valencià. Es compara amb `ciclo`, `cliteral` i `vliteral`; només s'accepta una coincidència única. Cap coincidència o diverses coincidències deixen les estades pendents.

- Mateixes regles de relació que l'importador existent; no es creen fitxes ni es fan coincidències aproximades.
- Cada estada queda comptada una vegada; si falta alumnat o cicle, totes les seues estades són pendents.
- La comprovació no garantix que les dades continuen igual en importar: es revalidaran.
- Els registres d'ITACA continuen només en memòria.
- No s'executa la importació persistent en este pas.

## Fitxers

- app/Application/AlumnoFct/ItacaFeImportService.php: comprovació compartida sense persistència.
- app/Application/AlumnoFct/ItacaFeImportResult.php: comptador d'importables.
- app/Console/Commands/ItacaPreview.php: resum i avisos de relacions locals.
- tests/Feature/ItacaFePreflightTest.php: classificació i absència d'escriptures.
- docs/agents/fct/itaca-diagnostic.md: ús de la comprovació.

## Validació

- Tests acotats ITACA: 21 passats, 88 comprovacions, inclosa la resolució bilingüe i el rebuig de cicles ambigus.
- Revisió independent del canvi: sense incidències detectades.

Status: ready_for_review
