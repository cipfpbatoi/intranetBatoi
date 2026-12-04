# Proposta: importar FE amb alta de relacions locals

Domini: FCT i fitxes d'empresa/centre/instructor.
Entrada: ItacaFeReader → ItacaFePlacement → ItacaFeImportService.
Docs llegits: mapa FCT, importació ITACA, specs/fct.md, specs/colaboracions.md i importador SAO llegat.
Abast: recuperar l'alta de relacions disponibles en origen, resoldre centres i conservar el seu codi ITACA.

## Escenaris

### 1. Reutilitzar empresa per CIF
**Given** una estada amb CIF d'empresa i una empresa local amb eixe identificador  
**When** es resol l'empresa  
**Then** es reutilitza per CIF, sense buscar-la pel nom; es normalitzen caixa i espais i només es retira el farciment de documents fiscals quan el format està confirmat.

### 2. Donar d'alta una empresa absent
**Given** un CIF sense empresa local i dades d'empresa suficients en ITACA  
**When** s'importa l'estada  
**Then** es crea l'empresa amb les dades llegides, sense inventar dades de contacte ni substituir les dades d'una altra empresa.

### 3. Resoldre centre per codi extern
**Given** un centre local amb el codi ITACA i l'empresa resolta  
**When** s'importa una estada  
**Then** es reutilitza el centre d'eixa empresa pel codi i no se'n crea un duplicat.

### 4. Vincular centres locals inicialment sense codi
**Given** un centre d'ITACA sense correspondència per codi  
**When** es busca entre els centres de l'empresa resolta  
**Then** es comparen nom i/o adreça normalitzats (caixa, espais i accents); una coincidència única permet reutilitzar el centre i guardar el codi ITACA. Si nom i adreça apunten a centres diferents, hi ha diverses coincidències o el centre té un altre codi ITACA, queda pendent per conflicte, sense sobreescriure'l.

### 5. Crear un centre absent
**Given** cap centre coincident dins de l'empresa i dades suficients en ITACA  
**When** s'importa  
**Then** es crea el centre sota eixa empresa amb el codi ITACA, nom, adreça i altres dades disponibles.

### 6. Crear instructor i col·laboració absents
**Given** un instructor d'ITACA amb NIF i dades suficients que no existix localment, o una col·laboració centre/cicle absent  
**When** s'importa l'estada  
**Then** es reutilitza o dona d'alta l'instructor pel NIF normalitzat i la col·laboració pel centre i cicle, i es vincula la FE. No s'utilitza l'absència de fitxa local com a motiu automàtic de rebuig.

### 7. Previsualitzar i repetir sense duplicats
**Given** estades amb fitxes existents, creables, incompletes o ambigües  
**When** es previsualitzen  
**Then** es distingixen reutilitzacions, altes previstes i pendents sense guardar dades; en importar, les altes i l'estada es guarden en una transacció per estada. Repetir la importació reutilitza fitxes i la clau de l'estada sense duplicar-la; vincular un codi de centre no canvia la clau actual.

## Regles i límits

- Confirmar en lectura la ubicació i el format del codi estable del centre, l'adreça i les dades de contacte; no usar IDs DOM de ZK.
- Guardar el codi en un camp propi `centros.itacaCode`, nullable i únic per empresa; no sobrecarregar `idSao`.
- Reutilitzar SaoCompanyDataUpdater només per omplir camps buits compatibles, excloent identificadors llegats.
- Conservar dades locals informades; els conflictes d'identitat són pendents, no altes noves.
- Les dades obligatòries realment absents en origen continuen pendents: no inventar correus, telèfons o identitats.
- No canvia la regla d'autorització, hores per període, resolució bilingüe de cicle ni signatures.
- L'alta d'alumnat absent queda fora d'esta proposta: el lector actual només disposa del NIA, no de la fitxa necessària.
- Esta fase implementa i comprova el flux; no executa encara la importació persistent de les dades reals.

## Fitxers afectats

- app/Sao/ItacaFeReader.php: llegir codi estable i dades de fitxes.
- app/Application/AlumnoFct/ItacaFePlacement.php: contracte ampliat.
- app/Application/AlumnoFct/ItacaFeImportService.php i ItacaFeImportResult.php: resolució, altes, transacció i pla de comprovació.
- app/Entities/Centro.php i una migració: codi ITACA separat.
- app/Console/Commands/ItacaPreview.php: resum d'altes previstes i conflictes.
- tests/Feature/ItacaFePreflightTest.php i proves d'importació: relacions noves, idempotència, conflictes i absència d'escriptures en preview.
- docs/agents/fct/itaca-sao-importacio.md i itaca-diagnostic.md: contracte i procediment.

## Riscos

- Codi de centre, adreces i contactes encara no confirmats amb el lector actual.
- Noms comercials semblants no demostren identitat; la cerca queda acotada a l'empresa i rebutja ambigüitats.
- Alguns identificadors d'origen poden ser especials o portar farciment; no s'han de truncar indiscriminadament.

## Validació de la implementació

- 32 tests acotats, 140 comprovacions: altes, reutilitzacions, ambigüitats,
  rollback, idempotència, preservació del llegat i previsualització sense escriptures.
- Revisió independent: incidències detectades corregides; últim repàs sense incidències.
- Confirmats en ITACA els camps de fitxa d'empresa, `Código` del centre,
  adreça/contacte i detall d'usuari. Confirmats paginadors propis de les graelles interiors.
- La primera passada real ampliada ha identificat estades amb relacions creables;
  el resum no es considera validació completa perquè una cerca de CIF administratiu
  dins d'ITACA no retorna empresa. La versió corregida informa de lectura incompleta.
- La migració està provada amb BD aïllada; no aplicada sobre les dades reals.
- No s'ha executat cap importació persistent de dades reals.

Status: ready_for_review
