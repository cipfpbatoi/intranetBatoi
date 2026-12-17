# Exploració d'importació FCT des d'ITACA SAO

> Documentació de lectura sanejada. No incorporar captures, valors de files,
> credencials, cookies, payloads ni selectors ZK dinàmics.

## Recorregut confirmat

1. Accedir a ITACA SAO i autenticar-se amb un perfil autoritzat.
2. Obrir `GESTIÓN` > `Formación`.
3. Obrir `Búsqueda avanzada`.
4. Cercar pel tutor autenticat, sense filtrar per tipus. El llistat mostra
   `GEN` i `LOG`; totes les modalitats es tractaran com a FE en la intranet.
5. Executar la cerca i consultar `Ver Detalle` des del menú contextual.
   No executar accions de guardat ni modificació.

## Contracte visible del llistat FE

El llistat filtrat mostra les columnes següents:

- `Alumnet`
- `Cicle`
- `Centre de treball`
- `Tutor/a`
- `Data inici`
- `Data fi`
- `Tipus`
- `Autorització`
- `Confirmació`
- `Hores previstes`
- `Hores realitzades`

Les dades permeten alimentar, com a mínim, l'alumnat, el cicle, el centre de
treball, les dates, el tipus i les hores previstes del flux local actual.
El camp local `alumno_fcts.autorizacion` indica si cal autorització:
`NO REQUERIDA` en ITACA es convertix en `false`; qualsevol altre valor
informat, inclòs `APROBADO`, en `true`. No és un filtre d'importació.
Les hores enteres poden arribar amb decimals zero (`190.0`); es normalitzen
sense truncar valors fraccionaris, que continuen rebutjant-se.
El cicle es resol per coincidència amb el codi local `ciclo` o amb les
descripcions `cliteral` (castellà) i `vliteral` (valencià). Si no hi ha una
única coincidència, les estades queden pendents; no es tria el primer cicle.

## Filtres confirmats

La cerca avançada inclou filtres davall de les capçaleres. Cal seleccionar
el control visible de la mateixa graella: ZK conserva clons ocults. La
columna `Tutor/a` té un filtre de text. En la prova, el nom complet de la
capçalera de sessió no retorna resultats i un cognom sí. La coincidència de
text només selecciona candidats: cal validar el NIF del tutor del detall
contra el DNI autenticat, especialment amb perfils que veuen tot el centre.
ITACA pot afegir un zero davant d'un DNI de huit dígits i lletra. En la
comparació es retira únicament eixe zero addicional; es conserven els zeros
inicials dels DNI de huit dígits i els NIE.

## Detall i períodes confirmats

- El menú contextual de la formació té `Ver Detalle`.
- El detall conté `Tutor/a`, `NIF` i `NIA` (identificadors per etiqueta).
- Pestanyes: `Formación`, `Periodos`, `Módulos`.
- La graella de períodes conté dates, hores, centre i instructor per fila.
  S'ha comprovat una FE amb dos períodes.
- `Periodos` > contextual de fila > `Ver Detalle` obri la modal
  `Periodo en centro de trabajo`: empresa, CIF, centre, instructor i NIF.
- La modal també té una graella de mòduls amb `Horas en empresa` i
  `Horas del módulo`. No confondre `Horas disponibles` amb hores assignades.
- Tancar la modal amb el control `Close`; no usar `Guardar`.
- La paginació té controls `z-paging-first`, `z-paging-previous`,
  `z-paging-next`, `z-paging-last` i camp de pàgina. Cal validar el canvi
  de pàgina i esperar que ZK acabe abans de llegir les files.
  Validació real: el botó següent canvia de pàgina 1 a 2 i retorna deu
  files en cadascuna. El filtre de tutor es va retirar temporalment per
  fer esta comprovació.
- Per indicació de domini, els mòduls queden fora de la importació.
  Les hores s'obtenen de la columna `Horas` de cada període, mai sumant
  mòduls ni repetint les hores globals de la FE.

## Pendent abans d'implementar

- ITACA no mostra un identificador propi de la FE. La clau provisional
  d'idempotència és una empremta de NIA, cicle, centre de treball, dates,
  tipus i hores previstes. No s'ha de guardar en `idSao`, reservat per als
  annexos del flux llegat.
- El detall de període aporta CIF i NIF d'instructor. No s'ha confirmat
  un identificador propi de l'estada; no usar IDs DOM dinàmics com a clau.
