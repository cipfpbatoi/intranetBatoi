# Proposta: el tutor completa les importacions ITACA delegades

Domini: FCT i notificacions de panell.
Punt d'entrada: ReadItacaFeImport → esborrany delegat → ItacaFeWebImportService::resume i confirmació.
Docs/specs llegits: AGENTS.md, mapa FCT, contracte ITACA, proposta d'importació delegada, mapa de notificacions i OpenSpec.
Abast: traspassar la revisió i confirmació web al tutor destinatari quan una altra persona fa la lectura. Sense correu SMTP ni importació nocturna.

## Escenaris

1. Given una lectura delegada completa, When es guarda l'esborrany, Then queda pendent del tutor destinatari i rep una notificació de panell amb un enllaç directe per reprendre'l. Es conserva qui ha iniciat la lectura.
2. Given el tutor autenticat, When obri l'enllaç, Then veu les seues estades, resol les decisions pendents i confirma individualment sense contrasenya ni nova connexió ITACA. Obrir l'enllaç no confirma ni importa res.
3. Given el cap que ha fet la lectura delegada, When acaba la lectura, Then veu que queda pendent del tutor i no pot confirmar ni modificar les decisions en nom seu. Es revalida també al servidor.
4. Given un altre professor o un tutor que ja no té autorització sobre el cicle, When intenta accedir o confirmar, Then es rebutja. Les importacions pròpies mantenen el flux actual.
5. Given una fallada o cancel·lació de lectura, When acaba el procés, Then no s'envia cap avís de confirmació. Reprocessar un mateix esborrany no duplica avisos i repetir una confirmació no duplica estades.
6. Given un esborrany delegat anterior pendent, When el tutor destinatari entra a l'assistent, Then pot reprendre'l amb els mateixos permisos de confirmació, mantenint els estats de les estades ja importades i sense importar-les de nou.

## Regles

- El tutor destinatari és qui resol i confirma; l'operador queda com a iniciador de la lectura delegada.
- Reutilitzar NotificationService i el canal database del panell, amb emissor explícit per al worker.
- Enllaç autenticat a l'esborrany concret; el coneixement de l'URL no dona permisos ni executa la importació.
- Es mantenen confirmació individual, idempotència, separació de tutors i revalidació de cicles.
- La lectura completa i l'esborrany es conserven si falla l'avís; ha de poder recuperar-se l'avís sense duplicar-lo.

## Fitxers previstos

- ReadItacaFeImport, ItacaFeWebImportService i ItacaFeImportDraftService: traspàs, llistat, represa i confirmació.
- ItacaImportDraftPolicy i ItacaImportRunPolicy: permisos d'operador i destinatari.
- ItacaImportDraft/Run i migració si cal: conservar iniciador i evitar notificacions duplicades.
- ItacaImportController, ItacaImportAssistant, rutes, vista i texts: enllaç directe i estat pendent del tutor.
- Tests web, policies i notificacions: escenaris anteriors.
- docs/agents/fct/itaca-sao-importacio.md: actualitzar el contracte delegat anterior.

## Riscos

Cal migrar els permisos dels esborranys delegats anteriors sense perdre estats ni exposar dades. Separar permisos de lectura i confirmació impedeix que el cap continue confirmant mitjançant peticions antigues. Notificació i persistència han de resistir fallades parcials.

Aprovació explícita de l’usuari: «Aporvat».

Status: ready_for_review

## Implementació i validació

- L'esborrany conserva l'iniciador; només el destinatari pot reprendre, eliminar i confirmar la revisió. Els plans antics del cap també rebutgen mutacions.
- Lectura delegada en `awaiting_tutor`, avís database amb emissor explícit, enllaç directe autenticat i llistat d'esborranys assignats. Obrir l'enllaç no importa estades.
- Marca nullable `tutor_notified_at`, bloqueig de fila i transacció conjunta amb l'avís. Fallada recuperable des de l'assistent sense rellegir ITACA.
- Compatibilitat d'esborranys delegats previs i conservació dels seus estats; els processos de represa pertanyen al destinatari.
- Validació conjunta ITACA, notificacions i rutes: 204 tests passats, 1603 comprovacions. `git diff --check` correcte.
- Specs permanents i correspondència de tests actualitzades. Revisió independent pendent; sense autenticació real ni desplegament en producció.
- Desplegament: aplicar `2026_12_16_140000_add_tutor_notified_at_to_itaca_import_drafts.php` i reiniciar el worker dedicat.
