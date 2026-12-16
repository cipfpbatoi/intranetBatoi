# Spec: FCT (Formació en Centres de Treball)

Especificació del comportament esperat per al domini FCT. Tecnologia-agnòstica: cada escenari ha de ser verificable independentment del framework.

## Signatures i enviament d'annexos

### Escenari 1: Enviar un annex individual a l'instructor

**Given** que existeix una `Signatura` amb `sendTo < 2`, `Fct` associat, `Instructor` amb `email` i `nombre` vàlids  
**When** el professor crida `POST /signatura/{id}/send`  
**Then**
- S'envia un correu a l'email de l'instructor
- El camp `sendTo` de la `Signatura` s'incrementa o es marca com a tramés
- Si tots els documents associats a l'instructor són Annex V → s'usa la plantilla `email.fct.a5`
- Si hi ha qualsevol altre annex → s'usa la plantilla `email.fct.anexes`

### Escenari 2: Enviar annexos múltiples a instructors

**Given** que el professor selecciona un o més IDs de `Signatura` i fa `POST /signatura/All/send`  
**When** es processa l'enviament múltiple  
**Then**
- Cada instructor afectat rep un sol correu (agrupació per instructor)
- `EmailPostSendService::handleAnnexeIndividual()` actualitza el camp `sendTo` per a cada signatura enviada
- Les signatures sense instructor vàlid (sense email) s'ometen i es reporta l'error

### Escenari 3: Enviar Annex III a alumnat

**Given** que el professor selecciona `Signatura` de tipus Annex III i fa `POST /signatura/A3/send`  
**When** es processa l'enviament  
**Then**
- Cada alumne afectat rep un correu des de `email.signaturaA3`
- El camp `sendTo` de les signatures es marca com a enviat

### Escenari 4: Pujar document signat

**Given** que existeix una `Signatura` i el professor puja un fitxer via `POST /signatura/{id}/upload`  
**When** el fitxer és vàlid  
**Then**
- El document queda guardat
- El camp `sendTo` es reinicia (a 0 o al valor inicial definit per la lògica de reinici)
- El camp `signed` s'actualitza per a reflectir el progrés

### Escenari 5: Accés no autoritzat a signatures

**Given** que un usuari sense rol `profesor` o `direccion` intenta accedir a `/signatura`  
**When** fa la petició  
**Then** rep un `403` o és redirigit al login

## Documentació FCT

### Escenari 6: Generar PDF d'una signatura

**Given** que existeix una `Signatura` vàlida i l'usuari autenticat pot accedir-hi  
**When** fa `GET /signatura/{id}/pdf`  
**Then** el servidor retorna un PDF vàlid (Content-Type `application/pdf`)

## Enquestes FE tutors

### Escenari 7: ✅ Exportar resultats per grup amb preguntes d'empresa agregades

**Given** que una enquesta FE de tutors té respostes numèriques sobre FCT/empresa vinculades a alumnat d'un grup  
**When** s'exporta la pestanya **Grups** a Excel  
**Then**
- Es mostren les preguntes numèriques de valoració d'empresa com a columnes
- Cada columna de pregunta mostra la mitjana aritmètica de les respostes rebudes en eixe grup
- Les mitjanes s'exporten com a valors numèrics d'Excel i amb format de dos decimals

### Escenari 8: ✅ Mostrar empreses i valoracions totals per grup

**Given** que un grup té diverses empreses/FCT avaluables i només una part han rebut valoració  
**When** s'exporta la pestanya **Grups** a Excel  
**Then**
- La columna `Empreses del grup` compta les FCT/empreses avaluables del grup
- La columna `Valoracions totals` compta una valoració per cada parella FCT/respondedor
- Una resposta de cotutor sobre la mateixa FCT incrementa les valoracions totals però no duplica les empreses del grup

## Dades de l'empresa en les col·laboracions

### Escenari 9: ✅ Separar el NIF llegat del nom del gerent

**Given** que una empresa té el camp `gerente` en format `NIF nom i cognoms`
**When** s'executa la migració de dades del gerent
**Then**
- El DNI, NIE o NIF inicial es guarda en `nif_gerente`, normalitzat en majúscules
- La resta del text es conserva en `gerente` com a nom complet

### Escenari 10: ✅ Conservar dades de gerent amb format ambigu

**Given** que el valor de `gerente` no comença per un DNI, NIE o NIF recognoscible
**When** s'executa la migració de dades del gerent
**Then**
- El contingut original de `gerente` no es modifica
- `nif_gerente` queda buit perquè l'empresa es revise manualment

### Escenari 11: ✅ Marcar una empresa sense NIF del gerent

**Given** que una col·laboració està vinculada a una empresa sense `nif_gerente`
**When** el tutor consulta el panell de col·laboracions
**Then**
- La fitxa mostra l'avís visible `Falta NIF del gerent`
- La col·laboració queda identificada com a fitxa incompleta
- L'avís enllaça directament amb l'edició de l'empresa

### Escenari 12: ✅ No marcar una empresa amb NIF del gerent

**Given** que una empresa té `nif_gerente` informat
**When** es mostra una col·laboració vinculada a l'empresa
**Then** no apareix l'avís `Falta NIF del gerent`

### Escenari 13: ✅ Actualitzar el NIF compartit del gerent

