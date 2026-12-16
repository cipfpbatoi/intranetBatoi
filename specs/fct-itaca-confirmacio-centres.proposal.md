# Proposta: confirmació detallada i conciliació de centres ITACA

Domini: FCT i centres de treball.
Punt d'entrada: ItacaImport → ItacaFeImportService → Centro / Colaboracion / Fct.
Docs/specs llegits: AGENTS.md, guies general i FCT, mapa FCT, contracte ITACA, specs/fct.md i propostes d'altes i execució ITACA.
Abast: detallar el pla abans de guardar i reutilitzar centres amb nom diferent, amb canvi de nom explícit i confirmat.

## Escenaris

1. **Given** una lectura completa, **When** es prepara la confirmació, **Then** es mostra una fila per estada amb nom i NIA de l'alumnat local, empresa, centre de destí, dates, hores i resultat previst (importable, existent o pendent amb motiu). L'alumnat absent es mostra pel NIA i només genera avís.
2. **Given** centres nous en el pla, **When** es presenta el resum, **Then** es llisten sense duplicats amb empresa/CIF, nom, codi ITACA, adreça i localitat; es distingixen dels centres reutilitzats i dels canvis de nom.
3. **Given** un centre existent de la mateixa empresa amb codi ITACA coincident o coincidència única de nom/adreça normalitzats segons les regles actuals, **When** el nom difereix del d'ITACA, **Then** es proposa reutilitzar-lo i mostrar ID local, nom anterior, nom nou i criteri de coincidència, abans de la confirmació global.
4. **Given** cap correspondència segura i un instructor identificat pel NIF, **When** està vinculat a centres de la mateixa empresa per centros_instructores o per FCT/col·laboracions existents, **Then** es mostren els candidats amb nom, adreça, localitat i motiu; l'usuari pot seleccionar un centre compatible o deixar l'estada pendent. No es considera l'instructor, per si sol, una identitat automàtica de centre. Si no hi ha candidats ni conflictes, es manté el pla d'alta nou.
5. **Given** una reutilització i canvi de nom confirmats, **When** s'importa l'estada, **Then** es conserva l'ID del centre i les seues relacions, s'actualitza el nom al d'ITACA i es vincula el codi ITACA compatible en la mateixa transacció. Les importacions posteriors reutilitzen el centre sense duplicar-lo. Els canvis s'apliquen només per estades que s'importen; les existents continuen sense efectes addicionals.
6. **Given** coincidències múltiples, nom i adreça contradictoris, codi incompatible, decisions contradictòries sobre el mateix centre o un pla que ha canviat abans de persistir, **When** es resol el centre, **Then** no es crea un duplicat ni es sobreescriu una identitat conflictiva: s'informa i es deixa pendent. Cancel·lar la confirmació global no guarda estades, centres ni noms.

## Regles

- La cerca de centres queda sempre acotada a l'empresa resolta pel CIF; no es mouen centres entre empreses.
- Es mostra una única confirmació global després de les seleccions de candidats i del detall complet del pla.
- Les seleccions es mantenen només en memòria i es revaliden en persistir; no es resol de nou silenciosament cap centre de destí diferent del confirmat.
- La coincidència per adreça exigix valors informats; una adreça buida mai identifica un centre.
- No s'introduïxen equivalències aproximades d'abreviatures de carrers en esta fase.
- El canvi de nom és l'excepció explícita a conservar camps locals informats. Les altres dades locals es continuen preservant i només s'omplin buits.
- Alumnat absent: només avís i omissió, sense alta. ITACA continua sent només de lectura.
- No es fusionen centres duplicats ja existents ni es reassignen estades antigues.

## Fitxers afectats

- app/Console/Commands/ItacaImport.php: detall, selecció de candidats i confirmació del pla.
- app/Application/AlumnoFct/ItacaFeImportService.php: conciliació, revalidació i canvi de nom transaccional.
- app/Application/AlumnoFct/ItacaFeImportResult.php: detall del pla i candidats.
- Classes auxiliars dins d'app/Application/AlumnoFct/ si cal representar el pla i les decisions en memòria.
- tests/Feature/ItacaFeImportCommandTest.php i ItacaFePreflightTest.php: confirmació, candidats, conflictes, absència d'escriptures en preview/cancel·lació i repetició idempotent.
- docs/agents/fct/itaca-sao-importacio.md i itaca-diagnostic.md: regles i procediment.

## Riscos

- Un instructor pot estar vinculat a més d'un centre; cal seleccionar i confirmar la correspondència.
- Renomenar el centre afecta totes les pantalles i relacions que compartixen la fitxa; es mostra el canvi explícitament.
- Les dades poden canviar entre el resum i el guardat; cal revalidar el destí i el nom anterior confirmats.

## Implementació

- Aprovació explícita de l'usuari: «aprovat».
- Ordre amb detall per estada, centres nous i canvis de nom.
- Conciliació amb candidats d'instructor i decisions en memòria, revalidades en persistir.
- Proves acotades: 60 tests, 378 comprovacions en verd en Docker amb BD aïllada.
- Revisió independent completada; incidències de revalidació, conflictes del lot i vincles propis corregides i cobertes amb regressions.
- No s'ha executat una importació de dades reals ni s'han afegit migracions.

Status: ready_for_review
