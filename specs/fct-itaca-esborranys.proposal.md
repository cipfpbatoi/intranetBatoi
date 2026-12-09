# Proposta: reprendre importacions ITACA des d'un esborrany local

Domini: FCT, consola Artisan i BD local.
Punt d'entrada: ItacaImport → esborrany local → ItacaFeImportPlan.
Docs/specs llegits: AGENTS.md, convencions, mapa i contracte ITACA, specs/fct.md i propostes aprovades de cicles i confirmació per estada.
Abast: conservar la lectura necessària per revisar i importar més tard sense tornar a autenticar-se ni recopilar dades en ITACA.

## Escenaris

1. **Given** una lectura ITACA completa, **When** acaba la recopilació, **Then** es guarda automàticament un esborrany local vinculat al professor i es mostra el seu ID i l'ordre de represa abans de començar les confirmacions individuals. Guardar l'esborrany no crea empreses, centres, instructors, col·laboracions ni estades.
2. **Given** una estada omesa, pendent o un lot aturat, **When** acaba l'execució, **Then** la lectura queda disponible en l'esborrany amb l'estat per estada, sense considerar-les aprovades; les dades ja llegides no es perden perquè no s'hagen acceptat.
3. **Given** un ID d'esborrany i el professor local corresponent, **When** s'executa `itaca:import --resume=ID`, **Then** no s'obri Selenium ni s'exigix `--manual`, es reconstruïxen els registres des de la BD local i es prepara de nou el pla amb les relacions locals actuals. No es pot reprendre un esborrany d'un altre professor.
4. **Given** una represa, **When** hi ha cicles, centres o dades locals que han canviat, **Then** es revaliden els destins i es tornen a demanar les decisions necessàries; totes les estades noves requerixen confirmació individual i les ja importades es reconeixen per la clau idempotent, sense duplicar-les.
5. **Given** un error tècnic o una interrupció, **When** es reprén l'esborrany, **Then** es reconcilia cada estada amb la BD local encara que no s'haguera pogut actualitzar l'estat de l'esborrany després del commit. No es reprén automàticament cap transacció sense nova confirmació.
6. **Given** esborranys del professor, **When** es demana llistar-los o eliminar-ne un per ID, **Then** es mostren ID, data i recomptes, i l'eliminació requerix confirmació i només elimina l'esborrany, mai les estades importades. No hi ha caducitat automàtica en esta versió.

## Regles

- Canvi explícit respecte al contracte anterior de lectura només en memòria: es persistix únicament un JSON versionat amb camps permesos necessaris per reconstruir les FE i les fitxes llegides. No es guarden HTML, captures, cookies, contrasenyes, tokens, sessions, excepcions ni objectes PHP serialitzats.
- S'utilitza una taula pròpia de BD, no fitxers públics ni logs. Les dades personals necessàries queden limitades al flux d'importació local i no s'exposen en el llistat.
- L'ID de cicle prèviament triat es conserva com a proposta i es revalida. Les decisions de centre es tornen a comprovar sobre la BD actual; no es reutilitzen snapshots antics com a aprovacions vigents.
- Les claus idempotents i els noms originals d'ITACA no canvien.
- La lectura incompleta no es desa com un esborrany importable. Esta versió evita repetir lectures completes però no permet continuar una exploració Selenium interrompuda a mitjan recorregut.
- El CLI conserva el seu model de confiança actual: l'operador amb accés a la consola identifica el professor. El vincle al professor evita una represa accidental creuada, però no substituïx autenticació web.

## Fitxers afectats

- app/Console/Commands/ItacaImport.php: opcions `--resume`, `--drafts` i `--delete-draft`, lectura o represa i ID visible.
- app/Application/AlumnoFct/ItacaFeImportDraftService.php (nou): persistència, reconstrucció versionada i actualització d'estats.
- app/Entities/ItacaImportDraft.php i database/migrations/* (nous): esborrany i vincle al professor.
- app/Application/AlumnoFct/ItacaFctImportRecord.php i ItacaFePlacement.php: exportació/importació explícita de camps permesos.
- app/Application/AlumnoFct/ItacaFeImportPlan.php: notificació del progrés a l'esborrany després de cada decisió.
- tests/Feature/ItacaFeImportCommandTest.php i proves d'esborranys: represa sense navegador, omissions, errors, canvis locals, aïllament per professor, idempotència i eliminació.
- docs/agents/fct/itaca-sao-importacio.md: ordres i dades conservades.

## Riscos

- L'esborrany conté dades personals d'alumnat i contactes necessàries per reprendre la importació; es guarda en la BD local i l'operador el pot eliminar quan no el necessite.
- És una fotografia d'una lectura anterior: en reprendre-la es mostra la data de recopilació. Només una nova lectura pot detectar canvis posteriors en ITACA.
- Cal una migració addicional. El servei comprova l'esquema abans de començar una recopilació nova.

Aprovació explícita: «Aprovat».

## Implementació i validació

- Esborrany automàtic després d'una lectura completa, abans del pla i de les confirmacions.
- Ordres `--resume=ID`, `--drafts` i `--delete-draft=ID`, acotades al professor identificat en consola.
- JSON versionat amb exportació explícita dels contractes i preservació de CIF fiscal, normativa d'origen i claus idempotents.
- Progrés després de cada decisió; si falla l'actualització de l'esborrany, s'atura el lot i es pot reconciliar el commit en la represa.
- Revalidació del cicle i reconstrucció de candidats de centre sobre la BD actual; cap estat guardat implica aprovació.
- Suite acotada dins de Sail amb BD aïllada: 84 tests passats, 802 comprovacions (`ItacaFeImportCommandTest|ItacaFePreflightTest|ItacaFeReaderTest|ItacaFeDraftContractTest`).
- Cobertura de guardat abans de confirmar, omissions, errors i progrés desactualitzat, represa sense navegador, aïllament per professor, canvi de cicle/centre, llistat, eliminació confirmada i reconstrucció fiscal.
- Migració preparada i provada en BD aïllada; no aplicada a la BD de treball. No s'ha executat una importació real ni fet commit.
- Revisió independent pendent; no hi ha un segon motor disponible en esta sessió.

Status: ready_for_review
