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
