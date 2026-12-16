# Sol·licitud de pràctiques per a col·laboracions no contactades

Status: approved

Aprovació explícita de l'usuari: incloure les no contactades en una branca separada després d'actualitzar main.

## Escenaris

1. Given una col·laboració assignada al tutor i del cicle d'un dels seus grups, amb estat 0 (No contactada), When obri la sol·licitud de pràctiques, Then apareix com a candidata.
2. Given les mateixes condicions amb estat 1 (No sé), When obri la sol·licitud, Then continua apareixent.
3. Given una col·laboració amb estat 2 o 3, When obri la sol·licitud, Then no apareix.
4. Given una col·laboració d'un altre tutor o cicle, When obri la sol·licitud, Then continua exclosa.
5. Given una candidata amb FCT o enviament previ, When obri la sol·licitud, Then apareix sense marcar automàticament.
6. Given la revisió documental, When carrega les candidates, Then conserva exclusivament l'estat 2.

## Regles

- Els estats 0 i 1 mantenen significats i valors diferents; no es modifiquen dades.
- La sol·licitud admet 0 i 1; la revisió conserva 2.
- Es mantenen els filtres de tutor/cicle i les regles de selecció automàtica.

## Fitxers afectats

- `config/fctEmails.php`: estats admesos en contacto.
- `app/Finders/ColaboracionFinder.php`: filtre compatible amb un o diversos estats.
- `tests/Feature/ColaboracionSolicitudFinderTest.php`: regressions del llistat.

## Riscos

Finder compartit amb revisió documental: cal comprovar la compatibilitat de l'estat escalar.
