# Inventari inicial de funcionalitats per centre

Referències: [#435](https://github.com/cipfpbatoi/intranetBatoi/issues/435), [#114](https://github.com/cipfpbatoi/intranetBatoi/issues/114). Anàlisi estàtica inicial, no auditoria exhaustiva ni proposta de canvi aprovada. Cada centre té una instal·lació independent; es preveu compartir el codi i configurar funcionalitats per instal·lació.

## Lectura de la matriu

«Ús observat» significa que el codi o la spec connecta les peces; **no** implica que siga una dependència obligatòria de producte. «Opcional candidata» és una hipòtesi, no garantia que ja es puga desactivar. Cal completar els consumidors i comprovar les combinacions abans d'implementar-les.

| Funcionalitat candidata | Entrades i dades principals | Dependències o usos observats | Incertesa per a desactivar-la |
|---|---|---|---|
| Identitat, rols i navegació | [Rutes per rol](../../routes/), [policies](../../app/Providers/AuthServiceProvider.php), [menú](../../app/Application/Menu/MenuService.php) | Usuaris, rols, sessió i autorització són compartits; API amb Sanctum. | Candidats a nucli; manca definir usuaris mínims i dades necessàries per a arrencar. |
| Dades acadèmiques | [Grups](../../app/Http/Controllers/GrupoController.php), [alumnat](../../app/Http/Controllers/AlumnoController.php), [professorat](../../app/Http/Controllers/ProfesorController.php), cicles i horaris | Consumides per FCT, activitats, guàrdies i altres funcionalitats. | Distingir dades bàsiques de les pantalles i processos opcionals. |
| FCT i signatures | [Mapa FCT](fct/fct-map.md), [rutes professorat](../../routes/profesor.php), [API](../../routes/api.php) | Alumnat, grups, col·laboracions, empreses, instructors, documents, correu i SAO. Les comissions poden associar FCTs. | Delimitar subfuncions i integracions; revisar tots els processos i consumidors abans de desactivar. |
| Col·laboracions | [Rutes professorat](../../routes/profesor.php), [alumnat](../../routes/alumno.php), [API](../../routes/api.php), [model](../../app/Entities/Colaboracion.php) | Relacions amb centre, cicle, professor, FCT, incidències, preassignacions i vots; [avaluació FCT](../../app/Http/Controllers/PanelFctAvalController.php) consulta col·laboració. | Decidir si s'oculta només la gestió o si FCT sencera ha de deixar d'usar-la. Inventariar enllaços, API, esdeveniments i tasques. |
| Activitats | [Mapa activitats](activitats/activitats-map.md), [controlador](../../app/Http/Controllers/ActividadController.php), [panell direcció](../../app/Livewire/ActividadDireccionPanel.php) | Professorat, grups, notificacions i PDF; la [spec de guàrdies](../../specs/guardies.md) les usa per a determinar presència. | Decidir com es calcula la presència sense activitats i què passa amb dades i avisos pendents. |
| Comissions | [Spec](../../specs/comisions.md), [controlador](../../app/Http/Controllers/ComisionController.php) | Professorat i direcció; poden associar FCTs i enviar correus; guàrdies consulta comissions. | Decidir comportament de comissions sense FCT i de guàrdies sense comissions. |
| Guàrdies i presència | [Spec](../../specs/guardies.md), [controlador](../../app/Http/Controllers/GuardiaController.php) | Horaris, fitxatges, faltes, activitats i comissions intervenen en el panell de presència. | No assumir que tots eixos dominis siguen obligatoris: definir i provar la degradació de cada combinació. |
| Horaris i canvis temporals | [Spec](../../specs/horaris.md), [controlador](../../app/Http/Controllers/HorarioController.php) | Professorat, dades d'horari, fitxers JSON, notificacions i correu; guàrdies usa l'horari. | Separar dades d'horari de la gestió de canvis i revisar dependències de lectura. |
| Faltes i assumptes particulars | [Controlador de faltes](../../app/Http/Controllers/FaltaController.php), [spec de guàrdies](../../specs/guardies.md), [aplicació d'assumptes](../../app/Application/AssumpteParticular/) | Professorat, documents i avisos; les faltes intervenen en guàrdies. | Delimitar la gestió d'absències i el tractament de justificants i avisos. |
| Notificacions i correu | [Mapa de notificacions](notificacions/notificacions-map.md) | Serveis compartits per activitats, horaris i altres dominis; canal de panell i correu són diferents. | Decidir quins canals són nucli, configurables o substituïbles; revisar cues i missatges pendents. |
| Enquestes | [Controlador](../../app/Http/Controllers/PollController.php), [aplicació](../../app/Application/Poll/) | Hi ha panells de resposta i resultat i una vista de vots de col·laboració a [rutes](../../routes/profesor.php). | No s'ha verificat si les enquestes poden operar sense FCT ni si comparteixen dades amb altres fluxos. |
| Manteniment i incidències | [Rutes de manteniment](../../routes/mantenimiento.php), [controlador d'incidències](../../app/Http/Controllers/IncidenciaController.php) | Hi ha funcionalitats d'incidències i ordres de treball; el model de col·laboració també té incidències. | Aclarir si els conceptes i dades són compartits i identificar consumidors abans de considerar-lo pilot. |
| Tutories, reunions, documentació, inventari i altres | [Controladors](../../app/Http/Controllers/), [serveis d'aplicació](../../app/Application/) | Hi ha múltiples punts d'entrada i serveis compartits; tutories té una tasca programada. | Grups candidats pendents de mapa específic; esta fila no acredita independència ni cobertura completa. |

## Mecanismes transversals i riscos

- [MenuService](../../app/Application/Menu/MenuService.php) construeix menús des de registres actius i rols, els guarda en cache per usuari i també incorpora una entrada de convalidacions en codi. Amagar el menú no bloqueja rutes; cal tractar també entrades afegides en codi i invalidació de cache.
- [RouteServiceProvider](../../app/Providers/RouteServiceProvider.php) carrega rutes per rol i API; una funcionalitat pot aparéixer en diversos fitxers. Cal revisar rutes directes, Livewire, API i enllaços, a més de mantindre autoritzacions i compatibilitat de noms.
- [Kernel de consola](../../app/Console/Kernel.php) programa guàrdies, FCT, SAO, faltes, correu, vehicles i tutories. L'activació de pantalles no controla per si mateixa els processos automàtics; cal revisar també cues, listeners i ordres manuals.
- Les [migracions](../../database/migrations/) són globals actualment. No s'ha comprovat l'ordre ni la propietat de cada taula; desactivar no ha d'implicar eliminar dades. Cal definir instal·lació inicial, actualització, reactivació i tractament de dades i treballs pendents.
- El nucli és una hipòtesi per a [#436](https://github.com/cipfpbatoi/intranetBatoi/issues/436), no una llista tancada. No s'ha provat l'arrancada amb cap combinació desactivada.

## Revisió del pilot de #114

El [pla arxivat del sprint 15](../archive/sprints/sprint-15-modularitzacio-intranet-plan.md) proposa configuració central, filtrat de menú, protecció de rutes i col·laboracions com a pilot; el camí indicat a #114 és antic. La direcció general encaixa amb instal·lacions separades, però el model `Colaboracion` està relacionat amb FCT i altres dades, i hi ha rutes web, d'alumnat i API. Per tant, **recomanació provisional**: mantindre col·laboracions com a candidata per a un pilot limitat a la disponibilitat de la seua gestió, sempre que es definisca què continua accessible des de FCT i es revisen tots els punts d'entrada. No afirmar que es pot retirar tot el domini independentment.

Abans de fixar el pilot, comparar esta candidata amb manteniment i enquestes mitjançant un mapa de consumidors i processos. El pilot ha de provar instal·lacions amb la funcionalitat activa i desactivada, accés directe i API, menú/cache, processos automàtics i conservació de dades. La decisió i el comportament corresponen a [#437](https://github.com/cipfpbatoi/intranetBatoi/issues/437) i [#438](https://github.com/cipfpbatoi/intranetBatoi/issues/438).

## Preguntes pendents

1. Quines funcionalitats volen realment els primers centres i quines combinacions cal garantir?
2. Es pot desactivar una funcionalitat després d'haver-la utilitzada? Qui pot reactivar-la i què passa amb dades, treballs i notificacions pendents?
3. La configuració canvia només en desplegament o també des de l'administració? Com s'actualitzen config i cache en cada cas?
4. Quins recursos compartits són obligatoris, i quins canals i integracions poden faltar?
5. Quina compatibilitat amb la instal·lació Batoi existent i quins conjunts de proves s'exigiran per cada combinació suportada?

## Abast i verificació

Revisió estàtica de guies de domini, specs, rutes, model de col·laboració, menú i programador; no s'han inspeccionat exhaustivament tots els controladors, migracions, consumidors ni dades de producció. No s'han executat proves: no es modifica codi ni comportament. La matriu és un punt de partida per a completar les decisions, no una certificació de desactivació segura.
