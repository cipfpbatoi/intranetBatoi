# Proposta: executar la importació FE d'ITACA

Domini: FCT.
Punt d'entrada: nova ordre `itaca:import` → ItacaFeReader → ItacaFeImportService.
Docs/specs llegits: AGENTS.md, convencions, mapa FCT, contracte i diagnòstic ITACA, specs/fct.md i propostes ITACA existents.
Abast: connectar la lectura completa a la persistència existent, amb avisos per alumnat absent.

## Escenaris

1. **Given** un professor local identificat unívocament pel DNI normalitzat, **When** completa el login manual i el lector valida el NIF del tutor en cada FE, **Then** les estades es vinculen a l'identificador local real del professor. Un professor absent o ambigu impedix la importació.
2. **Given** una lectura completa amb estades vàlides, **When** s'executa `itaca:import --manual`, **Then** es previsualitzen els totals i, després de confirmar-los en consola, s'importen amb el servei existent i transacció per estada.
3. **Given** un NIA absent en la intranet, **When** es processa la FE, **Then** es mostra un avís, s'ometen les seues estades i es continua amb la resta, sense crear ni modificar alumnat.
4. **Given** una lectura incompleta, una confirmació denegada o l'esquema necessari absent, **When** s'intenta importar, **Then** l'ordre acaba sense persistir estades ni relacions i informa del motiu; no aplica migracions automàticament.
5. **Given** una estada ja importada amb la mateixa clau, **When** es repetix la importació, **Then** es compta com a existent sense duplicar-la; el resum distingix creades, existents i pendents i mostra els avisos sense repetir-los.

## Regles

- ITACA continua sent només de lectura; la persistència és exclusivament local.
- Es reutilitzen les regles actuals d'identitat, relacions, hores per període i autorització.
- No s'envien correus ni es modifica el flux de signatures.
- No es guarden credencials, cookies ni còpies de les FE en fitxers.
- La lectura es conserva en memòria fins a la confirmació i la persistència revalida les relacions.

## Fitxers afectats

- app/Console/Commands/ItacaImport.php: ordre amb comprovacions, lectura, resum, confirmació i importació.
- tests/Feature/ItacaFeImportCommandTest.php: proves de l'orquestració sense ITACA real.
- docs/agents/fct/itaca-diagnostic.md: procediment d'importació.

## Riscos

- Els totals poden variar si les dades locals canvien entre previsualització i persistència.
- Un error tècnic després d'importar algunes estades deixa eixes transaccions guardades; la repetició reutilitza les claus existents.
- La migració de `centros.itacaCode` ha d'estar aplicada abans de l'execució real.

## Implementació

- Aprovació explícita de l'usuari: «aPROVAT».
- Ordre, proves d'orquestració i procediment implementats.
- Proves acotades: 40 tests, 232 comprovacions, en verd dins de Docker.
- Revisió independent completada; corregit el recompte de claus repetides dins de la mateixa lectura i afegida regressió.
- No s'ha executat la importació real ni s'han aplicat migracions.

Status: ready_for_review
