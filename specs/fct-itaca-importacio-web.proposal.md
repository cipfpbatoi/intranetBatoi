# Proposta: importació ITACA des d'alumnat FCT i col·laboracions actives

Domini: FCT i UI operativa (Laravel, Blade/Livewire 3, cua i Selenium).
Punt d'entrada: FctAlumnoController / modal Connexió SAO → assistent ITACA → lector i serveis d'importació existents.
Docs/specs llegits: AGENTS.md, convencions, mapa FCT, SAO/Selenium, contracte ITACA, guia de graelles, specs/fct.md i propostes aprovades d'equivalències, confirmació individual i esborranys.
Abast: obrir el flux ITACA des de «Connexió SAO → Baixa FCT's a Intranet», fer les decisions en pantalla i activar la col·laboració després de cada importació confirmada.

## Escenaris

1. **Given** un tutor autenticat en la vista d'alumnat FCT, **When** selecciona «Connexió SAO → Baixa FCT's a Intranet», **Then** s'obri l'assistent ITACA en la intranet, sense requerir contrasenya SAO ni executar l'importador SAO llegat per a eixa opció. La resta d'operacions SAO mantenen el seu flux actual.
2. **Given** l'assistent i l'entorn preparat, **When** el tutor inicia una lectura nova, **Then** la lectura s'executa en segon pla, es mostra l'estat i un enllaç a Firefox/VNC per completar manualment l'accés i el segon factor. La identitat ve del professor autenticat i es continua contrastant amb el NIF d'ITACA; no es confia en un DNI enviat pel formulari. Les credencials no passen pels formularis d'importació ni es guarden.
3. **Given** un cicle sense equivalència segura, **When** es troba al llistat abans de llegir-ne els detalls, **Then** l'assistent mostra la denominació ITACA i les opcions locals autoritzades, i permet seleccionar, recordar explícitament l'equivalència, ometre o cancel·lar. La lectura espera una resposta durant un temps limitat, conservant Firefox en memòria en el mateix procés. No es guarda cap identificador de sessió WebDriver en l'esborrany. Si caduca l'espera, s'informa de lectura incompleta i s'allibera el navegador.
4. **Given** una lectura completa, **When** finalitza, **Then** es guarda automàticament l'esborrany del tutor i s'obri la revisió web amb selecció de centres dubtosos, comparació ITACA/local i confirmació per cada estada: importar, ometre o aturar. Les dades llegides es poden reprendre des de la pantalla sense tornar a consultar ITACA.
5. **Given** una estada confirmada i importada correctament, **When** es guarda la transacció, **Then** la col·laboració centre/cicle queda amb `estado = 2` («Col·labora»), tant des de web com des de consola. Si és nova o no té tutor, es vincula al professor importador; si té un altre tutor, se'n conserva el titular. La col·laboració apareix en «Mis col·laboracions» dels tutors d'eixe cicle segons el filtre existent.
6. **Given** una estada omesa, cancel·lada, pendent o una transacció fallida, **When** es tanca o reprén el flux, **Then** no s'activa cap col·laboració per eixa estada i es conserva l'esborrany de lectures completes. Repetir una estada ja importada no crea duplicats ni modifica retroactivament col·laboracions anteriors. El resum distingix els resultats i mostra referències sanejades si hi ha errors.
7. **Given** un altre usuari o una petició manipulada, **When** intenta llegir un procés o esborrany alié, respondre una pregunta pendent o importar una estada, **Then** es rebutja l'accés. Les accions exigixen tutor autenticat, CSRF, propietat del procés/esborrany i pertinença del cicle a la seua tutoria. Es revaliden les decisions locals en el servidor abans de guardar; una resposta repetida no reimporta ni repetix la confirmació ja consumida.
8. **Given** el navegador Selenium compartit, **When** hi ha una lectura activa, **Then** un bloqueig atòmic impedix iniciar una segona lectura ITACA concurrent i l'assistent informa que està ocupat. Si falta l'esquema, una cua asíncrona o la configuració necessària, s'informa abans d'iniciar la lectura; no s'executa una espera d'autenticació dins d'una petició HTTP.

## Regles

- L'assistent reutilitza ItacaFeReader, ItacaFeCycleResolver, ItacaFeImportPlan, ItacaFeImportDraftService i ItacaFeImportService. No executa Artisan interactiu des d'un controlador ni duplica la lògica d'importació.
- `estado = 2` és l'estat persistent de col·laboració; `situation = 3` és la pestanya derivada «Col·labora». No s'escriu un estat persistent 3 per aconseguir eixa pestanya.
- El canvi d'estat i l'assignació de tutor buit van dins de la mateixa transacció que la FCT i l'estada. No depenen dels listeners basats en `authUser()`; no s'alteren els listeners globals.
- La propietat `tutor` existent no se sobreescriu. El llistat «Mis col·laboracions» continua agrupant pel cicle de tutoria; no es canvia globalment el seu criteri ni es creen col·laboracions duplicades per professor.
- En web només s'importen cicles dins de la tutoria autoritzada del professor. Un cicle d'un altre àmbit queda pendent amb el motiu; no es modifica la configuració de grups per fer-lo aparéixer.
- La lectura i l'espera de decisions de cicle viuen en un job amb límits explícits de temps. Els canvis de fase, les preguntes i les respostes es coordinen amb un registre de procés vinculat al tutor. Les seleccions de centre i importacions es fan després sobre l'esborrany guardat.
- En reprendre es mostren els esborranys propis, la data de lectura i els recomptes. Eliminar-ne un requerix confirmació i no desfà importacions.
- La revisió web consumix el mateix pla per estada amb decisions guardades en el servidor i revalidades; cada confirmació autoritza només una transacció i actualitza el progrés. Aturar conserva les estades confirmades.
- ITACA continua sent només de lectura. No es canvien annexos, signatures, correus ni sincronització d'hores.
- No es guarden contrasenyes, cookies, HTML, captures, sessions WebDriver ni excepcions crues. Els errors mantenen el diagnòstic sanejat ja aprovat.