- El contracte actual necessita dates i hores per estada: no copiar les
  hores globals a cadascun dels períodes.
- Determinar el mapping de `Confirmació` i `Hores realitzades`: no formen part
  de l'alta local actual i no s'han d'importar sense una regla de negoci.

## Regles d'exploració

- Les consultes a ITACA són només de lectura.
- Es permet consultar `Ver Detalle`; no executar accions de creació,
  edició, eliminació o guardat.
- Els selectors finals han de ser semàntics i acotats a la finestra ZK; no
  dependre d'identificadors dinàmics.
- En Firefox/WebDriver, llegir `textContent` amb `getDomProperty()`: no és
  un atribut HTML. Per identificar menús i capçaleres, usar el text del DOM;
  `getText()` pot retornar majúscules aplicades pel CSS d'ITACA.

## Fitxes d'empresa, centre i instructor

- `Gestión` > `Empresas`, cerca avançada per `CIF`, contextual `Ver Detalle`.
  La identitat es contrasta pel document fiscal normalitzat; cap coincidència
  o diverses coincidències deixen la lectura incompleta, no es tria una empresa pel nom.
- La pestanya `Datos de la Empresa` té grups separats d'empresa i gerent.
  Acotar les dades al grup `Datos de la Empresa`: `Nombre`, `Dirección`,
  `Localidad`, `Teléfono`, `Correo Electrónico`.
- `Centro de Trabajo` mostra els centres d'eixa empresa. El contextual
  `Ver Detalle` obri una modal amb `Código` (estable), `Nombre`, `Dirección`,
  `Localidad`, `Teléfono` i `Correo Electrónico`.
- Es conserva el codi en `centros.itacaCode`, únic dins de l'empresa;
  `idSao` continua reservat per al llegat. Es reutilitza primer per codi i,
  en l'enllaç inicial, per nom/adreça normalitzats dins de l'empresa.
  Coincidències múltiples, contradictòries o amb un altre codi són pendents.
- `Usuarios` té NIF, nom i cognoms. El contextual de contacte es diu
  `Detalle`, amb `Nombre`, `Primer Apellido`, `Segundo Apellido`,
  `Correo Electrónico` i `Teléfono`. Només s'obrin contactes amb el NIF
  de les estades llegides.
- Totes les modals es tanquen amb `Close`; no s'usa cap control de guardat.
- Les graelles i els seus paginadors són germans dins del mateix
  contenidor; no seleccionar el primer paginador visible de tota la pantalla.
- Les dades obtingudes permeten proposar altes d'empresa, centre, instructor
  i col·laboració. La previsualització construïx models en memòria i mostra
  altes previstes i reutilitzacions; no executa escriptures ni events de guardat.
- Si falta una dada obligatòria d'una fitxa nova, l'estada queda pendent.
  No s'inventen dades de contacte. Les fitxes existents només reben valors
  sobre camps buits i no es canvien els identificadors ni l'indicador `sao` llegats.
- L'absència d'una fitxa local no és un error de lectura: se'n planifica l'alta.
  En canvi, si la cerca del CIF dins d'ITACA no retorna la fitxa d'origen,
  s'informa de lectura incompleta. Hi ha identificadors administratius especials;
  no convertir-los automàticament en un altre CIF ni buscar l'empresa local pel nom.
- En importar, cada estada i les seues altes es guarden en una transacció;
  repetir-la no duplica l'estada. Afegir codis o dades de fitxa no canvia
  la clau idempotent actual.

## Conciliació confirmada de centres

- L'ordre d'importació presenta el pla per estada i el detall dels centres
  nous i reutilitzats abans de guardar; els canvis de nom són explícits.
- L'adreça informada pot identificar un centre amb un altre nom; les adreces
  buides no generen coincidències. Es mantenen les normalitzacions actuals,
  sense aproximacions d'abreviatures.
- L'instructor suggerix candidats dins de la mateixa empresa des del pivot
  `centros_instructores` i de FCT/col·laboracions. Cal seleccionar un candidat
  compatible o deixar pendent; no es crea un duplicat si hi ha candidats
  sense resoldre o un conflicte de codi.
- Reutilitzar un centre confirmat permet actualitzar el seu nom al d'ITACA.
  És l'excepció explícita a conservar dades locals informades; la resta de
  camps manté la regla d'omplir només buits. Es conserva l'ID i el llegat.
- El pla roman en memòria i fixa el destí mostrat. Es revaliden coincidències
  i estat abans de guardar, i les decisions contradictòries de tot el lot es
  deixen pendents. Cancel·lar no renomena ni crea centres. Les estades ja
  importades no tenen efectes addicionals.

