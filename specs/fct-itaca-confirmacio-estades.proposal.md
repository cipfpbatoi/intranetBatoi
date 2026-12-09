# Proposta: confirmació per estada i diagnòstic d'importació ITACA

Domini: FCT, PHP/Laravel i consola Artisan.
Punt d'entrada: ItacaImport → ItacaFeImportPlan → ItacaFeImportService.
Docs/specs llegits: AGENTS.md, convencions, mapa i contracte ITACA, specs/fct.md, propostes d'importació, conciliació de centres i equivalències de cicles, flux OpenSpec.
Abast: confirmació individual, comparació de centres i diagnòstic segur dels errors tècnics.

## Escenaris

1. **Given** una estada nova importable, **When** està a punt de guardar-se, **Then** es mostren alumnat, NIA, cicle local, empresa, centre d'ITACA i centre local de destí, dates, hores i canvis de nom o altes previstos; es requerix una elecció explícita entre importar, ometre i aturar el lot. El valor predeterminat és ometre. Esta decisió substituïx la confirmació global com a autorització per guardar.
2. **Given** estades existents o pendents, **When** es recorre el lot, **Then** no es demana confirmar-les ni s'executen escriptures per eixes estades. Repeticions d'una estada omesa no compten com a importacions existents ni s'importen automàticament.
3. **Given** una estada omesa o una aturada manual, **When** es presenta el resum, **Then** es distingixen creades, existents, pendents, omeses manualment i no processades; ometre continua amb la següent i aturar conserva les transaccions ja confirmades i no executa les restants.
4. **Given** candidats locals de centre, **When** es demana seleccionar-ne un, **Then** es mostra primer una fila d'origen ITACA amb nom, codi, empresa/CIF, adreça i localitat, i després els candidats locals amb ID, nom, codi, adreça, localitat i criteri. Les dades absents es marquen sense inventar-les. Es manté deixar pendent com a opció predeterminada.
5. **Given** un error tècnic durant una estada, **When** es captura, **Then** s'atura el lot, es mostra una referència de diagnòstic, classe d'error i punt del procés sense SQL ni valors de dades, i un resum exacte del progrés conegut. Es registra la mateixa referència amb classe, codi i ubicació i una traça sense arguments; no es registren SQL, bindings, dades de FE, credencials ni el missatge cru de l'excepció.
6. **Given** un error injectat en una prova, **When** falla la persistència, **Then** es verifica la reversió de la transacció actual i la conservació de les anteriors; si falla després del commit, el resum reconcilia l'estada per la clau idempotent abans d'informar del resultat. Repetir no duplica dades. Les proves de persistència inclouen els listeners reals pertinents i l'esquema requerit.

## Regles

- Cada estada conserva la seua transacció; no hi ha confirmacions automàtiques ni una aprovació global que substituïsca les individuals.
- Les decisions de centre es continuen revalidant i els canvis del mateix lot continuen propagant-se únicament després de guardats reeixits.
- Les equivalències de cicle ja confirmades mantenen la persistència independent aprovada.
- L'error actual encara no té causa confirmada: el catch de l'ordre el silencia i no el registra. No s'afirmarà corregida la causa fins que hi haja una reproducció o un diagnòstic concret.

## Fitxers afectats

- app/Console/Commands/ItacaImport.php: comparació ITACA/local, confirmació individual i diagnòstic.
- app/Application/AlumnoFct/ItacaFeImportPlan.php i ItacaFeImportResult.php: decisions individuals, progrés i recomptes.
- app/Application/AlumnoFct/ItacaFeImportService.php: context de diagnòstic i reconciliació del resultat si és necessari.
- app/Application/AlumnoFct/ItacaFeCentreResolver.php: exposar el codi local dels candidats.
- tests/Feature/ItacaFeImportCommandTest.php i ItacaFePreflightTest.php: decisions, comparació, errors, listeners, rollback i idempotència.
- docs/agents/fct/itaca-sao-importacio.md: flux i lectura de referències de diagnòstic.

## Riscos

- Un lot amb moltes estades requerirà moltes confirmacions, tal com es demana.
- Aturar no desfà estades confirmades anteriorment; la consola ho indicarà abans de començar.
- L'esquema reduït dels tests actuals i els events simulats poden ocultar errors que només apareixen en l'entorn real.
- El diagnòstic sanejat pot requerir una comprovació addicional per identificar la restricció concreta de BD; no s'han d'exposar dades personals per accelerar-lo.

Aprovació explícita: «aprovat».

## Implementació i validació

- Confirmació obligatòria per estada, revalidació abans de preguntar i resum de creades, existents, pendents, omeses, no processades i resultats desconeguts.
- Comparació del centre ITACA amb candidats locals incloent codis, adreces i localitats.
- Diagnòstic sanejat amb referència, classe, codi i traça sense arguments; reconciliació per clau idempotent després d'errors.
- Reproduïda una fallada real amb instructor nou: Eloquent considerava el NIF autoincremental i substituïa la clau després de l'INSERT, provocant una referència incorrecta des de la FCT. Corregida en l'importador amb `setIncrementing(false)` abans de guardar; regressió amb claus foranes actives i listeners reals. Sense el diagnòstic de l'execució original no es pot garantir que fora la seua única causa.
- Proves dins de Sail: 69 tests passats, 659 comprovacions (`ItacaFeImportCommandTest|ItacaFePreflightTest|ItacaFeReaderTest`).
- Cobertura d'omissió, aturada, duplicats omesos, canvis del mateix lot, rollback de l'estada actual, conservació de commits previs i excepció posterior al commit.
- Sense importació de dades reals, migracions aplicades ni revisió independent en esta sessió.
- La petició posterior de guardar esborranys té una proposta separada a `specs/fct-itaca-esborranys.proposal.md` pendent d'aprovació.

Status: ready_for_review
