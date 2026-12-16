# Diagnòstic ITACA amb Selenium i Firefox

## Previsualització de les FE

```bash
docker compose exec --user sail -e XDEBUG_MODE=off laravel.test php artisan itaca:preview --manual
```

Introduir el DNI amb què es farà el login i un cognom del tutor. Completar
el login en VNC. El lector contrasta el NIF de cada detall amb el DNI
indicat, recorre les estades i comprova les relacions locals amb alumnat,
cicle, empresa, centre, instructor i col·laboració. Mostra els comptadors
d'estades importables, ja existents per `itacaImportKey` i pendents, amb
avisos dels requisits locals que falten. També mostra les altes previstes
d'empreses, centres, instructors i col·laboracions (identitats úniques),
les fitxes reutilitzades i els centres als quals cal vincular codi ITACA.
Una fitxa absent amb dades d'origen suficients no bloqueja l'estada.
La comprovació compartix les regles de l'importador i no crea cap fitxa local. Els pendents es compten per
estada, també quan falta l'alumnat o el cicle de tota la FE. No guarda
registres ni fitxers. Si hi ha incidències, l'ordre acaba amb error i indica
que la lectura és incompleta. La sessió es tanca en acabar.

Usa el Selenium existent i el seu VNC, sense dependències Node ni Chromium.

```bash
docker compose exec --user sail -e XDEBUG_MODE=off laravel.test php artisan itaca:diagnose --manual
```

Obrir `http://localhost:7900/vnc.html`, connectar i introduir les credencials
i el segon factor directament en Firefox. El diagnòstic espera fins a cinc
minuts el menú Gestión i tanca la sessió quan el detecta o expira el temps.
No importa dades ni guarda cookies, captures o credencials.

Per inspeccionar les FE després del login, afegir `--inspect=1800`.
Firefox es manté obert durant trenta minuts amb la sessió activa i es tanca
en acabar. Durant la inspecció només s'han de fer consultes de lectura.

La connexió reutilitza `services.selenium.url` (`SELENIUM_URL`, amb host i
port del Selenium existent). `ITACA_VNC_URL` ajusta l'enllaç mostrat a consola;
`ITACA_LOGIN_WAIT_MS` ajusta l'espera (màxim deu minuts).

Sense `--manual`, l'ordre demana usuari i contrasenya de manera interactiva i
emplena automàticament el formulari. Si es detecta un segon factor o CAPTCHA,
s'informa que l'accés no pot completar-se automàticament. Per a un diagnòstic
amb intervenció humana s'usa `--manual`. El Selenium ha de tindre una plaça
lliure. En producció, accedir al VNC amb el mecanisme privat habitual.

Abans d'executar una importació persistent cal aplicar la migració
`2026_11_27_120000_add_itaca_code_to_centros_table.php`. La previsualització
no aplica migracions ni guarda correspondències de centre.

## Importació local confirmada

```bash
docker compose exec --user sail -e XDEBUG_MODE=off laravel.test php artisan itaca:import --manual
```

L'ordre comprova que existixen `centros.itacaCode` i
`alumno_fcts.itacaImportKey`; no aplica migracions. Demana el DNI i el cognom,
exigix una única correspondència amb el professor local i conserva la seua
clau local encara que el DNI d'ITACA porte farciment.

Després del login en VNC, llig totes les FE i tanca el navegador. Si la
lectura és incompleta no guarda res. Mostra estades importables, existents,
pendents i altes previstes, i demana confirmació en consola abans de guardar.
L'alumnat absent només genera un avís: no es dona d'alta i les seues estades
s'ometen sense bloquejar la resta. Els avisos repetits es mostren una vegada.

La importació revalida relacions i guarda cada estada en una transacció.
El resum final mostra creades, existents i pendents. Si hi ha un error tècnic,
poden haver-se guardat estades anteriors; repetir l'ordre reutilitza la clau
idempotent i no les duplica. No modifica ITACA ni envia correus.

### Confirmació detallada i centres amb un altre nom

Abans de la confirmació global, `itaca:import --manual` mostra cada estada
amb nom i NIA de l'alumnat local, empresa/CIF, centre local de destí, dates,
hores i resultat previst. Llista també els centres nous sense duplicats,
amb codi, adreça i localitat, i els centres reutilitzats amb el criteri.
Els canvis de nom es mostren separadament com a nom anterior i nom d'ITACA.

La coincidència per codi té prioritat. Sense codi coincident, es comparen
nom i adreça informada sense accents, diferències de caixa ni espais
repetits. No s'interpreten abreviatures de carrers. Si no hi ha coincidència
segura, els vincles de l'instructor per NIF en `centros_instructores` o en
FCT/col·laboracions permeten suggerir centres de la mateixa empresa.
Cal seleccionar explícitament un candidat; l'opció predeterminada és deixar
l'estada pendent. No s'oferixen candidats amb un altre codi ITACA.

Seleccionar no guarda res. La confirmació global accepta les estades i els
canvis de nom mostrats. Cada canvi es guarda en la transacció de l'estada,
conservant l'ID del centre i les relacions. La importació revalida el criteri,
el destí i l'estat mostrat: si han canviat o són ambigus, queda pendent.
Els canvis efectuats pel mateix lot es tenen en compte per a les estades
següents. Decisions contradictòries sobre el mateix centre o codi ITACA es
marquen pendents abans de confirmar. Les estades ja existents no renomenen
centres ni reassignen dades antigues.

## Accés des de l'assistent web

El flux de la vista d'alumnat FCT és desassistit: demana la contrasenya ITACA
en el formulari i obté DNI i primer cognom de la fitxa del tutor autenticat.
No mostra cap botó per obrir Firefox ni usa el mode manual. El worker consumix
un secret temporal xifrat d'un sol ús amb una vigència màxima de cinc minuts.
Els jobs i esborranys no contenen credencials. Els modes manuals descrits ací
es mantenen exclusivament per al diagnòstic i la importació CLI.

La UI distingix credencials caducades, accés rebutjat, verificació addicional,
formulari inesperat, servei Selenium no disponible i timeout d'accés. En estos
casos no es considera la lectura completa ni s'importen dades. Les proves
simulen el navegador; una verificació real requerix que el tutor introduïsca
la seua contrasenya en la interfície.

### Diagnòstic d'accés automàtic

- `ITACA_AUTOMATIC_LOGIN_WAIT_SECONDS` controla l'espera després del clic d'accés automàtic, entre 1 i 45 segons (45 per defecte). `ITACA_LOGIN_WAIT_MS` continua controlant únicament l'espera manual, fins a deu minuts. La càrrega inicial de pàgina i les ordres WebDriver tenen límits propis i poden afegir temps al total.
- El timeout automàtic distingix el formulari encara visible d'una pantalla no reconeguda. Cap dels dos resultats prova una contrasenya incorrecta. Un error visible o un repte addicional es notifiquen quan es detecten, sense esperar el límit complet. No es fan reintents d'accés.
- La referència d'error del procés web es vincula en el log amb `authentication`: duració en mil·lisegons i booleans de visibilitat del formulari, menú autenticat, error i repte. Un valor nul indica que no s'ha pogut observar el control. El servei no retorna ni registra HTML, captures, text lliure del proveïdor, URL, valors de controls o credencials. El receptor del diagnòstic filtra de nou els camps i els tipus permesos.
- Després d'actualitzar, cal recarregar la configuració de l'entorn i reiniciar el worker dedicat. Un intent anterior amb timeout no permet reconstruir retrospectivament la pantalla que es va tancar: cal un intent nou iniciat pel professor en la interfície.