**Given** que diverses col·laboracions estan vinculades a la mateixa empresa
**When** un usuari autoritzat guarda el nom i el NIF del gerent des de l'edició de l'empresa
**Then**
- El NIF es normalitza en majúscules i sense espais externs
- La dada queda guardada en la fitxa compartida de l'empresa
- L'avís desapareix de totes les col·laboracions vinculades
- Els permisos d'edició continuen regits per `EmpresaPolicy`

### Escenari 14: ✅ Guardar la dependència GVA d'una empresa

**Given** que una empresa existent o nova es modifica des de la intranet
**When** un usuari autoritzat marca o desmarca l'opció `dependent_gva`
**Then** el valor es guarda com a booleà en la fitxa compartida de l'empresa

### Escenari 15: ✅ Assignar el valor predeterminat de dependència GVA

**Given** que existeixen empreses abans de la migració o se'n crea una sense informar el camp
**When** s'aplica la migració o es desa l'alta
**Then** `dependent_gva` queda amb el valor `false`

### Escenari 16: ✅ Guardar coordenades d'un centre de treball

**Given** que un centre de treball és nou o existent
**When** l'usuari informa una latitud entre -90 i 90 i una longitud entre -180 i 180
**Then** les coordenades opcionals es guarden amb doble precisió i es poden modificar des de la intranet

## Informe del tutor per a l'exempció d'FE

### Escenari 17: ✅ Emplenar les dades automàtiques de l'informe

**Given** que una exempció té alumnat, tutor i cicle vàlids
**When** es genera l'informe del tutor per a l'exempció d'FE
**Then** s'emplenen les dades de l'alumnat, el centre, els estudis, el tutor, la població i la data

### Escenari 18: ✅ Generar un formulari compatible amb pdftk

**Given** que la plantilla de l'informe conté els camps AcroForm requerits
**When** `PdfFormService` aplica les dades FDF
**Then** els valors queden registrats als camps canònics del formulari i són visibles al PDF

### Escenari 19: ✅ Conservar els camps manuals de l'informe

**Given** un informe d'exempció d'FE generat
**When** el tutor l'obri
**Then** les caselles, les observacions, la valoració i la signatura continuen buides i editables

### Escenari 20: ✅ No emplenar la signatura automàticament

**Given** que la plantilla no té un camp específic per al nom del tutor al peu
**When** es genera l'informe
**Then** les dades del tutor apareixen només a la capçalera i el camp de signatura queda buit

## Importació ITACA: accés i confirmació del tutor

### Escenari 21: ✅ Normalitzar el DNI només per al formulari d'accés

**Given** un DNI amb un zero addicional davant de huit dígits i lletra
**When** s'emplena automàticament l'usuari d'ITACA
**Then** s'elimina únicament eixe zero, sense modificar el DNI local, els DNI de huit dígits ni els NIE.

### Escenari 22: ✅ Deixar una lectura delegada pendent del tutor

**Given** una lectura ITACA completa iniciada pel cap per a un altre tutor
**When** es guarda l'esborrany
**Then** el tutor rep una notificació de panell amb un enllaç autenticat a la revisió; l'iniciador queda registrat i no pot confirmar ni modificar decisions de revisió.

### Escenari 23: ✅ Confirmar des de la intranet

**Given** el tutor destinatari autenticat i un esborrany delegat, inclosos els anteriors
**When** obri l'enllaç o reprén l'esborrany des de l'assistent
**Then** revisa i confirma individualment sense credencials ni connexió ITACA. Obrir l'enllaç no importa res i els estats previs es conserven sense duplicar estades.

### Escenari 24: ✅ Recuperar un avís fallit

**Given** una lectura completa amb una fallada d'enviament de notificació
**When** l'iniciador reintenta l'avís des de l'assistent
**Then** es conserva l'esborrany i s'envia una única notificació, sense repetir la lectura. Una lectura fallida o cancel·lada no envia este avís.

### Escenari 25: ✅ Protegir la confirmació delegada

**Given** un altre professor, el cap iniciador o un destinatari que ha perdut els permisos de tutoria
**When** intenta reprendre o confirmar una lectura fora dels seus permisos
**Then** el servidor rebutja l'acció i no importa estades. Les importacions pròpies mantenen el flux anterior.

## Regles de negoci invariants

- `sendTo` i `signed` no es poden modificar directament des de cap controlador sense passar per `SignaturaStatusService` o `EmailPostSendService`.
- Abans d'enviar a instructor: verificar existència de `Fct`, `Instructor`, `email`, `nombre`.
- Canvis a `sendTo`/`signed` requereixen revisar: `A1Finder`, `A2Finder`, `A3Finder`, `MailFinders/*`, `SignaturaStatusService`, `EmailPostSendService`.
- En la pestanya **Grups** de l'Excel FE tutors, les mitjanes s'han d'exportar com a números, no com a text.
- `gerente` conserva el nom complet i `nif_gerente` conserva l'identificador fiscal separat.
- La migració només separa identificadors recognoscibles situats al principi de `gerente`; els valors ambigus no es modifiquen.
- La falta de `nif_gerente` és un avís de fitxa incompleta, però no bloqueja el treball amb la col·laboració.
- `dependent_gva` és fals per defecte i editable des de la intranet mentre SAO Gestió no el proporcione automàticament.
- `latitud` i `longitud` són opcionals; si s'informen, han d'estar dins dels límits geogràfics vàlids.
- La plantilla de l'informe d'exempció d'FE conserva el nom `InformeExencionFCT.pdf` i es genera sense aplanar el formulari.
- La signatura, les observacions, la valoració i les caselles de l'informe d'exempció d'FE no s'emplenen automàticament.