## Equivalències de cicles abans dels detalls

- En el flux web, si una denominació no té equivalència ni coincidències locals i el tutor destinatari té un únic cicle de tutoria, es deduïx i es guarda automàticament en `itaca_cycle_mappings`, sense preguntar. Diversos grups del mateix cicle compten com un únic cicle. S’aplica també en reprendre esborranys sense cicle resolt, sense reconnectar a ITACA.
- En importacions delegades es consulten els grups del destinatari, no els de l’operador. Les equivalències existents no se sobreescriuen automàticament; els conflictes, coincidències ambigües i tutors amb diversos cicles mantenen la revisió manual. Les decisions manuals explícites es conserven. El CLI manté la selecció actual.

- `itaca:import --manual` comprova l'esquema d'`itaca_cycle_mappings` abans d'obrir la sessió. Cal aplicar la migració `2026_12_09_120000_create_itaca_cycle_mappings_table`.
- Quan apareix un cicle al llistat, es resol abans d'obrir els detalls. Si no hi ha coincidència única, la consola permet triar un cicle local amb ID, codi, descripcions i normativa, ometre'l o cancel·lar.
- Cada denominació es pregunta una vegada per lectura. Les formacions omeses no carreguen estades ni empreses i es compten separadament.
- La selecció pot durar només l'execució o guardar-se amb confirmació explícita. L'equivalència és compartida i es conserva encara que després es cancel·le la importació.
- Es normalitzen únicament majúscules i espais. Es conserven accents i sufixos de normativa; no hi ha coincidències aproximades.
- Una equivalència amb destí desaparegut o contradictori exigix nova selecció. La previsualització pot consultar equivalències però no les modifica.
- El destí local queda fixat en memòria i es revalida abans d'importar; el nom original d'ITACA i la clau idempotent no canvien.

## Confirmació individual i diagnòstic d'importació

- Després del resum, cada estada nova es revalida i es mostra amb alumnat/NIA, cicle local, empresa, origen ITACA, destí local, dates, hores, altes i canvis de nom. L'operador tria `Importar`, `Ometre` (predeterminat) o `Aturar el lot`.
- Aturar conserva les transaccions ja confirmades i deixa la resta sense processar. Les estades existents o pendents no requerixen confirmació; les repeticions d'estades omeses continuen omeses.
- En seleccionar un centre dubtós es mostra una fila amb les dades d'ITACA i una taula dels candidats locals amb codi, adreça, localitat i criteri. Les dades absents es marquen `No informat`.
- El resum final distingix creades, existents, pendents, omeses manualment, no processades i resultats que no s'han pogut verificar.
- Un error tècnic atura el lot i mostra una referència UUID, la classe de l'error i el pas de persistència. El log conserva la mateixa referència amb classe, codi, fitxer, línia i traça sense arguments; no registra el missatge cru de l'excepció, SQL, bindings ni dades de la FE.
- Si l'error arriba després del commit, es consulta la clau idempotent abans de comptar el resultat. Si la BD no permet verificar-lo, es marca com a desconegut. Repetir la importació no duplica les estades confirmades.

- En donar d'alta un instructor, l'importador conserva el NIF com a clau no autoincremental; la FCT referencia exactament eixe NIF. La regressió s'executa amb claus foranes activades i listeners reals.

## Esborranys locals per reprendre la importació

- Cal aplicar `2026_12_09_130000_create_itaca_import_drafts_table` abans de recopilar una lectura nova. L'ordre comprova l'esquema abans d'obrir ITACA.
- Després d'una lectura completa, `itaca:import --manual` guarda automàticament un esborrany en `itaca_import_drafts` abans de seleccionar centres o confirmar estades. Mostra un UUID i l'ordre de represa.
- `itaca:import --resume=ID` demana el DNI del professor local, carrega només el seu esborrany i mostra la data de recopilació. No demana cognom, no exigix `--manual` i no obri Selenium.
- En reprendre es reconstruïx el pla amb la BD actual: el cicle guardat és una proposta revalidada i les seleccions de centre es tornen a comprovar. Les estades noves requerixen confirmació individual; les ja importades es reconeixen per la clau idempotent encara que l'estat de l'esborrany no s'haguera pogut actualitzar.
- Cada decisió actualitza l'estat per clau: creada, existent, pendent, omesa, no processada o desconeguda. Estos estats són orientatius i no autoritzen cap escriptura en reprendre.
- `itaca:import --drafts` llista ID, data i recomptes del professor, sense carregar el JSON de la lectura. `itaca:import --delete-draft=ID` requerix confirmació i elimina només l'esborrany; les estades importades es conserven.
- El JSON versionat conté només els camps permesos dels contractes FE, període, empresa, centre i instructor. Conserva el CIF fiscal verificat i les claus idempotents. No conté credencials, cookies, HTML, captures, sessions ni objectes PHP serialitzats.
- No hi ha caducitat automàtica. La fotografia guardada no detecta canvis posteriors en ITACA; per actualitzar-la cal una lectura nova. Els registres de lectures incompletes no es guarden com a esborranys importables, i les formacions omeses abans d'obrir els detalls no disposen de dades per reprendre-les.
- El CLI conserva el seu model de confiança: l'operador identifica el professor. L'acotació per professor evita una represa accidental d'un altre professor; no és autenticació web.