## Fitxers afectats

- app/Application/AlumnoFct/ItacaFeImportService.php: activar la col·laboració i vincular tutor buit en la transacció.
- app/Application/AlumnoFct/ItacaFeImportPlan.php i ItacaFeImportDraftService.php: adaptar la revisió per estada entre peticions, mantenint idempotència i revalidació.
- app/Application/AlumnoFct/ItacaFeWebImportService.php (nou): orquestració compartida del procés web, preguntes pendents i decisions.
- app/Jobs/ReadItacaFeImport.php, app/Entities/ItacaImportRun.php i database/migrations/* (nous): lectura asíncrona, fases, propietat i coordinació de preguntes/respostes.
- app/Http/Controllers/ItacaImportController.php i app/Http/Requests/* (nous): entrada web i validació de les accions.
- app/Policies/ItacaImportDraftPolicy.php i ItacaImportRunPolicy.php (noves), i registre de policies: propietat i permisos del tutor.
- app/Livewire/ItacaImportAssistant.php i resources/views/livewire/itaca-import-assistant.blade.php (nous): autenticació manual, progrés, decisions i represa.
- resources/views/intranet/partials/modal/saoPassword.blade.php, public/js/AlumnoFct/index.js (script llegat existent): dirigir només l'opció d'importació a l'assistent i preservar les altres operacions.
- routes/profesor.php i resources/lang/ca/*: rutes protegides i textos de la interfície.
- tests/Feature/ItacaFeImportCommandTest.php, ItacaFePreflightTest.php i proves web/Livewire noves: activació de col·laboracions, tutor existent/buit, rollback, propietat, confirmacions, represa i coordinació amb lector simulat.
- docs/agents/fct/itaca-sao-importacio.md: flux web, cua i ús del navegador compartit.

## Riscos

- Cal un worker de cua asíncrona amb temps suficient per al login i les respostes. Una configuració `sync` no és adequada i es rebutjarà abans de començar.
- Firefox/VNC és compartit. El bloqueig evita dues lectures ITACA concurrents; no pot impedir intervencions manuals alienes en el mateix navegador. No s'amplia esta proposta a redissenyar totes les automatitzacions SAO.
- `ITACA_VNC_URL` ha de ser accessible des de l'equip del tutor; `localhost:7900` només és correcte en l'entorn local.
- Una lectura interrompuda abans de completar-se encara no té l'esborrany complet; les lectures completes i les importacions parcials sí es poden reprendre.
- No es reparen automàticament les col·laboracions importades en execucions anteriors: l'activació s'aplica a les estades noves confirmades a partir d'este canvi.

Aprovació explícita: «Aprovat».

## Implementació i validació

- Entrada protegida `/itaca/import`, enllaçada només des de l'opció d'importació del modal SAO; les altres operacions mantenen el flux anterior.
- Component Livewire amb lectura en cua, accés manual VNC, preguntes de cicle anticipades, comparació de centres, confirmació per estada i esborranys propis.
- Identitat de sessió, policies de propietat, autorització de cicles i versions del pla consumides una sola vegada. Revalidació de destins i propagació dels canvis propis entre confirmacions.
- Activació transaccional de la col·laboració amb `estado = 2`; assignació només de titular buit i conservació dels existents. Les estades antigues no es reparen retroactivament.
- Bloqueig de Firefox compartit també amb els punts CLI ITACA existents. Timeout, cancel·lació i fallada del worker alliberen la reserva quan correspon.
- Eliminació d'esborranys amb confirmació i neteja dels plans web derivats, conservant les estades definitives.
- Validació: suite acotada ITACA i rutes; proves JavaScript del modal, build Vite i `route:cache` correctes. La cache de rutes s'ha deixat neta.
- En el Sail local s'ha aplicat únicament la migració nova del procés web. Les migracions prèvies d'esborranys ja constaven aplicades. S'ha netejat una cache de configuració antiga que no reconeixia la connexió `itaca`.
- Després de verificar que la cua ITACA estava buida, s'ha arrancat i comprovat un worker dedicat, separat del worker existent. No s'ha iniciat cap lectura real ni s'ha importat cap dada de negoci.
- `.env.example` documenta `ITACA_QUEUE_CONNECTION` i `ITACA_LOCK_STORE`; la guia FCT inclou la posada en marxa i la persistència del worker després de reiniciar contenidors.
- Revisió independent pendent; no s'ha fet commit ni desplegament a un servidor extern.

Status: ready_for_review
