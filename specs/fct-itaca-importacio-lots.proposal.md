# Proposta: preparar per comando les importacions ITACA de tots els tutors

Domini: FCT, lectura ITACA i notificacions de panell.
Punt d'entrada: nou comando `itaca:prepare-all` → servei de preparació per lots → lector ITACA → esborranys i avisos al tutor.
Docs/specs llegits: AGENTS.md, mapa FCT, contracte ITACA, specs/fct.md, proposta de confirmació pel tutor, mapa de notificacions i OpenSpec.
Abast: passades manuals no interactives per deixar pendents les estades que falten. Sense confirmació automàtica ni programació nocturna permanent.

## Comando i configuració

- `php artisan itaca:prepare-all`: processa els tutors locals amb grups i cicles de tutoria vàlids.
- `--tutor=DNI`: limita la passada a un tutor per al pilot i els reintents.
- `--check`: comprova configuració, permisos locals, esquema i tutors/cicles sense obrir ITACA ni guardar dades.
- `ITACA_BATCH_DNI` i `ITACA_BATCH_PASSWORD` en `.env`, llegits exclusivament des de config/itaca.php. `.env.example` només incorpora claus buides.

## Escenaris

1. Given credencials configurades d'un compte local amb rol de cap de pràctiques, When s'executa el comando, Then s'autentica automàticament amb eixe compte i processa seqüencialment els tutors locals, identificant-los pel DNI verificat en el detall d'ITACA i pels seus grups/cicles vigents. No requerix sessió web ni preguntes interactives.
2. Given una estada nova, When la lectura del tutor acaba completa, Then es guarda en un esborrany pendent del destinatari i rep un avís de panell amb l'enllaç autenticat per revisar i confirmar, sense reconnectar a ITACA. També s'aplica quan el compte lector és el mateix tutor destinatari. No es creen FCT ni altres altes de negoci fins a la confirmació.
3. Given una segona passada, When troba estades ja importades o presents en esborranys pendents del tutor, Then les omet sense duplicar-les ni sobreescriure correccions o decisions. Només les estades noves generen esborrany i avís nou; si no n'hi ha, no envia avisos.
4. Given una correspondència de cicle absent i un únic cicle del tutor, When s'ha verificat el DNI del tutor en ITACA, Then es deduïx i es guarda amb el mecanisme vigent. Cicles contradictoris o ambigus s'ometen amb motiu en el resum, sense esperar resposta. No es guarden equivalències a partir de candidats no verificats que només compartixen cognom.
5. Given un tutor sense dades locals suficients o una lectura incompleta, When es processa, Then s'informa del motiu i no es publica cap esborrany parcial ni avís per eixa lectura. Les lectures completes anteriors es conserven. Una fallada global d'autenticació atura el lot sense repetir intents de contrasenya; els errors es registren sanejats.
6. Given una notificació fallida després de guardar una lectura completa, When es repetix el comando, Then es recupera l'avís pendent sense repetir ni perdre l'esborrany i sense avisos duplicats.
7. Given una altra lectura ITACA activa, When s'inicia el comando, Then es rebutja per bloqueig compartit. El lot allibera sempre navegador i bloqueig en finalitzar i presenta recomptes per tutor de noves, existents, pendents prèvies, omeses i errors.
8. Given `--check`, credencials absents, operador sense permisos o `--tutor` invàlid, When s'executa, Then valida o mostra l'error sense obrir navegador ni exposar credencials. Els comandos interactius i el flux web existents mantenen el seu comportament.

## Regles

- El compte del `.env` ha de tindre permisos en ITACA per consultar les formacions de tots els destinataris; el rol local no concedix permisos externs.
- Mantindre separats operador, destinatari i propietat de l'esborrany; la confirmació correspon sempre al tutor.
- No passar contrasenyes com a arguments del comando, payloads de cua, eixida o logs; usar el servei d'accés vigent amb el DNI normalitzat.
- Reutilitzar lector, claus idempotents, esborranys i notificacions existents, sense un importador paral·lel.
- Els avisos recuperables s'envien una vegada per esborrany amb el mecanisme transaccional vigent.

## Fitxers previstos

- Nou comando i servei de preparació de lots en Console/Commands i Application/AlumnoFct.
- config/itaca.php i .env.example: credencials configurables, sense valors reals.
- ItacaFeReader i resolució de cicles: lectura seqüencial i validació d'identitat abans de persistir deduccions en el lot.
- ItacaFeImportDraftService i ItacaFeWebImportService o servei de notificació de domini: deduplicació de pendents i recuperació d'avisos sense sessió web.
- Tests del comando, esborranys, lector i notificacions; docs/agents/fct/itaca-sao-importacio.md i specs FCT.

## Riscos

La cerca per cognom només dona candidats: el DNI ha de validar-se abans de vincular cicles o dades. Els permisos reals del compte en ITACA i la navegació entre tutors requerixen pilot. Els esborranys previs poden representar la mateixa estada; deduplicar per claus actuals, no pel nom de l'alumne o de l'empresa. Les credencials requerixen actualitzar la configuració efectiva quan es canvien en el servidor.

Aprovació explícita: «aprovat».

Status: ready_for_review

## Implementació i validació

- Comando `itaca:prepare-all` amb `--check` i `--tutor`, configuració `ITACA_BATCH_DNI` i `ITACA_BATCH_PASSWORD` sense valors reals en el repositori.
- Una autenticació i lectura seqüencial amb compte local de cap, reserva compartida i límit de sis hores. El lot verifica el NIF abans de guardar equivalències; els fluxos interactius conserven el seu ordre.
- Dedupliquen claus importades i esborranys assignats, conservant correccions i decisions prèvies. Només les estades noves creen esborrany i avís al destinatari.
- Notificació transaccional compartida amb el flux web i recuperació d'avisos fallits en passades posteriors. Els errors inclouen una referència sanejada, sense credencials.
- Validació: 219 tests passats, 1749 comprovacions (ITACA, notificacions i contracte de rutes). `git diff --check` correcte.
- Sense migracions noves ni programació automàtica. Reutilitza l'esquema del traspàs al tutor.
- Revisió independent pendent. Sense connexió real a ITACA ni desplegament en producció. El pilot real ha de validar els permisos del compte i la navegació entre tutors.