## Assistent web des d'alumnat FCT

- «Connexió SAO → Baixa FCT's a Intranet» demana la contrasenya ITACA i inicia la lectura des d'un POST protegit amb CSRF; després obri `/itaca/import`. El DNI i el primer cognom provenen de la fitxa del tutor autenticat. Les altres operacions conserven `/externalAuth` i el seu flux llegat.
- Només un professor amb rol tutor pot consultar l'assistent. Cada procés i esborrany s'acota al professor de la sessió; els cicles seleccionables són els de `GrupoService::qTutor()`.
- La lectura nova s'encua en la connexió `itaca`, cua `itaca`. El job emplena automàticament el DNI i la contrasenya i manté el navegador en memòria durant la lectura i les preguntes anticipades de cicle. El flux web no requerix obrir Firefox/VNC. Les preguntes caduquen als 300 segons i el procés té un límit de 1800 segons.
- Un bloqueig atòmic compartit impedix lectures concurrents de web, importació CLI, preview i diagnòstic ITACA. No es guarda cap sessió WebDriver. Cancel·lar una lectura activa deixa el job tancar Firefox abans d'alliberar la reserva.
- Recarregar la pàgina recupera el procés propi actiu. Una lectura completa crea l'esborrany i permet revisar en pantalla cicles, candidats de centre i cada estada. Cada confirmació consumeix una versió del pla del servidor; peticions repetides o decisions locals caducades no importen automàticament.
- Després d'importar una estada nova, la mateixa transacció fixa `colaboraciones.estado = 2` i assigna el tutor importador si el titular estava buit. Es conserva qualsevol altre titular. La pestanya «Col·labora» deriva de `situation = 3`, i «Mis col·laboracions» manté el filtre pels cicles de tutoria.
- Les estades omeses, pendents, cancel·lades, fallides o ja importades no activen retroactivament col·laboracions. Aturar conserva els commits anteriors i marca la resta sense processar.
- Eliminar un esborrany elimina també els plans web derivats que contenen una còpia de la lectura; es conserven les estades definitives.

### Posada en marxa

Cal la migració nova `2026_12_09_140000_create_itaca_import_runs_table`, a més de les migracions prèvies de codis de centre, claus d'importació, equivalències i esborranys. L'assistent comprova l'esquema abans de començar.

```bash
./vendor/bin/sail artisan migrate --path=database/migrations/2026_12_09_140000_create_itaca_import_runs_table.php
./vendor/bin/sail artisan queue:work itaca --queue=itaca --timeout=1800 --tries=1 --sleep=1
```

- La connexió dedicada usa la taula `jobs` existent i `retry_after = 1920`, superior al timeout del job. `ITACA_QUEUE_CONNECTION` permet canviar-la per una altra connexió asíncrona preparada amb els mateixos terminis.
- `ITACA_LOCK_STORE` ha d'apuntar a un magatzem compartit pels processos web i worker (per defecte `file` en el Sail local). `array` no és vàlid fora de tests.
- `ITACA_VNC_URL` només s'utilitza en els modes manuals de diagnòstic/CLI, que es conserven. No és un requisit del login web desassistit.
- Si l'entorn tenia configuració antiga en cache, executar `php artisan config:clear` en desenvolupament i reiniciar el worker dedicat perquè carregue els canvis. La cache de rutes es valida i es deixa neta en desenvolupament.
- El worker ha de mantindre's en marxa mitjançant el gestor de processos del desplegament. Un worker arrancat amb `docker compose exec -d` en Sail dura fins que s'atura o es reinicia el contenidor.
- Esta implementació s'ha activat en el Sail local amb la migració aplicada i un worker dedicat. No s'ha iniciat cap lectura real ni s'han importat estades durant la preparació.

