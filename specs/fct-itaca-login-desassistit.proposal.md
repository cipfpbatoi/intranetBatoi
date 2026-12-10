# Proposta: accés desassistit a ITACA amb la contrasenya del tutor

Domini: FCT i autenticació de l'automatització ITACA.
Punt d'entrada: modal Connexió SAO / assistent ITACA → ItacaImportController → ItacaFeWebImportService → ReadItacaFeImport → ItacaSessionService.
Docs/specs llegits: AGENTS.md, mapa FCT, contracte ITACA, diagnòstic d'accés, guia UI, specs/fct.md i proposta de l'assistent web aprovada.
Abast: substituir el login manual del flux web per l'enviament automàtic de DNI i contrasenya, mantenint les decisions de cicle/centre i la confirmació individual d'estades.

## Escenaris

1. **Given** un tutor autenticat en la intranet, **When** selecciona «Connexió SAO → Baixa FCT's a Intranet», **Then** el formulari demana la contrasenya ITACA i inicia la lectura en segon pla. El DNI i el cognom s'obtenen de la fitxa del professor autenticat; no es demanen ni s'accepten com a substitució des del navegador. La pantalla pròpia de l'assistent també permet iniciar una lectura nova demanant únicament la contrasenya.
2. **Given** una contrasenya vàlida enviada pel tutor, **When** el worker inicia l'automatització, **Then** Selenium emplena automàticament usuari i contrasenya i prem l'accés, sense requerir obrir Firefox/VNC. Després continua la cerca pel cognom local i verifica el NIF del tutor en cada formació, com fins ara.
3. **Given** un enviament del formulari, **When** es publica el job, **Then** el payload de cua conté únicament l'ID del procés. La contrasenya es transporta en una entrada de cache xifrada i vinculada al procés, d'un sol ús i amb validesa màxima de cinc minuts. No es guarda en models, esborranys, plans, cookies de l'aplicació, arguments de processos, logs, failed_jobs ni snapshots Livewire. El formulari no la repobla en la resposta.
4. **Given** credencials absents, caducades, rebutjades o una verificació addicional d'ITACA que impedix completar el login, **When** s'intenta llegir, **Then** el procés acaba amb un motiu llegible i sense crear un esborrany importable. No es reintenta automàticament el login ni es presenta com a lectura completa. Es permet iniciar una lectura nova tornant a demanar la contrasenya.
5. **Given** un procés cancel·lat, una fallada del job o un error en publicar-lo, **When** es tanca el procés, **Then** s'elimina qualsevol entrada de credencials encara disponible i s'allibera la reserva del navegador quan correspon. En consumir el secret, només queda en memòria durant l'autenticació i no acompanya les excepcions ni les dades del procés.
6. **Given** una lectura autenticada completa o un esborrany anterior, **When** es revisa o reprén, **Then** es mantenen els cicles autoritzats, els centres candidats, les confirmacions individuals, la idempotència i l'activació de col·laboracions. Reprendre un esborrany complet no demana contrasenya ni torna a connectar amb ITACA. Les altres operacions SAO conserven el seu flux actual.

## Regles

- Canvi explícit respecte al login manual aprovat abans: el flux web usa `manual = false` i deixa de mostrar instruccions o botons per obrir Firefox. Els modes manuals de diagnòstic/CLI existents es conserven.
- La contrasenya només entra per un formulari POST protegit amb CSRF i autorització de tutor. No es declara com a propietat pública de Livewire; el procés s'identifica des de la sessió actual.
- El DNI i el cognom han d'estar informats en la fitxa abans de publicar la lectura. Una petició que envie una altra identitat no modifica el tutor del procés.
- L'entrada efímera de cache conté un paquet xifrat autenticat amb ID del procés, professor, venciment i contrasenya; el worker valida la vinculació i el venciment en consumir-lo. La cache ha de ser compartida entre web i worker. La caducitat invalida l'entrada encara que el backend elimine físicament els fitxers caducats de manera diferida.
- No es modifica el compte d'ITACA ni el seu mecanisme d'autenticació. Si el servei requerix una verificació addicional, s'informa del bloqueig; no es pot garantir accés completament desassistit només amb contrasenya en eixe cas.
- Es reutilitza el servei d'accés existent, que ja conté l'emplenat automàtic dels camps, i es diferencien els errors de connexió, accés i lectura amb diagnòstic sanejat.
- No hi ha lectura real de prova sense una contrasenya introduïda pel tutor en la interfície. Els tests d'autenticació i del worker usen dobles del navegador.

## Fitxers afectats

- app/Http/Requests/StartItacaImportRequest.php i ItacaImportController.php: validar la contrasenya i publicar el procés des del POST.
- app/Application/AlumnoFct/ItacaFeWebImportService.php: secret efímer xifrat, validació de la fitxa, cancel·lació i neteja.
- app/Jobs/ReadItacaFeImport.php: consum d'un sol ús i accés automàtic; eliminació del secret en fallades.
- app/Services/Automation/ItacaSessionService.php: resultat d'autenticació automàtica i errors diferenciats sense exposar credencials.
- app/Livewire/ItacaImportAssistant.php: retirar l'arrancada sense contrasenya i mantindre la consulta del procés i la revisió.
- resources/views/intranet/partials/modal/saoPassword.blade.php i public/js/AlumnoFct/index.js: contrasenya ITACA en l'opció d'importació, preservant els camps de les altres operacions SAO.
- resources/views/livewire/itaca-import-assistant.blade.php i resources/lang/ca/itaca.php: formulari POST, estats d'autenticació i retirada de l'obertura manual de Firefox.
- config/itaca.php i .env.example si cal: magatzem compartit i caducitat curta de credencials.
- tests/Feature/ItacaFeWebImportTest.php i proves d'autenticació/JavaScript: perfil com a origen de DNI/cognom, secret no serialitzat ni retornat al client, xifrat, consum únic, caducitat i neteja en cancel·lació o error.
- docs/agents/fct/itaca-sao-importacio.md i itaca-diagnostic.md: distingir el login web desassistit dels modes manuals de diagnòstic.

## Riscos

- Una cua que tarde més de cinc minuts a iniciar el job requerirà tornar a introduir la contrasenya; no es conserva per a execucions futures.
- L'accés automàtic actual depén dels selectors del formulari d'ITACA. Caldrà revisar-los si el servei ha canviat; sense una prova autenticada no es pot confirmar el comportament real del proveïdor.
- El worker existent haurà de reiniciar-se per carregar el canvi d'autenticació.

Aprovació explícita: «aprovat».

## Implementació i validació

- Formularis POST amb contrasenya requerida, identitat/cognom de la fitxa i sense propietat pública de contrasenya en Livewire.
- Paquet de cache xifrat, d'un sol ús, vinculat a procés/professor i amb vigència màxima de cinc minuts. Neteja en consum, cancel·lació, timeout i fallada de publicació/worker.
- Worker amb `manual = false`; el servei de sessió emplena DNI/contrasenya i només executa la lectura després d'autenticar-se. Els modes manuals CLI es conserven.
- Errors d'accés sanejats i mostrats en l'assistent, sense repoblar credencials ni crear esborranys parcials importables.
- Suite acotada ITACA i rutes dins de Sail: 137 tests passats, 1172 comprovacions. Autenticació amb WebDriver simulat, sense connexió real a ITACA.
- 3 proves JavaScript del modal, comprovació de sintaxi i `npm run build` correctes.
- Sense migracions noves ni canvis de dades de negoci. Sense commit ni push en este pas.
- Revisió independent pendent.

Status: ready_for_review
