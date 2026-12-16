# Proposta: importació ITACA per compte d'un altre professor

Domini: FCT, autorització i importació web ITACA.
Punt d'entrada: ItacaImportController → ItacaFeWebImportService → ReadItacaFeImport → ItacaFeReader.
Docs/specs llegits: AGENTS.md, convencions, mapa FCT, SAO/Selenium, contracte ITACA, specs/fct.md, propostes d'assistent web i login desassistit, flux OpenSpec.
Abast: permetre al rol existent jefe_practicas importar la formació en empresa d'un altre professor amb les credencials pròpies del cap i el DNI del professor destinatari.

## Escenaris

1. **Given** un professor autenticat amb rol `jefe_practicas`, encara que no siga tutor, **When** obri l'assistent, **Then** pot indicar el DNI del professor destinatari i la seua pròpia contrasenya ITACA. El servidor resol el destinatari contra la fitxa local i mostra el seu nom abans de començar.
2. **Given** una importació delegada vàlida, **When** s'executa la lectura, **Then** el login usa el DNI del cap autenticat i la seua contrasenya efímera; la cerca usa el cognom del destinatari local i cada formació verifica el DNI del destinatari. No es demanen les credencials del destinatari.
3. **Given** un DNI inexistent, una fitxa sense cognom o un destinatari sense cicles de tutoria, **When** s'intenta iniciar la lectura, **Then** es mostra el motiu i no s'encua el procés. Un tutor sense rol de cap no pot importar per a un altre professor encara que manipule la petició.
4. **Given** una lectura delegada completa, **When** el cap resol cicles, tria centres i confirma estades, **Then** només pot usar els cicles de tutoria del destinatari. Les col·laboracions noves o sense titular s'assignen al destinatari; les que ja tenen titular el conserven. Es mantenen les confirmacions individuals i la idempotència.
5. **Given** processos i esborranys delegats, **When** es consulten o reprenen, **Then** es conserva explícitament qui els ha iniciat i per a quin professor. El cap iniciador pot gestionar els seus processos mentre conserve el rol; altres professors no accedixen als seus esborranys delegats. Reprendre no requerix credencials ni una nova connexió ITACA. Es revaliden el rol i els cicles del destinatari en cada acció.
6. **Given** un tutor que importa per a si mateix, **When** usa el flux actual, **Then** es conserva el comportament existent. La contrasenya del cap manté xifrat, consum únic, venciment i neteja del flux vigent. Si ITACA no permet consultar el destinatari, es mostra un error sanejat sense crear un esborrany parcial importable.

## Regles de negoci

- El permís delegat correspon a `config('roles.rol.jefe_practicas')`, amb el mecanisme de rols compostos existent.
- Identitat d'accés: cap autenticat. Tutor de les formacions i de les altes locals: professor destinatari. Propietari del procés i l'esborrany delegat: cap iniciador.
- El DNI introduït només selecciona una fitxa local; mai substituïx la identitat d'autenticació.
- La interfície mostra el destinatari durant la lectura, revisió i represa per evitar confusions.
- La nova separació d'identitats és persistent i compatible amb processos i esborranys previs, que continuen sent importacions pròpies.
- L'abast és el flux web; les ordres CLI i la resta d'operacions SAO conserven el seu comportament.

## Fitxers afectats

- `app/Http/Requests/StartItacaImportRequest.php` i `app/Http/Controllers/ItacaImportController.php`: selecció i validació del destinatari.
- `app/Application/AlumnoFct/ItacaFeWebImportService.php`, `ItacaFeImportDraftService.php`, `ItacaFeImportPlan.php` i `ItacaFeImportService.php`: separar operador, propietari i tutor destinatari en lectura, represa i persistència.
- `app/Jobs/ReadItacaFeImport.php`: autenticar el cap i llegir les formacions del destinatari.
- `app/Policies/ItacaImportDraftPolicy.php` i `ItacaImportRunPolicy.php`: accés del cap i propietat dels processos.
- `app/Entities/ItacaImportRun.php`, `ItacaImportDraft.php` i migració nova: conservar les dos identitats amb compatibilitat de dades anteriors.
- `app/Livewire/ItacaImportAssistant.php`, vistes de l'assistent i modal SAO, `public/js/AlumnoFct/index.js`, `resources/lang/ca/itaca.php`: DNI destinatari, identificació visible i accés al flux per al cap sense tutoria.
- `routes/profesor.php` i punt d'accés FCT existent: verificar que el cap pot entrar en l'assistent.
- Tests web, importació i JavaScript: escenaris anteriors, permisos manipulats, represa i assignació del tutor correcte.
- `docs/agents/fct/itaca-sao-importacio.md`: documentar el flux delegat.

## Riscos

- El compte del cap ha de tindre permisos en ITACA per consultar les formacions del destinatari; el rol local no concedix permisos en el proveïdor.
- Cal evitar que els filtres actuals del lector confonguen el titular de la sessió amb el tutor buscat.
- La migració ha de preservar propietat i represa dels esborranys previs; el worker haurà de carregar el codi nou.

Aprovació explícita: «aprovat».

## Implementació i validació

- Policies d'accés per a tutors i caps de FCT; les importacions delegades exigixen conservar el rol de cap i la propietat del procés/esborrany.
- Selecció del DNI local en l'assistent, previsualització del nom i confirmació explícita abans d'encuar. Accés directe per al cap des del panell FCT i enllaç des del modal SAO.
- El login usa la identitat i el secret efímer del cap; el lector usa el DNI i el cognom del destinatari. Els cicles i el tutor assignat en persistir provenen del destinatari.
- Migració nullable `2026_12_11_120000_add_target_teacher_to_itaca_imports.php` per separar propietari i destinatari. Compatibilitat de registres previs i rollback verificats en SQLite.
- Es reutilitzen el pla i l'importador existents passant-los el tutor correcte, sense duplicar-ne la lògica ni alterar el CLI.
- Suite acotada ITACA, autenticació i contracte de rutes dins de Sail: 153 tests passats, 1263 comprovacions.
- 3 proves JavaScript del modal correctes amb Node de Sail; `git diff --check` correcte.
- Sense connexió real a ITACA ni importació de dades de negoci. La migració s'ha executat únicament en la BD aïllada de tests; queda pendent aplicar-la en l'entorn d'ús i reiniciar el worker dedicat.
- Revisió independent pendent. Sense commit ni desplegament extern.

Status: ready_for_review
