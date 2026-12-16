# Proposta: diagnòstic precís i espera curta en l'accés automàtic ITACA

Domini: autenticació de la importació FCT ITACA.
Punt d'entrada: ReadItacaFeImport → ItacaSessionService → assistent ITACA.
Docs/specs llegits: AGENTS.md, mapa FCT, guia SAO/Selenium, contracte ITACA, diagnòstic ITACA, specs/fct.md, propostes de login desassistit i importació delegada, flux OpenSpec.
Abast: acotar l'espera automàtica i identificar l'estat observat després del login sense capturar dades sensibles ni reintentar credencials.

## Evidència

- La referència `ed2201d9-0b04-434b-829b-b01618325a56` correspon a `authentication_timeout`: 307 segons entre creació i fallada, amb `itaca.login_wait_ms = 300000`.
- No s'ha arribat a la fase de lectura. El timeout no prova un rebuig de contrasenya.
- La pantalla pública actual conserva els IDs d'usuari i contrasenya i el botó Entrar emprats pel servei. No s'ha iniciat cap autenticació nova durant el diagnòstic.
- L'estat final del navegador de l'intent fallit no es conserva; no es pot distingir retrospectivament un pas addicional, un formulari encara visible o una pantalla autenticada no reconeguda.

## Escenaris

1. **Given** un accés automàtic iniciat des de la web, **When** ITACA no arriba a una pantalla autenticada reconeguda, **Then** l'espera de comprovació després del clic és de 45 segons com a màxim, amb configuració separada de l'espera manual. Els límits de càrrega de pàgina i de les ordres WebDriver es mantenen explícits i poden afegir temps al total. El mode manual conserva la seua espera actual.
2. **Given** un rebuig explícit, una verificació addicional o un venciment de l'espera, **When** finalitza l'intent, **Then** es distingix el motiu detectat i si el formulari d'accés continua visible o s'ha arribat a una pantalla no reconeguda. No s'atribuïx a credencials incorrectes un timeout sense evidència i no s'executa la lectura sense autenticació verificada.
3. **Given** una fallada d'accés, **When** es genera la referència de diagnòstic, **Then** queda vinculada a observacions tècniques permeses: codi de fase, duració, presència visible del formulari, menú autenticat, error i repte addicional. No es guarden HTML, captures, text lliure del proveïdor, URL amb paràmetres, credencials ni valors de controls. La UI mostra un motiu llegible i la referència; els tests cobrixen estes eixides amb navegador simulat.

## Regles

- Sense reintents automàtics ni reutilització de contrasenyes consumides.
- No s'altera la identitat d'accés del cap ni el DNI del tutor destinatari.
- La causa concreta del bloqueig real queda pendent d'un intent nou iniciat pel professor en la interfície.

## Fitxers afectats

- `app/Services/Automation/ItacaSessionService.php`: espera automàtica separada i observacions sanejades.
- `config/itaca.php`, `.env.example`: límit d'espera automàtic.
- `app/Jobs/ReadItacaFeImport.php`, `app/Application/AlumnoFct/ItacaFeWebImportService.php`: associar el diagnòstic permés amb la referència.
- `resources/lang/ca/itaca.php` i vista de l'assistent: missatges segons l'evidència.
- Tests d'autenticació i assistent web, i guia de diagnòstic FCT.

## Riscos

- Un servei lent pot superar el límit automàtic; s'ha de mostrar com a timeout sense diagnosticar una contrasenya incorrecta.
- ITACA pot canviar els controls o mostrar passos addicionals no contemplats; es classificaran com a pantalla no reconeguda sense acceptar l'accés.

Aprovació explícita: «aprovat».

## Implementació i validació

- Espera automàtica separada i limitada a 45 segons després del clic; espera manual anterior conservada.
- Classificació del timeout segons formulari visible, pantalla desconeguda o observació no disponible. Els errors i reptes visibles interrompen l'espera sense reintentar l'accés.
- Diagnòstic amb duració i booleans de controls visibles. El servei web filtra els camps i tipus abans d'associar-los a la referència del log. Sense HTML, captures, text de pantalla, URL ni credencials.
- Missatges de la UI adaptats per evitar atribuir el timeout a una contrasenya incorrecta.
- Suite acotada ITACA, autenticació i rutes dins de Sail: 158 tests passats, 1321 comprovacions. `git diff --check` correcte.
- Configuració local antiga netejada i worker ITACA lliure reiniciat. Verificats un únic worker dedicat, límit automàtic efectiu de 45 segons i espera manual de 300000 ms.
- Sense intent nou d'autenticació ni importació de dades de negoci. La causa real del bloqueig requerix una lectura nova iniciada per l'usuari amb les seues credencials en la interfície.
- Revisió independent pendent. Sense commit ni desplegament extern.

Status: ready_for_review