### Contrasenya temporal per a l'accés web

- El modal i l'assistent demanen només la contrasenya ITACA. La identitat i el cognom no s'accepten com a substitució des del navegador; una fitxa incompleta impedix publicar la lectura.
- La contrasenya entra per POST, sense propietats públiques ni `wire:model` de Livewire, i no es repobla en errors de validació. Els camps de certificat/intranet queden exclosos de la petició ITACA.
- `ITACA_SECRET_STORE` pot seleccionar una cache compartida per web i worker; si no s'indica, s'usa `ITACA_LOCK_STORE`. El paquet es guarda xifrat amb `Crypt`, vinculat a procés/professor i amb un venciment màxim de 300 segons. La caducitat és lògica: alguns backends poden eliminar físicament entrades caducades de manera diferida.
- El job només serialitza l'ID del procés. Consumix el paquet una sola vegada, valida la vinculació i el venciment i elimina l'entrada abans d'accedir a ITACA. Cancel·lació, fallada de publicació i finalització del job també netegen l'entrada disponible.
- La contrasenya queda limitada a la memòria de l'autenticació, sense guardar-la en processos, plans, esborranys, logs, failed_jobs ni arguments de processos. Els paràmetres sensibles de PHP es marquen amb `SensitiveParameter`.
- Si el job tarda més de cinc minuts a començar, cal iniciar una lectura nova i tornar a introduir la contrasenya. No es reintenta automàticament el login.
- Un rebuig d'accés, formulari no disponible, verificació addicional o timeout es mostra amb un motiu sanejat i sense crear un esborrany importable. No es modifica ni s'evita cap mecanisme d'autenticació del proveïdor.
- Reprendre un esborrany complet no necessita contrasenya ni torna a connectar amb ITACA. Després d'actualitzar este flux cal reiniciar el worker dedicat perquè carregue el codi nou.

### Importació per compte d'un altre professor

- El rol `jefe_practicas` pot entrar a `/itaca/import` encara que no tinga tutoria. En alumnat FCT disposa del botó «Importa FE per a un altre professor»; el modal SAO també enllaça a l'assistent.
- El cap indica el DNI del destinatari, espera que es mostre el seu nom i confirma el destinatari. Introduïx la seua pròpia contrasenya ITACA: el login usa el DNI del cap de la sessió, mentre que la cerca usa el cognom local i verifica el NIF del destinatari en cada formació.
- El destinatari ha d'existir, tindre primer cognom informat i cicles de tutoria disponibles. Les decisions i les confirmacions es limiten als cicles del destinatari; després de la lectura delegada les realitza el tutor destinatari. La FE i les col·laboracions noves o sense titular s'assignen al destinatari; es conserva qualsevol titular existent.
- `teacher_id` de l’esborrany conserva l’iniciador i `target_teacher_id` identifica el tutor que l’ha de completar. Els registres previs amb destí nul continuen sent importacions pròpies. El cap consulta l’estat però no reprén, modifica decisions ni confirma lectures delegades; el destinatari pot reprendre també els esborranys delegats anteriors. Cada procés de represa pertany al tutor que confirma. Es revaliden permisos i cicles abans de cada acció.
- Una lectura delegada completa queda en `awaiting_tutor`. El tutor rep una notificació de panell, amb emissor explícit, i un enllaç autenticat a `/itaca/import?draft=<uuid>`. Obrir-lo reconstruïx la revisió sense confirmar res ni reconnectar a ITACA. La llista d’esborranys inclou els assignats al tutor.
- `tutor_notified_at` registra l’avís en la mateixa transacció que la notificació database, amb bloqueig de l’esborrany per evitar duplicats. Si falla, la lectura es conserva i el cap pot reintentar només l’avís des de l’assistent. Cal aplicar `2026_12_16_140000_add_tutor_notified_at_to_itaca_import_drafts.php` i reiniciar el worker.
- Cal aplicar `2026_12_11_120000_add_target_teacher_to_itaca_imports.php` i reiniciar el worker dedicat després d'actualitzar. El CLI conserva el comportament anterior.
- El rol local no concedix permisos en ITACA: si el compte del cap no pot consultar les formacions del destinatari, la lectura no produïx cap esborrany parcial importable.

