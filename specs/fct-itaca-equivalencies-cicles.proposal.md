# Proposta: resoldre el cicle abans de llegir els detalls ITACA

Domini: FCT (PHP/Laravel i Selenium).
Punt d'entrada: ItacaImport → ItacaFeReader → ItacaFeImportService.
Docs/specs llegits: AGENTS.md, convencions, mapa FCT, contracte ITACA, specs/fct.md, proposta de comprovació i flux OpenSpec.
Abast: detectar cicles sense correspondència abans de llegir estades i empreses, permetre seleccionar el cicle local i recordar l'equivalència.

## Escenaris

1. **Given** un cicle visible al llistat ITACA, **When** es troba per primera vegada, **Then** es resol abans d'obrir els detalls de la formació, dels períodes o de les empreses; una coincidència exacta única per codi o descripció castellana/valenciana continua automàticament.
2. **Given** un cicle sense coincidència única ni equivalència guardada, **When** es detecta, **Then** la consola mostra la denominació d'ITACA i permet triar un cicle local identificat per ID, codi, descripció i normativa, ometre eixe cicle o cancel·lar tota la lectura. No se selecciona cap cicle local per defecte.
3. **Given** una selecció explícita, **When** el professor confirma que vol recordar-la, **Then** es guarda una equivalència compartida entre la denominació d'ITACA i l'ID local, i les execucions següents la reutilitzen sense preguntar. Si no vol recordar-la, la selecció només dura esta execució.
4. **Given** un cicle omés, **When** es continua la lectura, **Then** no es lligen els seus detalls ni fitxes d'empresa, es mostra el recompte de formacions omeses separat de les estades pendents, i es continua amb els altres cicles. Cancel·lar impedix importar estades.
5. **Given** registres ja llegits i un cicle seleccionat, **When** es prepara i executa la importació, **Then** s'usa el mateix ID local validat, sense modificar la denominació original ni les claus idempotents. La identitat del tutor continua validant-se abans d'acceptar cada formació.
6. **Given** una equivalència amb destí desaparegut o una contradicció amb la coincidència exacta local, **When** es resol el cicle, **Then** s'avisa i es requerix una nova selecció explícita; mai es tria silenciosament un altre cicle.

## Regles

- No s'eliminen sufixos com `(LFP)` ni s'usen coincidències aproximades: poden distingir normatives.
- Cada denominació es pregunta una sola vegada per execució; la clau d'equivalència només normalitza majúscules i espais, conservant accents i normativa.
- Guardar una equivalència és una confirmació separada i explícita, i persistix encara que després es cancel·le la importació. La consola ho explica abans de guardar-la.
- No es creen ni es renomenen cicles. Les equivalències compartides només s'actualitzen amb confirmació explícita mostrant el destí anterior i el nou.
- La previsualització pot reutilitzar equivalències però no guardar-les ni modificar-les.
- Es revalida l'existència del cicle abans de persistir estades; ITACA continua sent només de lectura.

## Fitxers afectats

- app/Console/Commands/ItacaImport.php: selecció, confirmació de guardat i resum d'omissions.
- app/Sao/ItacaFeReader.php: resolució anticipada per denominació i omissió abans dels detalls.
- app/Application/AlumnoFct/ItacaFeCycleResolver.php (nou): resolució compartida i equivalències.
- app/Application/AlumnoFct/ItacaFeImportService.php i ItacaFeImportPlan.php: transportar i revalidar el destí confirmat.
- app/Entities/ItacaCycleMapping.php i database/migrations/* (nous): equivalència única persistent amb ID de cicle local.
- tests/Feature/ItacaFeImportCommandTest.php, ItacaFePreflightTest.php i tests/Unit/Sao/ItacaFeReaderTest.php: selecció, reutilització, omissions, conflictes i idempotència.
- docs/agents/fct/itaca-sao-importacio.md: documentar el flux.

## Riscos

- L'equivalència és compartida: una selecció errònia afecta altres professors; cal mostrar sempre codi i normativa i confirmar el guardat.
- Cal una migració abans d'usar equivalències persistents; l'ordre comprovarà l'esquema abans de començar la sessió.
- El problema es detecta en trobar el cicle al llistat, no abans d'autenticar-se; poden aparéixer cicles nous en pàgines posteriors.
- No es persistixen lectures d'ITACA: una execució anterior ja acabada requerix repetir la lectura una vegada.

Aprovació explícita: «aprovat».

## Implementació i validació

- Resolució anticipada amb selecció, omissió i cancel·lació en consola.
- Equivalències compartides persistents amb confirmació explícita; destí fixat en el contracte del registre i conservat pel pla existent.
- Migració preparada, sense aplicar-la a la BD de treball.
- Suite acotada dins de Sail: 60 tests passats, 433 comprovacions (`ItacaFeImportCommandTest|ItacaFePreflightTest|ItacaFeReaderTest`).
- Cobertura del lector amb WebDriver simulat: omet abans de cap contextual de detall, no consulta empreses i pregunta una sola vegada per denominació.
- Sense importació real a ITACA ni revisió independent en esta sessió.

Status: ready_for_review