### FCT compartida entre alumnes i períodes

- La importació ITACA reutilitza una FCT amb la mateixa col·laboració i instructor, `asociacion = 4`, `erasmus = 0` i `correoInstructor = 0`, com el criteri del SAO llegat. Si hi ha diverses candidates compatibles, usa la de menor ID sense unificar-les.
- Només crea una FCT quan no n'hi ha cap compatible. La nova FCT rep el cotutor de la col·laboració si té propietari local. Una FCT reutilitzada conserva els seus camps.
- Cada estada conserva el seu `AlumnoFct`, professor destinatari, dates, hores, autorització i clau idempotent, encara que compartisca `idFct` amb altres alumnes o períodes. Tant el flux web com el CLI passen pel mateix servei.
- Les FCT duplicades creades abans de la correcció no es reparen automàticament.

### Format del DNI en l’accés automàtic

- Abans d’emplenar l’usuari, es retira únicament el zero addicional d’un DNI amb nou dígits i lletra: `021652470V` s’envia com `21652470V`. Els DNI de huit dígits, inclosos els zeros propis, i els NIE es conserven. No es modifica el DNI local, la contrasenya ni el mode manual.

### Preparació per lots des de consola

- `php artisan itaca:prepare-all` prepara les estades ITACA que falten dels tutors locals amb grups i cicles vàlids. No confirma importacions ni crea empreses, centres, instructors, FCT o relacions d'alumnat definitives.
- Configurar `ITACA_BATCH_DNI` i `ITACA_BATCH_PASSWORD` en el `.env` del servidor. El compte ha de correspondre a un únic professor local amb rol `jefe_practicas` i tindre permisos reals en ITACA per consultar els tutors. Les claus de `.env.example` estan buides. Si s'usa cache de configuració, cal regenerar-la amb el procediment de desplegament després de canviar les credencials. No introduir la contrasenya en arguments de consola.
- `php artisan itaca:prepare-all --check` valida només la configuració local, l'esquema i els tutors/cicles: no obri navegador, reserva bloqueig, envia avisos ni guarda correspondències. No valida les credencials en el proveïdor.
- `php artisan itaca:prepare-all --tutor=DNI` permet un pilot o una passada limitada. El DNI del filtre es contrasta amb els tutors locals sense perdre els zeros propis. Si no correspon a una assignació única, es rebutja abans de connectar.
- Una sola autenticació per passada i lectura seqüencial per tutor. La reserva de navegador és compartida amb l'assistent web i els altres comandos. El lot té un límit de sis hores, comprovat també entre operacions del lector, i allibera el navegador i la reserva en acabar. Una sessió caducada interromp el lot sense tornar a enviar la contrasenya; es conserven les lectures completes anteriors.
- En el lot, el lector verifica el NIF del detall abans de resoldre el cicle. Una coincidència de cognom no pot crear una correspondència. Si el cicle és inequívoc es reutilitza o es deduïx amb el mecanisme vigent; si és ambigu o contradictori, s'omet sense preguntes i s'informa en el resum. El flux interactiu conserva la resolució abans dels detalls.
- Les estades es dedupliquen amb les claus idempotents actuals d'ITACA contra `alumno_fcts.itacaImportKey` i els estats dels esborranys assignats al tutor, inclosos els propis llegats amb destí nul. Els esborranys anteriors i les seues correccions o decisions no es modifiquen.
- Cada lectura completa amb estades noves crea un esborrany pendent i una notificació de panell al destinatari amb l'enllaç de revisió, també si el compte lector és el mateix tutor. No es creen esborranys ni avisos per lectures buides o sense novetats. Una lectura incompleta no es publica parcialment.
- Les passades següents recuperen els avisos no enviats dels processos complets `awaiting_tutor` del compte lector. Reutilitzen la marca `tutor_notified_at` i la transacció actual, sense duplicar notificacions ni esborranys. La lectura completa es conserva si falla l'avís.
- El resum mostra estades noves, ja importades, en esborranys previs, omeses, avisos i incidències per tutor. Els errors tècnics inclouen una referència sanejada, mai les credencials. El comando retorna un codi d'error si hi ha tutors invàlids, lectures fallides, avisos pendents o fallada global d'accés; els cicles omesos es mostren amb el seu motiu.
- No s'afig cap tasca al scheduler: el comando es llança manualment per a les passades necessàries. Cal un pilot real per verificar els permisos del compte i la navegació entre tutors abans de la passada completa.
